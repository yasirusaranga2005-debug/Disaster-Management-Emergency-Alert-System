<?php

namespace Tests\Feature;

use App\Jobs\DmeasQueueProbe;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB, Queue};
use Tests\TestCase;

final class QueueReadinessTest extends TestCase
{
    use RefreshDatabase;

    private const REF = 'a0b1c2d3e4f506172839405162738495';
    private object $broker;

    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || config('database.default')!=='sqlite'
            || config('database.connections.sqlite.database')!==':memory:' || config('database.connections.sqlite.url')
            || config('mail.default')!=='array' || config('cache.default')!=='array' || config('session.driver')!=='array') {
            throw new \RuntimeException('Use phpunit.reporting.xml with in-memory SQLite and array mail, cache and session.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!config('app.key')) config(['app.key'=>'base64:'.base64_encode(random_bytes(32))]);
        config([
            'queue.default'=>'database', 'queue.connections.database.connection'=>'sqlite',
            'queue.connections.database.queue'=>'dmeas-live', 'queue.connections.database.table'=>'jobs',
            'queue.failed.driver'=>'database-uuids', 'queue.failed.table'=>'failed_jobs', 'queue.failed.database'=>'sqlite',
            'broadcasting.default'=>'reverb',
            'broadcasting.connections.reverb'=>['driver'=>'reverb','options'=>['scheme'=>'http','host'=>'127.0.0.1','port'=>8080]],
        ]);
        $this->broker = new class implements Factory {
            public array $events = [];
            public bool $offline = false;
            public function connection($name = null) {
                if ($name !== 'reverb') throw new \LogicException('Wrong transport');
                return $this;
            }
            public function broadcast($channels,$event,$payload): void {
                if ($this->offline) throw new \RuntimeException('Do not disclose internal transport details');
                $this->events[] = [$channels,$event,$payload];
            }
        };
        app()->instance(Factory::class, $this->broker);
    }

    private function send(): string
    {
        $code = Artisan::call('dmeas:queue-check', ['--probe'=>self::REF]);
        $out = Artisan::output();
        $this->assertSame(0,$code,$out);
        $this->assertSame(1,preg_match('/DMEAS_QUEUED=([a-f0-9]{32})/',$out,$m));
        return $m[1];
    }

    public function test_preflight_does_not_modify_existing_rows(): void
    {
        $this->send();
        $before = DB::table('jobs')->first();
        $this->assertNotNull($before);
        $this->assertSame(0,Artisan::call('dmeas:queue-check'));
        $this->assertStringContainsString('No job sent',Artisan::output());
        $this->assertEquals([$before], DB::table('jobs')->get()->all());
        $this->assertDatabaseCount('failed_jobs',0);
        $this->assertSame([], $this->broker->events);
    }

    public function test_encrypted_database_job_is_consumed_once_and_sends_only_a_receipt(): void
    {
        $receipt = $this->send();
        $row = DB::table('jobs')->sole();
        $this->assertSame('dmeas-live',$row->queue);
        $this->assertStringNotContainsString(self::REF, $row->payload);
        $this->assertStringNotContainsString($receipt, $row->payload);
        $this->assertSame([], $this->broker->events);
        $this->assertSame(0,Artisan::call('queue:work',[
            'connection'=>'database','--queue'=>'dmeas-live','--once'=>true,'--sleep'=>0,'--timeout'=>0,'--tries'=>1,
        ]));
        $this->assertDatabaseCount('jobs',0);
        $this->assertDatabaseCount('failed_jobs',0);
        $this->assertSame([[['dmeas-probe-'.self::REF],'dmeas.queue.probe',['receipt'=>$receipt]]],$this->broker->events);
        $this->assertNull(Queue::connection('database')->pop('dmeas-live'));
    }

    public function test_rolled_back_transaction_leaves_nothing_for_worker(): void
    {
        DB::beginTransaction();
        try {
            $this->send();
            $this->assertDatabaseCount('jobs',0);
        } finally { DB::rollBack(); }
        $this->assertDatabaseCount('jobs',0);
        $this->assertSame([], $this->broker->events);
    }

    public function test_commit_publishes_work_only_after_transaction_finishes(): void
    {
        DB::transaction(function () {
            $this->send();
            $this->assertDatabaseCount('jobs',0);
        });
        $this->assertDatabaseCount('jobs',1);
        $this->assertSame([], $this->broker->events);
    }

    public function test_expired_probe_does_not_broadcast(): void
    {
        $this->send();
        $this->travel(70)->seconds();
        Queue::connection('database')->pop('dmeas-live')->fire();
        $this->assertDatabaseCount('jobs',0);
        $this->assertSame([], $this->broker->events);
    }

    public function test_offline_transport_error_is_sanitised(): void
    {
        $this->broker->offline = true;
        $this->send();
        try {
            Queue::connection('database')->pop('dmeas-live')->fire();
            $this->fail('Transport failure was ignored.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Local Reverb did not accept the queue probe.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertSame([], $this->broker->events);
    }

    public function test_wrong_queue_or_transport_cannot_report_success(): void
    {
        foreach (['queue.default'=>'sync','queue.connections.database.queue'=>'default',
            'queue.failed.driver'=>'null','broadcasting.default'=>'log',
            'broadcasting.connections.reverb.options.host'=>'example.invalid'] as $key=>$value) {
            $prev = config($key);
            config([$key=>$value]);
            $this->assertSame(1, Artisan::call('dmeas:queue-check',['--probe'=>self::REF]));
            config([$key=>$prev]);
        }
        $this->assertDatabaseCount('jobs',0);
        $this->assertSame([], $this->broker->events);
    }

    public function test_invalid_channel_is_rejected_before_enqueue(): void
    {
        $this->assertSame(1,Artisan::call('dmeas:queue-check',['--probe'=>'private-account.1']));
        $this->assertDatabaseCount('jobs',0);
        $this->assertSame([], $this->broker->events);
    }
}
