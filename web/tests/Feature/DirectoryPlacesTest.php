<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\{DirectoryPlaces,ResourceDirectory,VerifiedAreas};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http,Notification,Mail};
use Illuminate\Support\Str;
use Tests\TestCase;

final class DirectoryPlacesTest extends TestCase
{
    use RefreshDatabase;
    private const PAGE = '/emergency-resources';
    private const POST = self::PAGE.'/places';
    private User $admin;
    private User $civilian;
    private array $keys;
    private int $galle;

    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || config('database.default')!=='sqlite'
            || config('database.connections.sqlite.database')!==':memory:' || config('database.connections.sqlite.url')
            || config('mail.default')!=='array' || config('cache.default')!=='array' || config('session.driver')!=='array') {
            throw new \RuntimeException('Use phpunit.reporting.xml and in-memory SQLite.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmeas_directory.show_examples'=>false,'dmeas_live.enabled'=>false]);
        Notification::fake();
        Mail::fake();
        Http::preventStrayRequests();
        $this->seed(RoleSeeder::class);
        $this->galle = DB::table('districts')->insertGetId(['name'=>'Galle']);
        DB::table('districts')->insert(['name'=>'Matara']);
        $this->admin = $this->member('admin');
        $this->civilian = $this->member('civilian');
        $this->keys = array_keys(DirectoryPlaces::PLACES);
    }

    private function member(string $role, bool $active=true, bool $verified=true): User
    {
        $id = DB::table('users')->insertGetId([
            'role_id'=>DB::table('roles')->where('code',$role)->value('id'), 'name'=>'Test '.ucfirst($role),
            'email'=>Str::uuid().'@example.test','active'=>$active,'email_verified_at'=>$verified ? now('UTC') : null,
            'password'=>'unused','created_at'=>now('UTC'),'updated_at'=>now('UTC'),
        ]);
        return User::findOrFail($id);
    }

    private function submit(?array $keys=null)
    {
        return $this->actingAs($this->admin)->postJson(self::POST,['places'=>$keys??$this->keys,'reviewed'=>'1']);
    }

    private function add(string $name, float $lat=6.2, float $lng=80.4): void
    {
        ResourceDirectory::save($this->admin->id,[
            'resource_key'=>'R-'.strtoupper((string)Str::ulid()),'revision'=>0,'name'=>$name,
            'kind'=>'Hospital','district_id'=>$this->galle,'description'=>'Public location',
            'active'=>true,'latitude'=>$lat,'longitude'=>$lng,
        ]);
    }

    public function test_admin_preview_is_read_only_and_has_sources(): void
    {
        $page=$this->actingAs($this->admin)->get(self::PAGE.'/manage?panel=import')->assertOk()
            ->assertSee('Review public facilities')->assertSee('Publish selected')->assertDontSee('Load Matara demo');
        foreach (DirectoryPlaces::PLACES as $id=>$p) {
            $this->assertMatchesRegularExpression('/^R-[0-9A-HJKMNP-TV-Z]{26}$/D',$id);
            $page->assertSee($p['name'])->assertSee($p['source'])->assertSee($p['pin']);
        }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_guest_other_roles_and_ineligible_admins_cannot_publish(): void
    {
        $this->postJson(self::POST)->assertUnauthorized();
        foreach ([$this->civilian,$this->member('officer'),$this->member('responder'),
            $this->member('admin',false),$this->member('admin',true,false)] as $member) {
            $this->actingAs($member)->postJson(self::POST,['places'=>$this->keys,'reviewed'=>1])->assertForbidden();
        }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_review_and_valid_distinct_keys_are_required(): void
    {
        $this->actingAs($this->admin)->postJson(self::POST,['places'=>$this->keys])->assertUnprocessable();
        foreach ([[],['unknown'],[$this->keys[1],$this->keys[1]],[[$this->keys[0]]]] as $bad) {
            $this->submit($bad)->assertUnprocessable();
        }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_selected_facilities_ignore_browser_coordinates_and_never_dispatch(): void
    {
        $this->actingAs($this->admin)->postJson(self::POST,[
            'places'=>[$this->keys[0]],'reviewed'=>1,'name'=>'Changed','latitude'=>0,'longitude'=>0,'approve'=>1,
        ])->assertRedirect();
        $this->assertDatabaseHas('resource_versions',['latitude'=>5.94778,'longitude'=>80.54704,
            'name'=>'Matara Police Station','approved'=>false,'reviewed_by'=>$this->admin->id]);
        foreach (['authorities','assignments','automatic_referrals','push_deliveries'] as $t) $this->assertDatabaseCount($t,0);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertDatabaseCount('resource_versions',1);
    }

    public function test_six_sites_reach_finder_without_a_route_and_with_correct_services(): void
    {
        $this->submit()->assertRedirect();
        $feed=$this->actingAs($this->civilian)->getJson(self::PAGE.'/updates?areas=1')->assertOk()->assertJsonCount(6,'items');
        $byKey=collect($feed->json('items'))->keyBy('key');
        foreach (DirectoryPlaces::PLACES as $key=>$p) {
            $r=$byKey->get($key);
            $this->assertSame($p['district'],$r['district']);
            $this->assertSame($p['service'],$r['service']??$r['kind']);
            $this->assertNull($r['route']);
            $this->assertSame([],$r['affected']);
        }
        $this->get(self::PAGE)->assertOk()->assertSee('Fire & rescue')->assertSee('Police')
            ->assertDontSee('Use demo point')->assertDontSee('Review public facilities');
    }

    public function test_existing_karapitiya_alias_and_nearby_hospital_are_flagged_without_partial_writes(): void
    {
        $this->add('Karapitiya Hospital');
        $this->actingAs($this->admin)->get(self::PAGE.'/manage?panel=import')->assertSee('Possible match');
        $this->submit()->assertUnprocessable();
        $this->assertDatabaseCount('resource_versions',1);
        $this->submit(array_slice($this->keys,0,5))->assertRedirect();
        $this->assertDatabaseCount('resource_versions',6);
    }

    public function test_unrelated_name_at_same_hospital_pin_needs_review(): void
    {
        $this->add('Existing campus',6.06656,80.22581);
        $this->submit()->assertUnprocessable();
        $this->assertDatabaseCount('resource_versions',1);
    }

    public function test_repeat_import_does_not_reactivate_or_replace_history(): void
    {
        $k = $this->keys[5];
        $this->submit([$k])->assertRedirect();
        $this->submit([$k])->assertUnprocessable();
        ResourceDirectory::save($this->admin->id,['resource_key'=>$k,'revision'=>1,'active'=>false,
            'district_id'=>$this->galle,'kind'=>'Hospital','name'=>'Renamed','description'=>'Archived',
            'latitude'=>6.07,'longitude'=>80.22]);
        $this->submit([$k])->assertUnprocessable();
        $this->assertDatabaseCount('resource_versions',2);
        $this->assertSame([],ResourceDirectory::visible());
    }

    public function test_disabled_district_prevents_batch_import(): void
    {
        DB::table('districts')->where('id',$this->galle)->update(['active'=>0]);
        $this->submit()->assertUnprocessable();
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_sample_rows_are_preserved_and_absent_from_public_feed(): void
    {
        config(['dmeas_directory.show_examples'=>true]);
        ResourceDirectory::demo($this->admin->id);
        $this->add('Demo Road Hospital C');
        config(['dmeas_directory.show_examples'=>false]);
        $this->actingAs($this->admin)->postJson(self::PAGE.'/demo')->assertNotFound();
        $this->get(self::PAGE.'/manage')->assertOk()->assertDontSee('Hidden sample')
            ->assertDontSee('Demo Road Hospital C')->assertDontSee('Demo Shelter A');
        $this->submit()->assertRedirect();
        $this->actingAs($this->civilian)->getJson(self::PAGE.'/updates')->assertJsonCount(6,'items')
            ->assertDontSee('DEMO-MATARA')->assertDontSee('Demo Road');
        $this->assertDatabaseCount('resource_versions',11);
    }

    public function test_dashboard_link_and_resource_page_use_specific_language(): void
    {
        $this->actingAs($this->civilian)->get('/dashboard/civilian')->assertOk()
            ->assertDontSee('Coursework simulation')->assertSee('Find emergency services');
        config(['resource_routes.local_osrm'=>true]);
        $this->get(self::PAGE)->assertOk()->assertSee('No live road data')
            ->assertDontSee('Training only')->assertDontSee('Training data only');
        $this->get('/alerts')->assertOk()->assertDontSee('Coursework simulation');
    }

    public function test_numbered_test_label_does_not_leak_report_title_or_modify_an_ordinary_label(): void
    {
        $label = \App\Services\ReportLabel::category();
        foreach (['TEST 004 Private title'=>'Test · Flood', 'Demo-06 hidden'=>'Test · Flood',
            'Tennis court'=>'Flood','Testing centre'=>'Flood','Water on the road'=>'Flood'] as $title=>$expected) {
            $row=DB::query()->fromRaw('(SELECT ? AS title) AS i CROSS JOIN (SELECT ? AS name) AS c',[$title,'Flood'])
                ->select([$label])->first();
            $this->assertSame(['category'=>$expected],(array)$row);
        }
    }
}
