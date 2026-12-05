<?php

namespace Tests\Unit;

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Middleware\RequestLog;
use App\Http\Requests\Admin\ConfigSave;
use App\Support\Setting;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Mockery;

class NodeInstallConfigTest extends TestCase
{
    private Container $app;
    private Manager $db;
    private Factory $validator;
    private array $settings = [];

    protected function setUp(): void
    {
        // No Laravel bootstrap, .env, filesystem cache, or external service configuration.
        $this->app = new Container();
        Container::setInstance($this->app);
        $this->app->instance('app', $this->app);
        $this->app->instance('config', new Repository());
        $settings = Mockery::mock(Setting::class);
        $settings->shouldReceive('get')->andReturnUsing(fn ($key) => $this->settings[$key] ?? null);
        $settings->shouldReceive('save')->andReturnUsing(function (array $values): bool {
            $this->settings = array_replace($this->settings, $values);
            return true;
        });
        $this->app->instance(Setting::class, $settings);
        $response = Mockery::mock(ResponseFactory::class);
        $response->shouldReceive('json')->andReturnUsing(static fn ($data, $status) => new JsonResponse($data, $status));
        $this->app->instance(ResponseFactory::class, $response);
        $this->validator = new Factory(new Translator(new ArrayLoader(), 'en'), $this->app);
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        self::assertSame(':memory:', $this->db->getConnection()->getConfig('database'));
        $this->db->schema()->create('v2_admin_audit_log', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('admin_id');
            $table->string('action');
            $table->string('method');
            $table->text('uri');
            $table->text('request_data');
            $table->string('ip')->nullable();
            $table->integer('created_at');
            $table->integer('updated_at');
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testServerGroupReadsValidatedInstallationSettingsAndNullableReset(): void
    {
        $values = [
            'node_install_panel_url' => 'https://fixed.example.test/base',
            'node_install_dns_provider' => 'cloudflare',
            'node_install_cf_api_token' => 'fake-global-cf',
            'node_install_ali_access_key_id' => 'fake-global-ali-id',
            'node_install_ali_access_key_secret' => 'fake-global-ali-secret',
        ];
        $controller = new ConfigController();
        foreach ([$values, array_fill_keys(array_keys($values), null)] as $payload) {
            $request = ConfigSave::create('/api/v2/test-admin/config/save', 'POST', $payload);
            $request->setValidator($this->validator->make($payload, $request->rules()));
            self::assertSame(200, $controller->save($request)->getStatusCode());
            self::assertSame($payload, $this->settings);
            $data = $controller->fetch(Request::create('/api/v2/test-admin/config/fetch', 'GET', ['key' => 'server']))->getData(true);
            foreach ($payload as $key => $value) {
                self::assertArrayHasKey($key, $data['data']['server']);
                self::assertSame($value ?? ($key === 'node_install_dns_provider' ? '' : null), $data['data']['server'][$key]);
            }
        }
    }

    #[DataProvider('installationSettings')]
    public function testInstallationSettingValidation(array $values, bool $valid): void
    {
        $validator = $this->validator->make($values, (new ConfigSave())->rules());
        self::assertSame($valid, $validator->passes());
    }

    public static function installationSettings(): array
    {
        return [
            'empty' => [[], true],
            'nullable' => [[
                'node_install_panel_url' => null, 'node_install_dns_provider' => null,
                'node_install_cf_api_token' => null, 'node_install_ali_access_key_id' => null,
                'node_install_ali_access_key_secret' => null,
            ], true],
            'empty-provider-and-credentials' => [[
                'node_install_panel_url' => '', 'node_install_dns_provider' => '',
                'node_install_cf_api_token' => '', 'node_install_ali_access_key_id' => '',
                'node_install_ali_access_key_secret' => '',
            ], true],
            'http' => [['node_install_panel_url' => 'http://panel.example.test:8080/base'], true],
            'https' => [['node_install_panel_url' => 'https://panel.example.test'], true],
            'relative' => [['node_install_panel_url' => '/panel'], false],
            'userinfo' => [['node_install_panel_url' => 'https://demo@panel.example.test'], false],
            'query' => [['node_install_panel_url' => 'https://panel.example.test?key=value'], false],
            'fragment' => [['node_install_panel_url' => 'https://panel.example.test/#panel'], false],
            'oversized-token' => [['node_install_cf_api_token' => str_repeat('x', 8193)], false],
            'token-newline' => [['node_install_cf_api_token' => "fake\ntoken"], false],
            'token-space' => [['node_install_cf_api_token' => 'fake token'], false],
            'ftp' => [['node_install_panel_url' => 'ftp://panel.example.test'], false],
            'url-array' => [['node_install_panel_url' => ['https://panel.example.test']], false],
            'cloudflare' => [['node_install_dns_provider' => 'cloudflare'], true],
            'alidns' => [['node_install_dns_provider' => 'alidns'], true],
            'unknown-provider' => [['node_install_dns_provider' => 'route53'], false],
            'legacy-provider-alias' => [['node_install_dns_provider' => 'cf'], false],
            'provider-array' => [['node_install_dns_provider' => ['cloudflare']], false],
            'cf-token-string' => [['node_install_cf_api_token' => 'fake-cf'], true],
            'cf-token-number' => [['node_install_cf_api_token' => 123], false],
            'cf-token-array' => [['node_install_cf_api_token' => ['fake']], false],
            'ali-id-string' => [['node_install_ali_access_key_id' => 'fake-id'], true],
            'ali-id-number' => [['node_install_ali_access_key_id' => 123], false],
            'ali-secret-string' => [['node_install_ali_access_key_secret' => 'fake-secret'], true],
            'ali-secret-array' => [['node_install_ali_access_key_secret' => ['fake']], false],
        ];
    }

    public function testAuditExcludesDnsCredentialsFromBodyAndQueryString(): void
    {
        $input = [
            'node_install_panel_url' => 'https://fixed.example.test',
            'node_install_dns_provider' => 'alidns',
            'node_install_cf_api_token' => 'fake-body-cf',
            'node_install_ali_access_key_id' => 'fake-body-id',
            'node_install_ali_access_key_secret' => 'fake-body-secret',
            'token' => 'fake-existing-token',
        ];
        $request = Request::create('/api/v2/test-admin/config/save?node_install_cf_api_token=fake-query-cf', 'POST', $input);
        $request->setUserResolver(static fn () => (object) ['id' => 9, 'is_admin' => true]);
        $response = new JsonResponse(['data' => true]);
        self::assertSame($response, (new RequestLog())->handle($request, static fn () => $response));
        $row = (array) DB::table('v2_admin_audit_log')->sole();
        self::assertSame('config.save', $row['action']);
        self::assertSame([
            'node_install_panel_url' => 'https://fixed.example.test', 'node_install_dns_provider' => 'alidns',
        ], json_decode($row['request_data'], true));
        self::assertStringNotContainsString('fake-', json_encode($row));
        self::assertSame('api/v2/test-admin/config/save', $row['uri']);
    }
}
