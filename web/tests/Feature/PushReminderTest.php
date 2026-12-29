<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PushReminderTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'id="dpr-template"';
    private const PASSWORD = 'OnlyForLocalTests!';

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use the SQLite in-memory test configuration.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config(['browser_push.enabled' => true]);
    }

    private function account(string $role = 'civilian', bool $verified = true): User
    {
        $user = Role::where('code', $role)->firstOrFail()->users()->create([
            'name' => 'Demo Civilian', 'email' => $role.'@example.test', 'password' => self::PASSWORD,
        ]);
        if ($verified) $user->markEmailAsVerified();
        return $user->refresh();
    }

    private function signIn(User $user, string $to = '/dashboard/civilian'): void
    {
        $response = $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $response->assertRedirect($to);
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue());
    }

    public function test_sign_in_arms_one_reminder_with_a_direct_settings_link(): void
    {
        $this->signIn($this->account());
        $r = $this->get('/dashboard/civilian')->assertOk()->assertSee(self::MARKER, false)
            ->assertSee('role="alertdialog"', false)
            ->assertSee(route('alerts.index').'#bp', false)
            ->assertSee(route('alerts.push.state'), false)
            ->assertSee('Remind me next sign-in')
            ->assertSee('dmeas-push-reminder.js')
            ->assertSessionMissing('dmeas_push_signin');
        $this->assertSame(1, substr_count($r->getContent(), self::MARKER));
        $this->get('/dashboard/civilian')->assertOk()->assertDontSee(self::MARKER, false);
        $this->get('/alerts')->assertOk()->assertDontSee(self::MARKER, false)
            ->assertSee('id="bp"', false)->assertSee('dmeas-push-reminder.js');
        $this->assertDatabaseCount('push_devices', 0);
        $this->assertDatabaseCount('push_deliveries', 0);
    }

    public function test_redirects_and_background_requests_do_not_consume_the_reminder(): void
    {
        $user = $this->account();
        $this->withSession(['url.intended' => url('/dashboard')]);
        $this->signIn($user, '/dashboard');
        $this->get('/dashboard')->assertRedirect('/dashboard/civilian');
        $this->getJson('/alerts/updates')->assertOk()->assertSessionHas('dmeas_push_signin', (string) $user->id);
        $this->get('/dashboard/civilian')->assertOk()->assertSee(self::MARKER, false);
    }

    public function test_login_to_local_alerts_preserves_destination(): void
    {
        $user = $this->account();
        $this->withSession(['url.intended' => url('/alerts')]);
        $this->signIn($user, '/alerts');
        $this->get('/alerts')->assertOk()->assertSee(self::MARKER, false)
            ->assertSee('id="bp-enable"', false)->assertSee('dmeas-push.js');
        $this->get('/dashboard/civilian')->assertDontSee(self::MARKER, false);
    }

    public function test_logout_clears_pending_state_and_the_next_login_rearms_it(): void
    {
        $user = $this->account();
        $this->signIn($user);
        $this->post('/logout')->assertRedirect('/login')->assertSessionMissing('dmeas_push_signin');
        $this->signIn($user);
        $this->get('/dashboard/civilian')->assertOk()->assertSee(self::MARKER, false);
    }

    public static function excluded(): array
    {
        return [['civilian', false], ['officer', true], ['responder', true], ['admin', true]];
    }

    #[DataProvider('excluded')]
    public function test_no_staff_or_unverified_reminders(string $role, bool $verified): void
    {
        $this->signIn($this->account($role, $verified), '/dashboard/'.$role);
        $this->get('/dashboard/'.$role)->assertOk()->assertDontSee(self::MARKER, false)
            ->assertSessionMissing('dmeas_push_signin');
    }

    public function test_disabled_push_is_silent(): void
    {
        config(['browser_push.enabled' => false]);
        $this->signIn($this->account());
        $this->get('/dashboard/civilian')->assertOk()->assertDontSee(self::MARKER, false)
            ->assertSessionMissing('dmeas_push_signin');
    }

    public function test_failure_and_unrelated_session_do_not_prompt(): void
    {
        $user = $this->account();
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionMissing('dmeas_push_signin');
        $this->actingAs($user)->withSession(['dmeas_push_signin' => '99999'])
            ->get('/dashboard/civilian')->assertOk()->assertDontSee(self::MARKER, false);
    }

    public static function existingDevices(): array
    {
        return [
            'same browser and account' => [true, false, true],
            'different account' => [false, false, false],
            'expired opt-in' => [true, true, false],
        ];
    }

    #[DataProvider('existingDevices')]
    public function test_sign_in_keeps_only_a_current_same_user_registration(bool $same, bool $expired, bool $keep): void
    {
        $user = $this->account();
        $owner = $same ? $user : Role::where('code', 'civilian')->firstOrFail()->users()->create([
            'name' => 'Other civilian', 'email' => 'other@example.test', 'password' => self::PASSWORD,
        ]);
        $token = bin2hex(random_bytes(32));
        $until = now('UTC')->addMinutes($expired ? -5 : 7)->format('Y-m-d H:i:s.u');
        DB::table('push_devices')->insert([
            'user_id' => $owner->id, 'browser_hash' => hash('sha256', $token),
            'endpoint_hash' => hash('sha256', 'demo-device'), 'key_hash' => hash('sha256', 'demo-key'),
            'subscription' => 'inert-test-fixture', 'enabled_at' => now('UTC')->subHour(), 'expires_at' => $until,
        ]);
        $this->withCookie(\App\Services\BrowserPush::COOKIE, $token);
        $this->signIn($user);
        $this->assertDatabaseCount('push_devices', $keep ? 1 : 0);
        if ($keep) {
            $this->assertSame($until, DB::table('push_devices')->value('expires_at'));
            $this->post('/logout')->assertRedirect('/login');
            $this->assertDatabaseCount('push_devices', 0);
        }
    }
}
