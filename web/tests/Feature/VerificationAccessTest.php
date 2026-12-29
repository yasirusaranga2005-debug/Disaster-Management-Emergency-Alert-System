<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\User;
use App\Models\Verification;
use App\Policies\IncidentPolicy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerificationAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;
    private Incident $report;

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Only use the in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->officer = $this->member('officer');
        $this->report = $this->reportBy($this->member('civilian'));
    }

    public function test_laravel_discovers_the_policy_and_allows_an_eligible_officer(): void
    {
        $this->assertInstanceOf(IncidentPolicy::class, Gate::getPolicyFor(Incident::class));
        $gate = Gate::forUser($this->officer);
        $this->assertTrue($gate->allows('reviewAny', Incident::class));
        $this->assertTrue($gate->allows('review', $this->report));
        $this->assertSame([$this->report->id], Incident::pendingReviewFor($this->officer)->pluck('id')->all());
        $this->assertDatabaseCount('verifications', 0);
    }

    public function test_guest_cannot_review(): void
    {
        $gate = Gate::forUser(null);
        $this->assertFalse($gate->allows('reviewAny', Incident::class));
        $this->assertFalse($gate->allows('review', $this->report));
    }

    public static function deniedAccounts(): array
    {
        return [
            'civilian' => ['civilian', true, true],
            'responder' => ['responder', true, true],
            'administrator' => ['admin', true, true],
            'inactive officer' => ['officer', false, true],
            'unverified officer' => ['officer', true, false],
        ];
    }

    #[DataProvider('deniedAccounts')]
    public function test_ineligible_account_cannot_review(string $role, bool $active, bool $verified): void
    {
        $user = $this->member($role, $active, $verified);
        $gate = Gate::forUser($user);
        $this->assertFalse($gate->allows('reviewAny', Incident::class));
        $this->assertFalse($gate->allows('review', $this->report));
        $this->assertFalse(Incident::pendingReviewFor($user)->exists());
    }

    public function test_disabling_an_already_loaded_officer_revokes_access(): void
    {
        $gate = Gate::forUser($this->officer);
        $this->assertTrue($gate->allows('review', $this->report));
        DB::table('users')->where('id', $this->officer->id)->update(['active' => false]);
        $this->assertFalse($gate->allows('reviewAny', Incident::class));
        $this->assertFalse($gate->allows('review', $this->report));
        $this->assertFalse(Incident::pendingReviewFor($this->officer)->exists());
    }

    public function test_only_a_different_officer_can_review_an_officers_report(): void
    {
        $own = $this->reportBy($this->officer);
        $other = $this->member('officer');
        $this->assertFalse(Gate::forUser($this->officer)->allows('review', $own));
        $this->assertTrue(Gate::forUser($other)->allows('review', $own));
        $this->assertSame([$this->report->id], Incident::pendingReviewFor($this->officer)->pluck('id')->all());
        $this->assertTrue(Incident::pendingReviewFor($other)->whereKey($own->id)->exists());
    }

    public function test_missing_status_blocks_review(): void
    {
        $report = $this->reportBy($this->member('civilian'), false);
        $this->assertFalse(Gate::forUser($this->officer)->allows('review', $report));
        $this->assertFalse(Incident::pendingReviewFor($this->officer)->whereKey($report->id)->exists());
    }

    public function test_latest_sequence_takes_priority_over_an_earlier_reported_event(): void
    {
        $this->assertTrue(Gate::forUser($this->officer)->allows('review', $this->report));
        DB::table('status_events')->insert([
            'incident_id' => $this->report->id, 'actor_id' => $this->officer->id,
            'status' => 'Verified', 'sequence_no' => 2, 'recorded_at' => now('UTC')->subMinute(),
        ]);
        $this->assertFalse(Gate::forUser($this->officer)->allows('review', $this->report));
        $this->assertFalse(Incident::pendingReviewFor($this->officer)->exists());
        $this->assertDatabaseCount('status_events', 2);
    }

    public function test_verified_report_is_excluded_even_if_status_still_says_reported(): void
    {
        $decision = $this->recordDecision('Verified');
        $this->assertSame(1000, $decision->radius_m);
        $this->assertTrue($decision->incident->is($this->report));
        $this->assertTrue($decision->officer->is($this->officer));
        $this->assertTrue($this->officer->verificationDecisions()->sole()->is($decision));
        $this->assertInstanceOf(\DateTimeImmutable::class, $decision->decided_at);
        $this->assertSame('Medium', $this->report->fresh()->severity);
        $this->assertSame('Reported', $this->report->latestStatus->status);
        $this->assertFalse(Gate::forUser($this->officer)->allows('review', $this->report));
        $this->assertFalse(Incident::pendingReviewFor($this->officer)->exists());
    }

    public function test_rejected_report_is_excluded_and_reason_is_hidden_from_default_serialization(): void
    {
        $decision = $this->recordDecision('Rejected');
        $this->assertSame('Test reason', $decision->reason);
        $this->assertArrayNotHasKey('reason', $decision->toArray());
        $this->assertFalse(Gate::forUser($this->officer)->allows('review', $this->report));
        $this->assertFalse(Incident::pendingReviewFor($this->officer)->exists());
    }

    public function test_latest_verification_uses_revision_order_not_insertion_order(): void
    {
        // Synthetic history for the relationship test only.
        $latest = $this->recordDecision('Verified', 2);
        $this->recordDecision('Rejected', 1);
        $this->assertSame([1, 2], $this->report->verifications->pluck('revision')->all());
        $this->assertTrue($this->report->latestVerification->is($latest));
    }

    private function member(string $role, bool $active = true, bool $verified = true): User
    {
        $id = DB::table('users')->insertGetId([
            'role_id' => DB::table('roles')->where('code', $role)->value('id'),
            'name' => 'Test '.ucfirst($role), 'email' => Str::uuid().'@example.test',
            'active' => $active, 'email_verified_at' => $verified ? now('UTC') : null,
            'password' => 'unused-in-access-test', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);

        return User::findOrFail($id);
    }

    private function reportBy(User $reporter, bool $withStatus = true): Incident
    {
        $category = DB::table('disaster_categories')->value('id')
            ?? DB::table('disaster_categories')->insertGetId(['name' => 'Flood']);
        $district = DB::table('districts')->value('id')
            ?? DB::table('districts')->insertGetId(['name' => 'Galle']);
        $id = DB::table('incidents')->insertGetId([
            'reference' => 'DMEAS-'.strtoupper((string) Str::ulid()),
            'reporter_id' => $reporter->id, 'category_id' => $category, 'district_id' => $district,
            'title' => 'Test flood', 'description' => 'Simulated report only.', 'severity' => 'Medium',
            'latitude' => '6.032000', 'longitude' => '80.216000', 'reported_at' => now('UTC'),
        ]);
        if ($withStatus) {
            DB::table('status_events')->insert([
                'incident_id' => $id, 'actor_id' => $reporter->id, 'status' => 'Reported',
                'sequence_no' => 1, 'recorded_at' => now('UTC'),
            ]);
        }

        return Incident::findOrFail($id);
    }

    private function recordDecision(string $decision, int $revision = 1): Verification
    {
        $verification = new Verification();
        $verification->incident()->associate($this->report);
        $verification->officer()->associate($this->officer);
        $verification->revision = $revision;
        $verification->decision = $decision;
        if ($decision === 'Verified') {
            $verification->confirmed_severity = 'High';
            $verification->radius_m = 1000;
        } else {
            $verification->reason = 'Test reason';
        }
        $verification->save();

        return $verification->refresh();
    }
}
