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
use Tests\TestCase;
use App\Services\{HealthSample,MonitoringLog};
use Illuminate\Support\Facades\{Http,Hash};
use Illuminate\Database\QueryException;
use Illuminate\Console\Scheduling\Schedule;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    private const QUEUE = '/officer/reviews';
    private User $officer;
    private User $reporter;
    private Incident $case;
    private User $admin;
    private int $galle;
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
        $this->travelTo(\Carbon\Carbon::parse('2026-12-25 08:00:00','UTC'));
        Notification::fake();
        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->galle = DB::table('districts')->insertGetId(['name' => 'Galle']);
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
            'reported_at' => '2026-12-25 07:48:00',
        ]);
        DB::table('status_events')->insert([
            'incident_id' => $id, 'actor_id' => $user->id, 'status' => 'Reported',
            'sequence_no' => 1, 'recorded_at' => now('UTC'), 'note' => 'Internal only',
        ]);

        return Incident::findOrFail($id);
    }

    private const PAGE = '/admin/monitoring';
    private const LIVE = '/admin/monitoring/updates';

    public function test_guests_and_other_roles_cannot_read_logs(): void
    {
        foreach ([self::PAGE,self::LIVE] as $url) $this->getJson($url)->assertUnauthorized();
        foreach ([$this->officer,$this->reporter,$this->member('responder'),
                  $this->member('admin',false),$this->member('admin',true,false)] as $who) {
            $this->actingAs($who);
            foreach ([self::PAGE,self::LIVE] as $url) $this->getJson($url)->assertForbidden();
            $this->get('/dashboard')->assertDontSee('System monitoring');
        }
    }

    public function test_admin_navigation_and_private_responses(): void
    {
        $this->actingAs($this->admin)->get('/dashboard/admin')->assertOk()->assertSee('System monitoring');
        $this->get(self::PAGE)->assertOk()->assertSee('Waiting for first check')->assertSee('Report submitted')
            ->assertSee('Test Civilian')->assertSee($this->case->reference)->assertDontSee('Water across')
            ->assertDontSee($this->reporter->email)->assertDontSee('Internal only')->assertDontSee('6.032000');
        $live = $this->getJson(self::LIVE)->assertOk()->assertJsonPath('viewer',(string)$this->admin->id)
            ->assertJsonStructure(['health','results','clock']);
        $this->assertTrue($live->headers->hasCacheControlDirective('no-store'));
    }

    public function test_pending_request_after_deactivation_is_denied(): void
    {
        $this->actingAs($this->admin)->getJson(self::LIVE)->assertOk();
        DB::table('users')->where('id',$this->admin->id)->update(['active'=>false]);
        $this->getJson(self::LIVE)->assertForbidden();
    }

    public function test_public_pulse_is_empty_and_read_only(): void
    {
        $this->get('/monitoring/pulse')->assertNoContent()->assertHeader('X-DMEAS-Pulse','1');
        $this->post('/monitoring/pulse')->assertStatus(405);
        $this->assertDatabaseCount('system_health_checks',0);
    }

    public function test_login_logout_and_failed_attempts_do_not_store_secrets(): void
    {
        $pass = 'OnlyForTesting!2026';
        $email = $this->reporter->email;
        DB::table('users')->where('id',$this->reporter->id)->update(['password'=>Hash::make($pass)]);
        $this->post('/login',['email'=>$email,'password'=>'veryWrong'])->assertSessionHasErrors('email');
        $this->post('/login',['email'=>'unknown@example.test','password'=>'private'])->assertSessionHasErrors('email');
        $this->post('/login',['email'=>$email,'password'=>$pass])->assertRedirect('/dashboard/civilian');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertDatabaseHas('audit_logs',['action'=>'login','actor_id'=>$this->reporter->id]);
        $this->assertDatabaseHas('audit_logs',['action'=>'logout','actor_id'=>$this->reporter->id]);
        $this->assertDatabaseHas('audit_logs',['action'=>'failed','actor_id'=>null,'subject_id'=>$this->reporter->id]);
        $this->assertSame(2,DB::table('audit_logs')->where('action','failed')->count());
        $this->assertDatabaseCount('audit_logs',4);
        $content = DB::table('audit_logs')->get()->toJson();
        foreach ([$email,$pass,'veryWrong','unknown@','private'] as $secret) $this->assertStringNotContainsString($secret,$content);
    }

    public function test_registration_and_admin_changes_identify_the_actor(): void
    {
        $this->post('/register', ['name'=>'Example','email'=>'new@example.test',
            'password'=>'ExamplePassword12','password_confirmation'=>'ExamplePassword12'])->assertRedirect('/register');
        $this->assertDatabaseHas('audit_logs',['action'=>'registered','actor_id'=>User::where('email','new@example.test')->value('id')]);
        $this->actingAs($this->admin)->patch('/admin/staff/'.$this->officer->id,['action'=>'disable'])->assertRedirect();
        $this->assertDatabaseHas('audit_logs',['action'=>'disabled','actor_id'=>$this->admin->id,'subject_id'=>$this->officer->id]);
    }

    public function test_operational_history_is_visible_once_without_replaying_events(): void
    {
        $id = $this->start();
        $this->actingAs($this->officer)->postJson('/officer/inbox/'.$this->referral.'/receipt')->assertCreated();
        $this->actingAs($this->responder)->postJson('/responder/assignments/'.$id.'/progress',['progress'=>'Acknowledged'])->assertCreated();
        $this->release($id)->assertRedirect();
        $page = $this->actingAs($this->admin)->get(self::PAGE)->assertOk();
        foreach (['Report submitted','Report verified','Authority referral','Receipt confirmed','Team assigned',
            'Team progress','Acknowledged','Team released','Test Responder'] as $label) $page->assertSee($label);
        $this->assertSame(7,substr_count($page->getContent(),$this->case->reference));
        $this->get(self::PAGE.'?action=assigned')->assertSee('ASSIGNED-')->assertDontSee('RELEASED-');
        $this->get(self::PAGE.'?action=verified')->assertSee('VERIFIED-')->assertDontSee('ASSIGNED-');
        $this->assertDatabaseCount('assignments',1);
    }

    public function test_rejection_reason_and_private_notes_never_appear(): void
    {
        $this->decide($this->case,'Rejected');
        $this->actingAs($this->admin)->get(self::PAGE.'?action=rejected')->assertOk()->assertSee('REJECTED-')
            ->assertDontSee('Internal rejection note.')->assertDontSee('Internal only');
    }

    public function test_name_reference_and_numeric_search_and_literal_wildcards(): void
    {
        $this->decide($this->case);
        $this->actingAs($this->admin);
        $this->get(self::PAGE.'?q=Officer')->assertOk()->assertSee('VERIFIED-')->assertDontSee('REPORTED-');
        $this->get(self::PAGE.'?q=%23'.$this->reporter->id)->assertSee('REPORTED-')->assertDontSee('VERIFIED-');
        $this->get(self::PAGE.'?q='.$this->case->reference)->assertSee('REPORTED-')->assertSee('VERIFIED-');
        foreach (['%25','_','%21'] as $needle) $this->get(self::PAGE.'?q='.$needle)->assertSee('No matching entries');
    }

    public function test_date_boundaries_use_sri_lanka_time(): void
    {
        foreach (['2026-12-24 18:29:59','2026-12-24 18:30:00','2026-12-25 18:29:59','2026-12-25 18:30:00'] as $t) {
            DB::table('audit_logs')->insert(['action'=>'login','recorded_at'=>$t]);
        }
        $r = $this->actingAs($this->admin)->get(self::PAGE.'?from=2026-12-25&to=2026-12-25&action=login');
        $r->assertSee('00:00:00')->assertSee('23:59:59');
        $this->assertSame(2,substr_count($r->getContent(),'LOGIN-'));
    }

    public function test_reject_invalid_filter_values(): void
    {
        $this->actingAs($this->admin);
        foreach (['q[]=foo','tab=private','from=2026-02-30','action[]=login','action=other',
            'tab=errors&action=failed','page=0','page=100001','from=2026-10-01&to=2026-12-20',
            'from=2026-12-02&to=2026-12-01'] as $q) {
            $this->getJson(self::LIVE.'?'.$q)->assertStatus(422);
        }
    }

    public function test_user_names_are_escaped_in_live_content(): void
    {
        DB::table('users')->where('id',$this->reporter->id)->update(['name'=>'<script>unsafe()</script>']);
        $s = $this->actingAs($this->admin)->getJson(self::LIVE)->assertOk()->json('results');
        $this->assertStringContainsString('&lt;script&gt;',$s);
        $this->assertStringNotContainsString('<script>',$s);
    }

    public function test_history_is_paged_and_read_only(): void
    {
        for ($i=0; $i<14; $i++) MonitoringLog::account('login',$this->reporter->id);
        $this->actingAs($this->admin)->get(self::PAGE.'?action=login')->assertSee('Next')->assertDontSee('LOGIN-1<',false);
        $this->get(self::PAGE.'?action=login&page=2')->assertSee('Previous')->assertSee('LOGIN-1<',false);
        foreach ([self::PAGE,self::LIVE] as $url) {
            foreach (['POST','PATCH','DELETE'] as $method) $this->json($method,$url)->assertStatus(405);
        }
        $this->assertDatabaseCount('audit_logs',14);
    }

    public function test_reported_exception_is_classified_without_message_trace_or_payload(): void
    {
        report(new \RuntimeException('secret-555 person@example.test'));
        $this->assertDatabaseHas('system_error_logs',['category'=>'application']);
        $this->assertStringNotContainsString('secret-555',DB::table('system_error_logs')->get()->toJson());
        $this->actingAs($this->admin)->get(self::PAGE.'?tab=errors')->assertOk()->assertSee('Application error')
            ->assertSee('E-1')->assertDontSee('secret-555')->assertDontSee('person@example.test');
    }

    public function test_demo_event_cannot_inflate_actual_error_count(): void
    {
        $this->artisan('dmeas:health-check --demo-error')->assertSuccessful();
        $this->assertDatabaseHas('system_error_logs',['category'=>'demo']);
        $this->assertSame(0,app(\App\Services\MonitoringTimeline::class)->health()['errors']);
        $this->actingAs($this->admin)->get(self::PAGE.'?tab=errors&action=demo')->assertSee('Training event')->assertSee('E-1');
        app()->detectEnvironment(fn()=>'production');
        $this->artisan('dmeas:health-check --demo-error')->assertFailed();
        $this->assertDatabaseCount('system_error_logs',1);
    }

    public function test_minute_job_checks_a_real_response_marker_and_deduplicates(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn($e)=>str_contains((string)$e->command,'dmeas:health-check'));
        $this->assertCount(1,$events);
        $this->assertSame('* * * * *',$events->first()->expression);
        config(['app.url'=>'http://monitor.test']);
        Http::fake(['monitor.test/monitoring/pulse'=>Http::response('',204,['X-DMEAS-Pulse'=>'1'])]);
        $this->artisan('dmeas:health-check')->assertSuccessful();
        $this->artisan('dmeas:health-check')->assertSuccessful();
        $this->assertDatabaseCount('system_health_checks',1);
        $this->assertDatabaseHas('system_health_checks',['web_state'=>'online','db_ok'=>1]);
        Http::assertSentCount(2);
        $this->actingAs($this->admin)->get(self::PAGE)->assertOk()->assertSee('1 passed · 0 failed · 59 missing');
        $this->travel(3)->minutes();
        $this->get(self::PAGE)->assertSee('Stale');
    }

    public function test_wrong_endpoint_is_not_online_and_missed_checks_are_not_outages(): void
    {
        config(['app.url'=>'http://monitor.test']);
        Http::fake(['*'=>Http::response('ok',200)]);
        $this->artisan('dmeas:health-check')->assertSuccessful();
        $this->assertDatabaseHas('system_health_checks',['web_state'=>'unexpected']);
        $this->actingAs($this->admin)->get(self::PAGE)->assertSee('0 passed · 1 failed · 59 missing');
    }

    public function test_network_failure_is_separate_from_database_result(): void
    {
        config(['app.url'=>'http://monitor.test']);
        Http::fake(['*'=>Http::failedConnection()]);
        $row = app(HealthSample::class)->take();
        $this->assertSame('unreachable',$row['web_state']);
        $this->assertTrue($row['db_ok']);
        $this->assertNull($row['http_ms']);
    }

    public function test_append_only_guards_block_normal_sqlite_writes(): void
    {
        MonitoringLog::account('login',$this->reporter->id);
        MonitoringLog::demo();
        DB::table('system_health_checks')->insert(['sample_minute'=>1,'recorded_at'=>now(),'web_state'=>'online','db_ok'=>true]);
        foreach (['audit_logs','system_error_logs','system_health_checks'] as $table) {
            foreach (['update','delete'] as $verb) {
                try {
                    if ($verb==='delete') DB::table($table)->delete();
                    else DB::table($table)->update(['recorded_at'=>now()]);
                    $this->fail("Unexpected $verb permission on $table");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('Append-only records',$e->getMessage());
                }
                $this->assertDatabaseCount($table,1);
            }
        }
        $this->artisan('dmeas:health-check --check-access')->assertFailed();
    }

    public function test_database_failure_is_buffered_then_recorded_at_the_original_minute(): void
    {
        Http::fake(['*'=>Http::response('',204,['X-DMEAS-Pulse'=>'1'])]);
        config(['app.url'=>'http://monitor.test']);
        $offline = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$offline) {
            if ($offline && (str_contains($sql,'AS probe') || str_contains($sql,'system_health_checks'))) {
                throw new \PDOException('Simulated outage');
            }
        });
        $service = app(HealthSample::class);
        $row = $service->take();
        $this->assertFalse($row['db_ok']);
        $this->assertSame('Buffered',$service->record($row));
        $offline = false;
        $this->travel(1)->minute();
        $this->assertSame('Saved',$service->record($service->take()));
        $this->assertDatabaseCount('system_health_checks',2);
        $this->assertDatabaseHas('system_health_checks',['sample_minute'=>$row['sample_minute'],'db_ok'=>0]);
        $this->actingAs($this->admin)->get(self::PAGE)->assertSee('1 passed · 1 failed · 58 missing');
    }

    public function test_invalid_login_and_throttling_count_each_failed_submission_once(): void
    {
        $this->post('/login',['email'=>'not-an-email','password'=>'x'])->assertSessionHasErrors();
        for ($i=0; $i<6; $i++) {
            $this->post('/login',['email'=>'nobody@example.test','password'=>'x'])->assertSessionHasErrors();
        }
        $this->assertSame(7, DB::table('audit_logs')->where('action','failed')->count());
    }

    public function test_exports_are_audited_but_polls_do_not_add_rows(): void
    {
        $this->actingAs($this->admin)->get('/analytics/export.csv')->assertOk();
        $this->getJson(self::LIVE)->assertOk();
        $this->getJson(self::LIVE)->assertOk();
        $this->assertDatabaseCount('audit_logs',1);
        $this->assertDatabaseHas('audit_logs',['action'=>'analytics','actor_id'=>$this->admin->id]);
    }

    public function test_audit_and_error_logs_have_independent_filters(): void
    {
        MonitoringLog::demo();
        MonitoringLog::account('failed',null);
        $this->actingAs($this->admin);
        $activity = $this->getJson(self::LIVE.'?action=failed')->assertOk()->json('results');
        $this->assertStringContainsString('FAILED-1',$activity);
        $this->assertStringNotContainsString('Training event',$activity);
        $errors = $this->getJson(self::LIVE.'?tab=errors')->assertOk()->json('results');
        $this->assertStringContainsString('Training event',$errors);
        $this->assertStringNotContainsString('FAILED-1',$errors);
    }
}
