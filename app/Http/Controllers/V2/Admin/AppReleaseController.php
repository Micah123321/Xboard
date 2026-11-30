<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\AppUpdateException;
use App\Services\AppUpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppReleaseController extends Controller
{
    public function __construct(private readonly AppUpdateService $service) {}

    public function index(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->service->records($request->query()));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->service->serialize($this->service->createRelease($request->all())));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->respond(function () use ($request, $id): array {
            $revision = $this->revision($request);
            $data = $request->except('revision');
            return $this->service->serialize($this->service->updateRelease($id, $revision, $data));
        });
    }

    public function upload(Request $request, string $id): JsonResponse
    {
        return $this->respond(function () use ($request, $id): array {
            $file = $request->file('file');
            $abi = $request->input('abi');
            if (!$file instanceof \Illuminate\Http\UploadedFile || !is_string($abi)
                || array_diff(array_keys($request->all()), ['revision', 'abi', 'file'])) throw new AppUpdateException('app_update_upload_invalid');
            return $this->service->serialize($this->service->uploadArtifact($id, $this->revision($request), $file, $abi));
        });
    }

    public function verify(Request $request, string $id): JsonResponse { return $this->action($request, $id, 'verified'); }
    public function publish(Request $request, string $id): JsonResponse { return $this->action($request, $id, 'published'); }
    public function pause(Request $request, string $id): JsonResponse { return $this->action($request, $id, 'paused'); }
    public function revoke(Request $request, string $id): JsonResponse { return $this->action($request, $id, 'revoked'); }
    public function settings(): JsonResponse { return $this->respond(fn () => $this->service->settings()); }

    private function action(Request $request, string $id, string $status): JsonResponse
    {
        return $this->respond(function () use ($request, $id, $status): array {
            if (array_diff(array_keys($request->all()), ['revision'])) throw new AppUpdateException('app_update_unknown_fields');
            return $this->service->serialize($this->service->transition($id, $this->revision($request), $status));
        });
    }

    private function revision(Request $request): int
    {
        $revision = $request->input('revision');
        if ($request->isJson()) {
            if (!is_int($revision) || $revision < 1) throw new AppUpdateException('app_update_revision_required');
        } elseif (!is_string($revision) || !preg_match('/\A[1-9][0-9]{0,15}\z/D', $revision)) {
            throw new AppUpdateException('app_update_revision_required');
        }
        return (int) $revision;
    }

    private function respond(callable $operation): JsonResponse
    {
        try { return new JsonResponse(['status' => 'success', 'message' => 'success', 'data' => $operation(), 'error' => null], 200, ['Cache-Control' => 'no-store']); }
        catch (AppUpdateException $e) { return new JsonResponse(['status' => 'fail', 'message' => $e->error(), 'data' => null, 'error' => $e->details()], $e->status(), ['Cache-Control' => 'no-store']); }
    }
}
