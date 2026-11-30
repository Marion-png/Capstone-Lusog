<?php

namespace App\Http\Controllers;

use App\Models\StudentHealthRecord;
use App\Support\AccountSettings;
use App\Support\AuditTrail;
use App\Support\ClassMasterlistWorkbook;
use App\Support\FeedingAttendanceFlag;
use App\Support\FeedingBeneficiarySummary;
use App\Support\MasterlistSheet;
use App\Support\NutritionalHealthStatus;
use App\Support\SchoolClock;
use App\Support\SchoolHeadOverview;
use App\Support\SchoolLetterhead;
use App\Support\StudentRecordPurge;
use App\Support\StudentRetention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The School Head's Masterlist — every learner on the roll, read-only.
 *
 * This is the one screen in the role that shows individual children, so two
 * things hold everywhere in it. First, nothing on the page writes: a learner's
 * panel has no edit control at all, because measurements belong to the class
 * adviser and enrolment to the Feeding Coordinator. Second, a learner nobody
 * measured reads "Not measured" and never Normal — a head scanning a roster
 * must be able to tell a healthy child from an unweighed one.
 *
 * Eight filters, in the two kinds the coordinator's tabs already use: school
 * year, grade and section are **scope** (they move the count and the table
 * together), while sex, baseline status, latest status, beneficiary standing
 * and attendance standing **narrow the list**. Every one but the school year is
 * applied in PHP, because every one of those columns is encrypted at rest.
 */
class SchoolHeadMasterlistController extends Controller
{
    /** Beneficiary standings the list can be narrowed to. */
    private const STANDINGS = ['beneficiary', 'pending', 'not_eligible'];

    /**
     * Attendance standings: flagged for follow-up (confirmed by the Feeding
     * Coordinator), not flagged, or no session yet.
     *
     * Offered only to a reader who may see a flag (FeedingAttendanceFlag::
     * VISIBLE_TO — on this screen, the School Nurse). The School Head and the
     * Clinic Teacher read the same list with the attendance figures and
     * without the flag, its filter or its column.
     */
    private const ATTENDANCE_STANDINGS = ['at_risk', 'on_track', 'no_sessions'];

    /** Statuses a filter may offer: what the app's classifier actually emits, plus the honest fourth answer. */
    private const STATUS_OPTIONS = ['Severely Wasted', 'Wasted', 'Normal', 'Overweight', 'Obese', 'not_measured'];

    /**
     * Which weighing's columns are on screen.
     *
     * This narrows the **columns**, not the learners — the same thing the
     * coordinator's Attendance filter does when asking for absences drops the
     * Present column. Sixteen columns is a lot to read across when the
     * question is only "what did the baseline say", and a nurse working
     * through a class one weighing at a time should not have to scroll past
     * the other. `''` is both, which is what the page opens on, because the
     * comparison is the reason the two groups are named side by side.
     *
     * @var list<string>
     */
    private const WEIGHINGS = ['baseline', 'endline'];

    /**
     * The roles that may read the school's nutritional health status.
     *
     * The School Head reads it to monitor the school. **The School Nurse reads
     * it because it is their own subject matter**: they already open every
     * learner's health record one at a time, and a nurse asked "how many
     * children are wasted this year" had no screen that answered it — only a
     * roster to page through. Widening the reader is the whole change; the
     * page still writes nothing for anybody, so nothing about who may *change*
     * a measurement moves (that is still the class adviser's, and the head is
     * refused every write by RestrictSchoolHeadWrites regardless).
     *
     * @var list<string>
     */
    private const READ_ROLES = ['school_head', 'school_nurse', 'clinic_teacher'];

    /**
     * The roles that may take the list away as a file (Export list, Print
     * list). The Clinic Teacher reads it on screen only (set 2026-11-30, the
     * panel's masterlist download): a file leaves the system's access
     * controls, so it goes only to the roles that answer for the whole school.
     */
    public const DOWNLOAD_ROLES = ['school_head', 'school_nurse'];

    public function index(Request $request): View|RedirectResponse
    {
        if (! $this->mayRead($request)) {
            return redirect()->route('login')
                ->with('error', 'Only the School Head and the school clinic can open the nutritional health status list.');
        }

        return view('schoolhead-dashboard.masterlist', $this->build($request));
    }

