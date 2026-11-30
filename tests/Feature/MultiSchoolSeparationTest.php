<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Medicine;
use App\Models\StudentHealthRecord;
use App\Support\SchoolHeadOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * The panel's multi-school test (Final Defense revisions, Guide 2), test
 * cases MS-01 to MS-07 as the guide numbers them: a second, fictitious school
 * ("Demo School B") beside School A, and every report, dashboard, search and
 * record kept to its own school.
 *
 * SchoolSeparationCrawlTest opens every GET page for every role; this file is
 * the guide's seven cases one by one, including what the crawl cannot reach
 * (a search term, a posted export). Every name and LRN is invented.
 */
class MultiSchoolSeparationTest extends TestCase
{
    use RefreshDatabase;

    private Institution $schoolA;

    private Institution $schoolB;

    /** @var array<string, list<array{name: string, lrn: string}>> */
    private array $learners = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.prototype_sessions' => false]);

        $this->schoolA = Institution::create(['name' => 'School A Testing', 'status' => 'active']);
        $this->schoolB = Institution::create(['name' => 'Demo School B', 'status' => 'active']);

        // School A: three learners, two Normal and one Wasted (the one SBFP
        // beneficiary). Demo School B: two, both Wasted.
        foreach ([['Alcantara', 'Ramon', '900000001001', 'Wasted'], ['Arevalo', 'Liza', '900000001002', 'Normal'], ['Arguelles', 'Nilo', '900000001003', 'Normal']] as [$last, $first, $lrn, $status]) {
            $this->learner($this->schoolA, $last, $first, $lrn, 'Grade 7 / Alpha', $status);
        }
        foreach ([['Bautista', 'Celia', '900000002001'], ['Belmonte', 'Dario', '900000002002']] as [$last, $first, $lrn]) {
            $this->learner($this->schoolB, $last, $first, $lrn, 'Grade 7 / Beta', 'Wasted');
        }

