<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class AppUpdateArtifactVerifier
{
    public const ABIS = ['universal', 'arm64-v8a', 'armeabi-v7a', 'x86', 'x86_64'];

    // Must match UpdateDefaults.MAX_APK_BYTES in the Android wire protocol.
    public const MAX_ARTIFACT_SIZE = 268435456;

    public static function maxArtifactSize(): int
    {
        return min(self::MAX_ARTIFACT_SIZE, max(1, (int) config('app_update.max_artifact_size', self::MAX_ARTIFACT_SIZE)));
    }

    public function configured(): bool
    {
        foreach (['java', 'apksigner_jar', 'aapt2'] as $name) {
            if (!is_file((string) config('app_update.'.$name))) return false;
        }
        return true;
    }

    public function verifyFile(string $path, array $expected): array
    {
        if (!is_file($path) || !is_readable($path)) throw new AppUpdateException('app_update_artifact_unavailable');
        clearstatcache(true, $path);
        $size = filesize($path);
        if (!$size || $size > self::maxArtifactSize()) throw new AppUpdateException('app_update_artifact_size_invalid');
        if (!$this->configured()) throw new AppUpdateException('app_update_apk_tools_not_configured', 503);
        $certs = $this->run([(string) config('app_update.java'), '-jar', (string) config('app_update.apksigner_jar'),
            'verify', '--verbose', '--print-certs', $path]);
        $badging = $this->run([(string) config('app_update.aapt2'), 'dump', 'badging', $path]);
        preg_match_all('/^Signer #\d+ certificate SHA-256 digest:\s*([0-9a-f:]+)\s*$/mi', $certs, $digests);
        if (count($digests[1]) !== 1) throw new AppUpdateException('app_update_apk_signer_invalid');
        $actual = $this->parseBadging($badging) + [
            'signerSha256' => strtolower(str_replace(':', '', $digests[1][0])),
            'sha256' => hash_file('sha256', $path), 'size' => $size];
        return $this->validateMetadata($actual, $expected);
    }

    public function validateMetadata(array $actual, array $expected): array
    {
        foreach (['packageName', 'versionCode', 'versionName', 'signerSha256'] as $field) {
            if (!isset($expected[$field], $actual[$field]) || (string) $expected[$field] !== (string) $actual[$field]) {
                throw new AppUpdateException('app_update_apk_'.$field.'_mismatch');
            }
        }
        if (!is_int($actual['size'] ?? null) || $actual['size'] < 1 || $actual['size'] > self::maxArtifactSize()
            || !is_string($actual['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $actual['sha256'])
            || !preg_match('/\A[a-f0-9]{64}\z/D', (string) ($actual['signerSha256'] ?? ''))
            || !is_int($actual['minSdk'] ?? null) || $actual['minSdk'] < 21
            || !is_int($actual['targetSdk'] ?? null) || $actual['targetSdk'] < $actual['minSdk']) {
            throw new AppUpdateException('app_update_apk_metadata_invalid');
        }
        $abi = $expected['abi'] ?? '';
        $abis = $actual['abis'] ?? [];
        if (!in_array($abi, self::ABIS, true) || !is_array($abis) || array_diff($abis, array_slice(self::ABIS, 1))
            || ($abi !== 'universal' && !in_array($abi, $abis, true))
            || ($abi !== 'universal' && count($abis) !== 1)
            || ($abi === 'universal' && $abis !== [] && array_diff(array_slice(self::ABIS, 1), $abis))) {
            throw new AppUpdateException('app_update_apk_abi_mismatch');
        }
        foreach (['sha256', 'size', 'minSdk', 'targetSdk'] as $field) {
            if (isset($expected[$field]) && (string) $actual[$field] !== (string) $expected[$field]) {
                throw new AppUpdateException('app_update_apk_'.$field.'_mismatch');
            }
        }
        return $actual;
    }

    protected function parseBadging(string $badging): array
    {
        // aapt and aapt2 use different minimum-SDK labels; every field stays on its own line.
        if (preg_match_all("/^package:[ \\t]+name='([^'\\r\\n]+)'[ \\t]+versionCode='([0-9]+)'[ \\t]+versionName='([^'\\r\\n]+)'[^\\r\\n]*\\r?$/m", $badging, $packages, PREG_SET_ORDER) !== 1
            || preg_match_all("/^(?:sdkVersion|minSdkVersion):'([0-9]+)'[ \\t]*\\r?$/m", $badging, $minimums, PREG_SET_ORDER) !== 1
            || preg_match_all("/^targetSdkVersion:'([0-9]+)'[ \\t]*\\r?$/m", $badging, $targets, PREG_SET_ORDER) !== 1) {
            throw new AppUpdateException('app_update_apk_metadata_missing');
        }
        preg_match('/^native-code:([^\r\n]*)\r?$/m', $badging, $abis);
        preg_match_all("/'([^'\\r\\n]+)'/", $abis[1] ?? '', $abiMatches);
        return ['packageName' => $packages[0][1], 'versionCode' => (int) $packages[0][2], 'versionName' => $packages[0][3],
            'minSdk' => (int) $minimums[0][1], 'targetSdk' => (int) $targets[0][1], 'abis' => $abiMatches[1]];
    }

    private function run(array $command): string
    {
        try {
            $process = new Process($command);
            $process->setTimeout((int) config('app_update.tool_timeout_seconds', 120));
            $process->run();
            if (!$process->isSuccessful()) throw new AppUpdateException('app_update_apk_verification_failed');
            return $process->getOutput();
        } catch (AppUpdateException $e) { throw $e; }
        catch (\Throwable) { throw new AppUpdateException('app_update_apk_tool_failed', 503); }
    }
}
