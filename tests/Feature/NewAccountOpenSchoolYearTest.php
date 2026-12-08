<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\InstitutionSection;
use App\Models\SectionClosure;
use App\Models\StudentHealthRecord;
use App\Support\AccountName;
use App\Support\SchoolYearTransition;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A new account never starts on a closed school year (set 2026-12-08).
 *
 * A section closed for the year is read-only until the next one begins
 * (SchoolYearTransition::closeYear), so an adviser handed one could add
 * nobody. Registration, the Control Center's create and approve, and the
 * teacher's own Teaching Assignment neither offer nor accept a section whose
 * current school year is closed. A year closed earlier, or the same section
 * name at another school, does not count. Every name below is invented.
 */
class NewAccountOpenSchoolYearTest extends TestCase
{
    use RefreshDatabase;

    private const DAVAO_CITY = 'Davao City National High School';

    private Institution $staAna;

    private Institution $davaoCity;

    protected function setUp(): void
    {
        parent::setUp();

        // S.Y. 2026-2027 on the school's clock.
        Carbon::setTestNow('2026-10-05 09:00:00');

        $this->staAna = Institution::create(['name' => Institution::REGISTRATION_SCHOOL, 'status' => 'active']);
        $this->davaoCity = Institution::create(['name' => self::DAVAO_CITY, 'status' => 'active']);

        foreach ([$this->staAna, $this->davaoCity] as $school) {
            foreach (['Grade 7' => ['MATIYAGA', 'MASIPAG'], 'Grade 8' => ['EAGLE']] as $grade => $names) {
                foreach ($names as $name) {
                    InstitutionSection::create(['institution_id' => $school->id, 'grade_level' => $grade, 'name' => $name]);
                }
            }
        }

        // Sta. Ana's Grade 7 / MATIYAGA is closed for this year; MASIPAG was
        // closed last year only. Davao City closed nothing.
        $this->close($this->staAna, '2026-2027', 'Grade 7', 'MATIYAGA');
        $this->close($this->staAna, '2025-2026', 'Grade 7', 'MASIPAG');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function close(Institution $school, string $year, string $grade, string $section): void
    {
        SectionClosure::create([
            'institution_id' => $school->id,
            'school_year' => $year,
            'grade_level' => $grade,
            'section' => $section,
            'closed_at' => now(),
            'closed_by' => 'Adviser Reyes',
        ]);
    }

    private function registration(string $username, string $section, ?Institution $school = null): array
    {
        return [
            'terms' => '1',
            'name' => 'Ligaya Tamayo',
            'username' => $username,
            'password' => 'password1',
            'password_confirmation' => 'password1',
            'role' => 'class_adviser',
            'institution_id' => ($school ?? $this->staAna)->id,
            'assigned_grade_level' => 'Grade 7',
            'assigned_section' => $section,
        ];
    }

    private function systemAdmin(): array
    {
        return ['active_role' => 'system_admin', 'active_name' => 'System Admin', 'active_username' => 'admin'];
    }

    private function adviserRequest(string $username, string $section): string
    {
        $id = (string) Str::uuid();

        DB::table('account_requests')->insert([
            'id' => $id, 'name' => AccountName::seal('Bituin Malaya'), 'username' => $username,
            'password_hash' => Hash::make('password1'), 'role' => 'class_adviser',
            'institution_id' => $this->staAna->id, 'school_name' => $this->staAna->name,
            'assigned_grade_level' => 'Grade 7', 'assigned_section' => $section,
            'status' => 'pending', 'decided_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    #[Test]
    public function registration_does_not_offer_a_section_closed_this_school_year(): void
    {
        $staAna = $this->getJson("/api/institutions/{$this->staAna->id}/sections")->assertOk()->json('grades');

        // Closed this year: gone. Closed only last year: still offered.
        $this->assertSame(['MASIPAG'], $staAna['Grade 7']);
        $this->assertSame(['EAGLE'], $staAna['Grade 8']);

        // The same section name at another school is that school's own.
        $davaoCity = $this->getJson("/api/institutions/{$this->davaoCity->id}/sections")->assertOk()->json('grades');
        $this->assertSame(['MASIPAG', 'MATIYAGA'], $davaoCity['Grade 7']);
    }

    #[Test]
    public function registration_refuses_a_section_closed_this_school_year(): void
    {
        $this->post('/account-request', $this->registration('closed.section', 'matiyaga '))
            ->assertSessionHasErrors(['assigned_section' => 'S.Y. 2026-2027 is already closed for Grade 7 / MATIYAGA. Select another section.']);
        $this->assertDatabaseMissing('account_requests', ['username' => 'closed.section']);

        $this->post('/account-request', $this->registration('open.section', 'MASIPAG'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('account_requests', ['username' => 'open.section', 'assigned_section' => 'MASIPAG', 'status' => 'pending']);

        $this->post('/account-request', $this->registration('davao.section', 'MATIYAGA', $this->davaoCity))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('account_requests', ['username' => 'davao.section', 'institution_id' => $this->davaoCity->id]);
    }

    #[Test]
    public function the_control_center_does_not_create_an_adviser_on_a_closed_section(): void
    {
        $post = fn (string $username, string $section) => $this->withSession($this->systemAdmin())
            ->post(route('dashboard.system-admin.accounts.store'), [
                'name' => 'Ligaya Tamayo', 'username' => $username, 'password' => 'password1',
                'role' => 'class_adviser', 'institution_id' => $this->staAna->id,
                'assigned_grade_level' => 'Grade 7', 'assigned_section' => $section,
            ]);

        $post('closed.adviser', 'MATIYAGA')->assertSessionHasErrors('assigned_section');
        $this->assertDatabaseMissing('accounts', ['username' => 'closed.adviser']);

        $post('open.adviser', 'MASIPAG')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounts', ['username' => 'open.adviser', 'assigned_section' => 'MASIPAG']);
    }

    #[Test]
    public function a_request_whose_section_closed_after_filing_is_not_approved(): void
    {
        $closed = $this->adviserRequest('late.adviser', 'MATIYAGA');
        $open = $this->adviserRequest('ready.adviser', 'MASIPAG');

        $this->withSession($this->systemAdmin())
            ->post(route('dashboard.system-admin.requests.approve', $closed))
            ->assertSessionHas('error', 'Not approved: S.Y. 2026-2027 is already closed for Grade 7 / MATIYAGA. Select another section.');

        $this->assertDatabaseMissing('accounts', ['username' => 'late.adviser']);
        $this->assertSame('pending', DB::table('account_requests')->where('id', $closed)->value('status'));

        // It can still be declined.
        $this->withSession($this->systemAdmin())->post(route('dashboard.system-admin.requests.decline', $closed));
        $this->assertSame('declined', DB::table('account_requests')->where('id', $closed)->value('status'));

        $this->withSession($this->systemAdmin())->post(route('dashboard.system-admin.requests.approve', $open))->assertSessionHas('success');
        $this->assertDatabaseHas('accounts', ['username' => 'ready.adviser', 'assigned_section' => 'MASIPAG']);
        $this->assertFalse(SchoolYearTransition::isClosed($this->staAna->id, StudentHealthRecord::currentSchoolYear(), 'Grade 7', 'MASIPAG'));
    }

    #[Test]
    public function teaching_assignment_does_not_move_an_adviser_into_a_closed_section(): void
    {
        $id = (int) DB::table('accounts')->insertGetId([
            'name' => AccountName::seal('Teacher Cruz'), 'username' => 'teacher.cruz', 'password_hash' => Hash::make('teacherpass1'),
            'role' => 'class_adviser', 'institution_id' => $this->staAna->id, 'school_name' => $this->staAna->name,
            'assigned_grade_level' => 'Grade 8', 'assigned_section' => 'EAGLE', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $session = [
            'active_role' => 'class_adviser', 'active_name' => 'Teacher Cruz', 'active_username' => 'teacher.cruz',
            'active_institution_id' => $this->staAna->id, 'active_school_name' => $this->staAna->name,
            'assigned_grade_level' => 'Grade 8', 'assigned_section' => 'EAGLE',
        ];

        $catalog = $this->withSession($session)->get(route('settings'))->assertOk()->viewData('assignmentCatalog');
        $this->assertSame(['MASIPAG'], $catalog['Grade 7']);

        $this->withSession($session)->from(route('settings'))->post(route('settings.assignment'), [
            'assigned_grade_level' => 'Grade 7', 'assigned_section' => 'MATIYAGA',
            'school_year' => StudentHealthRecord::currentSchoolYear(), 'confirm_assignment' => '1',
        ])->assertRedirect(route('settings'))->assertSessionHasErrorsIn('assignment', 'assigned_section');

        $this->assertSame('EAGLE', DB::table('accounts')->where('id', $id)->value('assigned_section'));
    }

    #[Test]
    public function the_adviser_who_holds_a_closed_section_keeps_it_on_offer(): void
    {
        DB::table('accounts')->insert([
            'name' => AccountName::seal('Adviser Reyes'), 'username' => 'adviser.reyes', 'password_hash' => Hash::make('teacherpass1'),
            'role' => 'class_adviser', 'institution_id' => $this->staAna->id, 'school_name' => $this->staAna->name,
            'assigned_grade_level' => 'Grade 7', 'assigned_section' => 'MATIYAGA', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $session = [
            'active_role' => 'class_adviser', 'active_name' => 'Adviser Reyes', 'active_username' => 'adviser.reyes',
            'active_institution_id' => $this->staAna->id, 'active_school_name' => $this->staAna->name,
            'assigned_grade_level' => 'Grade 7', 'assigned_section' => 'MATIYAGA',
        ];

        $catalog = $this->withSession($session)->get(route('settings'))->assertOk()->viewData('assignmentCatalog');
        $this->assertSame(['MASIPAG', 'MATIYAGA'], $catalog['Grade 7']);

        $this->withSession($session)->from(route('settings'))->post(route('settings.assignment'), [
            'assigned_grade_level' => 'Grade 7', 'assigned_section' => 'MATIYAGA',
            'school_year' => StudentHealthRecord::currentSchoolYear(), 'confirm_assignment' => '1',
        ])->assertSessionHasNoErrors();
    }
}
