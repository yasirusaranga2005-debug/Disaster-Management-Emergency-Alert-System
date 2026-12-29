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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeamDispatchTest extends TestCase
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

    public function test_existing_referral_to_team_to_responder(): void
    {
        $this->prepareJob();
        $this->get(self::TEAMS)->assertOk()->assertSee('Available')->assertSee('Coastal Rescue 01');
        $this->get(self::TEAMS.'?edit='.$this->team)->assertOk()->assertSee('Manage team');
        $this->actingAs($this->officer)->get(self::ROUTING)->assertSee('Team assignments');
        $this->get(self::BOARD)->assertOk()->assertSee('Assign team')->assertSee($this->case->reference);
        $this->actingAs($this->responder)->get('/dashboard/responder')->assertOk()->assertSee('My assignments');
        $this->get(self::MINE)->assertOk()->assertSee('No active assignments');
        $this->assign()->assertRedirect(self::BOARD);
        $this->assertDatabaseHas('assignments',[
            'team_id'=>$this->team,'officer_id'=>$this->officer->id,'referral_id'=>$this->referral,
        ]);
        $this->assertNotNull(DB::table('assignments')->value('assigned_at'));
        $this->actingAs($this->responder)->get(self::MINE)->assertOk()
            ->assertSee($this->case->reference)->assertSee('Coastal Rescue 01')->assertSee('Assigned')
            ->assertDontSee($this->reporter->email)->assertDontSee('Internal only')
            ->assertHeader('Cache-Control','no-store, private');
        $this->assertDatabaseCount('status_events',2);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_only_authorised_roles_can_read_or_write(): void
    {
        $this->getJson(self::TEAMS)->assertUnauthorized();
        $this->getJson(self::MINE)->assertUnauthorized();
        $this->prepareJob();
        $this->actingAs($this->reporter)->get(self::BOARD)->assertForbidden();
        $this->post(self::TEAMS,[])->assertForbidden();
        $this->actingAs($this->officer)->get(self::TEAMS)->assertForbidden();
        $this->assign(1,$this->admin)->assertForbidden();
        $this->assign(1,$this->responder)->assertForbidden();
        $other = $this->member('officer');
        $this->assign(1,$other)->assertNotFound();
        $this->actingAs($other)->get(self::BOARD)->assertDontSee($this->case->reference);
        foreach ([$this->admin,$this->officer,$this->reporter,$this->member('responder',false),
            $this->member('responder',true,false)] as $user) {
            $this->actingAs($user)->get(self::MINE)->assertForbidden();
        }
        $this->assertDatabaseCount('assignments',0);
    }

    public function test_team_from_different_authority_is_rejected(): void
    {
        $this->prepareJob();
        $second = $this->add(['name'=>'Different authority']);
        $this->refer(DB::table('verifications')->value('id'),$second)->assertCreated();
        $ref = DB::table('referrals')->where('authority_id',$second)->value('id');
        $this->assign(1,null,$ref)->assertUnprocessable();
        $this->assertDatabaseCount('assignments',0);
    }

    public static function invalidations(): array
    {
        return array_map(fn ($table) => [$table], [
            'response_teams','authorities','officer_authorities','routing_rules','disaster_categories',
            'districts','disabled_member','unverified_member','changed_role','closed','revision','removed_member',
        ]);
    }

    #[DataProvider('invalidations')]
    public function test_eligibility_checked_again_when_saving(string $change): void
    {
        $this->prepareJob();
        $this->actingAs($this->officer)->get(self::BOARD)->assertSee('Assign team');
        $user = DB::table('users')->where('id',$this->responder->id);
        match ($change) {
            'disabled_member' => $user->update(['active'=>false]),
            'unverified_member' => $user->update(['email_verified_at'=>null]),
            'changed_role' => $user->update(['role_id'=>$this->reporter->role_id]),
            'removed_member' => DB::table('team_members')->update(['left_at'=>now()->addMinute()]),
            'closed' => DB::table('status_events')->insert([
                'incident_id'=>$this->case->id,'actor_id'=>$this->officer->id,
                'sequence_no'=>3,'status'=>'Closed','recorded_at'=>now(),
            ]),
            'revision' => DB::table('verifications')->insert([
                'incident_id'=>$this->case->id,'officer_id'=>$this->officer->id,'decision'=>'Rejected',
                'reason'=>'Correction','revision'=>2,'decided_at'=>now(),
            ]),
            default => DB::table($change)->update(['active'=>false]),
        };
        $this->assign()->assertUnprocessable();
        $this->assertDatabaseCount('assignments',0);
        $this->get(self::BOARD)->assertDontSee('Assign team');
    }

    public function test_edited_authority_rejects_an_old_assignment_form(): void
    {
        $this->prepareJob();
        DB::table('authorities')->update(['version'=>2]);
        $this->assign()->assertUnprocessable();
        $this->assertDatabaseCount('assignments',0);
    }

    public function test_busy_team_is_frozen_and_a_retry_cannot_create_another_job(): void
    {
        $this->prepareJob();
        $this->assign()->assertRedirect();
        $this->assign()->assertUnprocessable();
        $this->assign(2)->assertUnprocessable();
        $this->get(self::BOARD,['X-DMEAS-Panel'=>'list'])->assertSee('Assigned')->assertDontSee('Assign team');
        $this->actingAs($this->admin)->postJson(self::TEAMS,[
            'team_id'=>$this->team,'version'=>2,'active'=>0,
        ])->assertUnprocessable();
        $this->get(self::TEAMS,['X-DMEAS-Panel'=>'list'])->assertSee('Busy')->assertDontSee('id="ar-editor"',false);
        $this->assertDatabaseCount('assignments',1);
    }

    public function test_releasing_preserves_history_and_does_not_release_a_later_assignment(): void
    {
        $this->prepareJob();
        $this->assign()->assertRedirect();
        $job = DB::table('assignments')->value('id');
        $this->release($job,$this->member('officer'))->assertNotFound();
        $this->release($job,$this->responder)->assertForbidden();
        $this->release($job)->assertRedirect();
        $this->get(self::BOARD)->assertSee('Released')->assertSee('Assign team');
        $this->actingAs($this->responder)->get(self::MINE)->assertDontSee($this->case->reference);
        $this->assign()->assertUnprocessable();
        $this->assign(3)->assertRedirect();
        $this->release($job)->assertUnprocessable();
        $this->assertDatabaseCount('assignments',2);
        $this->assertDatabaseCount('assignment_releases',1);
        $this->assertDatabaseCount('status_events',2);
        $this->release(DB::table('assignments')->max('id'),$this->admin)->assertRedirect();
    }

    public function test_roster_validation_and_history(): void
    {
        $this->prepareJob();
        $data = ['name'=>'Team B','authority_id'=>$this->agency,'active'=>1];
        foreach ([[],[$this->responder->id],[$this->reporter->id],[$this->member('responder',false)->id],
                  [$this->member('responder',true,false)->id]] as $ids) {
            $this->postJson(self::TEAMS,$data+['members'=>$ids])->assertUnprocessable();
        }
        $this->assertDatabaseCount('response_teams',1);
        $this->assertDatabaseCount('team_members',1);
        $this->post(self::TEAMS,['team_id'=>$this->team,'version'=>1,'active'=>0])->assertRedirect();
        $this->assertNotNull(DB::table('team_members')->value('left_at'));
        $this->post(self::TEAMS,$data+['members'=>[$this->responder->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('team_members',2);
        $this->assertSame(1,DB::table('team_members')->whereNull('left_at')->count());
    }

    public function test_unrelated_and_disabled_members_cannot_view_assignments(): void
    {
        $this->prepareJob();
        $this->assign()->assertRedirect();
        $this->actingAs($this->member('responder'))->get(self::MINE)->assertDontSee($this->case->reference);
        DB::table('users')->where('id',$this->responder->id)->update(['active'=>false]);
        $this->actingAs($this->responder)->get(self::MINE)->assertForbidden();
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
