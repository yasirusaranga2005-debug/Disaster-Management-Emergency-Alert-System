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
use App\Services\{MataraDrill, ResourceAreas, ResourceRoute};
use Illuminate\Support\Facades\Http;
use App\Services\ResourceDirectory;
use Tests\TestCase;

class ResourceRouteTest extends TestCase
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
        ResourceDirectory::demo($this->admin->id);
        config(['resource_routes.local_osrm'=>false, 'resource_routes.osrm_port'=>5000]);
        Http::preventStrayRequests();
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

    private function event(string $status, int $seq): void
    {
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'sequence_no' => $seq,
            'status' => $status, 'actor_id' => $this->officer->id, 'note' => 'Private note',
            'recorded_at' => now('UTC')->addMinutes($seq),
        ]);
    }

    private const PLAN = '/emergency-resources/suggest';
    private const FEED = '/emergency-resources/updates?areas=1';

    private function input(bool $road = false, string $suffix = 'MEDICAL'): array
    {
        return [
            'key'=>'DEMO-MATARA-'.$suffix,
            'revision'=>ResourceRoute::revision(ResourceAreas::snapshot()),
        ] + ($road ? ['mode'=>'road','lat'=>5.969,'lng'=>80.539,'consent'=>true]
                  : ['mode'=>'drill','gate'=>'north']);
    }

    private function plan(array $data)
    {
        return $this->actingAs($this->reporter)->postJson(self::PLAN, $data);
    }

    private function line(array $coords = [[80.539,5.969],[80.548,5.969],[80.548,5.963]]): array
    {
        $d = 0;
        for ($i = 1; $i < count($coords); $i++) {
            $d += ResourceRoute::metres(array_reverse($coords[$i-1]),array_reverse($coords[$i]));
        }
        return ['distance'=>$d, 'geometry'=>['type'=>'LineString','coordinates'=>$coords],
            'legs'=>[['summary'=>'Private road note']]];
    }

    private function router(array $lines): void
    {
        config(['resource_routes.local_osrm'=>true]);
        Http::fake(['http://127.0.0.1:5000/*'=>Http::response(['code'=>'Ok','routes'=>$lines])]);
    }

    public function test_drill_does_not_send_locations_publish_or_change_records(): void
    {
        $this->submit()->assertCreated();
        $feed = $this->actingAs($this->reporter)->getJson(self::FEED)->assertOk();
        $page = $this->get('/emergency-resources')->assertOk()->assertSee('Calculate preview')
            ->assertSee($feed->json('routeRevision'))->assertSee('No live road data')->assertSee('not an approved evacuation route');
        $before = DB::table('resource_versions')->count();
        $r = $this->plan($this->input())->assertOk()->assertJsonPath('points.0', [5.969,80.539])
            ->assertJsonPath('mode','drill')->assertDontSee('Water across')->assertDontSee('5.949139');
        $points = $r->json('points');
        $this->assertSame([5.963,80.548], end($points));
        $this->assertGreaterThan(2,count($points));
        $this->assertGreaterThan(1200,$r->json('metres'));
        $this->assertStringContainsString('no-store',$r->headers->get('Cache-Control'));
        $this->assertDatabaseCount('resource_versions',$before);
        $this->assertSame($feed->json(),$this->getJson(self::FEED)->json());
        Http::assertNothingSent();
    }

    public function test_active_verified_directory_roles_can_use_the_preview(): void
    {
        $input = $this->input();
        $this->postJson(self::PLAN,$input)->assertUnauthorized();
        foreach ([$this->admin,$this->reporter,$this->officer,$this->member('responder')] as $person) {
            $this->actingAs($person)->postJson(self::PLAN,$input)->assertOk();
        }
        foreach ([$this->member('civilian',false), $this->member('officer',true,false)] as $person) {
            $this->actingAs($person)->postJson(self::PLAN,$input)->assertForbidden();
        }
    }

    public function test_no_demo_outside_local_or_testing(): void
    {
        $this->app->instance('env', 'production');
        try {
            $this->actingAs($this->reporter)->get('/emergency-resources')->assertOk()->assertDontSee('Calculate preview');
            $this->actingAs($this->reporter)->withHeader('X-CSRF-TOKEN',session()->token())
                ->postJson(self::PLAN,$this->input())->assertForbidden();
            $this->assertDatabaseCount('resource_versions',4);
        } finally {
            $this->app->instance('env','testing');
        }
    }

    public function test_manual_points_do_not_enable_the_network(): void
    {
        $this->plan($this->input(true))->assertForbidden()->assertJsonPath('reason','disabled');
        Http::assertNothingSent();
    }

    public function test_affected_restricted_and_unavailable_destinations_have_no_geometry(): void
    {
        $this->submit()->assertCreated();
        $this->plan($this->input(false,'SHELTER'))->assertStatus(409)
            ->assertExactJson(['reason'=>'destination']);
        foreach (['UNIT','SUPPLY','MISSING'] as $s) {
            $this->plan($this->input(false,$s))->assertNotFound()->assertJsonMissingPath('points');
        }
        $this->plan(['gate'=>'town']+$this->input())->assertStatus(409)->assertExactJson(['reason'=>'start']);
        Http::assertNothingSent();
    }

    public function test_status_change_invalidates_revision_and_controlled_is_still_screened(): void
    {
        $this->submit()->assertCreated();
        $old = $this->input();
        $this->event('Under Investigation',3);
        $this->event('Situation Under Control',4);
        $this->plan($old)->assertStatus(409)->assertExactJson(['reason'=>'changed']);
        $this->plan($this->input(false,'SHELTER'))->assertStatus(409);
        $this->event('Closed',5);
        $this->plan($this->input(false,'SHELTER'))->assertOk();
    }

    public function test_moved_or_inactive_destinations_cannot_use_old_links(): void
    {
        $old = $this->input();
        $item = ['resource_key'=>'DEMO-MATARA-MEDICAL','district_id'=>$this->matara,
            'kind'=>'Hospital','name'=>'Moved hospital','description'=>'Training','latitude'=>5.965,
            'longitude'=>80.547];
        ResourceDirectory::save($this->admin->id, $item+['active'=>true,'revision'=>1]);
        $this->plan($old)->assertStatus(409);
        $this->plan($this->input())->assertNotFound();
        ResourceDirectory::save($this->admin->id, $item+['active'=>false,'revision'=>2]);
        $this->plan($this->input())->assertNotFound();
        DB::table('districts')->where('id',$this->matara)->update(['active'=>false]);
        $this->plan($this->input(false,'SHELTER'))->assertNotFound();
    }

    public function test_drill_reroutes_around_an_intermediate_obstruction(): void
    {
        $s = ['exact'=>true,'zones'=>[]];
        $first = MataraDrill::calculate('north','DEMO-MATARA-MEDICAL',$s);
        $s['zones'][] = ['lat'=>5.9648,'lng'=>80.542,'radius'=>90];
        if (!ResourceRoute::blocked($first['points'],$s)) {
            $s['zones'][0] = ['lat'=>5.969,'lng'=>80.542,'radius'=>90];
        }
        $this->assertTrue(ResourceRoute::blocked($first['points'],$s));
        $second = MataraDrill::calculate('north','DEMO-MATARA-MEDICAL',$s);
        $this->assertNotNull($second);
        $this->assertNotSame($first['points'],$second['points']);
        $this->assertFalse(ResourceRoute::blocked($second['points'],$s));
        $s['zones'][] = ['lat'=>5.969,'lng'=>80.539,'radius'=>90];
        $this->assertNull(MataraDrill::calculate('north','DEMO-MATARA-MEDICAL',$s));
    }

    public function test_public_rounding_margin_and_all_areas_are_respected(): void
    {
        $s = ['exact'=>false, 'zones'=>[
            ['lat'=>6.2,'lng'=>80.1,'radius'=>10], ['lat'=>6,'lng'=>80.1,'radius'=>100]
        ]];
        $line = [[6.0013,80.085],[6.0013,80.15]];
        $this->assertTrue(ResourceRoute::blocked($line,$s));
        $s['exact'] = true;
        $this->assertFalse(ResourceRoute::blocked($line,$s));
        $this->assertTrue(ResourceRoute::blocked([[6,80.09],[6,80.135]], $s));
    }

    public function test_road_consent_strict_inputs_and_no_query_parameters(): void
    {
        $this->router([$this->line()]);
        $base = $this->input(true);
        foreach ([['consent'=>false],['lat'=>true],['lat'=>[]],['lng'=>'80.0099999'],['url'=>'x'],
                  ['mode'=>'other'],['revision'=>'123'],['key'=>[]]] as $invalid) {
            $this->plan($invalid+$base)->assertStatus(422)->assertJsonMissingPath('points');
        }
        unset($base['consent']);
        $this->plan($base)->assertStatus(422);
        $this->postJson(self::PLAN.'?test=1',$this->input(true))->assertStatus(422);
        $this->post(self::PLAN,$this->input(true))->assertStatus(422)->assertSessionMissing('_old_input');
        Http::assertNothingSent();
    }

    public function test_never_contacts_service_for_zone_or_range_failure(): void
    {
        $this->router([$this->line()]);
        $this->submit()->assertCreated();
        $this->plan(['lat'=>5.955,'lng'=>80.54]+$this->input(true))->assertStatus(409)->assertJsonPath('reason','start');
        $this->plan($this->input(true,'SHELTER'))->assertStatus(409);
        foreach ([['lng'=>88],['lat'=>8.5]] as $override) {
            $this->plan($override+$this->input(true))->assertStatus(422)->assertJsonPath('reason','range');
        }
        Http::assertNothingSent();
    }

    public function test_osrm_port_can_change_without_changing_host_or_profile(): void
    {
        config(['resource_routes.local_osrm'=>true, 'resource_routes.osrm_port'=>'15000']);
        Http::fake(['http://127.0.0.1:15000/*'=>Http::response(['code'=>'Ok','routes'=>[$this->line()]])]);
        $this->plan($this->input(true))->assertOk()->assertJsonPath('mode','road');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_starts_with($request->url(),
            'http://127.0.0.1:15000/route/v1/driving/'));
    }

    public function test_invalid_local_port_is_rejected_before_routing(): void
    {
        config(['resource_routes.local_osrm'=>true]);
        Http::fake();
        foreach ([0, 1023, 65536, '1.5e4', '5000/path', '', false, '05000'] as $bad) {
            config(['resource_routes.osrm_port'=>$bad]);
            $this->plan($this->input(true))->assertStatus(503)->assertExactJson(['reason'=>'unavailable']);
        }
        Http::assertNothingSent();
    }

    public function test_browser_cannot_choose_a_routing_port(): void
    {
        config(['resource_routes.local_osrm'=>true, 'resource_routes.osrm_port'=>15000]);
        Http::fake();
        $this->plan($this->input(true)+['port'=>5000])->assertStatus(422);
        $this->plan($this->input(true)+['osrm_port'=>5000])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_local_osrm_request_and_coordinate_order(): void
    {
        $this->router([$this->line()]);
        $this->plan($this->input(true))->assertOk()->assertJsonPath('mode','road')
            ->assertJsonPath('points.0',[5.969,80.539])->assertJsonPath('points.2',[5.963,80.548])
            ->assertJsonPath('gaps',[0,0])->assertDontSee('Private road note');
        Http::assertSentCount(1);
        Http::assertSent(static function ($request) {
            $url = urldecode($request->url());
            return str_starts_with($url,'http://127.0.0.1:5000/route/v1/driving/80.539000,5.969000;80.548000,5.963000?')
                && str_contains($url,'overview=full') && str_contains($url,'alternatives=true')
                && str_contains($url,'radiuses=75;75') && str_contains($url,'geometries=geojson');
        });
    }

    public function test_longer_clear_road_can_replace_a_crossing_with_clear_endpoints(): void
    {
        $this->submit()->assertCreated();
        $this->router([
            $this->line([[80.525,5.949],[80.557,5.949],[80.548,5.963]]),
            $this->line([[80.525,5.949],[80.521,5.969],[80.548,5.969],[80.548,5.963]]),
        ]);
        $this->plan(['lat'=>5.949,'lng'=>80.525]+$this->input(true))->assertOk()
            ->assertJsonPath('points.1',[5.969,80.521])->assertDontSee('80.557');
    }

    public function test_all_crossing_routes_withheld_no_straight_line_fallback(): void
    {
        $this->submit()->assertCreated();
        $this->router([$this->line([[80.525,5.949],[80.557,5.949],[80.548,5.963]])]);
        $this->plan(['lat'=>5.949,'lng'=>80.525]+$this->input(true))->assertStatus(409)
            ->assertExactJson(['reason'=>'blocked']);
    }

    public function test_reject_malformed_far_snapping_and_unbounded_routes(): void
    {
        $line = $this->line();
        $this->router([
            ['distance'=>1,'geometry'=>['type'=>'LineString','coordinates'=>[[81,7],['bad',7]]]],
            $this->line([[80.546,5.969],[80.548,5.963]]),
            ['distance'=>1]+$line,
        ]);
        $this->plan($this->input(true))->assertStatus(409)->assertExactJson(['reason'=>'no-road']);
    }

    public function test_road_gaps_do_not_generate_connectors(): void
    {
        $this->router([$this->line([[80.5392,5.969],[80.548,5.969],[80.548,5.9631]])]);
        $this->plan($this->input(true))->assertOk()->assertJsonPath('gaps',[23,12])
            ->assertJsonCount(3,'points')->assertJsonPath('points.0',[5.969,80.5392]);
    }

    public function test_changed_directory_during_request_discarded(): void
    {
        config(['resource_routes.local_osrm'=>true]);
        Http::fake(function () {
            DB::table('districts')->where('id',$this->matara)->update(['active'=>false]);
            return Http::response(['code'=>'Ok','routes'=>[$this->line()]]);
        });
        $this->plan($this->input(true))->assertStatus(409)->assertExactJson(['reason'=>'changed']);
    }

    public function test_provider_errors_and_redirection_do_not_echo_coordinates(): void
    {
        config(['resource_routes.local_osrm'=>true]);
        Http::fakeSequence()->push('do not expose 5.969',503)
            ->push('',302,['Location'=>'https://example.invalid/'])
            ->push('{bad json')->push(['code'=>'NoSegment'],400)->push(str_repeat('x',524289));
        foreach ([503,503,503,409,503] as $code) {
            $this->plan($this->input(true))->assertStatus($code)->assertDontSee('5.969')
                ->assertJsonMissingPath('points');
        }
        Http::assertSentCount(5);
    }

    public function test_throttled_after_twelve_requests(): void
    {
        $input = $this->input();
        for ($i = 0; $i < 12; $i++) $this->plan($input)->assertOk();
        $this->plan($input)->assertStatus(429);
    }
}
