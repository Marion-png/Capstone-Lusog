<?php

use App\Http\Controllers\AdviserController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ClinicClassMasterlistController;
use App\Http\Controllers\ClinicNoteController;
use App\Http\Controllers\ConditionController;
use App\Http\Controllers\ConsentFormScanController;
use App\Http\Controllers\ConsultationController;
use App\Http\Controllers\ConsultationPhotoController;
use App\Http\Controllers\DataVisualizationController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FeedingAtRiskController;
use App\Http\Controllers\FeedingAttendanceController;
use App\Http\Controllers\FeedingCoordinatorController;
use App\Http\Controllers\FeedingEnrollmentController;
use App\Http\Controllers\FeedingMasterlistExportController;
use App\Http\Controllers\FeedingProgramController;
use App\Http\Controllers\HealthAssessmentController;
use App\Http\Controllers\HealthConsentFormController;
use App\Http\Controllers\MedicalCertificateController;
use App\Http\Controllers\MedicineInventoryController;
use App\Http\Controllers\MlatExportController;
use App\Http\Controllers\NurseController;
use App\Http\Controllers\ParentalConsentFormController;
use App\Http\Controllers\SchoolCalendarController;
use App\Http\Controllers\SchoolHeadConsentController;
use App\Http\Controllers\SchoolHeadController;
use App\Http\Controllers\SchoolHeadHealthController;
use App\Http\Controllers\SchoolHeadInventoryController;
use App\Http\Controllers\SchoolHeadMasterlistController;
use App\Http\Controllers\SchoolHeadProgramController;
use App\Http\Controllers\SchoolHeadReportsController;
use App\Http\Controllers\SchoolYearTransitionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StudentAllergyController;
use App\Http\Controllers\StudentHealthRecordController;
use App\Http\Controllers\StudentIncidentReportController;
use App\Http\Controllers\StudentMedicalDocumentController;
use App\Http\Controllers\StudentPhotoController;
use App\Http\Controllers\StudentVitalSignsController;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Institution;
use App\Models\InstitutionSection;
use App\Models\Medicine;
use App\Models\MedicineDispense;
use App\Models\StudentHealthRecord;
use App\Support\AccountName;
use App\Support\AccountPassword;
use App\Support\AccountSettings;
use App\Support\AdminScope;
use App\Support\AuditTrail;
use App\Support\ClinicDashboard;
use App\Support\ConsultationMedicines;
use App\Support\FeedingAtRiskRule;
use App\Support\FeedingAttendanceFlag;
use App\Support\FeedingProgramCycle;
use App\Support\LoginThrottle;
use App\Support\SchemaCache;
use App\Support\SchoolLetterhead;
use App\Support\SchoolPulse;
use App\Support\SchoolYear;
use App\Support\SchoolYearTransition;
use App\Support\StudentRosterSync;
use App\Support\TermsOfService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

Route::get('/', function () {
    return view('auth.login', ['demoAccounts' => []]);
});

Route::get('/login', function () {
    return view('auth.login', ['demoAccounts' => []]);
})->name('login');

Route::get('/admin-login', function () {
    return view('auth.admin-login');
})->name('admin.login');

// SIGLA's Terms of Service. Public: a person reads it before they request an
// account, and the sign-in page links to it.
Route::get('/terms', function () {
    return view('auth.terms');
})->name('terms');

// The signed-in school's seal, for its reports. The seals live outside public/
// so that one school's seal is never served to another school's account.
Route::get('/school-seal/{seal}', fn (Request $request, string $seal) => SchoolLetterhead::schoolSealResponse($request, $seal))
    ->where('seal', '[a-z0-9-]+\.png')
    ->name('school-seal');

Route::get('/account-request', function () {
    $institutions = collect();

    if (Schema::hasTable('institutions')) {
        if (! Institution::active()->exists()) {
            Institution::seedDefaults();
        }

        // Only the registration schools are offered. The POST below re-checks
        // the choice: the dropdown is a convenience, never the constraint.
        $institutions = Institution::registrationSchools()->values();
    }

    return view('auth.account-request', ['institutions' => $institutions]);
})->name('account.request');

