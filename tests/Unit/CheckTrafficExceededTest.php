<?php

namespace Tests\Unit;

use App\Console\Commands\CheckTrafficExceeded;
use App\Services\NodeSyncService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CheckTrafficExceededTest extends TestCase
{
    private Manager $db;
    private TrafficCheckRedisFake $redis;
    private CheckTrafficExceeded $command;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('app', $app);
        $app->instance('config', new Config(['app' => ['timezone' => 'UTC']]));
        $app->instance('cache', new Repository(new ArrayStore()));
        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $app->instance('db', $this->db->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Model::clearBootedModels();
        Log::swap(new NullLogger());
        $this->redis = new TrafficCheckRedisFake();
        Redis::swap($this->redis);
        $this->db->schema()->create('v2_user', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('group_id')->nullable();
            $table->bigInteger('transfer_enable')->default(188);
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(611);
            $table->boolean('banned')->default(false);
        });
        $this->db->schema()->create('v2_server', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->text('group_ids');
            $table->integer('parent_id')->nullable();
        });
        $this->command = new class extends CheckTrafficExceeded {
            public function info($string, $verbosity = null): void {}
        };
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function user(int $id = 2776, int $group = 1, array $attributes = []): void
    {
        DB::table('v2_user')->insert(array_replace(['id' => $id, 'group_id' => $group], $attributes));
        $this->redis->sadd(CheckTrafficExceeded::PENDING_KEY, $id);
    }

    private function node(int $id = 1, array $groups = [1], ?int $parent = null, bool $online = true): void
    {
        DB::table('v2_server')->insert(['id' => $id, 'group_ids' => json_encode($groups), 'parent_id' => $parent]);
        if ($online) Cache::put("node_ws_alive:{$id}", true);
    }

    public function test_exceeded_account_is_removed_from_parent_in_another_group(): void
    {
        $this->user();
        $this->node(10, [2]);
        $this->node(11, [1], 10, false);
        self::assertSame(0, $this->command->handle());
        self::assertSame([10], array_column($this->redis->messages, 'node_id'));
        self::assertSame(['action' => 'remove', 'users' => [['id' => 2776]]], $this->redis->messages[0]['data']);
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
    }

    public function test_multiple_children_only_notify_their_shared_parent_once(): void
    {
        $this->user();
        $this->node(10, [1]);
        $this->node(11, [1], 10, false);
        $this->node(12, [1], 10, false);
        $this->command->handle();
        self::assertSame([10], array_column($this->redis->messages, 'node_id'));
    }

    public function test_publish_failure_is_retried_without_another_traffic_report(): void
    {
        $this->user();
        $this->node();
        $this->redis->failNodes = [1];
        self::assertSame(1, $this->command->handle());
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PENDING_KEY));
        self::assertSame([2776], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
        $this->redis->failNodes = [];
        self::assertSame(0, $this->command->handle());
        self::assertCount(1, $this->redis->messages);
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
    }

    public function test_no_subscriber_does_not_acknowledge_the_removal(): void
    {
        $this->user();
        $this->node();
        $this->redis->subscribers = 0;
        self::assertSame(1, $this->command->handle());
        self::assertSame([2776], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
        $this->redis->subscribers = 1;
        self::assertSame(0, $this->command->handle());
        self::assertCount(1, $this->redis->messages);
    }

    public function test_only_users_in_failed_groups_remain_pending(): void
    {
        $this->user(1, 1);
        $this->user(2, 2);
        $this->node(10, [1]);
        $this->node(20, [2]);
        $this->redis->failNodes = [20];
        self::assertSame(1, $this->command->handle());
        self::assertSame([2], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
        self::assertSame([10], array_column($this->redis->messages, 'node_id'));
    }

    public function test_new_report_arriving_during_notification_is_not_consumed(): void
    {
        $this->user();
        $this->node();
        $this->redis->afterPublish = fn () => $this->redis->sadd(CheckTrafficExceeded::PENDING_KEY, 2776);
        $this->command->handle();
        self::assertSame([2776], $this->redis->members(CheckTrafficExceeded::PENDING_KEY));
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
        $this->redis->afterPublish = null;
        $this->command->handle();
        self::assertCount(2, $this->redis->messages);
    }

    public function test_work_is_recoverable_after_process_failure_following_claim(): void
    {
        $this->user();
        $this->node();
        $this->redis->afterClaim = static function (): void { throw new \RuntimeException('fixture process stopped'); };
        try {
            $this->command->handle();
            self::fail('Expected the simulated process failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('fixture process stopped', $e->getMessage());
        }
        self::assertSame([2776], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
        $this->redis->afterClaim = null;
        self::assertSame(0, $this->command->handle());
        self::assertCount(1, $this->redis->messages);
    }

    public function test_database_failure_keeps_claimed_work_for_recovery(): void
    {
        $this->user();
        $this->node();
        $this->db->schema()->drop('v2_server');
        try {
            $this->command->handle();
            self::fail('Expected the unavailable server table to fail.');
        } catch (\Illuminate\Database\QueryException $e) {
            self::assertSame([2776], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
        }
        $this->db->schema()->create('v2_server', function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->text('group_ids');
            $table->integer('parent_id')->nullable();
        });
        $this->node();
        self::assertSame(0, $this->command->handle());
        self::assertCount(1, $this->redis->messages);
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
    }

    public function test_retry_rechecks_a_reset_or_increased_quota_before_removing(): void
    {
        $this->user();
        $this->node();
        $this->redis->failNodes = [1];
        $this->command->handle();
        DB::table('v2_user')->where('id', 2776)->update(['transfer_enable' => 1024]);
        $this->redis->failNodes = [];
        self::assertSame(0, $this->command->handle());
        self::assertSame([], $this->redis->messages);
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
    }

    public function test_available_deleted_banned_and_offline_accounts_do_not_accumulate_work(): void
    {
        $this->user(1, 1, ['d' => 187]);
        $this->user(2, 1, ['banned' => true]);
        $this->user(3, 2);
        $this->redis->sadd(CheckTrafficExceeded::PENDING_KEY, 99);
        $this->node(10, [1]);
        $this->node(20, [2], null, false);
        self::assertSame(0, $this->command->handle());
        self::assertSame([], $this->redis->messages);
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
    }

    public function test_large_batch_checks_every_pending_user_in_the_same_run(): void
    {
        DB::table('v2_user')->insert(array_map(fn ($id) => ['id' => $id, 'group_id' => 1], range(1, 1001)));
        $this->node();
        $this->redis->sadd(CheckTrafficExceeded::PENDING_KEY, ...range(1, 1001));
        self::assertSame(0, $this->command->handle());
        self::assertSame(1001, array_sum(array_map(fn ($message) => count($message['data']['users']), $this->redis->messages)));
        self::assertSame([], $this->redis->members(CheckTrafficExceeded::PROCESSING_KEY));
    }

    public function test_removal_is_serialized_with_quota_updates_until_publication(): void
    {
        $this->user();
        $this->node();
        $publishedInTransaction = false;
        $this->redis->afterPublish = function () use (&$publishedInTransaction): void {
            $publishedInTransaction = DB::connection()->transactionLevel() > 0;
        };
        self::assertSame(0, $this->command->handle());
        self::assertTrue($publishedInTransaction);
        self::assertSame(0, DB::connection()->transactionLevel());
    }

    public function test_publish_reports_json_encoding_errors_as_failure(): void
    {
        self::assertFalse(NodeSyncService::push(1, 'sync.users', ['value' => "\xB1"]));
        self::assertSame([], $this->redis->messages);
    }
}

class TrafficCheckRedisFake
{
    private array $sets = [];
    public array $messages = [];
    public array $failNodes = [];
    public int $subscribers = 1;
    public ?\Closure $afterClaim = null;
    public ?\Closure $afterPublish = null;

    public function connection(): self
    {
        return $this;
    }

    public function eval(string $script, int $numberOfKeys, string $pending, string $processing): array
    {
        $this->sets[$processing] = ($this->sets[$processing] ?? []) + ($this->sets[$pending] ?? []);
        unset($this->sets[$pending]);
        if ($this->afterClaim) ($this->afterClaim)();
        return array_keys($this->sets[$processing]);
    }

    public function sadd(string $key, int ...$ids): void
    {
        foreach ($ids as $id) $this->sets[$key][$id] = true;
    }

    public function srem(string $key, int ...$ids): void
    {
        foreach ($ids as $id) unset($this->sets[$key][$id]);
    }

    public function members(string $key): array
    {
        $ids = array_keys($this->sets[$key] ?? []);
        sort($ids);
        return $ids;
    }

    public function publish(string $channel, string $message): int
    {
        $payload = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
        if (in_array($payload['node_id'], $this->failNodes, true)) throw new \RuntimeException('fixture publish failure');
        if ($this->subscribers > 0) $this->messages[] = $payload;
        if ($this->afterPublish) ($this->afterPublish)();
        return $this->subscribers;
    }
}
