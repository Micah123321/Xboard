<?php

namespace Tests\Unit;

use App\Exceptions\NodeUpdateException;
use App\Models\NodeUpdateRecord;
use App\Models\ServerMachine;
use App\Models\Setting;
use App\Services\NodeUpdate\NodeUpdateService;
use App\Services\NodeUpdate\Protocol;
use App\Services\NodeUpdate\ReleaseSourceService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

class NodeUpdateServiceTest extends TestCase
{
    private Manager $db;
    private NodeUpdateService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $app=new Container(); Container::setInstance($app); $app->instance('app',$app);
        $app->instance('config',new Repository(['app'=>['timezone'=>'UTC']]));
        $app->instance('events',new Dispatcher($app));
        $this->db=new Manager($app);
        $this->db->addConnection(['driver'=>'sqlite','database'=>':memory:','foreign_key_constraints'=>true]);
        $this->db->setAsGlobal(); $this->db->bootEloquent(); Model::clearBootedModels();
        $app->instance('db',$this->db->getDatabaseManager());
        $app->bind('db.schema',fn()=>$this->db->schema());
        $app->instance('encrypter',new Encrypter(str_repeat('k',32),'AES-256-CBC'));
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($app);
        Carbon::setTestNow(Carbon::parse('2026-08-29T12:00:00Z'));
        $schema=$this->db->schema();
        $schema->create('v2_server_machine',function(Blueprint $t) {
            $t->increments('id'); $t->string('token'); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        $schema->create('v2_server',function(Blueprint $t) {
            $t->increments('id'); $t->string('name')->default('Fixture node'); $t->unsignedInteger('machine_id')->nullable(); $t->boolean('enabled')->default(true); $t->timestamps();
        });
        $schema->create('v2_settings',function(Blueprint $t) {
            $t->increments('id'); $t->string('name')->unique(); $t->text('value'); $t->timestamps();
        });
        (require __DIR__.'/../../database/migrations/2026_08_29_000001_create_node_update_tables.php')->up();
        (require __DIR__.'/../../database/migrations/2026_10_12_000001_add_node_update_latest_policies.php')->up();
        Cache::swap(new CacheRepository(new ArrayStore()));
        $this->resetHttp();
        DB::table('v2_settings')->insert(['name'=>'server_token','value'=>'legacy-fixture-credential']);
        for ($n=1;$n<=6;$n++) {
            DB::table('v2_server_machine')->insert(['id'=>$n,'token'=>'machine-'.$n,'is_active'=>true]);
            DB::table('v2_server')->insert(['id'=>$n,'machine_id'=>$n,'enabled'=>true]);
        }
        $this->service=new NodeUpdateService(); $app->instance(NodeUpdateService::class,$this->service);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(); $this->db->getDatabaseManager()->disconnect();
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(null); Model::clearBootedModels();
        Container::setInstance(null); parent::tearDown();
    }

    private function resetHttp(): void
    {
        // Fakes must not initialize a real network transport, even without cURL installed.
        Http::swap(new class extends Factory {
            protected function newPendingRequest()
            {
                return parent::newPendingRequest()->setHandler(static function () {
                    throw new \LogicException('Unexpected HTTP request in node update tests');
                });
            }
        });
        Http::preventStrayRequests();
    }

    private function admin(string $path,array $d=[],string $method='POST',?string $key=null): array
    {
        return $this->service->admin(1,$method,$path,$d,$key??(string)Str::uuid());
    }

    private function error(string $code,callable $action,int $status=409): NodeUpdateException
    {
        try { $action(); self::fail('Expected '.$code); }
        catch (NodeUpdateException $e) { self::assertSame($code,$e->errorCode); self::assertSame($status,$e->status); return $e; }
    }

    private function release(string $version='v1.2.3',array $arches=['amd64']): array
    {
        $artifacts=[];
        foreach ($arches as $arch) foreach (['mi-node','xbctl'] as $component) $artifacts[]=[
            'arch'=>$arch,'component'=>$component,'https_url'=>'https://downloads.example.test/'.$version.'/'.$arch.'/'.$component,
            'sha256'=>str_repeat($component==='mi-node'?'a':'b',64),'size_bytes'=>1024,
        ];
        return $this->admin('releases',['version'=>$version,'os'=>'linux','min_agent_protocol'=>1,'artifacts'=>$artifacts]);
    }

    private function enrollment(int $machine=1,?array $scope=null): array
    {
        $scope??=['kind'=>'machine','machine_id'=>$machine];
        $ticket=$this->admin('enrollments',['scope'=>$scope]);
        $request=['protocol_version'=>1,'enrollment_id'=>$ticket['enrollment_id'],'enrollment_secret'=>$ticket['enrollment_secret'],
            'installation_id'=>(string)Str::uuid(),'agent_token'=>Protocol::token(),
            'auth'=>$scope['kind']==='machine'?['kind'=>'machine','machine_id'=>$machine,'token'=>'machine-'.$machine]:['kind'=>'legacy','token'=>'legacy-fixture-credential']];
        $this->service->enroll($request);
        return ['id'=>$request['installation_id'],'token'=>$request['agent_token'],'request'=>$request];
    }

    public function testLegacyInstallationSurvivesAutomaticSameHostBinding(): void
    {
        DB::table('v2_server')->whereIn('id', [1, 2])->update(['machine_id' => null]);
        $scope = ['kind' => 'legacy', 'node_ids' => [1, 2]];
        $installation = $this->enrollment(1, $scope);
        $this->service->poll($installation['token'], $this->report($installation));
        $before = $this->service->q('installations')->findOrFail($installation['id']);

        DB::table('v2_server')->whereIn('id', [1, 2])->update(['machine_id' => 1]);
        $this->service->validateScope($scope);
        $this->service->poll($installation['token'], $this->report($installation));
        $after = $this->service->q('installations')->findOrFail($installation['id']);
        self::assertSame($before->id, $after->id);
        self::assertSame($before->scope, $after->scope);
        self::assertSame($before->revision, $after->revision);
        self::assertNull($after->revoked_at);
    }

    private function report(array $i,array $overrides=[]): array
    {
        return array_replace(['protocol_version'=>1,'installation_id'=>$i['id'],'versions'=>['mi_node'=>'v1.2.2','xbctl'=>'v1.2.2'],
            'installed_sha256'=>['mi_node'=>str_repeat('c',64),'xbctl'=>str_repeat('d',64)],
            'runtime'=>['os'=>'linux','arch'=>'amd64','init'=>'systemd','container'=>false],
            'capability'=>['status'=>'supported','reason'=>null],'active_attempt'=>null],$overrides);
    }

    private function prepare(int $count=1,int $max=5,int $threshold=1): array
    {
        $r=$this->release();
        $this->admin('settings',['enabled'=>true,'max_concurrency'=>$max,'revision'=>1],'PATCH');
        $installations=[];
        for ($n=1;$n<=$count;$n++) {
            $i=$this->enrollment($n);
            $this->service->poll($i['token'],$this->report($i));
            $this->admin('installations/'.$i['id'].'/policy',['enabled'=>true,'target_release_id'=>$r['id'],'revision'=>1],'PATCH');
            $installations[]=$i;
        }
        $b=$this->admin('batches',['release_id'=>$r['id'],'installation_ids'=>array_column($installations,'id'),'max_concurrency'=>$max,'fail_pause_after'=>$threshold]);
        $tasks=[];
        foreach ($installations as $i) $tasks[]=$this->service->q('tasks')->where('installation_id',$i['id'])->first()->id;
        return [$installations,$r,$b,$tasks];
    }

    private function claim(array $i,string $task,?string $claim=null): array
    {
        return $this->service->claim($i['token'],$task,['installation_id'=>$i['id'],'claim_id'=>$claim??(string)Str::uuid(),'policy_revision'=>2]);
    }

    private function event(array $i,string $task,array $a,int $seq,string $state,?string $code=null): array
    {
        return ['installation_id'=>$i['id'],'attempt_id'=>$a['attempt_id'],'lease_token'=>$a['lease_token'],'seq'=>$seq,'state'=>$state,
            'occurred_at'=>'2026-08-29T12:00:00Z','code'=>$code,'message'=>null,
            'observed_versions'=>['mi_node'=>$state==='succeeded'?'v1.2.3':'v1.2.2','xbctl'=>$state==='succeeded'?'v1.2.3':'v1.2.2']];
    }

    private function send(array $i,string $task,array $a,int $seq,string $state,?string $code=null): array
    {
        return $this->service->event($i['token'],$task,$this->event($i,$task,$a,$seq,$state,$code));
    }

    private function installing(array $i,string $task,array $a): void
    {
        $this->send($i,$task,$a,1,'downloading');
        $this->send($i,$task,$a,2,'verifying_artifacts');
        $this->send($i,$task,$a,3,'installing');
    }

    private function growQueuedBatch(string $batchId, int $count): void
    {
        $task = $this->service->q('tasks')->where('batch_id', $batchId)->first()->getAttributes();
        $installation = $this->service->find('installations', $task['installation_id'])->getAttributes();
        $installation['active_task_id'] = null;
        $task['state'] = 'queued'; $task['last_phase'] = null;
        for ($n = 0; $n < $count; $n++) {
            $installation['id'] = (string) Str::uuid();
            $installation['token_hash'] = hash('sha256', $installation['id']);
            DB::table('v2_node_update_installations')->insert($installation);
            $task['id'] = (string) Str::uuid(); $task['installation_id'] = $installation['id'];
            DB::table('v2_node_update_tasks')->insert($task);
        }
    }

    private function queriesDuring(callable $action): array
    {
        $connection = $this->db->getConnection();
        $connection->flushQueryLog(); $connection->enableQueryLog();
        try {
            $action();
            return $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog(); $connection->flushQueryLog();
        }
    }

    public function testCoverageExcludesInvalidLegacyScopeWithoutWritingRevocation(): void
    {
        DB::table('v2_server')->whereIn('id', [1,2])->update(['machine_id'=>null]);
        $i = $this->enrollment(1, ['kind'=>'legacy','node_ids'=>[1,2]]);
        DB::table('v2_server')->where('id', 2)->update(['enabled'=>false]);
        self::assertSame('bootstrap_required', $this->admin('coverage', ['node_id'=>1], 'GET')['status']);
        self::assertNull($this->service->find('installations', $i['id'])->revoked_at);
    }

    public function testBatchSummaryRefreshesStateAndCountsFromOneStatement(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare();
        $stale = $this->service->find('batches', $batch['id']);
        $a = $this->claim($ii[0], $tasks[0]);
        $this->send($ii[0], $tasks[0], $a, 1, 'failed', 'download_failed');
        $summary = $this->service->dto('batches', $stale);
        self::assertSame('completed', $summary['state']);
        self::assertNotNull($summary['finished_at']);
        self::assertSame(1, $summary['counts']['failed']);
    }

    public function testProgressReadsAndPreviewNeverWriteOrSweepExpiredTasks(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare(2);
        $this->claim($ii[0], $tasks[0]);
        Carbon::setTestNow(now()->addSeconds(121));
        $queries = $this->queriesDuring(function () use ($ii,$release,$batch,$tasks) {
            foreach (['settings','releases','release-source','installations','batches',
                'batches/'.$batch['id'],'batches/'.$batch['id'].'/tasks','tasks/'.$tasks[0].'/events'] as $path) {
                $this->admin($path, [], 'GET');
            }
            $this->admin('batches/preview', ['release_id'=>$release['id'],'installation_ids'=>[$ii[1]['id']]]);
        });
        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/^select /i', $query['query']);
            self::assertStringNotContainsString('for update', strtolower($query['query']));
        }
        self::assertSame('claimed', $this->service->find('tasks', $tasks[0])->state);
        $this->service->maintain();
        self::assertSame('uncertain', $this->service->find('tasks', $tasks[0])->state);
    }

    public function testAgentQueryCostStaysBoundedWhenBatchGrows(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare();
        $i = $ii[0]; $a = $this->claim($i, $tasks[0]);
        $poll = fn() => $this->service->poll($i['token'], $this->report($i));
        $heartbeat = fn() => $this->service->heartbeat($i['token'], $tasks[0],
            ['installation_id'=>$i['id'],'attempt_id'=>$a['attempt_id'],'lease_token'=>$a['lease_token']]);
        $smallPoll = count($this->queriesDuring($poll));
        $smallHeartbeat = count($this->queriesDuring($heartbeat));
        $this->growQueuedBatch($batch['id'], 500);
        self::assertLessThanOrEqual($smallPoll + 2, count($this->queriesDuring($poll)));
        self::assertLessThanOrEqual($smallHeartbeat + 2, count($this->queriesDuring($heartbeat)));
        foreach ($this->queriesDuring($heartbeat) as $query) {
            self::assertStringNotContainsString('group by', strtolower($query['query']));
            self::assertLessThan(50, count($query['bindings']));
        }
        $eventQueries = $this->queriesDuring(fn() => $this->send($i, $tasks[0], $a, 1, 'downloading'));
        self::assertLessThan(45, count($eventQueries));
        $readQueries = $this->queriesDuring(fn() => $this->admin('batches', [], 'GET'));
        self::assertLessThan(20, count($readQueries));
        $maintenance = $this->queriesDuring(fn() => $this->service->maintain());
        foreach ($maintenance as $query) self::assertLessThan(50, count($query['bindings']));
        $aggregates = array_filter($maintenance, fn($q) => str_contains(strtolower($q['query']), 'group by "state"'));
        self::assertCount(0, $aggregates);
        self::assertSame(500, $this->service->counts($batch['id'])['queued']);
    }

