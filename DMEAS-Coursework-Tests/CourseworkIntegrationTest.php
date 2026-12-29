<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\User;
use App\Services\IncidentAnalytics;
use App\Services\ResourceAreas;
use App\Services\ResourceDirectory;
use App\Services\ResourceRoute;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CourseworkIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = [
        'Police Department', 'Fire and Rescue Services', 'Disaster Management Centre',
        'Hospitals and Ambulance Services', 'Local Government Authorities',
    ];
    private const PLACES = [
        'Matara'=>['5.949139','80.540771'],
        'Galle'=>['6.032000','80.216000'],
        'Kandy'=>['7.290600','80.633700'],
    ];
    private const PRIVATE_TITLE = 'Restricted exercise title';
    private const PRIVATE_NOTE = 'Confidential drill description';
    private const FEED = '/emergency-resources/updates?areas=1';
    private User $admin;
    private User $officer;
    private User $reporter;
    private array $districts;
    private int $category;

    // Laravel calls this before any database refresh. Check configuration before opening a connection.
    protected function beforeRefreshingDatabase(): void
    {
        $config = config('database.connections.sqlite');
        if (!app()->environment('testing') || app()->configurationIsCached()
            || config('database.default') !== 'sqlite' || ($config['driver'] ?? '') !== 'sqlite'
            || ($config['database'] ?? '') !== ':memory:' || !empty($config['url'])
            || isset($config['read']) || isset($config['write'])) {
            throw new \RuntimeException('Only uncached testing with in-memory SQLite is allowed.');
        }
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Unexpected database. Refusing to refresh.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-27 08:00:00', 'UTC'));
        config(['affected_areas.Earthquake.High'=>2000, 'incident_map.exact_demo'=>false,
            'browser_push.enabled'=>false, 'resource_routes.local_osrm'=>false, 'logging.default'=>'null']);
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        $this->seed(RoleSeeder::class);
        foreach (array_keys(self::PLACES) as $district) {
            $this->districts[$district] = DB::table('districts')->insertGetId(['name'=>$district]);
        }
        $this->category = DB::table('disaster_categories')->insertGetId(['name'=>'Earthquake']);
        $this->admin = $this->member('admin');
        $this->officer = $this->member('officer');
        $this->reporter = $this->member('civilian');
    }

    private function member(string $role = 'civilian'): User
    {
        $id = DB::table('users')->insertGetId([
            'role_id'=>DB::table('roles')->where('code',$role)->value('id'),
            'name'=>'Test '.ucfirst($role), 'email'=>Str::uuid().'@example.test',
            'active'=>true, 'email_verified_at'=>now('UTC'), 'password'=>'unused-in-test',
            'created_at'=>now('UTC'), 'updated_at'=>now('UTC'),
        ]);
        return User::findOrFail($id);
    }

    private function office(string $type, string $district='Matara', ?int $category=null): int
    {
        $name = "Demo $district $type";
        $this->actingAs($this->admin)->post('/admin/authorities',[
            'district_id'=>$this->districts[$district], 'name'=>$name, 'type'=>$type,
            'categories'=>[$category ?? $this->category], 'active'=>'1', 'officers'=>[$this->officer->id],
        ])->assertRedirect('/admin/authorities')->assertSessionHasNoErrors();
        return (int) DB::table('authorities')->where('name',$name)->sole()->id;
    }

    private function report(string $district='Matara'): Incident
    {
        [$lat,$lon] = self::PLACES[$district];
        $page = $this->actingAs($this->reporter)->get('/reports/create')->assertOk();
        $receipt = $this->postJson('/reports',[
            'submission_token'=>$page->viewData('submissionToken'), 'title'=>self::PRIVATE_TITLE,
            'district_id'=>$this->districts[$district], 'category_id'=>$this->category,
            'description'=>self::PRIVATE_NOTE, 'severity'=>'High', 'latitude'=>$lat,'longitude'=>$lon,
        ])->assertCreated()->assertJsonPath('duplicate',false);
        return Incident::where('reference',$receipt->json('reference'))->sole();
    }

    private function locate(User $user, string $latitude='5.955000', string $longitude='80.540000'): void
    {
        $this->actingAs($user)->post('/alerts/location',compact('latitude','longitude')+['consent'=>'1'])
             ->assertRedirect('/alerts')->assertSessionHasNoErrors();
    }

    private function decide(Incident $case, ?User $as=null, bool $reject=false)
    {
        return $this->actingAs($as ?? $this->officer)->postJson('/officer/reviews/'.$case->reference.'/decision',
            $reject ? ['decision'=>'Rejected','reason'=>'Rejected synthetic exercise']
                : ['decision'=>'Verified','confirmed_severity'=>'High','radius_m'=>1500,'location_checked'=>true]);
    }

    private function situation(Incident $case, string $status)
    {
        $id = DB::table('verifications')->where('incident_id',$case->id)->sole()->id;
        return $this->actingAs($this->officer)->postJson("/officer/verifications/$id/situation",[
            'status'=>$status,
            'version'=>(int)DB::table('response_versions')->where('incident_id',$case->id)->value('version'),
            'sequence'=>DB::table('status_events')->where('incident_id',$case->id)->max('sequence_no'),
        ]);
    }

    private function statistics(): array
    {
        return app(IncidentAnalytics::class)->build(['from'=>'2026-12-27','to'=>'2026-12-27'],CarbonImmutable::now('UTC'));
    }

    private function noDelivery(): void
    {
        foreach (['local_alerts','verified_zones','referrals','automatic_referrals','assignments'] as $table) {
            $this->assertDatabaseCount($table,0);
        }
    }

    public function test_only_five_matching_offices_receive_one_referral_each_after_verification(): void
    {
        $ids = [];
        foreach (self::TYPES as $type) $ids[] = $this->office($type);
        $this->office(self::TYPES[0],'Galle');
        $flood = DB::table('disaster_categories')->insertGetId(['name'=>'Flood']);
        $this->office('Flood desk','Matara',$flood);
        $this->locate($this->reporter);
        $case = $this->report();
        $this->noDelivery();
        $this->decide($case)->assertCreated()->assertHeader('X-DMEAS-Referral-Count','5');
        $this->decide($case)->assertStatus(409);
        $this->assertSame($ids, DB::table('referrals')->orderBy('authority_id')->pluck('authority_id')->all());
        $this->assertDatabaseCount('automatic_referrals',5);
        $this->assertDatabaseCount('verified_zones',1);
        $this->assertDatabaseCount('local_alerts',1);
        $this->assertDatabaseCount('assignments',0);
        $totals = $this->statistics()['totals'];
        foreach (['reports','verified','alerts','zones'] as $field) $this->assertSame(1,$totals[$field],$field);
    }

    public function test_confirmed_radius_controls_personal_alerts_while_the_shared_map_protects_private_data(): void
    {
        $near = $this->member();
        $far = $this->member();
        $this->locate($near);
        $this->locate($far,'5.965000','80.540771');
        $case = $this->report();
        $this->decide($case)->assertCreated()->assertHeader('X-DMEAS-Referral-Count','0');
        $this->assertDatabaseHas('verified_zones',['suggested_radius_m'=>2000]);
        $this->assertSame([$near->id],DB::table('local_alerts')->pluck('user_id')->all());
        $this->actingAs($near)->getJson('/alerts/updates?panel=list')->assertOk()
            ->assertJsonPath('unread',1)->assertSee($case->reference)->assertDontSee(self::PRIVATE_TITLE)
            ->assertDontSee(self::PRIVATE_NOTE)->assertDontSee($this->reporter->email);
        $this->actingAs($far)->getJson('/alerts/updates?panel=list')->assertOk()
            ->assertJsonPath('unread',0)->assertDontSee($case->reference);
        $this->getJson('/incident-map/updates?exact=1')->assertOk()->assertJsonPath('exact',false)
            ->assertJsonPath('zones.0.reference',$case->reference)->assertJsonPath('zones.0.radius',1500)
            ->assertDontSee('5.949139')->assertDontSee($near->email)->assertDontSee(self::PRIVATE_TITLE)
            ->assertDontSee(self::PRIVATE_NOTE);
    }

    public function test_rejection_and_unauthorised_decisions_never_publish_a_zone_alert_or_referral(): void
    {
        $this->office(self::TYPES[1]);
        $this->locate($this->reporter);
        $case = $this->report();
        foreach ([$this->reporter, $this->member('responder')] as $actor) {
            $this->decide($case,$actor)->assertForbidden();
            $this->getJson('/admin/monitoring/updates')->assertForbidden();
        }
        $this->assertDatabaseCount('verifications',0);
        $this->decide($case,reject:true)->assertCreated();
        $this->assertSame('Rejected',$case->fresh()->latestStatus->status);
        $this->noDelivery();
        $this->actingAs($this->reporter)->getJson('/incident-map/updates')->assertOk()->assertJsonCount(0,'zones');
        $this->actingAs($this->admin)->get('/admin/monitoring')->assertOk()
            ->assertSee($case->reference)->assertDontSee('Rejected synthetic exercise')->assertDontSee(self::PRIVATE_NOTE);
    }

    public function test_failure_at_the_fifth_office_rolls_back_even_the_alerts_and_a_retry_delivers_once(): void
    {
        foreach (self::TYPES as $type) $this->office($type);
        $this->locate($this->reporter);
        $case = $this->report();
        DB::statement("CREATE TRIGGER fifth_office BEFORE INSERT ON automatic_referrals
            WHEN (SELECT COUNT(*) FROM automatic_referrals)=4
            BEGIN SELECT RAISE(ABORT, 'Simulated final referral failure'); END");
        try {
            $this->decide($case)->assertStatus(500);
            $this->noDelivery();
            $this->assertDatabaseCount('verifications',0);
            $this->assertDatabaseCount('status_events',1);
            $this->assertSame('Reported',$case->fresh()->latestStatus->status);
        } finally {
            DB::statement('DROP TRIGGER fifth_office');
        }
        $this->decide($case)->assertCreated()->assertHeader('X-DMEAS-Referral-Count','5');
        $this->assertDatabaseCount('local_alerts',1);
        $this->assertDatabaseCount('verifications',1);
        $this->assertDatabaseCount('status_events',2);
        $this->assertDatabaseCount('referrals',5);
        $this->assertDatabaseCount('automatic_referrals',5);
    }

    public function test_announcements_follow_original_recipients_after_expiry_and_each_status_has_new_read_state(): void
    {
        $this->office(self::TYPES[2]);
        $near = $this->member();
        $late = $this->member();
        $this->locate($near);
        $case = $this->report();
        $this->decide($case)->assertCreated();
        $id = DB::table('verifications')->sole()->id;
        $this->actingAs($near)->postJson("/alerts/$id/read",['sequence'=>2])->assertOk();
        $this->getJson('/alerts/updates')->assertJsonPath('unread',0);
        $this->travel(65)->minutes();
        $this->assertSame(1,\App\Services\LocalAlerts::purge());
        $this->locate($late);
        $this->situation($case,'Under Investigation')->assertCreated();
        $this->actingAs($near)->getJson('/alerts/updates')->assertJsonPath('unread',1)
            ->assertJsonPath('latest.status','Under Investigation');
        $this->postJson("/alerts/$id/read",['sequence'=>2])->assertOk();
        $this->getJson('/alerts/updates')->assertJsonPath('unread',1);
        $this->actingAs($this->officer)->postJson('/messages/send',[
            'target'=>"civilian:$id",'body'=>'Simulation update','request_key'=>(string)Str::uuid(),'confirm'=>true,
        ])->assertCreated();
        $this->actingAs($near)->getJson('/messages/updates')->assertOk()->assertJsonPath('posts.0.body','Simulation update')
            ->assertDontSee(self::PRIVATE_TITLE)->assertDontSee($this->officer->email);
        $this->actingAs($late)->getJson('/messages/updates')->assertOk()->assertJsonCount(0,'posts');
        $this->getJson('/alerts/updates')->assertJsonPath('unread',0);
    }

    public function test_receipt_dispatch_responder_progress_closure_and_analytics_agree_on_one_case(): void
    {
        $office = $this->office(self::TYPES[1]);
        $this->office(self::TYPES[0]);
        $responder = $this->member('responder');
        $this->actingAs($this->admin)->post('/admin/teams',[
            'name'=>'Exercise team','authority_id'=>$office,'active'=>1,'members'=>[$responder->id],
        ])->assertRedirect('/admin/teams')->assertSessionHasNoErrors();
        $this->locate($this->reporter);
        $case = $this->report();
        $this->decide($case)->assertCreated()->assertHeader('X-DMEAS-Referral-Count','2');
        $ref = DB::table('referrals')->where('authority_id',$office)->sole()->id;
        $this->actingAs($this->member('officer'))->postJson("/officer/inbox/$ref/receipt")->assertNotFound();
        $this->actingAs($this->officer)->postJson("/officer/inbox/$ref/receipt")->assertCreated();
        $this->postJson("/officer/inbox/$ref/receipt")->assertOk()->assertJsonPath('created',false);
        $this->assertDatabaseCount('referral_receipts',1);
        $this->assertDatabaseCount('assignments',0);
        $this->from('/officer/assignments')->postJson("/officer/referrals/$ref/assign",[
            'team_id'=>DB::table('response_teams')->sole()->id,'version'=>1,'authority_version'=>1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $job = DB::table('assignments')->sole()->id;
        $this->situation($case,'Under Investigation')->assertCreated();
        $this->situation($case,'Emergency Response Dispatched')->assertCreated();
        $progress = "/responder/assignments/$job/progress";
        $this->actingAs($this->member('responder'))->postJson($progress,['progress'=>'Acknowledged'])->assertNotFound();
        foreach (['Acknowledged','En route','On scene','Work complete'] as $step) {
            $this->travel(1)->minutes();
            $this->actingAs($responder)->postJson($progress,['progress'=>$step])->assertCreated()
                 ->assertJsonPath('recorded',$step);
        }
        $this->assertSame('Emergency Response Dispatched',$case->fresh()->latestStatus->status);
        $this->situation($case,'Area Evacuated')->assertCreated();
        $this->situation($case,'Situation Under Control')->assertCreated();
        $this->situation($case,'Closed')->assertStatus(409);
        $this->actingAs($this->reporter)->getJson('/incident-map/updates')->assertOk()
            ->assertJsonPath('zones.0.status','Situation Under Control')->assertDontSee('Exercise team');
        $this->actingAs($this->officer)->postJson("/assignments/$job/release")->assertRedirect();
        $this->situation($case,'Closed')->assertCreated();
        $this->actingAs($this->reporter)->getJson('/incident-map/updates')->assertJsonCount(0,'zones');
        $this->getJson('/alerts/updates')->assertJsonPath('latest.status','Closed');
        $this->get('/alerts?box=closed')->assertOk()->assertSee($case->reference)->assertDontSee('Exercise team');
        $this->assertSame(['Reported','Verified','Under Investigation','Emergency Response Dispatched',
            'Area Evacuated','Situation Under Control','Closed'],
            DB::table('status_events')->orderBy('sequence_no')->pluck('status')->all());
        $stats = $this->statistics();
        foreach (['reports','verified','alerts','closed','assignments'] as $key) $this->assertSame(1,$stats['totals'][$key],$key);
        $this->assertSame(0,$stats['active']);
        $this->assertSame(4.0,$stats['occupied']);
        $this->actingAs($this->admin)->get('/admin/monitoring?action=assigned')->assertOk()
            ->assertSee($case->reference)->assertSee('ASSIGNED-')->assertDontSee(self::PRIVATE_NOTE);
    }

    public function test_a_simulated_local_road_outage_preserves_resources_and_alerts_without_a_public_fallback(): void
    {
        ResourceDirectory::demo($this->admin->id);
        $this->locate($this->reporter);
        $case = $this->report();
        $this->decide($case)->assertCreated();
        $this->actingAs($this->reporter);
        $before = $this->getJson(self::FEED)->assertOk()->assertJsonCount(1,'zones')->json('items');
        $items = collect($before)->keyBy('key');
        $this->assertSame([$case->reference],$items['DEMO-MATARA-SHELTER']['affected']);
        $this->assertSame([],$items['DEMO-MATARA-MEDICAL']['affected']);
        config(['resource_routes.local_osrm'=>true,'resource_routes.osrm_port'=>'15000']);
        Http::fake(['http://127.0.0.1:15000/*'=>Http::response('Synthetic outage',503)]);
        $this->postJson('/emergency-resources/suggest',[
            'mode'=>'road','key'=>'DEMO-MATARA-MEDICAL','lat'=>5.969,'lng'=>80.539,'consent'=>true,
            'revision'=>ResourceRoute::revision(ResourceAreas::snapshot()),
        ])->assertStatus(503)->assertJsonMissingPath('points')->assertDontSee('5.969');
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>str_starts_with($r->url(),'http://127.0.0.1:15000/route/v1/driving/'));
        $this->assertSame($before,$this->getJson(self::FEED)->assertOk()->json('items'));
        $this->getJson('/alerts/updates')->assertOk()->assertJsonPath('unread',1)->assertJsonPath('latest.status','Verified');
    }

    public function test_only_eligible_accounts_are_notified_even_when_their_saved_points_are_identical(): void
    {
        $eligible = $this->member();
        $expired = $this->member();
        $unverified = $this->member();
        $inactive = $this->member();
        $stopped = $this->member();
        $this->locate($expired);
        $this->travel(61)->minutes();
        foreach ([$eligible,$unverified,$inactive,$stopped] as $user) $this->locate($user);
        $this->actingAs($stopped)->post('/alerts/stop')->assertRedirect('/alerts');
        DB::table('users')->where('id',$unverified->id)->update(['email_verified_at'=>null]);
        DB::table('users')->where('id',$inactive->id)->update(['active'=>false]);
        $this->assertDatabaseCount('alert_locations',4);
        $this->decide($this->report())->assertCreated();
        $this->assertSame([$eligible->id],DB::table('local_alerts')->pluck('user_id')->all());
        $this->assertDatabaseHas('alert_locations',['user_id'=>$expired->id]);
        $this->assertSame(1,\App\Services\LocalAlerts::purge());
        $this->assertDatabaseMissing('alert_locations',['user_id'=>$expired->id]);
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_three_districts_and_1503_recipients_have_no_skipped_repeated_or_cross_zone_alerts(): void
    {
        // Beyond two 250-row delivery batches for each zone. All users are synthetic.
        $base = ['role_id'=>$this->reporter->role_id,'name'=>'Exercise participant','active'=>true,
            'email_verified_at'=>now('UTC'),'password'=>'unused-in-test','created_at'=>now('UTC'),'updated_at'=>now('UTC')];
        $users = $locations = $expected = $offices = [];
        $id = 1000;
        foreach (self::PLACES as $district=>[$lat,$lng]) {
            $offices[$district] = $this->office(self::TYPES[2],$district);
            for ($i=0; $i<501; ++$i) {
                ++$id;
                $expected[$district][] = $id;
                $users[] = ['id'=>$id,'email'=>"person$id@example.test"] + $base;
                $locations[] = ['user_id'=>$id,'latitude'=>(float)$lat + ($i % 21 - 10)*0.0001,
                    'longitude'=>(float)$lng + (intdiv($i,21) - 12)*0.0001,
                    'selected_at'=>now('UTC')->subMinutes(5)->format('Y-m-d H:i:s.u'),
                    'expires_at'=>now('UTC')->addMinutes(55)->format('Y-m-d H:i:s.u')];
            }
        }
        foreach (array_chunk($users,80) as $rows) DB::table('users')->insert($rows);
        foreach (array_chunk($locations,80) as $rows) DB::table('alert_locations')->insert($rows);
        $observations = ["district,synthetic_recipients,verification_request_ms"];
        foreach ($expected as $district=>$ids) {
            $case = $this->report($district);
            $start = hrtime(true);
            $response = $this->decide($case);
            $elapsed = (hrtime(true)-$start)/1e6;
            $response->assertCreated()->assertHeader('X-DMEAS-Referral-Count','1');
            $v = DB::table('verifications')->where('incident_id',$case->id)->sole()->id;
            $this->assertSame($offices[$district], DB::table('referrals')->where('verification_id',$v)->sole()->authority_id);
            $actual = DB::table('local_alerts')->where('verification_id',$v)->orderBy('user_id')->pluck('user_id')->all();
            $this->assertSame($ids,$actual,$district);
            $observations[] = sprintf('%s,%d,%.3F',$district,count($actual),$elapsed);
        }
        $this->assertDatabaseCount('local_alerts',1503);
        $this->assertDatabaseCount('automatic_referrals',3);
        $stats = $this->statistics();
        $this->assertSame(3,$stats['totals']['reports']);
        $this->assertSame(1503,$stats['totals']['alerts']);
        foreach (array_keys($expected) as $district) {
            $this->assertSame(1,$stats['districts'][$district]['verified']);
            $this->assertSame(501,$stats['districts'][$district]['alerts']);
        }
        if (defined('DMEAS_RUN_OUTPUT')) {
            $saved = file_put_contents(DMEAS_RUN_OUTPUT.'/timings.csv',implode("\r\n",$observations)."\r\n");
            $this->assertNotFalse($saved);
        }
    }
}
