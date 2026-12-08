<?php

namespace Tests\Feature;

use App\Models\FeedingAttendance;
use App\Models\Institution;
use App\Models\StudentHealthRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ConfirmsFeedingFlags;
use Tests\TestCase;

/**
 * Guards the Feeding Program page's figures.
 *
 * Everything here used to be computed its own way — a hardcoded 75% threshold,
 * attendance divided by the calendar day of the cycle, at-risk read off a
 * stored flag, and a baseline weight invented as "current minus 0.7" whenever
 * the adviser had not measured one. Each of those made the page disagree with
 * the Dashboard, the Beneficiaries tab, or the truth. These tests keep the page
 * reading from the same rule and the same marks as everything else.
 *
 * The page is now the **School Nurse's** read-only window onto the programme —
 * the Feeding Coordinator's tab of the same name was retired, because the cycle,
 * the at-risk list and the roll all live on tabs that own them outright and a
 * fourth rendering of the three is how screens start disagreeing. The figures
 * are the same figures, so these guards moved with it rather than being deleted.
 */
class FeedingProgramPageTest extends TestCase
{
    use ConfirmsFeedingFlags, RefreshDatabase;

    private Institution $institution;

    protected function setUp(): void
    {
        parent::setUp();
        $this->institution = Institution::create(['name' => 'Test School', 'status' => 'active']);
    }

    /** The page is the nurse's now; the coordinator no longer has one. */
    private function nurseSession(): array
    {
        return [
            'active_role' => 'school_nurse',
        ] + $this->coordinatorSession();
    }

    private function coordinatorSession(): array
    {
        return [
            'active_role' => 'feeding_coor',
            'active_name' => 'Test Coordinator',
            'active_username' => 'feedcor.test',
            'active_school_name' => 'Test School',
            'active_institution_id' => $this->institution->id,
        ];
    }

    private function makeStudent(array $attributes = []): StudentHealthRecord
    {
        return StudentHealthRecord::create(array_merge([
            'institution_id' => $this->institution->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'student_name' => 'Learner '.random_int(1000, 9999),
            'student_id' => 'LRN'.random_int(100000, 999999),
            'school_name' => 'Test School',
            'section' => 'Grade 7 / Sampaguita',
            'weight' => 20.0,
            'bmi_value' => 13.5,
            'nutritional_status' => 'Wasted',
            'feeding_enrolled_at' => now(),
        ], $attributes));
    }

    private function mark(StudentHealthRecord $record, string $date, ?bool $present): void
    {
        FeedingAttendance::create([
            'student_health_record_id' => $record->id,
            'session_date' => $date,
            'is_present' => $present,
            'needs_review' => false,
            'source' => 'manual_entry',
        ]);
    }

    private function page()
    {
        return $this->withSession($this->nurseSession())->get('/dashboard/school-nurse/feeding-program');
    }

    #[Test]
    public function attendance_is_counted_over_confirmed_sessions_not_the_cycle_length(): void
    {
        $record = $this->makeStudent();
        // Twelve feeding days, eight attended: deep enough for the rule's
        // observation window, so the learner reaches the at-risk list where
        // this fraction is printed.
        foreach (range(1, 12) as $offset) {
            $this->mark($record, now()->subDays($offset)->toDateString(), $offset <= 8);
        }
        $this->confirmFlag($record);

        $response = $this->page()->assertOk();

        // Eight of twelve sessions attended — not eight of the 120-day cycle,
        // and not eight of however many days have passed since day one.
        $response->assertSee('8/12 sessions');
        $response->assertSee('67%');
        $response->assertDontSee('8/120 days');
    }

    #[Test]
    public function a_learner_no_session_has_covered_claims_no_rate(): void
    {
        $this->makeStudent();

        $this->page()->assertOk()->assertSee('No session yet');
    }

    #[Test]
    public function the_nurse_sees_a_flag_only_once_the_coordinator_confirms_it(): void
    {
        $record = $this->makeStudent(['student_name' => 'Halfway Learner']);
        // Ten sessions, five attended: 50%, and past the observation window.
        foreach (range(1, 10) as $offset) {
            $this->mark($record, now()->subDays($offset)->toDateString(), $offset <= 5);
        }

        // 50% is under the 80% default — but reaching the threshold is the
        // coordinator's to confirm, and nothing is flagged before they do.
        $this->page()->assertOk()
            ->assertDontSee('1 beneficiary flagged for follow-up')
            ->assertSee('No beneficiary is flagged for follow-up right now.');

        $this->confirmFlag($record);

        $response = $this->page()->assertOk();
        $response->assertSee('1 beneficiary flagged for follow-up');
        $response->assertSee('For Follow-up Beneficiaries');
        $response->assertSee('Flagged On');
        // The page prints the school's rule, never a constant of its own.
        $response->assertDontSee('below 75%');
    }

