<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\NodeInstallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstallController extends Controller
{
    public function installCommand(Request $request, NodeInstallService $service): JsonResponse
    {
        try {
            $input = $request->all();
            $id = $input['id'] ?? null;
            if (array_diff(array_keys($input), ['id', 'options', 'save_certificate']) || (!is_int($id) && !is_string($id))
                || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
                || (array_key_exists('options', $input) && !is_array($input['options']))
                || (array_key_exists('save_certificate', $input) && !is_bool($input['save_certificate']))) {
                throw new ApiException('Invalid installation request.', 422);
            }
            if ($input['save_certificate'] ?? false) {
                $data = $service->saveCertificateAndInstallCommand((int) $id, $request, $input['options'] ?? []);
            } else {
                $node = Server::query()->find((int) $id);
                if (!$node) throw new ApiException('Node not found.', 404);
                $data = $service->installCommand($node, $request, $input['options'] ?? []);
            }
            return new JsonResponse(['status' => 'success', 'data' => $data], 200, ['Cache-Control' => 'private, no-store']);
        } catch (ApiException $e) {
            return new JsonResponse(['status' => 'fail', 'message' => $e->getMessage(), 'data' => null],
                $e->getCode(), ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            // Database errors can include certificate bindings; never expose them in this response.
            return new JsonResponse(['status' => 'fail', 'message' => 'Installation command generation failed.', 'data' => null],
                500, ['Cache-Control' => 'private, no-store']);
        }
    }
}
