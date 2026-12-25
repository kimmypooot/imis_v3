<?php

namespace App\Support\Notifications;

use App\Models\EmailTemplate;
use App\Support\Mail\EmailTemplates;
use App\Support\Settings\Settings;
use InvalidArgumentException;

/**
 * Admin → Email Templates → Notifications: the title and message of every
 * bell notification IMIS sends, editable by the office. The same wording
 * shows under the bell and, for those who chose it, in the email (whose
 * subject is the title, framed by the "Notification by email" template).
 *
 * Text may use the placeholders listed per notification, in braces. Some
 * placeholders hold a whole clause that may be empty (`{remarks_note}`,
 * `{signed_note}`): spaces left over around an empty one are tidied away.
 * Only edited ones are stored, in `email_templates` under
 * `notification.<key>` (title in `subject`, message in `intro`).
 */
final class NotificationTemplates
{
    public const STORAGE_PREFIX = 'notification.';

    /** The order of the groups on the page. */
    public const GROUPS = ['Leave', 'HR requests', 'Leave records & DTR', 'Payroll', 'SALN', 'Feedback', 'Plantilla', 'Calendar of Activities', 'Executive Dashboard'];

    private const SIGNED = 'Signed electronically by Maria L. Santos.';

    /**
     * Placeholders that carry someone's remarks, reasons or notes: kept out
     * of emails unless the office allows them, and never in a title (the
     * email's subject). Placeholder → what IMIS has to show instead.
     *
     * @var array<string, string>
     */
    public const PRIVATE = [
        'remarks' => 'the remarks',
        'remarks_note' => 'the remarks',
        'head_note' => 'the Head\'s note',
        'note' => 'the note',
        'reason' => 'the reason',
    ];

