<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\TrafficLogResource;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Server;
use App\Models\ServerGfwCheck;
use App\Models\Stat;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\Ticket;
use App\Models\TrafficReport;
use App\Models\User;
use App\Services\StatisticalService;
use App\Services\UserOnlineService;
use App\Utils\CacheKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StatController extends Controller
{
    private const DASHBOARD_STATS_CACHE_TTL_SECONDS = 30;
    private const TRAFFIC_RANK_CACHE_TTL_SECONDS = 60;
    private const HISTORICAL_TRAFFIC_CACHE_TTL_SECONDS = 300;
    private const GFW_RECENT_RECOVERY_WINDOW_SECONDS = 86400;

    private ?StatisticalService $service = null;

    private function statisticalService(): StatisticalService
    {
        return $this->service ??= app(StatisticalService::class);
    }
    public function getOverride(Request $request)
    {
        // 获取在线节点数
        $onlineNodes = Server::all()->filter(function ($server) {
            return !!$server->is_online;
        })->count();
        // 获取在线设备数和在线用户数
        $onlineDevices = User::where('t', '>=', time() - 600)
            ->sum('online_count');
        $onlineUsers = User::where('t', '>=', time() - 600)
            ->count();

        // 获取今日流量统计
        $todayStart = strtotime('today');
        $todayTraffic = StatServer::where('record_at', '>=', $todayStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取本月流量统计
        $monthStart = strtotime(date('Y-m-1'));
        $monthTraffic = StatServer::where('record_at', '>=', $monthStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取总流量统计
        $totalTraffic = StatServer::selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        $aiIncome = $this->queryAiTopupIncome([
            'month' => [$monthStart, time()],
            'day' => [$todayStart, time()],
            'last_month' => [strtotime('-1 month', $monthStart), $monthStart],
        ]);

        return [
            'data' => [
                'month_income' => Order::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->whereNotIn('status', [0, 2])
                    ->sum('total_amount') + $aiIncome['month'],
                'month_register_total' => User::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->count(),
                'ticket_pending_total' => Ticket::where('status', Ticket::STATUS_OPENING)
                    ->where('reply_status', Ticket::REPLY_STATUS_WAITING)
                    ->count(),
                'commission_pending_total' => Order::where('commission_status', 0)
                    ->where('invite_user_id', '!=', NULL)
                    ->whereNotIn('status', [0, 2])
                    ->where('commission_balance', '>', 0)
                    ->count(),
                'day_income' => Order::where('created_at', '>=', strtotime(date('Y-m-d')))
                    ->where('created_at', '<', time())
                    ->whereNotIn('status', [0, 2])
                    ->sum('total_amount') + $aiIncome['day'],
                'last_month_income' => Order::where('created_at', '>=', strtotime('-1 month', strtotime(date('Y-m-1'))))
                    ->where('created_at', '<', strtotime(date('Y-m-1')))
                    ->whereNotIn('status', [0, 2])
                    ->sum('total_amount') + $aiIncome['last_month'],
                'commission_month_payout' => CommissionLog::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->sum('get_amount'),
                'commission_last_month_payout' => CommissionLog::where('created_at', '>=', strtotime('-1 month', strtotime(date('Y-m-1'))))
                    ->where('created_at', '<', strtotime(date('Y-m-1')))
                    ->sum('get_amount'),
                // 新增统计数据
                'online_nodes' => $onlineNodes,
                'online_devices' => $onlineDevices,
                'online_users' => $onlineUsers,
                'today_traffic' => [
                    'upload' => $todayTraffic->upload ?? 0,
                    'download' => $todayTraffic->download ?? 0,
                    'total' => $todayTraffic->total ?? 0
                ],
                'month_traffic' => [
                    'upload' => $monthTraffic->upload ?? 0,
                    'download' => $monthTraffic->download ?? 0,
                    'total' => $monthTraffic->total ?? 0
                ],
                'total_traffic' => [
                    'upload' => $totalTraffic->upload ?? 0,
                    'download' => $totalTraffic->download ?? 0,
                    'total' => $totalTraffic->total ?? 0
                ]
            ]
        ];
    }

    /**
     * Get order statistics with filtering and pagination
     *
     * @param Request $request
     * @return array
     */
    public function getOrder(Request $request)
    {
        $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'type' => 'nullable|in:paid_total,paid_count,commission_total,commission_count',
        ]);

        $query = Stat::where('record_type', 'd');

        // Apply date filters
        if ($request->input('start_date')) {
            $query->where('record_at', '>=', strtotime($request->input('start_date')));
        }
        if ($request->input('end_date')) {
            $query->where('record_at', '<=', strtotime($request->input('end_date') . ' 23:59:59'));
        }

        $statistics = $this->mergeAiTopupDailyStatistics(
            $query->orderBy('record_at', 'DESC')->get(),
            $request->input('start_date') ? strtotime($request->input('start_date')) : null,
            $request->input('end_date') ? strtotime($request->input('end_date') . ' +1 day') : null,
        );

        $summary = [
            'paid_total' => 0,
            'paid_count' => 0,
            'commission_total' => 0,
            'commission_count' => 0,
            'start_date' => $request->input('start_date', date('Y-m-d', $statistics->last()?->record_at)),
            'end_date' => $request->input('end_date', date('Y-m-d', $statistics->first()?->record_at)),
            'avg_paid_amount' => 0,
            'avg_commission_amount' => 0
        ];

        $dailyStats = [];
        foreach ($statistics as $statistic) {
            $date = date('Y-m-d', $statistic['record_at']);

            // Update summary
            $summary['paid_total'] += $statistic['paid_total'];
            $summary['paid_count'] += $statistic['paid_count'];
            $summary['commission_total'] += $statistic['commission_total'];
            $summary['commission_count'] += $statistic['commission_count'];

            // Calculate daily stats
            $dailyData = [
                'date' => $date,
                'paid_total' => $statistic['paid_total'],
                'paid_count' => $statistic['paid_count'],
                'commission_total' => $statistic['commission_total'],
                'commission_count' => $statistic['commission_count'],
                'avg_order_amount' => $statistic['paid_count'] > 0 ? round($statistic['paid_total'] / $statistic['paid_count'], 2) : 0,
                'avg_commission_amount' => $statistic['commission_count'] > 0 ? round($statistic['commission_total'] / $statistic['commission_count'], 2) : 0
            ];

            if ($request->input('type')) {
                $dailyStats[] = [
                    'date' => $date,
                    'value' => $statistic[$request->input('type')],
                    'type' => $this->getTypeLabel($request->input('type'))
                ];
            } else {
                $dailyStats[] = $dailyData;
            }
        }

        // Calculate averages for summary
        if ($summary['paid_count'] > 0) {
            $summary['avg_paid_amount'] = round($summary['paid_total'] / $summary['paid_count'], 2);
        }
        if ($summary['commission_count'] > 0) {
            $summary['avg_commission_amount'] = round($summary['commission_total'] / $summary['commission_count'], 2);
        }

        // Add percentage calculations to summary
        $summary['commission_rate'] = $summary['paid_total'] > 0
            ? round(($summary['commission_total'] / $summary['paid_total']) * 100, 2)
            : 0;

        return [
            'code' => 0,
            'message' => 'success',
            'data' => [
                'list' => array_reverse($dailyStats),
                'summary' => $summary,
            ]
        ];
    }

    /**
     * Get human readable label for statistic type
     *
     * @param string $type
     * @return string
     */
    private function getTypeLabel(string $type): string
    {
        return match ($type) {
            'paid_total' => '收款金额',
            'paid_count' => '收款笔数',
            'commission_total' => '佣金金额(已发放)',
            'commission_count' => '佣金笔数(已发放)',
            default => $type
        };
    }

    // 获取当日实时流量排行
    public function getServerLastRank()
    {
        $data = $this->statisticalService()->getServerRank();
        return $this->success(data: $data);
    }
    // 获取昨日节点流量排行
    public function getServerYesterdayRank()
    {
        $data = $this->statisticalService()->getServerRank('yesterday');
        return $this->success($data);
    }

    public function getStatUser(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer',
            'min_total' => 'nullable|integer|min:0',
            'start_time' => 'nullable|integer|min:0',
            'end_time' => 'nullable|integer|min:0',
        ]);

        $pageSize = $request->input('pageSize', 10);
        $userId = (int) $request->input('user_id');
        $minTotal = max(0, (int) $request->input('min_total', 0));
        $startTime = $request->filled('start_time') ? (int) $request->input('start_time') : null;
        $endTime = $request->filled('end_time') ? (int) $request->input('end_time') : null;

        $baseQuery = StatUser::query()
            ->with(['server:id,name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->orderByDesc('record_at')
            ->where('user_id', $userId)
            ->when($startTime !== null, function ($query) use ($startTime) {
                $query->where('updated_at', '>=', $startTime);
            })
            ->when($endTime !== null, function ($query) use ($endTime) {
                $query->where('updated_at', '<=', $endTime);
            })
            ->when($minTotal > 0, function ($query) use ($minTotal) {
                $query->whereRaw('(u + d) >= ?', [$minTotal]);
            });

        $summary = (clone $baseQuery)
            ->selectRaw('COALESCE(SUM(u), 0) as upload, COALESCE(SUM(d), 0) as download, COALESCE(SUM(u + d), 0) as total')
            ->first();

        $records = $baseQuery->paginate($pageSize);

        $deviceMap = $this->buildNodeDeviceMap($userId);
        $data = collect($records->items())
            ->map(function (StatUser $record) use ($deviceMap, $request): array {
                $serverType = strtolower((string) $record->server_type);
                $serverId = (int) $record->server_id;
                $nodeKey = $serverType !== '' && $serverId > 0 ? "{$serverType}{$serverId}" : null;
                $deviceIps = $nodeKey ? ($deviceMap[$nodeKey] ?? []) : [];

                $record->setAttribute('server_name', $record->server?->name);
                $record->setAttribute('node_name', $record->server?->name);
                $record->setAttribute('device_ips', $deviceIps);
                $record->setAttribute('device_count', count($deviceIps));
                $record->setAttribute('device_name', $deviceIps[0] ?? 'Unknown');

                return (new TrafficLogResource($record))->toArray($request);
            })
            ->all();

        return [
            'data' => $data,
            'total' => $records->total(),
            'summary' => [
                'upload' => (int) ($summary->upload ?? 0),
                'download' => (int) ($summary->download ?? 0),
                'total' => (int) ($summary->total ?? 0),
            ],
        ];
    }

    private function buildNodeDeviceMap(int $userId): array
    {
        $devices = UserOnlineService::getUserDevices($userId);
        $deviceList = data_get($devices, 'devices', []);

        return collect($deviceList)
            ->filter(fn($item): bool => is_array($item) && !empty($item['ip']))
            ->map(function (array $item): array {
                $nodeKey = strtolower((string) ($item['node_key'] ?? ''));
                if ($nodeKey === '') {
                    $nodeType = strtolower((string) ($item['node_type'] ?? ''));
                    $nodeId = (int) ($item['node_id'] ?? 0);
                    $nodeKey = ($nodeType !== '' && $nodeId > 0) ? "{$nodeType}{$nodeId}" : $nodeType;
                }

                return [
                    'node_key' => $nodeKey,
                    'ip' => (string) ($item['ip'] ?? ''),
                ];
            })
            ->filter(fn(array $item): bool => $item['node_key'] !== '' && $item['ip'] !== '')
            ->groupBy(fn(array $item): string => $item['node_key'])
            ->map(fn($items): array => collect($items)
                ->pluck('ip')
                ->filter()
                ->unique()
                ->values()
                ->all())
            ->all();
    }

    public function getStatRecord(Request $request)
    {
        return [
            'data' => $this->statisticalService()->getStatRecord($request->input('type'))
        ];
    }

    /**
     * Get comprehensive statistics data including income, users, and growth rates
     */
    public function getStats()
    {
        return Cache::remember(CacheKey::get('ADMIN_DASHBOARD_STATS'), self::DASHBOARD_STATS_CACHE_TTL_SECONDS, function (): array {
            return $this->buildStats();
        });
    }
    private function buildStats(): array
    {
        $now = time();
        $todayStart = strtotime('today');
        $yesterdayStart = strtotime('-1 day', $todayStart);
        $currentMonthStart = strtotime(date('Y-m-01'));
        $lastMonthStart = strtotime('-1 month', $currentMonthStart);
        $twoMonthsAgoStart = strtotime('-2 month', $currentMonthStart);

        $onlineNodes = $this->countOnlineServers();
        $nodeGfwStats = $this->buildNodeGfwStats();
        $userStats = $this->queryDashboardUserStats($now, $currentMonthStart, $lastMonthStart);
        $orderStats = $this->queryDashboardOrderStats($now, $todayStart, $yesterdayStart, $currentMonthStart, $lastMonthStart, $twoMonthsAgoStart);
        $commissionStats = $this->queryDashboardCommissionStats($now, $currentMonthStart, $lastMonthStart, $twoMonthsAgoStart);
        $trafficStats = $this->queryDashboardTrafficStats($now, $todayStart, $currentMonthStart);
        $ticketPendingTotal = (int) DB::table('v2_ticket')
            ->where('status', Ticket::STATUS_OPENING)
            ->where('reply_status', Ticket::REPLY_STATUS_WAITING)
            ->count();

        $currentMonthIncome = $orderStats['currentMonthIncome'];
        $lastMonthIncome = $orderStats['lastMonthIncome'];
        $twoMonthsAgoIncome = $orderStats['twoMonthsAgoIncome'];
        $todayIncome = $orderStats['todayIncome'];
        $yesterdayIncome = $orderStats['yesterdayIncome'];
        $currentMonthCommissionPayout = $commissionStats['currentMonthCommissionPayout'];
        $lastMonthCommissionPayout = $commissionStats['lastMonthCommissionPayout'];
        $twoMonthsAgoCommission = $commissionStats['twoMonthsAgoCommission'];
        $currentMonthNewUsers = $userStats['currentMonthNewUsers'];
        $lastMonthNewUsers = $userStats['lastMonthNewUsers'];

        $monthIncomeGrowth = $lastMonthIncome > 0 ? round(($currentMonthIncome - $lastMonthIncome) / $lastMonthIncome * 100, 1) : 0;
        $lastMonthIncomeGrowth = $twoMonthsAgoIncome > 0 ? round(($lastMonthIncome - $twoMonthsAgoIncome) / $twoMonthsAgoIncome * 100, 1) : 0;
        $commissionGrowth = $twoMonthsAgoCommission > 0 ? round(($lastMonthCommissionPayout - $twoMonthsAgoCommission) / $twoMonthsAgoCommission * 100, 1) : 0;
        $userGrowth = $lastMonthNewUsers > 0 ? round(($currentMonthNewUsers - $lastMonthNewUsers) / $lastMonthNewUsers * 100, 1) : 0;
        $dayIncomeGrowth = $yesterdayIncome > 0 ? round(($todayIncome - $yesterdayIncome) / $yesterdayIncome * 100, 1) : 0;

        return [
            'data' => [
                // 收入相关
                'todayIncome' => $todayIncome,
                'dayIncomeGrowth' => $dayIncomeGrowth,
                'currentMonthIncome' => $currentMonthIncome,
                'lastMonthIncome' => $lastMonthIncome,
                'monthIncomeGrowth' => $monthIncomeGrowth,
                'lastMonthIncomeGrowth' => $lastMonthIncomeGrowth,

                // 佣金相关
                'currentMonthCommissionPayout' => $currentMonthCommissionPayout,
                'lastMonthCommissionPayout' => $lastMonthCommissionPayout,
                'commissionGrowth' => $commissionGrowth,
                'commissionPendingTotal' => $orderStats['commissionPendingTotal'],

                // 用户相关
                'currentMonthNewUsers' => $currentMonthNewUsers,
                'totalUsers' => $userStats['totalUsers'],
                'activeUsers' => $userStats['activeUsers'],
                'userGrowth' => $userGrowth,
                'onlineUsers' => $userStats['onlineUsers'],
                'onlineDevices' => $userStats['onlineDevices'],

                // 工单相关
                'ticketPendingTotal' => $ticketPendingTotal,

                // 节点相关
                'onlineNodes' => $onlineNodes,
                'nodeGfwStats' => $nodeGfwStats,

                'timezone' => config('app.timezone', 'UTC'),
                // 流量统计
                'last24HoursTraffic' => $this->queryLast24HoursTraffic($now),
                'todayTraffic' => $trafficStats['todayTraffic'],
                'monthTraffic' => $trafficStats['monthTraffic'],
                'totalTraffic' => $trafficStats['totalTraffic'],
            ]
        ];
    }

    /**
     * Dashboard cold requests should be bounded SQL scans, not many ORM round trips.
     * This keeps the user table to one pass for all counters displayed by the dashboard.
     */
    private function queryDashboardUserStats(int $now, int $currentMonthStart, int $lastMonthStart): array
    {
        $onlineSince = $now - 600;
        $row = DB::table('v2_user')
            ->selectRaw('COUNT(*) as total_users')
            ->selectRaw('COALESCE(SUM(CASE WHEN expired_at >= ? OR expired_at IS NULL THEN 1 ELSE 0 END), 0) as active_users', [$now])
            ->selectRaw('COALESCE(SUM(CASE WHEN t >= ? THEN 1 ELSE 0 END), 0) as online_users', [$onlineSince])
            ->selectRaw('COALESCE(SUM(CASE WHEN t >= ? THEN COALESCE(online_count, 0) ELSE 0 END), 0) as online_devices', [$onlineSince])
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END), 0) as current_month_new_users', [$currentMonthStart, $now])
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END), 0) as last_month_new_users', [$lastMonthStart, $currentMonthStart])
            ->first();

        return [
            'totalUsers' => (int) ($row->total_users ?? 0),
            'activeUsers' => (int) ($row->active_users ?? 0),
            'onlineUsers' => (int) ($row->online_users ?? 0),
            'onlineDevices' => (int) ($row->online_devices ?? 0),
            'currentMonthNewUsers' => (int) ($row->current_month_new_users ?? 0),
            'lastMonthNewUsers' => (int) ($row->last_month_new_users ?? 0),
        ];
    }

    private function queryDashboardOrderStats(int $now, int $todayStart, int $yesterdayStart, int $currentMonthStart, int $lastMonthStart, int $twoMonthsAgoStart): array
    {
        $paidStatusSql = 'status NOT IN (?, ?)';
        $row = DB::table('v2_order')
            ->where('created_at', '>=', $twoMonthsAgoStart)
            ->selectRaw("COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? AND {$paidStatusSql} THEN total_amount ELSE 0 END), 0) as today_income", [
                $todayStart,
                $now,
                Order::STATUS_PENDING,
                Order::STATUS_CANCELLED,
            ])
            ->selectRaw("COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? AND {$paidStatusSql} THEN total_amount ELSE 0 END), 0) as yesterday_income", [
                $yesterdayStart,
                $todayStart,
                Order::STATUS_PENDING,
                Order::STATUS_CANCELLED,
            ])
            ->selectRaw("COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? AND {$paidStatusSql} THEN total_amount ELSE 0 END), 0) as current_month_income", [
                $currentMonthStart,
                $now,
                Order::STATUS_PENDING,
                Order::STATUS_CANCELLED,
            ])
            ->selectRaw("COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? AND {$paidStatusSql} THEN total_amount ELSE 0 END), 0) as last_month_income", [
                $lastMonthStart,
                $currentMonthStart,
                Order::STATUS_PENDING,
                Order::STATUS_CANCELLED,
            ])
            ->selectRaw("COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? AND {$paidStatusSql} THEN total_amount ELSE 0 END), 0) as two_months_ago_income", [
                $twoMonthsAgoStart,
                $lastMonthStart,
                Order::STATUS_PENDING,
                Order::STATUS_CANCELLED,
            ])
            ->first();

        $aiIncome = $this->queryAiTopupIncome([
            'today' => [$todayStart, $now],
            'yesterday' => [$yesterdayStart, $todayStart],
            'current_month' => [$currentMonthStart, $now],
            'last_month' => [$lastMonthStart, $currentMonthStart],
            'two_months_ago' => [$twoMonthsAgoStart, $lastMonthStart],
        ]);

        return [
            'todayIncome' => (int) ($row->today_income ?? 0) + $aiIncome['today'],
            'yesterdayIncome' => (int) ($row->yesterday_income ?? 0) + $aiIncome['yesterday'],
            'currentMonthIncome' => (int) ($row->current_month_income ?? 0) + $aiIncome['current_month'],
            'lastMonthIncome' => (int) ($row->last_month_income ?? 0) + $aiIncome['last_month'],
            'twoMonthsAgoIncome' => (int) ($row->two_months_ago_income ?? 0) + $aiIncome['two_months_ago'],
            'commissionPendingTotal' => $this->queryCommissionPendingOrderCount(),
        ];
    }

    /** @param array<string, array{int, int}> $windows */
    private function queryAiTopupIncome(array $windows): array
    {
        $income = array_fill_keys(array_keys($windows), 0);
        if (!DB::connection()->getSchemaBuilder()->hasTable('v2_ai_topup_orders')) {
            return $income;
        }

        // Match the existing dashboard's creation-date and pre-fee amount basis.
        $query = DB::table('v2_ai_topup_orders')->where('status', 'paid')
            ->where('created_at', '>=', min(array_column($windows, 0)))
            ->where('created_at', '<', max(array_column($windows, 1)));
        foreach (array_values($windows) as $index => [$start, $end]) {
            $query->selectRaw(
                "COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN total_amount ELSE 0 END), 0) as income_{$index}",
                [$start, $end],
            );
        }
        $row = $query->first();
        foreach (array_keys($windows) as $index => $key) {
            $income[$key] = (int) ($row->{"income_{$index}"} ?? 0);
        }
        return $income;
    }

    private function mergeAiTopupDailyStatistics(Collection $statistics, ?int $start, ?int $end): Collection
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('v2_ai_topup_orders')) {
            return $statistics;
        }

        // v2_stat stores subscription-only snapshots; merge at read time so old
        // reports include top-ups without a backfill or double counting new reports.
        $daily = $statistics->keyBy(fn ($stat) => date('Y-m-d', $stat->record_at));
        $query = DB::table('v2_ai_topup_orders')->where('status', 'paid')->where('paid_at', '>', 0);
        if ($start !== null) {
            $query->where('paid_at', '>=', $start);
        }
        if ($end !== null) {
            $query->where('paid_at', '<', $end);
        }
        // Bucket in PHP to use the same timezone as the subscription report,
        // independent of the database server's timezone and SQL dialect.
        foreach ($query->select('paid_at')->selectRaw('SUM(total_amount) as paid_total, COUNT(*) as paid_count')
            ->groupBy('paid_at')->orderBy('paid_at')->cursor() as $payment) {
            $date = date('Y-m-d', $payment->paid_at);
            $stat = $daily->get($date) ?? new Stat([
                'record_at' => strtotime($date),
                'record_type' => 'd',
                'paid_total' => 0,
                'paid_count' => 0,
                'commission_total' => 0,
                'commission_count' => 0,
            ]);
            $stat->paid_total = (int) $stat->paid_total + (int) $payment->paid_total;
            $stat->paid_count = (int) $stat->paid_count + (int) $payment->paid_count;
            $daily->put($date, $stat);
        }
        return $daily->sortByDesc('record_at')->values();
    }

    private function queryCommissionPendingOrderCount(): int
    {
        return (int) DB::table('v2_order')
            ->where('commission_status', 0)
            ->whereNotNull('invite_user_id')
            ->where('status', Order::STATUS_COMPLETED)
            ->where('commission_balance', '>', 0)
            ->count();
    }

    private function queryDashboardCommissionStats(int $now, int $currentMonthStart, int $lastMonthStart, int $twoMonthsAgoStart): array
    {
        $row = DB::table('v2_commission_log')
            ->where('created_at', '>=', $twoMonthsAgoStart)
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN get_amount ELSE 0 END), 0) as current_month_commission', [$currentMonthStart, $now])
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN get_amount ELSE 0 END), 0) as last_month_commission', [$lastMonthStart, $currentMonthStart])
            ->selectRaw('COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN get_amount ELSE 0 END), 0) as two_months_ago_commission', [$twoMonthsAgoStart, $lastMonthStart])
            ->first();

        return [
            'currentMonthCommissionPayout' => (int) ($row->current_month_commission ?? 0),
            'lastMonthCommissionPayout' => (int) ($row->last_month_commission ?? 0),
            'twoMonthsAgoCommission' => (int) ($row->two_months_ago_commission ?? 0),
        ];
    }

    private function queryDashboardTrafficStats(int $now, int $todayStart, int $currentMonthStart): array
    {
        $row = DB::table('v2_stat_server')
            ->where('record_type', 'd')
            ->where('record_at', '>=', $currentMonthStart)
            ->where('record_at', '<', $now)
            ->selectRaw('COALESCE(SUM(CASE WHEN record_at >= ? THEN u ELSE 0 END), 0) as today_upload', [$todayStart])
            ->selectRaw('COALESCE(SUM(CASE WHEN record_at >= ? THEN d ELSE 0 END), 0) as today_download', [$todayStart])
            ->selectRaw('COALESCE(SUM(CASE WHEN record_at >= ? THEN u + d ELSE 0 END), 0) as today_total', [$todayStart])
            ->selectRaw('COALESCE(SUM(u), 0) as month_upload')
            ->selectRaw('COALESCE(SUM(d), 0) as month_download')
            ->selectRaw('COALESCE(SUM(u + d), 0) as month_total')
            ->first();

        $todayTraffic = [
            'upload' => (int) ($row->today_upload ?? 0),
            'download' => (int) ($row->today_download ?? 0),
            'total' => (int) ($row->today_total ?? 0),
        ];
        $monthTraffic = [
            'upload' => (int) ($row->month_upload ?? 0),
            'download' => (int) ($row->month_download ?? 0),
            'total' => (int) ($row->month_total ?? 0),
        ];
        // Cache the expensive historical scan independently; today's live buckets stay fresh.
        // All three totals use raw node traffic, never billed user traffic from v2_stat.
        $historical = Cache::remember(
            'admin_dashboard_raw_traffic_v1:' . $todayStart,
            self::HISTORICAL_TRAFFIC_CACHE_TTL_SECONDS,
            static function () use ($todayStart): array {
                $row = DB::table('v2_stat_server')
                    ->where('record_type', 'd')
                    ->where('record_at', '<', $todayStart)
                    ->selectRaw('COALESCE(SUM(u), 0) as upload, COALESCE(SUM(d), 0) as download')
                    ->first();

                return ['upload' => (int) $row->upload, 'download' => (int) $row->download];
            }
        );
        $upload = $historical['upload'] + $todayTraffic['upload'];
        $download = $historical['download'] + $todayTraffic['download'];

        return [
            'todayTraffic' => $todayTraffic,
            'monthTraffic' => $monthTraffic,
            'totalTraffic' => ['upload' => $upload, 'download' => $download, 'total' => $upload + $download],
        ];
    }

    private function queryLast24HoursTraffic(int $now): ?array
    {
        $upload = $download = 0;
        // Daily buckets cannot reconstruct a rolling window. Receipts are deduplicated
        // in the same transaction as raw node statistics, independently of billing rates.
        $query = DB::table('v2_traffic_report')
            ->where('received_at', '>=', $now - 86400)
            ->where('received_at', '<', $now);
        if (TrafficReport::supportsRawTotals()) {
            $hasTotals = 'raw_upload IS NOT NULL AND raw_download IS NOT NULL';
            $totals = (clone $query)
                ->selectRaw("COALESCE(SUM(CASE WHEN {$hasTotals} THEN raw_upload ELSE 0 END), 0) as upload")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$hasTotals} THEN raw_download ELSE 0 END), 0) as download")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$hasTotals} THEN 0 ELSE 1 END), 0) as legacy_count")
                ->first();
            $upload = (int) $totals->upload;
            $download = (int) $totals->download;
            if ((int) $totals->legacy_count === 0) {
                return ['upload' => $upload, 'download' => $download, 'total' => $upload + $download];
            }
            $query->where(function ($query): void {
                $query->whereNull('raw_upload')->orWhereNull('raw_download');
            });
        } elseif (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            $uploadExpression = "JSON_EXTRACT(billing_snapshot, '$.raw_upload')";
            $downloadExpression = "JSON_EXTRACT(billing_snapshot, '$.raw_download')";
            $valid = $values = [];
            foreach (['raw_upload' => $uploadExpression, 'raw_download' => $downloadExpression] as $key => $expression) {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    // JSON_TYPE alone labels out-of-int64 literals as integers; extraction becomes REAL.
                    $valid[] = "JSON_TYPE(billing_snapshot, '$.{$key}') = 'integer' AND TYPEOF({$expression}) = 'integer' AND {$expression} >= 0";
                    $values[$key] = $expression;
                } else {
                    $values[$key] = "CAST(JSON_UNQUOTE({$expression}) AS DECIMAL(20, 0))";
                    $valid[] = "JSON_TYPE({$expression}) = 'INTEGER' AND {$values[$key]} BETWEEN 0 AND " . PHP_INT_MAX;
                }
            }
            // Match PHP's non-negative integer pair check. NULL/malformed values always use fallback.
            $hasTotals = 'CASE WHEN JSON_VALID(billing_snapshot) THEN COALESCE((' . implode(' AND ', $valid) . '), 0) ELSE 0 END';
            $uploadExpression = $values['raw_upload'];
            $downloadExpression = $values['raw_download'];
            $totals = (clone $query)
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$hasTotals}) = 1 THEN {$uploadExpression} ELSE 0 END), 0) as upload")
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$hasTotals}) = 1 THEN {$downloadExpression} ELSE 0 END), 0) as download")
                ->selectRaw("COALESCE(SUM(CASE WHEN ({$hasTotals}) = 1 THEN 0 ELSE 1 END), 0) as legacy_count")
                ->first();
            $upload = (int) $totals->upload;
            $download = (int) $totals->download;
            if ((int) $totals->legacy_count === 0) {
                return ['upload' => $upload, 'download' => $download, 'total' => $upload + $download];
            }
            $query->whereRaw("({$hasTotals}) = 0");
        }
        $lastReceivedAt = null;
        $lastId = 0;
        do {
            $batchQuery = clone $query;
            if ($lastReceivedAt !== null) {
                // Follow the time-range index instead of rescanning the whole window by ID.
                $batchQuery->where('received_at', '>=', $lastReceivedAt)
                    ->where(function ($query) use ($lastReceivedAt, $lastId): void {
                        $query->where('received_at', '>', $lastReceivedAt)->orWhere('id', '>', $lastId);
                    });
            }
            $reports = $batchQuery->select(['id', 'received_at', 'billing_snapshot'])
                ->orderBy('received_at')->orderBy('id')->limit(250)->get();

            foreach ($reports as $report) {
                $snapshot = json_decode($report->billing_snapshot ?? '', true);
                $lastReceivedAt = (int) $report->received_at;
                $lastId = (int) $report->id;
                if (is_array($snapshot) && isset($snapshot['raw_upload'], $snapshot['raw_download'])
                    && is_int($snapshot['raw_upload']) && is_int($snapshot['raw_download'])
                    && $snapshot['raw_upload'] >= 0 && $snapshot['raw_download'] >= 0) {
                    $upload += $snapshot['raw_upload'];
                    $download += $snapshot['raw_download'];
                    continue;
                }
                if (!is_array($snapshot) || !isset($snapshot['users']) || !is_array($snapshot['users'])) {
                    return null;
                }
                foreach ($snapshot['users'] as $traffic) {
                    if (!is_array($traffic)
                        || !isset($traffic['final_u'], $traffic['final_d'])
                        || !is_int($traffic['final_u']) || !is_int($traffic['final_d'])
                        || $traffic['final_u'] < 0 || $traffic['final_d'] < 0) {
                        return null;
                    }
                    $upload += $traffic['final_u'];
                    $download += $traffic['final_d'];
                }
            }
        } while ($reports->count() === 250);

        return ['upload' => $upload, 'download' => $download, 'total' => $upload + $download];
    }

    private function countOnlineServers(): int
    {
        $servers = Server::query()->get(['id', 'type', 'parent_id']);
        if ($servers->isEmpty()) {
            return 0;
        }

        $serversById = $servers->keyBy('id');
        $keys = [];
        $ownKeysById = [];
        $parentKeysById = [];

        foreach ($servers as $server) {
            $ownKey = $this->serverRuntimeCacheKey((string) $server->type, 'LAST_CHECK_AT', (int) $server->id);
            $ownKeysById[(int) $server->id] = $ownKey;
            $keys[] = $ownKey;

            $parentId = (int) ($server->parent_id ?? 0);
            if ($parentId <= 0) {
                continue;
            }

            $parentKeys = [];
            $parent = $serversById->get($parentId);
            if ($parent) {
                $parentKeys[] = $this->serverRuntimeCacheKey((string) $parent->type, 'LAST_CHECK_AT', $parentId);
            }
            $parentKeys[] = $this->serverRuntimeCacheKey((string) $server->type, 'LAST_CHECK_AT', $parentId);

            $parentKeysById[(int) $server->id] = array_values(array_unique($parentKeys));
            array_push($keys, ...$parentKeysById[(int) $server->id]);
        }

        $cacheValues = Cache::many(array_values(array_unique($keys)));
        $now = time();
        $online = 0;

        foreach ($servers as $server) {
            $serverId = (int) $server->id;
            if ($this->isOnlineLastCheckAt($cacheValues[$ownKeysById[$serverId]] ?? null, $now)) {
                $online++;
                continue;
            }

            foreach ($parentKeysById[$serverId] ?? [] as $parentKey) {
                if ($this->isOnlineLastCheckAt($cacheValues[$parentKey] ?? null, $now)) {
                    $online++;
                    break;
                }
            }
        }

        return $online;
    }

    private function serverRuntimeCacheKey(string $type, string $name, int $serverId): string
    {
        return CacheKey::get(sprintf('SERVER_%s_%s', strtoupper($type), $name), $serverId);
    }

    private function isOnlineLastCheckAt(mixed $lastCheckAt, int $now): bool
    {
        return $lastCheckAt !== null
            && $lastCheckAt !== false
            && $lastCheckAt !== ''
            && ($now - Server::CHECK_INTERVAL) <= (int) $lastCheckAt;
    }

    private function buildNodeGfwStats(): array
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $finalStatuses = implode(', ', array_map(
                static fn (string $status): string => DB::getPdo()->quote($status),
                ServerGfwCheck::FINAL_STATUSES
            ));
            $latestCheckIds = DB::raw(sprintf(
                '(select server_id, MAX(id) as id from server_gfw_checks FORCE INDEX (idx_gfw_server_status_id) where status in (%s) group by server_id) as latest_gfw_checks',
                $finalStatuses
            ));

            $latestRows = DB::table('server_gfw_checks')
                ->join($latestCheckIds, 'server_gfw_checks.id', '=', 'latest_gfw_checks.id')
                ->join('v2_server', 'server_gfw_checks.server_id', '=', 'v2_server.id')
                ->whereRaw('(v2_server.gfw_check_enabled = 1 or v2_server.gfw_check_enabled is null)')
                ->get([
                    'server_gfw_checks.id',
                    'server_gfw_checks.server_id',
                    'server_gfw_checks.status',
                    'server_gfw_checks.checked_at',
                    'server_gfw_checks.updated_at',
                    'v2_server.type',
                ]);
        } else {
            $latestCheckIds = DB::table('server_gfw_checks')
                ->selectRaw('server_id, MAX(id) as id')
                ->whereIn('status', ServerGfwCheck::FINAL_STATUSES)
                ->groupBy('server_id');

            $latestRows = DB::table('server_gfw_checks')
                ->joinSub($latestCheckIds, 'latest_gfw_checks', function ($join): void {
                    $join->on('server_gfw_checks.id', '=', 'latest_gfw_checks.id');
                })
                ->join('v2_server', 'server_gfw_checks.server_id', '=', 'v2_server.id')
                ->where(function ($query): void {
                    $query->where('v2_server.gfw_check_enabled', true)
                        ->orWhereNull('v2_server.gfw_check_enabled');
                })
                ->get([
                    'server_gfw_checks.id',
                    'server_gfw_checks.server_id',
                    'server_gfw_checks.status',
                    'server_gfw_checks.checked_at',
                    'server_gfw_checks.updated_at',
                    'v2_server.type',
                ]);
        }

        $blockedRows = $latestRows
            ->filter(fn ($row): bool => $row->status === ServerGfwCheck::STATUS_BLOCKED)
            ->values();

        return [
            'blockedNodes' => $blockedRows->count(),
            'recentRecoveredNodes' => $this->countRecentRecoveredGfwNodes($latestRows),
            'recoveryWindowSeconds' => self::GFW_RECENT_RECOVERY_WINDOW_SECONDS,
            'blockedProtocolDistribution' => $this->formatBlockedProtocolDistribution($blockedRows),
        ];
    }

    private function countRecentRecoveredGfwNodes(Collection $latestRows): int
    {
        $since = time() - self::GFW_RECENT_RECOVERY_WINDOW_SECONDS;
        $candidates = $latestRows
            ->filter(function ($row) use ($since): bool {
                return $row->status === ServerGfwCheck::STATUS_NORMAL
                    && $this->resolveGfwCheckTimestamp($row) >= $since;
            })
            ->values();

        if ($candidates->isEmpty()) {
            return 0;
        }

        // Resolve predecessors in one database round trip, anchored to the captured latest IDs.
        $previousStatus = DB::table('server_gfw_checks as previous_check')
            ->select('previous_check.status')
            ->whereColumn('previous_check.server_id', 'current_check.server_id')
            ->whereColumn('previous_check.id', '<', 'current_check.id')
            ->whereIn('previous_check.status', ServerGfwCheck::FINAL_STATUSES)
            ->orderByDesc('previous_check.id')
            ->limit(1);

        return DB::table('server_gfw_checks as current_check')
            ->whereIn('current_check.id', $candidates->pluck('id')->all())
            ->selectSub($previousStatus, 'previous_status')
            ->get()
            ->filter(static fn ($row): bool => $row->previous_status === ServerGfwCheck::STATUS_BLOCKED)
            ->count();
    }

    private function formatBlockedProtocolDistribution(Collection $blockedRows): array
    {
        $total = $blockedRows->count();
        if ($total <= 0) {
            return [];
        }

        return $blockedRows
            ->groupBy(function ($row): string {
                return Server::normalizeType((string) ($row->type ?? '')) ?: 'unknown';
            })
            ->map(function (Collection $items, string $type) use ($total): array {
                $count = $items->count();
                return [
                    'type' => $type,
                    'count' => $count,
                    'percentage' => round($count / $total * 100, 1),
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    private function resolveGfwCheckTimestamp($check): int
    {
        $checkedAt = (int) ($check->checked_at ?: 0);
        if ($checkedAt > 0) {
            return $checkedAt;
        }

        $updatedAt = $check->updated_at ?? null;
        if ($updatedAt instanceof \DateTimeInterface) {
            return $updatedAt->getTimestamp();
        }

        return (int) ($updatedAt ?: 0);
    }

    /** Both windows contain complete calendar days in the configured timezone. */
    protected function resolveTrafficRankComparisonWindow(int $startDate, int $endDate): array
    {
        $timezone = config('app.timezone', 'UTC');
        $start = CarbonImmutable::createFromTimestamp($startDate, $timezone)->startOfDay();
        $end = CarbonImmutable::createFromTimestamp($endDate, $timezone);
        $days = (int) $start->diffInDays($end);

        return ['start' => $start->subDays($days)->timestamp, 'end' => $start->timestamp];
    }

    /** Date strings are inclusive; legacy timestamps select their containing calendar days. */
    protected function resolveTrafficRankWindow(Request $request): array
    {
        $timezone = config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $start = $request->filled('start_date')
            ? CarbonImmutable::parse($request->input('start_date'), $timezone)->startOfDay()
            : ($request->filled('start_time')
                ? CarbonImmutable::createFromTimestamp((int) $request->input('start_time'), $timezone)->startOfDay()
                : $today->subDays(6));
        $end = $request->filled('end_date')
            ? CarbonImmutable::parse($request->input('end_date'), $timezone)->startOfDay()
            : ($request->filled('end_time')
                ? CarbonImmutable::createFromTimestamp((int) $request->input('end_time'), $timezone)->startOfDay()
                : $today);
        if ($end->lessThan($start)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['end_date' => 'End date must not precede start date.']);
        }

        return ['start' => $start->timestamp, 'end' => $end->addDay()->timestamp];
    }

    /**
     * Get traffic ranking data for nodes or users
     * 
     * @param Request $request
     * @return array
     */
    public function getTrafficRank(Request $request)
    {
        $request->validate([
            'type' => 'required|in:node,user',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'start_time' => 'nullable|integer|min:1000000000|max:9999999999',
            'end_time' => 'nullable|integer|min:1000000000|max:9999999999',
            'keyword' => 'nullable|string|max:255',
            'limit' => 'nullable|integer|in:10,20'
        ]);

        $type = (string) $request->input('type');
        $window = $this->resolveTrafficRankWindow($request);
        $startDate = $window['start'];
        $endDate = $window['end'];
        $limit = (int) $request->input('limit', 10);
        $keyword = $type === 'node' ? trim((string) $request->input('keyword', '')) : '';
        $comparisonWindow = $this->resolveTrafficRankComparisonWindow($startDate, $endDate);
        $previousStartDate = $comparisonWindow['start'];
        $previousEndDate = $comparisonWindow['end'];
        $cacheKey = CacheKey::get('ADMIN_DASHBOARD_TRAFFIC_RANK', sha1(implode(':', [
            'v2',
            $keyword,
            $type,
            $startDate,
            $endDate,
            $previousStartDate,
            $previousEndDate,
            $limit,
        ])));

        return Cache::remember($cacheKey, self::TRAFFIC_RANK_CACHE_TTL_SECONDS, function () use (
            $type,
            $startDate,
            $endDate,
            $previousStartDate,
            $previousEndDate,
            $limit,
            $keyword
        ): array {
            return $this->buildTrafficRank($type, $startDate, $endDate, $previousStartDate, $previousEndDate, $limit, $keyword);
        });
    }

    private function buildTrafficRank(string $type, int $startDate, int $endDate, int $previousStartDate, int $previousEndDate, int $limit, string $keyword): array
    {
        $isNodeRank = $type === 'node';
        $table = $isNodeRank ? 'v2_stat_server' : 'v2_stat_user';
        $idColumn = $isNodeRank ? 'server_id' : 'user_id';
        $nameTable = $isNodeRank ? 'v2_server' : 'v2_user';
        $nameColumn = $isNodeRank ? 'name' : 'email';
        $fallbackName = $isNodeRank ? 'Node' : 'User';

        $query = DB::table($table)
            ->where('record_type', 'd')
            ->where('record_at', '>=', $startDate)
            ->where('record_at', '<', $endDate);
        if ($isNodeRank && $keyword !== '') {
            // Escape LIKE wildcards so a keyword is always a literal substring.
            $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($keyword)) . '%';
            $query->whereIn($idColumn, DB::table($nameTable)->select('id')
                ->whereRaw("LOWER({$nameColumn}) LIKE ? ESCAPE '!'", [$pattern]));
        }

        $summary = [];
        if ($isNodeRank) {
            $totals = (clone $query)
                ->selectRaw('COALESCE(SUM(u), 0) as upload, COALESCE(SUM(d), 0) as download')
                ->selectRaw("COUNT(DISTINCT {$idColumn}) as matched_count")
                ->first();
            $summary['summary'] = [
                'upload' => (int) $totals->upload,
                'download' => (int) $totals->download,
                'total' => (int) $totals->upload + (int) $totals->download,
                'matchedCount' => (int) $totals->matched_count,
            ];
        }

        $currentData = (clone $query)
            ->selectRaw("{$idColumn} as id")
            ->selectRaw('COALESCE(SUM(u + d), 0) as value')
            ->groupBy($idColumn)
            ->orderByDesc('value')
            ->limit($limit)
            ->get();

        if ($currentData->isEmpty()) {
            return [
                'timestamp' => date('c'),
                'data' => [],
            ] + $summary;
        }

        $ids = $currentData->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $previousData = DB::table($table)
            ->selectRaw("{$idColumn} as id")
            ->selectRaw('COALESCE(SUM(u + d), 0) as value')
            ->where('record_type', 'd')
            ->whereIn($idColumn, $ids)
            ->where('record_at', '>=', $previousStartDate)
            ->where('record_at', '<', $previousEndDate)
            ->groupBy($idColumn)
            ->get()
            ->keyBy('id');
        $names = DB::table($nameTable)
            ->whereIn('id', $ids)
            ->pluck($nameColumn, 'id');

        $result = [];
        foreach ($currentData as $data) {
            $previousValue = isset($previousData[$data->id]) ? (int) $previousData[$data->id]->value : 0;
            $value = (int) $data->value;
            $change = $previousValue > 0 ? round(($value - $previousValue) / $previousValue * 100, 1) : 0;

            $result[] = [
                'id' => (string) $data->id,
                'name' => $names[$data->id] ?? "{$fallbackName} {$data->id}",
                'value' => $value,
                'previousValue' => $previousValue,
                'change' => $change,
                'timestamp' => date('c', $endDate)
            ];
        }

        return [
            'timestamp' => date('c'),
            'data' => $result
        ] + $summary;
    }
}
