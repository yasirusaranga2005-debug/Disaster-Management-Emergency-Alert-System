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

use Tests\TestCase;

class CatalogueTest extends TestCase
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

    private const BASE = '/admin/catalogue';
    private function send(array $patch=[], string $kind='district')
    {
        return $this->postJson(self::BASE.'/'.$kind,$patch+['confirmed'=>true,'reason'=>'Coursework test']);
    }

    private function add(string $name='Demo District',string $kind='district'): int
    {
        return $this->actingAs($this->admin)->send(['action'=>'add','name'=>$name],$kind)
            ->assertCreated()->assertJsonPath('version',1)->json('id');
    }

    private function toggle(int $id, int $version=0, string $action='disable',string $kind='district')
    {
        return $this->send(compact('action','id','version'),$kind);
    }

    private function authority(bool $active=true): int
    {
        return DB::table('authorities')->insertGetId([
            'district_id'=>$this->kandy,'name'=>'Demo','type'=>'Rescue','active'=>$active,
        ]);
    }

    public function test_guest_cannot_read_or_save(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->getJson(self::BASE.'/district/1')->assertUnauthorized();
        $this->send(['action'=>'add','name'=>'Demo'])->assertUnauthorized();
    }

    public function test_wrong_roles_inactive_and_unverified_users_are_denied(): void
    {
        foreach ([$this->reporter,$this->officer,$this->member('responder'),$this->member('admin',false),$this->member('admin',true,false)] as $user) {
            $this->actingAs($user)->get(self::BASE)->assertForbidden();
            $this->getJson(self::BASE)->assertForbidden();
            $this->getJson(self::BASE.'/district/1')->assertForbidden();
            $this->send(['action'=>'add','name'=>'Demo'])->assertForbidden();
        }
        $this->assertDatabaseCount('catalogue_changes',0);
    }

    public function test_navigation_and_list_scope(): void
    {
        $this->actingAs($this->admin)->get(self::BASE)->assertOk()->assertSee('Reporting lists')
            ->assertSee('id="cat-link"',false)->assertSee('Galle')->assertSee('Kandy');
        $this->getJson(self::BASE.'?kind=category')->assertOk()->assertJsonCount(1,'rows')
            ->assertJsonPath('rows.0.name','Flood')->assertJsonPath('rows.0.reports',1)
            ->assertDontSee($this->case->title)->assertDontSee($this->reporter->email);
        $this->actingAs($this->reporter)->get('/reports/create')->assertOk()->assertDontSee('id="cat-link"',false);
    }

    public function test_access_is_rechecked_on_every_request(): void
    {
        $this->actingAs($this->admin)->getJson(self::BASE)->assertOk();
        DB::table('users')->where('id',$this->admin->id)->update(['active'=>false]);
        $this->getJson(self::BASE)->assertForbidden();
        $this->send(['action'=>'add','name'=>'Demo District'])->assertForbidden();
    }

    public function test_district_and_type_feed_both_forms_without_assigning_a_team(): void
    {
        $this->add('Demo Eastern');
        $this->add('Coastal Test','category');
        $this->get('/admin/authorities')->assertOk()->assertSee('Demo Eastern')->assertSee('Coastal Test');
        $this->actingAs($this->reporter)->get('/reports/create')->assertOk()->assertSee('Demo Eastern')->assertSee('Coastal Test');
        $this->assertDatabaseCount('referrals',0);
        $this->assertDatabaseCount('routing_rules',0);
        $this->assertDatabaseCount('assignments',0);
        $this->assertNull(\App\Services\VerificationRouting::suggestion('Coastal Test','High'));
    }

    public function test_renaming_unused_created_entry_preserves_its_id_and_before_value(): void
    {
        $id = $this->add();
        $this->send(['action'=>'rename','id'=>$id,'version'=>1,'name'=>'Demo North'])
            ->assertOk()->assertJsonPath('version',2);
        $this->assertDatabaseHas('districts',['id'=>$id,'name'=>'Demo North']);
        $this->getJson(self::BASE.'/district/'.$id)->assertJsonPath('events.0.before','Demo District')
            ->assertJsonPath('events.0.after','Demo North')->assertJsonPath('events.1.action','Added')
            ->assertJsonPath('events.0.reason','Coursework test');
    }

    public function test_sinhala_and_normalized_duplicate_checks(): void
    {
        $id=$this->add('  Demo   North  ');
        $this->assertDatabaseHas('districts',['id'=>$id,'name'=>'Demo North']);
        $this->toggle($id,1)->assertOk();
        $this->send(['action'=>'add','name'=>'demo north'])->assertUnprocessable();
        $this->send(['action'=>'add','name'=>'මාතර පරීක්ෂාව'])->assertCreated();
        $this->assertDatabaseCount('catalogue_changes',3);
    }

    public function test_seeded_names_and_linked_custom_names_cannot_change(): void
    {
        $this->actingAs($this->admin);
        $this->send(['action'=>'rename','id'=>$this->kandy,'version'=>0,'name'=>'Updated'])->assertUnprocessable();
        $id=$this->add();
        $this->reportBy($this->reporter,'High',$id);
        $this->send(['action'=>'rename','id'=>$id,'version'=>1,'name'=>'Updated'])->assertUnprocessable();
        $this->assertDatabaseHas('districts',['id'=>$id,'name'=>'Demo District']);
    }

    public function test_disable_then_enable_changes_only_new_choices(): void
    {
        $id=$this->add('Demo Flood','category');
        $this->toggle($id,1,'disable','category')->assertOk();
        $this->actingAs($this->reporter)->get('/reports/create')->assertDontSee('Demo Flood');
        $this->actingAs($this->admin)->toggle($id,2,'enable','category')->assertOk();
        $this->actingAs($this->reporter)->get('/reports/create')->assertSee('Demo Flood');
        $this->assertDatabaseCount('catalogue_changes',3);
    }

    public function test_submission_using_a_stale_form_is_rejected(): void
    {
        $token=$this->actingAs($this->reporter)->get('/reports/create')->viewData('submissionToken');
        $this->actingAs($this->admin)->toggle($this->kandy)->assertOk();
        $this->actingAs($this->reporter)->postJson('/reports',[
            'submission_token'=>$token,'district_id'=>$this->kandy,'category_id'=>$this->category,
            'title'=>'Simulation','description'=>'Test','severity'=>'High','latitude'=>'6.5','longitude'=>'80.2',
        ])->assertUnprocessable()->assertJsonValidationErrors('district_id');
        $this->assertDatabaseCount('incidents',1);
    }

    public function test_open_report_blocks_deactivation_but_a_closed_record_is_preserved(): void
    {
        $this->actingAs($this->admin)->toggle($this->galle)->assertUnprocessable();
        $this->getJson(self::BASE.'/district/'.$this->galle)->assertJsonPath('open',1);
        DB::table('status_events')->insert([
            'incident_id'=>$this->case->id,'actor_id'=>$this->officer->id,'status'=>'Closed',
            'sequence_no'=>2,'recorded_at'=>now('UTC'),
        ]);
        $this->toggle($this->galle)->assertOk();
        $this->assertDatabaseHas('incidents',['id'=>$this->case->id,'district_id'=>$this->galle]);
        $this->assertDatabaseHas('districts',['name'=>'Galle','active'=>false]);
        $this->assertDatabaseCount('status_events',2);
    }

    public function test_last_active_entry_is_preserved(): void
    {
        $this->actingAs($this->admin);
        DB::table('districts')->where('id',$this->galle)->update(['active'=>false]);
        $this->toggle($this->kandy)->assertUnprocessable()->assertJsonValidationErrors('catalogue');
    }

    public function test_active_office_and_active_routing_rule_block_changes(): void
    {
        $office=$this->authority();
        $id=$this->add('Training storm','category');
        DB::table('routing_rules')->insert(['authority_id'=>$office,'category_id'=>$id,'active'=>true]);
        $this->toggle($this->kandy)->assertUnprocessable();
        $this->toggle($id,1,'disable','category')->assertUnprocessable();
        DB::table('routing_rules')->update(['active'=>false]);
        $this->toggle($id,1,'disable','category')->assertOk();
        $this->send(['action'=>'rename','id'=>$id,'version'=>2,'name'=>'Changed'],'category')->assertUnprocessable();
    }

    public function test_latest_resource_version_controls_district_availability(): void
    {
        $id = $this->add('Matara');
        $this->assertTrue(\App\Services\ResourceDirectory::demo($this->admin->id));
        $this->toggle($id,1)->assertUnprocessable();
        foreach (DB::table('resource_versions')->get() as $row) {
            DB::table('resource_versions')->insert(['revision'=>2,'active'=>0]+(array)$row);
        }
        $this->toggle($id,1)->assertOk();
        $this->assertDatabaseCount('resource_versions',8);
    }

    public function test_stale_version_and_double_click_cannot_apply_twice(): void
    {
        $id = $this->add();
        $this->toggle($id,1)->assertOk();
        $this->toggle($id,1)->assertConflict();
        $this->toggle($id,2)->assertUnprocessable();
        $this->toggle($id,2,'enable')->assertOk();
        $this->toggle($id,1)->assertConflict();
        $this->assertDatabaseCount('catalogue_changes',3);
    }

    public function test_validation_confirmation_and_column_whitelist(): void
    {
        $this->actingAs($this->admin);
        foreach ([['name'=>'<b>Untrusted</b>'],['name'=>'123'],['name'=>str_repeat('X',101)],
            ['reason'=>' '],['reason'=>str_repeat('x',501)],['confirmed'=>false],['actor_id'=>3],
            ['active'=>0],['version'=>1],['action'=>'delete'],['name'=>['array']]] as $bad) {
            $this->send($bad+['action'=>'add','name'=>'Example'])->assertUnprocessable();
        }
        $this->send(['action'=>'add','name'=>str_repeat('X',81)],'category')->assertUnprocessable();
        $this->post(self::BASE.'/district',['action'=>'add'])->assertStatus(415);
        $this->assertDatabaseCount('catalogue_changes',0);
    }

    public function test_invalid_paths_and_no_delete_endpoint(): void
    {
        $this->actingAs($this->admin)->getJson(self::BASE.'?kind[]=district')->assertUnprocessable();
        $this->getJson(self::BASE.'/district/999')->assertNotFound();
        $this->getJson(self::BASE.'/district/1?page=0')->assertUnprocessable();
        $this->postJson(self::BASE.'/users',[])->assertNotFound();
        $this->deleteJson(self::BASE.'/district/1')->assertStatus(405);
        $this->patchJson(self::BASE.'/district/1')->assertStatus(405);
    }

    public function test_history_is_paginated_and_preserves_the_actor(): void
    {
        $id = $this->add('Sample');
        for ($i=1;$i<=6;$i++) $this->toggle($id,$i,$i%2?'disable':'enable')->assertOk();
        $this->getJson(self::BASE.'/district/'.$id)->assertJsonCount(5,'events')
            ->assertJsonPath('events.0.version',7)->assertJsonPath('last',2);
        $this->getJson(self::BASE.'/district/'.$id.'?page=2')->assertJsonCount(2,'events')
            ->assertJsonPath('events.1.action','Added')->assertJsonPath('events.1.actor','Test Admin (#'.$this->admin->id.')');
    }

    public function test_history_cannot_be_updated_or_deleted_and_nonempty_rollback_is_blocked(): void
    {
        $this->add();
        foreach (['UPDATE catalogue_changes SET reason = NULL','DELETE FROM catalogue_changes'] as $sql) {
            try { DB::statement($sql); $this->fail('History changed'); }
            catch (\Illuminate\Database\QueryException $e) { $this->assertStringContainsString('append only',$e->getMessage()); }
        }
        $this->expectException(\RuntimeException::class);
        (require database_path('migrations/2026_12_26_000029_create_catalogue_changes_table.php'))->down();
    }

    public function test_a_history_failure_rolls_back_the_name_change(): void
    {
        DB::statement("CREATE TRIGGER test_fail_cc BEFORE INSERT ON catalogue_changes BEGIN SELECT RAISE(ABORT,'test only'); END");
        $this->actingAs($this->admin)->send(['action'=>'add','name'=>'Failed change'])->assertStatus(500);
        $this->assertDatabaseMissing('districts',['name'=>'Failed change']);
    }

    public function test_admin_audit_excludes_names_and_reasons(): void
    {
        $this->add('Training area');
        $this->get('/admin/monitoring?action=catalogue')->assertOk()
            ->assertSee('Reporting list changed')->assertSee('CATALOGUE-1')->assertSee('Test Admin')
            ->assertDontSee('Training area')->assertDontSee('Coursework test');
        $this->get('/admin/monitoring')->assertOk()->assertSee('CATALOGUE-1');
    }

}
