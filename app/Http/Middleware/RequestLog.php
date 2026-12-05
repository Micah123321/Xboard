<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use Closure;

class RequestLog
{
    private const SENSITIVE_KEYS = [
        'password', 'token', 'secret', 'key', 'api_key', 'bridge_token',
        'node_install_cf_api_token', 'node_install_ali_access_key_id', 'node_install_ali_access_key_secret',
    ];

    public function handle($request, Closure $next)
    {
        $nodeUpdate = $request->is('api/v2/*/server/update/*');
        $entrySync = $request->is('api/v2/*/server/entry-sync/*');
        if ($request->method() !== 'POST' && !($nodeUpdate && $request->method() === 'PATCH')) {
            return $next($request);
        }

        $response = $next($request);

        try {
            $admin = $request->user();
            if (!$admin || !$admin->is_admin) {
                return $response;
            }

            $action = $this->resolveAction($request->path());
            // Update writes have a transactional, validated audit in node_update_requests.
            $data = ($nodeUpdate || $entrySync)
                ? ['status' => $response->getStatusCode()]
                : collect($request->all())->except(self::SENSITIVE_KEYS)->toArray();

            $sensitiveQuery = array_intersect(array_keys($request->query()), self::SENSITIVE_KEYS) !== [];
            AdminAuditLog::insert([
                'admin_id' => $admin->id,
                'action' => $action,
                'method' => $request->method(),
                'uri' => ($nodeUpdate || $entrySync || $sensitiveQuery) ? $request->path() : $request->getRequestUri(),
                'request_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'ip' => $request->getClientIp(),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Audit log write failed: ' . $e->getMessage());
        }

        return $response;
    }

    private function resolveAction(string $path): string
    {
        // api/v2/{secure_path}/user/update → user.update
        $path = preg_replace('#^api/v[12]/[^/]+/#', '', $path);
        // gift-card/create-template → gift_card.create_template
        $path = str_replace('-', '_', $path);
        // user/update → user.update, server/manage/sort → server_manage.sort
        $segments = explode('/', $path);
        $method = array_pop($segments);
        $resource = implode('_', $segments);

        return $resource . '.' . $method;
    }
}

