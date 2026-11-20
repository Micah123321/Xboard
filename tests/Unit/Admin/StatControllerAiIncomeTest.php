<?php

namespace Tests\Unit\Admin;

use App\Http\Controllers\V2\Admin\StatController;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

class StatControllerAiIncomeTest extends TestCase
{
    private Manager $database;
    private $previousContainer;
    private $previousFacade;
    private $previousResolver;
    private string $previousTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        $container = new Container();
        $container->instance('config', new Repository());
        Container::setInstance($container);
        // No application bootstrap, environment file, real storage or external services.
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->database->bootEloquent();
        $container->instance('db', $this->database->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        foreach ([
            'CREATE TABLE v2_order (created_at INTEGER, paid_at INTEGER, status INTEGER, total_amount INTEGER, commission_status INTEGER DEFAULT 0, invite_user_id INTEGER, commission_balance INTEGER DEFAULT 0)',
            'CREATE TABLE v2_ai_topup_orders (created_at INTEGER, paid_at INTEGER, status TEXT, issue_status TEXT, total_amount INTEGER, handling_amount INTEGER, amount_usd INTEGER)',
            'CREATE TABLE v2_stat (record_at INTEGER, record_type TEXT, paid_total INTEGER, paid_count INTEGER, commission_total INTEGER, commission_count INTEGER)',
            'CREATE TABLE v2_server (id INTEGER)',
            'CREATE TABLE v2_user (created_at INTEGER, t INTEGER, online_count INTEGER)',
            'CREATE TABLE v2_stat_server (record_at INTEGER, u INTEGER, d INTEGER)',
            'CREATE TABLE v2_ticket (status INTEGER, reply_status INTEGER)',
            'CREATE TABLE v2_commission_log (created_at INTEGER, get_amount INTEGER)',
        ] as $sql) {
            $this->database->getConnection()->statement($sql);
        }
    }

