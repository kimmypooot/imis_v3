<?php

namespace App\Support\Portal;

use App\Enums\LeaveApplicationStatus;
use App\Models\Activity;
use App\Models\ApprovalDelegation;
use App\Models\DashboardTip;
use App\Models\LeaveApplication;
use App\Models\LeaveApplicationStep;
use App\Models\PayslipRequest;
use App\Models\User;
use App\Support\Notifications\NotificationPreferences;
use App\Support\Notifications\PushNotifications;
use App\Support\Settings\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard's "Tip" card: one short pointer at a time to something in
 * IMIS a person may not know about, each shown only where it applies to
 * them (no "request a payslip" for someone without an employee record, no
 * email tip once they get emails). One-time setup (signature, PDS,
 * fingerprint) stays in GettingStarted, not here.
 *
 * The tips are built in; administrators reword or switch them off in
 * Admin → Dashboard Tips (a DashboardTip row; none = the default). A tip a
 * person closes never comes back for them.
 */
final class DashboardTips
{
    /**
     * key → who it is for (shown to administrators), its default title and
     * text, and where its link goes (null: nothing to open).
     *
     * @var array<string, array{audience: string, title: string, body: string, href: string|null, action: string|null}>
     */
    public const DEFINITIONS = [
        'go_to' => [
            'audience' => 'Everyone',
            'title' => 'Jump anywhere with Ctrl+K',
            'body' => 'Press Ctrl+K (⌘+K on a Mac) on any page to go straight to another page, a system or a form.',
            'href' => null,
            'action' => null,
        ],
        'email_notifications' => [
            'audience' => 'People with an email address who get no notification by email',
            'title' => 'Get your notifications by email too',
            'body' => 'Leave decisions, payslip approvals and other notifications can also reach your inbox. Choose which ones in Notification settings.',
            'href' => '/account/notifications',
            'action' => 'Choose',
        ],
        'leave_progress' => [
            'audience' => 'Employees with a leave application under way',
            'title' => 'See where your leave application is',
            'body' => 'My Leave Applications shows the status of each application and who acts on it next.',
            'href' => '/my/leave/applications',
            'action' => 'Open',
        ],
        'leave_oic' => [
            'audience' => 'Supervisors who recommend leave and have never handed it over',
            'title' => 'Going on leave? Hand over your approvals',
            'body' => 'Under "Going out of office?" on Leave Approvals, name a colleague to act for you while you are away, so applications do not wait.',
            'href' => '/leave/approvals',
            'action' => 'Set it up',
        ],
        'payslip_request' => [
            'audience' => 'Employees who have not requested a payslip in IMIS',
            'title' => 'Request your payslip online',
            'body' => 'Ask for your payslip in IMIS. Once the head of HRD approves it, you can open and print it yourself.',
            'href' => '/my/payslips',
            'action' => 'Request',
        ],
        'leave_calendar' => [
            'audience' => 'Employees',
            'title' => 'Your leave on a calendar',
            'body' => 'My Leave has a calendar of the leave you filed, month by month.',
            'href' => '/my/leave/calendar',
            'action' => 'Open calendar',
        ],
        'service_record' => [
            'audience' => 'Employees',
            'title' => 'Print your Service Record',
            'body' => 'Your Service Record is kept up to date from the plantilla. View or print it whenever you need it.',
            'href' => '/my/service-record',
            'action' => 'View',
        ],
        'data_corrections' => [
            'audience' => 'Employees',
            'title' => 'Spot a mistake in your record?',
            'body' => 'Send HR a correction request from IMIS and follow it until it is done.',
            'href' => '/my/corrections',
            'action' => 'Request a correction',
        ],
        'record_access' => [
            'audience' => 'Employees',
            'title' => 'See who opened your record',
            'body' => 'IMIS logs every time someone other than you views your HR record, as the Data Privacy Act requires. You can see that list.',
            'href' => '/my/record-access',
            'action' => 'See the list',
        ],
        'dtr_missed_punch' => [
            'audience' => 'Employees',
            'title' => 'Did the fingerprint reader miss you?',
            'body' => 'On My DTR you can enter your times for a day the reader missed. Your supervisor then verifies them.',
            'href' => '/my/dtr',
            'action' => 'Open My DTR',
        ],
        'dtr_sign' => [
            'audience' => 'Employees',
            'title' => 'Generate your DTR in IMIS',
            'body' => 'Once a month is over, generate your DTR on My DTR. That records it with HRD and enables printing; the printed form carries a code anyone can use to check it.',
            'href' => '/my/dtr',
            'action' => 'Open My DTR',
        ],
        'wellness_leave' => [
            'audience' => 'Employees',
            'title' => 'You have Wellness Leave',
            'body' => 'Under CSC MC No. 01, s. 2026 you get 5 days of Wellness Leave a year, up to 3 in a row. File it like any other leave.',
            'href' => '/my/leave/apply',
            'action' => 'File leave',
        ],
        'monetization' => [
            'audience' => 'Employees',
            'title' => 'Convert leave to cash',
            'body' => 'Once a year you can monetize part of your Vacation Leave in IMIS. HR\'s approval sets the final amount.',
            'href' => '/my/leave/monetization',
            'action' => 'See how much',
        ],
        'flexible_work' => [
            'audience' => 'Employees',
            'title' => 'Flexitime, a compressed week or work from home',
            'body' => 'Apply for a flexible work arrangement (CSC MC No. 06, s. 2022) and file your weekly reports, all in IMIS.',
            'href' => '/my/flexible-work',
            'action' => 'Apply',
        ],
        'earnings' => [
            'audience' => 'Employees',
            'title' => 'Your pay at a glance',
            'body' => 'My Earnings shows what your latest payroll gave and took, and your recurring deductions with their schedule.',
            'href' => '/my/earnings',
            'action' => 'Open My Earnings',
        ],
        'pds_print' => [
            'audience' => 'Employees who have started their PDS',
            'title' => 'Print your PDS on the official form',
            'body' => 'My PDS prints on CS Form No. 212 (Revised 2026) or downloads as Excel, ready to attach to an application.',
            'href' => '/my/pds',
            'action' => 'Open My PDS',
        ],
        'learning_development' => [
            'audience' => 'Employees',
            'title' => 'Log your trainings',
            'body' => 'Add each training you attend to your Learning & Development log. Once HRD reviews it, it appears on your PDS.',
            'href' => '/my/learning-development',
            'action' => 'Open my L&D log',
        ],
        'file_201' => [
            'audience' => 'Employees',
            'title' => 'Your 201 file, online',
            'body' => 'My 201 File lists the documents HR keeps for you. View them or download a copy whenever you need one.',
            'href' => '/my/201-file',
            'action' => 'Open my 201 file',
        ],
        'saln' => [
            'audience' => 'Employees',
            'title' => 'Prepare your SALN in IMIS',
            'body' => 'Encode your SALN in IMIS, print it on the 2025 form, then hand the signed copy to HRD.',
            'href' => '/my/saln',
            'action' => 'Open My SALN',
        ],
        'push_notifications' => [
            'audience' => 'People who have not turned on notifications on any device (when the office allows them)',
            'title' => 'Get notified on your phone or computer',
            'body' => 'Turn on notifications for this device in Notification settings, so new ones reach you even when IMIS isn\'t open.',
            'href' => '/account/notifications',
            'action' => 'Turn on',
        ],
        'data_export' => [
            'audience' => 'Everyone',
            'title' => 'Download a copy of your data',
            'body' => 'Get a copy of what IMIS holds about you, as the Data Privacy Act allows. You choose which parts to include.',
            'href' => '/my/data-export',
            'action' => 'Download',
        ],
        'guide' => [
            'audience' => 'Everyone',
            'title' => 'How do I…?',
            'body' => 'The User Guide has short, step-by-step help for the things you do in IMIS.',
            'href' => '/guide',
            'action' => 'Open the guide',
        ],
        'activities' => [
            'audience' => 'People who can see the Calendar of Activities',
            'title' => 'Every office\'s activities in one calendar',
            'body' => 'The Calendar of Activities shows what each office has planned, and the monthly sheet prints or downloads as Excel.',
            'href' => '/activities',
            'action' => 'Open calendar',
        ],
        'appearance' => [
            'audience' => 'Everyone',
            'title' => 'Easier on the eyes at night',
            'body' => 'Choose Appearance in your user menu to switch IMIS to the dark theme.',
            'href' => null,
            'action' => null,
        ],
        'feedback' => [
            'audience' => 'Everyone',
            'title' => 'Help us improve IMIS',
            'body' => 'Send feedback, a suggestion or a problem you found. Replies appear under My Feedback.',
            'href' => '/my/feedback',
            'action' => 'Send feedback',
        ],
    ];

