<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Institution;
use App\Models\StudentHealthRecord;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The panel's manual attack tests (Final Defense revisions, Guide 3, Step 3),
 * SEC-01 to SEC-07 as the guide numbers them, run on every test run.
 * PenetrationTest, RoleBoundaryTest and AuditTrailTest hold the wider sweeps;
 * this file is the guide's seven cases one by one. Every name and LRN is
 * invented.
 */
class SecurityTestCasesTest extends TestCase
{
    use RefreshDatabase;

    private const XSS = '<script>alert(1)</script>';

    private const SQL = "' OR '1'='1";

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        // A real sign-in's session, never a seeded prototype one.
        config(['app.prototype_sessions' => false]);

        $this->school = Institution::create(['name' => 'Security Test School', 'status' => 'active']);

        StudentHealthRecord::create([
            'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'school_name' => $this->school->name,
            'student_id' => '900000003001',
            'student_name' => 'Magbanua, Isko',
            'section' => 'Grade 10 / Dalton',
            'weight' => '40',
            'bmi_value' => '18',
            'nutritional_status' => 'Normal',
            'student_details' => ['lrn' => '900000003001', 'last_name' => 'Magbanua', 'first_name' => 'Isko', 'grade_level' => 'Grade 10', 'section' => 'Dalton'],
        ]);
    }

    /** @return array<string, mixed> */
    private function signedIn(string $role): array
    {
        return [
            'active_role' => $role,
            'active_name' => 'Tester '.$role,
            'active_username' => 'tester.'.$role,
            'active_school_name' => $this->school->name,
            'active_institution_id' => $this->school->id,
            'assigned_grade_level' => $role === 'class_adviser' ? 'Grade 10' : null,
            'assigned_section' => $role === 'class_adviser' ? 'Dalton' : null,
        ];
    }

    private function account(string $username, string $password, string $role = 'school_nurse'): void
    {
        DB::table('accounts')->insert([
            'name' => 'Test Person',
            'username' => $username,
            'password_hash' => Hash::make($password),
            'role' => $role,
            'institution_id' => $this->school->id,
            'school_name' => $this->school->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ── SEC-01 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_01_sql_typed_into_the_search_and_login_is_only_text(): void
    {
        $this->account('real.nurse', 'password1');

        // Login: no sign-in, no error page, the ordinary answer.
        $this->post('/login', ['email' => self::SQL, 'password' => self::SQL])
            ->assertRedirect()
            ->assertSessionHas('error', 'Invalid username or password.');
        $this->assertFalse(session()->has('active_role'));

        // Learners an "always true" condition would leak: another section of
        // the adviser's grade, and another school.
        $other = Institution::create(['name' => 'Other Security School', 'status' => 'active']);
        foreach ([[$this->school, '900000003002', 'Grade 10 / Newton'], [$other, '900000003003', 'Grade 10 / Dalton']] as [$school, $lrn, $section]) {
            StudentHealthRecord::create([
                'institution_id' => $school->id,
                'school_year' => StudentHealthRecord::currentSchoolYear(),
                'school_name' => $school->name,
                'student_id' => $lrn,
                'student_name' => 'Hidden, Learner',
                'section' => $section,
            ]);
        }

        // The learner searches: the page answers, and the condition is only
        // words — nothing outside the reader's own scope appears.
        foreach ([
            ['class_adviser', '/dashboard/class-adviser?q=', ['900000003002', '900000003003']],
            ['feeding_coor', '/dashboard/feedingcor-attendance?q=', ['900000003003']],
        ] as [$role, $url, $hidden]) {
            $response = $this->withSession($this->signedIn($role))->get($url.urlencode(self::SQL));

            $this->assertSame(200, $response->getStatusCode(), $url);
            foreach ($hidden as $lrn) {
                $this->assertStringNotContainsString($lrn, (string) $response->getContent(), "{$url} leaked {$lrn} on SQL.");
            }
            $this->flushSession();
        }

        // The data is untouched.
        $this->assertSame(3, StudentHealthRecord::query()->count());
    }

    // ── SEC-02 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_02_a_script_typed_into_a_notes_field_is_shown_as_text(): void
    {
        // The nurse writes the note and shares it with the class adviser.
        $this->withSession($this->signedIn('school_nurse'))
            ->post(route('consultations.store'), [
                'consulted_at' => now()->toDateTimeString(),
                'student_name' => 'Magbanua, Isko',
                'student_lrn' => '900000003001',
                'grade_section' => 'Grade 10 / Dalton',
                'condition' => 'Headache',
                'treatment_given' => 'Rest',
                'notes' => self::XSS,
                'notes_shared_with_adviser' => '1',
                'status' => 'treated',
            ])
            ->assertRedirect();
        $this->flushSession();

        // Saved exactly as typed...
        $this->assertSame(self::XSS, Consultation::query()->latest('id')->value('notes'));

        // ...and printed as text wherever it is read.
        foreach ([
            ['class_adviser', route('dashboard.class-adviser.student-profile', '900000003001')],
            ['school_nurse', '/dashboard/consultation-log'],
        ] as [$role, $url]) {
            $html = (string) $this->withSession($this->signedIn($role))->get($url)->assertOk()->getContent();

            $this->assertStringNotContainsString(self::XSS, $html, "{$url} printed the script as markup.");
            $this->flushSession();
        }

        // The adviser's profile carries the note as data (the tag's brackets
        // encoded) and draws it with textContent, which never runs markup.
        $profile = (string) $this->withSession($this->signedIn('class_adviser'))
            ->get(route('dashboard.class-adviser.student-profile', '900000003001'))
            ->getContent();
        $this->assertStringContainsString('alert(1)', $profile, 'The note did not reach the adviser at all.');

        $source = (string) file_get_contents(resource_path('views/adviser-dashboard/student-profile.blade.php'));
        $this->assertStringContainsString('textContent: String(visit.shared_note)', $source);
    }

    // ── SEC-03 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_03_another_roles_page_opened_by_its_address_is_refused(): void
    {
        // Page => the roles it belongs to. The clinic's three roles share the
        // nurse's dashboard by design (docs/claude/clinic.md).
        $pages = [
            '/dashboard/school-nurse' => ['school_nurse', 'clinic_staff', 'clinic_teacher'],
            '/dashboard/class-adviser' => ['class_adviser'],
            '/dashboard/school-head' => ['school_head'],
            '/dashboard/feedingcor-dashboard' => ['feeding_coor'],
            '/dashboard/system-admin' => ['system_admin', 'school_admin'],
            '/dashboard/medicine-inventory' => ['school_nurse', 'clinic_staff', 'clinic_teacher'],
            '/dashboard/school-head/reports' => ['school_head'],
        ];

        foreach (['school_nurse', 'clinic_staff', 'clinic_teacher', 'class_adviser', 'school_head', 'feeding_coor'] as $role) {
            foreach ($pages as $url => $owners) {
                $status = $this->withSession($this->signedIn($role))->get($url)->getStatusCode();
                $this->flushSession();

                if (in_array($role, $owners, true)) {
                    $this->assertSame(200, $status, "{$role} should open {$url}.");
                } else {
                    $this->assertContains($status, [302, 403], "{$role} opened {$url} ({$status}).");
                }
            }
        }
    }

    // ── SEC-04 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_04_a_form_without_its_csrf_token_is_refused(): void
    {
        $this->account('real.nurse', 'password1');
        // The test runner turns the check off; the deployed service never does.
        $this->app->detectEnvironment(fn () => 'production');

        $response = $this->withSession($this->signedIn('school_nurse') + ['active_username' => 'real.nurse'])
            ->post('/dashboard/settings/password', ['password' => 'hijacked1', 'password_confirmation' => 'hijacked1']);

        $this->assertTrue(
            $response->getStatusCode() === 419 || str_contains((string) $response->headers->get('Location'), '/login'),
            'A post with no CSRF token was accepted ('.$response->getStatusCode().').'
        );
        $this->assertTrue(Hash::check('password1', (string) DB::table('accounts')->where('username', 'real.nurse')->value('password_hash')));

        // The middleware is on every web route.
        $this->assertContains(ValidateCsrfToken::class, app('router')->getMiddlewareGroups()['web']);
    }

    // ── SEC-05 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_05_after_logging_out_back_and_edit_lead_to_the_login(): void
    {
        $this->account('real.adviser', 'password1', 'class_adviser');
        DB::table('accounts')->where('username', 'real.adviser')->update(['assigned_grade_level' => 'Grade 10', 'assigned_section' => 'Dalton']);

        $this->post('/login', ['email' => 'real.adviser', 'password' => 'password1']);
        $this->assertSame('class_adviser', session('active_role'));

        // A signed-in page may not be kept by the browser, so Back cannot
        // show it again from its cache once the session is gone.
        $page = $this->get('/dashboard/class-adviser')->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $this->post('/logout');
        $this->assertFalse(session()->has('active_role'));

        $this->get('/dashboard/class-adviser')->assertRedirect(route('login'));

        $before = StudentHealthRecord::query()->value('weight');
        $this->post(route('adviser.store'), [
            'last_name' => 'Magbanua', 'first_name' => 'Isko', 'lrn' => '900000003001',
            'weight_kg' => 99, 'height_cm' => 150, 'grade_level' => 'Grade 10', 'section' => 'Dalton',
        ])->assertRedirect(route('login'));

        $this->assertEquals($before, StudentHealthRecord::query()->value('weight'), 'The edit was saved after logging out.');
    }

    // ── SEC-06 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_06_wrong_passwords_are_limited(): void
    {
        $this->account('target.user', 'password1');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'target.user', 'password' => "wrong{$i}abc"]);
        }

        // Locked, even for the right password, until the wait is over.
        $this->post('/login', ['email' => 'target.user', 'password' => 'password1'])
            ->assertSessionHas('error', fn ($message) => str_starts_with((string) $message, 'Too many sign-in attempts'));
        $this->assertFalse(session()->has('active_role'));

        // Every failure is on the audit trail.
        $this->assertGreaterThanOrEqual(5, AuditLog::query()->where('action', 'login_failed')->count());
    }

    // ── SEC-07 ───────────────────────────────────────────────────────────

    #[Test]
    public function sec_07_editing_a_learner_record_puts_the_change_the_user_and_the_time_on_the_audit_trail(): void
    {
        $record = StudentHealthRecord::query()->firstOrFail();
        $before = (int) AuditLog::max('id');

        $this->withSession($this->signedIn('class_adviser'))
            ->post(route('adviser.store'), [
                'last_name' => 'Magbanua',
                'first_name' => 'Isko',
                'middle_name' => 'P',
                'lrn' => '900000003001',
                'birth_date' => '2011-06-01',
                'birthplace' => 'Davao City',
                'parent_guardian' => 'Rosa Magbanua',
                'address' => 'Purok 1, Davao City',
                'region' => 'XI',
                'division' => 'Davao City',
                'telephone_no' => '09170000000',
                'gender' => 'Male',
                'height_cm' => 150,
                'weight_kg' => 45,
                'grade_level' => 'Grade 10',
                'section' => 'Dalton',
            ])
            ->assertRedirect(route('dashboard.class-adviser'));

        $entry = AuditLog::query()
            ->where('id', '>', $before)
            ->where('action', 'updated')
            ->where('subject_type', 'StudentHealthRecord')
            ->where('subject_id', $record->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($entry, 'The edit is not on the audit trail.');
        $this->assertSame('tester.class_adviser', $entry->actor_username);
        $this->assertSame('class_adviser', $entry->actor_role);
        $this->assertNotNull($entry->created_at);
        $this->assertArrayHasKey('weight', $entry->details['changes'] ?? []);
        $this->assertSame('40', (string) $entry->details['changes']['weight']['from']);
        $this->assertSame('45', (string) $entry->details['changes']['weight']['to']);
    }
}
