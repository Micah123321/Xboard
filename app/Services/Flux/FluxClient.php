<?php

namespace App\Services\Flux;

use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;

class FluxClient
{
    public function configured(): bool
    {
        try {
            $this->settings();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function sourceKey(): string
    {
        return hash('sha256', $this->settings()['url']);
    }

    /** @return array<int, array{id: int, name: string, tunnel_id: int, tunnel_name: string, port: int, hosts: string[], status: 0|1}> */
    public function rules(): array
    {
        $settings = $this->settings();
        try {
            $response = Http::acceptJson()->asJson()
                ->withHeaders(['Authorization' => $settings['token']])
                ->withoutRedirecting()->connectTimeout(5)->timeout(15)
                ->withOptions(['proxy' => '', 'verify' => true, 'cookies' => false])
                ->post($settings['url'] . '/api/v1/forward/list', []);
        } catch (Throwable) {
            // Transport exceptions can contain the token, URL, or response body.
            throw new RuntimeException('FLUX_TRANSPORT_ERROR');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException('FLUX_AUTH_ERROR');
        }
        if ($response->status() !== 200) {
            throw new RuntimeException('FLUX_HTTP_ERROR');
        }
        try {
            $body = json_decode($response->body(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('FLUX_RESPONSE_ERROR');
        }
        if (!$body instanceof stdClass || !property_exists($body, 'code')) {
            throw new RuntimeException('FLUX_RESPONSE_ERROR');
        }
        // Spring reports expired tokens through an HTTP 200 envelope with code 401.
        if (in_array($body->code, [401, 403], true)) {
            throw new RuntimeException('FLUX_AUTH_ERROR');
        }
        if ($body->code !== 0) {
            throw new RuntimeException('FLUX_API_ERROR');
        }
        if (!isset($body->data) || !is_array($body->data) || !array_is_list($body->data)) {
            throw new RuntimeException('FLUX_RESPONSE_ERROR');
        }

        $rules = [];
        $seen = [];
        foreach ($body->data as $row) {
            if (!$row instanceof stdClass) {
                throw new RuntimeException('FLUX_RULE_ERROR');
            }
            $id = $this->positiveInteger($row->id ?? null);
            $tunnelId = $this->positiveInteger($row->tunnelId ?? null);
            $port = $this->positiveInteger($row->inPort ?? null);
            if (isset($seen[$id]) || $port > 65535
                || !is_string($row->name ?? null) || trim($row->name) === ''
                || !is_string($row->tunnelName ?? null) || trim($row->tunnelName) === ''
                || !in_array($row->status ?? null, [-1, 0, 1], true)) {
                throw new RuntimeException('FLUX_RULE_ERROR');
            }
            $seen[$id] = true;
            $rules[] = [
                'id' => $id,
                'name' => trim($row->name),
                'tunnel_id' => $tunnelId,
                'tunnel_name' => trim($row->tunnelName),
                'port' => $port,
                'hosts' => $this->hosts($row->inIp ?? null),
                // A failed deployment (-1) must never become a publishable rule.
                'status' => $row->status === 1 ? 1 : 0,
            ];
        }

        return $rules;
    }

    private function settings(): array
    {
        $token = $this->credential();
        if ($token === null) {
            throw new RuntimeException('FLUX_CONFIG_ERROR');
        }
        return ['url' => $this->origin(), 'token' => $token];
    }

    private function credential(): ?string
    {
        $file = config('flux_entry.token_file', '');
        if ($file === '') {
            $value = config('flux_entry.token');
        } else {
            // Resolve on each use so a mounted secret can rotate without rebuilding the config cache.
            if (!is_string($file) || str_contains($file, "\0")
                || !(str_starts_with($file, '/') || (PHP_OS_FAMILY === 'Windows' && preg_match('~^[A-Za-z]:[/\\\\]~', $file)))
                || str_starts_with($file, '//') || !is_file($file)) {
                return null;
            }
            $value = @file_get_contents($file, false, null, 0, 8193);
            if (!is_string($value) || strlen($value) > 8192) {
                return null;
            }
            $value = preg_replace('/\r?\n\z/', '', $value);
        }
        return is_string($value) && $value !== '' && !preg_match('/[^\x21-\x7e]/', $value) ? $value : null;
    }

    public function connectionInfo(): array
    {
        try {
            $url = $this->origin();
        } catch (RuntimeException) {
            $url = null;
        }
        $present = $this->credential() !== null;
        return ['url' => $url, 'token_present' => $present, 'configured' => $present && $url !== null];
    }

    private function origin(): string
    {
        $url = config('flux_entry.url');
        if (!is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, '\\')) {
            throw new RuntimeException('FLUX_CONFIG_ERROR');
        }
        $parts = parse_url($url);
        if ($parts === false || !filter_var($url, FILTER_VALIDATE_URL)
            || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || !in_array($parts['path'] ?? '', ['', '/'], true)
            || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
            throw new RuntimeException('FLUX_CONFIG_ERROR');
        }
        try {
            $host = $this->normalizeHost($parts['host']);
        } catch (RuntimeException) {
            throw new RuntimeException('FLUX_CONFIG_ERROR');
        }
        if (str_contains($host, ':')) {
            $host = '[' . $host . ']';
        }
        $port = $parts['port'] ?? 443;

        return 'https://' . $host . ($port === 443 ? '' : ':' . $port);
    }

    private function positiveInteger(mixed $value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new RuntimeException('FLUX_RULE_ERROR');
        }

        return $value;
    }

    private function hosts(mixed $value): array
    {
        if (!is_string($value) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            throw new RuntimeException('FLUX_ADDRESS_ERROR');
        }
        $hosts = [];
        // Match Flux's address utility: commas and CR/LF separate complete hosts.
        foreach (preg_split('/[\r\n,]+/', $value) as $host) {
            $host = trim($host);
            if ($host !== '') {
                $hosts[] = $this->normalizeHost($host);
            }
        }
        if ($hosts === []) {
            throw new RuntimeException('FLUX_ADDRESS_ERROR');
        }

        return array_values(array_unique($hosts));
    }

    private function normalizeHost(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw new RuntimeException('FLUX_ADDRESS_ERROR');
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return strtolower(inet_ntop(inet_pton($host)));
        }
        if (str_contains($host, ':') || preg_match('/[\x00-\x20\x7f]/', $host)) {
            throw new RuntimeException('FLUX_ADDRESS_ERROR');
        }
        $host = strtolower($host);
        if (function_exists('idn_to_ascii')) {
            $info = [];
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46, $info);
            if ($host === false || ($info['errors'] ?? 0) !== 0) {
                throw new RuntimeException('FLUX_ADDRESS_ERROR');
            }
        }
        $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
        if ($host === '' || strlen($host) > 253 || preg_match('/^[0-9.]+$/D', $host)
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('FLUX_ADDRESS_ERROR');
        }

        return $host;
    }
}
