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
use App\Services\BrowserPush;
use App\Services\PushDelivery;
use Minishlink\WebPush\VAPID;
use Tests\TestCase;

class BrowserPushTest extends TestCase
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
        $this->location=sys_get_temp_dir()."/dmeas-push-test-".bin2hex(random_bytes(12));
        config(["browser_push.contact"=>"mailto:qa@example.test","browser_push.enabled"=>true,"browser_push.file"=>$this->location."/vapid.enc"]);
        $this->artisan("dmeas:push-setup")->assertSuccessful();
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


    private string $location;
    private const URL='/alerts/push';

    protected function tearDown(): void
    {
        if (isset($this->location) && is_dir($this->location)) {
            foreach (['vapid.enc','.gitignore'] as $name) {
                if (is_file($this->location.'/'.$name)) unlink($this->location.'/'.$name);
            }
            rmdir($this->location);
        }
        parent::tearDown();
    }

    private function data(string $name='device-demo'): array
    {
        return ['endpoint'=>'https://fcm.googleapis.com/fcm/send/'.$name,
            'keys'=>['p256dh'=>VAPID::createVapidKeys()['publicKey'],
                'auth'=>rtrim(strtr(base64_encode(random_bytes(16)),'+/','-_'),'=')],
            'consent'=>true];
    }

    private function registerDevice(?User $u=null, string $name='device-demo'): array
    {
        $data=$this->data($name);
        $this->actingAs($u ?? $this->reporter)->postJson(self::URL.'/subscribe',$data)->assertCreated();
        return $data;
    }

    // Use the real VAPID signer and Web Push encryption. Never contact an external device.
    private function client(int $code=201, int $wait=0): object
    {
        return new class($code,$wait) implements \Psr\Http\Client\ClientInterface {
            public array $requests=[];
            public function __construct(public int $code,public int $wait) {}
            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->requests[]=$request;
                return new \GuzzleHttp\Psr7\Response($this->code,['Retry-After'=>(string)$this->wait]);
            }
        };
    }

    private function prepare(): void
    {
        $this->registerDevice();
        $this->enable($this->reporter);
        $this->travel(2)->seconds();
        $this->submit()->assertCreated();
    }

    public function test_setup_state_and_private_registration(): void
    {
        $encrypted=file_get_contents(config('browser_push.file'));
        $this->artisan('dmeas:push-setup')->assertSuccessful();
        $this->assertSame($encrypted,file_get_contents(config('browser_push.file')));
        $this->artisan('dmeas:push-setup --check')->assertSuccessful();
        $this->actingAs($this->reporter)->get('/alerts')->assertOk()->assertSee('Device notifications');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('on',false)->assertDontSee('privateKey');
        $body=$this->registerDevice();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('on',true)->assertDontSee('device-demo');
        $this->assertStringNotContainsString('googleapis',DB::table('push_devices')->value('subscription'));
        $this->postJson(self::URL.'/subscribe',$body)->assertOk();
        $this->assertDatabaseCount('push_devices',1);
    }

    public function test_signed_and_encrypted_transport_only_after_commit_and_only_once(): void
    {
        $this->prepare();
        $this->assertDatabaseCount('push_deliveries',0);
        $mock=$this->client();
        $worker=app(PushDelivery::class);
        $this->assertSame(1,$worker->run($mock)['accepted']);
        $this->assertSame(0,$worker->run($mock)['accepted']);
        $this->assertCount(1,$mock->requests);
        $request=$mock->requests[0];
        $this->assertSame('aes128gcm',$request->getHeaderLine('Content-Encoding'));
        $this->assertStringStartsWith('vapid ',strtolower($request->getHeaderLine('Authorization')));
        $this->assertStringNotContainsString('DMEAS',(string)$request->getBody());
        $this->assertSame('dmeas-updates',$request->getHeaderLine('Topic'));
        $this->assertDatabaseHas('local_alerts',['read_sequence'=>0]);
    }


    public function test_guest_and_other_roles_cannot_manage_subscriptions(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        foreach ([$this->admin,$this->officer,$this->member('responder'),
            $this->member('civilian',false),$this->member('civilian',true,false)] as $other) {
            $this->actingAs($other)->getJson(self::URL)->assertForbidden();
            $this->postJson(self::URL.'/subscribe',$this->data())->assertForbidden();
            $this->postJson(self::URL.'/test')->assertForbidden();
            $this->postJson(self::URL.'/stop')->assertForbidden();
        }
        $this->assertDatabaseCount('push_devices',0);
    }

    public function test_consent_provider_keys_and_ownership_are_validated(): void
    {
        $this->actingAs($this->reporter);
        $valid=$this->data();
        foreach ([['consent'=>false],['user_id'=>1],['keys'=>['auth'=>'x','p256dh'=>'bad']],
            ['endpoint'=>'http://fcm.googleapis.com/this-is-a-test'],
            ['endpoint'=>'https://example.test/invalid-demo'],
            ['endpoint'=>'https://fcm.googleapis.com.example.test/invalid-demo']] as $override) {
            $this->postJson(self::URL.'/subscribe',$override+$valid)->assertUnprocessable();
        }
        $this->assertDatabaseCount('push_devices',0);
        $this->postJson(self::URL.'/test')->assertStatus(409);
    }

    public function test_another_account_cannot_take_a_subscription_or_trigger_a_probe(): void
    {
        $data=$this->registerDevice();
        $this->actingAs($this->member('civilian'))->getJson(self::URL)->assertJsonPath('on',false);
        $this->postJson(self::URL.'/subscribe',$data)->assertStatus(409);
        $this->postJson(self::URL.'/test')->assertStatus(409);
        $this->postJson(self::URL.'/stop')->assertOk();
        $this->assertDatabaseHas('push_devices',['user_id'=>$this->reporter->id]);
    }

    public function test_stopping_removes_delivery_credentials_but_preserves_history(): void
    {
        $this->prepare();
        $this->actingAs($this->reporter)->postJson(self::URL.'/test')->assertStatus(202);
        $this->postJson(self::URL.'/stop')->assertOk()->assertCookieExpired(BrowserPush::COOKIE);
        $this->assertDatabaseCount('push_devices',0);
        $this->assertDatabaseCount('push_deliveries',0);
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_logout_revokes_this_device_but_keeps_the_other_device(): void
    {
        $this->registerDevice();
        $this->app['session']->forget(BrowserPush::COOKIE);
        $this->registerDevice(null,'second');
        $this->assertDatabaseCount('push_devices',2);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertDatabaseCount('push_devices',1);
    }

    public function test_disabled_feature_keeps_web_inbox_and_never_sends(): void
    {
        config(['browser_push.enabled'=>false]);
        $this->actingAs($this->reporter)->getJson(self::URL)->assertOk()->assertJsonPath('key',null);
        $this->postJson(self::URL.'/subscribe',$this->data())->assertStatus(503);
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->assertDatabaseCount('local_alerts',1);
        $this->artisan('dmeas:push-send')->assertSuccessful();
        $this->assertDatabaseCount('push_deliveries',0);
    }

    public function test_test_message_waits_and_does_not_create_an_incident_or_read(): void
    {
        $this->registerDevice();
        $this->postJson(self::URL.'/test')->assertStatus(202)->assertJsonPath('queued',true);
        $this->postJson(self::URL.'/test')->assertJsonPath('queued',false);
        $worker=app(PushDelivery::class);
        $mock=$this->client();
        $this->assertSame(0,$worker->run($mock)['accepted']);
        $this->travel(16)->seconds();
        $this->assertSame(1,$worker->run($mock)['accepted']);
        $this->assertSame('dmeas-test',$mock->requests[0]->getHeaderLine('Topic'));
        $this->getJson(self::URL)->assertJsonPath('test','accepted');
        $this->assertDatabaseCount('local_alerts',0);
        $this->assertDatabaseCount('incidents',1);
    }

    public function test_outside_and_expired_points_do_not_get_a_push(): void
    {
        $this->registerDevice();
        $this->enable($this->reporter,['latitude'=>'5.965000']);
        $other=$this->member('civilian');
        $this->app['session']->forget(BrowserPush::COOKIE);
        $this->registerDevice($other,'second');
        $this->enable($other);
        DB::table('alert_locations')->where('user_id',$other->id)->update(['expires_at'=>now('UTC')->addSecond()]);
        $this->travel(3)->seconds();
        $this->submit()->assertCreated();
        $mock=$this->client();
        app(PushDelivery::class)->run($mock);
        $this->assertDatabaseCount('local_alerts',0);
        $this->assertCount(0,$mock->requests);
    }

    public function test_registration_does_not_resend_historical_alerts(): void
    {
        $this->enable($this->reporter);
        $this->submit()->assertCreated();
        $this->travel(2)->seconds();
        $this->registerDevice();
        $this->assertSame(0,app(PushDelivery::class)->run($this->client())['accepted']);
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_newest_status_only_even_after_location_removal(): void
    {
        $this->prepare();
        $this->actingAs($this->reporter)->post('/alerts/stop')->assertRedirect();
        $this->event('Under Investigation',3);
        $this->event('Situation Under Control',4);
        $this->event('Closed',5);
        $this->travel(6)->minutes();
        $worker=app(PushDelivery::class);
        $this->assertSame(1,$worker->run($this->client())['accepted']);
        $this->assertDatabaseHas('push_deliveries',['event_id'=>DB::table('status_events')->max('id')]);
        $this->assertDatabaseCount('push_deliveries',1);
    }

    public function test_read_before_retry_suppresses_a_stale_notification(): void
    {
        $this->prepare();
        $worker=app(PushDelivery::class);
        $this->assertSame(1,$worker->run($this->client(503))['retry']);
        DB::table('local_alerts')->update(['read_sequence'=>2]);
        $this->travel(16)->seconds();
        $this->assertSame(1,$worker->run($this->client())['skipped']);
        $this->assertDatabaseHas('push_deliveries',['state'=>'skipped']);
    }

    public function test_retry_after_delay_is_observed_and_read_state_is_distinct(): void
    {
        $this->prepare();
        $worker=app(PushDelivery::class);
        $this->assertSame(1,$worker->run($this->client(429,60))['retry']);
        $this->travel(40)->seconds();
        $this->assertSame(0,$worker->run($this->client())['accepted']);
        $this->travel(21)->seconds();
        $this->assertSame(1,$worker->run($this->client(202))['accepted']);
        $this->assertDatabaseHas('push_deliveries',['attempts'=>2,'state'=>'accepted','http_code'=>202]);
        $this->assertDatabaseHas('local_alerts',['read_sequence'=>0]);
    }

    public function test_invalid_provider_subscription_is_retired(): void
    {
        $this->prepare();
        $this->assertSame(1,app(PushDelivery::class)->run($this->client(410))['retired']);
        $this->assertDatabaseCount('push_devices',0);
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_provider_redirect_is_a_permanent_failure(): void
    {
        $this->prepare();
        $this->assertSame(1,app(PushDelivery::class)->run($this->client(302))['failed']);
        $this->assertDatabaseHas('push_deliveries',['http_code'=>302,'state'=>'failed']);
    }

    public function test_expiry_stops_matching_without_removing_alerts(): void
    {
        $this->prepare();
        $this->travel(25)->hours();
        $this->assertSame(0,app(PushDelivery::class)->run($this->client())['accepted']);
        $this->assertDatabaseCount('push_devices',0);
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_stopped_or_inactive_civilian_is_excluded_at_send_time(): void
    {
        $this->prepare();
        DB::table('users')->where('id',$this->reporter->id)->update(['active'=>false]);
        $this->assertSame(0,app(PushDelivery::class)->run($this->client())['accepted']);
        $this->assertDatabaseCount('push_deliveries',0);
    }

    public function test_crashed_worker_claim_expires_and_retry_is_bounded(): void
    {
        $this->prepare();
        $worker=app(PushDelivery::class);
        $this->assertSame(1,$worker->run($this->client(503))['retry']);
        DB::table('push_deliveries')->update(['state'=>'sending','attempts'=>3,'next_at'=>now('UTC')->addSeconds(45)]);
        $this->assertSame(0,$worker->run($this->client())['accepted']);
        $this->travel(46)->seconds();
        $this->assertSame(1,$worker->run($this->client(500))['failed']);
        $this->assertDatabaseHas('push_deliveries',['attempts'=>4,'state'=>'failed']);
    }

    public function test_no_very_late_push_on_recovery(): void
    {
        $this->prepare();
        $this->travel(11)->minutes();
        $this->assertSame(0,app(PushDelivery::class)->run($this->client())['accepted']);
        $this->assertDatabaseCount('local_alerts',1);
    }

    public function test_scheduler_and_routes_registered(): void
    {
        $this->assertSame(4,collect(app('router')->getRoutes()->getRoutesByName())
            ->keys()->filter(fn($s)=>str_starts_with($s,'alerts.push.'))->count());
        $event=collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn($e)=>str_contains((string)($e->command ?? ''),'dmeas:push-send'));
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }
}
