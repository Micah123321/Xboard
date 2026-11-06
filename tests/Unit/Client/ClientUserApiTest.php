<?php

namespace Tests\Unit\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Routes\V1\UserRoute;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Plugin\HookManager;
use App\Services\TrafficResetService;
use App\Support\Setting;
use Illuminate\Auth\RequestGuard;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\Guard;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;
use PHPUnit\Framework\TestCase;

class ClientUserApiTest extends TestCase
{
    private Container $previousContainer;
    private $previousFacade;
    private $previousResolver;
    private $previousDispatcher;
    private Manager $db;
    private Router $router;
    private UserController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('Auth')) {
            class_alias(\Illuminate\Support\Facades\Auth::class, 'Auth');
        }
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $app = new Container();
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $app->instance('app', $app);
        $app->instance('config', new Repository(['sanctum' => ['guard' => []]]));
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        Model::setEventDispatcher($events);
        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();
        $this->db->getConnection()->getSchemaBuilder()->create('v2_user', function (Blueprint $t) {
            $t->increments('id');
            foreach (['email', 'token', 'uuid'] as $field) {
                $t->string($field)->nullable();
            }
            foreach (['plan_id', 'transfer_enable', 'temporary_transfer_enable', 'last_login_at',
                'created_at', 'updated_at', 'banned', 'remind_expire', 'remind_traffic', 'expired_at',
                'balance', 'commission_balance', 'discount', 'commission_rate', 'telegram_id',
                'u', 'd', 'device_limit', 'speed_limit', 'next_reset_at'] as $field) {
                $t->integer($field)->nullable();
            }
        });
        $this->db->getConnection()->getSchemaBuilder()->create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        $this->db->getConnection()->table('v2_user')->insert([
            'id' => 41, 'email' => 'fixture@example.test', 'token' => 'fixture-subscription',
            'uuid' => 'fixture-uuid', 'transfer_enable' => 100, 'temporary_transfer_enable' => 20,
            'u' => 3, 'd' => 4,
        ]);
        $responses = $this->createStub(ResponseFactory::class);
        $responses->method('json')->willReturnCallback(static fn ($data, $status = 200) => new JsonResponse($data, $status));
        $app->instance(ResponseFactory::class, $responses);
        $settings = $this->createStub(Setting::class);
        $settings->method('get')->willReturnCallback(static fn ($key, $default = null) => $default);
        $app->instance(Setting::class, $settings);
        $resets = $this->createStub(TrafficResetService::class);
        $resets->method('calculateNextResetTime')->willReturn(null);
        $app->instance(TrafficResetService::class, $resets);
        $this->router = new Router($events, $app);
        $this->router->group(['prefix' => 'api/v1'], fn ($router) => (new UserRoute())->map($router));
        $this->router->get('api/v1/client/subscribe', fn () => null)->name('client.subscribe');
        $this->router->getRoutes()->refreshNameLookups();
        $app->instance('url', new UrlGenerator($this->router->getRoutes(), Request::create('https://panel.example.test')));
        $app->alias('url', \Illuminate\Contracts\Routing\UrlGenerator::class);
        $this->controller = new UserController(new LoginService());
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        $this->previousResolver ? Model::setConnectionResolver($this->previousResolver) : Model::unsetConnectionResolver();
        $this->previousDispatcher ? Model::setEventDispatcher($this->previousDispatcher) : Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function request(string $path, string $method, ?string $token = null): Request
    {
        $request = Request::create('/api/v1/user/' . $path, $method);
        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }
        $factory = $this->createStub(Factory::class);
        $guard = new RequestGuard(new Guard($factory), $request);
        $factory->method('guard')->willReturn($guard);
        Container::getInstance()->instance('auth', $factory);
        Facade::clearResolvedInstance('auth');
        $request->setUserResolver(fn () => $guard->user());
        return $request;
    }

    private function dispatch(Request $request): JsonResponse
    {
        $route = $this->router->getRoutes()->match($request);
        self::assertContains('user', $route->gatherMiddleware());
        self::assertSame(UserController::class, $route->getControllerClass());
        return (new \App\Http\Middleware\User())->handle($request, function ($request) use ($route) {
            $method = $route->getActionMethod();
            return $this->controller->$method($request);
        });
    }

    public function test_logout_revokes_only_current_token_and_repeat_or_missing_session_is_403(): void
    {
        $user = User::findOrFail(41);
        $first = $user->createToken('android');
        $second = $user->createToken('other-device');
        $response = $this->dispatch($this->request('client/logout', 'POST', $first->plainTextToken));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($this->controller->success(true)->getData(true), $response->getData(true));
        self::assertNull(PersonalAccessToken::findToken($first->plainTextToken));
        self::assertNotNull(PersonalAccessToken::findToken($second->plainTextToken));
        self::assertSame(41, $this->dispatch($this->request('info', 'GET', $second->plainTextToken))->getData(true)['data']['id']);
        foreach ([$first->plainTextToken, null] as $token) {
            try {
                $this->dispatch($this->request('client/logout', 'POST', $token));
                self::fail('Unauthenticated logout must stop at User middleware');
            } catch (ApiException $e) {
                self::assertSame(403, $e->getCode());
            }
        }
        self::assertSame(1, $user->tokens()->count());
    }

    public function test_shared_user_responses_include_stable_id_and_keep_subscription_hook(): void
    {
        $token = User::findOrFail(41)->createToken('android')->plainTextToken;
        $calls = 0;
        Container::getInstance()->instance('hook.filters', ['user.subscribe.response' => [10 => [function ($user) use (&$calls) {
            ++$calls;
            self::assertSame(41, $user->id);
            $user['fixture_hook'] = true;
            return $user;
        }]]]);
        foreach (['info', 'getSubscribe'] as $path) {
            $data = $this->dispatch($this->request($path, 'GET', $token))->getData(true)['data'];
            self::assertSame(41, $data['id']);
            self::assertSame('fixture@example.test', $data['email']);
            self::assertSame(100, $data['transfer_enable']);
            self::assertSame(20, $data['temporary_transfer_enable']);
        }
        self::assertSame(1, $calls);
        self::assertTrue($data['fixture_hook']);
        self::assertSame('fixture-subscription', $data['token']);
        self::assertStringContainsString('fixture-subscription', $data['subscribe_url']);
        self::assertNull($data['reset_day']);
    }

    public function test_non_persistent_session_does_not_delete_other_tokens(): void
    {
        $user = User::findOrFail(41);
        $user->createToken('other-device');
        foreach ([null, new TransientToken()] as $token) {
            $user->withAccessToken($token);
            $request = Request::create('/api/v1/user/client/logout', 'POST');
            $request->setUserResolver(fn () => $user);
            self::assertTrue($this->controller->clientLogout($request)->getData(true)['data']);
        }
        self::assertSame(1, $user->tokens()->count());
    }
}
