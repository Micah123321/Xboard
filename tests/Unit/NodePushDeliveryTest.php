<?php

namespace Tests\Unit;

use App\Console\Commands\CheckTrafficExceeded;
use App\Services\NodeRegistry;
use App\WebSocket\NodeWorker;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Workerman\Connection\TcpConnection;

class NodePushDeliveryTest extends TestCase
{
    private object $redis;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('app', $app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Log::swap(new NullLogger());
        $this->redis = new class {
            public array $pending = [];
            public bool $fail = false;
            public function sadd(string $key, int ...$ids): void
            {
                if ($this->fail) throw new \RuntimeException('fixture Redis offline');
                if ($key !== CheckTrafficExceeded::PENDING_KEY) throw new \RuntimeException('unexpected pending key');
                $this->pending = array_values(array_unique([...$this->pending, ...$ids]));
            }
        };
        Redis::swap($this->redis);
    }

    protected function tearDown(): void
    {
        foreach (NodeRegistry::getConnectedNodeIds() as $id) NodeRegistry::remove($id);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function push(string $event = 'sync.user.delta', array $data = ['action' => 'remove', 'users' => [['id' => 2776]]]): void
    {
        (new \ReflectionMethod(NodeWorker::class, 'pushToNode'))->invoke(null, 10, $event, $data);
    }

    public function test_missing_node_connection_requeues_quota_check(): void
    {
        $this->push();
        self::assertSame([2776], $this->redis->pending);
    }

    public function test_failed_socket_send_is_not_reported_as_success(): void
    {
        $conn = new TrafficPushConnectionFake();
        $conn->result = false;
        NodeRegistry::add(10, $conn);
        self::assertFalse(NodeRegistry::send(10, 'sync.user.delta', []));
        $this->push();
        self::assertSame([2776], $this->redis->pending);
    }

    public function test_socket_exception_also_requeues_without_stopping_worker(): void
    {
        $conn = new TrafficPushConnectionFake();
        $conn->fail = true;
        NodeRegistry::add(10, $conn);
        $this->push();
        self::assertSame([2776], $this->redis->pending);
    }

    public function test_successfully_queued_socket_buffer_is_not_a_failure(): void
    {
        $conn = new TrafficPushConnectionFake();
        $conn->result = null;
        NodeRegistry::add(10, $conn);
        $this->push();
        self::assertCount(1, $conn->messages);
        self::assertSame([], $this->redis->pending);
    }

    public function test_machine_connection_keeps_node_routing_on_removal(): void
    {
        $conn = new TrafficPushConnectionFake();
        $conn->machineNodeIds = [10, 20];
        NodeRegistry::add(10, $conn);
        $this->push();
        self::assertSame(10, $conn->messages[0]['data']['node_id']);
        self::assertSame(2776, $conn->messages[0]['data']['users'][0]['id']);
        self::assertSame([], $this->redis->pending);
    }

    public function test_other_pushes_and_empty_removals_do_not_enqueue_quota_work(): void
    {
        $this->push('sync.users', ['users' => []]);
        $this->push('sync.user.delta', ['action' => 'add', 'users' => [['id' => 2776]]]);
        $this->push('sync.user.delta', ['action' => 'remove', 'users' => [['id' => 0], ['id' => -1]]]);
        self::assertSame([], $this->redis->pending);
    }

    public function test_redis_failure_during_retry_does_not_crash_worker(): void
    {
        $this->redis->fail = true;
        $this->push();
        self::assertSame([], $this->redis->pending);
    }
}

class TrafficPushConnectionFake extends TcpConnection
{
    public ?bool $result = true;
    public bool $fail = false;
    public array $messages = [];

    public function __construct() {}
    public function __destruct() {}

    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if ($this->fail) throw new \RuntimeException('fixture socket disconnected');
        $this->messages[] = json_decode($sendBuffer, true, 512, JSON_THROW_ON_ERROR);
        return $this->result;
    }
}
