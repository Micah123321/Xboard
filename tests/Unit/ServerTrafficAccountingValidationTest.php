<?php

namespace Tests\Unit;

use App\Http\Requests\Admin\ServerSave;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServerTrafficAccountingValidationTest extends TestCase
{
    public static function modes(): array
    {
        return [
            'legacy request' => [[], true],
            'proxy' => [['traffic_limit_accounting_mode' => 'proxy'], true],
            'bidirectional' => [['traffic_limit_accounting_mode' => 'bidirectional'], true],
            'unknown mode' => [['traffic_limit_accounting_mode' => 'network'], false],
            'empty string' => [['traffic_limit_accounting_mode' => ''], false],
            'null' => [['traffic_limit_accounting_mode' => null], false],
            'number' => [['traffic_limit_accounting_mode' => 2], false],
            'array' => [['traffic_limit_accounting_mode' => ['bidirectional']], false],
        ];
    }

    #[DataProvider('modes')]
    public function test_save_request_accepts_only_supported_quota_units(array $mode, bool $valid): void
    {
        $request = ServerSave::create('/', 'POST', array_merge([
            'type' => 'vmess', 'name' => 'test', 'host' => 'node.example',
            'port' => 443, 'server_port' => 443, 'rate' => 1,
            'protocol_settings' => ['tls' => 0, 'network' => 'tcp'],
        ], $mode));
        $factory = new Factory(new Translator(new ArrayLoader(), 'en'));
        $validator = $factory->make($request->all(), $request->rules());
        self::assertSame($valid, $validator->passes(), json_encode($validator->errors()->toArray()));
        if (!$valid) self::assertTrue($validator->errors()->has('traffic_limit_accounting_mode'));
        if ($valid && $mode) self::assertSame($mode['traffic_limit_accounting_mode'], $validator->validated()['traffic_limit_accounting_mode']);
    }
}
