<?php
namespace Tests\Feature;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;
    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Disallowed database connection in tests.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder)->run();
    }

    private function credentials(): array {
        return ['email'=>'test@EXAMPLE.com','password'=>'LocalTestOnly!'];
    }

    private function addUser(string $code='civilian'): User {
        $d=$this->credentials();
        return Role::where('code',$code)->firstOrFail()->users()->create(['name'=>'Sam Test','email'=>strtolower($d['email']),'password'=>$d['password']])->refresh();
    }
    public static function cases(): array {
        return [['civilian','Civilian'],['officer','Government Officer'],['responder','Emergency Responder'],['admin','Administrator']];
    }

    #[DataProvider('cases')]
    public function test_logins_and_dashboard_permissions($code, $title): void
    {
        $u=$this->addUser($code);
        $this->get('/login')->assertOk()->assertSee('name="_token"',false)->assertDontSee('name="role"',false)->assertSee('/register');
        $sid=session()->getId();
        $this->post('/login',$this->credentials()+['role'=>'admin','role_id'=>4])->assertRedirect('/dashboard/'.$code);
        $this->assertNotSame($sid,session()->getId());
        $this->assertAuthenticatedAs($u);
        $this->get('/login')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertRedirect('/dashboard/'.$code);
        $d=$this->get('/dashboard/'.$code)->assertOk()->assertSee($title.' Dashboard')->assertSee('Sam Test')->assertSee('Sign out');
        $this->assertTrue($d->headers->hasCacheControlDirective('no-store'));
        foreach(self::cases() as [$other]){
            if ($other!==$code) $this->get('/dashboard/'.$other)->assertForbidden();
        }
        $this->get('/logout')->assertStatus(405);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->get('/dashboard/'.$code)->assertRedirect('/login');
    }

    public function test_login_after_registration(): void {
        $data=$this->credentials();
        $this->post('/register',$data+['password_confirmation'=>$data['password'],'name'=>'Sam Test'])->assertRedirect('/register');
        $this->get('/register')->assertSee('/login');
        $this->post('/login',$data)->assertRedirect('/dashboard/civilian');
        $this->get('/dashboard/civilian')->assertOk();
    }

    public function test_guests():void {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/dashboard/admin')->assertRedirect('/login');
    }

    public function test_failure_message():void {
        $this->addUser();
        $d=$this->credentials();
        $d['password']='invalid-password';
        $post = $this->post('/login',$d);
        $post->assertSessionHasErrors('email')->assertRedirect('/login');
        $this->assertGuest();
        $cookie = $post->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/login')->assertSee('Unable to sign in')->assertDontSee($d['password'])->assertSee($d['email']);
        $d['email']='unknown@example.test';
        $post = $this->post('/login',$d);
        $post->assertSessionHasErrors('email');
        $cookie = $post->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/login')->assertSee('Unable to sign in');
    }

    public function test_inactive_user():void {
        $u=$this->addUser();$u->active=false;$u->save();
        $this->post('/login',$this->credentials()+['active'=>true])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->actingAs($u)->get('/dashboard/civilian')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_other_role():void {
        DB::table('roles')->insert(['code'=>'other','name'=>'Unknown role']);
        $this->addUser('other');
        $this->post('/login',$this->credentials())->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_throttling_and_expiry():void {
        $this->addUser();
        $d=$this->credentials();
        $d['password']='wrong';
        for($i=0;$i<5;$i++) $this->post('/login',$d)->assertSessionHasErrors('email');
        $post = $this->post('/login',$this->credentials());
        $post->assertSessionHasErrors('email');
        $cookie = $post->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/login')->assertSee('Please try again in');
        $this->assertGuest();
        $this->travel(61)->seconds();
        $this->post('/login',$this->credentials())->assertRedirect('/dashboard/civilian');
    }

    public function test_password_limit_and_validation(): void {
        $this->addUser();
        foreach([str_repeat('x',73),"first\0last"] as $p) {
            $this->post('/login',['email'=>'test@example.com','password'=>$p])->assertSessionHasErrors('email');
            $this->assertGuest();
        }
        $this->from('/login')->post('/login',['email'=>['1'],'password'=>[]])->assertSessionHasErrors(['email','password']);
        $this->get('/login')->assertOk();
    }
}
