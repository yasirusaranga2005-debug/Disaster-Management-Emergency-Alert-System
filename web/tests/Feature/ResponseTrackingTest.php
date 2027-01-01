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
use App\Services\ResponseTracking;
use Tests\TestCase;

class ResponseTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/officer/reviews';
    private User $officer;
    private User $reporter;
    private Incident $case;
    private User $admin;
    private int $galle;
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
        Notification::fake();
        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->galle = DB::table('districts')->insertGetId(['name' => 'Galle']);
        $this->kandy = DB::table('districts')->insertGetId(['name' => 'Kandy']);
        $this->category = DB::table('disaster_categories')->insertGetId(['name' => 'Flood']);
        $this->admin = $this->member('admin');
        $this->officer = $this->member('officer');
        $this->reporter = $this->member('civilian');
        $this->case = $this->reportBy($this->reporter);
    }

    private function decide(Incident $report, string $decision = 'Verified', ?User $officer = null): void
    {
        $payload = $decision === 'Verified'
            ? ['decision' => 'Verified', 'confirmed_severity' => 'High', 'radius_m' => 500, 'location_checked' => true]
            : ['decision' => 'Rejected', 'reason' => 'Internal rejection note.'];

        $this->actingAs($officer ?? $this->officer)
            ->postJson(self::QUEUE.'/'.$report->reference.'/decision', $payload)->assertCreated();
    }

    private const ADMIN = '/admin/authorities';
    private const ROUTING = '/officer/routing';

    private function authorityData(array $changes = []): array
    {
        return $changes + [
            'district_id' => $this->galle, 'name' => 'Demo Galle Rescue',
            'type' => 'Rescue', 'active' => '1',
            'categories' => [$this->category], 'officers' => [$this->officer->id],
        ];
    }

    private function add(array $changes = []): int
    {
        $data = $this->authorityData($changes);
        $this->actingAs($this->admin)->post(self::ADMIN, $data)->assertRedirect(self::ADMIN);
        return DB::table('authorities')->where('name',$data['name'])->value('id');
    }

    private function verify(?Incident $incident = null, ?User $officer = null): int
    {
        $incident ??= $this->case;
        $this->decide($incident, 'Verified', $officer);
        return DB::table('verifications')->where('incident_id', $incident->id)->value('id');
    }

    private const TEAMS = '/admin/teams';
    private const BOARD = '/officer/assignments';
    private const MINE = '/responder/assignments';
    private User $responder;
    private int $agency;
    private int $referral;
    private int $team;

    private function prepareJob(): void
    {
        $this->responder = $this->member('responder');
        $this->agency = $this->add();
        $this->assertDatabaseHas('referrals', [
            'verification_id' => $this->verify(), 'authority_id' => $this->agency,
        ]);
        $this->referral = DB::table('referrals')->value('id');
        $this->actingAs($this->admin)->post(self::TEAMS, [
            'name'=>'Coastal Rescue 01','authority_id'=>$this->agency,
            'active'=>1,'members'=>[$this->responder->id],
        ])->assertRedirect(self::TEAMS)->assertSessionHasNoErrors();
        $this->team = DB::table('response_teams')->value('id');
    }

    private function assign(int $version = 1, ?User $actor = null, ?int $ref = null)
    {
        $ref ??= $this->referral;
        return $this->actingAs($actor ?? $this->officer)->from(self::BOARD)
            ->postJson('/officer/referrals/'.$ref.'/assign',[
                'team_id'=>$this->team,'version'=>$version,'authority_version'=>1,
            ]);
    }

    private function release(int $job, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->officer)->from(self::BOARD)
            ->postJson('/assignments/'.$job.'/release');
    }

    private function start(): int
    {
        $this->prepareJob();
        $this->assign()->assertRedirect();
        return (int)DB::table('assignments')->value('id');
    }

    private function step(int $job, string $progress, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->responder)
            ->postJson('/responder/assignments/'.$job.'/progress',['progress'=>$progress]);
    }

    private function version(): int
    {
        return (int) DB::table('response_versions')->where('incident_id',$this->case->id)->value('version');
    }

    private function change(string $status, ?User $as = null, ?int $version = null, ?int $sequence = null)
    {
        $v = DB::table('verifications')->where('incident_id',$this->case->id)->orderBy('revision')->value('id');
        return $this->actingAs($as ?? $this->officer)->postJson('/officer/verifications/'.$v.'/situation',[
            'status'=>$status, 'version'=>$version ?? $this->version(),
            'sequence'=>$sequence ?? DB::table('status_events')->where('incident_id',$this->case->id)->max('sequence_no'),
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
            'category_id' => $this->category, 'district_id' => $district ?? $this->galle,
            'title' => 'Water across the main road', 'description' => 'Test information only.',
            'severity' => $severity, 'latitude' => '6.032000', 'longitude' => '80.216000',
            'reported_at' => '2026-12-22 05:00:00',
        ]);
        DB::table('status_events')->insert([
            'incident_id' => $id, 'actor_id' => $user->id, 'status' => 'Reported',
            'sequence_no' => 1, 'recorded_at' => now('UTC'), 'note' => 'Internal only',
        ]);

        return Incident::findOrFail($id);
    }

    private const TRACK = '/response-tracking';
    private const MAP = '/incident-map/updates';

    private function feed(User $who)
    {
        return $this->actingAs($who)->getJson(self::TRACK.'/updates');
    }

    private function share(int $job, array $options = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->responder)->postJson(self::TRACK.'/'.$job.'/point',$options + [
            'source'=>'demo','sample'=>0,'consent'=>true,'intent'=>'start','version'=>0,
        ]);
    }

    private function publish(int $job, array $options = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->officer)->postJson(self::TRACK.'/'.$job.'/publication',$options + [
            'action'=>'publish','service'=>'Fire and rescue','step'=>0,'revision'=>0,'confirm'=>true,
        ]);
    }

    private function stop(int $job,int $version)
    {
        return $this->actingAs($this->responder)->postJson(self::TRACK.'/'.$job.'/stop',compact('version'));
    }

    public function test_only_verified_staff_with_the_right_roles_have_access(): void
    {
        $this->getJson(self::TRACK.'/updates')->assertUnauthorized();
        foreach ([$this->reporter,$this->admin,$this->member('officer',false),$this->member('responder',true,false)] as $u) {
            $this->feed($u)->assertForbidden();
            $this->get(self::TRACK)->assertForbidden();
        }
        $job = $this->start();
        $this->feed($this->officer)->assertOk()->assertHeader('Cache-Control','no-store, private')
            ->assertJsonPath('jobs.0.id',(string)$job)->assertJsonPath('jobs.0.point',null);
        $this->feed($this->responder)->assertOk()->assertJsonPath('jobs.0.version',0);
    }

    public function test_point_is_private_encrypted_and_does_not_advance_progress(): void
    {
        $job = $this->start();
        $version = $this->version();
        $this->actingAs($this->responder)->postJson(self::TRACK.'/'.$job.'/point',[
            'source'=>'device','latitude'=>6.045123,'longitude'=>80.221111,'accuracy'=>24.2,
            'intent'=>'start','version'=>0,'consent'=>true,
        ])->assertOk();
        $this->assertStringNotContainsString('6.045123',DB::table('assignment_tracking')->value('point_cipher'));
        $this->feed($this->officer)->assertJsonPath('jobs.0.point.lat',6.045123)->assertJsonPath('jobs.0.point.accuracy',25)
            ->assertDontSee($this->reporter->email)->assertDontSee('Water across the main road');
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertDontSee('6.045123')->assertJsonMissingPath('zones.0.response');
        $this->getJson('/emergency-resources/updates?areas=1')->assertDontSee('6.045123');
        $this->assertSame($version,$this->version());
        $this->assertDatabaseCount('assignment_events',0);
    }

    public function test_member_and_officer_scope_confine_reads_and_writes(): void
    {
        $job = $this->start();
        $other = $this->member('officer');
        $new = $this->member('responder');
        $this->share($job)->assertOk();
        foreach ([$other,$new] as $user) $this->feed($user)->assertOk()->assertJsonCount(0,'jobs');
        $this->share($job,[],$new)->assertNotFound();
        $this->share($job,[],$this->officer)->assertForbidden();
        $this->publish($job,[],$other)->assertNotFound();
        $this->publish($job,[],$this->responder)->assertForbidden();
        $this->publish($job,[],$this->admin)->assertForbidden();
    }

    public function test_stop_invalidates_delayed_uploads(): void
    {
        $id = $this->start();
        $this->share($id)->assertOk();
        $this->share($id,['version'=>1,'sample'=>1,'intent'=>'refresh'])->assertOk();
        $this->assertDatabaseCount('assignment_tracking',1);
        $this->feed($this->officer)->assertJsonPath('jobs.0.point.lat',6.037);
        $this->stop($id,2)->assertOk();
        $this->share($id,['version'=>2,'intent'=>'refresh'])->assertConflict();
        $this->share($id,['version'=>3,'intent'=>'refresh'])->assertConflict();
        $this->feed($this->officer)->assertJsonPath('jobs.0.point',null);
        $this->assertDatabaseHas('assignment_tracking',['sender_id'=>null,'point_cipher'=>null]);
    }

    public function test_expiry_is_enforced_before_cleanup_and_public_update_survives(): void
    {
        $job = $this->start();
        $this->share($job)->assertOk();
        $this->publish($job)->assertOk();
        $this->travel(91)->seconds();
        $this->feed($this->officer)->assertJsonPath('jobs.0.point',null);
        $this->share($job,['intent'=>'refresh','version'=>1])->assertConflict();
        $this->assertSame(1,ResponseTracking::purge());
        $this->assertSame(0,ResponseTracking::purge());
        $this->assertDatabaseHas('assignment_tracking',['point_cipher'=>null,'service_label'=>'Fire and rescue']);
    }

    public function test_public_approval_exposes_only_three_fields_and_is_revocable(): void
    {
        $job = $this->start();
        $this->step($job,'Acknowledged')->assertCreated();
        $this->step($job,'En route')->assertCreated();
        $this->share($job)->assertOk();
        $this->publish($job,['step'=>2])->assertOk();
        $row=$this->actingAs($this->member('civilian'))->getJson(self::MAP)->assertOk()
            ->assertDontSee('Coastal Rescue 01')->assertDontSee('Demo Galle Rescue')->assertDontSee('6.041')
            ->json('zones.0.response.0');
        $this->assertSame(['service','progress','approved'],array_keys($row));
        $this->assertSame('En route',$row['progress']);
        $this->assertSame('Fire and rescue',$row['service']);
        $this->publish($job,['step'=>2,'action'=>'withdraw','revision'=>1])->assertOk();
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonMissingPath('zones.0.response');
        $this->feed($this->officer)->assertJsonPath('jobs.0.point.source','demo');
    }

    public function test_new_step_needs_fresh_approval_and_completion_clears_the_point(): void
    {
        $job=$this->start();
        $this->share($job)->assertOk();
        $this->publish($job)->assertOk();
        $this->step($job,'Acknowledged')->assertCreated();
        $this->publish($job,['revision'=>2])->assertConflict();
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonMissingPath('zones.0.response');
        foreach (['En route','On scene','Work complete'] as $stage) $this->step($job,$stage)->assertCreated();
        $this->assertDatabaseHas('assignment_tracking',['point_cipher'=>null,'service_label'=>null]);
        $this->share($job,['version'=>2])->assertConflict();
    }

    public function test_release_and_reassignment_cannot_reuse_location_or_publication(): void
    {
        $job = $this->start();
        $this->publish($job)->assertOk();
        $this->share($job)->assertOk();
        $this->release($job,$this->admin)->assertRedirect();
        $this->assertDatabaseHas('assignment_tracking',['point_cipher'=>null,'service_label'=>null]);
        $this->share($job)->assertNotFound();
        $this->publish($job)->assertNotFound();
        $this->assign(3)->assertRedirect();
        $this->feed($this->responder)->assertJsonCount(1,'jobs')->assertJsonPath('jobs.0.point',null);
        $this->feed($this->officer)->assertJsonPath('jobs.0.published',null);
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonMissingPath('zones.0.response');
    }

    private function another(): array
    {
        $second = $this->add(['name'=>'Rescue B']);
        $v = DB::table('verifications')->value('id');
        $this->actingAs($this->officer)->postJson(self::ROUTING.'/'.$v.'/referrals', [
            'authority_id'=>$second,'version'=>1,
        ])->assertCreated();
        $other = $this->member('responder');
        $this->actingAs($this->admin)->post(self::TEAMS,['name'=>'Backup team','authority_id'=>$second,
            'active'=>1,'members'=>[$other->id]])->assertSessionHasNoErrors();
        $ref = DB::table('referrals')->where('authority_id',$second)->value('id');
        $this->actingAs($this->officer)->postJson('/officer/referrals/'.$ref.'/assign',[
            'team_id'=>DB::table('response_teams')->max('id'),'version'=>1,'authority_version'=>1,
        ])->assertRedirect();
        return [(int)DB::table('assignments')->max('id'),$other];
    }

    public function test_two_teams_same_incident_are_separate(): void
    {
        $one=$this->start();
        [$two,$other]=$this->another();
        $this->share($one)->assertOk();
        $this->share($two,['sample'=>1],$other)->assertOk();
        $this->publish($two,['service'=>'Ambulance'])->assertOk();
        $this->publish($one)->assertOk();
        $this->feed($this->officer)->assertJsonCount(2,'jobs');
        $this->feed($other)->assertJsonCount(1,'jobs')->assertJsonPath('jobs.0.id',(string)$two);
        $this->share($two,[],$this->responder)->assertNotFound();
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonCount(2,'zones.0.response');
        $this->release($two)->assertRedirect();
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonCount(1,'zones.0.response')
            ->assertJsonPath('zones.0.response.0.service','Fire and rescue');
    }

    public function test_no_overwrite_or_peer_read_of_an_active_position(): void
    {
        $id=$this->start();
        $other=$this->member('responder');
        DB::table('team_members')->insert(['team_id'=>$this->team,'user_id'=>$other->id,'joined_at'=>now('UTC')]);
        $this->share($id)->assertOk();
        $this->feed($other)->assertJsonPath('jobs.0.occupied',true)->assertJsonPath('jobs.0.point',null);
        $this->share($id,['version'=>1],$other)->assertConflict();
        $this->actingAs($other)->postJson(self::TRACK.'/'.$id.'/stop',['version'=>1])->assertConflict();
        $this->stop($id,1)->assertOk();
        $this->share($id,['version'=>2],$other)->assertOk();
        $this->feed($this->responder)->assertJsonPath('jobs.0.point',null);
        DB::table('users')->where('id',$other->id)->update(['active'=>false]);
        $this->feed($this->officer)->assertJsonPath('jobs.0.point',null);
    }

    public function test_invalid_or_nonconsensual_points_not_accepted(): void
    {
        $id = $this->start();
        foreach ([['consent'=>false],['sample'=>-1],['sample'=>3],['source'=>'person'],
            ['source'=>'device','latitude'=>-92,'longitude'=>84,'accuracy'=>41],
            ['source'=>'device','latitude'=>7,'longitude'=>84,'accuracy'=>-1]] as $data) {
            $this->share($id,$data)->assertUnprocessable();
        }
        $this->post(self::TRACK.'/'.$id.'/point',['latitude'=>5.9221])->assertStatus(415);
        $this->assertDatabaseCount('assignment_tracking',0);
    }

    public function test_cleanup_removes_simulated_positions_and_keeps_device_sharing(): void
    {
        $id = $this->start();
        $this->share($id)->assertOk();
        config(['dmeas_cleanup.training_tools'=>false]);
        $this->feed($this->officer)->assertOk()->assertJsonPath('jobs.0.point',null);
        $this->actingAs($this->responder)->get(self::TRACK)->assertOk()
            ->assertDontSee('Use a demo point')->assertDontSee('test points')->assertDontSee('Send demo point');
        $this->share($id,['version'=>1])->assertForbidden();
        $this->share($id,['version'=>1,'source'=>'device','latitude'=>6.045123,
            'longitude'=>80.221111,'accuracy'=>24.2])->assertOk();
        $this->feed($this->officer)->assertJsonPath('jobs.0.point.source','device');
    }

    public function test_local_examples_are_disabled_in_production(): void
    {
        $id=$this->start();
        $env=app()['env'];
        try {
            app()['env']='production';
            $this->actingAs($this->responder)->get(self::TRACK)->assertDontSee('Send demo point');
            $this->share($id,['_token'=>session()->token()])->assertForbidden();
        } finally { app()['env']=$env; }
        $this->assertDatabaseCount('assignment_tracking',0);
    }

    public function test_old_publication_cannot_overwrite_the_current_approval(): void
    {
        $id=$this->start();
        $this->publish($id,['confirm'=>false])->assertUnprocessable();
        $this->publish($id,['service'=>'Private name and address'])->assertUnprocessable();
        $this->publish($id)->assertOk();
        $this->publish($id,['service'=>'Police'])->assertConflict();
        $this->publish($id,['action'=>'withdraw'])->assertConflict();
        $this->feed($this->officer)->assertJsonPath('jobs.0.published.service','Fire and rescue');
    }

    public function test_removed_office_access_hides_both_feeds_and_public_update(): void
    {
        $id=$this->start();
        $this->share($id)->assertOk();
        $this->publish($id)->assertOk();
        DB::table('officer_authorities')->where('user_id',$this->officer->id)->update(['active'=>false]);
        $this->feed($this->officer)->assertJsonCount(0,'jobs');
        $this->feed($this->responder)->assertJsonCount(0,'jobs');
        $this->share($id,['version'=>1])->assertNotFound();
        $this->publish($id,['revision'=>1])->assertNotFound();
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonMissingPath('zones.0.response');
    }

    public function test_only_staff_pages_offer_tracking_and_no_inline_location(): void
    {
        $id=$this->start();
        $this->share($id)->assertOk();
        $this->get(self::TRACK)->assertOk()->assertSee('Start sharing')->assertDontSee('Civilian map')
            ->assertDontSee('6.041')->assertSee('Use a demo point')->assertSee('Team tracking');
        $this->get(self::MINE)->assertSee('response-tracking?job='.$id);
        $this->actingAs($this->officer)->get(self::TRACK)->assertOk()->assertSee('Civilian map')
            ->assertDontSee('Start sharing')->assertDontSee('6.041');
        $this->get(self::BOARD)->assertSee('response-tracking?job='.$id);
        $this->actingAs($this->reporter)->get('/incident-map')->assertDontSee('/response-tracking');
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('routing.tracking.point'));
    }

    public function test_preexisting_team_events_and_incident_status_do_not_publish_automatically(): void
    {
        $id = $this->start();
        $this->step($id,'Acknowledged')->assertCreated();
        $this->change('Emergency Response Dispatched')->assertCreated();
        $this->actingAs($this->reporter)->getJson(self::MAP)->assertJsonMissingPath('zones.0.response');
        $this->publish($id,['step'=>1])->assertOk();
        $this->assertDatabaseCount('assignment_events',1);
        $this->assertDatabaseCount('status_events',3);
    }
}
