<?php

namespace Tests\Feature;

use App\Models\{Role,User};
use App\Services\{BrowserPush,MonitoringLog,ProfileEmailCode,ProfilePhoto};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Hash,Notification,Password,Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class MyProfileTest extends TestCase
{
    use RefreshDatabase;
    protected const PW='Dmeas testing account 2026';
    protected const NEXT='New passphrase for training only';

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
        Storage::fake('local');
        Notification::fake();
        config(['browser_push.enabled'=>true]);
    }

    protected function account(string $role='civilian',bool $verified=true): User
    {
        $u=Role::where('code',$role)->sole()->users()->create([
            'name'=>'Kavindi Silva','email'=>Str::uuid().'@example.test','password'=>self::PW,
        ]);
        if ($verified) $u->markEmailAsVerified();
        return $u->refresh();
    }

    protected function enter(User $u): string
    {
        return $this->actingAs($u)->get('/my-profile')->assertOk()->viewData('version');
    }

    private function office(): int
    {
        $id=DB::table('districts')->insertGetId(['name'=>'Matara']);
        return DB::table('authorities')->insertGetId(['district_id'=>$id,'name'=>'South Response','type'=>'Police']);
    }

    protected function push(User $u): string
    {
        $raw=bin2hex(random_bytes(32));
        DB::table('push_devices')->insert(['user_id'=>$u->id,'browser_hash'=>hash('sha256',$raw),
            'endpoint_hash'=>hash('sha256','endpoint'.$raw),'key_hash'=>hash('sha256','key'.$raw),
            'subscription'=>'private test subscription','enabled_at'=>now('UTC'),'expires_at'=>now('UTC')->addDay()]);
        return $raw;
    }

    public function test_guests_and_disabled_accounts_cannot_use_profile(): void
    {
        $this->get('/my-profile')->assertRedirect('/login');
        $this->getJson('/my-profile/photo')->assertUnauthorized();
        $u=$this->account();
        $u->active=false;
        $u->save();
        $this->actingAs($u)->get('/my-profile/security')->assertForbidden();
        $this->post('/my-profile/details')->assertForbidden();
    }

    public function test_unverified_account_can_resend_but_cannot_access_role_details_or_replace_email(): void
    {
        $u=$this->account('officer',false);
        $this->actingAs($u)->get('/my-profile')->assertOk()->assertSee('Send verification email')->assertDontSee('Linked authorities');
        $this->post('/my-profile/email')->assertForbidden();
        $this->post('/my-profile/email/confirm')->assertForbidden();
    }

    public function test_civilian_sees_alert_state_without_coordinates_or_private_subscription(): void
    {
        $u=$this->account();
        $cookie=$this->push($u);
        DB::table('alert_locations')->insert(['user_id'=>$u->id,'latitude'=>5.955123,'longitude'=>80.540123,
            'selected_at'=>now('UTC')->subMinute(),'expires_at'=>now('UTC')->addMinutes(59)]);
        $page=$this->actingAs($u)->withCookie(BrowserPush::COOKIE,$cookie)->get('/my-profile');
        $page->assertOk()->assertSee('Alert settings')->assertSee('Active until')->assertSee('Registered on this browser')
            ->assertDontSee('5.955123')->assertDontSee('80.540123')->assertDontSee('private test subscription')
            ->assertDontSee('Linked authorities')->assertDontSee($u->getAuthPassword());
        $this->assertStringContainsString('no-store',$page->headers->get('Cache-Control'));
        $this->travel(61)->minutes();
        $this->get('/my-profile')->assertSee('No active location');
    }

    public function test_officer_only_sees_active_linked_authorities(): void
    {
        $u=$this->account('officer');
        $id=$this->office();
        DB::table('officer_authorities')->insert(['user_id'=>$u->id,'authority_id'=>$id]);
        $this->actingAs($u)->get('/my-profile')->assertOk()->assertSee('Linked authorities')->assertSee('South Response');
        DB::table('officer_authorities')->update(['active'=>false]);
        $this->get('/my-profile')->assertDontSee('South Response')->assertSee('No active authority links');
    }

    public function test_responder_sees_only_their_current_team_and_state(): void
    {
        $u=$this->account('responder');
        $id=DB::table('response_teams')->insertGetId(['authority_id'=>$this->office(),'name'=>'Test Rescue 01']);
        DB::table('team_members')->insert(['team_id'=>$id,'user_id'=>$u->id,'joined_at'=>now()->subMinute()]);
        $this->actingAs($u)->get('/my-profile')->assertOk()->assertSee('Test Rescue 01')->assertSee('Available');
        DB::table('team_members')->update(['left_at'=>now()]);
        $this->get('/my-profile')->assertDontSee('Test Rescue 01')->assertSee('No active team');
    }

    public function test_admin_menu_and_profile_have_security_and_staff_links(): void
    {
        $u=$this->account('admin');
        $this->actingAs($u)->get('/dashboard/admin')->assertOk()->assertSee(route('routing.profile'));
        $this->get('/my-profile')->assertOk()->assertSee('Administrator access')->assertSee('Staff accounts')
            ->assertSee(route('routing.profile.security'))->assertDontSee('Alert settings');
    }

    public function test_save_own_name_optional_phone_and_audit_without_changing_someone_else(): void
    {
        $u=$this->account();
        $other=$this->account();
        $version=$this->enter($u);
        $this->post('/my-profile/details',['version'=>$version,'name'=>'New Name','phone'=>'+94 77 123 4567'])->assertRedirect('/my-profile');
        $this->assertSame('New Name',$u->refresh()->name);
        $this->assertSame('+94 77 123 4567',$u->phone);
        $this->assertSame('Kavindi Silva',$other->refresh()->name);
        $this->assertDatabaseHas('audit_logs',['actor_id'=>$u->id,'action'=>'profile_details']);
        $this->post('/my-profile/details',['version'=>$this->enter($u),'name'=>'New Name','phone'=>''])->assertRedirect('/my-profile');
        $this->assertNull($u->refresh()->phone);
    }

    public function test_role_id_active_email_and_user_id_injection_is_refused(): void
    {
        $u=$this->account();
        $data=['version'=>$this->enter($u),'name'=>'Another name','phone'=>null];
        foreach (['user_id','role_id','email','active','email_verified_at'] as $key) {
            $this->post('/my-profile/details',$data+[$key=>1])->assertStatus(422);
        }
        $this->assertSame('Kavindi Silva',$u->refresh()->name);
        $this->assertSame('civilian',$u->role->code);
        $this->post('/my-profile/details',['version'=>$data['version'],'name'=>'','phone'=>'invalid'])->assertSessionHasErrors(['name','phone']);
    }

    public function test_stale_tab_cannot_overwrite_newer_details(): void
    {
        $u=$this->account();
        $version=$this->enter($u);
        DB::table('users')->where('id',$u->id)->update(['name'=>'Newer edit']);
        $this->post('/my-profile/details',['version'=>$version,'name'=>'Older edit','phone'=>null])->assertStatus(409);
        $this->assertSame('Newer edit',$u->refresh()->name);
    }

    public function test_security_lists_only_own_activity_and_safe_browser_label(): void
    {
        $u=$this->account();
        MonitoringLog::account('profile_password',$this->account()->id);
        MonitoringLog::account('login',$u->id);
        $this->actingAs($u)->withHeader('User-Agent','Windows Chrome/120 sensitive-marker')->get('/my-profile/security')
            ->assertOk()->assertSee('This session')->assertSee('Chrome on Windows')->assertSee('Signed in')
            ->assertDontSee('Password changed')->assertDontSee('sensitive-marker')->assertDontSee($u->password);
    }

    public function test_photo_is_reencoded_private_and_removable(): void
    {
        if (!ProfilePhoto::supported()) $this->markTestSkipped('PHP GD is needed for the photo round trip.');
        $u=$this->account();
        $version=$this->enter($u);
        $file=UploadedFile::fake()->image('portrait.png',120,80);
        $this->post('/my-profile/photo',compact('version')+['photo'=>$file])->assertRedirect('/my-profile')->assertSessionHasNoErrors();
        $this->assertTrue(ProfilePhoto::exists($u));
        $response=$this->get('/my-profile/photo')->assertOk()->assertHeader('Content-Type','image/jpeg');
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $info=getimagesizefromstring($response->getContent());
        $this->assertSame([320,320,IMAGETYPE_JPEG],array_slice($info,0,3));
        $this->assertFalse(ProfilePhoto::exists($this->account()));
        $this->get('/my-profile')->assertSee('Change photo');
        $this->post('/my-profile/photo/remove',compact('version'))->assertRedirect('/my-profile');
        $this->get('/my-profile/photo')->assertNotFound();
    }

    public function test_other_account_cannot_request_photo_by_id(): void
    {
        $owner=$this->account();
        ProfilePhoto::save($owner,'private image test');
        $this->actingAs($this->account())->get('/my-profile/photo?user_id='.$owner->id)->assertNotFound();
        $this->get('/my-profile/photo/'.$owner->id)->assertNotFound();
    }

    public function test_oversize_and_invalid_images_leave_existing_photo_in_place(): void
    {
        $u=$this->account();
        $version=$this->enter($u);
        ProfilePhoto::save($u,'existing');
        foreach ([UploadedFile::fake()->create('big.jpg',2050),UploadedFile::fake()->createWithContent('bad.png','invalid')] as $file) {
            $this->post('/my-profile/photo',compact('version')+['photo'=>$file])->assertSessionHasErrors('photo');
            $this->assertSame('existing',ProfilePhoto::read($u));
        }
    }

    public function test_wrong_current_password_short_reused_or_unconfirmed_new_password_are_rejected(): void
    {
        $u=$this->account();
        $data=['version'=>$this->enter($u),'current_password'=>self::PW,'password'=>self::NEXT,'password_confirmation'=>self::NEXT];
        foreach ([['current_password'=>'wrong'],['password_confirmation'=>'bad'],
            ['password'=>'short','password_confirmation'=>'short'],
            ['password'=>self::PW,'password_confirmation'=>self::PW],
            ['password'=>str_repeat('x',73),'password_confirmation'=>str_repeat('x',73)]] as $change) {
            $this->post('/my-profile/password',$change+$data)->assertSessionHasErrors();
        }
        $this->assertTrue(Hash::check(self::PW,$u->refresh()->password));
        $this->assertDatabaseMissing('audit_logs',['action'=>'profile_password']);
    }

    public function test_password_change_expires_reset_token_and_push_registration_only_for_owner(): void
    {
        $u=$this->account();
        $other=$this->account();
        $this->push($u);
        $this->push($other);
        $token=Password::createToken($u);
        $this->post('/login',['email'=>$u->email,'password'=>self::PW])->assertRedirect();
        $version=$this->get('/my-profile/security')->assertOk()->viewData('version');
        $this->post('/my-profile/password',compact('version')+['current_password'=>self::PW,
            'password'=>self::NEXT,'password_confirmation'=>self::NEXT])->assertRedirect('/my-profile/security');
        $u->refresh();
        $this->assertTrue(Hash::check(self::NEXT,$u->password));
        $this->assertFalse(Password::tokenExists($u,$token));
        $this->assertAuthenticatedAs($u);
        $this->get('/my-profile/security')->assertOk()->assertSee('Password changed')->assertSee('Enable browser notifications again');
        $this->assertDatabaseMissing('push_devices',['user_id'=>$u->id]);
        $this->assertDatabaseHas('push_devices',['user_id'=>$other->id]);
        $this->assertDatabaseHas('audit_logs',['actor_id'=>$u->id,'action'=>'profile_password']);
    }

    public function test_other_device_sign_out_requires_password_and_invalidates_previous_session_hash(): void
    {
        $u=$this->account();
        $this->post('/login',['email'=>$u->email,'password'=>self::PW])->assertRedirect();
        $old=session('password_hash_web');
        $this->assertNotEmpty($old);
        $version=$this->get('/my-profile/security')->assertOk()->viewData('version');
        $this->post('/my-profile/devices',compact('version')+['current_password'=>'wrong'])->assertSessionHasErrors('current_password');
        $this->post('/my-profile/devices',compact('version')+['current_password'=>self::PW])->assertRedirect('/my-profile/security');
        $this->assertTrue(Hash::check(self::PW,$u->refresh()->password));
        $this->assertNotSame($old,session('password_hash_web'));
        $this->get('/my-profile/security')->assertOk()->assertSee('Other sessions signed out');
        $this->withSession(['password_hash_web'=>$old])->getJson('/my-profile')->assertUnauthorized();
    }

    private function codes(User $u): array
    {
        $version=$this->enter($u);
        $address='new-address@example.test';
        $this->post('/my-profile/email',['version'=>$version,'email'=>strtoupper($address),'current_password'=>self::PW])
            ->assertRedirect('/my-profile/security')->assertSessionHas('profile.change');
        $codes=[];
        Notification::assertSentOnDemand(ProfileEmailCode::class,function ($n,$channels,$to) use (&$codes,$address,$u) {
            $this->assertSame(['mail'],$channels);
            $this->assertSame($n->newAddress?$address:$u->email,$to->routes['mail']);
            $this->assertMatchesRegularExpression('/^[0-9]{8}$/D',$n->code);
            $this->assertStringContainsString($n->code,implode(' ',$n->toMail($to)->introLines));
            $codes[$n->newAddress?'new_code':'old_code']=$n->code;
            return true;
        });
        $this->assertCount(2,$codes);
        $this->assertNotSame($codes['old_code'],$codes['new_code']);
        $this->assertNotSame($address,$u->fresh()->email);
        $this->get('/my-profile/security')->assertOk()->assertSee($address)->assertSee('Confirm email change')
            ->assertDontSee($codes['old_code'])->assertDontSee($codes['new_code']);
        return $codes+['version'=>$version,'current_password'=>self::PW];
    }

    public function test_email_needs_both_codes_and_current_password_and_changes_once(): void
    {
        $u=$this->account();
        $old=$u->email;
        $token=Password::createToken($u);
        $data=$this->codes($u);
        $this->post('/my-profile/email/confirm',['new_code'=>$data['old_code']]+$data)->assertSessionHasErrors('codes');
        $this->assertSame($old,$u->fresh()->email);
        $this->post('/my-profile/email/confirm',['current_password'=>'wrong']+$data)->assertSessionHasErrors('current_password');
        foreach (['current_password','old_code','new_code'] as $field) $this->assertNull(session()->getOldInput($field));
        $this->post('/my-profile/email/confirm',$data)->assertRedirect('/my-profile/security')->assertSessionMissing('profile.change');
        $this->assertSame('new-address@example.test',$u->refresh()->email);
        $this->assertTrue($u->hasVerifiedEmail());
        $this->assertTrue(Hash::check(self::PW,$u->password));
        $this->assertDatabaseMissing('password_reset_tokens',['email'=>$old]);
        $this->get('/my-profile')->assertOk()->assertSee('new-address@example.test');
        $this->post('/my-profile/email/confirm',$data)->assertSessionHasErrors('email');
        $this->assertSame(1,DB::table('audit_logs')->where('action','profile_email')->where('actor_id',$u->id)->count());
    }

    public function test_duplicate_and_same_addresses_and_wrong_password_do_not_send_codes(): void
    {
        $u=$this->account();
        $version=$this->enter($u);
        foreach ([$u->email,$this->account()->email] as $email) {
            $this->post('/my-profile/email',compact('version','email')+['current_password'=>self::PW])->assertSessionHasErrors('email');
        }
        $this->post('/my-profile/email',['version'=>$version,'email'=>'mail@example.test','current_password'=>'wrong'])->assertSessionHasErrors('current_password');
        Notification::assertNothingSent();
    }

    public function test_cancelled_change_never_changes_the_sign_in_email(): void
    {
        $u=$this->account();
        $data=$this->codes($u);
        $this->post('/my-profile/email/cancel',['version'=>$data['version']])->assertSessionMissing('profile.change');
        $this->post('/my-profile/email/confirm',$data)->assertSessionHasErrors('email');
        $this->assertSame($u->email,$u->fresh()->email);
    }

    public function test_expired_codes_are_rejected(): void
    {
        $u=$this->account();
        $data=$this->codes($u);
        $this->travel(16)->minutes();
        $this->post('/my-profile/email/confirm',$data)->assertSessionMissing('profile.change')->assertSessionHasErrors('email');
        $this->assertSame($u->email,$u->fresh()->email);
    }

    public function test_five_wrong_pairs_invalidate_request(): void
    {
        $u=$this->account();
        $data=$this->codes($u);
        for ($i=0;$i<5;$i++) {
            $this->post('/my-profile/email/confirm',['old_code'=>'00000000']+$data)->assertSessionHasErrors('codes');
        }
        $this->assertFalse(session()->has('profile.change'));
        $this->assertSame($u->email,$u->fresh()->email);
    }

    public function test_address_taken_after_codes_were_sent_cannot_overwrite_owner(): void
    {
        $u=$this->account();
        $data=$this->codes($u);
        $other=$this->account();
        $other->update(['email'=>'new-address@example.test']);
        $this->post('/my-profile/email/confirm',$data)->assertSessionHasErrors('email');
        $this->assertSame($u->email,$u->fresh()->email);
        $this->assertSame('new-address@example.test',$other->fresh()->email);
    }

    public function test_invalid_input_returns_to_its_own_page_even_after_other_requests(): void
    {
        $u=$this->account();
        $version=$this->enter($u);
        $this->from('/alerts/updates')->post('/my-profile/devices',['version'=>$version,'current_password'=>'incorrect'])
            ->assertRedirect('/my-profile/security')->assertSessionHasErrors('current_password');
        $this->withCookie(config('session.cookie'),session()->getId())->get('/my-profile/security')->assertOk()->assertSee('The current password is incorrect.');
        $this->from('/my-profile/photo')->post('/my-profile/details',['version'=>$version,'name'=>'','phone'=>null])
            ->assertRedirect('/my-profile')->assertSessionHasErrors('name');
    }

    public function test_session_hints_do_not_merge_different_accounts_or_expose_raw_identifiers(): void
    {
        $u=$this->account();
        $this->post('/login',['email'=>$u->email,'password'=>self::PW])->assertRedirect();
        $sessionId=session()->getId();
        $this->withCookie(config('session.cookie'),$sessionId);
        $response=$this->get('/my-profile/security')->assertOk();
        $this->assertCount(1,$response->viewData('sessions'));
        $response->assertDontSee($sessionId);
        $this->post('/logout')->assertRedirect();
        $other=$this->account('officer');
        $this->post('/login',['email'=>$other->email,'password'=>self::PW])->assertRedirect();
        $response=$this->withCookie(config('session.cookie'),session()->getId())->get('/my-profile/security')->assertOk();
        $this->assertCount(1,$response->viewData('sessions'));
        $response->assertDontSee($u->email);
    }
}