    /**
     * The masterlist as the filters leave it, as a real workbook.
     *
     * XLSX rather than CSV on purpose: which program opens a .csv is a setting
     * on the reader's machine that no web app can reach, while an .xlsx is a
     * spreadsheet by format and opens in Excel wherever it lands.
     *
     * It carries learner names, so it is a read of personal data like any
     * other: the route sits under dashboard/* and is audited.
     */
    public function export(Request $request): BinaryFileResponse|RedirectResponse
    {
        if (! $this->mayRead($request)) {
            return redirect()->route('login')->with('error', 'Only the School Head can export the masterlist.');
        }

        if (! self::offersDownload($request)) {
            abort(403, 'Only the School Head and the School Nurse can download the masterlist.');
        }

        $data = $this->build($request);
        $this->auditDownload('Exported the learner masterlist', $data, count($data['rows']));

        // tempnam() creates the file it names, so the reservation is released
        // before the writer claims the .xlsx path — otherwise every export
        // leaves an empty temp file behind.
        $reserved = tempnam(sys_get_temp_dir(), 'sh-masterlist-');
        $path = $reserved.'.xlsx';
        @unlink($reserved);

        $writer = new XlsxWriter;
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues(['LEARNER MASTERLIST']));
        $writer->addRow(Row::fromValues([(string) $data['schoolName']]));
        $writer->addRow(Row::fromValues(['S.Y. '.$data['schoolYear']]));
        $writer->addRow(Row::fromValues(['Generated '.SchoolClock::today()]));
        $writer->addRow(Row::fromValues([]));

        $writer->addRow(Row::fromValues([
            'NO.', 'LRN', 'NAME', 'GRADE & SECTION', 'SEX', 'AGE',
            'BASELINE WEIGHT (KG)', 'BASELINE HEIGHT (CM)', 'BASELINE BMI',
            'ENDLINE WEIGHT (KG)', 'ENDLINE HEIGHT (CM)', 'ENDLINE BMI',
            'BASELINE STATUS', 'ENDLINE STATUS', 'CHANGE',
            'BASELINE HEIGHT-FOR-AGE', 'ENDLINE HEIGHT-FOR-AGE',
            'BENEFICIARY', 'ATTENDANCE',
            ...($data['showFlags'] ? ['ATTENDANCE STANDING'] : []),
        ]));

        $number = 0;
        foreach ($data['rows'] as $row) {
            $number++;
            // Text cells stay text: a name typed as "=..." is never a formula.
            $writer->addRow(new Row(array_map(
                static fn ($value): Cell => is_string($value) ? ClassMasterlistWorkbook::text($value) : Cell::fromValue($value),
                [
                    $number,
                    $row['lrn'],
                    $row['name'],
                    $row['section'],
                    $row['sex'] !== '' ? $row['sex'] : '—',
                    $row['age'] !== '' ? $row['age'] : '—',
                    $row['baseline_weight'] !== '' ? $row['baseline_weight'] : '—',
                    $row['baseline_height'] !== '' ? $row['baseline_height'] : '—',
                    $row['baseline_bmi'] !== '' ? $row['baseline_bmi'] : '—',
                    $row['endline_weight'] !== '' ? $row['endline_weight'] : '—',
                    $row['endline_height'] !== '' ? $row['endline_height'] : '—',
                    $row['endline_bmi'] !== '' ? $row['endline_bmi'] : '—',
                    $row['baseline'] !== '' ? $row['baseline'] : SchoolHeadOverview::NOT_MEASURED,
                    $row['endline'] !== '' ? $row['endline'] : SchoolHeadOverview::NOT_MEASURED,
                    SchoolHeadOverview::movementLabel($row['movement']),
                    $row['baseline_hfa'] !== '' ? $row['baseline_hfa'] : '—',
                    $row['endline_hfa'] !== '' ? $row['endline_hfa'] : '—',
                    $row['standing_label'],
                    // An em dash, never 0%: no confirmed session is not a turnout of nothing.
                    $row['rate'] !== null ? $this->percent($row['rate']).'%' : '—',
                    ...($data['showFlags'] ? [$row['attendance_label']] : []),
                ]
            )));
        }

        $writer->close();

        $filename = 'Masterlist-'.str_replace('/', '-', $data['schoolYear']).'-'.now()->format('Ymd').'.xlsx';

