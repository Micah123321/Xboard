<?php

namespace Tests\Unit;

use App\Models\Server;
use App\Models\User;
use App\Services\ServerBandwidthService;
use App\Services\ServerService;
use App\Services\ServerTrafficLimitService;
use App\Utils\CacheKey;
use Carbon\Carbon;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\TestCase;

class SubscriptionSnapshotPerformanceTest extends TestCase
{
    private Container $app;
    private Manager $db;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-04-17 12:00:00', 'UTC'));
        $this->app = new Container();
        Container::setInstance($this->app);
        $this->app->instance('app', $this->app);
        $this->app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $this->app->instance('cache', new CacheRepository(new ArrayStore()));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        Model::clearBootedModels();
        Model::unsetEventDispatcher();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $schema = $this->db->schema();
        $schema->create('v2_server', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('type')->default('socks');
            $t->string('name')->default('fixture');
            $t->string('host')->default('198.18.0.1');
            $t->string('port')->default('1080');
            $t->integer('server_port')->default(1080);
            $t->text('group_ids')->default('["1"]');
            $t->integer('parent_id')->nullable();
            $t->integer('machine_id')->nullable();
            $t->boolean('show')->default(true);
            $t->boolean('plan_restriction_enabled')->default(false);
            $t->text('allowed_plan_ids')->nullable();
            $t->integer('subscription_label_id')->nullable();
            $t->integer('u')->default(0);
            $t->integer('d')->default(0);
            $t->integer('sort')->default(0);
            $t->float('rate')->default(1);
            $t->integer('transfer_enable')->default(1000);
            $t->boolean('traffic_limit_enabled')->default(true);
            $t->string('traffic_limit_status')->default('normal');
            $t->string('traffic_limit_accounting_mode')->nullable();
            $t->integer('traffic_limit_reset_day')->default(1);
            $t->string('traffic_limit_reset_time')->default('00:00');
            $t->string('traffic_limit_timezone')->default('UTC');
            $t->integer('traffic_limit_last_reset_at')->nullable();
            $t->integer('traffic_limit_next_reset_at')->nullable();
            $t->integer('traffic_limit_suspended_at')->nullable();
        });
        $schema->create('v2_subscription_labels', function (Blueprint $t): void {
            $t->increments('id');
            $t->text('plan_ids');
        });
        $schema->create('v2_stat_server', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('server_id');
            $t->string('record_type')->default('d');
            $t->integer('record_at');
            $t->integer('u')->default(0);
            $t->integer('d')->default(0);
        });
        $bandwidth = Mockery::mock(ServerBandwidthService::class);
        $bandwidth->shouldReceive('filterAvailable')->andReturnUsing(fn ($servers) => $servers);
        $this->app->instance(ServerBandwidthService::class, $bandwidth);
        DB::enableQueryLog();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function node(array $attributes = []): Server
    {
        $id = DB::table('v2_server')->insertGetId($attributes);
        $node = Server::findOrFail($id);
        $this->app['cache']->put(CacheKey::get('SERVER_SOCKS_LAST_CHECK_AT', $id), time(), 3600);
        return $node;
    }

    private function user(): User
    {
        return (new User())->forceFill(['group_id' => 1, 'plan_id' => 10, 'uuid' => 'fixture-uuid']);
    }

    private function stat(Server $node, string $date, int $bytes): void
    {
        DB::table('v2_stat_server')->insert([
            'server_id' => $node->id, 'record_at' => Carbon::parse($date, 'UTC')->timestamp, 'u' => $bytes,
        ]);
    }

    public function test_subscription_calls_batch_builder_once_for_all_limited_servers(): void
    {
        $first = $this->node();
        $second = $this->node();
        $third = $this->node(['traffic_limit_enabled' => false]);
        $traffic = Mockery::mock(ServerTrafficLimitService::class);
        $traffic->shouldReceive('buildSnapshotsForServers')->once()
            ->with(Mockery::on(fn ($servers) => $servers->pluck('id')->all() === [$first->id, $second->id]))
            ->andReturn([$first->id => ['suspended' => false], $second->id => ['suspended' => true]]);
        $this->app->instance(ServerTrafficLimitService::class, $traffic);
        self::assertSame([$first->id, $third->id], array_column(ServerService::getAvailableServers($this->user()), 'id'));
    }

    public function test_subscription_batches_identical_scopes_and_preserves_hidden_sibling_usage(): void
    {
        $servers = [];
        for ($i = 0; $i < 12; $i++) {
            $servers[] = $this->node();
        }
        $hidden = $this->node(['group_ids' => '[2]', 'show' => false]);
        $this->stat($hidden, '2026-04-02', 1200);
        DB::flushQueryLog();
        self::assertSame([], ServerService::getAvailableServers($this->user()));
        $statQueries = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'v2_stat_server'));
        self::assertCount(1, $statQueries);
        $snapshots = (new ServerTrafficLimitService())->buildSnapshotsForServers(collect($servers));
        self::assertSame(1200, $snapshots[$servers[0]->id]['used']);
        self::assertContains($hidden->id, $snapshots[$servers[0]->id]['scope_node_ids']);
    }

    public function test_subscription_keeps_distinct_cycles_within_same_full_scope(): void
    {
        $month = $this->node(['traffic_limit_reset_day' => 1]);
        $rolling = $this->node(['traffic_limit_reset_day' => 15]);
        $hidden = $this->node(['group_ids' => '[2]', 'show' => false]);
        $this->stat($hidden, '2026-04-02', 1200);
        $this->stat($hidden, '2026-04-16', 100);
        DB::flushQueryLog();
        self::assertSame([$rolling->id], array_column(ServerService::getAvailableServers($this->user()), 'id'));
        self::assertCount(2, array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'v2_stat_server')));
        $snapshots = (new ServerTrafficLimitService())->buildSnapshotsForServers(collect([$month, $rolling]));
        self::assertSame(1300, $snapshots[$month->id]['used']);
        self::assertSame(100, $snapshots[$rolling->id]['used']);
        self::assertNotSame($snapshots[$month->id]['cycle_start_at'], $snapshots[$rolling->id]['cycle_start_at']);
    }

    public function test_subscription_machine_scope_includes_siblings_with_different_hosts(): void
    {
        $visible = $this->node(['machine_id' => 7, 'host' => '198.18.0.1']);
        $hidden = $this->node(['machine_id' => 7, 'host' => '198.18.0.2', 'show' => false]);
        $this->stat($hidden, '2026-04-10', 1200);
        self::assertSame([], ServerService::getAvailableServers($this->user()));
        $snapshots = (new ServerTrafficLimitService())->buildSnapshotsForServers(collect([$visible]));
        self::assertSame('machine:7', $snapshots[$visible->id]['scope_key']);
        self::assertSame(1200, $snapshots[$visible->id]['used']);
        self::assertContains($hidden->id, $snapshots[$visible->id]['scope_node_ids']);
    }
}
