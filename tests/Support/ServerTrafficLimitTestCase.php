<?php

namespace Tests\Support;

use App\Support\Setting;
use Carbon\Carbon;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

abstract class ServerTrafficLimitTestCase extends TestCase
{
    private Manager $db;
    private $previousDispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('app', $app);
        $app->instance('config', new Repository(['app' => ['timezone' => 'Asia/Shanghai']]));
        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $app->instance('db', $this->db->getDatabaseManager());
        $app->instance('cache', new CacheRepository(new ArrayStore()));
        $app->instance(Setting::class, new class extends Setting {
            public function __construct() {}
            public function get(string $key, mixed $default = null): mixed { return $default; }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->previousDispatcher = Model::getEventDispatcher();
        Model::unsetEventDispatcher();
        $this->db->schema()->create('v2_server', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name')->default('test-node');
            $table->string('type');
            $table->string('host');
            $table->integer('machine_id')->nullable();
            $table->integer('parent_id')->nullable();
            $table->integer('port')->default(443);
            $table->integer('server_port')->default(443);
            $table->string('rate')->default('1');
            $table->text('group_ids')->nullable();
            $table->boolean('show')->default(true);
            $table->boolean('enabled')->default(true);
            $table->boolean('auto_online')->default(false);
            $table->boolean('gfw_check_enabled')->default(true);
            $table->boolean('gfw_auto_hidden')->default(false);
            $table->boolean('parent_auto_hidden')->default(false);
            $table->bigInteger('parent_auto_action_at')->nullable();
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->boolean('traffic_limit_enabled')->default(false);
            $table->bigInteger('transfer_enable')->default(0);
            $table->integer('traffic_limit_reset_day')->default(1);
            $table->string('traffic_limit_reset_time')->default('00:00');
            $table->string('traffic_limit_timezone')->default('Asia/Shanghai');
            $table->bigInteger('traffic_limit_last_reset_at')->nullable();
            $table->bigInteger('traffic_limit_next_reset_at')->nullable();
            $table->bigInteger('traffic_limit_suspended_at')->nullable();
            $table->string('traffic_limit_status')->nullable();
            $table->bigInteger('created_at')->nullable();
            $table->bigInteger('updated_at')->nullable();
        });
        $this->db->schema()->create('v2_server_machine', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('token');
            $table->bigInteger('created_at')->nullable();
            $table->bigInteger('updated_at')->nullable();
        });
        $this->db->schema()->create('v2_stat_server', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('server_id');
            $table->string('server_type')->default('vmess');
            $table->string('record_type');
            $table->bigInteger('record_at');
            $table->bigInteger('u');
            $table->bigInteger('d');
            $table->bigInteger('created_at')->nullable();
            $table->bigInteger('updated_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->db->getDatabaseManager()->disconnect();
        if ($this->previousDispatcher !== null) Model::setEventDispatcher($this->previousDispatcher);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }
}
