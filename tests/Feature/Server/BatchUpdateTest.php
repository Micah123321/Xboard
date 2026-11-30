<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Models\Server;
use App\Services\ChildNodeRateService;
use App\Services\ServerAutoOnlineService;
use App\Services\ServerReconnectCooldownService;
use App\Services\ServerTcpCheckService;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Isolated controller integration: no app bootstrap, dotenv, disk DB or network probes. */
class BatchUpdateTest extends TestCase
{
    private Container $app;
    private Manager $db;
    private $tcp;
    private $autoOnline;
    private $cooldown;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('config', new Repository([
            'app' => ['timezone' => 'UTC'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        ]));
        $this->app->instance('cache', new CacheManager($this->app));
        $this->app->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $this->app));
        $this->app->instance(ResponseFactoryContract::class, new ResponseFactory(
            Mockery::mock(ViewFactory::class), Mockery::mock(Redirector::class)
        ));
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher(new Dispatcher($this->app));
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        Model::clearBootedModels();
        $this->db->getConnection()->getSchemaBuilder()->create('v2_server', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('type')->default('vless');
            $table->integer('parent_id')->nullable();
            $table->integer('machine_id')->nullable();
            $table->string('host')->default('main.example.test');
            $table->string('port')->default('443');
            $table->integer('server_port')->default(8443);
            $table->text('entry_points')->nullable();
            $table->text('protocol_settings')->nullable();
            foreach (['child_rate_enabled', 'entry_points_enabled', 'tcp_check_enabled', 'auto_online',
                'auto_online_cooldown_enabled', 'gfw_check_enabled', 'bandwidth_check_enabled',
                'gfw_auto_hidden', 'parent_auto_hidden'] as $field) {
                $table->boolean($field)->default(false);
            }
            $table->boolean('enabled')->default(true);
            $table->boolean('show')->default(true);
            $table->integer('gfw_auto_action_at')->nullable();
            $table->integer('parent_auto_action_at')->nullable();
            $table->timestamps();
        });
        $this->tcp = Mockery::mock(ServerTcpCheckService::class);
        $this->tcp->shouldReceive('syncServer')->andReturn([]);
        $this->app->instance(ServerTcpCheckService::class, $this->tcp);
        $this->autoOnline = Mockery::mock(ServerAutoOnlineService::class);
        $this->autoOnline->shouldReceive('syncServer')->andReturn([]);
        $this->app->instance(ServerAutoOnlineService::class, $this->autoOnline);
        $this->cooldown = Mockery::mock(ServerReconnectCooldownService::class);
        $this->cooldown->shouldReceive('reset');
        $this->app->instance(ServerReconnectCooldownService::class, $this->cooldown);
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        Mockery::close();
        parent::tearDown();
    }

    private function node(array $attributes = []): Server
    {
        return Server::create($attributes + ['type' => 'vless'])->refresh();
    }

    private function parentNode(array $attributes = []): Server
    {
        $parent = $this->node($attributes);
        Cache::put(ChildNodeRateService::capabilityKey($parent->id), 1);
        return $parent;
    }

    private function batch(array $ids, array $changes): void
    {
        $request = new class([], ['ids' => $ids] + $changes, [], [], [], ['REQUEST_METHOD' => 'POST']) extends Request {
            public function validate(array $rules): array
            {
                return app('validator')->make($this->all(), $rules)->validate();
            }
        };
        $response = (new ManageController())->batchUpdate($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->getData(true)['data']);
    }

    private function assertRejectedAtomically(array $ids, array $changes, string $field): void
    {
        $before = $this->db->getConnection()->table('v2_server')->orderBy('id')->get()->toJson();
        try {
            $this->batch($ids, $changes);
            self::fail('Expected validation failure');
        } catch (ValidationException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey($field, $error->errors());
            if ($field === 'child_rate_enabled' && ($changes[$field] ?? null) === true) {
                self::assertStringContainsString('节点 ', $error->errors()[$field][0]);
            }
        }
        self::assertSame($before, $this->db->getConnection()->table('v2_server')->orderBy('id')->get()->toJson());
        $this->tcp->shouldNotHaveReceived('syncServer');
        $this->autoOnline->shouldNotHaveReceived('syncServer');
        $this->cooldown->shouldNotHaveReceived('reset');
    }

    public function test_enables_and_disables_all_three_switches_without_losing_entries(): void
    {
        $parent = $this->parentNode();
        $entries = [['host' => 'extra.example.test', 'port' => 443]];
        $children = [$this->node(['parent_id' => $parent->id, 'entry_points' => $entries]),
            $this->node(['parent_id' => $parent->id, 'entry_points' => $entries])];
        $ids = array_map(fn ($node) => $node->id, $children);
        foreach ([true, false] as $enabled) {
            $this->batch($ids, ['child_rate_enabled' => $enabled, 'entry_points_enabled' => $enabled,
                'tcp_check_enabled' => $enabled]);
            foreach ($children as $child) {
                $child->refresh();
                self::assertSame($enabled, $child->child_rate_enabled);
                self::assertSame($enabled, $child->entry_points_enabled);
                self::assertSame($enabled, $child->tcp_check_enabled);
                self::assertSame($entries, $child->entry_points);
            }
        }
        $this->tcp->shouldHaveReceived('syncServer')->twice();
        self::assertFalse($parent->fresh()->child_rate_enabled);
    }

    public function test_unsubmitted_switches_keep_each_nodes_values(): void
    {
        $parent = $this->parentNode();
        $on = $this->node(['parent_id' => $parent->id, 'child_rate_enabled' => true,
            'entry_points_enabled' => true, 'entry_points' => [['host' => 'extra.example.test', 'port' => 443]],
            'tcp_check_enabled' => true]);
        $off = $this->node(['parent_id' => $parent->id]);
        $this->batch([$on->id, $off->id], ['gfw_check_enabled' => true]);
        foreach (['child_rate_enabled', 'entry_points_enabled', 'tcp_check_enabled'] as $field) {
            self::assertTrue($on->fresh()->{$field});
            self::assertFalse($off->fresh()->{$field});
        }
        $this->tcp->shouldHaveReceived('syncServer')->once();
    }

    public function test_tcp_normalizes_parents_and_syncs_children_including_snell(): void
    {
        $parent = $this->node(['type' => 'snell', 'auto_online' => true]);
        $child = $this->node(['type' => 'snell', 'parent_id' => $parent->id, 'auto_online' => true]);
        $this->batch([$parent->id, $child->id], ['tcp_check_enabled' => true]);
        self::assertFalse($parent->fresh()->tcp_check_enabled);
        self::assertTrue($child->fresh()->tcp_check_enabled);
        $this->tcp->shouldHaveReceived('syncServer')->once()->with(Mockery::on(fn ($node) => $node->id === $child->id));
        $this->autoOnline->shouldHaveReceived('syncServer')->once()->with(Mockery::on(fn ($node) => $node->id === $parent->id));
        $this->batch([$child->id], ['tcp_check_enabled' => false]);
        self::assertFalse($child->fresh()->tcp_check_enabled);
        $this->autoOnline->shouldHaveReceived('syncServer')->with(Mockery::on(fn ($node) => $node->id === $child->id))->once();
    }

    #[DataProvider('invalidChildRates')]
    public function test_child_rate_constraints_roll_back_the_whole_batch(string $scenario): void
    {
        $parent = $this->parentNode();
        $valid = $this->node(['parent_id' => $parent->id]);
        $attributes = match ($scenario) {
            'root' => [],
            'snell' => ['type' => 'snell', 'parent_id' => $this->parentNode(['type' => 'snell'])->id],
            'protocol' => ['type' => 'trojan', 'parent_id' => $parent->id],
            'capability' => ['parent_id' => $this->node()->id],
            'nested' => ['parent_id' => $valid->id],
            'missing' => ['parent_id' => 999],
            'hysteria' => ['type' => 'hysteria', 'protocol_settings' => ['version' => 1],
                'parent_id' => $this->parentNode(['type' => 'hysteria', 'protocol_settings' => ['version' => 2]])->id],
            'cipher' => ['type' => 'shadowsocks', 'protocol_settings' => ['cipher' => 'aes-128-gcm'],
                'parent_id' => $this->parentNode(['type' => 'shadowsocks', 'protocol_settings' => ['cipher' => 'aes-256-gcm']])->id],
        };
        $invalid = $this->node($attributes);
        $this->assertRejectedAtomically([$valid->id, $invalid->id],
            ['child_rate_enabled' => true, 'show' => 0], 'child_rate_enabled');
    }

    public static function invalidChildRates(): array
    {
        return array_map(fn ($value) => [$value], ['root', 'snell', 'protocol', 'capability', 'nested', 'missing', 'hysteria', 'cipher']);
    }

    #[DataProvider('invalidEntries')]
    public function test_invalid_entry_configuration_rejects_all_nodes(array $attributes, string $field): void
    {
        $valid = $this->node(['entry_points' => [['host' => 'extra.example.test', 'port' => 443]]]);
        $invalid = $this->node($attributes);
        $this->assertRejectedAtomically([$valid->id, $invalid->id],
            ['entry_points_enabled' => true, 'show' => 0], $field);
    }

    public static function invalidEntries(): array
    {
        return [
            'missing' => [[], 'entry_points'],
            'empty' => [['entry_points' => []], 'entry_points'],
            'bad host' => [['entry_points' => [['host' => 'https://bad.test', 'port' => 443]]], 'entry_points.0'],
            'bad port' => [['entry_points' => [['host' => 'extra.test', 'port' => 0]]], 'entry_points.0'],
            'malformed' => [['entry_points' => ['bad']], 'entry_points.0'],
            'duplicate main' => [['entry_points' => [['host' => 'MAIN.example.test.', 'port' => 443]]], 'entry_points.0.host'],
            'duplicate extras' => [['entry_points' => [['host' => 'extra.test', 'port' => 443], ['host' => 'EXTRA.test.', 'port' => 443]]], 'entry_points.1.host'],
            'too many' => [['entry_points' => array_fill(0, 21, ['host' => 'extra.test', 'port' => 443])], 'entry_points'],
            'primary host' => [['host' => 'https://bad.test', 'entry_points' => [['host' => 'extra.test', 'port' => 443]]], 'host'],
            'primary port range' => [['port' => '443-444', 'entry_points' => [['host' => 'extra.test', 'port' => 443]]], 'port'],
        ];
    }

    public function test_disabling_entries_keeps_even_legacy_invalid_lists(): void
    {
        $node = $this->node(['entry_points_enabled' => true, 'entry_points' => ['legacy']]);
        $this->batch([$node->id], ['entry_points_enabled' => false]);
        self::assertFalse($node->fresh()->entry_points_enabled);
        self::assertSame(['legacy'], $node->fresh()->entry_points);
    }

    public function test_host_changes_use_the_effective_enabled_entry_configuration(): void
    {
        $node = $this->node(['entry_points_enabled' => true,
            'entry_points' => [['host' => 'extra.test', 'port' => 443]]]);
        $this->assertRejectedAtomically([$node->id], ['host' => 'extra.test'], 'entry_points.0.host');
    }

    #[DataProvider('booleanEncodings')]
    public function test_laravel_boolean_encodings_are_saved(mixed $value, bool $expected): void
    {
        $parent = $this->parentNode();
        $node = $this->node(['parent_id' => $parent->id,
            'entry_points' => [['host' => 'extra.test', 'port' => 443]]]);
        $this->batch([$node->id], ['child_rate_enabled' => $value,
            'entry_points_enabled' => $value, 'tcp_check_enabled' => $value]);
        $node->refresh();
        foreach (['child_rate_enabled', 'entry_points_enabled', 'tcp_check_enabled'] as $field) {
            self::assertSame($expected, $node->{$field});
        }
    }

    public static function booleanEncodings(): array
    {
        return [[0, false], [1, true], ['0', false], ['1', true]];
    }

    public function test_entry_selection_is_available_for_snell_and_top_level_nodes(): void
    {
        $entries = [['host' => 'extra.test', 'port' => 443]];
        $parent = $this->node(['type' => 'snell', 'entry_points' => $entries]);
        $child = $this->node(['type' => 'snell', 'parent_id' => $parent->id, 'entry_points' => $entries]);
        $this->batch([$parent->id, $child->id], ['entry_points_enabled' => true]);
        self::assertTrue($parent->fresh()->entry_points_enabled);
        self::assertTrue($child->fresh()->entry_points_enabled);
        self::assertSame($entries, $parent->fresh()->entry_points);
        self::assertSame($entries, $child->fresh()->entry_points);
    }

    #[DataProvider('invalidBooleans')]
    public function test_new_flags_reject_non_booleans_before_writes(string $field, mixed $value): void
    {
        $node = $this->node();
        $this->assertRejectedAtomically([$node->id], [$field => $value, 'show' => 0], $field);
    }

    public static function invalidBooleans(): array
    {
        $cases = [];
        foreach (['child_rate_enabled', 'entry_points_enabled', 'tcp_check_enabled'] as $field) {
            foreach ([null, 2, 'true', []] as $index => $value) {
                $cases[$field . '-' . $index] = [$field, $value];
            }
        }
        return $cases;
    }

    public function test_existing_switches_and_cooldown_visibility_normalization_are_preserved(): void
    {
        $node = $this->node(['gfw_auto_hidden' => true, 'gfw_auto_action_at' => 123,
            'parent_auto_hidden' => true, 'parent_auto_action_at' => 123]);
        $this->batch([$node->id], ['show' => 0, 'auto_online' => true, 'auto_online_cooldown_enabled' => true,
            'gfw_check_enabled' => true, 'bandwidth_check_enabled' => true, 'enabled' => false]);
        $node->refresh();
        self::assertFalse($node->show);
        self::assertFalse($node->enabled);
        self::assertFalse($node->gfw_auto_hidden);
        self::assertFalse($node->parent_auto_hidden);
        self::assertNull($node->gfw_auto_action_at);
        self::assertNull($node->parent_auto_action_at);
        foreach (['auto_online', 'auto_online_cooldown_enabled', 'gfw_check_enabled', 'bandwidth_check_enabled'] as $field) {
            self::assertTrue($node->{$field});
        }
        $this->cooldown->shouldNotHaveReceived('reset');
        $this->autoOnline->shouldHaveReceived('syncServer')->once();
        $this->batch([$node->id], ['auto_online' => false]);
        self::assertFalse($node->fresh()->auto_online_cooldown_enabled);
        $this->cooldown->shouldHaveReceived('reset')->once();
    }
}
