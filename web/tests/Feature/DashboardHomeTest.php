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

use Illuminate\Support\Facades\Auth;

final class DashboardHomeTest extends TestCase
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
        if (!app()->environment('testing') || config('database.default')!=='sqlite'
            || config('database.connections.sqlite.database')!==':memory:' || config('database.connections.sqlite.url')
            || config('mail.default')!=='array' || config('cache.default')!=='array' || config('session.driver')!=='array') {
            throw new \RuntimeException('Use phpunit.reporting.xml with in-memory SQLite and array mail, cache and session.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmeas_live.enabled'=>false]);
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

    private const TOKEN = 'test-form-token';
    private function enter(User $user): void
    {
        $this->actingAs($user,'web')->withSession([
            '_token'=>self::TOKEN,
            'password_hash_web'=>Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()),
        ]);
    }

    private const SUMMARY = '/live/summary?overview=1';

    public function test_each_role_gets_one_emergency_panel_and_its_own_shortcuts(): void
    {
        foreach ([[$this->reporter,'Find resources'],[$this->officer,'Team assignments'],
                  [$this->admin,'Manage authorities'],[$this->member('responder'),'My assignments']] as [$user,$label]) {
            $this->enter($user);
            $role=$user->role->code;
            $page=$this->get('/dashboard/'.$role)->assertOk()->assertSee($label)
                ->assertSee('data-home-role="'.$role.'"',false)->assertSee('More numbers')
                ->assertSee('dmeas-overview.js')->assertSee('dmeas-overview.css');
            $html=$page->getContent();
            foreach (['dv-home','dv-emergency-title','dv-metrics','live-summary','dmeas-live'] as $id) {
                $this->assertSame(1,substr_count($html,'id="'.$id.'"'));
            }
            $this->assertSame(25,substr_count($html,'data-region="'));
            $this->assertSame(7,substr_count($html,'href="tel:'));
            foreach (['119','1990','110','117','105','106','109'] as $number) {
                $this->assertSame(1,substr_count($html,'data-number="'.$number.'"'));
                $this->assertMatchesRegularExpression('~<dialog id="dv-confirm-'.$number.'"[^>]*>.*?data-dismiss autofocus>Cancel</button>\s*<a href="tel:'.$number.'"~s',$html);
            }
        }
    }

    public function test_emergency_numbers_are_visible_before_email_verification_without_live_data(): void
    {
        $this->enter($this->member('civilian',true,false));
        $this->get('/dashboard/civilian')->assertOk()->assertSee('data-number="1990"',false)
            ->assertSee('Send verification email')->assertDontSee('id="dv-panels"',false)
            ->assertDontSee('id="live-summary"',false)->assertDontSee('id="dmeas-live"',false);
        $this->getJson(self::SUMMARY)->assertForbidden();
    }

    public function test_guest_and_disabled_accounts_cannot_fetch_the_overview(): void
    {
        $this->getJson(self::SUMMARY)->assertUnauthorized();
        $this->enter($this->member('officer',false));
        $this->getJson(self::SUMMARY)->assertForbidden();
    }

    public function test_overview_is_not_injected_into_subpages(): void
    {
        $this->enter($this->admin);
        foreach (['staff','invite'] as $panel) {
            $this->get('/dashboard/admin?panel='.$panel)->assertOk()->assertDontSee('id="dv-home"',false);
        }
        $this->enter($this->reporter);
        $this->get('/messages')->assertOk()->assertDontSee('dmeas-overview.js');
    }

    public function test_counts_only_summary_is_unchanged(): void
    {
        $this->enter($this->reporter);
        $summary=$this->getJson('/live/summary')->assertOk()->json();
        $this->assertSame(['viewer','counts'],array_keys($summary));
        $this->assertSame([0,1,0],$summary['counts']);
        $this->getJson(self::SUMMARY)->assertJsonPath('viewer',$summary['viewer'])
            ->assertJsonPath('counts',$summary['counts'])->assertHeader('Cache-Control','no-store, private');
    }

    public function test_pending_and_rejected_incidents_never_enter_the_shared_overview(): void
    {
        $this->decide($this->reportBy($this->reporter),'Rejected');
        $this->enter($this->reporter);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('overview',['districts'=>[],'recent'=>[]]);
    }

    public function test_verified_events_share_only_district_counts_and_public_status_fields(): void
    {
        $this->verify();
        foreach ([$this->reporter,$this->admin,$this->officer,$this->member('responder')] as $user) {
            $this->enter($user);
            $result=$this->getJson(self::SUMMARY)->assertOk()->json('overview');
            $this->assertSame(['districts','recent'],array_keys($result));
            $this->assertSame([['district'=>'Galle','severity'=>'High','total'=>1]],$result['districts']);
            $this->assertCount(1,$result['recent']);
            $row=$result['recent'][0];
            $this->assertSame(['district','category','severity','reference','status','updated'],array_keys($row));
            $this->assertSame('High',$row['severity']);
            $this->assertSame('Flood',$row['category']);
            $this->assertSame($this->case->reference,$row['reference']);
            $this->assertSame('25 Dec 2026, 13:30',$row['updated']);
        }
    }

    public function test_all_district_counts_are_included_but_only_the_latest_four_cases_are_listed(): void
    {
        $this->verify();
        for ($i=0;$i<5;$i++) {
            $last=$this->reportBy($this->reporter,'Medium',$this->kandy);
            $this->verify($last);
        }
        $this->enter($this->admin);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonCount(4,'overview.recent')
            ->assertJsonPath('overview.districts.0.total',1)
            ->assertJsonPath('overview.districts.1.total',5)
            ->assertJsonPath('overview.recent.0.reference',$last->reference)
            ->assertDontSee($this->case->reference);
    }

    public function test_closure_removes_the_incident_from_counts_and_timeline(): void
    {
        $this->add();
        $this->verify();
        $this->change('Under Investigation')->assertCreated();
        $this->enter($this->officer);
        $this->getJson(self::SUMMARY)->assertJsonPath('overview.recent.0.status','Under Investigation');
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->change('Closed')->assertCreated();
        $this->enter($this->officer);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('overview',['districts'=>[],'recent'=>[]]);
    }
}
