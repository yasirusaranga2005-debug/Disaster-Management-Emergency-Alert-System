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

class OfficerIncidentListTest extends TestCase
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

    private function step(int $job, string $progress, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->responder)
            ->postJson('/responder/assignments/'.$job.'/progress',['progress'=>$progress]);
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


    private function routeAnother(string $title): Incident
    {
        $next = $this->reportBy($this->reporter);
        DB::table('incidents')->where('id', $next->id)->update(['title' => $title]);
        $this->assertDatabaseHas('referrals', [
            'verification_id' => $this->verify($next), 'authority_id' => $this->agency,
        ]);
        return $next;
    }

    public function test_open_incidents_come_first_and_closed_records_remain_searchable(): void
    {
        $this->prepareJob();
        $next = $this->routeAnother('Old assignment');
        $open = $this->case;
        $this->case = $next;
        foreach (['Under Investigation', Stages::CONTROLLED, 'Closed'] as $status) {
            $this->change($status)->assertCreated();
        }
        foreach ([self::BOARD,self::ROUTING] as $url) {
            $this->get($url)->assertOk()->assertSeeInOrder([$open->reference, $next->reference])
                ->assertSee('Closed incidents')->assertSee('View history');
            $this->get($url.'?scope=closed')->assertOk()->assertSee($next->reference)
                ->assertDontSee($open->reference)->assertDontSee('Assign team')->assertDontSee('Record referral');
            $this->get($url.'?scope=open')->assertOk()->assertSee($open->reference)->assertDontSee($next->reference);
        }
    }

    public function test_multiple_authorities_share_a_card_and_one_incident_timeline(): void
    {
        $this->prepareJob();
        $second = $this->add(['name'=>'Demo Second Unit']);
        $this->refer(DB::table('verifications')->value('id'),$second)->assertCreated();
        $r = $this->get(self::BOARD)->assertOk()->assertSee('2 authorities')
            ->assertSee('Demo Second Unit')->assertSee('Demo Galle Rescue');
        $this->assertSame(1,substr_count($r->getContent(),'id="ir-incident-'));
        $this->assertSame(1,substr_count($r->getContent(),'id="trail-'));
        $this->assertSame(1,substr_count($r->getContent(),'data-situation="Under Investigation"'));
        $this->get(self::ROUTING)->assertSee('2 recorded referrals');
    }

    public function test_team_work_complete_is_still_open_and_release_preserves_progress(): void
    {
        $job = $this->start();
        foreach (Stages::STEPS as $step) {
            $this->step($job,$step)->assertCreated();
        }
        $this->actingAs($this->officer)->get(self::BOARD.'?scope=open')
            ->assertSee('Work complete')->assertSee('Release team')->assertDontSee('View history');
        $this->release($job)->assertRedirect();
        $this->get(self::BOARD.'?scope=open')->assertSee('Released teams')
            ->assertSee('Work complete')->assertDontSee('Release team');
        $this->get(self::BOARD.'?scope=closed')->assertDontSee($this->case->reference);
    }

    public function test_search_is_officer_scoped_and_handles_literal_query_characters(): void
    {
        $this->prepareJob();
        $second = $this->routeAnother('Flood 5%_! <demo>');
        foreach ([self::BOARD,self::ROUTING] as $url) {
            $this->actingAs($this->officer);
            foreach (['5%_!', $second->reference] as $text) {
                $this->get($url.'?q='.rawurlencode($text))->assertOk()->assertSee($second->reference)
                    ->assertSee('Flood 5%_! <demo>')->assertDontSee('<demo>',false)->assertDontSee($this->case->reference);
            }
            $this->get($url.'?q=Galle')->assertSee($second->reference);
            $this->get($url.'?q=Flood')->assertSee($this->case->reference);
            $this->actingAs($this->member('officer'))->get($url.'?q='.$second->reference)
                ->assertDontSee('Flood 5%_!')->assertDontSee('id="ir-incident-',false);
            $this->actingAs($this->reporter)->get($url)->assertForbidden();
        }
    }

    public function test_search_and_tabs_work_across_pages_and_polling_fragments(): void
    {
        $this->prepareJob();
        for ($i=0; $i<8; $i++) {
            $this->routeAnother('Another case '.$i);
        }
        foreach ([self::BOARD,self::ROUTING] as $url) {
            $this->get($url.'?q=Galle&scope=open')->assertOk()->assertSee('Page 1 of 2')
                ->assertSee('scope=open')->assertSee('q=Galle')->assertDontSee($this->case->reference);
            $this->get($url.'?q=Galle&scope=open&page=2')->assertSee($this->case->reference);
            $this->get($url.'?q=Water&scope=open',['X-DMEAS-Panel'=>'list'])->assertOk()
                ->assertSee($this->case->reference)->assertSee('id="ar-content"',false)
                ->assertDontSee('id="ir-query"',false)->assertDontSee('Another case');
        }
    }

    public function test_invalid_filters_and_large_queries_are_rejected(): void
    {
        $this->actingAs($this->officer);
        foreach ([self::BOARD,self::ROUTING] as $url) {
            $this->getJson($url.'?scope=unknown')->assertUnprocessable();
            $this->getJson($url.'?q='.str_repeat('A',151))->assertUnprocessable();
            $this->getJson($url.'?page=0')->assertUnprocessable();
        }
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
