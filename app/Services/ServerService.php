<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerRoute;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;

class ServerService
{

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        $query = Server::orderBy('sort', 'ASC');

        return $query->get()->append([
            'last_check_at',
            'last_push_at',
            'online',
            'is_online',
            'available_status',
            'cache_key',
            'load_status',
            'metrics',
            'online_conn'
        ]);
    }

    /**
     * 获取机器下所有已启用节点
     */
    public static function getMachineNodes(ServerMachine $machine): Collection
    {
        $servers = Server::where('machine_id', $machine->id)
            ->where('child_rate_enabled', false)
            ->where('enabled', true)
            ->orderBy('sort', 'ASC')
            ->get();

        return app(ServerBandwidthService::class)->filterAvailable($servers);
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        $servers = Server::whereGroupId($user->group_id)
            ->with('subscriptionLabel')
            ->forPlan($user->plan_id)
            ->where('show', true)
            ->where(function ($query) {
                $query->whereNull('transfer_enable')
                    ->orWhere('transfer_enable', 0)
                    ->orWhereRaw('u + d < transfer_enable');
            })
            ->orderBy('sort', 'ASC')
            ->get()
            ->append(['last_check_at', 'last_push_at', 'online', 'is_online', 'available_status', 'cache_key', 'server_key'])
            ->filter(fn (Server $server) => $server->available_status !== Server::STATUS_OFFLINE)
            ->values();

        $servers = app(ServerBandwidthService::class)->filterAvailable($servers);
        $trafficLimitService = app(ServerTrafficLimitService::class);
        $limitedServers = $servers->filter(fn (Server $server) =>
            (bool) $server->traffic_limit_enabled && (int) $server->transfer_enable > 0);
        $snapshots = $limitedServers->isEmpty() ? [] : $trafficLimitService->buildSnapshotsForServers($limitedServers);
        $servers = $servers
            ->filter(function (Server $server) use ($snapshots) {
                if (!(bool) $server->traffic_limit_enabled || (int) $server->transfer_enable <= 0) {
                    return true;
                }

                if ($server->traffic_limit_status === Server::TRAFFIC_LIMIT_STATUS_SUSPENDED) {
                    return false;
                }

                return !($snapshots[(int) $server->id]['suspended'] ?? false);
            })
            ->values();

        $entries = app(ServerEntryPointService::class);
        $servers = collect($servers)->map(function ($server) use ($user, $entries) {
            $entry = $entries->selectForSubscription($server);
            if ($entry === null) {
                return null;
            }
            // Only mutate this response, leaving persisted endpoints and node listeners intact.
            $server = clone $server;
            $server->host = $entry['host'];
            $server->port = $entry['port'];
            $server->makeHidden(['entry_points_enabled', 'entry_points']);
            // 判断动态端口
            if (str_contains($server->port, '-')) {
                $port = $server->port;
                $server->port = (int) Helper::randomPort($port);
                $server->ports = $port;
            } else {
                $server->port = (int) $server->port;
            }
            $server->password = $server->generateServerPassword($user);
            $server->rate = $server->getCurrentRate();
            return $server;
        })->filter()->values()->toArray();

        return $servers;
    }

    public static function formatSubscriptionServerNames(array $servers): array
    {
        return array_map(static function (array $server): array {
            $label = $server['subscription_label'] ?? null;
            $labelId = array_key_exists('subscription_label_id', $server) ? $server['subscription_label_id'] : ($label['id'] ?? null);
            if (!$labelId || !is_array($label) || (int) $labelId !== (int) ($label['id'] ?? 0)) {
                return $server;
            }
            $labelName = preg_replace('/\s+/u', ' ', trim((string) ($label['name'] ?? '')));
            if ($labelName === '' || $labelName === null) {
                return $server;
            }
            $name = (string) ($server['name'] ?? '');
            $rate = '';
            if (preg_match('/^(\s*(?:\d+(?:\.\d+)?|\.\d+)\s*x\s*)(.*)$/is', $name, $matches)) {
                $rate = rtrim($matches[1]) . ' ';
                $name = $matches[2];
            }
            // Keep an existing matching annotation, including full-width parentheses, without duplicating it.
            if (!str_starts_with(ltrim($name), '(' . $labelName . ')')
                && !str_starts_with(ltrim($name), '（' . $labelName . '）')) {
                $server['name'] = $rate . '(' . $labelName . ') ' . $name;
            }
            return $server;
        }, self::addRateToServerNames($servers));
    }

    public static function addRateToServerNames(array $servers): array
    {
        return array_map(static function (array $server): array {
            $name = (string) ($server['name'] ?? '');
            $rate = $server['rate'] ?? null;
            if (preg_match('/^\s*(?:\d+(?:\.\d+)?|\.\d+)\s*x/i', $name)
                || !is_numeric($rate) || !is_finite((float) $rate) || (float) $rate < 0) {
                return $server;
            }

            $server['name'] = (string) (float) $rate . 'x ' . $name;
            return $server;
        }, $servers);
    }

    /**
     * 根据权限组获取可用的用户列表
     * @param array $groupIds
     * @return Collection
     */
    public static function getAvailableUsers(Server $node, bool $includeChildIdentities = true, ?int &$expiresAt = null)
    {
        $groupIds = $node->group_ids ?? [];
        if (empty($groupIds)) {
            return $includeChildIdentities ? ChildNodeRateService::appendUsers($node, collect(), $expiresAt) : collect();
        }
        $planIds = $node->effectivePlanIds();
        $users = User::on($node->getConnectionName())->toBase()->useWritePdo()
            ->whereIn('group_id', $groupIds)
            ->when($planIds !== null, fn ($query) => $query->whereIn('plan_id', $planIds))
            ->whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>=', now()->timestamp)
                    ->orWhere('expired_at', NULL);
            })
            ->where('banned', 0)
            ->select([
                'id',
                'uuid',
                'speed_limit',
                'device_limit',
                'expired_at'
            ])
            ->get();
        foreach ($users as $user) {
            if ($expiresAt !== null && $user->expired_at !== null) {
                // Existing authorization includes the expiration second itself.
                $expiresAt = min($expiresAt, (int) $user->expired_at + 1);
            }
            unset($user->expired_at);
        }
        $users = HookManager::filter('server.users.get', $users, $node);
        if ($node->type === Server::TYPE_SNELL) {
            return collect($users)->map(fn ($user) => [
                'id' => data_get($user, 'id'),
                'uuid' => data_get($user, 'uuid'),
                'speed_limit' => data_get($user, 'speed_limit') ?? 0,
                'device_limit' => data_get($user, 'device_limit') ?? 0,
            ]);
        }
        return $includeChildIdentities ? ChildNodeRateService::appendUsers($node, collect($users), $expiresAt) : collect($users);
    }

    // 获取路由规则
    public static function getRoutes(array $routeIds)
    {
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])->whereIn('id', $routeIds)->get();
        return $routes;
    }

    /**
     * 处理节点流量数据汇报
     */
    public static function processTraffic(Server $node, array $traffic, ?string $reportId = null, ?int $receivedAt = null): void
    {
        $receivedAt ??= time();
        $data = \App\Jobs\TrafficBillingJob::normalize($traffic);
        if (ChildNodeRateService::hasIdentities($data)) {
            $split = app(ChildNodeTrafficService::class)->processTraffic($node, $data, $reportId, $receivedAt);
            $accounts = array_unique(array_column($split['mapping'], 'user_id'));
            foreach ($split['traffic'] as $nodeId => $users) {
                $type = strtoupper($split['nodes'][$nodeId]->type);
                $count = $nodeId === (int) $node->id ? count($accounts) : count($users);
                Cache::put(CacheKey::get("SERVER_{$type}_ONLINE_USER", $nodeId), $count, 3600);
                Cache::put(CacheKey::get("SERVER_{$type}_LAST_PUSH_AT", $nodeId), time(), 3600);
            }
            return;
        }

        if (empty($data)) {
            return;
        }

        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        Cache::put(CacheKey::get("SERVER_{$nodeType}_ONLINE_USER", $nodeId), count($data), 3600);
        Cache::put(CacheKey::get("SERVER_{$nodeType}_LAST_PUSH_AT", $nodeId), time(), 3600);

        (new UserService())->trafficFetch($node, $node->type, $data, $reportId, $receivedAt);
    }

    /**
     * 处理节点在线设备汇报
     */
    public static function processAlive(int $nodeId, array $alive): void
    {
        app(DeviceStateService::class)->setNodeDevices(
            $nodeId,
            array_map(static fn ($ips) => (array) $ips, $alive)
        );
    }

    /**
     * 处理节点连接数汇报
     */
    public static function processOnline(Server $node, array $online): void
    {
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        $nodeType = $node->type;
        $nodeId = $node->id;

        foreach ($online as $uid => $conn) {
            $cacheKey = CacheKey::get("USER_ONLINE_CONN_{$nodeType}_{$nodeId}", $uid);
            Cache::put($cacheKey, (int) $conn, $cacheTime);
        }
    }

    /**
     * 处理节点负载状态汇报
     */
    public static function processStatus(Server $node, array $status): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        $statusData = [
            'cpu' => (float) ($status['cpu'] ?? 0),
            'mem' => [
                'total' => (int) ($status['mem']['total'] ?? 0),
                'used' => (int) ($status['mem']['used'] ?? 0),
            ],
            'swap' => [
                'total' => (int) ($status['swap']['total'] ?? 0),
                'used' => (int) ($status['swap']['used'] ?? 0),
            ],
            'disk' => [
                'total' => (int) ($status['disk']['total'] ?? 0),
                'used' => (int) ($status['disk']['used'] ?? 0),
            ],
            'updated_at' => now()->timestamp,
            'kernel_status' => $status['kernel_status'] ?? null,
        ];

        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        cache([
            CacheKey::get("SERVER_{$nodeType}_LOAD_STATUS", $nodeId) => $statusData,
            CacheKey::get("SERVER_{$nodeType}_LAST_LOAD_AT", $nodeId) => now()->timestamp,
        ], $cacheTime);
    }

    /**
     * 标记节点心跳
     */
    public static function touchNode(Server $node): void
    {
        Cache::put(
            CacheKey::get('SERVER_' . strtoupper($node->type) . '_LAST_CHECK_AT', $node->id),
            time(),
            3600
        );

        if ((bool) $node->auto_online) {
            app(ServerAutoOnlineService::class)->syncServer($node);
        }
    }

    /**
     * Update node metrics and load status
     */
    public static function updateMetrics(Server $node, array $metrics): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);

        $metricsData = [
            'uptime' => (int) ($metrics['uptime'] ?? 0),
            'goroutines' => (int) ($metrics['goroutines'] ?? 0),
            'active_connections' => (int) ($metrics['active_connections'] ?? 0),
            'total_connections' => (int) ($metrics['total_connections'] ?? 0),
            'total_users' => (int) ($metrics['total_users'] ?? 0),
            'active_users' => (int) ($metrics['active_users'] ?? 0),
            'inbound_speed' => (int) ($metrics['inbound_speed'] ?? 0),
            'outbound_speed' => (int) ($metrics['outbound_speed'] ?? 0),
            'cpu_per_core' => $metrics['cpu_per_core'] ?? [],
            'load' => $metrics['load'] ?? [],
            'speed_limiter' => $metrics['speed_limiter'] ?? [],
            'gc' => $metrics['gc'] ?? [],
            'api' => $metrics['api'] ?? [],
            'ws' => $metrics['ws'] ?? [],
            'limits' => $metrics['limits'] ?? [],
            'traffic_limit' => $metrics['traffic_limit'] ?? null,
            'updated_at' => now()->timestamp,
            'kernel_status' => (bool) ($metrics['kernel_status'] ?? false),
        ];

        if (isset($metrics['traffic_limit']) && is_array($metrics['traffic_limit'])) {
            $metricsData['traffic_limit'] = app(ServerTrafficLimitService::class)
                ->applyRuntimeMetrics($node, $metrics['traffic_limit']);
        }

        Cache::put(
            CacheKey::get('SERVER_' . $nodeType . '_METRICS', $nodeId),
            $metricsData,
            $cacheTime
        );
    }

    public static function buildNodeConfig(Server $node): array
    {
        $nodeType = $node->type;
        $protocolSettings = $node->protocol_settings;
        $serverPort = $node->server_port;
        $host = $node->host;

        if ($nodeType === Server::TYPE_SNELL) {
            return [
                'protocol' => Server::TYPE_SNELL,
                'listen_ip' => '0.0.0.0',
                'server_port' => (int) $serverPort,
                'version' => 4,
                'obfs' => $protocolSettings['obfs'],
                // HTTP Host is a client header, not a server-side match condition.
                'obfs_host' => '',
                'udp' => false,
                'traffic_limit' => app(ServerTrafficLimitService::class)->buildNodeConfig($node),
            ];
        }

        $baseConfig = [
            'protocol' => $nodeType,
            'listen_ip' => '0.0.0.0',
            'server_port' => (int) $serverPort,
            'network' => data_get($protocolSettings, 'network'),
            'networkSettings' => data_get($protocolSettings, 'network_settings') ?: null,
        ];

        $response = match ($nodeType) {
            'shadowsocks' => [
                ...$baseConfig,
                'cipher' => $protocolSettings['cipher'],
                'plugin' => $protocolSettings['plugin'],
                'plugin_opts' => $protocolSettings['plugin_opts'],
                'server_key' => match ($protocolSettings['cipher']) {
                        '2022-blake3-aes-128-gcm' => Helper::getServerKey($node->created_at, 16),
                        '2022-blake3-aes-256-gcm' => Helper::getServerKey($node->created_at, 32),
                        default => null,
                    },
            ],
            'vmess' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'trojan' => [
                ...$baseConfig,
                'host' => $host,
                'server_name' => data_get($protocolSettings, 'tls_settings.server_name'),
                'multiplex' => data_get($protocolSettings, 'multiplex'),
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => match ((int) $protocolSettings['tls']) {
                        2 => $protocolSettings['reality_settings'],
                        default => $protocolSettings['tls_settings'],
                    },
            ],
            'vless' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'flow' => $protocolSettings['flow'],
                'decryption' => match (data_get($protocolSettings, 'encryption.enabled')) {
                    true => data_get($protocolSettings, 'encryption.decryption'),
                    default => null,
                },
                'tls_settings' => match ((int) $protocolSettings['tls']) {
                        2 => $protocolSettings['reality_settings'],
                        default => $protocolSettings['tls_settings'],
                    },
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'hysteria' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'version' => (int) $protocolSettings['version'],
                'host' => $host,
                'server_name' => $protocolSettings['tls']['server_name'],
                'tls_settings' => $protocolSettings['tls'],
                'up_mbps' => (int) $protocolSettings['bandwidth']['up'],
                'down_mbps' => (int) $protocolSettings['bandwidth']['down'],
                ...match ((int) $protocolSettings['version']) {
                        1 => ['obfs' => $protocolSettings['obfs']['password'] ?? null],
                        2 => [
                            'obfs' => $protocolSettings['obfs']['open'] ? $protocolSettings['obfs']['type'] : null,
                            'obfs-password' => $protocolSettings['obfs']['password'] ?? null,
                        ],
                        default => [],
                    },
            ],
            'tuic' => [
                ...$baseConfig,
                'version' => (int) $protocolSettings['version'],
                'server_port' => (int) $serverPort,
                'server_name' => $protocolSettings['tls']['server_name'],
                'congestion_control' => $protocolSettings['congestion_control'],
                'tls_settings' => array_merge((array) ($protocolSettings['tls'] ?? []), [
                    'alpn' => ($protocolSettings['alpn'] ?? null) ?: ['h3'],
                ]),
                'auth_timeout' => '3s',
                'zero_rtt_handshake' => false,
                'heartbeat' => '3s',
            ],
            'anytls' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'server_name' => $protocolSettings['tls']['server_name'],
                'tls_settings' => $protocolSettings['tls'],
                'padding_scheme' => $protocolSettings['padding_scheme'],
            ],
            'socks' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'tls_settings' => data_get($protocolSettings, 'tls_settings'),
            ],
            'naive' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
            ],
            'http' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
            ],
            'mieru' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'transport' => data_get($protocolSettings, 'transport', 'TCP'),
                'traffic_pattern' => $protocolSettings['traffic_pattern'],
            ],
            default => [],
        };

        if (!empty($node['route_ids'])) {
            $response['routes'] = self::getRoutes($node['route_ids']);
        }

        if (!empty($node['custom_outbounds'])) {
            $response['custom_outbounds'] = $node['custom_outbounds'];
        }

        if (!empty($node['custom_routes'])) {
            $response['custom_routes'] = $node['custom_routes'];
        }

        if (!empty($node['cert_config'])) {
            $certConfig = $node['cert_config'];
            // Normalize: accept both "mode" and "cert_mode" from the database
            if (isset($certConfig['mode']) && !isset($certConfig['cert_mode'])) {
                $certConfig['cert_mode'] = $certConfig['mode'];
                unset($certConfig['mode']);
            }
            if (data_get($certConfig, 'cert_mode') !== 'none') {
                $response['cert_config'] = $certConfig;
            }
        }

        $response['traffic_limit'] = app(ServerTrafficLimitService::class)->buildNodeConfig($node);
        $response['access_log'] = app(AccessTrafficService::class)->nodeConfig((int) $node->id);

        return $response;
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType = null): Server | null
    {
        $baseQuery = Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            });

        $serverIdValue = is_scalar($serverId) ? (string) $serverId : '';
        $isCanonicalInt = preg_match('/^(0|[1-9][0-9]*)$/', $serverIdValue) === 1;

        if ($isCanonicalInt) {
            $serverById = (clone $baseQuery)->whereKey((int) $serverIdValue)->first();
            if ($serverById) {
                return $serverById;
            }
        }

        return (clone $baseQuery)
            ->where('code', $serverIdValue)
            ->first();
    }
}
