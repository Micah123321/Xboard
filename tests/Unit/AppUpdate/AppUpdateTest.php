<?php

namespace Tests\Unit\AppUpdate;

require_once __DIR__.'/Environment.php';

use App\Models\AppRelease;
use App\Models\AppReleaseArtifact;
use App\Models\AppReleaseEvent;
use App\Models\AppReleaseManifest;
use App\Models\AppReleaseState;
use App\Services\AppUpdateArtifactVerifier;
use App\Services\AppUpdateException;
use App\Services\AppUpdateService;
use App\Services\AppUpdateSignatureService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

class AppUpdateTest extends TestCase
{
    private Environment $env;
    private AppUpdateService $service;
    private AppUpdateSignatureService $signer;
    private string $directory;
    private AppUpdateArtifactVerifier $verifier;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/app-update-test-'.Str::uuid();
        mkdir($this->directory, 0700);
        Carbon::setTestNow(Carbon::parse('2026-11-06T12:00:00Z'));
        $opensslConfig = $this->directory.'/openssl.cnf';
        file_put_contents($opensslConfig, "[req]\ndistinguished_name=dn\n[dn]\n");
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048, 'config' => $opensslConfig]);
        $errors = [];
        while ($error = openssl_error_string()) $errors[] = $error;
        self::assertNotFalse($key, implode('; ', $errors));
        self::assertTrue(openssl_pkey_export($key, $private, null, ['config' => $opensslConfig]));
        $pem = openssl_pkey_get_details($key)['key'];
        $public = preg_replace('/-----[^-]+-----|\s+/', '', $pem);
        $this->env = new Environment([
            'package_name' => 'com.spkun.android', 'signer_sha256' => str_repeat('a', 64),
            'key_id' => 'test-key', 'public_key_base64' => $public, 'private_key' => $private,
            'artifact_root' => $this->directory, 'artifact_base_url' => 'https://updates.example.test/api/v1/guest/app/artifacts',
            'max_artifact_size' => 1024, 'manifest_ttl_seconds' => 86400,
        ]);
        $this->verifier = new class extends AppUpdateArtifactVerifier {
            public function verifyFile(string $path, array $expected): array
            {
                $actual = $expected + ['minSdk' => 21, 'targetSdk' => 35, 'abis' => ['arm64-v8a']];
                $actual['sha256'] = hash_file('sha256', $path);
                $actual['size'] = filesize($path);
                return $this->validateMetadata($actual, $expected);
            }
        };
        $this->env->app->instance(AppUpdateArtifactVerifier::class, $this->verifier);
        $this->signer = new AppUpdateSignatureService();
        $this->service = new AppUpdateService($this->signer, $this->verifier);
        $this->env->app->instance(AppUpdateService::class, $this->service);
    }

    protected function tearDown(): void
    {
        $this->env->close();
        Carbon::setTestNow();
        foreach (glob($this->directory.'/*') as $file) unlink($file);
        rmdir($this->directory);
    }

    private function release(int $version = 2, string $channel = 'stable'): AppRelease
    {
        return $this->service->createRelease(['versionName' => '1.'.$version, 'versionCode' => $version,
            'channel' => $channel, 'notes' => 'release notes', 'minSupportedVersionCode' => 1,
            'mandatoryAfter' => 0, 'rolloutPercent' => 100]);
    }

    private function upload(AppRelease $release): AppRelease
    {
        $path = $this->directory.'/upload-'.$release->id;
        file_put_contents($path, 'synthetic-apk-fixture');
        return $this->service->uploadArtifact($release->id, $release->revision, new UploadedFile($path, 'fixture.apk', null, null, true), 'arm64-v8a');
    }

    private function published(int $version = 2, string $channel = 'stable'): AppRelease
    {
        $release = $this->upload($this->release($version, $channel));
        $release = $this->service->transition($release->id, $release->revision, 'verified');
        return $this->service->transition($release->id, $release->revision, 'published');
    }

    private function error(string $code, callable $operation, int $status = 422): void
    {
        try { $operation(); self::fail('Expected '.$code); }
        catch (AppUpdateException $e) { self::assertSame($code, $e->error()); self::assertSame($status, $e->status()); }
    }

    private function payload(string $channel = 'stable'): array
    {
        $feed = $this->service->publicFeed($channel);
        return $this->signer->verify(json_decode($feed['body'], true, 64, JSON_THROW_ON_ERROR));
    }

    public function test_migration_round_trip_and_strict_serialization(): void
    {
        $r = $this->published();
        $dto = $this->service->serialize($r);
        self::assertSame($r->id, $dto['id']);
        self::assertSame(4, $dto['revision']);
        self::assertIsInt($dto['createdAt']);
        $payload = $this->payload();
        self::assertSame(['schemaVersion', 'sequence', 'issuedAt', 'expiresAt', 'releases'], array_keys($payload));
        self::assertGreaterThan(0, $payload['sequence']);
        self::assertIsInt($payload['issuedAt']);
        self::assertSame(['id', 'packageName', 'versionName', 'versionCode', 'channel', 'notes', 'status', 'publishedAt',
            'minSupportedVersionCode', 'forceUpdate', 'mandatoryAfter', 'rolloutPercent', 'artifacts'], array_keys($payload['releases'][0]));
        self::assertSame(['id', 'abi', 'url', 'sha256', 'size', 'minSdk', 'targetSdk', 'signerSha256'], array_keys($payload['releases'][0]['artifacts'][0]));
        self::assertStringNotContainsString('PRIVATE KEY', json_encode($dto));
        (require dirname(__DIR__, 3).'/database/migrations/2026_11_06_000001_create_app_update_tables.php')->down();
        self::assertFalse($this->env->db->schema()->hasTable('app_releases'));
    }

    public function test_signature_exact_bytes_tamper_and_sequence(): void
    {
        $first = $this->payload();
        $this->published();
        $feed = json_decode($this->service->publicFeed()['body'], true);
        self::assertSame(['schemaVersion', 'keyId', 'payloadBase64', 'signatureBase64'], array_keys($feed));
        $latest = $this->signer->verify($feed, $first['sequence']);
        self::assertGreaterThan($first['sequence'], $latest['sequence']);
        $original = $feed;
        $feed['payloadBase64'] = base64_encode(base64_decode($feed['payloadBase64']).' ');
        $this->error('app_update_signature_invalid', fn () => $this->signer->verify($feed));
        $this->error('app_update_sequence_old', fn () => $this->signer->verify($original, $latest['sequence'] + 1), 409);
        Carbon::setTestNow(now('UTC')->addDays(2));
        $this->error('app_update_manifest_expired', fn () => $this->signer->verify($original));
    }

    public function test_failed_publish_and_policy_keep_old_feed_and_revision(): void
    {
        $published = $this->published();
        $old = $this->service->publicFeed()['body'];
        $candidate = $this->upload($this->release(3));
        $candidate = $this->service->transition($candidate->id, $candidate->revision, 'verified');
        $this->env->app['config']->set('app_update.private_key', null);
        $this->error('app_update_signing_not_configured', fn () => $this->service->transition($candidate->id, $candidate->revision, 'published'), 503);
        self::assertSame('verified', $candidate->fresh()->status);
        self::assertSame($candidate->revision, $candidate->fresh()->revision);
        self::assertSame($old, $this->service->publicFeed()['body']);
        $this->error('app_update_signing_not_configured', fn () => $this->service->updateRelease($published->id, $published->revision, ['rolloutPercent' => 0]), 503);
        self::assertSame(100, $published->fresh()->rollout_percent);
        self::assertSame($old, $this->service->publicFeed()['body']);
    }

    public function test_revision_conflicts_and_live_policy_resign(): void
    {
        $r = $this->published();
        $before = $this->payload()['sequence'];
        $r = $this->service->updateRelease($r->id, $r->revision, ['rolloutPercent' => 25, 'minSupportedVersionCode' => 2, 'forceUpdate' => true, 'mandatoryAfter' => 1700000000]);
        $this->error('app_update_revision_conflict', fn () => $this->service->transition($r->id, $r->revision - 1, 'paused'), 409);
        self::assertSame(25, $this->payload()['releases'][0]['rolloutPercent']);
        self::assertTrue($this->payload()['releases'][0]['forceUpdate']);
        self::assertGreaterThan($before, $this->payload()['sequence']);
        $r = $this->service->transition($r->id, $r->revision, 'paused');
        self::assertSame('paused', $this->payload()['releases'][0]['status']);
        $r = $this->service->transition($r->id, $r->revision, 'published');
        $r = $this->service->transition($r->id, $r->revision, 'revoked');
        self::assertSame('revoked', $this->payload()['releases'][0]['status']);
        $this->error('app_update_invalid_transition', fn () => $this->service->transition($r->id, $r->revision, 'published'), 409);
    }

    public function test_channel_filter_and_preview_includes_stable(): void
    {
        $this->published(2, 'stable');
        $this->published(3, 'preview');
        self::assertCount(1, $this->payload('stable')['releases']);
        self::assertCount(2, $this->payload('preview')['releases']);
        self::assertSame(3, $this->payload('preview')['releases'][0]['versionCode']);
    }

    public function test_artifact_immutable_and_published_upload_is_blocked(): void
    {
        $r = $this->published();
        $artifact = $r->artifacts->first();
        try { $artifact->url = 'https://evil.test/'; $artifact->save(); self::fail('Expected immutability'); }
        catch (\LogicException) { self::assertSame($r->artifacts->first()->getOriginal('url'), $artifact->fresh()->url); }
        $this->error('app_update_release_is_immutable', fn () => $this->upload($r), 409);
    }

    public function test_real_verifier_defaults_reject_missing_tools_and_metadata_mismatches(): void
    {
        $path = $this->directory.'/fixture.apk';
        file_put_contents($path, 'apk');
        $real = new AppUpdateArtifactVerifier();
        $this->error('app_update_apk_tools_not_configured', fn () => $real->verifyFile($path, []), 503);
        $expected = ['packageName' => 'com.spkun.android', 'versionCode' => 2, 'versionName' => '1.2', 'signerSha256' => str_repeat('a', 64), 'abi' => 'arm64-v8a'];
        $actual = $expected + ['size' => 3, 'sha256' => hash_file('sha256', $path), 'minSdk' => 21, 'targetSdk' => 35, 'abis' => ['arm64-v8a']];
        foreach (['packageName', 'versionCode', 'versionName', 'signerSha256'] as $field) {
            $bad = $actual; $bad[$field] = 'wrong';
            $this->error('app_update_apk_'.$field.'_mismatch', fn () => $real->validateMetadata($bad, $expected));
        }
        $bad = $actual; $bad['abis'] = ['x86'];
        $this->error('app_update_apk_abi_mismatch', fn () => $real->validateMetadata($bad, $expected));
        $this->error('app_update_apk_abi_mismatch', fn () => $real->validateMetadata($actual, array_replace($expected, ['abi' => 'universal'])));
        $bad = $actual; $bad['minSdk'] = 0;
        $this->error('app_update_apk_metadata_invalid', fn () => $real->validateMetadata($bad, $expected));
    }

    public function test_changed_artifact_bytes_fail_verify_and_download(): void
    {
        $r = $this->upload($this->release());
        $artifact = $r->artifacts->first();
        file_put_contents($this->directory.'/'.$artifact->storage_path, 'tampered');
        $this->error('app_update_apk_sha256_mismatch', fn () => $this->service->transition($r->id, $r->revision, 'verified'));
        self::assertSame('draft', $r->fresh()->status);
        self::assertSame(0, AppReleaseManifest::count());
    }

    public function test_raw_feed_http_etag_and_no_auth(): void
    {
        $this->published();
        $response = $this->env->dispatch(Request::create('/api/v1/guest/app/update', 'GET'));
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        self::assertArrayNotHasKey('data', $body);
        self::assertSame(1, $body['schemaVersion']);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $cached = $this->env->dispatch(Request::create('/api/v1/guest/app/update', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $response->getEtag()]));
        self::assertSame(304, $cached->getStatusCode());
    }

    private function download(AppRelease $r, array $headers = [])
    {
        return $this->env->dispatch(Request::create('/api/v1/guest/app/artifacts/'.$r->artifacts->first()->id, 'GET', [], [], [], $headers));
    }

    public function test_range_etag_suffix_if_range_and_revoke(): void
    {
        $r = $this->published();
        $full = $this->download($r);
        self::assertSame(200, $full->getStatusCode());
        $partial = $this->download($r, ['HTTP_RANGE' => 'bytes=2-5']);
        self::assertSame(206, $partial->getStatusCode());
        self::assertSame('bytes 2-5/21', $partial->headers->get('Content-Range'));
        ob_start(); $partial->sendContent(); $bytes = ob_get_clean();
        self::assertSame('nthe', $bytes);
        $suffix = $this->download($r, ['HTTP_RANGE' => 'bytes=-3']);
        self::assertSame(206, $suffix->getStatusCode());
        self::assertSame('bytes 18-20/21', $suffix->headers->get('Content-Range'));
        self::assertSame(200, $this->download($r, ['HTTP_RANGE' => 'bytes=2-5', 'HTTP_IF_RANGE' => '"old"'])->getStatusCode());
        foreach (['bytes=999-', 'bytes=-0', 'bytes=5-1', 'bytes=1-2,4-5', 'nonsense'] as $range) {
            self::assertSame(416, $this->download($r, ['HTTP_RANGE' => $range])->getStatusCode());
        }
        self::assertSame(304, $this->download($r, ['HTTP_IF_NONE_MATCH' => $full->getEtag()])->getStatusCode());
        $this->service->transition($r->id, $r->revision, 'paused');
        self::assertSame(404, $this->download($r, ['HTTP_IF_NONE_MATCH' => $full->getEtag()])->getStatusCode());
    }

    public function test_event_deduplication_conflict_no_account_and_rate_limit(): void
    {
        $r = $this->published();
        $data = ['eventId' => (string) Str::uuid(), 'installationId' => (string) Str::uuid(), 'releaseId' => $r->id,
            'event' => 'downloaded', 'versionCode' => 2];
        self::assertTrue($this->service->recordEvent($data));
        self::assertTrue($this->service->recordEvent($data));
        self::assertSame(1, AppReleaseEvent::count());
        $changed = $data; $changed['event'] = 'cancelled';
        $this->error('app_update_event_idempotency_conflict', fn () => $this->service->recordEvent($changed), 409);
        $this->error('app_update_unknown_fields', fn () => $this->service->recordEvent($data + ['account' => 'personal']));
        self::assertArrayNotHasKey('installation_id', AppReleaseEvent::first()->getAttributes());
        for ($n = 0; $n < 30; $n++) {
            $request = Request::create('/api/v1/guest/app/update/events', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'], json_encode($data));
            self::assertSame(200, $this->env->dispatch($request)->getStatusCode());
        }
        $this->expectException(\Illuminate\Http\Exceptions\ThrottleRequestsException::class);
        $this->env->dispatch($request);
    }

    public function test_admin_http_contract_and_revision_conflict(): void
    {
        $r = $this->published();
        $response = $this->env->dispatch(Request::create('/api/v2/test-admin/app/releases', 'GET'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($r->id, json_decode($response->getContent(), true)['data']['items'][0]['id']);
        $response = $this->env->dispatch(Request::create('/api/v2/test-admin/app/releases/'.$r->id.'/pause', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"revision":1}'));
        self::assertSame(409, $response->getStatusCode());
    }


    public function test_mysql_migration_compiles_without_database_connection(): void
    {
        $this->env->db->addConnection(['driver' => 'mysql', 'database' => 'fixture', 'prefix' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'], 'migration_mysql');
        $manager = $this->env->db->getDatabaseManager();
        $manager->setDefaultConnection('migration_mysql');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('db.schema');
        try {
            $queries = $manager->connection()->pretend(function (): void {
                (require dirname(__DIR__, 3).'/database/migrations/2026_11_06_000001_create_app_update_tables.php')->up();
            });
            $sql = implode("\n", array_column($queries, 'query'));
            self::assertStringContainsString('create table app_releases', str_replace(chr(96), '', $sql));
            self::assertStringContainsString('app_release_artifacts', $sql);
            self::assertStringContainsString('app_release_events', $sql);
            self::assertStringContainsString('app_release_state', $sql);
        } finally {
            $manager->setDefaultConnection('default');
            \Illuminate\Support\Facades\Facade::clearResolvedInstance('db.schema');
        }
    }

    public function test_failed_pause_revoke_and_second_signature_are_atomic(): void
    {
        $r = $this->published();
        $old = $this->service->publicFeed()['body'];
        $sequence = AppReleaseState::find(1)->sequence;
        $failing = new class extends AppUpdateSignatureService {
            private int $calls = 0;
            public function sign(string $payloadBytes): array
            {
                if (++$this->calls === 2) throw new AppUpdateException('test_second_signature_failed', 503);
                return parent::sign($payloadBytes);
            }
        };
        $service = new AppUpdateService($failing, $this->verifier);
        $this->error('test_second_signature_failed', fn () => $service->transition($r->id, $r->revision, 'paused'), 503);
        self::assertSame('published', $r->fresh()->status);
        self::assertSame($r->revision, $r->fresh()->revision);
        self::assertSame($sequence, AppReleaseState::find(1)->sequence);
        self::assertSame($old, $this->service->publicFeed()['body']);
        $this->env->app['config']->set('app_update.private_key', null);
        $this->error('app_update_signing_not_configured', fn () => $this->service->transition($r->id, $r->revision, 'revoked'), 503);
        self::assertSame('published', $r->fresh()->status);
    }

    public function test_http_multipart_upload_uses_actual_service_and_returns_release(): void
    {
        $r = $this->release();
        $path = $this->directory.'/multipart.apk';
        file_put_contents($path, 'fixture');
        $request = Request::create('/api/v2/test-admin/app/releases/'.$r->id.'/artifacts', 'POST',
            ['revision' => '1', 'abi' => 'arm64-v8a'], [], ['file' => new UploadedFile($path, 'fixture.apk', null, null, true)]);
        $response = $this->env->dispatch($request);
        self::assertSame(200, $response->getStatusCode());
        $dto = json_decode($response->getContent(), true)['data'];
        self::assertSame($r->id, $dto['id']);
        self::assertSame(2, $dto['revision']);
        self::assertSame(hash_file('sha256', $path), $dto['artifacts'][0]['sha256']);
        self::assertArrayNotHasKey('storage_path', $dto['artifacts'][0]);
    }

    public function test_size_storage_and_non_p256_key_fail_closed(): void
    {
        $r = $this->release();
        $path = $this->directory.'/oversized.apk';
        file_put_contents($path, str_repeat('x', 1025));
        $this->error('app_update_artifact_size_invalid', fn () => $this->service->uploadArtifact($r->id, 1,
            new UploadedFile($path, 'oversized.apk', null, null, true), 'arm64-v8a'));
        self::assertSame(0, AppReleaseArtifact::count());
        self::assertSame(1, $r->fresh()->revision);
        $this->env->app['config']->set('app_update.artifact_root', null);
        $this->error('app_update_storage_not_configured', fn () => $this->upload($r), 503);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1',
            'private_key_bits' => 2048, 'config' => $this->directory.'/openssl.cnf']);
        openssl_pkey_export($key, $private, null, ['config' => $this->directory.'/openssl.cnf']);
        $this->env->app['config']->set('app_update.private_key', $private);
        $this->error('app_update_key_must_be_p256', fn () => $this->signer->sign('{}'), 503);
    }

    public function test_download_integrity_and_second_prepare_preserve_range(): void
    {
        $r = $this->published();
        $request = Request::create('/api/v1/guest/app/artifacts/'.$r->artifacts->first()->id, 'GET', [], [], [], ['HTTP_RANGE' => 'bytes=-3']);
        $response = $this->env->dispatch($request);
        $response->prepare($request);
        self::assertSame('bytes 18-20/21', $response->headers->get('Content-Range'));
        ob_start(); $response->sendContent(); self::assertSame('ure', ob_get_clean());
        file_put_contents($this->directory.'/'.$r->artifacts->first()->storage_path, str_repeat('x', 21));
        self::assertSame(503, $this->download($r)->getStatusCode());
    }

    public function test_create_rejects_minimum_above_release_before_any_write(): void
    {
        $input = ['versionName' => '1.2', 'versionCode' => 2, 'channel' => 'stable', 'minSupportedVersionCode' => 3];
        $stateRevision = AppReleaseState::find(1)->revision;
        $this->error('app_update_min_supported_invalid', fn () => $this->service->createRelease($input));
        $request = Request::create('/api/v2/test-admin/app/releases', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($input));
        $response = $this->env->dispatch($request);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('app_update_min_supported_invalid', json_decode($response->getContent(), true)['message']);
        self::assertSame(0, AppRelease::count());
        self::assertSame(0, AppReleaseManifest::count());
        self::assertSame($stateRevision, AppReleaseState::find(1)->revision);
        $equal = $this->service->createRelease(array_replace($input, ['minSupportedVersionCode' => 2]));
        self::assertSame(2, $equal->min_supported_version_code);
        unset($input['minSupportedVersionCode']);
        $default = $this->service->createRelease(array_replace($input, ['versionCode' => 3]));
        self::assertSame(0, $default->min_supported_version_code);
    }

    public function test_verified_release_accepts_second_abi_and_requires_reverification(): void
    {
        $this->published();
        $oldFeed = $this->service->publicFeed()['body'];
        $r = $this->upload($this->release(3));
        $r = $this->service->transition($r->id, $r->revision, 'verified');
        $r->verification_error = 'earlier_fixture_error';
        $r->save();
        $original = $r->artifacts->first()->getAttributes();
        $oldRevision = $r->revision;
        $verifier = new class extends AppUpdateArtifactVerifier {
            public function verifyFile(string $path, array $expected): array
            {
                return $this->validateMetadata($expected + ['minSdk' => 21, 'targetSdk' => 35,
                    'abis' => [$expected['abi']], 'sha256' => hash_file('sha256', $path), 'size' => filesize($path)], $expected);
            }
        };
        $service = new AppUpdateService($this->signer, $verifier);
        $path = $this->directory.'/second-abi.apk';
        file_put_contents($path, 'synthetic-x86_64-fixture');
        $r = $service->uploadArtifact($r->id, $oldRevision, new UploadedFile($path, 'second.apk', null, null, true), 'x86_64');
        self::assertSame('draft', $r->status);
        self::assertSame($oldRevision + 1, $r->revision);
        self::assertNull($r->verification_error);
        self::assertCount(2, $r->artifacts);
        self::assertSame($original, AppReleaseArtifact::find($original['id'])->getAttributes());
        self::assertSame($oldFeed, $this->service->publicFeed()['body']);
        $this->error('app_update_invalid_transition', fn () => $service->transition($r->id, $r->revision, 'published'), 409);
        $this->error('app_update_revision_conflict', fn () => $service->transition($r->id, $oldRevision, 'verified'), 409);
        $r = $service->transition($r->id, $r->revision, 'verified');
        $r = $service->transition($r->id, $r->revision, 'published');
        self::assertSame('published', $r->status);
        self::assertCount(2, $this->payload()['releases'][0]['artifacts']);
    }

    public function test_failed_verified_upload_preserves_status_revision_artifacts_and_live_feed(): void
    {
        $this->published();
        $oldFeed = $this->service->publicFeed()['body'];
        $r = $this->upload($this->release(3));
        $r = $this->service->transition($r->id, $r->revision, 'verified');
        $path = $this->directory.'/wrong-abi.apk';
        file_put_contents($path, 'arm64-fixture');
        $files = glob($this->directory.'/*.apk');
        $revision = $r->revision;
        $this->error('app_update_apk_abi_mismatch', fn () => $this->service->uploadArtifact($r->id, $revision,
            new UploadedFile($path, 'wrong.apk', null, null, true), 'x86_64'));
        self::assertSame('verified', $r->fresh()->status);
        self::assertSame($revision, $r->fresh()->revision);
        self::assertSame(1, $r->artifacts()->count());
        self::assertSame($files, glob($this->directory.'/*.apk'));
        self::assertSame($oldFeed, $this->service->publicFeed()['body']);
        $this->error('app_update_artifact_abi_exists', fn () => $this->upload($r), 409);
        self::assertSame('verified', $r->fresh()->status);
        self::assertSame($revision, $r->fresh()->revision);
    }

    public function test_published_paused_and_revoked_releases_block_artifact_upload(): void
    {
        $r = $this->published();
        foreach (['published', 'paused', 'revoked'] as $status) {
            if ($r->status !== $status) $r = $this->service->transition($r->id, $r->revision, $status);
            $revision = $r->revision;
            $oldFeed = $this->service->publicFeed()['body'];
            $this->error('app_update_release_is_immutable', fn () => $this->upload($r), 409);
            self::assertSame($status, $r->fresh()->status);
            self::assertSame($revision, $r->fresh()->revision);
            self::assertSame(1, $r->artifacts()->count());
            self::assertSame($oldFeed, $this->service->publicFeed()['body']);
        }
    }

    public function test_admin_metrics_count_deduplicated_events_without_changing_public_feed(): void
    {
        $r = $this->published();
        $other = $this->release(3);
        $oldFeed = $this->service->publicFeed()['body'];
        $oldSequence = AppReleaseState::find(1)->sequence;
        $revision = $r->revision;
        $counts = ['downloaded' => 2, 'install_started' => 1, 'install_succeeded' => 1, 'install_failed' => 1, 'cancelled' => 1];
        foreach ($counts as $event => $count) {
            for ($n = 0; $n < $count; $n++) {
                $input = ['eventId' => (string) Str::uuid(), 'installationId' => (string) Str::uuid(),
                    'releaseId' => $r->id, 'versionCode' => $r->version_code, 'event' => $event];
                $request = Request::create('/api/v1/guest/app/update/events', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($input));
                self::assertSame(200, $this->env->dispatch($request)->getStatusCode());
                self::assertSame(200, $this->env->dispatch($request)->getStatusCode());
            }
        }
        $response = $this->env->dispatch(Request::create('/api/v2/test-admin/app/releases', 'GET'));
        self::assertSame(200, $response->getStatusCode());
        $items = array_column(json_decode($response->getContent(), true)['data']['items'], null, 'id');
        self::assertSame($counts, $items[$r->id]['metrics']);
        self::assertSame(array_fill_keys(array_keys($counts), 0), $items[$other->id]['metrics']);
        self::assertSame($counts, $this->service->serialize($r)['metrics']);
        self::assertSame(array_sum($counts), AppReleaseEvent::count());
        self::assertSame($revision, $r->fresh()->revision);
        self::assertSame($oldSequence, AppReleaseState::find(1)->sequence);
        self::assertSame($oldFeed, $this->service->publicFeed()['body']);
        self::assertStringNotContainsString('installation', json_encode($items));
        self::assertStringNotContainsString('eventId', json_encode($items));
        foreach (['stable', 'preview'] as $channel) {
            $response = $this->env->dispatch(Request::create('/api/v1/guest/app/update?channel='.$channel, 'GET'));
            self::assertSame(200, $response->getStatusCode());
            $payload = $this->signer->verify(json_decode($response->getContent(), true));
            self::assertArrayNotHasKey('metrics', $payload['releases'][0]);
        }
        $connection = $this->env->db->getConnection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        self::assertArrayNotHasKey('metrics', $this->service->serialize($r, false));
        self::assertSame([], array_filter($connection->getQueryLog(), fn ($query) => str_contains($query['query'], 'app_release_events')));
        $connection->disableQueryLog();
    }

    public function test_artifact_size_limit_defaults_to_android_cap_and_honors_lower_config(): void
    {
        $config = $this->env->app['config'];
        $config->set('app_update', array_diff_key($config->get('app_update'), ['max_artifact_size' => true]));
        self::assertSame(268435456, AppUpdateArtifactVerifier::maxArtifactSize());
        $r = $this->release();
        $expected = ['packageName' => 'com.spkun.android', 'versionCode' => $r->version_code, 'versionName' => $r->version_name,
            'signerSha256' => str_repeat('a', 64), 'abi' => 'arm64-v8a'];
        $actual = $expected + ['size' => 268435456, 'sha256' => str_repeat('b', 64), 'minSdk' => 21, 'targetSdk' => 35, 'abis' => ['arm64-v8a']];
        self::assertSame(268435456, $this->verifier->validateMetadata($actual, $expected)['size']);
        $actual['size']++;
        $config->set('app_update.max_artifact_size', 524288000);
        self::assertSame(268435456, AppUpdateArtifactVerifier::maxArtifactSize());
        $this->error('app_update_apk_metadata_invalid', fn () => $this->verifier->validateMetadata($actual, $expected));
        $config->set('app_update.max_artifact_size', 20);
        self::assertSame(20, AppUpdateArtifactVerifier::maxArtifactSize());
        $this->error('app_update_artifact_size_invalid', fn () => $this->upload($r));
        self::assertSame(0, AppReleaseArtifact::count());
        $config->set('app_update.max_artifact_size', 21);
        $r = $this->upload($r);
        self::assertSame(21, $r->artifacts->first()->size);
        $r = $this->service->transition($r->id, $r->revision, 'verified');
        $r = $this->service->transition($r->id, $r->revision, 'published');
        self::assertSame(21, $this->payload()['releases'][0]['artifacts'][0]['size']);
    }

    public function test_smaller_limit_blocks_publish_atomically_without_changing_live_feed(): void
    {
        $published = $this->published();
        $oldFeed = $this->service->publicFeed()['body'];
        $sequence = AppReleaseState::find(1)->sequence;
        $candidate = $this->upload($this->release(3));
        $candidate = $this->service->transition($candidate->id, $candidate->revision, 'verified');
        $revision = $candidate->revision;
        $this->env->app['config']->set('app_update.max_artifact_size', 20);
        $this->error('app_update_apk_metadata_invalid', fn () => $this->service->transition($candidate->id, $revision, 'published'));
        self::assertSame('verified', $candidate->fresh()->status);
        self::assertSame($revision, $candidate->fresh()->revision);
        self::assertNull($candidate->fresh()->published_at);
        self::assertSame($sequence, AppReleaseState::find(1)->sequence);
        self::assertSame($oldFeed, $this->service->publicFeed()['body']);
        self::assertSame(413, $this->download($published)->getStatusCode());
    }

    public function test_artifact_controller_uses_sendfile_for_full_or_eof_and_streams_bounded_ranges(): void
    {
        $r = $this->published();
        $artifact = $r->artifacts->first();
        $body = 'synthetic-apk-fixture';
        foreach ([null, 'bytes=0-15', 'bytes=2-5', 'bytes=-3', 'bytes=-999', 'bytes=18-', 'bytes=0-20', 'bytes=2-20', 'bytes=2-999', 'bytes=20-20', 'bytes=0-0', 'bytes=1-19'] as $range) {
            $headers = $range === null ? [] : ['HTTP_RANGE' => $range];
            $request = Request::create('/api/v1/guest/app/artifacts/'.$artifact->id, 'GET', [], [], [], $headers);
            $outerRequest = clone $request;
            $expected = $this->service->artifactResponse($artifact->id, clone $request);
            ob_start();
            try { $response = $this->env->dispatch($request); $initialOutput = ob_get_contents(); }
            finally { ob_end_clean(); }
            self::assertSame('', $initialOutput);
            $bounded = in_array($range, ['bytes=0-15', 'bytes=2-5', 'bytes=0-0', 'bytes=1-19'], true);
            $type = $bounded ? \Symfony\Component\HttpFoundation\StreamedResponse::class : \Symfony\Component\HttpFoundation\BinaryFileResponse::class;
            self::assertInstanceOf($type, $response);
            if (!$bounded) self::assertNotInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
            // The native file response receives the service-normalized request in Laravel.
            $prepareRequest = $bounded ? $outerRequest : $request;
            $response->prepare($prepareRequest);
            $response->prepare($prepareRequest);
            self::assertSame($expected->getStatusCode(), $response->getStatusCode());
            foreach (['ETag', 'Content-Length', 'Content-Range', 'Cache-Control', 'Content-Type', 'Accept-Ranges', 'X-Content-Type-Options'] as $header) {
                self::assertSame($expected->headers->get($header), $response->headers->get($header), $header);
            }
            $wanted = match ($range) {
                'bytes=0-15' => substr($body, 0, 16), 'bytes=2-5' => substr($body, 2, 4),
                'bytes=-3', 'bytes=18-' => substr($body, -3), 'bytes=2-20', 'bytes=2-999' => substr($body, 2),
                'bytes=20-20' => substr($body, -1), 'bytes=0-0' => substr($body, 0, 1),
                'bytes=1-19' => substr($body, 1, 19), default => $body,
            };
            ob_start();
            try { $response->sendContent(); $actual = ob_get_contents(); }
            finally { ob_end_clean(); }
            self::assertSame($wanted, $actual);
            self::assertSame(strlen($wanted), (int) $response->headers->get('Content-Length'));
            self::assertStringNotContainsString($this->directory, json_encode($response->headers->all()));
        }
    }

    public function test_artifact_controller_keeps_invalid_and_conditional_responses_empty(): void
    {
        $r = $this->published();
        $etag = $this->download($r)->getEtag();
        foreach (['bytes=999-', 'bytes=-0', 'bytes=5-1', 'bytes=1-2,4-5', 'nonsense', null] as $range) {
            $headers = $range === null ? ['HTTP_IF_NONE_MATCH' => $etag] : ['HTTP_RANGE' => $range];
            $request = Request::create('/api/v1/guest/app/artifacts/'.$r->artifacts->first()->id, 'GET', [], [], [], $headers);
            $response = $this->env->dispatch($request);
            self::assertNotInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
            self::assertNotInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
            $response->prepare($request);
            self::assertSame($range === null ? 304 : 416, $response->getStatusCode());
            self::assertSame($etag, $response->getEtag());
            self::assertSame($range === null ? null : 'bytes */21', $response->headers->get('Content-Range'));
            self::assertStringContainsString($range === null ? 'no-cache' : 'no-store', $response->headers->get('Cache-Control'));
            ob_start();
            try { $response->sendContent(); $actual = ob_get_contents(); }
            finally { ob_end_clean(); }
            self::assertSame('', $actual);
        }
    }

    public function test_artifact_controller_if_range_uses_sendfile_unless_partial_is_bounded(): void
    {
        $r = $this->published();
        $etag = $this->download($r)->getEtag();
        foreach (['bytes=0-15', 'bytes=2-', 'bytes=-3'] as $range) foreach ([$etag, '"old-artifact"'] as $ifRange) {
            $request = Request::create('/api/v1/guest/app/artifacts/'.$r->artifacts->first()->id, 'GET', [], [], [],
                ['HTTP_RANGE' => $range, 'HTTP_IF_RANGE' => $ifRange]);
            $response = $this->env->dispatch($request);
            $partial = $ifRange === $etag;
            $bounded = $partial && $range === 'bytes=0-15';
            self::assertInstanceOf($bounded ? \Symfony\Component\HttpFoundation\StreamedResponse::class : \Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
            $response->prepare($request);
            $expectedRange = match ($range) { 'bytes=0-15' => 'bytes 0-15/21', 'bytes=2-' => 'bytes 2-20/21', default => 'bytes 18-20/21' };
            $expectedBody = match ($range) { 'bytes=0-15' => substr('synthetic-apk-fixture', 0, 16), 'bytes=2-' => substr('synthetic-apk-fixture', 2), default => substr('synthetic-apk-fixture', -3) };
            self::assertSame($partial ? 206 : 200, $response->getStatusCode());
            self::assertSame($partial ? $expectedRange : null, $response->headers->get('Content-Range'));
            self::assertSame($etag, $response->getEtag());
            ob_start();
            try { $response->sendContent(); $actual = ob_get_contents(); }
            finally { ob_end_clean(); }
            self::assertSame($partial ? $expectedBody : 'synthetic-apk-fixture', $actual);
            self::assertSame($partial ? strlen($expectedBody) : 21, (int) $response->headers->get('Content-Length'));
        }
    }

    public function test_artifact_controller_head_returns_headers_without_file_body(): void
    {
        $r = $this->published();
        $request = Request::create('/api/v1/guest/app/artifacts/'.$r->artifacts->first()->id, 'HEAD');
        $response = $this->env->dispatch($request);
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\StreamedResponse::class, $response);
        self::assertNotInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);
        $response->prepare($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('21', $response->headers->get('Content-Length'));
        ob_start();
        try { $response->sendContent(); $actual = ob_get_contents(); }
        finally { ob_end_clean(); }
        self::assertSame('', $actual);
    }

    public function test_expired_feed_refreshes_with_higher_sequence(): void
    {
        $first = $this->payload();
        Carbon::setTestNow(now('UTC')->addDays(2));
        $second = $this->payload();
        self::assertGreaterThan($first['sequence'], $second['sequence']);
    }
}
