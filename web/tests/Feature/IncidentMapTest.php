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
use App\Services\LocalAlerts;
use Tests\TestCase;

class IncidentMapTest extends TestCase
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
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use only the in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['incident_map.exact_demo'=>false]);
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

    private const MAP = '/incident-map';
    private const FEED = '/incident-map/updates';

    public function test_route_names_and_controller_are_registered(): void
    {
        $this->assertSame(self::MAP, route('routing.map', [], false));
        $this->assertSame(self::FEED, route('routing.map.updates', [], false));
        foreach (['routing.map' => 'index', 'routing.map.updates' => 'updates'] as $name => $method) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertSame(\App\Http\Controllers\IncidentMapController::class.'@'.$method, $route->getActionName());
            $this->assertTrue(method_exists($route->getControllerClass(), $method));
            $this->assertContains('auth.session', $route->gatherMiddleware());
        }
    }

    public function test_guests_cannot_open_map_or_snapshot(): void
    {
        $this->get(self::MAP)->assertRedirect(route('login'));
        $this->getJson(self::FEED)->assertUnauthorized();
    }

    public function test_inactive_and_unverified_users_are_denied_on_both_endpoints(): void
    {
        foreach (['admin', 'civilian', 'responder', 'officer'] as $role) {
            foreach ([$this->member($role, false), $this->member($role, true, false)] as $user) {
                $this->actingAs($user)->get(self::MAP)->assertForbidden();
                $this->getJson(self::FEED)->assertForbidden();
            }
        }
    }

    public function test_four_verified_roles_have_the_shared_layer_and_their_normal_links(): void
    {
        $this->submit()->assertCreated();
        foreach ([$this->reporter, $this->officer, $this->member('responder'), $this->admin] as $user) {
            $page = $this->actingAs($user)->get(self::MAP)->assertOk()
                ->assertSee(route('routing.map'))
                ->assertSee('dmeas-map.js')->assertSee('dmeas-map.css')->assertSee('Show map')
                ->assertSee('Earthquake in Matara')->assertSee($this->case->reference);
            $this->assertMatchesRegularExpression('~href="'.preg_quote(route('routing.map'), '~').'"\\s+aria-current="page"~', $page->getContent());
            $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
            $response = $this->getJson(self::FEED)->assertOk()->assertJsonCount(1, 'zones');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        }
        $this->actingAs($this->reporter)->get('/alerts')->assertSee('Incident map')->assertSee('Local alerts');
        $this->actingAs($this->officer)->get(self::MAP)->assertSee('Authority inbox')->assertSee('Authority routing');
        $this->actingAs($this->admin)->get(self::MAP)->assertSee('Response teams')->assertDontSee('Authority inbox');
    }

    public function test_pending_and_rejected_reports_never_appear(): void
    {
        $this->actingAs($this->reporter)->get(self::MAP)->assertDontSee($this->case->reference);
        $this->getJson(self::FEED)->assertJsonCount(0, 'zones');
        $this->actingAs($this->officer)->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', [
            'decision'=>'Rejected', 'reason'=>'Private reason',
        ])->assertCreated();
        $this->get(self::MAP)->assertDontSee($this->case->reference)->assertDontSee('Private reason');
        $this->getJson(self::FEED)->assertJsonCount(0, 'zones');
    }

    public function test_confirmed_values_win_over_report_and_suggestion(): void
    {
        config(['incident_map.exact_demo'=>false]);
        $this->submit()->assertCreated();
        $this->assertDatabaseHas('verified_zones', ['suggested_radius_m'=>2000]);
        $this->actingAs($this->member('civilian'))->getJson(self::FEED.'?exact=1&radius=2000')->assertOk()
            ->assertExactJson(['exact'=>false, 'zones'=>[[
                'category'=>'Earthquake', 'district'=>'Matara', 'reference'=>$this->case->reference,
                'severity'=>'High', 'radius'=>1500, 'status'=>'Verified',
                'lat'=>5.949, 'lng'=>80.541, 'updated'=>'24 Dec 2026, 19:00',
            ]]]);
    }

    public function test_no_report_content_or_recipient_data_leaves_the_map(): void
    {
        config(['incident_map.exact_demo'=>false]);
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->event('Under Investigation', 3);
        $this->actingAs($this->member('civilian'));
        foreach ([self::MAP, self::FEED] as $path) {
            $page = $this->get($path)->assertOk();
            foreach (['Private note', 'Internal only', 'Water across the main road', 'Test information only.',
                '5.955', '5.949139', '80.540771', $this->reporter->email, $this->officer->email,
                'alert_locations', 'evidence_url', 'reporter_id', 'officer_id', 'suggested_radius_m'] as $value) {
                $page->assertDontSee($value, false);
            }
        }
    }

    public function test_opt_in_demo_zone_matches_the_alert_targeting_geometry(): void
    {
        config(['incident_map.exact_demo'=>true]);
        $this->enable($this->reporter);
        $far = $this->member('civilian');
        $this->enable($far, ['latitude'=>'5.965000','longitude'=>'80.540771']);
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 1);
        $zone = $this->actingAs($far)->getJson(self::FEED)->assertJsonPath('exact',true)->json('zones.0');
        $this->assertSame(5.949139, $zone['lat']);
        $this->assertSame(80.540771, $zone['lng']);
        $this->assertTrue(LocalAlerts::inside($zone['lat'],$zone['lng'],5.955,80.54,$zone['radius']));
        $this->assertFalse(LocalAlerts::inside($zone['lat'],$zone['lng'],5.965,80.540771,$zone['radius']));
        $this->get('/alerts')->assertDontSee($this->case->reference);
    }

    public function test_the_demo_option_cannot_enable_precise_centres_in_production(): void
    {
        config(['incident_map.exact_demo'=>true]);
        $this->submit()->assertCreated();
        $original = app()['env'];
        try {
            app()['env'] = 'production';
            $this->getJson(self::FEED)->assertOk()->assertJsonPath('exact',false)
                ->assertJsonPath('zones.0.lat',5.949)->assertJsonPath('zones.0.lng',80.541);
        } finally {
            app()['env'] = $original;
        }
    }

    public function test_map_uses_zone_snapshot_even_if_a_report_pin_differs(): void
    {
        config(['incident_map.exact_demo'=>true]);
        $this->submit()->assertCreated();
        DB::table('incidents')->where('id',$this->case->id)->update(['latitude'=>7.5, 'longitude'=>81.9]);
        $this->getJson(self::FEED)->assertJsonPath('zones.0.lat',5.949139)->assertJsonPath('zones.0.lng',80.540771);
    }

    public function test_old_verification_without_saved_zone_has_no_made_up_circle(): void
    {
        $this->submit()->assertCreated();
        DB::table('verified_zones')->delete();
        $this->getJson(self::FEED)->assertJsonCount(0,'zones');
        $this->get(self::MAP)->assertDontSee($this->case->reference);
    }

    public function test_newer_revision_invalidates_previous_zone(): void
    {
        $this->submit()->assertCreated();
        DB::table('verifications')->insert(['incident_id'=>$this->case->id,'officer_id'=>$this->officer->id,
            'decision'=>'Rejected','revision'=>2,'reason'=>'Private revision','decided_at'=>now('UTC')]);
        $this->getJson(self::FEED)->assertJsonCount(0,'zones');
        $this->get(self::MAP)->assertDontSee($this->case->reference);
    }

    public function test_only_latest_status_is_shown_until_closed(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->actingAs($this->reporter);
        foreach (['Under Investigation','Emergency Response Dispatched','Area Evacuated','Situation Under Control'] as $n=>$status) {
            $this->event($status,$n+3);
            $this->getJson(self::FEED)->assertJsonCount(1,'zones')->assertJsonPath('zones.0.status',$status);
        }
        $this->event('Closed',7);
        $this->getJson(self::FEED)->assertJsonCount(0,'zones');
        $this->get(self::MAP)->assertDontSee($this->case->reference);
        $this->get('/alerts?box=closed')->assertOk()->assertSee($this->case->reference)->assertDontSee('View affected area');
        $this->assertDatabaseCount('status_events',7);
    }

    public function test_map_link_does_not_change_unread_or_create_alerts(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $link = route('routing.map', ['focus'=>$this->case->reference]);
        $this->actingAs($this->reporter)->get('/alerts')->assertOk()->assertSee($link);
        $this->getJson('/alerts/updates?panel=list')->assertOk()->assertSee('View affected area');
        $this->get($link)->assertOk();
        $this->getJson(self::FEED)->assertOk();
        $this->assertDatabaseCount('local_alerts',1);
        $this->assertDatabaseHas('local_alerts',['user_id'=>$this->reporter->id,'read_sequence'=>0]);
    }

    public function test_coincident_incidents_stay_separate_and_newest_is_first(): void
    {
        $this->submit()->assertCreated();
        $first = $this->case->reference;
        $this->case = $this->reportBy($this->reporter);
        $this->submit(['radius_m'=>350])->assertCreated();
        $this->getJson(self::FEED)->assertJsonCount(2,'zones')
            ->assertJsonPath('zones.0.reference',$this->case->reference)->assertJsonPath('zones.0.radius',350)
            ->assertJsonPath('zones.1.reference',$first)->assertJsonPath('zones.1.radius',1500);
    }

    public function test_lookup_names_are_escaped_in_the_initial_page(): void
    {
        $this->submit()->assertCreated();
        $text = '<b>Not markup</b>';
        DB::table('districts')->where('id',$this->matara)->update(['name'=>$text]);
        $this->get(self::MAP)->assertSee($text)->assertDontSee($text,false);
        $this->getJson(self::FEED)->assertJsonPath('zones.0.district',$text);
    }
}
