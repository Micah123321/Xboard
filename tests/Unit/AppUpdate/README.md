# App update local verification

Run from the Xboard repository, without Laravel application bootstrap:

    php vendor/phpunit/phpunit/phpunit --no-configuration --bootstrap vendor/autoload.php --do-not-cache-result tests/Unit/AppUpdate

The tests use temporary P-256 keys, synthetic APK metadata and in-memory SQLite. They never load .env, use accounts, contact a remote API or run production migrations. The checked-in aapt2 35.0.1 dump in Fixtures/aapt2-35.0.1-spkun-target-350.txt was captured from SPKUN-target-350.apk. Regression coverage accepts anchored sdkVersion/minSdkVersion lines (LF/CRLF), and rejects partial labels, duplicate metadata and package fields spanning lines.

For the optional actual-tool APK check (PowerShell), set the exact signed validation artifact:

    $env:APP_UPDATE_TEST_APK = 'E:/code/java/NekoBoxForAndroid/build/deliverables/app-update-validation/SPKUN-target-350.apk'
    php vendor/phpunit/phpunit/phpunit --no-configuration --bootstrap vendor/autoload.php --do-not-cache-result tests/Unit/AppUpdate

The actual-tool test expects package com.spkun.android, versionCode 350, versionName 1.7.1-update-test, x86_64, and the pinned APK signer. Override APP_UPDATE_TEST_JAVA, APP_UPDATE_TEST_APKSIGNER_JAR and APP_UPDATE_TEST_AAPT2 if installed elsewhere. Without APP_UPDATE_TEST_APK, only this optional integration test is skipped. This does not use a manifest private key or change the running HTTP fixture.

## Standalone HTTP fixture

Create a new isolated writable directory and set these environment variables for the PHP server process:

- APP_UPDATE_FIXTURE_DIR: absolute path of that directory; fixture.sqlite, artifacts and rate-limit cache live here.
- APP_UPDATE_MANIFEST_PRIVATE_KEY_PATH: existing manifest PEM path supplied by the main agent; no key copying required.
- APP_UPDATE_MANIFEST_PUBLIC_KEY_BASE64 and APP_UPDATE_MANIFEST_KEY_ID if using a temporary test key.
- APP_UPDATE_ARTIFACT_BASE_URL=http://10.0.2.2:18110/api/v1/guest/app/artifacts (emulator only).
- APP_UPDATE_JAVA, APP_UPDATE_APKSIGNER_JAR and APP_UPDATE_AAPT2: fixed trusted executable/JAR paths.

    php -d upload_max_filesize=256M -d post_max_size=257M -S 127.0.0.1:18110 tests/Fixtures/app-update-server.php

Only this fixture defines /api/v2/test-admin without authentication. Its endpoints and multipart uploads invoke the actual controllers and service. Production automatically discovers AppReleaseRoute and applies the existing secure prefix with admin+log. The fixture validates real APKs with Java apksigner.jar and aapt2; fixture fake verifier injection is confined to PHPUnit.

Admin releases include metrics with integer event counts for downloaded, install_started, install_succeeded, install_failed and cancelled, including zero counts. Counts use deduplicated client reports per release; they do not establish unique installations or proven install success. The public signed payload has no metrics or installation identity.

APK size defaults to 256 MiB (268435456 bytes), matching the Android protocol. Upload, verification/publish and download all enforce the smaller of APP_UPDATE_MAX_ARTIFACT_SIZE and the 256 MiB hard cap; a legacy 500 MiB environment setting cannot raise it. Lower limits are supported.

## Reviewed deployment checklist (not executed)

1. Include new AppRelease* models, AppUpdate* services, both new controllers, both new route classes, config/app_update.php and 2026_11_06_000001_create_app_update_tables.php in the backend release.
2. Provision a private artifact directory outside the web root, writable by PHP only. Configure APP_UPDATE_ARTIFACT_ROOT, HTTPS APP_UPDATE_ARTIFACT_BASE_URL, exact package/signer, manifest key ID/public SPKI and read-only private key path. Never put the private key in DB, source, API or logs.
3. Linux container: install Java runtime and Android build-tools, configure absolute APP_UPDATE_JAVA=/usr/bin/java, APP_UPDATE_APKSIGNER_JAR=/opt/android/build-tools/35.0.1/lib/apksigner.jar, APP_UPDATE_AAPT2=/opt/android/build-tools/35.0.1/aapt2, and make their native dependencies executable. Validate tool versions and a known APK before publishing. Missing tools fail closed.
4. Set PHP/proxy upload limits at least as high as APP_UPDATE_MAX_ARTIFACT_SIZE plus multipart overhead. Run the single new migration only after approved backup/change review; SQLite and MySQL use the same migration. Rebuild config/route caches using the normal release procedure.
5. Create draft, upload APK for each ABI, verify, publish using the returned revision; validate the raw signed feed and ETag plus 206/416/304 responses, then pause/revoke. This is a new domain and does not modify order/user tables.
6. Feed is no-store with ETag. Files use private no-cache/must-revalidate so pause/revoke applies to every new download. CDN/static offload must retain an application authorization gate and revalidation (for example Nginx internal X-Accel-Redirect after verified artifact lookup); do not expose the artifact directory or cache published files forever. Direct CDN offload is intentionally absent in this implementation.

Residual validation: real Linux tools, MySQL concurrent execution, proxy/CDN configuration and production publication require separate environment verification. Local fixture success is not production verification.
