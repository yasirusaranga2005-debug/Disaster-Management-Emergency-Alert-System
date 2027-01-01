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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;


use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\{Auth, Broadcast};

final class CourseworkAccessTest extends TestCase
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
        if (!defined('DMEAS_EVIDENCE_50C') || !app()->environment('testing') || config('queue.default') !== 'sync' || config('database.default')!=='sqlite'
            || config('database.connections.sqlite.database')!==':memory:' || config('database.connections.sqlite.url')
            || config('mail.default')!=='array' || config('cache.default')!=='array' || config('session.driver')!=='array') {
            throw new \RuntimeException('Use phpunit.reporting.xml with in-memory SQLite and array mail, cache and session.');
        }
        // Limit the test process to the one checked in-memory connection.
        $sqlite = config('database.connections.sqlite');
        if (($sqlite['driver'] ?? '') !== 'sqlite' || isset($sqlite['read']) || isset($sqlite['write'])) {
            throw new \RuntimeException('Use a single in-memory SQLite connection.');
        }
        config(['database.connections'=>['sqlite'=>$sqlite], 'browser_push.enabled'=>false,
            'resource_routes.local_osrm'=>false, 'dmeas_live.enabled'=>false,
            'broadcasting.default'=>'null','app.debug'=>false]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->assertSame('sqlite',DB::connection()->getDriverName());
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $this->travelTo(\Carbon\Carbon::parse('2026-12-28 08:00:00','UTC'));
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

    private const TOKEN = 'test-form-token';

    private function enter(User $user): void
    {
        $this->actingAs($user,'web')->withSession([
            '_token'=>self::TOKEN,
            'password_hash_web'=>Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()),
        ]);
    }


    // Success groups are an explicit coursework specification, independent of the router.
    // HTML requests use normal browser headers. Guests request JSON to avoid login redirects.
    private const PAGES = [
        '/reports/create'=>'civilian officer',
        '/my-reports'=>'civilian officer',
        '/officer/reviews'=>'officer',
        '/officer/history'=>'officer',
        '/officer/inbox'=>'officer',
        '/officer/routing'=>'officer',
        '/officer/assignments'=>'officer',
        '/responder/assignments'=>'responder',
        '/admin/authorities'=>'admin',
        '/admin/teams'=>'admin',
        '/admin/catalogue'=>'admin',
        '/admin/monitoring'=>'admin',
        '/analytics'=>'admin officer',
        '/emergency-resources/manage'=>'admin',
        '/emergency-resources'=>'civilian officer responder admin',
        '/response-tracking'=>'officer responder',
        '/messages'=>'civilian officer responder',
        '/alerts'=>'civilian',
        '/incident-map'=>'civilian officer responder admin',
        '/my-profile'=>'civilian officer responder admin',
        '/my-profile/security'=>'civilian officer responder admin',
    ];
    private const FEEDS = [
        '/live/summary?overview=1'=>'civilian officer responder admin',
        '/incident-map/updates'=>'civilian officer responder admin',
        '/emergency-resources/updates?areas=1'=>'civilian officer responder admin',
        '/response-tracking/updates'=>'officer responder',
        '/messages/updates?tab=news'=>'civilian officer responder',
        '/messages/updates?tab=chat'=>'officer responder',
        '/messages/unread'=>'civilian officer responder',
        '/alerts/updates'=>'civilian',
        '/alerts/push'=>'civilian',
        '/admin/monitoring/updates'=>'admin',
        '/analytics/updates'=>'officer admin',
        '/analytics/export.csv'=>'officer admin',
    ];
    private const ROLES=['civilian','officer','responder','admin'];

    public static function principals(): iterable
    {
        foreach (self::ROLES as $role) yield $role=>[$role];
    }

    private function record(string $role, string $route, int $expected, $response): void
    {
        $seen=$response->getStatusCode();
        $fh=fopen(DMEAS_EVIDENCE_50C.'/access-matrix.csv','ab');
        if (!$fh) throw new \RuntimeException('Cannot save access matrix.');
        try {
            $bytes=fputcsv($fh,[$role,'GET '.$route,$expected,$seen,$expected===$seen?'PASS':'FAIL'],',','"','');
            if (!$bytes) throw new \RuntimeException('Cannot append matrix row.');
        } finally {
            fclose($fh);
        }
        $this->assertSame($expected,$seen,"$role | GET $route");
    }

    #[DataProvider('principals')]
    public function test_role_dashboard_and_page_permissions(string $role): void
    {
        $this->enter($this->member($role));
        foreach (self::ROLES as $view) {
            $uri='/dashboard/'.$view;
            $response=$this->get($uri);
            $this->record($role,$uri,$role===$view?200:403,$response);
            if ($role===$view) {
                $response->assertSee('id="live-summary"',false)->assertHeader('Cache-Control','no-store, private');
                if (DMEAS_50C_OVERVIEW) {
                    $response->assertSee('id="dv-home"',false)->assertSee('id="dv-emergency-title"',false);
                }
            }
        }
        foreach (self::PAGES as $uri=>$allowed) {
            $expected=in_array($role,explode(' ',$allowed),true)?200:403;
            $this->record($role,$uri,$expected,$this->get($uri));
        }
    }

    #[DataProvider('principals')]
    public function test_live_feeds_and_csv_obey_role_rules_and_are_not_cached(string $role): void
    {
        $this->enter($this->member($role));
        foreach (self::FEEDS as $uri=>$allowed) {
            $expected=in_array($role,explode(' ',$allowed),true)?200:403;
            $response=$this->getJson($uri);
            $this->record($role,$uri,$expected,$response);
            if ($expected===200) {
                $this->assertTrue($response->headers->hasCacheControlDirective('private'),$uri);
                $this->assertTrue($response->headers->hasCacheControlDirective('no-store'),$uri);
            }
        }
    }

    public function test_guests_cannot_load_pages_or_feeds(): void
    {
        foreach (self::ROLES as $role) {
            $uri='/dashboard/'.$role;
            $this->record('guest',$uri,401,$this->getJson($uri));
        }
        foreach (self::PAGES+self::FEEDS as $uri=>$_) {
            $this->record('guest',$uri,401,$this->getJson($uri));
        }
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    #[DataProvider('principals')]
    public function test_unverified_users_keep_verification_but_lose_protected_feeds(string $role): void
    {
        $this->enter($this->member($role,true,false));
        $page=$this->get('/dashboard/'.$role)->assertOk()
            ->assertSee('Send verification email')->assertDontSee('id="live-summary"',false)
            ->assertDontSee('id="dmeas-live"',false);
        if (DMEAS_50C_OVERVIEW) $page->assertSee('id="dv-emergency-title"',false)->assertDontSee('id="dv-panels"',false);
        foreach (self::FEEDS as $uri=>$allowed) {
            if (in_array($role,explode(' ',$allowed),true)) $this->record($role.' unverified',$uri,403,$this->getJson($uri));
        }
    }

    #[DataProvider('principals')]
    public function test_inactive_accounts_cannot_receive_their_previous_feeds(string $role): void
    {
        $this->enter($this->member($role,false));
        foreach (self::FEEDS as $uri=>$allowed) {
            if (in_array($role,explode(' ',$allowed),true)) $this->record($role.' inactive',$uri,403,$this->getJson($uri));
        }
    }



    private const SUMMARY='/live/summary?overview=1';
    private const MAP='/incident-map/updates';
    private const TRACK='/response-tracking/updates';

    public function test_a_denied_catalogue_change_leaves_no_row_or_history_then_one_admin_save_succeeds(): void
    {
        $uri='/admin/catalogue/category';
        $change=['name'=>'Demo coastal hazard','reason'=>'Coursework checks','action'=>'add','confirmed'=>true];
        $this->postJson($uri,$change)->assertUnauthorized();
        foreach ([$this->officer,$this->reporter,$this->member('responder'),$this->member('admin',true,false)] as $viewer) {
            $this->actingAs($viewer)->postJson($uri,$change)->assertForbidden();
            $this->assertDatabaseCount('catalogue_changes',0);
            $this->assertDatabaseMissing('disaster_categories',['name'=>$change['name']]);
        }
        $this->actingAs($this->admin)->postJson($uri,$change)->assertCreated();
        $this->assertDatabaseCount('catalogue_changes',1);
        $this->assertDatabaseHas('disaster_categories',['name'=>$change['name']]);
    }

    public function test_only_the_reporter_reads_own_history_and_notes_are_private(): void
    {
        $other=$this->member('civilian');
        $second=$this->reportBy($other);
        $path='/my-reports/status?refs[]=';
        $first=$this->case->reference;
        $this->enter($this->reporter);
        $own=$this->getJson($path.$first)->assertOk()->assertDontSee('Internal only')->json('reports');
        $this->assertSame([$first],array_keys($own));
        $this->assertSame(['status','at'],array_keys($own[$first][0]));
        $this->enter($other);
        $this->get('/my-reports')->assertOk()->assertSee($second->reference)->assertDontSee($first);
        $this->getJson($path.$first)->assertNotFound()->assertJsonMissingPath('reports');
        $this->getJson($path.$second->reference.'&refs[]='.$first)->assertNotFound()->assertJsonMissingPath('reports');
    }

    public function test_officer_cannot_review_own_report_and_denials_do_not_trigger_delivery(): void
    {
        $own=$this->reportBy($this->officer);
        $this->alertPoint($this->reporter);
        $reviewer=$this->member('officer');
        $linked=$this->add(['officers'=>[$reviewer->id]]);
        $this->add(['name'=>'Different office','officers'=>[$this->officer->id]]);
        $uri=self::QUEUE.'/'.$own->reference.'/decision';
        $payload=['decision'=>'Verified','confirmed_severity'=>'High','radius_m'=>500,'location_checked'=>true];
        foreach ([$this->admin,$this->reporter,$this->member('responder')] as $u) {
            $this->actingAs($u)->postJson($uri,$payload)->assertForbidden();
        }
        $this->actingAs($this->officer)->postJson($uri,$payload)->assertNotFound();
        foreach (['verifications','verified_zones','referrals','local_alerts','push_deliveries'] as $name) {
            $this->assertDatabaseCount($name,0);
        }
        $v=$this->verify($own,$reviewer);
        $this->assertDatabaseHas('referrals',['verification_id'=>$v,'authority_id'=>$linked]);
        foreach (['verifications','verified_zones','referrals','local_alerts'] as $name) {
            $this->assertDatabaseCount($name,1);
        }
    }

    public function test_new_location_does_not_grant_earlier_alert_news_or_read_permission(): void
    {
        $early=$this->member('civilian');
        $late=$this->member('civilian');
        $this->alertPoint($early);
        $verification=$this->verify();
        $this->travel(1)->minutes();
        $this->alertPoint($late);
        $this->sendAs($this->officer,'civilian:'.$verification,'Drill update for earlier recipients')->assertCreated();
        $this->enter($early);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[1,0,1]);
        $this->getJson('/alerts/updates')->assertOk()->assertJsonPath('unread',1);
        $msg=$this->getJson(self::FEED.'?tab=news')->assertOk()
            ->assertJsonPath('posts.0.body','Drill update for earlier recipients')
            ->assertJsonPath('posts.0.by','Government Officer')->assertDontSee($this->officer->email)
            ->assertDontSee($this->officer->name)->json('posts.0.id');
        $this->enter($late);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[0,0,0]);
        $this->getJson('/alerts/updates')->assertOk()->assertJsonPath('unread',0);
        $this->getJson(self::FEED.'?tab=news')->assertOk()->assertJsonCount(0,'posts');
        $this->postJson(self::READ,['ids'=>[$msg]])->assertNotFound();
        $read='/alerts/'.$verification.'/read';
        $this->postJson($read,['sequence'=>2])->assertNotFound();
        $this->enter($early);
        $this->getJson(self::SUMMARY)->assertJsonPath('counts',[1,0,1]);
        $this->postJson(self::READ,['ids'=>[$msg]])->assertOk();
        $this->postJson($read,['sequence'=>2])->assertOk();
        $this->getJson(self::SUMMARY)->assertJsonPath('counts',[0,0,0]);
    }

    private function position(int $id, User $user)
    {
        return $this->actingAs($user)->postJson('/response-tracking/'.$id.'/point',[
            'source'=>'demo','sample'=>0,'consent'=>true,'intent'=>'start','version'=>0,
        ]);
    }

    private function approve(int $id, User $user)
    {
        return $this->actingAs($user)->postJson('/response-tracking/'.$id.'/publication',[
            'action'=>'publish','service'=>'Fire and rescue','step'=>0,'revision'=>0,'confirm'=>true,
        ]);
    }

    public function test_assignment_release_clears_private_reads_and_civilian_display_but_preserves_history(): void
    {
        $id=$this->start();
        $this->position($id,$this->responder)->assertOk();
        $this->sendAs($this->officer,'chat:'.$id,'Assignment only')->assertCreated();
        $this->sendAs($this->officer,'team:'.$id,'Private team news')->assertCreated();
        $this->enter($this->responder);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[1,2,1]);
        $room=self::FEED.'?tab=chat&room='.$id;
        $this->getJson($room)->assertOk()->assertJsonPath('posts.0.body','Assignment only');
        $this->enter($this->officer);
        $this->getJson(self::TRACK)->assertOk()->assertJsonPath('jobs.0.point.source','demo');
        $this->enter($this->reporter);
        $this->getJson(self::MAP)->assertOk()->assertJsonMissingPath('zones.0.response');
        $this->approve($id,$this->officer)->assertOk();
        $this->enter($this->reporter);
        $public=$this->getJson(self::MAP)->assertOk()->assertDontSee('Coastal Rescue 01')
            ->assertDontSee('Private team news')->assertDontSee('Assignment only')
            ->assertJsonPath('zones.0.response.0.service','Fire and rescue')->json('zones.0.response.0');
        $this->assertEqualsCanonicalizing(['approved','service','progress'],array_keys($public));
        $this->release($id)->assertRedirect();
        $this->enter($this->responder);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[0,0,1]);
        $this->getJson($room)->assertNotFound();
        $this->getJson(self::FEED.'?tab=news')->assertOk()->assertJsonCount(0,'posts');
        $this->getJson(self::TRACK)->assertOk()->assertJsonCount(0,'jobs');
        $this->enter($this->reporter);
        $this->getJson(self::MAP)->assertOk()->assertJsonCount(1,'zones')->assertJsonMissingPath('zones.0.response');
        $this->assertDatabaseCount('communication_posts',2);
        $this->assertDatabaseCount('assignment_releases',1);
        $this->assertDatabaseHas('assignment_tracking',['point_cipher'=>null,'service_label'=>null]);
    }

    public function test_unassigned_staff_and_incorrect_roles_cannot_operate_another_team(): void
    {
        $id=$this->start();
        $stranger=$this->member('responder');
        $unlinked=$this->member('officer');
        foreach ([$stranger,$unlinked] as $user) {
            $this->enter($user);
            $this->getJson(self::TRACK)->assertOk()->assertJsonCount(0,'jobs');
            $this->getJson(self::FEED.'?room='.$id)->assertNotFound();
            $this->sendAs($user,'chat:'.$id)->assertNotFound();
        }
        $this->approve($id,$unlinked)->assertNotFound();
        $this->position($id,$stranger)->assertNotFound();
        $this->approve($id,$this->responder)->assertForbidden();
        $this->sendAs($this->responder,'team:'.$id)->assertForbidden();
        $this->sendAs($this->reporter,'chat:'.$id)->assertForbidden();
        foreach ([$this->officer,$this->admin,$this->reporter] as $user) {
            $this->position($id,$user)->assertForbidden();
            $this->actingAs($user)->postJson('/responder/assignments/'.$id.'/progress',['progress'=>'Acknowledged'])->assertForbidden();
        }
        $this->assertDatabaseCount('assignment_events',0);
        $this->assertDatabaseCount('communication_posts',0);
        $this->assertDatabaseCount('assignment_tracking',0);
        $this->actingAs($this->responder)->postJson('/responder/assignments/'.$id.'/progress',['progress'=>'Acknowledged'])->assertCreated();
        $this->assertDatabaseCount('assignment_events',1);
    }


    public function test_profile_edits_are_personal_audited_and_reject_a_stale_form(): void
    {
        $who=$this->reporter;
        $this->enter($who);
        $version=$this->get('/my-profile')->assertOk()->viewData('version');
        $details=['version'=>$version,'name'=>'Demo Resident','phone'=>null];
        $saved=$this->officer->only('name','role_id','email','active','phone');
        $this->post('/my-profile/details',$details+['role_id'=>$this->officer->role_id])->assertStatus(422);
        $this->assertDatabaseMissing('audit_logs',['action'=>'profile_details']);
        $this->post('/my-profile/details',$details)->assertRedirect('/my-profile');
        $this->post('/my-profile/details',['name'=>'Earlier value']+$details)->assertConflict();
        $this->assertSame($saved,$this->officer->fresh()->only(array_keys($saved)));
        $this->assertSame('Demo Resident',$who->fresh()->name);
        $this->assertSame('civilian',$who->fresh()->role->code);
        $this->assertSame(1,DB::table('audit_logs')->where('action','profile_details')->where('actor_id',$who->id)->count());
        $this->assertNull(DB::table('audit_logs')->where('action','profile_details')->where('actor_id',$this->officer->id)->first());
    }

    public function test_admin_staff_disable_takes_effect_on_the_next_summary_and_review_request(): void
    {
        $target='/admin/staff/'.$this->officer->id;
        $this->enter($this->officer);
        $this->getJson(self::SUMMARY)->assertOk();
        $this->get('/officer/reviews')->assertOk();
        foreach ([$this->officer,$this->member('responder'),$this->reporter] as $other) {
            $this->actingAs($other)->patch($target,['action'=>'disable'])->assertForbidden();
            $this->assertTrue($this->officer->fresh()->active);
        }
        $this->enter($this->admin);
        $this->from('/dashboard/admin')->patch($target,['action'=>'disable'])->assertRedirect();
        $this->assertFalse($this->officer->fresh()->active);
        $this->enter($this->officer->fresh());
        $this->getJson(self::SUMMARY)->assertForbidden()->assertJsonMissingPath('viewer');
        $this->get('/officer/reviews')->assertForbidden();
    }

    private function fakeTransport(): void
    {
        config(['broadcasting.default'=>'reverb','broadcasting.connections.reverb'=>['driver'=>'reverb']]);
        $transport=new class extends PusherBroadcaster {
            public function __construct() {}
            public function validAuthenticationResponse($request,$result) { return ['auth'=>'test-only']; }
            public function broadcast(array $channels,$event,array $payload=[]) {
                throw new \LogicException('This test does not deliver broadcasts.');
            }
        };
        Broadcast::purge('reverb');
        Broadcast::extend('reverb',fn()=>$transport);
        require base_path('routes/dmeas-private-channel.php');
    }

    private function subscribe(string $channel, string $token=self::TOKEN)
    {
        return $this->postJson('/broadcasting/auth',['channel_name'=>$channel,'socket_id'=>'42.201'],
            ['X-CSRF-TOKEN'=>$token]);
    }

    public function test_live_summary_and_channel_access_follow_the_current_role_and_session(): void
    {
        $this->fakeTransport();
        $this->enter($this->officer);
        $old=$this->getJson(self::SUMMARY)->assertOk()->json('viewer');
        $this->subscribe($old)->assertOk()->assertExactJson(['auth'=>'test-only']);
        $this->subscribe($old,'expired-test-token')->assertForbidden();
        $this->enter($this->member('officer'));
        $this->subscribe($old)->assertForbidden();
        $this->enter($this->admin);
        $this->patch('/admin/staff/'.$this->officer->id,['action'=>'role','role'=>'responder'])->assertRedirect();
        $this->enter($this->officer->fresh());
        $this->get('/officer/reviews')->assertForbidden();
        $this->subscribe($old)->assertForbidden();
        $new=$this->getJson(self::SUMMARY)->assertOk()->json('viewer');
        $this->assertNotSame($old,$new);
        $this->assertStringStartsWith('private-dmeas.live.responder.',$new);
        $this->subscribe($new)->assertOk();
    }

    public function test_logout_blocks_further_reads_on_the_same_session(): void
    {
        $this->enter($this->reporter);
        foreach ([self::SUMMARY,'/my-profile','/my-reports','/alerts/updates',self::COUNT] as $uri) {
            $this->getJson($uri)->assertOk();
        }
        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest('web');
        foreach ([self::SUMMARY,'/my-profile','/my-reports','/alerts/updates',self::COUNT] as $uri) {
            $this->getJson($uri)->assertUnauthorized();
        }
    }

    public function test_analytics_export_excludes_report_details_and_contact_data(): void
    {
        $this->verify();
        $this->reporter->phone='+94770000001';
        $this->reporter->save();
        foreach ([$this->officer,$this->admin] as $viewer) {
            $this->enter($viewer);
            $file=$this->get('/analytics/export.csv')->assertOk()->assertDownload()->streamedContent();
            $this->assertStringContainsString('DMEAS incident report',$file);
            $this->assertStringContainsString('Galle',$file);
            foreach ([$this->case->reference,$this->case->title,$this->case->description,
                    $this->reporter->email,$this->reporter->name,$this->reporter->phone,
                    '6.032000','80.216000','Internal only'] as $personal) {
                $this->assertStringNotContainsString($personal,$file);
            }
        }
    }

    public function test_removed_team_member_loses_chat_tracking_and_assignment_count(): void
    {
        $id=$this->start();
        $this->sendAs($this->officer,'chat:'.$id)->assertCreated();
        $this->enter($this->responder);
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[1,1,1]);
        $this->getJson(self::TRACK)->assertOk()->assertJsonCount(1,'jobs');
        $this->travel(1)->minutes();
        $this->assertSame(1,DB::table('team_members')->where('team_id',$this->team)->update(['left_at'=>now('UTC')]));
        $this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[0,0,1]);
        $this->getJson(self::TRACK)->assertOk()->assertJsonCount(0,'jobs');
        $this->getJson(self::FEED)->assertOk()->assertJsonCount(0,'rooms')->assertJsonCount(0,'posts');
        $this->assertDatabaseCount('assignment_releases',0);
        $this->assertDatabaseCount('communication_posts',1);
    }

    public function test_internal_rejection_notes_stay_off_the_map_timeline_and_admin_audit_feed(): void
    {
        $this->decide($this->case,'Rejected');
        $this->enter($this->reporter);
        $this->get('/my-reports')->assertOk()->assertSee('Rejected')->assertDontSee('Internal rejection note.');
        $this->getJson(self::MAP)->assertOk()->assertJsonCount(0,'zones');
        $summary=$this->getJson(self::SUMMARY)->assertOk()->assertJsonPath('counts',[0,1,0])
            ->assertDontSee($this->case->reference)->assertDontSee('Internal rejection note.');
        if (DMEAS_50C_OVERVIEW) $summary->assertJsonCount(0,'overview.recent')->assertJsonCount(0,'overview.districts');
        $this->enter($this->admin);
        $this->getJson('/admin/monitoring/updates')->assertOk()->assertDontSee('Internal rejection note.')
            ->assertDontSee($this->case->description);
    }



    private const RESOURCE='/emergency-resources';

    private function facility(): array
    {
        return [
            'resource_key'=>'R-'.strtoupper((string)Str::ulid()), 'revision'=>0,
            'name'=>'South Medical Centre', 'description'=>'Public entrance',
            'kind'=>'Hospital','district_id'=>$this->galle,'active'=>1,
            'latitude'=>'6.230123','longitude'=>'80.423456',
        ];
    }

    public function test_only_verified_admin_can_publish_import_or_deactivate_resources(): void
    {
        $data=$this->facility();
        $places=['places'=>['R-01GA77EP000000000000000004'],'reviewed'=>'1'];
        $off=['resource_key'=>$data['resource_key'],'revision'=>1,'confirmed'=>1];
        $requests=['save'=>$data,'places'=>$places,'deactivate'=>$off];
        foreach ($requests as $path=>$body) {
            $this->postJson(self::RESOURCE.'/'.$path,$body)->assertUnauthorized();
        }
        $this->enter($this->admin);
        $this->postJson(self::RESOURCE.'/save',$data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('resource_versions',1);
        $before=DB::table('resource_versions')->get()->toJson();
        $requests['save']=array_replace($data,['revision'=>1,'name'=>'Changed Centre']);
        foreach ([$this->reporter,$this->officer,$this->member('responder'),
            $this->member('admin',true,false),$this->member('admin',false)] as $account) {
            $this->enter($account);
            foreach ($requests as $path=>$body) {
                $this->postJson(self::RESOURCE.'/'.$path,$body)->assertForbidden();
            }
            $this->assertSame($before,DB::table('resource_versions')->get()->toJson());
        }
        $this->enter($this->admin);
        $this->postJson(self::RESOURCE.'/places',$places)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson(self::RESOURCE.'/deactivate',$off)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('resource_versions',3);
        $this->assertDatabaseHas('resource_versions',['resource_key'=>$data['resource_key'],'active'=>0,'revision'=>2]);
        $this->enter($this->reporter);
        $this->getJson(self::RESOURCE.'/updates?areas=1')->assertOk()->assertJsonCount(1,'items')
            ->assertJsonPath('items.0.key',$places['places'][0])->assertDontSee($data['name']);
    }

    public function test_nearby_links_do_not_expose_saved_positions_or_exact_incident_coordinates(): void
    {
        config(['incident_map.exact_demo'=>false,'dmeas_cleanup.training_tools'=>false]);
        DB::table('incidents')->where('id',$this->case->id)
            ->update(['latitude'=>'6.032158','longitude'=>'80.216317']);
        $this->case->refresh();
        $this->enter($this->reporter);
        $this->post('/alerts/location',['consent'=>'1','latitude'=>'6.032813','longitude'=>'80.216628'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('alert_locations',1);
        $this->verify();
        $before=DB::table('alert_locations')->get()->toJson();
        $this->enter($this->reporter);
        $alert=$this->get('/alerts')->assertOk();
        foreach (['hospital','shelter'] as $service) {
            $url=route('routing.resources',['focus'=>$this->case->reference,'near'=>$service]);
            $alert->assertSee($url);
            $page=$this->get($url)->assertOk()->assertSee('Use my location')
                ->assertHeader('Cache-Control','no-store, private');
            foreach (['6.032813','80.216628','6.032158','80.216317',$this->case->description] as $value) {
                $page->assertDontSee($value);
            }
        }
        foreach ([$this->reporter,$this->member('civilian'),$this->officer,$this->admin,$this->member('responder')] as $actor) {
            $this->enter($actor);
            $feed=$this->getJson(self::RESOURCE.'/updates?areas=1')->assertOk()
                ->assertJsonPath('exact',false)->assertJsonCount(1,'zones')
                ->assertJsonPath('zones.0.lat',6.032)->assertJsonPath('zones.0.lng',80.216);
            foreach (['6.032813','80.216628','6.032158','80.216317',$this->case->description,$this->reporter->email] as $value) {
                $feed->assertDontSee($value);
            }
        }
        $this->assertSame($before,DB::table('alert_locations')->get()->toJson());
    }

    public function test_road_lookup_needs_separate_consent_and_does_not_echo_private_points(): void
    {
        Http::fake();
        $this->enter($this->admin);
        $data=$this->facility();
        $this->postJson(self::RESOURCE.'/save',$data)->assertRedirect();
        $this->enter($this->reporter);
        $revision=$this->getJson(self::RESOURCE.'/updates?areas=1')->assertOk()->json('routeRevision');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/',$revision);
        $query=['mode'=>'road','key'=>$data['resource_key'],'revision'=>$revision,
            'lat'=>'6.212345','lng'=>'80.412345'];
        foreach ([[],['consent'=>false],['consent'=>true]] as $choice) {
            $response=$this->postJson(self::RESOURCE.'/suggest',$query+$choice);
            if ($choice['consent']??false) {
                $response->assertForbidden()->assertJsonPath('reason','disabled');
            } else {
                $response->assertStatus(422)->assertJsonPath('reason','invalid');
            }
            $response->assertDontSee($query['lat'])->assertDontSee($query['lng'])
                ->assertHeader('Cache-Control','no-store, private');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('alert_locations',0);
    }

    public function test_chart_page_and_live_chart_data_exclude_private_report_details(): void
    {
        $this->verify();
        $this->reporter->phone='+94770000001';
        $this->reporter->save();
        foreach ([$this->officer,$this->admin] as $viewer) {
            $this->enter($viewer);
            $query='?district='.$this->galle;
            $page=$this->get('/analytics'.$query)->assertOk()->assertSee('chart.umd-4.5.1.min.js')
                ->assertHeader('Cache-Control','no-store, private')->getContent();
            $html=$this->getJson('/analytics/updates'.$query)->assertOk()->json('html');
            foreach ([$page,$html] as $content) {
                $this->assertStringContainsString('<canvas ',$content);
                $this->assertStringContainsString('Galle',$content);
                foreach ([$this->case->reference,$this->case->title,$this->case->description,
                    $this->reporter->email,$this->reporter->phone,'6.032000','80.216000','Internal only'] as $private) {
                    $this->assertStringNotContainsString($private,$content);
                }
            }
        }
    }
}
