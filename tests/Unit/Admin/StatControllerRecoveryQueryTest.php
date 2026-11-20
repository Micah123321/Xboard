<?php

namespace Tests\Unit\Admin;

use App\Http\Controllers\V2\Admin\StatController;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Isolated SQL regression: no Laravel bootstrap, environment, migrations or external services. */
class StatControllerRecoveryQueryTest extends TestCase
{
    private Manager $db;
    private mixed $previousContainer;
    private mixed $previousFacade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $container = new Container();
        $container->instance('config', new Repository());
        Container::setInstance($container);
        $this->db = new Manager($container);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $container->instance('db', $this->db->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $connection = $this->db->getConnection();
        $connection->statement('CREATE TABLE server_gfw_checks (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER, status TEXT, checked_at INTEGER, updated_at INTEGER)');
        $connection->statement('CREATE INDEX idx_gfw_server_id_id ON server_gfw_checks (server_id, id)');
        $connection->statement('CREATE INDEX idx_gfw_server_status_id ON server_gfw_checks (server_id, status, id)');
        $connection->statement('CREATE TABLE v2_server (id INTEGER PRIMARY KEY, type TEXT, gfw_check_enabled INTEGER)');
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_recovery_queries_remain_constant_as_node_count_grows(): void
    {
        $candidates = collect();
        for ($serverId = 1; $serverId <= 100; $serverId++) {
            $this->check($serverId, $serverId % 2 === 0 ? 'blocked' : 'normal');
            $this->check($serverId, 'pending');
            $this->check($serverId, 'checking');
            $candidates->push($this->check($serverId, 'normal'));
        }
        $connection = $this->db->getConnection();
        $connection->enableQueryLog();
        $this->assertSame(50, $this->invoke('countRecentRecoveredGfwNodes', $candidates));
        $this->assertCount(1, $connection->getQueryLog());
    }

    public function test_only_immediate_previous_final_status_counts_and_snapshot_is_stable(): void
    {
        $candidates = collect();
        foreach (['normal', 'partial', 'failed', 'skipped'] as $index => $status) {
            $serverId = $index + 1;
            $this->check($serverId, 'blocked');
            $this->check($serverId, $status);
            $candidates->push($this->check($serverId, 'normal'));
        }
        // No previous final status must not count as a recovery.
        $this->check(5, 'checking');
        $candidates->push($this->check(5, 'normal'));
        $this->check(6, 'blocked');
        $candidates->push($this->check(6, 'normal'));
        // A report arriving after the captured latest row must not change its predecessor.
        $this->check(6, 'normal');
        $this->check(7, 'blocked');
        $candidates->push($this->check(7, 'normal', time() - 90000));
        $this->check(8, 'blocked');
        $fallback = $this->check(8, 'normal');
        $fallback->checked_at = 0;
        $candidates->push($fallback);
        $this->check(9, 'blocked');
        $candidates->push($this->check(9, 'partial'));
        $this->assertSame(2, $this->invoke('countRecentRecoveredGfwNodes', $candidates));
    }

    public function test_no_candidates_do_not_issue_a_query(): void
    {
        $connection = $this->db->getConnection();
        $connection->enableQueryLog();
        $this->assertSame(0, $this->invoke('countRecentRecoveredGfwNodes', collect()));
        $this->assertSame(0, $this->invoke('countRecentRecoveredGfwNodes', collect([
            (object) ['status' => 'blocked'],
            (object) ['status' => 'normal', 'checked_at' => time() - 90000],
        ])));
        $this->assertCount(0, $connection->getQueryLog());
    }

    public function test_complete_distribution_keeps_disabled_nodes_and_nonfinal_reports_out(): void
    {
        $connection = $this->db->getConnection();
        foreach ([[1, 'vmess', 1], [2, 'trojan', 1], [3, 'vless', null], [4, 'tuic', 0], [5, 'vmess', 1]] as [$id, $type, $enabled]) {
            $connection->table('v2_server')->insert(['id' => $id, 'type' => $type, 'gfw_check_enabled' => $enabled]);
        }
        $this->check(1, 'blocked');
        $this->check(1, 'pending');
        $this->check(2, 'blocked');
        $this->check(2, 'normal');
        $this->check(2, 'checking');
        $this->check(3, 'blocked');
        $this->check(3, 'normal');
        $this->check(4, 'blocked');
        $this->check(4, 'normal');
        $this->check(5, 'blocked');
        $this->check(5, 'normal', time() - 90000);
        $this->check(999, 'blocked');
        $connection->enableQueryLog();
        $stats = $this->invoke('buildNodeGfwStats');
        $this->assertSame(1, $stats['blockedNodes']);
        $this->assertSame(2, $stats['recentRecoveredNodes']);
        $this->assertSame(86400, $stats['recoveryWindowSeconds']);
        $this->assertSame([['type' => 'vmess', 'count' => 1, 'percentage' => 100.0]], $stats['blockedProtocolDistribution']);
        $this->assertCount(2, $connection->getQueryLog());
    }

    private function check(int $serverId, string $status, ?int $checkedAt = null): object
    {
        $row = ['server_id' => $serverId, 'status' => $status, 'checked_at' => $checkedAt ?? time() - 60, 'updated_at' => time() - 60];
        $row['id'] = $this->db->getConnection()->table('server_gfw_checks')->insertGetId($row);
        return (object) $row;
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(StatController::class, $method))->invoke(new StatController(), ...$arguments);
    }
}
