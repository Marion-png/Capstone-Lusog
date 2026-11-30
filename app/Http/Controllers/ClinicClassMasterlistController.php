<?php

namespace App\Http\Controllers;

use App\Support\AdviserClassScope;
use App\Support\AuditTrail;
use App\Support\ClassMasterlistRoster;
use App\Support\ClassMasterlistTemplate;
use App\Support\ClassMasterlistWorkbook;
use App\Support\SchoolLetterhead;
use App\Support\SchoolYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A class's CLASS MASTERLIST, filled from the roster: shown as a sheet
 * (sheet()) on the clinic's Forms & Templates page and downloaded as a
 * workbook (download()), both from the one model.
 *
 * Who may download (set 2026-11-30, the panel's masterlist download):
 *  - the School Nurse: any class of their school, or every class at once
 *    (`?all=1`, one sheet per class), for any school year on record;
 *  - a class adviser: their own section only, this school year. Asking for
 *    another class is refused (403), never quietly answered with their own;
 *  - the Clinic Teacher reads the sheet on screen but downloads nothing;
 *  - nobody else.
 *
 * Scoped to the reader's own school; a class it does not hold is refused,
 * never guessed. Every download is written to the audit trail with the class,
 * the school year and how many learners it carried.
 */
class ClinicClassMasterlistController extends Controller
{
    /** Who sees a class's sheet on Forms & Templates. */
    public const VIEW_ROLES = ['school_nurse', 'clinic_teacher'];

    /** Who downloads the whole school's classes. */
    public const SCHOOL_DOWNLOAD_ROLES = ['school_nurse'];

    /** Every role that downloads anything here: the school's, or one's own section. */
    public const DOWNLOAD_ROLES = ['school_nurse', 'class_adviser'];

    /** The sheet for the chosen class, as HTML the page swaps into its panel. */
    public function sheet(Request $request): Response
    {
        if (! in_array($this->role($request), self::VIEW_ROLES, true)) {
            abort(403);
        }

        $class = $this->chosenClass($request);
        $schoolYear = SchoolYear::askedFor($request);
        $template = $this->template($request, $class, $schoolYear);

        if ($template === null) {
            abort(404);
        }

        $institutionId = $this->institutionId($request);
        $parts = explode(' / ', $class, 2);

        return response()->view('feedingcor-dashboard.partials.class-masterlist-sheet', [
            'rows' => ClassMasterlistTemplate::printRows($template),
            'widths' => $template['widths'],
            // Only a reader who may download is shown the button.
            'downloadUrl' => $this->mayDownloadSchool($request)
                ? route('dashboard.school-nurse.class-masterlist', ['class' => $class, 'school_year' => $schoolYear])
                : null,
            // The heading every form template on the page opens under.
            'letterhead' => SchoolLetterhead::for($institutionId, (string) $request->session()->get('active_school_name', '')),
            'seals' => SchoolLetterhead::seals($institutionId),
            'classLabel' => ClassMasterlistTemplate::classLabel($parts[0], $parts[1] ?? ''),
            'schoolYear' => $schoolYear,
        ]);
    }

    public function download(Request $request): BinaryFileResponse|RedirectResponse
    {
        if (! in_array($this->role($request), self::DOWNLOAD_ROLES, true)) {
            abort(403, 'Only the School Nurse and the class adviser can download a class masterlist.');
        }

        if (! ClassMasterlistWorkbook::available()) {
            return back()->with('error', 'The spreadsheet library is not installed, so the masterlist cannot be downloaded.');
        }

        // An adviser always reads this school year (SchoolYear::askedFor).
        $schoolYear = SchoolYear::askedFor($request);

        if (AdviserClassScope::limitsToOneClass($request)) {
            return $this->downloadOwnClass($request, $schoolYear);
        }

        if ($request->boolean('all')) {
            return $this->downloadEveryClass($request, $schoolYear);
        }

        $class = $this->chosenClass($request);
        $template = $this->template($request, $class, $schoolYear);

        if ($template === null) {
            return back()->with('error', 'Choose a class to download its masterlist.');
        }

        return $this->send($template, ClassMasterlistWorkbook::write($template), $template['file_name'], $class, $schoolYear);
    }

    /**
     * A class adviser's own section. `?class=` may name it (the link is the
     * same shape as the nurse's), but naming any other class is refused.
     */
    private function downloadOwnClass(Request $request, string $schoolYear): BinaryFileResponse|RedirectResponse
    {
        [$grade, $section] = AdviserClassScope::assignedClass($request);

        if ($grade === '' || $section === '') {
            abort(403, 'Your account has no assigned section.');
        }

        $own = null;
        foreach (ClassMasterlistRoster::classes($this->institutionId($request), $schoolYear) as $class) {
            if (strcasecmp($class, $grade.' / '.$section) === 0) {
                $own = $class;
            }
        }

        $asked = $this->chosenClass($request);
        if (($asked !== '' && strcasecmp($asked, $grade.' / '.$section) !== 0) || $request->boolean('all')) {
            abort(403, 'You can download only your own section\'s masterlist.');
        }

        $template = $own !== null ? $this->template($request, $own, $schoolYear) : null;

        if ($template === null) {
            return back()->with('error', 'Your section has no learners on file yet, so there is no masterlist to download.');
        }

        return $this->send($template, ClassMasterlistWorkbook::write($template), $template['file_name'], $own, $schoolYear);
    }

    /** Every class of the school, one sheet each. */
    private function downloadEveryClass(Request $request, string $schoolYear): BinaryFileResponse|RedirectResponse
    {
        $templates = ClassMasterlistRoster::templates(
            $this->institutionId($request),
            (string) $request->session()->get('active_school_name', ''),
            $schoolYear,
        );

        if ($templates === []) {
            return back()->with('error', 'No classes are on file for S.Y. '.$schoolYear.', so there is no masterlist to download.');
        }

        $learners = array_sum(array_column($templates, 'learners'));
        $fileName = 'CLASS-MASTERLIST-ALL-SECTIONS-'.$schoolYear.'.xlsx';

        return $this->send(['learners' => $learners], ClassMasterlistWorkbook::writeAll($templates), $fileName, 'All sections ('.count($templates).' classes)', $schoolYear);
    }

    /** @param  array{learners?: int}  $template */
    private function send(array $template, string $path, string $fileName, string $class, string $schoolYear): BinaryFileResponse
    {
        $learners = (int) ($template['learners'] ?? 0);

        AuditTrail::record(
            'downloaded',
            'ClassMasterlist',
            null,
            'Downloaded the class masterlist of '.$class.', S.Y. '.$schoolYear.' ('.$learners.' '.($learners === 1 ? 'learner' : 'learners').')',
            ['class' => $class, 'school_year' => $schoolYear, 'learners' => $learners, 'file' => $fileName],
        );

        return response()
            ->download($path, $fileName, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend();
    }

    private function mayDownloadSchool(Request $request): bool
    {
        return in_array($this->role($request), self::SCHOOL_DOWNLOAD_ROLES, true);
    }

    private function role(Request $request): string
    {
        return (string) $request->session()->get('active_role', '');
    }

    private function institutionId(Request $request): ?int
    {
        $institutionId = $request->session()->get('active_institution_id');

        return $institutionId ? (int) $institutionId : null;
    }

    private function chosenClass(Request $request): string
    {
        return trim((string) $request->query('class', ''));
    }

    /** @return array{rows: list<array{cells: list<string>, register: string}>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, widths: list<int>, file_name: string, learners: int}|null */
    private function template(Request $request, string $class, string $schoolYear): ?array
    {
        return ClassMasterlistRoster::template(
            $this->institutionId($request),
            (string) $request->session()->get('active_school_name', ''),
            $class,
            $schoolYear,
        );
    }
}
