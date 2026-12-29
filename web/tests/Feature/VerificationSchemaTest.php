<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerificationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private int $incidentId;
    private int $officerId;

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use only the isolated in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $reporter = $this->member('civilian');
        $this->officerId = $this->member('officer');
        $this->incidentId = DB::table('incidents')->insertGetId([
            'reference' => 'DMEAS-TEST-VERIFICATION',
            'reporter_id' => $reporter,
            'category_id' => DB::table('disaster_categories')->insertGetId(['name' => 'Flood']),
            'district_id' => DB::table('districts')->insertGetId(['name' => 'Galle']),
            'title' => 'Simulated report',
            'description' => 'Test fixture only.',
            'severity' => 'Medium',
            'latitude' => '6.032000',
            'longitude' => '80.216000',
            'reported_at' => now('UTC'),
        ]);
        DB::table('status_events')->insert([
            'incident_id' => $this->incidentId,
            'actor_id' => $reporter,
            'status' => 'Reported',
            'recorded_at' => now('UTC'),
            'sequence_no' => 1,
        ]);
    }

    private function member(string $role): int
    {
        $roleId = DB::table('roles')->insertGetId(['code' => $role, 'name' => ucfirst($role)]);
        return DB::table('users')->insertGetId([
            'name' => 'Simulated '.ucfirst($role),
            'role_id' => $roleId,
            'email' => $role.'@example.test',
            'password' => 'unused-in-schema-test',
            'email_verified_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
    }

    private function row(array $changes = []): array
    {
        return $changes + [
            'incident_id' => $this->incidentId,
            'officer_id' => $this->officerId,
            'decision' => 'Verified',
            'confirmed_severity' => 'High',
            'radius_m' => 2000,
            'decided_at' => now('UTC'),
        ];
    }

    public function test_verification_preserves_the_original_report_and_first_event(): void
    {
        $this->assertDatabaseCount('verifications', 0);
        DB::table('verifications')->insert($this->row());
        $this->assertDatabaseHas('verifications', [
            'incident_id' => $this->incidentId, 'officer_id' => $this->officerId,
            'decision' => 'Verified', 'revision' => 1, 'confirmed_severity' => 'High', 'radius_m' => 2000,
        ]);
        $this->assertDatabaseHas('incidents', ['id' => $this->incidentId, 'severity' => 'Medium']);
        $this->assertDatabaseHas('status_events', ['incident_id' => $this->incidentId, 'status' => 'Reported', 'sequence_no' => 1]);
    }

    public function test_rejection_has_a_reason_and_no_affected_area(): void
    {
        DB::table('verifications')->insert($this->row([
            'decision' => 'Rejected', 'reason' => 'Duplicate report',
            'confirmed_severity' => null, 'radius_m' => null,
        ]));
        $this->assertDatabaseHas('verifications', ['reason' => 'Duplicate report', 'radius_m' => null]);
        $this->assertDatabaseCount('incidents', 1);
    }

    public function test_duplicate_decision_is_blocked_but_a_new_revision_is_distinct(): void
    {
        DB::table('verifications')->insert($this->row());
        DB::table('verifications')->insert($this->row(['revision' => 2]));
        $this->assertDatabaseCount('verifications', 2);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('UNIQUE constraint failed');
        DB::table('verifications')->insert($this->row(['revision' => 1, 'radius_m' => 100]));
    }

    public static function invalidRows(): array
    {
        $rejected = ['decision' => 'Rejected', 'confirmed_severity' => null, 'radius_m' => null];
        return [
            'missing incident' => [['incident_id' => 99999], 'FOREIGN KEY'],
            'missing officer' => [['officer_id' => 99999], 'FOREIGN KEY'],
            'zero revision' => [['revision' => 0], 'CHECK constraint'],
            'unknown decision' => [['decision' => 'Maybe'], 'CHECK constraint'],
            'zero radius' => [['radius_m' => 0], 'CHECK constraint'],
            'negative radius' => [['radius_m' => -5], 'CHECK constraint'],
            'missing radius' => [['radius_m' => null], 'CHECK constraint'],
            'missing severity' => [['confirmed_severity' => null], 'CHECK constraint'],
            'unknown severity' => [['confirmed_severity' => 'Other'], 'CHECK constraint'],
            'missing reason' => [$rejected, 'CHECK constraint'],
            'blank reason' => [$rejected + ['reason' => '   '], 'CHECK constraint'],
            'rejection with a radius' => [['reason' => 'Duplicate', 'radius_m' => 20] + $rejected, 'CHECK constraint'],
            'rejection with a severity' => [['reason' => 'Duplicate', 'confirmed_severity' => 'Low'] + $rejected, 'CHECK constraint'],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_rows_are_refused(array $changes, string $error): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage($error);
        DB::table('verifications')->insert($this->row($changes));
    }

    public function test_populated_verification_history_is_not_dropped(): void
    {
        DB::table('verifications')->insert($this->row());
        $migration = require database_path('migrations/2026_12_21_000006_create_verifications_table.php');
        try {
            $migration->down();
            $this->fail('A populated table was removed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('preserve verification history', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('verifications'));
        $this->assertDatabaseCount('verifications', 1);
    }
}
