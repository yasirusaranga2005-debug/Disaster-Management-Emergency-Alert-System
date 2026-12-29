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

class LocalAlertTest extends TestCase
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

    public function test_navigation_on_all_civilian_pages_and_collision_free_officer_menu(): void
    {
        $this->actingAs($this->reporter);
        foreach (['/dashboard/civilian', '/my-reports', '/reports/create', '/alerts'] as $url) {
            $this->get($url)->assertOk()->assertSee('Local alerts')->assertSee('id="la-bell"', false)
                ->assertSee('dmeas-alerts.js');
        }
        $this->actingAs($this->officer)->get('/dashboard/officer')->assertOk()
            ->assertSee('Authority inbox')->assertSee('Authority routing')->assertDontSee('id="la-bell"', false);
        $this->get(self::QUEUE)->assertSee('in-app alerts')->assertDontSee('It does not send public alerts');
    }

    public function test_no_location_and_no_backfill(): void
    {
        $this->submit()->assertCreated();
        $this->enable($this->reporter);
        $this->get('/alerts')->assertOk()->assertSee('No alerts yet')->assertDontSee($this->case->reference);
        $this->assertDatabaseCount('local_alerts', 0);
    }

    public function test_inside_receives_one_alert_even_without_an_authority(): void
    {
        $near = $this->member('civilian');
        $this->enable($near);
        $this->enable($this->member('civilian'), ['latitude'=>'5.980000']);
        $this->assertDatabaseCount('local_alerts', 0);
        $this->submit()->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '0');
        $this->assertDatabaseCount('local_alerts', 1);
        $this->assertDatabaseHas('local_alerts', ['user_id'=>$near->id, 'read_sequence'=>0]);
        $this->actingAs($near)->get('/alerts')->assertOk()->assertSee('Earthquake in Matara')
            ->assertSee('1,500 m')->assertSee('High severity')->assertSee($this->case->reference);
        $this->getJson('/alerts/updates')->assertOk()->assertJsonPath('unread', 1)
            ->assertJsonPath('latest.status', 'Verified');
        Notification::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_actual_radius_wins_over_suggestion_and_client_values(): void
    {
        config(['affected_areas.Earthquake.High' => 2000]);
        $this->enable($this->reporter, ['latitude' => '5.965000']);
        $this->submit(['centre_latitude'=>5.965, 'suggested_radius_m'=>20000, 'recipients'=>[$this->reporter->id]])
            ->assertCreated();
        $this->assertDatabaseHas('verified_zones', ['suggested_radius_m'=>2000]);
        $this->assertDatabaseCount('local_alerts', 0);
    }

    public function test_multiple_authorities_and_retries_still_produce_one_alert(): void
    {
        foreach (['Demo A', 'Demo B'] as $name) {
            $this->actingAs($this->admin)->post('/admin/authorities', [
                'district_id' => $this->matara, 'name' => $name,
                'type'=>'Rescue', 'active'=>'1', 'categories'=>[$this->category], 'officers'=>[$this->officer->id],
            ])->assertRedirect('/admin/authorities');
        }
        $this->enable($this->reporter);
        $this->submit()->assertCreated()->assertHeader('X-DMEAS-Referral-Count', '2');
        $this->submit()->assertStatus(409);
        $this->assertDatabaseCount('referrals', 2);
        $this->assertDatabaseCount('local_alerts', 1);
    }

    public function test_rejection_or_forbidden_decision_creates_no_alert(): void
    {
        $this->enable($this->reporter);
        $this->submit([], $this->reporter)->assertForbidden();
        $this->actingAs($this->officer)->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', [
            'decision'=>'Rejected', 'reason'=>'Private reason',
        ])->assertCreated();
        $this->assertDatabaseCount('local_alerts', 0);
        $this->actingAs($this->reporter)->get('/alerts')->assertDontSee('Private reason');
    }

    public function test_guest_and_non_civilian_accounts_are_denied_on_every_route(): void
    {
        $this->getJson('/alerts/updates')->assertUnauthorized();
        foreach ([$this->admin, $this->officer, $this->member('responder'),
            $this->member('civilian', false), $this->member('civilian', true, false)] as $user) {
            $this->actingAs($user);
            $this->get('/alerts')->assertForbidden();
            $this->getJson('/alerts/updates?panel=list')->assertForbidden();
            $this->post('/alerts/location')->assertForbidden();
            $this->post('/alerts/stop')->assertForbidden();
            $this->post('/alerts/1/read')->assertForbidden();
        }
    }

    public function test_location_is_validated_and_requires_explicit_consent(): void
    {
        $this->actingAs($this->reporter);
        $this->postJson('/alerts/location', ['latitude'=>6,'longitude'=>80])
            ->assertUnprocessable()->assertJsonValidationErrors('consent');
        foreach ([['-90.001', 181], ['5.1234567','80.1234567'], [[], 'NaN']] as [$lat, $lon]) {
            $this->postJson('/alerts/location', ['latitude'=>$lat,'longitude'=>$lon,'consent'=>1])
                ->assertUnprocessable()->assertJsonValidationErrors(['latitude','longitude']);
        }
        $this->assertDatabaseCount('alert_locations', 0);
    }

    public function test_changing_point_replaces_old_position_and_cannot_choose_someone_else(): void
    {
        $this->enable($this->reporter, ['user_id'=>$this->officer->id, 'expires_at'=>'2099-01-01']);
        $this->assertDatabaseHas('alert_locations', ['user_id'=>$this->reporter->id, 'expires_at'=>'2026-12-24 14:30:00.000000']);
        $this->enable($this->reporter, ['longitude'=>'80.620000']);
        $this->assertDatabaseCount('alert_locations', 1);
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 0);
    }

    public function test_exact_expiry_excludes_location_before_cleanup(): void
    {
        $this->enable($this->reporter);
        $this->travel(60)->minutes();
        $this->getJson('/alerts/updates')->assertJsonPath('until', null);
        $other = $this->member('civilian');
        $this->enable($other);
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 1);
        $this->assertDatabaseHas('local_alerts', ['user_id'=>$other->id]);
        $this->assertSame(1, LocalAlerts::purge());
        $this->assertDatabaseCount('alert_locations', 1);
    }

    public function test_one_second_before_expiry_is_included(): void
    {
        $this->enable($this->reporter);
        $this->travel(3599)->seconds();
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 1);
    }

    public function test_withdrawal_removes_only_own_point(): void
    {
        $other = $this->member('civilian');
        $this->enable($other);
        $this->enable($this->reporter);
        $this->post('/alerts/stop', ['user_id'=>$other->id])->assertRedirect('/alerts');
        $this->assertDatabaseMissing('alert_locations',['user_id'=>$this->reporter->id]);
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 1);
        $this->assertDatabaseHas('local_alerts', ['user_id'=>$other->id]);
    }

    public function test_role_activity_and_verification_are_rechecked_at_delivery(): void
    {
        foreach (['active'=>false, 'role_id'=>$this->admin->role_id, 'email_verified_at'=>null] as $column=>$value) {
            $user = $this->member('civilian');
            $this->enable($user);
            DB::table('users')->where('id', $user->id)->update([$column=>$value]);
        }
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 0);
    }

    public function test_alert_and_live_json_do_not_expose_private_information(): void
    {
        $civilian = $this->member('civilian');
        $this->enable($civilian);
        $this->submit()->assertCreated();
        $this->event('Under Investigation', 3);
        $this->actingAs($civilian);
        foreach (['/alerts','/alerts/updates','/alerts/updates?panel=list'] as $url) {
            $this->get($url)->assertOk()->assertHeader('Cache-Control','no-store, private')
                ->assertDontSee($this->case->title)->assertDontSee($this->case->description)
                ->assertDontSee('5.949139')->assertDontSee('5.955')->assertDontSee($this->reporter->email)
                ->assertDontSee('Private note')->assertDontSee('Test Officer');
        }
    }

    public function test_other_user_cannot_see_or_mark_alert_even_with_its_id(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $id = DB::table('verifications')->value('id');
        $this->actingAs($this->member('civilian'));
        $this->get('/alerts')->assertDontSee($this->case->reference);
        $this->getJson('/alerts/updates?panel=list')->assertJsonPath('unread',0)->assertDontSee($this->case->reference);
        $this->postJson("/alerts/$id/read",['sequence'=>2, 'user_id'=>$this->reporter->id])->assertNotFound();
        $this->assertDatabaseHas('local_alerts',['read_sequence'=>0]);
    }

    public function test_read_is_idempotent_and_newer_status_stays_unread(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $url = '/alerts/'.DB::table('verifications')->value('id').'/read';
        $this->actingAs($this->reporter);
        $this->postJson($url,['sequence'=>99])->assertStatus(409);
        $this->postJson($url,['sequence'=>2])->assertOk();
        $this->getJson('/alerts/updates')->assertJsonPath('unread',0);
        $this->event('Under Investigation', 3);
        $this->postJson($url,['sequence'=>2])->assertOk();
        $this->getJson('/alerts/updates')->assertJsonPath('unread',1);
        $this->post($url,['sequence'=>3])->assertRedirect();
        $this->postJson($url,['sequence'=>2])->assertOk();
        $this->assertDatabaseHas('local_alerts', ['read_sequence'=>3]);
        $this->get('/alerts?box=unread')->assertSee('You’re up to date');
    }

    public function test_reconnect_and_closed_history_after_removal(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->actingAs($this->reporter)->post('/alerts/stop')->assertRedirect();
        $this->event('Under Investigation', 3);
        $this->event('Situation Under Control', 4);
        $this->event('Closed', 5);
        $this->getJson('/alerts/updates?panel=list')->assertJsonPath('unread',1)->assertSee('Situation Under Control');
        $this->get('/alerts?box=closed')->assertSee($this->case->reference)->assertSeeInOrder([
            'Status history', 'Verified', 'Under Investigation', 'Situation Under Control', 'Closed',
        ]);
        $this->assertDatabaseCount('local_alerts', 1);
    }

    public function test_page_size_filters_and_limits(): void
    {
        $this->enable($this->reporter);
        $first = $this->case->reference;
        for ($i = 0; $i < 7; $i++) {
            if ($i) {
                $this->case = $this->reportBy($this->reporter);
            }
            $this->submit()->assertCreated();
        }
        $this->actingAs($this->reporter);
        $this->get('/alerts')->assertSee('Page 1 of 2')->assertDontSee($first);
        $this->get('/alerts?page=200')->assertSee('Page 2 of 2')->assertSee($first);
        $this->getJson('/alerts/updates?panel=list&box=invalid')->assertUnprocessable();
        $this->getJson('/alerts/updates?panel=list&page=0')->assertUnprocessable();
    }

    public function test_decision_rolls_back_on_failed_delivery(): void
    {
        $this->enable($this->reporter);
        DB::statement("CREATE TRIGGER stop_delivery BEFORE INSERT ON local_alerts
            BEGIN SELECT RAISE(ABORT, 'Simulated delivery failure'); END");
        $this->submit()->assertStatus(500);
        foreach (['local_alerts','verifications','verified_zones','referrals'] as $table) {
            $this->assertDatabaseCount($table,0);
        }
        $this->assertDatabaseCount('status_events',1);
    }

    public function test_demo_runs_from_civilian_submission_to_officer_closure(): void
    {
        $near = $this->member('civilian');
        $this->enable($near);
        $this->enable($this->reporter, ['latitude'=>'5.965000']);
        $this->actingAs($this->admin)->post('/admin/authorities', [
            'district_id'=>$this->matara, 'name'=>'Demo Matara Response', 'type'=>'Rescue', 'active'=>'1',
            'categories'=>[$this->category], 'officers'=>[$this->officer->id],
        ])->assertRedirect('/admin/authorities');
        $form = $this->actingAs($this->reporter)->get('/reports/create')->assertOk();
        $report = $this->postJson('/reports', [
            'submission_token'=>$form->viewData('submissionToken'), 'title'=>'TEST 005',
            'category_id'=>$this->category, 'district_id'=>$this->matara,
            'description'=>'Classroom simulation only', 'severity'=>'High',
            'latitude'=>'5.949139', 'longitude'=>'80.540771',
        ])->assertCreated();
        $this->case = Incident::where('reference', $report->json('reference'))->sole();
        $this->assertDatabaseCount('local_alerts', 0);
        $this->submit()->assertCreated();
        $id = DB::table('verifications')->where('incident_id', $this->case->id)->value('id');
        $this->actingAs($near)->getJson('/alerts/updates')->assertJsonPath('unread', 1);
        $this->postJson("/alerts/$id/read", ['sequence'=>2])->assertOk();
        $this->actingAs($this->reporter)->getJson('/alerts/updates')->assertJsonPath('unread', 0);
        foreach (['Under Investigation','Situation Under Control','Closed'] as $i => $status) {
            $this->actingAs($this->officer)->postJson("/officer/verifications/$id/situation", [
                'sequence'=>$i+2, 'version'=>$i, 'status'=>$status,
            ])->assertCreated();
            $this->actingAs($near)->getJson('/alerts/updates')->assertJsonPath('unread', 1)
                ->assertJsonPath('latest.status', $status);
        }
        $this->get('/alerts?box=closed')->assertSee($this->case->reference);
        $this->assertDatabaseCount('local_alerts', 1);
    }

    public function test_recipient_batch_boundary_does_not_skip_or_repeat_people(): void
    {
        $role = $this->reporter->role_id;
        $base = ['role_id'=>$role, 'name'=>'Batch Demo', 'active'=>true, 'email_verified_at'=>now('UTC'),
            'password'=>'test only', 'created_at'=>now('UTC'), 'updated_at'=>now('UTC')];
        $users = [];
        $points = [];
        for ($i = 1; $i <= 251; $i++) {
            $users[] = ['id'=>$i+400, 'email'=>"batch$i@example.test"] + $base;
            $points[] = ['user_id'=>$i+400, 'latitude'=>5.950, 'longitude'=>80.54,
                'selected_at'=>'2026-12-24 13:10:00.000000', 'expires_at'=>'2026-12-24 14:10:00.000000'];
        }
        foreach (array_chunk($users, 90) as $batch) {
            DB::table('users')->insert($batch);
        }
        foreach (array_chunk($points, 90) as $batch) {
            DB::table('alert_locations')->insert($batch);
        }
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts', 251);
        $this->assertDatabaseHas('local_alerts', ['user_id'=>651]);
    }
}