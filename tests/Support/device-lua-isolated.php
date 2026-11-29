<?php

// Own Redis process, random password/port, no persistence, and SQLite in memory.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Models\User;
use App\Services\ChildNodeRateService;
use App\Services\DeviceStateService;
use App\Services\ServerService;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Redis;

$binary = $argv[1] ?? '';
if (!is_file($binary) || !str_contains(realpath($binary), 'xboard-perf-redis-')) {
    throw new RuntimeException('Provide the temporary test-only redis-server executable.');
}
$directory = sys_get_temp_dir() . '/xboard-device-fixture-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$socket) throw new RuntimeException($error);
$address = stream_socket_get_name($socket, false);
$port = (int) substr($address, strrpos($address, ':') + 1);
fclose($socket);
$password = bin2hex(random_bytes(24));
$config = $directory . '/redis.conf';
file_put_contents($config, implode("\n", [
    'bind 127.0.0.1', 'port ' . $port, 'protected-mode yes', 'requirepass ' . $password,
    'save ""', 'appendonly no', 'dir "' . str_replace('\\', '/', $directory) . '"',
    'maxmemory 64mb', 'maxmemory-policy noeviction',
]));
$process = proc_open([$binary, $config], [0 => ['file', 'NUL', 'r'], 1 => ['file', $directory . '/stdout.log', 'a'], 2 => ['file', $directory . '/stderr.log', 'a']], $pipes, $directory);
if (!is_resource($process)) throw new RuntimeException('Could not start isolated Redis.');
$client = new \Redis();
try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        try {
            if ($client->connect('127.0.0.1', $port, 0.1) && $client->auth($password)) { $ready = true; break; }
        } catch (RedisException $e) {}
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('Isolated Redis startup timed out; inspect ' . $directory);
    $app = new Container();
    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $app->instance('redis', new RedisManager($app, 'phpredis', [
        'options' => ['prefix' => 'fixture:'],
        'default' => ['host' => '127.0.0.1', 'port' => $port, 'password' => $password, 'database' => 0, 'read_timeout' => 3],
    ]));
    $db = new SQLiteConnection(new PDO('sqlite::memory:'));
    $resolver = new ConnectionResolver(['fixture' => $db]);
    $resolver->setDefaultConnection('fixture');
    User::setConnectionResolver($resolver);
    $db->statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, online_count INTEGER DEFAULT 0, last_online_at TEXT NULL)');
    $db->statement('CREATE TABLE v2_server_child_identity (id INTEGER PRIMARY KEY, parent_id INTEGER, user_id INTEGER)');
    $db->table('v2_user')->insert(array_map(fn ($id) => ['id' => $id], range(1, 601)));
    $db->table('v2_server_child_identity')->insert(['id' => 1, 'parent_id' => 7, 'user_id' => 1]);
    $check = function ($condition, $message) { if (!$condition) throw new RuntimeException($message); };
    $service = new DeviceStateService();
    Redis::hset('user_devices:601', '7:192.0.2.10', time());
    $check($service->getNodeDevices(7) === [601 => ['192.0.2.10']], 'Legacy index migration/prefix failed');
    $check(Redis::get('device:index:v1') === '1', 'Migration marker missing');
    $devices = array_fill_keys(range(1, 600), ['192.0.2.1']);
    $db->enableQueryLog();
    $service->setNodeDevices(7, $devices, true);
    $updates = array_filter($db->getQueryLog(), fn ($q) => str_starts_with(strtolower($q['query']), 'update'));
    $check(count($updates) <= 4, 'Device report exceeded bounded SQL writes');
    $check((int) $db->table('v2_user')->where('online_count', 1)->count() === 600, 'Batch device counts wrong');
    $check((int) $db->table('v2_user')->where('id', 601)->value('online_count') === 0, 'Removed legacy user stayed online');
    ServerService::processAlive(8, [1 => ['192.0.2.1:443', '[2001:db8::1]:443']]);
    $check((int) $db->table('v2_user')->where('id', 1)->value('online_count') === 2, 'Cross-node IP deduplication failed');
    $service->setNodeDevices(7, [ChildNodeRateService::AUTH_ID_BASE + 1 => ['192.0.2.2'], 1 => ['192.0.2.3']], true);
    $check((int) $db->table('v2_user')->where('id', 1)->value('online_count') === 4, 'Child identity merging failed');
    $service->setNodeDevices(7, [ChildNodeRateService::AUTH_ID_BASE + 1 => []]);
    $check((int) $db->table('v2_user')->where('id', 1)->value('online_count') === 3, 'Partial child removal erased ordinary identity');
    $db->table('v2_server_child_identity')->insert(['id' => 2, 'parent_id' => 7, 'user_id' => 1]);
    $service->setNodeDevices(7, [ChildNodeRateService::AUTH_ID_BASE + 1 => ['192.0.2.2'], ChildNodeRateService::AUTH_ID_BASE + 2 => ['192.0.2.4']]);
    $service->setNodeDevices(7, [ChildNodeRateService::AUTH_ID_BASE + 1 => []]);
    $check((int) $db->table('v2_user')->where('id', 1)->value('online_count') === 4, 'Partial child removal erased sibling identity');
    $service->clearAllNodeDevices(7);
    $check((int) $db->table('v2_user')->where('id', 1)->value('online_count') === 2, 'Node removal affected other node');
    $service->clearAllNodeDevices(8);
    $check((int) $db->table('v2_user')->where('online_count', '>', 0)->count() === 0, 'Final removal not persisted');
    Redis::hset('user_devices:1', '7:192.0.2.5', time() - 10000);
    $service->notifyUpdate(1);
    $service->flushPending();
    $check((int) $db->table('v2_user')->where('id', 1)->value('online_count') === 0, 'Expired field remained online');
    $check(Redis::hgetall('user_devices:1') === [], 'Expired fields were not removed');
    echo json_encode(['status' => 'passed', 'redis' => $client->info('server')['redis_version'], 'users' => 601, 'batch_updates' => count($updates), 'coverage' => ['real Lua', 'key prefix', 'legacy migration', 'batch SQL', 'cross-node deduplication', 'child identity', 'removal', 'expiry'], 'artifacts' => $directory], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} finally {
    try { $client->shutdown(); } catch (Throwable $e) {}
    proc_terminate($process);
    proc_close($process);
    // Remove the temporary credential; preserve non-sensitive diagnostic logs.
    if (is_file($config)) unlink($config);
}
