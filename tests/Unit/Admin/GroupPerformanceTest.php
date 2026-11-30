<?php

namespace Tests\Unit\Admin;

use App\Http\Controllers\V2\Admin\PlanController;
use App\Http\Controllers\V2\Admin\Server\GroupController;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupPerformanceTest extends TestCase
{
    private Capsule $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();
        $connection = $this->db->getConnection();
        self::assertSame(':memory:', $connection->getDatabaseName());
        foreach ([
            'v2_server_group' => 'id integer primary key, name text',
            'v2_server' => 'id integer primary key, group_ids text',
            'v2_user' => 'id integer primary key, group_id integer, plan_id integer, expired_at integer',
            'v2_order' => 'id integer primary key, plan_id integer',
            'v2_plan' => 'id integer primary key, name text, sort integer, show integer, renew integer, sell integer, created_at integer, updated_at integer, group_id integer, prices text',
        ] as $table => $columns) {
            $connection->statement("create table $table ($columns)");
        }
    }

    public function test_group_counts_use_two_queries_including_serialization(): void
    {
        $db = $this->db->getConnection();
        $db->table('v2_server_group')->insert(array_map(fn ($id) => ['id' => $id, 'name' => "Group $id"], range(1, 30)));
        foreach (['[1,"1",2]', '["2","3"]', '[]', null] as $ids) {
            $db->table('v2_server')->insert(['group_ids' => $ids]);
        }
        $db->table('v2_user')->insert(['group_id' => 3]);
        $db->enableQueryLog();
        $controller = new class extends GroupController { use PerformanceJsonResponse; };
        $result = $controller->fetch(new Request())->getData(true)['data'];
        self::assertCount(2, $db->getQueryLog());
        self::assertSame(range(30, 1), array_column($result, 'id'));
        $byId = array_column($result, null, 'id');
        self::assertSame([1, 2, 1, 0], array_map(fn ($id) => $byId[$id]['server_count'], [1, 2, 3, 30]));
        self::assertSame(1, $byId[3]['users_count']);
    }

    public function test_plan_options_skip_relations_and_counts_without_changing_default(): void
    {
        $db = $this->db->getConnection();
        $db->table('v2_server_group')->insert(['id' => 1, 'name' => 'Group']);
        foreach ([1 => 2, 2 => 1] as $id => $sort) {
            $db->table('v2_plan')->insert(['id' => $id, 'name' => "Plan $id", 'sort' => $sort, 'group_id' => 1, 'show' => 1]);
        }
        $db->table('v2_user')->insert(['plan_id' => 1, 'expired_at' => null]);
        $db->table('v2_order')->insert(['plan_id' => 1]);
        $controller = new class extends PlanController { use PerformanceJsonResponse; };
        $db->enableQueryLog();
        $options = $controller->fetch(new Request(['view' => 'options']))->getData(true)['data'];
        self::assertSame([2, 1], array_column($options, 'id'));
        self::assertCount(1, $db->getQueryLog());
        self::assertDoesNotMatchRegularExpression('/count\s*\(|v2_user|v2_order|v2_server_group/i', $db->getQueryLog()[0]['query']);
        self::assertArrayNotHasKey('prices', $options[0]);
        self::assertArrayNotHasKey('users_count', $options[0]);
        $default = $controller->fetch(new Request())->getData(true)['data'][1];
        self::assertSame('Group', $default['group']['name']);
        foreach (['users_count', 'orders_count', 'active_users_count'] as $key) {
            self::assertSame(1, $default[$key]);
        }
    }
}

trait PerformanceJsonResponse
{
    public function success($data = null, $codeResponse = null): JsonResponse
    {
        return new JsonResponse(['data' => $data]);
    }
}
