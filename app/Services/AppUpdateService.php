<?php

namespace App\Services;

use App\Models\AppRelease;
use App\Models\AppReleaseArtifact;
use App\Models\AppReleaseEvent;
use App\Models\AppReleaseManifest;
use App\Models\AppReleaseState;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

class AppUpdateService
{
    public function __construct(
        private readonly AppUpdateSignatureService $signatures,
        private readonly AppUpdateArtifactVerifier $verifier,
    ) {}

    public function createRelease(array $input): AppRelease
    {
        $this->fields($input, ['versionName', 'versionCode', 'channel', 'notes', 'minSupportedVersionCode', 'forceUpdate', 'mandatoryAfter', 'rolloutPercent']);
        $this->text($input['versionName'] ?? null, 100);
        $this->integer($input['versionCode'] ?? null, 1, 2147483647);
        if (!in_array($input['channel'] ?? null, ['stable', 'preview'], true)) throw new AppUpdateException('app_update_invalid_channel');
        $policy = $this->policy($input);
        return $this->atomic(function () use ($input, $policy): AppRelease {
            if (AppRelease::where('version_code', $input['versionCode'])->exists()) throw new AppUpdateException('app_update_version_exists', 409);
            return AppRelease::create($policy + [
                'id' => (string) Str::uuid(), 'package_name' => (string) config('app_update.package_name'),
                'version_name' => $input['versionName'], 'version_code' => $input['versionCode'], 'channel' => $input['channel'],
                'notes' => '', 'min_supported_version_code' => 0, 'force_update' => false, 'mandatory_after' => 0, 'rollout_percent' => 100,
                'status' => 'draft', 'revision' => 1,
            ]);
        });
    }

    public function updateRelease(string $id, int $revision, array $input): AppRelease
    {
        $this->fields($input, ['notes', 'minSupportedVersionCode', 'forceUpdate', 'mandatoryAfter', 'rolloutPercent']);
        $policy = $this->policy($input);
        return $this->atomic(function () use ($id, $revision, $policy): AppRelease {
            $release = $this->release($id, $revision);
            if ($release->status === 'revoked') throw new AppUpdateException('app_update_release_revoked', 409);
            $release->forceFill($policy);
            if ($release->min_supported_version_code > $release->version_code) throw new AppUpdateException('app_update_min_supported_invalid');
            $release->revision++;
            $release->save();
            if ($release->published_at !== null) $this->refreshManifests();
            return $release->load('artifacts');
        });
    }

    public function uploadArtifact(string $id, int $revision, UploadedFile $file, string $abi): AppRelease
    {
        if (!in_array($abi, AppUpdateArtifactVerifier::ABIS, true) || !$file->isValid()) throw new AppUpdateException('app_update_upload_invalid');
        $root = $this->root();
        $artifactId = (string) Str::uuid();
        $path = $root.DIRECTORY_SEPARATOR.$artifactId.'.apk';
        $source = @fopen((string) $file->getRealPath(), 'rb');
        $target = @fopen($path, 'xb');
        if (!$source || !$target) {
            if (is_resource($source)) fclose($source);
            if (is_resource($target)) { fclose($target); @unlink($path); }
            throw new AppUpdateException('app_update_storage_write_failed', 503);
        }
        try {
            $limit = AppUpdateArtifactVerifier::maxArtifactSize();
            $size = stream_copy_to_stream($source, $target, $limit + 1);
            if (!$size || $size > $limit) throw new AppUpdateException('app_update_artifact_size_invalid');
        } catch (\Throwable $e) {
            fclose($source); fclose($target); @unlink($path); throw $e;
        }
        fclose($source); fclose($target);
        try {
            return $this->atomic(function () use ($id, $revision, $abi, $artifactId, $path): AppRelease {
                $release = $this->release($id, $revision);
                if (!in_array($release->status, ['draft', 'verified'], true)) throw new AppUpdateException('app_update_release_is_immutable', 409);
                if ($release->artifacts()->where('abi', $abi)->exists()) throw new AppUpdateException('app_update_artifact_abi_exists', 409);
                $actual = $this->verifyFile($path, $this->expected($release, $abi));
                AppReleaseArtifact::create([
                    'id' => $artifactId, 'release_id' => $id, 'abi' => $abi, 'url' => $this->artifactUrl($artifactId),
                    'sha256' => $actual['sha256'], 'size' => $actual['size'], 'min_sdk' => $actual['minSdk'],
                    'target_sdk' => $actual['targetSdk'], 'signer_sha256' => $actual['signerSha256'],
                    'storage_path' => $artifactId.'.apk', 'status' => 'verified', 'revision' => 1, 'verified_at' => now('UTC')->timestamp,
                ]);
                $release->revision++;
                $release->status = 'draft';
                $release->verification_error = null;
                $release->save();
                return $release->load('artifacts');
            });
        } catch (\Throwable $e) { @unlink($path); throw $e; }
    }

