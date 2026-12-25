<?php

use App\Http\Controllers\Account\NotificationSettingsController;
use App\Http\Controllers\Account\PasskeyController;
use App\Http\Controllers\Account\PasswordController;
use App\Http\Controllers\Account\PushSubscriptionController;
use App\Http\Controllers\Account\SessionController as AccountSessionController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\ActivityManageController;
use App\Http\Controllers\ActivitySheetController;
use App\Http\Controllers\Admin\AgencyController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\ApplicationLaunchController;
use App\Http\Controllers\DashboardTipController;
use App\Http\Controllers\DtrEntryVerificationController;
use App\Http\Controllers\DtrSignatureController;
use App\Http\Controllers\DtrSlipController;
use App\Http\Controllers\EmployeeDocumentFileController;
use App\Http\Controllers\ExecutiveDashboardController;
use App\Http\Controllers\ExecutiveSettingsController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\LeaveApplicationController;
use App\Http\Controllers\LeaveApprovalController;
use App\Http\Controllers\LeaveDelegationController;
use App\Http\Controllers\LeaveScheduleController;
use App\Http\Controllers\My201FileController;
use App\Http\Controllers\MyDataCorrectionController;
use App\Http\Controllers\MyDataExportController;
use App\Http\Controllers\MyDtrController;
use App\Http\Controllers\MyDtrSlipController;
use App\Http\Controllers\MyEarningsController;
use App\Http\Controllers\MyEmployeeRecordController;
use App\Http\Controllers\MyFlexibleWorkController;
use App\Http\Controllers\MyLearningDevelopmentController;
use App\Http\Controllers\MyLeaveApplicationController;
use App\Http\Controllers\MyLeaveController;
use App\Http\Controllers\MyMonetizationController;
use App\Http\Controllers\MyPayslipController;
use App\Http\Controllers\MyPdsController;
use App\Http\Controllers\MyRecordAccessController;
use App\Http\Controllers\MySalnController;
use App\Http\Controllers\MyServiceRecordController;
use App\Http\Controllers\MySignatureController;
use App\Http\Controllers\MyWorkCalendarController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationalUnitController;
use App\Http\Controllers\PayrollTaxReviewController;
use App\Http\Controllers\PayslipApprovalController;
use App\Http\Controllers\PayslipController;
use App\Http\Controllers\PdsPhotoController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\PortalSearchController;
use App\Http\Controllers\WhatsNewController;
use App\Support\HR\Pds\PdsSchema;
use App\Support\Portal\DashboardTips;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
 * The authenticated IMIS Portal — the central platform for discovering
 * applications, services, and organizational units. Guests are sent to
 * /login by the `auth` middleware; authenticated users hitting `/` are
 * redirected here (see routes/web.php).
 */
