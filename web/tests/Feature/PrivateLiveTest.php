<?php

namespace Tests\Feature;

use App\Models\{Role,User};
use App\Services\PrivateLive;
use Database\Seeders\RoleSeeder;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth,Broadcast,DB,Queue};
use Illuminate\Support\Str;
use Tests\TestCase;

final class PrivateLiveTest extends TestCase
{
    use RefreshDatabase;

    private object $transport;
    private const TOKEN='sample-form-token-not-real';
    private const URL='/broadcasting/auth';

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
        $this->seed(RoleSeeder::class);
        config([
            'queue.default'=>'database', 'queue.connections.database.connection'=>'sqlite',
            'queue.connections.database.queue'=>'dmeas-live','queue.connections.database.table'=>'jobs',
            'broadcasting.default'=>'reverb','broadcasting.connections.reverb'=>[
                'driver'=>'reverb','options'=>['host'=>'127.0.0.1','port'=>8080,'scheme'=>'http'],
                'key'=>'sample-public-key','secret'=>'test-secret-never-render','app_id'=>'demo',
            ],
        ]);
        // Real Laravel channel matching, guard lookup and controller. Fake only the external signer and transport.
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
        require base_path('routes/dmeas-private-channel.php');
    }

    private function account(string $role='civilian',bool $verified=true): User
    {
        $user=Role::where('code',$role)->sole()->users()->create([
            'name'=>'Demo Reader','email'=>Str::uuid().'@example.test','password'=>'Example testing account 2026',
        ]);
        if ($verified) $user->markEmailAsVerified();
        return $user->refresh();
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

    private function authorizeWire(string $channel,mixed $id='1234.5678',string $csrf=self::TOKEN)
    {
        return $this->postJson(self::URL,['channel_name'=>$channel,'socket_id'=>$id],['X-CSRF-TOKEN'=>$csrf]);
    }

    private function send(string $wire,array $extra=[],string $csrf=self::TOKEN)
    {
        return $this->postJson('/live-check/probe',['page'=>$wire]+$extra,['X-CSRF-TOKEN'=>$csrf]);
    }

    public function test_each_role_can_join_only_its_own_channel(): void
    {
        $accounts=[];
        foreach (array_keys(PrivateLive::ROLES) as $role) $accounts[$role]=$this->account($role);
        foreach ($accounts as $role=>$user) {
            $this->enter($user);
            $this->assertMatchesRegularExpression('/^private-dmeas\.live\.'.$role.'\.[a-f0-9]{64}$/',$this->wire($user));
            foreach ($accounts as $recipient) {
                $response=$this->authorizeWire($this->wire($recipient));
                if ($recipient->is($user)) $response->assertOk()->assertExactJson(['auth'=>'sample-public-key:fake']);
                else $response->assertForbidden();
            }
        }
    }

    public function test_another_account_with_the_same_role_cannot_join_or_target_the_first(): void
    {
        $a=$this->account(); $b=$this->account();
        $this->enter($b);
        $this->authorizeWire($this->wire($a))->assertForbidden();
        $this->send($this->wire($a))->assertForbidden();
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_guest_cannot_open_send_or_authorize(): void
    {
        $wire=$this->wire($this->account());
        $this->getJson('/live-check')->assertUnauthorized();
        $this->send($wire)->assertUnauthorized();
        $this->authorizeWire($wire)->assertForbidden();
    }

    public function test_unverified_or_disabled_users_cannot_join(): void
    {
        $u=$this->account('responder',false);
        $this->enter($u);
        $this->getJson('/live-check')->assertForbidden();
        $this->authorizeWire('private-dmeas.live.responder.'.str_repeat('a',64))->assertForbidden();
        $v=$this->account('officer');
        $wire=$this->wire($v);
        $this->enter($v);
        DB::table('users')->where('id',$v->id)->update(['active'=>false]);
        $this->authorizeWire($wire)->assertForbidden();
        $this->getJson('/live-check')->assertForbidden();
        $this->send($wire)->assertForbidden();
    }

    public function test_role_change_invalidates_previous_channel_and_page(): void
    {
        $u=$this->account('officer');
        $this->enter($u);
        $wire=$this->wire($u);
        DB::table('users')->where('id',$u->id)->update(['role_id'=>Role::where('code','responder')->value('id')]);
        $this->authorizeWire($wire)->assertForbidden();
        $this->send($wire)->assertForbidden();
        $this->authorizeWire($this->wire($u))->assertOk();
    }

    public function test_wrong_prefix_role_socket_method_and_csrf_are_denied(): void
    {
        $u=$this->account();$this->enter($u);$wire=$this->wire($u);
        foreach (['presence-'.substr($wire,8),str_replace('civilian','admin',$wire),$wire.'.other'] as $wrong) {
            $this->authorizeWire($wrong)->assertForbidden();
        }
        $this->authorizeWire($wire,['1234.5'])->assertForbidden();
        $this->authorizeWire($wire,'not-a-socket')->assertForbidden();
        $this->authorizeWire($wire,'1234.5','outdated')->assertForbidden();
        $this->getJson(self::URL.'?channel_name='.$wire.'&socket_id=1.2',['X-CSRF-TOKEN'=>self::TOKEN])->assertForbidden();
        $this->send($wire,[],'old')->assertStatus(419);
    }

    public function test_stale_session_cannot_join_after_password_change(): void
    {
        $u=$this->account();$this->enter($u);$wire=$this->wire($u);
        $u->password='A changed demo password 2026';$u->save();
        $this->authorizeWire($wire)->assertForbidden();
    }

    public function test_page_has_no_secret_or_personal_details_and_never_sends_automatically(): void
    {
        $u=$this->account('admin');$this->enter($u);
        $this->get('/live-check')->assertOk()->assertSee('Run test')->assertSee('Administrator')
            ->assertSee($this->wire($u))->assertDontSee($u->email)->assertDontSee('test-secret-never-render')
            ->assertHeader('Cache-Control','no-store, private');
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_custom_payload_or_recipient_is_never_accepted(): void
    {
        $u=$this->account('responder');$this->enter($u);
        foreach (['message','role','recipient','user_id','channel','receipt'] as $field) {
            $this->send($this->wire($u),[$field=>'invalid'])->assertForbidden();
        }
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_encrypted_job_sends_only_a_matching_receipt_to_a_private_channel(): void
    {
        $u=$this->account('responder');$this->enter($u);$wire=$this->wire($u);
        $receipt=$this->send($wire)->assertStatus(202)->json('receipt');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/',$receipt);
        $row=DB::table('jobs')->sole();
        $this->assertStringNotContainsString($receipt,$row->payload);
        $this->assertStringNotContainsString(substr($wire,8),$row->payload);
        $this->assertSame([], $this->transport->sent);
        Queue::connection('database')->pop('dmeas-live')->fire();
        $this->assertDatabaseCount('jobs',0);
        $this->assertCount(1,$this->transport->sent);
        [$channels,$event,$payload]=$this->transport->sent[0];
        $this->assertCount(1,$channels);
        $this->assertInstanceOf(PrivateChannel::class,$channels[0]);
        $this->assertSame($wire,(string)$channels[0]);
        $this->assertSame('dmeas.live.check',$event);
        $this->assertSame(['receipt'=>$receipt],$payload);
    }

    public function test_revoked_account_is_checked_again_by_worker(): void
    {
        $u=$this->account();$this->enter($u);
        $this->send($this->wire($u))->assertStatus(202);
        DB::table('users')->where('id',$u->id)->update(['active'=>false]);
        Queue::connection('database')->pop('dmeas-live')->fire();
        $this->assertSame([],$this->transport->sent);
    }

    public function test_expired_job_is_discarded(): void
    {
        $u=$this->account();$this->enter($u);
        $this->send($this->wire($u))->assertStatus(202);
        $this->travel(61)->seconds();
        Queue::connection('database')->pop('dmeas-live')->fire();
        $this->assertSame([],$this->transport->sent);
    }

    public function test_only_local_transport_and_database_queue_are_accepted(): void
    {
        $u=$this->account();$this->enter($u);
        config(['queue.default'=>'sync']);
        $this->send($this->wire($u))->assertStatus(503);
        config(['queue.default'=>'database','broadcasting.connections.reverb.options.host'=>'example.invalid']);
        $this->get('/live-check')->assertStatus(503);
        $this->assertDatabaseCount('jobs',0);
    }

    public function test_offline_error_is_sanitised(): void
    {
        $u=$this->account();$this->enter($u);
        $this->send($this->wire($u))->assertStatus(202);
        $this->transport->offline=true;
        try {
            Queue::connection('database')->pop('dmeas-live')->fire();
            $this->fail('An offline test must not pass.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Private test delivery failed. Check the local Reverb server.',$e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }
}