    /**
     * key → group, label, who gets it and when, default title and message,
     * and each placeholder with a sample value for the preview.
     *
     * @var array<string, array{group: string, label: string, description: string, title: string, message: string, placeholders: array<string, string>}>
     */
    public const DEFINITIONS = [
        // Leave.
        'leave_for_action' => [
            'group' => 'Leave',
            'label' => 'Leave application for your action',
            'description' => 'To whoever acts next on a leave application: the supervisor, HR or the Head of Agency (and their OIC).',
            'title' => 'Leave application for your action – {reference_number}',
            'message' => '{employee_name}\'s {leave_type} ({reference_number}) is waiting for your action ({step}). {signed_note}',
            'placeholders' => ['employee_name' => 'Juan S. Dela Cruz', 'leave_type' => 'Vacation Leave', 'reference_number' => 'LV-2026-00123', 'step' => 'Immediate supervisor', 'signed_note' => 'Signed electronically by the applicant.'],
        ],
        'leave_due_today' => [
            'group' => 'Leave',
            'label' => 'Leave application due today',
            'description' => 'To the approver and HR, on the last working day to act before the application is deemed approved.',
            'title' => 'Leave application due today – {reference_number}',
            'message' => '{employee_name}\'s {leave_type} ({reference_number}) must be acted on today: after {working_days} working days it is deemed approved (Sec. 49, Rule XVI, Omnibus Rules on Leave).',
            'placeholders' => ['employee_name' => 'Juan S. Dela Cruz', 'leave_type' => 'Vacation Leave', 'reference_number' => 'LV-2026-00123', 'working_days' => '5'],
        ],
        'leave_deemed_approved' => [
            'group' => 'Leave',
            'label' => 'Leave application deemed approved',
            'description' => 'To the approver and HR, once an application has waited past the working days allowed.',
            'title' => 'Leave application deemed approved: act now – {reference_number}',
            'message' => '{employee_name}\'s {leave_type} ({reference_number}) has waited {working_days} working days without action and is deemed approved under Sec. 49, Rule XVI of the Omnibus Rules on Leave. Act on it now.',
            'placeholders' => ['employee_name' => 'Juan S. Dela Cruz', 'leave_type' => 'Vacation Leave', 'reference_number' => 'LV-2026-00123', 'working_days' => '5'],
        ],
        'leave_not_recommended' => [
            'group' => 'Leave',
            'label' => 'Leave not recommended',
            'description' => 'To the employee, when the supervisor does not recommend the application (it still goes on to HR).',
            'title' => 'Leave not recommended by your supervisor – {reference_number}',
            'message' => 'Your application {reference_number} was not recommended by your supervisor and has gone on to HR. Remarks: {remarks} {signed_note}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'remarks' => 'Please file at least five days ahead.', 'signed_note' => self::SIGNED],
        ],
        'leave_returned' => [
            'group' => 'Leave',
            'label' => 'Leave application returned',
            'description' => 'To the employee, when the application is returned for correction.',
            'title' => 'Leave application returned – {reference_number}',
            'message' => 'Your application {reference_number} was returned for correction: {remarks} {signed_note}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'remarks' => 'Attach the medical certificate.', 'signed_note' => self::SIGNED],
        ],
        'leave_disapproved' => [
            'group' => 'Leave',
            'label' => 'Leave application disapproved',
            'description' => 'To the employee, when the application is disapproved.',
            'title' => 'Leave application disapproved – {reference_number}',
            'message' => 'Your application {reference_number} was disapproved: {remarks} {signed_note}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'remarks' => 'Exigency of the service.', 'signed_note' => self::SIGNED],
        ],
        'leave_approved' => [
            'group' => 'Leave',
            'label' => 'Leave application approved',
            'description' => 'To the employee, when the Head approves the application.',
            'title' => 'Leave application approved – {reference_number}',
            'message' => 'Your application {reference_number} was approved: {with_pay}{without_pay}. {head_note} {signed_note}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'with_pay' => '3 days with pay', 'days_with_pay' => '3', 'without_pay' => ', 1 day without pay', 'head_note' => 'Note from the Head: Enjoy your rest.', 'signed_note' => self::SIGNED],
        ],

        'leave_cancellation_requested' => [
            'group' => 'Leave',
            'label' => 'Leave cancellation requested',
            'description' => 'To HR, when an employee asks to cancel an approved leave.',
            'title' => 'Leave cancellation requested – {reference_number}',
            'message' => '{employee_name} asks to cancel the approved leave {reference_number} from {effective_date}: {reason}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'employee_name' => 'Juan Dela Cruz', 'effective_date' => 'December 10, 2026', 'reason' => 'The activity was moved.'],
        ],
        'leave_cancellation_decided' => [
            'group' => 'Leave',
            'label' => 'Leave cancellation decided',
            'description' => 'To the employee, when HR approve or reject the request to cancel an approved leave.',
            'title' => 'Leave cancellation {outcome} – {reference_number}',
            'message' => 'Your request to cancel {reference_number} from {effective_date} was {outcome}. {remarks_note} {restored}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'outcome' => 'approved', 'effective_date' => 'December 10, 2026', 'remarks_note' => 'Remarks: Noted.', 'restored' => '3.75 days were given back to your credits.'],
        ],
        'leave_recalled' => [
            'group' => 'Leave',
            'label' => 'Leave recalled',
            'description' => 'To the employee, when HR record that an approved leave was recalled and its credits given back.',
            'title' => 'Leave recalled – {reference_number}',
            'message' => 'Your approved leave {reference_number} was recalled from {recall_from}: {reason} {restored}',
            'placeholders' => ['reference_number' => 'LV-2026-00123', 'recall_from' => 'December 10, 2026', 'reason' => 'Needed at the office.', 'restored' => '3.75 days were given back to your credits.'],
        ],

        'leave_adjusted' => [
            'group' => 'Leave',
            'label' => 'Leave credits adjusted',
            'description' => 'To the employee, when HR post an adjustment, reversal or correction on their leave card.',
            'title' => 'Your leave card was adjusted',
            'message' => '{leave_type} {amount} day(s): {particulars}',
            'placeholders' => ['leave_type' => 'Vacation Leave', 'amount' => '+5', 'particulars' => 'Restored under OM No. 59, s. 2026.'],
        ],

        'leave_schedule_approved' => [
            'group' => 'Leave',
            'label' => 'Forced leave schedule approved',
            'description' => 'To the employee, when their forced leave dates for the year are approved.',
            'title' => 'Forced leave {year} scheduled',
            'message' => 'Your forced leave dates are approved: {dates}. File CS Form No. 6 for them.',
            'placeholders' => ['year' => '2027', 'dates' => 'Mar 1, Mar 2'],
        ],

        // HR requests.
        'monetization_approved' => [
            'group' => 'HR requests',
            'label' => 'Leave monetization approved',
            'description' => 'To the employee, when HR approves a leave monetization request.',
            'title' => 'Leave monetization approved – {reference_number}',
            'message' => 'Your request {reference_number} was approved. {remarks_note}',
            'placeholders' => ['reference_number' => 'MON-2026-00012', 'remarks_note' => 'Remarks: Released with the December payroll.'],
        ],
        'monetization_rejected' => [
            'group' => 'HR requests',
            'label' => 'Leave monetization rejected',
            'description' => 'To the employee, when HR rejects a leave monetization request.',
            'title' => 'Leave monetization rejected – {reference_number}',
            'message' => 'Your request {reference_number} was rejected. {remarks_note}',
            'placeholders' => ['reference_number' => 'MON-2026-00012', 'remarks_note' => 'Remarks: Fewer than 15 days of vacation leave left.'],
        ],
        'flexible_work_approved' => [
            'group' => 'HR requests',
            'label' => 'Flexible work arrangement approved',
            'description' => 'To the employee, when HR approves a flexible work arrangement.',
            'title' => 'Flexible work arrangement approved',
            'message' => 'Your {arrangement} request was approved. {remarks_note}',
            'placeholders' => ['arrangement' => 'Compressed work week', 'remarks_note' => ''],
        ],
        'flexible_work_rejected' => [
            'group' => 'HR requests',
            'label' => 'Flexible work arrangement rejected',
            'description' => 'To the employee, when HR rejects a flexible work arrangement.',
            'title' => 'Flexible work arrangement rejected',
            'message' => 'Your {arrangement} request was rejected. {remarks_note}',
            'placeholders' => ['arrangement' => 'Compressed work week', 'remarks_note' => 'Remarks: The office needs full coverage on Fridays.'],
        ],
        'flexible_work_ended' => [
            'group' => 'HR requests',
            'label' => 'Flexible work arrangement ended',
            'description' => 'To the employee, when HR ends a flexible work arrangement.',
            'title' => 'Flexible work arrangement ended',
            'message' => 'Your {arrangement} ends on {last_day}.',
            'placeholders' => ['arrangement' => 'Compressed work week', 'last_day' => '2026-12-31'],
        ],
        'payslip_for_approval' => [
            'group' => 'HR requests',
            'label' => 'Payslip request for approval',
            'description' => 'To the head of HRD (and their OIC), when someone asks for a payslip.',
            'title' => 'Payslip request for your approval – {reference_number}',
            'message' => '{employee_name} asks for the payslip for {period} ({reference_number}).',
            'placeholders' => ['employee_name' => 'Juan S. Dela Cruz', 'period' => 'November 2026', 'reference_number' => 'PS-2026-00045'],
        ],
        'payslip_approved' => [
            'group' => 'HR requests',
            'label' => 'Payslip request approved',
            'description' => 'To the employee, when the payslip request is approved.',
            'title' => 'Payslip request approved – {reference_number}',
            'message' => 'Your payslip for {period} ({reference_number}) is ready to view and print.',
            'placeholders' => ['period' => 'November 2026', 'reference_number' => 'PS-2026-00045'],
        ],
        'payslip_rejected' => [
            'group' => 'HR requests',
            'label' => 'Payslip request rejected',
            'description' => 'To the employee, when the payslip request is rejected.',
            'title' => 'Payslip request rejected – {reference_number}',
            'message' => 'Your request for the {period} payslip ({reference_number}) was rejected. {remarks_note}',
            'placeholders' => ['period' => 'November 2026', 'reference_number' => 'PS-2026-00045', 'remarks_note' => 'Remarks: The payroll is not final yet.'],
        ],
        'correction_for_review' => [
            'group' => 'HR requests',
            'label' => 'Record correction for review',
            'description' => 'To HR, when someone asks to correct their record.',
            'title' => 'Record correction for review – {reference_number}',
            'message' => '{employee_name} asks to change {field} ({reference_number}).',
            'placeholders' => ['employee_name' => 'Juan S. Dela Cruz', 'field' => 'Date of birth', 'reference_number' => 'DC-2026-00007'],
        ],
        'correction_approved' => [
            'group' => 'HR requests',
            'label' => 'Record correction approved',
            'description' => 'To the employee, when HR approves the correction.',
            'title' => 'Record correction approved – {reference_number}',
            'message' => 'Your {field} was updated ({reference_number}).',
            'placeholders' => ['field' => 'Date of birth', 'reference_number' => 'DC-2026-00007'],
        ],
        'correction_rejected' => [
            'group' => 'HR requests',
            'label' => 'Record correction rejected',
            'description' => 'To the employee, when HR rejects the correction.',
            'title' => 'Record correction rejected – {reference_number}',
            'message' => 'Your request to change {field} ({reference_number}) was rejected. {remarks_note}',
            'placeholders' => ['field' => 'Date of birth', 'reference_number' => 'DC-2026-00007', 'remarks_note' => 'Remarks: Please attach your PSA birth certificate.'],
        ],

        // Leave records & DTR.
        'leave_card_updated' => [
            'group' => 'Leave records & DTR',
            'label' => 'Leave card updated',
            'description' => 'To the employee, when HR syncs their monthly leave card.',
            'title' => 'Your leave card was updated',
            'message' => 'HR updated your monthly leave card through {through}. Your leave credits now follow what HR recorded.',
            'placeholders' => ['through' => 'November 2026'],
        ],
        'tardiness_charged' => [
            'group' => 'Leave records & DTR',
            'label' => 'Tardiness charged to leave',
            'description' => 'To the employee, when HR charges a month\'s tardiness and undertime to their leave.',
            'title' => 'Tardiness charged to your leave for {month}',
            'message' => 'Your DTR for {month} has {tardiness} of tardiness and undertime (CSC Table IV). {charge_result}',
            'placeholders' => ['month' => 'November 2026', 'tardiness' => '2 hr 15 min', 'charge_result' => '0.281 day was charged to your Vacation Leave.'],
        ],
        'tardiness_sync_due' => [
            'group' => 'Leave records & DTR',
            'label' => 'Tardiness to sync',
            'description' => 'To HR (leave management), once a month ends, while tardiness is not yet charged to leave.',
            'title' => 'Sync {month} tardiness with leave credits',
            'message' => '{summary} for {month}. Open Tardiness & Undertime and press Sync with DTR.',
            'placeholders' => ['month' => 'November 2026', 'summary' => '12 employees have tardiness or undertime not yet charged'],
        ],
        'dtr_unlocked' => [
            'group' => 'Leave records & DTR',
            'label' => 'DTR unlocked',
            'description' => 'To the employee, when HRD unlocks a generated DTR so it can be corrected.',
            'title' => 'Your {period} DTR was unlocked',
            'message' => 'HRD unlocked your DTR for {period}: {reason} Correct it on My DTR, then generate it again.',
            'placeholders' => ['period' => 'November 2026', 'reason' => 'A missed punch on Nov 12.'],
        ],
        'dtr_to_verify' => [
            'group' => 'Leave records & DTR',
            'label' => 'DTR entries to verify',
            'description' => 'To the employee\'s supervisor and office head, when the employee enters times on their DTR.',
            'title' => 'DTR entries to verify',
            'message' => '{employee_name} entered times on {days} of their DTR. Please verify them.',
            'placeholders' => ['employee_name' => 'Juan S. Dela Cruz', 'days' => '2 days'],
        ],
        'biometric_uploaded' => [
            'group' => 'Leave records & DTR',
            'label' => 'Biometric logs uploaded',
            'description' => 'To the permanent employees an upload brought new punches for.',
            'title' => 'Biometric logs uploaded',
            'message' => 'The Human Resource Division ({uploader}) uploaded the biometric logs covering {period}. You can now check your DTR.',
            'placeholders' => ['uploader' => 'Maria L. Santos', 'period' => 'Nov 1, 2026 to Nov 28, 2026'],
        ],

        // Payroll.
        'payroll_for_tax' => [
            'group' => 'Payroll',
            'label' => 'Payroll for withholding tax',
            'description' => 'To the Accountant, when HRD submits a payroll for the withholding tax.',
            'title' => 'Payroll for withholding tax',
            'message' => 'HRD submitted the payroll for {period}: review it and enter the withholding tax, then return it to HRD.',
            'placeholders' => ['period' => 'November 2026'],
        ],
        'payroll_returned' => [
            'group' => 'Payroll',
            'label' => 'Payroll returned by Accounting',
            'description' => 'To HRD, when Accounting returns the payroll with the withholding tax entered.',
            'title' => 'Payroll returned by Accounting',
            'message' => 'Accounting returned the payroll for {period} with the withholding tax entered; it is ready to finalize. {note}',
            'placeholders' => ['period' => 'November 2026', 'note' => 'Note: Two employees have new tax exemptions.'],
        ],
        'deduction_added' => [
            'group' => 'Payroll',
            'label' => 'New recurring deduction',
            'description' => 'To the employee, when HR adds a recurring deduction (loan) for them.',
            'title' => 'New recurring deduction',
            'message' => '{deduction} was added to your deductions, starting {start_month}.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)', 'start_month' => 'January 2027'],
        ],
        'deduction_amount_changed' => [
            'group' => 'Payroll',
            'label' => 'Deduction amount changed',
            'description' => 'To the employee, when HR changes a recurring deduction\'s monthly amount.',
            'title' => 'Deduction amount changed',
            'message' => 'The monthly amount of your {deduction} was changed.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)'],
        ],
        'deduction_suspended' => [
            'group' => 'Payroll',
            'label' => 'Deduction suspended',
            'description' => 'To the employee, when HR suspends a recurring deduction.',
            'title' => 'Deduction suspended',
            'message' => 'Your {deduction} is suspended: it is not deducted until HR resumes it.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)'],
        ],
        'deduction_resumed' => [
            'group' => 'Payroll',
            'label' => 'Deduction resumed',
            'description' => 'To the employee, when HR resumes a suspended deduction.',
            'title' => 'Deduction resumed',
            'message' => 'Your {deduction} is being deducted again.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)'],
        ],
        'deduction_cancelled' => [
            'group' => 'Payroll',
            'label' => 'Deduction cancelled',
            'description' => 'To the employee, when HR cancels a recurring deduction.',
            'title' => 'Deduction cancelled',
            'message' => 'Your {deduction} was cancelled: nothing more will be deducted.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)'],
        ],
        'deduction_on_payslip' => [
            'group' => 'Payroll',
            'label' => 'Deduction reflected in your payslip',
            'description' => 'To each employee with a recurring deduction (loan), when the payroll is finalized.',
            'title' => 'Deduction reflected in your payslip',
            'message' => 'Your recurring deductions for {period} are on your payslip.',
            'placeholders' => ['period' => 'November 2026'],
        ],
        'deduction_nearly_completed' => [
            'group' => 'Payroll',
            'label' => 'Deduction nearly completed',
            'description' => 'To the employee, when a recurring deduction (loan) has only a few months left.',
            'title' => 'Deduction nearly completed',
            'message' => 'Your {deduction} has {deductions_left} left.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)', 'deductions_left' => '2 deductions'],
        ],
        'deduction_completed' => [
            'group' => 'Payroll',
            'label' => 'Deduction completed',
            'description' => 'To the employee, when a recurring deduction (loan) is fully paid.',
            'title' => 'Deduction completed',
            'message' => 'Your {deduction} is fully settled.',
            'placeholders' => ['deduction' => 'GSIS Policy Loan (PL-0042)'],
        ],

        // SALN.
        'saln_reminder' => [
            'group' => 'SALN',
            'label' => 'SALN reminder',
            'description' => 'To an employee with a SALN to file, when it falls due.',
            'title' => 'SALN reminder',
            'message' => 'Please file {saln} by {due_date}.',
            'placeholders' => ['saln' => 'your annual SALN as of December 31, 2026', 'due_date' => 'April 30, 2027'],
        ],
        'saln_reminder_week' => [
            'group' => 'SALN',
            'label' => 'SALN reminder: one week left',
            'description' => 'To an employee who has not filed, a week before the deadline.',
            'title' => 'SALN reminder',
            'message' => 'One week left to file {saln} (due {due_date}).',
            'placeholders' => ['saln' => 'your annual SALN as of December 31, 2026', 'due_date' => 'April 30, 2027'],
        ],
        'saln_reminder_due' => [
            'group' => 'SALN',
            'label' => 'SALN reminder: last day',
            'description' => 'To an employee who has not filed, on the deadline.',
            'title' => 'SALN reminder',
            'message' => 'Today is the last day to file {saln}.',
            'placeholders' => ['saln' => 'your annual SALN as of December 31, 2026'],
        ],
        'saln_cleared' => [
            'group' => 'SALN',
            'label' => 'SALN cleared',
            'description' => 'To the employee, when the SALN Committee clears the statement.',
            'title' => 'SALN cleared – {reference_number}',
            'message' => 'Your SALN ({reference_number}) is cleared. Sign it before the administering officer, then upload the signed copy.',
            'placeholders' => ['reference_number' => 'SALN-2026-00031'],
        ],
        'saln_returned' => [
            'group' => 'SALN',
            'label' => 'SALN returned for correction',
            'description' => 'To the employee, when the SALN Committee returns the statement.',
            'title' => 'SALN returned for correction – {reference_number}',
            'message' => 'Your SALN ({reference_number}) was returned for correction. Open it to see the Committee\'s remarks.',
            'placeholders' => ['reference_number' => 'SALN-2026-00031'],
        ],

        // Feedback.
        'feedback_received' => [
            'group' => 'Feedback',
            'label' => 'New feedback',
            'description' => 'To those who read feedback (feedback.view), when someone reports a problem or sends a suggestion or comment.',
            'title' => 'New {type}',
            'message' => '{sender}: {subject}',
            'placeholders' => ['type' => 'suggestion', 'sender' => 'Juan S. Dela Cruz', 'subject' => 'Add a dark mode to the DTR print'],
        ],
        'feedback_replied' => [
            'group' => 'Feedback',
            'label' => 'Reply to your feedback',
            'description' => 'To the person who sent the feedback, when it gets a reply.',
            'title' => 'Reply to your {type}',
            'message' => '"{subject}" has a reply.',
            'placeholders' => ['type' => 'suggestion', 'subject' => 'Add a dark mode to the DTR print'],
        ],
        'feedback_answered' => [
            'group' => 'Feedback',
            'label' => 'The sender answered',
            'description' => 'To those who read feedback (feedback.view), when the sender replies on their own entry.',
            'title' => 'New reply on a {type}',
            'message' => '{sender}: {subject}',
            'placeholders' => ['type' => 'problem', 'sender' => 'Juan S. Dela Cruz', 'subject' => 'The DTR print cuts off the last column'],
        ],
        'feedback_resolved' => [
            'group' => 'Feedback',
            'label' => 'Your feedback was resolved',
            'description' => 'To the person who sent the feedback, when it is marked as resolved.',
            'title' => 'Your {type} was resolved',
            'message' => '"{subject}" is marked resolved. If it is not, reply under My Feedback.',
            'placeholders' => ['type' => 'problem', 'subject' => 'The DTR print cuts off the last column'],
        ],
        'feedback_applied' => [
            'group' => 'Feedback',
            'label' => 'Your feedback was applied',
            'description' => 'To the person who sent the feedback, when it is marked as applied.',
            'title' => 'Your {type} was applied',
            'message' => '"{subject}" has been applied in IMIS. Thank you!',
            'placeholders' => ['type' => 'suggestion', 'subject' => 'Add a dark mode to the DTR print'],
        ],

        // Plantilla.
        'plantilla_title_differs' => [
            'group' => 'Plantilla',
            'label' => 'Position titles differ from the plantilla',
            'description' => 'To plantilla managers, when an account\'s position title differs from the item its holder holds.',
            'title' => '{count} position title(s) differ from the plantilla',
            'message' => '{details}. Record the appointment on the right item, or correct the account if the plantilla is right.',
            'placeholders' => ['count' => '1', 'details' => 'Juan S. Dela Cruz\'s account says Administrative Officer IV, but they hold Administrative Officer V (OSEC-CSCB-ADOF5-12-2004)'],
        ],

        // Calendar of Activities.
        'activity_returned' => [
            'group' => 'Calendar of Activities',
            'label' => 'Activity returned by PALD',
            'description' => 'To the office\'s posters and the activity\'s creator, when PALD returns an activity.',
            'title' => 'Activity returned by PALD',
            'message' => 'PALD returned "{activity}": {note}',
            'placeholders' => ['activity' => 'Regional Planning Workshop', 'note' => 'Please add the venue.'],
        ],
        'activity_removed' => [
            'group' => 'Calendar of Activities',
            'label' => 'Activity removed by PALD',
            'description' => 'To the office\'s posters and the activity\'s creator, when PALD removes an activity.',
            'title' => 'Activity removed by PALD',
            'message' => 'PALD removed "{activity}": {reason}',
            'placeholders' => ['activity' => 'Regional Planning Workshop', 'reason' => 'Posted twice.'],
        ],

        // Executive Dashboard.
        'executive_behind_target' => [
            'group' => 'Executive Dashboard',
            'label' => 'Figure behind target',
            'description' => 'To top management, when a figure falls behind its target.',
            'title' => '{system}: {figure} is behind target',
            'message' => 'Now {value} against a target of {target}.',
            'placeholders' => ['system' => 'Human Resources', 'figure' => 'Leave applications pending', 'value' => '12', 'target' => '8'],
        ],
    ];

    /**
     * The title and message for one notification, in the office's wording
     * (else the default), with the placeholders filled in.
     *
     * @param  array<string, string|int|float|null>  $values
     * @return array{title: string, message: string, emailMessage?: string} spread into the notification's constructor
     */
    public static function render(string $key, array $values): array
    {
        $wording = self::get($key);
        $emailMessage = self::emailMessage($wording, $values);

        return [...self::fill($wording, $values), ...($emailMessage !== null ? ['emailMessage' => $emailMessage] : [])];
    }

    /**
     * The message for the email when it must not carry remarks (System
     * Settings → Notifications, "Include remarks in emails" off): each
     * remark, reason or note that has a value is replaced by a pointer to
     * IMIS. Null when the email can say the same as the bell.
     *
     * @param  array{title: string, message: string}  $wording
     * @param  array<string, string|int|float|null>  $values
     */
    public static function emailMessage(array $wording, array $values): ?string
    {
        if (Settings::get('email_include_remarks')) {
            return null;
        }

        $hidden = $values;
        foreach (self::PRIVATE as $placeholder => $what) {
            if (filled($values[$placeholder] ?? null)) {
                $hidden[$placeholder] = '(open '.Settings::get('portal_name')." to see {$what})";
            }
        }

        return $hidden === $values ? null : self::fill($wording, $hidden)['message'];
    }

    /**
     * Fills a title and message (saved, default or a draft) with values.
     *
     * @param  array{title: string, message: string}  $wording
     * @param  array<string, string|int|float|null>  $values
     * @return array{title: string, message: string}
     */
    public static function fill(array $wording, array $values): array
    {
        return [
            'title' => self::tidy(EmailTemplates::fill($wording['title'], self::strings($values))),
            'message' => self::tidy(EmailTemplates::fill($wording['message'], self::strings($values))),
        ];
    }

    /**
     * @return array{title: string, message: string, edited: bool}
     */
    public static function get(string $key): array
    {
        $definition = self::DEFINITIONS[$key] ?? throw new InvalidArgumentException("Unknown notification template [{$key}].");
        $saved = EmailTemplate::query()->where('key', self::STORAGE_PREFIX.$key)->first(['subject', 'intro']);

        return [
            'title' => $saved->subject ?? $definition['title'],
            'message' => $saved->intro ?? $definition['message'],
            'edited' => $saved !== null,
        ];
    }

    /**
     * Placeholders a notification may use.
     *
     * @return array<int, string>
     */
    public static function placeholders(string $key): array
    {
        return [...array_keys(self::DEFINITIONS[$key]['placeholders']), 'portal_name', 'organization'];
    }

    /** No doubled spaces or space before punctuation where an optional clause was empty. */
    private static function tidy(string $text): string
    {
        return trim(preg_replace(['/[ \t]{2,}/', '/ +([.,;:!?])/'], [' ', '$1'], $text));
    }

    /**
     * @param  array<string, string|int|float|null>  $values
     * @return array<string, string>
     */
    private static function strings(array $values): array
    {
        return array_map(fn (string|int|float|null $value) => trim((string) $value), $values);
    }
}
