<!DOCTYPE html>
{{--
	One page, three readers. The Feeding Coordinator reads it as their
	Nutritional Health Status Report tab; the School Nurse and the Clinic Teacher
	read it as Forms & Templates, each in their own rail, with every form but the
	narrative report. (The class advisers' blank Class Masterlist used to be
	offered here too; it is the adviser's form alone.)
	Same controller, same reading — never a second copy that could print
	different figures.
--}}
@php
	$forClinic = $forClinic ?? false;
	$forClinicTeacher = $forClinicTeacher ?? false;
	// Each clinic reader stays under their own path: EnsureActiveSession seeds a
	// demo session for whichever role a URL belongs to.
	$clinicRole = $forClinicTeacher ? 'Clinic Teacher' : 'School Nurse';
	$clinicFormsRoute = $forClinicTeacher ? 'dashboard.clinic-teacher.forms' : 'dashboard.school-nurse.forms';
@endphp
<html lang="en">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="csrf-token" content="{{ csrf_token() }}">
	<title>{{ $forClinic ? 'Forms & Templates - '.$clinicRole.' - SIGLA' : 'Nutritional Health Status Report - Feeding Coordinator - SIGLA' }}</title>
	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link rel="icon" type="image/png" href="{{ asset('images/sigla-mark.png') }}">
	<link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display&family=Inter:opsz,wght@14..32,400;14..32,500;14..32,600;14..32,700&display=swap" rel="stylesheet">
	<script>document.documentElement.classList.add('js');</script>
	<style>{!! file_get_contents(resource_path('css/lusog-theme.css')) !!}</style>
	@php $pageCssPath = resource_path('css/feeding-sbfp-forms.css'); @endphp
    @if (file_exists($pageCssPath))
        <style>{!! file_get_contents($pageCssPath) !!}</style>
    @endif
	{{-- The reader's own rail sheet, last, as every LUSOG page orders it. --}}
	@if ($forClinic)
		<style>{!! file_get_contents(resource_path('css/nurse-sidebar.css')) !!}</style>
	@else
		<style>{!! file_get_contents(resource_path('css/role-sidebar.css')) !!}</style>
	@endif
	<style id="printPageStyle">@page{size:A4 portrait;margin:10mm}</style>
</head>
<body>
@if ($forClinic)
	@include('partials.clinic-rail', ['active' => 'forms'])
@else
	@include('partials.feedingcor-sidebar', ['active' => 'forms'])
@endif

<div class="main">
	@if ($forClinic)
		<header class="topbar">
			<div class="topbar-bc"><span>{{ $clinicRole }}</span><span class="bc-sep">&rsaquo;</span><span>Forms &amp; Templates</span></div>

			@include('partials.nurse-learner-search')
			<div class="topbar-spacer"></div>
			<div class="topbar-chip"><span class="dot"></span>{{ session('active_school_name', 'No school assigned') }} &middot; SY {{ $schoolYear }}</div>
			@include('partials.live-clock')
		</header>
	@else
		<header class="topbar">
			<div class="topbar-bc"><span>Dashboard</span><span class="bc-sep">&rsaquo;</span><span>Nutritional Health Status Report</span></div>
			@include('partials.live-clock')
		</header>
	@endif

	<div class="content">
		<div class="page-header">
			@if ($forClinic)
				<h1 class="page-title">Forms &amp; <span>Templates</span></h1>
				<p class="page-sub">The Feeding Coordinator's SBFP forms, filled from the same records. Select a template to view or print it.</p>
			@else
				<h1 class="page-title">Nutritional Health Status <span>Report</span></h1>
				<p class="page-sub">Select a form template, then encode the required fields in a clean sheet view.</p>
			@endif
		</div>

		@if ($forClinic)
			{{-- One class's CLASS MASTERLIST, filled from the roster. Choosing a
			     class opens its sheet below in place of any form template, and
			     choosing a form template closes it (the page script). --}}
			<section class="selector-wrap class-masterlist-wrap">
				@if (session('error'))
					<div class="flash err" role="alert">{{ session('error') }}</div>
				@endif
				<div class="class-masterlist-grid">
					<div class="class-masterlist-class">
						<label class="selector-label" for="classMasterlistSelect">Class Masterlist</label>
						<select id="classMasterlistSelect" class="select selector-input" autocomplete="off" aria-label="Select a class masterlist">
							<option value="">Choose a class...</option>
							@forelse ($classMasterlistClasses ?? [] as $classOption)
								<option value="{{ $classOption }}">{{ str_replace(' / ', ' - ', $classOption) }}</option>
							@empty
								<option value="" disabled>No classes on file yet</option>
							@endforelse
						</select>
					</div>
					<div class="class-masterlist-year">
						<label class="selector-label" for="classMasterlistYearSelect">School Year</label>
						<select id="classMasterlistYearSelect" class="select selector-input" autocomplete="off" aria-label="Select the school year of the class masterlist">
							@foreach ($classMasterlistYears ?? [] as $yearOption)
								<option value="{{ $yearOption }}" @selected($yearOption === $schoolYear)>{{ $yearOption }}</option>
							@endforeach
						</select>
					</div>
					@if ($classMasterlistDownloads ?? false)
						<div class="class-masterlist-all">
							<a href="{{ route('dashboard.school-nurse.class-masterlist', ['all' => 1, 'school_year' => $schoolYear]) }}"
							   class="btn btn-secondary" id="classMasterlistAllLink">Download All Classes</a>
						</div>
					@endif
				</div>
			</section>
		@endif

		<section class="selector-wrap">
			<div class="selector-grid">
				<div class="selector-wide">
					<label class="selector-label" for="formTemplateSelect">Form Template</label>
					<select id="formTemplateSelect" class="select selector-input" aria-label="Select SBFP form template">
						<option value="">Choose a form...</option>
						<optgroup label="Reports (auto-tabulated)">
							{{-- One entry, not two: which weighing the grid reports is
							     the Nutritional Report control's answer, so a
							     coordinator who wants both does not have to open the
							     page twice. --}}
							<option value="bmi-report">BMI Report - Nutritional Assessment ({{ \App\Support\FeedingBeneficiarySummary::gradeRangeLabel() }})</option>
						</optgroup>
						{{-- Two master lists, two documents, both read off the roster
						     rather than typed: the beneficiary list is every learner
						     the class advisers enrolled; the qualified list names a
						     learner only once the Feeding Coordinator enrolled them. --}}
						<optgroup label="Master Lists (auto-filled)">
							<option value="feeding-beneficiaries">Feeding Program - Master List of Beneficiaries</option>
							<option value="feeding-masterlist">Feeding Program - Masterlist of Qualified Recipients</option>
						</optgroup>
						{{-- The narrative report is the coordinator's own account of
						     the programme, so the clinic's copy of this page leaves it
						     out. --}}
						@unless ($forClinic)
							<optgroup label="Feeding Program (hand-encoded)">
								<option value="feeding-narrative">Feeding Program - Narrative Report</option>
							</optgroup>
						@endunless
					</select>
				</div>
				<div id="reportPhaseField">
					<label class="selector-label" for="reportPhaseSelect">Nutritional Report</label>
					<select id="reportPhaseSelect" class="select selector-input" aria-label="Select which nutritional assessment to report">
						<option value="baseline">Baseline</option>
						<option value="endline">Endline</option>
						<option value="both">Both Baseline and Endline</option>
					</select>
				</div>
				<div id="reportPopulationField">
					<label class="selector-label" for="reportPopulationSelect">Learners</label>
					<select id="reportPopulationSelect" class="select selector-input" aria-label="Select which learners the report counts">
						<option value="all">All Learners</option>
						<option value="beneficiaries">Only Beneficiaries</option>
					</select>
				</div>
				<div id="gradeLevelField">
					<label class="selector-label" for="gradeLevelSelect">Grade Level <span class="muted">(auto-fill from adviser records)</span></label>
					<select id="gradeLevelSelect" class="select selector-input" aria-label="Select grade level to auto-fill">
						<option value="">All Grade Level</option>
						@forelse (($gradeOptions ?? []) as $gradeOption)
							<option value="{{ $gradeOption }}">{{ $gradeOption }}</option>
						@empty
							<option value="" disabled>No students on file yet</option>
						@endforelse
					</select>
				</div>
				<div id="sectionField">
					{{-- Cascades off the grade, because a section belongs to one:
					     offering every section in the school would let a
					     coordinator pick a pair that names nobody. --}}
					<label class="selector-label" for="sectionSelect">Section</label>
					<select id="sectionSelect" class="select selector-input" aria-label="Select section">
						<option value="">All Sections</option>
					</select>
				</div>
			</div>
		</section>

		<div class="empty-panel placeholder-panel" id="emptyStatePanel">
			Please select a form template to open the encoder.
		</div>

		@if ($forClinic)
			{{-- Filled with the chosen class's sheet, fetched from
			     ClinicClassMasterlistController::sheet. --}}
			<section class="sheet-wrap form-panel" id="classMasterlistPanel" data-template="class-masterlist" aria-live="polite"></section>
		@endif

		<section class="sheet-wrap form-panel" id="bmiBaselinePanel" data-template="bmi-report" data-phase="baseline">
			<div class="sheet-tools">
				<div class="sheet-btns">
					<button type="button" class="btn btn-secondary" data-download-excel>Download Excel</button>
					<button type="button" class="btn btn-ghost" id="printBmiBaselineBtn">Print Form</button>
				</div>
			</div>

			<div class="form-sheet">
				<div class="form-sheet-inner">
					<div class="report-head">
						@include('feedingcor-dashboard.partials.form-letterhead', ['addressField' => 'bmib_school_address'])
						<div class="report-banner">Baseline Nutritional Assessment (BMI) Report</div>
						<div class="report-sy">S.Y. <input type="text" class="inline-line-input" data-field="bmib_school_year" value="{{ $schoolYear }}" aria-label="School year"></div>
						<div class="report-scope" data-scope-line></div>
					</div>

					<div class="report-body">
						@foreach (\App\Support\FeedingBeneficiarySummary::GRADE_LEVELS as $grade)
							<div class="bmi-grade-block" data-grade="{{ $grade }}">
								<div class="grade-title">GRADE {{ $grade }} BMI</div>
								@include('feedingcor-dashboard.partials.bmi-table', ['prefix' => 'bmib_g' . $grade, 'editable' => false, 'values' => $bmiValues])
							</div>
						@endforeach

						<div class="bmi-grade-block" data-grade="overall">
							<div class="grade-title grade-title-overall">OVERALL BMI</div>
							@include('feedingcor-dashboard.partials.bmi-table', ['prefix' => 'bmib_overall', 'editable' => false, 'values' => $bmiValues])
						</div>

						{{-- The grids read as a picture, at the foot of the form and on the
						     printed copy: same columns, same numbers, same order. --}}
						@include('feedingcor-dashboard.partials.bmi-chart', ['phase' => 'baseline', 'prefix' => 'bmib'])
					</div>

					@include('feedingcor-dashboard.partials.bmi-signatories', ['prefix' => 'bmib'])
				</div>
			</div>
		</section>

		<section class="sheet-wrap form-panel" id="bmiFinalPanel" data-template="bmi-report" data-phase="endline">
			<div class="sheet-tools">
				<div class="sheet-btns">
					<button type="button" class="btn btn-secondary" data-download-excel>Download Excel</button>
					<button type="button" class="btn btn-ghost" id="printBmiFinalBtn">Print Form</button>
				</div>
			</div>

			<div class="form-sheet">
				<div class="form-sheet-inner">
					<div class="report-head">
						@include('feedingcor-dashboard.partials.form-letterhead', ['addressField' => 'bmif_school_address'])
						<div class="report-banner">Final Nutritional Assessment (BMI) Report</div>
						<div class="report-sy">S.Y. <input type="text" class="inline-line-input" data-field="bmif_school_year" value="{{ $schoolYear }}" aria-label="School year"></div>
						<div class="report-scope" data-scope-line></div>
					</div>

					<div class="report-body">
						@foreach (\App\Support\FeedingBeneficiarySummary::GRADE_LEVELS as $grade)
							<div class="bmi-grade-block" data-grade="{{ $grade }}">
								<div class="grade-title">GRADE {{ $grade }} BMI</div>
								@include('feedingcor-dashboard.partials.bmi-table', ['prefix' => 'bmif_g' . $grade, 'editable' => false, 'values' => $bmiValues])
							</div>
						@endforeach

						<div class="bmi-grade-block" data-grade="overall">
							<div class="grade-title grade-title-overall">OVERALL BMI</div>
							@include('feedingcor-dashboard.partials.bmi-table', ['prefix' => 'bmif_overall', 'editable' => false, 'values' => $bmiValues])
						</div>

						{{-- The grids read as a picture, at the foot of the form and on the
						     printed copy: same columns, same numbers, same order. --}}
						@include('feedingcor-dashboard.partials.bmi-chart', ['phase' => 'endline', 'prefix' => 'bmif'])
					</div>

					@include('feedingcor-dashboard.partials.bmi-signatories', ['prefix' => 'bmif'])
				</div>
			</div>
		</section>

		{{-- Not in the document at all for the clinic: a hidden panel would
		     still carry the coordinator's drafted report in its markup. --}}
		@unless ($forClinic)
		<section class="sheet-wrap form-panel" id="narrativePanel" data-template="feeding-narrative">
			<div class="sheet-tools">
				<div class="sheet-status" id="narrativeDraftStatus">Draft not saved yet.</div>
				<div class="sheet-btns">
					{{-- The figures are already computed; typing them out again beside
					     the grids is how a report ends up disagreeing with its own
					     tables. This writes the interpretation from them. --}}
					<button type="button" class="btn btn-secondary" id="generateNarrativeBtn">Generate Interpretation</button>
					<button type="button" class="btn btn-primary" id="saveNarrativeDraftBtn">Save Draft</button>
					<button type="button" class="btn btn-secondary" id="downloadNarrativePdfBtn">Download PDF</button>
					<button type="button" class="btn btn-ghost" id="printNarrativeBtn">Print Form</button>
					<button type="button" class="btn btn-warn" id="clearNarrativeDraftBtn">Clear</button>
				</div>
			</div>

			<div class="form-sheet">
				<div class="form-sheet-inner">
					<div class="report-head">
						@include('feedingcor-dashboard.partials.form-letterhead', ['addressField' => 'narr_school_address'])
						<div class="report-title-lines">Report on the Feeding Program of {{ $letterhead['school'] }} Funded by <input type="text" class="inline-line-input inline-wide" data-field="narr_funder" placeholder="Sponsor / Funding partner" aria-label="Funding partner"></div>
					</div>

					<div class="report-body">
						@foreach (['introduction' => 'Introduction', 'background' => 'Background and Rationale', 'implementation' => 'Implementation', 'results' => 'Results and Impact', 'conclusion' => 'Conclusion and Recommendation'] as $sectionKey => $sectionLabel)
							<div class="narrative-section">
								<div class="narrative-label">{{ $sectionLabel }}</div>
								{{-- The derived draft rides on the element rather than being
								     its value, so a saved draft always wins on load and the
								     coordinator can ask for the generated text explicitly. --}}
								<textarea class="narrative-textarea" data-field="narr_{{ $sectionKey }}"
									data-derived="{{ $narrative['narr_'.$sectionKey] ?? '' }}"
									placeholder="Write the {{ strtolower($sectionLabel) }} here..." aria-label="{{ $sectionLabel }}"></textarea>
							</div>
						@endforeach
					</div>

					<div class="foot-grid">
						<div class="foot-block">
							<div class="foot-label">Prepared by:</div>
							<input type="text" class="sign-input" data-field="narr_prepared_name" placeholder="Full name" aria-label="Prepared by name">
							<div class="foot-role">School Feeding Coordinator</div>
						</div>
						<div class="foot-block">
							<div class="foot-label">Noted by:</div>
							<input type="text" class="sign-input" data-field="narr_noted_name" placeholder="Full name" aria-label="Noted by name">
							<input type="text" class="foot-role-input" data-field="narr_noted_role" placeholder="{{ \App\Support\SchoolSignatories::HEAD_DESIGNATION }}" aria-label="Noted by designation">
						</div>
					</div>
				</div>
			</div>
		</section>
		@endunless

		{{-- The Masterlist of Qualified Recipients names a learner only once the
		     Feeding Coordinator has enrolled them, on the Dashboard or the
		     Beneficiaries tab: measuring into a qualifying status is not enough.
		     Its rows are read off the roster exactly as the list below's are. --}}
		<section class="sheet-wrap form-panel" id="masterlistPanel" data-template="feeding-masterlist">
			<div class="sheet-tools">
				<div class="sheet-status" id="mlDraftStatus">Draft not saved yet.</div>
				<div class="sheet-btns">
					<button type="button" class="btn btn-primary" id="saveMlDraftBtn">Save Draft</button>
					{{-- A list of learners leaves the system only with the roles
					     that answer for it; the Clinic Teacher prints it. --}}
					@unless ($forClinicTeacher)
						<button type="button" class="btn btn-secondary" data-download-excel>Download Excel</button>
					@endunless
					<button type="button" class="btn btn-ghost" id="printMlBtn">Print Form</button>
					<button type="button" class="btn btn-warn" id="clearMlDraftBtn">Clear</button>
				</div>
			</div>

			<div class="form-sheet">
				<div class="form-sheet-inner">
					<div class="report-head">
						@include('feedingcor-dashboard.partials.form-letterhead', ['addressField' => 'ml_school_address'])
						{{-- The title the export files this list under, read from the
						     one declaration so the form and the workbook cannot
						     head the same list two ways. --}}
						<div class="report-title-lines">{{ \App\Http\Controllers\FeedingMasterlistExportController::LISTS['beneficiaries'][0] }}</div>
						<div class="report-sy">S.Y. <input type="text" class="inline-line-input" data-field="ml_school_year" value="{{ $schoolYear }}" aria-label="School year"></div>
						<div class="report-scope" data-scope-line></div>
					</div>

					<table class="template-table" aria-label="Masterlist of feeding program recipients">
						<thead>
							<tr>
								<th class="num-col">No.</th>
								<th class="name-col">Name</th>
								<th class="grade-col">Grade</th>
								<th>Section</th>
								<th class="adviser-col">Class Adviser</th>
							</tr>
						</thead>
						<tbody id="mlTbody">
							@for ($row = 1; $row <= 20; $row++)
								<tr class="ml-row">
									<td class="num-col ml-num">{{ $row }}</td>
									<td class="ml-cell" data-ml="name"></td>
									<td class="ml-cell" data-ml="grade"></td>
									<td class="ml-cell" data-ml="section"></td>
									<td class="ml-cell" data-ml="adviser"></td>
								</tr>
							@endfor
						</tbody>
					</table>

					<div class="foot-grid">
						<div class="foot-block">
							<div class="foot-label">Prepared by:</div>
							<input type="text" class="sign-input" data-field="ml_prepared_name" placeholder="Full name" aria-label="Prepared by name">
							<div class="foot-role">Feeding Coordinator</div>
						</div>
						<div class="foot-block">
							<div class="foot-label">Noted by:</div>
							<input type="text" class="sign-input" data-field="ml_noted_name" placeholder="Full name" aria-label="Noted by name">
							<input type="text" class="foot-role-input" data-field="ml_noted_role" placeholder="{{ \App\Support\SchoolSignatories::HEAD_DESIGNATION }}" aria-label="Noted by designation">
						</div>
					</div>
				</div>
			</div>
		</section>

		{{-- The Master List of Beneficiaries: the learners the Feeding
		     Coordinator has enrolled, never the whole roster a class adviser
		     uploaded. The same sheet as the list above, with its own draft and
		     its own field prefix (mlb_), so saving one never overwrites the
		     other.

		     Neither list's rows can be typed into. They are the roster, redrawn
		     whenever it moves (the page polls the coordinator's pulse), as many
		     as it needs and never fewer than the form's twenty lines, and a
		     saved draft keeps only the address, year and signatures. A name
		     typed here would be a learner nobody enrolled. --}}
		<section class="sheet-wrap form-panel" id="beneficiariesPanel" data-template="feeding-beneficiaries">
			<div class="sheet-tools">
				<div class="sheet-status" id="mlbDraftStatus">Draft not saved yet.</div>
				<div class="sheet-btns">
					<button type="button" class="btn btn-primary" id="saveMlbDraftBtn">Save Draft</button>
					@unless ($forClinicTeacher)
						<button type="button" class="btn btn-secondary" data-download-excel>Download Excel</button>
					@endunless
					<button type="button" class="btn btn-ghost" id="printMlbBtn">Print Form</button>
					<button type="button" class="btn btn-warn" id="clearMlbDraftBtn">Clear</button>
				</div>
			</div>

			<div class="form-sheet">
				<div class="form-sheet-inner">
					<div class="report-head">
						@include('feedingcor-dashboard.partials.form-letterhead', ['addressField' => 'mlb_school_address'])
						<div class="report-title-lines">{{ \App\Http\Controllers\FeedingMasterlistExportController::BENEFICIARY_LIST_TITLE }}</div>
						<div class="report-sy">S.Y. <input type="text" class="inline-line-input" data-field="mlb_school_year" value="{{ $schoolYear }}" aria-label="School year"></div>
						<div class="report-scope" data-scope-line></div>
					</div>

					<table class="template-table" aria-label="Master list of feeding program beneficiaries">
						<thead>
							<tr>
								<th class="num-col">No.</th>
								<th class="name-col">Name</th>
								<th class="grade-col">Grade</th>
								<th>Section</th>
								<th class="adviser-col">Class Adviser</th>
							</tr>
						</thead>
						<tbody id="mlbTbody">
							@for ($row = 1; $row <= 20; $row++)
								<tr class="ml-row">
									<td class="num-col ml-num">{{ $row }}</td>
									<td class="ml-cell" data-ml="name"></td>
									<td class="ml-cell" data-ml="grade"></td>
									<td class="ml-cell" data-ml="section"></td>
									<td class="ml-cell" data-ml="adviser"></td>
								</tr>
							@endfor
						</tbody>
					</table>

					<div class="foot-grid">
						<div class="foot-block">
							<div class="foot-label">Prepared by:</div>
							<input type="text" class="sign-input" data-field="mlb_prepared_name" placeholder="Full name" aria-label="Prepared by name">
							<div class="foot-role">Feeding Coordinator</div>
						</div>
						<div class="foot-block">
							<div class="foot-label">Noted by:</div>
							<input type="text" class="sign-input" data-field="mlb_noted_name" placeholder="Full name" aria-label="Noted by name">
							<input type="text" class="foot-role-input" data-field="mlb_noted_role" placeholder="{{ \App\Support\SchoolSignatories::HEAD_DESIGNATION }}" aria-label="Noted by designation">
						</div>
					</div>
				</div>
			</div>
		</section>
	</div>
</div>
<script>
(() => {
	const templateSelect = document.getElementById('formTemplateSelect');
	const gradeLevelSelect = document.getElementById('gradeLevelSelect');
	const sectionSelect = document.getElementById('sectionSelect');
	const reportPhaseSelect = document.getElementById('reportPhaseSelect');
	const reportPhaseField = document.getElementById('reportPhaseField');
	const reportPopulationSelect = document.getElementById('reportPopulationSelect');
	const reportPopulationField = document.getElementById('reportPopulationField');
	const gradeLevelField = document.getElementById('gradeLevelField');
	const sectionField = document.getElementById('sectionField');
	const emptyStatePanel = document.getElementById('emptyStatePanel');
	// The clinic's Class Masterlist picker and the panel its sheet opens in.
	// Absent on the coordinator's copy of the page.
	const classSelect = document.getElementById('classMasterlistSelect');
	const classPanel = document.getElementById('classMasterlistPanel');
	const classSheetUrl = @json($forClinic ? route($forClinicTeacher ? 'dashboard.clinic-teacher.class-masterlist.sheet' : 'dashboard.school-nurse.class-masterlist.sheet') : null);
	// The School Year filter: each year's classes, and the all-classes download
	// that follows the year chosen.
	const classYearSelect = document.getElementById('classMasterlistYearSelect');
	const classesByYear = @json((object) ($classMasterlistClassesByYear ?? []));
	const classAllLink = document.getElementById('classMasterlistAllLink');

	// Adviser-entered students grouped by grade level (one grade per form).
	// Re-read by the live refresh below when the coordinator's pulse moves.
	let studentsByGrade = @json((object) ($studentsByGrade ?? []));
	// Each grade's own sections, so Section only ever offers what the chosen
	// grade actually runs.
	let sectionsByGrade = @json((object) ($sectionsByGrade ?? []));
	// The DepEd grid for each population the Learners control offers ('all',
	// 'beneficiaries'), counted server-side once for the whole school ('') and
	// once per section (`values`). Every field behind it is encrypted at rest,
	// so the counting cannot happen in SQL and must not happen twice — the grid,
	// the chart and the table view are all read from these same numbers.
	// `insights` is what each of those grids shows, in sentences, keyed exactly
	// as the value sets are: [set]['baseline'|'endline'][grid]. Written on the
	// server from the same numbers, so the insight and the bars cannot disagree.
	// Re-read by the live refresh below, so an enrolment reaches the report.
	let bmiReports = @json($bmiReports ?? []);
	const gradeLevels = @json(\App\Support\FeedingBeneficiarySummary::GRADE_LEVELS);
	// The chart's eleven columns and three rows, read from the one place that
	// declares them, so the picture and the grid can never fall out of step.
	const chartColumns = Object.keys(@json(\App\Support\BmiAssessmentReport::chartColumns()));
	const series = ['male', 'female', 'total'];

	// A clean scale for a count axis: the smallest 1, 2 or 5 × 10ⁿ STEP that
	// covers the tallest column in at most four intervals, so every gridline is
	// a whole multiple of one step. Mirrors BmiAssessmentReport::axisScale(),
	// which draws the first paint and the printed copy — keep the two in step.
	const axisScale = (peak) => {
		peak = Math.max(0, peak);
		let step = 1;
		while (Math.ceil(peak / step) > 4) {
			const magnitude = 10 ** Math.floor(Math.log10(step));
			const lead = Math.round(step / magnitude);
			step = lead === 1 ? 2 * magnitude : (lead === 2 ? 5 * magnitude : 10 * magnitude);
		}
		const intervals = Math.max(1, Math.ceil(peak / step));
		const ticks = [];
		for (let t = intervals; t >= 0; t--) {
			ticks.push(step * t);
		}
		return { max: step * intervals, ticks };
	};

	// On the school's clock, whatever the reading device is set to.
	const stamp = () => new Date().toLocaleString('en-US', {
		timeZone: @json(config('app.school_timezone')),
		year: 'numeric',
		month: 'short',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
	});

	const initDraftModule = ({ storageKey, fieldPrefix, statusId, saveId, clearId, printId }) => {
		const fields = Array.from(document.querySelectorAll(`[data-field^="${fieldPrefix}"]`));
		const statusNode = document.getElementById(statusId);
		const saveBtn = document.getElementById(saveId);
		const clearBtn = document.getElementById(clearId);
		const printBtn = document.getElementById(printId);

		const loadDraft = () => {
			try {
				const raw = window.localStorage.getItem(storageKey);
				if (!raw) {
					return;
				}
				const parsed = JSON.parse(raw);
				fields.forEach((field) => {
					const key = field.getAttribute('data-field');
					if (!key) {
						return;
					}
					field.value = typeof parsed[key] === 'string' ? parsed[key] : '';
				});
				if (statusNode) {
					statusNode.textContent = 'Draft loaded from local storage.';
				}
			} catch (_error) {
				if (statusNode) {
					statusNode.textContent = 'Unable to load existing draft.';
				}
			}
		};

		const saveDraft = () => {
			const payload = {};
			fields.forEach((field) => {
				const key = field.getAttribute('data-field');
				if (!key) {
					return;
				}
				payload[key] = String(field.value || '').trim();
			});
			window.localStorage.setItem(storageKey, JSON.stringify(payload));
			if (statusNode) {
				statusNode.textContent = `Draft saved on ${stamp()}.`;
			}
		};

		const clearDraft = () => {
			fields.forEach((field) => {
				field.value = '';
			});
			window.localStorage.removeItem(storageKey);
			if (statusNode) {
				statusNode.textContent = 'Draft cleared.';
			}
		};

		if (saveBtn) {
			saveBtn.addEventListener('click', saveDraft);
		}

		if (clearBtn) {
			clearBtn.addEventListener('click', clearDraft);
		}

		if (printBtn) {
			printBtn.addEventListener('click', () => window.print());
		}

		loadDraft();

		return { loadDraft, saveDraft, clearDraft };
	};

	const printPageStyle = document.getElementById('printPageStyle');
	const landscapeTemplates = ['bmi-report'];

	// ── The four filters, read in one place ───────────────────────────────
	// Grade and Section are scope: they decide which grid is on screen and
	// which children it counted. "Nutritional Report" decides which weighing
	// is reported — baseline, endline, or both side by side. "Learners" decides
	// whether the report counts the whole roll or the beneficiaries alone.
	const currentScope = () => ({
		grade: String(gradeLevelSelect ? gradeLevelSelect.value : ''),
		section: String(sectionSelect ? sectionSelect.value : ''),
		phase: String(reportPhaseSelect ? reportPhaseSelect.value : 'baseline'),
		population: String(reportPopulationSelect ? reportPopulationSelect.value : 'all'),
	});

	const reportFor = (scope) => bmiReports[scope.population] || bmiReports.all || {};

	// The control's own wording when the report is narrowed to beneficiaries.
	// Blank for All Learners, which is what the form counts unless it says so.
	const populationLabel = (scope) => {
		if (scope.population !== 'beneficiaries' || !reportPopulationSelect) {
			return '';
		}
		const chosen = reportPopulationSelect.options[reportPopulationSelect.selectedIndex];
		return chosen ? chosen.textContent.trim() : '';
	};

	// "Grade 7" -> "g7"; nothing (All Grade Levels) -> the OVERALL grid.
	const gradeKeyFor = (grade) => {
		const match = String(grade || '').match(/(\d{1,2})/);
		if (!match) {
			return 'overall';
		}
		return gradeLevels.includes(Number(match[1])) ? `g${match[1]}` : 'overall';
	};

	// The value set a scope reads. A section is counted on its own; anything
	// wider reads the whole-school set, whose per-grade grids are already the
	// grade's own figures.
	const valuesFor = (scope) => {
		const sets = reportFor(scope).values || {};
		if (scope.grade && scope.section) {
			const key = `${scope.grade} / ${scope.section}`;
			if (sets[key]) {
				return sets[key];
			}
		}
		return sets[''] || {};
	};

	const scopeLabel = (scope) => {
		const grade = scope.grade || 'All Grade Levels';
		const section = scope.section || 'All Sections';
		return `${grade} · ${section}`;
	};

	// The insight a scope reads, picked exactly as its value set is: a
	// section on its own, anything wider from the whole school — and the
	// chosen grade's grid, or OVERALL when no grade is chosen.
	const insightFor = (scope, phase) => {
		const insights = reportFor(scope).insights || {};
		const sectionKey = scope.grade && scope.section ? `${scope.grade} / ${scope.section}` : '';
		const set = (sectionKey && insights[sectionKey]) ? insights[sectionKey] : (insights[''] || {});
		return ((set[phase] || {})[gradeKeyFor(scope.grade)]) || [];
	};

	// What the insight names: who it counted when that is narrowed, then the
	// grade, the grade and section, or the whole school — never "All Sections",
	// which would read as a section.
	const insightScope = (scope) => {
		const where = !scope.grade
			? 'All Grade Levels'
			: (scope.section ? `${scope.grade} · ${scope.section}` : scope.grade);
		const population = populationLabel(scope);
		return population ? `${population} · ${where}` : where;
	};

	const autoGrowNarrative = (textarea) => {
		if (!textarea.offsetParent) {
			return;
		}
		textarea.style.height = 'auto';
		textarea.style.height = `${textarea.scrollHeight + 2}px`;
	};

	const autoGrowAllNarratives = () => {
		document.querySelectorAll('.narrative-textarea').forEach(autoGrowNarrative);
	};

	const syncSelectedTemplate = () => {
		if (!templateSelect || !emptyStatePanel) {
			return;
		}

		// A chosen form template, or else a chosen class's masterlist: the two
		// pickers clear each other, so one panel is on screen at a time.
		const selected = String(templateSelect.value || '')
			|| (classSelect && classSelect.value ? 'class-masterlist' : '');
		const scope = currentScope();
		let anyActive = false;
		document.querySelectorAll('.form-panel').forEach((panel) => {
			const phase = panel.getAttribute('data-phase');
			// A BMI panel is on screen when its template is chosen AND the
			// Nutritional Report control asked for its weighing. "Both" shows
			// the pair, one under the other, so a coordinator can read the two
			// weighings without opening the page twice.
			const phaseWanted = phase === null || scope.phase === 'both' || scope.phase === phase;
			const isActive = selected !== '' && panel.getAttribute('data-template') === selected && phaseWanted;
			panel.classList.toggle('active', isActive);
			anyActive = anyActive || isActive;
		});
		emptyStatePanel.style.display = anyActive ? 'none' : '';

		// The report's two controls only answer questions the BMI report asks:
		// the master lists name the enrolled roll whatever Learners is set to.
		[reportPhaseField, reportPopulationField].forEach((field) => {
			if (field) {
				field.style.display = selected === 'bmi-report' ? '' : 'none';
			}
		});

		if (printPageStyle) {
			const orientation = landscapeTemplates.includes(selected) ? 'landscape' : 'portrait';
			printPageStyle.textContent = `@page{size:A4 ${orientation};margin:10mm}`;
		}

		if (selected === 'feeding-narrative') {
			autoGrowAllNarratives();
		}

		masterlists.forEach((list) => {
			if (selected === list.template) {
				list.fill(scope);
			}
		});
	};

	// ── The grids and their charts, repainted from the precomputed sets ────
	// Nothing is recomputed here: the cells, the bars and the table view all
	// read the same server-counted numbers, so the picture and the form can
	// never report different children.
	const paintReports = () => {
		const scope = currentScope();
		const values = valuesFor(scope);
		const gradeKey = gradeKeyFor(scope.grade);
		const label = scopeLabel(scope);

		// Who signs the BMI report follows who it counts: Only Beneficiaries is
		// the feeding programme's, prepared by the Feeding Coordinator.
		const signedFor = scope.population === 'beneficiaries' ? 'beneficiaries' : 'all';
		document.querySelectorAll('[data-foot-for]').forEach((foot) => {
			foot.hidden = foot.getAttribute('data-foot-for') !== signedFor;
		});

		document.querySelectorAll('.bmi-input[data-field]').forEach((input) => {
			const key = input.getAttribute('data-field');
			if (!key || !(key in values)) {
				return;
			}
			const value = values[key];
			input.value = value === null || value === undefined ? '' : String(value);
		});

		// The scope printed on the form itself, so a filed copy says which
		// children it counted. Blank when nothing is narrowed. Only the report's
		// own sheets name the population: the master lists never count anybody
		// but the enrolled roll, whatever the control is set to.
		const population = populationLabel(scope);
		document.querySelectorAll('[data-scope-line]').forEach((node) => {
			if (population && node.closest('[data-template="bmi-report"]')) {
				node.textContent = `${population} · ${label}`;
				return;
			}
			node.textContent = (scope.grade || scope.section) ? label : '';
		});

		// ── The charts ────────────────────────────────────────────────
		// Each chart is a picture of the grid above it, so it is redrawn from
		// the very numbers just written into that grid: same eleven columns,
		// same three rows, same value set. Nothing is recomputed but the axis.
		document.querySelectorAll('[data-chart]').forEach((chart) => {
			const prefix = chart.getAttribute('data-chart-prefix');
			// Each chart keeps its own grid key — a chart under GRADE 8 BMI
			// draws Grade 8 whatever the filter is set to; the filter decides
			// which charts are on screen, not what they contain.
			const chartGrade = chart.getAttribute('data-chart-grade');
			const at = (sex, col) => Number(values[`${prefix}_${chartGrade}_${sex}_${col}`] || 0);

			let peak = 0;
			chartColumns.forEach((col) => {
				series.forEach((sex) => { peak = Math.max(peak, at(sex, col)); });
			});
			const axis = axisScale(peak);

			chart.querySelectorAll('[data-chart-group]').forEach((group) => {
				const col = group.getAttribute('data-chart-group');
				group.querySelectorAll('[data-chart-col]').forEach((column) => {
					const sex = column.getAttribute('data-chart-col');
					const value = at(sex, col);
					column.style.height = `${Math.round((value / axis.max) * 10000) / 100}%`;
					const figure = column.querySelector('[data-chart-figure]');
					// A zero prints no label: a row of noughts over an empty
					// axis is noise, and the grid above already says zero by
					// leaving the cell blank.
					if (figure) figure.textContent = value > 0 ? String(value) : '';
				});
			});

			// The axis is rebuilt, not relabelled: a different scale can want a
			// different number of intervals, and leaving the old rules in place
			// would draw four gaps labelled with five numbers.
			const yaxis = chart.querySelector('[data-chart-yaxis]');
			if (yaxis) {
				yaxis.innerHTML = axis.ticks
					.map((tick) => `<span class="chart-tick tnum">${tick}</span>`)
					.join('');
			}
			const rules = chart.querySelector('.chart-rules');
			if (rules) {
				rules.innerHTML = axis.ticks.map(() => '<i></i>').join('');
			}
		});

		// ── The insight under the charts ──────────────────────────────
		// All Grade Level describes the whole school; a grade describes that
		// grade; a grade and section describe that section — the same scope
		// the grid and the bars above it were just redrawn for.
		document.querySelectorAll('[data-insight]').forEach((box) => {
			const lines = insightFor(scope, box.getAttribute('data-insight-phase'));
			if (lines.length === 0) {
				return;
			}
			const scopeNode = box.querySelector('[data-insight-scope]');
			if (scopeNode) {
				scopeNode.textContent = insightScope(scope);
			}
			const list = box.querySelector('[data-insight-list]');
			if (list) {
				list.textContent = '';
				lines.forEach((line) => {
					const item = document.createElement('li');
					item.textContent = line;
					list.appendChild(item);
				});
			}
		});
	};

	// Section cascades off grade: a section belongs to one grade, so offering
	// the school's whole list would let a coordinator pick a pair that names
	// nobody. "All Grade Level" therefore offers no section either — the
	// master lists below it already name every grade's learners.
	const syncSectionOptions = (keep) => {
		if (!sectionSelect) {
			return;
		}

		const grade = String(gradeLevelSelect ? gradeLevelSelect.value : '');
		const sections = Array.isArray(sectionsByGrade[grade]) ? sectionsByGrade[grade] : [];

		sectionSelect.innerHTML = '';
		const all = document.createElement('option');
		all.value = '';
		all.textContent = 'All Sections';
		sectionSelect.appendChild(all);

		sections.forEach((section) => {
			const option = document.createElement('option');
			option.value = section;
			option.textContent = section;
			sectionSelect.appendChild(option);
		});

		sectionSelect.disabled = sections.length === 0;
		sectionSelect.value = keep && sections.includes(keep) ? keep : '';
	};

	// BMI Baseline / Final reports are tabulated server-side and rendered
	// read-only, so there is no client-side compute or draft here — only print.
	['printBmiBaselineBtn', 'printBmiFinalBtn'].forEach((id) => {
		const btn = document.getElementById(id);
		if (btn) {
			btn.addEventListener('click', () => window.print());
		}
	});

	// --- The two master lists: read off the roster, never typed ---
	//
	// The school keeps two master lists, and they are two documents. Each names
	// a learner only once the Feeding Coordinator has enrolled them. Which list
	// a learner is written on is the server's decision (`lists` on each roster
	// row), so this module only draws what it is told — same sheet, same rows,
	// same draft mechanics, one copy.
	//
	// The rows are the roster and nothing else: plain text, redrawn on every
	// open, filter change and roster refresh, and as many as the list needs —
	// never fewer than the form's twenty ruled lines. A name typed here would
	// be a learner nobody enrolled, so there is nowhere to type one, and a
	// saved draft keeps only what is written around the table (the address,
	// the school year and the signatures), never yesterday's roll.
	const mlBaseRowCount = 20;

	// Adviser-entered learners for one grade, as the server grouped them.
	const gradeStudents = (grade) => (Array.isArray(studentsByGrade[grade]) ? studentsByGrade[grade] : []);

	// Every covered grade in order, so an unfiltered masterlist reads Grade 7
	// first and Grade 10 last rather than in whatever order the roster came back.
	const orderedGrades = () => Object.keys(studentsByGrade).sort((a, b) => {
		const na = Number((a.match(/(\d{1,2})/) || [])[1] || 0);
		const nb = Number((b.match(/(\d{1,2})/) || [])[1] || 0);
		return na - nb || a.localeCompare(b);
	});

	// "All Grade Level" means every grade, not "no grade": a coordinator who
	// has not narrowed to one grade wants all of them, in grade order.
	const learnersFor = (scope, template) => {
		const grades = scope.grade ? [scope.grade] : orderedGrades();

		return grades
			.flatMap((grade) => gradeStudents(grade))
			.filter((student) => student && Array.isArray(student.lists) && student.lists.includes(template))
			.filter((student) => scope.section === '' || student.section === scope.section);
	};

	const initMasterlist = ({ template, tbodyId, statusId, saveId, clearId, printId, storageKey, fieldPrefix, loadedLabel, emptyLabel }) => {
		const tbody = document.getElementById(tbodyId);
		const statusNode = document.getElementById(statusId);
		// What a draft holds: the fields written around the table. The rows
		// carry no data-field, so no draft can pin a name.
		const draftFields = () => Array.from(document.querySelectorAll(`[data-field^="${fieldPrefix}"]`));
		const rows = () => (tbody ? Array.from(tbody.querySelectorAll('.ml-row')) : []);

		const say = (message) => {
			if (statusNode) {
				statusNode.textContent = message;
			}
		};

		// Exactly as many ruled lines as the list needs, and never fewer than
		// the form's twenty. Only the difference is added or removed, so a
		// refresh of a long roster does not rebuild it.
		const sizeRows = (needed) => {
			const current = rows();
			if (current.length > needed) {
				current.slice(needed).forEach((row) => row.remove());
				return;
			}

			const firstRow = current[0];
			if (!firstRow || current.length === needed) {
				return;
			}

			const added = document.createDocumentFragment();
			for (let number = current.length + 1; number <= needed; number++) {
				const row = firstRow.cloneNode(true);
				const numCell = row.querySelector('.ml-num');
				if (numCell) {
					numCell.textContent = String(number);
				}
				row.querySelectorAll('[data-ml]').forEach((cell) => {
					cell.textContent = '';
				});
				added.appendChild(row);
			}
			tbody.appendChild(added);
		};

		// The learners the server put on this list, in the scope the filters name.
		const fill = (scope) => {
			if (!tbody) {
				return;
			}

			const learners = learnersFor(scope, template);
			sizeRows(Math.max(mlBaseRowCount, learners.length));

			rows().forEach((row, index) => {
				const student = learners[index] || null;
				row.querySelectorAll('[data-ml]').forEach((cell) => {
					const value = student ? student[cell.getAttribute('data-ml')] : '';
					cell.textContent = value === null || value === undefined ? '' : String(value);
				});
			});

			const where = scopeLabel(scope);
			say(learners.length > 0
				? `Loaded ${learners.length} ${loadedLabel} — ${where}.`
				: `${emptyLabel} ${where}.`);
		};

		const saveDraft = () => {
			const values = {};
			draftFields().forEach((field) => {
				values[field.getAttribute('data-field')] = String(field.value || '').trim();
			});

			try {
				window.localStorage.setItem(storageKey, JSON.stringify({ values }));
				say(`Draft saved on ${stamp()}.`);
			} catch (_error) {
				say('Unable to save the draft.');
			}
		};

		// A draft saved while the rows could still be typed also carries row
		// values and a row count; neither has anywhere to go now, so only the
		// fields around the table are read back.
		const loadDraft = () => {
			try {
				const raw = window.localStorage.getItem(storageKey);
				if (!raw) {
					return;
				}

				const parsed = JSON.parse(raw);
				const values = parsed && typeof parsed.values === 'object' && parsed.values !== null ? parsed.values : {};
				draftFields().forEach((field) => {
					const value = values[field.getAttribute('data-field')];
					if (typeof value === 'string') {
						field.value = value;
					}
				});
				say('Draft loaded from local storage.');
			} catch (_error) {
				say('Unable to load existing draft.');
			}
		};

		// Clears what was written around the table, never the roll itself.
		const clearDraft = () => {
			draftFields().forEach((field) => {
				field.value = '';
			});
			try {
				window.localStorage.removeItem(storageKey);
			} catch (_error) {
				// Storage is unavailable, so there was no draft to remove.
			}
			say('Draft cleared.');
		};

		const saveBtn = document.getElementById(saveId);
		if (saveBtn) {
			saveBtn.addEventListener('click', saveDraft);
		}

		const clearBtn = document.getElementById(clearId);
		if (clearBtn) {
			clearBtn.addEventListener('click', clearDraft);
		}

		const printBtn = document.getElementById(printId);
		if (printBtn) {
			printBtn.addEventListener('click', () => window.print());
		}

		loadDraft();

		return { template, fill };
	};

	const masterlists = [
		// The learners the Feeding Coordinator has enrolled.
		initMasterlist({
			template: 'feeding-beneficiaries',
			tbodyId: 'mlbTbody',
			statusId: 'mlbDraftStatus',
			saveId: 'saveMlbDraftBtn',
			clearId: 'clearMlbDraftBtn',
			printId: 'printMlbBtn',
			storageKey: 'feeding_masterlist_beneficiaries_draft_v1',
			fieldPrefix: 'mlb_',
			loadedLabel: 'enrolled beneficiary(ies)',
			emptyLabel: 'No students enrolled by the Feeding Coordinator for',
		}),
		// Only the learners the Feeding Coordinator has enrolled.
		initMasterlist({
			template: 'feeding-masterlist',
			tbodyId: 'mlTbody',
			statusId: 'mlDraftStatus',
			saveId: 'saveMlDraftBtn',
			clearId: 'clearMlDraftBtn',
			printId: 'printMlBtn',
			storageKey: 'feeding_masterlist_draft_v1',
			fieldPrefix: 'ml_',
			loadedLabel: 'enrolled recipient(s)',
			emptyLabel: 'No students enrolled by the Feeding Coordinator for',
		}),
	];

	// Baseline / Final BMI reports: a specific grade shows only that grade's
	// table (Overall hidden too); "All Grade Level" (empty) shows every grade.
	const filterBmiGrades = (gradeValue) => {
		const match = String(gradeValue || '').match(/(\d{1,2})/);
		const wanted = match ? match[1] : null;
		document.querySelectorAll('.bmi-grade-block').forEach((block) => {
			const grade = block.getAttribute('data-grade');
			block.style.display = (wanted === null || grade === wanted) ? '' : 'none';
		});
	};

	// One entry point for every filter, so the grid, the chart, the printed
	// scope line and both masterlists can never be looking at different children.
	const applyFilters = () => {
		const scope = currentScope();
		filterBmiGrades(scope.grade);
		paintReports();
		masterlists.forEach((list) => list.fill(scope));
	};

	const narrativeDraft = initDraftModule({
		storageKey: 'feeding_narrative_report_draft_v1',
		fieldPrefix: 'narr_',
		statusId: 'narrativeDraftStatus',
		saveId: 'saveNarrativeDraftBtn',
		clearId: 'clearNarrativeDraftBtn',
		printId: 'printNarrativeBtn',
	});

	// ── The derived interpretation ────────────────────────────────────────
	// Every paragraph is written on the server from the same figures the grids
	// above are drawn from, so the sentence and the table cannot disagree. It
	// fills the form only when the coordinator asks, and only over sections
	// they have not already written — hand-typed work is never overwritten.
	const narrativeAreas = Array.from(document.querySelectorAll('.narrative-textarea[data-derived]'));
	const generateNarrativeBtn = document.getElementById('generateNarrativeBtn');

	if (generateNarrativeBtn) {
		generateNarrativeBtn.addEventListener('click', () => {
			let filled = 0;
			narrativeAreas.forEach((area) => {
				const derived = area.getAttribute('data-derived') || '';
				if (derived === '' || String(area.value || '').trim() !== '') {
					return;
				}
				area.value = derived;
				autoGrowNarrative(area);
				filled++;
			});

			const status = document.getElementById('narrativeDraftStatus');
			if (status) {
				status.textContent = filled === 0
					? 'Every section already has text. Clear a section to draft it from the figures.'
					: `${filled} section(s) drafted from the recorded figures. Edit, then save the draft.`;
			}
		});
	}

	// ── The downloads: a workbook per form, the narrative as a PDF ────────
	// The file is the form on screen. What is sent is only what the server
	// cannot know: which form, its four filters, and the words typed around
	// the tables (address, school year, signatories, the narrative). Never a
	// figure or a learner — those are re-read on the server from the same
	// roster this page was painted from. A plain form post, so the browser
	// saves the file and the page stays exactly as it is.
	const downloadUrl = @json(route($forClinic ? $clinicFormsRoute.'.download' : 'dashboard.feedingcor-sbfp-forms.download'));
	const narrativePdfUrl = @json($forClinic ? null : route('dashboard.feedingcor-sbfp-forms.narrative-pdf'));
	const csrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

	const typedFields = (panels) => {
		const fields = {};
		panels.forEach((panel) => {
			panel.querySelectorAll('[data-field]:not(.bmi-input)').forEach((field) => {
				fields[field.getAttribute('data-field')] = String(field.value || '');
			});
		});
		return fields;
	};

	const postDownload = (url, params, fields) => {
		const form = document.createElement('form');
		form.method = 'POST';
		form.action = url;
		form.hidden = true;
		const add = (name, value) => {
			const input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			form.appendChild(input);
		};
		add('_token', csrfToken);
		Object.entries(params).forEach(([name, value]) => add(name, value));
		Object.entries(fields).forEach(([name, value]) => add(`fields[${name}]`, value));
		document.body.appendChild(form);
		form.submit();
		form.remove();
	};

	document.querySelectorAll('[data-download-excel]').forEach((button) => {
		button.addEventListener('click', () => {
			const template = String(templateSelect ? templateSelect.value : '');
			if (template === '') {
				return;
			}
			const scope = currentScope();
			const panels = Array.from(document.querySelectorAll(`.form-panel[data-template="${template}"]`));
			postDownload(downloadUrl, {
				template,
				phase: scope.phase,
				population: scope.population,
				grade: scope.grade,
				section: scope.section,
			}, typedFields(panels));
		});
	});

	const downloadNarrativePdfBtn = document.getElementById('downloadNarrativePdfBtn');
	const narrativePanel = document.getElementById('narrativePanel');
	if (downloadNarrativePdfBtn && narrativePanel && narrativePdfUrl) {
		downloadNarrativePdfBtn.addEventListener('click', () => {
			postDownload(narrativePdfUrl, {}, typedFields([narrativePanel]));
		});
	}

	// ── The clinic's Class Masterlist ─────────────────────────────────────
	// The chosen class's sheet, rendered on the server from the same model the
	// workbook is written from, and swapped into its panel. A slower answer
	// for a class no longer chosen is dropped.
	let classSheetTicket = 0;
	const classSheetFailed = () => {
		classPanel.innerHTML = '';
		const note = document.createElement('div');
		note.className = 'empty-panel';
		note.textContent = 'This class masterlist could not be loaded. Choose the class again.';
		classPanel.appendChild(note);
	};

	const loadClassSheet = async () => {
		if (!classSelect || !classPanel || !classSheetUrl) {
			return;
		}
		const ticket = ++classSheetTicket;
		const chosen = String(classSelect.value || '');
		if (chosen === '') {
			classPanel.innerHTML = '';
			classPanel.classList.remove('is-loading');
			return;
		}
		classPanel.classList.add('is-loading');
		try {
			const year = classYearSelect ? String(classYearSelect.value || '') : '';
			const response = await fetch(`${classSheetUrl}?class=${encodeURIComponent(chosen)}&school_year=${encodeURIComponent(year)}`, {
				headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
				credentials: 'same-origin',
				cache: 'no-store',
			});
			const html = response.ok ? await response.text() : null;
			if (ticket !== classSheetTicket) {
				return;
			}
			if (html === null) {
				classSheetFailed();
				return;
			}
			// Server-rendered Blade, every value escaped there.
			classPanel.innerHTML = html;
		} catch (_error) {
			if (ticket === classSheetTicket) {
				classSheetFailed();
			}
		} finally {
			if (ticket === classSheetTicket) {
				classPanel.classList.remove('is-loading');
			}
		}
	};

	if (classSelect) {
		classSelect.addEventListener('change', () => {
			if (classSelect.value !== '' && templateSelect) {
				templateSelect.value = '';
			}
			syncSelectedTemplate();
			loadClassSheet();
		});
	}

	// A new year lists that year's classes; the class chosen stays chosen
	// when the year has it, and its sheet is read again for that year.
	if (classYearSelect && classSelect) {
		classYearSelect.addEventListener('change', () => {
			const year = String(classYearSelect.value || '');
			const classes = Array.isArray(classesByYear[year]) ? classesByYear[year] : [];
			const kept = classes.includes(classSelect.value) ? classSelect.value : '';

			classSelect.replaceChildren();
			const prompt = document.createElement('option');
			prompt.value = '';
			prompt.textContent = 'Choose a class...';
			classSelect.appendChild(prompt);
			if (classes.length === 0) {
				const none = document.createElement('option');
				none.value = '';
				none.disabled = true;
				none.textContent = 'No classes on file for this year';
				classSelect.appendChild(none);
			}
			classes.forEach((value) => {
				const option = document.createElement('option');
				option.value = value;
				option.textContent = value.replace(' / ', ' - ');
				classSelect.appendChild(option);
			});
			classSelect.value = kept;

			if (classAllLink) {
				const url = new URL(classAllLink.href, window.location.href);
				url.searchParams.set('school_year', year);
				classAllLink.href = url.toString();
			}

			syncSelectedTemplate();
			loadClassSheet();
		});
	}

	if (classPanel) {
		classPanel.addEventListener('click', (event) => {
			if (event.target.closest('[data-print-class-masterlist]')) {
				window.print();
			}
		});
	}

	if (templateSelect) {
		templateSelect.addEventListener('change', () => {
			if (templateSelect.value !== '' && classSelect && classSelect.value !== '') {
				classSelect.value = '';
				loadClassSheet();
			}
			syncSelectedTemplate();
		});
	}

	if (gradeLevelSelect) {
		gradeLevelSelect.addEventListener('change', () => {
			syncSectionOptions('');
			applyFilters();
		});
	}

	if (sectionSelect) {
		sectionSelect.addEventListener('change', applyFilters);
	}

	if (reportPhaseSelect) {
		reportPhaseSelect.addEventListener('change', syncSelectedTemplate);
	}

	if (reportPopulationSelect) {
		reportPopulationSelect.addEventListener('change', applyFilters);
	}

	document.querySelectorAll('.narrative-textarea').forEach((textarea) => {
		textarea.addEventListener('input', () => autoGrowNarrative(textarea));
	});

	window.addEventListener('beforeprint', autoGrowAllNarratives);

	// -- Live roster ---------------------------------------------------------
	// A class masterlist an adviser uploads, or a learner the coordinator
	// enrols on the Dashboard or the Beneficiaries tab, moves the coordinator's
	// pulse (a stamp, no personal information). Only then is the roster re-read
	// and the BMI report and both master lists redrawn from it, so the forms
	// follow the roster without a reload. Checked again the moment the tab is
	// looked at.
	//
	// Each reader polls the pulse its own screens already read, and re-reads
	// the roster under its own path; the server stamps the roster with that
	// same pulse, so the two are always compared like with like.
	const pulseUrl = @json($forClinic ? route('workspace.pulse') : route('dashboard.feedingcor.metrics.pulse'));
	const rosterUrl = @json($forClinic ? route($clinicFormsRoute.'.roster') : route('dashboard.feedingcor-sbfp-forms.roster'));
	let rosterStamp = @json($rosterStamp ?? '');
	let rosterChecking = false;

	const getJson = async (url) => {
		const response = await fetch(url, {
			headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
			credentials: 'same-origin',
			cache: 'no-store',
		});
		return response.ok ? response.json() : null;
	};

	// A grade that reaches the roll after the first paint joins the control;
	// the coordinator's choice is kept either way.
	const syncGradeOptions = () => {
		if (!gradeLevelSelect) {
			return;
		}
		const present = new Set(Array.from(gradeLevelSelect.options).map((option) => option.value));
		orderedGrades().forEach((grade) => {
			if (present.has(grade)) {
				return;
			}
			const option = document.createElement('option');
			option.value = grade;
			option.textContent = grade;
			gradeLevelSelect.appendChild(option);
		});
		Array.from(gradeLevelSelect.options).forEach((option) => {
			if (option.value === '' && option.disabled && orderedGrades().length > 0) {
				option.remove();
			}
		});
	};

	const refreshRoster = async () => {
		if (rosterChecking || document.hidden) {
			return;
		}
		rosterChecking = true;
		try {
			const pulse = await getJson(pulseUrl);
			if (!pulse || !pulse.stamp || pulse.stamp === rosterStamp) {
				return;
			}
			const roster = await getJson(rosterUrl);
			if (!roster) {
				return;
			}
			rosterStamp = roster.stamp || pulse.stamp;
			studentsByGrade = roster.studentsByGrade || {};
			sectionsByGrade = roster.sectionsByGrade || {};
			bmiReports = roster.bmiReports || bmiReports;
			syncGradeOptions();
			syncSectionOptions(sectionSelect ? sectionSelect.value : '');
			paintReports();
			const scope = currentScope();
			masterlists.forEach((list) => list.fill(scope));
			// An open class masterlist follows the roster too.
			if (classSelect && classSelect.value !== '') {
				loadClassSheet();
			}
		} catch (_error) {
			// A missed poll is simply tried again on the next tick.
		} finally {
			rosterChecking = false;
		}
	};

	window.setInterval(refreshRoster, 20000);
	document.addEventListener('visibilitychange', () => {
		if (!document.hidden) {
			refreshRoster();
		}
	});

	syncSectionOptions('');
	// The first paint is the whole school, which is what the server rendered —
	// so the grid on screen and the grid in the markup start out the same.
	filterBmiGrades('');
	paintReports();
	syncSelectedTemplate();
})();
</script>
{{-- One readout for every chart on this page. Included here rather than
     inside a chart partial: these panels are re-rendered by the live pulse,
     and a partial that carried its own tooltip would inject a second copy of
     it — same id, same script — on every refresh. The listeners are delegated
     from the document, so marks the refresh brings in are covered anyway. --}}
@include('partials.chart-tooltip')
@if ($forClinic)
	@include('partials.nurse-page-transition')
@else
	@include('partials.role-page-transition')
@endif
</body>
</html>
