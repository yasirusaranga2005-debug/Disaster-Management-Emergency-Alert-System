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
use App\Services\ResponseProgress as Stages;
use Illuminate\Database\QueryException;

class IncidentHistoryTest extends TestCase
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
        $this->travelTo(\Carbon\Carbon::parse('2026-12-26 08:00:00','UTC'));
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

    private function version(): int
    {
        return (int) DB::table('response_versions')->where('incident_id',$this->case->id)->value('version');
    }

    private function change(string $status, ?User $as = null, ?int $version = null, ?int $sequence = null)
    {
        $v = DB::table('verifications')->where('incident_id',$this->case->id)->orderBy('revision')->value('id');
        return $this->actingAs($as ?? $this->officer)->postJson('/officer/verifications/'.$v.'/situation',[
            'status'=>$status, 'version'=>$version ?? $this->version(),
            'sequence'=>$sequence ?? DB::table('status_events')->where('incident_id',$this->case->id)->max('sequence_no'),
        ]);
    }

    private const LIST = '/officer/history';

    private function url(): string
    {
        return self::LIST.'/'.$this->case->reference;
    }

    private function data(array $changes=[]): array
    {
        return $changes + ['field'=>'landmark','version'=>0,'revision'=>1,'key'=>(string)Str::uuid(),
            'value'=>'Station north entrance','reason'=>'Confirmed against the site record.'];
    }

    private function save(array $changes=[])
    {
        return $this->postJson($this->url().'/corrections',$this->data($changes));
    }

    private function closeReport(): void
    {
        $job = $this->start();
        $this->change(Stages::DISPATCHED)->assertCreated();
        $this->release($job)->assertRedirect();
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->change('Closed')->assertCreated();
    }

    public function test_original_and_decision_are_preserved_on_a_closed_report(): void
    {
        $this->closeReport();
        $before = [];
        foreach (['incidents','incident_media','verifications','status_events','verified_zones','referrals',
            'assignments','assignment_releases','response_versions','local_alerts'] as $table) {
            $before[$table] = DB::table($table)->get()->toJson();
        }
        $this->save()->assertCreated()->assertJsonPath('version',1);
        $this->get(self::LIST.'?box=closed')->assertOk()->assertSee($this->case->reference)->assertSee('1 correction');
        $this->get($this->url())->assertOk()->assertSee('Original report')->assertSee('Station north entrance')
            ->assertSee('Closed')->assertSee('Confirmed against the site record.')->assertSee('Test Officer')
            ->assertSee('26 Dec 2026, 13:30:00')->assertSee('Not supplied')->assertDontSee($this->reporter->email);
        foreach ($before as $table=>$state) {
            $this->assertSame($state,DB::table($table)->get()->toJson(),$table);
        }
    }

    public function test_guest_cannot_browse_poll_or_submit(): void
    {
        $this->getJson(self::LIST)->assertUnauthorized();
        $this->getJson($this->url())->assertUnauthorized();
        $this->save()->assertUnauthorized();
    }

    public function test_active_verified_officers_only(): void
    {
        $this->verify();
        foreach ([$this->admin,$this->reporter,$this->member('responder'),
            $this->member('officer',false),$this->member('officer',true,false)] as $user) {
            $this->actingAs($user)->getJson(self::LIST)->assertForbidden();
            $this->getJson($this->url())->assertForbidden();
            $this->save()->assertForbidden();
        }
        $this->assertDatabaseCount('incident_corrections',0);
    }

    public function test_other_officers_cannot_discover_or_correct_the_report(): void
    {
        $this->verify();
        $this->actingAs($this->member('officer'))->get(self::LIST)->assertOk()->assertDontSee($this->case->reference);
        $this->get($this->url())->assertNotFound();
        $this->getJson($this->url())->assertNotFound();
        $this->save()->assertNotFound();
    }

    public function test_pending_and_own_submissions_are_excluded(): void
    {
        $this->actingAs($this->officer)->get($this->url())->assertNotFound();
        $this->save()->assertNotFound();
        $this->case = $this->reportBy($this->officer);
        $this->decide($this->case,'Verified',$this->member('officer'));
        $this->actingAs($this->officer)->get(self::LIST)->assertDontSee($this->case->reference);
        $this->save()->assertNotFound();
    }

    public function test_rejected_record_can_be_annotated_but_never_reverified_by_this_route(): void
    {
        $this->decide($this->case,'Rejected');
        $this->save()->assertCreated();
        $this->get(self::LIST.'?box=rejected')->assertSee($this->case->reference);
        $this->get(self::LIST.'?box=open')->assertDontSee($this->case->reference);
        $this->assertDatabaseHas('verifications',['decision'=>'Rejected','revision'=>1]);
        $this->assertDatabaseCount('verified_zones',0);
        $this->assertDatabaseCount('referrals',0);
    }

    public function test_second_revision_shows_before_after_and_may_restore_original_text(): void
    {
        $this->verify();
        $this->save(['field'=>'title','value'=>'Updated wording'])->assertCreated();
        $this->save(['version'=>1])->assertCreated();
        $this->save(['version'=>2,'field'=>'title','value'=>$this->case->title])->assertCreated();
        $rows = app(\App\Services\IncidentHistory::class)->detail($this->officer->id,$this->case->reference,1);
        $this->assertSame($this->case->title,$rows['current']['title']);
        $this->assertSame('Station north entrance',$rows['current']['landmark']);
        $this->assertSame('Updated wording',$rows['history']->first()->previous);
        $this->assertSame([3,2,1],$rows['history']->pluck('sequence_no')->all());
        $this->get($this->url())->assertSee('Updated wording')->assertSee('Correction history (3)');
    }

    public function test_duplicate_retry_is_idempotent_and_mismatched_key_is_rejected(): void
    {
        $this->verify();
        $first = $this->data();
        $this->save($first)->assertCreated();
        $this->save($first)->assertOk()->assertJsonPath('created',false);
        $this->save(['value'=>'Different value']+$first)->assertConflict();
        $this->save(['reason'=>'Another reason']+$first)->assertConflict();
        $this->assertDatabaseCount('incident_corrections',1);
    }

    public function test_stale_draft_and_tampered_review_revision_are_rejected(): void
    {
        $this->verify();
        $this->save(['revision'=>2])->assertConflict();
        $this->save()->assertCreated();
        $this->save(['field'=>'description','value'=>'Stale draft'])->assertConflict();
        $this->save(['version'=>1,'field'=>'description','value'=>'Fresh draft'])->assertCreated();
    }

    public function test_inactive_reporter_does_not_remove_original_or_history(): void
    {
        $this->verify();
        $this->save()->assertCreated();
        DB::table('users')->where('id',$this->reporter->id)->update(['active'=>false]);
        $this->get($this->url())->assertOk()->assertSee($this->case->title)->assertSee('Station north entrance');
        $this->get(self::LIST)->assertSee($this->case->reference);
    }

    public function test_reviewer_deactivation_revokes_open_sessions_but_preserves_history(): void
    {
        $this->verify();
        $this->save()->assertCreated();
        DB::table('users')->where('id',$this->officer->id)->update(['active'=>false]);
        $this->getJson($this->url())->assertForbidden();
        $this->save(['version'=>1,'value'=>'Should fail'])->assertForbidden();
        $this->assertDatabaseCount('incident_corrections',1);
        $this->actingAs($this->admin)->get('/admin/monitoring?action=correction')->assertOk()
            ->assertSee('Test Officer')->assertSee($this->case->reference);
        $this->actingAs($this->reporter)->get('/my-reports')->assertOk()->assertSee($this->case->title)
            ->assertDontSee('Station north entrance');
    }

    public function test_admin_audit_has_one_entry_and_no_reason_or_corrected_wording(): void
    {
        $this->verify();
        $payload = $this->data();
        $this->save($payload)->assertCreated();
        $this->save($payload)->assertOk();
        $r = $this->actingAs($this->admin)->get('/admin/monitoring?action=correction&q='.$this->case->reference)
            ->assertOk()->assertSee('Correction appended')->assertSee('Test Officer')
            ->assertDontSee($payload['reason'])->assertDontSee($payload['value'])->assertDontSee($this->case->title);
        $this->assertSame(1,substr_count($r->getContent(),'CORRECTION-'));
        $this->get('/admin/monitoring')->assertSee('CORRECTION-');
    }

    public function test_historical_record_routes_offer_no_edit_or_delete_to_any_role(): void
    {
        $this->verify();
        $this->save()->assertCreated();
        foreach ([$this->officer,$this->reporter,$this->member('responder'),$this->admin] as $user) {
            $this->actingAs($user);
            foreach ([$this->url(),$this->url().'/corrections', '/officer/reviews/'.$this->case->reference] as $url) {
                foreach (['PUT','PATCH','DELETE'] as $verb) $this->json($verb,$url)->assertStatus(405);
            }
        }
        $this->assertDatabaseCount('incident_corrections',1);
    }

    public function test_sqlite_guards_deny_modifications_and_filled_rollback(): void
    {
        $this->verify();
        $this->save()->assertCreated();
        foreach (['update','delete'] as $op) {
            try {
                if ($op==='update') DB::table('incident_corrections')->update(['reason'=>'edited']);
                else DB::table('incident_corrections')->delete();
                $this->fail('Write was allowed.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('Append-only corrections',$e->getMessage());
            }
        }
        $this->artisan('dmeas:history-access')->assertFailed();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Rollback stopped');
        (require database_path('migrations/2026_12_26_000028_create_incident_corrections_table.php'))->down();
    }

    public function test_rejects_invalid_data_and_disallows_operational_fields(): void
    {
        $this->verify();
        foreach ([
            ['field'=>'radius_m'], ['field'=>'decision'], ['field'=>'status'], ['field'=>'latitude'],
            ['field'=>'severity'], ['field'=>'category_id'], ['field'=>'district_id'], ['field'=>['title']],
            ['reason'=>'  '], ['value'=>"\u{200B}"], ['reason'=>str_repeat('X',1001)], ['key'=>'bad'],
            ['version'=>-1], ['revision'=>'1'], ['field'=>'title','value'=>str_repeat('a',151)],
            ['value'=>str_repeat('a',256)], ['value'=>"Bad\nlandmark"], ['officer_id'=>$this->admin->id],
            ['field'=>'description','value'=>str_repeat('x',10001)], ['recorded_at'=>'2027-01-01'],
        ] as $bad) $this->save($bad)->assertStatus(422);
        $this->assertDatabaseCount('incident_corrections',0);
    }

    public function test_plain_form_posts_are_rejected(): void
    {
        $this->verify();
        $this->post($this->url().'/corrections',$this->data())->assertStatus(415);
        $this->assertDatabaseCount('incident_corrections',0);
    }

    public function test_unchanged_original_or_latest_value_is_rejected(): void
    {
        $this->verify();
        $this->save(['field'=>'title','value'=>'   '.$this->case->title])->assertUnprocessable();
        $this->save()->assertCreated();
        $this->save(['version'=>1])->assertUnprocessable();
        $this->assertDatabaseCount('incident_corrections',1);
    }

    public function test_unicode_multiline_values_and_html_escaping(): void
    {
        $this->verify();
        $this->save(['field'=>'description','value'=>"මාතර\r\n<script>evil()</script>",'reason'=>'<img src=x>'])->assertCreated();
        $this->assertDatabaseHas('incident_corrections',['corrected_value'=>"මාතර\n<script>evil()</script>"]);
        $this->get($this->url())->assertSee('මාතර')->assertSee('&lt;script&gt;',false)
            ->assertDontSee('<script>evil()',false)->assertDontSee('<img src=x>',false);
        $json = $this->getJson($this->url())->assertOk()->json('html');
        $this->assertStringContainsString('&lt;img src=x&gt;',$json);
        $this->assertStringNotContainsString('<script>evil()', $json);
    }

    public function test_search_current_and_original_title_by_district_and_literal_wildcards(): void
    {
        $this->verify();
        $this->save(['field'=>'title','value'=>'North entrance closed'])->assertCreated();
        foreach (['North','Water','Galle','Flood',$this->case->reference] as $q) {
            $this->get(self::LIST.'?q='.urlencode($q).'&box=corrected')->assertOk()->assertSee('North entrance closed')
                ->assertSee($this->case->title);
        }
        foreach (['%25','_','%21'] as $q) $this->get(self::LIST.'?q='.$q)->assertSee('No matching reports');
        $this->get(self::LIST.'?box=closed')->assertDontSee($this->case->reference);
    }

    public function test_pagination_across_fields_preserves_before_values(): void
    {
        $this->verify();
        for ($n=0;$n<8;$n++) $this->save(['version'=>$n,'value'=>'Location '.($n+1)])->assertCreated();
        $this->get($this->url())->assertSee('Page 1 of 2')->assertSee('Location 2');
        $this->get($this->url().'?part=2')->assertSee('Page 2 of 2')->assertSee('Location 1');
        $this->get($this->url().'?part=9')->assertSee('Page 2 of 2');
    }

    public function test_live_read_is_private_and_detects_a_new_version(): void
    {
        $this->verify();
        $response = $this->getJson($this->url())->assertOk()->assertJsonPath('viewer',(string)$this->officer->id);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $headers=['X-History-Version'=>$response->json('stamp')];
        $this->getJson($this->url(),$headers)->assertJsonMissingPath('html');
        $this->save()->assertCreated();
        $this->getJson($this->url(),$headers)->assertJsonPath('version',1)
            ->assertJsonPath('current.landmark','Station north entrance');
        $list=$this->getJson(self::LIST.'?box=corrected')->assertOk()->json('html');
        $this->assertStringContainsString('1 correction',$list);
        $this->assertStringNotContainsString('Station north entrance',$list);
    }

    public function test_later_decision_revokes_the_previous_reviewers_open_page(): void
    {
        $this->verify();
        $this->save()->assertCreated();
        $next = $this->member('officer');
        DB::table('verifications')->insert(['incident_id'=>$this->case->id,'officer_id'=>$next->id,'revision'=>2,
            'decision'=>'Verified','confirmed_severity'=>'High','radius_m'=>500,'decided_at'=>now('UTC')]);
        $this->getJson($this->url())->assertNotFound();
        $this->save(['version'=>1])->assertNotFound();
        $this->actingAs($next)->get($this->url())->assertOk()->assertSee('Station north entrance');
        $this->save(['revision'=>1,'version'=>1,'value'=>'Fresh value'])->assertConflict();
        $this->save(['revision'=>2,'version'=>1,'value'=>'Fresh value'])->assertCreated();
    }

    public function test_invalid_search_and_reference_are_not_accepted(): void
    {
        $this->verify();
        foreach (['q[]=x','q='.str_repeat('g',151),'page=0','box=unknown','part=-2'] as $q) {
            $this->getJson(self::LIST.'?'.$q)->assertStatus(422);
        }
        $this->getJson(self::LIST.'/bogus')->assertNotFound();
        $this->getJson(self::LIST.'/DMEAS-'.str_repeat('Z',26))->assertNotFound();
        $this->getJson($this->url().'?part[]=2')->assertStatus(422);
    }

    public function test_officer_menu_and_evidence_use_the_existing_authorised_route(): void
    {
        $this->verify();
        DB::table('incident_media')->insert(['incident_id'=>$this->case->id, 'storage_key'=>'private-key',
            'mime_type'=>'image/jpeg','sha256'=>str_repeat('0',64),'created_at'=>now('UTC')]);
        $file = DB::table('incident_media')->value('id');
        $this->get($this->url())->assertSee('Incident history')->assertSee('Photo 1')
            ->assertSee('/evidence/'.$file.'?revision=1',false)->assertDontSee('private-key');
        $this->actingAs($this->admin)->get('/dashboard/admin')->assertDontSee('id="ih-link"',false);
        $this->actingAs($this->reporter)->get('/dashboard/civilian')->assertDontSee('id="ih-link"',false);
    }
}
