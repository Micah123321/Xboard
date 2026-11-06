<?php

namespace Tests\Unit\Protocols;

use App\Protocols\ClashMeta;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class MieruAndroidCompatibilityTest extends TestCase
{
    public static function ports(): array
    {
        return [
            'single' => [[], 'port', 2999],
            'range' => [['ports' => '3000-3010'], 'port-range', '3000-3010'],
            'empty' => [['ports' => ''], 'port', 2999],
            'null' => [['ports' => null], 'port', 2999],
            'whitespace' => [['ports' => '  '], 'port', 2999],
        ];
    }

    #[DataProvider('ports')]
    public function test_android_port_contract_and_existing_field_mapping(array $extra, string $key, mixed $value): void
    {
        $proxy = ClashMeta::buildMieru('fixture-secret', $extra + [
            'name' => 'Mieru fixture', 'host' => 'node.example.test', 'port' => 2999,
            'protocol_settings' => ['transport' => 'udp', 'traffic_pattern' => ' GgQIARAK '],
        ]);
        $parsed = Yaml::parse(Yaml::dump($proxy));
        // RawUpdater.kt:758 rejects simultaneous port and port-range (Android contract).
        self::assertTrue(array_key_exists('port', $parsed) xor array_key_exists('port-range', $parsed));
        self::assertSame($value, $parsed[$key]);
        unset($parsed[$key]);
        self::assertSame([
            'name' => 'Mieru fixture', 'type' => 'mieru', 'server' => 'node.example.test',
            'username' => 'fixture-secret', 'password' => 'fixture-secret',
            'transport' => 'UDP', 'traffic-pattern' => 'GgQIARAK',
        ], $parsed);
    }
}
