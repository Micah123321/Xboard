<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NodeInstallService
{
    public const SCRIPT_URL = 'https://raw.githubusercontent.com/Micah123321/mi-node/refs/heads/dev/install.sh';
    private const FIELDS = ['panel_url', 'cert_mode', 'cert_domain', 'cert_email', 'dns_provider', 'cert_file', 'key_file'];
    private const MODES = ['none', 'self', 'http', 'dns', 'file', 'content'];

    public function saveCertificateAndInstallCommand(int $nodeId, Request $request, array $options = []): array
    {
        $this->validateOptions($options);
        return DB::transaction(function () use ($nodeId, $request, $options): array {
            $node = Server::query()->lockForUpdate()->find($nodeId);
            if (!$node) throw new ApiException('Node not found.', 404);
            $saved = is_array($node->cert_config) ? $node->cert_config : [];
            $candidate = $saved;
            $candidate['cert_mode'] = $options['cert_mode'] ?? $saved['cert_mode'] ?? $saved['mode'] ?? '';
            if (!in_array($candidate['cert_mode'], self::MODES, true)) {
                throw new ApiException('Select a certificate mode before saving.', 422);
            }
            unset($candidate['mode']);
            foreach (['cert_domain' => 'domain', 'cert_email' => 'email', 'dns_provider' => 'dns_provider',
                'cert_file' => 'cert_file', 'key_file' => 'key_file'] as $input => $field) {
                if (array_key_exists($input, $options)) $candidate[$field] = $options[$input];
            }
            if ($candidate['cert_mode'] === 'dns') {
                $provider = $this->dnsProvider($candidate['dns_provider'] ?? '');
                $previousProvider = $this->dnsProvider($saved['dns_provider'] ?? '');
                // Provider changes must never inherit another provider's credentials.
                $existingEnv = $provider === $previousProvider && is_array($saved['dns_env'] ?? null) ? $saved['dns_env'] : [];
                $candidate['dns_provider'] = $provider;
                $candidate['dns_env'] = array_replace($existingEnv, $options['dns_env'] ?? []);
            }
            $applicable = match ($candidate['cert_mode']) {
                'self' => ['domain'],
                'http' => ['domain', 'email'],
                'dns' => ['domain', 'email', 'dns_provider', 'dns_env'],
                'file' => ['cert_file', 'key_file'],
                'content' => ['cert_content', 'key_content'],
                default => [],
            };
            foreach (array_diff(['domain', 'email', 'dns_provider', 'dns_env', 'cert_file', 'key_file',
                'cert_content', 'key_content'], $applicable) as $field) {
                unset($candidate[$field]);
            }
            $node->cert_config = $candidate;
            // Validate the exact panel configuration; only the panel URL remains ephemeral.
            $result = $this->installCommand($node, $request, array_intersect_key($options, ['panel_url' => true]));
            if (!is_string($result['command']) || $result['command'] === '' || $result['needs_configuration']) {
                $result['has_saved_dns_env'] = is_array($saved['dns_env'] ?? null) && count($saved['dns_env']) > 0;
                return $result;
            }
            if (!$node->save()) throw new ApiException('Certificate configuration was not saved.', 422);
            $result['certificate_saved'] = true;
            return $result;
        });
    }

    public function installCommand(Server $node, Request $request, array $options = []): array
    {
        if ((int) $node->parent_id > 0) {
            throw new ApiException('子节点无需独立安装，请使用父节点的安装命令。', 422);
        }
        if (!$node->enabled) {
            throw new ApiException('Node is disabled.', 422);
        }
        if ($node->type === 'snell') {
            throw new ApiException('Snell is not supported by the mi-node installer.', 422);
        }
        if (!in_array($node->type, ['vmess', 'vless', 'trojan', 'shadowsocks', 'hysteria', 'tuic', 'anytls', 'socks', 'http', 'naive', 'mieru'], true)) {
            throw new ApiException('Unsupported node protocol.', 422);
        }
        $this->validateOptions($options);
        $saved = is_array($node->cert_config) ? $node->cert_config : [];
        $savedMode = $saved['cert_mode'] ?? $saved['mode'] ?? '';
        $tls = in_array($node->type, ['hysteria', 'tuic', 'anytls'], true)
            || (int) data_get($node->protocol_settings, 'tls', $node->type === 'trojan' ? 1 : 0) === 1;
        $defaults = [
            'panel_url' => admin_setting('app_url') ?: $request->getSchemeAndHttpHost(),
            'cert_mode' => $savedMode ?: ($tls ? '' : 'none'),
            'cert_domain' => $saved['domain'] ?? '',
            'cert_email' => $saved['email'] ?? '',
            'dns_provider' => $saved['dns_provider'] ?? '',
            'cert_file' => $saved['cert_file'] ?? '',
            'key_file' => $saved['key_file'] ?? '',
        ];
        foreach ($defaults as $key => $value) {
            $this->text($value, $key);
        }
        $savedDefaults = $defaults;
        $defaults = array_replace($defaults, array_intersect_key($options, $defaults));
        $sameProvider = $this->dnsProvider($defaults['dns_provider']) === $this->dnsProvider($savedDefaults['dns_provider']);
        $dns = $options['dns_env'] ?? ($sameProvider ? ($saved['dns_env'] ?? []) : []);
        $this->dnsEnv($dns);
        $defaults['panel_url'] = rtrim($defaults['panel_url'], '/');
        $fields = [];
        $url = parse_url($defaults['panel_url']);
        if (!filter_var($defaults['panel_url'], FILTER_VALIDATE_URL) || !in_array($url['scheme'] ?? '', ['https', 'http'], true)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            $fields[] = 'panel_url';
        }
        $mode = $defaults['cert_mode'];
        if (!in_array($mode, self::MODES, true) || ($tls && $mode === 'none')) {
            $fields[] = 'cert_mode';
        }
        if (($tls && $mode === '') || in_array($mode, ['self', 'http', 'dns'], true)) {
            if ($defaults['cert_domain'] === '') $fields[] = 'cert_domain';
        }
        if ($defaults['cert_domain'] !== '') {
            $domain = $defaults['cert_domain'];
            if ($mode === 'dns' && str_starts_with($domain, '*.')) $domain = substr($domain, 2);
            if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                && !($mode === 'self' && filter_var($domain, FILTER_VALIDATE_IP))) {
                $fields[] = 'cert_domain';
            }
        }
        if ($defaults['cert_email'] !== '' && !filter_var($defaults['cert_email'], FILTER_VALIDATE_EMAIL)) {
            $fields[] = 'cert_email';
        }
        if ($mode === 'dns') {
            $provider = $this->dnsProvider($defaults['dns_provider']);
            if (!in_array($provider, ['cloudflare', 'alidns'], true)) $fields[] = 'dns_provider';
            if (!$this->hasDnsCredentials($provider, $dns)) $fields[] = 'dns_env';
        }
        if ($mode === 'file') {
            foreach (['cert_file', 'key_file'] as $field) {
                if ($defaults[$field] === '' || !str_starts_with($defaults[$field], '/')) $fields[] = $field;
            }
        }
        // mi-node dev 2b8747dc: panel cert_config replaces local cert settings.
        // The installer exposes neither file paths nor PEM content arguments.
        $panelCert = $saved !== [] && $savedMode !== 'none';
        if (in_array($mode, ['file', 'content'], true) && (!$panelCert || $savedMode !== $mode)) {
            $fields[] = 'cert_config';
        }
        if ($mode === 'content' && (!is_string($saved['cert_content'] ?? null) || trim($saved['cert_content']) === ''
            || !is_string($saved['key_content'] ?? null) || trim($saved['key_content']) === '')) {
            $fields[] = 'cert_config';
        }
        if ($panelCert) {
            foreach (array_diff(self::FIELDS, ['panel_url']) as $field) {
                if ($defaults[$field] !== $savedDefaults[$field]) $fields[] = 'cert_config';
            }
            if (array_key_exists('dns_env', $options) && $options['dns_env'] != ($saved['dns_env'] ?? [])) {
                $fields[] = 'cert_config';
            }
        }
        $result = [
            'node_id' => (int) $node->id, 'agent' => 'mi-node', 'command' => null, 'certificate_saved' => false,
            'needs_configuration' => count($fields) > 0, 'fields' => array_values(array_unique($fields)),
            'defaults' => $defaults, 'has_saved_dns_env' => is_array($saved['dns_env'] ?? null) && count($saved['dns_env']) > 0,
        ];
        if ($fields) return $result;
        $token = admin_setting('server_token');
        $this->text($token, 'server_token');
        if ($token === '') throw new ApiException('Node server token is not configured.', 422);
        $args = ['-a', $defaults['panel_url'], '-t', $token, '-n', (string) $node->id];
        // Start without local TLS; the panel supplies file paths / PEM after connecting.
        $args = array_merge($args, ['--cert-mode', in_array($mode, ['file', 'content'], true) ? 'none' : $mode]);
        if (in_array($mode, ['self', 'http', 'dns'], true)) {
            $args = array_merge($args, ['--cert-domain', $defaults['cert_domain']]);
            if ($defaults['cert_email'] !== '') $args = array_merge($args, ['--cert-email', $defaults['cert_email']]);
        }
        if ($mode === 'dns') {
            $args = array_merge($args, ['--cert-dns-provider', $provider]);
            foreach ($dns as $key => $value) $args = array_merge($args, ['--cert-dns-env', $key.'='.$value]);
        }
        $result['command'] = 'bash <(curl -fsSL '.$this->quote(self::SCRIPT_URL).') '.implode(' ', array_map([$this, 'quote'], $args));
        return $result;
    }

    private function validateOptions(array $options): void
    {
        if (array_diff(array_keys($options), [...self::FIELDS, 'dns_env'])) {
            throw new ApiException('Unknown installation option.', 422);
        }
        foreach ($options as $key => $value) {
            if ($key === 'dns_env') $this->dnsEnv($value);
            else $this->text($value, $key);
        }
        if (isset($options['cert_mode']) && !in_array($options['cert_mode'], [...self::MODES, ''], true)) {
            throw new ApiException('Invalid certificate mode.', 422);
        }
    }

    private function text($value, string $field): void
    {
        if (!is_string($value) || strlen($value) > 8192 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new ApiException('Invalid installation field: '.$field.'.', 422);
        }
    }

    private function dnsEnv($env): void
    {
        if (!is_array($env) || count($env) > 64) throw new ApiException('Invalid DNS environment object.', 422);
        foreach ($env as $key => $value) {
            if (!is_string($key) || !preg_match('/^[A-Z0-9_]+$/D', $key)) throw new ApiException('Invalid DNS environment key.', 422);
            $this->text($value, 'dns_env');
        }
    }

    private function dnsProvider(string $provider): string
    {
        $provider = strtolower($provider);
        return ['cf' => 'cloudflare', 'aliyun' => 'alidns'][$provider] ?? $provider;
    }

    private function hasDnsCredentials(string $provider, array $env): bool
    {
        $has = static function (array $keys) use ($env): bool {
            foreach ($keys as $key) if (isset($env[$key]) && trim($env[$key]) !== '') return true;
            return false;
        };
        return match ($provider) {
            'cloudflare' => $has(['CLOUDFLARE_DNS_API_TOKEN', 'CF_API_TOKEN', 'CLOUDFLARE_API_TOKEN']),
            'alidns' => $has(['ALICLOUD_ACCESS_KEY_ID', 'ALI_ACCESS_KEY_ID', 'ALIYUN_ACCESS_KEY_ID'])
                && $has(['ALICLOUD_ACCESS_KEY_SECRET', 'ALI_ACCESS_KEY_SECRET', 'ALIYUN_ACCESS_KEY_SECRET']),
            default => false,
        };
    }

    private function quote(string $value): string
    {
        return "'".str_replace("'", "'\"'\"'", $value)."'";
    }

    public function metadataForNodes($servers): array
    {
        $result = [];
        foreach ($servers as $server) {
            $id = (int) data_get($server, 'id');
            if ($id > 0) $result[$id] = ['discovered' => false, 'last_seen_at' => null, 'version' => null];
        }
        if (!$result) return [];
        // Discovery is optional during rollout; never select installation identities or credentials.
        try {
            $rows = DB::table('v2_node_update_discoveries')->whereIn('node_id', array_keys($result))
                ->get(['node_id', 'last_seen_at', 'version']);
            foreach ($rows as $row) {
                $result[(int) $row->node_id] = [
                    'discovered' => true,
                    'last_seen_at' => $row->last_seen_at ? Carbon::parse($row->last_seen_at, 'UTC')->timestamp : null,
                    'version' => $row->version,
                ];
            }
        } catch (\Throwable $e) {
            // Absence of discovery means unobserved, not proof that no agent is installed.
        }
        return $result;
    }
}
