<?php

namespace App\Services;

use App\Models\Server;
use App\Models\SubscriptionLabel;
use App\Services\Plugin\HookManager;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Cache;
use WeakMap;

class NodeUserResponseCache
{
    private const TTL = 60;

    private const FIELDS = [
        'v2_user' => ['id', 'uuid', 'group_id', 'plan_id', 'speed_limit', 'device_limit',
            'u', 'd', 'transfer_enable', 'temporary_transfer_enable', 'expired_at', 'banned'],
        'v2_server' => ['id', 'parent_id', 'child_rate_enabled', 'type', 'protocol_settings',
            'group_ids', 'plan_restriction_enabled', 'allowed_plan_ids', 'subscription_label_id',
            'enabled', 'show', 'u', 'd', 'transfer_enable', 'traffic_limit_status'],
        'v2_subscription_labels' => ['id', 'plan_ids'],
        'v2_plan' => null,
        'v2_server_child_identity' => null,
    ];

    private WeakMap $dirtyTransactions;

    public function __construct()
    {
        $this->dirtyTransactions = new WeakMap();
    }

    public function listen(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            if ($event->connection->pretending() || !$this->affectsUsers($event)) {
                return;
            }
            $this->invalidate($event->connection);
            if ($event->connection->transactionLevel() > 0) {
                $this->dirtyTransactions[$event->connection] = true;
            }
        });
        $events->listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            // Register before application callbacks: they may read or throw after commit.
            if (app()->bound('db.transactions')) {
                $event->connection->afterCommit(fn () => $this->finishTransaction($event->connection));
            }
        });
        foreach ([TransactionCommitted::class, TransactionRolledBack::class] as $eventClass) {
            $events->listen($eventClass, fn ($event) => $this->finishTransaction($event->connection));
        }
    }

    private function finishTransaction(Connection $connection): void
    {
        if (!isset($this->dirtyTransactions[$connection])) {
            return;
        }
        // Readers may have refilled from committed data while this write was pending.
        $this->invalidate($connection);
        if ($connection->transactionLevel() === 0) {
            unset($this->dirtyTransactions[$connection]);
        }
    }

    public function invalidate(Connection $connection): void
    {
        Cache::forever($this->versionKey($connection), bin2hex(random_bytes(16)));
    }

    private function versionKey(Connection $connection): string
    {
        $scope = array_map(fn ($key) => $connection->getConfig($key), ['driver', 'host', 'port', 'database']);
        $scope[] = $connection->getTablePrefix();
        return 'node_users:v1:' . hash('sha256', serialize($scope)) . ':version';
    }

    private function version(Connection $connection): string
    {
        $key = $this->versionKey($connection);
        Cache::add($key, bin2hex(random_bytes(16)), 31536000);
        return (string) Cache::get($key);
    }

    public function responseFor(Server $node): array
    {
        $connection = $node->getConnection();
        $filters = HookManager::getFilters();
        if ($connection->transactionLevel() > 0 || !empty($filters['server.users.get']) || !$node->exists) {
            return $this->build($node);
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $version = $this->version($connection);
            $capability = ChildNodeRateService::supports($node) ? '1' : '0';
            $key = $this->versionKey($connection) . ':' . $version . ':' . $node->id . ':' . $capability;
            $cached = Cache::get($key);
            if (is_array($cached) && $cached['expires_at'] > now()->timestamp
                && $version === $this->version($connection)) {
                return $cached;
            }

            $response = $this->build($node);
            if ($version !== $this->version($connection)
                || $capability !== (ChildNodeRateService::supports($node) ? '1' : '0')) {
                continue;
            }
            $ttl = $response['expires_at'] - now()->timestamp;
            if ($ttl > 0) {
                // A late writer can only fill its old generation, never the current key.
                Cache::put($key, $response, $ttl);
            }
            if ($version !== $this->version($connection) || $response['expires_at'] <= now()->timestamp) {
                continue;
            }
            return $response;
        }

        return $this->build($node);
    }

    private function build(Server $node): array
    {
        $expiresAt = now()->timestamp + self::TTL;
        // Middleware/Octane may retain a model or label loaded before a bulk update.
        $fresh = $node->exists
            ? Server::on($node->getConnectionName())->useWritePdo()->find($node->id)
            : clone $node;
        if ($fresh && $fresh->subscription_label_id !== null) {
            $fresh->setRelation('subscriptionLabel', SubscriptionLabel::on($node->getConnectionName())
                ->useWritePdo()->find($fresh->subscription_label_id));
        }
        $users = $fresh ? ServerService::getAvailableUsers($fresh, true, $expiresAt) : collect();
        $json = json_encode(['users' => $users], JSON_THROW_ON_ERROR);
        return ['json' => $json, 'etag' => '"' . sha1($json) . '"', 'expires_at' => $expiresAt];
    }

    private function updatedFields(string $sql): ?array
    {
        if (!preg_match('/\bset\b(.*)$/s', $sql, $match)) {
            return null;
        }
        $assignments = [];
        $start = 0;
        $depth = 0;
        $set = $match[1];
        $length = strlen($set);
        for ($i = 0; $i < $length; $i++) {
            if ($set[$i] === '(') {
                $depth++;
            } elseif ($set[$i] === ')') {
                $depth--;
            } elseif ($depth === 0) {
                if ($set[$i] === ',') {
                    $assignments[] = substr($set, $start, $i - $start);
                    $start = $i + 1;
                } elseif (ctype_space($set[$i])
                    && preg_match('/^\s+(?:where|returning|order\s+by|limit)\b/', substr($set, $i))) {
                    break;
                }
            }
        }
        $assignments[] = substr($set, $start, $i - $start);
        $fields = [];
        foreach ($assignments as $assignment) {
            if (!preg_match('/^\s*(?:[a-z0-9_]+\.)*([a-z0-9_]+)\s*=/', $assignment, $field)) {
                // Unrecognized tuple/vendor syntax invalidates conservatively.
                return null;
            }
            $fields[] = $field[1];
        }
        return $fields;
    }

    private function affectsUsers(QueryExecuted $event): bool
    {
        // Bindings never enter this parser. Remove SQL literals/comments before identifiers.
        $sql = preg_replace("/'(?:''|\\\\.|[^'])*'|\/\*.*?\*\/|--[^\r\n]*|#[^\r\n]*/s", ' ', $event->sql);
        $sql = strtolower(str_replace([chr(96), '"', '[', ']'], '', $sql));
        if (preg_match('/^\s*(?:select|explain)\b/', $sql)
            || !preg_match('/\b(update|insert|replace|delete|truncate|merge|alter|drop)\b/', $sql, $operation)) {
            return false;
        }
        foreach (self::FIELDS as $table => $fields) {
            $table = preg_quote(strtolower($event->connection->getTablePrefix() . $table), '/');
            if (!preg_match('/(?<![a-z0-9_])' . $table . '(?![a-z0-9_])/', $sql)) {
                continue;
            }
            if ($operation[1] !== 'update' || $fields === null) {
                return true;
            }
            $updatedFields = $this->updatedFields($sql);
            if ($updatedFields === null || array_intersect($fields, $updatedFields) !== []) {
                return true;
            }
        }
        return false;
    }
}
