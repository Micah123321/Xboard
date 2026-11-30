<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\Flux\FluxClient;
use App\Services\Flux\FluxEntryManager;
use App\Services\ServerTcpCheckService;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

/** No project bootstrap, dotenv, external transport, file-backed DB or production cache. */
class FluxEntryTest extends TestCase
{
    private Application $app;
    private FluxEntryManager $manager;
    private array $rules;
    private array $policy = ['primary' => '192.0.2.2', 'extras' => ['192.0.2.1'], 'mode' => 'preserve'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Application(sys_get_temp_dir() . '/flux-test-' . bin2hex(random_bytes(8)));
        $this->app->instance('config', new Repository([
            'app' => ['key' => 'base64:' . base64_encode(str_repeat('x', 32)), 'locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'flux_entry' => ['url' => 'https://flux.example.test', 'base_url' => 'https://flux.example.test', 'token' => 'fixture'],
            'nya_entry_sync' => ['server_ids' => []],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('encrypter', new \Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
        foreach ([\Illuminate\Filesystem\FilesystemServiceProvider::class, \Illuminate\Database\DatabaseServiceProvider::class,
            \Illuminate\Translation\TranslationServiceProvider::class, \Illuminate\Validation\ValidationServiceProvider::class,
            \Illuminate\Cache\CacheServiceProvider::class] as $provider) {
            $this->app->register($provider);
        }
        $this->app->boot();
        Http::preventStrayRequests();
        $this->app->instance(ServerTcpCheckService::class, new class extends ServerTcpCheckService {
            public function primeEntryHealth(Server $server): bool { return true; }
        });
        Schema::create('v2_server', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('type')->default('trojan');
            $t->integer('parent_id')->nullable(); $t->string('host'); $t->string('port');
            $t->integer('server_port')->default(8443); $t->boolean('enabled')->default(true);
            $t->boolean('entry_points_enabled')->default(false); $t->text('entry_points')->nullable();
            $t->boolean('tcp_check_enabled')->default(false); $t->timestamps();
        });
        (require dirname(__DIR__, 3) . '/database/migrations/2026_11_27_215700_create_flux_entry_tables.php')->up();
        $this->rules = [];
        foreach ([1 => 8443, 2 => 50019, 3 => 50017] as $id => $port) {
            DB::table('v2_server')->insert(['id' => $id, 'parent_id' => $id === 1 ? null : 1, 'name' => 'node-' . $id,
                'host' => '192.0.2.1', 'port' => $port, 'entry_points_enabled' => $id === 2,
                'entry_points' => json_encode([['host' => '192.0.2.2', 'port' => $port]])]);
            if ($id !== 1) {
                $this->rules[] = ['id' => $id * 10, 'tunnel_id' => 4, 'tunnel_name' => 'test', 'name' => 'forward-' . $id,
                    'port' => $port, 'hosts' => ['192.0.2.1', '192.0.2.2'], 'status' => 1];
            }
        }
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        Model::clearBootedModels();
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        $this->app->flush();
        \Illuminate\Container\Container::setInstance(null);
        parent::tearDown();
    }

    private function group(): int
    {
        $this->manager = $this->app->make(FluxEntryManager::class);
        $this->manager->bind(['name' => 'fixture', 'tunnel_id' => 4, 'bindings' => [
            ['server_id' => 2, 'forward_id' => 20], ['server_id' => 3, 'forward_id' => 30],
        ]], $this->rules);
        return (int) $this->manager->state()['groups'][0]['id'];
    }

    public function test_flux_reader_only_lists_rules_and_normalizes_addresses(): void
    {
        $url = 'https://flux.example.test/api/v1/forward/list';
        Http::fake([$url => Http::response(['code' => 0, 'data' => [[
            'id' => 20, 'name' => 'test', 'tunnelId' => 4, 'tunnelName' => 'test', 'inPort' => 50019,
            'status' => 1, 'inIp' => "ENTRY.example.test.\n192.0.2.1,[2001:db8::1]", 'remoteAddr' => 'ignored.invalid',
        ]]])]);
        $rules = (new FluxClient)->rules();
        self::assertSame(['entry.example.test', '192.0.2.1', '2001:db8::1'], $rules[0]['hosts']);
        self::assertSame(50019, $rules[0]['port']);
        self::assertArrayNotHasKey('remoteAddr', $rules[0]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === $url
            && $request->hasHeader('Authorization', 'fixture'));
    }

    public function test_settings_expose_only_a_valid_origin_and_credential_presence(): void
    {
        Http::fake();
        $client = new FluxClient;
        config(['flux_entry.url' => 'https://flux.example.test:443/', 'flux_entry.token' => 'fixture-private']);
        self::assertSame(['url' => 'https://flux.example.test', 'token_present' => true, 'configured' => true], $client->connectionInfo());
        config(['flux_entry.token' => '']);
        self::assertSame(['url' => 'https://flux.example.test', 'token_present' => false, 'configured' => false], $client->connectionInfo());
        config(['flux_entry.url' => 'https://user:fixture-private@flux.example.test/?token=private']);
        self::assertSame(['url' => null, 'token_present' => false, 'configured' => false], $client->connectionInfo());
        Http::assertNothingSent();
    }

    public function test_mounted_credential_is_redacted_rotatable_and_does_not_fall_back(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'flux-synthetic-');
        self::assertNotFalse($file);
        try {
            config(['flux_entry.token_file' => $file, 'flux_entry.token' => 'fixture-stale']);
            $client = new FluxClient;
            Http::fake(['https://flux.example.test/*' => Http::response(['code' => 0, 'data' => []])]);
            foreach (['fixture-first', 'fixture-rotated'] as $value) {
                file_put_contents($file, $value . "\r\n");
                self::assertSame(['url' => 'https://flux.example.test', 'token_present' => true, 'configured' => true], $client->connectionInfo());
                self::assertSame([], $client->rules());
                Http::assertSent(fn ($request) => $request->hasHeader('Authorization', $value));
            }
            file_put_contents($file, "bad\nvalue");
            self::assertFalse($client->configured());
            unlink($file);
            self::assertFalse($client->connectionInfo()['token_present']);
            self::assertFalse($client->configured());
            Http::assertSentCount(2);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_flux_expired_credentials_are_not_an_empty_list(): void
    {
        Http::fake(['https://flux.example.test/*' => Http::response(['code' => 401, 'msg' => 'fixture'])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('FLUX_AUTH_ERROR');
        (new FluxClient)->rules();
    }

    public function test_publish_and_rollback_preserve_each_port_and_parent(): void
    {
        $id = $this->group();
        $before = DB::table('v2_server')->orderBy('id')->get(['id','host','port','server_port'])->toArray();
        $preview = $this->manager->preview($id, $this->policy, $this->rules);
        self::assertSame([], $preview['conflicts']);
        self::assertCount(2, $preview['rows']);
        self::assertSame('192.0.2.1', Server::find(2)->host);
        $this->manager->publish($id, $this->policy, $this->rules, $preview['token']);
        self::assertSame('192.0.2.1', Server::find(1)->host);
        self::assertSame('192.0.2.2', Server::find(2)->host);
        self::assertSame('192.0.2.2', Server::find(3)->host);
        self::assertTrue(Server::find(2)->entry_points_enabled);
        self::assertFalse(Server::find(3)->entry_points_enabled);
        self::assertEquals([['host' => '192.0.2.1', 'port' => 50017]], Server::find(3)->entry_points);
        $batch = $this->manager->state()['history'][0];
        $this->manager->rollback($batch['id']);
        self::assertEquals($before, DB::table('v2_server')->orderBy('id')->get(['id','host','port','server_port'])->toArray());
        self::assertTrue((bool) $this->manager->state()['history'][0]['rolled_back']);
    }

    public function test_stale_preview_does_not_partially_publish(): void
    {
        $id = $this->group();
        $token = $this->manager->preview($id, $this->policy, $this->rules)['token'];
        DB::table('v2_server')->where('id', 3)->update(['host' => '198.51.100.9']);
        try {
            $this->manager->publish($id, $this->policy, $this->rules, $token);
        } catch (\RuntimeException $e) {
            self::assertSame('FLUX_STALE_PREVIEW', $e->getMessage());
            self::assertSame('192.0.2.1', Server::find(2)->host);
            self::assertSame('198.51.100.9', Server::find(3)->host);
            self::assertCount(0, $this->manager->state()['history']);
            return;
        }
        self::fail('Stale preview accepted');
    }

    public function test_controller_accepts_real_preview_token_and_returns_conflicts(): void
    {
        $id = $this->group();
        $this->app->instance('request', \Illuminate\Http\Request::create('/'));
        $this->app->instance(\Illuminate\Contracts\View\Factory::class, $this->createStub(\Illuminate\Contracts\View\Factory::class));
        (new \Illuminate\Foundation\Providers\FoundationServiceProvider($this->app))->registerRequestValidation();
        $reader = $this->createStub(FluxClient::class);
        $reader->method('rules')->willReturn($this->rules);
        $controller = new \App\Http\Controllers\V2\Admin\FluxEntryController($reader, $this->manager);
        $base = ['group_id' => $id] + $this->policy;
        $request = fn ($values) => \Illuminate\Http\Request::create('/', 'POST', $values);
        $preview = $controller->callAction('preview', [$request($base)])->getData(true)['data'];
        $input = $base + ['token' => $preview['token']];
        self::assertSame(200, $controller->callAction('publish', [$request($input)])->status());
        self::assertSame(409, $controller->callAction('publish', [$request($input)])->status());
        $state = $controller->state()->getData(true)['data'];
        self::assertCount(2, $state['nodes']);
        self::assertCount(1, $state['history']);
    }

    public function test_group_from_other_panel_cannot_publish_even_with_same_rule_ids(): void
    {
        $id = $this->group();
        config(['flux_entry.url' => 'https://other.example.test']);
        $this->expectExceptionMessage('FLUX_SOURCE_CHANGED');
        $this->manager->preview($id, $this->policy, $this->rules);
    }

    public function test_nya_cannot_update_a_flux_managed_server(): void
    {
        $this->group();
        $reader = $this->createStub(\App\Services\Nya\NyaClient::class);
        $reader->method('fetchEntries')->willReturn([['port' => 50019, 'rule_id' => 12, 'ips' => ['198.51.100.9']]]);
        $this->expectExceptionMessage('Flux manages');
        (new \App\Services\Nya\NyaEntrySyncService($reader))->sync(false, [2]);
    }

    public function test_failed_preflight_is_atomic_and_success_seeds_subscription_health(): void
    {
        $id = $this->group();
        DB::table('v2_server')->whereIn('id', [2, 3])->update(['tcp_check_enabled' => true]);
        $probe = new class extends ServerTcpCheckService {
            public bool $fail = true;
            protected function probeEntries(array $entries): array
            {
                return array_map(fn ($pair) => $pair + ['online' => !$this->fail || $pair['port'] !== 50017], $entries);
            }
        };
        $this->app->instance(ServerTcpCheckService::class, $probe);
        $policy = array_replace($this->policy, ['mode' => 'random']);
        $token = $this->manager->preview($id, $policy, $this->rules)['token'];
        try {
            $this->manager->publish($id, $policy, $this->rules, $token);
            self::fail('Preflight unexpectedly passed');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('FLUX_ENTRY_HEALTH_FAILED', $e->getMessage());
        }
        self::assertSame('192.0.2.1', Server::find(2)->host);
        self::assertCount(0, $this->manager->state()['history']);
        $probe->fail = false;
        $published = $this->manager->publish($id, $policy, $this->rules, $token);
        $subscriptions = new \App\Services\ServerEntryPointService;
        self::assertNotNull($subscriptions->selectForSubscription(Server::find(2)));
        $probe->fail = true;
        try {
            $this->manager->rollback($published['id']);
            self::fail('Rollback should stop if the old pool fails its probe');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('FLUX_ENTRY_HEALTH_FAILED', $e->getMessage());
        }
        self::assertSame('192.0.2.2', Server::find(2)->host);
        self::assertFalse($this->manager->state()['history'][0]['rolled_back']);
        $probe->fail = false;
        $this->manager->rollback($published['id']);
        self::assertNotNull($subscriptions->selectForSubscription(Server::find(2)));
    }

    public function test_rollback_rejects_manual_edits_and_unbound_history(): void
    {
        $id = $this->group();
        $token = $this->manager->preview($id, $this->policy, $this->rules)['token'];
        $batch = $this->manager->publish($id, $this->policy, $this->rules, $token)['id'];
        DB::table('v2_server')->where('id', 3)->update(['host' => '198.51.100.77']);
        try {
            $this->manager->rollback($batch);
            self::fail('Rollback should preserve manual edits');
        } catch (\RuntimeException $e) {
            self::assertSame('FLUX_ROLLBACK_CONFLICT', $e->getMessage());
        }
        self::assertSame('192.0.2.2', Server::find(2)->host);
        $this->manager->unbind($id);
        $this->expectExceptionMessage('FLUX_GROUP_NOT_FOUND');
        $this->manager->rollback($batch);
    }

    public function test_missing_rule_host_blocks_whole_group_and_only_mode_keeps_extra_list(): void
    {
        $id = $this->group();
        $bad = $this->rules;
        $bad[1]['hosts'] = ['192.0.2.1'];
        self::assertNotEmpty($this->manager->preview($id, $this->policy, $bad)['conflicts']);
        $policy = array_replace($this->policy, ['mode' => 'only']);
        $token = $this->manager->preview($id, $policy, $this->rules)['token'];
        $this->manager->publish($id, $policy, $this->rules, $token);
        self::assertFalse(Server::find(2)->entry_points_enabled);
        self::assertNotEmpty(Server::find(2)->entry_points);
    }
}
