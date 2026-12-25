<?php

namespace App\Enums;

/**
 * Every auditable event, as `subject.action`. The part after the dot is
 * stored separately as `audit_logs.action`, so a log can be filtered by
 * one exact event or by a verb across subjects.
 *
 * Adding a case here is all a future module needs to start recording a
 * new kind of event — the admin filter options are derived from it.
 */
enum AuditEvent: string
{
    case AuthLogin = 'auth.login';
    case AuthLogout = 'auth.logout';
    case AuthLoginFailed = 'auth.login_failed';
    case AuthLoginBlocked = 'auth.login_blocked';
    case AuthLockout = 'auth.lockout';
    case AuthPasswordReset = 'auth.password_reset';
    case AuthPasskeyLogin = 'auth.passkey_login';
    case AuthPasskeyRegistered = 'auth.passkey_registered';
    case AuthPasskeyRemoved = 'auth.passkey_removed';
    case SessionEnded = 'auth.session_ended';
    case DatabaseBackupDownloaded = 'system.backup_downloaded';
    case DatabaseBackupCreated = 'system.backup_created';
    case DatabaseBackupFailed = 'system.backup_failed';
    case DatabaseBackupDeleted = 'system.backup_deleted';
    case LogsPruned = 'system.logs_pruned';
    case LeaveCreditsPurged = 'system.leave_credits_purged';
    // Development: a Super Administrator deleted the ticked test data.
    case TestDataReset = 'system.test_data_reset';
    case ScheduledTaskPaused = 'system.task_paused';
    case ScheduledTaskResumed = 'system.task_resumed';
    case ScheduledTaskRun = 'system.task_run';
    case FailedJobsRetried = 'system.failed_jobs_retried';

    case UserCreated = 'user.created';
    case UsersImported = 'user.imported';
    case UserUpdated = 'user.updated';
    case UserStatusChanged = 'user.status_changed';
    case UserRolesChanged = 'user.roles_changed';
    case UserPasswordResetSent = 'user.password_reset_sent';
    case UserPasswordChanged = 'user.password_changed';
    case UserPasswordSet = 'user.password_set';

    case RoleCreated = 'role.created';
    case RoleUpdated = 'role.updated';
    case RolePermissionsChanged = 'role.permissions_changed';

    case OrganizationalUnitCreated = 'organizational_unit.created';
    case OrganizationalUnitUpdated = 'organizational_unit.updated';
    case OrganizationalUnitStatusChanged = 'organizational_unit.status_changed';

    // The Services directory was removed (3.0.0-beta.2); these stay so
    // entries already in the audit log still read.
    case ServiceCreated = 'service.created';
    case ServiceUpdated = 'service.updated';
    case ServiceStatusChanged = 'service.status_changed';
    case ServiceCategoryCreated = 'service_category.created';
    case ServiceCategoryUpdated = 'service_category.updated';
    case ServiceCategoryStatusChanged = 'service_category.status_changed';

    case ApplicationCreated = 'application.created';
    case ApplicationUpdated = 'application.updated';
    case ApplicationStatusChanged = 'application.status_changed';
    case ApplicationDeleted = 'application.deleted';
    case ApiTokenCreated = 'api_token.created';
    case ApiTokenRevoked = 'api_token.revoked';
    case ApplicationListingsChanged = 'application.listings_changed';
    case ApplicationMaintenanceStarted = 'application.maintenance_started';
    case ApplicationMaintenanceUpdated = 'application.maintenance_updated';
    case ApplicationMaintenanceEnded = 'application.maintenance_ended';
    case ApplicationHubConnected = 'application.hub_connected';
    case ApplicationHubDisconnected = 'application.hub_disconnected';
    case ApplicationRoleCreated = 'application.role_created';
    case ApplicationRoleUpdated = 'application.role_updated';
    case ApplicationRoleStatusChanged = 'application.role_status_changed';
    case ApplicationRoleDeleted = 'application.role_deleted';
    case ApplicationAccessGranted = 'application.access_granted';
    case ApplicationAccessChanged = 'application.access_changed';
    case ApplicationAccessRevoked = 'application.access_revoked';
    // Hub Links Sync: a system's links to IMIS people fixed; a name override added or removed.
    case HubLinksSynced = 'hub_links.synced';
    case HubLinkOverrideChanged = 'hub_links.override_changed';

