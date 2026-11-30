<?php

// Standalone local fixture: never boot Laravel or load a repository .env file.
require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/Unit/AppUpdate/Environment.php';

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Tests\Unit\AppUpdate\Environment;

try {
    $directory = getenv('APP_UPDATE_FIXTURE_DIR');
    if (!$directory || !is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Set APP_UPDATE_FIXTURE_DIR to a writable isolated directory.');
    }
    $directory = realpath($directory);
    $artifacts = $directory.DIRECTORY_SEPARATOR.'artifacts';
    $cache = $directory.DIRECTORY_SEPARATOR.'cache';
    foreach ([$artifacts, $cache] as $path) if (!is_dir($path) && !mkdir($path, 0700)) throw new RuntimeException('Fixture directory creation failed.');
    $database = $directory.DIRECTORY_SEPARATOR.'fixture.sqlite';
    if (!is_file($database)) touch($database);
    $config = require dirname(__DIR__, 2).'/config/app_update.php';
    $config['artifact_root'] = $artifacts;
    $config['test_mode'] = true;
    $config['artifact_base_url'] = getenv('APP_UPDATE_ARTIFACT_BASE_URL') ?: 'http://10.0.2.2:18110/api/v1/guest/app/artifacts';
    $config['java'] = getenv('APP_UPDATE_JAVA') ?: 'H:/hack/reverse/jdk21/bin/java.exe';
    $config['apksigner_jar'] = getenv('APP_UPDATE_APKSIGNER_JAR') ?: 'H:/hack/android/Sdk/build-tools/35.0.1/lib/apksigner.jar';
    $config['aapt2'] = getenv('APP_UPDATE_AAPT2') ?: 'H:/hack/android/Sdk/build-tools/35.0.1/aapt2.exe';
    $env = new Environment($config, $database, $cache);
    $request = Request::capture();
    $response = $env->dispatch($request);
    $response->prepare($request);
    file_put_contents($directory.DIRECTORY_SEPARATOR.'requests.jsonl', json_encode([
        'time' => time(), 'method' => $request->getMethod(), 'path' => $request->getPathInfo(),
        'range' => $request->header('Range'), 'status' => $response->getStatusCode(),
        'contentRange' => $response->headers->get('Content-Range'),
    ], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
    $delayFile = $directory.DIRECTORY_SEPARATOR.'delay-us.txt';
    $delay = is_file($delayFile) ? min(200000, max(0, (int) file_get_contents($delayFile))) : 0;
    if ($delay > 0 && $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse && in_array($response->getStatusCode(), [200, 206], true)) {
        $response->sendHeaders();
        while (ob_get_level()) ob_end_flush();
        $stream = fopen($response->getFile()->getRealPath(), 'rb');
        $start = 0; $remaining = $response->getFile()->getSize();
        if (preg_match('/^bytes ([0-9]+)-([0-9]+)\//', (string) $response->headers->get('Content-Range'), $range)) {
            $start = (int) $range[1]; $remaining = (int) $range[2] - $start + 1;
        }
        fseek($stream, $start);
        while ($remaining > 0 && !connection_aborted()) {
            $bytes = fread($stream, min(65536, $remaining));
            if ($bytes === '') break;
            echo $bytes; $remaining -= strlen($bytes); flush(); usleep($delay);
        }
        fclose($stream);
    } else $response->send();
} catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    (new JsonResponse(['error' => 'fixture_http_error'], $e->getStatusCode(), $e->getHeaders()))->send();
} catch (Throwable $e) {
    // No trace, command output, paths or key material in fixture HTTP errors.
    (new JsonResponse(['error' => 'fixture_initialization_failed', 'type' => get_class($e)], 503))->send();
}
