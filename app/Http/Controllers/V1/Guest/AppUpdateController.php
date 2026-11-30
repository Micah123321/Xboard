<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\AppUpdateException;
use App\Services\AppUpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AppUpdateController extends Controller
{
    public function __construct(private readonly AppUpdateService $service) {}

    public function feed(Request $request): Response
    {
        return $this->respond(function () use ($request): Response {
            $channel = $request->query('channel', 'stable');
            if (!is_string($channel)) throw new AppUpdateException('app_update_invalid_channel');
            $feed = $this->service->publicFeed($channel);
            $response = new Response($feed['body'], 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
            $response->setEtag($feed['etag']);
            $response->isNotModified($request);
            return $response;
        });
    }

    public function artifact(Request $request, string $id): Response
    {
        return $this->respond(function () use ($request, $id): Response {
            $response = $this->service->artifactResponse($id, $request);
            if (!$response instanceof BinaryFileResponse) return $response;
            if (!$response->isSuccessful()) {
                return new Response('', $response->getStatusCode(), $response->headers->all());
            }
            if ($request->isMethod('HEAD')) {
                return new StreamedResponse(static function (): void {}, $response->getStatusCode(), $response->headers->all());
            }
            // Keep sendfile for full downloads and ranges ending at EOF; only bounded ranges need maxlen.
            if ($response->getStatusCode() !== 206) return $response;
            $range = (string) $response->headers->get('Content-Range');
            if (preg_match('/\Abytes \d+-(\d+)\/(\d+)\z/D', $range, $bounds)
                && (int) $bounds[1] === (int) $bounds[2] - 1) return $response;
            // The service already prepared offset/maxlen; never prepare the original again in this callback.
            return new StreamedResponse(static function () use ($response): void {
                $response->sendContent();
            }, $response->getStatusCode(), $response->headers->all());
        });
    }

    public function event(Request $request): Response
    {
        return $this->respond(function () use ($request): Response {
            if (strlen($request->getContent()) > 4096) throw new AppUpdateException('app_update_event_too_large', 413);
            return new JsonResponse(['status' => 'success', 'message' => 'success', 'data' => $this->service->recordEvent($request->all()), 'error' => null], 200, ['Cache-Control' => 'no-store']);
        });
    }

    private function respond(callable $operation): Response
    {
        try { return $operation(); }
        catch (AppUpdateException $e) { return new JsonResponse(['error' => $e->error(), 'details' => $e->details()], $e->status(), ['Cache-Control' => 'no-store']); }
    }
}
