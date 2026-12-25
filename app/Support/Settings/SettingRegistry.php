<?php

namespace App\Support\Settings;

use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Models\Setting;
use App\Support\HR\CertifyingOfficer;
use InvalidArgumentException;
use LogicException;

/**
 * The single definition of which settings exist. `sync()` (run by
 * SettingSeeder) writes these definitions into the `settings` table:
 * metadata always follows the code, an editable setting's saved value is
 * kept, and rows for settings no longer defined here are removed. There is
 * no UI or route that creates a setting.
 *
 * Protected settings (`editable => false`) can't be changed through the
 * admin UI by anyone; their value is reset to the default here on every
 * sync, so changing one is a reviewed code change plus a re-seed.
 *
 * Out of scope by design: anything from `.env` or `config/` — database
 * credentials, API keys, private keys, mail/server configuration. Those
 * stay in the environment and are never read or exposed by this module;
 * `sync()` refuses keys that look like credentials as a guard.
 */
final class SettingRegistry
{
    private const FORBIDDEN_KEY_PATTERN = '/password|passwd|secret|token|api[_-]?key|private[_-]?key|credential|app[_-]?key|^db_|^mail_|^aws_/i';

    private const PASSWORD_POLICY_PREFIX = 'password_policy_';

    /**
     * In display order within each group.
     *
     * @return array<string, array{
     *     type: SettingType,
     *     group: SettingGroup,
     *     label: string,
     *     description: string,
     *     default: string|int|bool|null,
     *     editable?: bool,
     *     constraints?: array{required?: bool, min?: int, max?: int, options?: array<int, string>},
     * }>
     */
    public static function definitions(): array
    {
        return [
            'organization_name' => [
                'type' => SettingType::String,
                'group' => SettingGroup::General,
                'label' => 'Organization name',
                'description' => 'The office\'s official name, shown in page footers. Protected: it identifies the agency, so it is changed only through a reviewed deployment.',
                'default' => 'Civil Service Commission Regional Office VIII',
                'editable' => false,
            ],
            'office_address' => [
                'type' => SettingType::String,
                'group' => SettingGroup::General,
                'label' => 'Office address',
                'description' => 'Printed under the agency name on official forms, such as CS Form No. 6 (Application for Leave).',
                'default' => 'Government Center, Palo, Leyte',
                'constraints' => ['max' => 150],
            ],
            'portal_name' => [
                'type' => SettingType::String,
                'group' => SettingGroup::General,
                'label' => 'System name',
                'description' => 'The system\'s name in emails (e.g. "Reset your … password").',
                'default' => 'CSC RO VIII IMIS',
                'constraints' => ['required' => true, 'max' => 60],
            ],
            'header_name' => [
                'type' => SettingType::String,
                'group' => SettingGroup::General,
                'label' => 'Name beside the logo',
                'description' => 'Shown next to the agency logo at the top of every page. The logo itself is changed in Admin → Branding.',
                'default' => 'CSC RO VIII',
                'constraints' => ['required' => true, 'max' => 30],
            ],

            'portal_welcome_message' => [
                'type' => SettingType::Text,
                'group' => SettingGroup::Portal,
                'label' => 'Welcome message',
                'description' => 'Shown under the greeting on the portal home. Leave empty to use the default message.',
                'default' => 'Enhancing public service delivery through innovation and digital transformation.',
                'constraints' => ['max' => 300],
            ],
            'portal_home_announcement_limit' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Portal,
                'label' => 'Announcements on portal home',
                'description' => 'How many live announcements the portal home shows (1–10). The full list is always on the Announcements page.',
                'default' => 3,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 10],
            ],
            'portal_notice_enabled' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Portal,
                'label' => 'Show portal notice',
                'description' => 'Displays the notice below at the top of every signed-in page.',
                'default' => false,
            ],
            'portal_notice' => [
                'type' => SettingType::Text,
                'group' => SettingGroup::Portal,
                'label' => 'Portal notice',
                'description' => 'A short plain-text message, e.g. scheduled maintenance. Only shown while "Show portal notice" is on.',
                'default' => null,
                'constraints' => ['max' => 500],
            ],
            // The dashboard's "Get set up in IMIS" checklist (App\Support\Portal\GettingStarted).
            'getting_started_signature' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Portal,
                'label' => 'Get set up: e-signature step',
                'description' => 'Show "Save your e-signature" in the dashboard\'s "Get set up in IMIS" checklist (staff with an employee record).',
                'default' => true,
            ],
            'getting_started_pds' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Portal,
                'label' => 'Get set up: PDS step',
                'description' => 'Show "Fill in your Personal Data Sheet" in the "Get set up in IMIS" checklist (staff with an employee record).',
                'default' => true,
            ],
            'getting_started_passkey' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Portal,
                'label' => 'Get set up: fingerprint step',
                'description' => 'Show "Sign in with your fingerprint or face" in the "Get set up in IMIS" checklist (everyone). With all three steps off, the checklist is hidden.',
                'default' => true,
            ],

            'contact_email' => [
                'type' => SettingType::Email,
                'group' => SettingGroup::Contact,
                'label' => 'Help desk email',
                'description' => 'Shown in the portal home footer for IMIS questions. Leave empty to hide.',
                'default' => null,
            ],
            'contact_phone' => [
                'type' => SettingType::String,
                'group' => SettingGroup::Contact,
                'label' => 'Help desk phone',
                'description' => 'Shown in the portal home footer. Leave empty to hide.',
                'default' => null,
                'constraints' => ['max' => 50],
            ],
            'contact_website_url' => [
                'type' => SettingType::Url,
                'group' => SettingGroup::Contact,
                'label' => 'Office website',
                'description' => 'Shown in the portal home footer. Full address starting with https://. Leave empty to hide.',
                'default' => null,
            ],

            // Admin-2: the privacy notice (/privacy). The rest of the notice
            // is built from what IMIS actually does (PrivacyNotice).
            'privacy_officer_name' => [
                'type' => SettingType::String,
                'group' => SettingGroup::Privacy,
                'label' => 'Data Protection Officer',
                'description' => 'Name (or office) of the Data Protection Officer, shown on the privacy notice. Leave empty to refer people to the HRD.',
                'default' => null,
                'constraints' => ['max' => 150],
            ],
            'privacy_officer_email' => [
                'type' => SettingType::Email,
                'group' => SettingGroup::Privacy,
                'label' => 'Data Protection Officer email',
                'description' => 'Where people send privacy questions and requests. Leave empty to hide.',
                'default' => null,
            ],
            'privacy_notice_extra' => [
                'type' => SettingType::Text,
                'group' => SettingGroup::Privacy,
                'label' => 'Additional notice text',
                'description' => 'Anything the office adds to the notice, such as the Privacy Manual reference (plain text, up to 2,000 characters).',
                'default' => null,
                'constraints' => ['max' => 2000],
            ],

            // HR-5: what the printed Service Record says.
            'hr_certifying_officer_name' => [
                'type' => SettingType::String,
                'group' => SettingGroup::HumanResources,
                'label' => 'Certifying officer',
                'description' => 'Who signs printed Service Records. Leave empty to print whoever holds the selected position on the Plantilla now; type a name only to print someone else.',
                'default' => null,
                'constraints' => ['max' => 150],
            ],
            'hr_certifying_officer_position' => [
                'type' => SettingType::Select,
                'group' => SettingGroup::HumanResources,
                'label' => 'Certifying officer\'s position',
                'description' => 'Printed under the certifying officer\'s name.',
                'default' => null,
                'constraints' => ['options' => array_keys(CertifyingOfficer::POSITIONS)],
            ],
            // HR-8: the accountant signs the General Payroll (the Chiefs of HRD and MSD and the Director IV come from the offices).
            'payroll_accountant' => [
                'type' => SettingType::String,
                'group' => SettingGroup::HumanResources,
                'label' => 'Payroll: accountant',
                'description' => 'Signs the General Payroll to certify that funds are available.',
                'default' => null,
                'constraints' => ['max' => 150],
            ],
            // HR-8: off until payroll is ready for staff. HRD's and Accounting's payroll pages don't depend on it.
            'payroll_self_service' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::HumanResources,
                'label' => 'Payroll: open to employees',
                'description' => 'Let employees see My Earnings & Deductions and My Payslips, request payslips, and get notices about their deductions. Off, these are hidden and closed to everyone; HRD and Accounting keep their payroll pages.',
                'default' => false,
            ],
            // SALN: the 2025 form's multiple-marriages lines apply only where
            // the law allows more than one marriage; HRD switches the question
            // on from SALN Compliance. Off, the form prints "Not Applicable".
            'saln_multiple_marriages' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::HumanResources,
                'label' => 'SALN: ask about multiple marriages',
                'description' => 'Show the "multiple marriages" part of the SALN to employees. Off, it is hidden and the form prints "Not Applicable".',
                'default' => false,
            ],
            // DTR: an uploaded attendance log can hold a device's whole history;
            // punches before this date are never used for a DTR, so they're skipped.
            'dtr_punches_from' => [
                'type' => SettingType::Date,
                'group' => SettingGroup::HumanResources,
                'label' => 'DTR: keep punches from',
                'description' => 'Punches dated before this in an uploaded biometric log are skipped (counted as "Before the start date") and never stored. Leave empty to keep every punch.',
                'default' => null,
            ],
            // DTR: COA requires wet signatures, so the DTR is generated (code and QR) and signed by hand.
            'dtr_esignature' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::HumanResources,
                'label' => 'DTR: allow the e-signature',
                'description' => 'Off (the default), the printed DTR carries a validation code and QR but no e-signature image, and employees sign it by hand (COA requires wet signatures). On, employees can choose to put their saved e-signature on the form they generate.',
                'default' => false,
            ],
            // Leave: who decides. On paper (the default), the form is printed, wet-signed and HRD records the decision; in IMIS, the old approval chain.
            'leave_approval_mode' => [
                'type' => SettingType::Select,
                'group' => SettingGroup::HumanResources,
                'label' => 'Leave: how it is approved',
                'description' => 'paper: the employee files, prints CS Form No. 6 with the signatories and credits, it is signed by hand (COA requires wet signatures), and HRD records the decision. system: the supervisor, HR and the Head approve inside IMIS (the earlier process, kept for reference).',
                'default' => 'paper',
                'constraints' => ['options' => ['paper', 'system']],
            ],
            // Omnibus Rules on Leave, Secs. 22-23 (as taught in LACE, April 2026): partial monetization of Vacation Leave.
            'leave_monetization_min_vl' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::HumanResources,
                'label' => 'Monetization: Vacation Leave needed',
                'description' => 'Days of Vacation Leave a person must have accumulated before they can monetize (regular monetization).',
                'default' => 15,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 365],
            ],
            'leave_monetization_keep_vl' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::HumanResources,
                'label' => 'Monetization: Vacation Leave kept',
                'description' => 'Days of Vacation Leave that must remain after a regular monetization.',
                'default' => 5,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 365],
            ],
            'leave_monetization_max_days' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::HumanResources,
                'label' => 'Monetization: most days a year',
                'description' => 'The most days of Vacation Leave a person can monetize in a calendar year through regular requests. Monetizing 50% or more for a valid reason (health, financial aid, education, loans) is a separate request with no yearly cap.',
                'default' => 30,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 365],
            ],
            // CSC OM No. 26, s. 2026 (IV.1): a day of VL or SL on the 10-hour compressed workweek costs 1.25 days of credits.
            'leave_cww_charge_from' => [
                'type' => SettingType::Date,
                'group' => SettingGroup::HumanResources,
                'label' => 'Leave: charge compressed workweek days at 1.25 from',
                'description' => 'From this date, a day of vacation, sick or forced leave on the 10-hour compressed workweek is charged as 1.25 days of credits (an 8-hour day is 1); other leaves stay at 1 a day. Leave on earlier dates is charged one for one. Empty: always one for one.',
                'default' => '2027-01-01',
            ],
            // HR-6: the Director IV's supervisor (Supervisors), outside IMIS.
            'hr_csc_chairperson' => [
                'type' => SettingType::String,
                'group' => SettingGroup::HumanResources,
                'label' => 'Chairperson of the Civil Service Commission',
                'description' => 'Shown as the immediate supervisor of the Director IV (leave).',
                'default' => 'Atty. Marilyn B. Yap, DPA',
                'constraints' => ['max' => 150],
            ],
            // CSC OM No. 59, s. 2026, Annex A: recommends the Director IV's vacation and forced leave.
            'hr_csc_assistant_commissioner' => [
                'type' => SettingType::String,
                'group' => SettingGroup::HumanResources,
                'label' => 'Assistant Commissioner for Support and Administrative Services',
                'description' => 'Recommends the vacation and forced leave of the Director IV on the printed form. Empty: the line is left blank.',
                'default' => '',
                'constraints' => ['max' => 150],
            ],
            'hr_service_record_branch' => [
                'type' => SettingType::String,
                'group' => SettingGroup::HumanResources,
                'label' => 'Service Record branch',
                'description' => 'The Branch column of the Service Record (National, for a national government agency).',
                'default' => 'National',
                'constraints' => ['required' => true, 'max' => 50],
            ],
            // The portal's "Needs your attention" (App\Support\Portal\NeedsAttention).
            'attention_urgent_after_days' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::HumanResources,
                'label' => 'Reminders: days before an item turns red',
                'description' => 'In "Needs your attention", anything waiting this many days or more (leave and payslips to approve, DTR days, PDS, L&D, corrections, SALNs, payrolls, items sent back) is marked urgent and listed first (1–30).',
                'default' => 3,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 30],
            ],
            // ROO No. 299, s. 2026: DTRs and supporting documents are due on or before the 5th calendar day of the following month.
            'attention_dtr_sign_due_basis' => [
                'type' => SettingType::Select,
                'group' => SettingGroup::HumanResources,
                'label' => 'DTR due: counted in',
                'description' => 'calendar: the day of the month as it falls (ROO No. 299, s. 2026: the 5th calendar day). working: the Nth weekday that is not a holiday.',
                'default' => 'calendar',
                'constraints' => ['required' => true, 'options' => ['calendar', 'working']],
            ],
            'attention_dtr_sign_due_day' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::HumanResources,
                'label' => 'DTR due: day of the following month',
                'description' => 'Last month\'s DTR and supporting documents are due on or before this day (1–28, counted as set above). Staff are reminded, and it turns red once the day has passed. Change it if the Regional Office Order changes.',
                'default' => 5,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 28],
            ],

            // Security policy, read through App\Support\Security\SecurityPolicy.
            'security_idle_timeout_minutes' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Idle timeout (minutes)',
                'description' => 'Signs a user out after this long without activity (5–720). Leave empty to use the server default (SESSION_LIFETIME). "Remember me" sign-ins are exempt.',
                'default' => null,
                'constraints' => ['min' => 5, 'max' => 720],
            ],
            'security_session_limit_minutes' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Maximum sign-in length (minutes)',
                'description' => 'Signs a user out this long after they signed in, however active they are (30–1440). Leave empty to use the server default (SESSION_ABSOLUTE_LIFETIME).',
                'default' => null,
                'constraints' => ['min' => 30, 'max' => 1440],
            ],
            'security_remember_days' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => '"Keep me signed in" lasts (days)',
                'description' => 'How long a browser that ticked "Keep me signed in" stays signed in (1–90). 0 removes the option for everyone. Ending a session, a password change or a reset still signs those browsers out.',
                'default' => 14,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 90],
            ],
            'security_remember_privileged' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Security,
                'label' => '"Keep me signed in" for HR, payroll and admin accounts',
                'description' => 'Accounts that can open other people\'s HR, payroll or SALN records, or manage users and settings, look after personal data under RA 10173. Leave this off so they sign in again each time and the idle and maximum-length limits always apply to them.',
                'default' => false,
            ],
            'security_login_max_attempts' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Failed sign-ins before lockout',
                'description' => 'Wrong passwords allowed for one username from one address before sign-in is locked (3–20).',
                'default' => 5,
                'constraints' => ['required' => true, 'min' => 3, 'max' => 20],
            ],
            'security_lockout_minutes' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Lockout length (minutes)',
                'description' => 'How long sign-in stays locked after too many failures (1–1440).',
                'default' => 15,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 1440],
            ],
            'password_policy_min_length' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Minimum password length',
                'description' => 'Passwords always need letters and numbers; this sets how long they must be (8–64).',
                'default' => 8,
                'constraints' => ['required' => true, 'min' => 8, 'max' => 64],
            ],
            'security_remember_accounts' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Security,
                'label' => 'Remember accounts on the login page',
                'description' => 'After someone signs in, their name, username and photo link are saved automatically on that browser, so the login page can show a card to pick instead of typing the username. People can remove a card themselves. Passwords are never saved. Turn off if staff share computers.',
                'default' => true,
            ],
            'security_passkeys' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Security,
                'label' => 'Allow fingerprint / face sign-in',
                'description' => 'People can add their phone or laptop (passkey) in Account settings and sign in with a fingerprint, face or screen-lock PIN instead of a password. The password always still works. Turn off to stop passkey sign-in and adding devices at once; devices already added are kept and work again when you turn it back on.',
                'default' => true,
            ],
            'account_inactive_days' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Deactivate after days without signing in',
                'description' => 'Accounts nobody has signed in to for this many days are deactivated overnight (30–730). Counts from the last sign-in, creation or reactivation. Super Administrators are never deactivated automatically. 0 turns this off.',
                'default' => 0,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 730, 'min_unless_zero' => 30],
            ],
            'password_policy_mixed_case' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Security,
                'label' => 'Require upper- and lowercase letters',
                'description' => 'New passwords must mix capital and small letters.',
                'default' => false,
            ],
            'password_policy_symbols' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Security,
                'label' => 'Require a symbol',
                'description' => 'New passwords must include a symbol such as ! or #.',
                'default' => false,
            ],
            'password_policy_expiry_days' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Password expiry (days)',
                'description' => 'After this many days users must choose a new password before continuing (30–365). 0 means passwords never expire.',
                'default' => 0,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 365, 'min_unless_zero' => 30],
            ],
            'password_policy_history' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Security,
                'label' => 'Block reuse of recent passwords',
                'description' => 'How many previous passwords can\'t be chosen again (0–24). 0 only blocks the current one.',
                'default' => 0,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 24],
            ],

            // Run by imis:backup (scheduled nightly in routes/console.php).
            'backup_schedule_enabled' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Backups,
                'label' => 'Back up the database every night',
                'description' => 'Saves a compressed backup in the server\'s private storage at 02:00. Copy them off the server from time to time: a backup on the same disk doesn\'t survive losing that disk.',
                'default' => true,
            ],
            'backup_keep_count' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Backups,
                'label' => 'Backups to keep',
                'description' => 'The newest backups kept on the server (1–90); older automatic and manual ones are deleted after each new backup.',
                'default' => 14,
                'constraints' => ['required' => true, 'min' => 1, 'max' => 90],
            ],

            // Run by imis:prune-logs (scheduled nightly in routes/console.php).
            'retention_login_history_months' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Retention,
                'label' => 'Login history (months)',
                'description' => 'Sign-ins and sign-outs older than this are deleted (6–120). 0 keeps them forever.',
                'default' => 24,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 120, 'min_unless_zero' => 6],
            ],
            'retention_system_access_months' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Retention,
                'label' => 'System access logs (months)',
                'description' => 'Records of systems opened from the portal older than this are deleted (6–120). 0 keeps them forever.',
                'default' => 24,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 120, 'min_unless_zero' => 6],
            ],
            'retention_audit_log_months' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Retention,
                'label' => 'Audit and security log (months)',
                'description' => 'Audit entries (changes, sign-in failures, lockouts) older than this are deleted (12–240), except personal-data access, below. 0 keeps them forever.',
                'default' => 0,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 240, 'min_unless_zero' => 12],
            ],
            'retention_personal_data_access_months' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Retention,
                'label' => 'Personal-data access entries (months)',
                'description' => 'Who viewed or printed an employee\'s HR records (RA 10173). Entries older than this are deleted (36–240). 0 keeps them forever.',
                'default' => 0,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 240, 'min_unless_zero' => 36],
            ],
            'retention_notifications_months' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Retention,
                'label' => 'Notifications (months)',
                'description' => 'Bell notifications already read are deleted after this long; unread ones are kept twice as long (1–60). 0 keeps them forever.',
                'default' => 6,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 60, 'min_unless_zero' => 1],
            ],
            'retention_executive_history_months' => [
                'type' => SettingType::Integer,
                'group' => SettingGroup::Retention,
                'label' => 'Executive Dashboard history (months)',
                'description' => 'Past figures behind the dashboard\'s trends older than this are deleted (3–120). 0 keeps them forever.',
                'default' => 24,
                'constraints' => ['required' => true, 'min' => 0, 'max' => 120, 'min_unless_zero' => 3],
            ],
            'push_notifications_enabled' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Notifications,
                'label' => 'Allow push notifications',
                'description' => 'Lets staff switch on push notifications for their phones and computers (Account → Notification settings). They only say something new arrived. Turning this off stops all pushes at once; the devices stay listed and resume if it is turned back on. Needs HTTPS and the VAPID keys in the server\'s .env.',
                'default' => false,
            ],
            'email_include_remarks' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Notifications,
                'label' => 'Include remarks in emails',
                'description' => 'Off: a notification sent by email leaves out the remarks, reasons and notes (a disapproval\'s reason, the Committee\'s remarks) and says to open IMIS to see them, so they stay inside IMIS (RA 10173). The bell always shows them.',
                'default' => false,
            ],
            'executive_alerts' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Executive,
                'label' => 'Alerts',
                'description' => 'Notify Executive Dashboard viewers (the bell) when a figure falls behind its target, or a system\'s figures stop updating.',
                'default' => true,
            ],
            'executive_weekly_digest' => [
                'type' => SettingType::Boolean,
                'group' => SettingGroup::Executive,
                'label' => 'Weekly summary',
                'description' => 'Every Monday at 7:00 AM, send Executive Dashboard viewers a summary by email and the bell: systems needing attention and figures off target.',
                'default' => false,
            ],
        ];
    }

    public static function default(string $key): string|int|bool|null
    {
        $definition = self::definitions()[$key]
            ?? throw new InvalidArgumentException("Unknown setting [{$key}].");

        return $definition['default'];
    }

    /**
     * `password_policy_*` keys describe rules for passwords, never a
     * password, so only the part after the prefix is checked against the
     * credential guard (`password_policy_secret` is still refused).
     */
    private static function withoutPolicyPrefix(string $key): string
    {
        return str_starts_with($key, self::PASSWORD_POLICY_PREFIX) ? substr($key, strlen(self::PASSWORD_POLICY_PREFIX)) : $key;
    }

    public static function sync(): void
    {
        $definitions = self::definitions();
        $positions = [];

        foreach ($definitions as $key => $definition) {
            if (preg_match(self::FORBIDDEN_KEY_PATTERN, self::withoutPolicyPrefix($key))) {
                throw new LogicException("Setting [{$key}] looks like a credential; secrets belong in the environment, not in settings.");
            }

            $editable = $definition['editable'] ?? true;
            $group = $definition['group'];
            $positions[$group->value] = ($positions[$group->value] ?? 0) + 1;

            $setting = Setting::query()->where('key', $key)->first()
                ?? (new Setting)->forceFill(['key' => $key]);

            $setting->forceFill([
                'type' => $definition['type'],
                'group' => $group,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'editable' => $editable,
                'constraints' => $definition['constraints'] ?? null,
                'sort_order' => $positions[$group->value],
            ]);

            if (! $setting->exists || ! $editable) {
                $setting->value = $definition['type']->serialize($definition['default']);
            }

            $setting->save();
        }

        Setting::query()->whereNotIn('key', array_keys($definitions))->get()->each->delete();

        // The model events already flush, but seeders may run with model
        // events disabled (WithoutModelEvents).
        Settings::flush();
    }
}
