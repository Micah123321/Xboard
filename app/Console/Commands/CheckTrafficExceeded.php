<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class CheckTrafficExceeded extends Command
{
    public const PENDING_KEY = 'traffic:pending_check';
    public const PROCESSING_KEY = 'traffic:pending_check:processing';
    private const BATCH_SIZE = 1000;

    protected $signature = 'check:traffic-exceeded';
    protected $description = '检查流量超标用户并通知节点';

    public function handle(): int
    {
        // Laravel's connection normalizes EVAL arguments for both Redis clients.
        /** @var \Illuminate\Redis\Connections\PhpRedisConnection|\Illuminate\Redis\Connections\PredisConnection $redis */
        $redis = Redis::connection();
        // Keep claimed work durable across crashes, without consuming reports arriving during this run.
        $pendingUserIds = array_map('intval', $redis->eval(<<<'LUA'
redis.call('SUNIONSTORE', KEYS[2], KEYS[2], KEYS[1])
redis.call('DEL', KEYS[1])
return redis.call('SMEMBERS', KEYS[2])
LUA, 2, self::PENDING_KEY, self::PROCESSING_KEY));

        if (!$pendingUserIds) {
            return self::SUCCESS;
        }

        $notifiedCount = 0;
        $exceededCount = 0;
        $retryCount = 0;

        // Bound SQL parameters without leaving the rest of a busy minute unchecked.
        foreach (array_chunk($pendingUserIds, self::BATCH_SIZE) as $userIds) {
            $batch = DB::transaction(fn () => $this->notifyExceeded($userIds), 3);
            if ($batch['completed']) {
                Redis::srem(self::PROCESSING_KEY, ...array_keys($batch['completed']));
            }
            $notifiedCount += $batch['notified'];
            $exceededCount += $batch['exceeded'];
            $retryCount += count($userIds) - count($batch['completed']);
        }

        $this->info('Checked ' . count($pendingUserIds) . " users, notified {$notifiedCount} nodes for "
            . "{$exceededCount} exceeded users; {$retryCount} users pending retry.");

        return $retryCount > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{completed: array<int, bool>, notified: int, exceeded: int} */
    private function notifyExceeded(array $userIds): array
    {
        // Resets and purchases lock these same rows, so their recovery pushes follow this removal.
        $exceededUsers = User::toBase()
            ->whereIn('id', $userIds)
            ->whereRaw('u + d >= transfer_enable')
            ->where('transfer_enable', '>', 0)
            ->where('banned', 0)
            ->select(['id', 'group_id'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $completed = array_fill_keys($userIds, true);
        $notifiedCount = 0;

        foreach ($exceededUsers->groupBy('group_id') as $groupId => $users) {
            if (!$groupId) {
                continue;
            }

            $userIdsInGroup = $users->pluck('id')->map(fn ($id) => (int) $id)->all();
            $servers = Server::whereGroupId($groupId)->get(['id', 'parent_id']);
            // Child identities are hosted by their parent, which can belong to another group.
            $nodeIds = $servers->pluck('id')->merge($servers->pluck('parent_id'))->filter()->unique();
            $delivered = true;

            foreach ($nodeIds as $nodeId) {
                // Disconnected nodes receive the authoritative user list when they reconnect or poll.
                if (!NodeSyncService::isNodeOnline((int) $nodeId)) {
                    continue;
                }

                if (NodeSyncService::push((int) $nodeId, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => array_map(fn ($id) => ['id' => $id], $userIdsInGroup),
                ])) {
                    $notifiedCount++;
                } else {
                    $delivered = false;
                }
            }

            if (!$delivered) {
                foreach ($userIdsInGroup as $userId) {
                    unset($completed[$userId]);
                }
            }
        }

        return ['completed' => $completed, 'notified' => $notifiedCount, 'exceeded' => $exceededUsers->count()];
    }
}
