<?php

namespace App\Http\Controllers\V2\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\NodeHostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HostController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        if ($request->attributes->get('machine_info') !== null) {
            throw new ApiException('Machine authentication must use machine/status', 403);
        }
        $node = $request->attributes->get('node_info');
        if (!$node instanceof Server || !$node->exists) {
            throw new ApiException('Authenticated node is required', 401);
        }
        if (!$node->enabled) {
            throw new ApiException('Node is disabled', 403);
        }

        $machine = app(NodeHostService::class)->report($node, $request->all());

        return response()->json(['data' => ['machine_id' => (int) $machine->id]]);
    }
}
