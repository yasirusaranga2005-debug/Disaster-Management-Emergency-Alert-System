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
use App\Services\ResourceAreas;
use App\Services\ResourceDirectory;
use Tests\TestCase;

final class NearbyFinderTest extends TestCase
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

    private const FEED = '/emergency-resources/updates?areas=1';
    private const FINDER = '/emergency-resources';

    public function test_active_alert_has_direct_hospital_and_shelter_links_without_a_position(): void
    {
        $this->enable($this->reporter,['latitude'=>'5.955678']);
        $this->submit()->assertCreated();
        $response=$this->actingAs($this->reporter)->get('/alerts')->assertOk();
        $response->assertSee('Find nearby resources');
        foreach (['hospital','shelter'] as $type) {
            $url=route('routing.resources',['focus'=>$this->case->reference,'near'=>$type]);
            $response->assertSee($url);
            $this->get($url)->assertOk()->assertSee('Use my location')->assertSee('Pick on map')
                ->assertDontSee('5.955678')->assertDontSee('5.949139')->assertDontSee('80.540771');
        }
        $this->getJson('/alerts/updates')->assertJsonPath('unread',1);
        $this->event('Closed',3);
        $this->get('/alerts?box=closed')->assertOk()->assertDontSee('near=hospital')->assertDontSee('near=shelter');
    }

    public function test_location_and_filter_controls_are_available_without_open_incidents(): void
    {
        foreach([$this->admin,$this->officer,$this->member('responder'),$this->reporter] as $actor) {
            $this->actingAs($actor)->get(self::FINDER)->assertOk()
                ->assertSee('Use my location')->assertSee('More filters')
                ->assertSee('Nearest hospital')->assertSee('Nearest shelter')
                ->assertSee('Enter coordinates')->assertSee('Choose a destination')
                ->assertSee('dmeas-leaflet-1.9.4.js')->assertSee('dmeas-nearby.css')
                ->assertDontSee('>Show map<',false)->assertDontSee('No saved alert location or GPS');
        }
    }

    public function test_location_and_navigation_are_separate_from_road_preview_consent(): void
    {
        config(['resource_routes.local_osrm'=>true]);
        $this->actingAs($this->reporter)->get(self::FINDER)->assertOk()
            ->assertSee('id="rf-consent"',false)->assertSee('Calculate preview')->assertSee('No live road data')
            ->assertSee('local road service')->assertSee('not an approved evacuation route');
        $this->postJson(self::FINDER.'/suggest',['mode'=>'road','key'=>'ABC','lat'=>5.961,'lng'=>80.59,
            'revision'=>str_repeat('a',64)])->assertStatus(422);
    }

    public function test_opening_nearby_keeps_alert_location_and_reports_unchanged(): void
    {
        $this->enable($this->reporter);
        $before=DB::table('alert_locations')->get()->toJson();
        $this->get(self::FINDER.'?near=hospital')->assertOk();
        $this->getJson(self::FEED)->assertOk()->assertJsonCount(0,'zones');
        $this->assertSame($before,DB::table('alert_locations')->get()->toJson());
        $this->assertDatabaseCount('incidents',1);
        $this->assertDatabaseCount('resource_versions',0);
    }
}