Route::middleware('auth')->group(function () {
    Route::get('dashboard', [PortalController::class, 'index'])->name('dashboard');

    Route::get('search', [PortalSearchController::class, 'index'])->name('search');

    // Feedback, suggestions and recommendations: anyone signed in may send
    // one (from the account-menu dialog) and read the replies to their own.
    Route::get('my/feedback', [FeedbackController::class, 'index'])->name('my.feedback');
    Route::post('my/feedback/{feedback}/replies', [FeedbackController::class, 'reply'])->middleware('throttle:10,1')->name('my.feedback.reply');
    Route::post('feedback', [FeedbackController::class, 'store'])->middleware('throttle:5,1')->name('feedback.store');

    Route::get('guide', GuideController::class)->name('guide');
    Route::get('guide/processes', fn () => Inertia::render('Portal/ProcessFlows', ['groups' => config('process-flows.groups')]))->name('guide.processes');
    Route::get('whats-new', [WhatsNewController::class, 'index'])->name('whats-new');
    Route::post('whats-new/seen', [WhatsNewController::class, 'seen'])->name('whats-new.seen');
    // The dashboard's Tip card: a closed tip stays closed for this person.
    Route::post('dashboard/tips/{key}/dismiss', [DashboardTipController::class, 'dismiss'])
        ->whereIn('key', array_keys(DashboardTips::DEFINITIONS))->middleware('throttle:30,1')->name('dashboard.tips.dismiss');

    // Self-service account actions (the legacy profile menu).
    Route::redirect('account', '/account/password')->name('account.index');
    Route::get('account/password', [PasswordController::class, 'edit'])->name('account.password.edit');
    // Admin-3: which notifications also come by email.
    Route::get('account/notifications', [NotificationSettingsController::class, 'edit'])->name('account.notifications.edit');
    Route::put('account/notifications', [NotificationSettingsController::class, 'update'])->name('account.notifications.update');
    // Push notifications: this device on or off, and a test push.
    Route::post('account/push-subscriptions', [PushSubscriptionController::class, 'store'])->middleware('throttle:10,1')->name('account.push.store');
    Route::delete('account/push-subscriptions', [PushSubscriptionController::class, 'destroy'])->middleware('throttle:10,1')->name('account.push.destroy');
    Route::post('account/push-subscriptions/test', [PushSubscriptionController::class, 'test'])->middleware('throttle:3,1')->name('account.push.test');
    Route::put('account/password', [PasswordController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('account.password.update');

    // Where you're signed in: your own sessions, and ending them.
    Route::get('account/sessions', [AccountSessionController::class, 'index'])->name('account.sessions.index');
    Route::delete('account/sessions', [AccountSessionController::class, 'destroyOthers'])->middleware('throttle:6,1')->name('account.sessions.destroy-others');
    Route::delete('account/sessions/{key}', [AccountSessionController::class, 'destroy'])->middleware('throttle:12,1')->name('account.sessions.destroy');

    // Fingerprint / face sign-in (passkeys). Adding and removing a device are
    // the package's own routes (/user/passkeys), behind `password.confirm`;
    // the named route below is only where a non-JSON request is sent to confirm.
    Route::get('account/passkeys', [PasskeyController::class, 'edit'])->name('account.passkeys.edit');
    Route::post('account/passkeys/confirm', [PasskeyController::class, 'confirm'])
        ->middleware('throttle:6,1')
        ->name('account.passkeys.confirm');
    Route::get('confirm-password', fn () => redirect()->route('account.passkeys.edit'))->name('password.confirm');

    // HR-1 self-service: your own employee record (no permission needed).
    Route::get('my/employee-record', [MyEmployeeRecordController::class, 'show'])->name('my.employee-record');
    Route::get('my/corrections', [MyDataCorrectionController::class, 'index'])->name('my.corrections');
    Route::post('my/corrections', [MyDataCorrectionController::class, 'store'])->middleware('throttle:10,1')->name('my.corrections.store');
    Route::post('my/corrections/{correction}/cancel', [MyDataCorrectionController::class, 'cancel'])->name('my.corrections.cancel');

    // RA 10173: download a copy of your own data. The password is asked again; the file comes from a 2-minute signed link.
    Route::get('my/data-export', [MyDataExportController::class, 'show'])->name('my.data-export');
    Route::post('my/data-export', [MyDataExportController::class, 'prepare'])->middleware('throttle:3,60')->name('my.data-export.prepare');
    Route::get('my/data-export/download', [MyDataExportController::class, 'download'])->middleware(['signed', 'throttle:6,60'])->name('my.data-export.download');

    // Admin-2: who else opened or printed your HR records (no permission needed).
    Route::get('my/record-access', [MyRecordAccessController::class, 'index'])->name('my.record-access');

    // HR-2 self-service: your own Personal Data Sheet.
    Route::get('my/pds', [MyPdsController::class, 'show'])->name('my.pds');
    Route::put('my/pds/{section}', [MyPdsController::class, 'update'])
        ->whereIn('section', PdsSchema::editableSectionKeys())
        ->name('my.pds.update');
    Route::get('my/pds/print', [MyPdsController::class, 'print'])->name('my.pds.print');
    Route::get('my/pds/print.xlsx', [MyPdsController::class, 'workbook'])->middleware('throttle:30,1')->name('my.pds.print.xlsx');
    // The e-signature re-checks the password, so it's rate-limited like
    // the password change.

    // SALN self-service: encode, print on the 2025 form, and file the signed
    // copy once cleared (only your own; SalnPolicy and the controller check).
    Route::get('my/saln', [MySalnController::class, 'index'])->name('my.saln');
    Route::post('my/saln', [MySalnController::class, 'open'])->middleware('throttle:20,1')->name('my.saln.open');
    Route::get('my/saln/{saln}', [MySalnController::class, 'edit'])->whereNumber('saln')->name('my.saln.edit');
    Route::put('my/saln/{saln}', [MySalnController::class, 'update'])->whereNumber('saln')->name('my.saln.update');
    Route::post('my/saln/{saln}/generate', [MySalnController::class, 'generate'])->whereNumber('saln')->middleware('throttle:20,1')->name('my.saln.generate');
    Route::get('my/saln/{saln}/versions/{version}/print', [MySalnController::class, 'print'])->whereNumber(['saln', 'version'])->name('my.saln.print');
    Route::post('my/saln/{saln}/file', [MySalnController::class, 'file'])->whereNumber('saln')->middleware('throttle:10,1')->name('my.saln.file');
    // Your saved e-signature image (drawn or uploaded), used when you choose to sign.
    Route::get('my/signature', [MySignatureController::class, 'show'])->name('my.signature');
    Route::post('my/signature', [MySignatureController::class, 'store'])->middleware('throttle:20,1')->name('my.signature.store');
    Route::delete('my/signature', [MySignatureController::class, 'destroy'])->name('my.signature.destroy');
    Route::get('my/pds/photo', [PdsPhotoController::class, 'showOwn'])->name('my.pds.photo');
    Route::post('my/pds/photo', [PdsPhotoController::class, 'storeOwn'])->name('my.pds.photo.store');
    Route::delete('my/pds/photo', [PdsPhotoController::class, 'destroyOwn'])->name('my.pds.photo.destroy');

    // HR-3a: your own Learning & Development log (ldms), and a training's
    // certificate (its owner or HRD — PdsLearningDevelopmentPolicy::view).
    Route::get('my/learning-development', [MyLearningDevelopmentController::class, 'index'])->name('my.ld');
    Route::post('my/learning-development', [MyLearningDevelopmentController::class, 'store'])->name('my.ld.store');
    // POST + _method=PUT, so a certificate file can ride along.
    Route::put('my/learning-development/{training}', [MyLearningDevelopmentController::class, 'update'])->name('my.ld.update');
    Route::delete('my/learning-development/{training}', [MyLearningDevelopmentController::class, 'destroy'])->name('my.ld.destroy');
    Route::get('hr/trainings/{training}/certificate', [MyLearningDevelopmentController::class, 'certificate'])->name('hr.trainings.certificate');

    // HR-6: your own leave credits and leave card.
    Route::get('my/leave', [MyLeaveController::class, 'show'])->name('my.leave');

    // HR-6b: filing leave (CS Form No. 6) and your applications.
    Route::get('my/leave/apply', [MyLeaveApplicationController::class, 'create'])->name('my.leave.apply');
    Route::get('my/leave/applications', [MyLeaveApplicationController::class, 'index'])->name('my.leave.applications');
    Route::post('my/leave/applications', [MyLeaveApplicationController::class, 'store'])->middleware('throttle:20,1')->name('my.leave.applications.store');
    // POST + _method=PUT, so a corrected attachment can come along.
    Route::put('my/leave/applications/{application}', [MyLeaveApplicationController::class, 'update'])->name('my.leave.applications.update');
    Route::post('my/leave/applications/{application}/cancel', [MyLeaveApplicationController::class, 'cancel'])->name('my.leave.applications.cancel');
    Route::post('my/leave/applications/{application}/cancellation', [MyLeaveApplicationController::class, 'requestCancellation'])->middleware('throttle:20,1')->name('my.leave.applications.cancellation');
    Route::post('my/leave/cancellations/{cancellation}/withdraw', [MyLeaveApplicationController::class, 'withdrawCancellation'])->name('my.leave.cancellations.withdraw');

    // One application (the employee, its approvers, HR — LeaveApplicationPolicy),
    // its printable form and attachment; and the approvals queue.
    Route::get('leave/applications/{application}', [LeaveApplicationController::class, 'show'])->name('leave.applications.show');
    Route::get('leave/applications/{application}/form', [LeaveApplicationController::class, 'print'])->name('leave.applications.form');
    Route::get('leave/applications/{application}/form.xlsx', [LeaveApplicationController::class, 'workbook'])->middleware('throttle:30,1')->name('leave.applications.form.xlsx');
    Route::get('leave/applications/{application}/signature/{signer}', [LeaveApplicationController::class, 'signature'])->where('signer', 'applicant|[0-9]+')->name('leave.applications.signature');
    Route::get('leave/applications/{application}/attachment', [LeaveApplicationController::class, 'attachment'])->name('leave.applications.attachment');
    Route::get('leave/applications/{application}/clearance', [LeaveApplicationController::class, 'clearance'])->name('leave.applications.clearance');
    Route::get('leave/applications/{application}/scan', [LeaveApplicationController::class, 'scan'])->name('leave.applications.scan');
    Route::get('leave/applications/{application}/recall-scan', [LeaveApplicationController::class, 'recallScan'])->name('leave.applications.recall-scan');
    Route::get('leave/approvals', [LeaveApprovalController::class, 'index'])->name('leave.approvals');
    // Forced leave schedule: who may open, enter and approve is checked in the controller (ForcedLeaveSchedules).
    Route::get('leave/schedule', [LeaveScheduleController::class, 'index'])->name('leave.schedule');
    Route::post('leave/schedule/{employee}/preview', [LeaveScheduleController::class, 'preview'])->middleware('throttle:240,1')->name('leave.schedule.preview');
    Route::post('leave/schedule/{employee}', [LeaveScheduleController::class, 'store'])->middleware('throttle:120,1')->name('leave.schedule.store');
    Route::post('leave/schedule/entries/{schedule}/approve', [LeaveScheduleController::class, 'approve'])->middleware('throttle:120,1')->name('leave.schedule.approve');
    Route::post('leave/approvals/steps/{step}', [LeaveApprovalController::class, 'act'])->middleware('throttle:60,1')->name('leave.approvals.act');

    // Out-of-office: hand your supervisor step on leave approvals to a colleague for a period.
    Route::post('leave/delegations', [LeaveDelegationController::class, 'store'])->middleware('throttle:20,1')->name('leave.delegations.store');
    Route::delete('leave/delegations/{delegation}', [LeaveDelegationController::class, 'destroy'])->name('leave.delegations.destroy');

    // HR-6c: monetization, flexible work and weekly reports, the calendar.
    Route::get('my/leave/calendar', [MyLeaveController::class, 'calendar'])->name('my.leave.calendar');
    Route::get('my/leave/calendar/{application}', [MyLeaveController::class, 'calendarDetails'])->name('my.leave.calendar.details');
    Route::get('my/leave/monetization', [MyMonetizationController::class, 'show'])->name('my.leave.monetization');
    Route::post('my/leave/monetization', [MyMonetizationController::class, 'store'])->middleware('throttle:10,1')->name('my.leave.monetization.store');
    Route::post('my/leave/monetization/{monetization}/cancel', [MyMonetizationController::class, 'cancel'])->name('my.leave.monetization.cancel');
    Route::get('my/flexible-work', [MyFlexibleWorkController::class, 'show'])->name('my.fwa');
    Route::post('my/flexible-work', [MyFlexibleWorkController::class, 'store'])->middleware('throttle:10,1')->name('my.fwa.store');
    Route::post('my/flexible-work/{arrangement}/cancel', [MyFlexibleWorkController::class, 'cancel'])->name('my.fwa.cancel');
    Route::post('my/flexible-work/reports', [MyFlexibleWorkController::class, 'report'])->middleware('throttle:20,1')->name('my.fwa.report');

    // HR-8: your payslips (requested, then approved by the head of HRD),
    // the head of HRD's approvals, and one printable payslip (yours once
    // approved, or anyone's for payroll staff — PayrollRunPolicy).
    Route::get('my/earnings', [MyEarningsController::class, 'show'])->name('my.earnings');
    Route::get('my/payslips', [MyPayslipController::class, 'index'])->name('my.payslips');
    Route::post('my/payslips', [MyPayslipController::class, 'store'])->middleware('throttle:10,1')->name('my.payslips.store');
    Route::post('my/payslips/{payslipRequest}/cancel', [MyPayslipController::class, 'cancel'])->name('my.payslips.cancel');
    Route::get('payslips/approvals', [PayslipApprovalController::class, 'index'])->name('payslips.approvals');
    Route::post('payslips/approvals/{payslipRequest}', [PayslipApprovalController::class, 'decide'])->middleware('throttle:60,1')->name('payslips.approvals.decide');
    Route::get('payslips/{entry}', [PayslipController::class, 'show'])->name('payslips.show');
    // Accounting's queue of payrolls waiting for withholding tax (the Accountant III, or `payroll.tax`; PayrollRunPolicy).
    Route::get('payroll/tax-review', [PayrollTaxReviewController::class, 'index'])->name('payroll.tax-review');

    // Your notifications (the top-bar bell).
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/recent', [NotificationController::class, 'recent'])->name('notifications.recent');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('notifications/{id}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::patch('notifications/{id}/read', [NotificationController::class, 'toggleRead'])->middleware('throttle:120,1')->name('notifications.toggle-read');

    // DTR: your own monthly Daily Time Record (read-only).
    Route::get('my/dtr', [MyDtrController::class, 'show'])->name('my.dtr');
    // Which weeks are 10-hour (CWW) or 8-hour days: read-only; HRD keep it.
    Route::get('my/work-calendar', [MyWorkCalendarController::class, 'show'])->name('my.work-calendar');
    Route::get('my/slips', [MyDtrSlipController::class, 'index'])->name('my.slips');
    Route::post('my/slips', [MyDtrSlipController::class, 'store'])->middleware('throttle:30,1')->name('my.slips.store');
    Route::post('my/slips/{slip}/cancel', [MyDtrSlipController::class, 'cancel'])->name('my.slips.cancel');
    Route::get('slips/{slip}/form', [DtrSlipController::class, 'print'])->name('slips.form');
    Route::get('dtr/entries', [DtrEntryVerificationController::class, 'index'])->name('dtr.entries');
    Route::post('dtr/entries', [DtrEntryVerificationController::class, 'store'])->middleware('throttle:30,1')->name('dtr.entries.store');
    Route::get('my/dtr/print', [MyDtrController::class, 'print'])->name('my.dtr.print');
    Route::get('my/dtr/export', [MyDtrController::class, 'export'])->middleware('throttle:30,1')->name('my.dtr.export');
    // Signing re-checks the password, so it's rate-limited like the other e-signatures.
    Route::post('my/dtr/preview', [MyDtrController::class, 'preview'])->middleware('throttle:240,1')->name('my.dtr.preview');
    Route::post('my/dtr/adjustments', [MyDtrController::class, 'adjust'])->middleware('throttle:20,1')->name('my.dtr.adjustments');
    Route::post('my/dtr/sign', [MyDtrController::class, 'sign'])->middleware('throttle:20,1')->name('my.dtr.sign');
    Route::post('my/dtr/signatory', [MyDtrController::class, 'signatory'])->middleware('throttle:30,1')->name('my.dtr.signatory');
    Route::get('dtr/signatures/{signature}/image', [DtrSignatureController::class, 'image'])->name('dtr.signatures.image');

    // HR-5: your own Service Record (a reference copy; HR certifies).
    Route::get('my/service-record', [MyServiceRecordController::class, 'show'])->name('my.service-record');
    Route::get('my/service-record/print', [MyServiceRecordController::class, 'print'])->name('my.service-record.print');

    // HR-2c: your own 201 file, and opening a 201 document (its owner or
    // HR — EmployeeDocumentPolicy::view).
    Route::get('my/201-file', [My201FileController::class, 'show'])->name('my.201-file');
    Route::get('hr/documents/{document}', [EmployeeDocumentFileController::class, 'show'])->name('hr.documents.show');
    Route::get('hr/documents/{document}/download', [EmployeeDocumentFileController::class, 'download'])->name('hr.documents.download');

    Route::get('announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    Route::get('announcements/{announcement:slug}', [AnnouncementController::class, 'show'])->name('announcements.show');

    Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::get('applications/{application}', [ApplicationController::class, 'show'])->name('applications.show');
    // Opens the system (and records the launch) — see ApplicationLaunchController.
    Route::get('applications/{application}/launch', ApplicationLaunchController::class)
        ->middleware('throttle:60,1')
        ->name('applications.launch');

    Route::get('organizational-units', [OrganizationalUnitController::class, 'index'])->name('organizational-units.index');
    Route::get('organizational-units/{organizationalUnit}', [OrganizationalUnitController::class, 'show'])->name('organizational-units.show');

    // Agency Directory: read-only for staff (kept in Admin → Portal Content).
    Route::get('agencies', [AgencyController::class, 'directory'])
        ->middleware('permission:agency_directory.view,agency_directory.manage')->name('agencies.index');
    Route::middleware('permission:agency_directory.view,agency_directory.manage')->group(function () {
        Route::post('agencies', [AgencyController::class, 'store'])->name('agencies.store');
        Route::put('agencies/{agency}', [AgencyController::class, 'update'])->name('agencies.update');
    });

    // Calendar of Activities: every staff account sees it; offices' posters
    // keep their own office's activities, PALD any office's (ActivityPolicy).
    Route::middleware('permission:activities.view')->group(function () {
        Route::get('activities', [ActivityController::class, 'index'])->name('activities.index');
        Route::get('activities/sheet/print', [ActivitySheetController::class, 'print'])->name('activities.sheet.print');
        Route::get('activities/sheet/excel', [ActivitySheetController::class, 'excel'])->middleware('throttle:30,1')->name('activities.sheet.excel');
        Route::get('activities/{activity}', [ActivityController::class, 'show'])->whereNumber('activity')->name('activities.show');

        Route::middleware('permission:activities.post,activities.manage')->group(function () {
            Route::post('activities', [ActivityController::class, 'store'])->name('activities.store');
            Route::put('activities/{activity}', [ActivityController::class, 'update'])->whereNumber('activity')->name('activities.update');
            Route::post('activities/{activity}/move', [ActivityController::class, 'move'])->whereNumber('activity')->name('activities.move');
            Route::post('activities/{activity}/cancel', [ActivityController::class, 'cancel'])->whereNumber('activity')->name('activities.cancel');
            Route::post('activities/{activity}/done', [ActivityController::class, 'done'])->whereNumber('activity')->name('activities.done');
        });

        Route::middleware('permission:activities.manage')->group(function () {
            Route::post('activities/{activity}/return', [ActivityController::class, 'returnToOffice'])->whereNumber('activity')->name('activities.return');
            Route::delete('activities/{activity}', [ActivityController::class, 'remove'])->whereNumber('activity')->name('activities.remove');
            // PALD's management page: what changed, clashes, plan vs actual, the plan cut-off, removed.
            Route::get('activities/manage', [ActivityManageController::class, 'index'])->name('activities.manage');
            Route::put('activities/cutoff', [ActivityManageController::class, 'saveCutoff'])->name('activities.cutoff');
        });
    });

    // Executive Dashboard: top management's view of every module and
    // connected system (Exec-1 to Exec-3), and its settings.
    Route::middleware('permission:executive.view')->group(function () {
        Route::get('executive', [ExecutiveDashboardController::class, 'index'])->name('executive.index');
        Route::get('executive/print', [ExecutiveDashboardController::class, 'print'])->name('executive.print');
    });

    Route::middleware('permission:executive.manage')->group(function () {
        Route::get('executive/settings', [ExecutiveSettingsController::class, 'index'])->name('executive.settings');
        Route::put('executive/feeds/{application}', [ExecutiveSettingsController::class, 'updateFeed'])->name('executive.feeds.update');
        Route::post('executive/feeds/{application}/key', [ExecutiveSettingsController::class, 'generateKey'])->name('executive.feeds.key');
        Route::put('executive/targets', [ExecutiveSettingsController::class, 'saveTarget'])->name('executive.targets.save');
        Route::delete('executive/targets/{target}', [ExecutiveSettingsController::class, 'destroyTarget'])->name('executive.targets.destroy');
        Route::post('executive/collect', [ExecutiveSettingsController::class, 'collect'])->middleware('throttle:6,1')->name('executive.collect');
    });
});
