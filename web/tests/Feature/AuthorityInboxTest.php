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

class AuthorityInboxTest extends TestCase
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
        $db = DB::connection();
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Use only the in-memory SQLite test database.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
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

    private const ADMIN = '/admin/authorities';
    private const ROUTING = '/officer/routing';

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

    private function submit(array $override = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->officer)
            ->postJson(self::QUEUE.'/'.$this->case->reference.'/decision', $override + [
                'decision' => 'Verified', 'confirmed_severity' => 'High',
                'radius_m' => 750, 'location_checked' => true,
            ]);
    }

    private const INBOX = '/officer/inbox';

    private function prepare(?User $colleague = null): int
    {
        $this->add(['officers' => array_filter([$this->officer->id, $colleague?->id])]);
        $this->submit()->assertCreated();
        return DB::table('referrals')->value('id');
    }

    private function url(int $id): string
    {
        return self::INBOX.'/'.$id.'/receipt';
    }

    private function stage(string $status): void
    {
        DB::table('status_events')->insert([
            'incident_id' => $this->case->id, 'actor_id' => $this->officer->id,
            'sequence_no' => 1 + DB::table('status_events')->where('incident_id', $this->case->id)->max('sequence_no'),
            'recorded_at' => now('UTC'), 'status' => $status,
        ]);
    }

    public function test_an_existing_referral_appears_without_exposing_the_reporter_or_evidence(): void
    {
        $id = $this->prepare();
        $this->get(self::INBOX)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Demo Galle Rescue')->assertSee($this->case->reference)->assertSee('750 m radius')
            ->assertSee('Automatic referral')->assertSee('Acknowledge receipt')->assertSee($this->url($id))
            ->assertDontSee($this->reporter->email)->assertDontSee('Test Civilian')->assertDontSee('Test information only.')
            ->assertDontSee('6.032000')->assertDontSee('80.216000')->assertDontSee('Internal only');
        $this->assertDatabaseCount('referral_receipts', 0);
    }

    public function test_another_linked_officer_can_confirm_and_both_views_show_the_receipt(): void
    {
        $colleague = $this->member('officer');
        DB::table('users')->where('id', $colleague->id)->update(['name' => 'Office Reader']);
        $id = $this->prepare($colleague);
        $this->actingAs($colleague)->get(self::INBOX, ['X-DMEAS-Panel' => 'list'])
            ->assertOk()->assertSee('id="ar-content"', false)->assertDontSee('<html', false)
            ->assertSee($this->case->reference);
        $this->get(self::ROUTING)->assertOk()->assertDontSee($this->case->reference);
        $this->postJson($this->url($id), [
            'acknowledged_by' => $this->admin->id, 'acknowledged_at' => '2000-01-01', 'referral_id' => 77,
        ])->assertCreated()->assertJsonPath('created', true);
        $receipt = DB::table('referral_receipts')->sole();
        $this->assertEquals($id, $receipt->referral_id);
        $this->assertEquals($colleague->id, $receipt->acknowledged_by);
        $this->assertStringNotContainsString('2000-01-01', $receipt->acknowledged_at);
        $this->actingAs($this->officer)->get(self::INBOX)->assertOk()->assertDontSee($this->case->reference);
        $this->get(self::INBOX.'?box=received')->assertOk()->assertSee('Office Reader')->assertDontSee('Confirm receipt');
        $this->get(self::ROUTING, ['X-DMEAS-Panel' => 'list'])->assertOk()->assertSee('Office Reader')->assertSee('Acknowledged');
        $this->assertDatabaseCount('status_events', 2);
        $this->assertDatabaseCount('assignments', 0);
        $this->actingAs($this->reporter)->get('/my-reports')->assertOk()->assertSee('Verified')
            ->assertDontSee('Office Reader')->assertDontSee('Authority inbox');
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_first_receipt_survives_retries_and_a_second_officer(): void
    {
        $second = $this->member('officer');
        $url = $this->url($this->prepare($second));
        $this->postJson($url)->assertCreated();
        $first = (array) DB::table('referral_receipts')->sole();
        $this->postJson($url)->assertOk()->assertJsonPath('created', false);
        $this->actingAs($second)->postJson($url)->assertOk()->assertJsonPath('created', false);
        $this->assertSame($first, (array) DB::table('referral_receipts')->sole());
        $this->assertDatabaseCount('referral_receipts', 1);
    }

    public function test_two_offices_can_acknowledge_independently(): void
    {
        $this->add(['name' => 'Office B']);
        $this->prepare();
        [$one, $two] = DB::table('referrals')->orderBy('id')->pluck('id')->all();
        $this->postJson($this->url($one))->assertCreated();
        $this->get(self::INBOX)->assertOk()->assertSee($this->url($two))->assertDontSee($this->url($one));
        $this->postJson($this->url($two))->assertCreated();
        $this->assertDatabaseCount('referral_receipts', 2);
    }

    public function test_an_unlinked_officer_cannot_read_or_acknowledge_a_known_reference(): void
    {
        $id = $this->prepare();
        $other = $this->member('officer');
        $this->add(['name' => 'Elsewhere', 'officers' => [$other->id]]);
        $this->actingAs($other)->get(self::INBOX.'?q=Galle', ['X-DMEAS-Panel' => 'list'])
            ->assertOk()->assertDontSee('Demo Galle Rescue')->assertDontSee($this->case->reference);
        $this->postJson($this->url($id))->assertNotFound();
        $this->assertDatabaseCount('referral_receipts', 0);
    }

    public function test_the_reporting_officer_cannot_acknowledge_their_own_incident(): void
    {
        $writer = $this->member('officer');
        $this->case = $this->reportBy($writer);
        $id = $this->prepare($writer);
        $this->actingAs($writer)->get(self::INBOX)->assertOk()->assertDontSee($this->case->reference);
        $this->postJson($this->url($id))->assertNotFound();
        $this->assertDatabaseCount('referral_receipts', 0);
    }

    public function test_guests_cannot_use_the_inbox(): void
    {
        $this->getJson(self::INBOX)->assertUnauthorized();
        $this->postJson($this->url(1))->assertUnauthorized();
        $this->get(self::INBOX)->assertRedirect(route('login'));
    }

    public static function excluded(): array
    {
        return [['admin', true, true], ['civilian', true, true], ['responder', true, true],
            ['officer', false, true], ['officer', true, false]];
    }

    #[DataProvider('excluded')]
    public function test_access_requires_an_active_verified_officer(string $role, bool $active, bool $verified): void
    {
        $id = $this->prepare();
        $this->actingAs($this->member($role, $active, $verified))->getJson(self::INBOX)->assertForbidden();
        $this->postJson($this->url($id))->assertForbidden();
        $this->assertDatabaseCount('referral_receipts', 0);
    }

    public static function removal(): array
    {
        return [['authorities'], ['officer_authorities']];
    }

    #[DataProvider('removal')]
    public function test_removing_access_hides_the_live_card_and_blocks_a_stale_form(string $table): void
    {
        $id = $this->prepare();
        $this->get(self::INBOX)->assertOk()->assertSee($this->case->reference);
        DB::table($table)->update(['active' => false]);
        $this->get(self::INBOX, ['X-DMEAS-Panel' => 'list'])->assertOk()->assertDontSee($this->case->reference);
        $this->postJson($this->url($id))->assertNotFound();
        $this->assertDatabaseCount('referral_receipts', 0);
    }

    public function test_a_later_revision_removes_access_to_the_older_referral(): void
    {
        $id = $this->prepare();
        DB::table('verifications')->insert(['incident_id' => $this->case->id, 'officer_id' => $this->officer->id,
            'revision' => 2, 'decision' => 'Rejected', 'reason' => 'Correction', 'decided_at' => now('UTC')]);
        $this->get(self::INBOX)->assertOk()->assertDontSee($this->case->reference);
        $this->postJson($this->url($id))->assertNotFound();
    }

    public function test_controlled_or_closed_incidents_retain_history_without_late_receipts(): void
    {
        $id = $this->prepare();
        foreach (['Situation Under Control', 'Closed'] as $status) {
            $this->stage($status);
            $this->get(self::INBOX)->assertOk()->assertDontSee($this->case->reference);
            $this->get(self::INBOX.'?box=history')->assertOk()->assertSee($this->case->reference)
                ->assertSee($status)->assertSee('No receipt recorded')->assertDontSee('Confirm receipt');
            $this->postJson($this->url($id))->assertStatus(409);
        }
        $this->assertDatabaseCount('referral_receipts', 0);
    }

    public function test_html_confirmation_preserves_search_and_a_closed_receipt_keeps_its_time(): void
    {
        $id = $this->prepare();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-24 09:45:00', 'UTC'));
        $this->post($this->url($id), ['q' => 'Galle'])->assertRedirect(route('routing.inbox', [
            'box' => 'received', 'q' => 'Galle',
        ]))->assertSessionHas('notice');
        $this->stage('Closed');
        $this->get(self::INBOX.'?box=history')->assertOk()->assertSee('24 Dec 2026, 15:15')
            ->assertSee('Test Officer')->assertDontSee('Confirm receipt');
    }

    public function test_manual_referrals_are_searchable_and_filters_are_literal(): void
    {
        $this->submit()->assertCreated();
        $office = $this->add();
        $v = DB::table('verifications')->value('id');
        $this->actingAs($this->officer)->postJson(self::ROUTING.'/'.$v.'/referrals', [
            'authority_id' => $office, 'version' => 1,
        ])->assertCreated();
        foreach (['Galle', 'Rescue', 'Flood', 'main', $this->case->reference] as $term) {
            $this->get(self::INBOX.'?q='.$term)->assertOk()->assertSee('Manual referral');
        }
        $this->get(self::INBOX.'?q=%25')->assertOk()->assertDontSee($this->case->reference);
        $this->getJson(self::INBOX.'?box=all')->assertUnprocessable();
        $this->getJson(self::INBOX.'?page=-1')->assertUnprocessable();
        $this->getJson(self::INBOX.'?q[]=bad')->assertUnprocessable();
    }

    public function test_controls_are_escaped_and_database_rejects_duplicate_or_unknown_referrals(): void
    {
        $this->prepare();
        DB::table('incidents')->update(['title' => '<b>demo</b>']);
        $this->get(self::INBOX)->assertOk()->assertSee('&lt;b&gt;demo&lt;/b&gt;', false)->assertDontSee('<b>demo</b>', false);
        $this->postJson($this->url(1))->assertCreated();
        $saved = (array) DB::table('referral_receipts')->sole();
        foreach ([$saved, ['referral_id' => 99999] + $saved] as $row) {
            try {
                DB::table('referral_receipts')->insert($row);
                $this->fail('The invalid receipt was accepted.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertDatabaseCount('referral_receipts', 1);
            }
        }
    }

    public function test_pagination_never_skips_an_office_for_a_shared_incident(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->add(['name' => 'Office '.$i]);
        }
        $this->submit()->assertCreated();
        $this->get(self::INBOX)->assertOk()->assertSee('Page 1 of 2')->assertSee('Office 9')->assertDontSee('Office 1');
        $this->get(self::INBOX.'?page=100')->assertOk()->assertSee('Page 2 of 2')->assertSee('Office 1')->assertDontSee('Office 9');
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
}