    protected function tearDown(): void
    {
        $this->database->getDatabaseManager()->disconnect();
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    public function test_dashboard_combines_paid_income_for_all_comparison_windows(): void
    {
        $dates = ['2026-09-01', '2026-10-01', '2026-11-01', '2026-11-19', '2026-11-20'];
        foreach ($dates as $index => $date) {
            $timestamp = strtotime($date);
            $this->subscription($timestamp, 1000);
            $this->topup($timestamp, ($index + 1) * 100, ['issue_status' => ['pending', 'failed', 'issued', 'redeemed', 'pending'][$index]]);
        }
        $today = strtotime('2026-11-20');
        $this->topup($today, 90000, ['status' => 'pending']);
        $this->topup($today, 80000, ['status' => 'cancelled']);
        $this->topup(strtotime('2026-11-20 12:00:00'), 70000);
        $this->topup(strtotime('2026-08-31'), 60000);
        $this->subscription($today, 50000, 0);
        $this->subscription($today, 40000, 2);
        $this->database->getConnection()->table('v2_order')->insert([
            'created_at' => strtotime('2026-08-01'), 'status' => 3, 'total_amount' => 100,
            'invite_user_id' => 1, 'commission_status' => 0, 'commission_balance' => 10,
        ]);

        $stats = $this->dashboardWindows();
        $this->assertSame(1500, $stats['todayIncome']);
        $this->assertSame(1400, $stats['yesterdayIncome']);
        $this->assertSame(4200, $stats['currentMonthIncome']);
        $this->assertSame(1200, $stats['lastMonthIncome']);
        $this->assertSame(1100, $stats['twoMonthsAgoIncome']);
        $this->assertSame(1, $stats['commissionPendingTotal']);
    }

    public function test_legacy_overview_includes_ai_income(): void
    {
        $timestamp = strtotime('today');
        $this->subscription($timestamp, 1000);
        $this->topup($timestamp, 250);
        $lastMonth = strtotime('-1 month', strtotime(date('Y-m-01')));
        $this->topup($lastMonth, 500);
        $data = (new StatController())->getOverride(new Request())['data'];
        $this->assertEquals(1250, $data['day_income']);
        $this->assertEquals(1250, $data['month_income']);
        $this->assertEquals(500, $data['last_month_income']);
    }

    public function test_trend_merges_historical_ai_payments_and_fills_missing_days_without_persisting(): void
    {
        $start = strtotime('2026-11-01');
        $this->daily($start, 1000, 2, 100, 1);
        $this->topup($start - 60, 300, ['paid_at' => $start]);
        $this->topup($start, 200, ['paid_at' => $start, 'issue_status' => 'failed']);
        $this->topup($start, 90000, ['status' => 'pending']);
        $this->topup($start, 80000, ['status' => 'cancelled']);
        $this->topup($start, 70000, ['paid_at' => null]);
        $this->topup($start, 60000, ['paid_at' => 0]);
        $this->topup($start, 500, ['paid_at' => strtotime('2026-11-02 23:59:59')]);
        $this->topup($start, 40000, ['paid_at' => strtotime('2026-11-03')]);
        $this->topup($start, 30000, ['paid_at' => $start - 1]);
        $filters = ['start_date' => '2026-11-01', 'end_date' => '2026-11-02'];
        $data = $this->trend($filters);
        $this->assertSame(['2026-11-01', '2026-11-02'], array_column($data['list'], 'date'));
        $this->assertSame([1500, 500], array_column($data['list'], 'paid_total'));
        $this->assertSame([4, 1], array_column($data['list'], 'paid_count'));
        $this->assertEquals(375, $data['list'][0]['avg_order_amount']);
        $this->assertSame(2000, $data['summary']['paid_total']);
        $this->assertSame(5, $data['summary']['paid_count']);
        $this->assertEquals(400, $data['summary']['avg_paid_amount']);
        $this->assertSame(100, $data['summary']['commission_total']);
        $this->assertSame(1, $data['summary']['commission_count']);
        $this->assertEquals(5, $data['summary']['commission_rate']);
        $this->assertSame($data, $this->trend($filters));
        $this->assertSame(1, $this->database->getConnection()->table('v2_stat')->count());
        $this->assertSame(1000, $this->database->getConnection()->table('v2_stat')->value('paid_total'));
        foreach (['paid_total' => [1500, 500], 'paid_count' => [4, 1], 'commission_total' => [100, 0], 'commission_count' => [1, 0]] as $type => $expected) {
            $this->assertSame($expected, array_column($this->trend($filters + ['type' => $type])['list'], 'value'));
        }
    }

    public function test_ai_only_history_sets_default_date_range_and_one_sided_filters(): void
    {
        $this->topup(strtotime('2026-11-01'), 100);
        $this->topup(strtotime('2026-11-03'), 300);
        $data = $this->trend();
        $this->assertSame('2026-11-01', $data['summary']['start_date']);
        $this->assertSame('2026-11-03', $data['summary']['end_date']);
        $this->assertSame(400, $data['summary']['paid_total']);
        $this->assertSame(300, $this->trend(['start_date' => '2026-11-02'])['summary']['paid_total']);
        $this->assertSame(100, $this->trend(['end_date' => '2026-11-02'])['summary']['paid_total']);
    }

    public function test_missing_ai_table_preserves_subscription_statistics(): void
    {
        $this->database->getConnection()->statement('DROP TABLE v2_ai_topup_orders');
        $this->subscription(strtotime('2026-11-20'), 1000);
        $this->daily(strtotime('2026-11-20'), 1000, 1);
        $this->assertSame(1000, $this->dashboardWindows()['todayIncome']);
        $this->assertSame(1000, $this->trend()['summary']['paid_total']);
    }

    public function test_empty_tables_return_zero_income_and_empty_trend(): void
    {
        $this->assertSame(0, $this->dashboardWindows()['currentMonthIncome']);
        $data = $this->trend(['start_date' => '2026-11-01', 'end_date' => '2026-11-20']);
        $this->assertSame([], $data['list']);
        $this->assertSame(0, $data['summary']['paid_total']);
        $this->assertSame(0, $data['summary']['avg_paid_amount']);
    }

    private function dashboardWindows(): array
    {
        $method = new \ReflectionMethod(StatController::class, 'queryDashboardOrderStats');
        return $method->invoke(new StatController(), ...array_map('strtotime', [
            '2026-11-20 12:00:00', '2026-11-20', '2026-11-19', '2026-11-01', '2026-10-01', '2026-09-01',
        ]));
    }

    private function trend(array $filters = []): array
    {
        $request = new class($filters) extends Request {
            public function validate(array $rules): array
            {
                return (new Factory(new Translator(new ArrayLoader(), 'en')))->make($this->all(), $rules)->validate();
            }
        };
        return (new StatController())->getOrder($request)['data'];
    }

    private function topup(int $timestamp, int $amount, array $overrides = []): void
    {
        $this->database->getConnection()->table('v2_ai_topup_orders')->insert(array_replace([
            'created_at' => $timestamp, 'paid_at' => $timestamp, 'status' => 'paid', 'issue_status' => 'pending',
            'total_amount' => $amount, 'handling_amount' => 99, 'amount_usd' => 900000,
        ], $overrides));
    }

    private function subscription(int $timestamp, int $amount, int $status = 3): void
    {
        $this->database->getConnection()->table('v2_order')->insert([
            'created_at' => $timestamp, 'paid_at' => $timestamp, 'status' => $status, 'total_amount' => $amount,
        ]);
    }

    private function daily(int $timestamp, int $amount, int $count, int $commission = 0, int $commissionCount = 0): void
    {
        $this->database->getConnection()->table('v2_stat')->insert([
            'record_at' => $timestamp, 'record_type' => 'd', 'paid_total' => $amount, 'paid_count' => $count,
            'commission_total' => $commission, 'commission_count' => $commissionCount,
        ]);
    }
}
