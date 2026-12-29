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

use App\Services\{LiveUpdates, PrivateLive};
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\{Auth, Broadcast, Queue};

final class LiveUpdatesTest extends TestCase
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
        if (!app()->environment('testing') || config('database.default')!=='sqlite'
            || config('database.connections.sqlite.database')!==':memory:' || config('database.connections.sqlite.url')
            || config('mail.default')!=='array' || config('cache.default')!=='array' || config('session.driver')!=='array') {
            throw new \RuntimeException('Use phpunit.reporting.xml with in-memory SQLite and array mail, cache and session.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmeas_live.enabled'=>false]);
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

    private const TEAMS = '/admin/teams';
    private const BOARD = '/officer/assignments';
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

    private const TOKEN = 'test-form-token';
    private object $transport;

    private function listen(): void
    {
        config(['dmeas_live.enabled'=>true, 'queue.connections.database.driver'=>'database']);
        config([
            'queue.default'=>'database', 'queue.connections.database.connection'=>'sqlite',
            'queue.connections.database.queue'=>'dmeas-live','queue.connections.database.table'=>'jobs',
            'broadcasting.default'=>'reverb','broadcasting.connections.reverb'=>[
                'driver'=>'reverb','options'=>['host'=>'127.0.0.1','port'=>8080,'scheme'=>'http'],
                'key'=>'sample-public-key','secret'=>'test-secret-never-render','app_id'=>'demo',
            ],
        ]);
        // Use the actual database queue. Replace only the network transport.
        $transport=new class extends PusherBroadcaster {
            public array $sent=[];
            public bool $offline=false;
            public function __construct() {}
            public function validAuthenticationResponse($request,$result) { return ['auth'=>'sample-public-key:fake']; }
            public function broadcast(array $channels,$event,array $payload=[]) {
                if ($this->offline) throw new \RuntimeException('Provider diagnostics are private');
                $this->sent[]=[$channels,$event,$payload];
            }
        };
        $this->transport=$transport;
        Broadcast::purge('reverb');
        Broadcast::extend('reverb',fn()=>$transport);
        $this->assertTrue(LiveUpdates::enabled());
    }

    private function enter(User $user): void
    {
        $this->actingAs($user,'web')->withSession([
            '_token'=>self::TOKEN,
            'password_hash_web'=>Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()),
        ]);
    }

    private function wire(User $user): string
    {
        return 'private-'.PrivateLive::identity((int)$user->id)['channel'];
    }

    private function drain(): array
    {
        $this->transport->sent = [];
        while ($job = Queue::connection('database')->pop('dmeas-live')) {
            $job->fire();
        }
        $got = [];
        foreach ($this->transport->sent as [$channels,$event,$payload]) {
            $this->assertSame('dmeas.refresh',$event);
            $this->assertSame(['scope'],array_keys($payload));
            $this->assertLessThanOrEqual(80,count($channels));
            foreach ($channels as $channel) {
                $this->assertInstanceOf(PrivateChannel::class,$channel);
                $got[$payload['scope']][]=(string)$channel;
            }
        }
        return $got;
    }

    public function test_all_roles_receive_only_their_own_counts_and_no_broadcast_secret(): void
    {
        $this->start();
        $this->listen();
        foreach ([[$this->reporter,[0,1,0]],[$this->officer,[0,1,0]],
                  [$this->admin,[2,1,1]],[$this->responder,[1,0,1]]] as [$user,$expected]) {
            $this->enter($user);
            $this->get('/dashboard/'.$user->role->code)->assertOk()->assertSee('At a glance')
                ->assertSee($this->wire($user))->assertSee('dmeas-live.js')->assertDontSee('test-secret-never-render');
            $this->getJson('/live/summary?user_id=1234&role=admin')->assertOk()
                ->assertExactJson(['viewer'=>$this->wire($user),'counts'=>$expected])
                ->assertHeader('Cache-Control','no-store, private');
        }
    }

    public function test_only_dashboard_home_has_one_widget_and_no_duplicate_connection(): void
    {
        $this->listen();
        $this->enter($this->admin);
        $home=$this->get('/dashboard/admin')->assertOk()->getContent();
        $this->assertSame(1,substr_count($home,'id="live-summary"'));
        $this->assertSame(1,substr_count($home,'id="dmeas-live"'));
        foreach (['staff','invite'] as $panel) {
            $this->get('/dashboard/admin?panel='.$panel)->assertOk()
                ->assertDontSee('id="live-summary"',false);
        }
        $this->enter($this->reporter);
        $this->get('/messages')->assertOk()->assertSee('id="dmeas-live"',false)
            ->assertDontSee('id="live-summary"',false);
        $this->enter($this->member('civilian',true,false));
        $this->get('/dashboard/civilian')->assertOk()->assertDontSee('id="live-summary"',false)
            ->assertDontSee('id="dmeas-live"',false);
    }

    public function test_summary_denies_guests_and_ineligible_accounts(): void
    {
        $this->getJson('/live/summary')->assertUnauthorized();
        foreach ([$this->member('officer',false), $this->member('civilian',true,false)] as $who) {
            $this->enter($who);
            $this->getJson('/live/summary')->assertForbidden();
        }
    }

    public function test_submission_updates_the_officer_queue_without_a_map_or_alert_signal(): void
    {
        $this->listen();
        $this->enter($this->reporter);
        $page=$this->get('/reports/create')->assertOk();
        $this->postJson('/reports',[
            'submission_token'=>$page->viewData('submissionToken'),
            'district_id'=>$this->galle,'category_id'=>$this->category,'title'=>'Exercise report',
            'description'=>'Synthetic test only','landmark'=>'Test road','severity'=>'High',
            'latitude'=>'6.900001','longitude'=>'79.850002','occurred_at'=>'2020-05-06T02:20',
        ])->assertCreated();
        $this->assertSame(['reports'=>[$this->wire($this->reporter)],'review'=>[$this->wire($this->officer)]],$this->drain());
    }

    public function test_rejection_keeps_the_map_and_alerts_quiet(): void
    {
        $this->listen();
        $this->decide($this->case,'Rejected');
        $this->assertSame(['reports'=>[$this->wire($this->reporter)],'review'=>[$this->wire($this->officer)]],$this->drain());
    }

    public function test_map_refresh_and_personal_alerts_are_separate_and_read_only_affects_the_owner(): void
    {
        $inside = $this->member('civilian');
        $this->alertPoint($inside);
        $this->listen();
        $v = $this->verify();
        $got = $this->drain();
        $this->assertSame([$this->wire($inside)],$got['alerts']);
        $this->assertContains($this->wire($this->reporter),$got['areas']);
        $this->assertSame([$this->wire($this->reporter)],$got['reports']);
        $this->enter($inside);
        $this->getJson('/live/summary')->assertJsonPath('counts.0',1);
        $this->postJson('/alerts/'.$v.'/read',['sequence'=>2])->assertOk();
        $this->assertSame(['alerts'=>[$this->wire($inside)]],$this->drain());
        $this->getJson('/live/summary')->assertJsonPath('counts.0',0);
    }

    public function test_status_change_updates_original_alert_recipients_after_location_expiry(): void
    {
        $this->alertPoint($this->reporter);
        $this->prepareJob();
        DB::table('alert_locations')->delete();
        $this->listen();
        $this->change('Under Investigation')->assertCreated();
        $got=$this->drain();
        $this->assertSame([$this->wire($this->reporter)],$got['alerts']);
        $this->assertArrayHasKey('areas',$got);
        $this->assertArrayNotHasKey('review',$got);
    }

    public function test_assignment_chat_is_once_only_and_read_receipt_refreshes_one_account(): void
    {
        $job=$this->start();
        $this->member('responder');
        $this->listen();
        $body=$this->data('chat:'.$job,'Private exercise message');
        $this->actingAs($this->officer)->postJson(self::SEND,$body)->assertCreated();
        $this->postJson(self::SEND,$body)->assertOk();
        $this->assertDatabaseCount('jobs',1);
        $row=DB::table('jobs')->sole();
        $this->assertStringNotContainsString($body['body'],$row->payload);
        $this->assertStringNotContainsString($this->wire($this->officer),$row->payload);
        $this->assertSame(['messages'=>[$this->wire($this->officer),$this->wire($this->responder)]],$this->drain());
        $this->enter($this->responder);
        $this->getJson('/live/summary')->assertJsonPath('counts.1',1);
        $this->postJson(self::READ,['ids'=>[(string)DB::table('communication_posts')->value('id')]])->assertOk();
        $this->assertSame(['messages'=>[$this->wire($this->responder)]],$this->drain());
    }

    public function test_linked_officer_announcement_excludes_revoked_links_at_delivery(): void
    {
        $this->prepareJob();
        $other=$this->member('officer');
        $this->link($other);
        $this->listen();
        $this->sendAs($this->officer,'office:'.$this->referral)->assertCreated();
        DB::table('officer_authorities')->where('user_id',$other->id)->update(['active'=>false]);
        $this->assertSame(['messages'=>[$this->wire($this->officer)]],$this->drain());
    }

    public function test_team_announcement_waiting_at_release_is_no_longer_visible(): void
    {
        $id=$this->start();
        $this->listen();
        $this->sendAs($this->officer,'team:'.$id)->assertCreated();
        $this->release($id)->assertRedirect();
        $got=$this->drain();
        $this->assertArrayNotHasKey('messages',$got);
        $this->assertContains($this->wire($this->responder),$got['teams']);
    }

    public function test_civilian_news_goes_only_to_eligible_original_recipients_and_author(): void
    {
        $inside=$this->member('civilian');
        $disabled=$this->member('civilian');
        $this->alertPoint($inside);
        $this->alertPoint($disabled);
        $v=$this->verify();
        $this->listen();
        $this->sendAs($this->officer,'civilian:'.$v)->assertCreated();
        DB::table('users')->where('id',$disabled->id)->update(['active'=>false]);
        $this->assertSame(['messages'=>[$this->wire($this->officer),$this->wire($inside)]],$this->drain());
    }

    public function test_assignment_and_point_remain_private_and_public_progress_needs_approval(): void
    {
        $this->prepareJob();
        $this->listen();
        $this->assign()->assertRedirect();
        $id=(int)DB::table('assignments')->value('id');
        $got=$this->drain();
        $this->assertEqualsCanonicalizing([$this->wire($this->admin),$this->wire($this->officer),$this->wire($this->responder)],$got['teams']);
        $this->actingAs($this->responder)->postJson('/response-tracking/'.$id.'/point',[
            'source'=>'demo','sample'=>0,'consent'=>true,'intent'=>'start','version'=>0,
        ])->assertOk();
        $this->assertSame(['tracking'=>[$this->wire($this->officer),$this->wire($this->responder)]],$this->drain());
        $this->actingAs($this->officer)->postJson('/response-tracking/'.$id.'/publication',[
            'action'=>'publish','service'=>'Fire and rescue','step'=>0,'revision'=>0,'confirm'=>true,
        ])->assertOk();
        $this->assertContains($this->wire($this->reporter),$this->drain()['areas']);
        $this->actingAs($this->responder)->postJson('/responder/assignments/'.$id.'/progress',['progress'=>'Acknowledged'])->assertCreated();
        $got=$this->drain();
        $this->assertArrayHasKey('teams',$got);
        $this->assertContains($this->wire($this->reporter),$got['areas']);
    }

    public function test_rolled_back_work_never_dispatches_and_committed_work_is_encrypted(): void
    {
        $this->listen();
        DB::beginTransaction();
        LiveUpdates::after('staff');
        $this->assertDatabaseCount('jobs',0);
        DB::rollBack();
        $this->assertDatabaseCount('jobs',0);
        DB::transaction(fn()=>LiveUpdates::after('staff'));
        $payload=json_decode(DB::table('jobs')->sole()->payload,true,flags: JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('staff',$payload['data']['command']);
        $this->assertSame(['staff'=>[$this->wire($this->admin)]],$this->drain());
    }

    public function test_disabled_or_non_local_transport_keeps_http_summary_available(): void
    {
        $this->listen();
        config(['dmeas_live.enabled'=>false]);
        LiveUpdates::after('staff');
        $this->enter($this->officer);
        $this->getJson('/live/summary')->assertOk()->assertJsonPath('counts.0',1);
        $this->get('/dashboard/officer')->assertOk()->assertDontSee('sample-public-key');
        config(['dmeas_live.enabled'=>true,'broadcasting.connections.reverb.options.host'=>'example.invalid']);
        LiveUpdates::after('staff');
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_expired_signal_does_not_broadcast(): void
    {
        $this->listen();
        LiveUpdates::after('staff');
        $this->travel(61)->seconds();
        $this->assertSame([],$this->drain());
    }

    public function test_missing_queue_does_not_undo_a_committed_message(): void
    {
        $id=$this->start();
        $this->listen();
        config(['queue.connections.database.table'=>'test_queue_missing']);
        $this->sendAs($this->officer,'chat:'.$id)->assertCreated();
        $this->assertDatabaseCount('communication_posts',1);
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_reverb_error_keeps_saved_data_and_does_not_expose_transport_details(): void
    {
        $id=$this->start();
        $this->listen();
        $this->sendAs($this->officer,'chat:'.$id)->assertCreated();
        $this->transport->offline=true;
        try {
            $this->drain();
            $this->fail('Expected transport failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Live refresh failed. Check the local queue and Reverb.',$e->getMessage());
        }
        $this->assertDatabaseCount('communication_posts',1);
    }
}