    // HR-1. `viewed` is the Data Privacy Act access trail: recorded each
    // time someone other than the employee opens their record.
    case EmployeeCreated = 'employee.created';
    case EmployeeUpdated = 'employee.updated';
    case EmployeeViewed = 'employee.viewed';
    // The HR dashboard analytics (names, birthdays, ages); once a day per viewer.
    case HrDashboardViewed = 'employee.hr_dashboard_viewed';
    // The Age & Service roster (everyone's birthday and age); once a day per viewer.
    case AgeAndServiceViewed = 'employee.age_and_service_viewed';
    // HR-1b: assignment history. Metadata names the office move, if any.
    case EmployeeAssignmentRecorded = 'employee_assignment.recorded';
    case EmployeeAssignmentUpdated = 'employee_assignment.updated';
    case EmployeeAssignmentDeleted = 'employee_assignment.deleted';
    // HR-4 plantilla.
    case PlantillaItemCreated = 'plantilla_item.created';
    case PlantillaItemUpdated = 'plantilla_item.updated';
    case PlantillaItemAbolished = 'plantilla_item.abolished';
    case PlantillaItemRestored = 'plantilla_item.restored';
    case PlantillaAppointed = 'plantilla_appointment.appointed';
    case PlantillaPastRecorded = 'plantilla_appointment.past_recorded';
    case PlantillaStepIncrement = 'plantilla_appointment.step_increment';
    case PlantillaVacated = 'plantilla_appointment.vacated';
    case PlantillaAppointmentCorrected = 'plantilla_appointment.corrected';
    case PlantillaAppointmentRemoved = 'plantilla_appointment.removed';
    // Non-plantilla staff (casual, contractual, Job Order, Contract of Service): their contracts / appointments.
    case NonPlantillaContractRecorded = 'non_plantilla_contract.recorded';
    case NonPlantillaContractUpdated = 'non_plantilla_contract.updated';
    case NonPlantillaContractRemoved = 'non_plantilla_contract.removed';
    // Plantilla items that only ever held non-plantilla staff, taken off the plantilla (ids in metadata).
    case PlantillaNonPlantillaItemsRemoved = 'plantilla_item.non_plantilla_removed';
    // `imis:link-plantilla`: staff linked to new items from their accounts (counts in metadata).
    case PlantillaLinkedFromAccounts = 'plantilla_appointment.linked_from_accounts';
    // Items and links completed from the plantilla spreadsheet (item ids in metadata).
    case PlantillaSheetApplied = 'plantilla_item.sheet_applied';
    // `imis:import-plantilla`: the certified Plantilla of Personnel workbook (ids touched, by kind, in metadata).
    case PlantillaImported = 'plantilla_item.imported';
    // HR-4 positions. Metadata counts the plantilla items adjusted.
    case PositionCreated = 'position.created';
    case PositionUpdated = 'position.updated';
    case PositionDeleted = 'position.deleted';
    case PositionsAddedFromStaff = 'position.added_from_staff';
    case SalaryScheduleSaved = 'salary_schedule.saved';
    case SalaryScheduleDeleted = 'salary_schedule.deleted';
    // HR-5: HR opening or printing someone's Service Record.
    case ServiceRecordViewed = 'service_record.viewed';
    case ServiceRecordPrinted = 'service_record.printed';
    case ServiceRecordLineAdded = 'service_record.line_added';
    case ServiceRecordLineUpdated = 'service_record.line_updated';
    case ServiceRecordLineRemoved = 'service_record.line_removed';
    // HR-6a leave foundations.
    case LeaveTypeSaved = 'leave_type.saved';
    case HolidaySaved = 'holiday.saved';
    case HolidayDeleted = 'holiday.deleted';
    case LeaveSettingsUpdated = 'leave_settings.updated';
    case LeaveCreditPosted = 'leave_credit.posted';
    case LeaveCreditReversed = 'leave_credit.reversed';
    case LeaveCreditCorrected = 'leave_credit.corrected';
    case LeaveCardMonthCorrected = 'leave_card.month_corrected';
    case LeaveAccrualRun = 'leave_credit.accrual_run';
    case LeaveYearStartRun = 'leave_credit.year_start_run';
    case LeaveCardViewed = 'leave_card.viewed';
    // DTR: biometric logs and device ID mappings.
    case BiometricLogImported = 'biometric_log.imported';
    case BiometricIdMapped = 'biometric_id.mapped';
    case BiometricPunchesCleared = 'biometric_punches.cleared';
    case BiometricIdUnmapped = 'biometric_id.unmapped';
    case WorkScheduleSaved = 'work_schedule.saved';
    case WorkScheduleAssigned = 'work_schedule.assigned';
    case DtrViewed = 'dtr.viewed';
    case DtrPrinted = 'dtr.printed';
    case DtrExported = 'dtr.exported';
    case DtrSigned = 'dtr.signed';
    case DtrSignatoryChosen = 'dtr.signatory_chosen';
    case DtrUnlocked = 'dtr.unlocked';
    case DtrLeaveDeducted = 'dtr_leave.deducted';
    case DtrLeaveDeductionReversed = 'dtr_leave.reversed';
    case DtrAdjustmentSaved = 'dtr_adjustment.saved';
    case DtrAdjustmentRemoved = 'dtr_adjustment.removed';
    case DtrPunchAdded = 'dtr_punch.added';
    case DtrPunchVoided = 'dtr_punch.voided';
    case DtrPunchRestored = 'dtr_punch.restored';
    case DtrEntryVerified = 'dtr_entry.verified';
    case DtrSlipFiled = 'dtr_slip.filed';
    case DtrSlipCancelled = 'dtr_slip.cancelled';
    case DtrSlipVerified = 'dtr_slip.verified';
    // HR-6b leave applications.
    case LeaveApplicationFiled = 'leave_application.filed';
    case LeaveApplicationResubmitted = 'leave_application.resubmitted';
    case LeaveApplicationCancelled = 'leave_application.cancelled';
    case LeaveApplicationActed = 'leave_application.acted';
    case LeaveApplicationRecalled = 'leave_application.recalled';
    case LeaveCancellationRequested = 'leave_cancellation.requested';
    case LeaveCancellationDecided = 'leave_cancellation.decided';
    case LeaveApplicationViewed = 'leave_application.viewed';
    case LeaveAttachmentViewed = 'leave_application.attachment_viewed';
    case LeaveDesignationSaved = 'leave_designation.saved';
    case PersonalDataExported = 'personal_data.exported';
    case ApprovalDelegationCreated = 'approval_delegation.created';
    case ApprovalDelegationEnded = 'approval_delegation.ended';
    case LeaveDesignationDeleted = 'leave_designation.deleted';
    case LeaveCreditDocumentViewed = 'leave_credit.document_viewed';

