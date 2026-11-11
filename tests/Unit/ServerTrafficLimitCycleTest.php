<?php

namespace Tests\Unit;

use App\Console\Commands\SyncServerTrafficLimits;
use App\Models\Server;
use App\Services\ServerTrafficLimitService;
use App\Utils\CacheKey;
use Carbon\Carbon;
use Illuminate\Container\Container;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\ServerTrafficLimitTestCase;

class ServerTrafficLimitCycleTest extends ServerTrafficLimitTestCase
{
    private ServerTrafficLimitService $service;
    private const GIB = 1073741824;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-11 23:40:26', 'Asia/Shanghai'));
        $this->service = new ServerTrafficLimitService();
    }

    public function test_fourth_day_cycle_excludes_old_runtime_usage_and_suspension(): void
    {
        $server = $this->server(['u' => 390 * self::GIB]);
        $this->stat($server, '2026-11-03', 367 * self::GIB);
        $this->stat($server, '2026-11-04', 3 * self::GIB);
        $this->stat($server, '2026-11-11', 20 * self::GIB);
        $this->runtime($server, [
            'used' => 990 * self::GIB, 'suspended' => true,
            'last_reset_at' => $this->timestamp('2026-10-04'),
            'next_reset_at' => $this->timestamp('2026-11-04'),
        ]);

        $snapshot = $this->service->buildTrafficLimitSnapshot($server);
        self::assertSame(23 * self::GIB, $snapshot['used']);
        self::assertFalse($snapshot['suspended']);
        self::assertSame($this->timestamp('2026-11-04'), $snapshot['last_reset_at']);
        self::assertSame($this->timestamp('2026-12-04'), $snapshot['next_reset_at']);
        self::assertSame(23 * self::GIB, $this->service->buildNodeConfig($server)['current_used']);
    }

    public function test_empty_cycle_does_not_fall_back_to_historical_node_totals(): void
    {
        $server = $this->server(['u' => 390 * self::GIB]);
        $this->stat($server, '2026-11-03', 390 * self::GIB);

        self::assertSame(0, $this->service->buildTrafficLimitSnapshot($server)['used']);
        self::assertSame(0, $this->service->buildNodeConfig($server)['current_used']);
    }

    public function test_stale_persisted_schedule_is_advanced_to_current_cycle(): void
    {
        $server = $this->server([
            'traffic_limit_last_reset_at' => $this->timestamp('2026-10-04'),
            'traffic_limit_next_reset_at' => $this->timestamp('2026-11-04'),
        ]);
        $snapshot = $this->service->buildTrafficLimitSnapshot($server);

        self::assertSame($this->timestamp('2026-12-04'), $snapshot['next_reset_at']);
    }

    public function test_runtime_with_current_cycle_identity_remains_available(): void
    {
        $server = $this->server(['traffic_limit_last_reset_at' => $this->timestamp('2026-11-04')]);
        $this->stat($server, '2026-11-11', 20 * self::GIB);
        $this->runtime($server, ['used' => 23 * self::GIB]);

        self::assertSame(23 * self::GIB, $this->service->buildTrafficLimitSnapshot($server)['used']);
    }

    public function test_same_host_nodes_with_different_reset_days_use_their_own_window(): void
    {
        $first = $this->server(['host' => 'shared.example', 'traffic_limit_reset_day' => 1]);
        $second = $this->server(['host' => 'shared.example', 'traffic_limit_reset_day' => 4]);
        $this->stat($first, '2026-11-02', 100);
        $this->stat($second, '2026-11-05', 20);

        $snapshots = $this->service->buildSnapshotsForServers(collect([$first, $second]));
        self::assertSame(120, $snapshots[$first->id]['used']);
        self::assertSame(20, $snapshots[$second->id]['used']);
    }

    public function test_disabled_sibling_does_not_zero_enabled_nodes_cycle(): void
    {
        $disabled = $this->server(['host' => 'shared.example', 'traffic_limit_enabled' => false]);
        $enabled = $this->server(['host' => 'shared.example']);
        $this->stat($disabled, '2026-11-05', 100);
        $this->stat($enabled, '2026-11-05', 20);

        $snapshots = $this->service->buildSnapshotsForServers(collect([$disabled, $enabled]));
        self::assertSame(0, $snapshots[$disabled->id]['used']);
        self::assertSame(120, $snapshots[$enabled->id]['used']);
    }

    public function test_current_cycle_uses_the_statistics_bucket_timezone(): void
    {
        config(['app.timezone' => 'UTC']);
        $server = $this->server();
        $this->stat($server, '2026-11-03', 5);
        $this->stat($server, '2026-11-04', 20);

        self::assertSame(25, $this->service->buildTrafficLimitSnapshot($server)['used']);
    }

    public function test_reference_timestamp_controls_runtime_cycle_validation(): void
    {
        $server = $this->server();
        $this->stat($server, '2026-10-04', 10);
        $this->runtime($server, ['used' => 390 * self::GIB]);

        $snapshot = $this->service->buildTrafficLimitSnapshot(
            $server, null, $this->timestamp('2026-10-11 12:00:00')
        );
        self::assertSame(10, $snapshot['used']);
    }

    public function test_reconciliation_replaces_poisoned_usage_for_the_whole_shared_scope(): void
    {
        $first = $this->server(['host' => 'shared.example', 'u' => 390 * self::GIB]);
        $second = $this->server(['host' => 'shared.example', 'u' => 200 * self::GIB]);
        $other = $this->server(['host' => 'other.example', 'u' => 80 * self::GIB]);
        $this->stat($first, '2026-11-03', 367 * self::GIB);
        $this->stat($first, '2026-11-11', 23 * self::GIB);
        $this->stat($second, '2026-11-11', 7 * self::GIB);
        $this->runtime($first, ['used' => 990 * self::GIB, 'suspended' => true]);
        $this->runtime($second, ['used' => 990 * self::GIB, 'suspended' => true]);

        $rows = $this->service->reconcileServerUsage($first, notifyNode: false);
        self::assertCount(2, $rows);
        self::assertSame(990 * self::GIB, $rows[0]['previous_used']);
        foreach ([$first, $second] as $server) {
            $fresh = $server->fresh();
            $config = $this->service->buildNodeConfig($fresh);
            self::assertSame(30 * self::GIB, $config['current_used']);
            self::assertSame(Carbon::now()->timestamp, $config['last_reset_at']);
            self::assertSame('normal', $config['status']);
            self::assertSame($server->u, $fresh->u);
            self::assertSame($server->d, $fresh->d);
        }
        self::assertSame(3, DB::table('v2_stat_server')->count());
        self::assertNull($other->fresh()->traffic_limit_last_reset_at);
        self::assertSame(80 * self::GIB, $other->fresh()->u);
    }

    public function test_reconciliation_preview_preserves_database_cache_and_reset_identity(): void
    {
        $server = $this->server(['u' => 390 * self::GIB]);
        $this->stat($server, '2026-11-11', 23 * self::GIB);
        $this->runtime($server, ['used' => 390 * self::GIB]);
        $before = $server->getAttributes();

        $rows = $this->service->reconcileServerUsage($server, dryRun: true);
        self::assertSame(390 * self::GIB, $rows[0]['previous_used']);
        self::assertSame(23 * self::GIB, $rows[0]['used']);
        self::assertSame($before, $server->fresh()->getAttributes());
        self::assertSame(390 * self::GIB, $this->service->buildNodeConfig($server)['current_used']);
    }

    public function test_reconciliation_does_not_reimport_a_delayed_poisoned_report(): void
    {
        $server = $this->server();
        $this->stat($server, '2026-11-11', 23 * self::GIB);
        $this->service->reconcileServerUsage($server, notifyNode: false);
        $snapshot = $this->service->applyRuntimeMetrics($server->fresh(), [
            'used' => 990 * self::GIB, 'suspended' => true,
            'last_reset_at' => $this->timestamp('2026-11-04'),
            'next_reset_at' => $this->timestamp('2026-12-04'),
        ]);
        self::assertSame(23 * self::GIB, $snapshot['used']);
        self::assertFalse($snapshot['suspended']);
        self::assertSame(Carbon::now()->timestamp, $snapshot['last_reset_at']);
    }

    public function test_reconciliation_retains_exhaustion_when_actual_cycle_usage_exceeds_limit(): void
    {
        $server = $this->server(['transfer_enable' => 20 * self::GIB]);
        $this->stat($server, '2026-11-11', 23 * self::GIB);
        $this->service->reconcileServerUsage($server, notifyNode: false);

        self::assertSame('suspended', $server->fresh()->traffic_limit_status);
        self::assertSame(23 * self::GIB, $this->service->buildNodeConfig($server->fresh())['current_used']);
    }

    public function test_in_flight_report_with_an_old_model_cannot_undo_reconciliation(): void
    {
        $server = $this->server();
        $staleModel = Server::findOrFail($server->id);
        $this->stat($server, '2026-11-11', 23 * self::GIB);
        $this->service->reconcileServerUsage($server, notifyNode: false);
        $snapshot = $this->service->applyRuntimeMetrics($staleModel, [
            'used' => 990 * self::GIB, 'suspended' => true,
            'last_reset_at' => $this->timestamp('2026-11-04'),
            'next_reset_at' => $this->timestamp('2026-12-04'),
        ]);

        self::assertSame(23 * self::GIB, $snapshot['used']);
        self::assertFalse($snapshot['suspended']);
        self::assertSame(Carbon::now()->timestamp, $server->fresh()->traffic_limit_last_reset_at);
    }

    public function test_host_scope_does_not_reconcile_nodes_owned_by_another_machine_scope(): void
    {
        $standalone = $this->server(['host' => 'shared.example']);
        $machineA = $this->server(['host' => 'shared.example', 'machine_id' => 7]);
        $machineB = $this->server(['host' => 'other.example', 'machine_id' => 7]);
        $this->stat($standalone, '2026-11-11', 10);
        $this->stat($machineA, '2026-11-11', 20);
        $this->stat($machineB, '2026-11-11', 30);

        $rows = $this->service->reconcileServerUsage($standalone, notifyNode: false);
        self::assertCount(1, $rows);
        self::assertSame(10, $rows[0]['used']);
        self::assertNull($machineA->fresh()->traffic_limit_last_reset_at);
        self::assertNull($machineB->fresh()->traffic_limit_last_reset_at);
        self::assertSame(10, $this->service->buildNodeConfig($standalone->fresh())['current_used']);
        self::assertSame(50, $this->service->buildNodeConfig($machineA)['current_used']);
    }

    public function test_command_preview_displays_reconciliation_without_mutating_usage(): void
    {
        $server = $this->server(['u' => 390 * self::GIB]);
        $this->stat($server, '2026-11-11', 23 * self::GIB);
        $this->runtime($server, ['used' => 390 * self::GIB]);
        $before = $server->getAttributes();
        $command = new class extends SyncServerTrafficLimits {
            protected function configurePrompts(InputInterface $input) {}
        };
        $command->setLaravel(Container::getInstance());
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--reconcile' => (string) $server->id, '--dry-run' => true]));
        self::assertStringContainsString((string) (23 * self::GIB), $tester->getDisplay());
        self::assertStringContainsString((string) (390 * self::GIB), $tester->getDisplay());
        self::assertSame($before, $server->fresh()->getAttributes());
    }

    public function test_command_dry_run_without_a_target_does_not_run_scheduled_resets(): void
    {
        $server = $this->server(['traffic_limit_next_reset_at' => $this->timestamp('2026-11-04')]);
        $before = $server->getAttributes();
        $command = new class extends SyncServerTrafficLimits {
            protected function configurePrompts(InputInterface $input) {}
        };
        $command->setLaravel(Container::getInstance());
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute(['--dry-run' => true]));
        self::assertSame($before, $server->fresh()->getAttributes());
    }

    public function test_filtered_node_list_keeps_the_complete_shared_scope_usage(): void
    {
        $first = $this->server(['host' => 'shared.example']);
        $hiddenByPage = $this->server(['host' => ' SHARED.EXAMPLE ']);
        $otherScope = $this->server(['host' => 'shared.example', 'machine_id' => 7]);
        $this->stat($first, '2026-11-11', 10);
        $this->stat($hiddenByPage, '2026-11-11', 20);
        $this->stat($otherScope, '2026-11-11', 100);

        $snapshot = $this->service->buildSnapshotsForServers(collect([$first]))[$first->id];
        self::assertSame(30, $snapshot['used']);
        self::assertSame([$first->id, $hiddenByPage->id], $snapshot['scope_node_ids']);
        self::assertSame($this->service->buildNodeConfig($first)['current_used'], $snapshot['used']);
    }

    public function test_command_applies_reconciliation_and_preserves_traffic_history(): void
    {
        $server = $this->server(['u' => 390 * self::GIB]);
        $this->stat($server, '2026-11-11', 23 * self::GIB);
        $this->runtime($server, ['used' => 390 * self::GIB]);
        $command = new class extends SyncServerTrafficLimits {
            protected function configurePrompts(InputInterface $input) {}
        };
        $command->setLaravel(Container::getInstance());
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute(['--reconcile' => (string) $server->id]));
        self::assertSame(23 * self::GIB, $this->service->buildNodeConfig($server->fresh())['current_used']);
        self::assertSame(390 * self::GIB, $server->fresh()->u);
        self::assertSame(1, DB::table('v2_stat_server')->count());
    }

    public function test_command_reconcile_without_an_id_does_not_run_scheduled_resets(): void
    {
        $server = $this->server(['traffic_limit_next_reset_at' => $this->timestamp('2026-11-04')]);
        $before = $server->getAttributes();
        $command = new class extends SyncServerTrafficLimits {
            protected function configurePrompts(InputInterface $input) {}
        };
        $command->setLaravel(Container::getInstance());
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute(['--reconcile' => null]));
        self::assertSame($before, $server->fresh()->getAttributes());
    }

    private function server(array $attributes = []): Server
    {
        $id = DB::table('v2_server')->insertGetId(array_merge([
            'type' => 'vmess', 'host' => 'node.example',
            'traffic_limit_enabled' => true, 'transfer_enable' => 900 * self::GIB,
            'traffic_limit_reset_day' => 4, 'traffic_limit_reset_time' => '00:00',
            'traffic_limit_timezone' => 'Asia/Shanghai',
        ], $attributes));
        return Server::findOrFail($id);
    }

    private function stat(Server $server, string $date, int $used): void
    {
        DB::table('v2_stat_server')->insert([
            'server_id' => $server->id, 'record_type' => 'd',
            'record_at' => Carbon::parse($date, config('app.timezone'))->startOfDay()->timestamp,
            'u' => 0, 'd' => $used,
        ]);
    }

    private function runtime(Server $server, array $attributes): void
    {
        Cache::put(CacheKey::get('SERVER_VMESS_METRICS', $server->id), [
            'traffic_limit' => array_merge([
                'enabled' => true, 'limit' => 900 * self::GIB, 'used' => 0,
                'suspended' => false, 'last_reset_at' => $this->timestamp('2026-11-04'),
                'next_reset_at' => $this->timestamp('2026-12-04'),
            ], $attributes),
        ], 300);
    }

    private function timestamp(string $date): int
    {
        return Carbon::parse($date, 'Asia/Shanghai')->timestamp;
    }
}