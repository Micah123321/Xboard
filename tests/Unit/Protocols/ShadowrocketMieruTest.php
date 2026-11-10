<?php

namespace Tests\Unit\Protocols;

use App\Http\Controllers\V1\Client\ClientController;
use App\Protocols\General;
use App\Protocols\Shadowrocket;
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

class ShadowrocketMieruTest extends TestCase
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
        $this->app->instance(ResponseFactoryContract::class, new ResponseFactory(Mockery::mock(ViewFactory::class), Mockery::mock(Redirector::class)));
        $manager = new ProtocolManager($this->app);
        (new ReflectionProperty($manager, 'protocolClasses'))->setValue($manager, [General::class, Shadowrocket::class]);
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

    public static function subscriptionRequests(): array
    {
        return [
            'user agent' => [[], 'Shadowrocket/3155'],
            'versioned user agent' => [[], 'Shadowrocket/2.2.88'],
            'explicit format' => [['flag' => 'shadowrocket'], 'Mozilla/5.0'],
            'mieru only' => [['types' => 'mieru'], 'Shadowrocket/3155'],
        ];
    }

    #[DataProvider('subscriptionRequests')]
    public function test_subscription_keeps_mieru_for_shadowrocket(array $query, string $userAgent): void
    {
        $request = Request::create('/s/fixture-token', 'GET', $query);
        $request->headers->set('User-Agent', $userAgent);
        $response = (new ClientController())->doSubscribe($request, [
            'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => null,
        ], [$this->node()]);

        self::assertSame('text/plain', $response->headers->get('content-type'));
        $decoded = base64_decode($response->getContent(), true);
        self::assertIsString($decoded);
        $lines = explode("\r\n", trim($decoded));
        self::assertCount(2, $lines);
        self::assertStringStartsWith('STATUS=', $lines[0]);
        $parts = parse_url($lines[1]);
        self::assertSame('mierus', $parts['scheme']);
        self::assertSame('fixture-secret', rawurldecode($parts['user']));
        self::assertSame('fixture-secret', rawurldecode($parts['pass']));
        self::assertSame('node.example.test', $parts['host']);
        self::assertArrayNotHasKey('port', $parts);
        parse_str($parts['query'], $params);
        self::assertSame(['profile' => 'Mieru fixture', 'port' => '2999', 'protocol' => 'TCP'], $params);
        self::assertSame('Mieru fixture', rawurldecode($parts['fragment']));
    }

    public function test_mixed_subscription_retains_existing_protocols(): void
    {
        $nodes = [$this->node()];
        foreach ([
            'shadowsocks' => ['cipher' => 'aes-128-gcm'],
            'hysteria' => ['version' => 2],
            'tuic' => ['version' => 5],
            'anytls' => [],
        ] as $type => $settings) {
            $nodes[] = array_replace($this->node(), ['type' => $type, 'protocol_settings' => $settings]);
        }
        $response = (new Shadowrocket([
            'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => null,
        ], $nodes, 'shadowrocket', '3155'))->handle();
        $lines = explode("\r\n", trim(base64_decode($response->getContent(), true)));
        self::assertCount(6, $lines);
        self::assertSame(['mierus', 'ss', 'hysteria2', 'tuic', 'anytls'], array_map(
            fn (string $uri) => parse_url($uri, PHP_URL_SCHEME), array_slice($lines, 1)
        ));
    }

    public static function portBindings(): array
    {
        return [
            'single' => [[], '2999'],
            'range' => [['ports' => '3000-3010'], '3000-3010'],
            'trimmed range' => [['ports' => ' 3000-3010 '], '3000-3010'],
            'empty range' => [['ports' => ''], '2999'],
            'null range' => [['ports' => null], '2999'],
            'blank range' => [['ports' => '  '], '2999'],
        ];
    }

    #[DataProvider('portBindings')]
    public function test_simple_link_preserves_transport_ports_and_traffic_pattern(array $extra, string $port): void
    {
        $uri = Shadowrocket::buildMieru('fixture-secret', array_replace($this->node(), $extra, [
            'protocol_settings' => ['transport' => 'udp', 'traffic_pattern' => ' GgQIARAK '],
        ]));
        parse_str(parse_url(trim($uri), PHP_URL_QUERY), $params);
        self::assertSame(['profile' => 'Mieru fixture', 'port' => $port, 'protocol' => 'UDP', 'traffic-pattern' => 'GgQIARAK'], $params);
        self::assertStringEndsWith("\r\n", $uri);
    }

    public function test_simple_link_escapes_credentials_ipv6_and_unicode_name(): void
    {
        $password = 'fixture:@/+?#% secret';
        $name = "\u{9999}\u{6e2f} + #1";
        $uri = Shadowrocket::buildMieru($password, array_replace($this->node(), [
            'name' => $name, 'host' => '2001:db8::1',
            'protocol_settings' => ['traffic_pattern' => '  '],
        ]));
        $parts = parse_url(trim($uri));
        self::assertSame($password, rawurldecode($parts['user']));
        self::assertSame($password, rawurldecode($parts['pass']));
        self::assertSame('[2001:db8::1]', $parts['host']);
        self::assertSame($name, rawurldecode($parts['fragment']));
        parse_str($parts['query'], $params);
        self::assertSame(['profile' => $name, 'port' => '2999', 'protocol' => 'TCP'], $params);
    }

    private function node(): array
    {
        return [
            'type' => 'mieru', 'name' => 'Mieru fixture', 'host' => 'node.example.test',
            'port' => 2999, 'password' => 'fixture-secret', 'protocol_settings' => [],
        ];
    }
}
