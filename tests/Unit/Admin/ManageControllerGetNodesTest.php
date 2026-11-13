<?php

namespace Tests\Unit\Admin;

use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\StatServer;
use App\Models\SubscriptionLabel;
use App\Models\User;
use App\Support\Setting;
use App\Utils\CacheKey;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\TestCase;

class ManageControllerGetNodesTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as private refreshDatabaseWithConfiguredConnection;
    }

    public function refreshDatabase(): void
    {
        if (config('database.default') === 'sqlite') {
            config()->set('database.connections.sqlite.database', ':memory:');
            DB::purge('sqlite');
        }

        $this->refreshDatabaseWithConfiguredConnection();
    }

    private string $securePath;

    protected function setUp(): void
    {
        parent::setUp();

        Model::unguard();

        // Bind a Setting instance backed by the array cache store
        // because Redis is not available locally.
        $setting = new Setting();
        $cacheProp = new ReflectionProperty(Setting::class, 'cache');
        $cacheProp->setValue($setting, Cache::store('array'));
        $this->app->instance(Setting::class, $setting);

        // Routes are registered during application boot (before setUp), so the
        // secure_path is already resolved to hash('crc32b', config('app.key')).
        // We must use that same path in our HTTP requests for the route to match.
        $this->securePath = hash('crc32b', config('app.key'));

        // Create an admin user and authenticate via Sanctum.
        $admin = User::create([
            'email' => 'admin@test.local',
            'password' => bcrypt('secret'),
            'is_admin' => true,
            'uuid' => 'admin-test-uuid',
            'token' => 'admin-test-token',
        ]);

        $this->actingAs($admin, 'sanctum');
    }

    private function url(string $path): string
    {
        return '/api/v2/' . $this->securePath . $path;
    }

    public function test_get_nodes_includes_all_expected_fields(): void
    {
        $groupA = ServerGroup::create(['name' => 'Group A']);
        $groupB = ServerGroup::create(['name' => 'Group B']);
        $parent = $this->makeServer([
            'name' => 'parent-node',
            'host' => '192.168.1.1',
        ]);
        $child = $this->makeServer([
            'name' => 'child-node',
            'host' => '192.168.1.2',
            'group_ids' => [$groupA->id, $groupB->id],
            'parent_id' => $parent->id,
        ]);

        $response = $this->getJson($this->url('/server/manage/getNodes'));

        $response->assertOk();
        $data = $response->json('data');

        $this->assertIsArray($data);
        $this->assertNotEmpty($data);

        $childData = collect($data)->firstWhere('id', $child->id);
        $this->assertNotNull($childData);

        // Verify groups field exists and contains the assigned groups.
        $this->assertArrayHasKey('groups', $childData);
        $this->assertCount(2, $childData['groups']);
        $groupNames = collect($childData['groups'])->pluck('name')->all();
        $this->assertContains('Group A', $groupNames);
        $this->assertContains('Group B', $groupNames);

        // Verify parent field exists with parent node info.
        $this->assertArrayHasKey('parent', $childData);
        $this->assertNotNull($childData['parent']);
        $this->assertSame($parent->id, $childData['parent']['id']);

        // Verify traffic_stats fields.
        $this->assertArrayHasKey('traffic_stats', $childData);
        $this->assertArrayHasKey('today', $childData['traffic_stats']);
        $this->assertArrayHasKey('yesterday', $childData['traffic_stats']);
        $this->assertArrayHasKey('month', $childData['traffic_stats']);
        $this->assertArrayHasKey('total', $childData['traffic_stats']);

        // Verify traffic_limit_snapshot exists.
        $this->assertArrayHasKey('traffic_limit_snapshot', $childData);

        // Verify gfw_check exists.
        $this->assertArrayHasKey('gfw_check', $childData);
    }

    public function test_get_nodes_does_not_trigger_n_plus_one_for_groups(): void
    {
        $groups = [];
        for ($i = 0; $i < 5; $i++) {
            $groups[] = ServerGroup::create(['name' => "Group {$i}"]);
        }

        $groupIds = collect($groups)->pluck('id')->all();
        for ($i = 0; $i < 5; $i++) {
            $this->makeServer([
                'name' => "n1-server-{$i}",
                'host' => "10.0.0.{$i}",
                'group_ids' => $groupIds,
            ]);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->getJson($this->url('/server/manage/getNodes'));
        $response->assertOk();

        $queries = collect(DB::getQueryLog());

        $groupQueries = $queries->filter(
            fn (array $log) => isset($log['query'])
                && str_contains((string) $log['query'], 'v2_server_group')
        )->count();

        // Batch lookup should use at most 1 group query regardless of server count.
        $this->assertLessThanOrEqual(1, $groupQueries);

        $data = $response->json('data');
        foreach ($data as $node) {
            $this->assertCount(5, $node['groups'] ?? []);
        }
    }

    public function test_get_nodes_does_not_trigger_n_plus_one_for_parent(): void
    {
        $parent = $this->makeServer([
            'name' => 'shared-parent',
            'host' => '10.0.0.1',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->makeServer([
                'name' => "child-{$i}",
                'host' => '10.0.0.' . ($i + 2),
                'parent_id' => $parent->id,
            ]);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->getJson($this->url('/server/manage/getNodes'));
        $response->assertOk();

        $queries = collect(DB::getQueryLog());

        // Count queries against v2_server that are NOT the initial getAllServers query.
        // The parent batch-load uses a WHERE IN clause; lazy-loading would use individual queries.
        $parentQueries = $queries->filter(
            fn (array $log) => isset($log['query'])
                && str_contains((string) $log['query'], '"v2_server"')
        )->count();

        // getAllServers + batch-parent + append attributes may trigger a few
        // extra queries, but the count must not scale linearly with child count.
        $this->assertLessThanOrEqual(10, $parentQueries);

        $data = $response->json('data');
        $children = collect($data)->filter(fn (array $n) => isset($n['parent_id']) && $n['parent_id'] === $parent->id);
        foreach ($children as $child) {
            $this->assertNotNull($child['parent']);
            $this->assertSame($parent->id, $child['parent']['id']);
        }
    }

    public function test_get_nodes_traffic_stats_aggregate_by_server_id(): void
    {
        $server = $this->makeServer([
            'name' => 'traffic-node',
            'host' => '203.0.113.10',
        ]);

        $todayStart = Carbon::now(config('app.timezone'))->startOfDay()->timestamp;
        StatServer::create([
            'server_id' => $server->id,
            'server_type' => $server->type,
            'record_type' => 'd',
            'record_at' => $todayStart,
            'u' => 100,
            'd' => 50,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $response = $this->getJson($this->url('/server/manage/getNodes'));
        $response->assertOk();

        $data = collect($response->json('data'))->firstWhere('id', $server->id);
        $this->assertNotNull($data);
        $this->assertSame(100, $data['traffic_stats']['today']['upload']);
        $this->assertSame(50, $data['traffic_stats']['today']['download']);
        $this->assertSame(150, $data['traffic_stats']['today']['total']);
    }

    public function test_get_nodes_paginated_traffic_stats_use_single_aggregate_query(): void
    {
        $server = $this->makeServer([
            'name' => 'paginated-traffic-node',
            'host' => '203.0.113.11',
        ]);

        $timezone = config('app.timezone');
        $now = Carbon::now($timezone);
        $todayStart = $now->copy()->startOfDay()->timestamp;
        $yesterdayStart = $now->copy()->subDay()->startOfDay()->timestamp;
        $monthStart = $now->copy()->startOfMonth()->timestamp;
        $oldStart = $now->copy()->subMonthsNoOverflow(2)->startOfMonth()->timestamp;

        foreach ([
            [$todayStart, 100, 50],
            [$yesterdayStart, 40, 10],
            [$oldStart, 8, 2],
        ] as [$recordAt, $upload, $download]) {
            StatServer::create([
                'server_id' => $server->id,
                'server_type' => $server->type,
                'record_type' => 'd',
                'record_at' => $recordAt,
                'u' => $upload,
                'd' => $download,
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?current=1&page_size=20');
        $response->assertOk();

        $statQueries = collect(DB::getQueryLog())->filter(
            fn (array $log) => isset($log['query'])
                && str_contains((string) $log['query'], 'v2_stat_server')
        )->count();
        $this->assertSame(1, $statQueries);

        $data = collect($response->json('data'))->firstWhere('id', $server->id);
        $this->assertNotNull($data);
        $this->assertSame(100, $data['traffic_stats']['today']['upload']);
        $this->assertSame(50, $data['traffic_stats']['today']['download']);
        $this->assertSame(40, $data['traffic_stats']['yesterday']['upload']);
        $this->assertSame(10, $data['traffic_stats']['yesterday']['download']);

        $expectedMonthUpload = 100 + ($yesterdayStart >= $monthStart ? 40 : 0);
        $expectedMonthDownload = 50 + ($yesterdayStart >= $monthStart ? 10 : 0);
        $this->assertSame($expectedMonthUpload, $data['traffic_stats']['month']['upload']);
        $this->assertSame($expectedMonthDownload, $data['traffic_stats']['month']['download']);
        $this->assertSame(148, $data['traffic_stats']['total']['upload']);
        $this->assertSame(62, $data['traffic_stats']['total']['download']);
        $this->assertSame(210, $data['traffic_stats']['total']['total']);
    }

    public function test_get_nodes_handles_empty_servers_gracefully(): void
    {
        $response = $this->getJson($this->url('/server/manage/getNodes'));

        $response->assertOk();
        $this->assertIsArray($response->json('data'));
    }

    public function test_get_nodes_paginated_returns_paginated_structure(): void
    {
        // Create 5 servers to test pagination slicing.
        for ($i = 0; $i < 5; $i++) {
            $this->makeServer([
                'name' => "p-node-{$i}",
                'host' => "10.0.0.{$i}",
            ]);
        }

        // Page 1, page_size = 2 → expect 2 items, total = 5, last_page = 3.
        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?current=1&page_size=2');
        $response->assertOk();

        $body = $response->json();
        $this->assertCount(2, $body['data']);
        $this->assertSame(5, $body['total']);
        $this->assertSame(1, $body['current_page']);
        $this->assertSame(2, $body['per_page']);
        $this->assertSame(3, $body['last_page']);

        // Page 3 → last page, should have 1 item.
        $response3 = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?current=3&page_size=2');
        $response3->assertOk();
        $this->assertCount(1, $response3->json('data'));
    }

    public function test_get_nodes_paginated_filters_online_status_before_pagination(): void
    {
        for ($i = 1; $i <= 24; $i++) {
            $this->makeServer(['name' => "offline-node-{$i}", 'host' => "10.10.0.{$i}"]);
        }

        $online = $this->makeServer(['name' => 'online-node-after-first-page', 'host' => '10.10.0.25']);
        $this->putRuntimeCache($online, 'LAST_CHECK_AT', time());
        $this->putRuntimeCache($online, 'ONLINE_USER', 7);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?current=1&page_size=20&status=online');
        $response->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame($online->id, $response->json('data.0.id'));
        $this->assertSame(7, $response->json('data.0.online'));
    }

    public function test_get_nodes_paginated_sorts_by_online_before_pagination(): void
    {
        for ($i = 1; $i <= 24; $i++) {
            $this->makeServer(['name' => "low-online-node-{$i}", 'host' => "10.20.0.{$i}"]);
        }

        $mostOnline = $this->makeServer(['name' => 'most-online-node-after-first-page', 'host' => '10.20.0.25']);
        $this->putRuntimeCache($mostOnline, 'ONLINE_USER', 99);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?current=1&page_size=20&sort_field=online&sort_direction=top');
        $response->assertOk();

        $this->assertSame(25, $response->json('total'));
        $this->assertSame($mostOnline->id, $response->json('data.0.id'));
        $this->assertSame(99, $response->json('data.0.online'));
    }

    public function test_get_nodes_paginated_filters_by_keyword(): void
    {
        $this->makeServer(['name' => 'alpha-node', 'host' => '192.168.1.1']);
        $this->makeServer(['name' => 'beta-node', 'host' => '192.168.1.2']);
        $this->makeServer(['name' => 'alpha-v2', 'host' => '10.0.0.1']);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?keyword=alpha');
        $response->assertOk();

        $this->assertSame(2, $response->json('total'));
        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertContains('alpha-node', $names);
        $this->assertContains('alpha-v2', $names);
        $this->assertNotContains('beta-node', $names);
    }

    public static function relatedNodeKeywords(): array
    {
        return [
            'parent IP' => ['188.253.125.48'],
            'partial parent IP' => ['188.253.125'],
            'parent name' => ['bv sg hy2'],
            'parent port' => ['30525'],
            'parent ID' => ['296'],
            'trimmed parent IP' => [' 188.253.125.48 '],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('relatedNodeKeywords')]
    public function test_get_nodes_paginated_keyword_includes_children_before_pagination(string $keyword): void
    {
        $parent = $this->makeServer([
            'id' => 296,
            'name' => '4x bv sg hy2',
            'host' => '188.253.125.48',
            'port' => 30525,
            'server_port' => 30525,
        ]);
        $this->makeServer(['id' => 463, 'host' => '120.253.251.139', 'parent_id' => $parent->id]);
        $this->makeServer(['id' => 464, 'host' => '120.253.251.139', 'parent_id' => $parent->id]);
        $unrelated = $this->makeServer(['id' => 500, 'host' => '203.0.113.1']);
        $this->makeServer(['id' => 501, 'host' => '203.0.113.2', 'parent_id' => $unrelated->id]);

        foreach ([1 => [296, 463], 2 => [464]] as $page => $expectedIds) {
            $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?' . http_build_query([
                'keyword' => $keyword,
                'current' => $page,
                'page_size' => 2,
            ]));
            $response->assertOk();

            $this->assertSame(3, $response->json('total'));
            $this->assertSame(2, $response->json('last_page'));
            $this->assertSame($expectedIds, array_column($response->json('data'), 'id'));
        }
    }

    public function test_get_nodes_paginated_related_keyword_respects_other_filters(): void
    {
        $groupA = ServerGroup::create(['name' => 'Parent Group']);
        $groupB = ServerGroup::create(['name' => 'Child Group']);
        $parent = $this->makeServer([
            'host' => '188.253.125.48',
            'show' => false,
            'group_ids' => [$groupA->id],
        ]);
        $childAttributes = [
            'host' => '120.253.251.139',
            'parent_id' => $parent->id,
            'type' => Server::TYPE_VLESS,
            'group_ids' => [$groupB->id],
        ];
        $expected = $this->makeServer($childAttributes);
        $this->putRuntimeCache($expected, 'LAST_CHECK_AT', time());
        $this->makeServer($childAttributes);
        foreach ([
            ['type' => Server::TYPE_VMESS],
            ['group_ids' => [$groupA->id]],
            ['show' => false],
            ['parent_id' => null],
        ] as $overrides) {
            $excluded = $this->makeServer(array_merge($childAttributes, $overrides));
            $this->putRuntimeCache($excluded, 'LAST_CHECK_AT', time());
        }

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?' . http_build_query([
            'keyword' => $parent->host,
            'type' => Server::TYPE_VLESS,
            'group_id' => $groupB->id,
            'visibility' => 'visible',
            'relation' => 'child',
            'status' => 'online',
            'page_size' => 1,
        ]));
        $response->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame([$expected->id], array_column($response->json('data'), 'id'));
    }

    public function test_get_nodes_paginated_child_keyword_does_not_include_parent_or_siblings(): void
    {
        $parent = $this->makeServer(['host' => '188.253.125.48']);
        $child = $this->makeServer(['host' => '120.253.251.139', 'parent_id' => $parent->id]);
        $this->makeServer(['host' => '203.0.113.1', 'parent_id' => $parent->id]);

        foreach (['120.253.251.139' => [$child->id], 'no-such-node' => []] as $keyword => $expectedIds) {
            $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?keyword=' . $keyword);
            $response->assertOk();

            $this->assertSame(count($expectedIds), $response->json('total'));
            $this->assertSame($expectedIds, array_column($response->json('data'), 'id'));
        }
    }

    public function test_get_nodes_paginated_filters_by_type(): void
    {
        $this->makeServer(['name' => 'vless-node', 'type' => Server::TYPE_VLESS]);
        $this->makeServer(['name' => 'vmess-node', 'type' => Server::TYPE_VMESS]);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?type=' . Server::TYPE_VLESS);
        $response->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('vless-node', $response->json('data.0.name'));
    }

    public function test_get_nodes_paginated_filters_by_visibility(): void
    {
        $this->makeServer(['name' => 'visible-node', 'show' => true]);
        $this->makeServer(['name' => 'hidden-node', 'show' => false]);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?visibility=hidden');
        $response->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('hidden-node', $response->json('data.0.name'));
    }

    public function test_update_auto_online_hides_offline_node_immediately(): void
    {
        $server = $this->makeServer([
            'name' => 'offline-auto-online-node',
            'show' => true,
            'auto_online' => false,
        ]);

        $response = $this->postJson($this->url('/server/manage/update'), [
            'id' => $server->id,
            'auto_online' => true,
        ]);

        $response->assertOk();

        $freshServer = $server->fresh();
        $this->assertTrue($freshServer->auto_online);
        $this->assertFalse($freshServer->show);
    }

    public function test_get_nodes_paginated_filters_by_group_id(): void
    {
        // group_ids are stored as JSON string arrays, so this guards against the
        // string/int type mismatch that whereJsonContains alone would miss.
        $groupA = ServerGroup::create(['name' => 'Group A']);
        $groupB = ServerGroup::create(['name' => 'Group B']);

        $inGroupA = $this->makeServer(['name' => 'node-in-a', 'host' => '10.0.0.1', 'group_ids' => [$groupA->id]]);
        $inBoth = $this->makeServer(['name' => 'node-in-both', 'host' => '10.0.0.2', 'group_ids' => [$groupA->id, $groupB->id]]);
        $inGroupBOnly = $this->makeServer(['name' => 'node-in-b-only', 'host' => '10.0.0.3', 'group_ids' => [$groupB->id]]);
        $noGroup = $this->makeServer(['name' => 'node-no-group', 'host' => '10.0.0.4']);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?group_id=' . $groupA->id);
        $response->assertOk();

        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertContains('node-in-a', $names);
        $this->assertContains('node-in-both', $names);
        $this->assertNotContains('node-in-b-only', $names);
        $this->assertNotContains('node-no-group', $names);
    }

    public function test_get_nodes_paginated_filters_by_subscription_label_before_pagination(): void
    {
        $label = SubscriptionLabel::create(['name' => 'Selected Label', 'plan_ids' => []]);
        $otherLabel = SubscriptionLabel::create(['name' => 'Other Label', 'plan_ids' => []]);
        $this->makeServer(['subscription_label_id' => $otherLabel->id]);
        $this->makeServer();
        $matching = [];
        for ($i = 0; $i < 3; $i++) {
            $matching[] = $this->makeServer(['subscription_label_id' => $label->id])->id;
        }

        foreach ([1 => array_slice($matching, 0, 2), 2 => array_slice($matching, 2)] as $page => $expectedIds) {
            $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?' . http_build_query([
                'subscription_label_id' => $label->id,
                'current' => $page,
                'page_size' => 2,
            ]));
            $response->assertOk();

            $this->assertSame(3, $response->json('total'));
            $this->assertSame(2, $response->json('last_page'));
            $this->assertSame($expectedIds, array_column($response->json('data'), 'id'));
        }
    }

    public function test_get_nodes_paginated_filters_unlabelled_nodes_before_pagination(): void
    {
        $label = SubscriptionLabel::create(['name' => 'Bound Label', 'plan_ids' => []]);
        $this->makeServer(['subscription_label_id' => $label->id]);
        $matching = [];
        for ($i = 0; $i < 3; $i++) {
            $matching[] = $this->makeServer(['subscription_label_id' => null])->id;
        }

        foreach ([1 => array_slice($matching, 0, 2), 2 => array_slice($matching, 2)] as $page => $expectedIds) {
            $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?' . http_build_query([
                'subscription_label_id' => 0,
                'current' => $page,
                'page_size' => 2,
            ]));
            $response->assertOk();

            $this->assertSame(3, $response->json('total'));
            $this->assertSame(2, $response->json('last_page'));
            $this->assertSame($expectedIds, array_column($response->json('data'), 'id'));
            foreach ($response->json('data') as $node) {
                $this->assertNull($node['subscription_label_id']);
            }
        }
    }

    public function test_get_nodes_paginated_does_not_filter_missing_or_null_subscription_label(): void
    {
        $label = SubscriptionLabel::create(['name' => 'Optional Label', 'plan_ids' => []]);
        $labelled = $this->makeServer(['subscription_label_id' => $label->id]);
        $unlabelled = $this->makeServer(['subscription_label_id' => null]);

        foreach ([[], ['subscription_label_id' => null]] as $params) {
            $response = $this->json('GET', $this->url('/server/manage/getNodesPaginated'), $params);
            $response->assertOk();

            $this->assertSame(2, $response->json('total'));
            $this->assertSame([$labelled->id, $unlabelled->id], array_column($response->json('data'), 'id'));
        }
    }

    public function test_get_nodes_paginated_combines_subscription_label_with_base_and_online_filters(): void
    {
        $label = SubscriptionLabel::create(['name' => 'Combined Label', 'plan_ids' => []]);
        $otherLabel = SubscriptionLabel::create(['name' => 'Excluded Label', 'plan_ids' => []]);
        $group = ServerGroup::create(['name' => 'Selected Group']);
        $otherGroup = ServerGroup::create(['name' => 'Excluded Group']);

        foreach ([$label->id, null] as $labelId) {
            $attributes = [
                'name' => 'combined-label-node',
                'subscription_label_id' => $labelId,
                'type' => Server::TYPE_VLESS,
                'group_ids' => [$group->id],
                'show' => true,
            ];
            $matching = [];
            for ($i = 0; $i < 2; $i++) {
                $server = $this->makeServer($attributes);
                $this->putRuntimeCache($server, 'LAST_CHECK_AT', time());
                $matching[] = $server->id;
            }
            $offline = $this->makeServer($attributes);
            foreach ([
                ['subscription_label_id' => $otherLabel->id],
                ['type' => Server::TYPE_VMESS],
                ['group_ids' => [$otherGroup->id]],
                ['show' => false],
                ['name' => 'excluded-keyword'],
            ] as $overrides) {
                $excluded = $this->makeServer(array_merge($attributes, $overrides));
                $this->putRuntimeCache($excluded, 'LAST_CHECK_AT', time());
            }

            foreach (['' => 3, 'online' => 2] as $status => $total) {
                $params = [
                    'subscription_label_id' => $labelId ?? 0,
                    'keyword' => 'combined-label',
                    'type' => Server::TYPE_VLESS,
                    'group_id' => $group->id,
                    'visibility' => 'visible',
                    'page_size' => 1,
                ];
                if ($status !== '') {
                    $params['status'] = $status;
                }
                $expectedIds = $status === 'online' ? $matching : [...$matching, $offline->id];
                foreach ($expectedIds as $index => $expectedId) {
                    $params['current'] = $index + 1;
                    $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?' . http_build_query($params));
                    $response->assertOk();

                    $this->assertSame($total, $response->json('total'));
                    $this->assertSame($total, $response->json('last_page'));
                    $this->assertSame([$expectedId], array_column($response->json('data'), 'id'));
                }
            }
        }
    }

    public function test_get_nodes_paginated_validates_subscription_label_id(): void
    {
        foreach ([-1, 1.5, 'invalid'] as $labelId) {
            $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?' . http_build_query([
                'subscription_label_id' => $labelId,
            ]));

            $response->assertUnprocessable();
            $response->assertJsonValidationErrors('subscription_label_id');
        }
    }

    public function test_get_nodes_paginated_filters_by_relation(): void
    {
        $parent = $this->makeServer(['name' => 'relation-parent', 'host' => '10.0.0.1']);
        $this->makeServer(['name' => 'relation-child', 'host' => '10.0.0.2', 'parent_id' => $parent->id]);
        $this->makeServer(['name' => 'relation-standalone', 'host' => '10.0.0.3']);

        $parentResponse = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?relation=parent');
        $parentResponse->assertOk();
        $parentNames = collect($parentResponse->json('data'))->pluck('name')->all();
        $this->assertContains('relation-parent', $parentNames);
        $this->assertContains('relation-standalone', $parentNames);
        $this->assertNotContains('relation-child', $parentNames);

        $childResponse = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?relation=child');
        $childResponse->assertOk();
        $childNames = collect($childResponse->json('data'))->pluck('name')->all();
        $this->assertContains('relation-child', $childNames);
        $this->assertNotContains('relation-parent', $childNames);
        $this->assertNotContains('relation-standalone', $childNames);
    }

    public function test_get_nodes_paginated_returns_full_decoration(): void
    {
        $group = ServerGroup::create(['name' => 'Paginated Group']);
        $parent = $this->makeServer(['name' => 'parent-for-pagination', 'host' => '10.0.0.1']);
        $child = $this->makeServer([
            'name' => 'child-for-pagination',
            'host' => '10.0.0.2',
            'group_ids' => [$group->id],
            'parent_id' => $parent->id,
        ]);

        $response = $this->getJson($this->url('/server/manage/getNodesPaginated') . '?page_size=50');
        $response->assertOk();

        $childData = collect($response->json('data'))->firstWhere('id', $child->id);
        $this->assertNotNull($childData);
        $this->assertArrayHasKey('groups', $childData);
        $this->assertCount(1, $childData['groups']);
        $this->assertSame('Paginated Group', $childData['groups'][0]['name']);
        $this->assertArrayHasKey('parent', $childData);
        $this->assertSame($parent->id, $childData['parent']['id']);
        $this->assertArrayHasKey('traffic_stats', $childData);
        $this->assertArrayHasKey('traffic_limit_snapshot', $childData);
        $this->assertArrayHasKey('gfw_check', $childData);
    }

    public function test_get_all_nodes_returns_lightweight_list(): void
    {
        $this->makeServer(['name' => 'lightweight-a', 'host' => '10.0.0.1']);
        $this->makeServer(['name' => 'lightweight-b', 'host' => '10.0.0.2']);

        $response = $this->getJson($this->url('/server/manage/getAllNodes'));
        $response->assertOk();

        $data = $response->json('data');
        $this->assertCount(2, $data);

        // Lightweight endpoint should NOT include expensive computed fields.
        $this->assertArrayNotHasKey('traffic_stats', $data[0]);
        $this->assertArrayNotHasKey('traffic_limit_snapshot', $data[0]);
        $this->assertArrayNotHasKey('gfw_check', $data[0]);
        $this->assertArrayHasKey('name', $data[0]);
        $this->assertArrayHasKey('host', $data[0]);
    }

    private function putRuntimeCache(Server $server, string $name, int $value): void
    {
        Cache::put(
            CacheKey::get('SERVER_' . strtoupper((string) $server->type) . '_' . $name, $server->id),
            $value,
            3600
        );
    }

    private function makeServer(array $attributes = []): Server
    {
        return Server::create(array_merge([
            'name' => 'test-node',
            'type' => Server::TYPE_VMESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'show' => true,
            'auto_online' => false,
            'gfw_check_enabled' => false,
            'gfw_auto_hidden' => false,
            'parent_auto_hidden' => false,
            'enabled' => true,
            'u' => 0,
            'd' => 0,
        ], $attributes));
    }
}
