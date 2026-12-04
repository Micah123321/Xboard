<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Server\HostController;
use App\Http\Controllers\V2\Server\MachineController;
use App\Http\Middleware\ServerV2;
use App\Http\Routes\V2\ServerRoute;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Observers\ServerObserver;
use App\Services\MachineTrafficService;
use App\Services\NodeHostService;
use App\Services\NodeUserResponseCache;
use App\Services\ServerBandwidthService;
use App\Support\Setting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class NodeHostServiceTest extends TestCase
{
    private Container $app;
    private Manager $db;
    private Dispatcher $events;
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $this->app->instance('cache', new CacheRepository(new ArrayStore()));
        $this->app->instance('db.transactions', new DatabaseTransactionsManager());
        $this->events = new Dispatcher($this->app);
        $this->events->setTransactionManagerResolver(fn () => $this->app['db.transactions']);
        $this->app->instance('events', $this->events);
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $this->db->setEventDispatcher($this->events);
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('v2_server', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->default('node');
            $t->string('code')->nullable();
            $t->string('type')->default('vmess');
            $t->boolean('child_rate_enabled')->default(false);
            $t->integer('sort')->default(0);
            $t->timestamps();
        });
        foreach (['2026_04_11_000001_add_machine_support', '2026_04_18_000001_add_network_to_machine_load_history',
            '2026_12_04_000001_create_machine_traffic_tables', '2026_12_04_000002_add_host_identity_to_server_machine'] as $migration) {
            (require __DIR__ . '/../../database/migrations/' . $migration . '.php')->up();
        }
        Model::clearBootedModels();
        $this->app->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $this->app));
        $this->app->instance(ResponseFactoryContract::class, new ResponseFactory(
            $this->createStub(ViewFactory::class), $this->createStub(Redirector::class)
        ));
        $settings = $this->createStub(Setting::class);
        $settings->method('get')->willReturnCallback(fn ($key) => $key === 'server_token' ? 'legacy-token' : null);
        $this->app->instance(Setting::class, $settings);
        $bandwidth = $this->createStub(ServerBandwidthService::class);
        $bandwidth->method('filterAvailable')->willReturnArgument(0);
        $this->app->instance(ServerBandwidthService::class, $bandwidth);
        // Observe real model events; replace only external Redis delivery with an in-memory sink.
        $sink = function (string $channel, string $payload): int {
            $this->published[] = [
                'level' => $this->db->getConnection()->transactionLevel(),
                'history' => ServerMachineLoadHistory::count(),
                'payload' => json_decode($payload, true),
            ];
            return 1;
        };
        $this->app->instance('redis', new class($sink) {
            public function __construct(private \Closure $sink) {}
            public function publish($channel, $payload): int { return ($this->sink)($channel, $payload); }
        });
        (new NodeUserResponseCache())->listen($this->events);
        Server::observe(ServerObserver::class);
    }

    protected function tearDown(): void
    {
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
        $id = $this->db->getConnection()->table('v2_server')->insertGetId($attributes);
        return Server::findOrFail($id);
    }

    private function machine(array $attributes = []): ServerMachine
    {
        return ServerMachine::create($attributes + ['name' => 'manual', 'token' => ServerMachine::generateToken()]);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'host_id' => str_repeat('a', 64), 'cpu' => 12.5,
            'mem' => ['total' => 1000, 'used' => 100],
        ], $overrides);
    }

    private function request(array $payload, string $uri = '/api/v2/server/host/status'): Request
    {
        return new class([], $payload, [], [], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $uri]) extends Request {
            public function validate(array $rules): array
            {
                return app('validator')->make($this->all(), $rules)->validate();
            }
        };
    }

    private function post(Server $node, array $payload = []): array
    {
        $request = $this->request($this->payload($payload) + ['node_id' => $node->id, 'token' => 'legacy-token']);
        return (new ServerV2())->handle($request, fn ($request) => (new HostController())->status($request))->getData(true);
    }

    public function test_copied_node_discovers_its_own_host_without_changing_original(): void
    {
        $this->db->getConnection()->getSchemaBuilder()->table('v2_server', function (Blueprint $t): void {
            $t->boolean('show')->default(true);
            $t->unsignedBigInteger('u')->default(0);
            $t->unsignedBigInteger('d')->default(0);
        });
        $node = $this->node();
        $this->post($node);
        $originalMachine = $node->fresh()->host_machine_id;
        $request = $this->request(['id' => $node->id]);
        (new \App\Http\Controllers\V2\Admin\Server\ManageController())->copy($request);
        $copy = Server::where('id', '!=', $node->id)->firstOrFail();
        self::assertNull($copy->host_machine_id);
        self::assertNull($copy->machine_id);
        $this->post($copy, ['host_id' => str_repeat('b', 64)]);
        self::assertNotEquals($originalMachine, $copy->fresh()->host_machine_id);
        self::assertSame($originalMachine, $node->fresh()->host_machine_id);
    }

    public function test_handshake_advertises_host_status_without_credentials(): void
    {
        $node = $this->node();
        $request = $this->request(['node_id' => $node->id, 'token' => 'legacy-token'], '/api/v2/server/handshake');
        $response = (new ServerV2())->handle($request,
            fn ($request) => (new \App\Http\Controllers\V2\Server\ServerController())->handshake($request));
        self::assertTrue($response->getData(true)['host_status']['enabled']);
        self::assertStringNotContainsString('legacy-token', $response->getContent());
        self::assertSame(0, ServerMachine::count());
    }

    private function assertApiError(int $code, callable $call): void
    {
        try {
            $call();
            self::fail('Expected API error ' . $code);
        } catch (ApiException $e) {
            self::assertSame($code, $e->getCode());
        }
    }

    public function test_first_report_retry_and_second_node_share_one_machine(): void
    {
        $one = $this->node();
        $two = $this->node();
        $result = $this->post($one);
        self::assertSame(['data' => ['machine_id' => 1]], $result);
        self::assertSame($result, $this->post($one));
        self::assertSame($result, $this->post($two));
        self::assertSame(1, ServerMachine::count());
        self::assertNull($one->fresh()->machine_id);
        self::assertNull($two->fresh()->machine_id);
        self::assertSame(1, (int) $one->fresh()->host_machine_id);
        self::assertSame(1, (int) $two->fresh()->host_machine_id);
        self::assertSame(0, Server::whereNotNull('machine_id')->count());
        self::assertSame([], (new MachineTrafficService())->summaries([1]));
        $machine = ServerMachine::firstOrFail();
        self::assertArrayNotHasKey('token', $machine->toArray());
        self::assertArrayNotHasKey('host_id', $machine->toArray());
        self::assertArrayNotHasKey('net', $machine->load_status);
        self::assertSame([], $this->published);
    }

    public function test_manual_machine_is_claimed_without_rotating_token(): void
    {
        $machine = $this->machine();
        $node = $this->node(['machine_id' => $machine->id]);
        $this->post($node);
        self::assertSame(str_repeat('a', 64), $machine->fresh()->host_id);
        self::assertSame($machine->token, $machine->fresh()->token);
        self::assertSame($machine->id, $node->fresh()->machine_id);
        self::assertSame($machine->id, (int) $node->fresh()->host_machine_id);
        self::assertSame([], $this->published);
        self::assertSame(1, ServerMachine::count());
    }

    public function test_conflicts_never_move_an_existing_binding(): void
    {
        $node = $this->node();
        $this->post($node);
        $this->assertApiError(409, fn () => $this->post($node, ['host_id' => str_repeat('b', 64)]));
        $manual = $this->machine();
        $second = $this->node(['machine_id' => $manual->id]);
        $this->assertApiError(409, fn () => $this->post($second));
        self::assertNull($manual->fresh()->host_id);
        self::assertSame($manual->id, $second->fresh()->machine_id);
        self::assertSame(2, ServerMachine::count());
        self::assertSame(1, ServerMachineLoadHistory::count());
    }

    public function test_disabled_node_and_machine_are_not_enabled_or_bound(): void
    {
        $node = $this->node(['enabled' => false]);
        $this->assertApiError(403, fn () => $this->post($node));
        self::assertSame(0, ServerMachine::count());
        $machine = $this->machine(['host_id' => str_repeat('a', 64), 'is_active' => false]);
        $node = $this->node();
        $this->assertApiError(403, fn () => $this->post($node));
        self::assertNull($node->fresh()->machine_id);
        $bound = $this->node(['machine_id' => $machine->id]);
        $this->assertApiError(403, fn () => $this->post($bound));
        self::assertFalse($machine->fresh()->is_active);
        self::assertNull($machine->fresh()->last_seen_at);
    }

    public function test_missing_authentication_and_wrong_legacy_token_do_not_bind(): void
    {
        $node = $this->node();
        $this->assertApiError(401, fn () => (new HostController())->status($this->request($this->payload())));
        $request = $this->request($this->payload() + ['node_id' => $node->id, 'token' => 'wrong']);
        try {
            (new ServerV2())->handle($request, fn ($r) => (new HostController())->status($r));
            self::fail('Expected invalid token');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('token', $e->errors());
        }
        self::assertSame(0, ServerMachine::count());
        self::assertNull($node->fresh()->machine_id);
    }

    public function test_invalid_fields_never_create_or_claim_a_machine(): void
    {
        $node = $this->node();
        $manual = $this->machine();
        $bound = $this->node(['machine_id' => $manual->id]);
        $sample = ['sampled_at' => time(), 'boot_id' => 'boot', 'interfaces' => [['name' => 'eth0', 'rx_bytes' => 1, 'tx_bytes' => 2]]];
        $badSamples = [
            ['host_id' => str_repeat('A', 64)], ['host_id' => str_repeat('a', 64) . "\n"],
            ['cpu' => 101], ['mem' => ['used' => -1]], ['swap' => 'oops'],
            ['disk' => ['total' => []]], ['net' => 'oops'], ['net' => ['in_speed' => -1]],
            ['net' => ['counters' => []]],
            ['net' => ['counters' => array_replace($sample, ['boot_id' => []])]],
            ['net' => ['counters' => array_replace($sample, ['sampled_at' => time() + 1000])]],
            ['net' => ['counters' => array_replace($sample, ['interfaces' => [$sample['interfaces'][0], $sample['interfaces'][0]]])]],
            ['net' => ['counters' => array_replace($sample, ['interfaces' => [['name' => 'eth0', 'rx_bytes' => -1, 'tx_bytes' => 0]]])]],
        ];
        foreach ([$node, $bound] as $target) {
            foreach ($badSamples as $bad) {
                try {
                    $this->post($target, $bad);
                    self::fail('Expected validation failure: ' . json_encode($bad));
                } catch (ValidationException $e) {
                    self::assertNotEmpty($e->errors());
                }
            }
        }
        self::assertSame(1, ServerMachine::count());
        self::assertNull($node->fresh()->machine_id);
        self::assertNull($manual->fresh()->host_id);
        self::assertSame(0, ServerMachineLoadHistory::count());
        self::assertSame([], $this->published);
    }

    public function test_unique_constraint_arbitrates_duplicate_hosts_but_allows_manual_machines(): void
    {
        $this->machine();
        $this->machine();
        $this->machine(['host_id' => str_repeat('a', 64)]);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->machine(['host_id' => str_repeat('a', 64)]);
    }

    public function test_unique_conflict_retries_after_rollback_and_uses_winning_machine(): void
    {
        $node = $this->node();
        $failOnce = true;
        ServerMachine::creating(function () use (&$failOnce): void {
            if ($failOnce) {
                $failOnce = false;
                throw new UniqueConstraintViolationException('default', 'insert host', [], new \PDOException('unique host race'));
            }
        });
        $winner = null;
        $this->events->listen(TransactionRolledBack::class, function () use (&$winner): void {
            if ($winner === null) {
                $winner = $this->machine(['host_id' => str_repeat('a', 64)]);
            }
        });
        $result = $this->post($node);
        self::assertSame($winner->id, $result['data']['machine_id']);
        self::assertSame(1, ServerMachine::count());
        self::assertSame([], $this->published);
        self::assertNull($node->fresh()->machine_id);
        self::assertSame($winner->id, (int) $node->fresh()->host_machine_id);
    }

    public function test_storage_failure_rolls_back_binding_counters_and_observer_callbacks(): void
    {
        $node = $this->node();
        ServerMachineLoadHistory::creating(fn () => throw new \RuntimeException('history failure'));
        try {
            $this->post($node, ['net' => ['counters' => [
                'sampled_at' => time(), 'boot_id' => 'boot',
                'interfaces' => [['name' => 'eth0', 'rx_bytes' => 100, 'tx_bytes' => 200]],
            ]]]);
            self::fail('Expected storage failure');
        } catch (\RuntimeException $e) {
            self::assertSame('history failure', $e->getMessage());
        }
        self::assertSame(0, ServerMachine::count());
        self::assertNull($node->fresh()->machine_id);
        self::assertNull($node->fresh()->host_machine_id);
        self::assertSame(0, ServerMachineLoadHistory::count());
        self::assertSame(0, $this->db->getConnection()->table('v2_machine_traffic_day')->count());
        self::assertSame(0, $this->db->getConnection()->table('v2_machine_traffic_state')->count());
        self::assertSame([], $this->published);
    }

    public function test_machine_status_and_legacy_host_status_keep_counter_ledger_behavior(): void
    {
        $node = $this->node();
        $sample = ['sampled_at' => time() - 60, 'boot_id' => 'boot', 'interfaces' => [['name' => 'eth0', 'rx_bytes' => 100, 'tx_bytes' => 200]]];
        $this->post($node, ['net' => ['counters' => $sample]]);
        $machine = ServerMachine::firstOrFail();
        $sample['sampled_at'] += 60;
        $sample['interfaces'][0]['rx_bytes'] += 7;
        $sample['interfaces'][0]['tx_bytes'] += 11;
        $request = $this->request($this->payload(['net' => ['in_speed' => 1, 'out_speed' => 2, 'counters' => $sample]]) + [
            'machine_id' => $machine->id, 'token' => $machine->token,
        ], '/api/v2/server/machine/status');
        self::assertSame(['data' => true], (new MachineController())->status($request)->getData(true));
        self::assertSame(18, (new MachineTrafficService())->summaries([$machine->id])[$machine->id]['total']['total']);
        self::assertSame(['in_speed' => 1.0, 'out_speed' => 2.0], array_map('floatval', $machine->fresh()->load_status['net']));
        self::assertSame(1, ServerMachine::count());
    }

    public function test_stale_authenticated_node_cannot_change_host_or_bypass_disable(): void
    {
        $snapshot = $this->node();
        $service = new NodeHostService();
        $service->report($snapshot, $this->payload());
        self::assertNull($snapshot->machine_id);
        $this->assertApiError(409, fn () => $service->report($snapshot, $this->payload(['host_id' => str_repeat('b', 64)])));
        $this->db->getConnection()->table('v2_server')->where('id', $snapshot->id)->update(['enabled' => false]);
        $this->assertApiError(403, fn () => $service->report($snapshot, $this->payload()));
        self::assertSame(1, ServerMachine::count());
        self::assertSame(1, ServerMachineLoadHistory::count());
    }

    public function test_failed_manual_claim_restores_identity_and_heartbeat(): void
    {
        $machine = $this->machine(['last_seen_at' => 123]);
        $node = $this->node(['machine_id' => $machine->id]);
        ServerMachineLoadHistory::creating(fn () => throw new \RuntimeException('history failure'));
        try {
            $this->post($node);
            self::fail('Expected storage failure');
        } catch (\RuntimeException $e) {
            self::assertSame('history failure', $e->getMessage());
        }
        self::assertNull($machine->fresh()->host_id);
        self::assertSame(123, $machine->fresh()->last_seen_at);
        self::assertSame($machine->id, $node->fresh()->machine_id);
        self::assertNull($node->fresh()->host_machine_id);
        self::assertSame(0, ServerMachineLoadHistory::count());
        self::assertSame([], $this->published);
        self::assertNull($machine->fresh()->load_status);
        self::assertSame(1, ServerMachine::count());
    }

    public function test_standalone_node_reports_host_without_joining_machine_agent(): void
    {
        $node = $this->node(['type' => Server::TYPE_SNELL]);
        $this->post($node);
        self::assertSame(1, ServerMachine::count());
        self::assertNull($node->fresh()->machine_id);
        self::assertSame(1, (int) $node->fresh()->host_machine_id);
        self::assertSame([], $this->published);
    }

    public function test_node_model_validation_still_rolls_back_host_binding(): void
    {
        $machine = $this->machine();
        $node = $this->node(['type' => Server::TYPE_SNELL, 'machine_id' => $machine->id]);
        try {
            $this->post($node);
            self::fail('Expected standalone agent validation');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('machine_id', $e->errors());
        }
        self::assertSame($machine->id, $node->fresh()->machine_id);
        self::assertNull($node->fresh()->host_machine_id);
        self::assertNull($machine->fresh()->host_id);
        self::assertSame(0, ServerMachineLoadHistory::count());
        self::assertSame([], $this->published);
    }

    public function test_repeated_unique_failures_are_bounded_and_leave_no_binding(): void
    {
        $node = $this->node();
        $attempts = 0;
        ServerMachine::creating(function () use (&$attempts): void {
            $attempts++;
            throw new UniqueConstraintViolationException('default', 'insert host', [], new \PDOException('unique host race'));
        });
        try {
            $this->post($node);
            self::fail('Expected bounded unique retries');
        } catch (UniqueConstraintViolationException $e) {
            self::assertSame(3, $attempts);
        }
        self::assertSame(0, ServerMachine::count());
        self::assertNull($node->fresh()->machine_id);
        self::assertSame([], $this->published);
    }

    public function test_machine_authenticated_host_entry_rejects_before_any_controller_write(): void
    {
        $machine = $this->machine();
        $node = $this->node(['machine_id' => $machine->id]);
        $request = $this->request($this->payload() + [
            'machine_id' => $machine->id, 'node_id' => $node->id, 'token' => $machine->token,
        ]);
        $this->assertApiError(403, fn () => (new ServerV2())->handle($request, function ($r) use ($node) {
            // Authentication itself refreshes the heartbeat; the controller must do no writes.
            $this->db->getConnection()->enableQueryLog();
            try {
                return (new HostController())->status($r);
            } finally {
                self::assertSame([], $this->db->getConnection()->getQueryLog());
            }
        }));
        self::assertSame($machine->id, $node->fresh()->machine_id);
        self::assertNull($node->fresh()->host_machine_id);
        self::assertNull($machine->fresh()->host_id);
        self::assertNull($machine->fresh()->load_status);
        self::assertSame(0, ServerMachineLoadHistory::count());
        self::assertSame(0, $this->db->getConnection()->table('v2_machine_traffic_state')->count());
        self::assertSame([], $this->published);
    }

    public function test_existing_host_binding_has_priority_and_disabled_binding_is_not_replaced(): void
    {
        $explicit = $this->machine();
        $host = $this->machine(['host_id' => str_repeat('a', 64)]);
        $node = $this->node(['machine_id' => $explicit->id, 'host_machine_id' => $host->id]);
        self::assertSame($host->id, $this->post($node)['data']['machine_id']);
        $this->assertApiError(409, fn () => $this->post($node, ['host_id' => str_repeat('b', 64)]));
        $host->forceFill(['is_active' => false])->save();
        $this->assertApiError(403, fn () => $this->post($node));
        self::assertSame($explicit->id, $node->fresh()->machine_id);
        self::assertSame($host->id, (int) $node->fresh()->host_machine_id);
        self::assertNull($explicit->fresh()->host_id);
        self::assertSame(1, ServerMachineLoadHistory::count());
        self::assertSame([], $this->published);
    }

    public function test_stale_and_duplicate_samples_refresh_only_heartbeat_and_legacy_load_still_updates(): void
    {
        $node = $this->node();
        $sample = ['sampled_at' => time() - 60, 'boot_id' => 'boot', 'interfaces' => [['name' => 'eth0', 'rx_bytes' => 100, 'tx_bytes' => 200]]];
        $this->post($node, ['net' => ['counters' => $sample]]);
        $sample['sampled_at'] += 30;
        $sample['interfaces'][0]['rx_bytes'] += 7;
        $this->post($node, ['cpu' => 80, 'mem' => ['used' => 800], 'net' => ['in_speed' => 9, 'out_speed' => 10, 'counters' => $sample]]);
        $machine = ServerMachine::firstOrFail();
        $load = $machine->load_status;
        $state = (array) $this->db->getConnection()->table('v2_machine_traffic_state')->first();
        $days = $this->db->getConnection()->table('v2_machine_traffic_day')->get()->toArray();
        // Resolving the traffic service would fail: stale reports must exit before invoking it.
        $this->app->bind(MachineTrafficService::class, fn () => throw new \RuntimeException('Unexpected traffic processing'));
        foreach ([0, -30] as $offset) {
            $old = $sample;
            $old['sampled_at'] += $offset;
            $old['interfaces'][0]['rx_bytes'] += 999;
            $machine->forceFill(['last_seen_at' => 1])->save();
            $this->post($node, ['cpu' => 1, 'mem' => ['used' => 1], 'net' => ['counters' => $old]]);
            self::assertSame($load, $machine->fresh()->load_status);
            self::assertGreaterThan(1, $machine->fresh()->last_seen_at);
            self::assertSame(2, ServerMachineLoadHistory::count());
            self::assertSame($state, (array) $this->db->getConnection()->table('v2_machine_traffic_state')->first());
            self::assertEquals($days, $this->db->getConnection()->table('v2_machine_traffic_day')->get()->toArray());
        }
        $this->post($node, ['cpu' => 42]);
        self::assertSame(42.0, (float) $machine->fresh()->load_status['cpu']);
        self::assertSame(3, ServerMachineLoadHistory::count());
        self::assertSame([], $this->published);
    }

    public function test_host_foreign_key_nulls_on_delete_and_migration_rolls_back(): void
    {
        $explicit = $this->machine();
        $host = $this->machine();
        $node = $this->node(['machine_id' => $explicit->id, 'host_machine_id' => $host->id]);
        $host->delete();
        self::assertNull($node->fresh()->host_machine_id);
        self::assertSame($explicit->id, $node->fresh()->machine_id);
        $migration = require __DIR__ . '/../../database/migrations/2026_12_04_000002_add_host_identity_to_server_machine.php';
        $migration->down();
        $schema = $this->db->getConnection()->getSchemaBuilder();
        self::assertFalse($schema->hasColumn('v2_server', 'host_machine_id'));
        self::assertFalse($schema->hasColumn('v2_server_machine', 'host_id'));
        self::assertTrue($schema->hasColumn('v2_server', 'machine_id'));
        $migration->up();
        self::assertTrue($schema->hasColumn('v2_server', 'host_machine_id'));
    }

    public function test_missing_host_binding_column_fails_instead_of_silently_reporting(): void
    {
        $node = $this->node();
        $this->db->getConnection()->getSchemaBuilder()->table('v2_server', fn (Blueprint $t) => $t->dropConstrainedForeignId('host_machine_id'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Host identity migration is required');
        $this->post($node);
    }

    public function test_status_route_is_post_only_and_uses_existing_node_middleware(): void
    {
        $router = new Router($this->events, $this->app);
        (new ServerRoute())->map($router);
        $routes = array_values(array_filter($router->getRoutes()->getRoutes(), fn ($r) => $r->uri() === 'server/host/status'));
        self::assertCount(1, $routes);
        self::assertSame(['POST'], $routes[0]->methods());
        self::assertContains('server.v2', $routes[0]->gatherMiddleware());
    }
}