    public function testAnotherInstallationClaimPersistsExpiryAndBlocksPausedBatch(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare(2, 2);
        $this->claim($ii[0], $tasks[0]);
        Carbon::setTestNow(now()->addSeconds(121));
        $this->error('policy_changed', fn() => $this->claim($ii[1], $tasks[1]));
        self::assertSame('uncertain', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame($tasks[0], $this->service->find('installations', $ii[0]['id'])->active_task_id);
        self::assertSame('paused', $this->service->find('batches', $batch['id'])->state);
        self::assertSame('queued', $this->service->find('tasks', $tasks[1])->state);
    }

    public function testExpiredTaskInAnotherBatchStillOccupiesGlobalCapacity(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare(2, 1);
        $other = $this->service->find('batches', $batch['id'])->getAttributes();
        $other['id'] = (string) Str::uuid();
        DB::table('v2_node_update_batches')->insert($other);
        DB::table('v2_node_update_tasks')->where('id', $tasks[1])->update(['batch_id'=>$other['id']]);
        $this->claim($ii[0], $tasks[0]);
        Carbon::setTestNow(now()->addSeconds(121));
        $this->error('capacity_exhausted', fn() => $this->claim($ii[1], $tasks[1]));
        self::assertSame('uncertain', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame('paused', $this->service->find('batches', $batch['id'])->state);
        self::assertSame('running', $this->service->find('batches', $other['id'])->state);
    }

    public function testCurrentFollowerPollDoesNotScanOthersAndMaintenanceStillQueuesThem(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare(2);
        $this->admin('batches/'.$batch['id'].'/cancel');
        $this->admin('installations/policies', ['enabled'=>true,'installations'=>array_map(fn($i)=>['id'=>$i['id'],'revision'=>2], $ii)], 'PATCH');
        // Cancellation due to disabled policy permits this version to be queued again.
        DB::table('v2_node_update_tasks')->update(['code'=>'policy_disabled']);
        $current = $this->report($ii[0], ['versions'=>['mi_node'=>'v1.2.3','xbctl'=>'v1.2.3'],
            'installed_sha256'=>['mi_node'=>str_repeat('a',64),'xbctl'=>str_repeat('b',64)]]);
        $queries = $this->queriesDuring(fn() => $this->service->poll($ii[0]['token'], $current));
        self::assertLessThan(20, count($queries));
        self::assertSame(1, $this->service->q('batches')->count());
        $this->service->maintain();
        self::assertSame(2, $this->service->q('batches')->count());
        $queued = $this->service->q('tasks')->where('state','queued')->get();
        self::assertCount(1, $queued); self::assertSame($ii[1]['id'], $queued[0]->installation_id);
    }

    public function testSimultaneousExpiryStillStopsUnexpiredPreinstallWork(): void
    {
        [$ii,$release,$batch,$tasks] = $this->prepare(3, 3);
        $this->claim($ii[0], $tasks[0]); $this->claim($ii[1], $tasks[1]);
        Carbon::setTestNow(now()->addSeconds(60));
        $a = $this->claim($ii[2], $tasks[2]);
        Carbon::setTestNow(now()->addSeconds(61));
        $heartbeat = $this->service->heartbeat($ii[2]['token'], $tasks[2],
            ['installation_id'=>$ii[2]['id'],'attempt_id'=>$a['attempt_id'],'lease_token'=>$a['lease_token']]);
        self::assertFalse($heartbeat['allow_start']);
        foreach (array_slice($tasks, 0, 2) as $task) self::assertSame('uncertain', $this->service->find('tasks', $task)->state);
        $pending = $this->service->find('tasks', $tasks[2]);
        self::assertSame('claimed', $pending->state);
        self::assertTrue($pending->cancel_requested); self::assertSame('batch_paused', $pending->code);
    }

    public function testBatchAndTaskSummariesExposeVersionNodesAndFullCountsWithoutCredentials(): void
    {
        [$installations,$release,$batch,$tasks] = $this->prepare(4);
        DB::table('v2_server')->where('id',1)->update(['name'=>'US fixture node']);
        $listed = $this->admin('batches', [], 'GET')['items'][0];
        self::assertSame($release['version'], $listed['release_version']);
        self::assertSame(4, $listed['installation_count']);
        self::assertSame(4, $listed['counts']['queued']);
        self::assertCount(3, $listed['targets']);
        $detail = $this->admin('batches/'.$batch['id'].'/tasks', [], 'GET');
        $first = collect($detail['items'])->firstWhere('installation_id',$installations[0]['id']);
        self::assertSame($release['version'],$first['target_version']);
        self::assertSame(['kind'=>'machine','machine_id'=>1],$first['installation']['scope']);
        self::assertSame([['id'=>1,'name'=>'US fixture node']],$first['installation']['nodes']);
        self::assertTrue($first['installation']['online']);
        self::assertSame('2026-08-29T12:00:00Z',$first['installation']['last_seen_at']);
        foreach ($installations as $installation) self::assertStringNotContainsString($installation['token'],json_encode([$listed,$detail]));
        $this->admin('batches/'.$batch['id'].'/cancel');
        $canceled = $this->admin('batches/'.$batch['id'], [], 'GET');
        self::assertSame(4,$canceled['counts']['canceled']);
        self::assertSame(0,$canceled['counts']['succeeded']);
        self::assertSame(4,$canceled['installation_count']);
    }

    public function testInstallationNodePreviewIsBoundedAndOfflineStatusUsesAgentReport(): void
    {
        [$installations,$release,$batch] = $this->prepare();
        for ($id=7; $id<=11; $id++) DB::table('v2_server')->insert(['id'=>$id,'machine_id'=>1,'enabled'=>true,'name'=>'Node '.$id]);
        Carbon::setTestNow(now()->addSeconds(181));
        $detail = $this->admin('batches/'.$batch['id'].'/tasks', [], 'GET')['items'][0]['installation'];
        self::assertSame(6,$detail['node_count']);
        self::assertCount(3,$detail['nodes']);
        self::assertFalse($detail['online']);
        self::assertSame('2026-08-29T12:00:00Z',$detail['last_seen_at']);
    }

    public function testManifestImportIsIdempotentAndNeverRewritesOrUnrevokesARelease(): void
    {
        $release = $this->release();
        $data = array_intersect_key($release, array_flip(['version','os','min_agent_protocol','artifacts']));
        $data['artifacts'] = array_reverse($data['artifacts']);
        self::assertSame($release['id'], $this->service->importRelease($data)['id']);
        self::assertSame(1, $this->service->q('releases')->count());
        $bad = $data; $bad['artifacts'][0]['size_bytes']++;
        $this->error('version_conflict', fn() => $this->service->importRelease($bad));
        $this->admin('releases/'.$release['id'].'/revoke');
        self::assertNotNull($this->service->importRelease($data)['revoked_at']);
        self::assertNull($this->service->latestRelease());
    }

    public function testLatestUsesNumericVersionOrderAndCompatibleArchitecture(): void
    {
        $this->release('v1.9.99');
        $latest = $this->release('v1.10.0', ['amd64','arm64']);
        $this->release('v1.2.3');
        self::assertSame($latest['id'], $this->service->latestRelease('arm64')->id);
        self::assertSame('v1.10.0', $this->admin('releases', [], 'GET')['items'][0]['version']);
        $this->admin('releases/'.$latest['id'].'/revoke');
        self::assertNull($this->service->latestRelease('arm64'));
        self::assertSame('v1.9.99', $this->service->latestRelease('amd64')->version);
    }

    public function testManualLatestRunsWhileAutomaticUpdatesRemainDisabled(): void
    {
        $release = $this->release(); $installation = $this->enrollment();
        $this->service->poll($installation['token'], $this->report($installation));
        $key = (string) Str::uuid();
        $batch = $this->admin('installations/'.$installation['id'].'/update-latest', [], 'POST', $key);
        self::assertTrue($batch['manual']);
        self::assertSame($batch, $this->admin('installations/'.$installation['id'].'/update-latest', [], 'POST', $key));
        $poll = $this->service->poll($installation['token'], $this->report($installation));
        self::assertFalse($poll['global_enabled']); self::assertFalse($poll['policy']['enabled']);
        self::assertTrue($poll['candidate']['manual']);
        $task = $poll['candidate']['task_id'];
        $claim = $this->service->claim($installation['token'], $task, ['installation_id'=>$installation['id'], 'claim_id'=>(string)Str::uuid(), 'policy_revision'=>1]);
        $this->installing($installation, $task, $claim);
        $this->send($installation, $task, $claim, 4, 'verifying');
        self::assertSame('succeeded', $this->send($installation, $task, $claim, 5, 'succeeded')['state']);
        self::assertFalse($this->admin('settings', [], 'GET')['enabled']);
        self::assertFalse($this->service->find('installations', $installation['id'])->policy_enabled);
    }

    public function testFollowLatestQueuesWithoutManualBatchAndSupersedesUnclaimedTarget(): void
    {
        $installation = $this->enrollment(); $release = $this->release();
        $this->service->poll($installation['token'], $this->report($installation));
        $this->admin('installations/'.$installation['id'].'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
        self::assertNull($this->service->poll($installation['token'], $this->report($installation))['candidate']);
        $this->admin('settings', ['enabled'=>true,'max_concurrency'=>5,'revision'=>1], 'PATCH');
        $poll = $this->service->poll($installation['token'], $this->report($installation));
        self::assertSame($release['id'], $poll['candidate']['release_id']);
        self::assertFalse($poll['candidate']['manual']);
        self::assertSame(1, $this->service->q('tasks')->count());
        $newer = $this->release('v1.2.4');
        $again = $this->service->poll($installation['token'], $this->report($installation));
        self::assertSame($newer['id'], $again['candidate']['release_id']);
        self::assertSame(2, $this->service->q('tasks')->count());
        self::assertSame('release_superseded', $this->service->find('tasks', $poll['candidate']['task_id'])->code);
        $next = $this->service->poll($installation['token'], $this->report($installation));
        self::assertSame($again['candidate'], $next['candidate']);
    }

    private function automaticRollout(int $count = 2): array
    {
        $release = $this->release(); $installations = [];
        for ($n = 1; $n <= $count; $n++) {
            $i = $this->enrollment($n);
            $this->service->poll($i['token'], $this->report($i));
            $this->admin('installations/'.$i['id'].'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
            $installations[] = $i;
        }
        $this->admin('settings', ['enabled'=>true,'max_concurrency'=>5,'revision'=>1], 'PATCH');
        $this->service->maintain();
        $batch = $this->service->q('batches')->first(); $tasks = [];
        foreach ($installations as $i) $tasks[] = $this->service->q('tasks')->where('installation_id', $i['id'])->first()->id;
        return [$installations, $release, $batch, $tasks];
    }

    private function claimAutomatic(array $installation, string $task): array
    {
        return $this->service->claim($installation['token'], $task, ['installation_id'=>$installation['id'],
            'claim_id'=>(string) Str::uuid(), 'policy_revision'=>$this->service->find('tasks', $task)->policy_revision]);
    }

    public function testPausedAutomaticBatchIsSupersededAfterNewRelease(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout();
        $attempt = $this->claimAutomatic($ii[0], $tasks[0]);
        $this->send($ii[0], $tasks[0], $attempt, 1, 'failed', 'download_failed');
        self::assertSame('paused', $batch->fresh()->state);
        $this->service->maintain();
        self::assertSame(2, $this->service->q('tasks')->count());
        $new = $this->release('v1.2.4');
        $this->service->maintain();
        self::assertSame('completed', $batch->fresh()->state);
        self::assertNotNull($batch->fresh()->finished_at);
        self::assertSame('failed', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame('release_superseded', $this->service->find('tasks', $tasks[1])->code);
        foreach ($ii as $i) {
            $poll = $this->service->poll($i['token'], $this->report($i));
            self::assertSame($new['id'], $poll['candidate']['release_id']);
        }
        $this->service->maintain();
        self::assertSame(4, $this->service->q('tasks')->count());
        $events = $this->service->q('events')->where('task_id', $tasks[1])->get()->pluck('payload');
        self::assertSame('release_superseded', $events->last()['code']);
        self::assertSame('Superseded by v1.2.4', $events->last()['message']);
        $this->error('task_claimed', fn() => $this->claimAutomatic($ii[1], $tasks[1]));
    }

    public function testSupersessionDoesNotCancelClaimedOrDownloadingAttempts(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout(4);
        $attempts = [];
        for ($n = 0; $n < 3; $n++) $attempts[$n] = $this->claimAutomatic($ii[$n], $tasks[$n]);
        $this->send($ii[1], $tasks[1], $attempts[1], 1, 'downloading');
        $this->send($ii[2], $tasks[2], $attempts[2], 1, 'downloading');
        $this->send($ii[2], $tasks[2], $attempts[2], 2, 'verifying_artifacts');
        $this->release('v1.2.4');
        $this->service->maintain();
        foreach (['claimed','downloading','verifying_artifacts'] as $n => $state) {
            $task = $this->service->find('tasks', $tasks[$n]);
            self::assertSame($state, $task->state);
            self::assertFalse($task->cancel_requested);
            self::assertSame($old['id'], $this->service->find('installations', $ii[$n]['id'])->target_release_id);
        }
        self::assertSame('release_superseded', $this->service->find('tasks', $tasks[3])->code);
        $this->send($ii[2], $tasks[2], $attempts[2], 3, 'installing');
        self::assertSame('installing', $this->service->find('tasks', $tasks[2])->state);
        self::assertSame(1, $this->service->q('batches')->count());
    }

    public function testSupersessionPreservesInflightAttemptAndUncertainCapacity(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout();
        $attempt = $this->claimAutomatic($ii[0], $tasks[0]);
        $this->installing($ii[0], $tasks[0], $attempt);
        $revision = $this->service->find('installations', $ii[0]['id'])->policy_revision;
        $lease = $this->service->find('attempts', $attempt['attempt_id'])->getAttributes();
        $new = $this->release('v1.2.4');
        $this->service->maintain();
        self::assertSame('installing', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame($lease, $this->service->find('attempts', $attempt['attempt_id'])->getAttributes());
        self::assertSame('release_superseded', $this->service->find('tasks', $tasks[1])->code);
        self::assertSame(1, $this->service->q('batches')->count());
        Carbon::setTestNow(now()->addSeconds(121));
        $this->service->maintain();
        self::assertSame('uncertain', $this->service->find('tasks', $tasks[0])->state);
        $installation = $this->service->find('installations', $ii[0]['id']);
        self::assertSame($revision, $installation->policy_revision);
        self::assertSame($old['id'], $installation->target_release_id);
        self::assertSame($tasks[0], $installation->active_task_id);
        $status = $this->admin('settings', [], 'GET')['scheduler'];
        self::assertSame('task_uncertain', $status['blockers'][0]['reason']);
        self::assertSame(1, $status['blockers'][0]['uncertain']);
        self::assertNull($this->service->poll($ii[1]['token'], $this->report($ii[1]))['candidate']);
        $this->send($ii[0], $tasks[0], $attempt, 4, 'verifying');
        $this->send($ii[0], $tasks[0], $attempt, 5, 'succeeded');
        self::assertSame('completed', $batch->fresh()->state);
        self::assertSame($new['id'], $this->service->poll($ii[1]['token'], $this->report($ii[1]))['candidate']['release_id']);
    }

    public function testSupersessionRequiresCompatibleNonRevokedNewerRelease(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout(1);
        $this->admin('batches/'.$batch->id.'/pause');
        $this->release('v1.2.4', ['arm64']);
        $revoked = $this->release('v1.2.5');
        $this->admin('releases/'.$revoked['id'].'/revoke');
        $this->service->maintain();
        self::assertSame('queued', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame('paused', $batch->fresh()->state);
        $new = $this->release('v1.2.6');
        $poll = $this->service->poll($ii[0]['token'], $this->report($ii[0]));
        self::assertSame($new['id'], $poll['candidate']['release_id']);
    }

    public function testRevokingNewReleaseAllowsUnattemptedSupersededReleaseAgain(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout(1);
        $this->admin('batches/'.$batch->id.'/pause');
        $new = $this->release('v1.2.4');
        $this->service->maintain();
        self::assertSame('release_superseded', $this->service->find('tasks', $tasks[0])->code);
        $this->admin('releases/'.$new['id'].'/revoke');
        $poll = $this->service->poll($ii[0]['token'], $this->report($ii[0]));
        self::assertSame($old['id'], $poll['candidate']['release_id']);
        self::assertSame(3, $this->service->q('tasks')->count());
        $this->service->maintain();
        self::assertSame(3, $this->service->q('tasks')->count());
    }

    public function testMaintenanceClosesOldQueueWhenNodeAlreadyRunsNewRelease(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout(1);
        $this->admin('batches/'.$batch->id.'/pause');
        $new = $this->release('v1.2.4');
        $report = $this->report($ii[0], ['versions'=>['mi_node'=>'v1.2.4','xbctl'=>'v1.2.4'],
            'installed_sha256'=>['mi_node'=>str_repeat('a',64),'xbctl'=>str_repeat('b',64)]]);
        self::assertNull($this->service->poll($ii[0]['token'], $report)['candidate']);
        $this->service->maintain();
        self::assertSame('release_superseded', $this->service->find('tasks', $tasks[0])->code);
        self::assertSame('completed', $batch->fresh()->state);
        self::assertSame(1, $this->service->q('tasks')->count());
        self::assertSame(['state'=>'ready','blockers'=>[]], $this->admin('settings', [], 'GET')['scheduler']);
    }

    public function testClaimBeforeSupersessionCommitsKeepsItsRelease(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout(1);
        $this->release('v1.2.4');
        $attempt = $this->claimAutomatic($ii[0], $tasks[0]);
        $this->service->maintain();
        self::assertSame($old['id'], $attempt['release']['id']);
        self::assertSame('claimed', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame(1, $this->service->q('tasks')->count());
    }

    public function testSupersessionPreservesAdministratorFixedBatch(): void
    {
        [$ii, $old, $batch, $tasks] = $this->prepare();
        // Even a follow-latest installation must retain an explicitly created batch.
        $this->service->find('installations', $ii[0]['id'])->forceFill(['follow_latest'=>true])->save();
        $this->admin('batches/'.$batch['id'].'/pause');
        $this->release('v1.2.4');
        $this->service->maintain();
        self::assertSame('queued', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame('paused', $this->service->find('batches', $batch['id'])->state);
        self::assertTrue($this->admin('settings', [], 'GET')['scheduler']['blockers'][0]['manual']);
    }

    public function testSupersessionDoesNotRestartDisabledOrFixedPolicies(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout();
        $this->admin('batches/'.$batch->id.'/pause');
        $this->service->find('installations', $ii[0]['id'])->forceFill(['follow_latest'=>false])->save();
        $this->admin('installations/'.$ii[1]['id'].'/policy', ['enabled'=>false,'follow_latest'=>false,
            'target_release_id'=>$old['id'],'revision'=>3], 'PATCH');
        $this->release('v1.2.4');
        $this->service->maintain();
        self::assertSame('queued', $this->service->find('tasks', $tasks[0])->state);
        self::assertSame('policy_disabled', $this->service->find('tasks', $tasks[1])->code);
        self::assertSame(1, $this->service->q('batches')->count());
        $this->admin('settings', ['enabled'=>false,'max_concurrency'=>5,'revision'=>2], 'PATCH');
        $this->service->maintain();
        self::assertSame('disabled', $this->admin('settings', [], 'GET')['scheduler']['state']);
        self::assertSame(1, $this->service->q('batches')->count());
    }

    public function testSchedulerStatusIsReadOnlyAndIndependentOfBatchPagination(): void
    {
        [$ii, $old, $batch, $tasks] = $this->automaticRollout(1);
        $this->admin('batches/'.$batch->id.'/pause');
        $this->release('v1.2.4');
        $queries = $this->queriesDuring(function () use ($batch) {
            $status = $this->admin('settings', [], 'GET')['scheduler'];
            self::assertSame('blocked', $status['state']);
            self::assertSame([['batch_id'=>$batch->id,'release_version'=>'v1.2.3','state'=>'paused',
                'manual'=>false,'queued'=>1,'active'=>0,'uncertain'=>0,'reason'=>'batch_paused']], $status['blockers']);
        });
        foreach ($queries as $query) self::assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace)/i', $query['query']);
        self::assertSame('queued', $this->service->find('tasks', $tasks[0])->state);
        $this->admin('batches/'.$batch->id.'/cancel');
        self::assertSame(['state'=>'ready','blockers'=>[]], $this->admin('settings', [], 'GET')['scheduler']);
    }

    public function testFollowLatestDoesNotRetryFailedBuildOrDowngrade(): void
    {
        $installation = $this->enrollment(); $this->release();
        $this->service->poll($installation['token'], $this->report($installation));
        $this->admin('installations/'.$installation['id'].'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
        $this->admin('settings', ['enabled'=>true,'max_concurrency'=>5,'revision'=>1], 'PATCH');
        $poll = $this->service->poll($installation['token'], $this->report($installation));
        $task = $poll['candidate']['task_id'];
        $claim = $this->service->claim($installation['token'], $task, ['installation_id'=>$installation['id'],'claim_id'=>(string)Str::uuid(),'policy_revision'=>$poll['candidate']['policy_revision']]);
        $this->send($installation, $task, $claim, 1, 'failed', 'download_failed');
        $pollQueries = $this->queriesDuring(function () use ($installation) {
            self::assertNull($this->service->poll($installation['token'], $this->report($installation))['candidate']);
        });
        foreach ($pollQueries as $query) self::assertStringNotContainsString('follow_latest', $query['query']);
        self::assertSame(1, $this->service->q('tasks')->count());
        $report = $this->report($installation, ['versions'=>['mi_node'=>'v2.0.0','xbctl'=>'v2.0.0']]);
        self::assertNull($this->service->poll($installation['token'], $report)['candidate']);
        $dto = $this->admin('installations', [], 'GET')['items'][0];
        self::assertSame('downgrade_forbidden', $dto['update']['status']);
        self::assertFalse($dto['update']['available']);
    }

    public function testBulkPoliciesToggleFollowLatestWithoutChangingGlobalSettingsOrForcingTasks(): void
    {
        $release = $this->release(); $installations = [$this->enrollment(1), $this->enrollment(2)];
        foreach ($installations as $n => $installation) {
            $runtime = ['os'=>'linux','arch'=>$n ? 'arm64' : 'amd64','init'=>'systemd','container'=>false];
            $this->service->poll($installation['token'], $this->report($installation, ['runtime'=>$runtime]));
            $this->admin('installations/'.$installation['id'].'/policy', ['enabled'=>true,'target_release_id'=>$release['id'],'revision'=>1], 'PATCH');
        }
        foreach ([false, true] as $global) {
            if ($global) $this->admin('settings', ['enabled'=>true,'max_concurrency'=>5,'revision'=>1], 'PATCH');
            $settings = $this->admin('settings', [], 'GET');
            foreach ([true, false] as $enabled) {
                $targets = array_map(fn($i)=>['id'=>$i['id'],'revision'=>$this->service->find('installations', $i['id'])->policy_revision], $installations);
                $result = $this->admin('installations/policies', ['enabled'=>$enabled,'installations'=>$targets], 'PATCH');
                self::assertSame(2, $result['updated_count']); self::assertSame($global, $result['global_enabled']);
                self::assertSame(array_column($installations, 'id'), array_column($result['items'], 'id'));
                foreach ($result['items'] as $n => $item) {
                    self::assertSame(['enabled'=>$enabled,'target_release_id'=>null,'revision'=>$targets[$n]['revision']+1,'follow_latest'=>$enabled], $item['policy']);
                    self::assertSame($item['policy'], $this->service->policy($this->service->find('installations', $item['id'])));
                }
                self::assertSame($settings, $this->admin('settings', [], 'GET'));
                self::assertSame(0, $this->service->q('tasks')->count());
            }
        }
    }

    public function testBulkPolicyRevisionConflictsLeaveAllPoliciesAndQueuedWorkUnchanged(): void
    {
        [$installations, $release, $batch, $tasks] = $this->prepare(3);
        $targets = array_map(fn($i)=>['id'=>$i['id'],'revision'=>2], $installations);
        $before = array_map(fn($i)=>$this->service->policy($this->service->find('installations', $i['id'])), $installations);
        $targets[1]['revision'] = 1; $targets[2]['revision'] = 1; $key = (string) Str::uuid();
        $error = $this->error('revision_conflict', fn()=>$this->admin('installations/policies', ['enabled'=>false,'installations'=>$targets], 'PATCH', $key));
        $excluded = [['installation_id'=>$installations[1]['id'],'code'=>'revision_conflict'], ['installation_id'=>$installations[2]['id'],'code'=>'revision_conflict']];
        self::assertSame($excluded, $error->extra['excluded']);
        self::assertSame($excluded, $error->render(null)->getData(true)['error']['excluded']);
        self::assertSame($before, array_map(fn($i)=>$this->service->policy($this->service->find('installations', $i['id'])), $installations));
        foreach ($tasks as $task) self::assertSame('queued', $this->service->find('tasks', $task)->state);
        self::assertSame(0, $this->service->q('requests')->where('key', $key)->count());
        $targets[1]['revision'] = 2; $targets[2]['revision'] = 2;
        self::assertSame(3, $this->admin('installations/policies', ['enabled'=>false,'installations'=>$targets], 'PATCH', $key)['updated_count']);
    }

    public function testBulkPoliciesReplayStoredResponseWithoutIncreasingRevisionsOrAuditCount(): void
    {
        $installations = [$this->enrollment(1), $this->enrollment(2)];
        foreach ($installations as $i) $this->service->poll($i['token'], $this->report($i));
        $data = ['enabled'=>true,'installations'=>array_map(fn($i)=>['id'=>$i['id'],'revision'=>1], $installations)];
        $key = (string) Str::uuid(); $result = $this->admin('installations/policies', $data, 'PATCH', $key);
        self::assertSame($result, $this->admin('installations/policies', $data, 'PATCH', $key));
        $this->error('idempotency_conflict', fn()=>$this->admin('installations/policies', array_replace($data, ['enabled'=>false]), 'PATCH', $key));
        foreach ($installations as $i) self::assertSame(2, $this->service->find('installations', $i['id'])->policy_revision);
        $audit = $this->service->q('requests')->where('key', $key)->first();
        self::assertSame(1, $this->service->q('requests')->where('key', $key)->count());
        self::assertSame('PATCH installations/policies', $audit->route);
        self::assertSame($data, $audit->request_payload); self::assertSame($result, $audit->response);
    }

    public function testBulkPoliciesPreserveAcceptedUppercaseInstallationIds(): void
    {
        $request = $this->automaticRequest(); $request['installation_id'] = strtoupper($request['installation_id']);
        $this->service->autoEnroll($request);
        $i = ['id'=>$request['installation_id'],'token'=>$request['agent_token']];
        $this->service->poll($i['token'], $this->report($i));
        $result = $this->admin('installations/policies', ['enabled'=>true,'installations'=>[['id'=>$i['id'],'revision'=>1]]], 'PATCH');
        self::assertSame($i['id'], $result['items'][0]['id']);
        self::assertTrue($result['items'][0]['policy']['enabled']); self::assertSame(2, $result['items'][0]['policy']['revision']);
    }

    public function testBulkPoliciesRejectEmptyDuplicateExcessiveAndInvalidSchemas(): void
    {
        $i = $this->enrollment(); $target = ['id'=>$i['id'],'revision'=>1];
        $valid = ['enabled'=>false,'installations'=>[$target]];
        $bad = [[], ['enabled'=>false], ['installations'=>[$target]], $valid + ['unknown'=>true],
            array_replace($valid, ['enabled'=>0]), array_replace($valid, ['enabled'=>'true']),
            array_replace($valid, ['installations'=>null]), array_replace($valid, ['installations'=>[]]),
            array_replace($valid, ['installations'=>[1=>$target]]), array_replace($valid, ['installations'=>['id'=>$target]]),
            array_replace($valid, ['installations'=>[$target,$target]]),
            array_replace($valid, ['installations'=>[$target,['id'=>strtoupper($i['id']),'revision'=>1]]]),
            array_replace($valid, ['installations'=>array_fill(0,1001,$target)]),
            array_replace($valid, ['installations'=>[null]]), array_replace($valid, ['installations'=>['invalid']]),
            array_replace($valid, ['installations'=>[$target + ['unknown'=>true]]]),
            array_replace($valid, ['installations'=>[['id'=>$i['id']]]]),
            array_replace($valid, ['installations'=>[['revision'=>1]]])];
        foreach ([0,-1,'1',1.5,true,null] as $revision) $bad[] = ['enabled'=>false,'installations'=>[array_replace($target, ['revision'=>$revision])]];
        foreach (['invalid',1,null] as $id) $bad[] = ['enabled'=>false,'installations'=>[array_replace($target, ['id'=>$id])]];
        foreach ($bad as $data) $this->error('validation_failed', fn()=>$this->admin('installations/policies', $data, 'PATCH'), 422);
        self::assertSame(1, $this->service->find('installations', $i['id'])->policy_revision);
        self::assertSame(0, $this->service->q('requests')->where('route', 'PATCH installations/policies')->count());
    }

    public function testBulkEnableRejectsUnsupportedGroupWhileDisableAllowsUnsupported(): void
    {
        $supported = $this->enrollment(1); $unsupported = $this->enrollment(2);
        $this->service->poll($supported['token'], $this->report($supported));
        $targets = [['id'=>$supported['id'],'revision'=>1], ['id'=>$unsupported['id'],'revision'=>1]];
        $error = $this->error('unsupported', fn()=>$this->admin('installations/policies', ['enabled'=>true,'installations'=>$targets], 'PATCH'));
        self::assertSame([['installation_id'=>$unsupported['id'],'code'=>'unsupported']], $error->extra['excluded']);
        foreach ([$supported,$unsupported] as $i) self::assertSame(['enabled'=>false,'target_release_id'=>null,'revision'=>1,'follow_latest'=>false], $this->service->policy($this->service->find('installations', $i['id'])));
        $this->admin('installations/'.$unsupported['id'].'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
        $targets[1]['revision'] = 2;
        $result = $this->admin('installations/policies', ['enabled'=>false,'installations'=>$targets], 'PATCH');
        self::assertSame(2, $result['updated_count']);
        self::assertSame(['enabled'=>false,'target_release_id'=>null,'revision'=>3,'follow_latest'=>false], $result['items'][1]['policy']);
        self::assertSame('unsupported', $this->service->find('installations', $unsupported['id'])->capability['status']);
    }

    public function testBulkEnableChecksRuntimeEvenWhenCapabilityClaimsSupport(): void
    {
        $installations = [$this->enrollment(1), $this->enrollment(2)];
        $this->service->poll($installations[0]['token'], $this->report($installations[0]));
        $targets = array_map(fn($i)=>['id'=>$i['id'],'revision'=>1], $installations);
        foreach ([['os'=>'windows'],['arch'=>'386'],['init'=>'openrc'],['container'=>true]] as $override) {
            $report = $this->report($installations[1]); $report['runtime'] = array_replace($report['runtime'], $override);
            $this->service->poll($installations[1]['token'], $report);
            $error = $this->error('unsupported', fn()=>$this->admin('installations/policies', ['enabled'=>true,'installations'=>$targets], 'PATCH'));
            self::assertSame([['installation_id'=>$installations[1]['id'],'code'=>'unsupported']], $error->extra['excluded']);
            foreach ($installations as $i) self::assertSame(1, $this->service->find('installations', $i['id'])->policy_revision);
        }
    }

    public function testBulkPoliciesReportMissingTargetsAndNeverReenableRevokedCredentials(): void
    {
        $installations = [$this->enrollment(1), $this->enrollment(2), $this->enrollment(3)];
        foreach ($installations as $i) {
            $this->service->poll($i['token'], $this->report($i));
            $this->admin('installations/'.$i['id'].'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
        }
        $missing = (string) Str::uuid(); $targets = [['id'=>$installations[0]['id'],'revision'=>2], ['id'=>$missing,'revision'=>1]];
        $error = $this->error('not_found', fn()=>$this->admin('installations/policies', ['enabled'=>false,'installations'=>$targets], 'PATCH'), 404);
        self::assertSame([['installation_id'=>$missing,'code'=>'not_found']], $error->extra['excluded']);
        self::assertTrue($this->service->find('installations', $installations[0]['id'])->policy_enabled);
        $this->admin('installations/'.$installations[1]['id'].'/revoke');
        DB::table('v2_server_machine')->where('id',3)->update(['token'=>'rotated-fixture-token']); $this->service->maintain();
        $targets = array_map(fn($i)=>['id'=>$i['id'],'revision'=>$this->service->find('installations', $i['id'])->policy_revision], $installations);
        $revocations = array_map(fn($i)=>$this->service->find('installations', $i['id'])->revoked_at?->toISOString(), $installations);
        $error = $this->error('invalid_credentials', fn()=>$this->admin('installations/policies', ['enabled'=>true,'installations'=>$targets], 'PATCH'));
        self::assertSame([['installation_id'=>$installations[1]['id'],'code'=>'invalid_credentials'], ['installation_id'=>$installations[2]['id'],'code'=>'invalid_credentials']], $error->extra['excluded']);
        self::assertSame(2, $this->service->find('installations', $installations[0]['id'])->policy_revision);
        self::assertSame(3, $this->admin('installations/policies', ['enabled'=>false,'installations'=>$targets], 'PATCH')['updated_count']);
        foreach ($installations as $n => $i) {
            $record = $this->service->find('installations', $i['id']);
            self::assertSame($revocations[$n], $record->revoked_at?->toISOString());
            self::assertFalse($record->policy_enabled); self::assertFalse($record->follow_latest); self::assertNull($record->target_release_id);
        }
        foreach (array_slice($installations, 1) as $i) $this->error('invalid_credentials', fn()=>$this->service->authenticate($i['token']), 401);
    }

    public function testBulkDisableCancelsAutomaticQueueAndPreservesInstallingRecovery(): void
    {
        [$installations, $release, $batch, $tasks] = $this->prepare(2);
        $attempt = $this->claim($installations[0], $tasks[0]); $this->installing($installations[0], $tasks[0], $attempt);
        $targets = array_map(fn($i)=>['id'=>$i['id'],'revision'=>2], $installations);
        $result = $this->admin('installations/policies', ['enabled'=>false,'installations'=>$targets], 'PATCH');
        self::assertTrue($result['global_enabled']);
        self::assertSame('canceled', $this->service->find('tasks', $tasks[1])->state);
        self::assertSame('policy_disabled', $this->service->find('tasks', $tasks[1])->code);
        self::assertSame('installing', $this->service->find('tasks', $tasks[0])->state);
        self::assertFalse($this->service->find('tasks', $tasks[0])->cancel_requested);
        self::assertSame($tasks[0], $this->service->find('installations', $installations[0]['id'])->active_task_id);
        self::assertNull($this->service->q('attempts')->find($attempt['attempt_id'])->finished_at);
        $this->send($installations[0], $tasks[0], $attempt, 4, 'rolling_back', 'health_failed');
        self::assertSame('rolled_back', $this->send($installations[0], $tasks[0], $attempt, 5, 'rolled_back', 'health_failed')['state']);
        self::assertNull($this->service->find('installations', $installations[0]['id'])->active_task_id);
    }

    public function testBulkDisableKeepsManualQueueClaimableUnderIndependentSwitchRules(): void
    {
        $this->release(); $i = $this->enrollment(); $this->service->poll($i['token'], $this->report($i));
        $this->admin('installations/'.$i['id'].'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
        $batch = $this->admin('installations/'.$i['id'].'/update-latest');
        $task = $this->service->q('tasks')->where('batch_id', $batch['id'])->first();
        $result = $this->admin('installations/policies', ['enabled'=>false,'installations'=>[['id'=>$i['id'],'revision'=>2]]], 'PATCH');
        self::assertFalse($result['global_enabled']); self::assertSame('queued', $task->fresh()->state);
        $poll = $this->service->poll($i['token'], $this->report($i));
        self::assertFalse($poll['policy']['enabled']); self::assertTrue($poll['candidate']['manual']);
        self::assertSame($task->id, $poll['candidate']['task_id']); self::assertSame(2, $poll['candidate']['policy_revision']);
        $attempt = $this->service->claim($i['token'], $task->id, ['installation_id'=>$i['id'],'claim_id'=>(string)Str::uuid(),'policy_revision'=>2]);
        $this->installing($i, $task->id, $attempt); $this->send($i, $task->id, $attempt, 4, 'verifying');
        self::assertSame('succeeded', $this->send($i, $task->id, $attempt, 5, 'succeeded')['state']);
    }

    public function testReleaseSourceFetchesManifestAndKeepsPreviousReleaseOnFailure(): void
    {
        $release = $this->release();
        $data = array_intersect_key($release, array_flip(['version','os','min_agent_protocol','artifacts']));
        $data['version'] = 'v1.2.4';
        Http::fake(['*' => Http::response($data, 200)]);
        $source = new ReleaseSourceService($this->service);
        self::assertSame('v1.2.4', $source->sync()['latest']['version']);
        self::assertNull($source->status()['error']);
        $this->resetHttp(); Http::fake(['*' => Http::response('not found', 404)]);
        $this->error('release_source_unavailable', fn() => $source->sync(), 503);
        self::assertSame('v1.2.4', $source->status()['latest']['version']);
        self::assertSame('release_source_unavailable', $source->status()['error']);
        $this->resetHttp(); Http::fake(['*' => Http::response(str_repeat('x', 131073), 200)]);
        $this->error('invalid_release_manifest', fn() => $source->sync(), 503);
        self::assertSame(2, $this->service->q('releases')->count());
    }

    public function testManualLatestStillRejectsUnsupportedRevokedAndCurrentInstallations(): void
    {
        $release = $this->release(); $installation = $this->enrollment();
        $report = $this->report($installation, ['runtime'=>['os'=>'linux','arch'=>'amd64','init'=>'systemd','container'=>true]]);
        $this->service->poll($installation['token'], $report);
        $this->error('unsupported', fn() => $this->admin('installations/'.$installation['id'].'/update-latest'));
        $this->service->poll($installation['token'], $this->report($installation, ['versions'=>['mi_node'=>'v1.2.3','xbctl'=>'v1.2.3'],
            'installed_sha256'=>['mi_node'=>str_repeat('a',64),'xbctl'=>str_repeat('b',64)]]));
        $dto = $this->admin('installations', [], 'GET')['items'][0];
        self::assertSame('already_current', $dto['update']['status']);
        $this->error('already_current', fn() => $this->admin('installations/'.$installation['id'].'/update-latest'));
        $this->admin('releases/'.$release['id'].'/revoke');
        $this->error('no_release', fn() => $this->admin('installations/'.$installation['id'].'/update-latest'));
    }

    private function automaticRequest(int $machine = 1): array
    {
        return ['protocol_version'=>1,'installation_id'=>(string)Str::uuid(),'agent_token'=>Protocol::token(),
            'auth'=>['kind'=>'machine','machine_id'=>$machine,'token'=>'machine-'.$machine]];
    }

    public function testAutomaticEnrollmentUsesExistingBindingWithoutTicketAndReplays(): void
    {
        $request = $this->automaticRequest();
        $result = $this->service->autoEnroll($request);
        self::assertSame($request['installation_id'], $result['installation_id']);
        self::assertSame(['kind'=>'machine','machine_id'=>1], $result['scope']);
        self::assertSame($result, $this->service->autoEnroll($request));
        self::assertSame(1, $this->service->q('installations')->count());
        self::assertSame(0, $this->service->q('enrollments')->count());
        $installation = $this->service->authenticate($request['agent_token'], $request['installation_id']);
        self::assertFalse($installation->policy_enabled); self::assertFalse($installation->follow_latest);
        $this->release();
        $policy = $this->admin('installations/'.$installation->id.'/policy', ['enabled'=>true,'follow_latest'=>true,'target_release_id'=>null,'revision'=>1], 'PATCH');
        self::assertSame($policy['revision'], $this->service->autoEnroll($request)['policy_revision']);
        self::assertTrue($installation->fresh()->policy_enabled);
        $stored = json_encode($this->service->q('installations')->get()->toArray());
        self::assertStringNotContainsString($request['agent_token'], $stored);
        self::assertStringNotContainsString('machine-1', $stored);
    }

    public function testAutomaticLegacyEnrollmentHasExactCanonicalScopeAndNoIdentityReplacement(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>null]);
        $request = $this->automaticRequest();
        $request['auth'] = ['kind'=>'legacy','node_ids'=>[2,1],'token'=>'legacy-fixture-credential'];
        $first = $this->service->autoEnroll($request);
        self::assertSame(['kind'=>'legacy','node_ids'=>[1,2]], $first['scope']);
        $request['auth']['node_ids'] = [1,2];
        self::assertSame($first, $this->service->autoEnroll($request));
        $changed = $request; $changed['agent_token']=Protocol::token();
        $this->error('scope_conflict', fn()=>$this->service->autoEnroll($changed));
        $changed = $request; $changed['auth']['node_ids']=[1];
        $this->error('scope_conflict', fn()=>$this->service->autoEnroll($changed));
        $changed = $request; $changed['installation_id']=(string)Str::uuid(); $changed['agent_token']=Protocol::token();
        $this->error('scope_conflict', fn()=>$this->service->autoEnroll($changed));
    }

    public function testAutomaticReplayPreservesExistingLegacyScopeOrder(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>null]);
        $installation=$this->enrollment(1,['kind'=>'legacy','node_ids'=>[2,1]]);
        $result=$this->service->autoEnroll(['protocol_version'=>1,'installation_id'=>$installation['id'],'agent_token'=>$installation['token'],
            'auth'=>['kind'=>'legacy','node_ids'=>[1,2],'token'=>'legacy-fixture-credential']]);
        self::assertSame(['kind'=>'legacy','node_ids'=>[2,1]],$result['scope']);
        self::assertSame($result['scope'],$this->service->find('installations',$installation['id'])->scope);
        self::assertSame(1,$this->service->q('installations')->count());
    }

    public function testAutomaticEnrollmentRejectsWrongDisabledAndRevokedCredentials(): void
    {
        $request = $this->automaticRequest();
        $bad=$request; $bad['auth']['token']='machine-2';
        $this->error('invalid_credentials', fn()=>$this->service->autoEnroll($bad),401);
        self::assertSame(0, $this->service->q('installations')->count());
        $this->service->autoEnroll($request);
        $this->admin('installations/'.$request['installation_id'].'/revoke');
        $this->error('invalid_credentials', fn()=>$this->service->autoEnroll($request),401);
        self::assertNotNull($this->service->find('installations',$request['installation_id'])->revoked_at);
        $disabled=$this->automaticRequest(2); ServerMachine::find(2)->update(['is_active'=>false]);
        $this->error('scope_mismatch', fn()=>$this->service->autoEnroll($disabled),403);
        $changed=$this->automaticRequest(3); $this->service->autoEnroll($changed);
        ServerMachine::find(3)->update(['token'=>'replacement']); $changed['auth']['token']='replacement';
        $this->error('invalid_credentials', fn()=>$this->service->autoEnroll($changed),401);
    }

    private function recoveryRequest(bool $revoked = true): array
    {
        $previous=$this->automaticRequest();
        $previous['auth']=['kind'=>'legacy','node_ids'=>[1],'token'=>'legacy-fixture-credential'];
        $this->service->autoEnroll($previous);
        if ($revoked) $this->service->find('installations',$previous['installation_id'])->forceFill(['revoked_at'=>now('UTC')])->save();
        DB::table('v2_server')->where('id',1)->delete();
        $request=$this->automaticRequest();
        $request['auth']=['kind'=>'legacy','node_ids'=>[2],'token'=>'legacy-fixture-credential'];
        $request['previous_installation_id']=$previous['installation_id'];
        $request['previous_agent_token']=$previous['agent_token'];
        return $request;
    }

    public function testAutomaticRecoveryReplacesDeletedLegacyScopeWithCurrentCredentials(): void
    {
        $request=$this->recoveryRequest();
        $old=$this->service->find('installations',$request['previous_installation_id']);
        $before=$old->getAttributes();
        DB::table('v2_settings')->where('name','server_token')->update(['value'=>'rotated-panel-token']);
        $request['auth']['token']='rotated-panel-token';
        $result=$this->service->autoEnroll($request);
        self::assertSame($request['installation_id'],$result['installation_id']);
        self::assertSame(['kind'=>'legacy','node_ids'=>[2]],$result['scope']);
        self::assertSame($before,$old->fresh()->getAttributes());
        $new=$this->service->authenticate($request['agent_token'],$request['installation_id']);
        self::assertFalse($new->policy_enabled); self::assertFalse($new->follow_latest);
        self::assertSame(hash('sha256','rotated-panel-token'),$new->credential_hash);
        self::assertSame(2,$this->service->q('installations')->count());
        self::assertSame(0,$this->service->q('enrollments')->count());
    }

    public function testRecoveryReceiptUsesReservedSystemNamespaceAndContainsOnlyIdentityMetadata(): void
    {
        $previous=$this->automaticRequest(); $previous['installation_id']=strtoupper($previous['installation_id']);
        $previous['auth']=['kind'=>'legacy','node_ids'=>[1],'token'=>'legacy-fixture-credential'];
        $this->service->autoEnroll($previous);
        DB::table('v2_server')->where('id',1)->delete();
        $request=$this->automaticRequest();
        $request['auth']=['kind'=>'legacy','node_ids'=>[2],'token'=>'legacy-fixture-credential'];
        $request['previous_installation_id']=$previous['installation_id'];
        $request['previous_agent_token']=$previous['agent_token'];
        $this->service->autoEnroll($request);
        $key=strtolower($previous['installation_id']);
        $receipt=$this->service->q('requests')->where('admin_id',0)->where('key',$key)->firstOrFail();
        $payload=['previous_installation_id'=>$previous['installation_id'],'installation_id'=>$request['installation_id']];
        self::assertSame('POST /auto-enroll/recovery',$receipt->route);
        self::assertSame($payload,$receipt->request_payload);
        self::assertSame(['installation_id'=>$request['installation_id']],$receipt->response);
        self::assertSame(Protocol::hash(['method'=>'POST','path'=>'/auto-enroll/recovery','body'=>$payload]),$receipt->request_hash);
        self::assertSame([],DB::select('PRAGMA foreign_key_list(v2_node_update_requests)'));
        $stored=json_encode(DB::table('v2_node_update_requests')->get());
        foreach ([$previous['agent_token'],$request['agent_token'],$request['auth']['token']] as $secret) self::assertStringNotContainsString($secret,$stored);
        $before=$receipt->getAttributes();
        $this->error('validation_failed',fn()=>$this->service->admin(0,'PATCH','settings',['enabled'=>true,'max_concurrency'=>1,'revision'=>1],$key),422);
        $this->admin('settings',['enabled'=>true,'max_concurrency'=>1,'revision'=>1],'PATCH',$key);
        self::assertSame(2,$this->service->q('requests')->where('key',$key)->count());
        self::assertSame($before,$receipt->fresh()->getAttributes());
    }

    public function testAutomaticRecoveryBindsOldProofToOneSuccessorEvenAfterRevocation(): void
    {
        $request=$this->recoveryRequest();
        $this->service->autoEnroll($request);
        $receipt=$this->service->q('requests')->where('admin_id',0)->firstOrFail();
        $before=$receipt->getAttributes();
        $other=$request; $other['installation_id']=(string)Str::uuid(); $other['agent_token']=Protocol::token();
        $other['auth']['node_ids']=[3];
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($other));
        $bad=$other; $bad['previous_agent_token']=Protocol::token();
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($bad),401);
        $this->admin('installations/'.$request['installation_id'].'/revoke');
        $other['auth']['node_ids']=[2];
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($other));
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($request),401);
        self::assertSame($before,$receipt->fresh()->getAttributes());
        self::assertSame(1,$this->service->q('requests')->where('admin_id',0)->count());
        self::assertSame(2,$this->service->q('installations')->count());
        self::assertNotNull($this->service->find('installations',$request['installation_id'])->revoked_at);
    }

    public function testAutomaticRecoveryAfterLostAckReturnsLiveScopeWithoutChangingHistoryOrPolicy(): void
    {
        $request=$this->recoveryRequest(false);
        DB::table('v2_server')->whereIn('id',[2,3])->update(['machine_id'=>null]);
        $request['auth']['node_ids']=[2,3];
        $result=$this->service->autoEnroll($request);
        $new=$this->service->find('installations',$result['installation_id']);
        $new->forceFill(['policy_enabled'=>true,'follow_latest'=>true,'policy_revision'=>5])->save();
        $beforeNew=$new->fresh()->getAttributes();
        $old=$this->service->find('installations',$request['previous_installation_id']);
        $beforeOld=$old->getAttributes();
        $receipt=$this->service->q('requests')->where('admin_id',0)->firstOrFail(); $beforeReceipt=$receipt->getAttributes();
        DB::table('v2_server')->where('id',3)->delete();
        Carbon::setTestNow(now('UTC')->addMinute());
        $replay=$this->service->autoEnroll($request);
        self::assertSame(['installation_id'=>$new->id,'scope'=>['kind'=>'legacy','node_ids'=>[2]],'policy_revision'=>5],$replay);
        $request['auth']['node_ids']=[2];
        self::assertSame($replay,$this->service->autoEnroll($request));
        self::assertSame($beforeNew,$new->fresh()->getAttributes());
        self::assertSame($beforeOld,$old->fresh()->getAttributes());
        self::assertSame($beforeReceipt,$receipt->fresh()->getAttributes());
        $bad=$request; $bad['agent_token']=Protocol::token();
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($bad));
        $bad=$request; $bad['auth']['token']='wrong-panel-token';
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($bad),401);
        self::assertSame($new->id,$this->service->authenticate($request['agent_token'],$new->id)->id);
        $this->service->poll($request['agent_token'],$this->report(['id'=>$new->id]));
        self::assertNull($new->fresh()->revoked_at);
        self::assertSame(['kind'=>'legacy','node_ids'=>[2,3]],$new->fresh()->scope);
        self::assertSame(['kind'=>'legacy','node_ids'=>[1]],$old->fresh()->scope);
        DB::table('v2_settings')->where('name','server_token')->update(['value'=>'rotated-panel-token']);
        $rotated=$request; $rotated['auth']['token']='rotated-panel-token';
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($rotated),401);
        DB::table('v2_settings')->where('name','server_token')->update(['value'=>'legacy-fixture-credential']);
        $this->admin('installations/'.$new->id.'/revoke');
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($request),401);
        self::assertNotNull($new->fresh()->revoked_at);
    }