    /**
     * The tips for this person, in today's order: the list starts at a
     * different tip each day, so the card does not always open on the same one.
     *
     * @return list<array{key: string, title: string, body: string, href: string|null, action: string|null}>
     */
    public function for(User $user, ?Carbon $today = null): array
    {
        $saved = self::saved();
        $closed = DB::table('dashboard_tip_dismissals')->where('user_id', $user->id)->pluck('tip_key')->all();

        $tips = collect(self::DEFINITIONS)
            ->reject(fn (array $tip, string $key) => in_array($key, $closed, true) || ($saved->get($key)?->enabled === false))
            ->filter(fn (array $tip, string $key) => $this->applies($key, $user))
            ->map(fn (array $tip, string $key) => [
                'key' => $key,
                ...self::wording($key, $saved),
                'href' => $tip['href'],
                'action' => $tip['action'],
            ])
            ->values();

        if ($tips->isEmpty()) {
            return [];
        }

        $start = ($today ?? now())->dayOfYear % $tips->count();

        return [...$tips->slice($start)->all(), ...$tips->take($start)->all()];
    }

    /** Closes a tip for this person for good. */
    public static function dismiss(User $user, string $key): void
    {
        DB::table('dashboard_tip_dismissals')->insertOrIgnore(['user_id' => $user->id, 'tip_key' => $key, 'created_at' => now()]);
    }

