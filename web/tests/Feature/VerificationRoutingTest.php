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

class VerificationRoutingTest extends TestCase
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

    private function submit(array $override = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->officer)
            ->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', $override + [
                'decision' => 'Verified', 'confirmed_severity' => 'High',
                'radius_m' => 750, 'location_checked' => true,
            ]);
    }

    public function test_officer_reviews_suggestion_without_saving_a_decision(): void
    {
        $this->actingAs($this->officer)->get(self::QUEUE)->assertOk()
            ->assertSee('Use suggested radius')->assertSee('Suggested radius only')->assertDontSee('Demo values only.');
        $this->assertDatabaseCount('verified_zones', 0);
        $this->assertDatabaseCount('referrals', 0);
    }

    public function test_rule_uses_confirmed_level_and_server_pin_but_final_radius_belongs_to_officer(): void
    {
        config(['affected_areas.Flood.High' => 1250]);
        $this->submit([
            'centre_latitude' => 0, 'centre_longitude' => 0, 'suggested_radius_m' => 1,
            'authority_id' => 77, 'automatic' => false,
        ])->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '0');
        $this->assertDatabaseHas('verified_zones', [
            'verification_id' => DB::table('verifications')->value('id'),
            'centre_latitude' => 6.032, 'centre_longitude' => 80.216, 'suggested_radius_m' => 1250,
        ]);
        $this->assertDatabaseHas('verifications', ['radius_m' => 750, 'revision' => 1, 'confirmed_severity' => 'High']);
        $this->get(self::ROUTING)->assertOk()->assertSee('Adjusted from 1,250 m')->assertSee('Needs review');
    }

    public function test_missing_rule_still_requires_a_manual_area_and_location_check(): void
    {
        config(['affected_areas' => []]);
        $this->submit(['radius_m' => null])->assertUnprocessable();
        $this->submit(['location_checked' => false])->assertUnprocessable();
        $this->assertDatabaseCount('verified_zones', 0);
        $this->submit()->assertCreated();
        $this->assertDatabaseHas('verified_zones', ['suggested_radius_m' => null]);
        $this->get(self::ROUTING)->assertSee('Manual review (no rule)');
    }

    public function test_two_eligible_offices_receive_one_record_each_without_dispatch_or_alert(): void
    {
        $a = $this->add();
        $b = $this->add(['name' => 'Galle Demo B']);
        $this->submit(['authority_id' => 777, 'routed_by' => $this->admin->id, 'auto_route' => false])
            ->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '2');
        foreach ([$a, $b] as $office) {
            $row = DB::table('referrals')->where('authority_id', $office)->sole();
            $this->assertEquals($this->officer->id, $row->routed_by);
            $this->assertDatabaseHas('automatic_referrals', ['referral_id' => $row->id, 'authority_version' => 1]);
        }
        $this->assertDatabaseCount('verified_zones', 1);
        $this->assertDatabaseCount('referrals', 2);
        $this->assertDatabaseCount('automatic_referrals', 2);
        $this->assertDatabaseCount('assignments', 0);
        $this->assertDatabaseCount('status_events', 2);
        $this->get(self::ROUTING, ['X-DMEAS-Panel' => 'list'])->assertOk()
            ->assertSee('Automatic referral')->assertSee('Referred')->assertDontSee('Record referral');
        $this->get(route('routing.assignments'))->assertOk()
            ->assertSee($this->case->reference)->assertSee('Galle Demo B');
        $this->actingAs($this->reporter)->get('/my-reports')->assertOk()
            ->assertSee('Verified')->assertDontSee('Galle Demo B')->assertDontSee('Automatic referral');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_wrong_location_category_and_another_officers_link_are_excluded(): void
    {
        $fire = DB::table('disaster_categories')->insertGetId(['name' => 'Fire']);
        $other = $this->member('officer');
        $this->add(['name' => 'Elsewhere', 'district_id' => $this->kandy]);
        $this->add(['name' => 'Fire only', 'categories' => [$fire]]);
        $this->add(['name' => 'Other account', 'officers' => [$other->id]]);
        $good = $this->add();
        $this->submit()->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '1');
        $this->assertDatabaseHas('referrals', ['authority_id' => $good]);
        $this->assertDatabaseCount('referrals', 1);
        $this->actingAs($other)->get(self::ROUTING)->assertDontSee($this->case->reference);
    }

    public static function disabled(): array
    {
        return [['authorities'], ['routing_rules'], ['officer_authorities'], ['districts'], ['disaster_categories']];
    }

    #[DataProvider('disabled')]
    public function test_inactive_match_never_gets_an_automatic_referral(string $table): void
    {
        $this->add();
        DB::table($table)->update(['active' => false]);
        $this->submit()->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '0');
        $this->assertDatabaseCount('referrals', 0);
        $this->get(self::ROUTING)->assertSee('Needs review');
    }

    public function test_late_match_supports_manual_fallback_and_preserves_the_source(): void
    {
        $this->submit()->assertCreated();
        $v = DB::table('verifications')->value('id');
        $office = $this->add();
        $this->actingAs($this->officer)->postJson(self::ROUTING.'/'.$v.'/referrals', [
            'authority_id' => $office, 'version' => 1,
        ])->assertCreated();
        $this->get(self::ROUTING)->assertSee('Manual referral')->assertDontSee('Automatic referral');
        $this->assertDatabaseCount('automatic_referrals', 0);
    }

    public function test_replaying_decision_and_manual_click_do_not_duplicate_the_referral(): void
    {
        $id = $this->add();
        $this->submit()->assertCreated();
        $this->submit()->assertStatus(409);
        $v = DB::table('verifications')->value('id');
        $this->postJson(self::ROUTING.'/'.$v.'/referrals', [
            'authority_id' => $id, 'version' => 1,
        ])->assertOk()->assertJsonPath('created', false);
        $this->assertDatabaseCount('verified_zones', 1);
        $this->assertDatabaseCount('referrals', 1);
        $this->assertDatabaseCount('automatic_referrals', 1);
    }

    public function test_denied_and_rejected_requests_create_no_zone_or_referral(): void
    {
        $this->add();
        $this->submit([], $this->reporter)->assertForbidden();
        $this->actingAs($this->officer)->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', [
            'decision' => 'Rejected', 'reason' => 'Private demo reason',
        ])->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '0');
        $this->assertDatabaseCount('referrals', 0);
        $this->assertDatabaseCount('verified_zones', 0);
        $this->assertDatabaseCount('automatic_referrals', 0);
    }

    public function test_failure_at_the_second_office_rolls_back_the_complete_decision(): void
    {
        $this->add();
        $this->add(['name' => 'Office two']);
        DB::statement("CREATE TRIGGER stop_second BEFORE INSERT ON automatic_referrals
            WHEN (SELECT COUNT(*) FROM automatic_referrals) = 1
            BEGIN SELECT RAISE(ABORT, 'Simulated audit failure'); END");
        $this->submit()->assertStatus(500);
        foreach (['verifications', 'verified_zones', 'referrals', 'automatic_referrals'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('status_events', 1);
        $this->assertSame('Reported', $this->case->fresh()->latestStatus->status);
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