    case ForcedLeaveScheduleViewed = 'forced_leave_schedule.viewed';
    case ForcedLeaveScheduleSaved = 'forced_leave_schedule.saved';
    case ForcedLeaveScheduleApproved = 'forced_leave_schedule.approved';

    // HR-6c: monetization / terminal leave, flexible work and weekly reports.
    case LeaveMonetizationRequested = 'leave_monetization.requested';
    case LeaveMonetizationDecided = 'leave_monetization.decided';
    case LeaveMonetizationReleased = 'leave_monetization.released';
    case LeaveMonetizationCancelled = 'leave_monetization.cancelled';
    case FwaRequested = 'fwa.requested';
    case FwaDecided = 'fwa.decided';
    case FwaTerminated = 'fwa.terminated';
    case FwaCancelled = 'fwa.cancelled';
    case FwaReportSubmitted = 'fwa_report.submitted';
    case FwaReportAcknowledged = 'fwa_report.acknowledged';
    // HR-7: the one-time import from the legacy LMS (counts in metadata).
    case LeaveImportedFromLegacy = 'leave_credit.imported_from_legacy';
    // `imis:import-leave-cards`: opening VL/SL balances from HR's leave card workbook (counts in metadata).
    case LeaveCardsImported = 'leave_credit.imported_from_workbook';
    // The leave card sync: balances and card history brought in line with the workbook (counts in metadata).
    case LeaveCardsSynced = 'leave_credit.synced_from_workbook';
    // `imis:check-payroll-workbook --apply`: pay items and loans loaded from the payroll workbook (counts in metadata, never amounts).
    case PayrollWorkbookImported = 'payroll.imported_from_workbook';
    // HR-8 payroll. Metadata names fields or counts — never amounts.
    case PayComponentCreated = 'pay_component.created';
    case PayComponentUpdated = 'pay_component.updated';
    case PayComponentDeleted = 'pay_component.deleted';
    case PayItemSaved = 'employee_pay_item.saved';
    case PayItemDeleted = 'employee_pay_item.deleted';
    case LoanSaved = 'employee_loan.saved';
    case LoanStopped = 'employee_loan.stopped';
    case LoanResumed = 'employee_loan.resumed';
    case LoanDeleted = 'employee_loan.deleted';
    case LoanCancelled = 'employee_loan.cancelled';
    case LoanRemitted = 'employee_loan.remitted';
    case PayrollCreated = 'payroll_run.created';
    case PayrollRegenerated = 'payroll_run.regenerated';
    case PayrollAdjusted = 'payroll_entry.adjusted';
    case PayrollSubmitted = 'payroll_run.submitted_to_accounting';
    case PayrollTaxEntered = 'payroll_run.withholding_tax_entered';
    case PayrollReturned = 'payroll_run.returned_to_hrd';
    case PayrollFinalized = 'payroll_run.finalized';
    case PayrollReopened = 'payroll_run.reopened';
    case PayrollDeleted = 'payroll_run.deleted';
    case PayslipCancelled = 'payroll_entry.cancelled';
    case DataCorrectionRequested = 'data_correction_request.requested';
    case DataCorrectionCancelled = 'data_correction_request.cancelled';
    case DataCorrectionDecided = 'data_correction_request.decided';
    case PayslipRequested = 'payslip_request.requested';
    case PayslipRequestCancelled = 'payslip_request.cancelled';
    case PayslipRequestDecided = 'payslip_request.decided';
    // Someone other than the employee opened their payslip (RA 10173).
    case PayslipViewed = 'payroll_entry.payslip_viewed';
    // HR-2. Metadata names the section and which fields/rows changed —
    // never the values, which are sensitive.
    case PdsViewed = 'pds.viewed';
    case PdsUpdated = 'pds.updated';
    // HR-2b: e-signed submission, HR's verdict, and printing someone
    // else's PDS.
    case PdsSubmitted = 'pds.submitted';
    case PdsVerified = 'pds.verified';
    case PdsReturned = 'pds.returned';
    case PdsPrinted = 'pds.printed';
    // HR-2c. `viewed` is recorded each time someone other than the
    // employee opens or downloads a 201 document.
    case EmployeeDocumentUploaded = 'employee_document.uploaded';
    case EmployeeDocumentViewed = 'employee_document.viewed';
    case EmployeeDocumentArchived = 'employee_document.archived';
    case EmployeeDocumentRestored = 'employee_document.restored';
    // SALN. `viewed` and `printed` are recorded each time someone other than
    // the employee opens or prints their SALN.
    case SalnGenerated = 'saln.generated';
    case SalnReceived = 'saln.received';
    case SalnReturned = 'saln.returned';
    case SalnCleared = 'saln.cleared';
    case SalnUpdated = 'saln.updated';
    case SalnFiled = 'saln.filed';
    case SalnExempted = 'saln.exempted';
    case SalnViewed = 'saln.viewed';
    case SalnPrinted = 'saln.printed';
    // Notices of Salary Adjustment / Step Increment.
    case SalaryNoticeGenerated = 'salary_notice.generated';
    case SalaryNoticeDeleted = 'salary_notice.deleted';
    case SalaryNoticeFiled = 'salary_notice.filed';
    case SalaryNoticePrinted = 'salary_notice.printed';
    // Certificates of Employment and their compensation items.
    case EmploymentCertificateIssued = 'employment_certificate.issued';
    case EmploymentCertificateSigned = 'employment_certificate.signed';
    case EmploymentCertificateDeleted = 'employment_certificate.deleted';
    case EmploymentCertificateFiled = 'employment_certificate.filed';
    case EmploymentCertificatePrinted = 'employment_certificate.printed';
    case CompensationItemSaved = 'compensation_item.saved';
    case CompensationItemDeleted = 'compensation_item.deleted';
    // Calendar of Activities.
    case ActivitySaved = 'activity.saved';
    case ActivityMoved = 'activity.moved';
    case ActivityCancelled = 'activity.cancelled';
    case ActivityDone = 'activity.done';
    case ActivityReturned = 'activity.returned';
    case ActivityRemoved = 'activity.removed';
    case ActivitySeriesSaved = 'activity.series_saved';
    case ActivityCutoffSaved = 'activity.cutoff_saved';
    // HR-3. `certificate_viewed` is recorded when someone other than the
    // employee opens a training certificate.
    case LdRecordCreated = 'ld_record.created';
    case LdRecordUpdated = 'ld_record.updated';
    case LdRecordDeleted = 'ld_record.deleted';
    case LdCertificateViewed = 'ld_record.certificate_viewed';
    // HR-3b: HRD opening someone's L&D log (the access trail), and HRD's
    // review of an employee's entry.
    case LdLogViewed = 'ld_record.log_viewed';
    case LdRecordApproved = 'ld_record.approved';
    case LdRecordRejected = 'ld_record.rejected';
    // HR-3c: HRD opening the training report (names, sex and positions of
    // everyone trained), and the one-time ldms import.
    case LdReportViewed = 'ld_record.report_viewed';
    case LdRecordsImported = 'ld_record.imported';