    public function testAutomaticRecoveryReplayRejectsAllSuccessorNodesDeleted(): void
    {
        $request=$this->recoveryRequest();
        DB::table('v2_server')->whereIn('id',[2,3])->update(['machine_id'=>null]);
        $request['auth']['node_ids']=[2,3];
        $this->service->autoEnroll($request);
        $new=$this->service->find('installations',$request['installation_id']); $before=$new->getAttributes();
        DB::table('v2_server')->whereIn('id',[2,3])->delete();
        $this->error('scope_mismatch',fn()=>$this->service->autoEnroll($request),403);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($request['agent_token']),401);
        self::assertSame($before,$new->fresh()->getAttributes());
        self::assertSame(1,$this->service->q('requests')->where('admin_id',0)->count());
        self::assertSame(2,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRevokesUnmarkedOrphanOnceAndReplaysWithoutResettingPolicies(): void
    {
        $request=$this->recoveryRequest(false);
        $old=$this->service->find('installations',$request['previous_installation_id']);
        $old->forceFill(['policy_enabled'=>true,'policy_revision'=>7])->save();
        $result=$this->service->autoEnroll($request);
        self::assertNotNull($old->fresh()->revoked_at);
        self::assertFalse($old->fresh()->policy_enabled);
        self::assertSame(8,$old->fresh()->policy_revision);
        self::assertSame($result,$this->service->autoEnroll($request));
        $new=$this->service->find('installations',$result['installation_id']);
        $new->forceFill(['policy_enabled'=>true,'follow_latest'=>true,'policy_revision'=>5])->save();
        $beforeOld=$old->fresh()->getAttributes(); $beforeNew=$new->fresh()->getAttributes();
        Carbon::setTestNow(now('UTC')->addMinute());
        self::assertSame(5,$this->service->autoEnroll($request)['policy_revision']);
        self::assertSame($beforeOld,$old->fresh()->getAttributes());
        self::assertSame($beforeNew,$new->fresh()->getAttributes());
        self::assertSame(2,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryFiltersDeletedNewNodesBeforeValidationAndReplay(): void
    {
        $request=$this->recoveryRequest();
        DB::table('v2_server')->whereIn('id',[2,3])->update(['machine_id'=>null]);
        $request['auth']['node_ids']=[3,999,1,2];
        $result=$this->service->autoEnroll($request);
        self::assertSame(['kind'=>'legacy','node_ids'=>[2,3]],$result['scope']);
        self::assertSame($result,$this->service->autoEnroll($request));
        $request['auth']['node_ids']=[2,3];
        self::assertSame($result,$this->service->autoEnroll($request));
        self::assertSame(2,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRejectsEmptyRemainingScopeAndExistingDisabledNodes(): void
    {
        $request=$this->recoveryRequest(false);
        $request['auth']['node_ids']=[1,999];
        $this->error('scope_mismatch',fn()=>$this->service->autoEnroll($request),403);
        $request['auth']['node_ids']=[1,2];
        DB::table('v2_server')->where('id',2)->update(['enabled'=>false]);
        $this->error('scope_mismatch',fn()=>$this->service->autoEnroll($request),403);
        self::assertNull($this->service->find('installations',$request['previous_installation_id'])->revoked_at);
        self::assertSame(1,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryValidatesOriginalNodeListBeforeFiltering(): void
    {
        $request=$this->recoveryRequest();
        foreach ([[],[1,1,2],['1',2],[0,2],[-1,2],[true,2],[1.5,2],[[1],2],[1=>2],range(1,1001),'2'] as $ids) {
            $request['auth']['node_ids']=$ids;
            $this->error('validation_failed',fn()=>$this->service->autoEnroll($request),422);
        }
        $request['auth']['node_ids']=range(1,1000);
        DB::table('v2_server')->update(['machine_id'=>null]);
        self::assertSame([2,3,4,5,6],$this->service->autoEnroll($request)['scope']['node_ids']);
    }

    public function testAutomaticRecoveryRejectsOldScopeWithAnyRemainingNodeAndRechecksOnReplay(): void
    {
        $request=$this->recoveryRequest();
        $result=$this->service->autoEnroll($request);
        DB::table('v2_server')->insert(['id'=>1,'machine_id'=>null,'enabled'=>false]);
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($request));
        self::assertSame($result['installation_id'],$this->service->find('installations',$result['installation_id'])->id);
        self::assertSame(2,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryDoesNotReplaceManualRevocationWithRemainingLegacyNodes(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>null]);
        $previous=$this->automaticRequest();
        $previous['auth']=['kind'=>'legacy','node_ids'=>[1,2],'token'=>'legacy-fixture-credential'];
        $this->service->autoEnroll($previous);
        $this->admin('installations/'.$previous['installation_id'].'/revoke');
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($previous),401);
        DB::table('v2_server')->where('id',1)->delete();
        $request=$this->automaticRequest();
        $request['auth']=['kind'=>'legacy','node_ids'=>[3],'token'=>'legacy-fixture-credential'];
        $request['previous_installation_id']=$previous['installation_id'];
        $request['previous_agent_token']=$previous['agent_token'];
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($request));
        self::assertSame(1,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRejectsMachineScopes(): void
    {
        $request=$this->recoveryRequest();
        $machine=$this->automaticRequest(3); $this->service->autoEnroll($machine);
        $bad=$request;
        $bad['previous_installation_id']=$machine['installation_id'];
        $bad['previous_agent_token']=$machine['agent_token'];
        DB::table('v2_server')->where('id',3)->delete();
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($bad));
        $request['auth']=$this->automaticRequest(2)['auth'];
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($request));
        self::assertSame(2,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRequiresOldAgentAndCurrentPanelCredentials(): void
    {
        $request=$this->recoveryRequest();
        foreach ([['previous_installation_id'=>(string)Str::uuid()],['previous_agent_token'=>Protocol::token()]] as $change) {
            $bad=array_replace($request,$change);
            $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($bad),401);
        }
        $bad=$request; $bad['auth']['token']='wrong-panel-token';
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($bad),401);
        self::assertSame(1,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRequiresPairedWellFormedPreviousAndDistinctNewIdentity(): void
    {
        $request=$this->recoveryRequest();
        foreach (['previous_installation_id','previous_agent_token'] as $field) {
            $bad=$request; unset($bad[$field]);
            $this->error('validation_failed',fn()=>$this->service->autoEnroll($bad),422);
            foreach ([null,'bad'] as $value) {
                $bad=$request; $bad[$field]=$value;
                $this->error('validation_failed',fn()=>$this->service->autoEnroll($bad),422);
            }
        }
        foreach (['installation_id','agent_token'] as $field) {
            $bad=$request; $bad[$field]=$request['previous_'.$field];
            $this->error('scope_conflict',fn()=>$this->service->autoEnroll($bad));
        }
        self::assertSame(1,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRejectsActivePointerAndEveryNonterminalTaskBeforeMaintenance(): void
    {
        $request=$this->recoveryRequest();
        $old=$this->service->find('installations',$request['previous_installation_id']);
        $old->forceFill(['active_task_id'=>(string)Str::uuid()])->save();
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($request));
        self::assertNotNull($old->fresh()->active_task_id);
        $old->forceFill(['active_task_id'=>null])->save();
        $release=$this->release();
        $batch=$this->service->q('batches')->create(['id'=>(string)Str::uuid(),'release_id'=>$release['id'],'state'=>'running','created_by'=>1]);
        $task=$this->service->q('tasks')->create(['id'=>(string)Str::uuid(),'batch_id'=>$batch->id,
            'installation_id'=>$old->id,'release_snapshot'=>[],'policy_revision'=>1,'state'=>'queued']);
        foreach (array_diff(Protocol::STATES,Protocol::TERMINAL) as $state) {
            $task->forceFill(['state'=>$state])->save();
            $this->error('scope_conflict',fn()=>$this->service->autoEnroll($request));
            self::assertSame($state,$task->fresh()->state);
            self::assertNull($old->fresh()->active_task_id);
        }
        self::assertSame(1,$this->service->q('installations')->count());
        foreach (Protocol::TERMINAL as $state) {
            $task->forceFill(['state'=>$state])->save();
            self::assertSame($request['installation_id'],$this->service->autoEnroll($request)['installation_id']);
        }
        self::assertSame(2,$this->service->q('installations')->count());
    }

    public function testAutomaticRecoveryRetainsOverlapAndReplayIdentityChecks(): void
    {
        $request=$this->recoveryRequest(false);
        $occupied=$this->automaticRequest(2); $this->service->autoEnroll($occupied);
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($request));
        self::assertSame(0,$this->service->q('requests')->where('admin_id',0)->count());
        $this->admin('installations/'.$occupied['installation_id'].'/revoke');
        $this->service->autoEnroll($request);
        $bad=$request; $bad['agent_token']=Protocol::token();
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($bad));
        $bad=$request; $bad['auth']['node_ids']=[3];
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($bad));
        $bad=$request; $bad['installation_id']=(string)Str::uuid();
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($bad));
        $this->admin('installations/'.$request['installation_id'].'/revoke');
        $this->error('invalid_credentials',fn()=>$this->service->autoEnroll($request),401);
        self::assertSame(3,$this->service->q('installations')->count());
    }

    public function testAutomaticallyRegisteredNodeCanCompleteAnOnlineUpdateWithoutTicket(): void
    {
        $request=$this->automaticRequest(); $result=$this->service->autoEnroll($request);
        $installation=['id'=>$result['installation_id'],'token'=>$request['agent_token']];
        $release=$this->release();
        $this->service->poll($installation['token'],$this->report($installation));
        $listed=$this->admin('installations',['node_id'=>'1'],'GET');
        self::assertSame($installation['id'],$listed['items'][0]['id']);
        self::assertTrue($listed['items'][0]['update']['available']);
        $batch=$this->admin('installations/'.$installation['id'].'/update-latest');
        $candidate=$this->service->poll($installation['token'],$this->report($installation))['candidate'];
        self::assertTrue($candidate['manual']); self::assertSame($release['id'],$candidate['release_id']);
        $claim=$this->service->claim($installation['token'],$candidate['task_id'],['installation_id'=>$installation['id'],
            'claim_id'=>(string)Str::uuid(),'policy_revision'=>$candidate['policy_revision']]);
        $this->installing($installation,$candidate['task_id'],$claim);
        $this->send($installation,$candidate['task_id'],$claim,4,'verifying');
        self::assertSame('succeeded',$this->send($installation,$candidate['task_id'],$claim,5,'succeeded')['state']);
        self::assertSame('completed',$this->service->find('batches',$batch['id'])->state);
        self::assertSame(0,$this->service->q('enrollments')->count());
        self::assertFalse($this->admin('settings',[],'GET')['enabled']);
    }

    public function testAutomaticEnrollmentValidatesProtocolScopeAndTokens(): void
    {
        foreach ([['protocol_version'=>2],['installation_id'=>'bad'],['agent_token'=>'bad'],['extra'=>'not-allowed']] as $change) {
            $request=array_replace($this->automaticRequest(),$change);
            $this->error('validation_failed', fn()=>$this->service->autoEnroll($request),422);
        }
        foreach ([[],[1,1],[1,2],['1']] as $nodes) {
            $request=$this->automaticRequest();
            $request['auth']=['kind'=>'legacy','node_ids'=>$nodes,'token'=>'legacy-fixture-credential'];
            $this->error('validation_failed', fn()=>$this->service->autoEnroll($request),422);
        }
        self::assertSame(0, $this->service->q('installations')->count());
    }

    public function testAutomaticEnrollmentSupportsExistingHttpAndHttpsAndProtectsAgentRoutes(): void
    {
        \Illuminate\Support\Facades\RateLimiter::swap(new \Illuminate\Cache\RateLimiter(Cache::getFacadeRoot()));
        $data=$this->automaticRequest();
        $request=\Illuminate\Http\Request::create('https://panel.test/api/v2/server/update/auto-enroll','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data));
        $request->setRouteResolver(fn()=>new \Illuminate\Routing\Route('POST','server/update/auto-enroll',[\App\Http\Controllers\V2\Server\NodeUpdateController::class,'autoEnroll']));
        $middleware=new \App\Http\Middleware\NodeUpdateAgent();
        $controller=new \App\Http\Controllers\V2\Server\NodeUpdateController($this->service);
        $response=$middleware->handle($request,fn($request)=>$controller->autoEnroll($request));
        self::assertSame(200,$response->getStatusCode());
        self::assertSame($data['installation_id'],$response->getData(true)['data']['installation_id']);
        $http=\Illuminate\Http\Request::create('http://panel.test/api/v2/server/update/auto-enroll','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($data));
        $http->setRouteResolver($request->getRouteResolver());
        self::assertSame(200,$middleware->handle($http,fn($request)=>$controller->autoEnroll($request))->getStatusCode());
        $authenticated=\Illuminate\Http\Request::create('http://panel.test/api/v2/server/update/poll','POST',[],[],[],
            ['CONTENT_TYPE'=>'application/json','HTTP_AUTHORIZATION'=>'Bearer '.$data['agent_token']],json_encode($this->report(['id'=>$data['installation_id']])));
        $authenticated->setRouteResolver(fn()=>new \Illuminate\Routing\Route('POST','server/update/poll',[\App\Http\Controllers\V2\Server\NodeUpdateController::class,'poll']));
        self::assertSame(200,$middleware->handle($authenticated,fn($request)=>$controller->poll($request))->getStatusCode());
        $invalid=clone $http;
        $wrong=$data; $wrong['auth']['token']='incorrect-existing-token';
        $invalid->initialize([],[],[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($wrong));
        self::assertSame(401,$middleware->handle($invalid,fn($request)=>$controller->autoEnroll($request))->getStatusCode());
        $poll=\Illuminate\Http\Request::create('https://panel.test/api/v2/server/update/poll','POST',[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode(['installation_id'=>$data['installation_id']]));
        $poll->setRouteResolver(fn()=>new \Illuminate\Routing\Route('POST','server/update/poll',[\App\Http\Controllers\V2\Server\NodeUpdateController::class,'poll']));
        self::assertSame(401,$middleware->handle($poll,fn()=>throw new \RuntimeException('missing token passed'))->getStatusCode());
    }

    public function testDefaultsEnrollmentReplayAndCredentialSecrecy(): void
    {
        self::assertSame(['enabled'=>false,'max_concurrency'=>5,'revision'=>1,'scheduler'=>['state'=>'disabled','blockers'=>[]]],$this->admin('settings',[],'GET'));
        $i=$this->enrollment(); $first=$this->service->enroll($i['request']);
        Carbon::setTestNow(now()->addMinutes(20));
        self::assertSame($first,$this->service->enroll($i['request']));
        $bad=$i['request']; $bad['agent_token']=Protocol::token();
        $this->error('idempotency_conflict',fn()=>$this->service->enroll($bad));
        $dto=$this->admin('installations',[],'GET')['items'][0];
        self::assertFalse($dto['policy']['enabled']); self::assertFalse($dto['online']);
        self::assertSame('not_reported',$dto['capability']['reason']);
        self::assertStringNotContainsString($i['token'],json_encode($dto));
        self::assertStringNotContainsString($i['request']['enrollment_secret'],json_encode(DB::table('v2_node_update_enrollments')->get()));
        self::assertSame('registered',$this->admin('coverage',['node_id'=>'1'],'GET')['status']);
        self::assertSame('bootstrap_required',$this->admin('coverage',['node_id'=>'2'],'GET')['status']);
    }

    public function testEnrollmentScopeBoundariesAndNoLegacyBootstrapWithoutTicket(): void
    {
        $i=$this->enrollment();
        $this->error('scope_conflict',fn()=>$this->enrollment(1,['kind'=>'legacy','node_ids'=>[1]]));
        $this->error('validation_failed',fn()=>$this->admin('enrollments',['scope'=>['kind'=>'legacy','node_ids'=>[2,2]]]),422);
        $this->error('validation_failed',fn()=>$this->admin('enrollments',['scope'=>['kind'=>'legacy','node_ids'=>[2,3]]]),422);
        $bad=$i['request']; $bad['enrollment_id']=(string)Str::uuid();
        $this->error('invalid_credentials',fn()=>$this->service->enroll($bad),401);
        $ticket=$this->admin('enrollments',['scope'=>['kind'=>'machine','machine_id'=>2]]);
        $bad=array_replace($i['request'],['enrollment_id'=>$ticket['enrollment_id'],'enrollment_secret'=>$ticket['enrollment_secret']]);
        $this->error('scope_mismatch',fn()=>$this->service->enroll($bad),403);
    }

    public function testLegacyPartialDeletionKeepsAuthenticationPollAndHistoricalScope(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>null]);
        $scope=['kind'=>'legacy','node_ids'=>[2,1]];
        $installation=$this->enrollment(1,$scope);
        DB::table('v2_server')->where('id',1)->delete();
        self::assertSame($scope,$this->service->authenticate($installation['token'],$installation['id'])->scope);
        $this->service->poll($installation['token'],$this->report($installation));
        $this->service->maintain();
        $stored=$this->service->find('installations',$installation['id']);
        self::assertNull($stored->revoked_at); self::assertSame($scope,$stored->scope);
        self::assertSame(1,$stored->policy_revision);
        $replay=['protocol_version'=>1,'installation_id'=>$installation['id'],'agent_token'=>$installation['token'],
            'auth'=>['kind'=>'legacy','node_ids'=>[2],'token'=>'legacy-fixture-credential']];
        $this->error('scope_conflict',fn()=>$this->service->autoEnroll($replay));
        self::assertSame($scope,$stored->fresh()->scope);
    }

    public function testLegacyPartialDeletionStillRejectsAnyDisabledSurvivingNode(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2,3])->update(['machine_id'=>null]);
        $scope=['kind'=>'legacy','node_ids'=>[1,2,3]];
        $installation=$this->enrollment(1,$scope);
        DB::table('v2_server')->where('id',1)->delete();
        DB::table('v2_server')->where('id',2)->update(['enabled'=>false]);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($installation['token']),401);
        $this->error('invalid_credentials',fn()=>$this->service->poll($installation['token'],$this->report($installation)),401);
        $stored=$this->service->find('installations',$installation['id']);
        self::assertNotNull($stored->revoked_at); self::assertSame($scope,$stored->scope);
        DB::table('v2_server')->where('id',2)->update(['enabled'=>true]);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($installation['token']),401);
    }

    public function testLegacyPartialDeletionStillRejectsInactiveMachine(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>1]);
        $scope=['kind'=>'legacy','node_ids'=>[1,2]];
        $installation=$this->enrollment(1,$scope);
        DB::table('v2_server')->where('id',1)->delete();
        DB::table('v2_server_machine')->where('id',1)->update(['is_active'=>false]);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($installation['token']),401);
        $this->service->maintain();
        $stored=$this->service->find('installations',$installation['id']);
        self::assertNotNull($stored->revoked_at); self::assertSame($scope,$stored->scope);
        DB::table('v2_server_machine')->where('id',1)->update(['is_active'=>true]);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($installation['token']),401);
    }

    public function testLegacyAllNodesDeletedStillInvalidAndNeverRevivesRevokedInstallation(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>null]);
        $scope=['kind'=>'legacy','node_ids'=>[1,2]];
        $installation=$this->enrollment(1,$scope);
        DB::table('v2_server')->whereIn('id',[1,2])->delete();
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($installation['token']),401);
        $this->error('invalid_credentials',fn()=>$this->service->poll($installation['token'],$this->report($installation)),401);
        $stored=$this->service->find('installations',$installation['id']);
        self::assertNotNull($stored->revoked_at); self::assertSame($scope,$stored->scope);
        DB::table('v2_server')->insert(['id'=>2,'machine_id'=>null,'enabled'=>true]);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($installation['token']),401);
        self::assertSame($scope,$stored->fresh()->scope);
    }

    public function testInitialAutomaticAndTicketEnrollmentKeepStrictScopeValidation(): void
    {
        DB::table('v2_server')->whereIn('id',[1,2])->update(['machine_id'=>null]);
        $request=$this->automaticRequest();
        $request['auth']=['kind'=>'legacy','node_ids'=>[1,999],'token'=>'legacy-fixture-credential'];
        $this->error('scope_mismatch',fn()=>$this->service->autoEnroll($request),403);
        $request['auth']['node_ids']=[1,'999'];
        $this->error('validation_failed',fn()=>$this->service->autoEnroll($request),422);
        $this->error('scope_mismatch',fn()=>$this->admin('enrollments',['scope'=>['kind'=>'legacy','node_ids'=>[1,999]]]),403);
        $ticket=$this->admin('enrollments',['scope'=>['kind'=>'legacy','node_ids'=>[1,2]]]);
        DB::table('v2_server')->where('id',2)->delete();
        $request['enrollment_id']=$ticket['enrollment_id']; $request['enrollment_secret']=$ticket['enrollment_secret'];
        $request['auth']=['kind'=>'legacy','token'=>'legacy-fixture-credential'];
        $this->error('scope_mismatch',fn()=>$this->service->enroll($request),403);
        self::assertSame(0,$this->service->q('installations')->count());
        self::assertNull($this->service->find('enrollments',$ticket['enrollment_id'])->consumed_at);
    }

    public function testCredentialResetsAndDisablePermanentlyRevoke(): void
    {
        $i=$this->enrollment();
        ServerMachine::find(1)->update(['token'=>'new-machine-token']);
        ServerMachine::find(1)->update(['token'=>'machine-1']);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($i['token']),401);
        $legacy=$this->enrollment(2,['kind'=>'legacy','node_ids'=>[2]]);
        Setting::where('name','server_token')->first()->update(['value'=>'replacement']);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($legacy['token']),401);
        $j=$this->enrollment(3);
        ServerMachine::find(3)->update(['is_active'=>false]); ServerMachine::find(3)->update(['is_active'=>true]);
        $this->error('invalid_credentials',fn()=>$this->service->authenticate($j['token']),401);
    }

    public function testPublishDualArtifactsStrictVersionAndImmutableRelease(): void
    {
        $r=$this->release('v1.10.0',['amd64','arm64']); self::assertCount(4,$r['artifacts']);
        $data=array_intersect_key($r,array_flip(['version','os','min_agent_protocol','artifacts']));
        $this->error('version_conflict',fn()=>$this->admin('releases',$data));
        foreach (['latest','v01.2.3','v1.2.3-rc1'] as $version) {
            $bad=array_replace($data,['version'=>$version]);
            $this->error('validation_failed',fn()=>$this->admin('releases',$bad),422);
        }
        $data['version']='v2.0.0'; $data['artifacts'][0]['https_url']='https://user:password@example.test/x';
        $this->error('validation_failed',fn()=>$this->admin('releases',$data),422);
        $data['artifacts'][0]['https_url']='https://example.test/x'; $data['artifacts'][1]=$data['artifacts'][0];
        $this->error('validation_failed',fn()=>$this->admin('releases',$data),422);
        self::assertSame(1,Protocol::compare('v1.10.0','v1.9.999'));
        self::assertSame(-1,Protocol::compare('v1.2.99','v2.0.0'));
        self::assertSame('v1.10.0',$this->admin('releases/'.$r['id'].'/revoke')['version']);
    }

    public function testIdempotentClaimLeaseAndCrossInstallationProtection(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2); [$i,$j]=$ii;
        $claim=(string)Str::uuid(); $a=$this->claim($i,$tasks[0],$claim);
        Carbon::setTestNow(now()->addSeconds(30));
        $this->service->heartbeat($i['token'],$tasks[0],['installation_id'=>$i['id'],'attempt_id'=>$a['attempt_id'],'lease_token'=>$a['lease_token']]);
        self::assertSame($a,$this->claim($i,$tasks[0],$claim));
        self::assertSame(1,$this->service->q('attempts')->count());
        $this->error('not_found',fn()=>$this->claim($j,$tasks[0]),404);
        $this->error('scope_mismatch',fn()=>$this->service->poll($j['token'],$this->report($i)),403);
        $this->error('task_claimed',fn()=>$this->claim($i,$tasks[0]));
        $this->error('idempotency_conflict',fn()=>$this->service->claim($i['token'],$tasks[0],['installation_id'=>$i['id'],'claim_id'=>$claim,'policy_revision'=>3]));
    }

    public function testEventSequenceExactReplayRedactionAndSuccess(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(); $i=$ii[0]; $task=$tasks[0]; $a=$this->claim($i,$task);
        $e=$this->event($i,$task,$a,2,'downloading');
        $err=$this->error('expected_seq',fn()=>$this->service->event($i['token'],$task,$e)); self::assertSame(1,$err->extra['expected_seq']);
        $e['seq']=1; $e['message']='Bearer '.$i['token'];
        $first=$this->service->event($i['token'],$task,$e);
        self::assertSame($first,$this->service->event($i['token'],$task,$e));
        $different=$e; $different['message']='changed';
        $this->error('idempotency_conflict',fn()=>$this->service->event($i['token'],$task,$different));
        $this->send($i,$task,$a,2,'verifying_artifacts'); $this->send($i,$task,$a,3,'installing');
        $this->send($i,$task,$a,4,'verifying'); $done=$this->send($i,$task,$a,5,'succeeded');
        self::assertNull($done['lease_expires_at']); self::assertSame('succeeded',$done['state']);
        self::assertSame($first,$this->service->event($i['token'],$task,$e));
        $this->error('task_terminal',fn()=>$this->send($i,$task,$a,6,'failed','download_failed'));
        self::assertNull($this->service->find('installations',$i['id'])->active_task_id);
        self::assertSame('completed',$this->admin('batches/'.$b['id'],[],'GET')['state']);
        $events=$this->admin('tasks/'.$task.'/events',[],'GET');
        self::assertStringNotContainsString($i['token'],json_encode($events));
        self::assertStringNotContainsString($a['lease_token'],json_encode($events));
    }

    public function testPauseBeforeInstallingWinsAndResumeDoesNotReopenOldAttempt(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2); $i=$ii[0]; $task=$tasks[0]; $a=$this->claim($i,$task);
        $this->send($i,$task,$a,1,'downloading'); $this->send($i,$task,$a,2,'verifying_artifacts');
        $this->admin('batches/'.$b['id'].'/pause');
        $this->error('batch_paused',fn()=>$this->send($i,$task,$a,3,'installing'));
        self::assertNull($this->service->find('attempts',$a['attempt_id'])->installing_acked_at);
        $this->admin('batches/'.$b['id'].'/resume');
        $this->error('batch_paused',fn()=>$this->send($i,$task,$a,3,'installing'));
        $this->send($i,$task,$a,3,'canceled','batch_paused');
        self::assertSame('queued',$this->service->find('tasks',$tasks[1])->state);
        self::assertNotEmpty($this->claim($ii[1],$tasks[1])['attempt_id']);
    }

    public function testInstallingAckWinsCancelAndCanFinish(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2); $i=$ii[0]; $task=$tasks[0]; $a=$this->claim($i,$task);
        $this->installing($i,$task,$a); $this->admin('batches/'.$b['id'].'/cancel');
        self::assertSame('canceled',$this->service->find('tasks',$tasks[1])->state);
        self::assertSame('installing',$this->service->find('tasks',$task)->state);
        $this->send($i,$task,$a,4,'verifying'); $this->send($i,$task,$a,5,'succeeded');
        self::assertSame('canceled',$this->admin('batches/'.$b['id'],[],'GET')['state']);
    }

    public function testCancelBeforeInstallingClosesGateAndKeepsCapacityUntilReport(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(); $i=$ii[0]; $task=$tasks[0]; $a=$this->claim($i,$task);
        $this->send($i,$task,$a,1,'downloading'); $this->send($i,$task,$a,2,'verifying_artifacts');
        $this->admin('batches/'.$b['id'].'/cancel');
        $this->error('batch_canceled',fn()=>$this->send($i,$task,$a,3,'installing'));
        self::assertSame($task,$this->service->find('installations',$i['id'])->active_task_id);
        $this->send($i,$task,$a,3,'canceled','batch_canceled');
        self::assertNull($this->service->find('installations',$i['id'])->active_task_id);
    }

    public function testExpiredInstallingRetainsCapacityAllowsOrderedLateCompletion(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2,1); $i=$ii[0]; $task=$tasks[0]; $a=$this->claim($i,$task);
        $this->installing($i,$task,$a); Carbon::setTestNow(now()->addSeconds(121));
        $this->error('lease_expired',fn()=>$this->service->heartbeat($i['token'],$task,['installation_id'=>$i['id'],'attempt_id'=>$a['attempt_id'],'lease_token'=>$a['lease_token']]));
        self::assertSame('uncertain',$this->service->find('tasks',$task)->state);
        self::assertSame($task,$this->service->find('installations',$i['id'])->active_task_id);
        self::assertSame('paused',$this->service->find('batches',$b['id'])->state);
        $this->error('batch_paused',fn()=>$this->admin('batches/'.$b['id'].'/resume'));
        self::assertSame('uncertain',$this->send($i,$task,$a,4,'verifying')['state']);
        $this->send($i,$task,$a,5,'succeeded');
        $this->admin('batches/'.$b['id'].'/resume'); self::assertNotEmpty($this->claim($ii[1],$tasks[1]));
    }

    public function testExpiredBeforeAckNeverGrantsInstallingAndRequiresSafeTerminal(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(); $i=$ii[0]; $task=$tasks[0]; $a=$this->claim($i,$task);
        Carbon::setTestNow(now()->addSeconds(121));
        self::assertSame('uncertain',$this->send($i,$task,$a,1,'downloading')['state']);
        self::assertSame('uncertain',$this->send($i,$task,$a,2,'verifying_artifacts')['state']);
        $this->error('lease_expired',fn()=>$this->send($i,$task,$a,3,'installing'));
        $this->error('invalid_transition',fn()=>$this->send($i,$task,$a,3,'succeeded'));
        self::assertSame('failed',$this->send($i,$task,$a,3,'failed','lease_expired')['state']);
    }

    public function testCapacityShrinkDoesNotTerminateActiveAndNeverOverbooks(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(3,2);
        $a=$this->claim($ii[0],$tasks[0]); $this->claim($ii[1],$tasks[1]);
        $this->error('capacity_exhausted',fn()=>$this->claim($ii[2],$tasks[2]));
        $this->admin('settings',['enabled'=>true,'max_concurrency'=>1,'revision'=>2],'PATCH');
        self::assertSame(2,$this->service->q('tasks')->where('state','claimed')->count());
        $this->error('capacity_exhausted',fn()=>$this->claim($ii[2],$tasks[2]));
        $this->send($ii[0],$tasks[0],$a,1,'canceled','policy_disabled');
        $this->error('capacity_exhausted',fn()=>$this->claim($ii[2],$tasks[2]));
    }

    public function testFailurePauseBaselineAndUncertainManualResolution(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(3,3); $a=$this->claim($ii[0],$tasks[0]);
        $this->send($ii[0],$tasks[0],$a,1,'failed','download_failed');
        self::assertSame('paused',$this->service->find('batches',$b['id'])->state);
        $this->admin('batches/'.$b['id'].'/resume'); self::assertSame(1,$this->service->find('batches',$b['id'])->failure_baseline);
        $a=$this->claim($ii[1],$tasks[1]); Carbon::setTestNow(now()->addSeconds(121)); $this->service->maintain();
        $this->error('validation_failed',fn()=>$this->admin('tasks/'.$tasks[1].'/resolve',['state'=>'failed','reason'=>'verified stopped','agent_stopped'=>false]),422);
        $result=$this->admin('tasks/'.$tasks[1].'/resolve',['state'=>'failed','reason'=>'Agent stopped; original binaries verified onsite.','agent_stopped'=>true]);
        self::assertSame('manual_resolution',$result['code']);
        $this->error('task_terminal',fn()=>$this->send($ii[1],$tasks[1],$a,1,'failed','lease_expired'));
        self::assertSame('paused',$this->service->find('batches',$b['id'])->state);
    }

    public function testPolicyDisableAndReleaseRevocationCancelQueuedButPermitRecovery(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2); $a=$this->claim($ii[0],$tasks[0]); $this->installing($ii[0],$tasks[0],$a);
        $this->admin('releases/'.$r['id'].'/revoke'); self::assertSame('canceled',$this->service->find('tasks',$tasks[1])->state);
        $this->admin('settings',['enabled'=>false,'max_concurrency'=>5,'revision'=>2],'PATCH');
        $this->send($ii[0],$tasks[0],$a,4,'rolling_back','health_failed');
        $this->send($ii[0],$tasks[0],$a,5,'rolled_back','health_failed');
        self::assertSame('rolled_back',$this->service->find('tasks',$tasks[0])->state);
    }

    public function testVersionPoliciesCapabilityAndPreviewCreateRecheck(): void
    {
        $r=$this->release(); $i=$this->enrollment();
        $this->admin('settings',['enabled'=>true,'max_concurrency'=>5,'revision'=>1],'PATCH');
        $this->admin('installations/'.$i['id'].'/policy',['enabled'=>true,'target_release_id'=>$r['id'],'revision'=>1],'PATCH');
        $preview=fn()=>$this->admin('batches/preview',['release_id'=>$r['id'],'installation_ids'=>[$i['id']]]);
        self::assertSame('unsupported',$preview()['excluded'][0]['code']);
        foreach ([['v2.0.0','v2.0.0','downgrade_forbidden'],['v1.2.3','v1.2.3','version_conflict'],['v1.2.2','v1.2.1','binary_version_mismatch'],[null,null,'version_unknown']] as [$mi,$xb,$expected]) {
            $this->service->poll($i['token'],$this->report($i,['versions'=>['mi_node'=>$mi,'xbctl'=>$xb]]));
            self::assertSame($expected,$preview()['excluded'][0]['code']);
        }
        $this->service->poll($i['token'],$this->report($i)); self::assertSame([$i['id']],$preview()['eligible_ids']);
        $this->admin('installations/'.$i['id'].'/policy',['enabled'=>false,'target_release_id'=>$r['id'],'revision'=>2],'PATCH');
        $this->error('validation_failed',fn()=>$this->admin('batches',['release_id'=>$r['id'],'installation_ids'=>[$i['id']]]),422);
    }

    public function testAdminIdempotencyRevisionPaginationUnknownFieldsAndTicketOnce(): void
    {
        $key=(string)Str::uuid(); $d=['enabled'=>true,'max_concurrency'=>3,'revision'=>1];
        $result=$this->admin('settings',$d,'PATCH',$key); self::assertSame($result,$this->admin('settings',$d,'PATCH',$key));
        $this->error('idempotency_conflict',fn()=>$this->admin('settings',array_replace($d,['max_concurrency'=>4]),'PATCH',$key));
        $this->error('revision_conflict',fn()=>$this->admin('settings',$d,'PATCH'));
        $this->error('validation_failed',fn()=>$this->admin('settings',$d+['command'=>'anything'],'PATCH'),422);
        $this->release(); $this->release('v1.2.4');
        $page=$this->admin('releases',['page'=>'2','page_size'=>'1'],'GET'); self::assertSame(2,$page['total']); self::assertCount(1,$page['items']);
        $this->error('validation_failed',fn()=>$this->admin('releases',['page_size'=>101],'GET'),422);
        $key=(string)Str::uuid(); $d=['scope'=>['kind'=>'machine','machine_id'=>1]];
        self::assertArrayHasKey('enrollment_secret',$this->admin('enrollments',$d,'POST',$key));
        self::assertArrayNotHasKey('enrollment_secret',$this->admin('enrollments',$d,'POST',$key));
        self::assertSame(1,$this->service->q('requests')->where('key',$key)->count());
        self::assertSame(1,$this->service->q('requests')->where('route','PATCH settings')->count());
    }

    public function testSameVersionMatchingHashesSkippedAndActiveBatchUnique(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2);
        $this->error('active_batch',fn()=>$this->admin('batches',['release_id'=>$r['id'],'installation_ids'=>[$ii[0]['id']]]));
        $d=$this->report($ii[0],['versions'=>['mi_node'=>'v1.2.3','xbctl'=>'v1.2.3'],'installed_sha256'=>['mi_node'=>str_repeat('a',64),'xbctl'=>str_repeat('b',64)]]);
        self::assertNull($this->service->poll($ii[0]['token'],$d)['candidate']);
        self::assertSame('skipped',$this->service->find('tasks',$tasks[0])->state);
        self::assertSame('already_current',$this->service->find('tasks',$tasks[0])->code);
    }

    public function testPollNeverCompletesActiveTransactionAndActiveHintBlocksClaim(): void
    {
        [$ii,$r,$b,$tasks]=$this->prepare(2); $a=$this->claim($ii[0],$tasks[0]);
        $this->service->poll($ii[0]['token'],$this->report($ii[0],['capability'=>['status'=>'unsupported','reason'=>'local_disabled']]));
        self::assertSame('claimed',$this->service->find('tasks',$tasks[0])->state);
        $hint=['task_id'=>$tasks[0],'attempt_id'=>$a['attempt_id'],'last_seq'=>0,'phase'=>'claimed'];
        $this->service->poll($ii[1]['token'],$this->report($ii[1],['active_attempt'=>$hint]));
        $this->error('task_claimed',fn()=>$this->claim($ii[1],$tasks[1]));
    }
}
