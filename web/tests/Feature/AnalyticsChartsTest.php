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

final class AnalyticsChartsTest extends TestCase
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


    public function test_team_coverage_is_counted_once_for_two_authorities_and_two_teams_do_not_inflate_totals_or_reset_first_dispatch(): void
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
        $this->assertSame(1,$r['work']['with_team']);
        $this->assertSame(0,$r['work']['released_only']);
        $this->assertSame(1,array_sum($r['stages']));
        $this->assertSame(1,$r['active']);
        $this->assertEquals(28,$r['occupied']);
        $this->assertEquals(12,$r['times']['dispatch']['minutes']);
        $this->assertSame(1,$r['times']['dispatch']['count']);
    }

    public function test_both_existing_roles_get_the_local_library_and_five_aggregate_charts(): void
    {
        foreach ([$this->admin,$this->officer] as $user) {
            $html=$this->actingAs($user)->get(self::PATH)->assertOk()->getContent();
            $this->assertStringContainsString('chart.umd-4.5.1.min.js',$html);
            $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/chart.js',$html);
            $this->assertSame(5,substr_count($html,'<canvas '));
            $this->assertSame(4,substr_count($html,'<details id="ac-table-'));
            $this->assertStringContainsString('Team coverage',$html);
            $live=$this->getJson(self::LIVE)->assertOk()->json('html');
            $this->assertSame(5,substr_count($live,'<canvas '));
            $this->assertStringNotContainsString($this->case->reference,$live);
            $this->assertStringNotContainsString('Water across the main road',$live);
        }
    }

    public function test_waiting_threshold_is_inclusive_and_filtered_by_district(): void
    {
        $this->setTime($this->case,'2026-12-24 08:00:00');
        $other=$this->reportBy($this->reporter,'Low',$this->kandy);
        $this->setTime($other,'2026-12-24 08:00:01');
        $this->assertSame(1,$this->summary()['work']['waiting_day']);
        $this->assertSame(0,$this->summary('?district='.$this->kandy)['work']['waiting_day']);
        $this->verify();
        $this->assertSame(0,$this->summary()['work']['waiting_day']);
    }

    public function test_released_only_is_distinct_from_no_prior_assignment_and_closure(): void
    {
        $id=$this->start();
        $this->verify($this->reportBy($this->reporter));
        $report=$this->summary();
        $this->assertSame([0,2,1,0,1],array_values($report['work']));
        $this->assertSame(2,array_sum($report['stages']));
        $this->assertSame(2,$report['stages']['Verified']);
        $this->change('Under Investigation')->assertCreated();
        $this->release($id)->assertRedirect();
        $report=$this->summary();
        $this->assertSame(1,$report['stages']['Under Investigation']);
        $this->assertSame([0,2,0,1,1],array_values($report['work']));
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->change('Closed')->assertCreated();
        $report=$this->summary();
        $this->assertSame([0,1,0,0,1],array_values($report['work']));
        $this->assertSame(1,array_sum($report['stages']));
        $this->assertSame(1,$report['totals']['closed']);
    }

    public function test_all_reports_can_be_pending_without_inventing_a_closure_or_coverage_rate(): void
    {
        $this->actingAs($this->admin);
        $text=$this->get(self::CSV)->assertOk()->streamedContent();
        $this->assertStringContainsString('"Closure rate",N/A,',$text);
        $this->assertStringContainsString('"Active team coverage",N/A,',$text);
        $this->assertStringContainsString('"Verified share",0,',$text);
        $this->assertStringContainsString('"Pending for at least 24 hours",0',$text);
        $this->assertStringContainsString('"Open incident stage",Incidents',$text);
    }

    public function test_open_coverage_and_closure_in_export_use_different_denominators(): void
    {
        $this->start();
        $this->verify($this->reportBy($this->reporter));
        $this->reportBy($this->reporter);
        $this->actingAs($this->admin);
        $csv=$this->get(self::CSV)->assertOk()->streamedContent();
        $this->assertStringContainsString('"Verified share",66.7,',$csv);
        $this->assertStringContainsString('"Closure rate",0,',$csv);
        $this->assertStringContainsString('"Active team coverage",50,',$csv);
        $this->assertStringContainsString('"Open with a team assigned",1',$csv);
        $this->assertStringContainsString('"Open with no assignment history",1',$csv);
    }

    public function test_empty_results_have_no_charts_or_zero_percentages(): void
    {
        $q='?from=2026-01-01&to=2026-01-01';
        $this->actingAs($this->admin)->get(self::PATH.$q)->assertOk()->assertDontSee('<canvas',false);
        $this->assertStringNotContainsString('data-plot=',$this->getJson(self::LIVE.$q)->json('html'));
        $this->assertStringContainsString('"Verified share",N/A,',$this->get(self::CSV.$q)->streamedContent());
    }

    public function test_badge_content_is_escaped_before_becoming_chart_data(): void
    {
        $label='"><img src=x onerror=alert(1)>';
        DB::table('disaster_categories')->where('id',$this->category)->update(['name'=>$label]);
        $html=$this->actingAs($this->admin)->getJson(self::LIVE)->assertOk()->json('html');
        $this->assertStringNotContainsString('<img src=x',$html);
        $this->assertSame(1,preg_match('/data-plot="types" data-values="([^"]+)"/',$html,$m));
        $rows=json_decode(html_entity_decode($m[1],ENT_QUOTES,'UTF-8'),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame($label,$rows[0]['label']);
        $this->assertSame(1,$rows[0]['reports']);
    }

    public function test_latest_stage_and_effective_severity_are_filtered_together(): void
    {
        $this->prepareJob();
        $this->change('Under Investigation')->assertCreated();
        $this->decide($this->reportBy($this->reporter,'Critical'),'Rejected');
        $report=$this->summary('?severity=High');
        $this->assertSame(1,$report['work']['priority_open']);
        $this->assertSame(1,$report['stages']['Under Investigation']);
        $this->assertSame(0,$report['stages']['Verified']);
        $report=$this->summary('?severity=Critical');
        $this->assertSame(0,$report['work']['priority_open']);
        $this->assertSame(0,array_sum($report['stages']));
    }
}
