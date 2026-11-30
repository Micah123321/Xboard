<?php

return [
    'package_name' => env('APP_UPDATE_PACKAGE_NAME', 'com.spkun.android'),
    'signer_sha256' => env('APP_UPDATE_SIGNER_SHA256', '66f597dd5da8973ffee4636e20ec6e1e7eb3170b83edbab436a1a62e5f716e35'),
    'key_id' => env('APP_UPDATE_MANIFEST_KEY_ID', 'spkun-update-20261106'),
    // X509/SPKI DER, not a PEM string or an APK signing certificate.
    'public_key_base64' => env('APP_UPDATE_MANIFEST_PUBLIC_KEY_BASE64', 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEB7KufPZj5mMD7q+JLj9qBtHQYW/f0NfJ+xY2/M6REP1z69qS6tvKM9nBYza214rjDlbnT2ZTOMNFEvGXI3Gz5A=='),
    'private_key_path' => env('APP_UPDATE_MANIFEST_PRIVATE_KEY_PATH'),
    'private_key' => null,
    'manifest_ttl_seconds' => (int) env('APP_UPDATE_MANIFEST_TTL_SECONDS', 86400),
    'artifact_root' => env('APP_UPDATE_ARTIFACT_ROOT'),
    'artifact_base_url' => env('APP_UPDATE_ARTIFACT_BASE_URL', 'https://www2.spkun.com/api/v1/guest/app/artifacts'),
    'max_artifact_size' => (int) env('APP_UPDATE_MAX_ARTIFACT_SIZE', 268435456),
    'java' => env('APP_UPDATE_JAVA'),
    'apksigner_jar' => env('APP_UPDATE_APKSIGNER_JAR'),
    'aapt2' => env('APP_UPDATE_AAPT2'),
    'tool_timeout_seconds' => 120,
    'event_rate_limit' => 30,
    'test_mode' => false,
];
