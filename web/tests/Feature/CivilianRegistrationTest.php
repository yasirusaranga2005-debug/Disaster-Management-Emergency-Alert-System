<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CivilianRegistrationTest extends TestCase
{
    use RefreshDatabase;

    // Only run this test suite in a disposable, in-memory database.
    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' ||
            DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Run these tests with SQLite :memory: in phpunit.xml.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Deliberately give the administrator the first ID to catch a hard-coded role.
        DB::table('roles')->insert([
            ['code' => 'admin', 'name' => 'Administrator'],
            ['code' => 'civilian', 'name' => 'Civilian'],
        ]);
    }

    private function details(): array
    {
        return [
            'name' => 'Sample Resident',
            'email' => 'Sample@Example.com',
            'phone' => '+94 77 123 4567',
            'password' => 'Test-only-password!',
            'password_confirmation' => 'Test-only-password!',
        ];
    }

    public function test_the_public_form_has_no_role_selector(): void
    {
        $this->get('/register')->assertOk()->assertSee('Create your account')
            ->assertSee('name="_token"', false)->assertDontSee('name="role_id"', false);
    }

    public function test_account_is_an_active_civilian_with_a_hashed_password(): void
    {
        $this->post('/register', $this->details())->assertRedirect('/register')
            ->assertSessionHas('civilian_registered', true);
        $this->get('/register')->assertSee('Account created');
        $user = User::sole();
        $this->assertSame('civilian', $user->role->code);
        $this->assertTrue($user->active);
        $this->assertSame('sample@example.com', $user->email);
        $this->assertSame('+94 77 123 4567', $user->phone);
        $this->assertTrue(Hash::check($this->details()['password'], $user->password));
        $this->assertSame(1, $user->role->users()->count());
    }

    public function test_phone_can_be_omitted(): void
    {
        $data = $this->details();
        unset($data['phone']);
        $this->post('/register', $data)->assertSessionHasNoErrors();
        $this->assertNull(User::sole()->phone);
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->post('/register', $this->details())->assertSessionHasNoErrors();
        $data = $this->details();
        $data['email'] = 'sample@example.com';
        $this->post('/register', $data)->assertSessionHasErrors('email');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_users_cannot_choose_privileged_fields(): void
    {
        foreach (['role_id' => Role::where('code', 'admin')->firstOrFail()->id, 'role' => 'admin', 'active' => true] as $key => $value) {
            $this->post('/register', $this->details() + [$key => $value])->assertSessionHasErrors($key);
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_bad_form_values_are_rejected_without_echoing_passwords(): void
    {
        $data = $this->details();
        $data['name'] = ' ';
        $data['phone'] = 'abc';
        $data['email'] = 'bad-email';
        $data['password_confirmation'] = 'DifferentPassword';
        $post = $this->from('/register')->post('/register', $data);
        $post->assertSessionHasErrors(['name', 'email', 'phone', 'password_confirmation']);
        $cookie = $post->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/register')->assertSee('Check your details')->assertDontSee($data['password'])
            ->assertDontSee($data['password_confirmation']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_invalid_field_types_show_a_readable_error(): void
    {
        $data = $this->details();
        $data['name'] = $data['email'] = $data['phone'] = ['unexpected'];
        $post = $this->from('/register')->post('/register', $data);
        $post->assertSessionHasErrors(['name', 'email', 'phone']);
        $cookie = $post->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/register')->assertOk()->assertSee('Check your details');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_short_password_is_rejected(): void
    {
        $data = $this->details();
        $data['password'] = $data['password_confirmation'] = 'short';
        $this->post('/register', $data)->assertSessionHasErrors('password');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_no_account_is_created_when_the_civilian_role_is_missing(): void
    {
        DB::table('roles')->where('code', 'civilian')->delete();
        $this->post('/register', $this->details())->assertSessionHasErrors('registration');
        $this->assertDatabaseCount('users', 0);
    }
}