    case CommitteeCreated = 'committee.created';
    case CommitteeUpdated = 'committee.updated';
    case CommitteeStatusChanged = 'committee.status_changed';
    case CommitteeMemberAdded = 'committee.member_added';
    case CommitteeMemberUpdated = 'committee.member_updated';
    case CommitteeMemberStatusChanged = 'committee.member_status_changed';

    case AgencySaved = 'agency.saved';
    case AgencyDeleted = 'agency.deleted';
    case AgenciesImported = 'agency.imported';

    case AnnouncementCreated = 'announcement.created';
    case AnnouncementUpdated = 'announcement.updated';
    case AnnouncementPublished = 'announcement.published';
    case AnnouncementUnpublished = 'announcement.unpublished';
    case AnnouncementArchived = 'announcement.archived';
    case AnnouncementRestored = 'announcement.restored';
    case AnnouncementFeatured = 'announcement.featured';
    case AnnouncementUnfeatured = 'announcement.unfeatured';

    case SettingUpdated = 'setting.updated';
    case EmailTemplateUpdated = 'setting.email_template_updated';
    case DashboardTipUpdated = 'setting.dashboard_tip_updated';
    case BrandingUpdated = 'setting.branding_updated';

    case ChangelogCreated = 'changelog.created';
    case ChangelogUpdated = 'changelog.updated';
    case ChangelogPublished = 'changelog.published';
    case ChangelogUnpublished = 'changelog.unpublished';