    public function transition(string $id, int $revision, string $target): AppRelease
    {
        return $this->atomic(function () use ($id, $revision, $target): AppRelease {
            $release = $this->release($id, $revision);
            $allowed = ['draft' => ['verified', 'revoked'], 'verified' => ['published', 'revoked'],
                'published' => ['paused', 'revoked'], 'paused' => ['published', 'revoked'], 'revoked' => []];
            if (!in_array($target, $allowed[$release->status] ?? [], true)) throw new AppUpdateException('app_update_invalid_transition', 409);
            if ($target === 'verified' || $target === 'published') {
                $artifacts = $release->artifacts()->get();
                if ($artifacts->isEmpty()) throw new AppUpdateException('app_update_artifacts_missing', 409);
                foreach ($artifacts as $artifact) {
                    if ($artifact->status !== 'verified') throw new AppUpdateException('app_update_artifacts_not_verified', 409);
                    $this->verifyFile($this->artifactPath($artifact), $this->expected($release, $artifact->abi) + [
                        'sha256' => $artifact->sha256, 'size' => $artifact->size,
                        'minSdk' => $artifact->min_sdk, 'targetSdk' => $artifact->target_sdk,
                    ]);
                }
            }
            if ($target === 'published' && $release->published_at === null) $release->published_at = now('UTC')->timestamp;
            $release->status = $target;
            $release->revision++;
            $release->save();
            if ($release->published_at !== null) $this->refreshManifests();
            return $release->load('artifacts');
        });
    }

