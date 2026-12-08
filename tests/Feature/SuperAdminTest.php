<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Support\AccountName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Super Admin (session role `system_admin`, set 2026-12-08) oversees every
 * school above each school's School Admin: it can narrow the Control Center
 * to one school, and it appoints and removes each school's School Admin. A
 * School Admin sees none of that. Every name below is invented.
 */
class SuperAdminTest extends TestCase
{
    use RefreshDatabase;

    private const DAVAO_CITY = 'Davao City National High School';

    private Institution $staAna;

    private Institution $davaoCity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staAna = Institution::create(['name' => Institution::REGISTRATION_SCHOOL, 'status' => 'active']);
        $this->davaoCity = Institution::create(['name' => self::DAVAO_CITY, 'status' => 'active']);

        DB::table('accounts')->insert([
            $this->account('dcnhs.admin', 'school_admin', $this->davaoCity, 'Dalisay Admin'),
            $this->account('nurse.dalisay', 'school_nurse', $this->davaoCity, 'Marites Dalisay'),
            $this->account('nurse.santos', 'school_nurse', $this->staAna, 'Lualhati Santos'),
        ]);
    }

    private function account(string $username, string $role, Institution $school, string $name): array
    {
        return [
            'name' => AccountName::seal($name), 'username' => $username, 'password_hash' => Hash::make('adminpass1'),
            'role' => $role, 'institution_id' => $school->id, 'school_name' => $school->name,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function superAdmin(): array
    {
        return ['active_role' => 'system_admin', 'active_name' => 'Super Admin', 'active_username' => 'systemadmin'];
    }

    private function davaoCityAdmin(): array
    {
        return [
            'active_role' => 'school_admin', 'active_name' => 'Dalisay Admin', 'active_username' => 'dcnhs.admin',
            'active_school_name' => self::DAVAO_CITY, 'active_institution_id' => $this->davaoCity->id,
        ];
    }

    private function adminId(string $username): int
    {
        return (int) DB::table('accounts')->where('username', $username)->value('id');
    }

    #[Test]
    public function it_is_called_the_super_admin(): void
    {
        $this->post('/admin-login', ['username' => 'systemadmin', 'password' => 'admin123'])
            ->assertRedirect(route('dashboard.system-admin'))
            ->assertSessionHas('active_role', 'system_admin')
            ->assertSessionHas('active_name', 'Super Admin');

        $this->get('/dashboard/system-admin')
            ->assertOk()
            ->assertSee('Super Administrator')
            ->assertSee('Control Center - Super Admin - SIGLA', false)
            ->assertSee('id="school-admins"', false)
            ->assertDontSee('System Admin')
            ->assertDontSee('Platform Control');

        $this->get('/admin-login')->assertOk()->assertSee('Admin')->assertDontSee('System Admin');
    }

    #[Test]
    public function it_sees_every_school_and_narrows_the_page_to_one(): void
    {
        $this->withSession($this->superAdmin())
            ->get('/dashboard/system-admin')
            ->assertOk()
            ->assertSee('All schools')
            ->assertSee('Marites Dalisay')
            ->assertSee('Lualhati Santos');

        $this->withSession($this->superAdmin())
            ->get('/dashboard/system-admin?school='.$this->davaoCity->id)
            ->assertOk()
            ->assertSee('Marites Dalisay')
            ->assertDontSee('Lualhati Santos');

        // A school it does not list narrows nothing.
        $this->withSession($this->superAdmin())
            ->get('/dashboard/system-admin?school=999999')
            ->assertOk()
            ->assertSee('Marites Dalisay')
            ->assertSee('Lualhati Santos');
    }

    #[Test]
    public function a_school_admin_has_no_filter_and_no_school_admins_section(): void
    {
        $this->withSession($this->davaoCityAdmin())
            ->get('/dashboard/system-admin?school='.$this->staAna->id)
            ->assertOk()
            ->assertSee('Marites Dalisay')
            ->assertDontSee('Lualhati Santos')
            ->assertDontSee('All schools')
            ->assertDontSee('id="school-admins"', false)
            ->assertDontSee('Appoint a School Admin')
            ->assertDontSee('Super Administrator');
    }

    #[Test]
    public function it_lists_each_schools_admin_and_the_schools_without_one(): void
    {
        $html = $this->withSession($this->superAdmin())->get('/dashboard/system-admin')->assertOk()->getContent();

        $section = substr($html, (int) strpos($html, 'id="school-admins"'));
        $this->assertStringContainsString('dcnhs.admin', $section);
        $this->assertStringContainsString('No School Admin', $section);
        $this->assertStringContainsString('Appoint a School Admin', $section);
    }

    #[Test]
    public function it_appoints_a_school_admin_from_the_control_center(): void
    {
        $baseline = (int) AuditLog::max('id');

        $this->withSession($this->superAdmin())
            ->from('/dashboard/system-admin')
            ->post(route('dashboard.system-admin.accounts.store'), [
                'role' => 'school_admin', 'institution_id' => $this->staAna->id,
                'name' => 'Tamayo Admin', 'username' => 'sanhs.admin', 'password' => 'adminpass1',
            ])
            ->assertRedirect('/dashboard/system-admin')
            ->assertSessionHas('success', "School Admin 'sanhs.admin' appointed for ".Institution::REGISTRATION_SCHOOL.'.');

        $this->assertDatabaseHas('accounts', ['username' => 'sanhs.admin', 'role' => 'school_admin', 'institution_id' => $this->staAna->id]);
        $this->assertSame($this->staAna->id, (int) AuditLog::query()->where('id', '>', $baseline)->where('action', 'created')->value('institution_id'));

        // The new admin signs in to its own school.
        $this->flushSession();
        $this->post('/admin-login', ['username' => 'sanhs.admin', 'password' => 'adminpass1'])
            ->assertRedirect(route('dashboard.system-admin'))
            ->assertSessionHas('active_institution_id', $this->staAna->id);
    }

    #[Test]
    public function it_removes_a_school_admin_whose_open_session_then_ends(): void
    {
        $baseline = (int) AuditLog::max('id');
        $id = $this->adminId('dcnhs.admin');

        // Signed in before the removal...
        $this->withSession($this->davaoCityAdmin())->get('/dashboard/system-admin')->assertOk();

        $this->withSession($this->superAdmin())
            ->from('/dashboard/system-admin')
            ->delete(route('dashboard.system-admin.school-admins.destroy', $id))
            ->assertSessionHas('success', "School Admin 'dcnhs.admin' removed from ".self::DAVAO_CITY.'.');

        $this->assertDatabaseMissing('accounts', ['id' => $id]);
        $entry = AuditLog::query()->where('id', '>', $baseline)->where('action', 'deleted')->first();
        $this->assertSame($this->davaoCity->id, (int) $entry->institution_id);
        $this->assertStringContainsString("'dcnhs.admin'", (string) $entry->description);

        // ...and signed out on the next request after it.
        $this->withSession($this->davaoCityAdmin())
            ->get('/dashboard/system-admin')
            ->assertRedirect(route('login'));
        $this->assertNull(session('active_role'));
    }

    #[Test]
    public function only_a_school_admin_account_can_be_removed_and_only_by_the_super_admin(): void
    {
        $nurse = $this->adminId('nurse.dalisay');
        $admin = $this->adminId('dcnhs.admin');

        // Another role's account is not a School Admin: nothing is removed.
        $this->withSession($this->superAdmin())
            ->delete(route('dashboard.system-admin.school-admins.destroy', $nurse))
            ->assertSessionHas('error', 'School Admin not found.');
        $this->assertDatabaseHas('accounts', ['id' => $nurse]);

        // A School Admin cannot remove one, its own included.
        $this->withSession($this->davaoCityAdmin())
            ->delete(route('dashboard.system-admin.school-admins.destroy', $admin))
            ->assertForbidden();
        $this->assertDatabaseHas('accounts', ['id' => $admin]);

        // Nor can the School Head, whose writes are refused by name.
        $this->withSession([
            'active_role' => 'school_head', 'active_name' => 'Head Reyes', 'active_username' => 'head.reyes',
            'active_school_name' => self::DAVAO_CITY, 'active_institution_id' => $this->davaoCity->id,
        ])->delete(route('dashboard.system-admin.school-admins.destroy', $admin));
        $this->assertDatabaseHas('accounts', ['id' => $admin]);
    }

    /** A declined request is kept as declined and makes no account. */
    #[Test]
    public function it_declines_a_request_and_no_account_is_made(): void
    {
        $id = (string) Str::uuid();
        DB::table('account_requests')->insert([
            'id' => $id, 'name' => AccountName::seal('Tala Bagwis'), 'username' => 'adviser.bagwis', 'password_hash' => Hash::make('password1'),
            'role' => 'class_adviser', 'institution_id' => $this->staAna->id, 'school_name' => $this->staAna->name,
            'status' => 'pending', 'decided_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withSession($this->superAdmin())
            ->post(route('dashboard.system-admin.requests.decline', $id))
            ->assertSessionHas('success', 'Account request declined.');

        $this->assertSame('declined', DB::table('account_requests')->where('id', $id)->value('status'));
        $this->assertFalse(DB::table('accounts')->where('username', 'adviser.bagwis')->exists());

        $this->flushSession();
        $this->post('/login', ['email' => 'adviser.bagwis', 'password' => 'password1'])
            ->assertSessionHas('error', 'Invalid username or password.');
    }
}
