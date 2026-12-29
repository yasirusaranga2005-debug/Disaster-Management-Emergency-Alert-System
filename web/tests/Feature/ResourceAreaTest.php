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

class ResourceAreaTest extends TestCase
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

    private function demo(bool $approved = true): void
    {
        ResourceDirectory::demo($this->admin->id);
        if (!$approved) return;
        ResourceDirectory::save($this->admin->id, [
            'resource_key'=>'DEMO-MATARA-SHELTER', 'revision'=>1, 'district_id'=>$this->matara,
            'kind'=>'Shelter', 'name'=>'Demo Shelter A', 'description'=>'Sample reception desk',
            'latitude'=>5.957, 'longitude'=>80.543, 'active'=>1, 'route_name'=>'Training route A',
            'route_points'=>"5.955000,80.540000\n5.956200,80.540900\n5.957000,80.543000", 'approve'=>1,
        ]);
    }

    private function items()
    {
        return collect($this->actingAs($this->reporter)->getJson(self::FEED)->assertOk()->json('items'))->keyBy('key');
    }

    public function test_confirmed_radius_drives_both_warnings_and_route_hold(): void
    {
        $this->demo();
        $this->submit()->assertCreated();
        $rows = $this->items();
        $this->assertCount(4, $rows);
        foreach (['SHELTER','SUPPLY'] as $suffix) {
            $this->assertSame([$this->case->reference], $rows['DEMO-MATARA-'.$suffix]['affected']);
        }
        foreach (['MEDICAL','UNIT'] as $suffix) {
            $this->assertSame([], $rows['DEMO-MATARA-'.$suffix]['affected']);
        }
        $this->assertTrue($rows['DEMO-MATARA-SHELTER']['held']);
        $this->assertNull($rows['DEMO-MATARA-SHELTER']['route']);
        $this->assertFalse($rows['DEMO-MATARA-SUPPLY']['held']);
        $this->assertDatabaseHas('verified_zones', ['suggested_radius_m'=>2000]);
        $this->getJson(self::FEED.'&radius=2000')->assertJsonPath('zones.0.radius',1500)->assertDontSee('Training route A');
    }

    public function test_approved_route_returns_only_after_closure_without_version_changes(): void
    {
        $this->demo();
        $this->assertSame('Training route A', $this->items()['DEMO-MATARA-SHELTER']['route']['name']);
        $this->submit()->assertCreated();
        $this->event('Under Investigation',3);
        $this->event('Situation Under Control',4);
        $this->assertTrue($this->items()['DEMO-MATARA-SHELTER']['held']);
        $this->event('Closed',5);
        $row = $this->items()['DEMO-MATARA-SHELTER'];
        $this->assertFalse($row['held']);
        $this->assertSame([], $row['affected']);
        $this->assertSame('Training route A',$row['route']['name']);
        $this->assertDatabaseCount('resource_versions',5);
        $this->getJson(self::FEED)->assertJsonCount(0,'zones');
    }

    public function test_rejected_or_pending_does_not_suppress_approved_training_line(): void
    {
        $this->demo();
        $this->assertFalse($this->items()['DEMO-MATARA-SHELTER']['held']);
        $this->actingAs($this->officer)->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', [
            'decision'=>'Rejected','reason'=>'Private reason',
        ])->assertCreated();
        $this->getJson(self::FEED)->assertJsonCount(0,'zones')->assertDontSee('Private reason')->assertSee('Training route A');
    }

    public function test_two_open_incidents_both_count_even_when_focus_is_set(): void
    {
        $this->demo();
        $this->submit()->assertCreated();
        $first = $this->case->reference;
        $this->case = $this->reportBy($this->reporter, 'High', $this->kandy);
        $this->submit()->assertCreated();
        $data = $this->getJson(self::FEED.'&focus='.$first)->assertJsonCount(2,'zones')->json('items');
        $shelter = collect($data)->firstWhere('kind','Shelter');
        $this->assertEqualsCanonicalizing([$first,$this->case->reference],$shelter['affected']);
        $this->event('Under Investigation',3);
        $this->event('Situation Under Control',4);
        $this->event('Closed',5);
        $this->assertSame([$first], $this->items()['DEMO-MATARA-SHELTER']['affected']);
        $this->assertTrue($this->items()['DEMO-MATARA-SHELTER']['held']);
    }

    public function test_route_crossing_between_outside_endpoints_withheld_from_both_feeds(): void
    {
        ResourceDirectory::save($this->admin->id, [
            'resource_key'=>'R-'.strtoupper((string) Str::ulid()), 'revision'=>0, 'district_id'=>$this->matara,
            'kind'=>'Shelter', 'name'=>'Other shelter', 'description'=>'Sample', 'latitude'=>5.949139,
            'longitude'=>80.58, 'active'=>1, 'route_name'=>'Hidden crossing',
            'route_points'=>"5.949139,80.500000\n5.949139,80.580000",'approve'=>1,
        ]);
        $this->submit()->assertCreated();
        $this->getJson(self::FEED)->assertJsonPath('items.0.affected',[])->assertJsonPath('items.0.held',true)
            ->assertJsonPath('items.0.route',null)->assertDontSee('Hidden crossing');
        $this->getJson(self::FINDER.'/updates')->assertOk()->assertJsonPath('items.0.route',null)
            ->assertJsonMissingPath('zones')->assertJsonMissingPath('items.0.held')->assertDontSee('Hidden crossing');
    }

    public function test_segment_geometry_includes_non_midpoint_and_ignores_clear_lines(): void
    {
        $this->assertTrue(ResourceAreas::overlaps([[6,80],[6,80.1],[6,81]],6,80.12,500));
        $this->assertTrue(ResourceAreas::overlaps([[5.9,80],[6.1,80.2]],6,80.1,500));
        $this->assertFalse(ResourceAreas::overlaps([[6,80],[6.1,80.1]],6,80.13,500));
        $this->assertFalse(ResourceAreas::overlaps([[6,80],[6,81]],6.02,80.12,1500));
    }

    public function test_unapproved_route_remains_private(): void
    {
        $this->demo(false);
        $this->submit()->assertCreated();
        $row = $this->items()['DEMO-MATARA-SHELTER'];
        $this->assertFalse($row['held']);
        $this->assertNull($row['route']);
        $this->get(self::FINDER)->assertDontSee('Training route A');
    }

    public function test_real_centre_used_for_boundary_check_even_if_display_is_rounded(): void
    {
        ResourceDirectory::save($this->admin->id, [
            'resource_key'=>'R-'.strtoupper((string) Str::ulid()), 'revision'=>0, 'district_id'=>$this->matara,
            'kind'=>'Hospital', 'name'=>'Edge hospital', 'description'=>'Sample',
            'latitude'=>5.96256, 'longitude'=>80.540771, 'active'=>1,
        ]);
        $this->submit()->assertCreated();
        $this->getJson(self::FEED.'&exact=1')->assertJsonPath('exact',false)
            ->assertJsonPath('zones.0.lat',5.949)->assertJsonPath('items.0.affected',[$this->case->reference]);
    }

    public function test_finder_and_incident_map_share_the_same_public_payload(): void
    {
        $this->submit()->assertCreated();
        foreach ([false,true] as $exact) {
            config(['incident_map.exact_demo'=>$exact]);
            $map = $this->getJson('/incident-map/updates')->assertOk()->json();
            $directory = $this->getJson(self::FEED)->assertOk()->json();
            $this->assertSame($exact,$directory['exact']);
            $this->assertSame($map['zones'],$directory['zones']);
        }
    }

    public function test_no_private_text_exact_centre_or_alert_coordinates_in_public_directory(): void
    {
        $this->enable($this->reporter, ['latitude'=>'5.955678']);
        $this->submit()->assertCreated();
        $this->event('Under Investigation',3);
        $this->actingAs($this->member('civilian'));
        foreach ([self::FEED,self::FINDER] as $path) {
            $page = $this->get($path)->assertOk()->assertSee($this->case->reference)->assertDontSee('5.949139')
                ->assertDontSee('80.540771')->assertDontSee('5.955678')->assertDontSee('Water across the main road')
                ->assertDontSee('Private note')->assertDontSee($this->reporter->email);
            $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        }
    }

    public function test_links_preserve_reference_and_do_not_mark_the_alert_read(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $link = route('routing.resources',['focus'=>$this->case->reference]);
        $this->actingAs($this->reporter)->get('/alerts')->assertOk()->assertSee($link,false)->assertSee('Find nearby resources');
        $this->get('/incident-map')->assertSee('data-directory="'.route('routing.resources').'"',false);
        $this->get($link)->assertOk()->assertSee('Outside areas only')->assertSee('Nearest hospital');
        $this->getJson('/alerts/updates')->assertJsonPath('unread',1);
        $this->event('Under Investigation',3);
        $this->event('Situation Under Control',4);
        $this->event('Closed',5);
        $this->get('/alerts?box=closed')->assertOk()->assertDontSee($link,false);
        $this->get($link)->assertOk()->assertDontSee($this->case->reference);
    }

    public function test_directory_controls_remain_for_all_verified_roles_only(): void
    {
        $this->getJson(self::FEED)->assertUnauthorized();
        foreach ([$this->reporter,$this->officer,$this->admin,$this->member('responder')] as $user) {
            $this->actingAs($user)->getJson(self::FEED)->assertOk()->assertJsonPath('admin',$user->id === $this->admin->id);
        }
        foreach ([$this->member('civilian',false),$this->member('officer',true,false)] as $user) {
            $this->actingAs($user)->getJson(self::FEED)->assertForbidden();
        }
    }
}
