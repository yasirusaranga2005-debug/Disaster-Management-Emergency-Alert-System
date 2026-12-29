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

class AuthorityRoutingTest extends TestCase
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

    // Manual fallback scenarios register matching offices after the decision.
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

    public function test_admin_creates_authority_and_the_linked_officer_gets_a_match(): void
    {
        $this->verify();
        $this->actingAs($this->admin)->get(self::ADMIN)->assertOk()->assertSee('Add authority');
        $a = $this->add();
        $this->get(self::ADMIN.'?edit='.$a)->assertOk()->assertSee('Manage authority');
        $this->assertDatabaseHas('routing_rules',['category_id'=>$this->category,'authority_id'=>$a,'active'=>1]);
        $this->assertDatabaseHas('officer_authorities',['user_id'=>$this->officer->id,'authority_id'=>$a]);
        $this->actingAs($this->officer)->get(self::ROUTING)->assertOk()->assertSee('Ready to refer')
            ->assertSee($this->case->reference)->assertSee('Demo Galle Rescue')
            ->assertHeader('Cache-Control','no-store, private');
    }

    public function test_missing_route_and_new_rule_appear_in_the_live_panel(): void
    {
        $this->verify();
        $this->get(self::ROUTING)->assertSee('Needs review')->assertDontSee('Record referral');
        $this->add();
        $this->actingAs($this->officer)->get(self::ROUTING,['X-DMEAS-Panel'=>'list'])
            ->assertOk()->assertSee('id="ar-content"',false)->assertSee('Record referral')
            ->assertDontSee('Needs review')->assertDontSee('<html',false);
        $this->actingAs($this->admin)->get(self::ADMIN,['X-DMEAS-Panel'=>'list'])
            ->assertOk()->assertSee('Demo Galle Rescue')->assertDontSee('id="ar-editor"',false);
    }

    public function test_recording_one_referral_is_idempotent_and_does_not_dispatch_or_notify(): void
    {
        $v = $this->verify();
        $a = $this->add();
        $this->actingAs($this->officer);
        $this->postJson($this->url($v), ['authority_id'=>$a,'version'=>1,'routed_by'=>$this->admin->id])
            ->assertCreated()->assertJsonPath('created',true);
        $this->refer($v,$a)->assertOk()->assertJsonPath('created',false);
        $this->assertDatabaseCount('referrals',1);
        $this->assertDatabaseHas('referrals',['verification_id'=>$v,'authority_id'=>$a,'routed_by'=>$this->officer->id]);
        $this->assertNotNull(DB::table('referrals')->value('routed_at'));
        $this->get(self::ROUTING)->assertSee('Referred')->assertDontSee('Record referral');
        $this->assertDatabaseCount('status_events',2);
        $this->assertSame('Verified', $this->case->fresh()->latestStatus->status);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_two_matches_can_be_referred_separately(): void
    {
        $v = $this->verify();
        $a = $this->add();
        $b = $this->add(['name'=>'Demo second unit']);
        $this->actingAs($this->officer);
        $this->get(self::ROUTING)->assertSee('Demo Galle Rescue')->assertSee('Demo second unit');
        $this->refer($v,$a)->assertCreated();
        $this->get(self::ROUTING)->assertSee('More matches')->assertSee('Record referral');
        $this->refer($v,$b)->assertCreated();
        $this->assertDatabaseCount('referrals',2);
    }

    public function test_wrong_district_or_category_cannot_be_submitted_directly(): void
    {
        $fire = DB::table('disaster_categories')->insertGetId(['name'=>'Fire']);
        $a = $this->add(['name'=>'Wrong district','district_id'=>$this->kandy]);
        $b = $this->add(['name'=>'Wrong type','categories'=>[$fire]]);
        $v = $this->verify();
        $this->get(self::ROUTING)->assertSee('Needs review')->assertDontSee('Wrong district')->assertDontSee('Wrong type');
        $this->refer($v,$a)->assertStatus(409);
        $this->refer($v,$b)->assertStatus(409);
        $this->assertDatabaseCount('referrals',0);
    }

    public static function switches(): array
    {
        return [['authorities'],['routing_rules'],['officer_authorities'],['districts'],['disaster_categories']];
    }

    #[DataProvider('switches')]
    public function test_disabled_route_is_checked_again_on_save(string $table): void
    {
        $v = $this->verify();
        $a = $this->add();
        $this->actingAs($this->officer);
        $this->get(self::ROUTING)->assertSee('Ready to refer');
        DB::table($table)->update(['active'=>false]);
        $this->refer($v,$a)->assertStatus(409);
        $this->get(self::ROUTING)->assertSee('Needs review');
        $this->assertDatabaseCount('referrals',0);
    }

    public function test_pending_rejected_and_closed_incidents_cannot_be_routed(): void
    {
        $this->actingAs($this->officer)->get(self::ROUTING)->assertDontSee($this->case->reference);
        $this->decide($this->case,'Rejected');
        $rejected = DB::table('verifications')->value('id');
        $other = $this->reportBy($this->reporter);
        $v = $this->verify($other);
        $a = $this->add();
        $this->refer($rejected,$a)->assertNotFound();
        DB::table('status_events')->insert(['incident_id'=>$other->id,'actor_id'=>$this->officer->id,
            'sequence_no'=>3,'recorded_at'=>now('UTC')->subHour(),'status'=>'Closed']);
        $this->get(self::ROUTING)->assertDontSee($this->case->reference)->assertDontSee($other->reference);
        $this->refer($v,$a)->assertStatus(409);
        $this->assertDatabaseCount('referrals',0);
    }

    public function test_only_verifying_officer_with_an_active_link_can_refer(): void
    {
        $other = $this->member('officer');
        $a = $this->add(['officers'=>[$other->id]]);
        $v = $this->verify();
        $this->get(self::ROUTING)->assertSee('Needs review')->assertDontSee('Demo Galle Rescue');
        $this->refer($v,$a)->assertStatus(409);
        $this->actingAs($other)->get(self::ROUTING)->assertDontSee($this->case->reference);
        $this->postJson($this->url($v),['authority_id'=>$a,'version'=>1])->assertNotFound();
        $this->assertDatabaseCount('referrals',0);
    }

    public function test_role_and_account_checks_apply_to_pages_and_writes(): void
    {
        $this->getJson(self::ADMIN)->assertUnauthorized();
        $this->postJson($this->url(1))->assertUnauthorized();
        $this->actingAs($this->officer)->get(self::ADMIN)->assertForbidden();
        $this->postJson(self::ADMIN,$this->authorityData())->assertForbidden();
        foreach ([$this->admin, $this->reporter, $this->member('responder'),
            $this->member('officer',false), $this->member('officer',true,false)] as $user) {
            $this->actingAs($user)->get(self::ROUTING)->assertForbidden();
            $this->postJson($this->url(1),['authority_id'=>1,'version'=>1])->assertForbidden();
        }
        $this->actingAs($this->member('admin',true,false))->get(self::ADMIN)->assertForbidden();
        $this->assertDatabaseCount('authorities',0);
    }

    public function test_invalid_links_and_duplicate_name_roll_back_the_configuration(): void
    {
        $this->actingAs($this->admin);
        foreach ([['categories'=>[999]],['officers'=>[$this->reporter->id]],
            ['officers'=>[$this->member('officer',false)->id]],['categories'=>[]],['district_id'=>999]] as $bad) {
            $this->postJson(self::ADMIN, $this->authorityData($bad))->assertUnprocessable();
        }
        $this->assertDatabaseCount('authorities',0);
        $this->add();
        $this->postJson(self::ADMIN, $this->authorityData())->assertUnprocessable();
        $this->assertDatabaseCount('officer_authorities',1);
        $this->assertDatabaseCount('routing_rules',1);
    }

    public function test_admin_can_change_rules_and_stale_forms_cannot_overwrite_them(): void
    {
        $v = $this->verify();
        $a = $this->add();
        $this->actingAs($this->officer);
        $edit = ['authority_id'=>$a,'version'=>1, 'active'=>'0'];
        $this->actingAs($this->admin)->post(self::ADMIN, $edit)->assertRedirect(self::ADMIN);
        $this->postJson(self::ADMIN,$edit)->assertUnprocessable();
        $this->assertDatabaseHas('routing_rules',['authority_id'=>$a,'active'=>0]);
        $this->post(self::ADMIN, $this->authorityData(['authority_id'=>$a,'version'=>2]))->assertRedirect(self::ADMIN);
        $this->assertDatabaseCount('routing_rules',1);
        $this->assertDatabaseCount('officer_authorities',1);
        $this->refer($v,$a)->assertStatus(409);
        $this->refer($v,$a,3)->assertCreated();
        $this->actingAs($this->admin)->post(self::ADMIN,['authority_id'=>$a,'version'=>3,'active'=>'0'])
            ->assertRedirect(self::ADMIN);
        $this->assertDatabaseCount('referrals',1);
        $this->actingAs($this->officer)->get(self::ROUTING)->assertSee('Referred');
    }

    public function test_an_old_verification_is_ineligible_after_a_later_revision(): void
    {
        $v = $this->verify();
        $a = $this->add();
        $this->actingAs($this->officer);
        DB::table('verifications')->insert(['incident_id'=>$this->case->id,'officer_id'=>$this->officer->id,
            'revision'=>2,'decision'=>'Rejected','reason'=>'Updated test case','decided_at'=>now('UTC')]);
        $this->refer($v,$a)->assertNotFound();
        $this->get(self::ROUTING)->assertDontSee($this->case->reference);
    }

    public function test_referral_unique_pair_and_foreign_keys_protect_saved_history(): void
    {
        $v = $this->verify();
        $a = $this->add();
        $this->actingAs($this->officer);
        $this->refer($v,$a)->assertCreated();
        $row = (array) DB::table('referrals')->first();
        unset($row['id']);
        foreach ([$row, ['authority_id'=>999999]+$row] as $invalid) {
            try {
                DB::table('referrals')->insert($invalid);
                $this->fail('Invalid referral was accepted.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertDatabaseCount('referrals',1);
            }
        }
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
