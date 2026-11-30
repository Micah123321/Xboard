<?php

namespace Tests\Unit\AppUpdate;

use App\Services\AppUpdateArtifactVerifier;
use App\Services\AppUpdateException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

class AppUpdateArtifactVerifierTest extends TestCase
{
    private Container $previous;
    private AppUpdateArtifactVerifier $verifier;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository(['app_update' => [
            'max_artifact_size' => 268435456, 'tool_timeout_seconds' => 120,
            'java' => getenv('APP_UPDATE_TEST_JAVA') ?: 'H:/hack/reverse/jdk21/bin/java.exe',
            'apksigner_jar' => getenv('APP_UPDATE_TEST_APKSIGNER_JAR') ?: 'H:/hack/android/Sdk/build-tools/35.0.1/lib/apksigner.jar',
            'aapt2' => getenv('APP_UPDATE_TEST_AAPT2') ?: 'H:/hack/android/Sdk/build-tools/35.0.1/aapt2.exe',
        ]]));
        $this->verifier = new class extends AppUpdateArtifactVerifier {
            public function parse(string $dump): array { return $this->parseBadging($dump); }
        };
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    private function dump(): string
    {
        return file_get_contents(__DIR__.'/Fixtures/aapt2-35.0.1-spkun-target-350.txt');
    }

    public function test_actual_aapt2_35_dump_with_min_sdk_label(): void
    {
        $actual = $this->verifier->parse($this->dump());
        self::assertSame(['packageName' => 'com.spkun.android', 'versionCode' => 350,
            'versionName' => '1.7.1-update-test', 'minSdk' => 21, 'targetSdk' => 35, 'abis' => ['x86_64']], $actual);
    }

    public function test_legacy_sdk_label_and_both_line_endings(): void
    {
        foreach (["\n", "\r\n"] as $newline) {
            $dump = str_replace('minSdkVersion:', 'sdkVersion:', $this->dump());
            $dump = str_replace("\n", $newline, str_replace("\r\n", "\n", $dump));
            self::assertSame(21, $this->verifier->parse($dump)['minSdk']);
        }
    }

    public function test_sdk_labels_must_start_the_line_and_match_whole_field(): void
    {
        foreach (['notminSdkVersion:', "application-label:'minSdkVersion:", ' minSdkVersion:', 'minSdkVersion:invalid'] as $label) {
            $this->assertInvalid(str_replace('minSdkVersion:', $label, $this->dump()));
        }
        $this->assertInvalid(str_replace('targetSdkVersion:', 'nottargetSdkVersion:', $this->dump()));
    }

    public function test_package_fields_cannot_cross_lines_or_start_inside_another_field(): void
    {
        foreach ([
            str_replace(" versionCode='350'", "\nversionCode='350'", $this->dump()),
            str_replace("versionName='1.7.1-update-test'", "versionName='1.7.1\n-update-test'", $this->dump()),
            str_replace("name='com.spkun.android'", "name='com.spkun\n.android'", $this->dump()),
            'application-label:'.$this->dump(),
        ] as $dump) $this->assertInvalid($dump);
    }

    public function test_ambiguous_sdk_labels_and_duplicate_package_are_rejected(): void
    {
        $this->assertInvalid($this->dump()."sdkVersion:'21'\n");
        $this->assertInvalid($this->dump()."package: name='com.spkun.android' versionCode='350' versionName='1.7.1-update-test'\n");
    }

    public function test_real_signed_target_apk_with_configured_tools(): void
    {
        $path = getenv('APP_UPDATE_TEST_APK');
        if (!$path) self::markTestSkipped('Set APP_UPDATE_TEST_APK to the signed SPKUN-target-350.apk to run actual tools.');
        self::assertFileExists($path);
        self::assertTrue($this->verifier->configured());
        $actual = $this->verifier->verifyFile($path, [
            'packageName' => 'com.spkun.android', 'versionCode' => 350, 'versionName' => '1.7.1-update-test', 'abi' => 'x86_64',
            'signerSha256' => '66f597dd5da8973ffee4636e20ec6e1e7eb3170b83edbab436a1a62e5f716e35',
        ]);
        self::assertSame(21, $actual['minSdk']);
        self::assertSame(35, $actual['targetSdk']);
        self::assertSame(['x86_64'], $actual['abis']);
        self::assertSame(hash_file('sha256', $path), $actual['sha256']);
        self::assertSame(filesize($path), $actual['size']);
    }

    private function assertInvalid(string $dump): void
    {
        try { $this->verifier->parse($dump); self::fail('Expected invalid APK metadata'); }
        catch (AppUpdateException $e) { self::assertSame('app_update_apk_metadata_missing', $e->error()); }
    }
}
