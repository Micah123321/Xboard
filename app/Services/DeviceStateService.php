<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Redis;

class DeviceStateService
{
    private const PREFIX = 'user_devices:';
    private const NODE_PREFIX = 'device:node_users:';
    private const FRAGMENT_PREFIX = 'device:node_fragments:';
    private const INDEX_READY = 'device:index:v1';
    private const PENDING = 'device:pending_users';
    private const VERSIONS = 'device:user_versions';
    private const SEEN = 'device:user_seen';
    private const TTL = 300;
    private const BATCH_SIZE = 250;

    // Identity fragments, the legacy aggregate and the node index change in one batch.
    private const REPLACE_SCRIPT = <<<'LUA'
local node, stamp, ttl, token = ARGV[1], tonumber(ARGV[2]), tonumber(ARGV[3]), ARGV[4]
local users, replace = cjson.decode(ARGV[5]), ARGV[6] == '1'
for i, user in ipairs(users) do
    local key, fragments, uid = KEYS[2 * i + 3], KEYS[2 * i + 4], tostring(user.id)
    local fields = redis.call('HGETALL', key)
    if replace then
        redis.call('DEL', fragments)
    elseif redis.call('EXISTS', fragments) == 0 then
        -- Old aggregates have no recoverable identity. Retain them until their
        -- original expiry or a full snapshot, without attributing them to a child.
        for j = 1, #fields, 2 do
            if string.sub(fields[j], 1, #node + 1) == node .. ':' and tonumber(fields[j + 1]) > stamp - ttl then
                redis.call('HSET', fragments, '0:' .. string.sub(fields[j], #node + 2), fields[j + 1])
            end
        end
    end
    local touched, reported = {}, false
    for _, fragment in ipairs(user.fragments) do touched[tostring(fragment.id)] = true end
    local old = redis.call('HGETALL', fragments)
    for j = 1, #old, 2 do
        local identity = string.match(old[j], '^([^:]+):')
        if touched[identity] or tonumber(old[j + 1]) <= stamp - ttl then
            redis.call('HDEL', fragments, old[j])
        end
    end
    for _, fragment in ipairs(user.fragments) do
        for _, ip in ipairs(fragment.ips) do
            redis.call('HSET', fragments, tostring(fragment.id) .. ':' .. ip, stamp)
            reported = true
        end
    end
    for j = 1, #fields, 2 do
        if string.sub(fields[j], 1, #node + 1) == node .. ':' or tonumber(fields[j + 1]) <= stamp - ttl then
            redis.call('HDEL', key, fields[j])
        end
    end
    local current, ips, expires = redis.call('HGETALL', fragments), {}, 0
    for j = 1, #current, 2 do
        local ip, seen = string.match(current[j], '^[^:]+:(.*)$'), tonumber(current[j + 1])
        ips[ip] = math.max(ips[ip] or 0, seen)
        expires = math.max(expires, seen + ttl)
    end
    for ip, seen in pairs(ips) do redis.call('HSET', key, node .. ':' .. ip, seen) end
    if expires > stamp then
        redis.call('EXPIRE', fragments, expires - stamp)
        redis.call('EXPIRE', key, ttl)
        redis.call('ZADD', KEYS[1], expires, uid)
    else
        redis.call('ZREM', KEYS[1], uid)
    end
    if reported then redis.call('HSET', KEYS[4], uid, stamp) end
    redis.call('HSET', KEYS[3], uid, token)
    redis.call('ZADD', KEYS[2], 0, uid)
end
if redis.call('EXISTS', KEYS[1]) == 1 then redis.call('EXPIRE', KEYS[1], ttl) end
return #users
LUA;

    private const SNAPSHOT_SCRIPT = <<<'LUA'
local result, stamp, ttl = {}, tonumber(ARGV[1]), tonumber(ARGV[2])
for i = 3, #KEYS do
    local uid = ARGV[i]
    local fields, ips, count, due = redis.call('HGETALL', KEYS[i]), {}, 0, 0
    for j = 1, #fields, 2 do
        local expires = tonumber(fields[j + 1]) + ttl
        if expires > stamp then
            local ip = string.match(fields[j], '^[^:]+:(.*)$')
            if ip and not ips[ip] then ips[ip] = true; count = count + 1 end
            if due == 0 or expires < due then due = expires end
        else
            redis.call('HDEL', KEYS[i], fields[j])
        end
    end
    table.insert(result, {uid, count, due, redis.call('HGET', KEYS[1], uid) or '', redis.call('HGET', KEYS[2], uid) or ''})
end
return result
LUA;

    // A report arriving during SQL persistence keeps its pending entry for the next flush.
    private const ACK_SCRIPT = <<<'LUA'
for _, row in ipairs(cjson.decode(ARGV[1])) do
    local uid = tostring(row[1])
    if (redis.call('HGET', KEYS[2], uid) or '') == row[4] then
        if tonumber(row[3]) > 0 then
            redis.call('ZADD', KEYS[1], row[3], uid)
        else
            redis.call('ZREM', KEYS[1], uid)
            redis.call('HDEL', KEYS[2], uid)
            redis.call('HDEL', KEYS[3], uid)
        end
    end
end
return 1
LUA;

    /** HTTP's legacy single-user entry point. Prefer setNodeDevices for reports. */
    public function setDevices(int $userId, int $nodeId, array $ips): void
    {
        $this->setNodeDevices($nodeId, [$userId => $ips]);
    }

    /** Partial HTTP batch by default; replace=true means a full WS node snapshot. */
    public function setNodeDevices(int $nodeId, array $devices, bool $replace = false): void
    {
        $devices = $this->resolveAccounts($nodeId, $devices);
        if ($replace) {
            foreach ($this->nodeUserIds($nodeId) as $uid) {
                $devices[(int) $uid] ??= [];
            }
        }
        $this->persistAccounts($nodeId, $devices, $replace);
    }

    private function persistAccounts(int $nodeId, array $devices, bool $replace): void
    {
        $stamp = time();
        foreach (array_chunk($devices, self::BATCH_SIZE, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $uid => $fragments) {
                $rows[] = ['id' => (string) $uid, 'fragments' => $fragments];
            }
            $keys = [self::NODE_PREFIX . $nodeId, self::PENDING, self::VERSIONS, self::SEEN];
            foreach (array_keys($chunk) as $uid) {
                $keys[] = self::PREFIX . $uid;
                $keys[] = self::FRAGMENT_PREFIX . $nodeId . ':' . $uid;
            }
            Redis::eval(self::REPLACE_SCRIPT, count($keys), ...array_merge($keys, [
                (string) $nodeId, $stamp, self::TTL, bin2hex(random_bytes(16)), json_encode($rows, JSON_THROW_ON_ERROR), $replace ? '1' : '0',
            ]));
        }
        $this->flushUsers(array_keys($devices));
    }

    /** Validate the whole report before mutation; retain wire identities within each account. */
    private function resolveAccounts(int $nodeId, array $devices): array
    {
        $identities = [];
        foreach ($devices as $uid => $ips) {
            if (!ctype_digit((string) $uid) || (int) $uid < 1 || !is_array($ips)) {
                throw new \InvalidArgumentException('Invalid device report.');
            }
            foreach ($ips as $ip) {
                if (!is_string($ip) || !filter_var(self::normalizeIP($ip), FILTER_VALIDATE_IP)) {
                    throw new \InvalidArgumentException('Invalid device address.');
                }
            }
            if ((int) $uid >= ChildNodeRateService::AUTH_ID_BASE) {
                $identities[] = (int) $uid - ChildNodeRateService::AUTH_ID_BASE;
            }
        }
        $mapping = [];
        foreach (array_chunk($identities, self::BATCH_SIZE) as $chunk) {
            $rows = (new User())->getConnection()->table('v2_server_child_identity')
                ->where('parent_id', $nodeId)->whereIn('id', $chunk)->get(['id', 'user_id']);
            foreach ($rows as $row) $mapping[ChildNodeRateService::AUTH_ID_BASE + (int) $row->id] = (int) $row->user_id;
        }
        $result = [];
        foreach ($devices as $uid => $ips) {
            $account = (int) $uid;
            if ($account >= ChildNodeRateService::AUTH_ID_BASE) {
                $account = $mapping[$account] ?? 0;
                if ($account < 1 || $account >= ChildNodeRateService::AUTH_ID_BASE) {
                    throw new \InvalidArgumentException('Unknown or foreign child device identity.');
                }
            }
            $result[$account][] = [
                'id' => (string) $uid,
                'ips' => array_values(array_unique(array_map([self::class, 'normalizeIP'], $ips))),
            ];
        }
        return $result;
    }

    public function getNodeDevices(int $nodeId): array
    {
        $ids = $this->nodeUserIds($nodeId);
        $result = [];
        $prefix = $nodeId . ':';
        foreach ($this->readUsers($ids) as $uid => $fields) {
            foreach ($fields as $field => $stamp) {
                if ((int) $stamp > time() - self::TTL && str_starts_with($field, $prefix)) {
                    $result[$uid][] = substr($field, strlen($prefix));
                }
            }
        }
        return $result;
    }

    private function nodeUserIds(int $nodeId): array
    {
        $this->ensureIndex();
        return Redis::eval(<<<'LUA'
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', ARGV[1])
return redis.call('ZRANGE', KEYS[1], 0, -1)
LUA, 1, self::NODE_PREFIX . $nodeId, time());
    }

    /** One resumable SCAN migration, never a global scan on the steady-state read path. */
    private function ensureIndex(): void
    {
        if (Redis::get(self::INDEX_READY)) return;
        $cursor = '0';
        do {
            $cursor = (string) Redis::eval(<<<'LUA'
local prefix = string.sub(KEYS[1], 1, #KEYS[1] - #ARGV[1])
local page = redis.call('SCAN', ARGV[2], 'MATCH', prefix .. 'user_devices:*', 'COUNT', 250)
local stamp, ttl = tonumber(ARGV[3]), tonumber(ARGV[4])
for _, key in ipairs(page[2]) do
    local uid = string.match(key, 'user_devices:(%d+)$')
    if uid then
        local fields, seen = redis.call('HGETALL', key), 0
        for i = 1, #fields, 2 do
            local node, expires = string.match(fields[i], '^(%d+):'), tonumber(fields[i + 1]) + ttl
            if node and expires > stamp then
                local index = prefix .. 'device:node_users:' .. node
                local old = tonumber(redis.call('ZSCORE', index, uid) or '0')
                redis.call('ZADD', index, math.max(old, expires), uid)
                redis.call('EXPIRE', index, ttl)
                seen = math.max(seen, tonumber(fields[i + 1]))
            end
        end
        redis.call('ZADD', KEYS[2], 0, uid)
        redis.call('HSET', KEYS[3], uid, ARGV[5])
        if seen > 0 then redis.call('HSET', KEYS[4], uid, seen) end
    end
end
return page[1]
LUA, 4, self::INDEX_READY, self::PENDING, self::VERSIONS, self::SEEN,
                self::INDEX_READY, $cursor, time(), self::TTL, bin2hex(random_bytes(16)));
        } while ($cursor !== '0');
        Redis::set(self::INDEX_READY, '1');
    }

    public function removeNodeDevices(int $nodeId, int $userId): void
    {
        $accounts = $this->resolveAccounts($nodeId, [$userId => []]);
        $this->persistAccounts($nodeId, array_fill_keys(array_keys($accounts), []), true);
    }

    public function clearAllNodeDevices(int $nodeId): array
    {
        $ids = array_map('intval', $this->nodeUserIds($nodeId));
        $this->persistAccounts($nodeId, array_fill_keys($ids, []), true);
        return $ids;
    }

    public function getDeviceCount(int $userId): int
    {
        return count($this->getUsersDevices([$userId])[$userId] ?? []);
    }

    public function getAliveList(Collection $users): array
    {
        return array_map('count', $this->getUsersDevices(ChildNodeRateService::accountIds($users)));
    }

    private function readUsers(array $userIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($userIds)), self::BATCH_SIZE) as $ids) {
            $rows = Redis::pipeline(function ($pipe) use ($ids) {
                foreach ($ids as $uid) $pipe->hgetall(self::PREFIX . $uid);
            });
            foreach ($ids as $i => $uid) $result[$uid] = $rows[$i];
        }
        return $result;
    }

    public function getUsersDevices(array $userIds): array
    {
        $result = [];
        $cutoff = time() - self::TTL;
        foreach ($this->readUsers($userIds) as $uid => $fields) {
            $ips = [];
            foreach ($fields as $field => $stamp) {
                if ((int) $stamp > $cutoff) $ips[] = substr($field, strpos($field, ':') + 1);
            }
            if ($ips) $result[$uid] = array_values(array_unique($ips));
        }
        return $result;
    }

    private static function normalizeIP(string $ip): string
    {
        if (preg_match('/^\[(.+)\]:\d+$/', $ip, $m)) return $m[1];
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $ip, $m)) return $m[1];
        return $ip;
    }