Route::post('/account-request', function (Request $request) {
    $scopedRoles = AccountSettings::SCHOOL_ROLES;

    $validated = $request->validate([
        // A person's name: letters, spaces, hyphens, apostrophes and the dots
        // in "Jr." or an initial. Digits and symbols are junk data here.
        'name' => ['required', 'string', 'min:2', 'max:100', 'regex:/^[\pL\pM][\pL\pM\s\'\-\.]*$/u'],
        // Usernames are compared lowercased and trimmed throughout (see the
        // duplicate check below), so the stored form is constrained to what
        // that comparison can round-trip.
        'username' => ['required', 'string', 'min:4', 'max:32', 'regex:/^[a-z0-9][a-z0-9._]*$/'],
        // At least one letter and one digit, so "password" and "12345678" are
        // both refused.
        'password' => ['required', 'string', 'min:8', 'max:72', 'confirmed', 'regex:/^(?=.*[\pL])(?=.*\d).+$/u'],
        'role' => ['required', Rule::in(AccountSettings::SCHOOL_ROLES)],
        'institution_id' => ['nullable', 'integer', 'exists:institutions,id'],
        'assigned_grade_level' => ['required_if:role,class_adviser', 'nullable', 'string', 'max:50'],
        'assigned_section' => ['required_if:role,class_adviser', 'nullable', 'string', 'max:100'],
        // Nobody is given an account without agreeing to the Terms of Service.
        'terms' => ['accepted'],
    ], [
        'terms.accepted' => 'You must agree to the Terms of Service to request an account.',
        'name.regex' => 'Enter your name using letters, spaces, hyphens or apostrophes only.',
        'username.regex' => 'Use lowercase letters, numbers, dots and underscores only, starting with a letter or number.',
        'password.regex' => 'Passwords must contain at least one letter and one number.',
    ]);

    $role = $validated['role'];

    // Scoped roles must select a school
    if (in_array($role, $scopedRoles, true) && empty($validated['institution_id'])) {
        return back()
            ->withErrors(['institution_id' => 'Please select your school.'])
            ->withInput();
    }

    // The registration schools, enforced on the server. An institution id off
    // the wire decides nothing: anyone can post another one, and every other
    // row in `institutions` is catalogue data that no account may be
    // registered against.
    if (! empty($validated['institution_id'])) {
        $allowed = Institution::registrationSchools()
            ->contains(fn (Institution $school): bool => (int) $school->id === (int) $validated['institution_id']);

        if (! $allowed) {
            return back()
                ->withErrors(['institution_id' => 'Accounts may only be registered for '.implode(' or ', Institution::REGISTRATION_SCHOOLS).'.'])
                ->withInput();
        }
    }

    $username = strtolower(trim($validated['username']));

    // Usernames are unique per school: the same teacher may register a
    // separate account for each school they work in.
    $requestedInstitutionId = in_array($role, $scopedRoles, true) ? ((int) $validated['institution_id']) : null;

    // An adviser is scoped to one grade and one section, so those two strings
    // decide which learners they may enter and read for the rest of the year.
    // Where the school has published its sections, the answer must be one of
    // them — a typo would hand the adviser a class that does not exist and an
    // empty roster they cannot explain. A school with no catalogue is accepted
    // as typed: not every school has published its list, and refusing them a
    // registration would be worse than accepting a typed answer.
    if ($role === 'class_adviser' && InstitutionSection::hasCatalog($requestedInstitutionId)) {
        $gradeLevel = (string) ($validated['assigned_grade_level'] ?? '');
        $section = (string) ($validated['assigned_section'] ?? '');

        $canonical = InstitutionSection::canonical($requestedInstitutionId, $gradeLevel, $section);

        if ($canonical === null) {
            return back()
                ->withErrors(['assigned_section' => 'Select a grade level and section your school runs.'])
                ->withInput();
        }

        // Store the catalogue's own spelling, so every adviser at this school
        // is scoped by the same string the roster filters compare against.
        [$validated['assigned_grade_level'], $validated['assigned_section']] = $canonical;
    }

    // A new account never starts on a closed school year.
    if ($role === 'class_adviser' && ($closed = SchoolYearTransition::assignmentRefusal(
        $requestedInstitutionId,
        $validated['assigned_grade_level'] ?? null,
        $validated['assigned_section'] ?? null,
    ))) {
        return back()
            ->withErrors(['assigned_section' => $closed])
            ->withInput();
    }

    $alreadyPending = Schema::hasTable('account_requests') && DB::table('account_requests')
        ->whereRaw('LOWER(TRIM(username)) = ?', [$username])
        ->where('institution_id', $requestedInstitutionId)
        ->where('status', 'pending')
        ->exists();

    $alreadyApproved = Schema::hasTable('accounts') && DB::table('accounts')
        ->whereRaw('LOWER(TRIM(username)) = ?', [$username])
        ->where('institution_id', $requestedInstitutionId)
        ->exists();

    if ($alreadyPending || $alreadyApproved) {
        return back()
            ->withErrors(['username' => 'A request or account with this username already exists for the selected school.'])
            ->withInput();
    }

    $institutionId = $requestedInstitutionId;
    $institution = $institutionId ? Institution::find($institutionId) : null;

    // The agreement is kept in the append-only audit trail, with the version
    // agreed to, so it can be shown later who agreed to what and when.
    // Filed under the school it is for, whoever's session this browser holds.
    AuditTrail::recordForSchool($institutionId, 'created', 'AccountRequest', null, "Account request submitted for username '{$username}' ({$role}); agreed to the Terms of Service v".TermsOfService::VERSION.' (effective '.TermsOfService::EFFECTIVE.')');

    DB::table('account_requests')->insert([
        'id' => (string) str()->uuid(),
        'name' => AccountName::seal($validated['name']),
        'username' => $validated['username'],
        'password_hash' => Hash::make((string) $validated['password']),
        'role' => $role,
        'institution_id' => $institutionId,
        'school_name' => $institution?->name,
        'assigned_grade_level' => $role === 'class_adviser' ? ($validated['assigned_grade_level'] ?? null) : null,
        'assigned_section' => $role === 'class_adviser' ? ($validated['assigned_section'] ?? null) : null,
        'status' => 'pending',
        'decided_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return redirect()
        ->route('account.request')
        ->with('success', 'Account request submitted. Please wait for an admin to approve it.');
})->middleware('throttle:10,10')->name('account.request.submit');

// Prototype flow: Class Adviser -> School Nurse (Session-based, no database)
Route::get('/adviser/create', [AdviserController::class, 'create'])
    ->name('adviser.create');

Route::post('/adviser/store', [AdviserController::class, 'store'])
    ->name('adviser.store');

// Enrol a class from its masterlist — the workbook, or a photograph of the
// paper one, read by Gemini vision. One endpoint for both: import() decides
// which reader runs from the file itself, and every row goes through the same
// validation and the same write as the form above.
Route::post('/adviser/import', [AdviserController::class, 'import'])
    ->name('adviser.import');

Route::get('/adviser/import/template', [AdviserController::class, 'importTemplate'])
    ->name('adviser.import.template');

// The school-year handover (SIGLA School Year Transition spec). An upload is
// a preview until the adviser confirms it: every LRN is matched against the
// learners the school already holds and nothing is written before Confirm.
// Add to my section takes one LRN through the same checks.
Route::post('/adviser/import/confirm', [AdviserController::class, 'confirmImport'])
    ->name('adviser.import.confirm');

Route::post('/adviser/import/cancel', [AdviserController::class, 'cancelImport'])
    ->name('adviser.import.cancel');

Route::post('/adviser/add-to-section', [AdviserController::class, 'addToSection'])
    ->name('adviser.add-to-section');

Route::get('/adviser/success', [AdviserController::class, 'success'])
    ->name('adviser.success');

Route::get('/nurse', [NurseController::class, 'index'])
    ->name('nurse.index');

Route::get('/nurse/{index}/examine', [NurseController::class, 'examine'])
    ->whereNumber('index')
    ->name('nurse.examine');

Route::post('/nurse/{index}/examine', [NurseController::class, 'saveExamination'])
    ->whereNumber('index')
    ->name('nurse.examine.save');

Route::get('/dashboard/school-nurse', function (Request $request) {
    $role = (string) $request->session()->get('active_role', '');
    if (! in_array($role, ['school_nurse', 'clinic_staff', 'clinic_teacher', 'system_admin'], true)) {
        $redirectByRole = [
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
            'system_admin' => 'dashboard.system-admin',
            'school_admin' => 'dashboard.system-admin',
        ];

        return redirect()->route($redirectByRole[$role] ?? 'login');
    }

    $institutionId = $request->session()->get('active_institution_id');

    // Four cards, this month's conditions, the stock monitor and the recent
    // visits — one reading, shared with the Clinic Teacher's dashboard, which
    // is this same screen in that role's rail.
    return view('dashboard.school-nurse', ClinicDashboard::read($institutionId ? (int) $institutionId : null, (string) $request->session()->get('active_role', '')));
})->name('dashboard.school-nurse');

Route::get('/dashboard/student-health-records', function () {
    $role = (string) session('active_role', '');
    if (! in_array($role, ['school_nurse', 'clinic_staff', 'clinic_teacher', 'system_admin'], true)) {
        $redirectByRole = [
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
            'system_admin' => 'dashboard.system-admin',
            'school_admin' => 'dashboard.system-admin',
        ];

        return redirect()->route($redirectByRole[$role] ?? 'login');
    }

    // The view reads the session roster at the top of its body, before the
    // learner-search partial (which also syncs) is reached — so without this
    // a fresh session painted an empty table on its first load.
    StudentRosterSync::syncToSession(request());

    // School years are kept apart: the page opens on the current year (the
    // session roster, where the clinic works) and the School Year filter opens
    // an earlier one, read from that year's own rows and read only.
    $institutionId = (int) session('active_institution_id');
    $onRecord = $institutionId && SchemaCache::hasTable('student_health_records')
        ? StudentHealthRecord::query()->where('institution_id', $institutionId)->distinct()->pluck('school_year')
        : [];
    $schoolYears = SchoolYear::options($onRecord);
    $selectedYear = SchoolYear::pick(request()->query('school_year'), $schoolYears);
    $isCurrentYear = $selectedYear === SchoolYear::current();

    return view('dashboard.student-health-records', [
        'schoolYears' => $schoolYears,
        'selectedYear' => $selectedYear,
        'isCurrentYear' => $isCurrentYear,
        'yearRecords' => $isCurrentYear ? null : StudentRosterSync::rowsForYear($institutionId, $selectedYear),
    ]);
})->name('dashboard.student-health-records');

Route::get('/dashboard/school-nurse/deworming', function (Request $request) {
    $role = (string) $request->session()->get('active_role', '');
    if (! in_array($role, ['school_nurse', 'clinic_staff', 'clinic_teacher', 'system_admin'], true)) {
        $redirectByRole = [
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
            'system_admin' => 'dashboard.system-admin',
            'school_admin' => 'dashboard.system-admin',
        ];

        return redirect()->route($redirectByRole[$role] ?? 'login');
    }

    $institutionId = $request->session()->get('active_institution_id');

    if (Schema::hasTable('deworming_requests')) {
        $q = DB::table('deworming_requests');
        if ($institutionId) {
            $q->where('institution_id', $institutionId);
        }
        $requests = $q->orderByDesc('submitted_at')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->values();
    } else {
        $requests = collect($request->session()->get('deworming_requests', []))
            ->sortByDesc('submitted_at')
            ->values();
    }

    return view('dashboard.school-nurse-deworming', [
        'dewormingRequests' => $requests,
    ]);
})->name('dashboard.school-nurse.deworming');

Route::post('/dashboard/school-nurse/deworming/{requestId}/{decision}', function (Request $request, string $requestId, string $decision) {
    $activeRole = strtolower(trim((string) $request->session()->get('active_role', '')));
    $allowedReviewerRoles = ['school_nurse', 'school nurse', 'clinic_staff', 'clinic staff', 'nurse'];

    if (! in_array($activeRole, $allowedReviewerRoles, true)) {
        return redirect()->route('dashboard.school-nurse')->with('error', 'Only School Nurse can review deworming requests.');
    }

    if (Schema::hasTable('deworming_requests')) {
        $institutionId = $request->session()->get('active_institution_id');

        $exists = DB::table('deworming_requests')
            ->where('id', $requestId)
            ->when($institutionId, fn ($q, $id) => $q->where('institution_id', $id))
            ->exists();

        if (! $exists) {
            return back()->with('error', 'Deworming request not found.');
        }

        DB::table('deworming_requests')
            ->where('id', $requestId)
            ->when($institutionId, fn ($q, $id) => $q->where('institution_id', $id))
            ->update([
                'status' => 'approved',
                'reviewed_at' => now(),
                'reviewed_by' => (string) $request->session()->get('active_name', 'School Nurse'),
                'released_date' => now()->toDateString(),
                'updated_at' => now(),
            ]);
    } else {
        $requests = collect($request->session()->get('deworming_requests', []));
        $index = $requests->search(fn (array $item): bool => (string) ($item['id'] ?? '') === $requestId);

        if ($index === false) {
            return back()->with('error', 'Deworming request not found.');
        }

        $requests[$index]['status'] = 'approved';
        $requests[$index]['reviewed_at'] = now()->toIso8601String();
        $requests[$index]['reviewed_by'] = (string) $request->session()->get('active_name', 'School Nurse');
        $requests[$index]['released_date'] = now()->toDateString();

        $request->session()->put('deworming_requests', $requests->values()->all());
    }

    return back()->with('success', 'Deworming request accepted successfully.');
})->whereIn('decision', ['accept'])->name('dashboard.school-nurse.deworming.decide');

Route::post('/dashboard/school-nurse/deworming/{requestId}/comment', function (Request $request, string $requestId) {
    $activeRole = strtolower(trim((string) $request->session()->get('active_role', '')));
    $allowedReviewerRoles = ['school_nurse', 'school nurse', 'clinic_staff', 'clinic staff', 'nurse'];

    if (! in_array($activeRole, $allowedReviewerRoles, true)) {
        return redirect()->route('dashboard.school-nurse')->with('error', 'Only School Nurse can add comments to deworming requests.');
    }

    $validated = $request->validate([
        'nurse_comment' => ['required', 'string', 'max:500'],
    ]);

    if (Schema::hasTable('deworming_requests')) {
        $institutionId = $request->session()->get('active_institution_id');

        $exists = DB::table('deworming_requests')
            ->where('id', $requestId)
            ->when($institutionId, fn ($q, $id) => $q->where('institution_id', $id))
            ->exists();

        if (! $exists) {
            return back()->with('error', 'Deworming request not found.');
        }

        DB::table('deworming_requests')
            ->where('id', $requestId)
            ->when($institutionId, fn ($q, $id) => $q->where('institution_id', $id))
            ->update([
                'status' => 'commented',
                'nurse_comment' => trim((string) $validated['nurse_comment']),
                'commented_at' => now(),
                'reviewed_by' => (string) $request->session()->get('active_name', 'School Nurse'),
                'released_date' => null,
                'updated_at' => now(),
            ]);
    } else {
        $requests = collect($request->session()->get('deworming_requests', []));
        $index = $requests->search(fn (array $item): bool => (string) ($item['id'] ?? '') === $requestId);

        if ($index === false) {
            return back()->with('error', 'Deworming request not found.');
        }

        $requests[$index]['status'] = 'commented';
        $requests[$index]['nurse_comment'] = trim((string) $validated['nurse_comment']);
        $requests[$index]['commented_at'] = now()->toIso8601String();
        $requests[$index]['reviewed_by'] = (string) $request->session()->get('active_name', 'School Nurse');
        $requests[$index]['released_date'] = null;

        $request->session()->put('deworming_requests', $requests->values()->all());
    }

    return back()->with('success', 'Comment added to deworming request.');
})->name('dashboard.school-nurse.deworming.comment');

Route::get('/dashboard/consultation-log', [ConsultationController::class, 'index'])
    ->name('dashboard.consultation-log');

Route::get('/dashboard/consultation-log/new', [ConsultationController::class, 'create'])
    ->name('consultations.create');

Route::post('/dashboard/consultation-log', [ConsultationController::class, 'store'])
    ->name('consultations.store');

Route::post('/dashboard/consultation-log/{consultation}', [ConsultationController::class, 'update'])
    ->whereNumber('consultation')
    ->name('consultations.update');

// API: list active institutions for registration dropdown
// The account-request form's school list is this endpoint's only consumer, and
// registration is limited to Institution::REGISTRATION_SCHOOLS — so it returns
// those rather than the whole catalogue. Widening it here would silently reopen
// the form: the page overwrites its server-rendered dropdown with this list.
Route::get('/api/institutions', function () {
    if (! Schema::hasTable('institutions')) {
        return response()->json([]);
    }

    if (! Institution::active()->exists()) {
        Institution::seedDefaults();
    }

    return Institution::registrationSchools()
        ->map(fn (Institution $school) => ['id' => $school->id, 'name' => $school->name])
        ->values();
})->name('api.institutions.index');

// API: the sections one school runs, grouped by grade level, for the cascading
// grade/section dropdowns on the account-request form. School structure, not
// personal information — no session is needed to read it. A section whose
// school year is already closed is left out: a new account never starts on a
// closed year (the submit route refuses one too).
Route::get('/api/institutions/{institutionId}/sections', function (string $institutionId) {
    return response()->json([
        'grades' => (object) SchoolYearTransition::openCatalog(
            InstitutionSection::catalogFor((int) $institutionId),
            (int) $institutionId,
        ),
    ]);
})->whereNumber('institutionId')->name('api.institutions.sections');

// API routes for condition search and creation
Route::get('/api/conditions', [ConditionController::class, 'index'])
    ->name('api.conditions.index');

Route::post('/api/conditions', [ConditionController::class, 'store'])
    ->name('api.conditions.store');

// Every chart is read live from the school's records (ClinicVisualization).
// The page polls the shared `workspace.pulse` stamp and, only when it moves
// or a filter changes, re-reads the panels from `.data` and swaps them in.
Route::get('/dashboard/data-visualization', [DataVisualizationController::class, 'index'])
    ->name('dashboard.data-visualization');

Route::get('/dashboard/data-visualization/data', [DataVisualizationController::class, 'data'])
    ->name('dashboard.data-visualization.data');

Route::get('/dashboard/medicine-inventory', [MedicineInventoryController::class, 'index'])
    ->name('dashboard.medicine-inventory');

Route::get('/dashboard/medicine-inventory/new', [MedicineInventoryController::class, 'create'])
    ->name('medicine-inventory.create');

Route::post('/dashboard/medicine-inventory', [MedicineInventoryController::class, 'store'])
    ->name('medicine-inventory.store');

// A delivery. The logbook's "in" column: the receipt row and the stock
// increment are written in one transaction, the mirror of a dispense
// (MedicineInventoryController::receive).
Route::post('/dashboard/medicine-inventory/{medicine}/receive', [MedicineInventoryController::class, 'receive'])
    ->whereNumber('medicine')
    ->name('medicine-inventory.receive');

// Expired stock off the shelf. Dispensing never draws an expired lot, so a lot
// past its date stays counted until a stock writer removes it here — one
// transaction, the medicine row locked, every lot it touches audited
// (MedicineInventoryController::disposeExpired).
// The generic name an item is looked up by in RxNorm, and the candidate the
// nurse chose (App\Support\RxNormService). Stock writers only.
Route::post('/dashboard/medicine-inventory/{medicine}/rxnorm', [MedicineInventoryController::class, 'rxnorm'])
    ->whereNumber('medicine')
    ->name('medicine-inventory.rxnorm');

Route::post('/dashboard/medicine-inventory/{medicine}/dispose-expired', [MedicineInventoryController::class, 'disposeExpired'])
    ->whereNumber('medicine')
    ->name('medicine-inventory.dispose-expired');

// The Dispensing Log page was retired. A dispense is recorded where it
// actually happens — in the consultation dialog, which locks the medicine
// row, refuses to go below stock, writes the `medicine_dispenses` row and
// decrements the stock in one transaction (ConsultationController::store).
// A second form for the same write was a second way for the two to disagree
// about what the school had left. The record itself is untouched: the table,
// the model and every row stay, and the Medicine Inventory forecast still
// reads them through App\Support\MedicineUsage.

Route::get('/dashboard/clinic-staff', function (Request $request) {
    $role = (string) $request->session()->get('active_role', '');
    if (! in_array($role, ['clinic_staff', 'school_nurse', 'system_admin'], true)) {
        $redirectByRole = [
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
        ];

        return redirect()->route($redirectByRole[$role] ?? 'login');
    }

    $institutionId = session('active_institution_id');
    $atRiskStudents = collect();
    // The flag is the Feeding Coordinator's and the School Nurse's alone, so
    // Clinic Staff on this page are never handed it.
    $showFlags = FeedingAttendanceFlag::visibleTo($role);

    if ($showFlags && Schema::hasTable('student_health_records')) {
        $q = StudentHealthRecord::query()->where('is_at_risk', true);
        if ($institutionId) {
            $q->where('institution_id', $institutionId);
        }
        // student_name is encrypted at rest, so the tiebreak sort happens in PHP.
        $atRiskStudents = $q
            ->forCurrentSchoolYear()
            ->orderByDesc('attendance_sessions_count')
            ->get()
            ->sortBy([
                ['attendance_sessions_count', 'desc'],
                ['student_name', 'asc'],
            ])
            ->take(8)
            ->values();
    }

    // These four figures used to be hardcoded demo numbers. They are now
    // read from the same tables the nurse's pages use, so the workspace
    // reflects the school it is scoped to.
    $consultations = Schema::hasTable('consultations')
        ? Consultation::query()
            ->when($institutionId, fn ($q) => $q->where('institution_id', $institutionId))
            ->orderByDesc('consulted_at')
            // Two visits logged in the same minute read newest first, as the
            // consultation log and the nurse's dashboard order them.
            ->orderByDesc('id')
            ->limit(50)
            ->get()
        : collect();

    $dispensedToday = Schema::hasTable('medicine_dispenses')
        ? (int) MedicineDispense::query()
            ->when($institutionId, fn ($q) => $q->where('institution_id', $institutionId))
            ->whereDate('dispensed_at', now()->toDateString())
            ->sum('quantity')
        : 0;

    $medicines = Schema::hasTable('medicines')
        ? Medicine::query()
            ->when($institutionId, fn ($q) => $q->where('institution_id', $institutionId))
            ->orderBy('name')
            ->limit(6)
            ->get()
        : collect();

    // "Pending endorsements" = adviser cards the nurse has not examined yet,
    // the same count the nurse rail badges.
    $pendingEndorsements = collect(session('school_health_card_records', []))
        ->filter(fn ($row) => empty($row['examination']))
        ->count();

    return view('dashboard.clinic-staff', [
        'atRiskStudents' => $atRiskStudents,
        'showFlags' => $showFlags,
        'consultations' => $consultations,
        // What was handed over at the visits the panel lists, read at once.
        'consultationMedicines' => ConsultationMedicines::forConsultations($consultations->take(6)),
        'medicines' => $medicines,
        'stats' => [
            'walk_ins_today' => $consultations->filter(fn ($c) => $c->consulted_at?->isToday() ?? false)->count(),
            'encoded_total' => $consultations->count(),
            'dispensed_today' => $dispensedToday,
            'pending_endorsements' => $pendingEndorsements,
        ],
    ]);
})->name('dashboard.clinic-staff');

Route::get('/dashboard/class-adviser', [StudentHealthRecordController::class, 'classAdviserDashboard'])
    ->name('dashboard.class-adviser');

Route::get('/dashboard/class-adviser/students/{lrn}', [StudentHealthRecordController::class, 'studentProfile'])
    ->name('dashboard.class-adviser.student-profile');

Route::get('/dashboard/class-adviser/feeding-status', [StudentHealthRecordController::class, 'feedingStatus'])
    ->name('dashboard.class-adviser.feeding-status');

// Close school year: one end-of-year status per learner, one transaction, and
// the section is read-only afterwards. A status can be corrected until the
// learner is placed in a new section.
Route::get('/dashboard/class-adviser/close-year', [SchoolYearTransitionController::class, 'closeYearForm'])
    ->name('dashboard.class-adviser.close-year');

// The adviser's own section's CLASS MASTERLIST, filled from the roster. Any
// other class is refused (ClinicClassMasterlistController::downloadOwnClass).
Route::get('/dashboard/class-adviser/class-masterlist/download', [ClinicClassMasterlistController::class, 'download'])
    ->name('dashboard.class-adviser.class-masterlist');

Route::post('/dashboard/class-adviser/close-year', [SchoolYearTransitionController::class, 'closeYear'])
    ->name('class-adviser.close-year.store');

Route::post('/dashboard/class-adviser/close-year/{record}/correct', [SchoolYearTransitionController::class, 'correctStatus'])
    ->name('class-adviser.close-year.correct');

// Mark as left school (mid-year), the adviser's Archived tab, and Restore.
Route::post('/dashboard/class-adviser/students/{lrn}/left', [SchoolYearTransitionController::class, 'markLeft'])
    ->name('class-adviser.student.left');

Route::get('/dashboard/class-adviser/archived', [SchoolYearTransitionController::class, 'archived'])
    ->name('dashboard.class-adviser.archived');

Route::post('/dashboard/class-adviser/archived/{lrn}/restore', [AdviserController::class, 'restoreArchived'])
    ->name('class-adviser.archived.restore');

Route::get('/dashboard/class-adviser/activity', [StudentHealthRecordController::class, 'activityFeed'])
    ->name('dashboard.class-adviser.activity');

Route::get('/dashboard/class-adviser/activity/pulse', [StudentHealthRecordController::class, 'activityPulse'])
    ->name('dashboard.class-adviser.activity.pulse');

Route::get('/dashboard/school-head', [SchoolHeadController::class, 'index'])
    ->name('dashboard.school-head');

// The head's tabs. Everything here is a GET but the report decision: this role
// reads and decides while other roles write, and RestrictSchoolHeadWrites
// enforces that over every other endpoint in the app.
Route::get('/dashboard/school-head/program', [SchoolHeadProgramController::class, 'index'])
    ->name('dashboard.school-head.program');

// Clinic activity, aggregated. The clinical narrative stays with the nurse.
Route::get('/dashboard/school-head/health', [SchoolHeadHealthController::class, 'index'])
    ->name('dashboard.school-head.health');

// Whether the school holds the health-services consent it must hold.
Route::get('/dashboard/school-head/consent', [SchoolHeadConsentController::class, 'index'])
    ->name('dashboard.school-head.consent');

Route::get('/dashboard/school-head/consent/export', [SchoolHeadConsentController::class, 'export'])
    ->name('dashboard.school-head.consent.export');

// Stock levels only — receiving and dispensing belong to the clinic.
Route::get('/dashboard/school-head/inventory', [SchoolHeadInventoryController::class, 'index'])
    ->name('dashboard.school-head.inventory');

Route::get('/dashboard/school-head/inventory/export', [SchoolHeadInventoryController::class, 'export'])
    ->name('dashboard.school-head.inventory.export');

Route::get('/dashboard/school-head/reports', [SchoolHeadReportsController::class, 'index'])
    ->name('dashboard.school-head.reports');

// The report key travels as a parameter, never as a path segment: a monthly
// key is "monthly:2026-08", and a colon in a URL path is an encoding hazard
// that route matching would have to be taught to survive.
Route::get('/dashboard/school-head/reports/export', [SchoolHeadReportsController::class, 'export'])
    ->name('dashboard.school-head.reports.export');

// The one write the School Head has: approving, returning or locking a report.
// Named in RestrictSchoolHeadWrites::ALLOWED_ROUTES — nothing else is.
// One report, opened as the DepEd form it will be exported as. A read, like
// everything else this role does — the head no longer records a decision on a
// report, so there is no POST here at all.
Route::get('/dashboard/school-head/reports/view', [SchoolHeadReportsController::class, 'show'])
    ->name('dashboard.school-head.reports.view');

Route::get('/dashboard/school-head/masterlist', [SchoolHeadMasterlistController::class, 'index'])
    ->name('dashboard.school-head.masterlist');

Route::get('/dashboard/school-head/masterlist/export', [SchoolHeadMasterlistController::class, 'export'])
    ->name('dashboard.school-head.masterlist.export');

// Print list: the same list written as the school's masterlist form, in the
// Feeding Coordinator's layout (MasterlistSheet). A GET because it is a read,
// and RestrictSchoolHeadWrites refuses the head every POST.
Route::get('/dashboard/school-head/masterlist/print', [SchoolHeadMasterlistController::class, 'printList'])
    ->name('dashboard.school-head.masterlist.print');

// The same list, under the nurse's own path. It is one controller and one
// reading — but the URL has to live under dashboard/school-nurse, because
// EnsureActiveSession seeds a prototype session for whichever role a URL
// belongs to, and a demo nurse on a /dashboard/school-head URL would be
// re-seeded as the head before the page ever rendered.
Route::get('/dashboard/school-nurse/nutritional-status', [SchoolHeadMasterlistController::class, 'index'])
    ->name('dashboard.school-nurse.nutritional-status');

Route::get('/dashboard/school-nurse/nutritional-status/export', [SchoolHeadMasterlistController::class, 'export'])
    ->name('dashboard.school-nurse.nutritional-status.export');

Route::get('/dashboard/school-nurse/nutritional-status/print', [SchoolHeadMasterlistController::class, 'printList'])
    ->name('dashboard.school-nurse.nutritional-status.print');

// Keeps the school head's dashboard current without a reload: the page polls
// the pulse (a stamp, no data) and only re-reads the metrics when it moves.
Route::get('/dashboard/school-head/metrics', [SchoolHeadController::class, 'metrics'])
    ->name('dashboard.school-head.metrics');

/*
 * The school's own change stamp, polled by every role.
 *
 * Nobody works alone: an adviser's submission has to reach the nurse's open
 * screen, the nurse's examination the head's. This answers one question —
 * "has anything in this school moved?" — as a hash of row counts and
 * last-touched times across App\Support\SchoolPulse::WATCHED_TABLES, in one
 * round trip, carrying no personal information at all. That is what makes it
 * safe to poll on a timer and exempt in AuditSensitiveAccess; a page pays for
 * the real re-read only when the stamp actually moves.
 *
 * Scoped to the session's own school, so a neighbouring school's write never
 * moves it. Open to every signed-in role, because every role reads something
 * another one writes — and it is a stamp, so there is nothing here to leak.
 */
Route::get('/dashboard/pulse', function (Request $request) {
    if (! $request->session()->has('active_role')) {
        return response()->json(['message' => 'Forbidden.'], 403);
    }

    $institutionId = $request->session()->get('active_institution_id');

    return response()->json([
        'stamp' => SchoolPulse::stamp($institutionId ? (int) $institutionId : null),
    ]);
})->name('workspace.pulse');

Route::get('/dashboard/school-head/metrics/pulse', [SchoolHeadController::class, 'pulse'])
    ->name('dashboard.school-head.metrics.pulse');

Route::get('/dashboard/feedingcor-dashboard', [FeedingCoordinatorController::class, 'dashboard'])
    ->name('dashboard.feedingcor-dashboard');

// Keeps the coordinator's status counts and today's attendance current without
// a reload: the page polls the pulse (a stamp, no data) and only re-reads the
// panels when it moves.
Route::get('/dashboard/feedingcor-dashboard/metrics', [FeedingCoordinatorController::class, 'metrics'])
    ->name('dashboard.feedingcor.metrics');

Route::get('/dashboard/feedingcor-dashboard/metrics/pulse', [FeedingCoordinatorController::class, 'pulse'])
    ->name('dashboard.feedingcor.metrics.pulse');

// Attendance: who was fed, on which day. Four views of one set of marks —
// the session sheet, the day-by-day history, the per-beneficiary standing and
// the month calendar — plus the school's own XLSX attendance template.
Route::get('/dashboard/feedingcor-attendance', [FeedingAttendanceController::class, 'index'])
    ->name('dashboard.feedingcor-attendance');

// Re-rendered panels for the tab's live refresh. Returns the same Blade
// partials the first paint used, so a live view cannot drift from a reloaded
// one. The unsaved sheet is deliberately not among them.
Route::get('/dashboard/feedingcor-attendance/metrics', [FeedingAttendanceController::class, 'metrics'])
    ->name('dashboard.feedingcor-attendance.metrics');

Route::get('/dashboard/feedingcor-attendance/export', [FeedingAttendanceController::class, 'export'])
    ->name('dashboard.feedingcor-attendance.export');

// For Follow-up Students: the attendance flow the capstone adviser set — a notice to
// verify the record at day 3 of unexcused absence in a row, the flag threshold
// at day 7, and a flag for follow-up only once the coordinator has confirmed
// the record. It never records a session of its own.
Route::get('/dashboard/feedingcor-at-risk', [FeedingAtRiskController::class, 'index'])
    ->name('dashboard.feedingcor-at-risk');

// The summary cards for the tab's live refresh — the same partial the first
// paint used. The list is deliberately not re-rendered: it holds the rows a
// coordinator has opened to read.
Route::get('/dashboard/feedingcor-at-risk/metrics', [FeedingAtRiskController::class, 'metrics'])
    ->name('dashboard.feedingcor-at-risk.metrics');

Route::get('/dashboard/feedingcor-at-risk/export', [FeedingAtRiskController::class, 'export'])
    ->name('dashboard.feedingcor-at-risk.export');

// The one thing on the tab a human enters: what was done about a learner who is
// not turning up. Scoped, audited, encrypted — and never an enrolment change.
Route::post('/dashboard/feedingcor-at-risk/follow-up', [FeedingAtRiskController::class, 'storeFollowUp'])
    ->name('feedingcor-at-risk.follow-up.store');

// The coordinator's word that a learner's attendance record is correct — at the
// notice (verified, flags nobody) or at the threshold (confirmed, flags the
// learner for follow-up). The stage is decided server-side; enrolment is never
// touched.
Route::post('/dashboard/feedingcor-at-risk/confirm', [FeedingAtRiskController::class, 'confirmAttendance'])
    ->name('feedingcor-at-risk.confirm');

Route::get('/dashboard/feedingcor-sbfp-forms', [FeedingCoordinatorController::class, 'sbfpForms'])
    ->name('dashboard.feedingcor-sbfp-forms');

// The page's roster, re-read when the coordinator's pulse moves, so a learner
// an adviser or the coordinator enrols reaches the open master lists without
// a reload.
Route::get('/dashboard/feedingcor-sbfp-forms/roster', [FeedingCoordinatorController::class, 'sbfpFormsRoster'])
    ->name('dashboard.feedingcor-sbfp-forms.roster');

// Download Excel: the form on screen as a workbook laid out as the form, and
// the narrative report as a PDF. POST because the signatories' names travel
// with it, and a name has no business in a URL. Each reader downloads under
// their own path, as they read the page.
Route::post('/dashboard/feedingcor-sbfp-forms/download', [FeedingCoordinatorController::class, 'downloadForm'])
    ->name('dashboard.feedingcor-sbfp-forms.download');

Route::post('/dashboard/feedingcor-sbfp-forms/narrative-pdf', [FeedingCoordinatorController::class, 'downloadNarrative'])
    ->name('dashboard.feedingcor-sbfp-forms.narrative-pdf');

Route::get('/dashboard/feedingcor-health-records', [StudentHealthRecordController::class, 'feedingHealthRecords'])
    ->name('dashboard.feedingcor-health-records');

// The Beneficiaries tab's headline cards, re-rendered when the coordinator's
// metrics stamp moves. Same partial and same summary as the first paint.
Route::get('/dashboard/feedingcor-health-records/cards', [FeedingCoordinatorController::class, 'beneficiaryCards'])
    ->name('dashboard.feedingcor-health-records.cards');

// The masterlist as the school's own DepEd form, in a real workbook. POST
// because the page sends the ordered ids of the rows on screen — the roster the
// coordinator filtered, searched and sorted — which is more than a URL should
// carry and is a read of learner data either way.
Route::post('/dashboard/feedingcor-health-records/masterlist', FeedingMasterlistExportController::class)
    ->name('dashboard.feedingcor-health-records.masterlist');
// The same form set for paper, loaded into a hidden frame by Print Masterlist.
// GET so a frame can load it; the ids travel as one comma-separated value.
Route::get('/dashboard/feedingcor-health-records/masterlist/print', [FeedingMasterlistExportController::class, 'print'])
    ->name('dashboard.feedingcor-health-records.masterlist.print');

Route::post('/dashboard/class-adviser/health-records/baseline', [StudentHealthRecordController::class, 'storeBaseline'])
    ->name('class-adviser.health-records.baseline.store');

Route::post('/dashboard/class-adviser/health-records/{record}/endline', [StudentHealthRecordController::class, 'storeEndline'])
    ->name('class-adviser.health-records.endline.store');

// Medical certificate upload (class_adviser only, own class enforced in controller)
Route::post('/adviser/medical-certificate', [MedicalCertificateController::class, 'store'])
    ->name('medical-certificate.store');

// Medical certificate download (clinic_staff only, enforced in controller)
Route::get('/medical-certificate/{id}/download', [MedicalCertificateController::class, 'download'])
    ->whereNumber('id')
    ->name('medical-certificate.download');

// API: fetch health conditions for a student by LRN (class_adviser or clinic_staff)
Route::get('/api/student-conditions', [MedicalCertificateController::class, 'getConditions'])
    ->name('api.student-conditions');

// Medical documents on a learner's student profile — upload, list, preview,
// download, delete. Shared by the class adviser, school nurse, and clinic
// staff (roles and own-school scope enforced in the controller), so the path
// is deliberately role-neutral: an /adviser/* URL would make the prototype
// session middleware switch a nurse's session over to class_adviser.
Route::get('/health-records/students/{lrn}/documents', [StudentMedicalDocumentController::class, 'index'])
    ->name('student-documents.index');
Route::post('/health-records/students/{lrn}/documents', [StudentMedicalDocumentController::class, 'store'])
    ->name('student-documents.store');
// No-PII change signal an open panel polls, so each desk sees what the others
// filed without a reload. Exempt from the audit trail in AuditSensitiveAccess.
Route::get('/health-records/students/{lrn}/documents/pulse', [StudentMedicalDocumentController::class, 'pulse'])
    ->name('student-documents.pulse');
Route::get('/health-records/student-documents/{id}/view', [StudentMedicalDocumentController::class, 'view'])
    ->whereNumber('id')->name('student-documents.view');
Route::get('/health-records/student-documents/{id}/download', [StudentMedicalDocumentController::class, 'download'])
    ->whereNumber('id')->name('student-documents.download');
Route::delete('/health-records/student-documents/{id}', [StudentMedicalDocumentController::class, 'destroy'])
    ->whereNumber('id')->name('student-documents.destroy');

// Incident reports on a learner's student profile (class_adviser only; the
// adviser's own class is enforced in the controller, not here). Under
// /health-records/* for the same reason as the documents routes above.
Route::get('/health-records/students/{lrn}/incidents', [StudentIncidentReportController::class, 'index'])
    ->name('student-incidents.index');
Route::post('/health-records/students/{lrn}/incidents', [StudentIncidentReportController::class, 'store'])
    ->name('student-incidents.store');
Route::post('/health-records/students/{lrn}/incidents/{id}', [StudentIncidentReportController::class, 'update'])
    ->whereNumber('id')->name('student-incidents.update');
Route::delete('/health-records/students/{lrn}/incidents/{id}', [StudentIncidentReportController::class, 'destroy'])
    ->whereNumber('id')->name('student-incidents.destroy');
// The AI grammar and terms check: writes nothing, and is throttled because
// every check spends the Gemini key's free daily allowance.
Route::post('/health-records/students/{lrn}/incidents/proofread', [StudentIncidentReportController::class, 'proofread'])
    ->middleware('throttle:12,1')->name('student-incidents.proofread');
// The school's Incident Report form, to print and sign: one filed report, or
// the form blank for an incident written up by hand.
Route::get('/health-records/students/{lrn}/incidents/{id}/print', [StudentIncidentReportController::class, 'printReport'])
    ->whereNumber('id')->name('student-incidents.print');
Route::get('/health-records/students/{lrn}/incidents/blank-form', [StudentIncidentReportController::class, 'printBlank'])
    ->name('student-incidents.blank');

// Vital signs (temperature, pulse, blood pressure). The school nurse is the
// only role that may write one — the class adviser measures height and weight
// and reads these. Enforced in the controller, not here.
// The Mandatory Learner's Health Assessment Tool as the clinic's own two-sheet
// workbook (App\Support\MlatWorkbook). Under /health-records for the same
// reason the documents routes are: EnsureActiveSession would switch a
// prototype nurse session to class_adviser on an /adviser/* URL.
Route::get('/health-records/students/{lrn}/mlat', [MlatExportController::class, 'download'])
    ->name('student-mlat.download');
// One sheet of the same form as a page to print — the model the workbook is
// written from, laid out for paper.
Route::get('/health-records/students/{lrn}/mlat/print', [MlatExportController::class, 'printSheet'])
    ->name('student-mlat.print');

Route::get('/health-records/students/{lrn}/vitals', [StudentVitalSignsController::class, 'show'])
    ->name('student-vitals.show');
Route::post('/health-records/students/{lrn}/vitals', [StudentVitalSignsController::class, 'store'])
    ->name('student-vitals.store');

// A learner's recorded allergies, read by the New Consultation dialog when
// the learner is chosen — every place an allergy is recorded, in one answer
// (App\Support\LearnerAllergies). Clinic desks only; audited as a read.
Route::get('/health-records/students/{lrn}/allergies', [StudentAllergyController::class, 'show'])
    ->name('student-allergies.show');

// The RxNorm allergy check for a medicine about to be dispensed
// (App\Support\AllergyCheck), read by the dialog before the save. Database
// only; the save runs the same check again.
Route::get('/health-records/allergy-check', [StudentAllergyController::class, 'check'])
    ->name('student-allergies.check');

// Photographs attached to a consultation — a cut, a rash, a swelling, so an
// injury can be seen rather than described. The clinic takes them and only
// the clinic sees them — never the class adviser. Enforced in the controller.
Route::get('/health-records/consultations/{consultation}/photos', [ConsultationPhotoController::class, 'index'])
    ->whereNumber('consultation')->name('consultation-photos.index');
Route::post('/health-records/consultations/{consultation}/photos', [ConsultationPhotoController::class, 'store'])
    ->whereNumber('consultation')->name('consultation-photos.store');
Route::get('/health-records/consultation-photos/{photo}', [ConsultationPhotoController::class, 'view'])
    ->whereNumber('photo')->name('consultation-photos.view');
Route::post('/health-records/consultation-photos/{photo}/caption', [ConsultationPhotoController::class, 'caption'])
    ->whereNumber('photo')->name('consultation-photos.caption');
Route::delete('/health-records/consultation-photos/{photo}', [ConsultationPhotoController::class, 'destroy'])
    ->whereNumber('photo')->name('consultation-photos.destroy');

// Reads a photographed, signed Sulat-Pahibalo and hands the class adviser a
// filled-in DRAFT of the consent form. It records nothing: a parent's consent
// authorises medical procedures on a child, so the adviser checks the draft
// against the paper and saves it through the normal write path. Needs
// GEMINI_API_KEY; without one the endpoint reports itself unavailable and
// the form is filled in by hand exactly as before.
Route::post('/health-records/consent-forms/scan', [ConsentFormScanController::class, 'scan'])
    ->name('consent-forms.scan');

// A learner's profile photograph. The class adviser sets it — they enrol the
// learner and know which face belongs to which name; the nurse and clinic
// staff see it, because putting a face to a name is the point of it when a
// child arrives at the clinic. Keyed by LRN so it survives grade promotion.
Route::get('/health-records/students/{lrn}/photo', [StudentPhotoController::class, 'show'])
    ->name('student-photo.show');
Route::get('/health-records/students/{lrn}/photo/status', [StudentPhotoController::class, 'status'])
    ->name('student-photo.status');
Route::post('/health-records/students/{lrn}/photo', [StudentPhotoController::class, 'store'])
    ->name('student-photo.store');
Route::delete('/health-records/students/{lrn}/photo', [StudentPhotoController::class, 'destroy'])
    ->name('student-photo.destroy');

// Parental consent form upload (class_adviser only, own class enforced in controller)
Route::post('/adviser/parental-consent', [ParentalConsentFormController::class, 'store'])
    ->name('parental-consent.store');

// Parental consent form download (school_nurse / clinic_staff only, enforced in controller)
Route::get('/parental-consent/{id}/download', [ParentalConsentFormController::class, 'download'])
    ->whereNumber('id')
    ->name('parental-consent.download');

// API: check deworming consent status for a student by LRN (class_adviser, clinic_staff, school_nurse)
Route::get('/api/student-consent-status', [ParentalConsentFormController::class, 'consentStatus'])
    ->name('api.student-consent-status');

// Health Services Consent Form (Sulat-Pahibalo) — adviser prepares/sends,
// parent signs via unique link, nurse gets read-only access when completed.
Route::get('/dashboard/class-adviser/consent-forms', [HealthConsentFormController::class, 'index'])
    ->name('consent-forms.index');
Route::post('/dashboard/class-adviser/consent-forms/open', [HealthConsentFormController::class, 'open'])
    ->name('consent-forms.open');
Route::get('/dashboard/class-adviser/consent-forms/{form}', [HealthConsentFormController::class, 'show'])
    ->whereNumber('form')->name('consent-forms.show');
Route::post('/dashboard/class-adviser/consent-forms/{form}/draft', [HealthConsentFormController::class, 'saveDraft'])
    ->whereNumber('form')->name('consent-forms.draft');
Route::post('/dashboard/class-adviser/consent-forms/{form}/send', [HealthConsentFormController::class, 'send'])
    ->whereNumber('form')->name('consent-forms.send');
Route::post('/dashboard/class-adviser/consent-forms/{form}/review', [HealthConsentFormController::class, 'review'])
    ->whereNumber('form')->name('consent-forms.review');
// A consent that came back on paper: scan it, check it, confirm it. The scan
// endpoint above fills the fields in; this is where a human saves them.
Route::get('/dashboard/class-adviser/consent-forms/{form}/paper', [HealthConsentFormController::class, 'paperForm'])
    ->whereNumber('form')->name('consent-forms.paper');
Route::post('/dashboard/class-adviser/consent-forms/{form}/paper', [HealthConsentFormController::class, 'recordPaperForm'])
    ->whereNumber('form')->name('consent-forms.paper.store');
// The photograph a paper consent was recorded from. Read by the adviser and by
// the clinic, so it lives under the shared consent-forms path rather than the
// adviser's: EnsureActiveSession re-seeds a demo nurse as the adviser on an
// adviser URL. The head reads it under their own path for the same reason.
Route::get('/dashboard/consent-forms/{form}/paper-image', [HealthConsentFormController::class, 'paperFormImage'])
    ->whereNumber('form')->name('consent-forms.paper.image');
Route::get('/dashboard/school-head/consent-forms/{form}/paper-image', [HealthConsentFormController::class, 'paperFormImage'])
    ->whereNumber('form')->name('consent-forms.head-paper-image');
Route::get('/dashboard/school-nurse/consent-forms', [HealthConsentFormController::class, 'nurseIndex'])
    ->name('consent-forms.nurse-index');
// One learner's consent for the clinic, keyed by record id so no LRN is ever
// in a URL — and it opens for a learner with no form at all.
Route::get('/dashboard/school-nurse/consent-forms/learner/{record}', [HealthConsentFormController::class, 'nurseLearner'])
    ->whereNumber('record')->name('consent-forms.nurse-learner');
Route::get('/dashboard/school-nurse/consent-forms/{form}', [HealthConsentFormController::class, 'nurseShow'])
    ->whereNumber('form')->name('consent-forms.nurse-show');
// The School Head reads one signed letter: a click with a reason behind it,
// audited like every other read of a parent's answer.
Route::get('/dashboard/school-head/consent-forms/{form}', [HealthConsentFormController::class, 'headShow'])
    ->whereNumber('form')->name('consent-forms.head-show');
Route::get('/dashboard/consent-forms/{form}/print', [HealthConsentFormController::class, 'print'])
    ->whereNumber('form')->name('consent-forms.print');
// Under the head's own path, for the reason consent-forms.head-paper-image is:
// a demo head on a shared URL is re-seeded as another role before the page runs.
Route::get('/dashboard/school-head/consent-forms/{form}/print', [HealthConsentFormController::class, 'headPrint'])
    ->whereNumber('form')->name('consent-forms.head-print');
Route::get('/consent/{token}', [HealthConsentFormController::class, 'parentShow'])
    ->name('consent-forms.parent');
Route::post('/consent/{token}', [HealthConsentFormController::class, 'parentSubmit'])
    ->middleware('throttle:20,10')->name('consent-forms.parent-submit');

// Health Assessment (MLHAT) — class_adviser submit, nurse/staff read
Route::get('/dashboard/class-adviser/health-assessments', [HealthAssessmentController::class, 'index'])
    ->name('health-assessments.index');
Route::get('/dashboard/class-adviser/health-assessments/{lrn}', [HealthAssessmentController::class, 'form'])
    ->name('health-assessments.form');
Route::get('/dashboard/school-nurse/health-assessments', [HealthAssessmentController::class, 'nurseIndex'])
    ->name('health-assessments.nurse-index');
Route::get('/dashboard/health-assessments/{assessment}', [HealthAssessmentController::class, 'show'])
    ->whereNumber('assessment')->name('health-assessments.show');
Route::post('/adviser/health-assessment', [HealthAssessmentController::class, 'store'])
    ->name('health-assessment.store');
Route::get('/api/student-health-assessment', [HealthAssessmentController::class, 'status'])
    ->name('api.student-health-assessment');
Route::get('/api/student-health-history', [StudentHealthRecordController::class, 'history'])
    ->name('api.student-health-history');

// Clinic Notes + the per-learner consultation log on the student profile.
Route::get('/api/student-clinic-notes', [ClinicNoteController::class, 'index'])
    ->name('api.student-clinic-notes');
Route::post('/api/student-clinic-notes', [ClinicNoteController::class, 'store'])
    ->name('api.student-clinic-notes.store');
Route::get('/api/student-consultations', [ClinicNoteController::class, 'consultations'])
    ->name('api.student-consultations');

// Dashboard announcements — post/remove restricted to Announcement::POSTER_ROLES (school_nurse for now)
Route::post('/announcements', [AnnouncementController::class, 'store'])
    ->name('announcements.store');
Route::post('/announcements/{announcement}/delete', [AnnouncementController::class, 'destroy'])
    ->whereNumber('announcement')
    ->name('announcements.destroy');
// Archiving takes a notice off the board without destroying it; restoring
// puts it back. Both named, like every write route — an unnamed POST matches
// nothing on RestrictSchoolHeadWrites' allow list.
Route::post('/announcements/{announcement}/archive', [AnnouncementController::class, 'archive'])
    ->whereNumber('announcement')
    ->name('announcements.archive');
Route::post('/announcements/{announcement}/restore', [AnnouncementController::class, 'restore'])
    ->whereNumber('announcement')
    ->name('announcements.restore');

// Dashboard upcoming events — create/edit/remove restricted to Event::CREATOR_ROLES (school_nurse for now)
Route::post('/events', [EventController::class, 'store'])
    ->name('events.store');
Route::post('/events/{event}/update', [EventController::class, 'update'])
    ->whereNumber('event')
    ->name('events.update');
Route::post('/events/{event}/delete', [EventController::class, 'destroy'])
    ->whereNumber('event')
    ->name('events.destroy');

// The Feeding Coordinator's Feeding Program tab is gone. Everything it showed
// now lives on a tab that owns it outright — the cycle and the session figures
// on Attendance, the threshold list on For Follow-up Students, the roll on
// Beneficiaries — and the page was a fourth rendering of all three, which is how
// screens start disagreeing about the same programme. Its endpoints (import,
// scan, record, enrolment, the beneficiary record) are unaffected and keep their
// `feedingcor-program.*` names; only the page is retired, and old links to it
// land on Attendance rather than a 404.
Route::get('/dashboard/feedingcor-program', function (Request $request) {
    $activeRole = strtolower(trim((string) $request->session()->get('active_role', '')));

    if ($activeRole === 'school_nurse') {
        return redirect()->route('dashboard.school-nurse.feeding-program');
    }

    return redirect()->route('dashboard.feedingcor-attendance');
})->name('dashboard.feedingcor-program');

// The School Nurse keeps a read-only Feeding Program page: it is that role's
// only window onto the programme, not a second copy of a coordinator tab.
Route::get('/dashboard/school-nurse/feeding-program', [FeedingProgramController::class, 'index'])
    ->name('dashboard.school-nurse.feeding-program');

// Its live panels, re-rendered from the same partials after the school's
// stamp (workspace.pulse) moves — so a mark recorded at the feeding line lands
// on the nurse's open page without a reload.
Route::get('/dashboard/school-nurse/feeding-program/metrics', [FeedingProgramController::class, 'programMetrics'])
    ->name('dashboard.school-nurse.feeding-program.metrics');

// The nurse's Forms & Templates: the Feeding Coordinator's SBFP forms page,
// read in the nurse's rail without the narrative report, plus the class
// advisers' blank CLASS MASTERLIST. Same controllers as the coordinator's and
// the adviser's — never a copy — under the nurse's own path, because
// EnsureActiveSession seeds a demo session for whichever role a URL belongs to.
Route::get('/dashboard/school-nurse/forms', [FeedingCoordinatorController::class, 'sbfpForms'])
    ->name('dashboard.school-nurse.forms');

Route::get('/dashboard/school-nurse/forms/roster', [FeedingCoordinatorController::class, 'sbfpFormsRoster'])
    ->name('dashboard.school-nurse.forms.roster');

Route::post('/dashboard/school-nurse/forms/download', [FeedingCoordinatorController::class, 'downloadForm'])
    ->name('dashboard.school-nurse.forms.download');

// One class's CLASS MASTERLIST, filled from the roster (ClassMasterlistRoster):
// the workbook (`?all=1` every class, one sheet each; `?school_year=`), and the
// sheet the Forms & Templates page shows.
Route::get('/dashboard/school-nurse/class-masterlist/download', [ClinicClassMasterlistController::class, 'download'])
    ->name('dashboard.school-nurse.class-masterlist');

Route::get('/dashboard/school-nurse/class-masterlist/sheet', [ClinicClassMasterlistController::class, 'sheet'])
    ->name('dashboard.school-nurse.class-masterlist.sheet');

/*
 * Clinic Teacher.
 *
 * A teacher who covers the school clinic. The role reads the same screens the
 * School Nurse does (App\Support\ClinicDashboard, the health records, the
 * assessment queue, the consultation log, the nutrition module, the consent
 * forms, the inventory), so these routes hand the nurse's own controllers to
 * this role's rail rather than copying a screen — two copies of one figure is
 * two figures.
 *
 * What the role does NOT get is a write over the shelf: Receive Stock and Add
 * Medicine stay the nurse's, and the one medicine a Clinic Teacher may hand
 * over is paracetamol (App\Support\DispensingRights, enforced on the write in
 * ConsultationController).
 *
 * The URLs live under /dashboard/clinic-teacher because EnsureActiveSession
 * seeds a prototype session for whichever role a URL belongs to — a demo
 * Clinic Teacher opening /dashboard/school-nurse would be re-seeded as the
 * nurse before the page rendered.
 */
Route::get('/dashboard/clinic-teacher', function (Request $request) {
    $role = (string) $request->session()->get('active_role', '');
    if (! in_array($role, ['clinic_teacher', 'school_nurse', 'system_admin'], true)) {
        $redirectByRole = [
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_staff' => 'dashboard.clinic-staff',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
            'system_admin' => 'dashboard.system-admin',
            'school_admin' => 'dashboard.system-admin',
        ];

        return redirect()->route($redirectByRole[$role] ?? 'login');
    }

    $institutionId = $request->session()->get('active_institution_id');

    return view('dashboard.school-nurse', ClinicDashboard::read($institutionId ? (int) $institutionId : null, (string) $request->session()->get('active_role', '')));
})->name('dashboard.clinic-teacher');

// Read on screen only: the list's Export and Print files are the School
// Head's and the School Nurse's (SchoolHeadMasterlistController::DOWNLOAD_ROLES).
Route::get('/dashboard/clinic-teacher/nutritional-status', [SchoolHeadMasterlistController::class, 'index'])
    ->name('dashboard.clinic-teacher.nutritional-status');

Route::get('/dashboard/clinic-teacher/feeding-program', [FeedingProgramController::class, 'index'])
    ->name('dashboard.clinic-teacher.feeding-program');

Route::get('/dashboard/clinic-teacher/feeding-program/metrics', [FeedingProgramController::class, 'programMetrics'])
    ->name('dashboard.clinic-teacher.feeding-program.metrics');

// The nurse's Forms & Templates, under this role's own path.
Route::get('/dashboard/clinic-teacher/forms', [FeedingCoordinatorController::class, 'sbfpForms'])
    ->name('dashboard.clinic-teacher.forms');

Route::get('/dashboard/clinic-teacher/forms/roster', [FeedingCoordinatorController::class, 'sbfpFormsRoster'])
    ->name('dashboard.clinic-teacher.forms.roster');

Route::post('/dashboard/clinic-teacher/forms/download', [FeedingCoordinatorController::class, 'downloadForm'])
    ->name('dashboard.clinic-teacher.forms.download');

// The Clinic Teacher reads a class's masterlist on screen but downloads
// nothing: there is no download route under this path.
Route::get('/dashboard/clinic-teacher/class-masterlist/sheet', [ClinicClassMasterlistController::class, 'sheet'])
    ->name('dashboard.clinic-teacher.class-masterlist.sheet');

// Every archived learner and every learner waiting for a section, read only —
// the School Nurse's list under their path, the Clinic Teacher's under theirs.
Route::get('/dashboard/clinic-teacher/archived-students', [SchoolYearTransitionController::class, 'clinicArchived'])
    ->name('dashboard.clinic-teacher.archived');

Route::get('/dashboard/school-nurse/archived-students', [SchoolYearTransitionController::class, 'clinicArchived'])
    ->name('dashboard.school-nurse.archived');

Route::post('/dashboard/feedingcor-program/attendance/import', [FeedingProgramController::class, 'importAttendance'])
    ->name('feedingcor-program.attendance.import');

// Photographed sheet → Claude vision → marks, with anything unreadable landing
// in the review queue below rather than being guessed.
Route::post('/dashboard/feedingcor-program/attendance/scan', [FeedingProgramController::class, 'scanAttendancePhoto'])
    ->name('feedingcor-program.attendance.scan');

// One screen, one tap per learner, one save — the fast path for a session the
// coordinator watched happen, instead of opening each learner in turn.
Route::get('/dashboard/feedingcor-program/attendance/record', [FeedingProgramController::class, 'recordAttendanceForm'])
    ->name('feedingcor-program.attendance.record');

Route::post('/dashboard/feedingcor-program/attendance/record', [FeedingProgramController::class, 'storeRecordedAttendance'])
    ->name('feedingcor-program.attendance.record.store');

// Enrolment: qualifying is the adviser's measurement, enrolling is the
// coordinator's decision. The candidates list returns learner names, so it is
// audited like every other read of personal data.
Route::get('/dashboard/feedingcor-program/enrollment/candidates', [FeedingEnrollmentController::class, 'candidates'])
    ->name('feedingcor-program.enrollment.candidates');

Route::post('/dashboard/feedingcor-program/enrollment', [FeedingEnrollmentController::class, 'store'])
    ->name('feedingcor-program.enrollment.store');

// Leaving the programme. The only path a learner comes off the active list, and
// it always carries a reason a human typed — no rule in this application calls
// it, because being below the attendance threshold is a reason to follow a
// learner up and never a reason to stop feeding them.
Route::post('/dashboard/feedingcor-program/enrollment/{record}/remove', [FeedingEnrollmentController::class, 'remove'])
    ->whereNumber('record')
    ->name('feedingcor-program.enrollment.remove');

// One beneficiary's own page — what clicking a learner's name opens from the
// Beneficiaries tab. Keyed by record id, never by name.
Route::get('/dashboard/feedingcor-program/beneficiary/{record}', [FeedingProgramController::class, 'beneficiaryProfile'])
    ->whereNumber('record')
    ->name('feedingcor-program.beneficiary');

// The coordinator's Edit Endline on that record — the class adviser's own
// endline write path (one validation, one classification, one audit), under
// the coordinator's path so a prototype session is not re-seeded as an adviser.
// It refuses until the feeding programme has run its full length.
Route::post('/dashboard/feedingcor-program/beneficiary/{record}/endline', [StudentHealthRecordController::class, 'storeEndline'])
    ->whereNumber('record')
    ->name('feedingcor-program.beneficiary.endline');

// An optional progress weigh-in (day 30, 60 or 90) on that record, while the
// school records them (FeedingWeighIns). The coordinator's alone.
Route::post('/dashboard/feedingcor-program/beneficiary/{record}/weigh-in', [FeedingProgramController::class, 'storeWeighIn'])
    ->whereNumber('record')
    ->name('feedingcor-program.beneficiary.weigh-in');

// Correcting one learner's mark for one session. Keyed by learner and date, so
// the same path fixes a wrong mark and fills one a sheet skipped; every
// correction is attributed and audited with the value it replaced.
Route::post('/dashboard/feedingcor-program/beneficiary/{record}/attendance', [FeedingProgramController::class, 'correctAttendance'])
    ->whereNumber('record')
    ->name('feedingcor-program.beneficiary.attendance.correct');

// One learner's session-by-session attendance — what "View" opens from the
// dashboard's at-risk list. Keyed by record id, never by name.
Route::get('/dashboard/feedingcor-program/attendance/learner/{record}', [FeedingProgramController::class, 'learnerAttendance'])
    ->whereNumber('record')
    ->name('feedingcor-program.attendance.learner');

Route::get('/dashboard/feedingcor-program/attendance/review', [FeedingProgramController::class, 'attendanceReviewQueue'])
    ->name('feedingcor-program.attendance.review');

Route::post('/dashboard/feedingcor-program/attendance/review/{attendance}', [FeedingProgramController::class, 'resolveAttendanceReview'])
    ->whereNumber('attendance')
    ->name('feedingcor-program.attendance.review.resolve');

Route::get('/dashboard/system-admin', function (Request $request) {
    $activeRole = session('active_role');
    if (! AdminScope::isAdmin($request)) {
        if (! $activeRole) {
            return redirect()
                ->route('login')
                ->with('error', 'Please sign in as an admin to access this page.');
        }

        $routeByRole = [
            'school_nurse' => 'dashboard.school-nurse',
            'clinic_staff' => 'dashboard.clinic-staff',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
        ];

        return redirect()
            ->route($routeByRole[$activeRole] ?? 'dashboard.school-nurse')
            ->with('error', 'You are not authorized to open the Control Center.');
    }

    // A School Admin reads its own school's rows only; the Super Admin, every
    // school's. Null means unscoped, so only the Super Admin ever gets it.
    $scopeId = AdminScope::institutionId($request);

    // Per-school feeding policy. The threshold is the one figure the SRS
    // requires to be school-configurable, so it is administered here rather
    // than living in config alone.
    // Every setting is additive, so each column is asked for only when its
    // migration has actually run.
    $policyColumns = array_merge(['feeding_at_risk_threshold'], array_values(array_filter([
        'feeding_min_observation_days',
        'feeding_at_risk_mode',
        'feeding_absence_notice_days',
        'feeding_absence_flag_days',
        'feeding_cycle_days',
    ], fn (string $column): bool => Schema::hasColumn('institutions', $column))));

    // Only the schools in use: the ones accounts may register for, any school
    // that holds accounts or learner records, and any school somebody has
    // set a policy for (so a setting is never hidden from the person who
    // made it). The rest of the division catalogue stays in the table —
    // nothing is deleted — it simply has nothing to administer.
    $schoolsInUse = Schema::hasTable('institutions')
        ? Institution::query()
            ->when($scopeId !== null, fn ($query) => $query->whereKey($scopeId))
            ->where(function ($query) use ($policyColumns) {
                $query->whereIn('name', Institution::REGISTRATION_SCHOOLS);

                foreach (['accounts', 'student_health_records'] as $table) {
                    if (Schema::hasTable($table)) {
                        $query->orWhereIn('id', DB::table($table)->select('institution_id')->whereNotNull('institution_id'));
                    }
                }

                foreach ($policyColumns as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->orderBy('name')
            ->get(array_merge(['id', 'name'], $policyColumns))
        : collect();

    // The Super Admin may narrow the whole page to one school in use
    // (?school=<id>); an id it does not list narrows nothing. A School Admin
    // is always on its own school and has no filter.
    $schoolFilter = $scopeId === null
        ? $schoolsInUse->firstWhere('id', (int) $request->query('school', 0))?->id
        : null;
    $listScope = $scopeId ?? $schoolFilter;
    $scoped = fn ($query) => $query->when($listScope !== null, fn ($q) => $q->where('institution_id', $listScope));
    $institutions = $schoolFilter !== null ? $schoolsInUse->where('id', $schoolFilter)->values() : $schoolsInUse;

    $accounts = Schema::hasTable('accounts')
        ? $scoped(DB::table('accounts'))->orderByDesc('created_at')->get()->map(fn ($r) => AccountName::open((array) $r))->values()->all()
        : [];

    $pendingRequests = Schema::hasTable('account_requests')
        ? $scoped(DB::table('account_requests'))->where('status', 'pending')->orderByDesc('created_at')->get()->map(fn ($r) => AccountName::open((array) $r))->values()->all()
        : [];

    $requestHistory = Schema::hasTable('account_requests')
        ? $scoped(DB::table('account_requests'))->whereIn('status', ['accepted', 'declined'])->orderByDesc('decided_at')->get()->map(fn ($r) => AccountName::open(array_merge((array) $r, ['submitted_at' => $r->created_at])))->values()->all()
        : [];

    return view('dashboard.system-admin', [
        'accounts' => $accounts,
        'pendingRequests' => $pendingRequests,
        'requestHistory' => $requestHistory,
        'institutions' => $institutions,
        // The Super Admin's school filter: every school in use, and the one
        // chosen (null = all schools).
        'filterSchools' => $scopeId === null ? $schoolsInUse : collect(),
        'schoolFilter' => $schoolFilter,
        'defaultAtRiskThreshold' => FeedingAtRiskRule::fromConfig()->thresholdPercent(),
        'defaultMinObservationDays' => FeedingAtRiskRule::fromConfig()->minimumObservationDays(),
        'defaultAtRiskMode' => FeedingAtRiskRule::fromConfig()->mode(),
        'defaultAbsenceNoticeDays' => FeedingAtRiskRule::fromConfig()->absenceNoticeDays(),
        'defaultAbsenceFlagDays' => FeedingAtRiskRule::fromConfig()->absenceFlagDays(),
        'defaultCycleDays' => FeedingProgramCycle::durationForInstitution(null),
        // Which rules a school may be set to, named the way the form should
        // read them. Read off the class, never re-typed, so a mode added there
        // cannot go missing here.
        'atRiskModes' => [
            FeedingAtRiskRule::MODE_ATTENDANCE_RATE => 'Cumulative attendance below the threshold',
            FeedingAtRiskRule::MODE_UNEXCUSED_ABSENCE_DAYS => 'A run of unexcused absences',
            FeedingAtRiskRule::MODE_CONSECUTIVE_ABSENCES => 'A run of absences of any kind',
        ],
        // The public holidays read from Calendarific and the suspensions and
        // breaks entered here — the days a school holds no feeding session.
        'calendar' => SchoolCalendarController::overview($listScope),
        'isSchoolAdmin' => AdminScope::isSchoolAdmin($request),
    ]);
})->name('dashboard.system-admin');

// The School Calendar (SchoolCalendarController). Named, like every write:
// RestrictSchoolHeadWrites matches on the name.
Route::post('/dashboard/system-admin/calendar/sync', [SchoolCalendarController::class, 'sync'])
    ->name('dashboard.system-admin.calendar.sync');
Route::post('/dashboard/system-admin/calendar', [SchoolCalendarController::class, 'store'])
    ->name('dashboard.system-admin.calendar.store');
Route::delete('/dashboard/system-admin/calendar/{day}', [SchoolCalendarController::class, 'destroy'])
    ->whereNumber('day')
    ->name('dashboard.system-admin.calendar.destroy');

/**
 * Sets one school's feeding policy.
 *
 * Six settings, and they are all local policy rather than platform constants:
 *
 *   mode                    WHICH rule reaches the flag threshold. Sta. Ana
 *                           does not run a percentage at all — it runs a run of
 *                           unexcused absences — so the kind of rule has to be
 *                           settable, not only the figure it is set to.
 *   threshold               how much attendance is enough (rate mode)
 *   observation period      how much recorded history a rate needs first
 *   absence notice days     the run that raises the attendance notice — the
 *                           coordinator verifies the record; nobody is flagged
 *   absence flag days       the run that reaches the flag threshold — the
 *                           learner is flagged once the coordinator confirms
 *   cycle days              the mandated cycle length: 120 in Division policy,
 *                           90 under discussion, and a school whose Division
 *                           settles on either must be able to say so
 *
 * Clearing any field returns that school to the app default rather than pinning
 * it to today's number. Each one is only touched when the form actually submits
 * it, so a caller posting a threshold alone cannot silently wipe the rest.
 *
 * Raw DB write, so the audit entry is recorded explicitly — and it carries the
 * value it replaced, because "who moved the threshold and from what" is exactly
 * the question an audit of a re-flagged learner has to answer.
 */
Route::post('/dashboard/system-admin/institutions/{institution}/at-risk-threshold', function (Request $request, int $institution) {
    if (! AdminScope::isAdmin($request)) {
        return redirect()->route('login')->with('error', 'Please sign in as an admin to change feeding policy.');
    }

    abort_unless(AdminScope::covers($request, $institution), 403, 'You can change only your own school\'s feeding policy.');

    $validated = $request->validate([
        'threshold' => ['nullable', 'numeric', 'min:1', 'max:100'],
        // 0 is a real answer: classify from the very first confirmed session.
        'minimum_observation_days' => ['nullable', 'integer', 'min:0', 'max:120'],
        'at_risk_mode' => ['nullable', Rule::in(FeedingAtRiskRule::MODES)],
        'absence_notice_days' => ['nullable', 'integer', 'min:1', 'max:60'],
        'absence_flag_days' => ['nullable', 'integer', 'min:1', 'max:60'],
        'cycle_days' => ['nullable', 'integer', 'min:1', 'max:365'],
    ]);

    $school = Institution::query()->find($institution);
    if (! $school) {
        return back()->with('error', 'That school is no longer on file.');
    }

    // The notice exists to come before the flag. A notice set at or past the
    // flag would never be seen — the learner would go straight to awaiting
    // confirmation — so the pair is checked as the school would run it, with
    // anything not posted read from what the school already has.
    $effective = function (string $field, string $column, int $default) use ($request, $validated, $school): int {
        $value = $request->has($field)
            ? ($validated[$field] ?? null)
            : (Schema::hasColumn('institutions', $column) ? $school->getAttribute($column) : null);

        return ($value === null || $value === '') ? $default : (int) $value;
    };
    $noticeDays = $effective('absence_notice_days', 'feeding_absence_notice_days', FeedingAtRiskRule::fromConfig()->absenceNoticeDays());
    $flagDays = $effective('absence_flag_days', 'feeding_absence_flag_days', FeedingAtRiskRule::fromConfig()->absenceFlagDays());
    if ($noticeDays >= $flagDays) {
        return back()->with('error', 'The attendance notice must come before the flag: set it to fewer absences than "Flag after".');
    }

    $changes = [];
    $notes = [];

    // The threshold is only touched when the form actually submits it, exactly
    // as every other setting below is — a caller posting the cycle length alone
    // must not silently return the school to the default threshold.
    if ($request->has('threshold')) {
        $previous = $school->feeding_at_risk_threshold;
        $threshold = ($validated['threshold'] ?? null) === null || $validated['threshold'] === ''
            ? null
            : (int) round((float) $validated['threshold']);

        $changes['feeding_at_risk_threshold'] = $threshold;
        $notes[] = 'For Follow-up threshold for '.$school->name.' set to '
            .($threshold === null ? 'the app default' : $threshold.'%')
            .' (was '.($previous === null ? 'the app default' : $previous.'%').')';
    }

    if ($request->has('minimum_observation_days')) {
        $previousDays = $school->feeding_min_observation_days;
        $days = ($validated['minimum_observation_days'] ?? null) === null || $validated['minimum_observation_days'] === ''
            ? null
            : (int) $validated['minimum_observation_days'];

        $changes['feeding_min_observation_days'] = $days;
        $notes[] = 'minimum observation period set to '
            .($days === null ? 'the app default' : $days.' feeding days')
            .' (was '.($previousDays === null ? 'the app default' : $previousDays.' feeding days').')';
    }

    // The remaining settings follow one shape, so they are applied in one loop
    // rather than four near-identical blocks that could drift apart. Each is
    // only written when the form actually posted it, and each records what it
    // replaced.
    $optional = [
        'at_risk_mode' => ['feeding_at_risk_mode', 'For Follow-up rule', null],
        'absence_notice_days' => ['feeding_absence_notice_days', 'unexcused absences before the attendance notice', 'feeding sessions'],
        'absence_flag_days' => ['feeding_absence_flag_days', 'unexcused absences before flagging', 'feeding sessions'],
        'cycle_days' => ['feeding_cycle_days', 'cycle length', 'feeding days'],
    ];

    foreach ($optional as $field => [$column, $label, $unit]) {
        if (! $request->has($field) || ! Schema::hasColumn('institutions', $column)) {
            continue;
        }

        $was = $school->getAttribute($column);
        $value = ($validated[$field] ?? null) === null || $validated[$field] === ''
            ? null
            : ($unit === null ? (string) $validated[$field] : (int) $validated[$field]);

        $say = fn ($v): string => $v === null
            ? 'the app default'
            : ($unit === null ? (string) $v : $v.' '.$unit);

        $changes[$column] = $value;
        $notes[] = $label.' set to '.$say($value).' (was '.$say($was).')';
    }

    if ($changes === []) {
        return back()->with('error', 'Nothing was submitted, so no feeding policy was changed.');
    }

    $school->update($changes);

    AuditTrail::record('updated', 'Institution', $school->id, 'Feeding '.implode('; ', $notes));

    return back()->with('success', 'Feeding For Follow-up policy updated for '.$school->name.'.');
})->whereNumber('institution')->name('dashboard.system-admin.institutions.at-risk-threshold');

Route::get('/dashboard/system-admin/audit-logs', function (Request $request) {
    if (! AdminScope::isAdmin($request)) {
        return redirect()
            ->route('login')
            ->with('error', 'Only an admin can view the audit trail.');
    }

    $filterAction = trim((string) $request->query('action', ''));
    $filterUsername = trim((string) $request->query('username', ''));

    $hasTable = Schema::hasTable('audit_logs');

    // A School Admin reads the entries written inside its own school.
    $scopeId = AdminScope::institutionId($request);

    $logs = $hasTable
        ? AuditLog::query()
            ->when($scopeId !== null, fn ($q) => $q->where('institution_id', $scopeId))
            ->when($filterAction !== '', fn ($q) => $q->where('action', $filterAction))
            ->when($filterUsername !== '', fn ($q) => $q->where('actor_username', 'like', "%{$filterUsername}%"))
            ->orderByDesc('id')
            ->limit(200)
            ->get()
        : collect();

    $actions = $hasTable
        ? AuditLog::query()->when($scopeId !== null, fn ($q) => $q->where('institution_id', $scopeId))->select('action')->distinct()->orderBy('action')->pluck('action')
        : collect();

    return view('dashboard.system-admin-audit-logs', [
        'logs' => $logs,
        'actions' => $actions,
        'filterAction' => $filterAction,
        'filterUsername' => $filterUsername,
    ]);
})->name('dashboard.system-admin.audit-logs');

Route::post('/dashboard/system-admin/accounts', function (Request $request) {
    if (! AdminScope::isAdmin($request)) {
        return redirect()
            ->route('login')
            ->with('error', 'Only an admin can create user accounts.');
    }

    $scopedRoles = [...AccountSettings::SCHOOL_ROLES, AdminScope::SCHOOL_ADMIN];

    // Only the Super Admin appoints a School Admin; a School Admin creates
    // its own school's staff and nobody else.
    $creatableRoles = AdminScope::isSystemAdmin($request)
        ? $scopedRoles
        : array_values(array_diff($scopedRoles, [AdminScope::SCHOOL_ADMIN]));

    if (AdminScope::isSchoolAdmin($request)) {
        $request->merge(['institution_id' => AdminScope::institutionId($request)]);
    }

    $validated = $request->validate([
        'name' => ['required', 'string', 'max:255'],
        'username' => ['required', 'string', 'max:255'],
        // An account is created with a password, never without one: the login
        // route matches an empty hash against nothing, so a passwordless
        // account could not sign in, and must never be open to anybody.
        'password' => AccountPassword::rules(confirmed: false),
        'role' => ['required', Rule::in($creatableRoles)],
        'institution_id' => ['nullable', 'integer', 'exists:institutions,id'],
        'assigned_grade_level' => ['required_if:role,class_adviser', 'nullable', 'string', 'max:50'],
        'assigned_section' => ['required_if:role,class_adviser', 'nullable', 'string', 'max:100'],
    ]);

    $role = $validated['role'];

    if (in_array($role, $scopedRoles, true) && empty($validated['institution_id'])) {
        return back()
            ->withErrors(['institution_id' => 'Please select a school for this role.'])
            ->withInput();
    }

    $username = strtolower(trim($validated['username']));
    $institutionId = in_array($role, $scopedRoles, true) ? ((int) $validated['institution_id']) : null;

    // A new account never starts on a closed school year.
    if ($role === 'class_adviser' && ($closed = SchoolYearTransition::assignmentRefusal(
        $institutionId,
        $validated['assigned_grade_level'] ?? null,
        $validated['assigned_section'] ?? null,
    ))) {
        return back()
            ->withErrors(['assigned_section' => $closed])
            ->withInput();
    }

    // Usernames are unique per school, not globally — one account per school.
    $alreadyExists = Schema::hasTable('accounts') && DB::table('accounts')
        ->whereRaw('LOWER(TRIM(username)) = ?', [$username])
        ->where('institution_id', $institutionId)
        ->exists();

    if ($alreadyExists) {
        return back()
            ->withErrors(['username' => 'An account with this username already exists for the selected school.'])
            ->withInput();
    }

    $institution = $institutionId ? Institution::find($institutionId) : null;

    $actor = AdminScope::isSchoolAdmin($request) ? 'School Admin' : 'Super Admin';
    AuditTrail::recordForSchool($institutionId, 'created', 'Account', null, "{$actor} created account '{$username}' ({$role})");

    DB::table('accounts')->insert([
        'name' => AccountName::seal($validated['name']),
        'username' => $validated['username'],
        'password_hash' => Hash::make((string) $validated['password']),
        'role' => $role,
        'institution_id' => $institutionId,
        'school_name' => $institution?->name,
        'assigned_grade_level' => $role === 'class_adviser' ? ($validated['assigned_grade_level'] ?? null) : null,
        'assigned_section' => $role === 'class_adviser' ? ($validated['assigned_section'] ?? null) : null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return back()->with('success', $role === AdminScope::SCHOOL_ADMIN
        ? "School Admin '{$username}' appointed for {$institution?->name}."
        : 'User account created successfully.');
})->name('dashboard.system-admin.accounts.store');

/*
 * The Super Admin removes a school's School Admin. Only a `school_admin` row
 * is ever touched here; no other account can be removed from this route.
 * The removed admin's open session is signed out on its next request
 * (InstitutionScope). Raw DB write, so the audit entry is recorded here, filed
 * under that school.
 */
Route::delete('/dashboard/system-admin/school-admins/{account}', function (Request $request, int $account) {
    if (! AdminScope::isAdmin($request)) {
        return redirect()->route('login')->with('error', 'Please sign in as the Super Admin to remove a School Admin.');
    }

    abort_unless(AdminScope::isSystemAdmin($request), 403, 'Only the Super Admin can remove a School Admin.');

    $target = DB::table('accounts')->where('id', $account)->where('role', AdminScope::SCHOOL_ADMIN)->first();

    if ($target === null) {
        return back()->with('error', 'School Admin not found.');
    }

    DB::table('accounts')->where('id', $target->id)->where('role', AdminScope::SCHOOL_ADMIN)->delete();

    $username = strtolower(trim((string) $target->username));
    AuditTrail::recordForSchool(
        isset($target->institution_id) ? (int) $target->institution_id : null,
        'deleted', 'Account', (int) $target->id,
        "Super Admin removed School Admin '{$username}'"
    );

    return back()->with('success', "School Admin '{$username}' removed from ".($target->school_name ?: 'its school').'.');
})->whereNumber('account')->name('dashboard.system-admin.school-admins.destroy');

Route::post('/dashboard/system-admin/requests/{requestId}/approve', function (Request $request, string $requestId) {
    if (! AdminScope::isAdmin($request)) {
        return redirect()
            ->route('login')
            ->with('error', 'Only an admin can approve account requests.');
    }

    $target = Schema::hasTable('account_requests')
        ? DB::table('account_requests')->where('id', $requestId)->first()
        : null;

    // Another school's request reads as missing to a School Admin.
    if (! $target || ! AdminScope::covers($request, $target->institution_id ?? null)) {
        return back()->with('error', 'Account request not found.');
    }

    $username = strtolower(trim((string) ($target->username ?? '')));
    $role = (string) ($target->role ?? '');

    // A request filed for a role SIGLA no longer has (the Nutrition
    // Coordinator) is never turned into an account.
    if (! in_array($role, AccountSettings::SCHOOL_ROLES, true)) {
        return back()->with('error', 'That role is no longer part of SIGLA.');
    }

    // The section's year may have been closed since the request was filed.
    // A new account never starts on a closed school year, so the request
    // stays pending for the admin to decline.
    if ($role === 'class_adviser' && ($closed = SchoolYearTransition::assignmentRefusal(
        isset($target->institution_id) ? (int) $target->institution_id : null,
        $target->assigned_grade_level ?? null,
        $target->assigned_section ?? null,
    ))) {
        return back()->with('error', 'Not approved: '.$closed);
    }

    $alreadyExists = Schema::hasTable('accounts') && DB::table('accounts')
        ->whereRaw('LOWER(TRIM(username)) = ?', [$username])
        ->where('institution_id', $target->institution_id ?? null)
        ->exists();

    if (! $alreadyExists && Schema::hasTable('accounts')) {
        DB::table('accounts')->insert([
            // Re-sealed rather than copied, so a request filed before names
            // were encrypted still becomes an encrypted account.
            'name' => AccountName::seal(AccountName::read($target->name ?? '') ?: '-'),
            'username' => $target->username ?? '-',
            'password_hash' => $target->password_hash ?? null,
            'role' => $role,
            'institution_id' => $target->institution_id ?? null,
            'school_name' => $target->school_name ?? null,
            'assigned_grade_level' => $role === 'class_adviser' ? ($target->assigned_grade_level ?? null) : null,
            'assigned_section' => $role === 'class_adviser' ? ($target->assigned_section ?? null) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    DB::table('account_requests')->where('id', $requestId)->update([
        'status' => 'accepted',
        'decided_at' => now(),
        'updated_at' => now(),
    ]);

    AuditTrail::recordForSchool(isset($target->institution_id) ? (int) $target->institution_id : null, 'approved', 'AccountRequest', null, "Approved account request for username '{$username}' ({$role})");

    return back()->with('success', 'Account request approved and account created.');
})->name('dashboard.system-admin.requests.approve');

Route::post('/dashboard/system-admin/requests/{requestId}/decline', function (Request $request, string $requestId) {
    if (! AdminScope::isAdmin($request)) {
        return redirect()
            ->route('login')
            ->with('error', 'Only an admin can decline account requests.');
    }

    $target = Schema::hasTable('account_requests')
        ? DB::table('account_requests')->where('id', $requestId)->first()
        : null;

    if (! $target || ! AdminScope::covers($request, $target->institution_id ?? null)) {
        return back()->with('error', 'Account request not found.');
    }

    DB::table('account_requests')->where('id', $requestId)->update([
        'status' => 'declined',
        'decided_at' => now(),
        'updated_at' => now(),
    ]);

    AuditTrail::recordForSchool(isset($target->institution_id) ? (int) $target->institution_id : null, 'declined', 'AccountRequest', null, "Declined account request for username '".strtolower(trim((string) ($target->username ?? '')))."'");

    return back()->with('success', 'Account request declined.');
})->name('dashboard.system-admin.requests.decline');

// Compatibility route names used by dashboard Blade templates.
Route::get('/dashboard', function () {
    return redirect()->route('dashboard.school-nurse');
})->name('dashboard');

Route::get('/health-records', function () {
    return redirect()->route('dashboard.student-health-records');
})->name('health-records.index');

Route::post('/health-records', function (Request $request) {
    // Placeholder submit target until records are persisted in the database.
    return back();
})->name('health-records.store');

/*
 * Account settings — every role, one page.
 *
 * It sits on /dashboard/settings rather than under a role's own path because
 * every role opens the same page. `EnsureActiveSession::rolesForPath()` falls
 * through to [null, …] here, which means "any role may view this", so a
 * signed-in session is left exactly as it is instead of being re-seeded as
 * another role the way a role-specific URL would do.
 *
 * Each write resolves the person's own account from the session. Teachers can
 * also update their grade and section here when a new assignment takes effect.
 */
Route::get('/dashboard/settings', [SettingsController::class, 'index'])
    ->name('settings');

Route::post('/dashboard/settings/password', [SettingsController::class, 'updatePassword'])
    ->name('settings.password');

Route::post('/dashboard/settings/assignment', [SettingsController::class, 'updateAssignment'])
    ->name('settings.assignment');

// The School Nurse's Health Services Offered, per school year: a service the
// school does not give reads Not offered on every consent form.
Route::post('/dashboard/settings/health-services', [SettingsController::class, 'updateHealthServices'])
    ->name('settings.health-services');

// The Feeding Program Coordinator's Progress weigh-ins switch: whether the
// school records optional day-30/60/90 weigh-ins (FeedingWeighIns). OFF by
// default; turning it off hides them and keeps what was recorded.
Route::post('/dashboard/settings/progress-weigh-ins', [SettingsController::class, 'updateProgressWeighIns'])
    ->name('settings.progress-weigh-ins');

Route::post('/logout', function (Request $request) {
    AuditTrail::record('logout', null, null, 'Logged out');

    Auth::logout();

    // The whole session goes, not only who was signed in: it holds the school's
    // roster (school_health_card_records), names and addresses included, and the
    // next person on a shared computer must not inherit it.
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout');

Route::post('/login', function (Request $request) {
    $request->validate([
        'email' => ['required', 'string'],
        'password' => ['required', 'string'],
    ]);

    $username = strtolower(trim((string) $request->input('email')));

    // Password guessing: a few wrong tries lock that username from this
    // address for a while, and an address that keeps failing across many
    // usernames is locked too. Only failures count.
    $throttle = LoginThrottle::for('login', $username, (string) $request->ip());
    if ($throttle->locked()) {
        return back()
            ->withInput(['email' => $request->input('email')])
            ->with('error', $throttle->message());
    }

    $matchingAccounts = collect(
        Schema::hasTable('accounts')
            ? DB::table('accounts')->whereRaw('LOWER(TRIM(username)) = ?', [$username])->get()->map(fn ($r) => (array) $r)->values()->all()
            : []
    );

    // An unknown username and a wrong password read the same and take the
    // same time, so the form cannot be used to find out who has an account.
    // A failed attempt is filed under the school whose account was tried — or
    // under none when the username is unknown or held in more than one school
    // — never under whoever's session this browser still holds, which could
    // put one school's username in another School Admin's audit trail.
    $attemptedSchool = $matchingAccounts->pluck('institution_id')->filter()->map(fn ($id) => (int) $id)->unique();
    $attemptedSchoolId = $attemptedSchool->count() === 1 ? $attemptedSchool->first() : null;

    if ($matchingAccounts->isEmpty()) {
        Hash::check((string) $request->input('password'), LoginThrottle::DUMMY_HASH);
        $throttle->fail();
        AuditTrail::recordForSchool(null, 'login_failed', null, null, "Failed login: username '{$username}' not found");

        return back()
            ->withInput(['email' => $request->input('email')])
            ->with('error', 'Invalid username or password.');
    }

    // The same username may exist in several schools (one separate account per
    // school). Keep only the accounts whose password matches, then require a
    // school choice if more than one remains. An account with no password on
    // file matches nothing: it is not open to whoever types its username.
    $candidates = $matchingAccounts
        ->filter(function (array $account) use ($request) {
            $passwordHash = (string) ($account['password_hash'] ?? '');

            return $passwordHash !== '' && Hash::check((string) $request->input('password'), $passwordHash);
        })
        ->values();

    if ($candidates->isEmpty()) {
        $throttle->fail();
        AuditTrail::recordForSchool($attemptedSchoolId, 'login_failed', null, null, "Failed login: wrong password for username '{$username}'");

        return back()
            ->withInput(['email' => $request->input('email')])
            ->with('error', 'Invalid username or password.');
    }

    if ($candidates->count() > 1) {
        $selectedInstitutionId = $request->input('institution_id');

        if ($selectedInstitutionId) {
            $candidates = $candidates
                ->filter(fn (array $a) => (string) ($a['institution_id'] ?? '') === (string) $selectedInstitutionId)
                ->values();
        }

        if ($candidates->count() !== 1) {
            $schoolChoices = $matchingAccounts
                ->filter(fn (array $a) => ! empty($a['institution_id']))
                ->mapWithKeys(fn (array $a) => [(string) $a['institution_id'] => (string) ($a['school_name'] ?? 'School #'.$a['institution_id'])])
                ->all();

            return back()
                ->withInput(['email' => $request->input('email')])
                ->with('school_choices', $schoolChoices)
                ->with('error', 'This username has an account in more than one school. Please select your school and sign in again.');
        }
    }

    $account = $candidates->first();
    $role = (string) ($account['role'] ?? '');

    // An account left holding a role SIGLA no longer has (the Nutrition
    // Coordinator) signs in to nothing.
    if (in_array($role, AccountSettings::RETIRED_ROLES, true)) {
        AuditTrail::recordForSchool(isset($account['institution_id']) ? (int) $account['institution_id'] : null, 'login_failed', null, null, "Refused login for '{$username}': the {$role} role is no longer part of SIGLA");

        return back()
            ->withInput(['email' => $request->input('email')])
            ->with('error', 'This account\'s role is no longer part of SIGLA.');
    }

    $throttle->clear();

    // A sign-in starts a new session. Nothing the last person left in this
    // browser (a roster, a school, an assignment) carries over to this one, and
    // a session id somebody planted before signing in is worth nothing after.
    $request->session()->invalidate();

    if (in_array($role, AccountSettings::TEACHER_ROLES, true)) {
        $request->session()->put('assigned_grade_level', $account['assigned_grade_level'] ?? null);
        $request->session()->put('assigned_section', $account['assigned_section'] ?? null);
        $request->session()->put('assigned_school_name', $account['school_name'] ?? null);
        // The year a teacher chose while testing (WorkingSchoolYear); none is the calendar's.
        if (filled($account['assigned_school_year'] ?? null)) {
            $request->session()->put('assigned_school_year', $account['assigned_school_year']);
        } else {
            $request->session()->forget('assigned_school_year');
        }
    } else {
        $request->session()->forget(['assigned_grade_level', 'assigned_section', 'assigned_school_name', 'assigned_school_year']);
    }

    $request->session()->put('active_role', $role);
    $request->session()->put('active_name', AccountName::read($account['name'] ?? '') ?: ((string) ($account['username'] ?? '') ?: 'User'));
    $request->session()->put('active_username', (string) ($account['username'] ?? ''));
    $request->session()->put('active_school_name', $account['school_name'] ?? null);
    $request->session()->put('active_institution_id', $account['institution_id'] ?? null);

    AuditTrail::record('login', null, null, "Logged in as '{$username}' ({$role})");

    $routeByRole = [
        'school_nurse' => 'dashboard.school-nurse',
        'clinic_staff' => 'dashboard.clinic-staff',
        'clinic_teacher' => 'dashboard.clinic-teacher',
        'class_adviser' => 'dashboard.class-adviser',
        'school_head' => 'dashboard.school-head',
        'feeding_coor' => 'dashboard.feedingcor-dashboard',
        'system_admin' => 'dashboard.system-admin',
        'school_admin' => 'dashboard.system-admin',
    ];

    return redirect()->route($routeByRole[$role] ?? 'dashboard.school-nurse');
})->name('login.submit');

Route::post('/admin-login', function (Request $request) {
    $validated = $request->validate([
        'username' => ['required', 'string'],
        'password' => ['required', 'string'],
    ]);

    $throttle = LoginThrottle::for('admin-login', strtolower(trim($validated['username'])), (string) $request->ip());
    if ($throttle->locked()) {
        return back()
            ->withInput(['username' => $validated['username']])
            ->with('error', $throttle->message());
    }

    $expectedUsername = (string) config('app.system_admin.username');
    $expectedPassword = (string) config('app.system_admin.password');

    // The fallback password in config/app.php is public (it is in the
    // repository), so outside local and testing it opens nothing: the deploy
    // must set SYSTEM_ADMIN_PASSWORD. Compared in constant time.
    $usable = $expectedUsername !== '' && $expectedPassword !== ''
        && ($expectedPassword !== 'admin123' || app()->environment('local', 'testing'));

    $isSystemAdmin = $usable
        && hash_equals($expectedUsername, $validated['username'])
        && hash_equals($expectedPassword, $validated['password']);

    // Not the Super Admin: a School Admin's account is a row in `accounts`,
    // stamped with its one school. Same rules as the school sign-in: an empty
    // hash matches nothing, and an unknown username costs a hash check too, so
    // the answer and its timing do not tell who has an account.
    $schoolAdmins = collect();
    if (! $isSystemAdmin) {
        $schoolAdminRows = Schema::hasTable('accounts')
            ? DB::table('accounts')
                ->where('role', AdminScope::SCHOOL_ADMIN)
                ->whereNotNull('institution_id')
                ->whereRaw('LOWER(TRIM(username)) = ?', [strtolower(trim($validated['username']))])
                ->get()
                ->map(fn ($r) => (array) $r)
            : collect();

        if ($schoolAdminRows->isEmpty()) {
            Hash::check((string) $validated['password'], LoginThrottle::DUMMY_HASH);
        }

        $schoolAdmins = $schoolAdminRows
            ->filter(fn (array $a) => (string) ($a['password_hash'] ?? '') !== ''
                && Hash::check((string) $validated['password'], (string) $a['password_hash']))
            ->values();
    }

    // One person administering two schools under one username and password
    // picks the school on the school sign-in page, which asks for it.
    if ($schoolAdmins->count() > 1) {
        return back()
            ->withInput(['username' => $validated['username']])
            ->with('error', 'This username is an admin in more than one school. Sign in on the school sign-in page and select your school.');
    }

    if ($schoolAdmins->count() === 1) {
        $account = $schoolAdmins->first();
        $throttle->clear();

        $request->session()->invalidate();
        $request->session()->forget(['assigned_grade_level', 'assigned_section', 'assigned_school_name', 'assigned_school_year']);
        $request->session()->put('active_role', AdminScope::SCHOOL_ADMIN);
        $request->session()->put('active_name', AccountName::read($account['name'] ?? '') ?: ((string) ($account['username'] ?? '') ?: 'School Admin'));
        $request->session()->put('active_username', (string) ($account['username'] ?? ''));
        $request->session()->put('active_school_name', $account['school_name'] ?? null);
        $request->session()->put('active_institution_id', $account['institution_id'] ?? null);

        AuditTrail::record('login', null, null, "Logged in as '".strtolower(trim((string) ($account['username'] ?? '')))."' (school_admin)");

        return redirect()->route('dashboard.system-admin');
    }

    if (! $isSystemAdmin) {
        $throttle->fail();
        // Filed under the school whose School Admin was tried, or none —
        // never under this browser's leftover session.
        $attemptedSchool = $schoolAdminRows->pluck('institution_id')->filter()->map(fn ($id) => (int) $id)->unique();
        AuditTrail::recordForSchool(
            $attemptedSchool->count() === 1 ? $attemptedSchool->first() : null,
            'login_failed', null, null, "Failed admin sign-in attempt for username '{$validated['username']}'"
        );

        return back()
            ->withInput(['username' => $validated['username']])
            ->with('error', 'Invalid admin credentials.');
    }

    $throttle->clear();

    // Same as the school sign-in. It also keeps this unscoped role from carrying
    // the school id of whoever last used this browser.
    $request->session()->invalidate();

    $request->session()->put('active_role', 'system_admin');
    $request->session()->put('active_name', 'Super Admin');
    $request->session()->put('active_username', $validated['username']);

    AuditTrail::record('login', null, null, 'Super Admin logged in');

    return redirect()->route('dashboard.system-admin');
})->name('admin.login.submit');
