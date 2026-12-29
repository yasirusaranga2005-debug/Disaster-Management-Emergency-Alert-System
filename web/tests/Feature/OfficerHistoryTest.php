<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OfficerHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/officer/reviews';
    private User $officer;
    private User $reporter;
    private Incident $case;
    private string $show;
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
        Storage::fake('local');
        $this->seed(RoleSeeder::class);
        $this->galle = DB::table('districts')->insertGetId(['name' => 'Galle']);
        $this->kandy = DB::table('districts')->insertGetId(['name' => 'Kandy']);
        $this->category = DB::table('disaster_categories')->insertGetId(['name' => 'Flood']);
        $this->officer = $this->member('officer');
        $this->reporter = $this->member('civilian');
        $this->case = $this->reportBy($this->reporter);
        $this->show = self::QUEUE.'/'.$this->case->reference;
    }

    private function decide(Incident $report, string $decision = 'Verified', ?User $officer = null): void
    {
        $payload = $decision === 'Verified'
            ? ['decision' => 'Verified', 'confirmed_severity' => 'High', 'radius_m' => 500, 'location_checked' => true]
            : ['decision' => 'Rejected', 'reason' => 'Internal rejection note.'];

        $this->actingAs($officer ?? $this->officer)
            ->postJson(self::QUEUE.'/'.$report->reference.'/decision', $payload)->assertCreated();
    }

    public function test_tabs_show_existing_decisions_and_pending_totals(): void
    {
        $rejected = $this->reportBy($this->reporter, 'Low', $this->kandy);
        $open = $this->reportBy($this->reporter);
        $this->decide($this->case);
        $this->decide($rejected, 'Rejected');
        $this->get(self::QUEUE)->assertOk()->assertSee('Pending')->assertSee('Verified')
            ->assertSee('Rejected')->assertSee('View decision')->assertSee('Search');
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('counts.Pending', 1)
            ->assertJsonPath('counts.Verified', 1)->assertJsonPath('counts.Rejected', 1)
            ->assertJsonPath('reports.0.reference', $open->reference);
        $this->getJson(self::QUEUE.'?tab=Verified')->assertJsonCount(1, 'reports')
            ->assertJsonPath('reports.0.reference', $this->case->reference)
            ->assertJsonPath('reports.0.severity', 'High')->assertJsonPath('reports.0.radius_m', 500);
        $this->getJson(self::QUEUE.'?tab=Rejected')->assertJsonCount(1, 'reports')
            ->assertJsonPath('reports.0.reference', $rejected->reference)
            ->assertJsonPath('reports.0.severity', 'Low')->assertDontSee('Internal rejection note.')
            ->assertJsonMissingPath('reports.0.reason')->assertJsonMissingPath('reports.0.email');
    }

    public function test_saved_zone_retains_original_severity_and_survives_new_status_events(): void
    {
        $this->decide($this->case);
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'actor_id' => $this->officer->id, 'sequence_no' => 3,
            'recorded_at' => now('UTC'), 'status' => 'Closed',
        ]);
        $url = $this->getJson(self::QUEUE.'?tab=Verified')->assertJsonPath('total', 1)->json('reports.0.url');
        $this->getJson($url)->assertOk()->assertJsonPath('review.decision','Verified')
            ->assertJsonPath('review.radius_m',500)->assertJsonPath('review.confirmed_severity','High')
            ->assertJsonPath('review.revision',1)->assertJsonPath('severity','Medium')
            ->assertJsonPath('review.reason',null)->assertJsonMissingPath('reporter_id')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->getJson($this->show)->assertNotFound();
        $this->getJson($this->show.'?revision=2')->assertNotFound();
        $this->postJson($this->show.'/decision', ['decision'=>'Rejected','reason'=>'Try again'])->assertStatus(409);
        $this->assertDatabaseCount('verifications', 1);
        $this->assertDatabaseCount('status_events', 3);
    }

    public function test_only_deciding_officer_can_read_internal_reason_and_reopen_files_in_history(): void
    {
        [$oldUrl, $key] = $this->attach($this->case);
        $this->attach($this->case, false, true);
        $this->decide($this->case, 'Rejected');
        $url = $this->getJson(self::QUEUE.'?tab=Rejected')->json('reports.0.url');
        $data = $this->getJson($url)->assertOk()->assertJsonPath('review.reason', 'Internal rejection note.')
            ->assertJsonPath('review.radius_m', null)->assertJsonCount(2, 'media')->assertDontSee('storage_key')
            ->assertJsonMissingPath('media.0.sha256')->json();
        $file = $data['media'][0]['url'];
        $this->get($file)->assertOk()->assertHeader('Content-Type','image/png')
            ->assertHeader('Cache-Control','max-age=0, no-store, private');
        $this->get($data['media'][1]['url'], ['Range'=>'bytes=0-3'])->assertStatus(206);
        $this->get($oldUrl)->assertNotFound();
        $this->actingAs($this->member('officer'))->getJson(self::QUEUE.'?tab=Rejected&officer_id='.$this->officer->id)
            ->assertJsonPath('total',0)->assertJsonPath('counts.Rejected',0);
        $this->getJson($url)->assertNotFound();
        $this->getJson($file)->assertNotFound();
        $this->actingAs($this->reporter)->get('/my-reports')->assertOk()
            ->assertSee('Rejected')->assertDontSee('Internal rejection note.');
        $this->getJson($url)->assertForbidden();
        $this->getJson($file)->assertForbidden();
        Storage::disk('local')->put($key, 'changed');
        $this->actingAs($this->officer)->get($file)->assertStatus(409);
    }

    public function test_old_evidence_keys_and_cross_report_access(): void
    {
        [$legacy] = $this->attach($this->case, true);
        $other = $this->reportBy($this->reporter);
        $this->decide($this->case);
        $this->decide($other);
        $this->get($legacy.'?revision=1')->assertOk();
        $this->get(str_replace($this->case->reference, $other->reference, $legacy).'?revision=1')->assertNotFound();
    }

    public function test_district_severity_title_and_reference_filters(): void
    {
        $this->case->title = 'Water at 20% capacity';
        $this->case->save();
        $this->decide($this->case);
        $this->decide($this->reportBy($this->reporter, 'Low', $this->kandy), 'Rejected');
        $this->getJson(self::QUEUE.'?tab=Verified&severity=High&district='.$this->galle.'&q=Water')
            ->assertJsonPath('total',1)->assertJsonPath('counts.Rejected',0);
        $this->getJson(self::QUEUE.'?tab=Verified&severity=Medium')->assertJsonPath('total',0);
        $this->getJson(self::QUEUE.'?tab=Rejected&q='.$this->case->reference)
            ->assertJsonPath('total',0)->assertJsonPath('counts.Verified',1);
        $this->getJson(self::QUEUE.'?tab=Verified&q=%25')
            ->assertJsonPath('counts.Verified',1)->assertJsonPath('counts.Rejected',0);
        $this->getJson(self::QUEUE.'?tab=Verified&q=_')->assertJsonPath('total',0);
        $this->getJson(self::QUEUE.'?tab=Rejected&severity=Low&district='.$this->kandy)
            ->assertJsonPath('total',1);
        $this->getJson(self::QUEUE.'?tab=Unknown&q='.str_repeat('x',151))->assertUnprocessable()
            ->assertJsonValidationErrors(['tab','q']);
    }

    public function test_decision_time_order_pagination_and_watch(): void
    {
        $this->decide($this->case);
        DB::table('verifications')->update(['decided_at' => '2026-01-01 00:00:00']);
        for ($i = 0; $i < 8; $i++) {
            $this->decide($this->reportBy($this->reporter));
        }
        $url = self::QUEUE.'?tab=Verified&watch='.$this->case->reference.'&revision=1';
        $this->getJson($url)->assertOk()->assertJsonPath('accessible',true)
            ->assertJsonPath('pages',2)->assertJsonCount(8,'reports')->assertJsonPath('pending',null);
        $this->getJson($url.'&page=9')->assertJsonPath('page',2)->assertJsonCount(1,'reports')
            ->assertJsonPath('reports.0.decided','01 Jan 2026, 05:30')
            ->assertJsonPath('reports.0.reference',$this->case->reference);
        $this->actingAs($this->member('officer'))->getJson($url)->assertJsonPath('accessible',false);
    }

    public function test_a_disabled_reviewer_loses_history_access(): void
    {
        [$legacy] = $this->attach($this->case);
        $this->decide($this->case);
        DB::table('users')->where('id', $this->officer->id)->update(['active'=>false]);
        $this->getJson(self::QUEUE.'?tab=Verified')->assertForbidden();
        $this->getJson($this->show.'?revision=1')->assertForbidden();
        $this->getJson($legacy.'?revision=1')->assertForbidden();
    }

    public function test_guests_cannot_read_history(): void
    {
        $this->getJson(self::QUEUE.'?tab=Rejected')->assertUnauthorized();
        $this->getJson($this->show.'?revision=1')->assertUnauthorized();
        $this->getJson($this->show.'/evidence/1?revision=1')->assertUnauthorized();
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

    private function attach(Incident $incident, bool $legacy = false, bool $video = false): array
    {
        $name = $video ? '01-video.mp4' : '01-photo.png';
        $key = 'incident-evidence/'.($legacy ? Str::uuid().'.png' : $incident->reference.'/'.$name);
        $bytes = 'Test bytes for retrieval and range checks';
        Storage::disk('local')->put($key, $bytes);
        $id = DB::table('incident_media')->insertGetId([
            'incident_id' => $incident->id, 'storage_key' => $key,
            'mime_type' => $video ? 'video/mp4' : 'image/png',
            'sha256' => hash('sha256', $bytes), 'created_at' => now('UTC'),
        ]);

        return [self::QUEUE.'/'.$incident->reference.'/evidence/'.$id, $key];
    }
}