    #[Test]
    public function the_clinic_teacher_reads_the_page_without_the_flag(): void
    {
        $record = $this->makeStudent(['student_name' => 'Flagged Learner']);
        foreach (range(1, 10) as $offset) {
            $this->mark($record, now()->subDays($offset)->toDateString(), $offset <= 5);
        }
        $this->confirmFlag($record);

        $response = $this->withSession(['active_role' => 'clinic_teacher'] + $this->coordinatorSession())
            ->get('/dashboard/clinic-teacher/feeding-program')
            ->assertOk();

        // The roll is still there; who is flagged is not.
        $response->assertSee('Flagged Learner');
        $response->assertDontSee('flagged for follow-up');
        $response->assertDontSee('For Follow-up Beneficiaries');
        $response->assertDontSee('id="atRiskSection"', false);
        $this->assertCount(0, $response->viewData('atRiskStudents'));
    }

    #[Test]
    public function the_alert_names_the_schools_own_rule(): void
    {
        $this->institution->update(['feeding_at_risk_threshold' => 90]);

        $record = $this->makeStudent();
        foreach (range(1, 10) as $offset) {
            $this->mark($record, now()->subDays($offset)->toDateString(), $offset <= 5);
        }
        $this->confirmFlag($record);

        $response = $this->page()->assertOk();

        $response->assertSee('Attendance below 90%');
        // And the second half of the rule, so nobody reads the threshold as
        // something that applies from the first sheet.
        $response->assertSee('after at least 10 recorded feeding days');
    }

    #[Test]
    public function a_learner_without_a_baseline_shows_no_baseline_rather_than_an_invented_one(): void
    {
        // 20.0 kg now, nothing measured at baseline. The page used to print
        // "19.3 kg" (current minus 0.7) and call it a +0.7 kg improvement.
        $this->makeStudent(['weight' => 20.0]);

        $response = $this->page()->assertOk();

        $response->assertSee('No baseline');
        $response->assertDontSee('19.3 kg');
        $response->assertDontSee('+0.7 kg');
    }

    #[Test]
    public function a_measured_baseline_still_reports_its_movement(): void
    {
        $this->makeStudent([
            'weight' => 20.0,
            // Re-weighed at endline: the weight the change is read against
            // is a weighing taken after the baseline (report #7).
            'endline_weight_kg' => 20.0,
            'baseline_weight_kg' => 18.0,
            'baseline_bmi_value' => 12.5,
        ]);

        $response = $this->page()->assertOk();

        $response->assertSee('18.0 kg');
        $response->assertSee('+2.0 kg');
        $response->assertSee('Improved');
    }

    #[Test]
    public function the_nurses_page_offers_no_way_to_record_enrol_or_remove(): void
    {
        $this->makeStudent();

        $html = (string) $this->page()->assertOk()->getContent();

        $this->assertStringNotContainsString('/dashboard/feedingcor-program/', $html);
        $this->assertStringNotContainsString('/dashboard/feedingcor-at-risk/', $html);
        $this->assertStringNotContainsString('data-record-open', $html);
    }

    #[Test]
    public function the_page_offers_a_printable_report(): void
    {
        $this->makeStudent();

        $response = $this->page()->assertOk();

        $response->assertSee('Print Program Report');
        // Paper carries no sidebar and no clock, so the masthead says whose
        // programme this is and when it was printed.
        $response->assertSee('print-masthead', false);
        $response->assertSee('Test School');
    }