        return response()->download($path, $filename)->deleteFileAfterSend();
    }

    /**
     * Print list: the list on screen, written as the school's masterlist form.
     *
     * It is the Feeding Coordinator's Export Masterlist form — letterhead,
     * title, a ruled numbered table padded to the form's twenty lines, the
     * Prepared by / Noted by block — written through the same MasterlistSheet,
     * so the two files cannot drift apart. Only the title, the columns and the
     * rows are this list's own. Export list beside it is the plain data table
     * and is unchanged.
     *
     * The rows are the page's own reading (build()), so every filter on the
     * query string applies exactly as it does on screen and nothing outside the
     * reader's school can reach the file. The search and the sort run in the
     * browser, so when either has changed what is on screen the page sends the
     * ids of the rows still showing, in their order. Those ids only choose and
     * order rows build() already allowed: an id off the wire adds nobody.
     *
     * A GET, unlike the coordinator's POST: this is a read, and the School Head
     * is refused every POST by RestrictSchoolHeadWrites.
     */
    public function printList(Request $request): BinaryFileResponse|JsonResponse|RedirectResponse
    {
        if (! $this->mayRead($request)) {
            $message = 'Only the School Head and the school clinic can print the nutritional health status list.';

            // The page fetches the file so the button can report a failure;
            // a redirect would come back to that fetch as a login page.
            return $request->expectsJson()
                ? response()->json(['message' => $message], 403)
                : redirect()->route('login')->with('error', $message);
        }

        if (! self::offersDownload($request)) {
            $message = 'Only the School Head and the School Nurse can download the nutritional health status list.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 403)
                : abort(403, $message);
        }

        $data = $this->build($request);
        $filters = $data['filters'];
        $rows = $this->onScreen($request, $data['rows']);
        $this->auditDownload('Printed the nutritional health status list as a workbook', $data, $rows->count());

        // The same columns the table draws for the weighing on screen. Grade
        // and Section are split, and named, as the coordinator's form names
        // them.
        $showBaseline = $filters['weighing'] !== 'endline';
        $showEndline = $filters['weighing'] !== 'baseline';
        $showMovement = $showBaseline && $showEndline;

        $columns = ['LRN', 'Name', 'Grade', 'Section', 'Gender', 'Age'];
        if ($showBaseline) {
            array_push($columns, 'Baseline Weight (kg)', 'Baseline Height (cm)', 'Baseline BMI', 'Baseline Status', 'Baseline Height-for-Age');
        }
        if ($showEndline) {
            // The endline status, as the table prints it: "Not measured" until
            // an endline weighing exists.
            array_push($columns, 'Endline Weight (kg)', 'Endline Height (cm)', 'Endline BMI', 'Endline Status', 'Endline Height-for-Age');
        }
        if ($showMovement) {
            $columns[] = 'Change';
        }

        // A reading nobody took is an em dash, as on screen. A figure that was
        // taken goes in as a number so it sorts and sums in Excel; the LRN
        // stays text, or Excel would print a twelve-digit LRN in scientific
        // notation.
        $text = static fn (string $value): string => $value !== '' ? $value : '—';
        $figure = static fn (string $value): string|int|float => $value === '' ? '—' : (is_numeric($value) ? $value + 0 : $value);
        $status = static fn (string $value): string => $value !== '' ? $value : SchoolHeadOverview::NOT_MEASURED;

        $cells = $rows->map(function (array $row) use ($showBaseline, $showEndline, $showMovement, $text, $figure, $status): array {
            [$grade, $section] = MasterlistSheet::gradeAndSection($row['section']);
            $line = [$text($row['lrn']), $row['name'], $grade, $section, $text($row['sex']), $figure($row['age'])];

            if ($showBaseline) {
                array_push($line, $figure($row['baseline_weight']), $figure($row['baseline_height']), $figure($row['baseline_bmi']), $status($row['baseline']), $text($row['baseline_hfa']));
            }
            if ($showEndline) {
                array_push($line, $figure($row['endline_weight']), $figure($row['endline_height']), $figure($row['endline_bmi']), $status($row['endline']), $text($row['endline_hfa']));
            }
            if ($showMovement) {
                $line[] = SchoolHeadOverview::movementLabel($row['movement']);
            }

            return $line;
        })->all();

        // tempnam() creates the file it names, so the reservation is released
        // before the writer claims the .xlsx path.
        $reserved = tempnam(sys_get_temp_dir(), 'nutrition-list-');
        $path = $reserved.'.xlsx';
        @unlink($reserved);

        $writer = MasterlistSheet::writer(count($columns));
        $writer->openToFile($path);

        $institutionId = $request->session()->get('active_institution_id');

        MasterlistSheet::write(
            $writer,
            letterhead: SchoolLetterhead::for($institutionId, (string) $data['schoolName']),
            title: 'Nutritional Health Status',
            schoolYear: $data['schoolYear'],
            columns: $columns,
            rows: $cells,
            preparedBy: (string) $request->session()->get('active_name', ''),
            preparedRole: AccountSettings::roleLabel($request->session()->get('active_role')),
            scope: $this->scopeLine($filters),
        );

        $writer->close();

        // The coordinator's pattern — list, year, date — with the grade and
        // section in it when the list was narrowed to them.
        $scopeSlug = collect([$filters['grade'], $filters['section']])
            ->map(fn (string $part): string => trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $part), '-'))
            ->filter()
            ->implode('-');

        $filename = 'Nutritional-Health-Status-'
            .($scopeSlug !== '' ? $scopeSlug.'-' : '')
            .str_replace('/', '-', $data['schoolYear']).'-'.now()->format('Ymd').'.xlsx';

        return response()->download($path, $filename)->deleteFileAfterSend();
    }

    /**
     * The rows in the order the reader had them on screen.
     *
     * No `ids` means no search and no sort, so the server's order is the
     * page's. An empty `ids` means a search nobody matched, and prints an
     * empty form rather than falling back to the whole school.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function onScreen(Request $request, Collection $rows): Collection
    {
        if (! $request->query->has('ids')) {
            return $rows;
        }

        $raw = $request->query('ids');
        $ids = collect(is_array($raw) ? $raw : explode(',', (string) $raw))
            ->map(fn ($id): int => (int) trim((string) $id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique();

        $byId = $rows->keyBy('id');

        return $ids->map(fn (int $id) => $byId->get($id))->filter()->values();
    }

    /**
     * What the list was narrowed to, in words. The weighing filter is left
     * out: it chooses columns, not learners.
     *
     * @param  array<string, string>  $filters
     */
    private function scopeLine(array $filters): string
    {
        $statusLabel = fn (string $status): string => $status === 'not_measured' ? SchoolHeadOverview::NOT_MEASURED : $status;

        return collect([
            $filters['grade'],
            $filters['section'],
            $filters['sex'],
            $filters['baseline'] !== '' ? 'Baseline: '.$statusLabel($filters['baseline']) : '',
            $filters['latest'] !== '' ? 'Latest: '.$statusLabel($filters['latest']) : '',
            match ($filters['standing']) {
                'beneficiary' => 'Enrolled beneficiaries',
                'pending' => 'Awaiting enrolment',
                'not_eligible' => 'Not beneficiaries',
                default => '',
            },
            match ($filters['attendance']) {
                '' => '',
                'no_sessions' => 'Attendance: No confirmed session',
                'at_risk' => 'Attendance: Flagged for follow-up',
                default => 'Attendance: Not flagged',
            },
        ])->filter()->implode(' · ');
    }

    /**
     * Everything the tab shows, from one reading of one roster.
     *
     * @return array<string, mixed>
     */
    private function build(Request $request): array
    {
        $institutionId = $request->session()->get('active_institution_id');
        $years = SchoolHeadOverview::schoolYears($institutionId);

        $schoolYear = trim((string) $request->query('school_year', ''));
        if (! in_array($schoolYear, $years, true)) {
            $schoolYear = SchoolHeadOverview::defaultYear($years);
        }

        $overview = SchoolHeadOverview::for($institutionId, $schoolYear);
        $options = $this->filterOptions($overview->records);
        $filters = $this->readFilters($request, $options, $schoolYear);
        // Whether this reader may see who is flagged for follow-up.
        $showFlags = FeedingAttendanceFlag::visibleTo((string) $request->session()->get('active_role', ''));

        // Scope first: it decides which learners the count on screen describes.
        $scoped = FeedingBeneficiarySummary::scopeToSection($overview->records, [
            'grade' => $filters['grade'],
            'section' => $filters['section'],
        ]);

        $standings = $overview->standings();

        // Learners whose records are close to their retention date, read
        // once for the page. This is the **only** list in the app where such
        // a learner can appear at all: every clinic screen reads the current
        // school year, and a learner nearing deletion is by definition not
        // enrolled in it, so without the year selector above this table the
        // warning would have nowhere to show.
        $nearing = StudentRetention::maySeeNotice($request->session()->get('active_role'))
            ? StudentRecordPurge::nearingAt($institutionId)
            : [];

        $rows = $scoped
            ->map(fn (StudentHealthRecord $record): array => $this->buildRow($record, $standings, $overview, $nearing, $showFlags))
            ->values();

        $total = $rows->count();
        $rows = $this->applyFilters($rows, $filters)->values();

        return [
            'schoolName' => $request->session()->get('active_school_name', 'School'),
            'schoolYear' => $schoolYear,
            'schoolYears' => $years,
            'todayLabel' => now()->format('j F Y'),
            'rows' => $rows,
            'shown' => $rows->count(),
            'total' => $total,
            'filters' => $filters,
            'filterOptions' => $options,
            'statusOptions' => self::STATUS_OPTIONS,
            'sexOptions' => FeedingBeneficiarySummary::SEX_OPTIONS,
            'rule' => $overview->rule->describe(),
            'showFlags' => $showFlags,
        ];
    }

    /**
     * One learner's row, and the read-only history behind it.
     *
     * @param  array<int, array<string, mixed>>  $standings
     * @param  array<string, array<string, mixed>>  $nearing  LRN => retention standing
     * @return array<string, mixed>
     */
    private function buildRow(StudentHealthRecord $record, array $standings, SchoolHeadOverview $overview, array $nearing = [], bool $showFlags = false): array
    {
        $details = is_array($record->student_details) ? $record->student_details : [];

        // Height-for-age is read where the student profile reads it, so the
        // list and the learner's own tab cannot classify one child two ways.
        $growth = NutritionalHealthStatus::forRecord($record);

        $baseline = SchoolHeadOverview::phaseStatus($record, 'baseline');
        $endline = $this->measuredEndline($record, $growth);
        // The status at the learner's latest weighing: the endline once one
        // was taken, else what the record carries. An endline status with no
        // endline weighing behind it is a leftover, never the latest reading.
        $latest = $endline !== ''
            ? $endline
            : (SchoolHeadOverview::toScale((string) $record->nutritional_status) ?: $baseline);
        $standing = $standings[$record->id] ?? null;

        $isBeneficiary = FeedingBeneficiarySummary::isBeneficiary($record);
        $isPending = ! $isBeneficiary && FeedingBeneficiarySummary::isEligible($record);

        // Flagged means confirmed by the Feeding Coordinator, and only a
        // reader allowed to see a flag is told either way — for anybody else
        // the standing is just whether a session has been recorded at all.
        $flagged = $showFlags && (bool) ($standing['at_risk'] ?? false);
        $attendanceStanding = match (true) {
            $standing === null => '',
            $flagged => 'at_risk',
            $standing['confirmed'] === 0 => 'no_sessions',
            ! $showFlags => 'recorded',
            default => 'on_track',
        };

        // Empty unless this reader may be told and the record is actually
        // close to its date, so the column stays blank for the whole school
        // in the ordinary case.
        $retention = $nearing[(string) $record->student_id] ?? null;

        return [
            'id' => $record->id,
            'lrn' => (string) $record->student_id,
            'retention_notice' => $retention === null ? '' : StudentRetention::warningFor($retention),
            'retention_due' => (bool) ($retention['is_due'] ?? false),
            'name' => (string) $record->student_name,
            'section' => trim((string) $record->section) !== '' ? trim((string) $record->section) : 'Unassigned',
            'grade' => FeedingBeneficiarySummary::gradeNumber((string) $record->section),
            'sex' => FeedingBeneficiarySummary::sexOf($record),
            'age' => $this->firstFilled([$record->endline_age, $details['age'] ?? null, $record->baseline_age]),
            // The single figure the table used to print: endline if there is
            // one, else the current record, else the baseline. Kept because the
            // export and the sort read it, but it is NOT what the table shows
            // any more — a column that silently changes which weighing it means
            // from row to row cannot be compared down.
            'weight' => $this->firstFilled([$record->endline_weight_kg, $details['weight_kg'] ?? null, $record->weight, $record->baseline_weight_kg]),
            'height' => $this->firstFilled([$record->endline_height_cm, $details['height_cm'] ?? null, $record->baseline_height_cm]),
            'bmi' => $this->firstFilled([$record->endline_bmi_value, $record->bmi_value, $record->baseline_bmi_value]),
            // Each weighing as itself. A phase nobody took is empty — never the
            // other phase's figures, and never the current record standing in
            // for an endline nobody recorded.
            'baseline_weight' => $this->firstFilled([$record->baseline_weight_kg]),
            'baseline_height' => $this->firstFilled([$record->baseline_height_cm]),
            'baseline_bmi' => $this->firstFilled([$record->baseline_bmi_value]),
            'endline_weight' => $this->firstFilled([$record->endline_weight_kg]),
            'endline_height' => $this->firstFilled([$record->endline_height_cm]),
            'endline_bmi' => $this->firstFilled([$record->endline_bmi_value]),
            // The adviser's classification at entry for the baseline; the
            // endline is computed from the endline height and age, since it is
            // stored nowhere. A phase nobody measured is blank.
            'baseline_hfa' => $growth['baseline']['hfa_status'],
            'endline_hfa' => $growth['endline']['hfa_status'],
            // Blank — read as "Not measured" — until an endline weighing exists,
            // and Change compares the two weighings, so it has nothing to report
            // until both were taken.
            'endline' => $endline,
            'baseline' => $baseline,
            'latest' => $latest,
            'movement' => SchoolHeadOverview::movement($baseline, $endline),
            'standing' => match (true) {
                $isBeneficiary => 'beneficiary',
                $isPending => 'pending',
                default => 'not_eligible',
            },
            'standing_label' => match (true) {
                $isBeneficiary => 'Enrolled beneficiary',
                $isPending => 'Qualified, awaiting enrolment',
                default => 'Not a beneficiary',
            },
            'rate' => $standing['rate'] ?? null,
            'present' => $standing['present'] ?? 0,
            'absent' => $standing['absent'] ?? 0,
            'confirmed' => $standing['confirmed'] ?? 0,
            'not_marked' => $standing['not_marked'] ?? 0,
            'attendance' => $attendanceStanding,
            'attendance_label' => match ($attendanceStanding) {
                '' => 'Not a beneficiary',
                'no_sessions' => 'No confirmed session',
                'at_risk' => FeedingAttendanceFlag::label(FeedingAttendanceFlag::FLAGGED),
                'recorded' => 'Recorded',
                default => 'Not flagged',
            },
            'at_risk' => $flagged,
            'history' => $this->buildHistory($record, $details),
            'sparkline' => $this->buildSparkline($record),
            'enrolled_on' => SchoolClock::local($record->feeding_enrolled_at)?->format('j F Y'),
            'marks' => count($overview->marksFor($record->id)),
        ];
    }

    /**
     * The endline status, only when an endline weighing was taken.
     *
     * The old Fill Medical Record stamped an endline status on rows nobody
     * re-weighed, and a status with no height or weight behind it is not a
     * reading. Without a weighing this is '' and the row says "Not measured".
     *
     * @param  array<string, mixed>  $growth  NutritionalHealthStatus::forRecord()
     */
    private function measuredEndline(StudentHealthRecord $record, array $growth): string
    {
        if (! ($growth['endline']['measured'] ?? false)) {
            return '';
        }

        $stored = SchoolHeadOverview::phaseStatus($record, 'endline');

        return $stored !== '' ? $stored : SchoolHeadOverview::toScale((string) ($growth['endline']['bmi_status'] ?? ''));
    }

    /**
     * The learner's measurement history: every reading on file, in the order
     * they were taken. A reading nobody took is simply absent from the list —
     * never a row of zeroes.
     *
     * @param  array<string, mixed>  $details
     * @return list<array<string, string>>
     */
    private function buildHistory(StudentHealthRecord $record, array $details): array
    {
        $history = [];

        $baselineStatus = SchoolHeadOverview::phaseStatus($record, 'baseline');
        if ($baselineStatus !== '' || $this->filled($record->baseline_weight_kg)) {
            $history[] = [
                'phase' => 'Baseline weighing',
                'date' => $record->baseline_recorded_at?->format('j F Y') ?? '—',
                'weight' => $this->firstFilled([$record->baseline_weight_kg]),
                'height' => $this->firstFilled([$record->baseline_height_cm]),
                'bmi' => $this->firstFilled([$record->baseline_bmi_value]),
                'status' => $baselineStatus !== '' ? $baselineStatus : SchoolHeadOverview::NOT_MEASURED,
            ];
        }

        // What the record currently carries — the adviser's entry reading, kept
        // separate from the baseline because a re-encoded record can move it.
        $currentStatus = SchoolHeadOverview::toScale((string) $record->nutritional_status);
        if ($currentStatus !== '' || $this->filled($record->weight)) {
            $history[] = [
                'phase' => 'Current record',
                'date' => SchoolClock::local($record->updated_at)?->format('j F Y') ?? '—',
                'weight' => $this->firstFilled([$details['weight_kg'] ?? null, $record->weight]),
                'height' => $this->firstFilled([$details['height_cm'] ?? null]),
                'bmi' => $this->firstFilled([$record->bmi_value]),
                'status' => $currentStatus !== '' ? $currentStatus : SchoolHeadOverview::NOT_MEASURED,
            ];
        }

        // Only a weighing that was taken: a status stamped on the endline
        // columns with no height or weight behind it is not an endline.
        $endlineStatus = SchoolHeadOverview::phaseStatus($record, 'endline');
        if ($this->filled($record->endline_weight_kg) || $this->filled($record->endline_height_cm)) {
            $history[] = [
                'phase' => 'Endline weighing',
                'date' => $record->endline_recorded_at?->format('j F Y') ?? '—',
                'weight' => $this->firstFilled([$record->endline_weight_kg]),
                'height' => $this->firstFilled([$record->endline_height_cm]),
                'bmi' => $this->firstFilled([$record->endline_bmi_value]),
                'status' => $endlineStatus !== '' ? $endlineStatus : SchoolHeadOverview::NOT_MEASURED,
            ];
        }

        return $history;
    }

    /**
     * BMI over the readings on file, as points for a small line.
     *
     * Two points are the minimum a line can say anything with, so a learner
     * with one reading gets none and the panel prints the figure instead.
     *
     * @return array{points: list<array{label: string, value: float, x: float, y: float}>, min: float, max: float}|null
     */
    private function buildSparkline(StudentHealthRecord $record): ?array
    {
        $readings = [];

        foreach ([
            ['Baseline', $record->baseline_bmi_value],
            ['Current', $record->bmi_value],
            ['Endline', $record->endline_bmi_value],
        ] as [$label, $value]) {
            if ($this->filled($value) && is_numeric((string) $value)) {
                $readings[] = ['label' => $label, 'value' => round((float) $value, 1)];
            }
        }

        if (count($readings) < 2) {
            return null;
        }

        $values = array_column($readings, 'value');
        $min = min($values);
        $max = max($values);
        // A flat line still needs a band to sit in, or every point lands on the
        // same pixel and the chart reads as a single dot.
        $span = ($max - $min) > 0.01 ? ($max - $min) : 1.0;
        $last = count($readings) - 1;

        $points = [];
        foreach ($readings as $index => $reading) {
            $points[] = $reading + [
                'x' => $last > 0 ? round(($index / $last) * 100, 2) : 0.0,
                // SVG y grows downward, so a higher BMI sits nearer the top.
                'y' => round(100 - (($reading['value'] - $min) / $span) * 100, 2),
            ];
        }

        return ['points' => $points, 'min' => $min, 'max' => $max];
    }

    /**
     * @param  array<string, list<string>>  $options
     * @return array<string, string>
     */
    private function readFilters(Request $request, array $options, string $schoolYear): array
    {
        $grade = trim((string) $request->query('grade', ''));
        if (! in_array($grade, $options['grades'], true)) {
            $grade = '';
        }

        $section = trim((string) $request->query('section', ''));
        if (! in_array($section, $options['sections'], true)) {
            $section = '';
        }

        $sex = trim((string) $request->query('sex', ''));
        if (! in_array($sex, FeedingBeneficiarySummary::SEX_OPTIONS, true)) {
            $sex = '';
        }

        $baseline = trim((string) $request->query('baseline', ''));
        if (! in_array($baseline, self::STATUS_OPTIONS, true)) {
            $baseline = '';
        }

        $latest = trim((string) $request->query('latest', ''));
        if (! in_array($latest, self::STATUS_OPTIONS, true)) {
            $latest = '';
        }

        $standing = trim((string) $request->query('standing', ''));
        if (! in_array($standing, self::STANDINGS, true)) {
            $standing = '';
        }

        // The filter exists only for a reader allowed to see a flag; anybody
        // else's value off the wire is dropped rather than narrowing the list
        // by something the page will not show them.
        $attendance = trim((string) $request->query('attendance', ''));
        if (! in_array($attendance, self::ATTENDANCE_STANDINGS, true)
            || ! FeedingAttendanceFlag::visibleTo((string) $request->session()->get('active_role', ''))) {
            $attendance = '';
        }

        // A value off the query string that is not one of the two shows both,
        // rather than emptying the table of figures.
        $weighing = trim((string) $request->query('weighing', ''));
        if (! in_array($weighing, self::WEIGHINGS, true)) {
            $weighing = '';
        }

        return [
            'school_year' => $schoolYear,
            'grade' => $grade,
            'section' => $section,
            'sex' => $sex,
            'baseline' => $baseline,
            'latest' => $latest,
            'standing' => $standing,
            'attendance' => $attendance,
            'weighing' => $weighing,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function applyFilters(Collection $rows, array $filters): Collection
    {
        return $rows
            ->when($filters['sex'] !== '', fn (Collection $r) => $r->where('sex', $filters['sex']))
            ->when($filters['baseline'] !== '', fn (Collection $r) => $r->filter(
                fn (array $row): bool => $this->matchesStatus($row['baseline'], $filters['baseline'])
            ))
            ->when($filters['latest'] !== '', fn (Collection $r) => $r->filter(
                fn (array $row): bool => $this->matchesStatus($row['latest'], $filters['latest'])
            ))
            ->when($filters['standing'] !== '', fn (Collection $r) => $r->where('standing', $filters['standing']))
            ->when($filters['attendance'] !== '', fn (Collection $r) => $r->where('attendance', $filters['attendance']));
    }

    /** "not_measured" is a real answer, not the absence of a filter. */
    private function matchesStatus(string $status, string $wanted): bool
    {
        return $wanted === 'not_measured' ? $status === '' : $status === $wanted;
    }

    /**
     * @param  Collection<int, StudentHealthRecord>  $records
     * @return array{grades: list<string>, sections: list<string>}
     */
    private function filterOptions(Collection $records): array
    {
        $split = $records->map(
            fn (StudentHealthRecord $record): array => FeedingBeneficiarySummary::splitSection((string) $record->section)
        );

        return [
            'grades' => $split->pluck(0)->filter()->unique()->sort(SORT_NATURAL)->values()->all(),
            'sections' => $split->pluck(1)->filter()->unique()->sort(SORT_NATURAL)->values()->all(),
        ];
    }

    /**
     * The first value on this list that somebody actually recorded, as a
     * display string. Everything here is encrypted at rest and comes back as
     * text, so "0" is kept and only blanks are skipped.
     *
     * @param  list<mixed>  $candidates
     */
    private function firstFilled(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($this->filled($candidate)) {
                return trim((string) $candidate);
            }
        }

        return '';
    }

    private function filled(mixed $value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.');
    }

    private function mayRead(Request $request): bool
    {
        return in_array(
            strtolower(trim((string) $request->session()->get('active_role', ''))),
            self::READ_ROLES,
            true,
        );
    }

    /** Whether the signed-in reader may take the list as a file (Export list, Print list). */
    public static function offersDownload(Request $request): bool
    {
        return in_array(
            strtolower(trim((string) $request->session()->get('active_role', ''))),
            self::DOWNLOAD_ROLES,
            true,
        );
    }

    /**
     * A file of learners left the system: who took it (AuditTrail reads the
     * session), the school year, what it was narrowed to and how many learners.
     *
     * @param  array<string, mixed>  $data  build()
     */
    private function auditDownload(string $what, array $data, int $learners): void
    {
        $scope = $this->scopeLine($data['filters']);

        AuditTrail::record(
            'downloaded',
            'LearnerMasterlist',
            null,
            $what.', S.Y. '.$data['schoolYear'].' — '.($scope !== '' ? $scope : 'All grades and sections')
                .' ('.$learners.' '.($learners === 1 ? 'learner' : 'learners').')',
            ['school_year' => $data['schoolYear'], 'scope' => $scope !== '' ? $scope : 'All grades and sections', 'learners' => $learners],
        );
    }

    /** Which shell the page is drawn in — the reader's own, never the other's. */
    public static function isNurse(Request $request): bool
    {
        return strtolower(trim((string) $request->session()->get('active_role', ''))) === 'school_nurse';
    }
}
