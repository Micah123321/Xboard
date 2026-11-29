<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Server\UniProxyController;
use App\Models\Server;
use App\Providers\EventServiceProvider;
use App\Services\ChildNodeRateService;
use App\Services\DeviceStateService;
use App\Services\NodeUserResponseCache;
use App\Services\Plugin\HookManager;
use App\Utils\CacheKey;
use Carbon\Carbon;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\TestCase;

class NodeUserResponseCacheTest extends TestCase
{
    private Container $app;
    private Manager $db;
    private Dispatcher $events;
    private NodeUserResponseCache $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Container();
        Container::setInstance($this->app);
        $this->app->instance('app', $this->app);
        $this->app->instance('config', new Repository([
            'app' => ['timezone' => 'UTC'],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('cache', new CacheManager($this->app));
        $this->events = new Dispatcher($this->app);
        $this->app->instance('events', $this->events);
        $this->app->instance(\Illuminate\Contracts\Events\Dispatcher::class, $this->events);
        $this->app->instance('db.transactions', new DatabaseTransactionsManager());
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher($this->events);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        Model::clearBootedModels();
        $schema = $this->db->schema();
        $schema->create('v2_user', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('uuid')->default('fixture-uuid');
            $t->integer('group_id')->default(1);
            $t->integer('plan_id')->default(10);
            $t->integer('speed_limit')->default(10);
            $t->integer('device_limit')->default(2);
            $t->integer('u')->default(0);
            $t->integer('d')->default(0);
            $t->integer('transfer_enable')->default(100);
            $t->integer('temporary_transfer_enable')->default(0);
            $t->integer('expired_at')->nullable();
            $t->boolean('banned')->default(false);
            $t->integer('online_count')->default(0);
            $t->integer('updated_at')->nullable();
        });
        $schema->create('v2_server', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('type')->default('socks');
            $t->text('group_ids')->default('["1"]');
            $t->integer('parent_id')->nullable();
            $t->boolean('child_rate_enabled')->default(false);
            $t->boolean('enabled')->default(true);
            $t->boolean('show')->default(true);
            $t->boolean('auto_online')->default(false);
            $t->boolean('plan_restriction_enabled')->default(false);
            $t->text('allowed_plan_ids')->nullable();
            $t->integer('subscription_label_id')->nullable();
            $t->text('protocol_settings')->nullable();
            $t->integer('u')->default(0);
            $t->integer('d')->default(0);
            $t->integer('transfer_enable')->default(0);
            $t->string('traffic_limit_status')->nullable();
        });
        $schema->create('v2_subscription_labels', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('name')->default('fixture');
            $t->text('plan_ids')->default('[10]');
        });
        $schema->create('v2_plan', function (Blueprint $t): void {
            $t->increments('id');
            $t->integer('group_id')->default(1);
        });
        $schema->create('v2_server_child_identity', function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->integer('parent_id');
            $t->integer('child_id');
            $t->integer('user_id');
            $t->unique(['parent_id', 'child_id', 'user_id']);
        });
        (new EventServiceProvider($this->app))->boot();
        // Provider installation is real; fixture changes use bulk SQL to avoid unrelated observers.
        $this->cache = $this->app->make(NodeUserResponseCache::class);
        DB::enableQueryLog();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        $this->db->getDatabaseManager()->disconnect();
        Model::clearBootedModels();
        Model::unsetEventDispatcher();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function node(array $attributes = []): Server
    {
        $id = DB::table('v2_server')->insertGetId($attributes);
        return Server::findOrFail($id);
    }

    private function user(array $attributes = []): int
    {
        return DB::table('v2_user')->insertGetId($attributes);
    }

    private function rows(Server $node): array
    {
        return json_decode($this->cache->responseFor($node)['json'], true, 512, JSON_THROW_ON_ERROR)['users'];
    }

    private function assertNoListQuery(): void
    {
        self::assertSame([], DB::getQueryLog());
    }

    public function test_cached_final_json_and_etag_do_not_query_lists_and_304_still_touches_heartbeat(): void
    {
        $node = $this->node();
        $this->user();
        $payload = $this->cache->responseFor($node);
        self::assertSame('"' . sha1($payload['json']) . '"', $payload['etag']);
        $factory = Mockery::mock(ResponseFactory::class);
        $factory->shouldReceive('make')->andReturnUsing(fn ($body, $status, $headers) =>
            new \Illuminate\Http\Response($body, $status, $headers));
        $this->app->instance(ResponseFactory::class, $factory);
        $controller = new UniProxyController(Mockery::mock(DeviceStateService::class));
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => 'W/' . $payload['etag']]);
        $request->attributes->set('node_info', $node);
        Cache::forget(CacheKey::get('SERVER_SOCKS_LAST_CHECK_AT', $node->id));
        DB::flushQueryLog();
        $response = $controller->user($request);
        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertSame($payload['etag'], $response->headers->get('ETag'));
        self::assertNotNull(Cache::get(CacheKey::get('SERVER_SOCKS_LAST_CHECK_AT', $node->id)));
        $this->assertNoListQuery();
        $request->headers->remove('If-None-Match');
        $response = $controller->user($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($payload['json'], $response->getContent());
        $this->assertNoListQuery();
    }

    public function test_bulk_billing_ban_delete_uuid_and_limits_invalidate_without_model_events(): void
    {
        $node = $this->node();
        $id = $this->user();
        self::assertCount(1, $this->rows($node));
        foreach (['uuid' => 'rotated', 'speed_limit' => 40, 'device_limit' => 8] as $field => $value) {
            DB::table('v2_user')->where('id', $id)->update([$field => $value]);
            self::assertSame($value, $this->rows($node)[0][$field]);
        }
        DB::update('UPDATE v2_user SET u = CASE id WHEN ? THEN u + ? ELSE u END, d = d + ? WHERE id = ?', [$id, 60, 40, $id]);
        self::assertSame([], $this->rows($node));
        DB::table('v2_user')->update(['u' => 0, 'd' => 0]);
        self::assertCount(1, $this->rows($node));
        DB::table('v2_user')->update(['banned' => true]);
        self::assertSame([], $this->rows($node));
        DB::table('v2_user')->update(['banned' => false]);
        self::assertCount(1, $this->rows($node));
        DB::table('v2_user')->delete();
        self::assertSame([], $this->rows($node));
        $this->user();
        self::assertCount(1, $this->rows($node));
    }

    public function test_nested_sql_expression_and_tuple_updates_invalidate_authorization(): void
    {
        $node = $this->node();
        $this->user();
        self::assertCount(1, $this->rows($node));
        DB::update('UPDATE v2_user SET online_count = (SELECT COUNT(*) FROM v2_user WHERE id > 0), banned = 1');
        self::assertSame([], $this->rows($node));
        DB::update('UPDATE v2_user SET (banned, uuid) = (0, ?)', ['tuple-uuid']);
        self::assertSame('tuple-uuid', $this->rows($node)[0]['uuid']);
        DB::update('/* billing */ UPDATE v2_user SET u = max(0, u + 60), d = max(0, d + 40)');
        self::assertSame([], $this->rows($node));
    }

    public function test_plan_and_all_bulk_authorization_fields_invalidate_but_bindings_do_not(): void
    {
        $node = $this->node();
        $this->user();
        $this->rows($node);
        foreach (['id' => 1, 'group_id' => 1, 'plan_id' => 10, 'transfer_enable' => 100,
            'temporary_transfer_enable' => 1, 'expired_at' => now()->timestamp + 500] as $field => $value) {
            DB::table('v2_user')->update([$field => $value]);
            DB::flushQueryLog();
            self::assertCount(1, $this->rows($node));
            self::assertNotEmpty(DB::getQueryLog(), $field);
        }
        DB::table('v2_plan')->insert(['id' => 10]);
        DB::flushQueryLog();
        $this->rows($node);
        self::assertNotEmpty(DB::getQueryLog());
        DB::table('v2_plan')->where('id', 10)->update(['group_id' => 2]);
        DB::flushQueryLog();
        $this->rows($node);
        self::assertNotEmpty(DB::getQueryLog());
        DB::table('v2_plan')->delete();
        DB::flushQueryLog();
        $this->rows($node);
        self::assertNotEmpty(DB::getQueryLog());
        DB::update('UPDATE v2_user SET online_count = ? WHERE id = 1', ['banned = 1, uuid = x']);
        DB::flushQueryLog();
        $this->rows($node);
        $this->assertNoListQuery();
    }

    public function test_online_count_and_timestamp_updates_leave_cached_response_hot(): void
    {
        $node = $this->node();
        $this->user();
        $payload = $this->cache->responseFor($node);
        DB::table('v2_user')->update(['online_count' => 7, 'updated_at' => time()]);
        DB::flushQueryLog();
        self::assertSame($payload, $this->cache->responseFor($node));
        $this->assertNoListQuery();
    }

    public function test_transaction_reads_bypass_shared_cache_and_rollback_keeps_committed_users(): void
    {
        $node = $this->node();
        $this->user();
        $original = $this->cache->responseFor($node);
        DB::beginTransaction();
        DB::table('v2_user')->update(['banned' => true]);
        self::assertSame([], $this->rows($node));
        DB::rollBack();
        self::assertSame($original['json'], $this->cache->responseFor($node)['json']);
        DB::flushQueryLog();
        self::assertCount(1, $this->rows($node));
        $this->assertNoListQuery();
    }

    public function test_commit_invalidates_refill_from_other_reader_before_application_after_commit(): void
    {
        $node = $this->node();
        $this->user();
        $old = $this->cache->responseFor($node);
        DB::beginTransaction();
        DB::table('v2_user')->update(['banned' => true]);
        $store = Cache::store()->getStore();
        $versions = array_filter($store->all(), fn ($value, $key) => str_ends_with($key, ':version'), ARRAY_FILTER_USE_BOTH);
        $versionKey = array_key_first($versions);
        // Deterministically replay a separate reader caching precommit data in the new generation.
        Cache::put($versionKey . ':' . $versions[$versionKey]['value'] . ':' . $node->id . ':0', $old, 60);
        $observed = null;
        DB::afterCommit(function () use ($node, &$observed): void { $observed = $this->rows($node); });
        DB::commit();
        self::assertSame([], $observed);
        self::assertSame([], $this->rows($node));
    }

    public function test_throwing_application_after_commit_callback_cannot_skip_invalidation(): void
    {
        $node = $this->node();
        $this->user();
        $old = $this->cache->responseFor($node);
        DB::beginTransaction();
        DB::table('v2_user')->update(['banned' => true]);
        $versions = array_filter(Cache::store()->getStore()->all(),
            fn ($value, $key) => str_ends_with($key, ':version'), ARRAY_FILTER_USE_BOTH);
        $key = array_key_first($versions);
        Cache::put($key . ':' . $versions[$key]['value'] . ':' . $node->id . ':0', $old, 60);
        DB::afterCommit(fn () => throw new \RuntimeException('fixture after-commit failure'));
        try {
            DB::commit();
            self::fail('Expected fixture callback to throw.');
        } catch (\RuntimeException $exception) {
            self::assertSame('fixture after-commit failure', $exception->getMessage());
        }
        self::assertSame(0, DB::transactionLevel());
        self::assertSame([], $this->rows($node));
    }

    public function test_nested_commit_and_savepoint_rollback_do_not_publish_uncommitted_data(): void
    {
        $node = $this->node();
        $this->user();
        $this->rows($node);
        DB::beginTransaction();
        DB::table('v2_user')->update(['uuid' => 'outer']);
        DB::beginTransaction();
        DB::table('v2_user')->update(['banned' => true]);
        self::assertSame([], $this->rows($node));
        DB::rollBack();
        self::assertSame('outer', $this->rows($node)[0]['uuid']);
        DB::beginTransaction();
        DB::table('v2_user')->update(['speed_limit' => 88]);
        DB::commit();
        DB::commit();
        self::assertSame('outer', $this->rows($node)[0]['uuid']);
        self::assertSame(88, $this->rows($node)[0]['speed_limit']);
    }

    public function test_late_cache_put_can_only_fill_obsolete_generation(): void
    {
        $node = $this->node();
        $this->user();
        $ran = false;
        $this->events->listen(\Illuminate\Cache\Events\WritingKey::class, function ($event) use (&$ran): void {
            if (!$ran && is_array($event->value) && isset($event->value['json'])) {
                $ran = true;
                DB::table('v2_user')->update(['banned' => true]);
            }
        });
        self::assertSame([], $this->rows($node));
        self::assertTrue($ran);
        self::assertSame([], $this->rows($node));
        DB::flushQueryLog();
        self::assertSame([], $this->rows($node));
        $this->assertNoListQuery();
    }

    public function test_generation_change_during_list_read_retries_and_old_writer_cannot_refill_new_version(): void
    {
        $node = $this->node();
        $this->user();
        $ran = false;
        $this->events->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$ran): void {
            if (!$ran && str_starts_with($event->sql, 'select') && str_contains($event->sql, 'v2_user')) {
                $ran = true;
                DB::table('v2_user')->update(['banned' => true]);
            }
        });
        self::assertSame([], $this->rows($node));
        self::assertTrue($ran);
        DB::flushQueryLog();
        self::assertSame([], $this->rows($node));
        $this->assertNoListQuery();
    }

    public function test_expiry_preserves_inclusive_second_and_expires_exactly_on_next_second(): void
    {
        $now = Carbon::parse('2026-06-01 00:00:00', 'UTC');
        Carbon::setTestNow($now);
        $node = $this->node();
        $this->user(['expired_at' => $now->timestamp + 2]);
        $payload = $this->cache->responseFor($node);
        self::assertSame($now->timestamp + 3, $payload['expires_at']);
        Carbon::setTestNow($now->copy()->addSeconds(2));
        DB::flushQueryLog();
        self::assertCount(1, $this->rows($node));
        $this->assertNoListQuery();
        Carbon::setTestNow($now->copy()->addSeconds(3));
        self::assertSame([], $this->rows($node));
    }

    public function test_registered_user_filter_runs_every_time_even_with_existing_cache(): void
    {
        $node = $this->node();
        $this->user();
        $this->rows($node);
        $calls = 0;
        HookManager::registerFilter('server.users.get', function ($users) use (&$calls) {
            $calls++;
            return $calls % 2 === 1 ? collect() : $users;
        });
        self::assertSame([], $this->rows($node));
        self::assertCount(1, $this->rows($node));
        self::assertSame(2, $calls);
    }

    public function test_transaction_rollback_and_commit_refresh_bulk_label_and_parent_configuration(): void
    {
        $labelId = DB::table('v2_subscription_labels')->insertGetId([]);
        $node = $this->node(['subscription_label_id' => $labelId]);
        $this->user();
        self::assertCount(1, $this->rows($node));
        DB::transaction(function () use ($node): void {
            DB::table('v2_subscription_labels')->update(['plan_ids' => '[20]']);
            self::assertSame([], $this->rows($node));
        });
        self::assertSame([], $this->rows($node));
        DB::beginTransaction();
        DB::table('v2_server')->update(['subscription_label_id' => null, 'group_ids' => '[1]']);
        self::assertCount(1, $this->rows($node));
        DB::rollBack();
        self::assertSame([], $this->rows($node));
        DB::transaction(fn () => DB::table('v2_server')->update(['subscription_label_id' => null]));
        self::assertCount(1, $this->rows($node));
    }

    public function test_bulk_label_plan_and_node_changes_reload_stale_model_and_relation(): void
    {
        $labelId = DB::table('v2_subscription_labels')->insertGetId([]);
        $node = $this->node(['subscription_label_id' => $labelId]);
        $node->load('subscriptionLabel');
        $this->user();
        self::assertCount(1, $this->rows($node));
        DB::table('v2_subscription_labels')->update(['plan_ids' => '[20]']);
        self::assertSame([], $this->rows($node));
        DB::table('v2_user')->update(['plan_id' => 20]);
        self::assertCount(1, $this->rows($node));
        DB::table('v2_server')->update(['group_ids' => '[2]']);
        self::assertSame([], $this->rows($node));
        DB::table('v2_user')->update(['group_id' => 2]);
        self::assertCount(1, $this->rows($node));
        DB::table('v2_subscription_labels')->delete();
        self::assertSame([], $this->rows($node));
        DB::table('v2_server')->delete();
        self::assertSame([], $this->rows($node));
    }

    public function test_child_capability_expiry_and_bulk_parent_child_configuration_change_cached_aliases(): void
    {
        $now = Carbon::parse('2026-06-01', 'UTC');
        Carbon::setTestNow($now);
        $parent = $this->node(['group_ids' => '[]']);
        $child = $this->node(['parent_id' => $parent->id, 'child_rate_enabled' => true]);
        $this->user(['expired_at' => $now->timestamp + 1]);
        self::assertSame([], $this->rows($parent));
        Cache::put(ChildNodeRateService::capabilityKey($parent->id), 1, 86400);
        $rows = $this->rows($parent);
        self::assertCount(1, $rows);
        $identity = $rows[0]['id'];
        DB::table('v2_server')->where('id', $child->id)->update(['show' => false]);
        self::assertSame([], $this->rows($parent));
        DB::table('v2_server')->where('id', $child->id)->update(['show' => true]);
        self::assertSame($identity, $this->rows($parent)[0]['id']);
        Carbon::setTestNow($now->copy()->addSeconds(2));
        self::assertSame([], $this->rows($parent));
    }
}
