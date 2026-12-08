<?php

/*
 * The test cases in docs/test-cases.md, each with the automated tests that
 * exercise its function: `TestClass::method`, in tests/Feature or tests/Unit.
 *
 * This is the instrument behind ISO/IEC 25023 FCp-1-G (functional coverage)
 * and FAp-1-G (functional appropriateness per role): `php artisan
 * quality:functional` runs these tests and counts a case as working only when
 * every test named for it passes (docs/iso25010-evaluation.md §2.1).
 * TestCaseCatalogueTest fails when a case in the document is missing here, a
 * case here is missing from the document, or a test named here does not exist.
 *
 * Logging in and out is one route for every role, so those cases share their
 * tests.
 */

$signIn = [
    'PerSchoolAccountTest::login_with_a_single_school_account_signs_in_directly',
    'SessionLifecycleTest::signing_in_starts_a_new_session',
];

$signOut = [
    'SessionLifecycleTest::signing_out_takes_the_roster_with_it',
    'SecurityTestCasesTest::sec_05_after_logging_out_back_and_edit_lead_to_the_login',
];

return [
    // ── 1. School Nurse ──────────────────────────────────────────────────
    'SN-01' => [...$signIn, 'SchoolNurseDashboardTest::the_dashboard_greets_the_nurse_and_shows_the_school_and_year', 'SchoolNurseDashboardTest::the_side_menu_renders_the_full_nav_and_the_user_card'],
    'SN-02' => ['PerSchoolAccountTest::login_rejects_a_wrong_password_even_when_multiple_accounts_exist', 'SessionLifecycleTest::a_failed_sign_in_leaves_the_session_as_it_was'],
    'SN-03' => ['PenetrationTest::an_unknown_username_reads_the_same_as_a_wrong_password'],
    'SN-04' => ['AnnouncementTest::school_nurse_can_post_an_announcement', 'AnnouncementTest::every_role_dashboard_shows_the_announcement', 'AnnouncementTest::announcement_requires_title_and_body'],
    'SN-05' => ['AnnouncementArchiveTest::the_board_shows_at_most_the_board_limit', 'AnnouncementArchiveTest::the_board_says_when_it_is_holding_notices_back'],
    'SN-06' => ['AnnouncementArchiveTest::the_nurse_can_archive_an_announcement_and_it_survives', 'AnnouncementArchiveTest::an_archived_announcement_leaves_every_dashboard', 'AnnouncementArchiveTest::the_nurse_can_restore_an_archived_announcement'],
    'SN-07' => ['AnnouncementTest::school_nurse_can_delete_an_announcement_from_their_own_school', 'AnnouncementArchiveTest::an_archived_announcement_can_still_be_deleted'],
    'SN-08' => ['NurseHealthRecordsPageTest::the_records_table_and_profile_modal_both_render', 'NurseHealthRecordsPageTest::the_profile_tabs_match_the_requested_set_and_order'],
    'SN-09' => ['NurseHealthRecordsPageTest::filter_chips_are_built_from_the_roster_actually_on_file', 'NurseHealthRecordsPageTest::the_status_filter_reads_the_health_status_column', 'NurseLearnerSearchTest::the_search_embeds_the_schools_roster'],
    'SN-10' => ['ConsultationProfileStackTest::opening_the_consultation_dialog_does_not_close_the_profile', 'ConsultationProfileStackTest::the_learner_is_still_filled_in_and_locked', 'ConsultationProfileStackTest::escape_closes_only_the_dialog_while_it_is_stacked', 'ConsultationProfileStackTest::the_back_button_still_closes_the_profile'],
    'SN-11' => ['MedicineInventoryUsageTest::a_medicine_given_during_a_consultation_comes_off_the_stock'],
    'SN-12' => ['MedicineInventoryUsageTest::dispensing_more_than_the_stock_saves_nothing_at_all'],
    'SN-13' => ['ConsultationPhotoTest::the_nurse_can_attach_a_photo_to_a_consultation', 'ConsultationPhotoTest::the_image_is_encrypted_at_rest', 'ConsultationPhotoTest::another_schools_consultation_is_refused'],
    'SN-14' => ['StudentVitalSignsRoleTest::the_nurse_can_record_vital_signs', 'StudentVitalSignsRoleTest::the_advisers_form_shows_vital_signs_and_never_asks_for_them'],
    'SN-15' => ['StudentIncidentReportTest::the_form_is_charted_in_fdar', 'StudentIncidentReportTest::the_nurse_can_chart_an_incident', 'StudentIncidentReportTest::the_adviser_reads_the_nurses_chart'],
    'SN-16' => ['StudentIncidentReportTest::a_future_incident_is_refused'],
    'SN-17' => ['HealthAssessmentPagesTest::submitted_assessment_is_visible_to_the_nurse', 'NurseAssessmentQueueFilterTest::a_filtered_row_still_opens_its_own_learners_form', 'SchoolNurseDashboardTest::editing_a_completed_record_reopens_the_one_form_and_updates_in_place'],
    'SN-18' => ['ParentalConsentFormTest::deworming_succeeds_when_valid_consent_is_on_file', 'ParentalConsentFormTest::deworming_is_blocked_when_no_consent_is_on_file', 'ParentalConsentFormTest::deworming_is_blocked_via_direct_api_call_when_no_consent', 'ParentalConsentFormTest::deworming_not_given_is_always_allowed_without_consent'],
    'SN-19' => ['NurseDataVisualizationTest::the_charts_draw_this_schools_records', 'NurseDataVisualizationTest::an_unweighed_learner_is_not_measured_and_never_normal', 'NurseDataVisualizationTest::a_grade_filter_moves_every_chart', 'NurseDataVisualizationTest::the_charts_carry_no_learner_names'],
    'SN-20' => ['MedicineExpiryAndReceiptTest::a_medicine_can_be_added_with_an_expiry', 'MedicineExpiryAndReceiptTest::a_delivery_raises_the_stock_and_is_logged', 'SchoolClockTest::a_medicine_can_be_received_today'],
    'SN-21' => ['MedicineInventoryUsageTest::usage_is_read_from_the_dispensing_log', 'MedicineInventoryUsageTest::an_empty_log_recommends_nothing'],
    'SN-22' => ['NurseFeedingProgramCardsTest::the_nurse_reads_the_coordinators_five_cards', 'FeedingProgramPageTest::the_nurses_page_offers_no_way_to_record_enrol_or_remove'],
    'SN-23' => ['NurseConsentListTest::the_form_page_reads_back_what_the_adviser_confirmed', 'NurseConsentListTest::the_clinic_reads_and_cannot_write', 'HealthConsentFormTest::nurse_sees_signed_forms_but_not_drafts'],
    'SN-24' => ['StudentMedicalDocumentTest::the_school_nurse_and_clinic_staff_upload_the_same_way_the_adviser_does', 'StudentMedicalDocumentTest::the_adviser_and_the_nurse_each_see_what_the_other_uploaded', 'StudentMedicalDocumentTest::deleting_a_document_removes_the_row_and_the_stored_file'],
    'SN-25' => [...$signOut, 'SchoolNurseDashboardTest::signing_out_from_the_side_menu_still_posts_a_csrf_protected_form'],

    // ── 2. Clinic Staff ──────────────────────────────────────────────────
    'CS-01' => [...$signIn, 'ClinicStaffWorkspaceTest::the_clinic_staff_dashboard_renders_on_the_lusog_system', 'ClinicStaffWorkspaceTest::the_headline_figures_are_no_longer_hardcoded'],
    'CS-02' => ['ClinicStaffWorkspaceTest::test_clinic_staff_keeps_its_own_rail_on_shared_pages', 'ClinicStaffWorkspaceTest::test_the_breadcrumb_names_the_signed_in_role'],
    'CS-03' => ['ClinicStaffWorkspaceTest::the_nurses_feeding_program_page_is_refused_to_clinic_staff', 'RoleBoundaryTest::a_page_renders_for_its_own_roles_and_no_others'],
    'CS-04' => ['ClinicTeacherRoleTest::clinic_staff_dispense_paracetamol_and_nothing_else', 'ClinicTeacherRoleTest::the_clinic_staff_dialog_disables_everything_but_paracetamol', 'MedicineInventoryUsageTest::clinic_staff_dispense_paracetamol_only_through_a_consultation'],
    'CS-05' => ['ClinicTeacherRoleTest::clinic_staff_dispense_paracetamol_and_nothing_else', 'MedicineInventoryUsageTest::clinic_staff_dispense_paracetamol_only_through_a_consultation'],
    'CS-06' => ['MedicineExpiryAndReceiptTest::receiving_is_scoped_to_the_clinic_and_the_school', 'MedicineExpiryAndReceiptTest::the_inventory_page_offers_receive_per_row'],
    'CS-07' => ['StudentMedicalDocumentTest::the_school_nurse_and_clinic_staff_upload_the_same_way_the_adviser_does', 'StudentMedicalDocumentTest::an_upload_records_the_desk_that_filed_it', 'NurseHealthRecordsPageTest::both_clinic_roles_get_the_documents_tab'],
    'CS-08' => ['StudentIncidentReportTest::clinic_staff_file_a_report_and_cannot_withdraw'],
    'CS-09' => $signOut,
    'CS-10' => ['ConsultationEditTest::clinic_staff_get_an_edit_button_on_the_log_and_their_dashboard', 'ConsultationEditTest::saving_changes_the_visit_and_keeps_who_recorded_it', 'ConsultationEditTest::the_audit_entry_names_only_what_changed_with_its_old_value'],
    'CS-11' => ['ConsultationEditTest::a_visit_with_a_medicine_keeps_its_learner_and_its_stock'],

    // ── 3. Class Adviser ─────────────────────────────────────────────────
    'CA-01' => [...$signIn, 'AdviserDashboardOverviewTest::dashboard_shows_real_needs_attention_and_stats', 'AdviserRedesignedPagesTest::every_redesigned_adviser_page_renders_with_the_shared_sidebar', 'AdviserRedesignedPagesTest::the_deworming_request_page_is_gone_from_the_adviser_side'],
    'CA-02' => ['AdviserRosterPersistenceTest::the_full_student_entry_is_persisted_to_the_database', 'AdviserClassScopeTest::an_adviser_can_still_enrol_and_re_edit_their_own_learner', 'BmiForAgeClassificationTest::the_enrolment_form_stores_the_who_classification'],
    'CA-03' => ['MeasurementPlausibilityTest::a_card_without_its_lrn_or_weight_is_refused_and_saves_nothing', 'AdviserReviewBeforeSubmitTest::validation_reveals_the_sheet_holding_the_first_invalid_field'],
    'CA-04' => ['AdviserRosterPersistenceTest::the_roster_reappears_after_the_session_is_lost'],
    'CA-05' => ['AdviserClassScopeTest::the_dashboard_roster_holds_only_the_advisers_own_class', 'AdviserClassScopeTest::an_adviser_cannot_open_a_learner_from_another_section'],
    'CA-06' => ['AdviserMyStudentsTest::the_student_profile_page_is_read_only_and_keeps_the_shared_sidebar', 'AdviserMyStudentsTest::the_profile_page_carries_the_tabs_and_their_read_only_data'],
    'CA-07' => ['StudentPhotoTest::the_adviser_can_set_a_learners_photo', 'StudentPhotoTest::the_nurse_and_clinic_staff_can_see_it_but_not_change_it'],
    'CA-08' => ['StudentIncidentReportTest::the_adviser_cannot_file_or_withdraw', 'StudentIncidentReportTest::the_advisers_panel_renders_read_only', 'StudentIncidentReportTest::the_adviser_reads_the_nurses_chart'],
    'CA-09' => ['StudentVitalSignsRoleTest::the_adviser_still_encodes_height_and_weight', 'BmiForAgeClassificationTest::the_enrolment_form_stores_the_who_classification'],
    'CA-10' => ['AdviserEndlineMeasurementTest::the_adviser_reads_the_endline_and_cannot_edit_it', 'AdviserEndlineMeasurementTest::the_adviser_cannot_record_an_endline'],
    'CA-11' => ['HealthConsentFormTest::adviser_creates_a_draft_prefilled_from_the_student_record', 'HealthConsentFormTest::sending_requires_at_least_one_service', 'HealthConsentFormTest::sending_locks_the_adviser_section_and_generates_a_parent_token'],
    'CA-12' => ['ConsentFormTemplateTest::the_document_carries_the_sulat_pahibalo_heading_and_fields', 'ConsentFormTemplateTest::every_service_on_the_paper_form_is_offered', 'ConsentFormTemplateTest::the_three_consent_answers_are_offered_in_the_paper_forms_wording', 'ConsentFormTemplateTest::other_illnesses_is_a_sibling_of_the_allergy_heading_not_a_kind_of_allergy', 'ConsentFormTemplateTest::the_form_heads_the_two_government_seals_and_not_the_apps_own_logo', 'ConsentFormTemplateTest::the_letter_is_signed_by_this_schools_own_head'],
    'CA-13' => ['HealthConsentFormTest::adviser_can_mark_a_signed_form_as_reviewed'],
    'CA-14' => ['ConsentFormScanTest::a_scan_returns_a_draft_and_saves_nothing'],
    'CA-15' => ['ParentalConsentFormTest::class_adviser_can_upload_consent_for_student_in_their_class'],
    'CA-16' => ['ParentalConsentFormTest::class_adviser_cannot_upload_consent_for_student_outside_their_class'],
    'CA-17' => ['MedicalCertificateTest::class_adviser_can_upload_for_student_in_their_class', 'MedicalCertificateTest::condition_with_certificate_is_verified', 'MedicalCertificateTest::school_nurse_can_download_certificates', 'MedicalCertificateTest::class_adviser_cannot_download_certificates', 'MedicalCertificateTest::files_over_5mb_are_rejected'],
    'CA-18' => ['HealthAssessmentPagesTest::adviser_index_lists_students_with_assessment_status', 'HealthAssessmentPagesTest::submitted_assessment_is_visible_to_the_nurse'],
    'CA-19' => ['AdviserStudentImportTest::a_class_masterlist_enrols_its_learners', 'AdviserStudentImportTest::a_row_that_fails_a_check_is_skipped_and_reported_by_line', 'AdviserStudentImportTest::an_existing_learner_is_left_as_is_and_a_colleagues_learner_is_not_added', 'AdviserStudentImportTest::a_masterlist_for_another_section_is_refused_and_nothing_is_enrolled'],
    'CA-20' => ['AdviserFeedingStatusTest::it_derives_eligibility_program_state_and_attendance_rate', 'AdviserFeedingStatusTest::a_qualified_learner_nobody_enrolled_is_not_counted_as_enrolled'],
    'CA-21' => ['AnnouncementTest::every_role_dashboard_shows_the_announcement', 'AnnouncementTest::only_school_nurse_sees_the_post_button', 'AnnouncementTest::other_roles_cannot_post_an_announcement', 'AnnouncementArchiveTest::other_roles_cannot_archive_or_restore'],
    'CA-22' => $signOut,

    // ── 4. School Head ───────────────────────────────────────────────────
    'SH-01' => [...$signIn, 'SchoolHeadDashboardTest::all_four_tabs_render_on_the_shared_role_sidebar', 'SchoolHeadDashboardTest::dashboard_renders_with_no_learners'],
    'SH-02' => ['SchoolHeadOversightTest::the_executive_summary_gathers_every_programme', 'SchoolHeadDashboardTest::program_overview_reports_real_records_not_a_fixed_schedule', 'SchoolHeadDashboardTest::an_unmeasured_learner_is_never_counted_as_normal'],
    'SH-03' => ['SchoolHeadOversightTest::the_scope_filters_move_every_panel_together', 'SchoolHeadOversightTest::a_narrowed_roster_narrows_the_clinic_figures_with_it'],
    'SH-04' => ['SchoolHeadRoleTest::every_write_endpoint_outside_the_allowed_list_is_forbidden', 'SchoolHeadRoleTest::every_write_route_is_named_so_it_can_be_allow_listed', 'SchoolHeadRoleTest::the_refusal_is_a_403_for_json_callers_too'],
    'SH-05' => ['SchoolHeadRoleTest::the_feeding_program_tab_draws_the_cycle_from_recorded_sessions', 'SchoolHeadRoleTest::the_feeding_program_tab_offers_no_way_to_change_a_mark'],
    'SH-06' => ['SchoolHeadRoleTest::a_report_opens_as_the_deped_form_it_exports_as', 'SchoolHeadRoleTest::health_reports_lists_only_the_two_assessments'],
    'SH-07' => ['SchoolHeadRoleTest::an_unfinished_weighing_cannot_be_exported', 'SchoolHeadRoleTest::an_unmeasured_learner_blocks_the_baseline_export'],
    'SH-08' => ['SchoolHeadRoleTest::the_masterlist_filters_combine', 'SchoolHeadRoleTest::not_measured_is_a_real_filter_answer_and_never_reads_as_normal', 'SchoolHeadRoleTest::the_masterlist_has_no_edit_control_anywhere'],
    'SH-09' => ['SchoolHeadOversightTest::the_health_tab_never_renders_a_learners_name_or_treatment'],
    'SH-10' => ['SchoolHeadConsentServicesTest::the_tab_offers_every_health_service_as_a_filter', 'SchoolHeadConsentServicesTest::filtering_to_a_service_lists_only_the_learners_consented_for_it', 'SchoolHeadConsentServicesTest::a_refusal_or_an_unanswered_letter_authorises_nothing'],
    'SH-11' => ['SchoolHeadConsentServicesTest::the_head_can_open_one_signed_form', 'SchoolHeadConsentServicesTest::an_unsigned_form_cannot_be_opened'],
    'SH-12' => ['SchoolHeadOversightTest::stock_state_is_judged_against_each_medicines_own_threshold', 'SchoolHeadOversightTest::the_inventory_tab_offers_no_way_to_receive_or_dispense'],
    'SH-13' => ['SchoolHeadRoleTest::the_masterlist_exports_the_filtered_list_as_a_workbook', 'SchoolHeadOversightTest::the_consent_export_is_a_workbook_scoped_to_this_school', 'SchoolHeadOversightTest::the_inventory_export_is_a_workbook'],
    'SH-14' => ['SchoolHeadRoleTest::every_role_can_sign_in_over_a_stale_school_head_session'],
    'SH-15' => [...$signOut, 'SchoolHeadRoleTest::signing_out_is_still_allowed'],

    // ── 5. Feeding Coordinator ───────────────────────────────────────────
    'FC-01' => [...$signIn, 'FeedingCoordinatorDashboardTest::dashboard_renders_with_learners', 'FeedingCoordinatorTabsTest::the_forms_tab_is_titled_nutritional_health_status_report'],
    'FC-02' => ['FeedingEnrollmentTest::enrolling_a_learner_makes_them_a_beneficiary', 'FeedingEnrollmentTest::re_enrolling_an_enrolled_learner_does_not_move_their_enrolment_date', 'FeedingEnrollmentTest::the_dashboard_offers_the_enrol_action_and_its_modal'],
    'FC-03' => ['FeedingEnrollmentTest::a_learner_who_does_not_qualify_cannot_be_enrolled', 'FeedingBeneficiaryCardsTest::an_unqualified_learner_is_listed_with_no_enroll_action'],
    'FC-04' => ['FeedingRecordAttendanceTest::the_marks_are_confirmed_before_they_are_saved', 'FeedingRecordAttendanceTest::saving_writes_one_confirmed_mark_per_learner_and_gates_the_period', 'FeedingRecordAttendanceTest::a_remark_is_kept_for_an_absence_and_dropped_for_a_present_learner', 'FeedingExcusedAbsenceTest::an_excused_absence_is_excluded_from_the_rate_on_both_sides'],
    'FC-05' => ['FeedingRecordAttendanceTest::an_unmarked_learner_is_not_written_as_absent', 'FeedingAttendanceTabTest::an_unmarked_beneficiary_is_never_counted_absent'],
    'FC-06' => ['FeedingRecordAttendanceTest::a_recorded_mark_can_be_changed_the_same_day', 'FeedingRecordAttendanceTest::a_past_day_is_closed_whether_or_not_it_was_recorded', 'FeedingAttendanceTabTest::a_session_recorded_today_can_still_be_edited'],
    'FC-07' => ['FeedingRecordAttendanceTest::a_weekend_session_is_refused', 'FeedingAttendanceTabTest::a_weekend_offers_no_way_to_record', 'FeedingAttendanceTabTest::a_date_outside_the_active_program_is_refused'],
    'FC-08' => ['FeedingAttendanceTabTest::the_filters_narrow_the_sheet', 'FeedingAttendanceTabTest::the_attendance_filter_reads_this_sessions_marks', 'FeedingAttendanceTabTest::choosing_a_mark_drops_the_other_count_column', 'FeedingAttendanceTabTest::the_history_view_lists_every_feeding_day'],
    'FC-09' => ['FeedingAttendanceTabTest::a_learners_name_opens_their_attendance_history'],
    'FC-10' => ['FeedingAttendanceImportTest::uploaded_sheet_flags_low_attendance_learners_and_records_sessions', 'FeedingAttendanceImportTest::a_name_the_adviser_never_registered_is_skipped_and_never_rendered', 'FeedingAttendanceImportTest::signature_block_rows_are_excluded'],
    'FC-11' => ['FeedingAttendanceScanTest::a_scanned_sheet_records_present_and_absent_marks', 'FeedingAttendanceScanTest::an_unclear_mark_is_stored_as_null_and_queued_for_review', 'FeedingAttendanceScanTest::the_photo_is_purged_once_every_mark_is_confirmed'],
    'FC-12' => ['FeedingAtRiskTabTest::the_header_carries_the_program_the_year_and_the_school_thresholds', 'FeedingAtRiskTabTest::confirming_the_record_at_day_seven_flags_the_learner_for_follow_up', 'FeedingBeneficiaryCardsTest::the_at_risk_card_names_the_schools_own_rule'],
    'FC-13' => ['FeedingAtRiskTabTest::a_follow_up_is_recorded_scoped_encrypted_and_audited', 'FeedingAtRiskTabTest::a_resolved_follow_up_closes_the_flag_and_never_touches_enrolment'],
    'FC-14' => ['FeedingBeneficiaryCardsTest::the_five_cards_count_the_enrolled_roll_by_status_attendance_and_risk', 'FeedingBeneficiaryCardsTest::the_view_tabs_count_exactly_what_each_view_lists', 'FeedingBeneficiaryCardsTest::attendance_reads_as_nothing_rather_than_zero_before_the_first_session', 'FeedingBeneficiaryCardsTest::the_beneficiaries_tab_and_the_dashboard_report_the_same_programme'],
    'FC-15' => ['FeedingExcusedAbsenceTest::removing_a_beneficiary_takes_them_off_the_active_list_with_a_reason', 'FeedingExcusedAbsenceTest::a_removal_needs_a_reason', 'FeedingExcusedAbsenceTest::a_removed_learner_returns_to_the_waiting_list_and_can_be_re_enrolled'],
    'FC-16' => ['FeedingBeneficiaryCardsTest::the_masterlist_exports_as_the_deped_form_in_a_workbook', 'FeedingBeneficiaryCardsTest::the_masterlist_export_carries_the_letterhead_with_both_seals', 'FeedingBeneficiaryCardsTest::print_masterlist_is_the_same_form_set_for_paper'],
    'FC-17' => ['FeedingAttendanceTabTest::the_export_produces_the_schools_xlsx_template', 'FeedingAttendanceTabTest::the_exported_sheet_carries_the_whole_deped_form'],
    'FC-18' => ['SbfpFormDownloadTest::the_narrative_drafts_only_the_sections_left_empty', 'FeedingExcusedAbsenceTest::the_narrative_reports_a_missing_endline_as_missing_not_as_zero'],
    'FC-19' => ['FeedingBmiReportTest::the_grid_is_counted_per_section_as_well_as_per_grade', 'FeedingBmiReportTest::the_insight_under_the_charts_follows_the_grade_and_section_filter', 'FeedingBmiReportTest::the_grade_level_control_offers_only_the_grades_the_programme_covers', 'SbfpFormDownloadTest::a_grade_and_section_narrow_the_grid_as_on_the_page'],
    'FC-20' => $signOut,
    'FC-21' => ['AdviserEndlineMeasurementTest::the_coordinators_endline_saves_once_the_cycle_is_complete', 'AdviserEndlineMeasurementTest::an_early_endline_is_refused_even_if_the_form_is_bypassed', 'AdviserEndlineMeasurementTest::endline_is_refused_without_a_baseline', 'FeedingBeneficiaryProfileTest::the_coordinator_edits_the_endline_once_the_cycle_is_complete'],

    // ── 6. Clinic Teacher ────────────────────────────────────────────────
    'CT-01' => [...$signIn, 'ClinicTeacherRoleTest::the_clinic_teachers_dashboard_is_the_clinic_dashboard_in_its_own_rail', 'ClinicTeacherRoleTest::every_clinic_screen_opens_for_a_clinic_teacher', 'ClinicTeacherRoleTest::the_shared_clinic_screens_name_the_clinic_teacher_in_the_breadcrumb'],
    'CT-02' => ['ClinicTeacherRoleTest::a_clinic_teacher_can_dispense_paracetamol_and_the_stock_drops', 'ClinicTeacherRoleTest::the_dialog_lists_the_whole_shelf_and_disables_what_this_role_may_not_give'],
    'CT-03' => ['ClinicTeacherRoleTest::a_crafted_request_cannot_dispense_anything_but_paracetamol', 'ClinicTeacherRoleTest::a_refused_dispense_records_nothing', 'RxNormAllergyCheckTest::a_clinic_teacher_cannot_post_another_medicine'],
    'CT-04' => ['RxNormAllergyCheckTest::a_clinic_teacher_is_blocked_by_a_paracetamol_allergy', 'RxNormAllergyCheckTest::an_unmatched_allergy_naming_paracetamol_still_blocks_a_clinic_teacher', 'RxNormAllergyCheckTest::a_clinic_teacher_gives_paracetamol_to_a_learner_with_no_allergy'],
    'CT-05' => ['ClinicTeacherRoleTest::a_clinic_teacher_reads_the_inventory', 'ClinicTeacherRoleTest::a_clinic_teacher_is_offered_no_way_to_change_the_stock', 'ClinicTeacherRoleTest::the_stock_write_endpoints_refuse_a_clinic_teacher'],
    'CT-06' => ['StudentVitalSignsRoleTest::the_clinic_teacher_can_record_vital_signs'],
    'CT-07' => ['StudentIncidentReportTest::the_clinic_teacher_can_chart_an_incident', 'IncidentReportFormTest::a_clinic_teachers_report_is_prepared_for_the_school_nurse_and_keeps_its_charter', 'StudentIncidentReportTest::the_clinic_teacher_can_edit_the_nurses_report_and_is_named_for_it', 'StudentIncidentReportTest::the_clinic_teacher_cannot_withdraw_a_report'],
    'CT-08' => ['ClinicTeacherRoleTest::the_feeding_programme_page_is_read_only_for_a_clinic_teacher', 'FeedingProgramPageTest::the_clinic_teacher_reads_the_page_without_the_flag'],
    'CT-09' => ['ClassMasterlistDownloadTest::ml_03_the_clinic_teacher_is_shown_no_download_and_every_link_is_blocked'],
    'CT-10' => ['NurseFormsAndTemplatesTest::the_clinic_teacher_reads_the_nurses_copy_in_their_own_rail'],
    'CT-11' => ['ClinicTeacherRoleTest::another_role_cannot_open_the_clinic_teachers_dashboard'],
    'CT-12' => $signOut,

    // ── 7. Super Admin ───────────────────────────────────────────────────
    'SA-01' => ['SuperAdminTest::it_is_called_the_super_admin', 'SystemAdminPagesTest::the_admin_sign_in_renders_and_still_signs_in', 'SystemAdminPagesTest::the_control_center_renders_every_section_on_the_theme'],
    'SA-02' => ['SystemAdminPagesTest::the_admin_sign_in_renders_and_still_signs_in', 'PenetrationTest::the_admin_sign_in_is_rate_limited', 'PenetrationTest::the_public_default_admin_password_opens_nothing_in_production'],
    'SA-03' => ['SecurityTestCasesTest::sec_03_another_roles_page_opened_by_its_address_is_refused', 'RoleBoundaryTest::a_page_renders_for_its_own_roles_and_no_others'],
    'SA-04' => ['DavaoCityNationalHighSchoolTest::an_approved_account_signs_in_to_its_own_school_and_sees_only_its_learners', 'SchoolAdminTest::the_system_admins_work_on_a_schools_accounts_is_in_that_schools_trail'],
    'SA-05' => ['SuperAdminTest::it_declines_a_request_and_no_account_is_made'],
    'SA-06' => ['PenetrationTest::an_account_the_admin_creates_has_a_password', 'PerSchoolAccountTest::the_same_username_can_hold_one_account_per_school', 'NewAccountOpenSchoolYearTest::the_control_center_does_not_create_an_adviser_on_a_closed_section'],
    'SA-07' => ['FeedingAtRiskThresholdTest::the_system_admin_sets_and_clears_a_schools_threshold', 'FeedingAtRiskThresholdTest::the_system_admin_sets_and_clears_a_schools_observation_window', 'FeedingAtRiskThresholdTest::a_threshold_change_is_audited', 'FeedingAtRiskThresholdTest::an_out_of_range_threshold_is_rejected'],
    'SA-08' => ['SystemAdminPagesTest::the_audit_trail_renders_on_the_theme_with_its_filters', 'AuditTrailTest::only_the_system_admin_can_open_the_audit_trail_viewer', 'AuditLogImmutabilityTest::the_system_admin_sees_each_entrys_seal', 'AuditLogImmutabilityTest::the_database_refuses_an_update_from_any_query'],
    'SA-09' => $signOut,
    'SA-10' => ['SuperAdminTest::it_sees_every_school_and_narrows_the_page_to_one'],
    'SA-11' => ['SuperAdminTest::it_appoints_a_school_admin_from_the_control_center', 'SuperAdminTest::it_lists_each_schools_admin_and_the_schools_without_one'],
    'SA-12' => ['SuperAdminTest::it_removes_a_school_admin_whose_open_session_then_ends', 'SuperAdminTest::only_a_school_admin_account_can_be_removed_and_only_by_the_super_admin'],

    // ── 8. School Admin ──────────────────────────────────────────────────
    'AD-01' => ['SchoolAdminTest::it_signs_in_at_the_admin_sign_in_as_its_own_school', 'SchoolAdminTest::the_school_sign_in_takes_it_to_the_control_center_too'],
    'AD-02' => ['SchoolAdminTest::a_wrong_password_and_an_unknown_username_read_the_same', 'SchoolAdminTest::another_roles_account_does_not_open_the_admin_sign_in'],
    'AD-03' => ['SchoolAdminTest::the_control_center_shows_only_its_own_school', 'SchoolAdminTest::the_other_schools_admin_sees_none_of_davao_citys_accounts_either', 'SuperAdminTest::a_school_admin_has_no_filter_and_no_school_admins_section'],
    'AD-04' => ['SchoolAdminTest::it_decides_its_own_schools_requests_and_no_others'],
    'AD-05' => ['SchoolAdminTest::an_account_it_creates_belongs_to_its_school_whatever_is_posted'],
    'AD-06' => ['SchoolAdminTest::it_sets_its_own_schools_feeding_policy_and_no_others'],
    'AD-07' => ['SchoolAdminTest::it_keeps_its_own_schools_calendar_and_cannot_sync_holidays'],
    'AD-08' => ['SchoolAdminTest::its_audit_trail_holds_only_its_own_schools_entries', 'SchoolAdminTest::account_entries_are_filed_under_the_accounts_school_not_the_browsers'],
    'AD-09' => ['SchoolAdminTest::only_the_system_admin_appoints_a_school_admin', 'SuperAdminTest::only_a_school_admin_account_can_be_removed_and_only_by_the_super_admin'],
    'AD-10' => ['SchoolAdminTest::it_changes_its_own_password_in_settings', 'UserSettingsTest::a_person_can_change_their_own_password', 'UserSettingsTest::the_change_is_audited_without_recording_the_password'],
    'AD-11' => ['SchoolAdminTest::without_a_school_it_is_signed_out', 'SuperAdminTest::it_removes_a_school_admin_whose_open_session_then_ends'],
    'AD-12' => $signOut,

    // ── 9. Cross-role and public flows ───────────────────────────────────
    'XC-01' => ['AccountRequestConstraintsTest::test_the_form_offers_only_the_registration_schools', 'InstitutionRegistrationTest::scoped_role_registers_successfully_with_valid_institution', 'NewAccountOpenSchoolYearTest::registration_does_not_offer_a_section_closed_this_school_year'],
    'XC-02' => ['InstitutionSectionCatalogTest::the_catalogs_own_spelling_is_what_gets_stored'],
    'XC-03' => ['PerSchoolAccountTest::login_with_accounts_in_two_schools_requires_a_school_choice', 'PerSchoolAccountTest::login_with_a_selected_school_signs_into_that_schools_account'],
    'XC-04' => ['HealthConsentFormTest::parent_can_open_the_form_via_token_without_logging_in', 'HealthConsentFormTest::parent_submission_requires_consent_choice_and_signature', 'HealthConsentFormTest::parent_submission_records_consent_and_locks_further_edits', 'EncryptionAtRestTest::consent_form_identity_and_signature_are_ciphertext'],
    'XC-05' => ['HealthConsentFormTest::an_unknown_consent_link_is_not_found_and_names_nobody'],
    'XC-06' => ['SecurityTestCasesTest::sec_04_a_form_without_its_csrf_token_is_refused', 'PenetrationTest::a_forged_cross_site_form_is_refused_in_production'],
    'XC-07' => ['MultiSchoolSeparationTest::ms_07_school_as_inventory_and_consent_records_are_not_visible_at_demo_school_b', 'StudentMedicalDocumentTest::an_adviser_cannot_upload_for_a_learner_from_another_school', 'ConsultationPhotoTest::another_schools_consultation_is_refused', 'SchoolHeadConsentServicesTest::another_schools_form_is_refused'],
    'XC-08' => ['EncryptionAtRestTest::student_health_data_is_ciphertext_in_the_database', 'EncryptionAtRestTest::consultation_details_and_diagnoses_are_ciphertext', 'EncryptionAtRestTest::uploaded_files_are_stored_encrypted_and_served_decrypted'],
    'XC-09' => ['AuditTrailTest::viewing_a_sensitive_page_is_audited_with_actor_and_ip'],
    'XC-10' => [...$signOut, 'SessionLifecycleTest::signing_in_starts_a_new_session'],
    'XC-11' => ['StudentPromotionSchoolYearTest::promoting_a_student_creates_a_new_years_row_without_touching_last_years_data', 'StudentPromotionSchoolYearTest::a_learner_from_last_year_cannot_be_re_encoded_through_the_form', 'StudentPromotionSchoolYearTest::health_conditions_carry_forward_across_promotion'],
    'XC-12' => ['SecurityTestCasesTest::sec_06_wrong_passwords_are_limited', 'PenetrationTest::guessing_passwords_locks_the_username_even_before_the_right_one', 'PenetrationTest::spraying_one_password_over_many_usernames_is_stopped'],
    'XC-13' => ['UserSettingsTest::a_person_can_change_their_own_password', 'UserSettingsTest::the_change_is_audited_without_recording_the_password', 'UserSettingsTest::the_current_password_must_match', 'UserSettingsTest::every_roles_rail_links_to_settings'],
];
