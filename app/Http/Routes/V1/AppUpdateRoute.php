<?php

namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\Guest\AppUpdateController;
use Illuminate\Contracts\Routing\Registrar;

class AppUpdateRoute
{
    public function map(Registrar $router): void
    {
        $router->get('guest/app/update', [AppUpdateController::class, 'feed']);
        $router->get('guest/app/artifacts/{id}', [AppUpdateController::class, 'artifact']);
        $router->post('guest/app/update/events', [AppUpdateController::class, 'event'])
            ->middleware('throttle:30,1,app-update-events');
    }
}
