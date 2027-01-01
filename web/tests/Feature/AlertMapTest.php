<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use App\Services\ResourceAreas;
use App\Services\ResourceDirectory;
use Tests\TestCase;

final class AlertMapTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/officer/reviews';
    private User $officer;
    private User $reporter;
    private Incident $case;
    private User $admin;
    private int $matara;
    private int $kandy;
    private int $category;

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use only the in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['incident_map.exact_demo'=>false]);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-24 13:30:00', 'UTC'));
        Notification::fake();
        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->matara = DB::table('districts')->insertGetId(['name' => 'Matara']);
        $this->kandy = DB::table('districts')->insertGetId(['name' => 'Kandy']);
        $this->category = DB::table('disaster_categories')->insertGetId(['name' => 'Earthquake']);
        $this->admin = $this->member('admin');
        $this->officer = $this->member('officer');
        $this->reporter = $this->member('civilian');
        $this->case = $this->reportBy($this->reporter);
    }

    private function submit(array $override = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->officer)
            ->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', $override + [
                'decision' => 'Verified', 'confirmed_severity' => 'High',
                'radius_m' => 1500, 'location_checked' => true,
            ]);
    }

    private function member(string $role, bool $active = true, bool $verified = true): User
    {
        $id = DB::table('users')->insertGetId([
            'role_id' => DB::table('roles')->where('code', $role)->value('id'),
            'name' => 'Test '.ucfirst($role), 'email' => Str::uuid().'@example.test',
            'active' => $active, 'email_verified_at' => $verified ? now('UTC') : null,
            'password' => 'unused-in-test', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        return User::findOrFail($id);
    }

    private function reportBy(User $user, string $severity = 'Medium', ?int $district = null): Incident
    {
        $id = DB::table('incidents')->insertGetId([
            'reference' => 'DMEAS-'.strtoupper((string) Str::ulid()), 'reporter_id' => $user->id,
            'category_id' => $this->category, 'district_id' => $district ?? $this->matara,
            'title' => 'Water across the main road', 'description' => 'Test information only.',
            'severity' => $severity, 'latitude' => '5.949139', 'longitude' => '80.540771',
            'reported_at' => '2026-12-22 05:00:00',
        ]);
        DB::table('status_events')->insert([
            'incident_id' => $id, 'actor_id' => $user->id, 'status' => 'Reported',
            'sequence_no' => 1, 'recorded_at' => now('UTC'), 'note' => 'Internal only',
        ]);

        return Incident::findOrFail($id);
    }

    private function enable(User $civilian, array $data = []): void
    {
        $this->actingAs($civilian)->post('/alerts/location', $data + [
            'consent' => '1', 'latitude' => '5.955000', 'longitude' => '80.540000',
        ])->assertRedirect('/alerts')->assertSessionHasNoErrors();
    }

    private function event(string $status, int $seq): void
    {
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'sequence_no' => $seq,
            'status' => $status, 'actor_id' => $this->officer->id, 'note' => 'Private note',
            'recorded_at' => now('UTC')->addMinutes($seq),
        ]);
    }

    private const FEED = '/emergency-resources/updates?areas=1';
    private const FINDER = '/emergency-resources';

    private function mailMode(): void
    {
        config(['dmeas_alertmap.email'=>true,'dmeas_alertmap.only'=>'',
            'queue.connections.database.connection'=>'sqlite','queue.connections.database.table'=>'jobs',
            'queue.connections.database.driver'=>'database','mail.default'=>'array','mail.from.address'=>'desk@example.test']);
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        app()->instance('mail.manager',Mail::getFacadeRoot());
    }

    private function workMail(): void
    {
        $job=\Illuminate\Support\Facades\Queue::connection('database')->pop('dmeas-mail');
        self::assertNotNull($job);
        $job->fire();
        $job->delete();
    }

    private function letters()
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }

    public function test_only_verified_in_zone_recipients_get_encrypted_jobs_and_one_private_email(): void
    {
        $this->mailMode();
        $this->enable($this->reporter);
        $this->enable($this->member('civilian'), ['latitude'=>'6.000000']);
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts',1);
        $this->assertDatabaseCount('jobs',1);
        $this->workMail();
        $this->assertDatabaseCount('jobs',1);
        $payload=DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString($this->reporter->email,$payload);
        $this->assertStringNotContainsString('recipient',$payload);
        $this->workMail();
        (new \App\Jobs\DisasterEmail(1,$this->reporter->id))->handle();
        self::assertCount(1,$this->letters());
        $msg=$this->letters()->first()->getOriginalMessage();
        self::assertSame($this->reporter->email,$msg->getTo()[0]->getAddress());
        self::assertCount(1,$msg->getTo());
        self::assertSame([],$msg->getCc());
        self::assertSame([],$msg->getBcc());
        foreach(['Earthquake in Matara','High','1,500 m','/alerts','/emergency-resources?focus=','Sri Lanka'] as $v)
            self::assertStringContainsString($v,$msg->getTextBody());
        foreach(['5.955','80.54','Water across','Test information','Internal only'] as $v)
            self::assertStringNotContainsString($v,$msg->getTextBody());
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_rollback_disables_queue_dispatch(): void
    {
        $this->mailMode();
        $this->enable($this->reporter);
        DB::beginTransaction();
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('jobs',0);
        DB::rollBack();
        $this->assertDatabaseCount('jobs',0);
        $this->assertDatabaseCount('local_alerts',0);
    }

    public function test_rejection_does_not_queue_email(): void
    {
        $this->mailMode();
        $this->enable($this->reporter);
        $this->actingAs($this->officer)->postJson(self::QUEUE.'/'.$this->case->reference.'/decision',
            ['decision'=>'Rejected','reason'=>'Cannot verify'])->assertCreated();
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_disabled_recipient_expiry_and_test_allowlist_protect_mail(): void
    {
        $this->mailMode();
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->workMail();
        $id=$this->reporter->id;
        DB::table('users')->where('id',$id)->update(['active'=>false]);
        $this->workMail();
        self::assertCount(0,$this->letters());
        DB::table('users')->where('id',$id)->update(['active'=>true]);
        $job=new \App\Jobs\DisasterEmail((int)DB::table('verifications')->value('id'),$id);
        config(['dmeas_alertmap.only'=>'other@example.test']);
        $job->handle();
        config(['dmeas_alertmap.only'=>'']);
        $this->travel(16)->minutes();
        $job->handle();
        self::assertCount(0,$this->letters());
    }

    public function test_no_delivery_for_closed_report_or_changed_address(): void
    {
        $this->mailMode();
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->workMail();
        DB::table('users')->where('id',$this->reporter->id)->update(['email_verified_at'=>now('UTC')->addMinute()]);
        $this->workMail();
        self::assertCount(0,$this->letters());
        DB::table('users')->where('id',$this->reporter->id)->update(['email_verified_at'=>now('UTC')->subDay()]);
        $this->event('Closed',3);
        (new \App\Jobs\DisasterEmail((int)DB::table('verifications')->value('id'),$this->reporter->id))->handle();
        self::assertCount(0,$this->letters());
    }

    public function test_transport_failure_is_redacted_and_preserves_original_alert(): void
    {
        $this->mailMode();
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->workMail();
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('SMTP private details'));
        try {
            $this->workMail();
            self::fail('Expected a worker failure');
        } catch (\RuntimeException $e) {
            self::assertSame('DMEAS alert mail failed. Check queue and SMTP configuration.',$e->getMessage());
            self::assertNull($e->getPrevious());
        }
        $this->assertDatabaseCount('local_alerts',1);
        $this->assertDatabaseCount('verified_zones',1);
    }

    public function test_national_layer_covers_25_districts_and_does_not_insert_managed_records(): void
    {
        config(['dmeas_alertmap.national'=>true]);
        $this->seed(\Database\Seeders\ReportingLookupSeeder::class);
        $sites=collect(ResourceAreas::snapshot()['items'])->where('source','OSM');
        self::assertCount(25,$sites->pluck('district')->unique());
        self::assertGreaterThan(1000,count($sites));
        self::assertSame(count($sites),$sites->pluck('key')->unique()->count());
        self::assertTrue($sites->every(fn($r)=>$r['route']===null && \App\Services\ResourceRoute::inRegion([$r['lat'],$r['lng']])));
        foreach(['Police','Hospital','Fire & rescue','Medical centre'] as $name)
            self::assertTrue($sites->contains('service',$name));
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_map_changes_are_validated_and_location_details_are_private(): void
    {
        config(['dmeas_alertmap.national'=>true,'resource_routes.local_osrm'=>true]);
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->actingAs($this->reporter);
        $reply=$this->getJson(self::FEED)->assertOk()->assertDontSee('5.949139')->assertDontSee($this->reporter->email);
        $token=$reply->json('routeRevision');
        self::assertNotEmpty(collect($reply->json('items'))->where('source','OSM')->filter(fn($r)=>count($r['affected']))->all());
        $headers=['X-DMEAS-Snapshot'=>'no-'.$token];
        $this->getJson(self::FEED,$headers)->assertNoContent();
        $this->event('Closed',3);
        $this->getJson(self::FEED,$headers)->assertOk()->assertJsonCount(0,'zones');
        $this->get(self::FINDER)->assertOk()->assertSee('Search radius')->assertSee('dmeas-alertmap.css');
    }

    public function test_local_admin_retirement_and_disabled_district_win(): void
    {
        config(['dmeas_alertmap.national'=>true]);
        $key='R-01MATARAH00000000000000003';
        \App\Services\DirectoryPlaces::publish($this->admin->id,[$key]);
        $items=collect(ResourceAreas::snapshot()['items']);
        self::assertFalse($items->contains('key','OSM-W362364038'));
        self::assertTrue($items->contains('key',$key));
        DB::table('resource_versions')->where('resource_key',$key)->update(['active'=>false]);
        $items=collect(ResourceAreas::snapshot()['items']);
        self::assertFalse($items->contains('key','OSM-W362364038'));
        self::assertFalse($items->contains('key',$key));
        DB::table('districts')->where('id',$this->matara)->update(['active'=>false]);
        self::assertFalse(collect(ResourceAreas::snapshot()['items'])->contains('district','Matara'));
    }

    public function test_road_request_for_unconfirmed_shelter_is_refused(): void
    {
        config(['dmeas_alertmap.national'=>true, 'resource_routes.local_osrm'=>true]);
        $this->seed(\Database\Seeders\ReportingLookupSeeder::class);
        $snapshot=ResourceAreas::snapshot();
        $key=collect($snapshot['items'])->firstWhere('source','NSDI')['key'] ?? 'NSDI-S1';
        $this->actingAs($this->reporter)->postJson(self::FINDER.'/suggest',['mode'=>'road','key'=>$key,
            'lat'=>'7.570000','lng'=>'80.965000','consent'=>true,
            'revision'=>\App\Services\ResourceRoute::revision($snapshot)])->assertStatus(404);
    }
}
