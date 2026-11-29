<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\User\NoticeController;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Mockery;
use PHPUnit\Framework\TestCase;

class NoticePaginationTest extends TestCase
{
    private Manager $db;

    protected function setUp(): void
    {
        $app = new Container();
        Container::setInstance($app);
        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        Model::clearBootedModels();
        $factory = Mockery::mock(ResponseFactory::class);
        $factory->shouldReceive('make')->andReturnUsing(fn ($content, $status, $headers) => new Response($content, $status, $headers));
        $app->instance(ResponseFactory::class, $factory);
        $this->db->schema()->create('v2_notice', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('sort')->default(0);
            $table->boolean('show')->default(true);
            $table->boolean('popup')->default(false);
            $table->text('title');
        });
        for ($id = 1; $id <= 12; $id++) {
            $this->db->table('v2_notice')->insert(['id' => $id, 'title' => 'notice-' . $id, 'popup' => $id <= 6]);
        }
        $this->db->table('v2_notice')->insert(['id' => 13, 'title' => 'hidden', 'popup' => true, 'show' => false]);
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        Container::setInstance(null);
        Mockery::close();
        parent::tearDown();
    }

    public function test_popup_filter_applies_before_pagination_and_total(): void
    {
        $first = $this->fetch(['popup' => '1']);
        self::assertSame(6, $first['total']);
        self::assertSame([6, 5, 4, 3, 2], array_column($first['data'], 'id'));
        $second = $this->fetch(['popup' => 'true', 'current' => 2]);
        self::assertSame([1], array_column($second['data'], 'id'));
        self::assertSame([], $this->fetch(['popup' => '1', 'current' => 3])['data']);
    }

    public function test_history_keeps_existing_pagination_and_hidden_notice_rules(): void
    {
        $first = $this->fetch([]);
        self::assertSame(12, $first['total']);
        self::assertSame([12, 11, 10, 9, 8], array_column($first['data'], 'id'));
        self::assertSame($first, $this->fetch(['popup' => '0', 'current' => -1]));
        self::assertSame([2, 1], array_column($this->fetch(['current' => 3])['data'], 'id'));
    }

    private function fetch(array $query): array
    {
        $response = (new NoticeController())->fetch(Request::create('/api/v1/user/notice/fetch', 'GET', $query));
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