        Medicine::create(['institution_id' => $this->schoolA->id, 'name' => 'Alpha Paracetamol', 'stock_quantity' => 50, 'minimum_threshold' => 10, 'unit' => 'tablets']);
        Medicine::create(['institution_id' => $this->schoolB->id, 'name' => 'Beta Paracetamol', 'stock_quantity' => 20, 'minimum_threshold' => 10, 'unit' => 'tablets']);
    }

    private function learner(Institution $school, string $last, string $first, string $lrn, string $section, string $status): void
    {
        StudentHealthRecord::create([
            'institution_id' => $school->id,
            'school_year' => StudentHealthRecord::currentSchoolYear(),
            'school_name' => $school->name,
            'student_name' => "{$last}, {$first}",
            'student_id' => $lrn,
            'section' => $section,
            'weight' => 35,
            'height' => 150,
            'bmi_value' => $status === 'Normal' ? 18.5 : 14.5,
            'nutritional_status' => $status,
            'baseline_nutritional_status' => $status,
            'baseline_weight_kg' => '35',
            'baseline_height_cm' => '150',
            'baseline_bmi_value' => $status === 'Normal' ? '18.5' : '14.5',
            'baseline_recorded_at' => now()->subWeeks(2)->toDateString(),
            'feeding_enrolled_at' => now()->subWeek(),
            'student_details' => ['gender' => 'Female', 'birth_date' => '2013-03-04', 'last_name' => $last, 'first_name' => $first],
        ]);

        $this->learners[$school->name][] = ['name' => $last, 'lrn' => $lrn];
    }

    /** @return array<string, mixed> */
    private function signedIn(string $role, Institution $school): array
    {
        return [
            'active_role' => $role,
            'active_name' => 'Tester '.$role,
            'active_username' => 'tester.'.$role,
            'active_school_name' => $school->name,
            'active_institution_id' => $school->id,
            'assigned_grade_level' => $role === 'class_adviser' ? 'Grade 7' : null,
            'assigned_section' => $role === 'class_adviser' ? ($school->is($this->schoolA) ? 'Alpha' : 'Beta') : null,
        ];
    }

    private function other(Institution $school): Institution
    {
        return $school->is($this->schoolA) ? $this->schoolB : $this->schoolA;
    }

    /** The response as text: a workbook's XML, or the page. */
    private function text($response): string
    {
        $base = $response->baseResponse;
        $content = $base instanceof BinaryFileResponse
            ? (string) file_get_contents($base->getFile()->getPathname())
            : (string) $base->getContent();

        if (! str_starts_with($content, "PK\x03\x04")) {
            return $content;
        }

        $path = tempnam(sys_get_temp_dir(), 'ms-');
        file_put_contents($path, $content);
        $reader = new XlsxReader;
        $reader->open($path);
        $text = '';
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $text .= implode("\t", array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $row->toArray()))."\n";
            }
        }
        $reader->close();
        @unlink($path);

        return $text;
    }

    private function assertOnlyOwnLearners(string $body, Institution $school, string $what): void
    {
        foreach ($this->learners[$school->name] as $learner) {
            $this->assertStringContainsString($learner['name'], $body, "{$what} at {$school->name} is missing its own learner.");
        }
        foreach ($this->learners[$this->other($school)->name] as $learner) {
            $this->assertStringNotContainsString($learner['name'], $body, "{$what} at {$school->name} shows another school's learner.");
            $this->assertStringNotContainsString($learner['lrn'], $body, "{$what} at {$school->name} shows another school's LRN.");
        }
    }

    // ── MS-01 / MS-02 ────────────────────────────────────────────────────

    #[Test]
    public function ms_01_and_ms_02_each_schools_nutritional_status_report_holds_only_its_own_learners(): void
    {
        $reports = [];

        foreach ([$this->schoolB, $this->schoolA] as $school) {
            // On screen, and as the downloaded file.
            $page = $this->text($this->withSession($this->signedIn('school_nurse', $school))
                ->get('/dashboard/school-nurse/nutritional-status')->assertOk());
            $this->assertOnlyOwnLearners($page, $school, 'The nutritional status report');
            $this->flushSession();

            $file = $this->text($this->withSession($this->signedIn('school_head', $school))
                ->get('/dashboard/school-head/masterlist/export')->assertOk());
            $this->assertOnlyOwnLearners($file, $school, 'The exported report');
            $this->flushSession();

            // The totals: three learners Normal at School A, two Wasted at B.
            $reports[$school->name] = SchoolHeadOverview::for($school->id)->statusCounts('baseline');
        }

        $this->assertSame(2, $reports['School A Testing']['Normal'] ?? 0);
        $this->assertSame(1, $reports['School A Testing']['Wasted'] ?? 0);
        $this->assertSame(2, $reports['Demo School B']['Wasted'] ?? 0);
        $this->assertSame(0, $reports['Demo School B']['Normal'] ?? 0);
        $this->assertNotEquals($reports['School A Testing'], $reports['Demo School B']);
    }

    // ── MS-03 ────────────────────────────────────────────────────────────

    #[Test]
    public function ms_03_each_schools_sbfp_master_list_of_beneficiaries_lists_only_its_own(): void
    {
        // A beneficiary is a wasted learner: Alcantara at School A, both at B.
        $beneficiaries = [
            'School A Testing' => ['Alcantara'],
            'Demo School B' => ['Bautista', 'Belmonte'],
        ];

        foreach ([$this->schoolA, $this->schoolB] as $school) {
            $file = $this->text($this->withSession($this->signedIn('feeding_coor', $school))
                ->post('/dashboard/feedingcor-sbfp-forms/download', ['template' => 'feeding-beneficiaries'])
                ->assertOk());

            foreach ($beneficiaries[$school->name] as $own) {
                $this->assertStringContainsString($own, $file, "{$school->name}'s list is missing {$own}.");
            }
            foreach ($this->learners[$this->other($school)->name] as $learner) {
                $this->assertStringNotContainsString($learner['name'], $file, "{$school->name}'s list shows another school's learner.");
                $this->assertStringNotContainsString($learner['lrn'], $file);
            }
            $this->flushSession();
        }
    }

    // ── MS-04 ────────────────────────────────────────────────────────────

    #[Test]
    public function ms_04_the_dashboards_differ_and_match_each_schools_data(): void
    {
        foreach ([$this->schoolA, $this->schoolB] as $school) {
            foreach ([
                'school_head' => '/dashboard/school-head',
                'school_nurse' => '/dashboard/school-nurse',
                'feeding_coor' => '/dashboard/feedingcor-dashboard',
            ] as $role => $url) {
                $body = $this->text($this->withSession($this->signedIn($role, $school))->get($url)->assertOk());

                foreach ($this->learners[$this->other($school)->name] as $learner) {
                    $this->assertStringNotContainsString($learner['lrn'], $body, "{$role}'s dashboard at {$school->name}");
                    $this->assertStringNotContainsString($learner['name'], $body, "{$role}'s dashboard at {$school->name}");
                }
                $this->flushSession();
            }
        }

        // What the charts are drawn from: each school's own counts.
        $a = SchoolHeadOverview::for($this->schoolA->id)->statusCounts('baseline');
        $b = SchoolHeadOverview::for($this->schoolB->id)->statusCounts('baseline');
        $this->assertSame(3, array_sum($a));
        $this->assertSame(2, array_sum($b));
    }

    // ── MS-05 ────────────────────────────────────────────────────────────

    #[Test]
    public function ms_05_a_search_at_demo_school_b_never_finds_a_school_a_learner(): void
    {
        $b = $this->schoolB;

        foreach ($this->learners['School A Testing'] as $learner) {
            // The search box shows back what was typed, so a search by name is
            // proved empty by the LRN, and a search by LRN by the name.
            foreach ([[$learner['name'], $learner['lrn']], [$learner['lrn'], $learner['name']]] as [$term, $proof]) {
                // The class adviser's search submits to their list.
                $body = $this->text($this->withSession($this->signedIn('class_adviser', $b))
                    ->get('/dashboard/class-adviser?q='.urlencode($term))->assertOk());
                $this->assertStringNotContainsString($proof, $body, "The adviser's search for {$term}");
                $this->flushSession();

                // The coordinator's beneficiary search.
                $body = $this->text($this->withSession($this->signedIn('feeding_coor', $b))
                    ->get('/dashboard/feedingcor-attendance?q='.urlencode($term))->assertOk());
                $this->assertStringNotContainsString($proof, $body, "The coordinator's search for {$term}");
                $this->flushSession();

                // The clinic's search runs over the roster the page carries,
                // which holds only this school's learners.
                $body = $this->text($this->withSession($this->signedIn('school_nurse', $b))
                    ->get('/dashboard/student-health-records')->assertOk());
                $this->assertStringNotContainsString($learner['lrn'], $body);
                $this->assertStringNotContainsString($learner['name'], $body);
                $this->flushSession();
            }
        }
    }

    // ── MS-06 ────────────────────────────────────────────────────────────

    #[Test]
    public function ms_06_pasting_a_school_a_learners_address_at_demo_school_b_is_refused(): void
    {
        $lrn = $this->learners['School A Testing'][0]['lrn'];
        $name = $this->learners['School A Testing'][0]['name'];
        $recordId = (int) StudentHealthRecord::query()->where('student_id', $lrn)->value('id');

        foreach ([
            ['class_adviser', '/dashboard/class-adviser/students/'.$lrn],
            ['school_nurse', '/health-records/students/'.$lrn.'/mlat'],
            ['school_nurse', '/health-records/students/'.$lrn.'/mlat/print?sheet=1'],
            ['school_nurse', '/health-records/students/'.$lrn.'/vitals'],
            ['school_nurse', '/health-records/students/'.$lrn.'/incidents'],
            ['school_nurse', '/dashboard/school-nurse/consent-forms/learner/'.$recordId],
            ['feeding_coor', '/dashboard/feedingcor-program/beneficiary/'.$recordId],
        ] as [$role, $url]) {
            $response = $this->withSession($this->signedIn($role, $this->schoolB))->get($url);
            $status = $response->getStatusCode();

            $this->assertContains($status, [302, 403, 404], "{$url} answered {$status} for another school's learner.");
            $this->assertStringNotContainsString($name, $this->text($response), $url);
            $this->flushSession();
        }

        // The nurse's profile address opens the page, but nothing of the
        // learner: its panels read through these lookups, which find nobody.
        $page = $this->text($this->withSession($this->signedIn('school_nurse', $this->schoolB))
            ->get('/dashboard/student-health-records?open='.$lrn)->assertOk());
        $this->assertStringNotContainsString($name, $page);
        $this->flushSession();

        foreach (['/api/student-health-history', '/api/student-consent-status', '/api/student-conditions', '/api/student-health-assessment'] as $api) {
            $response = $this->withSession($this->signedIn('school_nurse', $this->schoolB))->getJson($api.'?lrn='.$lrn);
            $this->assertStringNotContainsString($name, (string) $response->getContent(), $api);
            $this->assertNotSame(500, $response->getStatusCode(), $api);
            $this->flushSession();
        }

        // The allergy lookup is scoped to the school: it finds nothing on file.
        $this->withSession($this->signedIn('school_nurse', $this->schoolB))
            ->getJson('/health-records/students/'.$lrn.'/allergies')
            ->assertExactJson(['allergies' => []]);
    }

    // ── MS-07 ────────────────────────────────────────────────────────────

    #[Test]
    public function ms_07_school_as_inventory_and_consent_records_are_not_visible_at_demo_school_b(): void
    {
        $b = $this->signedIn('school_nurse', $this->schoolB);

        $this->withSession($b)->get('/dashboard/medicine-inventory')
            ->assertOk()
            ->assertSee('Beta Paracetamol')
            ->assertDontSee('Alpha Paracetamol');
        $this->flushSession();

        $this->withSession($this->signedIn('school_head', $this->schoolB))->get('/dashboard/school-head/inventory')
            ->assertOk()
            ->assertDontSee('Alpha Paracetamol');
        $this->flushSession();

        $consent = $this->text($this->withSession($b)->get('/dashboard/school-nurse/consent-forms')->assertOk());
        foreach ($this->learners['School A Testing'] as $learner) {
            $this->assertStringNotContainsString($learner['name'], $consent);
        }
        $this->flushSession();

        $export = $this->text($this->withSession($this->signedIn('school_head', $this->schoolB))->get('/dashboard/school-head/consent/export')->assertOk());
        foreach ($this->learners['School A Testing'] as $learner) {
            $this->assertStringNotContainsString($learner['name'], $export);
            $this->assertStringNotContainsString($learner['lrn'], $export);
        }
    }
}
