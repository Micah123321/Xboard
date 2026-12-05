<?php

namespace Tests\Unit\AiCredit;

use App\Exceptions\ApiException;
use App\Services\AiCredit\AiCreditClient;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AiCreditClientTest extends TestCase
{
    private const BASE_URL = 'https://bridge.example.test/root/';
    private const ENDPOINT = 'https://bridge.example.test/root/api/integrations/xboard/rewards';
    private const TOKEN = 'synthetic-bridge-token';
    private const EXTERNAL_REF = 'original/ref ?%';

    private Container $previousContainer;
    private mixed $previousFacadeApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $container = new Container();
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Http::swap(new class extends Factory {
            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->setHandler(static function () {
                    throw new \LogicException('Unexpected transport: HTTP fake must handle every request.');
                });
            }
        });
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_only_explicit_reward_not_found_returns_null(): void
    {
        $this->fakeResponse(['error' => ['code' => 'EXTERNAL_REWARD_NOT_FOUND']], 404);

        self::assertNull($this->request('GET'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::ENDPOINT . '/' . rawurlencode(self::EXTERNAL_REF)
            && $request->hasHeader('Idempotency-Key', self::EXTERNAL_REF));
    }

    #[DataProvider('ambiguousResponses')]
    public function test_ambiguous_errors_throw_only_the_sanitized_http_exception(string $method, int $status, array|string $body): void
    {
        $this->fakeResponse($body, $status);

        try {
            $this->request($method);
            self::fail('An ambiguous response must remain an error.');
        } catch (ApiException $exception) {
            self::assertSame(503, $exception->getCode());
            self::assertSame('发码服务暂未完成处理（HTTP ' . $status . '），系统将核对原请求', $exception->getMessage());
            self::assertNull($exception->errors());
            self::assertNull($exception->getPrevious());
        }
        Http::assertSentCount(1);
    }

    public static function ambiguousResponses(): array
    {
        $explicit = ['error' => ['code' => 'EXTERNAL_REWARD_NOT_FOUND', 'message' => 'synthetic-redeem-code']];

        return [
            'route not found' => ['GET', 404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'synthetic-redeem-code']]],
            'legacy ambiguous upstream error' => ['GET', 404, ['error' => ['code' => 'XBOARD_REWARDS_UPSTREAM_ERROR', 'message' => 'synthetic-redeem-code']]],
            'HTML' => ['GET', 404, '<html>synthetic-redeem-code EXTERNAL_REWARD_NOT_FOUND</html>'],
            'empty body' => ['GET', 404, ''],
            'malformed JSON' => ['GET', 404, '{"error":{"code":"EXTERNAL_REWARD_NOT_FOUND"}'],
            'missing error' => ['GET', 404, []],
            'null error' => ['GET', 404, ['error' => null]],
            'string error' => ['GET', 404, ['error' => 'EXTERNAL_REWARD_NOT_FOUND']],
            'missing error code' => ['GET', 404, ['error' => ['message' => 'EXTERNAL_REWARD_NOT_FOUND']]],
            'top level code' => ['GET', 404, ['code' => 'EXTERNAL_REWARD_NOT_FOUND']],
            'nested data error' => ['GET', 404, ['data' => $explicit]],
            'array code' => ['GET', 404, ['error' => ['code' => ['EXTERNAL_REWARD_NOT_FOUND']]]],
            'lowercase code' => ['GET', 404, ['error' => ['code' => 'external_reward_not_found']]],
            'whitespace code' => ['GET', 404, ['error' => ['code' => 'EXTERNAL_REWARD_NOT_FOUND ']]],
            'JSON string' => ['GET', 404, '"EXTERNAL_REWARD_NOT_FOUND"'],
            'conflict with not found code' => ['GET', 409, $explicit],
            'bad gateway with not found code' => ['GET', 502, $explicit],
            'server error with not found code' => ['GET', 500, $explicit],
            'redirect with not found code' => ['GET', 302, $explicit],
            'POST not found' => ['POST', 404, $explicit],
            'expiration not found' => ['EXPIRE', 404, $explicit],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function test_transport_failure_is_never_treated_as_reward_not_found(string $message): void
    {
        Http::fake([self::ENDPOINT . '*' => Http::failedConnection($message)]);

        $this->expectException(ConnectionException::class);
        $this->request('GET');
    }

    public static function connectionFailures(): array
    {
        return [
            'timeout' => ['cURL error 28: Operation timed out'],
            'connection refused' => ['cURL error 7: Connection refused'],
        ];
    }

    #[DataProvider('rewardStatuses')]
    public function test_valid_query_preserves_data_and_request_options(string $status): void
    {
        $data = self::reward(['status' => $status]);
        Http::fake([self::ENDPOINT . '*' => function (Request $request, array $options) use ($data) {
            self::assertSame('GET', $request->method());
            self::assertSame(self::ENDPOINT . '/' . rawurlencode(self::EXTERNAL_REF), $request->url());
            self::assertTrue($request->hasHeader('Idempotency-Key', self::EXTERNAL_REF));
            self::assertTrue($request->hasHeader('Authorization', 'Bearer ' . self::TOKEN));
            self::assertTrue($request->hasHeader('Accept', 'application/json'));
            self::assertSame(4, $options['connect_timeout']);
            self::assertSame(15, $options['timeout']);
            self::assertFalse($options['allow_redirects']);
            return Http::response(['data' => $data]);
        }]);

        self::assertSame($data, $this->request('GET'));
        Http::assertSentCount(1);
    }

    public static function rewardStatuses(): array
    {
        return [['unused'], ['used'], ['expired']];
    }

    public function test_query_then_post_and_replay_reuse_the_original_reference_and_idempotency_key(): void
    {
        $data = self::reward();
        Http::fake([self::ENDPOINT . '*' => Http::sequence()
            ->push(['error' => ['code' => 'EXTERNAL_REWARD_NOT_FOUND']], 404)
            ->push(['data' => $data], 201)
            ->push(['data' => $data], 200)]);

        self::assertNull($this->request('GET'));
        self::assertSame($data, $this->request('POST'));
        self::assertSame($data, $this->request('POST'));

        Http::assertSentCount(3);
        foreach (Http::recorded() as [$request]) {
            self::assertTrue($request->hasHeader('Idempotency-Key', self::EXTERNAL_REF));
            if ($request->method() === 'POST') {
                self::assertSame(self::ENDPOINT, $request->url());
                self::assertSame(['external_ref' => self::EXTERNAL_REF, 'amount_usd' => '10.00'], $request->data());
                self::assertTrue($request->hasHeader('Content-Type', 'application/json'));
            }
        }
    }

    public function test_expiration_keeps_the_original_reference_and_has_no_json_body(): void
    {
        $data = self::reward(['status' => 'expired']);
        $this->fakeResponse(['data' => $data], 200);

        self::assertSame($data, $this->request('EXPIRE'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::ENDPOINT . '/' . rawurlencode(self::EXTERNAL_REF) . '/expire'
            && $request->hasHeader('Idempotency-Key', self::EXTERNAL_REF)
            && !$request->hasHeader('Content-Type')
            && $request->body() === '');
    }

    #[DataProvider('invalidSuccessBodies')]
    public function test_success_responses_still_require_the_original_reward_contract(array|string $body): void
    {
        $this->fakeResponse($body, 200);

        try {
            $this->request('GET');
            self::fail('An invalid success response must remain an error.');
        } catch (ApiException $exception) {
            self::assertSame(503, $exception->getCode());
            self::assertSame('发码服务结果待核对', $exception->getMessage());
            self::assertNull($exception->errors());
            self::assertNull($exception->getPrevious());
        }
    }

    public static function invalidSuccessBodies(): array
    {
        $cases = [
            'error code with HTTP 200' => [['error' => ['code' => 'EXTERNAL_REWARD_NOT_FOUND']]],
            'empty body' => [''],
            'HTML' => ['<html>synthetic-redeem-code</html>'],
            'malformed JSON' => ['{'],
            'null data' => [['data' => null]],
            'string data' => [['data' => 'synthetic-redeem-code']],
        ];
        foreach (['external_ref', 'id', 'type', 'value', 'status', 'code'] as $field) {
            $data = self::reward();
            unset($data[$field]);
            $cases['missing ' . $field] = [['data' => $data]];
        }
        foreach ([
            'different reference' => ['external_ref' => 'another-ref'],
            'different type' => ['type' => 'subscription'],
            'unknown status' => ['status' => 'pending'],
            'empty code' => ['code' => ''],
            'non-string code' => ['code' => 123],
            'oversized code' => ['code' => str_repeat('x', 257)],
        ] as $name => $overrides) {
            $cases[$name] = [['data' => self::reward($overrides)]];
        }
        return $cases;
    }

    private function request(string $method): ?array
    {
        return (new AiCreditClient())->request($method, self::BASE_URL, self::TOKEN, self::EXTERNAL_REF, '10.00');
    }

    private function fakeResponse(array|string $body, int $status): void
    {
        Http::fake([self::ENDPOINT . '*' => Http::response($body, $status)]);
    }

    private static function reward(array $overrides = []): array
    {
        return array_replace([
            'id' => 42,
            'external_ref' => self::EXTERNAL_REF,
            'type' => 'balance',
            'value' => '10.00',
            'status' => 'unused',
            'code' => 'synthetic-redeem-code',
        ], $overrides);
    }
}
