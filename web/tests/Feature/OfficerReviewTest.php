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

class OfficerReviewTest extends TestCase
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

    public function test_officer_navigation_and_read_only_page(): void
    {
        $this->actingAs($this->officer)->get('/dashboard/officer')->assertOk()->assertSee('Review reports');
        $this->get(self::QUEUE)->assertOk()->assertSee('Pending reports')->assertSee('Show map')
            ->assertSee('Galle')->assertSee('Kandy')->assertSee('Every 5 seconds')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->postJson($this->show, ['decision' => 'Verified'])->assertStatus(405);
        $this->assertDatabaseCount('verifications', 0);
        $this->assertDatabaseCount('status_events', 1);
        Notification::assertNothingSent();
    }

    public function test_guest_cannot_read_any_review_endpoint(): void
    {
        $this->get(self::QUEUE)->assertRedirect(route('login'));
        foreach ([self::QUEUE, $this->show, $this->show.'/evidence/1'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public static function excluded(): array
    {
        return [
            'admin' => ['admin', true, true], 'civilian' => ['civilian', true, true],
            'responder' => ['responder', true, true], 'disabled' => ['officer', false, true],
            'unverified' => ['officer', true, false],
        ];
    }

    #[DataProvider('excluded')]
    public function test_unauthorised_accounts_cannot_access_list_detail_or_files(string $role, bool $active, bool $verified): void
    {
        $this->actingAs($this->member($role, $active, $verified));
        $this->get(self::QUEUE)->assertForbidden();
        foreach ([self::QUEUE, $this->show, $this->show.'/evidence/1'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_own_submission_is_hidden_but_a_second_officer_can_open_it(): void
    {
        $own = $this->reportBy($this->officer);
        $url = self::QUEUE.'/'.$own->reference;
        $this->actingAs($this->officer)->getJson(self::QUEUE)->assertJsonCount(1, 'reports')
            ->assertJsonPath('reports.0.reference', $this->case->reference);
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/evidence/1')->assertNotFound();
        $this->actingAs($this->member('officer'))->getJson($url)->assertOk();
    }

    public function test_both_filters_and_bounded_pagination(): void
    {
        $this->reportBy($this->reporter, 'High', $this->galle);
        $match = $this->reportBy($this->reporter, 'High', $this->kandy);
        $this->reportBy($this->reporter, 'Low', $this->kandy);
        for ($i = 0; $i < 5; $i++) {
            $this->reportBy($this->reporter);
        }
        $this->actingAs($this->officer)->getJson(self::QUEUE)->assertJsonCount(8, 'reports')
            ->assertJsonPath('total', 9)->assertJsonPath('pages', 2);
        $this->getJson(self::QUEUE.'?page=3&watch='.$this->case->reference)
            ->assertJsonPath('pending', true)->assertJsonPath('page', 2)->assertJsonCount(1, 'reports');
        $this->getJson(self::QUEUE.'?district='.$this->kandy.'&severity=High')
            ->assertJsonCount(1, 'reports')->assertJsonPath('reports.0.reference', $match->reference);
        $this->getJson(self::QUEUE.'?severity=Critical')->assertJsonPath('total', 0);
        $this->getJson(self::QUEUE.'?severity=Fake&page=0&district=99999&watch=bad')
            ->assertUnprocessable()->assertJsonValidationErrors(['severity','page','district','watch']);
    }

    public function test_data_minimisation_and_sri_lanka_time(): void
    {
        $this->actingAs($this->officer);
        $this->getJson(self::QUEUE)->assertJsonMissingPath('reports.0.description')
            ->assertJsonMissingPath('reports.0.latitude')->assertJsonMissingPath('reports.0.reporter_id')
            ->assertJsonPath('reports.0.reported', '22 Dec 2026, 10:30');
        $this->getJson($this->show)->assertOk()->assertJsonPath('landmark', null)
            ->assertJsonPath('description','Test information only.')->assertJsonPath('latitude','6.032000')
            ->assertJsonPath('occurred', null)->assertJsonPath('media', [])
            ->assertJsonMissingPath('reporter_id')->assertJsonMissingPath('email')->assertDontSee('Internal only');
    }

    public function test_newer_status_removes_a_report_and_revokes_file_access(): void
    {
        [$url] = $this->attach($this->case);
        $watch = self::QUEUE.'?watch='.$this->case->reference;
        $this->actingAs($this->officer)->getJson($watch)->assertJsonPath('pending', true);
        $this->get($url)->assertOk();
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'actor_id' => $this->officer->id,
            'status' => 'Under Investigation', 'sequence_no' => 2, 'recorded_at' => now('UTC')->subMinute(),
        ]);
        $this->getJson($watch)->assertJsonPath('total', 0)->assertJsonPath('pending', false);
        $this->getJson($this->show)->assertNotFound();
        $this->get($url)->assertNotFound();
    }

    public function test_a_decision_removes_the_case_even_before_the_status_changes(): void
    {
        DB::table('verifications')->insert([
            'incident_id' => $this->case->id, 'officer_id' => $this->officer->id,
            'decision' => 'Rejected', 'reason' => 'Example only', 'decided_at' => now('UTC'),
        ]);
        $this->actingAs($this->officer)->getJson(self::QUEUE)->assertJsonPath('total', 0);
        $this->getJson($this->show)->assertNotFound();
    }

    public function test_media_integrity_ownership_and_old_paths(): void
    {
        [$url, $key] = $this->attach($this->case);
        [$legacy] = $this->attach($this->case, true);
        [$other] = $this->attach($this->reportBy($this->reporter));
        $this->actingAs($this->officer);
        $this->getJson($this->show)->assertJsonCount(2, 'media')->assertJsonMissingPath('media.0.storage_key')
            ->assertJsonMissingPath('media.0.sha256')->assertDontSee('incident-evidence');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->get($legacy)->assertOk();
        $this->get($this->show.'/evidence/'.basename($other))->assertNotFound();
        Storage::disk('local')->put($key, 'changed');
        $this->get($url)->assertStatus(409);
        Storage::disk('local')->delete($key);
        $this->get($url)->assertNotFound();
    }

    public function test_mp4_supports_range_requests(): void
    {
        [$url] = $this->attach($this->case, false, true);
        $this->actingAs($this->officer)->get($url, ['Range' => 'bytes=0-3'])
            ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4');
    }

    public function test_disabled_officer_loses_access_on_next_request(): void
    {
        $this->actingAs($this->officer)->getJson(self::QUEUE)->assertOk();
        DB::table('users')->where('id', $this->officer->id)->update(['active' => false]);
        $this->getJson(self::QUEUE)->assertForbidden();
        $this->getJson($this->show)->assertForbidden();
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
