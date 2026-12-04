<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\StatServer;
use App\Services\MachineTrafficService;
use App\Services\ServerAutoOnlineService;
use App\Services\ServerEntryPointService;
use App\Services\ServerGfwCheckService;
use App\Services\ServerParentVisibilityService;
use App\Services\ServerReconnectCooldownService;
use App\Services\ServerService;
use App\Services\ServerTcpCheckService;
use App\Services\ServerTrafficLimitService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageController extends Controller
{
    private const NODE_RUNTIME_FIELDS = [
        'last_check_at', 'last_push_at', 'online', 'is_online',
        'available_status', 'cache_key', 'load_status', 'metrics', 'online_conn',
    ];

    private const NODE_DB_SORT_COLUMNS = [
        'id' => 'id',
        'show' => 'show',
        'autoOnline' => 'auto_online',
        'name' => 'name',
    ];

    public function getNodes(Request $request)
    {
        $servers = ServerService::getAllServers()->load('subscriptionLabel');
        $this->attachMachineTraffic($servers);
        $trafficStats = $this->buildNodeTrafficStats($servers);
        $trafficLimitSnapshots = app(ServerTrafficLimitService::class)->buildSnapshotsForServers($servers);

        // Batch-load all groups across servers to avoid N+1 inside the map callback.
        $allGroupIds = $servers->pluck('group_ids')->flatten()->filter()->unique()->values();
        $groupMap = $allGroupIds->isNotEmpty()
            ? ServerGroup::whereIn('id', $allGroupIds)->get()->keyBy('id')
            : collect();

        // Batch-load all parent servers to avoid lazy-loading the parent relationship.
        $parentIds = $servers->pluck('parent_id')->filter()->unique()->values();
        $parentMap = $parentIds->isNotEmpty()
            ? Server::whereIn('id', $parentIds)->get()->keyBy('id')
            : collect();

        $servers = app(ServerGfwCheckService::class)->decorateServers($servers)->map(function ($item) use ($trafficStats, $trafficLimitSnapshots, $groupMap, $parentMap) {
            $item['groups'] = collect($item['group_ids'] ?? [])
                ->map(fn ($id) => $groupMap->get($id))
                ->filter()
                ->values();
            $item['parent'] = $parentMap->get($item['parent_id'])?->makeHidden('cert_config');
            $item['traffic_stats'] = $trafficStats[(int) $item['id']] ?? $this->emptyNodeTrafficStats();
            $item['traffic_limit_snapshot'] = $trafficLimitSnapshots[(int) $item['id']] ?? null;
            return $item;
        });
        $servers = app(\App\Services\ServerBandwidthService::class)->decorateServers($servers);
        return $this->success($servers);
    }

    /**
     * Paginated node list with server-side filtering and full decoration.
     *
     * Only the current page is fully decorated (traffic stats, limit snapshots,
     * gfw checks, groups, parent) — the main performance difference vs getNodes().
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getNodesPaginated(Request $request)
    {
        $params = $request->validate([
            'current' => 'nullable|integer|min:1',
            'page_size' => 'nullable|integer|min:1|max:200',
            'keyword' => 'nullable|string|max:100',
            'type' => 'nullable|string|max:20',
            'group_id' => 'nullable|integer',
            'subscription_label_id' => 'nullable|integer|min:0',
            'status' => 'nullable|in:online,offline',
            'visibility' => 'nullable|in:visible,hidden',
            'relation' => 'nullable|in:parent,child',
            'gfw' => 'nullable|in:normal,blocked,partial,failed,unchecked,checking,inherited',
            'sort_field' => 'nullable|in:id,show,gfw,autoOnline,name,address,online,rate,groups',
            'sort_direction' => 'nullable|in:top,bottom',
        ]);

        $current = (int) ($params['current'] ?? 1);
        $pageSize = (int) ($params['page_size'] ?? 20);
        $sortField = $params['sort_field'] ?? null;
        $sortDirection = $params['sort_direction'] ?? 'top';

        $query = Server::query();
        $this->applyNodeBaseFilters($query, $params);

        if ($this->needsInMemoryNodePagination($params)) {
            $servers = $query->with('parent')->get();
            $servers->append(self::NODE_RUNTIME_FIELDS);

            $gfwDecorated = !empty($params['gfw']);
            if ($gfwDecorated) {
                $servers = app(ServerGfwCheckService::class)->decorateServers($servers);
            }

            $groupsAttached = $sortField === 'groups';
            if ($groupsAttached) {
                $servers = $this->attachNodeGroups($servers);
            }

            $servers = $this->filterNodeCandidates($servers, $params);
            $servers = $this->sortNodeCandidates($servers, $sortField, $sortDirection);
            $total = $servers->count();
            $servers = $servers->slice(($current - 1) * $pageSize, $pageSize)->values();
            $servers = $this->decorateNodePage($servers, $gfwDecorated, $groupsAttached);

            return $this->paginatedNodeResponse($servers, $total, $current, $pageSize);
        }

        $this->applyNodeQuerySort($query, $sortField, $sortDirection);

        $total = (clone $query)->count();
        $servers = $query
            ->with('parent')
            ->skip(($current - 1) * $pageSize)
            ->take($pageSize)
            ->get();
        $servers = $this->decorateNodePage($servers);

        return $this->paginatedNodeResponse($servers, $total, $current, $pageSize);
    }

    /**
     * Lightweight node list without expensive decorations.
     *
     * Returns only basic fields for dialogs (parent-selection, route reference, etc.)
     * that need all nodes but don't need traffic stats, limit snapshots or gfw checks.
     */
    public function getAllNodes(Request $request)
    {
        return $this->success(
            Server::with('subscriptionLabel')->orderBy('sort', 'ASC')
                ->get(['id', 'name', 'type', 'host', 'port', 'server_port', 'entry_points_enabled', 'entry_points', 'parent_id', 'child_rate_enabled', 'group_ids', 'plan_restriction_enabled', 'allowed_plan_ids', 'subscription_label_id', 'route_ids', 'show', 'sort', 'auto_online', 'gfw_check_enabled', 'tcp_check_enabled', 'bandwidth_check_enabled', 'enabled', 'rate', 'machine_id'])
                ->toArray()
        );
    }

    private function applyNodeBaseFilters($query, array $params): void
    {
        $keyword = trim((string) ($params['keyword'] ?? ''));
        if ($keyword !== '') {
            $matchesKeyword = function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('host', 'like', "%{$keyword}%")
                    ->orWhere('type', 'like', "%{$keyword}%")
                    ->orWhere('port', 'like', "%{$keyword}%")
                    ->orWhere('server_port', 'like', "%{$keyword}%");

                if (ctype_digit($keyword)) {
                    $q->orWhere('id', (int) $keyword);
                }
            };

            $query->where(function ($q) use ($keyword, $matchesKeyword) {
                // Expand matches to their children before applying filters and pagination.
                $q->where($matchesKeyword)
                    ->orWhereIn('parent_id', Server::query()->select('id')->where($matchesKeyword));

                if (ctype_digit($keyword)) {
                    $q->orWhere('parent_id', (int) $keyword);
                }
            });
        }

        if (!empty($params['type'])) {
            $query->where('type', $params['type']);
        }
        if (!empty($params['group_id'])) {
            // Reuse the existing scope which handles the JSON string/int type mismatch.
            $query->whereGroupId($params['group_id']);
        }
        if (isset($params['subscription_label_id'])) {
            (int) $params['subscription_label_id'] === 0
                ? $query->whereNull('subscription_label_id')
                : $query->where('subscription_label_id', $params['subscription_label_id']);
        }
        if (!empty($params['visibility'])) {
            $query->where('show', $params['visibility'] === 'visible' ? 1 : 0);
        }
        if (!empty($params['relation'])) {
            $params['relation'] === 'parent'
                ? $query->whereNull('parent_id')
                : $query->whereNotNull('parent_id');
        }
    }

    private function needsInMemoryNodePagination(array $params): bool
    {
        if (!empty($params['status']) || !empty($params['gfw'])) {
            return true;
        }

        return in_array($params['sort_field'] ?? null, ['online', 'groups'], true);
    }

    private function applyNodeQuerySort($query, ?string $sortField, string $sortDirection): void
    {
        $direction = $sortDirection === 'bottom' ? 'asc' : 'desc';

        if (isset(self::NODE_DB_SORT_COLUMNS[$sortField])) {
            $query->orderBy(self::NODE_DB_SORT_COLUMNS[$sortField], $direction);
        } elseif ($sortField === 'gfw') {
            $query->orderByRaw("CASE WHEN gfw_check_enabled = 0 THEN 0 ELSE 1 END {$direction}");
        } elseif ($sortField === 'address') {
            $query->orderBy('host', $direction)
                ->orderByRaw("COALESCE(server_port, port, 0) {$direction}");
        } elseif ($sortField === 'rate') {
            $query->orderByRaw("COALESCE(rate, 1) {$direction}");
        }

        $this->applyNodeDefaultSort($query);
    }

    private function applyNodeDefaultSort($query): void
    {
        $query->orderByRaw('CASE WHEN sort IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('sort', 'ASC')
            ->orderBy('id', 'ASC');
    }

    private function filterNodeCandidates($servers, array $params)
    {
        return $servers->filter(function (Server $server) use ($params): bool {
            if (!empty($params['status']) && !$this->matchesNodeStatusFilter($server, $params['status'])) {
                return false;
            }

            if (!empty($params['gfw']) && !$this->matchesNodeGfwFilter($server, $params['gfw'])) {
                return false;
            }

            return true;
        })->values();
    }

    private function matchesNodeStatusFilter(Server $server, string $filter): bool
    {
        if ($server->enabled === false) {
            return false;
        }

        $availableStatus = (int) $server->available_status;
        $isOnline = in_array($availableStatus, [Server::STATUS_ONLINE_NO_PUSH, Server::STATUS_ONLINE], true);

        return $filter === 'online' ? $isOnline : !$isOnline;
    }

    private function matchesNodeGfwFilter(Server $server, string $filter): bool
    {
        $check = $server->getAttribute('gfw_check') ?? [];
        $inherited = (bool) data_get($check, 'inherited', false);
        if ($filter === 'inherited') {
            return $inherited;
        }

        return $this->nodeGfwTone((string) data_get($check, 'status', 'unchecked')) === $filter;
    }

    private function nodeGfwTone(string $status): string
    {
        $normalized = strtolower(trim($status));
        if (in_array($normalized, ['normal', 'blocked', 'partial', 'failed'], true)) {
            return $normalized;
        }
        if (in_array($normalized, ['pending', 'checking'], true)) {
            return 'checking';
        }
        return 'unchecked';
    }

    private function sortNodeCandidates($servers, ?string $sortField, string $sortDirection)
    {
        if (!$sortField) {
            return $servers->sort(fn (Server $left, Server $right) => $this->compareNodeDefaultOrder($left, $right))->values();
        }

        $direction = $sortDirection === 'bottom' ? 1 : -1;

        return $servers->sort(function (Server $left, Server $right) use ($sortField, $direction): int {
            $result = $this->compareNodeSortValues(
                $this->nodeSortValue($left, $sortField),
                $this->nodeSortValue($right, $sortField)
            );

            return $result !== 0 ? $result * $direction : $this->compareNodeDefaultOrder($left, $right);
        })->values();
    }

    private function nodeSortValue(Server $server, string $field): mixed
    {
        return match ($field) {
            'id' => (int) $server->id,
            'show' => (bool) $server->show,
            'gfw' => $server->gfw_check_enabled !== false,
            'autoOnline' => (bool) $server->auto_online,
            'name' => $server->name,
            'address' => sprintf('%s:%s', $server->host ?: '', $server->server_port ?? $server->port ?? ''),
            'online' => (int) ($server->online ?? 0),
            'rate' => is_numeric($server->rate) ? (float) $server->rate : 1.0,
            'groups' => collect($server->getAttribute('groups') ?? [])
                ->map(fn ($group) => data_get($group, 'name'))
                ->filter()
                ->implode('、'),
            default => null,
        };
    }

    private function compareNodeSortValues(mixed $left, mixed $right): int
    {
        $leftNumber = $this->normalizeNodeSortNumber($left);
        $rightNumber = $this->normalizeNodeSortNumber($right);
        if ($leftNumber !== null || $rightNumber !== null) {
            if ($leftNumber === null) return 1;
            if ($rightNumber === null) return -1;
            return $leftNumber <=> $rightNumber;
        }

        $leftText = strtolower(trim((string) $left));
        $rightText = strtolower(trim((string) $right));
        if ($leftText === '' && $rightText !== '') return 1;
        if ($leftText !== '' && $rightText === '') return -1;
        return strnatcasecmp($leftText, $rightText);
    }

    private function normalizeNodeSortNumber(mixed $value): ?float
    {
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        return is_numeric($value) ? (float) $value : null;
    }

    private function compareNodeDefaultOrder(Server $left, Server $right): int
    {
        $leftSort = $left->sort === null ? PHP_INT_MAX : (int) $left->sort;
        $rightSort = $right->sort === null ? PHP_INT_MAX : (int) $right->sort;
        if ($leftSort !== $rightSort) {
            return $leftSort <=> $rightSort;
        }
        return (int) $left->id <=> (int) $right->id;
    }

    private function attachNodeGroups($servers)
    {
        $allGroupIds = $servers->pluck('group_ids')->flatten()->filter()->unique()->values();
        $groupMap = $allGroupIds->isNotEmpty()
            ? ServerGroup::whereIn('id', $allGroupIds)->get()->keyBy('id')
            : collect();

        return $servers->map(function (Server $server) use ($groupMap) {
            $server['groups'] = collect($server['group_ids'] ?? [])
                ->map(fn ($id) => $groupMap->get($id))
                ->filter()
                ->values();
            return $server;
        });
    }

    private function decorateNodePage($servers, bool $gfwDecorated = false, bool $groupsAttached = false)
    {
        $servers->load('subscriptionLabel');
        $this->attachMachineTraffic($servers);
        $servers->append(self::NODE_RUNTIME_FIELDS);
        $servers = app(\App\Services\ServerBandwidthService::class)->decorateServers($servers);
        $trafficStats = $this->buildNodeTrafficStats($servers);
        $trafficLimitSnapshots = app(ServerTrafficLimitService::class)->buildSnapshotsForServers($servers);

        if (!$gfwDecorated) {
            $servers = app(ServerGfwCheckService::class)->decorateServers($servers);
        }
        if (!$groupsAttached) {
            $servers = $this->attachNodeGroups($servers);
        }

        return $servers->map(function (Server $server) use ($trafficStats, $trafficLimitSnapshots) {
            $server['parent'] = $server->parent?->makeHidden('cert_config');
            $server['traffic_stats'] = $trafficStats[(int) $server['id']] ?? $this->emptyNodeTrafficStats();
            $server['traffic_limit_snapshot'] = $trafficLimitSnapshots[(int) $server['id']] ?? null;
            return $server;
        });
    }

    private function paginatedNodeResponse($servers, int $total, int $current, int $pageSize)
    {
        return response()->json([
            'total' => $total,
            'current_page' => $current,
            'per_page' => $pageSize,
            'last_page' => max(1, (int) ceil($total / $pageSize)),
            'data' => $servers,
        ]);
    }

    private function attachMachineTraffic($servers): void
    {
        $ids = $servers->map(fn ($server) => $server->host_machine_id ?? $server->machine_id)
            ->filter()->unique()->values()->all();
        $stats = app(MachineTrafficService::class)->summaries($ids);
        $installations = app(\App\Services\NodeInstallService::class)->metadataForNodes($servers);
        foreach ($servers as $server) {
            $server->makeHidden('cert_config');
            $server['machine_traffic_id'] = (int) ($server->host_machine_id ?? $server->machine_id) ?: null;
            $server['machine_traffic_stats'] = $stats[$server['machine_traffic_id']] ?? null;
            $server['installation_discovery'] = $installations[(int) $server->id] ?? [
                'discovered' => false, 'last_seen_at' => null, 'version' => null,
            ];
        }
    }

    private function buildNodeTrafficStats($servers): array
    {
        $stats = [];
        foreach ($servers as $server) {
            $serverId = (int) $server->id;
            $stats[$serverId] = $this->emptyNodeTrafficStats();
        }

        if (empty($stats)) {
            return [];
        }

        $windows = $this->resolveNodeTrafficWindows();
        $query = StatServer::query()
            ->select('server_id')
            ->selectRaw('COALESCE(SUM(u), 0) as total_upload')
            ->selectRaw('COALESCE(SUM(d), 0) as total_download')
            ->whereIn('server_id', array_keys($stats))
            ->where('record_type', 'd')
            ->groupBy('server_id');

        foreach ($windows as $key => $window) {
            $query
                ->selectRaw(
                    "COALESCE(SUM(CASE WHEN record_at >= ? AND record_at < ? THEN u ELSE 0 END), 0) as {$key}_upload",
                    [$window['start'], $window['end']]
                )
                ->selectRaw(
                    "COALESCE(SUM(CASE WHEN record_at >= ? AND record_at < ? THEN d ELSE 0 END), 0) as {$key}_download",
                    [$window['start'], $window['end']]
                );
        }

        foreach ($query->get() as $row) {
            $serverId = (int) $row->server_id;
            if (!isset($stats[$serverId])) {
                continue;
            }

            foreach (array_keys($windows) as $key) {
                $stats[$serverId][$key] = $this->buildTrafficAmount(
                    $row->getAttribute("{$key}_upload"),
                    $row->getAttribute("{$key}_download")
                );
            }

            $stats[$serverId]['total'] = $this->buildTrafficAmount(
                $row->getAttribute('total_upload'),
                $row->getAttribute('total_download')
            );
        }

        return $stats;
    }

    /**
     * Resolve half-open node traffic windows for daily and monthly stats.
     *
     * @param int|null $referenceTimestamp Unix timestamp used as the current time.
     * @return array<string, array{start: int, end: int}>
     */
    protected function resolveNodeTrafficWindows(?int $referenceTimestamp = null): array
    {
        $reference = Carbon::createFromTimestamp(
            $referenceTimestamp ?? time(),
            config('app.timezone', date_default_timezone_get())
        );
        $todayStart = $reference->copy()->startOfDay()->timestamp;

        return [
            'today' => [
                'start' => $todayStart,
                'end' => $reference->copy()->addDay()->startOfDay()->timestamp,
            ],
            'yesterday' => [
                'start' => $reference->copy()->subDay()->startOfDay()->timestamp,
                'end' => $todayStart,
            ],
            'month' => [
                'start' => $reference->copy()->startOfMonth()->timestamp,
                'end' => $reference->copy()->addMonthNoOverflow()->startOfMonth()->timestamp,
            ],
        ];
    }

    private function emptyNodeTrafficStats(): array
    {
        return [
            'today' => $this->buildTrafficAmount(0, 0),
            'yesterday' => $this->buildTrafficAmount(0, 0),
            'month' => $this->buildTrafficAmount(0, 0),
            'total' => $this->buildTrafficAmount(0, 0),
        ];
    }

    private function buildTrafficAmount($upload, $download): array
    {
        $upload = max(0, (int) $upload);
        $download = max(0, (int) $download);

        return [
            'upload' => $upload,
            'download' => $download,
            'total' => $upload + $download,
        ];
    }

    private function syncAutoOnlineIfEnabled(Server $server): void
    {
        if ((bool) $server->auto_online) {
            app(ServerAutoOnlineService::class)->syncServer($server);
        }
    }

    private function normalizeAutoOnlineCooldown(array &$params, bool $fallbackAutoOnline = false): void
    {
        $autoOnline = array_key_exists('auto_online', $params)
            ? (bool) $params['auto_online']
            : $fallbackAutoOnline;

        if (!$autoOnline) {
            $params['auto_online_cooldown_enabled'] = false;
        }
    }

    private function normalizeTcpCheck(array &$params, int $fallbackParentId = 0): void
    {
        $parentId = array_key_exists('parent_id', $params)
            ? (int) ($params['parent_id'] ?? 0)
            : $fallbackParentId;

        $params['tcp_check_enabled'] = $parentId > 0 && (bool) ($params['tcp_check_enabled'] ?? false);
    }

    private function resetReconnectCooldownIfDisabled(Server $server): void
    {
        if (!(bool) $server->auto_online || !(bool) $server->auto_online_cooldown_enabled) {
            app(ServerReconnectCooldownService::class)->reset($server);
        }
    }

    public function sort(Request $request)
    {
        ini_set('post_max_size', '1m');
        $params = $request->validate([
            '*.id' => 'numeric',
            '*.order' => 'numeric'
        ]);

        try {
            DB::beginTransaction();
            collect($params)->each(function ($item) {
                if (isset($item['id']) && isset($item['order'])) {
                    Server::where('id', $item['id'])->update(['sort' => $item['order']]);
                }
            });
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);

        }
        return $this->success(true);
    }

    public function save(ServerSave $request)
    {
        $params = $request->validated();
        if (($params['type'] ?? null) === Server::TYPE_SNELL) {
            $params = array_merge($params, [
                'machine_id' => null, 'route_ids' => [],
                'custom_outbounds' => null, 'custom_routes' => null, 'cert_config' => null,
            ]);
        }
        if ($request->input('id')) {
            $server = Server::find($request->input('id'));
            if (!$server) {
                return $this->fail([400202, '服务器不存在']);
            }
            try {
                $this->normalizeAutoOnlineCooldown($params, (bool) $server->auto_online);
                $this->normalizeTcpCheck($params, (int) ($server->parent_id ?? 0));
                if (array_key_exists('show', $params)) {
                    $params['gfw_auto_hidden'] = false;
                    $params['gfw_auto_action_at'] = null;
                    $params['parent_auto_hidden'] = false;
                    $params['parent_auto_action_at'] = null;
                }
                $server->update($params);
                $this->resetReconnectCooldownIfDisabled($server);
                app(ServerTrafficLimitService::class)->refreshSchedule($server->refresh());
                if ((bool) $server->tcp_check_enabled) {
                    app(ServerTcpCheckService::class)->syncServer($server);
                } else {
                    $this->syncAutoOnlineIfEnabled($server);
                }
                return $this->success(true);
            } catch (\Exception $e) {
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }

        try {
            $this->normalizeAutoOnlineCooldown($params);
            $this->normalizeTcpCheck($params);
            $server = Server::create($params);
            app(ServerTrafficLimitService::class)->refreshSchedule($server->refresh());
            if ((bool) $server->tcp_check_enabled) {
                app(ServerTcpCheckService::class)->syncServer($server);
            } else {
                $this->syncAutoOnlineIfEnabled($server);
            }
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '创建失败']);
        }
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer',
            'show' => 'nullable|integer',
            'auto_online' => 'nullable|boolean',
            'auto_online_cooldown_enabled' => 'nullable|boolean',
            'gfw_check_enabled' => 'nullable|boolean',
            'tcp_check_enabled' => 'nullable|boolean',
            'bandwidth_check_enabled' => 'sometimes|boolean',
            'machine_id' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        if ($server->type === Server::TYPE_SNELL && !empty($params['machine_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'machine_id' => 'Snell 节点使用独立 Agent，请使用节点 ID 对接。',
            ]);
        }

        if (array_key_exists('show', $params)) {
            $server->show = (int) $params['show'];
            $server->gfw_auto_hidden = false;
            $server->gfw_auto_action_at = null;
            app(ServerParentVisibilityService::class)->clearParentAutoHidden($server);
        }
        if (array_key_exists('auto_online', $params)) {
            $server->auto_online = (bool) $params['auto_online'];
        }
        if (array_key_exists('auto_online_cooldown_enabled', $params)) {
            $server->auto_online_cooldown_enabled = (bool) $params['auto_online_cooldown_enabled'];
        }
        if (!(bool) $server->auto_online) {
            $server->auto_online_cooldown_enabled = false;
        }
        if (array_key_exists('gfw_check_enabled', $params)) {
            $server->gfw_check_enabled = (bool) $params['gfw_check_enabled'];
        }
        if (array_key_exists('tcp_check_enabled', $params)) {
            $server->tcp_check_enabled = (int) ($server->parent_id ?? 0) > 0 && (bool) $params['tcp_check_enabled'];
        }
        if (array_key_exists('bandwidth_check_enabled', $params)) {
            $server->bandwidth_check_enabled = (bool) $params['bandwidth_check_enabled'];
        }
        if (array_key_exists('machine_id', $params)) {
            $server->machine_id = $params['machine_id'] ?: null;
        }
        if (array_key_exists('enabled', $params)) {
            $server->enabled = (bool) $params['enabled'];
        }

        if (!$server->save()) {
            return $this->fail([500, '保存失败']);
        }

        $this->resetReconnectCooldownIfDisabled($server);
        if ((bool) $server->tcp_check_enabled) {
            app(ServerTcpCheckService::class)->syncServer($server);
        } else {
            $this->syncAutoOnlineIfEnabled($server);
        }

        return $this->success(true);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);
        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }
        if ($server->delete() === false) {
            return $this->fail([500, '删除失败']);
        }

        return $this->success(true);
    }

    /**
     * 批量删除节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要删除的节点']);
        }

        try {
            $deleted = Server::whereIn('id', $ids)->delete();
            if ($deleted === false) {
                return $this->fail([500, '批量删除失败']);
            }
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量删除失败']);
        }
    }

    /**
     * 重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetTraffic(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        try {
            app(ServerTrafficLimitService::class)->resetServer($server);

            Log::info("Server {$server->id} ({$server->name}) traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '重置失败']);
        }
    }

    /**
     * 批量重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchResetTraffic(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要重置的节点']);
        }

        try {
            $service = app(ServerTrafficLimitService::class);
            Server::whereIn('id', $ids)
                ->get()
                ->each(fn (Server $server) => $service->resetServer($server));
            
            Log::info("Servers " . implode(',', $ids) . " traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量重置失败']);
        }
    }

    /**
     * 批量更新节点属性（show等）
     */
    public function batchUpdate(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'child_rate_enabled' => 'sometimes|boolean',
            'entry_points_enabled' => 'sometimes|boolean',
            'tcp_check_enabled' => 'sometimes|boolean',
            'show' => 'nullable|integer|in:0,1',
            'auto_online' => 'nullable|boolean',
            'auto_online_cooldown_enabled' => 'nullable|boolean',
            'gfw_check_enabled' => 'nullable|boolean',
            'bandwidth_check_enabled' => 'sometimes|boolean',
            'enabled' => 'nullable|boolean',
            'machine_id' => 'nullable|integer',
            'host' => 'sometimes|required|string',
            'rate' => 'sometimes|required|numeric|min:0.01',
            'subscription_label_id' => 'sometimes|nullable|integer|min:1|exists:v2_subscription_labels,id',
            'group_ids' => 'sometimes|array',
            'group_ids.*' => 'integer',
        ]);

        $ids = $params['ids'];
        if (empty($ids)) {
            return $this->fail([400, '请选择要更新的节点']);
        }

        if (!empty($params['machine_id']) && Server::whereIn('id', $ids)->where('type', Server::TYPE_SNELL)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'machine_id' => 'Snell 节点使用独立 Agent，请使用节点 ID 对接。',
            ]);
        }

        $update = [];
        foreach (['child_rate_enabled', 'entry_points_enabled', 'tcp_check_enabled'] as $field) {
            if (array_key_exists($field, $params)) {
                $update[$field] = (bool) $params[$field];
            }
        }
        if (array_key_exists('show', $params) && $params['show'] !== null) {
            $update['show'] = (int) $params['show'];
            $update['gfw_auto_hidden'] = false;
            $update['gfw_auto_action_at'] = null;
            $update['parent_auto_hidden'] = false;
            $update['parent_auto_action_at'] = null;
        }
        if (array_key_exists('auto_online', $params) && $params['auto_online'] !== null) {
            $update['auto_online'] = (bool) $params['auto_online'];
        }
        if (array_key_exists('auto_online_cooldown_enabled', $params) && $params['auto_online_cooldown_enabled'] !== null) {
            $update['auto_online_cooldown_enabled'] = (bool) $params['auto_online_cooldown_enabled'];
        }
        if (array_key_exists('gfw_check_enabled', $params) && $params['gfw_check_enabled'] !== null) {
            $update['gfw_check_enabled'] = (bool) $params['gfw_check_enabled'];
        }
        if (array_key_exists('bandwidth_check_enabled', $params) && $params['bandwidth_check_enabled'] !== null) {
            $update['bandwidth_check_enabled'] = (bool) $params['bandwidth_check_enabled'];
        }
        if (array_key_exists('enabled', $params) && $params['enabled'] !== null) {
            $update['enabled'] = (bool) $params['enabled'];
        }
        if (array_key_exists('machine_id', $params)) {
            $update['machine_id'] = $params['machine_id'] ?: null;
        }
        if (array_key_exists('host', $params)) {
            $update['host'] = trim((string) $params['host']);
        }
        if (array_key_exists('rate', $params)) {
            $update['rate'] = (float) $params['rate'];
        }
        if (array_key_exists('subscription_label_id', $params)) {
            $update['subscription_label_id'] = $params['subscription_label_id'];
        }
        if (array_key_exists('group_ids', $params)) {
            $update['group_ids'] = $params['group_ids'];
        }

        if (empty($update)) {
            return $this->fail([400, '没有可更新的字段']);
        }

        try {
            $servers = Server::whereIn('id', $ids)->get();
            DB::transaction(function () use ($servers, $update) {
                /** @var Server $server */
                foreach ($servers as $server) {
                    $serverUpdate = $update;
                    $this->normalizeAutoOnlineCooldown($serverUpdate, (bool) $server->auto_online);
                    if (array_key_exists('tcp_check_enabled', $serverUpdate)) {
                        $this->normalizeTcpCheck($serverUpdate, (int) ($server->parent_id ?? 0));
                    }
                    $server->fill($serverUpdate);
                    if ($server->entry_points_enabled
                        && (array_key_exists('entry_points_enabled', $update) || array_key_exists('host', $update))) {
                        $this->validateBatchEntryPoints($server);
                    }
                }
                foreach ($servers as $server) {
                    try {
                        $server->save();
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        throw \Illuminate\Validation\ValidationException::withMessages(
                            collect($e->errors())->map(fn (array $messages) => array_map(
                                fn (string $message) => "节点 {$server->id}：{$message}",
                                $messages
                            ))->all()
                        );
                    }
                }
            });
            $servers->each(function (Server $server) {
                $freshServer = $server->fresh();
                if ($freshServer) {
                    $this->resetReconnectCooldownIfDisabled($freshServer);
                    if ((bool) $freshServer->tcp_check_enabled) {
                        app(ServerTcpCheckService::class)->syncServer($freshServer);
                    } else {
                        $this->syncAutoOnlineIfEnabled($freshServer);
                    }
                }
            });
            return $this->success(true);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量更新失败']);
        }
    }

    private function validateBatchEntryPoints(Server $server): void
    {
        $fail = function (string $field, string $message) use ($server): void {
            throw \Illuminate\Validation\ValidationException::withMessages([
                $field => "节点 {$server->id}：{$message}",
            ]);
        };
        if (!is_string($server->host) || !ServerEntryPointService::validHost($server->host)) {
            $fail('host', '随机入口的主地址请填写域名或 IP');
        }
        if (!ServerEntryPointService::validPort($server->port)) {
            $fail('port', '随机入口的主连接端口需为 1-65535 的单个整数');
        }
        $entries = $server->entry_points;
        if (!is_array($entries) || !$entries || !array_is_list($entries)
            || count($entries) > ServerEntryPointService::MAX_EXTRA_ENTRIES) {
            $fail('entry_points', '开启随机入口后，请配置 1-20 个有效额外入口');
        }
        $seen = [json_encode([ServerEntryPointService::normalizeHost($server->host), (int) $server->port]) => true];
        foreach ($entries as $index => $entry) {
            if (!is_array($entry) || array_diff(array_keys($entry), ['host', 'port'])
                || !is_string($entry['host'] ?? null) || strlen($entry['host']) > 255
                || !ServerEntryPointService::validHost($entry['host'])
                || !ServerEntryPointService::validPort($entry['port'] ?? null)) {
                $fail("entry_points.{$index}", '入口地址需为域名或 IP，端口需为 1-65535 的单个整数');
            }
            $key = json_encode([ServerEntryPointService::normalizeHost($entry['host']), (int) $entry['port']]);
            if (isset($seen[$key])) {
                $fail("entry_points.{$index}.host", '入口地址与连接端口组合重复');
            }
            $seen[$key] = true;
        }
    }

    public function checkGfw(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        if (empty($params['ids'])) {
            return $this->fail([400, '请选择需要检测的节点']);
        }

        $result = app(ServerGfwCheckService::class)->startChecks(
            $params['ids'],
            $request->user()?->id
        );

        return $this->success($result);
    }

    /**
     * 复制节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function copy(Request $request)
    {
        $server = Server::find($request->input('id'));
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        // A copied node discovers its own host on first contact.
        $copiedServer = $server->replicate(['host_machine_id']);
        $copiedServer->show = false;
        $copiedServer->code = null;
        $copiedServer->u = 0;
        $copiedServer->d = 0;
        $copiedServer->save();

        return $this->success(true);
    }

    /**
     * Generate ECH (Encrypted Client Hello) key pair.
     * Returns PEM-encoded ECH key (server-side) and ECH config (client-side).
     */
    public function generateEchKey(Request $request)
    {
        $publicName = $request->input('public_name', 'ech.example.com');
        if (strlen($publicName) < 1 || strlen($publicName) > 253) {
            throw new ApiException('public_name must be a valid domain (1-253 bytes)');
        }

        // Generate X25519 key pair
        $privateKey = random_bytes(32);
        $publicKey = sodium_crypto_scalarmult_base($privateKey);

        $configId = random_int(0, 255);

        // Build ECHConfigContents (draft-ietf-tls-esni-18)
        $contents = '';
        $contents .= pack('C', $configId);                // config_id
        $contents .= pack('n', 0x0020);                   // kem_id: DHKEM(X25519)
        $contents .= pack('n', 32) . $publicKey;          // public_key (length-prefixed)
        // cipher_suites: 2 suites × 4 bytes = 8 bytes
        $contents .= pack('n', 8);                        // cipher_suites byte length
        $contents .= pack('nn', 0x0001, 0x0001);          // HKDF-SHA256 + AES-128-GCM
        $contents .= pack('nn', 0x0001, 0x0003);          // HKDF-SHA256 + ChaCha20Poly1305
        $contents .= pack('C', 0);                        // max_name_length
        $contents .= pack('C', strlen($publicName)) . $publicName;
        $contents .= pack('n', 0);                        // extensions: empty

        // ECHConfig = version(2) + length(2) + contents
        $echConfig = pack('n', 0xfe0d) . pack('n', strlen($contents)) . $contents;

        // ECHConfigList = total_length(2) + configs
        $echConfigList = pack('n', strlen($echConfig)) . $echConfig;

        // ECH Keys = private_key_len(2) + key(32) + config_len(2) + config
        $echKeysPayload = pack('n', 32) . $privateKey . pack('n', strlen($echConfig)) . $echConfig;

        $keyPem = "-----BEGIN ECH KEYS-----\n"
            . chunk_split(base64_encode($echKeysPayload), 64, "\n")
            . "-----END ECH KEYS-----";

        $configPem = "-----BEGIN ECH CONFIGS-----\n"
            . chunk_split(base64_encode($echConfigList), 64, "\n")
            . "-----END ECH CONFIGS-----";

        return $this->success([
            'key' => $keyPem,
            'config' => $configPem,
        ]);
    }
}
