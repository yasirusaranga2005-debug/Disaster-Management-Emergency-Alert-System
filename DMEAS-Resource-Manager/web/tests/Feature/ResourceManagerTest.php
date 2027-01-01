<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\{DirectoryPlaces,ResourceDirectory};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http,Notification,Mail};
use Illuminate\Support\Str;
use Tests\TestCase;

final class ResourceManagerTest extends TestCase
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

    private const MANAGE = self::PAGE.'/manage';
    private const OFF = self::PAGE.'/deactivate';

    private function manage(array $query=[])
    {
        return $this->actingAs($this->admin)->get(self::MANAGE.($query?'?'.http_build_query($query):''));
    }

    private function routed(): array
    {
        $fields = ['resource_key'=>'R-'.strtoupper((string)Str::ulid()), 'revision'=>0,
            'name'=>'West Shelter', 'kind'=>'Shelter', 'district_id'=>$this->galle,
            'description'=>'Main entrance', 'latitude'=>'6.20', 'longitude'=>'80.40', 'active'=>1,
            'route_name'=>'West approach', 'route_points'=>"6.19,80.39\n6.2,80.4", 'approve'=>1];
        ResourceDirectory::save($this->admin->id,$fields);
        return $fields;
    }

    public function test_directory_omits_samples_even_when_searching_and_keeps_all_history(): void
    {
        config(['dmeas_directory.show_examples'=>true]);
        ResourceDirectory::demo($this->admin->id);
        $this->add('Demo Road Hospital C');
        $this->add('Karapitiya Hospital');
        $this->manage()->assertOk()->assertSee('Karapitiya Hospital')->assertViewHas('total',1)
            ->assertDontSee('Demo Road Hospital C')->assertDontSee('Demo Shelter A')
            ->assertDontSee('Hidden sample')->assertDontSee('Load Matara demo')->assertDontSee('Coursework simulation');
        config(['dmeas_directory.show_examples'=>false]);
        $this->manage(['q'=>'Demo'])->assertOk()->assertSee('No matching resources')->assertViewHas('total',0);
        $this->assertDatabaseCount('resource_versions',6);
    }

    public function test_directory_opens_without_import_panel_or_editor(): void
    {
        $this->manage()->assertOk()->assertSee('Import Resources')->assertSee('Add new')->assertSee('No resources yet')
            ->assertSee('Search')->assertSee('Resource type')->assertSee('All districts')->assertSee('All statuses')
            ->assertDontSee('Review public facilities')->assertDontSee('Publish selected')->assertDontSee('Destination latitude');
        $this->manage(['panel'=>'new'])->assertOk()->assertSee('Add resource')->assertSee('Public description')
            ->assertSee('Destination latitude')->assertSee('Save version')->assertDontSee('Publish selected');
        $this->assertDatabaseCount('resource_versions',0);
    }

    public function test_import_separates_matches_and_preserves_the_remaining_galle_choice(): void
    {
        $this->add('Karapitiya Hospital');
        $this->submit(array_slice($this->keys,0,4))->assertRedirect();
        $screen=$this->manage(['panel'=>'import'])->assertOk()->assertSee('1 available to add')
            ->assertSee('Galle Fire Brigade')->assertSee('Already added')->assertSee('Possible match')
            ->assertSee('Karapitiya Hospital')->assertSee('Publish selected')->assertSee('Location source');
        $this->assertSame(1,substr_count($screen->getContent(),'name="places[]"'));
        $screen->assertSee('name="places[]" value="'.$this->keys[4].'"',false);
        $this->assertDatabaseCount('resource_versions',5);
        $this->submit([$this->keys[4]])->assertRedirect();
        $this->manage(['panel'=>'import'])->assertOk()->assertSee('0 available to add')->assertDontSee('Publish selected');
        $this->assertDatabaseCount('resource_versions',6);
    }

    public function test_search_district_type_and_status_intersect(): void
    {
        $this->submit()->assertRedirect();
        $this->manage(['q'=>'sTaTION','district'=>$this->galle,'type'=>'Response unit','status'=>'active'])
            ->assertOk()->assertViewHas('total',1)->assertSee('Galle Police Station')
            ->assertDontSee('Galle Fire Brigade')->assertDontSee('Matara Police Station');
        $this->manage(['type'=>'Hospital'])->assertViewHas('total',2)->assertDontSee('Matara Police Station');
        $this->manage(['type'=>'Police'])->assertViewHas('total',2)->assertDontSee('Galle Fire Brigade');
        $this->manage(['type'=>'Fire & rescue'])->assertViewHas('total',2)->assertSee('Galle Fire Brigade');
        $this->manage(['type'=>'Response unit'])->assertViewHas('total',4);
        $this->manage(['status'=>'inactive'])->assertViewHas('total',0);
        $this->manage()->assertViewHas('total',6);
    }

    public function test_pagination_keeps_filters_and_excludes_samples_from_totals(): void
    {
        foreach (range(1,13) as $n) $this->add(sprintf('Clinic %02d',$n));
        $this->add('Demo Clinic');
        $this->manage(['q'=>'Clinic'])->assertOk()->assertViewHas('total',13)->assertSee('Clinic 01')
            ->assertDontSee('Clinic 13')->assertSee('q=Clinic&amp;page=2',false);
        $this->manage(['q'=>'Clinic','page'=>2])->assertOk()->assertSee('Clinic 13')->assertDontSee('Clinic 01');
    }

    public function test_bad_filter_values_are_rejected_and_search_input_is_escaped(): void
    {
        foreach (['q'=>['x'],'district'=>999,'type'=>'unknown','status'=>'bad','page'=>'-1'] as $key=>$value) {
            $this->manage([$key=>$value])->assertStatus(400);
        }
        $this->manage(['q'=>'<b>north</b>'])->assertOk()->assertSee('<b>north</b>')->assertDontSee('<b>north</b>',false);
        $this->manage(['panel'=>'deactivate'])->assertNotFound();
    }

    public function test_guests_and_other_roles_cannot_review_imports_or_deactivate(): void
    {
        $key=$this->routed()['resource_key'];
        $this->postJson(self::OFF)->assertUnauthorized();
        foreach ([$this->civilian,$this->member('officer'),$this->member('responder'),
            $this->member('admin',false),$this->member('admin',true,false)] as $user) {
            $this->actingAs($user)->getJson(self::MANAGE.'?panel=import')->assertForbidden();
            $this->getJson(self::MANAGE.'?edit='.$key.'&panel=deactivate')->assertForbidden();
            $this->postJson(self::OFF,['resource_key'=>$key,'confirmed'=>1,'revision'=>1])->assertForbidden();
        }
        $this->assertDatabaseCount('resource_versions',1);
    }

    public function test_opening_deactivation_or_cancelling_does_not_change_any_rows(): void
    {
        $key=$this->routed()['resource_key'];
        $this->manage(['panel'=>'deactivate','edit'=>$key])->assertOk()->assertSee('West Shelter')
            ->assertSee('Confirm deactivation')->assertSee('Cancel')->assertSee('draft');
        $this->manage()->assertOk()->assertSee('Deactivate');
        $this->postJson(self::OFF,['resource_key'=>$key,'revision'=>1])->assertUnprocessable();
        $this->postJson(self::OFF,['resource_key'=>$key,'revision'=>1,'confirmed'=>0])->assertUnprocessable();
        $this->assertDatabaseCount('resource_versions',1);
        $this->assertDatabaseHas('resource_versions',['resource_key'=>$key,'active'=>1,'approved'=>1]);
    }

    public function test_deactivation_preserves_history_and_a_draft_then_edit_can_reactivate(): void
    {
        $saved=$this->routed();
        $key=$saved['resource_key'];
        $this->actingAs($this->admin)->post(self::OFF,['resource_key'=>$key,'revision'=>1,'confirmed'=>1,
            'name'=>'Altered','active'=>1,'approve'=>1,'latitude'=>0])->assertRedirect(self::MANAGE);
        $this->assertDatabaseHas('resource_versions',['resource_key'=>$key,'revision'=>1,'approved'=>1,'active'=>1]);
        $this->assertDatabaseHas('resource_versions',['resource_key'=>$key,'revision'=>2,'active'=>0,'approved'=>0,
            'route_points'=>$saved['route_points'],'name'=>$saved['name'],'reviewed_by'=>$this->admin->id]);
        $this->getJson(self::PAGE.'/updates')->assertJsonCount(0,'items');
        $this->manage(['status'=>'inactive'])->assertViewHas('total',1)->assertSee('West Shelter')->assertDontSee('Deactivate');
        $this->manage(['status'=>'active'])->assertViewHas('total',0);
        $this->manage(['edit'=>$key])->assertSee('Version history (2)')->assertSee('Draft route');
        $this->post(self::PAGE.'/save',['revision'=>2,'approve'=>0,'active'=>1]+$saved)->assertRedirect()->assertSessionHasNoErrors();
        $this->manage(['status'=>'active'])->assertViewHas('total',1);
        $this->assertDatabaseHas('resource_versions',['resource_key'=>$key,'revision'=>3,'active'=>1,'approved'=>0]);
        $this->getJson(self::PAGE.'/updates')->assertJsonCount(1,'items')->assertJsonPath('items.0.route',null);
    }

    public function test_outdated_and_repeated_deactivation_cannot_overwrite_a_newer_version(): void
    {
        $saved=$this->routed();
        $key=$saved['resource_key'];
        $this->manage(['edit'=>$key,'panel'=>'deactivate'])->assertOk();
        ResourceDirectory::save($this->admin->id,['revision'=>1,'name'=>'West Shelter Two']+$saved);
        $data=['resource_key'=>$key,'confirmed'=>1,'revision'=>1];
        $this->postJson(self::OFF,$data)->assertStatus(409);
        $this->postJson(self::OFF,['revision'=>2]+$data)->assertRedirect();
        $this->postJson(self::OFF,['revision'=>3]+$data)->assertStatus(409);
        $this->assertDatabaseHas('resource_versions',['revision'=>3,'name'=>'West Shelter Two','active'=>0]);
        $this->assertDatabaseCount('resource_versions',3);
    }

    public function test_unknown_keys_and_sample_records_cannot_be_deactivated_from_the_directory(): void
    {
        $this->add('Demo Road Hospital C');
        $key=DB::table('resource_versions')->value('resource_key');
        foreach ([$key,'MISSING'] as $k) {
            $this->manage(['edit'=>$k,'panel'=>'deactivate'])->assertNotFound();
            $this->postJson(self::OFF,['resource_key'=>$k,'revision'=>1,'confirmed'=>1])->assertNotFound();
        }
        $this->assertDatabaseCount('resource_versions',1);
    }

    public function test_inactive_entry_still_blocks_duplicate_import(): void
    {
        $key=$this->keys[3];
        $this->submit([$key])->assertRedirect();
        $this->post(self::OFF,['resource_key'=>$key,'revision'=>1,'confirmed'=>1])->assertRedirect();
        $this->manage(['panel'=>'import'])->assertOk()->assertSee('Already added')->assertSee('5 available to add');
        $this->submit([$key])->assertUnprocessable();
        $this->assertDatabaseCount('resource_versions',2);
    }
}
