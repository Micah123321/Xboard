<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\AppReleaseController;
use Illuminate\Contracts\Routing\Registrar;

class AppReleaseRoute
{
    public function map(Registrar $router): void
    {
        $router->group([
            'prefix' => admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))),
            'middleware' => ['admin', 'log'],
        ], function ($router): void {
            $controller = AppReleaseController::class;
            $router->get('app/releases', [$controller, 'index']);
            $router->post('app/releases', [$controller, 'store']);
            $router->patch('app/releases/{id}', [$controller, 'update']);
            $router->post('app/releases/{id}/artifacts', [$controller, 'upload']);
            foreach (['verify', 'publish', 'pause', 'revoke'] as $action) {
                $router->post('app/releases/{id}/'.$action, [$controller, $action]);
            }
            $router->get('app/update/settings', [$controller, 'settings']);
        });
    }
}