    /**
     * Every built-in tip with the office's current wording, for Admin → Dashboard Tips.
     *
     * @return list<array{key: string, audience: string, title: string, body: string, href: string|null, enabled: bool, edited: bool, default: array{title: string, body: string}, updated_at: string|null}>
     */
    public static function catalog(): array
    {
        $saved = self::saved();

        return collect(self::DEFINITIONS)->map(fn (array $tip, string $key) => [
            'key' => $key,
            'audience' => $tip['audience'],
            ...self::wording($key, $saved),
            'href' => $tip['href'],
            'enabled' => $saved->get($key)?->enabled ?? true,
            'edited' => filled($saved->get($key)?->title) || filled($saved->get($key)?->body),
            'default' => ['title' => $tip['title'], 'body' => $tip['body']],
            'updated_at' => $saved->get($key)?->updated_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * @param  Collection<string, DashboardTip>  $saved
     * @return array{title: string, body: string}
     */
    private static function wording(string $key, Collection $saved): array
    {
        return [
            'title' => $saved->get($key)?->title ?: self::DEFINITIONS[$key]['title'],
            'body' => $saved->get($key)?->body ?: self::DEFINITIONS[$key]['body'],
        ];
    }

    /** @return Collection<string, DashboardTip> */
    private static function saved(): Collection
    {
        return DashboardTip::query()->get()->keyBy('key');
    }

    /** Whether the tip is about something this person has and has not used yet. */
    private function applies(string $key, User $user): bool
    {
        $employee = $user->employee;

        return match ($key) {
            'go_to', 'appearance', 'feedback', 'data_export', 'guide' => true,
            'push_notifications' => PushNotifications::isEnabled() && $user->pushSubscriptions()->doesntExist(),
            'pds_print' => $employee !== null && $employee->pdsProfile()->exists(),
            'email_notifications' => filled($user->email) && collect(NotificationPreferences::for($user))
                ->reject(fn (array $kind) => $kind['kind'] === 'executive_digest')
                ->doesntContain('email', true),
            'leave_progress' => $employee !== null && LeaveApplication::query()->where('employee_id', $employee->id)
                ->whereIn('status', [LeaveApplicationStatus::ForReview, LeaveApplicationStatus::Returned])->exists(),
            'leave_oic' => Settings::get('leave_approval_mode') === 'system' && LeaveApplicationStep::query()->where('role', 'supervisor')->where('assigned_to', $user->id)->exists()
                && ApprovalDelegation::query()->where('delegator_id', $user->id)->doesntExist(),
            'payslip_request' => $employee !== null && Settings::get('payroll_self_service') && PayslipRequest::query()->where('employee_id', $employee->id)->doesntExist(),
            'leave_calendar', 'service_record', 'data_corrections', 'record_access', 'dtr_missed_punch', 'dtr_sign',
            'wellness_leave', 'monetization', 'flexible_work', 'learning_development', 'file_201', 'saln' => $employee !== null,
            'earnings' => $employee !== null && Settings::get('payroll_self_service'),
            'activities' => $user->can('viewAny', Activity::class),
            default => false,
        };
    }
}
