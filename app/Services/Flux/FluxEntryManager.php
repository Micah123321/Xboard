<?php

namespace App\Services\Flux;

use App\Models\Server;
use App\Services\Nya\NyaEntrySyncSettings;
use App\Services\ServerEntryPointService;
use App\Services\ServerTcpCheckService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class FluxEntryManager
{
    private const GROUPS = 'v2_flux_entry_groups';
    private const BINDINGS = 'v2_flux_entry_bindings';
    private const BATCHES = 'v2_flux_entry_batches';
    private const LOCK = 'flux-entry-manager';
    private const TOKEN_TTL = 300;

    public function state(): array
    {
        return DB::transaction(function (): array {
            $groups = DB::table(self::GROUPS)->where('active', true)->orderBy('id')->get();
            $bindings = DB::table(self::BINDINGS)->orderBy('server_id')->get()->groupBy('group_id');
            return [
                'groups' => $groups->map(fn ($group): array => [
                    'id' => (int) $group->id, 'name' => $group->name, 'tunnel_id' => (int) $group->tunnel_id,
                    'bindings' => ($bindings[$group->id] ?? collect())->map(fn ($binding): array => [
                        'server_id' => (int) $binding->server_id, 'forward_id' => (int) $binding->forward_id,
                    ])->values()->all(),
                ])->all(),
                'history' => DB::table(self::BATCHES)->orderByDesc('id')->limit(100)->get(['id', 'group_id', 'created_at', 'rolled_back'])
                    ->map(fn ($batch): array => [
                        'id' => (int) $batch->id, 'group_id' => (int) $batch->group_id,
                        'created_at' => (int) $batch->created_at, 'rolled_back' => (bool) $batch->rolled_back,
                    ])->all(),
            ];
        });
    }

    public function bind(array $values, array $rules): array
    {
        $name = $values['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 100) {
            throw new RuntimeException('FLUX_INVALID_GROUP_NAME');
        }
        $tunnelId = $this->positiveId($values['tunnel_id'] ?? null);
        $bindings = $values['bindings'] ?? null;
        if (!is_array($bindings) || !array_is_list($bindings) || !$bindings) {
            throw new RuntimeException('FLUX_EMPTY_BINDINGS');
        }
        $seenServers = $seenRules = [];
        foreach ($bindings as &$binding) {
            if (!is_array($binding)) {
                throw new RuntimeException('FLUX_INVALID_BINDING');
            }
            $serverId = $this->positiveId($binding['server_id'] ?? null);
            $forwardId = $this->positiveId($binding['forward_id'] ?? null);
            if (isset($seenServers[$serverId]) || isset($seenRules[$forwardId])) {
                throw new RuntimeException('FLUX_DUPLICATE_BINDING');
            }
            $seenServers[$serverId] = $seenRules[$forwardId] = true;
            $binding = ['server_id' => $serverId, 'forward_id' => $forwardId];
        }
        unset($binding);
        usort($bindings, fn ($a, $b) => $a['server_id'] <=> $b['server_id']);
        return $this->atomic(function () use ($name, $tunnelId, $bindings, $rules): array {
            $servers = $this->servers($bindings);
            $nyaIds = $this->nyaIds();
            foreach ($bindings as $binding) {
                $server = $servers[$binding['server_id']];
                $this->validateServer($server, $nyaIds);
                if (DB::table(self::BINDINGS)->where('server_id', $server->id)->exists()) {
                    throw new RuntimeException('FLUX_SERVER_ALREADY_BOUND');
                }
                $this->rule($binding['forward_id'], $tunnelId, $server, $rules);
            }
            $id = DB::table(self::GROUPS)->insertGetId([
                'name' => trim($name), 'tunnel_id' => $tunnelId, 'revision' => 1,
                'source_key' => app(FluxClient::class)->sourceKey(),
                'active' => true, 'created_at' => time(),
            ]);
            DB::table(self::BINDINGS)->insert(array_map(fn ($binding) => $binding + ['group_id' => $id], $bindings));
            return ['id' => (int) $id, 'name' => trim($name), 'tunnel_id' => $tunnelId, 'bindings' => $bindings];
        });
    }

    public function unbind(int $groupId): array
    {
        return $this->atomic(function () use ($groupId): array {
            $group = $this->group($groupId);
            $bindings = $this->bindings($groupId);
            // Serialize releasing ownership with NYA's server-row transaction.
            Server::whereIn('id', array_column($bindings, 'server_id'))->orderBy('id')->lockForUpdate()->get();
            DB::table(self::BINDINGS)->where('group_id', $groupId)->delete();
            DB::table(self::GROUPS)->where('id', $groupId)->update([
                'active' => false, 'revision' => (int) $group->revision + 1,
            ]);
            return ['id' => $groupId, 'unbound' => true];
        });
    }

    public function preview(int $groupId, array $policy, array $rules): array
    {
        return $this->atomic(function () use ($groupId, $policy, $rules): array {
            $plan = $this->plan($groupId, $policy, $rules);
            return [
                'rows' => $plan['rows'], 'conflicts' => $plan['conflicts'],
                'token' => $plan['conflicts'] ? '' : Crypt::encryptString($this->json([
                    'group_id' => $groupId, 'expires_at' => time() + self::TOKEN_TTL,
                    'fingerprint' => $plan['fingerprint'],
                ])),
            ];
        });
    }

    public function publish(int $groupId, array $policy, array $rules, string $token): array
    {
        try {
            $claim = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('FLUX_INVALID_PREVIEW_TOKEN');
        }
        if (!is_array($claim) || ($claim['group_id'] ?? null) !== $groupId
            || !is_int($claim['expires_at'] ?? null) || $claim['expires_at'] <= time()
            || !is_string($claim['fingerprint'] ?? null)) {
            throw new RuntimeException('FLUX_EXPIRED_PREVIEW_TOKEN');
        }
        return $this->atomic(function () use ($groupId, $policy, $rules, $claim): array {
            $plan = $this->plan($groupId, $policy, $rules);
            if ($plan['conflicts']) {
                throw new RuntimeException(implode('; ', $plan['conflicts']));
            }
            if (!hash_equals($claim['fingerprint'], $plan['fingerprint'])) {
                throw new RuntimeException('FLUX_STALE_PREVIEW');
            }
            $this->apply($plan['rows'], $plan['servers'], 'after');
            if ($claim['expires_at'] <= time()) {
                throw new RuntimeException('FLUX_EXPIRED_PREVIEW_TOKEN');
            }
            $revision = (int) $plan['group']->revision + 1;
            DB::table(self::GROUPS)->where('id', $groupId)->update(['revision' => $revision]);
            $id = DB::table(self::BATCHES)->insertGetId([
                'group_id' => $groupId, 'revision' => $revision,
                'snapshot' => $this->json(['bindings' => $plan['bindings'], 'rows' => $plan['rows']]),
                'created_at' => time(), 'rolled_back' => false,
            ]);
            return ['id' => (int) $id, 'group_id' => $groupId, 'rows' => $plan['rows']];
        });
    }

    public function rollback(int $batchId): array
    {
        return $this->atomic(function () use ($batchId): array {
            $batch = DB::table(self::BATCHES)->where('id', $batchId)->first();
            if (!$batch || $batch->rolled_back) {
                throw new RuntimeException('FLUX_BATCH_NOT_AVAILABLE');
            }
            $group = $this->group((int) $batch->group_id);
            if ((int) $group->revision !== (int) $batch->revision
                || (int) DB::table(self::BATCHES)->where('group_id', $group->id)->max('id') !== $batchId) {
                throw new RuntimeException('FLUX_BATCH_NOT_LATEST');
            }
            $snapshot = json_decode($batch->snapshot, true, 512, JSON_THROW_ON_ERROR);
            $bindings = $this->bindings((int) $group->id);
            if ($this->json($bindings) !== $this->json($snapshot['bindings'])) {
                throw new RuntimeException('FLUX_BINDINGS_CHANGED');
            }
            $servers = $this->servers($bindings);
            $nyaIds = $this->nyaIds();
            foreach ($snapshot['rows'] as $row) {
                $server = $servers[$row['server_id']] ?? null;
                if (!$server || $this->json($this->configuration($server)) !== $this->json($row['after'])
                    || !ServerEntryPointService::validPort($server->port) || (int) $server->port !== $row['port']) {
                    throw new RuntimeException('FLUX_ROLLBACK_CONFLICT');
                }
                $this->validateServer($server, $nyaIds);
                $this->validateConfiguration($row['before'], $row['port']);
            }
            $this->apply($snapshot['rows'], $servers, 'before');
            DB::table(self::BATCHES)->where('id', $batchId)->update(['rolled_back' => true]);
            DB::table(self::GROUPS)->where('id', $group->id)->update(['revision' => (int) $group->revision + 1]);
            return ['id' => $batchId, 'group_id' => (int) $group->id, 'rolled_back' => true];
        });
    }

    private function plan(int $groupId, array $policy, array $rules): array
    {
        $group = $this->group($groupId);
        if (!hash_equals($group->source_key, app(FluxClient::class)->sourceKey())) {
            throw new RuntimeException('FLUX_SOURCE_CHANGED');
        }
        $bindings = $this->bindings($groupId);
        $servers = $this->servers($bindings);
        $rows = $conflicts = $sources = $nodeStates = [];
        $changed = false;
        $nyaIds = $this->nyaIds();
        try {
            $policy = $this->policy($policy);
        } catch (RuntimeException $error) {
            return compact('group', 'bindings', 'servers', 'rows') + [
                'conflicts' => [$error->getMessage()], 'fingerprint' => '',
            ];
        }
        foreach ($bindings as $binding) {
            $server = $servers[$binding['server_id']];
            try {
                $this->validateServer($server, $nyaIds);
                $source = $this->rule($binding['forward_id'], (int) $group->tunnel_id, $server, $rules);
                foreach (array_merge([$policy['primary']], $policy['extras']) as $host) {
                    if (!in_array($host, $source['hosts'], true)) {
                        throw new RuntimeException('FLUX_ADDRESS_NOT_IN_RULE');
                    }
                }
                $before = $this->configuration($server);
                $this->validateConfiguration($before, (int) $server->port);
                $after = [
                    'host' => $policy['primary'],
                    'entry_points_enabled' => (bool) $policy['extras'] && ($policy['mode'] === 'random'
                        || ($policy['mode'] === 'preserve' && $before['entry_points_enabled'])),
                    'entry_points' => $policy['extras']
                        ? array_map(fn ($host) => ['host' => $host, 'port' => (int) $server->port], $policy['extras'])
                        : ($before['entry_points'] === null ? null : []),
                ];
                $changed = $changed || $this->json($before) !== $this->json($after);
                $rows[] = ['server_id' => (int) $server->id, 'name' => $server->name,
                    'before' => $before, 'after' => $after, 'port' => (int) $server->port];
                $sources[] = $source;
                $nodeStates[] = $this->nodeState($server);
            } catch (RuntimeException $error) {
                $conflicts[] = 'Server ' . $server->id . ': ' . $error->getMessage();
            }
        }
        if (!$changed && !$conflicts) {
            $conflicts[] = 'FLUX_NO_CHANGES';
        }
        $fingerprint = hash('sha256', $this->json([
            (array) $group, $bindings, $policy, $sources, $nodeStates, $rows,
        ]));
        return compact('group', 'bindings', 'servers', 'rows', 'conflicts', 'fingerprint');
    }

    private function apply(array $rows, array $servers, string $direction): void
    {
        $proposed = [];
        $started = microtime(true);
        foreach ($rows as $row) {
            $server = clone $servers[$row['server_id']];
            foreach ($row[$direction] as $field => $value) {
                $server->{$field} = $value;
            }
            // Preflight every node before saving any node; never touch heartbeat state.
            if ($server->enabled && $server->tcp_check_enabled && (int) $server->parent_id > 0
                && !app(ServerTcpCheckService::class)->primeEntryHealth($server)) {
                throw new RuntimeException('FLUX_ENTRY_HEALTH_FAILED: ' . $server->id);
            }
            $proposed[] = $server;
        }
        foreach ($proposed as $server) {
            if (microtime(true) - $started >= ServerEntryPointService::HEALTH_TTL_SECONDS - 10) {
                throw new RuntimeException('FLUX_ENTRY_HEALTH_EXPIRED');
            }
            if (!$server->save()) {
                throw new RuntimeException('FLUX_SAVE_FAILED');
            }
        }
        if (microtime(true) - $started >= ServerEntryPointService::HEALTH_TTL_SECONDS - 10) {
            throw new RuntimeException('FLUX_ENTRY_HEALTH_EXPIRED');
        }
    }

    private function atomic(callable $callback): array
    {
        $lock = Cache::lock(self::LOCK, 300);
        if (!$lock->get()) {
            throw new RuntimeException('FLUX_BUSY');
        }
        $started = microtime(true);
        try {
            return DB::transaction(function () use ($callback, $started): array {
                $result = $callback();
                if (microtime(true) - $started >= 120) {
                    throw new RuntimeException('FLUX_OPERATION_EXPIRED');
                }
                return $result;
            });
        } finally {
            $lock->release();
        }
    }

    private function group(int $groupId): object
    {
        $group = DB::table(self::GROUPS)->where('id', $groupId)->where('active', true)->lockForUpdate()->first();
        if (!$group) {
            throw new RuntimeException('FLUX_GROUP_NOT_FOUND');
        }
        return $group;
    }

    private function bindings(int $groupId): array
    {
        // The group row serializes binding changes; NYA takes node locks before binding locks.
        $bindings = DB::table(self::BINDINGS)->where('group_id', $groupId)->orderBy('server_id')->get()
            ->map(fn ($binding): array => ['server_id' => (int) $binding->server_id, 'forward_id' => (int) $binding->forward_id])->all();
        if (!$bindings) {
            throw new RuntimeException('FLUX_EMPTY_BINDINGS');
        }
        return $bindings;
    }

    private function servers(array $bindings): array
    {
        $ids = array_column($bindings, 'server_id');
        $parents = Server::whereIn('id', $ids)->pluck('parent_id', 'id')->all();
        $lockIds = array_values(array_unique(array_merge($ids, array_filter(array_values($parents)))));
        $locked = Server::whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $servers = [];
        foreach ($ids as $id) {
            $server = $locked[$id] ?? null;
            if (!$server) {
                throw new RuntimeException('FLUX_SERVER_NOT_FOUND');
            }
            if ((int) $server->parent_id !== (int) ($parents[$id] ?? 0)) {
                throw new RuntimeException('FLUX_PARENT_CHANGED');
            }
            $server->setRelation('parent', $locked[$server->parent_id] ?? null);
            $servers[$id] = $server;
        }
        return $servers;
    }

    private function nyaIds(): array
    {
        return array_map('intval', app(NyaEntrySyncSettings::class)->runtime()['server_ids'] ?? []);
    }

    private function validateServer(Server $server, array $nyaIds): void
    {
        if (in_array((int) $server->id, $nyaIds, true)) {
            throw new RuntimeException('FLUX_NYA_SERVER_CONFLICT');
        }
        if ((int) $server->parent_id <= 0 || !$server->parent || Server::where('parent_id', $server->id)->exists()) {
            throw new RuntimeException('FLUX_PARENT_SERVER');
        }
        if (!$server->enabled) {
            throw new RuntimeException('FLUX_SERVER_DISABLED');
        }
        if (!ServerEntryPointService::validPort($server->port)) {
            throw new RuntimeException('FLUX_INVALID_SERVER_PORT');
        }
    }

    private function rule(int $id, int $tunnelId, Server $server, array $rules): array
    {
        $matches = array_values(array_filter($rules, fn ($rule) => is_array($rule) && (string) ($rule['id'] ?? '') === (string) $id));
        if (count($matches) !== 1) {
            throw new RuntimeException('FLUX_RULE_MISSING_OR_DUPLICATE');
        }
        $rule = $matches[0];
        if ((string) ($rule['tunnel_id'] ?? '') !== (string) $tunnelId) {
            throw new RuntimeException('FLUX_RULE_TUNNEL_MISMATCH');
        }
        if (!in_array($rule['status'] ?? null, [1, '1'], true)) {
            throw new RuntimeException('FLUX_RULE_DISABLED');
        }
        if (!ServerEntryPointService::validPort($rule['port'] ?? null) || (int) $rule['port'] !== (int) $server->port) {
            throw new RuntimeException('FLUX_RULE_PORT_MISMATCH');
        }
        $hosts = $rule['hosts'] ?? null;
        if (!is_array($hosts) || !array_is_list($hosts) || !$hosts) {
            throw new RuntimeException('FLUX_RULE_ADDRESS_MISSING');
        }
        $normalized = [];
        foreach ($hosts as $host) {
            $host = $this->host($host);
            if (in_array($host, $normalized, true)) {
                throw new RuntimeException('FLUX_RULE_ADDRESS_DUPLICATE');
            }
            $normalized[] = $host;
        }
        sort($normalized, SORT_STRING);
        return ['id' => $id, 'name' => $rule['name'] ?? '', 'tunnel_id' => $tunnelId,
            'tunnel_name' => $rule['tunnel_name'] ?? '', 'port' => (int) $rule['port'], 'hosts' => $normalized, 'status' => 1];
    }

    private function policy(array $policy): array
    {
        $primary = $this->host($policy['primary'] ?? null);
        $extras = $policy['extras'] ?? null;
        $mode = $policy['mode'] ?? null;
        if (!is_array($extras) || !array_is_list($extras) || count($extras) > ServerEntryPointService::MAX_EXTRA_ENTRIES
            || !in_array($mode, ['preserve', 'only', 'random'], true)) {
            throw new RuntimeException('FLUX_INVALID_POLICY');
        }
        $normalized = [];
        foreach ($extras as $host) {
            $host = $this->host($host);
            if ($host === $primary || in_array($host, $normalized, true)) {
                throw new RuntimeException('FLUX_DUPLICATE_ENTRY');
            }
            $normalized[] = $host;
        }
        return ['primary' => $primary, 'extras' => $normalized, 'mode' => $mode];
    }

    private function validateConfiguration(array $configuration, int $port): void
    {
        $primary = $this->host($configuration['host']);
        $extras = $configuration['entry_points'];
        if ($extras !== null && (!is_array($extras) || !array_is_list($extras)
            || count($extras) > ServerEntryPointService::MAX_EXTRA_ENTRIES)) {
            throw new RuntimeException('FLUX_INVALID_EXISTING_ENTRIES');
        }
        $seen = [$this->json([$primary, $port]) => true];
        foreach ($extras ?? [] as $entry) {
            if (!is_array($entry) || !ServerEntryPointService::validPort($entry['port'] ?? null)) {
                throw new RuntimeException('FLUX_INVALID_EXISTING_ENTRY');
            }
            $host = $this->host($entry['host'] ?? null);
            $key = $this->json([$host, (int) $entry['port']]);
            if (isset($seen[$key])) {
                throw new RuntimeException('FLUX_DUPLICATE_EXISTING_ENTRY');
            }
            $seen[$key] = true;
        }
    }

    private function configuration(Server $server): array
    {
        return ['host' => (string) $server->host, 'entry_points_enabled' => (bool) $server->entry_points_enabled,
            'entry_points' => $server->entry_points];
    }

    private function nodeState(Server $server): array
    {
        $fields = ['id', 'name', 'type', 'parent_id', 'host', 'port', 'server_port', 'enabled',
            'tcp_check_enabled', 'entry_points_enabled', 'entry_points', 'protocol_settings', 'created_at'];
        $state = [];
        foreach ($fields as $field) {
            $state[$field] = $server->{$field};
        }
        $parent = $server->parent;
        $state['parent'] = $parent ? [$parent->id, $parent->type, $parent->protocol_settings, $parent->created_at] : null;
        return $state;
    }

    private function host(mixed $host): string
    {
        if (!is_string($host) || !ServerEntryPointService::validHost($host)) {
            throw new RuntimeException('FLUX_INVALID_ADDRESS');
        }
        return ServerEntryPointService::normalizeHost($host);
    }

    private function positiveId(mixed $id): int
    {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
            || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new RuntimeException('FLUX_INVALID_ID');
        }
        return (int) $id;
    }

    private function json(mixed $value): string
    {
        // JSON columns may reorder object keys; list ordering remains significant.
        $canonical = function (mixed $item) use (&$canonical): mixed {
            if (!is_array($item)) {
                return $item;
            }
            if (!array_is_list($item)) {
                ksort($item);
            }
            return array_map($canonical, $item);
        };
        return json_encode($canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
