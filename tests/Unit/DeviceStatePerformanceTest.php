<?php

namespace Tests\Unit;

use App\Models\User;
use App\WebSocket\NodeWorker;
use Illuminate\Support\Facades\Log;
use Workerman\Connection\TcpConnection;
use ReflectionClass;
use App\Services\ChildNodeRateService;
use App\Services\DeviceStateService;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PDO;
use PHPUnit\Framework\TestCase;

/** No application bootstrap: synthetic SQLite memory plus a Redis protocol mock only. */
class DeviceStatePerformanceTest extends TestCase
{
    private Container $previousContainer;
    private mixed $previousFacade;
    private mixed $previousResolver;
    private SQLiteConnection $db;
    private array $hashes = [];
    private array $fragments = [];
    private array $nodes = [];
    private array $versions = [];
    private array $seen = [];
    private array $pending = [];
    private array $operations = [];
    private bool $indexReady = true;
    private int $migrationPages = 0;
    private bool $failSnapshot = false;
    private bool $reportDuringAck = false;
    private array $readUserKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = User::getConnectionResolver();
        $container = new Container();
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $resolver = new ConnectionResolver(['test' => $this->db]);
        $resolver->setDefaultConnection('test');
        User::setConnectionResolver($resolver);
        $this->db->statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, online_count INTEGER DEFAULT 0, last_online_at TEXT NULL)');
        $this->db->statement('CREATE TABLE v2_server_child_identity (id INTEGER PRIMARY KEY, parent_id INTEGER, user_id INTEGER)');
        $this->db->table('v2_user')->insert(array_map(fn ($id) => ['id' => $id], range(1, 600)));
        $this->db->enableQueryLog();
        Redis::swap(Mockery::mock());
        Redis::shouldReceive('get')->with('device:index:v1')->andReturnUsing(fn () => $this->indexReady ? '1' : null);
        Redis::shouldReceive('set')->with('device:index:v1', '1')->andReturnUsing(function () { $this->indexReady = true; });
        Redis::shouldReceive('eval')->andReturnUsing(fn ($script, $count, ...$args) => $this->evaluate($script, $count, $args));
        Redis::shouldReceive('zrangebyscore')->andReturnUsing(function ($key, $min, $max, $options) {
            return array_slice(array_keys(array_filter($this->pending, fn ($due) => $due <= $max)), 0, $options['limit'][1]);
        });
        Redis::shouldReceive('pipeline')->andReturnUsing(function ($callback) {
            $this->operations[] = 'pipeline';
            $pipe = new class($this->hashes) {
                public array $rows = [];
                public array $keys = [];
                public function __construct(private array $hashes) {}
                public function hgetall(string $key): void
                {
                    $this->keys[] = $key;
                    $this->rows[] = $this->hashes[(int) substr($key, 13)] ?? [];
                }
            };
            $callback($pipe);
            $this->readUserKeys = array_merge($this->readUserKeys, $pipe->keys);
            return $pipe->rows;
        });
    }

    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } finally {
            $this->db->disconnect();
            if ($this->previousResolver) User::setConnectionResolver($this->previousResolver);
            else User::unsetConnectionResolver();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->previousFacade);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    private function evaluate(string $script, int $count, array $arguments): mixed
    {
        $keys = array_slice($arguments, 0, $count);
        $args = array_slice($arguments, $count);
        if (str_contains($script, "redis.call('SCAN'")) {
            $this->migrationPages++;
            self::assertStringNotContainsString("redis.call('KEYS'", $script);
            foreach ($this->hashes as $uid => $fields) {
                foreach ($fields as $field => $stamp) {
                    if ($stamp > time() - 300) $this->nodes[(int) $field][$uid] = $stamp + 300;
                }
            }
            return '0';
        }
        if (str_contains($script, 'ZREMRANGEBYSCORE')) {
            $this->operations[] = 'node-index';
            $node = (int) substr($keys[0], strlen('device:node_users:'));
            return array_keys(array_filter($this->nodes[$node] ?? [], fn ($expires) => $expires > time()));
        }
        if (str_contains($script, 'local node, stamp')) {
            $this->operations[] = 'replace';
            [$node, $stamp, $ttl, $version, $json, $replace] = $args;
            $rows = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertLessThanOrEqual(250, count($rows));
            foreach ($rows as $i => $row) {
                $uid = (int) $row['id'];
                self::assertSame('user_devices:' . $uid, $keys[2 * $i + 4]);
                self::assertSame('device:node_fragments:' . $node . ':' . $uid, $keys[2 * $i + 5]);
                $parts = $replace === '1' ? [] : ($this->fragments[$node][$uid] ?? []);
                if ($replace !== '1' && !$parts) {
                    foreach ($this->hashes[$uid] ?? [] as $field => $time) {
                        if (str_starts_with($field, $node . ':') && $time > $stamp - $ttl) {
                            $parts['0:' . substr($field, strlen($node) + 1)] = $time;
                        }
                    }
                }
                $touched = array_column($row['fragments'], 'id');
                $parts = array_filter($parts, fn ($time, $field) =>
                    $time > $stamp - $ttl && !in_array(explode(':', $field, 2)[0], $touched, true), ARRAY_FILTER_USE_BOTH);
                $reported = false;
                foreach ($row['fragments'] as $fragment) {
                    foreach ($fragment['ips'] as $ip) {
                        $parts[$fragment['id'] . ':' . $ip] = $stamp;
                        $reported = true;
                    }
                }
                $this->fragments[$node][$uid] = $parts;
                $this->hashes[$uid] = array_filter($this->hashes[$uid] ?? [],
                    fn ($time, $field) => !str_starts_with($field, $node . ':') && $time > $stamp - $ttl, ARRAY_FILTER_USE_BOTH);
                foreach ($parts as $field => $time) {
                    $aggregate = $node . ':' . explode(':', $field, 2)[1];
                    $this->hashes[$uid][$aggregate] = max($this->hashes[$uid][$aggregate] ?? 0, $time);
                }
                if ($parts) $this->nodes[$node][$uid] = max($parts) + $ttl;
                else unset($this->nodes[$node][$uid]);
                if ($reported) $this->seen[$uid] = $stamp;
                $this->versions[$uid] = $version;
                $this->pending[$uid] = 0;
            }
            return 1;
        }
        if (str_contains($script, 'local result, stamp')) {
            $this->operations[] = 'snapshot';
            if ($this->failSnapshot) throw new \RuntimeException('Synthetic persistence interruption');
            $rows = [];
            foreach (array_slice($args, 2) as $uid) {
                $ips = [];
                $due = 0;
                foreach ($this->hashes[$uid] ?? [] as $field => $stamp) {
                    if ($stamp + 300 > $args[0]) {
                        $ips[] = substr($field, strpos($field, ':') + 1);
                        $due = $due ? min($due, $stamp + 300) : $stamp + 300;
                    } else unset($this->hashes[$uid][$field]);
                }
                $rows[] = [(string) $uid, count(array_unique($ips)), $due, $this->versions[$uid] ?? '', (string) ($this->seen[$uid] ?? '')];
            }
            return $rows;
        }
        if (str_contains($script, 'for _, row in ipairs')) {
            $this->operations[] = 'ack';
            if ($this->reportDuringAck) {
                $this->reportDuringAck = false;
                $this->hashes[1]['7:192.0.2.2'] = time();
                $this->versions[1] = 'concurrent-report';
                $this->pending[1] = 0;
            }
            foreach (json_decode($args[0], true, 512, JSON_THROW_ON_ERROR) as [$uid, $count, $due, $version]) {
                if (($this->versions[$uid] ?? '') !== $version) continue;
                if ($due) $this->pending[$uid] = $due;
                else unset($this->pending[$uid], $this->versions[$uid], $this->seen[$uid]);
            }
            return 1;
        }
        self::fail('Unexpected Redis script');
    }

    private function updates(): array
    {
        return array_values(array_filter($this->db->getQueryLog(), fn ($q) => str_starts_with(strtolower($q['query']), 'update ')));
    }

    public function test_report_uses_bounded_batches_and_one_update_per_batch(): void
    {
        (new DeviceStateService())->setNodeDevices(7, array_fill_keys(range(1, 600), ['192.0.2.1:443']));
        self::assertCount(3, $this->updates());
        self::assertSame(3, count(array_filter($this->operations, fn ($op) => $op === 'replace')));
        self::assertSame(9, count($this->operations));
        self::assertSame(600, $this->db->table('v2_user')->where('online_count', 1)->count());
        self::assertSame(0, $this->migrationPages);
    }

    public function test_full_snapshot_removes_missing_users_but_preserves_other_nodes(): void
    {
        $service = new DeviceStateService();
        $service->setNodeDevices(1, [1 => ['192.0.2.1:443', '[2001:db8::1]:80'], 2 => ['198.51.100.2']]);
        $service->setNodeDevices(2, [1 => ['192.0.2.1', '203.0.113.1']]);
        self::assertSame(3, $service->getDeviceCount(1));
        $service->setNodeDevices(1, [2 => ['198.51.100.3']], true);
        self::assertSame([1 => ['192.0.2.1', '203.0.113.1']], $service->getUsersDevices([1]));
        self::assertSame([2 => ['198.51.100.3']], $service->getNodeDevices(1));
        self::assertSame(2, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
        $service->setNodeDevices(2, [], true);
        self::assertSame(0, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_node_read_does_not_read_unrelated_users_and_migrates_only_once(): void
    {
        $this->indexReady = false;
        $this->hashes = [1 => ['7:192.0.2.1' => time()], 2 => ['8:192.0.2.2' => time()]];
        $service = new DeviceStateService();
        self::assertSame([1 => ['192.0.2.1']], $service->getNodeDevices(7));
        self::assertSame([1 => ['192.0.2.1']], $service->getNodeDevices(7));
        self::assertSame(1, $this->migrationPages);
        self::assertSame(['user_devices:1', 'user_devices:1'], $this->readUserKeys);
        self::assertSame(['node-index', 'pipeline', 'node-index', 'pipeline'], $this->operations);
    }

    public function test_final_report_is_immediate_and_expiry_refresh_preserves_last_seen(): void
    {
        $service = new DeviceStateService();
        $service->setDevices(1, 7, ['192.0.2.1']);
        $service->setDevices(1, 7, ['192.0.2.1', '192.0.2.2']);
        self::assertSame(2, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
        $seen = $this->db->table('v2_user')->where('id', 1)->value('last_online_at');
        $this->hashes[1] = ['7:192.0.2.1' => time() - 301];
        $this->pending[1] = time() - 1;
        self::assertSame(1, $service->flushPending());
        self::assertSame(0, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
        self::assertSame($seen, $this->db->table('v2_user')->where('id', 1)->value('last_online_at'));
        self::assertSame([], $this->pending);
    }

    public function test_failed_persistence_leaves_durable_work_for_a_new_service_instance(): void
    {
        $this->failSnapshot = true;
        try {
            (new DeviceStateService())->setDevices(1, 7, ['192.0.2.1']);
            self::fail('Expected synthetic failure');
        } catch (\RuntimeException $e) {
            self::assertSame('Synthetic persistence interruption', $e->getMessage());
        }
        self::assertSame([1 => 0], $this->pending);
        self::assertCount(0, $this->updates());
        $this->failSnapshot = false;
        self::assertSame(1, (new DeviceStateService())->flushPending());
        self::assertSame(1, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_sql_failure_is_retried_without_losing_pending_state(): void
    {
        $this->db->statement("CREATE TRIGGER fail_device_update BEFORE UPDATE ON v2_user BEGIN SELECT RAISE(FAIL, 'synthetic sql failure'); END");
        try {
            (new DeviceStateService())->setDevices(1, 7, ['192.0.2.1']);
            self::fail('Expected SQL failure');
        } catch (\Illuminate\Database\QueryException $e) {
            self::assertStringContainsString('synthetic sql failure', $e->getMessage());
        }
        self::assertSame([1 => 0], $this->pending);
        $this->db->statement('DROP TRIGGER fail_device_update');
        self::assertSame(1, (new DeviceStateService())->flushPending());
        self::assertSame(1, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_a_report_between_snapshot_and_ack_is_not_discarded(): void
    {
        $this->reportDuringAck = true;
        $service = new DeviceStateService();
        $service->setDevices(1, 7, ['192.0.2.1']);
        self::assertSame([1 => 0], $this->pending);
        self::assertSame(1, $service->flushPending());
        self::assertSame(2, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_partial_child_reports_replace_only_the_reported_identity(): void
    {
        $this->db->table('v2_server_child_identity')->insert([
            ['id' => 10, 'parent_id' => 7, 'user_id' => 1],
            ['id' => 11, 'parent_id' => 7, 'user_id' => 1],
        ]);
        $a = ChildNodeRateService::AUTH_ID_BASE + 10;
        $b = ChildNodeRateService::AUTH_ID_BASE + 11;
        $service = new DeviceStateService();
        $service->setNodeDevices(7, [$a => ['192.0.2.1'], $b => ['192.0.2.2']]);
        $service->setNodeDevices(7, [$a => []]);
        self::assertSame([1 => ['192.0.2.2']], $service->getNodeDevices(7));
        self::assertSame(1, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
        $service->setNodeDevices(7, [$a => ['192.0.2.3']]);
        $service->setNodeDevices(7, [$a => ['192.0.2.4']]);
        self::assertEqualsCanonicalizing(['192.0.2.2', '192.0.2.4'], $service->getNodeDevices(7)[1]);
        $service->setNodeDevices(7, [$a => ['192.0.2.4']], true);
        self::assertSame([1 => ['192.0.2.4']], $service->getNodeDevices(7));
        self::assertSame([1], $service->clearAllNodeDevices(7));
        self::assertSame([], $service->getNodeDevices(7));
        self::assertSame([], $this->fragments[7][1]);
        self::assertSame(0, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_original_and_child_fragments_share_ips_without_sharing_replacement(): void
    {
        $this->db->table('v2_server_child_identity')->insert(['id' => 10, 'parent_id' => 7, 'user_id' => 1]);
        $child = ChildNodeRateService::AUTH_ID_BASE + 10;
        $service = new DeviceStateService();
        $service->setNodeDevices(7, [1 => ['192.0.2.1'], $child => ['192.0.2.1', '[2001:db8::1]:80']]);
        $service->setNodeDevices(8, [1 => ['192.0.2.1']]);
        $service->setNodeDevices(7, [1 => []]);
        self::assertSame(2, $service->getDeviceCount(1));
        $service->setNodeDevices(7, [1 => ['192.0.2.2']]);
        $service->setNodeDevices(7, [$child => []]);
        self::assertSame([1 => ['192.0.2.2']], $service->getNodeDevices(7));
        self::assertSame(2, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
        $service->clearAllNodeDevices(7);
        self::assertSame([1 => ['192.0.2.1']], $service->getUsersDevices([1]));
    }

    public function test_omitted_fragment_keeps_its_original_expiry_and_last_seen(): void
    {
        $this->db->table('v2_server_child_identity')->insert(['id' => 10, 'parent_id' => 7, 'user_id' => 1]);
        $child = ChildNodeRateService::AUTH_ID_BASE + 10;
        $service = new DeviceStateService();
        $service->setNodeDevices(7, [1 => ['192.0.2.1'], $child => ['192.0.2.2']]);
        $old = time() - 290;
        $this->fragments[7][1][$child . ':192.0.2.2'] = $old;
        $this->hashes[1]['7:192.0.2.2'] = $old;
        $this->seen[1] = $old;
        $service->setNodeDevices(7, [1 => []]);
        self::assertSame($old, $this->hashes[1]['7:192.0.2.2']);
        self::assertSame($old + 300, $this->nodes[7][1]);
        self::assertSame($old + 300, $this->pending[1]);
        self::assertSame(date('Y-m-d H:i:s', $old), $this->db->table('v2_user')->where('id', 1)->value('last_online_at'));
        $this->fragments[7][1][$child . ':192.0.2.2'] = time() - 301;
        $service->setNodeDevices(7, [1 => []]);
        self::assertSame([], $service->getNodeDevices(7));
        self::assertSame([], $this->pending);
        self::assertSame(0, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_legacy_fragments_keep_original_timestamps_until_full_replacement(): void
    {
        $old = time() - 200;
        $this->hashes[1] = ['7:192.0.2.1' => $old, '8:192.0.2.8' => $old];
        $service = new DeviceStateService();
        $service->setNodeDevices(7, [1 => ['192.0.2.2']]);
        self::assertSame($old, $this->fragments[7][1]['0:192.0.2.1']);
        $service->setNodeDevices(7, [1 => []]);
        self::assertSame([1 => ['192.0.2.1']], $service->getNodeDevices(7));
        self::assertSame($old, $this->hashes[1]['7:192.0.2.1']);
        $service->setNodeDevices(7, [1 => []], true);
        self::assertSame([], $service->getNodeDevices(7));
        self::assertSame([1 => ['192.0.2.8']], $service->getUsersDevices([1]));
    }

    public function test_ws_input_errors_stay_on_the_reporting_connection_and_next_report_succeeds(): void
    {
        $service = new DeviceStateService();
        Container::getInstance()->instance(DeviceStateService::class, $service);
        $service->setNodeDevices(7, [1 => ['192.0.2.1']]);
        $service->setNodeDevices(8, [2 => ['192.0.2.2']]);
        $before = $this->hashes;
        $operations = $this->operations;
        $worker = (new ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $conn = Mockery::mock(TcpConnection::class);
        $conn->nodeId = 7;
        $errors = [];
        $badReports = [
            [1 => [123]], [1 => [['nested']]], [1 => ['invalid-ip']],
            [ChildNodeRateService::AUTH_ID_BASE + 99 => ['192.0.2.99']],
            ['devices' => 'invalid'], [1 => 'invalid'], 'invalid',
        ];
        $conn->shouldReceive('send')->times(count($badReports))->andReturnUsing(function ($json) use (&$errors) {
            $errors[] = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            return true;
        });
        $conn->shouldNotReceive('close');
        foreach ($badReports as $report) {
            $worker->onMessage($conn, json_encode(['event' => 'report.devices', 'data' => $report], JSON_THROW_ON_ERROR));
        }
        self::assertCount(count($badReports), $errors);
        foreach ($errors as $error) {
            self::assertSame('error', $error['event']);
            self::assertSame(7, $error['data']['node_id']);
            self::assertNotEmpty($error['data']['message']);
        }
        self::assertSame($before, $this->hashes);
        self::assertSame($operations, $this->operations);
        Redis::shouldReceive('sadd')->once()->with('device:push_pending_nodes', 8);
        Log::swap(Mockery::mock());
        Log::shouldReceive('debug')->once();
        $other = Mockery::mock(TcpConnection::class);
        $other->nodeId = 8;
        $other->shouldNotReceive('send');
        $worker->onMessage($other, json_encode(['event' => 'report.devices', 'data' => [2 => ['192.0.2.3']]], JSON_THROW_ON_ERROR));
        self::assertSame([1 => ['192.0.2.1'], 2 => ['192.0.2.3']], $service->getUsersDevices([1, 2]));
    }

    public function test_explicit_account_removal_clears_all_its_fragments_only(): void
    {
        $this->db->table('v2_server_child_identity')->insert(['id' => 10, 'parent_id' => 7, 'user_id' => 1]);
        $service = new DeviceStateService();
        $service->setNodeDevices(7, [1 => ['192.0.2.1'], ChildNodeRateService::AUTH_ID_BASE + 10 => ['192.0.2.2'], 2 => ['192.0.2.3']]);
        $service->setNodeDevices(8, [1 => ['192.0.2.4']]);
        $service->removeNodeDevices(7, 1);
        self::assertSame([2 => ['192.0.2.3']], $service->getNodeDevices(7));
        self::assertSame([1 => ['192.0.2.4']], $service->getUsersDevices([1]));
        self::assertSame([], $this->fragments[7][1]);
        self::assertSame(1, $this->db->table('v2_user')->where('id', 1)->value('online_count'));
    }

    public function test_child_accounts_merge_before_the_batch_replaces_fields(): void
    {
        $this->db->table('v2_server_child_identity')->insert(['id' => 10, 'parent_id' => 7, 'user_id' => 1]);
        $service = new DeviceStateService();
        $service->setNodeDevices(7, [1 => ['192.0.2.1'], ChildNodeRateService::AUTH_ID_BASE + 10 => ['192.0.2.1', '192.0.2.2']]);
        self::assertSame([1 => ['192.0.2.1', '192.0.2.2']], $service->getNodeDevices(7));
        self::assertCount(1, $this->updates());
        $this->expectException(\InvalidArgumentException::class);
        $service->setNodeDevices(8, [ChildNodeRateService::AUTH_ID_BASE + 10 => ['192.0.2.1']]);
    }
}