    case FeedbackReplied = 'feedback.replied';
    case FeedbackNoted = 'feedback.noted';
    case FeedbackStatusChanged = 'feedback.status_changed';

    // Executive Dashboard settings: a system's summary feed and the
    // targets figures are measured against. Viewing the dashboard isn't
    // audited: it shows totals only, never a person's record.
    case ExecutiveFeedUpdated = 'executive.feed_updated';
    case ExecutiveFeedKeyGenerated = 'executive.feed_key_generated';
    case ExecutiveTargetSaved = 'executive.target_saved';
    case ExecutiveTargetRemoved = 'executive.target_removed';
    case ExecutiveCollected = 'executive.collected';

    // The Recruitment Portal reading an applicant's PDS or a 201
    // document over the server-to-server API. The portal has no IMIS
    // account, so these have no actor; the employee sees them under
    // "Who accessed my record".
    case RecruitmentPdsRead = 'recruitment.pds_read';
    case RecruitmentDocumentRead = 'recruitment.document_read';

    /**
     * Someone looking at or printing an employee's HR records — the
     * personal-data access trail kept for RA 10173, which has its own
     * retention period (System Settings → Log Retention).
     *
     * @return array<int, self>
     */
    public static function personalDataAccess(): array
    {
        return [
            self::EmployeeViewed, self::ServiceRecordViewed, self::ServiceRecordPrinted,
            self::LeaveCardViewed, self::LeaveApplicationViewed, self::LeaveAttachmentViewed, self::DtrViewed, self::DtrPrinted, self::DtrExported,
            self::PayslipViewed, self::PdsViewed, self::PdsPrinted, self::EmployeeDocumentViewed, self::SalnViewed, self::SalnPrinted, self::SalaryNoticePrinted, self::EmploymentCertificatePrinted,
            self::LdCertificateViewed, self::LdLogViewed, self::LdReportViewed,
            self::RecruitmentPdsRead, self::RecruitmentDocumentRead,
        ];
    }

    public function action(): string
    {
        return str($this->value)->afterLast('.')->value();
    }

    public function label(): string
    {
        return str($this->value)->replace(['.', '_'], ' ')->headline()->value();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $case) => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}
