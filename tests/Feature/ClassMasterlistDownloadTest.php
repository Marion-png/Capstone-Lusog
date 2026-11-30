<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\StudentHealthRecord;
use App\Support\ClassMasterlistTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The panel's masterlist download (Final Defense revisions, Guide 4), test
 * cases ML-01 to ML-06 as the guide numbers them:
 *
 *  - a class adviser downloads their own section, and only that;
 *  - the School Nurse downloads any class, or every class at once;
 *  - the Clinic Teacher is shown no download and every download link refuses;
 *  - each download is on the audit trail with who, when and which section;
 *  - an LRN opens as all twelve digits, never 1.00E+11.
 *
 * Every name and LRN is invented (the Grade 7 Mapayapa dummy masterlist).
 */
class ClassMasterlistDownloadTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.prototype_sessions' => false]);

        $this->school = Institution::create(['name' => 'Demo School B', 'status' => 'active']);

        $this->learner('Dalisay', 'Bituin', 'Grade 7 / Mapayapa', 'Female', '900000000301');
        $this->learner('Bagwis', 'Lakan', 'Grade 7 / Mapayapa', 'Male', '900000000302');
        $this->learner('Amihan', 'Tala', 'Grade 7 / Mapayapa', 'Female', '000000000303');
        $this->learner('Habagat', 'Datu', 'Grade 7 / Masinop', 'Male', '900000000304');
        $this->learner('Liwayway', 'Mayumi', 'Grade 8 / Matapat', 'Female', '900000000305');
    }

    private function learner(string $last, string $first, string $section, string $sex, string $lrn, array $extra = []): StudentHealthRecord
    {
        return StudentHealthRecord::create(array_merge([
            'institution_id' => $this->school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'student_name' => $last.', '.$first,
            'student_id' => $lrn,
            'school_name' => $this->school->name,
            'section' => $section,
            'student_details' => ['gender' => $sex, 'last_name' => $last, 'first_name' => $first, 'middle_name' => 'Reyes'],
        ], $extra));
    }

    /** @return array<string, mixed> */
    private function signedIn(string $role, string $grade = 'Grade 7', string $section = 'Mapayapa'): array
    {
        return [
            'active_role' => $role,
            'active_name' => 'Tester '.$role,
            'active_username' => 'tester.'.$role,
            'active_school_name' => $this->school->name,
            'active_institution_id' => $this->school->id,
            'assigned_grade_level' => $role === 'class_adviser' ? $grade : null,
            'assigned_section' => $role === 'class_adviser' ? $section : null,
        ];
    }

    /**
     * Every sheet of a downloaded workbook, its cells as the reader returns
     * them (a text cell comes back as a PHP string).
     *
     * @return array<string, list<list<mixed>>>
     */
    private function sheets(string $body): array
    {
        $path = tempnam(sys_get_temp_dir(), 'ml-download-').'.xlsx';
        file_put_contents($path, $body);

        $reader = new XlsxReader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($path);

        return $sheets;
    }

    private function download(array $session, string $url): string
    {
        $response = $this->withSession($session)->get($url)->assertOk();

        return (string) $response->getFile()->getContent();
    }

    /** @param  list<list<mixed>>  $rows */
    private function lrns(array $rows): array
    {
        $lrns = [];
        foreach ($rows as $row) {
            $value = $row[4] ?? null;
            if (is_string($value) && preg_match('/^\d{12}$/', $value) === 1) {
                $lrns[] = $value;
            }
        }
        sort($lrns);

        return $lrns;
    }

    // ── ML-01 ────────────────────────────────────────────────────────────

    #[Test]
    public function ml_01_an_adviser_downloads_their_own_section(): void
    {
        $adviser = $this->signedIn('class_adviser');

        // The button is on the adviser's My Students page.
        $this->withSession($adviser)->get(route('dashboard.class-adviser'))
            ->assertOk()
            ->assertSee('id="downloadMasterlistLink"', false)
            ->assertSee(route('dashboard.class-adviser.class-masterlist'), false);

        $response = $this->withSession($adviser)->get(route('dashboard.class-adviser.class-masterlist'))
            ->assertOk()
            ->assertDownload('CLASS-MASTERLIST-GRADE-7-MAPAYAPA-'.StudentHealthRecord::currentSchoolYear().'.xlsx');

        $rows = array_values($this->sheets((string) $response->getFile()->getContent()))[0];
        $firsts = array_map(static fn (array $row): string => (string) ($row[0] ?? ''), $rows);

        // The school's masterlist columns: name in three parts, LRN, remarks,
        // the class line, and sex as the MALE / FEMALE bands.
        $this->assertContains('GRADE 7 - MAPAYAPA', $firsts);
        $this->assertContains('MALE', $firsts);
        $this->assertContains('FEMALE', $firsts);
        $this->assertSame(['NO', 'MALE', '', '', 'LRN', 'REMARKS'], array_map('strval', array_pad($rows[array_search('NO', $firsts, true)], 6, '')));

        // Exactly this section's three learners.
        $this->assertSame(['000000000303', '900000000301', '900000000302'], $this->lrns($rows));
        $flat = json_encode($rows);
        $this->assertStringContainsString('Bagwis', $flat);
        $this->assertStringNotContainsString('900000000304', $flat, 'Another section of the same grade is not on it.');
        $this->assertStringNotContainsString('900000000305', $flat);
    }

    // ── ML-02 ────────────────────────────────────────────────────────────

    #[Test]
    public function ml_02_an_adviser_cannot_download_another_section(): void
    {
        $adviser = $this->signedIn('class_adviser');
        $before = AuditLog::query()->where('action', 'downloaded')->where('subject_type', 'ClassMasterlist')->count();

        foreach ([
            route('dashboard.class-adviser.class-masterlist', ['class' => 'Grade 7 / Masinop']),
            route('dashboard.class-adviser.class-masterlist', ['class' => 'Grade 8 / Matapat']),
            route('dashboard.class-adviser.class-masterlist', ['all' => 1]),
            // The nurse's link shape, pasted by an adviser.
            route('dashboard.school-nurse.class-masterlist', ['class' => 'Grade 7 / Masinop']),
            route('dashboard.school-nurse.class-masterlist', ['all' => 1]),
        ] as $url) {
            $this->withSession($adviser)->get($url)->assertForbidden();
            $this->flushSession();
        }

        // An adviser with no section downloads nothing.
        $this->withSession($this->signedIn('class_adviser', '', ''))
            ->get(route('dashboard.class-adviser.class-masterlist'))
            ->assertForbidden();

        $this->assertSame($before, AuditLog::query()->where('action', 'downloaded')->where('subject_type', 'ClassMasterlist')->count());
    }

    // ── ML-03 ────────────────────────────────────────────────────────────

    #[Test]
    public function ml_03_the_clinic_teacher_is_shown_no_download_and_every_link_is_blocked(): void
    {
        $teacher = $this->signedIn('clinic_teacher');

        // Forms & Templates: the class sheet can be read, but nothing downloads it.
        $page = $this->withSession($teacher)->get(route('dashboard.clinic-teacher.forms'))->assertOk()->getContent();
        $this->assertStringContainsString('id="classMasterlistSelect"', $page);
        $this->assertStringNotContainsString('id="classMasterlistAllLink"', $page);
        $this->assertStringNotContainsString('class-masterlist/download', $page);

        $sheet = $this->withSession($teacher)
            ->get(route('dashboard.clinic-teacher.class-masterlist.sheet', ['class' => 'Grade 7 / Mapayapa']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('900000000301', $sheet);
        $this->assertStringNotContainsString('Download Excel', $sheet);

        // The nutritional status list: read on screen, no Export or Print file.
        $this->withSession($teacher)->get(route('dashboard.clinic-teacher.nutritional-status'))
            ->assertOk()
            ->assertDontSee('Export list')
            ->assertDontSee('id="shPrint"', false);

        // Every download link, pasted: refused, or not there at all.
        foreach ([
            '/dashboard/school-nurse/class-masterlist/download?class=Grade+7+%2F+Mapayapa' => 403,
            '/dashboard/school-nurse/class-masterlist/download?all=1' => 403,
            '/dashboard/class-adviser/class-masterlist/download' => 403,
            '/dashboard/clinic-teacher/class-masterlist/download?class=Grade+7+%2F+Mapayapa' => 404,
            '/dashboard/school-nurse/nutritional-status/export' => 403,
            '/dashboard/school-nurse/nutritional-status/print' => 403,
            '/dashboard/school-head/masterlist/export' => 403,
            '/dashboard/clinic-teacher/nutritional-status/export' => 404,
            '/dashboard/clinic-teacher/nutritional-status/print' => 404,
        ] as $url => $status) {
            $this->assertSame($status, $this->withSession($teacher)->get($url)->getStatusCode(), $url);
            $this->flushSession();
        }

        // The SBFP master lists name learners: no file for this role either.
        foreach (['feeding-beneficiaries', 'feeding-masterlist'] as $template) {
            $this->withSession($teacher)
                ->post(route('dashboard.clinic-teacher.forms.download'), ['template' => $template])
                ->assertForbidden();
            $this->flushSession();
        }
    }

    // ── ML-04 ────────────────────────────────────────────────────────────

    #[Test]
    public function ml_04_the_school_nurse_downloads_every_section(): void
    {
        $nurse = $this->signedIn('school_nurse');

        $this->withSession($nurse)->get(route('dashboard.school-nurse.forms'))
            ->assertOk()
            ->assertSee('id="classMasterlistAllLink"', false)
            ->assertSee('Download All Classes');

        $year = StudentHealthRecord::currentSchoolYear();
        $sheets = $this->sheets($this->download($nurse, route('dashboard.school-nurse.class-masterlist', ['all' => 1, 'school_year' => $year])));

        // One sheet per class, each listing its own learners.
        $this->assertSame(['GRADE 7 - MAPAYAPA', 'GRADE 7 - MASINOP', 'GRADE 8 - MATAPAT'], array_keys($sheets));
        $this->assertSame(['000000000303', '900000000301', '900000000302'], $this->lrns($sheets['GRADE 7 - MAPAYAPA']));
        $this->assertSame(['900000000304'], $this->lrns($sheets['GRADE 7 - MASINOP']));
        $this->assertSame(['900000000305'], $this->lrns($sheets['GRADE 8 - MATAPAT']));

        // The School Head's all-sections file is the Masterlist tab's export.
        $this->withSession($this->signedIn('school_head'))
            ->get(route('dashboard.school-head.masterlist.export'))
            ->assertOk()
            ->assertDownload();
    }

    // ── ML-05 ────────────────────────────────────────────────────────────

    #[Test]
    public function ml_05_each_download_is_on_the_audit_trail_with_user_time_and_section(): void
    {
        $this->download($this->signedIn('class_adviser'), route('dashboard.class-adviser.class-masterlist'));

        $entry = AuditLog::query()->where('subject_type', 'ClassMasterlist')->latest('id')->first();
        $this->assertNotNull($entry, 'The download is on the audit trail.');
        $this->assertSame('downloaded', $entry->action);
        $this->assertSame('tester.class_adviser', $entry->actor_username);
        $this->assertSame('class_adviser', $entry->actor_role);
        $this->assertNotNull($entry->created_at);
        $this->assertStringContainsString('Grade 7 / Mapayapa', (string) $entry->description);
        $this->assertStringContainsString('S.Y. '.StudentHealthRecord::currentSchoolYear(), (string) $entry->description);
        $this->assertStringContainsString('3 learners', (string) $entry->description);

        $this->download($this->signedIn('school_nurse'), route('dashboard.school-nurse.class-masterlist', ['all' => 1]));
        $all = AuditLog::query()->where('subject_type', 'ClassMasterlist')->latest('id')->first();
        $this->assertSame('tester.school_nurse', $all->actor_username);
        $this->assertStringContainsString('All sections (3 classes)', (string) $all->description);

        $this->withSession($this->signedIn('school_head'))->get(route('dashboard.school-head.masterlist.export', ['grade' => 'Grade 7']))->assertOk();
        $head = AuditLog::query()->where('subject_type', 'LearnerMasterlist')->latest('id')->first();
        $this->assertSame('downloaded', $head->action);
        $this->assertSame('tester.school_head', $head->actor_username);
        $this->assertStringContainsString('Grade 7', (string) $head->description);
    }

    // ── ML-06 ────────────────────────────────────────────────────────────

    #[Test]
    public function ml_06_an_lrn_keeps_all_twelve_digits(): void
    {
        $body = $this->download($this->signedIn('class_adviser'), route('dashboard.class-adviser.class-masterlist'));
        $rows = array_values($this->sheets($body))[0];

        // Text cells, so a leading zero survives and nothing turns into 9.0E+11.
        $this->assertContains('000000000303', array_column($rows, 4));
        foreach (array_column($rows, 4) as $value) {
            $this->assertIsNotFloat($value);
            $this->assertIsNotInt($value);
        }

        // And in the file itself: no LRN is written as a number cell.
        $zip = new \ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'ml-xml-');
        file_put_contents($path, $body);
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);

        $this->assertDoesNotMatchRegularExpression('/<v>\d{12}<\/v>/', $xml, 'An LRN was written as a number.');

        // The School Head's export keeps the LRN as text too.
        $head = $this->sheets($this->download($this->signedIn('school_head'), route('dashboard.school-head.masterlist.export')));
        $this->assertContains('000000000303', array_column(array_values($head)[0], 1));
    }

    // ── Filters and safety ───────────────────────────────────────────────

    #[Test]
    public function the_nurse_reads_an_earlier_school_year_as_it_stood(): void
    {
        [$start] = explode('-', StudentHealthRecord::currentSchoolYear());
        $lastYear = ((int) $start - 1).'-'.(int) $start;

        $this->learner('Kidlat', 'Bayani', 'Grade 6 / Masigla', 'Male', '900000000306', ['school_year' => $lastYear]);

        $sheets = $this->sheets($this->download(
            $this->signedIn('school_nurse'),
            route('dashboard.school-nurse.class-masterlist', ['class' => 'Grade 6 / Masigla', 'school_year' => $lastYear])
        ));
        $rows = array_values($sheets)[0];

        $this->assertSame(['900000000306'], $this->lrns($rows));
        $this->assertContains('School Year: '.ClassMasterlistTemplate::schoolYearLine($lastYear), array_column($rows, 0));

        // That class is not this year's.
        $this->withSession($this->signedIn('school_nurse'))
            ->from(route('dashboard.school-nurse.forms'))
            ->get(route('dashboard.school-nurse.class-masterlist', ['class' => 'Grade 6 / Masigla']))
            ->assertRedirect(route('dashboard.school-nurse.forms'));
    }

    #[Test]
    public function a_name_typed_as_a_formula_is_written_as_text(): void
    {
        $this->learner('=HYPERLINK("http://example.invalid")', 'Evil', 'Grade 7 / Mapayapa', 'Male', '900000000307');

        $body = $this->download($this->signedIn('class_adviser'), route('dashboard.class-adviser.class-masterlist'));

        $zip = new \ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'ml-xml-');
        file_put_contents($path, $body);
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);

        $this->assertStringNotContainsString('<f>', $xml, 'A typed name became a formula.');
    }
}
