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

class OfficerDecisionTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/officer/reviews';
    private User $officer;
    private User $reporter;
    private Incident $case;
    private string $show;
    private string $url;
    private string $poll;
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
        $this->officer = $this->member('officer');
        $this->reporter = $this->member('civilian');
        $this->case = $this->reportBy($this->reporter);
        $this->show = self::QUEUE.'/'.$this->case->reference;
        $this->url = $this->show.'/decision';
        $this->poll = '/my-reports/status?refs[]='.$this->case->reference;
    }

    private function verifyData(): array
    {
        return [
            'decision' => 'Verified', 'confirmed_severity' => 'High',
            'radius_m' => 500, 'location_checked' => true,
        ];
    }

    private function rejectData(): array
    {
        return ['decision' => 'Rejected', 'reason' => 'Private review note about the location.'];
    }

    private function unchanged(): void
    {
        $this->assertDatabaseCount('verifications', 0);
        $this->assertDatabaseCount('status_events', 1);
        $this->assertDatabaseHas('status_events', ['sequence_no' => 1, 'status' => 'Reported']);
    }

    public function test_review_page_includes_the_decision_controls(): void
    {
        $this->actingAs($this->officer)->get(self::QUEUE)->assertOk()
            ->assertSee('Verify report')->assertSee('Reject report')
            ->assertSee('Affected radius')->assertSee('Rejection reason')
            ->assertDontSee('Read-only review.');
        $this->unchanged();
    }

    public function test_verification_appends_history_and_keeps_the_original_report_and_evidence(): void
    {
        $original = $this->case->getAttributes();
        $file = DB::table('incident_media')->insertGetId([
            'incident_id' => $this->case->id, 'storage_key' => 'private/test.png',
            'mime_type' => 'image/png', 'sha256' => str_repeat('a', 64), 'created_at' => now('UTC'),
        ]);
        $this->actingAs($this->officer)->postJson($this->url, $this->verifyData())
            ->assertCreated()->assertExactJson(['reference' => $this->case->reference, 'status' => 'Verified']);
        $this->assertSame($original, $this->case->fresh()->getAttributes());
        $this->assertDatabaseHas('incident_media', ['id' => $file, 'incident_id' => $this->case->id]);
        $this->assertDatabaseHas('verifications', [
            'incident_id' => $this->case->id, 'officer_id' => $this->officer->id,
            'revision' => 1, 'decision' => 'Verified', 'confirmed_severity' => 'High',
            'radius_m' => 500, 'reason' => null,
        ]);
        $this->assertDatabaseHas('status_events', ['status' => 'Reported', 'sequence_no' => 1]);
        $this->assertDatabaseHas('status_events', [
            'incident_id' => $this->case->id, 'actor_id' => $this->officer->id,
            'status' => 'Verified', 'sequence_no' => 2,
            'recorded_at' => DB::table('verifications')->value('decided_at'),
        ]);
        $this->getJson(self::QUEUE.'?watch='.$this->case->reference)
            ->assertJsonPath('pending', false)->assertJsonPath('total', 0);
        $this->getJson($this->show)->assertNotFound();
        $this->actingAs($this->reporter)->getJson($this->poll)
            ->assertJsonPath('reports.'.$this->case->reference.'.1.status', 'Verified');
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_rejection_keeps_reason_private_and_updates_the_civilian_timeline(): void
    {
        $request = $this->rejectData();
        $this->actingAs($this->officer)->postJson($this->url, $request)
            ->assertCreated()->assertJsonPath('status', 'Rejected')->assertJsonMissingPath('reason');
        $this->assertDatabaseHas('verifications', [
            'incident_id' => $this->case->id, 'decision' => 'Rejected',
            'reason' => $request['reason'], 'confirmed_severity' => null, 'radius_m' => null,
        ]);
        $this->assertDatabaseHas('status_events', ['sequence_no' => 2, 'status' => 'Rejected', 'note' => null]);
        $this->actingAs($this->reporter)->getJson($this->poll)->assertOk()
            ->assertJsonPath('reports.'.$this->case->reference.'.1.status', 'Rejected')
            ->assertDontSee($request['reason']);
        $this->get('/my-reports')->assertOk()->assertSee('Rejected')->assertDontSee($request['reason']);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_guest_cannot_decide(): void
    {
        $this->postJson($this->url, $this->verifyData())->assertUnauthorized();
        $this->unchanged();
    }

    public static function excluded(): array
    {
        return [
            'civilian' => ['civilian', true, true], 'responder' => ['responder', true, true],
            'admin' => ['admin', true, true], 'inactive officer' => ['officer', false, true],
            'unverified officer' => ['officer', true, false],
        ];
    }

    #[DataProvider('excluded')]
    public function test_ineligible_accounts_cannot_decide(string $role, bool $active, bool $verified): void
    {
        $this->actingAs($this->member($role, $active, $verified));
        $this->postJson($this->url, $this->verifyData())->assertForbidden();
        $this->postJson($this->url, $this->rejectData())->assertForbidden();
        $this->unchanged();
    }

    public function test_officer_cannot_review_an_own_report_or_unknown_reference(): void
    {
        $mine = $this->reportBy($this->officer);
        $this->actingAs($this->officer);
        $this->postJson(self::QUEUE.'/'.$mine->reference.'/decision', $this->verifyData())->assertNotFound();
        $this->postJson(self::QUEUE.'/unknown/decision', $this->rejectData())->assertNotFound();
        $this->assertDatabaseCount('verifications', 0);
        $this->assertDatabaseCount('status_events', 2);
    }

    public function test_account_disabled_while_reading_loses_write_access(): void
    {
        $this->actingAs($this->officer)->getJson($this->show)->assertOk();
        DB::table('users')->where('id', $this->officer->id)->update(['active' => false]);
        $this->postJson($this->url, $this->verifyData())->assertForbidden();
        $this->unchanged();
    }

    public function test_repeated_submit_and_another_officer_cannot_overwrite_a_decision(): void
    {
        $second = $this->member('officer');
        $this->actingAs($second)->getJson($this->show)->assertOk();
        $this->actingAs($this->officer)->postJson($this->url, $this->verifyData())->assertCreated();
        $this->postJson($this->url, $this->verifyData())->assertStatus(409);
        $this->actingAs($second)->postJson($this->url, $this->rejectData())->assertStatus(409);
        $this->assertDatabaseCount('verifications', 1);
        $this->assertDatabaseCount('status_events', 2);
        $this->assertDatabaseHas('verifications', ['officer_id' => $this->officer->id, 'decision' => 'Verified']);
        $this->assertDatabaseMissing('status_events', ['status' => 'Rejected']);
    }

    public function test_non_pending_status_blocks_a_stale_review(): void
    {
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'actor_id' => $this->officer->id, 'status' => 'Closed',
            'sequence_no' => 3, 'recorded_at' => now('UTC')->subHour(),
        ]);
        $this->actingAs($this->officer)->postJson($this->url, $this->rejectData())->assertStatus(409);
        $this->assertDatabaseCount('verifications', 0);
        $this->assertDatabaseCount('status_events', 2);
    }

    public function test_verification_requires_an_explicit_zone_and_location_check(): void
    {
        $this->actingAs($this->officer)->postJson($this->url, ['decision' => 'Verified'])
            ->assertUnprocessable()->assertJsonValidationErrors(['confirmed_severity','radius_m','location_checked']);
        $this->postJson($this->url, ['location_checked' => false, 'confirmed_severity' => 'Unknown'] + $this->verifyData())
            ->assertUnprocessable()->assertJsonValidationErrors(['location_checked','confirmed_severity']);
        foreach ([0, -1, 1.5, true, 100001, '400 metres'] as $radius) {
            $this->postJson($this->url, ['radius_m' => $radius] + $this->verifyData())
                ->assertUnprocessable()->assertJsonValidationErrors('radius_m');
        }
        $this->unchanged();
    }

    public function test_rejection_requires_a_meaningful_reason_and_no_zone(): void
    {
        $this->actingAs($this->officer);
        foreach ([null, '   ', "\u{200B}", str_repeat('x', 1001)] as $reason) {
            $this->postJson($this->url, ['decision' => 'Rejected', 'reason' => $reason])
                ->assertUnprocessable()->assertJsonValidationErrors('reason');
        }
        $this->postJson($this->url, $this->rejectData() + $this->verifyData())
            ->assertUnprocessable()->assertJsonValidationErrors(['confirmed_severity','radius_m','location_checked']);
        $this->postJson($this->url, $this->verifyData() + $this->rejectData())
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($this->url, ['decision' => 'Approved'])->assertJsonValidationErrors('decision');
        $this->unchanged();
    }

    public function test_server_selects_officer_incident_revision_and_next_sequence(): void
    {
        $this->actingAs($this->officer)->postJson($this->url, [
            'officer_id' => $this->reporter->id, 'incident_id' => 999, 'revision' => 8, 'actor_id' => 111,
            'sequence_no' => 88, 'status' => 'Closed', 'radius_m' => 100000,
        ] + $this->verifyData())->assertCreated();
        $this->assertDatabaseHas('verifications', [
            'officer_id' => $this->officer->id, 'incident_id' => $this->case->id, 'revision' => 1, 'radius_m' => 100000,
        ]);
        $this->assertDatabaseHas('status_events', ['actor_id' => $this->officer->id, 'status' => 'Verified', 'sequence_no' => 2]);
    }

    public function test_second_insert_failure_rolls_back_the_first_insert(): void
    {
        DB::statement("CREATE TRIGGER test_fail_status BEFORE INSERT ON status_events
            WHEN NEW.status = 'Verified' BEGIN SELECT RAISE(ABORT, 'Simulated failure'); END");
        $this->actingAs($this->officer)->postJson($this->url, $this->verifyData())->assertStatus(500);
        $this->unchanged();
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
