<?php

namespace Tests\Unit;

use App\Jobs\ChildNodeTrafficBillingJob;
use App\Jobs\TrafficBillingJob;
use App\Jobs\StatUserJob;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Standalone synthetic fixture: no application bootstrap, .env, persistent DB or services. */
class TrafficBillingPerformanceTest extends TestCase
{
    private Manager $db;
    private mixed $previousContainer;
    private mixed $previousFacadeApplication;
    private const RECEIVED_AT = 1795953600;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository(['app' => ['timezone' => 'Asia/Shanghai']]));
        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('db.schema', $this->db->schema());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Log::swap(new \Psr\Log\NullLogger());
        Redis::swap(Mockery::mock()->shouldReceive('sadd')->andReturn(1)->getMock());
        $schema = $this->db->schema();
        foreach (['v2_user', 'v2_server'] as $name) {
            $schema->create($name, function (Blueprint $table): void {
                $table->integer('id')->primary();
                $table->bigInteger('u')->default(0);
                $table->bigInteger('d')->default(0);
                $table->bigInteger('t')->nullable();
                $table->string('updated_at')->nullable();
            });
        }
        (require __DIR__ . '/../../database/migrations/2026_08_28_000001_create_traffic_reports_table.php')->up();
        $schema->table('v2_traffic_report', function (Blueprint $table): void {
            $table->text('billing_snapshot')->nullable();
            $table->bigInteger('billed_at')->nullable();
        });
        (require __DIR__ . '/../../database/migrations/2026_11_30_000001_add_traffic_report_totals.php')->up();
        $schema->create('v2_access_report', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('node_id');
            $table->string('billing_report_id');
            $table->integer('settled_at')->nullable();
        });
        foreach (['v2_stat_user', 'v2_stat_server'] as $name) {
            $schema->create($name, function (Blueprint $table) use ($name): void {
                $table->increments('id');
                $table->integer('server_id');
                $table->string('server_type');
                $table->integer('record_at');
                $table->string('record_type');
                $table->bigInteger('u');
                $table->bigInteger('d');
                $table->integer('created_at');
                $table->integer('updated_at');
                if ($name === 'v2_stat_user') {
                    $table->integer('user_id');
                    $table->double('server_rate');
                    $table->unique(['user_id', 'server_rate', 'server_id', 'server_type', 'record_at', 'record_type'], 'stat_user_unique');
                } else {
                    $table->unique(['server_id', 'server_type', 'record_at']);
                }
            });
        }
        DB::table('v2_server')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->db->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function seedUsers(int $count): array
    {
        $data = [];
        for ($uid = $count; $uid > 0; $uid--) $data[$uid] = [3, 5];
        foreach (array_chunk(array_keys($data), 90) as $ids) {
            DB::table('v2_user')->insert(array_map(fn ($uid) => ['id' => $uid], $ids));
        }
        return $data;
    }

    private function job(array $data, string $id, int $node = 1, float $rate = 1.5): TrafficBillingJob
    {
        return new TrafficBillingJob(['id' => $node, 'type' => 'vmess', 'rate' => $rate], $data, 'vmess', self::RECEIVED_AT, $id);
    }

    public static function batchSizes(): array
    {
        return [[1], [90], [91], [1001]];
    }

    #[DataProvider('batchSizes')]
    public function test_sql_count_grows_by_chunks_and_retries_have_no_writes(int $users): void
    {
        $data = $this->seedUsers($users);
        $job = $this->job($data, 'large-report');
        // Keep the measured SQL independent of Eloquent's process-wide metadata cache.
        (new \App\Models\StatServer())->isFillable('u');
        $connection = DB::connection();
        $connection->enableQueryLog();
        self::assertTrue($job->settle());
        $queries = $connection->getQueryLog();
        $chunks = (int) ceil($users / TrafficBillingJob::WRITE_BATCH_SIZE);
        // Two schema queries are fixed overhead on SQLite; user SQL grows by chunks.
        self::assertCount(3 * $chunks + 8, $queries, json_encode(array_column($queries, 'query')));
        self::assertCount($chunks, array_filter($queries, fn ($q) => str_starts_with($q['query'], 'UPDATE "v2_user"')));
        self::assertCount($chunks, array_filter($queries, fn ($q) => str_starts_with($q['query'], 'insert into "v2_stat_user"')));
        foreach ($queries as $query) self::assertLessThanOrEqual(999, count($query['bindings']));
        $reads = array_values(array_filter($queries, fn ($q) => str_starts_with($q['query'], 'select "id" from "v2_user"')));
        self::assertSame(range(1, min($users, TrafficBillingJob::WRITE_BATCH_SIZE)), $reads[0]['bindings']);
        self::assertStringContainsString('order by "id" asc', $reads[0]['query']);
        self::assertSame($users * 4, (int) DB::table('v2_user')->sum('u'));
        self::assertSame($users * 7, (int) DB::table('v2_stat_user')->sum('d'));
        self::assertSame($users * 3, DB::table('v2_traffic_report')->value('raw_upload'));
        $connection->flushQueryLog();
        self::assertFalse(unserialize(serialize($job))->settle());
        self::assertCount(2, $connection->getQueryLog());
    }

    public static function serverDrivers(): array
    {
        return [
            ['mysql', \Illuminate\Database\MySqlConnection::class],
            ['pgsql', \Illuminate\Database\PostgresConnection::class],
        ];
    }

    #[DataProvider('serverDrivers')]
    public function test_server_dialects_compile_one_bound_additive_upsert_without_opening_a_database(string $driver, string $class): void
    {
        $connection = new $class(static function () {
            throw new \LogicException('SQL compilation must never open a database connection.');
        }, 'synthetic', 'fixture_', ['driver' => $driver]);
        // Laravel's pretend log quotes string bindings; use only the existing SQLite memory PDO.
        $connection->setReadPdo($this->db->getConnection('default')->getPdo());
        $manager = $this->db->getDatabaseManager();
        $manager->extend($driver, fn () => $connection);
        $this->db->addConnection(['driver' => $driver], 'grammar');
        $manager->setDefaultConnection('grammar');
        try {
            $job = new StatUserJob(['id' => 1, 'rate' => 1.5], [1 => [3, 5], 2 => [1, 1]], 'vmess', 'd', self::RECEIVED_AT);
            $queries = $connection->pretend(function () use ($job): void {
                (new \ReflectionMethod(StatUserJob::class, 'processUserStats'))->invoke($job, [1 => [3, 5], 2 => [1, 1]], self::RECEIVED_AT);
            });
            self::assertCount(1, $queries);
            self::assertCount(20, $queries[0]['bindings']);
            self::assertSame(7, $queries[0]['bindings'][1]);
            self::assertSame(4, $queries[0]['bindings'][7]);
            $grammar = $connection->getQueryGrammar();
            $incoming = $driver === 'pgsql' ? '"excluded"."u"' : 'VALUES(' . $grammar->wrap('u') . ')';
            self::assertStringContainsString($grammar->wrapTable('v2_stat_user') . '.' . $grammar->wrap('u') . ' + ' . $incoming, $queries[0]['query']);
            self::assertStringNotContainsString('fixture_excluded', $queries[0]['query']);
        } finally {
            $manager->setDefaultConnection('default');
        }
    }

    #[DataProvider('serverDrivers')]
    public function test_account_update_compiles_bigint_cases_and_monotonic_time_without_opening_a_database(string $driver, string $class): void
    {
        $connection = Mockery::mock($class)->makePartial();
        $connection->__construct(static function () {
            throw new \LogicException('SQL compilation must never open a database connection.');
        }, 'synthetic', 'fixture_', ['driver' => $driver]);
        $connection->setReadPdo($this->db->getConnection('default')->getPdo());
        $connection->shouldReceive('select')->once()->withArgs(function ($sql, $bindings): bool {
            self::assertStringContainsString('for update', $sql);
            self::assertSame([2, 1], $bindings);
            return true;
        })->andReturn([(object) ['id' => 1], (object) ['id' => 2]]);
        $manager = $this->db->getDatabaseManager();
        $manager->extend($driver, fn () => $connection);
        $this->db->addConnection(['driver' => $driver], 'account-grammar');
        $manager->setDefaultConnection('account-grammar');
        try {
            $data = [2 => [2147483649, 2147483650], 1 => [2147483648, 4294967296]];
            $job = new TrafficBillingJob(['id' => 1, 'rate' => '1'], $data, 'vmess', 2200000000, 'bigint-grammar');
            $rawSql = null;
            $connection->beforeExecuting(function ($sql) use (&$rawSql): void { $rawSql = $sql; });
            $queries = $connection->pretend(function () use ($job, $data): void {
                $charged = (new \ReflectionMethod(TrafficBillingJob::class, 'chargeUsers'))->invoke($job, $data);
                self::assertSame([2147483648, 4294967296], $charged[1]);
            });
            self::assertCount(1, $queries);
            self::assertSame([1, 2147483648, 2, 2147483649, 1, 4294967296, 2, 2147483650, 2200000000, 2200000000, 1, 2], $queries[0]['bindings']);
            $sql = $rawSql;
            self::assertSame(12, substr_count($sql, '?'));
            $grammar = $connection->getQueryGrammar();
            self::assertStringStartsWith('UPDATE ' . $grammar->wrapTable('v2_user'), $sql);
            $t = $grammar->wrap('t');
            self::assertStringContainsString("{$t} = CASE WHEN {$t} IS NULL OR {$t} < ? THEN ? ELSE {$t} END", $sql);
            self::assertSame($driver === 'pgsql' ? 2 : 0, substr_count($sql, 'ELSE CAST(0 AS BIGINT) END'));
            self::assertSame($driver === 'mysql' ? 2 : 0, substr_count($sql, 'ELSE 0 END'));
        } finally {
            $manager->setDefaultConnection('default');
        }
    }

    public function test_later_chunk_failure_rolls_back_all_sets_and_numeric_receipt_then_retries(): void
    {
        $data = $this->seedUsers(181);
        $job = $this->job($data, 'chunk-rollback');
        DB::unprepared("CREATE TRIGGER fail_chunk BEFORE INSERT ON v2_stat_user WHEN NEW.user_id = 91 BEGIN SELECT RAISE(ABORT, 'later chunk failed'); END");
        try {
            $job->settle();
            self::fail('Expected later chunk failure');
        } catch (\Illuminate\Database\QueryException $e) {
            self::assertStringContainsString('later chunk failed', $e->getMessage());
        }
        foreach (['v2_stat_user', 'v2_stat_server', 'v2_traffic_report'] as $table) self::assertSame(0, DB::table($table)->count());
        self::assertSame(0, (int) DB::table('v2_user')->sum('u'));
        self::assertSame(0, DB::table('v2_user')->whereNotNull('t')->count());
        DB::unprepared('DROP TRIGGER fail_chunk');
        self::assertTrue(unserialize(serialize($job))->settle());
        self::assertSame(181 * 4, (int) DB::table('v2_user')->sum('u'));
        self::assertSame(181 * 3, DB::table('v2_traffic_report')->value('raw_upload'));
    }

    public function test_child_groups_share_batched_writes_but_round_each_group_and_preserve_missing_user_snapshots(): void
    {
        $data = $this->seedUsers(91) + [999 => [7, 9]];
        $job = new ChildNodeTrafficBillingJob([
            $this->job($data, 'child-root', 1, 1.5),
            $this->job($data, 'child-two', 2, 0.5),
            $this->job($data, 'child-three', 3, 0),
        ]);
        $connection = DB::connection();
        $connection->enableQueryLog();
        $job->handle();
        $queries = $connection->getQueryLog();
        self::assertCount(6, array_filter($queries, fn ($q) => str_starts_with($q['query'], 'UPDATE "v2_user"')));
        self::assertCount(6, array_filter($queries, fn ($q) => str_starts_with($q['query'], 'insert into "v2_stat_user"')));
        self::assertSame(91 * 5, (int) DB::table('v2_user')->sum('u'));
        self::assertSame([280, 280, 280], DB::table('v2_traffic_report')->orderBy('node_id')->pluck('raw_upload')->all());
        foreach (DB::table('v2_traffic_report')->get() as $report) {
            $snapshot = json_decode($report->billing_snapshot, true);
            self::assertSame(0, $snapshot['users'][999]['billed_u']);
            self::assertSame(0, $snapshot['users'][999]['billed_d']);
        }
        unserialize(serialize($job))->handle();
        self::assertSame(3, DB::table('v2_traffic_report')->count());
        self::assertSame(91 * 5, (int) DB::table('v2_user')->sum('u'));
    }
}
