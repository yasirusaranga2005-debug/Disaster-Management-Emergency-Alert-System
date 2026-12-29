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

class CommunicationTest extends TestCase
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
    private const ROUTING = '/officer/routing';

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

    private function url(int $verification): string
    {
        return self::ROUTING.'/'.$verification.'/referrals';
    }

    private function refer(int $verification, int $authority, int $version = 1)
    {
        return $this->actingAs($this->officer)->postJson($this->url($verification), [
            'authority_id' => $authority, 'version' => $version,
        ]);
    }

    private const TEAMS = '/admin/teams';
    private const BOARD = '/officer/assignments';
    private const MINE = '/responder/assignments';
    private User $responder;
    private int $agency;
    private int $referral;
    private int $team;

    private function prepareJob(): void
    {
        $this->responder = $this->member('responder');
        $this->agency = $this->add();
        $this->assertDatabaseHas('referrals', [
            'verification_id' => $this->verify(), 'authority_id' => $this->agency,
        ]);
        $this->referral = DB::table('referrals')->value('id');
        $this->actingAs($this->admin)->post(self::TEAMS, [
            'name'=>'Coastal Rescue 01','authority_id'=>$this->agency,
            'active'=>1,'members'=>[$this->responder->id],
        ])->assertRedirect(self::TEAMS)->assertSessionHasNoErrors();
        $this->team = DB::table('response_teams')->value('id');
    }

    private function assign(int $version = 1, ?User $actor = null, ?int $ref = null)
    {
        $ref ??= $this->referral;
        return $this->actingAs($actor ?? $this->officer)->from(self::BOARD)
            ->postJson('/officer/referrals/'.$ref.'/assign',[
                'team_id'=>$this->team,'version'=>$version,'authority_version'=>1,
            ]);
    }

    private function release(int $job, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->officer)->from(self::BOARD)
            ->postJson('/assignments/'.$job.'/release');
    }

    private function start(): int
    {
        $this->prepareJob();
        $this->assign()->assertRedirect();
        return (int)DB::table('assignments')->value('id');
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
    private const SEND='/messages/send';
    private const FEED='/messages/updates';
    private const COUNT='/messages/unread';
    private const READ='/messages/read';

    private function data(string $target, string $body='Demo team update'): array
    {
        return ['target'=>$target,'body'=>$body,'request_key'=>(string)Str::uuid(),'confirm'=>true];
    }

    private function sendAs(User $who, string $target, string $body='Demo team update')
    {
        return $this->actingAs($who)->postJson(self::SEND,$this->data($target,$body));
    }

    private function alertPoint(User $who): void
    {
        $this->actingAs($who)->post('/alerts/location',[
            'consent'=>'1','latitude'=>'6.032000','longitude'=>'80.216000',
        ])->assertSessionHasNoErrors();
    }

    private function link(User $officer): void
    {
        DB::table('officer_authorities')->insert([
            'user_id'=>$officer->id,'authority_id'=>$this->agency,'active'=>true,
        ]);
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

    public function test_guests_and_admin_cannot_open_communication(): void
    {
        foreach (['/messages',self::FEED,self::COUNT] as $url) $this->getJson($url)->assertUnauthorized();
        $this->postJson(self::SEND)->assertUnauthorized();
        $this->postJson(self::READ)->assertUnauthorized();
        $this->actingAs($this->admin)->get('/messages')->assertForbidden();
        $this->getJson(self::COUNT)->assertForbidden();
        $this->sendAs($this->admin,'chat:1')->assertForbidden();
    }

    public function test_active_verified_staff_and_civilians_have_distinct_menus(): void
    {
        $this->start();
        foreach ([$this->officer,$this->responder] as $u) {
            $this->actingAs($u)->get('/messages')->assertOk()->assertSee('Assignment chat')
                ->assertSee('cm-link')->assertSee('dmeas-communication.js')->assertSee('Resources');
        }
        $this->actingAs($this->reporter)->get('/messages')->assertOk()
            ->assertSee('Announcements')->assertDontSee('Assignment chat')->assertDontSee('cm-target');
        foreach ([$this->member('officer',false),$this->member('responder',true,false),
                  $this->member('civilian',false)] as $u) {
            $this->actingAs($u)->getJson(self::FEED)->assertForbidden();
            $this->getJson(self::COUNT)->assertForbidden();
        }
    }

    public function test_future_assignment_has_no_conversation_yet(): void
    {
        $this->prepareJob();
        $this->actingAs($this->officer)->getJson(self::FEED)->assertOk()
            ->assertJsonCount(0,'rooms')->assertJsonCount(0,'choices')->assertJsonCount(0,'posts');
        $this->sendAs($this->officer,'chat:999')->assertNotFound();
    }

    public function test_assignment_chat_is_two_way_and_does_not_advance_incident_status(): void
    {
        $id=$this->start();
        $this->sendAs($this->officer,'chat:'.$id,'Ready for drill?')->assertCreated();
        $this->getJson(self::COUNT)->assertJsonPath('unread',0);
        $this->actingAs($this->responder)->getJson(self::FEED)->assertOk()
            ->assertJsonPath('rooms.0.unread',1)->assertJsonPath('room',(string)$id)
            ->assertJsonPath('posts.0.body','Ready for drill?')->assertJsonPath('posts.0.by',$this->officer->name)
            ->assertJsonPath('posts.0.time','25 Dec 2026, 13:30:00')->assertJsonPath('posts.0.unread',true)
            ->assertJsonPath('posts.0.reference',$this->case->reference)->assertHeader('Cache-Control','no-store, private');
        $this->sendAs($this->responder,'chat:'.$id,'සූදානම්')->assertCreated();
        $this->actingAs($this->officer)->getJson(self::FEED)->assertJsonCount(2,'posts')
            ->assertJsonPath('posts.0.body','සූදානම්')->assertJsonPath('unread',1)->assertJsonPath('announcements',0);
        $this->assertDatabaseCount('communication_receipts',4);
        $this->assertDatabaseCount('status_events',2);
        $this->assertDatabaseCount('assignment_events',0);
    }

    public function test_other_staff_cannot_join_by_guessing_an_assignment(): void
    {
        $id=$this->start();
        $this->sendAs($this->responder,'chat:'.$id)->assertCreated();
        $other=$this->member('officer');
        $this->link($other);
        foreach ([$other,$this->member('responder')] as $u) {
            $this->actingAs($u)->getJson(self::FEED)->assertJsonCount(0,'rooms')->assertJsonCount(0,'posts');
            $this->getJson(self::FEED.'?room='.$id)->assertNotFound();
            $this->sendAs($u,'chat:'.$id)->assertNotFound();
            $this->postJson(self::READ,['ids'=>[1]])->assertNotFound();
        }
        $this->sendAs($other,'team:'.$id)->assertNotFound();
        $this->sendAs($other,'office:'.$this->referral)->assertNotFound();
    }

    public function test_only_the_officer_can_publish_and_must_confirm(): void
    {
        $id=$this->start();
        foreach (['team:'.$id,'office:'.$this->referral,'civilian:1'] as $to) {
            $this->sendAs($this->responder,$to)->assertForbidden();
            $this->actingAs($this->officer)->postJson(self::SEND,['confirm'=>false]+$this->data($to))
                ->assertUnprocessable()->assertJsonValidationErrors('confirm');
        }
        $this->sendAs($this->reporter,'chat:'.$id)->assertForbidden();
        $this->getJson(self::FEED.'?tab=chat')->assertForbidden();
        $this->assertDatabaseCount('communication_posts',0);
    }

    public function test_team_announcements_have_independent_read_state_for_each_member(): void
    {
        $id=$this->start();
        $other=$this->member('responder');
        DB::table('team_members')->insert(['user_id'=>$other->id,'team_id'=>$this->team,'joined_at'=>now('UTC')]);
        $this->sendAs($this->officer,'team:'.$id)->assertCreated();
        $this->actingAs($this->responder)->getJson(self::FEED)->assertJsonCount(0,'posts')->assertJsonPath('announcements',1);
        $post=$this->getJson(self::FEED.'?tab=news')->assertJsonPath('posts.0.audience','Team · Coastal Rescue 01')->json('posts.0.id');
        $this->postJson(self::READ,['ids'=>[$post]])->assertOk();
        $this->getJson(self::COUNT)->assertJsonPath('unread',0);
        $this->actingAs($other)->getJson(self::COUNT)->assertJsonPath('unread',1);
        $this->actingAs($this->reporter)->getJson(self::FEED)->assertJsonCount(0,'posts');
    }

    public function test_a_batch_containing_an_unowned_post_cannot_mark_any_as_read(): void
    {
        $id=$this->start();
        $this->sendAs($this->officer,'chat:'.$id)->assertCreated();
        $post=DB::table('communication_posts')->value('id');
        $this->actingAs($this->responder)->postJson(self::READ,['ids'=>[$post,9876]])->assertNotFound();
        $this->getJson(self::COUNT)->assertJsonPath('unread',1);
        $this->postJson(self::READ,['ids'=>[$post,$post]])->assertUnprocessable();
        $this->postJson(self::READ,['ids'=>[$post]])->assertOk();
        $read=DB::table('communication_receipts')->where('user_id',$this->responder->id);
        $first=$read->value('read_at');
        $this->travel(1)->minutes();
        $this->postJson(self::READ,['ids'=>[$post]])->assertOk();
        $this->assertNotNull($first);
        $this->assertSame($first,$read->value('read_at'));
    }

    public function test_releasing_and_reassigning_the_same_team_starts_a_fresh_conversation(): void
    {
        $id=$this->start();
        $this->sendAs($this->officer,'chat:'.$id)->assertCreated();
        $this->sendAs($this->officer,'team:'.$id)->assertCreated();
        $this->release($id)->assertRedirect();
        $this->actingAs($this->responder)->getJson(self::COUNT)->assertJsonPath('unread',0);
        $this->getJson(self::FEED.'?room='.$id)->assertNotFound();
        $this->assign(3)->assertRedirect();
        $this->sendAs($this->responder,'chat:'.$id)->assertNotFound();
        $this->getJson(self::FEED)->assertJsonCount(1,'rooms')->assertJsonCount(0,'posts');
        $this->getJson(self::FEED.'?tab=news')->assertJsonCount(0,'posts');
        $this->assertDatabaseCount('communication_posts',2);
        $this->assertDatabaseCount('communication_receipts',4);
    }

    public function test_membership_and_authority_revocation_restrict_live_access(): void
    {
        $id=$this->start();
        $this->sendAs($this->officer,'chat:'.$id)->assertCreated();
        $this->travel(1)->minutes();
        DB::table('team_members')->where('team_id',$this->team)->update(['left_at'=>now('UTC')]);
        $this->actingAs($this->responder)->getJson(self::FEED)->assertJsonCount(0,'posts');
        $this->sendAs($this->responder,'chat:'.$id)->assertNotFound();
        DB::table('officer_authorities')->where('user_id',$this->officer->id)->update(['active'=>false]);
        $this->sendAs($this->officer,'chat:'.$id)->assertNotFound();
        $this->getJson(self::FEED)->assertJsonCount(0,'rooms');
    }

    public function test_authority_announcement_only_reaches_other_eligible_linked_officers(): void
    {
        $this->start();
        $peer=$this->member('officer');
        $unverified=$this->member('officer',true,false);
        $this->link($peer);
        $this->link($unverified);
        $this->sendAs($this->officer,'office:'.$this->referral)->assertCreated();
        $this->assertDatabaseCount('communication_receipts',2);
        $this->actingAs($peer)->getJson(self::FEED.'?tab=news')->assertJsonPath('unread',1)
            ->assertJsonPath('posts.0.audience','Authority · Demo Galle Rescue');
        $this->actingAs($this->member('officer'))->getJson(self::COUNT)->assertJsonPath('unread',0);
        DB::table('officer_authorities')->where('user_id',$peer->id)->update(['active'=>false]);
        $this->actingAs($peer)->getJson(self::FEED.'?tab=news')->assertJsonCount(0,'posts');
        $this->postJson(self::READ,['ids'=>[1]])->assertNotFound();
    }

    public function test_civilian_announcements_use_prior_alert_delivery_and_minimise_fields(): void
    {
        $this->alertPoint($this->reporter);
        $this->start();
        $outside=$this->member('civilian');
        $this->alertPoint($outside);
        $this->travel(2)->hours();
        $target='civilian:'.DB::table('verifications')->value('id');
        $this->sendAs($this->member('officer'),$target)->assertNotFound();
        $this->sendAs($this->officer,$target,'Demo update')->assertCreated();
        $this->actingAs($this->reporter)->getJson(self::FEED)->assertOk()->assertJsonCount(1,'posts')
            ->assertJsonPath('tab','news')->assertJsonPath('posts.0.by','Government Officer')
            ->assertJsonPath('posts.0.body','Demo update')->assertJsonCount(0,'rooms')->assertJsonCount(0,'choices')
            ->assertDontSee($this->case->title)->assertDontSee($this->officer->name)->assertDontSee('6.032')
            ->assertDontSee('Demo Galle Rescue')->assertDontSee('Coastal Rescue');
        $this->actingAs($outside)->getJson(self::FEED)->assertJsonCount(0,'posts');
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_closed_incident_preserves_civilian_history_and_blocks_new_publications(): void
    {
        $this->alertPoint($this->reporter);
        $id=$this->start();
        $target='civilian:'.DB::table('verifications')->value('id');
        $this->change('Under Investigation')->assertCreated();
        $this->change(Stages::DISPATCHED)->assertCreated();
        $this->change(Stages::CONTROLLED)->assertCreated();
        $this->sendAs($this->officer,$target)->assertCreated();
        $this->release($id)->assertRedirect();
        $this->change('Closed')->assertCreated();
        $this->sendAs($this->officer,$target)->assertNotFound();
        $this->actingAs($this->reporter)->getJson(self::FEED)->assertJsonCount(1,'posts');
    }

    public function test_empty_audience_does_not_create_a_post(): void
    {
        $this->start();
        $this->sendAs($this->officer,'office:'.$this->referral)->assertUnprocessable();
        $this->sendAs($this->officer,'civilian:'.DB::table('verifications')->value('id'))->assertUnprocessable();
        $this->assertDatabaseCount('communication_posts',0);
    }

    public function test_duplicate_request_is_idempotent_but_conflicting_reuse_is_rejected(): void
    {
        $id=$this->start();
        $data=$this->data('chat:'.$id);
        $this->postJson(self::SEND,$data)->assertCreated()->assertJsonPath('created',true);
        $this->postJson(self::SEND,$data)->assertOk()->assertJsonPath('created',false);
        $this->postJson(self::SEND,['body'=>'Changed']+$data)->assertStatus(409);
        $this->postJson(self::SEND,['target'=>'team:'.$id]+$data)->assertStatus(409);
        $this->assertDatabaseCount('communication_posts',1);
        $this->assertDatabaseCount('communication_receipts',2);
    }

    public function test_untrusted_fields_and_invalid_body_are_handled(): void
    {
        $id=$this->start();
        $data=$this->data('chat:'.$id);
        foreach ([['body'=>' '],['body'=>"\u{200b}"],['body'=>str_repeat('x',1001)],
                  ['target'=>'private:4'],['target'=>'chat:0'],['request_key'=>'bad']] as $bad) {
            $this->postJson(self::SEND,$bad+$data)->assertUnprocessable();
        }
        $this->postJson(self::SEND,['body'=>'<b>Demo</b>','author_id'=>$this->admin->id,
            'recipient_ids'=>[$this->admin->id]]+$data)->assertCreated();
        $this->assertDatabaseHas('communication_posts',['author_id'=>$this->officer->id]);
        $this->assertDatabaseMissing('communication_receipts',['user_id'=>$this->admin->id]);
        $this->actingAs($this->responder)->getJson(self::FEED)->assertJsonPath('posts.0.body','<b>Demo</b>');
    }

    public function test_older_messages_use_an_exclusive_id_cursor(): void
    {
        $id=$this->start();
        for ($i=1;$i<=32;$i++) {
            $this->sendAs($i%2?$this->officer:$this->responder,'chat:'.$id,'Update '.$i)->assertCreated();
        }
        $latest=$this->getJson(self::FEED)->assertJsonCount(30,'posts')->assertJsonPath('older',true);
        $this->getJson(self::FEED.'?before='.$latest->json('posts.29.id'))->assertJsonCount(2,'posts')
            ->assertJsonPath('posts.0.body','Update 2')->assertJsonPath('older',false);
        $this->getJson(self::FEED.'?before=-1')->assertUnprocessable();
    }
}
