<?php

namespace Tests\Feature;

use App\Models\Role;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use the in-memory SQLite test database only.');
        }
    }

    public function test_public_landing_page_explains_reporting_and_links_to_accounts(): void
    {
        $this->get('/')->assertOk()->assertViewIs('welcome')
            ->assertSee('Report a disaster.')->assertSee('Track the response.')
            ->assertSee('id="how"', false)->assertSee('id="help"', false)
            ->assertSee(route('login'))->assertSee(route('register'))
            ->assertSee(route('password.request'))->assertDontSee('name="password"', false);
        $this->assertGuest();
    }

    public static function roles(): array
    {
        return [['civilian'], ['officer'], ['responder'], ['admin']];
    }

    #[DataProvider('roles')]
    public function test_signed_in_visitors_can_return_to_their_own_dashboard(string $role): void
    {
        $this->seed(RoleSeeder::class);
        $user = Role::where('code', $role)->firstOrFail()->users()->create([
            'name' => 'Portal test', 'email' => $role.'@example.test',
            'password' => 'Example for tests only',
        ])->refresh();
        $this->actingAs($user)->get('/')->assertOk()->assertSee('Go to dashboard')
            ->assertSee(route('dashboard'))->assertDontSee('Create a civilian account')
            ->assertDontSee($user->email);
        $this->get('/dashboard')->assertRedirect('/dashboard/'.$role);
    }

    public function test_forms_keep_post_targets_csrf_and_local_assets(): void
    {
        foreach ([
            '/login' => 'login.store',
            '/register' => 'register.store',
            '/forgot-password' => 'password.email',
            '/reset-password/sample' => 'password.update',
        ] as $url => $name) {
            $this->get($url)->assertOk()->assertSee('method="POST"', false)
                ->assertSee('action="'.route($name).'"', false)->assertSee('name="_token"', false)
                ->assertSee('dmeas-portal.css')->assertSee('dmeas-portal.js')
                ->assertDontSee('name="role"', false)->assertDontSee('name="role_id"', false);
        }
        foreach (['dmeas-portal.css','dmeas-portal.js','dmeas-lighthouse.webp'] as $asset) {
            $this->assertFileExists(public_path($asset));
        }
    }

    public function test_registration_has_a_separate_confirmation_screen(): void
    {
        $this->get('/register')->assertSee('minlength="8"', false)
            ->assertSee('name="phone"', false)->assertSee('autocomplete="new-password"', false);
        $this->withSession(['civilian_registered' => true])->get('/register')
            ->assertSee('Account created')->assertSee('verification link')->assertSee(route('login'))
            ->assertDontSee('name="password"', false);
    }

    public function test_forgot_password_notice_and_reset_link_are_distinct(): void
    {
        $this->withSession(['notice' => 'Check your inbox.'])->get('/forgot-password')
            ->assertOk()->assertSee('Check your inbox.')->assertSee('role="status"', false)
            ->assertDontSee('name="token"', false)->assertDontSee('name="password"', false);
        $this->get('/reset-password/test-token?email=demo%40example.test')
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('name="token" value="test-token"', false)->assertSee('demo@example.test')
            ->assertSee('minlength="15"', false)->assertSee('name="password_confirmation"', false);
    }

    public function test_user_input_is_escaped_and_passwords_are_not_shown_again(): void
    {
        $input = '"><strong>Example</strong>';
        $this->get('/reset-password/test-token?email='.rawurlencode($input))
            ->assertOk()->assertSee($input)->assertDontSee($input, false);
        $post = $this->from('/login')->post('/login', [
            'email' => 'invalid', 'password' => 'Never redisplay this value',
        ]);
        $post->assertRedirect('/login')->assertSessionHasErrors('email');
        $message = session('errors')->first('email');
        $this->assertNotEmpty($message);

        // Follow the redirect with the session cookie issued by the login POST.
        $cookie = $post->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/login')->assertOk()
            ->assertSee('role="alert"', false)->assertSee($message)
            ->assertSee('value="invalid"', false)->assertDontSee('Never redisplay this value');
    }

    public function test_guest_landing_page_does_not_make_protected_pages_public(): void
    {
        foreach (['/dashboard','/reports/create','/my-reports','/officer/routing'] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
    }
}
