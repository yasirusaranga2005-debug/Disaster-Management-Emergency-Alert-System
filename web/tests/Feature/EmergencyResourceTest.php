<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ResourceDirectory;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmergencyResourceTest extends TestCase
{
    use RefreshDatabase;

    private const FIND = '/emergency-resources';
    private const FEED = self::FIND.'/updates';
    private const MANAGE = self::FIND.'/manage';
    private const DEMO = self::FIND.'/demo';
    private const SAVE = self::FIND.'/save';
    private User $admin;
    private User $civilian;
    private int $district;

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use the SQLite memory database only.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-25 06:30:00','UTC'));
        $this->seed(RoleSeeder::class);
        $this->district = DB::table('districts')->insertGetId(['name'=>'Matara']);
        DB::table('districts')->insert(['name'=>'Galle']);
        $this->admin = $this->member('admin');
        $this->civilian = $this->member('civilian');
    }

    private function member(string $role, bool $active=true, bool $verified=true): User
    {
        $id = DB::table('users')->insertGetId([
            'role_id'=>DB::table('roles')->where('code',$role)->value('id'),
            'name'=>'Test '.ucfirst($role), 'email'=>Str::uuid().'@example.test',
            'active'=>$active,'email_verified_at'=>$verified ? now('UTC') : null,
            'password'=>'unused','created_at'=>now('UTC'),'updated_at'=>now('UTC'),
        ]);
        return User::findOrFail($id);
    }

    private function resource(array $fields=[]): array
    {
        return $fields + [
            'resource_key'=>'R-'.strtoupper((string) Str::ulid()), 'revision'=>0,
            'name'=>'Demo Shelter A', 'description'=>'Sample reception desk', 'kind'=>'Shelter',
            'district_id'=>$this->district,'latitude'=>'5.957000','longitude'=>'80.543000','active'=>'1',
            'route_name'=>'Training route A','route_points'=>"5.955000,80.540000\n5.956200,80.540900\n5.957000,80.543000",
        ];
    }

    private function loadExamples(): void
    {
        $this->actingAs($this->admin)->post(self::DEMO)->assertRedirect()->assertSessionHasNoErrors();
    }

    private function save(array $fields): void
    {
        $this->actingAs($this->admin)->post(self::SAVE,$fields)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_guests_cannot_open_resources_or_modify_records(): void
    {
        foreach ([self::FIND,self::MANAGE,self::FEED] as $path) $this->getJson($path)->assertUnauthorized();
        foreach ([self::DEMO,self::SAVE] as $path) $this->postJson($path)->assertUnauthorized();
    }

    public function test_every_active_verified_role_can_browse_but_only_admin_can_manage(): void
    {
        foreach ([$this->civilian,$this->member('officer'),$this->member('responder')] as $user) {
            $this->actingAs($user)->get(self::FIND)->assertOk()->assertSee('Resources')->assertDontSee('Manage resources');
            $this->getJson(self::FEED)->assertOk()->assertJsonPath('admin',false);
            $this->get(self::MANAGE)->assertForbidden();
            $this->postJson(self::DEMO)->assertForbidden();
            $this->postJson(self::SAVE,$this->resource())->assertForbidden();
        }
        $this->assertDatabaseCount('resource_versions',0);
        $this->actingAs($this->admin)->get(self::FIND)->assertOk()->assertSee('Manage resources');
        $this->get(self::MANAGE.'?panel=import')->assertOk()->assertSee('Load Matara demo');
    }

    public function test_disabled_or_unverified_admin_cannot_read_or_write(): void
    {
        foreach ([$this->member('admin',false),$this->member('admin',true,false),$this->member('civilian',false)] as $user) {
            $this->actingAs($user);
            foreach ([self::FIND,self::MANAGE,self::FEED] as $path) $this->getJson($path)->assertForbidden();
            foreach ([self::DEMO,self::SAVE] as $path) $this->postJson($path)->assertForbidden();
        }
    }

    public function test_demo_adds_four_types_once_and_leaves_the_line_unpublished(): void
    {
        $this->loadExamples();
        $this->loadExamples();
        $this->assertDatabaseCount('resource_versions',4);
        $page = $this->actingAs($this->civilian)->get(self::FIND)->assertOk()
            ->assertDontSee('Training route A')->assertSee('No approved evacuation route');
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $feed = $this->getJson(self::FEED)->assertJsonCount(4,'items')->assertDontSee('Training route A');
        $this->assertStringContainsString('private',$feed->headers->get('Cache-Control'));
        $this->assertEqualsCanonicalizing(ResourceDirectory::TYPES,array_column($feed->json('items'),'kind'));
        foreach ($feed->json('items') as $item) $this->assertNull($item['route']);
    }

    public function test_non_local_environment_has_no_demo_import(): void
    {
        $old = app()['env'];
        try {
            app()['env'] = 'production';
            $this->actingAs($this->admin)->get(self::MANAGE.'?panel=import')->assertDontSee('Load Matara demo');
            $this->get(self::FIND)->assertDontSee('Use demo point');
            $this->postJson(self::DEMO, ['_token'=>session()->token()])->assertNotFound();
        } finally { app()['env']=$old; }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_approved_route_shows_only_public_information_and_the_recorded_destination(): void
    {
        $data = $this->resource(['approve'=>1,'reviewed_by'=>$this->civilian->id]);
        $this->save($data);
        $this->assertDatabaseHas('resource_versions',['reviewed_by'=>$this->admin->id,'approved'=>1]);
        $this->actingAs($this->civilian)->getJson(self::FEED)->assertExactJson([
            'admin'=>false,'items'=>[[
                'key'=>$data['resource_key'],'name'=>'Demo Shelter A','kind'=>'Shelter','district'=>'Matara',
                'info'=>'Sample reception desk','lat'=>5.957,'lng'=>80.543,'reviewed'=>'25 Dec 2026, 12:00',
                'route'=>['name'=>'Training route A','points'=>[[5.955,80.54],[5.9562,80.5409],[5.957,80.543]]],
            ]],
        ]);
    }

    public function test_removing_approval_hides_previous_geometry_and_retains_history(): void
    {
        $data = $this->resource();
        $this->save(['approve'=>'1']+$data);
        $this->save(['revision'=>1]+$data);
        $this->getJson(self::FEED)->assertJsonCount(1,'items')->assertJsonPath('items.0.route',null)->assertDontSee('Training route A');
        $this->get(self::MANAGE.'?edit='.$data['resource_key'])->assertSee('Version history (2)')->assertSee('Draft route');
        $this->assertDatabaseHas('resource_versions',['revision'=>1,'approved'=>1]);
    }

    public function test_retiring_destination_removes_route_and_active_item(): void
    {
        $data = $this->resource();
        $this->save(['approve'=>1]+$data);
        $this->save(['revision'=>1,'active'=>'0']+$data);
        $this->getJson(self::FEED)->assertJsonCount(0,'items');
        $this->get(self::FIND)->assertDontSee('Demo Shelter A');
        $this->get(self::MANAGE)->assertOk()->assertDontSee('Demo Shelter A');
        $this->get(self::MANAGE.'?edit='.$data['resource_key'])->assertOk()
            ->assertSee('Version history (2)')->assertSee('v2 · Demo Shelter A · Inactive');
        $this->assertDatabaseCount('resource_versions',2);
    }

    public function test_inactive_district_hides_all_destinations(): void
    {
        $this->loadExamples();
        DB::table('districts')->where('id',$this->district)->update(['active'=>false]);
        $this->getJson(self::FEED)->assertJsonCount(0,'items');
        $this->postJson(self::SAVE,$this->resource())->assertStatus(409);
    }

    public function test_approval_requires_active_destination_name_and_geometry(): void
    {
        $this->actingAs($this->admin);
        foreach ([['active'=>'0'],['route_name'=>''],['route_points'=>''],['route_points'=>'','route_name'=>'']] as $fields) {
            $this->postJson(self::SAVE,$this->resource($fields+['approve'=>1]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_invalid_destination_and_invalid_inputs_are_rejected(): void
    {
        $this->actingAs($this->admin);
        foreach (['name'=>'','description'=>str_repeat('x',281),'latitude'=>'91','longitude'=>'-181','kind'=>'Hotel',
                 'revision'=>-1,'resource_key'=>'../','district_id'=>999,'active'=>'yes','approve'=>'yes'] as $field=>$value) {
            $this->postJson(self::SAVE,$this->resource([$field=>$value]))->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_invalid_or_unconnected_path_rejected(): void
    {
        $this->actingAs($this->admin);
        foreach (["5,80","5,80\n5,80","5,80\n6,81","5,80\n5,80\n5.957,80.543","<tag>\n5.957,80.543",
            "5.1234567,80\n5.957,80.543","5,181\n5.957,80.543","91,80\n5.957,80.543",
            str_repeat("5,80\n6,81\n",30)."5.957,80.543"] as $line) {
            $this->postJson(self::SAVE,$this->resource(['route_points'=>$line,'approve'=>1]))->assertUnprocessable()->assertJsonValidationErrors('route_points');
        }
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_stale_form_and_replay_do_not_replace_saved_versions(): void
    {
        $data = $this->resource();
        $this->save($data);
        $this->postJson(self::SAVE,$data)->assertStatus(409);
        $this->save(['revision'=>1,'name'=>'Updated']+$data);
        $this->postJson(self::SAVE,['revision'=>1,'name'=>'Other']+$data)->assertStatus(409);
        $this->getJson(self::FEED)->assertJsonPath('items.0.name','Updated');
        $this->assertDatabaseCount('resource_versions',2);
    }

    public function test_demo_reimport_does_not_reactivate_retired_items(): void
    {
        $this->loadExamples();
        $this->save($this->resource(['resource_key'=>'DEMO-MATARA-SHELTER','revision'=>1,'active'=>0]));
        $this->loadExamples();
        $this->getJson(self::FEED)->assertJsonCount(3,'items')->assertDontSee('Demo Shelter A');
    }

    public function test_no_route_is_a_valid_facility_and_html_is_escaped(): void
    {
        $this->save($this->resource(['name'=>'<b>Demo</b>', 'route_name'=>'','route_points'=>'','kind'=>'Hospital']));
        $this->get(self::FIND)->assertSee('<b>Demo</b>')->assertDontSee('<b>Demo</b>',false);
        $this->getJson(self::FEED)->assertJsonPath('items.0.route',null);
        $this->get(self::MANAGE)->assertDontSee('<b>Demo</b>',false);
    }

    public function test_wrong_or_missing_keys_do_not_create_versions(): void
    {
        $this->actingAs($this->admin)->get(self::MANAGE.'?edit[]=x')->assertNotFound();
        $this->get(self::MANAGE.'?edit=MISSING')->assertNotFound();
        $this->postJson(self::SAVE,$this->resource(['resource_key'=>'DEMO-UNKNOWN']))->assertNotFound();
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_navigation_and_alerts_are_preserved(): void
    {
        $this->actingAs($this->civilian)->get('/incident-map')->assertSee('Resources')->assertSee('Local alerts');
        $this->get(self::FIND)->assertSee('id="la-bell"',false)->assertSee('Incident map');
        $this->actingAs($this->member('officer'))->get(self::FIND)->assertSee('Authority inbox')->assertSee('Authority routing');
        $this->actingAs($this->admin)->get(self::MANAGE)->assertSee('Staff accounts')->assertSee('Resources');
    }
}