    public function notifyUpdate(int $userId): void
    {
        Redis::eval(<<<'LUA'
redis.call('HSET', KEYS[2], ARGV[1], ARGV[2])
redis.call('ZADD', KEYS[1], 0, ARGV[1])
return 1
LUA, 2, self::PENDING, self::VERSIONS, $userId, bin2hex(random_bytes(16)));
        $this->flushUsers([$userId]);
    }

    /** Pending entries survive SQL errors/process exits; expiry deadlines also use this queue. */
    public function flushPending(int $maxBatches = 20): int
    {
        $this->ensureIndex();
        $total = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $ids = Redis::zrangebyscore(self::PENDING, '-inf', time(), ['limit' => [0, self::BATCH_SIZE]]);
            if (!$ids) break;
            $this->flushUsers($ids);
            $total += count($ids);
        }
        return $total;
    }

    private function flushUsers(array $userIds): void
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($userIds, SORT_NUMERIC);
        foreach (array_chunk($userIds, self::BATCH_SIZE) as $ids) {
            $model = new User();
            $db = $model->getConnection();
            // Lock before reading Redis, so concurrent flushers cannot persist older snapshots last.
            $rows = $db->transaction(function () use ($db, $model, $ids) {
                $db->table($model->getTable())->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
                $keys = [self::VERSIONS, self::SEEN];
                foreach ($ids as $uid) $keys[] = self::PREFIX . $uid;
                $rows = Redis::eval(self::SNAPSHOT_SCRIPT, count($keys), ...array_merge($keys, [time(), self::TTL], $ids));
                $counts = $seen = [];
                foreach ($rows as [$uid, $count, $due, $version, $lastSeen]) {
                    $counts[] = 'WHEN ' . (int) $uid . ' THEN ' . (int) $count;
                    if ($lastSeen !== '') {
                        $seen[] = 'WHEN ' . (int) $uid . " THEN '" . date('Y-m-d H:i:s', (int) $lastSeen) . "'";
                    }
                }
                if ($counts) {
                    $values = ['online_count' => $db->raw('CASE id ' . implode(' ', $counts) . ' ELSE online_count END')];
                    if ($seen) $values['last_online_at'] = $db->raw('CASE id ' . implode(' ', $seen) . ' ELSE last_online_at END');
                    $db->table($model->getTable())->whereIn('id', $ids)->update($values);
                }
                return $rows;
            });
            Redis::eval(self::ACK_SCRIPT, 3, self::PENDING, self::VERSIONS, self::SEEN, json_encode($rows, JSON_THROW_ON_ERROR));
        }
    }
}
