<?php

namespace Tests\Unit;

use App\Jobs\TrafficBillingJob;
use App\Models\Server;
use App\Services\ServerTrafficLimitService;
use App\Utils\CacheKey;
use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\ServerTrafficLimitTestCase;

class ServerTrafficAccountingTest extends ServerTrafficLimitTestCase
{
    private const GIB = 1073741824;
    private ServerTrafficLimitService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-14 02:36:00', 'Asia/Shanghai'));
        Container::getInstance()->instance('db.schema', DB::connection()->getSchemaBuilder());
        $this->migration()->up();
        $this->service = new ServerTrafficLimitService();
    }

    private function migration(): object
    {
        return require __DIR__ . '/../../database/migrations/2026_11_14_000001_add_traffic_limit_accounting_mode.php';
    }

    private function server(array $attributes = []): Server
    {
        $id = DB::table('v2_server')->insertGetId(array_replace([
            'type' => 'vmess', 'host' => 'node.example',
            'traffic_limit_enabled' => true, 'transfer_enable' => 450 * self::GIB,
            'traffic_limit_reset_day' => 18, 'traffic_limit_reset_time' => '00:00',
            'traffic_limit_timezone' => 'Asia/Shanghai',
            'traffic_limit_accounting_mode' => 'bidirectional',
        ], $attributes));
        return Server::findOrFail($id);
    }

    private function stat(Server $server, int $upload = 23, int $download = 211): void
    {
        DB::table('v2_stat_server')->insert([
            'server_id' => $server->id, 'record_type' => 'd',
            'record_at' => Carbon::now()->startOfDay()->timestamp,
            'u' => $upload * self::GIB, 'd' => $download * self::GIB,
        ]);
    }

    private function runtime(Server $server, array $attributes = []): array
    {
        $metrics = array_replace([
            'accounting_mode' => 'bidirectional', 'limit' => $server->transfer_enable,
            'used' => 480 * self::GIB, 'suspended' => false,
            'last_reset_at' => $this->service->calculateCurrentCycleStartAt($server)->timestamp,
            'next_reset_at' => $this->service->calculateNextResetAt($server)->timestamp,
        ], $attributes);
        Cache::put(CacheKey::get('SERVER_VMESS_METRICS', $server->id), ['traffic_limit' => $metrics], 300);
        return $metrics;
    }

    public function test_bidirectional_quota_counts_forwarding_legs_without_rewriting_history(): void
    {
        $server = $this->server(['u' => 51 * self::GIB, 'd' => 409 * self::GIB]);
        $this->stat($server);
        $history = DB::table('v2_stat_server')->first();
        $snapshot = $this->service->buildTrafficLimitSnapshot($server);
        self::assertSame(468 * self::GIB, $snapshot['used']);
        self::assertSame('bidirectional', $snapshot['accounting_mode']);
        self::assertTrue($snapshot['suspended']);
        self::assertSame(100, $snapshot['percent']);
        self::assertSame(468 * self::GIB, $this->service->buildNodeConfig($server)['current_used']);
        self::assertSame('bidirectional', $this->service->buildNodeConfig($server)['accounting_mode']);
        self::assertEquals($history, DB::table('v2_stat_server')->first());
        self::assertSame(51 * self::GIB, $server->fresh()->u);
        self::assertSame(409 * self::GIB, $server->fresh()->d);
    }

    public function test_matching_runtime_usage_is_already_converted(): void
    {
        $server = $this->server(['transfer_enable' => 600 * self::GIB]);
        $this->stat($server);
        $metrics = $this->runtime($server);
        self::assertSame(480 * self::GIB, $this->service->buildNodeConfig($server)['current_used']);
        $applied = $this->service->applyRuntimeMetrics($server, $metrics);
        self::assertSame(480 * self::GIB, $applied['used']);
        self::assertSame('bidirectional', $applied['accounting_mode']);
        self::assertFalse($applied['suspended']);
    }

    public function test_old_proxy_metrics_do_not_override_or_suspend_bidirectional_quota(): void
    {
        $server = $this->server(['transfer_enable' => 600 * self::GIB]);
        $this->stat($server);
        $metrics = $this->runtime($server, ['accounting_mode' => 'proxy', 'used' => 900 * self::GIB, 'suspended' => true]);
        unset($metrics['accounting_mode']);
        $applied = $this->service->applyRuntimeMetrics($server, $metrics);
        self::assertSame(468 * self::GIB, $applied['used']);
        self::assertFalse($applied['suspended']);
        self::assertFalse($this->service->buildTrafficLimitSnapshot($server)['suspended']);
    }

    public function test_switching_back_to_proxy_ignores_previous_double_unit(): void
    {
        $server = $this->server(['traffic_limit_accounting_mode' => 'proxy']);
        $this->stat($server);
        $this->runtime($server, ['suspended' => true]);
        $snapshot = $this->service->buildTrafficLimitSnapshot($server);
        self::assertSame(234 * self::GIB, $snapshot['used']);
        self::assertSame('proxy', $snapshot['accounting_mode']);
        self::assertFalse($snapshot['suspended']);
    }

    public function test_shared_scope_cache_stays_raw_and_each_quota_uses_its_own_unit(): void
    {
        $double = $this->server(['machine_id' => 7]);
        $single = $this->server(['machine_id' => 7, 'host' => 'other.example', 'traffic_limit_accounting_mode' => 'proxy']);
        $this->stat($double, 10, 90);
        $this->stat($single, 20, 80);
        $this->runtime($double, ['used' => 420 * self::GIB]);
        $this->runtime($single, ['accounting_mode' => 'proxy', 'used' => 210 * self::GIB]);
        foreach ([collect([$double, $single]), collect([$single, $double])] as $servers) {
            $snapshots = $this->service->buildSnapshotsForServers($servers);
            self::assertSame(420 * self::GIB, $snapshots[$double->id]['used']);
            self::assertSame(210 * self::GIB, $snapshots[$single->id]['used']);
        }
        Cache::flush();
        $snapshots = $this->service->buildSnapshotsForServers(collect([$double]));
        self::assertSame(400 * self::GIB, $snapshots[$double->id]['used']);
        self::assertSame([$double->id, $single->id], $snapshots[$double->id]['scope_node_ids']);
    }

    public function test_reconciliation_uses_converted_cycle_baseline_and_preserves_history(): void
    {
        $server = $this->server();
        $this->stat($server);
        $this->runtime($server, ['used' => 900 * self::GIB]);
        $rows = $this->service->reconcileServerUsage($server, notifyNode: false);
        self::assertSame(468 * self::GIB, $rows[0]['used']);
        self::assertSame(468 * self::GIB, $this->service->buildNodeConfig($server->fresh())['current_used']);
        self::assertSame('suspended', $server->fresh()->traffic_limit_status);
        self::assertSame(23 * self::GIB, DB::table('v2_stat_server')->value('u'));
    }

    public function test_empty_cycle_and_disabled_quota_do_not_reuse_historical_bytes(): void
    {
        $server = $this->server(['u' => 500 * self::GIB]);
        self::assertSame(0, $this->service->buildNodeConfig($server)['current_used']);
        $server->traffic_limit_enabled = false;
        self::assertFalse($this->service->buildNodeConfig($server)['enabled']);
        self::assertSame(0, $this->service->buildNodeConfig($server)['current_used']);
    }

    public function test_conversion_saturates_instead_of_overflowing(): void
    {
        $server = new Server([
            'traffic_limit_enabled' => true, 'transfer_enable' => PHP_INT_MAX,
            'traffic_limit_accounting_mode' => 'bidirectional',
            'u' => intdiv(PHP_INT_MAX, 2) + 1, 'd' => 0,
        ]);
        self::assertSame(PHP_INT_MAX, $this->service->buildNodeConfig($server)['current_used']);
    }

    public function test_migration_is_idempotent_defaults_to_proxy_and_can_roll_back(): void
    {
        $this->migration()->up();
        $id = DB::table('v2_server')->insertGetId(['type' => 'vmess', 'host' => 'legacy.example']);
        self::assertSame('proxy', DB::table('v2_server')->where('id', $id)->value('traffic_limit_accounting_mode'));
        $this->migration()->down();
        self::assertFalse(DB::connection()->getSchemaBuilder()->hasColumn('v2_server', 'traffic_limit_accounting_mode'));
        $this->migration()->down();
        $this->migration()->up();
        self::assertSame('proxy', DB::table('v2_server')->where('id', $id)->value('traffic_limit_accounting_mode'));
    }

    public function test_billing_retry_keeps_user_rate_and_raw_node_statistics_separate_from_quota(): void
    {
        $schema = DB::connection()->getSchemaBuilder();
        $schema->create('v2_user', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->bigInteger('t')->nullable();
        });
        $schema->create('v2_traffic_report', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('node_id');
            $table->string('report_id');
            $table->string('payload_hash');
            $table->bigInteger('received_at');
            $table->bigInteger('billed_at');
            $table->text('billing_snapshot');
            $table->unique(['node_id', 'report_id']);
        });
        $schema->create('v2_stat_user', function (Blueprint $table): void {
            $table->increments('id');
            foreach (['server_id', 'user_id', 'record_at', 'u', 'd', 'created_at', 'updated_at'] as $name) $table->bigInteger($name);
            $table->string('server_type');
            $table->string('record_type');
            $table->double('server_rate');
        });
        DB::table('v2_user')->insert(['id' => 1]);
        $server = $this->server(['rate' => '1.5', 'transfer_enable' => 450]);
        $job = new TrafficBillingJob($server->toArray(), [1 => [24, 210]], 'vmess', Carbon::now()->timestamp, 'accounting-e2e');
        self::assertTrue($job->settle());
        self::assertFalse($job->settle());
        self::assertSame(36, DB::table('v2_user')->value('u'));
        self::assertSame(315, DB::table('v2_user')->value('d'));
        self::assertSame(24, $server->fresh()->u);
        self::assertSame(210, $server->fresh()->d);
        self::assertSame(24, DB::table('v2_stat_server')->value('u'));
        self::assertSame(210, DB::table('v2_stat_server')->value('d'));
        self::assertSame(468, $this->service->buildNodeConfig($server->fresh())['current_used']);
        self::assertSame('suspended', $this->service->buildNodeConfig($server->fresh())['status']);
        self::assertSame(1, DB::table('v2_traffic_report')->count());
        $snapshot = json_decode(DB::table('v2_traffic_report')->value('billing_snapshot'), true);
        self::assertSame(24, $snapshot['raw_upload']);
        self::assertSame(210, $snapshot['raw_download']);
        self::assertSame(1.5, $snapshot['rate']);
    }
}
