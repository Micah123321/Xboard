<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Admin\Server\InstallController;
use App\Http\Middleware\RequestLog;
use App\Http\Routes\V2\AdminRoute;
use App\Models\Server;
use App\Services\NodeInstallService;
use App\Support\Setting;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class NodeInstallServiceTest extends TestCase
{
    private Container $app;
    private Manager $db;
    private NodeInstallService $service;
    private array $settings;

    protected function setUp(): void
    {
        $this->app = new Container();
        Container::setInstance($this->app);
        $this->app->instance('app', $this->app);
        $this->app->instance('config', new Repository(['app' => ['key' => 'fake-test-key', 'timezone' => 'UTC']]));
        $this->settings = ['app_url' => 'https://panel.example.test', 'server_token' => 'fake-node-token', 'secure_path' => 'test-admin'];
        $settings = \Mockery::mock(Setting::class);
        $settings->shouldReceive('get')->andReturnUsing(fn ($key) => $this->settings[$key] ?? null);
        $this->app->instance(Setting::class, $settings);
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher(new Dispatcher($this->app));
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        self::assertSame(':memory:', $this->db->getConnection()->getConfig('database'));
        $this->db->schema()->create('v2_server', function (Blueprint $t) {
            $t->increments('id');
            $t->string('type');
            $t->boolean('enabled');
            $t->unsignedInteger('parent_id')->nullable();
            $t->text('protocol_settings')->nullable();
            $t->text('cert_config')->nullable();
            $t->timestamps();
        });
        $this->db->schema()->create('v2_node_update_discoveries', function (Blueprint $t) {
            $t->unsignedInteger('node_id')->primary();
            $t->string('installation_id');
            $t->string('version');
            $t->timestamp('last_seen_at')->nullable();
        });
        $this->service = new NodeInstallService();
    }

    protected function tearDown(): void
    {
        \Mockery::close();
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function node(string $type = 'vmess', array $cert = [], array $protocol = []): Server
    {
        $node = new Server();
        $node->setRawAttributes(['id' => 17, 'type' => $type, 'enabled' => 1,
            'host' => 'never-use-this-host.example.test', 'protocol_settings' => json_encode($protocol),
            'cert_config' => json_encode($cert)]);
        $node->setAppends([]);
        return $node;
    }

    private function generate(Server $node, array $options = []): array
    {
        $request = Request::create('https://fallback.example.test/api/v2/test-admin/server/manage/installCommand', 'POST');
        $request->headers->set('Authorization', 'Bearer fake-admin-session-token');
        return $this->service->installCommand($node, $request, $options);
    }

    public function testSettingsTokenAndRequestFallback(): void
    {
        $result = $this->generate($this->node());
        self::assertFalse($result['needs_configuration']);
        self::assertStringContainsString("'-t' 'fake-node-token' '-n' '17'", $result['command']);
        self::assertStringNotContainsString('fake-admin-session-token', $result['command']);
        self::assertSame('none', $result['defaults']['cert_mode']);
        self::assertSame('https://panel.example.test', $result['defaults']['panel_url']);
        $this->settings['app_url'] = '';
        self::assertSame('https://fallback.example.test', $this->generate($this->node())['defaults']['panel_url']);
        self::assertSame('https://override.example.test/base', $this->generate($this->node(), ['panel_url' => 'https://override.example.test/base/'])['defaults']['panel_url']);
    }

    public function testTlsNeedsExplicitModeAndDomainWithoutGuessingHost(): void
    {
        foreach (['hysteria', 'tuic', 'anytls', 'trojan', 'vmess', 'vless', 'socks', 'http', 'naive'] as $type) {
            $result = $this->generate($this->node($type, [], ['tls' => 1]));
            self::assertNull($result['command']);
            self::assertSame(['cert_mode', 'cert_domain'], $result['fields']);
            self::assertSame('', $result['defaults']['cert_domain']);
        }
        self::assertFalse($this->generate($this->node('vless', [], ['tls' => 2]))['needs_configuration']);
    }

    public function testExplicitSelfAndHttpOptionsDoNotMutateNode(): void
    {
        $node = $this->node('hysteria');
        $original = $node->getAttributes();
        foreach (['self', 'http'] as $mode) {
            $result = $this->generate($node, ['cert_mode' => $mode, 'cert_domain' => 'tls.example.test', 'cert_email' => 'acme@example.test']);
            self::assertFalse($result['needs_configuration']);
            self::assertStringContainsString("'--cert-mode' '".$mode."' '--cert-domain' 'tls.example.test'", $result['command']);
        }
        self::assertSame($original, $node->getAttributes());
    }

    public function testMalformedCertificateAndPanelInputsNeedConfiguration(): void
    {
        $result = $this->generate($this->node('tuic'), ['cert_mode' => 'http', 'cert_domain' => 'bad domain',
            'cert_email' => 'not-an-email', 'panel_url' => 'https://user:password@panel.example.test']);
        self::assertNull($result['command']);
        self::assertSame(['panel_url', 'cert_domain', 'cert_email'], $result['fields']);
        $result = $this->generate($this->node('tuic', ['mode' => 'file', 'cert_file' => 'relative.pem', 'key_file' => '/certs/key.pem']));
        self::assertSame(['cert_file'], $result['fields']);
        $result = $this->generate($this->node('tuic'), ['cert_mode' => 'dns', 'cert_domain' => '*.example.test',
            'dns_provider' => 'cloudflare', 'dns_env' => ['CF_API_TOKEN' => 'fake-token']]);
        self::assertFalse($result['needs_configuration']);
    }

    public function testModeAliasAndDnsCredentialsStayOutOfDefaults(): void
    {
        $cert = ['mode' => 'dns', 'domain' => 'tls.example.test', 'dns_provider' => 'cloudflare', 'dns_env' => ['CF_API_TOKEN' => 'fake-dns-secret']];
        $node = $this->node('hysteria', $cert);
        $result = $this->generate($node);
        self::assertFalse($result['needs_configuration']);
        self::assertTrue($result['has_saved_dns_env']);
        self::assertStringContainsString("'--cert-dns-env' 'CF_API_TOKEN=fake-dns-secret'", $result['command']);
        self::assertStringNotContainsString('fake-dns-secret', json_encode($result['defaults']));
        self::assertArrayNotHasKey('dns_env', $result['defaults']);
        self::assertSame($cert, $node->cert_config);
        $conflict = $this->generate($node, ['cert_domain' => 'different.example.test']);
        self::assertNull($conflict['command']);
        self::assertContains('cert_config', $conflict['fields']);
        $cert['cert_mode'] = 'http';
        self::assertSame('http', $this->generate($this->node('hysteria', $cert))['defaults']['cert_mode']);
    }

    public function testDnsMissingCredentialsAndAliDnsAliases(): void
    {
        $options = ['cert_mode' => 'dns', 'cert_domain' => 'tls.example.test'];
        $result = $this->generate($this->node('hysteria'), $options);
        self::assertSame(['dns_provider', 'dns_env'], $result['fields']);
        $options['dns_provider'] = 'alidns';
        $options['dns_env'] = ['ALICLOUD_ACCESS_KEY_ID' => 'fake-id'];
        self::assertSame(['dns_env'], $this->generate($this->node('hysteria'), $options)['fields']);
        $options['dns_env']['ALIYUN_ACCESS_KEY_SECRET'] = 'fake-secret';
        $result = $this->generate($this->node('hysteria'), $options);
        self::assertFalse($result['needs_configuration']);
        self::assertFalse($result['has_saved_dns_env']);
        self::assertStringNotContainsString('fake-secret', json_encode($result['defaults']));
    }

    public function testFileAndContentUsePanelOnly(): void
    {
        $file = ['cert_mode' => 'file', 'cert_file' => '/certs/node.pem', 'key_file' => '/certs/node.key'];
        $result = $this->generate($this->node('tuic', $file));
        self::assertFalse($result['needs_configuration']);
        self::assertStringContainsString("'--cert-mode' 'none'", $result['command']);
        self::assertStringNotContainsString('--cert-file', $result['command']);
        $result = $this->generate($this->node('tuic'), ['cert_mode' => 'file', 'cert_file' => '/x.pem', 'key_file' => '/x.key']);
        self::assertNull($result['command']);
        self::assertContains('cert_config', $result['fields']);
        $content = ['mode' => 'content', 'cert_content' => "FAKE CERT\nCONTENT", 'key_content' => "FAKE PRIVATE\nCONTENT"];
        $result = $this->generate($this->node('tuic', $content));
        self::assertFalse($result['needs_configuration']);
        self::assertStringNotContainsString('PRIVATE', json_encode($result));
        unset($content['key_content']);
        self::assertContains('cert_config', $this->generate($this->node('tuic', $content))['fields']);
    }

    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsAreRejectedWithoutEchoingSecrets(array $options): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $this->generate($this->node(), $options);
    }

    public static function invalidOptions(): array
    {
        return [
            [['token' => 'override']], [['cert_domain' => "bad\ndomain"]], [['cert_email' => "a\rb"]],
            [['cert_file' => "a\0b"]], [['key_file' => "a\x7fb"]], [['cert_mode' => 'made-up']],
            [['dns_env' => ['bad-key' => 'fake-secret']]], [['dns_env' => ['CF_API_TOKEN' => "fake\nsecret"]]],
            [['dns_env' => ['CF_API_TOKEN' => ['nested']]]], [['dns_env' => 'not-an-object']], [['panel_url' => null]],
        ];
    }

    public function testSavedSniUsesOnlyTheSelectedProtocolsTlsField(): void
    {
        foreach (['vmess', 'vless', 'trojan', 'socks', 'http', 'naive'] as $type) {
            $node = $this->node($type, [], ['tls' => 1,
                'tls_settings' => ['server_name' => 'abc123.023467.xyz'],
                'server_name' => 'legacy-decoy.example.test',
                'reality_settings' => ['server_name' => 'reality-decoy.example.test']]);
            $before = $node->getAttributes();
            $result = $this->generate($node, ['cert_mode' => 'self']);
            self::assertSame('abc123.023467.xyz', $result['defaults']['cert_domain']);
            self::assertStringContainsString("'--cert-domain' 'abc123.023467.xyz'", $result['command']);
            self::assertSame($result, $this->generate($node, ['cert_mode' => 'self']));
            self::assertSame($before, $node->getAttributes());
        }
        foreach (['hysteria', 'tuic', 'anytls'] as $type) {
            $node = $this->node($type, [], ['tls' => ['server_name' => 'xyz456.xqqqx.com'],
                'tls_settings' => ['server_name' => 'wrong-storage.example.test']]);
            $result = $this->generate($node, ['cert_mode' => 'http']);
            self::assertFalse($result['needs_configuration']);
            self::assertSame('xyz456.xqqqx.com', $result['defaults']['cert_domain']);
        }
        $node = $this->node('tuic', ['cert_mode' => 'self', 'domain' => 'saved.example.test'],
            ['tls' => ['server_name' => 'sni.example.test']]);
        self::assertSame('saved.example.test', $this->generate($node)['defaults']['cert_domain']);
        $override = $this->generate($node, ['cert_domain' => 'explicit.example.test']);
        self::assertSame('explicit.example.test', $override['defaults']['cert_domain']);
        self::assertContains('cert_config', $override['fields']);
    }

    public function testInvalidOrUnrelatedSniStillRequiresDomain(): void
    {
        foreach ([null, '', 'bad domain', 'bad_domain.example.test', 'https://tls.example.test', '*.example.test', '192.0.2.1', "bad
domain"] as $sni) {
            $result = $this->generate($this->node('tuic', [], ['tls' => ['server_name' => $sni]]), ['cert_mode' => 'http']);
            self::assertSame('', $result['defaults']['cert_domain']);
            self::assertSame(['cert_domain'], $result['fields']);
            self::assertNull($result['command']);
        }
        foreach ([['tls' => 1, 'server_name' => 'legacy.example.test'],
            ['tls' => 1, 'reality_settings' => ['server_name' => 'reality.example.test']]] as $protocol) {
            self::assertSame(['cert_domain'], $this->generate($this->node('trojan', [], $protocol), ['cert_mode' => 'self'])['fields']);
        }
        self::assertSame(['cert_domain'], $this->generate($this->node('anytls', [],
            ['tls_settings' => ['server_name' => 'wrong-storage.example.test']]), ['cert_mode' => 'self'])['fields']);
    }

    public function testFixedPanelUrlPrecedenceAndValidation(): void
    {
        $this->settings['node_install_panel_url'] = 'https://fixed.example.test/base/';
        self::assertSame('https://fixed.example.test/base', $this->generate($this->node())['defaults']['panel_url']);
        self::assertSame('https://explicit.example.test', $this->generate($this->node(),
            ['panel_url' => 'https://explicit.example.test/'])['defaults']['panel_url']);
        foreach (['ftp://panel.example.test', 'https://user:pass@panel.example.test',
            'https://panel.example.test?token=fake', 'https://panel.example.test/#fragment'] as $url) {
            $this->settings['node_install_panel_url'] = $url;
            self::assertSame(['panel_url'], $this->generate($this->node())['fields']);
            self::assertFalse($this->generate($this->node(), ['panel_url' => 'https://explicit.example.test'])['needs_configuration']);
        }
        foreach ([null, ''] as $empty) {
            $this->settings['node_install_panel_url'] = $empty;
            self::assertSame('https://panel.example.test', $this->generate($this->node())['defaults']['panel_url']);
        }
        $this->settings['app_url'] = null;
        self::assertSame('https://fallback.example.test', $this->generate($this->node())['defaults']['panel_url']);
    }

    public function testGlobalDnsDefaultsAndCredentialSources(): void
    {
        $this->settings['node_install_dns_provider'] = 'cloudflare';
        $this->settings['node_install_cf_api_token'] = 'fake-global-cf';
        $node = $this->node('anytls', [], ['tls' => ['server_name' => 'abc123.xqqqx.com']]);
        $before = $node->getAttributes();
        $result = $this->generate($node);
        self::assertFalse($result['needs_configuration']);
        self::assertSame('dns', $result['defaults']['cert_mode']);
        self::assertSame('cloudflare', $result['defaults']['dns_provider']);
        self::assertTrue($result['has_saved_dns_env']);
        self::assertSame('global', $result['dns_env_source']);
        self::assertStringContainsString('CF_API_TOKEN=fake-global-cf', $result['command']);
        self::assertArrayNotHasKey('dns_env', $result['defaults']);
        self::assertStringNotContainsString('fake-global-cf', json_encode($result['defaults']));
        self::assertSame($before, $node->getAttributes());
        self::assertSame('self', $this->generate($node, ['cert_mode' => 'self'])['defaults']['cert_mode']);
        foreach ([['tls' => 0], ['tls' => 2, 'tls_settings' => ['server_name' => 'stale.example.test'],
            'reality_settings' => ['server_name' => 'reality.example.test']]] as $protocol) {
            $plain = $this->generate($this->node('vless', [], $protocol));
            self::assertSame('none', $plain['defaults']['cert_mode']);
            self::assertSame('', $plain['defaults']['cert_domain']);
            self::assertStringNotContainsString('fake-global-cf', $plain['command']);
            self::assertNull($plain['dns_env_source']);
        }
        $this->settings['node_install_dns_provider'] = '';
        self::assertSame(['cert_mode'], $this->generate($node)['fields']);
        // Disabling the default provider does not erase reusable credentials for an explicit provider.
        self::assertSame('global', $this->generate($node, ['cert_mode' => 'dns', 'dns_provider' => 'cloudflare'])['dns_env_source']);
        $this->settings['node_install_dns_provider'] = 'alidns';
        $this->settings['node_install_ali_access_key_id'] = 'fake-global-ali-id';
        $this->settings['node_install_ali_access_key_secret'] = 'fake-global-ali-secret';
        $ali = $this->generate($node);
        self::assertFalse($ali['needs_configuration']);
        self::assertSame('global', $ali['dns_env_source']);
        self::assertStringContainsString('ALICLOUD_ACCESS_KEY_ID=fake-global-ali-id', $ali['command']);
        self::assertStringContainsString('ALICLOUD_ACCESS_KEY_SECRET=fake-global-ali-secret', $ali['command']);
        self::assertStringNotContainsString('fake-global-cf', $ali['command']);
    }

    public function testNodeCredentialsWinAndGlobalIdentitiesNeverFillPartialCredentials(): void
    {
        $this->settings['node_install_dns_provider'] = 'alidns';
        $this->settings['node_install_cf_api_token'] = 'fake-global-cf';
        $this->settings['node_install_ali_access_key_id'] = 'fake-global-id';
        $this->settings['node_install_ali_access_key_secret'] = 'fake-global-secret';
        $cert = ['cert_mode' => 'dns', 'domain' => 'tls.example.test', 'dns_provider' => 'cf',
            'dns_env' => ['CF_API_TOKEN' => 'fake-node-cf']];
        $result = $this->generate($this->node('tuic', $cert));
        self::assertFalse($result['needs_configuration']);
        self::assertSame('node', $result['dns_env_source']);
        self::assertStringContainsString('CF_API_TOKEN=fake-node-cf', $result['command']);
        self::assertStringNotContainsString('fake-global', $result['command']);
        $cert['dns_provider'] = 'alidns';
        $cert['dns_env'] = ['ALICLOUD_ACCESS_KEY_ID' => 'fake-node-id'];
        $partial = $this->generate($this->node('tuic', $cert));
        self::assertContains('dns_env', $partial['fields']);
        self::assertFalse($partial['has_saved_dns_env']);
        self::assertNull($partial['dns_env_source']);
        $explicit = $this->generate($this->node('tuic'), ['cert_mode' => 'dns', 'cert_domain' => 'tls.example.test',
            'dns_provider' => 'alidns', 'dns_env' => ['ALICLOUD_ACCESS_KEY_ID' => 'fake-explicit-id']]);
        self::assertSame(['dns_env'], $explicit['fields']);
        self::assertNull($explicit['command']);
        self::assertNull($explicit['dns_env_source']);
        $cert['dns_provider'] = 'cloudflare';
        $cert['dns_env'] = [];
        unset($this->settings['node_install_cf_api_token']);
        $different = $this->generate($this->node('tuic', $cert));
        self::assertContains('dns_env', $different['fields']);
        self::assertNull($different['command']);
    }

    public function testInheritedConfigurationRequiresExplicitSaveAndPersistsExactly(): void
    {
        $this->settings['node_install_dns_provider'] = 'cloudflare';
        $this->settings['node_install_cf_api_token'] = 'fake-global-cf';
        $this->persistNode(['custom_setting' => 'keep'], 'anytls');
        DB::table('v2_server')->where('id', 17)->update(['protocol_settings' => json_encode([
            'tls' => ['server_name' => 'abc123.023467.xyz']])]);
        $before = (array) DB::table('v2_server')->sole();
        [, $preview] = $this->callInstall([]);
        self::assertSame(['cert_config'], $preview['data']['fields']);
        self::assertNull($preview['data']['command']);
        self::assertSame('global', $preview['data']['dns_env_source']);
        self::assertSame($before, (array) DB::table('v2_server')->sole());
        [, $saved] = $this->callInstall(['save_certificate' => true]);
        self::assertTrue($saved['data']['certificate_saved']);
        self::assertFalse($saved['data']['needs_configuration']);
        $cert = Server::findOrFail(17)->cert_config;
        self::assertSame('dns', $cert['cert_mode']);
        self::assertSame('abc123.023467.xyz', $cert['domain']);
        self::assertSame('cloudflare', $cert['dns_provider']);
        self::assertSame(['CF_API_TOKEN' => 'fake-global-cf'], $cert['dns_env']);
        self::assertSame('keep', $cert['custom_setting']);
        $this->settings['node_install_cf_api_token'] = 'fake-rotated-global-cf';
        [, $later] = $this->callInstall([]);
        self::assertFalse($later['data']['needs_configuration']);
        self::assertSame('node', $later['data']['dns_env_source']);
        self::assertSame($saved['data']['command'], $later['data']['command']);
        self::assertStringNotContainsString('fake-global', json_encode($later['data']['defaults']));
    }

    public function testProviderSwitchPersistsOnlyTheSelectedGlobalCredentialGroup(): void
    {
        $this->settings['node_install_dns_provider'] = 'cloudflare';
        $this->settings['node_install_cf_api_token'] = 'fake-global-cf';
        $this->settings['node_install_ali_access_key_id'] = 'fake-global-ali-id';
        $this->settings['node_install_ali_access_key_secret'] = 'fake-global-ali-secret';
        $this->persistNode(['cert_mode' => 'dns', 'domain' => 'saved.example.test', 'dns_provider' => 'cloudflare',
            'dns_env' => ['CF_API_TOKEN' => 'fake-node-cf']]);
        $before = (array) DB::table('v2_server')->sole();
        [, $preview] = $this->callInstall(['options' => ['dns_provider' => 'alidns']]);
        self::assertSame(['cert_config'], $preview['data']['fields']);
        self::assertSame('global', $preview['data']['dns_env_source']);
        self::assertSame($before, (array) DB::table('v2_server')->sole());
        [, $saved] = $this->callInstall(['save_certificate' => true, 'options' => ['dns_provider' => 'alidns']]);
        self::assertTrue($saved['data']['certificate_saved']);
        self::assertSame(['ALICLOUD_ACCESS_KEY_ID' => 'fake-global-ali-id',
            'ALICLOUD_ACCESS_KEY_SECRET' => 'fake-global-ali-secret'], Server::findOrFail(17)->cert_config['dns_env']);
        self::assertStringNotContainsString('CF_API_TOKEN', $saved['data']['command']);
        self::assertSame('saved.example.test', $saved['data']['defaults']['cert_domain']);
    }

    public function testNoneAndIncompletePanelConfigurationsCannotOverrideInheritedLocalTls(): void
    {
        $this->settings['node_install_dns_provider'] = 'cloudflare';
        $this->settings['node_install_cf_api_token'] = 'fake-global-cf';
        foreach ([['cert_mode' => 'none'], ['cert_mode' => 'dns', 'domain' => 'tls.example.test', 'dns_provider' => 'cloudflare']] as $cert) {
            $node = $this->node('tuic', $cert, ['tls' => ['server_name' => 'sni.example.test']]);
            $before = $node->getAttributes();
            $result = $this->generate($node, ['cert_mode' => 'dns']);
            self::assertContains('cert_config', $result['fields']);
            self::assertNull($result['command']);
            self::assertSame($before, $node->getAttributes());
        }
    }

    public function testHttpSavePersistsSniAndDnsSavePrunesOtherProviderCredentials(): void
    {
        $this->persistNode(['cert_mode' => 'http']);
        DB::table('v2_server')->where('id', 17)->update(['protocol_settings' => json_encode([
            'tls' => ['server_name' => 'sni.example.test']])]);
        [, $preview] = $this->callInstall([]);
        self::assertSame(['cert_config'], $preview['data']['fields']);
        [, $saved] = $this->callInstall(['save_certificate' => true]);
        self::assertTrue($saved['data']['certificate_saved']);
        self::assertSame('sni.example.test', Server::findOrFail(17)->cert_config['domain']);
        [, $dns] = $this->callInstall(['save_certificate' => true, 'options' => [
            'cert_mode' => 'dns', 'dns_provider' => 'alidns', 'dns_env' => [
                'ALICLOUD_ACCESS_KEY_ID' => 'fake-node-id', 'ALICLOUD_ACCESS_KEY_SECRET' => 'fake-node-secret',
                'CF_API_TOKEN' => 'fake-other-provider-secret',
            ],
        ]]);
        self::assertTrue($dns['data']['certificate_saved']);
        self::assertStringNotContainsString('CF_API_TOKEN', $dns['data']['command']);
        self::assertArrayNotHasKey('CF_API_TOKEN', Server::findOrFail(17)->cert_config['dns_env']);
    }

    public function testNonTlsProtocolsIgnoreStaleTlsFlagsForGlobalDefaults(): void
    {
        $this->settings['node_install_dns_provider'] = 'cloudflare';
        $this->settings['node_install_cf_api_token'] = 'fake-global-cf';
        foreach (['shadowsocks', 'mieru'] as $type) {
            $result = $this->generate($this->node($type, [], ['tls' => 1,
                'tls_settings' => ['server_name' => 'stale.example.test']]));
            self::assertSame('none', $result['defaults']['cert_mode']);
            self::assertFalse($result['needs_configuration']);
            self::assertStringNotContainsString('fake-global-cf', $result['command']);
        }
    }

    public function testMalformedGlobalDnsCredentialsAreRejectedWithoutValues(): void
    {
        $this->settings['node_install_dns_provider'] = 'cloudflare';
        $this->settings['node_install_cf_api_token'] = "fake-sensitive
credential";
        try {
            $this->generate($this->node('tuic', [], ['tls' => ['server_name' => 'tls.example.test']]));
            self::fail('Malformed global credentials must be rejected.');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getCode());
            self::assertStringNotContainsString('fake-sensitive', $e->getMessage());
        }
    }

    public function testPosixQuotingPreservesCompleteArgv(): void
    {
        $bash = getenv('NODE_INSTALL_TEST_BASH') ?: '/bin/bash';
        if (!is_file($bash)) self::markTestSkipped('Set NODE_INSTALL_TEST_BASH to a Bash executable for argv verification.');
        $token = 'fake\'"$HOME'.chr(96).'printf injected'.chr(96).';$(printf injected)\\value';
        $secret = 'dns\'"$PATH'.chr(96).'printf injected'.chr(96).';$(printf injected)\\tail';
        $this->settings['server_token'] = $token;
        $result = $this->generate($this->node('tuic'), ['cert_mode' => 'dns', 'cert_domain' => 'tls.example.test',
            'dns_provider' => 'cloudflare', 'dns_env' => ['CF_API_TOKEN' => $secret]]);
        $prefix = "bash <(curl -fsSL '".NodeInstallService::SCRIPT_URL."') ";
        self::assertStringStartsWith($prefix, $result['command']);
        // Only parse generated argv with a builtin; never run curl or the installer.
        $args = substr($result['command'], strlen($prefix));
        $process = new Process([$bash, '--noprofile', '--norc', '-c', "printf '%s\\0' ".$args], sys_get_temp_dir(),
            ['BASH_ENV' => false, 'ENV' => false, 'HOME' => sys_get_temp_dir(), 'PATH' => '']);
        $process->mustRun();
        self::assertSame(['-a', 'https://panel.example.test', '-t', $token, '-n', '17', '--cert-mode', 'dns',
            '--cert-domain', 'tls.example.test', '--cert-dns-provider', 'cloudflare', '--cert-dns-env', 'CF_API_TOKEN='.$secret],
            explode("\0", rtrim($process->getOutput(), "\0")));
    }

    public function testControllerStatusNoStoreAndNoPersistence(): void
    {
        $node = $this->node();
        $attributes = $node->getAttributes();
        unset($attributes['host']);
        DB::table('v2_server')->insert($attributes);
        $controller = new InstallController();
        $call = fn ($input) => $controller->installCommand(Request::create('https://fallback.example.test', 'POST', $input), $this->service);
        foreach ([['id' => 17], ['id' => 999], ['id' => -1], ['id' => 17, 'options' => ['unknown' => 'fake-secret']]] as $input) {
            $response = $call($input);
            self::assertTrue($response->headers->hasCacheControlDirective('private'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        self::assertSame(200, $call(['id' => 17])->getStatusCode());
        self::assertSame(404, $call(['id' => 999])->getStatusCode());
        self::assertSame(422, $call(['id' => -1])->getStatusCode());
        self::assertSame($attributes, (array) DB::table('v2_server')->select(array_keys($attributes))->sole());
        DB::table('v2_server')->where('id', 17)->update(['type' => 'snell']);
        self::assertSame(422, $call(['id' => 17])->getStatusCode());
        DB::table('v2_server')->where('id', 17)->update(['type' => 'vmess', 'enabled' => 0]);
        self::assertSame(422, $call(['id' => 17])->getStatusCode());
    }

    private function persistNode(array $cert = [], string $type = 'tuic'): void
    {
        $attributes = $this->node($type, $cert)->getAttributes();
        unset($attributes['host']);
        DB::table('v2_server')->insert($attributes);
    }

    private function callInstall(array $input): array
    {
        $response = (new InstallController())->installCommand(
            Request::create('https://fallback.example.test', 'POST', ['id' => 17] + $input), $this->service);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        return [$response->getStatusCode(), $response->getData(true)];
    }

    public function testChildCannotGenerateCommandOrSaveCertificate(): void
    {
        $this->persistNode(['cert_mode' => 'http', 'domain' => 'tls.example.test']);
        DB::table('v2_server')->where('id', 17)->update(['parent_id' => 5]);
        $before = (array) DB::table('v2_server')->sole();
        foreach ([[], ['save_certificate' => true, 'options' => ['cert_domain' => 'changed.example.test']]] as $input) {
            [$status, $body] = $this->callInstall($input);
            self::assertSame(422, $status);
            self::assertNull($body['data']);
            self::assertSame($before, (array) DB::table('v2_server')->sole());
        }
    }

    public function testExplicitDnsSaveUsesModelEventsAndSupportsLaterGeneration(): void
    {
        $this->persistNode(['mode' => 'http', 'domain' => 'old.example.test', 'email' => 'acme@example.test',
            'cert_file' => '/old.pem', 'key_file' => '/old.key', 'custom_setting' => 'keep']);
        $updates = [];
        Server::updated(function (Server $node) use (&$updates): void {
            $updates[] = ['changed' => $node->wasChanged('cert_config'), 'transaction' => DB::transactionLevel()];
        });
        [$status, $body] = $this->callInstall(['save_certificate' => true, 'options' => [
            'cert_mode' => 'dns', 'cert_domain' => 'tls.example.test', 'dns_provider' => 'cf',
            'dns_env' => ['CF_API_TOKEN' => 'fake-new-dns-secret'], 'panel_url' => 'https://temporary.example.test']]);
        self::assertSame(200, $status);
        self::assertTrue($body['data']['certificate_saved']);
        self::assertFalse($body['data']['needs_configuration']);
        self::assertSame([['changed' => true, 'transaction' => 1]], $updates);
        $saved = Server::findOrFail(17)->cert_config;
        self::assertSame(['domain' => 'tls.example.test', 'email' => 'acme@example.test', 'custom_setting' => 'keep',
            'cert_mode' => 'dns', 'dns_provider' => 'cloudflare', 'dns_env' => ['CF_API_TOKEN' => 'fake-new-dns-secret']], $saved);
        self::assertSame('https://panel.example.test', $this->settings['app_url']);
        self::assertStringNotContainsString('fake-new-dns-secret', json_encode($body['data']['defaults']));
        [, $later] = $this->callInstall([]);
        self::assertFalse($later['data']['certificate_saved']);
        self::assertSame('https://panel.example.test', $later['data']['defaults']['panel_url']);
        self::assertStringContainsString("'--cert-dns-env' 'CF_API_TOKEN=fake-new-dns-secret'", $later['data']['command']);
        self::assertStringContainsString("'--cert-domain' 'tls.example.test'", $later['data']['command']);
        self::assertCount(1, $updates);
    }

    public function testFileSaveRemovesDnsSecretsAndUsesPanelPaths(): void
    {
        $this->persistNode(['cert_mode' => 'dns', 'domain' => 'tls.example.test', 'email' => 'acme@example.test',
            'dns_provider' => 'cloudflare', 'dns_env' => ['CF_API_TOKEN' => 'fake-old-secret'],
            'cert_content' => 'FAKE OLD CERT', 'key_content' => 'FAKE OLD KEY']);
        [$status, $body] = $this->callInstall(['save_certificate' => true, 'options' => [
            'cert_mode' => 'file', 'cert_file' => '/etc/node/cert.pem', 'key_file' => '/etc/node/key.pem']]);
        self::assertSame(200, $status);
        self::assertTrue($body['data']['certificate_saved']);
        self::assertSame(['cert_mode' => 'file', 'cert_file' => '/etc/node/cert.pem', 'key_file' => '/etc/node/key.pem'],
            Server::findOrFail(17)->cert_config);
        self::assertStringContainsString("'--cert-mode' 'none'", $body['data']['command']);
        self::assertStringNotContainsString('/etc/node', $body['data']['command']);
        [, $later] = $this->callInstall([]);
        self::assertSame($body['data']['command'], $later['data']['command']);
        self::assertFalse($later['data']['needs_configuration']);
    }

    public function testDnsCredentialsMergeForSameProviderButNeverAcrossProviders(): void
    {
        $this->persistNode(['mode' => 'dns', 'domain' => 'tls.example.test', 'dns_provider' => 'aliyun',
            'dns_env' => ['ALI_ACCESS_KEY_ID' => 'fake-old-id', 'ALI_ACCESS_KEY_SECRET' => 'fake-retained-secret',
                'CF_API_TOKEN' => 'fake-stale-other-provider-secret']]);
        [, $same] = $this->callInstall(['save_certificate' => true, 'options' => ['dns_provider' => 'alidns',
            'dns_env' => ['ALI_ACCESS_KEY_ID' => 'fake-new-id']]]);
        self::assertTrue($same['data']['certificate_saved']);
        self::assertStringContainsString('ALI_ACCESS_KEY_SECRET=fake-retained-secret', $same['data']['command']);
        self::assertStringContainsString('ALI_ACCESS_KEY_ID=fake-new-id', $same['data']['command']);
        $before = (array) DB::table('v2_server')->sole();
        foreach ([[], ['dns_env' => ['CF_API_TOKEN' => '']]] as $extra) {
            [, $changed] = $this->callInstall(['save_certificate' => true,
                'options' => ['dns_provider' => 'cloudflare'] + $extra]);
            self::assertFalse($changed['data']['certificate_saved']);
            self::assertNull($changed['data']['command']);
            self::assertContains('dns_env', $changed['data']['fields']);
            self::assertSame($before, (array) DB::table('v2_server')->sole());
        }
        [, $changed] = $this->callInstall(['save_certificate' => true, 'options' => [
            'dns_provider' => 'cloudflare', 'dns_env' => ['CF_API_TOKEN' => 'fake-explicit-new-secret']]]);
        self::assertTrue($changed['data']['certificate_saved']);
        self::assertSame(['CF_API_TOKEN' => 'fake-explicit-new-secret'], Server::findOrFail(17)->cert_config['dns_env']);
        [, $reuse] = $this->callInstall(['save_certificate' => true, 'options' => ['cert_domain' => 'new.example.test']]);
        self::assertTrue($reuse['data']['certificate_saved']);
        self::assertStringContainsString('CF_API_TOKEN=fake-explicit-new-secret', $reuse['data']['command']);
    }

    public function testConfigurationFailuresAndNoneModeLeaveTlsCertificateUntouched(): void
    {
        $this->persistNode(['cert_mode' => 'http', 'domain' => 'tls.example.test']);
        $before = (array) DB::table('v2_server')->sole();
        $saves = 0;
        Server::saving(function () use (&$saves): void { $saves++; });
        foreach ([['cert_mode' => 'none'], ['cert_domain' => 'bad domain'],
            ['cert_mode' => 'dns', 'dns_provider' => 'cloudflare'], ['cert_mode' => 'file', 'cert_file' => '/cert.pem'],
            ['cert_mode' => 'content'], ['panel_url' => 'invalid-url']] as $options) {
            [$status, $body] = $this->callInstall(['save_certificate' => true, 'options' => $options]);
            self::assertSame(200, $status);
            self::assertTrue($body['data']['needs_configuration']);
            self::assertFalse($body['data']['certificate_saved']);
            self::assertNull($body['data']['command']);
            self::assertSame($before, (array) DB::table('v2_server')->sole());
        }
        $this->settings['server_token'] = '';
        [$status] = $this->callInstall(['save_certificate' => true, 'options' => ['cert_domain' => 'new.example.test']]);
        self::assertSame(422, $status);
        self::assertSame($before, (array) DB::table('v2_server')->sole());
        self::assertSame(0, $saves);
        self::assertSame(0, DB::transactionLevel());
    }

    public function testExceptionAfterUpdateRollsBackCertificateAndHidesBindings(): void
    {
        $this->persistNode(['cert_mode' => 'http', 'domain' => 'tls.example.test']);
        $before = (array) DB::table('v2_server')->sole();
        Server::updated(function (): void { throw new \RuntimeException('fake-sensitive-database-bindings'); });
        [$status, $body] = $this->callInstall(['save_certificate' => true, 'options' => ['cert_domain' => 'new.example.test']]);
        self::assertSame(500, $status);
        self::assertNull($body['data']);
        self::assertStringNotContainsString('fake-sensitive', json_encode($body));
        self::assertSame($before, (array) DB::table('v2_server')->sole());
        self::assertSame(0, DB::transactionLevel());
    }

    public function testSaveFalseOrOmittedNeverPersistsConflictingOptions(): void
    {
        $this->persistNode(['cert_mode' => 'http', 'domain' => 'tls.example.test']);
        $before = (array) DB::table('v2_server')->sole();
        foreach ([[], ['save_certificate' => false]] as $flag) {
            [, $body] = $this->callInstall($flag + ['options' => ['cert_domain' => 'new.example.test']]);
            self::assertFalse($body['data']['certificate_saved']);
            self::assertContains('cert_config', $body['data']['fields']);
            self::assertNull($body['data']['command']);
            self::assertSame($before, (array) DB::table('v2_server')->sole());
        }
        DB::table('v2_server')->update(['cert_config' => null]);
        $before = (array) DB::table('v2_server')->sole();
        [, $body] = $this->callInstall(['save_certificate' => false,
            'options' => ['cert_mode' => 'self', 'cert_domain' => 'tls.example.test']]);
        self::assertFalse($body['data']['certificate_saved']);
        self::assertNotEmpty($body['data']['command']);
        self::assertSame($before, (array) DB::table('v2_server')->sole());
    }

    public function testContentSaveOnlyRetainsExistingPemAndRejectsRequestPemOrTokens(): void
    {
        $cert = ['mode' => 'content', 'cert_content' => "FAKE CERT\nCONTENT", 'key_content' => "FAKE KEY\nCONTENT"];
        $this->persistNode($cert);
        [, $body] = $this->callInstall(['save_certificate' => true]);
        self::assertTrue($body['data']['certificate_saved']);
        self::assertStringNotContainsString('FAKE KEY', json_encode($body));
        self::assertSame(['cert_content' => $cert['cert_content'], 'key_content' => $cert['key_content'], 'cert_mode' => 'content'],
            Server::findOrFail(17)->cert_config);
        $before = (array) DB::table('v2_server')->sole();
        foreach (['cert_content', 'key_content', 'token', 'server_token'] as $field) {
            [$status] = $this->callInstall(['save_certificate' => true, 'options' => [$field => 'fake-incoming-secret']]);
            self::assertSame(422, $status);
            self::assertSame($before, (array) DB::table('v2_server')->sole());
        }
    }

    public function testSaveFlagRequiresBooleanAndMissingModeIsNotInvented(): void
    {
        $this->persistNode([], 'vmess');
        $before = (array) DB::table('v2_server')->sole();
        foreach ([null, 'true', 'false', 0, 1, []] as $value) {
            [$status] = $this->callInstall(['save_certificate' => $value]);
            self::assertSame(422, $status);
        }
        [$status] = $this->callInstall(['save_certificate' => true]);
        self::assertSame(422, $status);
        self::assertSame($before, (array) DB::table('v2_server')->sole());
        [, $body] = $this->callInstall(['save_certificate' => true, 'options' => ['cert_mode' => 'none']]);
        self::assertTrue($body['data']['certificate_saved']);
        self::assertSame(['cert_mode' => 'none'], Server::findOrFail(17)->cert_config);
    }

    public function testRouteRetainsAdminButExcludesPayloadLogger(): void
    {
        $router = new Router(new Dispatcher($this->app), $this->app);
        $router->aliasMiddleware('log', RequestLog::class);
        (new AdminRoute())->map($router);
        $route = $router->getRoutes()->match(Request::create('/test-admin/server/manage/installCommand', 'POST'));
        self::assertSame(['POST'], $route->methods());
        self::assertContains('admin', $router->gatherRouteMiddleware($route));
        self::assertNotContains(RequestLog::class, $router->gatherRouteMiddleware($route));
    }

    public function testDiscoveryUsesOneNonsensitiveQueryAndUtcTimestamps(): void
    {
        DB::table('v2_node_update_discoveries')->insert(['node_id' => 17, 'installation_id' => 'fake-identity',
            'version' => 'v-test', 'last_seen_at' => '2026-08-30 08:00:00']);
        DB::enableQueryLog();
        $result = $this->service->metadataForNodes([$this->node(), ['id' => 18]]);
        self::assertSame(['discovered' => true, 'last_seen_at' => 1788076800, 'version' => 'v-test'], $result[17]);
        self::assertSame(['discovered' => false, 'last_seen_at' => null, 'version' => null], $result[18]);
        self::assertCount(1, DB::getQueryLog());
        self::assertStringNotContainsString('installation_id', DB::getQueryLog()[0]['query']);
        self::assertStringNotContainsString('*', DB::getQueryLog()[0]['query']);
        $this->db->schema()->drop('v2_node_update_discoveries');
        self::assertFalse($this->service->metadataForNodes([['id' => 17]])[17]['discovered']);
        self::assertSame([], $this->service->metadataForNodes([]));
    }
}
