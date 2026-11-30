<?php

namespace Tests\Unit\AppUpdate;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use App\Http\Controllers\V2\Admin\AppReleaseController;
use App\Http\Routes\V1\AppUpdateRoute;

class Environment
{
    public Container $app;
    public Manager $db;
    public Router $router;

    public function __construct(array $config, string $database = ':memory:', ?string $cachePath = null)
    {
        $this->app = new Container();
        Container::setInstance($this->app);
        $this->app->instance('app', $this->app);
        $this->app->instance('config', new Repository(['app' => ['timezone' => 'UTC'], 'app_update' => $config]));
        $events = new Dispatcher($this->app);
        $this->app->instance('events', $events);
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true, 'busy_timeout' => 30000]);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->bind('db.schema', fn () => $this->db->schema());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        if (!$this->db->schema()->hasTable('app_release_state')) {
            (require dirname(__DIR__, 3).'/database/migrations/2026_11_06_000001_create_app_update_tables.php')->up();
        }
        if (!$this->db->schema()->hasColumn('app_releases', 'force_update')) {
            (require dirname(__DIR__, 3).'/database/migrations/2026_11_06_000002_add_force_update_to_app_releases.php')->up();
        }
        $store = $cachePath ? new FileStore(new Filesystem(), $cachePath) : new ArrayStore();
        $cache = new CacheRepository($store);
        $this->app->instance(RateLimiter::class, new RateLimiter($cache));
        $this->router = new Router($events, $this->app);
        $this->app->instance('router', $this->router);
        $this->router->aliasMiddleware('throttle', ThrottleRequests::class);
        $this->router->group(['prefix' => '/api/v1'], fn ($router) => (new AppUpdateRoute())->map($router));
        // This prefix exists only in the standalone fixture; production uses admin+log.
        $this->router->group(['prefix' => '/api/v2/test-admin'], function ($router): void {
            $c = AppReleaseController::class;
            $router->get('app/releases', [$c, 'index']);
            $router->post('app/releases', [$c, 'store']);
            $router->patch('app/releases/{id}', [$c, 'update']);
            $router->post('app/releases/{id}/artifacts', [$c, 'upload']);
            foreach (['verify', 'publish', 'pause', 'revoke'] as $action) $router->post('app/releases/{id}/'.$action, [$c, $action]);
            $router->get('app/update/settings', [$c, 'settings']);
        });
    }

    public function dispatch(Request $request)
    {
        $this->app->instance('request', $request);
        $this->app->instance(Request::class, $request);
        return $this->router->dispatch($request);
    }

    public function close(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Model::clearBootedModels();
        Container::setInstance(null);
    }
}
