<?php

namespace Tests\Unit;

use App\Http\Controllers\V2\Server\MachineController;
use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\MachineTrafficService;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class MachineTrafficServiceTest extends TestCase
{
    private Manager $db;
    private MachineTrafficService $service;
    private Container $app;

    protected function setUp(): void
    {
        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('config', new Repository(['app' => ['timezone' => 'Asia/Shanghai']]));
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('v2_server', fn (Blueprint $t) => $t->id());
        (require __DIR__ . '/../../database/migrations/2026_04_11_000001_add_machine_support.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_04_18_000001_add_network_to_machine_load_history.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_12_04_000001_create_machine_traffic_tables.php')->up();
        Model::clearBootedModels();
        ServerMachine::create(['name' => 'fixture', 'token' => 'fixture']);
        $this->service = new MachineTrafficService();
        CarbonImmutable::setTestNow('2025-02-01 08:00:00+08:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function sample(string $time, array $nics, string $boot = 'boot-A'): array
    {
        $interfaces = [];
        foreach ($nics as $name => [$rx, $tx]) {
            $interfaces[] = ['name' => $name, 'rx_bytes' => $rx, 'tx_bytes' => $tx];
        }
        return ['sampled_at' => CarbonImmutable::parse($time, 'Asia/Shanghai')->timestamp, 'boot_id' => $boot, 'interfaces' => $interfaces];
    }

    public function test_initial_zero_and_duplicate_or_out_of_order_reports(): void
    {
        self::assertSame([], $this->service->summaries([1, 2]));
        $first = $this->sample('2025-02-01 00:01', ['eth0' => [123456, 654321]]);
        $this->service->record(1, $first);
        self::assertNull($this->service->summaries([1])[1]['today']);
        $next = $first;
        $next['sampled_at'] += 60;
        $this->service->record(1, $next);
        $next['sampled_at'] += 60;
        $next['interfaces'][0]['tx_bytes'] += 17;
        $next['interfaces'][0]['rx_bytes'] += 4;
        $zero = $this->service->summaries([1])[1];
        self::assertSame(0, $zero['today']['total']);
        self::assertNull($zero['yesterday']);
        $this->service->record(1, $next);
        $this->service->record(1, $first);
        $this->service->record(1, $next);
        $stats = $this->service->summaries([1, 2]);
        self::assertSame([1], array_keys($stats));
        self::assertSame(17, $stats[1]['today']['upload']);
        self::assertSame(4, $stats[1]['today']['download']);
        self::assertSame(21, $stats[1]['total']['total']);
        self::assertSame($first['sampled_at'], $stats[1]['started_at']);
    }

    public function test_local_midnight_and_month_split_conserves_odd_bytes(): void
    {
        $this->service->record(1, $this->sample('2025-01-31 23:59:50', ['eth0' => [0, 0]]));
        $this->service->record(1, $this->sample('2025-02-01 00:00:10', ['eth0' => [5, 7]]));
        $s = $this->service->summaries([1])[1];
        self::assertSame(5, $s['yesterday']['total']);
        self::assertSame(7, $s['today']['total']);
        self::assertSame(7, $s['month']['total']);
        self::assertTrue($s['today']['estimated']);
        self::assertTrue($s['month']['estimated']);
        self::assertSame(12, $s['total']['total']);
        self::assertFalse($s['total']['estimated']);
    }

    public function test_sample_exactly_at_midnight_is_not_spread_into_new_day(): void
    {
        $this->service->record(1, $this->sample('2025-01-31 23:59:59', ['eth0' => [0, 0]]));
        $this->service->record(1, $this->sample('2025-02-01 00:00:00', ['eth0' => [5, 7]]));
        $s = $this->service->summaries([1])[1];
        self::assertNull($s['today']);
        self::assertNull($s['month']);
        self::assertFalse($s['yesterday']['estimated']);
        self::assertSame(12, $s['yesterday']['total']);
    }

    public function test_reboot_resets_baseline_and_only_continuous_interfaces_are_counted(): void
    {
        foreach ([
            ['00:00', ['a' => [10, 10], 'b' => [10, 10]], 'boot-A'],
            ['00:01', ['a' => [6, 8], 'b' => [30, 35], 'c' => [99, 99]], 'boot-A'],
            ['00:02', ['b' => [30, 36]], 'boot-A'],
            ['00:03', ['b' => [500, 600]], 'boot-B'],
            ['00:04', ['b' => [501, 602]], 'boot-B'],
        ] as [$time, $nics, $boot]) {
            $this->service->record(1, $this->sample('2025-02-01 ' . $time, $nics, $boot));
        }
        $stats = $this->service->summaries([1])[1];
        self::assertSame(21, $stats['today']['download']);
        self::assertSame(28, $stats['today']['upload']);
        self::assertTrue($stats['total']['partial']);
    }

    public function test_long_outage_preserves_lifetime_without_inventing_day_usage(): void
    {
        $this->service->record(1, $this->sample('2024-11-01 11:30', ['eth0' => [5, 5]]));
        $this->service->record(1, $this->sample('2025-02-01 01:00', ['eth0' => [60, 70]]));
        $s = $this->service->summaries([1])[1];
        self::assertNull($s['today']);
        self::assertSame(120, $s['total']['total']);
        $this->service->record(1, $this->sample('2025-02-01 01:01', ['eth0' => [62, 75]]));
        $s = $this->service->summaries([1])[1];
        self::assertSame(7, $s['today']['total']);
        self::assertTrue($s['month']['partial']);
        self::assertSame(127, $s['total']['total']);
    }

    public function test_machine_endpoint_accepts_legacy_and_new_reports_and_rejects_duplicate_interfaces(): void
    {
        $this->app->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $this->app));
        $this->app->instance(ResponseFactoryContract::class, new ResponseFactory(
            $this->createStub(ViewFactory::class), $this->createStub(Redirector::class)
        ));
        $post = function (array $net) {
            $request = new class([], ['machine_id' => 1, 'token' => 'fixture', 'cpu' => 1, 'mem' => ['total' => 1, 'used' => 0], 'net' => $net], [], [], [], ['REQUEST_METHOD' => 'POST']) extends Request {
                public function validate(array $rules): array
                {
                    return app('validator')->make($this->all(), $rules)->validate();
                }
            };
            return (new MachineController())->status($request)->getStatusCode();
        };
        self::assertSame(200, $post(['in_speed' => 0, 'out_speed' => 0]));
        self::assertSame([], $this->service->summaries([1]));
        $sample = $this->sample('2025-02-01 01:00', ['eth0' => [5000, 10000]]);
        self::assertSame(200, $post(['counters' => $sample]));
        self::assertNull($this->service->summaries([1])[1]['today']);
        $sample['interfaces'][] = $sample['interfaces'][0];
        $this->expectException(ValidationException::class);
        $post(['counters' => $sample]);
    }

    public function test_node_list_adds_discovery_in_one_query_and_hides_certificate_secrets(): void
    {
        $this->db->getConnection()->getSchemaBuilder()->create('v2_node_update_discoveries', function (Blueprint $t) {
            $t->integer('node_id')->primary();
            $t->timestamp('last_seen_at');
            $t->string('version');
        });
        $this->db->getConnection()->table('v2_node_update_discoveries')->insert([
            'node_id' => 11, 'last_seen_at' => '2025-02-01 00:00:00', 'version' => 'fixture-v1',
        ]);
        $nodes = collect([11, 12])->map(fn ($id) => (new Server())->forceFill([
            'id' => $id, 'machine_id' => null, 'host_machine_id' => 1,
            'cert_config' => ['dns_env' => ['CF_API_TOKEN' => 'fixture-secret']],
        ])->setAppends([]));
        $connection = $this->db->getConnection();
        $connection->enableQueryLog();
        (new \ReflectionMethod(ManageController::class, 'attachMachineTraffic'))->invoke(new ManageController(), $nodes);
        self::assertCount(2, $connection->getQueryLog());
        self::assertSame(1, $nodes[0]['machine_traffic_id']);
        self::assertNull($nodes[0]['machine_id']);
        self::assertTrue($nodes[0]['installation_discovery']['discovered']);
        self::assertFalse($nodes[1]['installation_discovery']['discovered']);
        self::assertStringNotContainsString('fixture-secret', $nodes->toJson());
        self::assertArrayNotHasKey('cert_config', $nodes[0]->toArray());
    }

    public function test_nodes_sharing_a_machine_receive_one_summary_without_queries_per_node(): void
    {
        $this->service->record(1, $this->sample('2025-02-01 00:00', ['eth0' => [100, 200]]));
        $this->service->record(1, $this->sample('2025-02-01 00:01', ['eth0' => [101, 203]]));
        $nodes = collect([1, 1, null, 2])->map(fn ($id) => (new Server())->forceFill(['machine_id' => $id]));
        $connection = $this->db->getConnection();
        $connection->enableQueryLog();
        (new \ReflectionMethod(ManageController::class, 'attachMachineTraffic'))->invoke(new ManageController(), $nodes);
        self::assertCount(1, $connection->getQueryLog());
        self::assertSame(4, $nodes[0]['machine_traffic_stats']['total']['total']);
        self::assertSame($nodes[0]['machine_traffic_stats'], $nodes[1]['machine_traffic_stats']);
        self::assertNull($nodes[2]['machine_traffic_stats']);
        self::assertNull($nodes[3]['machine_traffic_stats']);
    }
}