    /**
     * The page is live: it polls the school's stamp and re-reads its panels
     * from an endpoint that renders the same partials the first paint used.
     */
    #[Test]
    public function the_page_redraws_its_panels_from_the_metrics_endpoint(): void
    {
        $record = $this->makeStudent(['student_name' => 'Live Learner']);

        $html = $this->page()->assertOk()->getContent();
        $this->assertStringContainsString(route('workspace.pulse'), $html);
        $this->assertStringContainsString(route('dashboard.school-nurse.feeding-program.metrics'), $html);

        // A mark recorded after the page opened reaches the redrawn panels.
        $this->mark($record, now()->subDay()->toDateString(), true);

        $payload = $this->withSession($this->nurseSession())
            ->getJson(route('dashboard.school-nurse.feeding-program.metrics'))
            ->assertOk()
            ->json();

        $this->assertSame(['alert', 'cycle', 'cards', 'session', 'nutrition', 'risk', 'roster'], array_keys($payload['html']));
        $this->assertStringContainsString('Live Learner', $payload['html']['roster']);
        $this->assertStringContainsString('100%', $payload['html']['roster']);
        $this->assertStringContainsString('Latest Feeding Session', $payload['html']['session']);
        $this->assertStringContainsString('Total Beneficiaries', $payload['html']['cards']);
    }

    #[Test]
    public function only_the_clinic_reads_the_metrics_and_the_teacher_gets_no_flag(): void
    {
        $record = $this->makeStudent(['student_name' => 'Flagged Learner']);
        foreach (range(1, 10) as $offset) {
            $this->mark($record, now()->subDays($offset)->toDateString(), $offset <= 5);
        }
        $this->confirmFlag($record);

        $this->withSession($this->coordinatorSession())
            ->getJson(route('dashboard.school-nurse.feeding-program.metrics'))
            ->assertForbidden();

        $nurse = $this->withSession($this->nurseSession())
            ->getJson(route('dashboard.school-nurse.feeding-program.metrics'))
            ->assertOk()
            ->json('html');
        $this->assertStringContainsString('1 beneficiary flagged for follow-up', $nurse['alert']);
        $this->assertStringContainsString('Flagged Learner', $nurse['risk']);

        $teacher = $this->withSession(['active_role' => 'clinic_teacher'] + $this->coordinatorSession())
            ->getJson(route('dashboard.clinic-teacher.feeding-program.metrics'))
            ->assertOk()
            ->json('html');
        $this->assertStringNotContainsString('flagged for follow-up', $teacher['alert']);
        $this->assertSame('', trim($teacher['risk']));
        $this->assertStringNotContainsString('For Follow-up', $teacher['cards']);
    }

    /** The programme covers Junior High alone, and the filter offers exactly that. */
    #[Test]
    public function the_grade_filter_offers_only_the_grades_the_programme_feeds(): void
    {
        $this->makeStudent(['student_name' => 'Grade Eight', 'section' => 'Grade 8 / Rosal']);
        $this->makeStudent(['student_name' => 'Senior High', 'section' => 'Grade 11 / Stem']);

        $response = $this->page()->assertOk();
        $this->assertSame(['Grade 7', 'Grade 8', 'Grade 9', 'Grade 10'], $response->viewData('gradeOptions')->all());
        // Senior High is no beneficiary on any feeding screen. (The topbar
        // learner search lists the whole school, so the roll is read rather
        // than the page text.)
        $this->assertSame(['Grade Eight'], $response->viewData('attendanceRoster')->pluck('student_name')->all());

        $filtered = $this->withSession($this->nurseSession())
            ->get('/dashboard/school-nurse/feeding-program?grade=Grade+8')
            ->assertOk();
        $this->assertSame('Grade 8', $filtered->viewData('selectedGrade'));
        $this->assertSame(['Grade Eight'], $filtered->viewData('attendanceRoster')->pluck('student_name')->all());
    }

    #[Test]
    public function nothing_in_the_feeding_program_ui_is_underlined(): void
    {
        $record = $this->makeStudent();
        $this->mark($record, now()->toDateString(), true);

        foreach ([
            [$this->nurseSession(), '/dashboard/school-nurse/feeding-program'],
            [$this->coordinatorSession(), '/dashboard/feedingcor-dashboard'],
            [$this->coordinatorSession(), '/dashboard/feedingcor-health-records'],
            [$this->coordinatorSession(), '/dashboard/feedingcor-attendance'],
            [$this->coordinatorSession(), '/dashboard/feedingcor-at-risk'],
            [$this->coordinatorSession(), '/dashboard/feedingcor-program/beneficiary/'.$record->id],
        ] as [$session, $url]) {
            $html = $this->withSession($session)->get($url)->assertOk()->getContent();

            // The DepEd form facsimile keeps its own rules; the app's own
            // chrome never underlines a word, hovered or at rest.
            $this->assertStringNotContainsString('text-decoration: underline', $html, $url.' underlines text');
            $this->assertStringNotContainsString('<u>', $html, $url.' underlines text');
        }
    }
}
