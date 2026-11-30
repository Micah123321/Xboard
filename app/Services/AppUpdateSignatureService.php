<?php

namespace App\Services;

class AppUpdateSignatureService
{
    public function configured(): bool
    {
        return (string) config('app_update.key_id') !== ''
            && (string) config('app_update.public_key_base64') !== ''
            && ((string) config('app_update.private_key_path') !== '' || (string) config('app_update.private_key') !== '');
    }

    public function sign(string $payloadBytes): array
    {
        if (!$this->configured()) throw new AppUpdateException('app_update_signing_not_configured', 503);
        if (!function_exists('openssl_sign')) throw new AppUpdateException('app_update_openssl_missing', 503);
        $key = @openssl_pkey_get_private($this->privateKey());
        if (!$key) throw new AppUpdateException('app_update_private_key_invalid', 503);
        $this->assertP256($key);
        $public = $this->publicKey();
        if (!openssl_sign($payloadBytes, $signature, $key, OPENSSL_ALGO_SHA256)
            || openssl_verify($payloadBytes, $signature, $public, OPENSSL_ALGO_SHA256) !== 1) {
            throw new AppUpdateException('app_update_signing_key_mismatch', 503);
        }
        return ['schemaVersion' => 1, 'keyId' => (string) config('app_update.key_id'),
            'payloadBase64' => base64_encode($payloadBytes), 'signatureBase64' => base64_encode($signature)];
    }

    public function verify(array $envelope, int $lastSequence = 0): array
    {
        $fields = ['schemaVersion', 'keyId', 'payloadBase64', 'signatureBase64'];
        if (count($envelope) !== 4 || array_diff($fields, array_keys($envelope))
            || $envelope['schemaVersion'] !== 1 || $envelope['keyId'] !== config('app_update.key_id')
            || !is_string($envelope['payloadBase64']) || !is_string($envelope['signatureBase64'])) {
            throw new AppUpdateException('app_update_envelope_invalid');
        }
        $bytes = base64_decode($envelope['payloadBase64'], true);
        $signature = base64_decode($envelope['signatureBase64'], true);
        if ($bytes === false || $signature === false || openssl_verify($bytes, $signature, $this->publicKey(), OPENSSL_ALGO_SHA256) !== 1) {
            throw new AppUpdateException('app_update_signature_invalid');
        }
        try { $payload = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new AppUpdateException('app_update_payload_invalid'); }
        if (!is_array($payload) || ($payload['schemaVersion'] ?? null) !== 1
            || !is_int($payload['sequence'] ?? null) || $payload['sequence'] < 1
            || !is_int($payload['issuedAt'] ?? null) || !is_int($payload['expiresAt'] ?? null)
            || !is_array($payload['releases'] ?? null)) throw new AppUpdateException('app_update_payload_invalid');
        if ($payload['sequence'] < $lastSequence) throw new AppUpdateException('app_update_sequence_old', 409);
        if ($payload['expiresAt'] <= now('UTC')->timestamp || $payload['issuedAt'] > now('UTC')->timestamp + 300) {
            throw new AppUpdateException('app_update_manifest_expired');
        }
        return $payload;
    }

    private function publicKey(): \OpenSSLAsymmetricKey
    {
        $der = base64_decode((string) config('app_update.public_key_base64'), true);
        $key = $der === false ? false : @openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n");
        if (!$key) throw new AppUpdateException('app_update_public_key_invalid', 503);
        $this->assertP256($key);
        return $key;
    }

    private function assertP256(\OpenSSLAsymmetricKey $key): void
    {
        $details = openssl_pkey_get_details($key);
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? '') !== 'prime256v1') {
            throw new AppUpdateException('app_update_key_must_be_p256', 503);
        }
    }

    private function privateKey(): string
    {
        $path = (string) config('app_update.private_key_path');
        if ($path === '') return (string) config('app_update.private_key');
        if (!is_file($path) || !is_readable($path)) throw new AppUpdateException('app_update_private_key_unavailable', 503);
        $bytes = @file_get_contents($path);
        if (!$bytes) throw new AppUpdateException('app_update_private_key_unavailable', 503);
        return $bytes;
    }
}
