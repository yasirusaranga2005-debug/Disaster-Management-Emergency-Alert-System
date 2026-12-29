<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = '/dashboard/admin';
    private const STAFF = '/dashboard/admin?panel=staff';
    private const INVITE = '/dashboard/admin?panel=invite';
    private const AGENCIES = '/admin/authorities';

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use only an in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(RoleSeeder::class);
    }

    private function member(string $role, string $name, bool $verified = true, bool $active = true): User
    {
        $id = DB::table('users')->insertGetId([
            'role_id' => Role::where('code', $role)->firstOrFail()->id,
            'name' => $name,
            'email' => strtolower(str_replace(' ','.',$name)).'@example.test',
            'password' => 'unused-in-this-test',
            'active' => $active,
            'email_verified_at' => $verified ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::findOrFail($id);
    }

    public function test_all_four_admin_locations_keep_the_menu_and_one_active_link(): void
    {
        $this->actingAs($this->member('admin','Test Admin'));
        foreach ([self::HOME,self::AGENCIES,self::STAFF,self::INVITE] as $path) {
            $response = $this->get($path)->assertOk();
            $response->assertSeeInOrder(['>Dashboard<','>Authorities<','>Staff accounts<','>Invite staff<'],false);
            $response->assertDontSee('href="#dm-staff"',false)->assertDontSee('href="#dm-invite"',false);
            $this->assertMatchesRegularExpression(
                '~href="'.preg_quote(url($path), '~').'"\s+aria-current="page"~', $response->getContent()
            );
            $this->assertSame(1,substr_count($response->getContent(),'aria-current="page"'));
        }
    }

    public function test_dashboard_staff_and_invitation_have_separate_content(): void
    {
        $this->actingAs($this->member('admin','Test Admin'));
        $invited = $this->member('responder','New Responder',false);
        $this->member('officer','Previous Officer',true,false);
        $this->get(self::HOME)->assertOk()->assertSee('Recently added staff')
            ->assertSee('New Responder')->assertDontSee('id="invite-form"',false)->assertDontSee('Save role');
        $this->get(self::STAFF)->assertOk()->assertSee('id="staff-filter"',false)
            ->assertSee('Save role')->assertSee('Resend link')->assertSee('Deactivate')
            ->assertSee('Reactivate and send link')->assertSee('data-staff-id="'.$invited->id.'"',false)
            ->assertDontSee('id="invite-form"',false);
        $this->get(self::INVITE)->assertOk()->assertSee('id="invite-form"',false)
            ->assertSee('Invitation preview')->assertSee('Send invitation')
            ->assertDontSee('Previous Officer')->assertDontSee('New Responder')->assertDontSee('Save role');
        Notification::assertNothingSent();
    }

    public function test_pagination_keeps_the_directory_and_manage_opens_the_right_person(): void
    {
        $this->actingAs($this->member('admin','Test Admin'));
        for ($n=1; $n<=10; $n++) {
            $last = $this->member('officer','Officer '.$n);
        }
        $response = $this->get(self::STAFF.'&member='.$last->id)->assertOk()
            ->assertSee('panel=staff&amp;page=2',false);
        $this->assertMatchesRegularExpression(
            '~<details id="member-'.$last->id.'"[^>]*\sopen\b~', $response->getContent()
        );
        $this->get(self::STAFF.'&page=2')->assertOk()->assertSee('Officer 1')
            ->assertDontSee('Officer 10')->assertSee('panel=staff&amp;page=1',false);
    }

    public function test_role_and_verification_checks_still_apply_to_direct_links(): void
    {
        $this->get(self::STAFF)->assertRedirect('/login');
        foreach (['officer','responder','civilian'] as $code) {
            $this->actingAs($this->member($code,'Test '.$code));
            $this->get(self::STAFF)->assertForbidden();
            $this->get(self::INVITE)->assertForbidden();
            $response = $this->get('/dashboard/'.$code.'?panel=staff')->assertOk()
                ->assertDontSee('Invite staff')->assertDontSee('Staff accounts');
            if ($code === 'officer') {
                $response->assertSee('Review reports')->assertSee('Authority routing');
            }
            if ($code !== 'responder') {
                $response->assertSee('My reports')->assertSee('aria-current="page"',false);
            }
        }
        $this->actingAs($this->member('admin','Unverified Admin',false));
        $this->get(self::INVITE)->assertDontSee('Send invitation')->assertDontSee('Staff accounts');
    }

    public function test_invalid_invitation_stays_on_form_with_previous_values(): void
    {
        $this->actingAs($this->member('admin','Test Admin'));
        $this->from(self::INVITE)->post('/admin/staff',[
            'name'=>'Sam Silva','email'=>'bad-email','role'=>'responder',
        ])->assertRedirect(self::INVITE)->assertSessionHasErrors('email');
        $this->get(self::INVITE)->assertOk()->assertSee('value="Sam Silva"',false)->assertSee('bad-email');
        Notification::assertNothingSent();
    }
}
