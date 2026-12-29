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
use App\Services\ResponseProgress as Stages;
use Tests\TestCase;

class AnalyticsTest extends TestCase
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
        $this->travelTo(\Carbon\Carbon::parse('2026-12-25 08:00:00','UTC'));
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
    private function alertPoint(User $who): void
    {
        $this->actingAs($who)->post('/alerts/location',[
            'consent'=>'1','latitude'=>'6.032000','longitude'=>'80.216000',
        ])->assertSessionHasNoErrors();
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


    private const PATH = '/analytics';
    private const LIVE = '/analytics/updates';
    private const CSV = '/analytics/export.csv';

    private function summary(string $params=''): array
    {
        return $this->actingAs($this->officer)->get(self::PATH.$params)->assertOk()->viewData('report');
    }

    private function setTime(Incident $report, string $utc): void
    {
        DB::table('incidents')->where('id',$report->id)->update(['reported_at'=>$utc]);
    }

    private function acknowledge(int $id): void
    {
        $this->actingAs($this->responder)->postJson('/responder/assignments/'.$id.'/progress',
            ['progress'=>'Acknowledged'])->assertCreated();
    }


    public function test_all_analytics_endpoints_require_a_session(): void
    {
        foreach ([self::PATH,self::LIVE,self::CSV] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_authorization_is_enforced_for_each_request_including_csv(): void
    {
        foreach ([$this->reporter,$this->member('responder'),$this->member('officer',false),
                  $this->member('admin',true,false)] as $user) {
            foreach ([self::PATH,self::LIVE,self::CSV] as $url) {
                $this->actingAs($user)->getJson($url)->assertForbidden();
            }
        }
        $this->actingAs($this->officer)->get(self::PATH)->assertOk();
        DB::table('users')->where('id',$this->officer->id)->update(['active'=>false]);
        $this->getJson(self::LIVE)->assertForbidden();
        $this->getJson(self::CSV)->assertForbidden();
    }

    public function test_officer_and_admin_receive_the_same_summary_and_private_responses(): void
    {
        foreach ([$this->officer,$this->admin] as $u) {
            $this->actingAs($u)->get(self::PATH)->assertOk()->assertSee('Incident analytics')
                ->assertSee('an-link')->assertSee('Export CSV')->assertSee('Print / PDF')
                ->assertHeader('Cache-Control','no-store, private')->assertViewHas('report',fn($r)=>$r['totals']['pending']===1);
            $this->getJson(self::LIVE)->assertOk()->assertJsonPath('viewer',(string)$u->id)
                ->assertHeader('Cache-Control','no-store, private')->assertSee('Report trend');
            $this->get(self::CSV)->assertOk()->assertDownload('DMEAS-2026-07-01-2026-12-25.csv')
                ->assertHeader('Cache-Control','no-store, private');
        }
    }

    public function test_one_incident_is_counted_once_across_decisions_and_status_events(): void
    {
        $id=$this->start();
        $this->decide($this->reportBy($this->reporter),'Rejected');
        $this->reportBy($this->reporter,'Low',$this->kandy);
        $this->change(Stages::DISPATCHED)->assertCreated();
        $this->change(Stages::CONTROLLED)->assertCreated();
        $r=$this->summary();
        $this->assertSame([3,1,1,1,1,0,1,0,1],array_values($r['totals']));
        $this->assertSame(2,$r['districts']['Galle']['reports']);
        $this->assertSame(1,$r['districts']['Kandy']['pending']);
        $this->assertSame(1,$r['levels']['High']['reports']);
        $this->assertSame(1,$r['levels']['Medium']['rejected']);
        $this->assertSame(3,$r['categories']['Flood']['reports']);
        $this->release($id)->assertRedirect();
        $this->change('Closed')->assertCreated();
        $after=$this->summary();
        $this->assertSame(1,$after['totals']['closed']);
        $this->assertSame(0,$after['totals']['open']);
        $this->assertSame(1,$after['totals']['verified']);
    }

    public function test_two_authorities_and_two_teams_do_not_inflate_totals_or_reset_first_dispatch(): void
    {
        $this->alertPoint($this->reporter);
        $first=$this->start();
        $this->travel(8)->minutes();
        $second=$this->add(['name'=>'Backup authority']);
        $this->refer(DB::table('verifications')->value('id'),$second)->assertCreated();
        $this->actingAs($this->admin)->post(self::TEAMS,['name'=>'Backup team','authority_id'=>$second,
            'active'=>1,'members'=>[$this->member('responder')->id]])->assertSessionHasNoErrors();
        $ref=DB::table('referrals')->where('authority_id',$second)->value('id');
        $this->actingAs($this->officer)->postJson('/officer/referrals/'.$ref.'/assign',[
            'team_id'=>DB::table('response_teams')->max('id'),'version'=>1,'authority_version'=>1,
        ])->assertRedirect();
        $this->travel(10)->minutes();
        $this->release($first)->assertRedirect();
        $r=$this->summary();
        $this->assertSame(1,$r['totals']['reports']);
        $this->assertSame(1,$r['totals']['alerts']);
        $this->assertSame(2,$r['totals']['assignments']);
        $this->assertSame(2,$r['teams']);
        $this->assertSame(1,$r['active']);
        $this->assertEquals(28,$r['occupied']);
        $this->assertEquals(12,$r['times']['dispatch']['minutes']);
        $this->assertSame(1,$r['times']['dispatch']['count']);
    }

    public function test_assignment_acknowledgement_and_closure_use_independent_samples(): void
    {
        $job=$this->start();
        $this->travel(4)->minutes();
        $this->acknowledge($job);
        $this->change(Stages::DISPATCHED)->assertCreated();
        $this->travel(14)->minutes();
        $this->release($job)->assertRedirect();
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->travel(30)->minutes();
        $this->change('Closed')->assertCreated();
        $this->verify($this->reportBy($this->reporter));
        $r=$this->summary();
        $this->assertSame(2,$r['totals']['verified']);
        $this->assertEquals([12,16,60],array_column($r['times'],'minutes'));
        $this->assertSame([1,1,1],array_column($r['times'],'count'));
        $this->assertEquals(18,$r['occupied']);
        $this->assertSame(0,$r['active']);
    }

    public function test_repeated_assignment_is_one_team_and_two_intervals(): void
    {
        $job=$this->start();
        $this->travel(10)->minutes();
        $this->release($job)->assertRedirect();
        $this->travel(25)->minutes();
        $this->assign(3)->assertRedirect();
        $this->travel(5)->minutes();
        $r=$this->summary();
        $this->assertSame(1,$r['teams']);
        $this->assertSame(2,$r['totals']['assignments']);
        $this->assertEquals(15,$r['occupied']);
        $this->assertEquals(12,$r['times']['dispatch']['minutes']);
    }

    public function test_no_response_has_no_mean_and_no_invented_zeros(): void
    {
        $this->verify();
        $r=$this->summary();
        $this->assertSame([null,null,null],array_column($r['times'],'minutes'));
        $this->assertSame([0,0,0],array_column($r['times'],'count'));
        $this->get(self::PATH)->assertSee('No data');
        $this->assertStringContainsString('N/A',$this->get(self::CSV)->streamedContent());
    }

    public function test_sri_lanka_dates_include_both_midnights_correctly(): void
    {
        $this->setTime($this->case,'2026-12-24 18:29:59.999999');
        foreach (['2026-12-24 18:30:00.000000','2026-12-25 18:29:59.999999','2026-12-25 18:30:00.000000'] as $utc) {
            $this->setTime($this->reportBy($this->reporter),$utc);
        }
        $r=$this->summary('?from=2026-12-25&to=2026-12-25');
        $this->assertSame(2,$r['totals']['reports']);
        $this->assertSame(2,$r['series']['2026-12-25']['reports']);
        $this->assertCount(1,$r['series']);
        $this->assertTrue($r['daily']);
    }

    public function test_monthly_series_has_empty_months_and_handles_a_year_boundary(): void
    {
        $this->setTime($this->case,'2026-12-31 18:30:00');
        $r=$this->summary('?from=2026-11-01&to=2027-01-20');
        $this->assertSame([0,0,1],array_column($r['series'],'reports'));
        $this->assertFalse($r['daily']);
    }

    public function test_filters_use_confirmed_severity_then_original_severity(): void
    {
        $this->verify();
        $this->reportBy($this->reporter,'High',$this->kandy);
        $this->category=DB::table('disaster_categories')->insertGetId(['name'=>'Earthquake']);
        $this->reportBy($this->reporter,'High',$this->galle);
        $q='?severity=High&category='.$this->category.'&district='.$this->galle;
        $r=$this->summary($q);
        $this->assertSame(1,$r['totals']['reports']);
        $this->assertSame(['Earthquake'],array_keys($r['categories']));
        $this->assertSame(0,$this->summary('?severity=Medium')['totals']['reports']);
        $this->assertSame(3,$this->summary('?severity=High')['totals']['reports']);
        $this->getJson(self::LIVE.$q)->assertSee('Earthquake')->assertDontSee('Flood');
        $csv=$this->get(self::CSV.$q)->streamedContent();
        $this->assertStringContainsString('Earthquake',$csv);
        $this->assertStringNotContainsString('Flood',$csv);
    }

    public function test_invalid_queries_cannot_broaden_the_report_or_export(): void
    {
        foreach (['?from=2026-02-30','?from=2025-01-01&to=2026-12-31','?to=2026-01-01&from=2026-12-25',
                  '?district=99999','?category[]=12','?severity=Unknown'] as $query) {
            foreach ([self::PATH,self::LIVE,self::CSV] as $url) $this->actingAs($this->admin)->get($url.$query)->assertStatus(422);
        }
    }

    public function test_latest_verification_supersedes_a_previous_decision(): void
    {
        $this->decide($this->case,'Rejected');
        DB::table('verifications')->insert(['incident_id'=>$this->case->id,'officer_id'=>$this->officer->id,
            'revision'=>2,'decision'=>'Verified','confirmed_severity'=>'Critical','radius_m'=>800,'decided_at'=>now('UTC')]);
        $t=$this->summary()['totals'];
        $this->assertSame(1,$t['reports']);
        $this->assertSame(1,$t['verified']);
        $this->assertSame(0,$t['rejected']);
    }

    public function test_empty_period_is_explicit_in_each_view(): void
    {
        $q='?from=2026-01-01&to=2026-01-02';
        $this->assertSame(0,$this->summary($q)['totals']['reports']);
        $this->get(self::PATH.$q)->assertSee('No reports match');
        $this->getJson(self::LIVE.$q)->assertSee('No reports match');
        $this->assertStringContainsString('Summary,All,0,0,0,0,0,0,0,0,0',$this->get(self::CSV.$q)->streamedContent());
    }

    public function test_live_report_changes_after_review_without_exposing_identifiers(): void
    {
        $this->actingAs($this->officer);
        $a=$this->getJson(self::LIVE)->assertOk()->json('html');
        $this->start();
        $b=$this->actingAs($this->officer)->getJson(self::LIVE)->assertOk()->json('html');
        $this->assertNotSame($a,$b);
        $csv=$this->get(self::CSV)->streamedContent();
        foreach ([$this->case->reference,$this->case->title,'6.032','80.216',$this->reporter->name,
                  $this->reporter->email,$this->responder->name,'Internal only','Coastal Rescue 01'] as $private) {
            $this->assertStringNotContainsString($private,$b);
            $this->assertStringNotContainsString($private,$csv);
        }
    }

    public function test_filter_names_are_escaped_for_html_and_spreadsheets(): void
    {
        DB::table('districts')->where('id',$this->galle)->update(['name'=>'=1+1']);
        DB::table('disaster_categories')->where('id',$this->category)->update(['name'=>'<b>Example</b>']);
        $this->actingAs($this->admin)->get(self::PATH)->assertSee('&lt;b&gt;Example&lt;/b&gt;',false)
            ->assertDontSee('<b>Example</b>',false);
        $csv=$this->get(self::CSV)->streamedContent();
        $this->assertStringContainsString("'=1+1",$csv);
        $this->assertStringNotContainsString('District,=1+1',$csv);
    }
}