    public function records(array $input): array
    {
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
        $pageSize = filter_var($input['pageSize'] ?? 20, FILTER_VALIDATE_INT);
        if (!$page || $page < 1 || !$pageSize || $pageSize < 1 || $pageSize > 100) throw new AppUpdateException('app_update_pagination_invalid');
        $query = AppRelease::query();
        foreach (['channel', 'status'] as $field) {
            if (isset($input[$field])) $query->where($field, $input[$field]);
        }
        $total = $query->count();
        $items = $query->with('artifacts')->orderByDesc('version_code')->offset(($page - 1) * $pageSize)->limit($pageSize)->get();
        return ['items' => $items->map(fn ($release) => $this->serialize($release))->all(), 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    public function serialize(AppRelease $release, bool $admin = true): array
    {
        $data = [
            'id' => $release->id, 'packageName' => $release->package_name, 'versionName' => $release->version_name,
            'versionCode' => $release->version_code, 'channel' => $release->channel, 'notes' => $release->notes,
            'status' => $release->status, 'publishedAt' => $release->published_at ?? 0,
            'minSupportedVersionCode' => $release->min_supported_version_code, 'forceUpdate' => (bool) $release->force_update,
            'mandatoryAfter' => $release->mandatory_after, 'rolloutPercent' => $release->rollout_percent,
            'artifacts' => $release->artifacts->map(static fn ($artifact): array => [
                'id' => $artifact->id, 'abi' => $artifact->abi, 'url' => $artifact->url, 'sha256' => $artifact->sha256,
                'size' => $artifact->size, 'minSdk' => $artifact->min_sdk, 'targetSdk' => $artifact->target_sdk,
                'signerSha256' => $artifact->signer_sha256,
            ])->values()->all(),
        ];
        return $admin ? $data + ['revision' => $release->revision, 'createdAt' => $release->created_at,
            'verificationError' => $release->verification_error, 'metrics' => $this->metrics($release->id)] : $data;
    }

    private function metrics(string $releaseId): array
    {
        $metrics = array_fill_keys(['downloaded', 'install_started', 'install_succeeded', 'install_failed', 'cancelled'], 0);
        $counts = AppReleaseEvent::query()->where('release_id', $releaseId)->select('event')
            ->selectRaw('COUNT(*) AS aggregate')->groupBy('event')->pluck('aggregate', 'event');
        foreach ($metrics as $event => $zero) $metrics[$event] = (int) ($counts[$event] ?? 0);
        return $metrics;
    }

    public function settings(): array
    {
        return ['packageName' => config('app_update.package_name'), 'signerSha256' => config('app_update.signer_sha256'),
            'keyId' => config('app_update.key_id'), 'publicKeyBase64' => config('app_update.public_key_base64'),
            'signingConfigured' => $this->signatures->configured(), 'verifierConfigured' => $this->verifier->configured(),
            'feedUrl' => preg_replace('~/artifacts$~', '/update', (string) config('app_update.artifact_base_url'))];
    }

    public function publicFeed(string $channel = 'stable'): array
    {
        if (!in_array($channel, ['stable', 'preview'], true)) throw new AppUpdateException('app_update_invalid_channel');
        $manifest = AppReleaseManifest::find($channel);
        if (!$manifest || $manifest->expires_at <= now('UTC')->timestamp + 60) {
            $this->atomic(function () use ($channel): void {
                $current = AppReleaseManifest::find($channel);
                if (!$current || $current->expires_at <= now('UTC')->timestamp + 60) $this->refreshManifests();
            });
            $manifest = AppReleaseManifest::find($channel);
        }
        $body = (string) $manifest->envelope_json;
        return ['body' => $body, 'etag' => hash('sha256', $body)];
    }

    public function artifactResponse(string $id, Request $request): Response
    {
        $this->uuid($id);
        $artifact = AppReleaseArtifact::with('release')->find($id);
        if (!$artifact || $artifact->status !== 'verified' || $artifact->release?->status !== 'published') throw new AppUpdateException('app_update_artifact_not_found', 404);
        $path = $this->artifactPath($artifact);
        clearstatcache(true, $path);
        if (!is_file($path) || filesize($path) !== $artifact->size || !hash_equals($artifact->sha256, (string) hash_file('sha256', $path))) {
            throw new AppUpdateException('app_update_artifact_integrity_failed', 503);
        }
        if ($artifact->size > AppUpdateArtifactVerifier::maxArtifactSize()) throw new AppUpdateException('app_update_artifact_too_large', 413);
        // Revalidate each new request so pause/revoke takes effect even through a cache.
        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'private, no-cache, must-revalidate', 'X-Content-Type-Options' => 'nosniff'], false);
        $response->setEtag($artifact->sha256);
        if ($response->isNotModified($request)) return $response;
        $range = (string) $request->header('Range', '');
        if ($range !== '' && (!$request->hasHeader('If-Range') || $request->header('If-Range') === $response->getEtag())) {
            $valid = preg_match('/\Abytes=(\d*)-(\d*)\z/D', $range, $m) && ($m[1] !== '' || $m[2] !== '');
            $size = $artifact->size;
            if ($valid) {
                if ($m[1] === '') {
                    $valid = (float) $m[2] > 0;
                    $start = max(0, $size - min($size, (int) $m[2]));
                    $end = $size - 1;
                } else {
                    $valid = (float) $m[1] < $size;
                    $start = (int) $m[1];
                    $end = $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2]);
                    $valid = $valid && $start <= $end;
                }
            }
            if (!$valid) return new Response('', 416, ['Content-Range' => 'bytes */'.$size, 'ETag' => $response->getEtag(), 'Cache-Control' => 'no-store']);
            $request->headers->set('Range', 'bytes='.$start.'-'.$end);
        }
        return $response->prepare($request);
    }

    public function recordEvent(array $input): bool
    {
        $this->fields($input, ['eventId', 'installationId', 'releaseId', 'event', 'versionCode', 'errorCode']);
        foreach (['eventId', 'installationId', 'releaseId'] as $key) $this->uuid($input[$key] ?? null);
        $this->integer($input['versionCode'] ?? null, 1, 2147483647);
        if (!in_array($input['event'] ?? null, ['downloaded', 'install_started', 'install_succeeded', 'install_failed', 'cancelled'], true)) throw new AppUpdateException('app_update_event_invalid');
        $error = $input['errorCode'] ?? null;
        if ($error !== null && (!is_string($error) || !preg_match('/\A[a-zA-Z0-9_.:-]{1,80}\z/D', $error))) throw new AppUpdateException('app_update_event_error_invalid');
        $release = $this->release($input['releaseId']);
        if ($release->version_code !== $input['versionCode']) throw new AppUpdateException('app_update_event_version_mismatch');
        $data = ['event_id' => $input['eventId'], 'installation_hash' => hash('sha256', $input['installationId']),
            'release_id' => $input['releaseId'], 'event' => $input['event'], 'version_code' => $input['versionCode'], 'error_code' => $error];
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = AppReleaseEvent::where('event_id', $data['event_id'])->first();
        if (!$existing) {
            try { AppReleaseEvent::create($data + ['payload_hash' => $hash, 'revision' => 1]); return true; }
            catch (UniqueConstraintViolationException) { $existing = AppReleaseEvent::where('event_id', $data['event_id'])->first(); }
        }
        if (!$existing || !hash_equals($existing->payload_hash, $hash)) throw new AppUpdateException('app_update_event_idempotency_conflict', 409);
        return true;
    }

    private function atomic(callable $operation)
    {
        return DB::transaction(function () use ($operation) {
            // A single write mutex works for SQLite and InnoDB; acquire before any state read.
            $locked = DB::table('app_release_state')->where('id', 1)->increment('revision');
            if ($locked !== 1) throw new AppUpdateException('app_update_state_missing', 503);
            return $operation();
        }, 3);
    }

    private function refreshManifests(): void
    {
        $state = AppReleaseState::findOrFail(1);
        $sequence = $state->sequence + 1;
        $now = now('UTC')->timestamp;
        $ttl = max(120, min(604800, (int) config('app_update.manifest_ttl_seconds', 86400)));
        $releases = AppRelease::with('artifacts')->whereNotNull('published_at')->orderByDesc('version_code')->get();
        foreach (['stable', 'preview'] as $channel) {
            $items = $releases->filter(fn ($r) => $channel === 'preview' || $r->channel === 'stable')
                ->map(fn ($release) => $this->serialize($release, false))->values()->all();
            $payload = ['schemaVersion' => 1, 'sequence' => $sequence, 'issuedAt' => $now, 'expiresAt' => $now + $ttl, 'releases' => $items];
            $bytes = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $envelope = $this->signatures->sign($bytes);
            AppReleaseManifest::updateOrCreate(['channel' => $channel], ['sequence' => $sequence, 'revision' => $sequence,
                'expires_at' => $now + $ttl, 'envelope_json' => json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        }
        $state->sequence = $sequence;
        $state->save();
    }

    private function release(string $id, ?int $revision = null): AppRelease
    {
        $this->uuid($id);
        $release = AppRelease::find($id);
        if (!$release) throw new AppUpdateException('app_update_release_not_found', 404);
        if ($revision !== null && $revision !== $release->revision) throw new AppUpdateException('app_update_revision_conflict', 409, ['actualRevision' => $release->revision]);
        return $release;
    }

    private function policy(array $input): array
    {
        $result = [];
        foreach (['notes' => 'notes', 'minSupportedVersionCode' => 'min_supported_version_code', 'forceUpdate' => 'force_update',
            'mandatoryAfter' => 'mandatory_after', 'rolloutPercent' => 'rollout_percent'] as $key => $column) {
            if (!array_key_exists($key, $input)) continue;
            if ($key === 'notes') $this->text($input[$key], 20000, true);
            elseif ($key === 'forceUpdate') $this->boolean($input[$key]);
            else $this->integer($input[$key], 0, $key === 'rolloutPercent' ? 100 : ($key === 'mandatoryAfter' ? 253402300799 : 2147483647));
            $result[$column] = $input[$key];
        }
        if (isset($input['versionCode'], $input['minSupportedVersionCode']) && $input['minSupportedVersionCode'] > $input['versionCode']) throw new AppUpdateException('app_update_min_supported_invalid');
        return $result;
    }

    private function expected(AppRelease $release, string $abi): array
    {
        return ['packageName' => $release->package_name, 'versionCode' => $release->version_code,
            'versionName' => $release->version_name, 'signerSha256' => (string) config('app_update.signer_sha256'), 'abi' => $abi];
    }

    private function verifyFile(string $path, array $expected): array
    {
        $actual = $this->verifier->verifyFile($path, $expected);
        clearstatcache(true, $path);
        $actual['sha256'] = hash_file('sha256', $path);
        $actual['size'] = filesize($path);
        return $this->verifier->validateMetadata($actual, $expected);
    }

    private function artifactPath(AppReleaseArtifact $artifact): string
    {
        if ($artifact->storage_path !== $artifact->id.'.apk') throw new AppUpdateException('app_update_artifact_path_invalid', 503);
        $root = $this->root();
        $path = $root.DIRECTORY_SEPARATOR.$artifact->storage_path;
        if (is_link($path) || (is_file($path) && dirname((string) realpath($path)) !== $root)) throw new AppUpdateException('app_update_artifact_path_invalid', 503);
        return $path;
    }

    private function root(): string
    {
        $configured = (string) config('app_update.artifact_root');
        if ($configured === '' || !is_dir($configured) || !is_writable($configured)) throw new AppUpdateException('app_update_storage_not_configured', 503);
        $root = realpath($configured);
        if (!$root) throw new AppUpdateException('app_update_storage_not_configured', 503);
        return $root;
    }

    private function artifactUrl(string $id): string
    {
        $base = rtrim((string) config('app_update.artifact_base_url'), '/');
        $parts = parse_url($base);
        $test = config('app_update.test_mode') === true && ($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost', '10.0.2.2'], true);
        if ((!$test && ($parts['scheme'] ?? '') !== 'https') || empty($parts['host']) || (isset($parts['user']) || isset($parts['pass']))
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $base)) throw new AppUpdateException('app_update_artifact_url_invalid', 503);
        return $base.'/'.$id;
    }

    private function fields(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed)) throw new AppUpdateException('app_update_unknown_fields');
    }

    private function integer($value, int $min, int $max): void
    {
        if (!is_int($value) || $value < $min || $value > $max) throw new AppUpdateException('app_update_integer_invalid');
    }

    private function boolean($value): void
    {
        if (!is_bool($value)) throw new AppUpdateException('app_update_boolean_invalid');
    }

    private function text($value, int $max, bool $empty = false): void
    {
        if (!is_string($value) || (!$empty && trim($value) === '') || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) throw new AppUpdateException('app_update_text_invalid');
    }

    private function uuid($value): void
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $value)) throw new AppUpdateException('app_update_uuid_invalid');
    }
}
