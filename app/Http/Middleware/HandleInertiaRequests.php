<?php

namespace App\Http\Middleware;

use App\Enums\FeedbackStatus;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Changelog;
use App\Models\Feedback;
use App\Support\Branding\Branding;
use App\Support\Guide\UserGuide;
use App\Support\HR\Dtr\DtrEntryVerification;
use App\Support\HR\HrQueues;
use App\Support\HR\Leave\ForcedLeaveSchedules;
use App\Support\HR\Leave\LeaveApplications;
use App\Support\HR\Payroll\PayrollAccounting;
use App\Support\HR\Payroll\PayslipApprovers;
use App\Support\Security\SecurityPolicy;
use App\Support\Security\SessionLimits;
use App\Support\Settings\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    // Honorific and whole first name, for greetings; null when the account has none.
                    'greeting' => $user->greetingName(),
                    'username' => $user->username,
                    'email' => $user->email,
                    // Shown under the name in the header; may be null.
                    'position' => $user->position,
                    // Header avatar; null falls back to initials.
                    'profile_photo_url' => $user->profile_photo_url,
                    // "Last login" in the account menu — the sign-in before this one.
                    'previous_login_at' => $user->previous_login_at?->toIso8601String(),
                ] : null,
                'roles' => $user
                    ? $user->activeRoles->pluck('name')->values()
                    : [],
                // A Super Administrator passes every server check, so the client
                // lists every permission too: a newly added one shows its buttons
                // before the seeder has attached it to the role.
                'permissions' => $user
                    ? ($user->hasRole(RoleName::SuperAdmin)
                        ? collect(PermissionName::cases())->pluck('value')
                        : $user->permissions()->pluck('name'))->values()
                    : [],
            ],
            'app' => [
                'version' => fn () => Changelog::currentVersion(),
                // Shows the sidebar's Developer group (its routes exist only locally).
                'local' => app()->environment('local'),
            ],
            // Menu entries that depend on more than a permission (navigation `flag`).
            'flags' => fn () => $user ? [
                // HR-6b: a supervisor, HR certifier, the Head or an OIC.
                'leaveApprover' => app(LeaveApplications::class)->isApprover($user),
                'leaveScheduler' => app(ForcedLeaveSchedules::class)->canOpen($user),
                // DTR: supervises or heads people whose entered days they verify.
                'dtrVerifier' => app(DtrEntryVerification::class)->employeeIdsFor($user)->isNotEmpty(),
                // HR-8: whether employees may open their own earnings and payslips.
                'paySelfService' => (bool) Settings::get('payroll_self_service'),
                // HR-8: the head of HRD, or someone designated head of HRD.
                'payslipApprover' => app(PayslipApprovers::class)->isApprover($user),
                // HR-8: the Accountant III (or `payroll.tax`), who enters withholding tax on payrolls.
                'payrollTaxReviewer' => app(PayrollAccounting::class)->isReviewer($user),
            ] : [],
            // Counts shown on sidebar entries (navigation `badge`), only to
            // those who may open the page behind them.
            'badges' => fn () => $user ? [
                'feedback' => $user->hasPermission(PermissionName::FeedbackView->value)
                    ? Feedback::query()->where('status', FeedbackStatus::New)->whereNull('seen_at')->count()
                    : 0,
                ...HrQueues::countsFor($user),
            ] : [],
            // The User Guide article for this page: PageHeader's "How does this work?" link.
            'help' => fn () => $user ? app(UserGuide::class)->articleFor($user, $request->path()) : null,
            // A password that must be changed first opens the required-change dialog.
            'passwordChange' => function () use ($user, $request): ?array {
                $reason = $user ? SecurityPolicy::passwordChangeReason($user, $request->session()->get(SecurityPolicy::CHANGE_REASON_SESSION_KEY)) : null;

                return $reason
                    ? ['reason' => $reason, 'requirements' => SecurityPolicy::passwordRequirements(), 'expiryDays' => SecurityPolicy::expiryDays()]
                    : null;
            },
            // The top-bar bell.
            'notifications' => fn () => $user ? ['unread' => $user->unreadNotifications()->count()] : null,
            // Drives the idle/absolute timeout warning; null when exempt.
            'sessionLimits' => fn () => $user ? app(SessionLimits::class)->forClient($request->session()) : null,
            // One-off confirmation messages ("You have been signed out.").
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'error' => fn () => $request->session()->get('error'),
                // Identifies this message. Partial reloads keep the old flash in the
                // page props, so the client toasts each id only once.
                'id' => fn () => $request->session()->has('status') || $request->session()->has('error') ? Str::uuid()->toString() : null,
                // Set right after signing in — drives the splash.
                'signedIn' => fn () => $request->session()->get('signed_in'),
                // HR's Excel import of a PDS, awaiting confirmation (see PdsImport).
                'pdsImport' => fn () => $request->session()->get('pds_import'),
            ],
            // Admin-3, Admin → Branding: logos, sign-in background, header name (cached).
            'branding' => fn () => Branding::shared(),
            // An explicit whitelist of display settings (one cached read),
            // never the whole settings table.
            'portal' => fn () => [
                'name' => Settings::get('portal_name'),
                'organization' => Settings::get('organization_name'),
                'notice' => $user && Settings::get('portal_notice_enabled')
                    ? Settings::get('portal_notice')
                    : null,
            ],
        ];
    }
}
