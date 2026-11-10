<?php

namespace Tests\Unit\Protocols;

use App\Http\Controllers\V1\Client\ClientController;
use App\Protocols\General;
use App\Protocols\Shadowrocket;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Support\ProtocolManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Yaml\Yaml;

class MieruSubscriptionFormatsTest extends TestCase
{
    private Container $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Container();
        Container::setInstance($this->app);
        $this->app->instance('app', $this->app);
        $this->app->instance('config', new Repository([
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array'], 'redis' => ['driver' => 'array']]],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('cache', new CacheManager($this->app));
        Cache::store('redis')->forever('admin_settings', []);
        Cache::store('redis')->forever('subscribe_template:stash', "proxies: []\nproxy-groups:\n  - name: Auto\n    type: select\n    proxies: []\nrules: []\n");
        Cache::store('redis')->forever('subscribe_template:singbox', json_encode([
            'outbounds' => [['type' => 'selector', 'tag' => 'Auto', 'outbounds' => []]],
            'route' => ['rules' => []],
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(ResponseFactoryContract::class, new ResponseFactory(Mockery::mock(ViewFactory::class), Mockery::mock(Redirector::class)));
        $manager = new ProtocolManager($this->app);
        (new ReflectionProperty($manager, 'protocolClasses'))->setValue($manager, [General::class, Shadowrocket::class, Stash::class, SingBox::class]);
        $this->app->instance('protocols.manager', $manager);
        $this->app->instance('protocols.flags', $manager->getAllFlags());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public static function generalClients(): array
    {
        return [
            'fallback' => [[], 'Mozilla/5.0'],
            'explicit' => [['flag' => 'general'], 'Mozilla/5.0'],
            'v2rayn' => [[], 'v2rayN/7.17.0'],
            'sagernet' => [[], 'SagerNet/0.8.1'],
        ];
    }

    #[DataProvider('generalClients')]
    public function test_general_subscription_includes_standard_mierus_link(array $query, string $userAgent): void
    {
        $response = $this->subscribe($query, $userAgent);
        $links = explode("\r\n", trim(base64_decode($response->getContent(), true)));
        self::assertCount(2, $links);
        self::assertSame(['mierus', 'ss'], array_map(fn ($uri) => parse_url($uri, PHP_URL_SCHEME), $links));
        self::assertSame(trim(General::buildMieru('fixture-node', $this->mieru())), $links[0]);
        self::assertSame(General::buildMieru('fixture-node', $this->mieru()), Shadowrocket::buildMieru('fixture-node', $this->mieru()));
        self::assertStringContainsString('total=1073741824', $response->headers->get('subscription-userinfo'));
    }

    public static function stashVersions(): array
    {
        return [
            'ios supported' => [[], 'Stash/3.6.0', true],
            'ios current' => [[], 'Stash/3.6.5', true],
            'ios old' => [[], 'Stash/3.5.9', false],
            'mac supported' => [[], 'Stash/4.3.0 (macOS)', true],
            'mac old' => [[], 'Stash/4.2.9 (macOS)', false],
            'mac name' => [[], 'StashMac/4.2.9', false],
            'explicit latest format' => [['flag' => 'stash'], 'Mozilla/5.0', true],
            'flag preserves old ua' => [['flag' => 'stash'], 'Stash/3.5.9', false],
            'flag preserves supported ua' => [['flag' => 'stash'], 'Stash/3.6.5', true],
            'flag cannot upgrade old ua' => [['flag' => 'stash/9.9.9'], 'Stash/3.5.9', false],
        ];
    }

    #[DataProvider('stashVersions')]
    public function test_stash_subscription_and_groups_respect_mieru_support(array $query, string $userAgent, bool $includesMieru): void
    {
        $response = $this->subscribe($query, $userAgent);
        $config = Yaml::parse($response->getContent());
        $names = $includesMieru ? ['Mieru fixture', 'SS fixture'] : ['SS fixture'];
        self::assertSame($names, array_column($config['proxies'], 'name'));
        self::assertSame($names, $config['proxy-groups'][0]['proxies']);
        if ($includesMieru) {
            self::assertSame('mieru', $config['proxies'][0]['type']);
            self::assertSame('tcp', $config['proxies'][0]['transport']);
            self::assertSame('fixture-node', $config['proxies'][0]['username']);
            self::assertSame('fixture-node', $config['proxies'][0]['password']);
        }
    }

    public static function singBoxClients(): array
    {
        return [
            'stock' => [[], 'sing-box/1.13.2', null],
            'stock sfm' => [[], 'SFM/1.13.2', null],
            'generic format' => [['flag' => 'sing-box'], 'Mozilla/5.0', null],
            'hiddify' => [[], 'Hiddify/4.0.0', 'hiddify'],
            'hiddify flag' => [['flag' => 'hiddify'], 'Mozilla/5.0', 'hiddify'],
            'hiddify with generic flag' => [['flag' => 'sing-box'], 'Hiddify/4.0.0 sing-box 1.13.2', 'hiddify'],
            'mbox ua' => [[], 'mbox/1.13.2', 'mbox'],
            'fork flag' => [['flag' => 'sing-box-mieru'], 'Mozilla/5.0', 'mbox'],
            'mbox flag' => [['flag' => 'mbox'], 'Mozilla/5.0', 'mbox'],
            'explicit fork overrides hiddify' => [['flag' => 'sing-box-mieru'], 'Hiddify/4.0.0', 'mbox'],
            'explicit hiddify overrides mbox' => [['flag' => 'hiddify'], 'mbox/1.13.2', 'hiddify'],
        ];
    }

    #[DataProvider('singBoxClients')]
    public function test_singbox_subscription_uses_compatible_outbound_schema(array $query, string $userAgent, ?string $format): void
    {
        $config = json_decode($this->subscribe($query, $userAgent)->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $outbounds = array_slice($config['outbounds'], 1);
        $names = $format ? ['Mieru fixture', 'SS fixture'] : ['SS fixture'];
        self::assertSame($names, array_column($outbounds, 'tag'));
        self::assertSame($names, $config['outbounds'][0]['outbounds']);
        if ($format === null) {
            self::assertSame(['shadowsocks'], array_column($outbounds, 'type'));
            return;
        }
        self::assertSame('fixture-node', $outbounds[0]['username']);
        self::assertSame('fixture-node', $outbounds[0]['password']);
        if ($format === 'hiddify') {
            self::assertSame([['protocol' => 'TCP', 'port' => 2999]], $outbounds[0]['portBindings']);
            self::assertArrayNotHasKey('transport', $outbounds[0]);
        } else {
            self::assertSame('TCP', $outbounds[0]['transport']);
            self::assertSame(2999, $outbounds[0]['server_port']);
            self::assertArrayNotHasKey('portBindings', $outbounds[0]);
        }
    }

    public static function portCases(): array
    {
        return [
            'range' => [' 3000-3010 ', '3000-3010'],
            'null' => [null, null],
            'empty' => ['', null],
            'blank' => ['  ', null],
        ];
    }

    #[DataProvider('portCases')]
    public function test_output_formats_preserve_bindings_ipv6_and_traffic_pattern(?string $ports, ?string $range): void
    {
        $node = array_replace($this->mieru(), [
            'name' => "\u{9999}\u{6e2f} + #1", 'host' => '2001:db8::1', 'ports' => $ports,
            'protocol_settings' => ['transport' => 'udp', 'traffic_pattern' => ' GgQIARAK '],
        ]);
        $stash = Yaml::parse($this->subscribe(['flag' => 'stash'], 'Stash/3.6.5', [$node])->getContent())['proxies'][0];
        self::assertSame('udp', $stash['transport']);
        self::assertSame('GgQIARAK', $stash['traffic-pattern']);
        self::assertSame('2001:db8::1', $stash['server']);
        self::assertSame($range ?? 2999, $stash[$range ? 'port-range' : 'port']);
        self::assertArrayNotHasKey($range ? 'port' : 'port-range', $stash);

        foreach (['hiddify', 'sing-box-mieru'] as $flag) {
            $config = json_decode($this->subscribe(['flag' => $flag], 'Mozilla/5.0', [$node])->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $outbound = $config['outbounds'][1];
            self::assertSame($node['name'], $outbound['tag']);
            self::assertSame('2001:db8::1', $outbound['server']);
            if ($flag === 'hiddify') {
                self::assertSame([['protocol' => 'UDP', $range ? 'portRange' : 'port' => $range ?? 2999]], $outbound['portBindings']);
                self::assertArrayNotHasKey('traffic_pattern', $outbound);
                self::assertArrayNotHasKey('server_port', $outbound);
                self::assertArrayNotHasKey('server_ports', $outbound);
            } else {
                self::assertSame('UDP', $outbound['transport']);
                self::assertSame('GgQIARAK', $outbound['traffic_pattern']);
                self::assertSame($range ? [$range] : 2999, $outbound[$range ? 'server_ports' : 'server_port']);
                self::assertArrayNotHasKey($range ? 'server_port' : 'server_ports', $outbound);
            }
        }
        $body = base64_decode($this->subscribe(['flag' => 'general'], 'Mozilla/5.0', [$node])->getContent(), true);
        $parts = parse_url(trim($body));
        self::assertSame('[2001:db8::1]', $parts['host']);
        self::assertSame($node['name'], rawurldecode($parts['fragment']));
        parse_str($parts['query'], $params);
        self::assertSame(['profile' => $node['name'], 'port' => $range ?? '2999', 'protocol' => 'UDP', 'traffic-pattern' => 'GgQIARAK'], $params);
    }

    public function test_protocol_opt_out_and_type_filter_apply_before_format_generation(): void
    {
        foreach (['stash', 'hiddify', 'sing-box-mieru', 'general'] as $flag) {
            foreach ([['mieru' => '0'], ['types' => 'shadowsocks']] as $filter) {
                $body = $this->subscribe(['flag' => $flag] + $filter, 'Mozilla/5.0')->getContent();
                if ($flag === 'general') {
                    $body = base64_decode($body, true);
                }
                self::assertStringNotContainsString('mieru', strtolower($body));
            }
        }
        $config = json_decode($this->subscribe(['flag' => 'sing-box-mieru', 'types' => 'mieru'], 'Mozilla/5.0')->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('Mieru fixture', $config['outbounds'][0]['outbounds']);
        self::assertSame(array_column(array_slice($config['outbounds'], 1), 'tag'), $config['outbounds'][0]['outbounds']);
        self::assertSame(['mieru', 'mieru'], array_column(array_slice($config['outbounds'], 1), 'type'));
    }

    private function subscribe(array $query, string $userAgent, ?array $nodes = null)
    {
        $request = Request::create('https://panel.example.test/s/fixture-token', 'GET', $query);
        $request->headers->set('User-Agent', $userAgent);
        $this->app->instance('request', $request);
        return (new ClientController())->doSubscribe($request, [
            'uuid' => 'fixture-user', 'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => null,
        ], $nodes ?? [$this->mieru(), [
            'type' => 'shadowsocks', 'name' => 'SS fixture', 'host' => 'ss.example.test',
            'port' => 443, 'password' => 'fixture-node', 'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ]]);
    }

    private function mieru(): array
    {
        return [
            'type' => 'mieru', 'name' => 'Mieru fixture', 'host' => 'node.example.test',
            'port' => 2999, 'password' => 'fixture-node', 'protocol_settings' => [],
        ];
    }
}
