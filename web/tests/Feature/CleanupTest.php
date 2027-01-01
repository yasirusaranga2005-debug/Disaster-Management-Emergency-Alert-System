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
use App\Services\{DirectoryPlaces, ExampleReview, ResourceDirectory, VerifiedAreas};
use Illuminate\Support\Facades\{Auth,File,Http};
use Tests\TestCase;

final class CleanupTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/officer/reviews';
    private User $officer;
    private User $reporter;
    private Incident $case;
    private User $admin;
    private int $matara;
    private int $kandy;
    private int $category;

    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || config('database.default')!=='sqlite' ||
            config('database.connections.sqlite.database')!==':memory:' || config('database.connections.sqlite.url')
            || config('session.driver')!=='array' || config('cache.default')!=='array' || config('mail.default')!=='array') {
            throw new \RuntimeException('Incorrect test environment.');
        }
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use only the in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmeas_cleanup.test_folder'=>bin2hex(random_bytes(8)), 'dmeas_live.enabled'=>false,
            'dmeas_directory.show_examples'=>true]);
        Http::preventStrayRequests();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-24 13:30:00', 'UTC'));
        Notification::fake();
        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->matara = DB::table('districts')->insertGetId(['name' => 'Matara']);
        $this->kandy = DB::table('districts')->insertGetId(['name' => 'Kandy']);
        $this->category = DB::table('disaster_categories')->insertGetId(['name' => 'Earthquake']);
        $this->admin = $this->member('admin');
        $this->officer = $this->member('officer');
        $this->reporter = $this->member('civilian');
        $this->case = $this->reportBy($this->reporter);
    }

    private function submit(array $override = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->officer)
            ->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', $override + [
                'decision' => 'Verified', 'confirmed_severity' => 'High',
                'radius_m' => 1500, 'location_checked' => true,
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
            'category_id' => $this->category, 'district_id' => $district ?? $this->matara,
            'title' => 'Water across the main road', 'description' => 'Test information only.',
            'severity' => $severity, 'latitude' => '5.949139', 'longitude' => '80.540771',
            'reported_at' => '2026-12-22 05:00:00',
        ]);
        DB::table('status_events')->insert([
            'incident_id' => $id, 'actor_id' => $user->id, 'status' => 'Reported',
            'sequence_no' => 1, 'recorded_at' => now('UTC'), 'note' => 'Internal only',
        ]);

        return Incident::findOrFail($id);
    }

    private function enable(User $civilian, array $data = []): void
    {
        $this->actingAs($civilian)->post('/alerts/location', $data + [
            'consent' => '1', 'latitude' => '5.955000', 'longitude' => '80.540000',
        ])->assertRedirect('/alerts')->assertSessionHasNoErrors();
    }

    private function event(string $status, int $seq): void
    {
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'sequence_no' => $seq,
            'status' => $status, 'actor_id' => $this->officer->id, 'note' => 'Private note',
            'recorded_at' => now('UTC')->addMinutes($seq),
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $token = config('dmeas_cleanup.test_folder');
            if (is_string($token) && preg_match('/\A[a-f0-9]{16}\z/', $token)) {
                File::deleteDirectory(storage_path('framework/testing/cleanup-'.$token));
            }
        } finally {
            parent::tearDown();
        }
    }

    private function title(string $text='TEST 005'): void
    {
        DB::table('incidents')->where('id',$this->case->id)->update(['title'=>$text]);
    }

    private function rejected(): void
    {
        $this->title();
        $this->actingAs($this->officer)->postJson(self::QUEUE.'/'.$this->case->reference.'/decision',[
            'decision'=>'Rejected','reason'=>'Duplicate record in exercise.',
        ])->assertCreated();
    }

    private function choose(): void
    {
        $row = ExampleReview::reports()->where('i.id',$this->case->id)->first();
        ExampleReview::choose((int)$row->id, $row->reference, (int)$row->event);
    }

    private function reporterLogin(): void
    {
        $this->actingAs($this->reporter,'web')->withSession([
            '_token'=>'test-form-token',
            'password_hash_web'=>Auth::guard('web')->hashPasswordForCookie($this->reporter->getAuthPassword()),
        ]);
    }

    public function test_scan_is_aggregate_only_and_never_changes_the_database(): void
    {
        $this->title('TEST 006 Private rescue notes');
        ResourceDirectory::demo($this->admin->id);
        $writes=[];
        DB::listen(static function($event) use (&$writes){
            if (preg_match('/^\s*(insert|update|delete|alter|drop|create|replace|truncate)\b/i',$event->sql)) $writes[]=$event->sql;
        });
        $this->artisan('dmeas:cleanup')->expectsOutputToContain('Read-only scan')
            ->expectsOutputToContain('No records were deleted')->doesntExpectOutputToContain('Private rescue notes')
            ->doesntExpectOutputToContain($this->case->reference)->doesntExpectOutputToContain('5.949139')
            ->doesntExpectOutputToContain($this->reporter->email)->doesntExpectOutputToContain('Demo Hospital B')->assertSuccessful();
        $this->assertSame([],$writes);
        $this->assertSame([],ExampleReview::saved());
        $this->assertDatabaseCount('resource_versions',4);
        $this->assertDatabaseCount('incidents',1);
    }

    public function test_text_candidates_do_not_automatically_hide_a_real_title(): void
    {
        foreach (['TEST 005','Demo-12','Sample_123','Coursework 45','DRILL08'] as $marker) {
            $this->assertTrue(ExampleReview::flagged($marker));
            $this->assertTrue(ExampleReview::numbered($marker));
        }
        foreach (['Testing centre','Water test needed','Test road flood','TEST 006 evacuation','Demo Hospital','Flood'] as $title) {
            $this->assertFalse(ExampleReview::numbered($title));
        }
        $this->assertFalse(ExampleReview::flagged('Latest rainfall on Protest Road'));
        $this->assertFalse(ExampleReview::flagged('Demolition near bridge'));
        $this->rejected();
        $this->title('TEST 006 real road obstruction');
        $this->artisan('dmeas:cleanup',['--hide'=>(string)$this->case->id])->assertFailed();
        $this->assertSame([],ExampleReview::hidden());
    }

    public function test_pending_and_open_cases_remain_on_maps_and_in_review(): void
    {
        $this->title();
        $this->artisan('dmeas:cleanup',['--review'=>true])->expectsOutputToContain('Open or pending')->assertSuccessful();
        $this->artisan('dmeas:cleanup',['--hide'=>(string)$this->case->id])->assertFailed();
        $this->assertSame(1,Incident::pendingReviewFor($this->officer)->count());
        $this->submit()->assertCreated();
        $this->artisan('dmeas:cleanup',['--hide'=>(string)$this->case->id])->assertFailed();
        $this->assertSame(1,VerifiedAreas::openCount());
        $this->assertSame(1,VerifiedAreas::current()->count());
        $this->assertSame([],ExampleReview::saved());
        $this->assertDatabaseCount('verified_zones',1);
    }

    public function test_incorrect_confirmation_and_noninteractive_mode_leave_no_preference(): void
    {
        $this->rejected();
        $id = (string)$this->case->id;
        $this->artisan('dmeas:cleanup',['--hide'=>$id])->expectsQuestion('Type HIDE '.$id.' to confirm','no')->assertFailed();
        $this->artisan('dmeas:cleanup',['--hide'=>$id,'--no-interaction'=>true])->assertFailed();
        $this->artisan('dmeas:cleanup',['--hide'=>'../1'])->assertExitCode(2);
        $this->artisan('dmeas:cleanup',['--hide'=>$id,'--review'=>true])->assertExitCode(2);
        $this->assertSame([],ExampleReview::saved());
    }

    public function test_explicit_review_and_restore_change_only_my_reports_and_count(): void
    {
        $this->rejected();
        $other=$this->reportBy($this->reporter);
        $id=(string)$this->case->id;
        $this->artisan('dmeas:cleanup',['--review'=>true])->expectsOutputToContain('Eligible after review')->assertSuccessful();
        $this->artisan('dmeas:cleanup',['--hide'=>$id])->expectsQuestion('Type HIDE '.$id.' to confirm','HIDE '.$id)->assertSuccessful();
        $this->assertSame([$this->case->reference],ExampleReview::hidden());
        $this->reporterLogin();
        $this->get('/my-reports')->assertOk()->assertDontSee('TEST 005')->assertSee($other->reference);
        $this->getJson('/live/summary')->assertOk()->assertJsonPath('counts.1',1);
        $this->assertDatabaseCount('incidents',2);
        $this->assertDatabaseCount('status_events',3);
        $this->assertDatabaseCount('verifications',1);
        $this->artisan('dmeas:cleanup',['--restore'=>$id])->assertSuccessful();
        $this->get('/my-reports')->assertOk()->assertSee('TEST 005');
        $this->getJson('/live/summary')->assertJsonPath('counts.1',2);
        $this->assertSame([],ExampleReview::saved());
    }

    public function test_unread_notifications_are_protected_and_closed_read_alert_is_reversible(): void
    {
        $this->title();
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->event('Closed',3);
        $this->artisan('dmeas:cleanup',['--review'=>true])->expectsOutputToContain('Unread alerts')->assertSuccessful();
        $this->artisan('dmeas:cleanup',['--hide'=>(string)$this->case->id])->assertFailed();
        DB::table('local_alerts')->update(['read_sequence'=>3]);
        $this->reporterLogin();
        $this->get('/alerts')->assertOk()->assertSee('Test · Earthquake');
        $this->choose();
        $this->get('/alerts')->assertOk()->assertDontSee('Test · Earthquake');
        $this->assertDatabaseCount('local_alerts',1);
        $this->assertTrue(ExampleReview::restore($this->case->id));
        $this->get('/alerts')->assertSee('Test · Earthquake');
    }

    public function test_newer_event_or_changed_title_cancels_old_display_preference(): void
    {
        $this->rejected();
        $this->choose();
        $this->assertCount(1,ExampleReview::hidden());
        $this->title('Water at the school');
        $this->assertSame([],ExampleReview::hidden());
        $this->title();
        $this->event('Reported',3);
        $this->assertSame([],ExampleReview::hidden());
        $this->actingAs($this->reporter)->get('/my-reports')->assertOk()->assertSee('TEST 005');
    }

    public function test_normal_mode_disables_sample_import_and_prevents_exact_public_coordinates(): void
    {
        ResourceDirectory::demo($this->admin->id);
        $this->title('Flood warning');
        $this->submit()->assertCreated();
        config(['dmeas_cleanup.training_tools'=>false,'dmeas_directory.show_examples'=>true,'incident_map.exact_demo'=>true]);
        $this->assertFalse(DirectoryPlaces::examples());
        $this->actingAs($this->admin)->post('/emergency-resources/demo')->assertNotFound();
        $this->get('/emergency-resources/manage?panel=import')->assertOk()->assertDontSee('Load Matara demo');
        $this->actingAs($this->reporter)->get('/emergency-resources')->assertOk()
            ->assertDontSee('Sample resources enabled')->assertDontSee('Use demo point')->assertDontSee('Demo Hospital B');
        $this->getJson('/incident-map/updates')->assertOk()->assertJsonPath('exact',false)->assertDontSee('5.949139');
        $this->assertDatabaseCount('resource_versions',4);
    }

    public function test_admin_can_find_retired_examples_while_active_links_remain_visible(): void
    {
        $a=DB::table('authorities')->insertGetId(['district_id'=>$this->matara,'name'=>'Demo Matara Response','type'=>'Police','active'=>0]);
        DB::table('authorities')->insert(['district_id'=>$this->matara,'name'=>'Demo Active Office','type'=>'Police','active'=>1]);
        DB::table('response_teams')->insert(['name'=>'Test Unit 12','authority_id'=>$a,'active'=>0]);
        $this->actingAs($this->admin)->get('/admin/authorities')->assertOk()->assertDontSee('Demo Matara Response')
            ->assertSee('Demo Active Office')->assertSee('Show archived entries');
        $this->get('/admin/authorities?include_inactive=1')->assertOk()->assertSee('Demo Matara Response');
        $this->get('/admin/teams')->assertOk()->assertDontSee('Test Unit 12')->assertSee('Show archived entries');
        $this->get('/admin/teams?include_inactive=1')->assertOk()->assertSee('Test Unit 12');
        $this->get('/admin/catalogue')->assertOk()->assertSee('value="1" selected>Active',false);
        $this->assertDatabaseCount('authorities',2);
        $this->assertDatabaseCount('response_teams',1);
    }

    public function test_monitoring_and_phone_warning_keep_their_meaning(): void
    {
        $this->actingAs($this->admin)->get('/admin/monitoring')->assertOk()->assertSee('No reading')
            ->assertDontSee('Excludes training')->assertSee('Operational errors');
        $this->reporterLogin();
        $this->get('/dashboard/civilian')->assertOk()->assertSee('Call only for a real emergency')
            ->assertSee('Cancel')->assertSee('data-number="119"',false);
    }

    public function test_non_local_context_cannot_apply_preferences_or_enable_examples(): void
    {
        $this->rejected();
        $this->choose();
        config(['dmeas_cleanup.training_tools'=>true,'dmeas_directory.show_examples'=>true]);
        $this->app->instance('env','production');
        try {
            $this->assertFalse(ExampleReview::tools());
            $this->assertFalse(DirectoryPlaces::examples());
            $this->assertSame([],ExampleReview::hidden());
            $this->artisan('dmeas:cleanup')->assertFailed();
        } finally {
            $this->app->instance('env','testing');
        }
    }
}
