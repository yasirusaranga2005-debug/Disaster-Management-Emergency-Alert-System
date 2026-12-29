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
use App\Services\ResponseProgress as Stages;
use Tests\TestCase;

class ResponseProgressTest extends TestCase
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

    private function url(int $verification): string
    {
        return self::ROUTING.'/'.$verification.'/referrals';
    }

    private function refer(int $verification, int $authority, int $version = 1)
    {
        return $this->actingAs($this->officer)->postJson($this->url($verification), [
            'authority_id' => $authority, 'version' => $version,
        ]);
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

    private function watch()
    {
        return $this->actingAs($this->reporter)
            ->getJson('/my-reports/status?refs[]='.$this->case->reference)->assertOk();
    }

    public function test_roster_visible_when_available_and_after_release(): void
    {
        $this->prepareJob();
        $this->actingAs($this->responder)->get(self::MINE)->assertOk()->assertSee('Available')
            ->assertSee('Coastal Rescue 01')->assertSee('Demo Galle Rescue')->assertSee('(you)')
            ->assertSee('No active assignments')->assertDontSee($this->responder->email);
        $this->assign()->assertRedirect();
        $this->release(DB::table('assignments')->value('id'))->assertRedirect();
        $this->actingAs($this->responder)->get(self::MINE)->assertSee('Available')->assertSee('Coastal Rescue 01')
            ->assertDontSee($this->case->reference);
    }

    public function test_unassigned_responder_never_sees_another_roster(): void
    {
        $job = $this->start();
        $other = $this->member('responder');
        $this->actingAs($other)->get(self::MINE)->assertOk()->assertSee('not on a response team')
            ->assertDontSee('Coastal Rescue 01')->assertDontSee($this->case->reference);
        $this->step($job,'Acknowledged',$other)->assertNotFound();
        $this->assertDatabaseCount('assignment_events',0);
    }

    public function test_active_team_sees_location_and_only_necessary_details(): void
    {
        $this->start();
        $this->actingAs($this->responder)->get(self::MINE)->assertOk()
            ->assertSee('Busy')->assertSee('Show map')->assertSee('data-radius="500"',false)
            ->assertSee('6.032')->assertSee('Acknowledge assignment')
            ->assertDontSee($this->reporter->email)->assertDontSee('Internal only')
            ->assertDontSee('Test information only.')->assertDontSee('storage_key')
            ->assertHeader('Cache-Control','no-store, private');
    }

    public function test_team_steps_are_internal_and_work_complete_does_not_close(): void
    {
        $job = $this->start();
        foreach (Stages::STEPS as $i=>$value) {
            $this->step($job,$value)->assertCreated()->assertJsonPath('recorded',$value);
            $this->assertDatabaseHas('assignment_events',['responder_id'=>$this->responder->id,
                'assignment_id'=>$job,'sequence_no'=>$i+1,'progress'=>$value]);
            $this->actingAs($this->officer)->get(self::BOARD,['X-DMEAS-Panel'=>'list'])
                ->assertOk()->assertSee('Team progress')->assertSee($value);
        }
        $this->actingAs($this->responder)->get(self::MINE)->assertSee('Work complete')->assertDontSee('data-step=',false);
        $this->watch()->assertJsonCount(2,'reports.'.$this->case->reference)->assertDontSee('Work complete');
        $this->assertDatabaseCount('assignment_releases',0);
        $this->assertDatabaseCount('status_events',2);
        $this->step($job,'Acknowledged')->assertStatus(409);
    }

    public function test_out_of_order_and_duplicate_events_do_not_change_version(): void
    {
        $job = $this->start();
        $version = $this->version();
        $this->step($job,'En route')->assertStatus(409);
        $this->step($job,'Closed')->assertUnprocessable();
        $this->step($job,'Acknowledged')->assertCreated();
        $this->step($job,'Acknowledged')->assertStatus(409);
        $this->assertSame($version+1,$this->version());
        $this->assertDatabaseCount('assignment_events',1);
    }

    public function test_guest_nonresponders_and_disabled_accounts_cannot_submit(): void
    {
        $this->postJson('/responder/assignments/1/progress')->assertUnauthorized();
        $this->postJson('/officer/verifications/1/situation')->assertUnauthorized();
        $job = $this->start();
        foreach ([$this->admin,$this->officer,$this->reporter] as $actor) {
            $this->step($job,'Acknowledged',$actor)->assertForbidden();
        }
        DB::table('users')->where('id',$this->responder->id)->update(['active'=>false]);
        $this->step($job,'Acknowledged')->assertForbidden();
        $this->assertDatabaseCount('assignment_events',0);
    }

    public function test_released_assignment_rejects_an_old_form_even_after_reassignment(): void
    {
        $job = $this->start();
        $this->step($job,'Acknowledged')->assertCreated();
        $this->release($job,$this->admin)->assertRedirect();
        $this->assign(3)->assertRedirect();
        $next = DB::table('assignments')->max('id');
        $this->step($job,'En route')->assertNotFound();
        $this->step($next,'Acknowledged')->assertCreated();
        $this->actingAs($this->officer)->get(self::BOARD)->assertSee('Released')->assertSee('Acknowledged');
        $this->assertDatabaseCount('assignment_events',2);
    }

    public function test_only_the_owner_officer_sets_reporter_status(): void
    {
        $this->start();
        foreach ([$this->responder,$this->reporter,$this->admin] as $user) {
            $this->change('Under Investigation',$user)->assertForbidden();
        }
        $this->change('Under Investigation',$this->member('officer'))->assertNotFound();
        $this->change('Under Investigation')->assertCreated();
        $this->assertDatabaseHas('status_events',['status'=>'Under Investigation','actor_id'=>$this->officer->id]);
    }

    public function test_invalid_transition_and_stale_form_do_not_write_events(): void
    {
        $job = $this->start();
        $initial = $this->version();
        $this->change('Closed')->assertStatus(409);
        $this->change('Rejected')->assertStatus(409);
        $this->step($job,'Acknowledged')->assertCreated();
        $this->change(Stages::DISPATCHED,null,$initial)->assertStatus(409);
        $this->change(Stages::DISPATCHED,null,null,1)->assertStatus(409);
        $this->assertDatabaseCount('status_events',2);
    }

    public function test_status_through_closure_and_reporter_history(): void
    {
        $job = $this->start();
        $this->change('Under Investigation')->assertCreated();
        $this->change(Stages::DISPATCHED)->assertCreated();
        $this->change('Area Evacuated')->assertCreated();
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->change('Closed')->assertStatus(409);
        $this->actingAs($this->officer)->get(self::BOARD)->assertSee('Release all active teams')->assertDontSee('Close incident');
        $this->release($job)->assertRedirect();
        $this->get(self::BOARD)->assertOk()->assertSee('Close incident');
        $this->change('Closed')->assertCreated();
        $this->change('Closed')->assertStatus(409);
        $this->watch()->assertJsonCount(7,'reports.'.$this->case->reference)
            ->assertJsonPath('reports.'.$this->case->reference.'.6.status','Closed')
            ->assertDontSee('Internal only')->assertDontSee('Coastal Rescue')->assertDontSee('actor_id');
        $this->get('/my-reports')->assertSee('Closed')->assertSee('Area Evacuated');
        $this->actingAs($this->officer)->get(self::BOARD)->assertSee('History retained')->assertDontSee('Assign team');
        $this->assign(3)->assertUnprocessable();
        $this->assertDatabaseCount('incidents',1);
        $this->assertDatabaseCount('status_events',7);
        $this->assertDatabaseCount('assignments',1);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_multiple_authorities_must_release_every_team(): void
    {
        $first = $this->start();
        $this->change(Stages::DISPATCHED)->assertCreated();
        $second = $this->add(['name'=>'Rescue B']);
        $this->refer(DB::table('verifications')->value('id'),$second)->assertCreated();
        $this->actingAs($this->admin)->post(self::TEAMS,['name'=>'Backup','authority_id'=>$second,
            'active'=>1,'members'=>[$this->member('responder')->id]])->assertSessionHasNoErrors();
        $ref = DB::table('referrals')->where('authority_id',$second)->value('id');
        $this->actingAs($this->officer)->postJson('/officer/referrals/'.$ref.'/assign',[
            'team_id'=>DB::table('response_teams')->max('id'),'version'=>1,'authority_version'=>1,
        ])->assertRedirect();
        $this->assertDatabaseCount('assignments',2);
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->release($first)->assertRedirect();
        $this->change('Closed')->assertStatus(409);
        $this->release(DB::table('assignments')->max('id'))->assertRedirect();
        $this->change('Closed')->assertCreated();
    }

    public function test_dispatch_requires_active_team_and_open_incident_allows_assignment(): void
    {
        $this->prepareJob();
        $this->change(Stages::DISPATCHED)->assertStatus(409);
        $this->change('Under Investigation')->assertCreated();
        $this->assign()->assertRedirect();
        $this->change(Stages::DISPATCHED)->assertCreated();
        $this->actingAs($this->responder)->get(self::MINE)->assertSee(Stages::DISPATCHED);
    }

    public function test_a_later_rejection_prevents_both_kinds_of_update(): void
    {
        $job = $this->start();
        DB::table('verifications')->insert(['incident_id'=>$this->case->id,'officer_id'=>$this->officer->id,
            'revision'=>2,'decision'=>'Rejected','reason'=>'Test only','decided_at'=>now('UTC')]);
        $this->step($job,'Acknowledged')->assertNotFound();
        $this->actingAs($this->responder)->get(self::MINE)->assertDontSee($this->case->reference);
        $this->change(Stages::DISPATCHED)->assertNotFound();
        $this->assertDatabaseCount('assignment_events',0);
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
}
