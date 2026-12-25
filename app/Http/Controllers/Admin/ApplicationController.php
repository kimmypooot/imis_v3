<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuditEvent;
use App\Enums\PermissionName;
use App\Enums\Status;
use App\Enums\Visibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Application\StoreApplicationRequest;
use App\Http\Requests\Application\UpdateApplicationMaintenanceRequest;
use App\Http\Requests\Application\UpdateApplicationRequest;
use App\Http\Requests\Application\UpdateApplicationStatusRequest;
use App\Models\Application;
use App\Models\Committee;
use App\Models\OrganizationalUnit;
use App\Support\Hub\HubConnection;
use App\Support\SystemAccess\OfficeAdminAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ApplicationController extends Controller
{
    /**
     * Listing fields are synced separately (pivot), never mass-assigned.
     */
    private const LISTING_FIELDS = ['listed_unit_ids', 'listed_committee_ids'];

    /** Hub Links Sync fields: saved only by someone who may sync (see ValidatesHubDatabase). */
    private const DATABASE_FIELDS = ['database_name', 'database_username', 'database_password', 'database_password_clear'];

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Application::class);
        $showDatabase = $request->user()->hasPermission(PermissionName::HubLinksSync->value);
        $hub = app(HubConnection::class);
        // A feed key made by Connect, shown on this one page load only.
        $newFeedKey = $request->session()->get('hub_feed_key');

        $applications = Application::query()
            ->with([
                'organizationalUnit:id,name,short_name',
                'roles' => fn ($query) => $query->withCount('accessGrants'),
                'listedUnits:id',
                'listedCommittees:id',
            ])
            ->withCount('accessGrants')
            ->when($request->string('search')->trim()->value(), function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('short_name', 'like', "%{$search}%");
                });
            })
            ->when($request->string('status')->value(), fn ($query, $status) => $query->where('status', $status))
            ->when(
                $request->integer('organizational_unit_id') ?: null,
                fn ($query, $unitId) => $query->where('organizational_unit_id', $unitId),
            )
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return Inertia::render('Admin/Applications/Index', [
            // Everything the legacy "Manage Projects" modal edits, per row.
            'applications' => $applications->map(fn (Application $application) => [
                ...$application->only([
                    'id', 'name', 'short_name', 'description', 'icon', 'url', 'category', 'external', 'featured',
                    'requires_access', 'sort_order', 'organizational_unit_id', 'under_maintenance', 'maintenance_message',
                ]),
                'status' => $application->status->value,
                'visibility' => $application->visibility->value,
                'maintenance_started_at' => $application->maintenance_started_at?->toIso8601String(),
                'new_until' => $application->new_until?->toDateString(),
                'retires_on' => $application->retires_on?->toDateString(),
                'office' => $application->organizationalUnit?->short_name ?: $application->organizationalUnit?->name,
                'users_count' => $application->access_grants_count,
                'deletable' => $application->status === Status::Inactive || $application->access_grants_count === 0,
                'listed_unit_ids' => $application->listedUnits->pluck('id'),
                'listed_committee_ids' => $application->listedCommittees->pluck('id'),
                ...($showDatabase ? [
                    'database_name' => $application->database_name,
                    'database_username' => $application->database_username,
                    'has_database_password' => filled($application->getRawOriginal('database_password')),
                ] : []),
                'hub' => [
                    'connected_at' => $application->hub_connected_at?->toIso8601String(),
                    'in_config' => $hub->listedInConfig($application),
                    'has_feed' => filled($application->feed_url),
                    'environment' => $hub->environment(
                        $application,
                        ($newFeedKey['application_id'] ?? null) === $application->id ? $newFeedKey['key'] : null,
                    ),
                ],
                'roles' => $application->roles->map(fn ($role) => [
                    ...$role->only(['id', 'name', 'code', 'description', 'launch_url', 'sort_order']),
                    'status' => $role->status->value,
                    'users_count' => $role->access_grants_count,
                ]),
            ]),
            'filters' => $request->only(['search', 'status', 'organizational_unit_id']),
            'canStartFeed' => $request->user()->hasPermission(PermissionName::ExecutiveManage->value),
            ...$this->formOptions(),
        ]);
    }

    public function store(StoreApplicationRequest $request): RedirectResponse
    {
        $application = new Application($request->safe()->except([...self::LISTING_FIELDS, ...self::DATABASE_FIELDS]));
        $request->fillHubDatabase($application);
        $application->save();
        $this->syncListings($request, $application);

        $this->audit()->record(AuditEvent::ApplicationCreated, "Created system {$application->name}", $application);
        app(OfficeAdminAccess::class)->syncApplication($application);

        return back()->with('status', "System **{$application->name}** was added. Add its roles next.");
    }

    public function update(UpdateApplicationRequest $request, Application $application): RedirectResponse
    {
        $application->fill($request->safe()->except([...self::LISTING_FIELDS, ...self::DATABASE_FIELDS]));
        $request->fillHubDatabase($application);
        $application->save();

        $this->audit()->recordChanges(AuditEvent::ApplicationUpdated, "Updated system {$application->name}", $application);
        $this->syncListings($request, $application);
        // Its office or listings may have changed: Division Chiefs / Field Directors follow.
        app(OfficeAdminAccess::class)->syncApplication($application);

        return back()->with('status', "System **{$application->name}** was saved.");
    }

    public function updateStatus(UpdateApplicationStatusRequest $request, Application $application): RedirectResponse
    {
        $application->update($request->validated());

        $verb = $this->activationVerb($application->status);

        $this->audit()->recordChanges(AuditEvent::ApplicationStatusChanged, "{$verb} system {$application->name}", $application);

        return back()->with('status', "System **{$application->name}** was ".strtolower($verb).'.');
    }

    public function destroy(Application $application): RedirectResponse
    {
        $this->authorize('delete', $application);

        if (! $application->isDeletable()) {
            return back()->with('error', "**{$application->name}** still has users with access. Deactivate it first, then delete it.");
        }

        $name = $application->name;

        $this->audit()->record(AuditEvent::ApplicationDeleted, "Deleted system {$name}", $application, [
            'short_name' => $application->short_name,
            'status' => $application->status->value,
            'roles' => $application->roles()->count(),
            'access_grants' => $application->accessGrants()->count(),
        ]);
        $application->delete();

        return back()->with('status', "System **{$name}** was deleted.");
    }

    /**
     * Starts maintenance, updates its message while it's running, or ends
     * it. The start time is kept across message edits.
     */
    public function updateMaintenance(UpdateApplicationMaintenanceRequest $request, Application $application): RedirectResponse
    {
        $wasUnderMaintenance = $application->under_maintenance;
        $message = $request->validated('maintenance_message') ?: null;

        if (! $request->boolean('under_maintenance')) {
            if ($wasUnderMaintenance) {
                $application->endMaintenance();
                $this->audit()->record(AuditEvent::ApplicationMaintenanceEnded, "Ended maintenance of system {$application->name}", $application);
            }

            return back()->with('status', "Maintenance of **{$application->name}** ended.");
        }

        $application->startMaintenance($message);

        if (! $wasUnderMaintenance) {
            $this->audit()->record(
                AuditEvent::ApplicationMaintenanceStarted,
                "Put system {$application->name} under maintenance",
                $application,
                ['message' => $message],
            );
        } else {
            $this->audit()->recordChanges(
                AuditEvent::ApplicationMaintenanceUpdated,
                "Updated the maintenance notice of system {$application->name}",
                $application,
            );
        }

        return back()->with('status', "**{$application->name}** is under maintenance.");
    }

    /**
     * Where else the system appears in the dashboard directory. Only
     * touched when the form sent the field, so an older client can't wipe
     * listings by omission. Changes are audited as names added/removed.
     */
    private function syncListings(Request $request, Application $application): void
    {
        $relations = [
            'listed_unit_ids' => ['listedUnits', OrganizationalUnit::class],
            'listed_committee_ids' => ['listedCommittees', Committee::class],
        ];

        foreach ($relations as $field => [$relation, $model]) {
            if (! $request->has($field)) {
                continue;
            }

            $this->recordPivotChange(
                AuditEvent::ApplicationListingsChanged,
                "Changed where system {$application->name} is listed",
                $application,
                $model,
                $application->{$relation}()->sync($request->input($field, [])),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'committeeOptions' => Committee::query()->active()->orderBy('name')->get(['id', 'name']),
            'statusOptions' => Status::options(),
            'visibilityOptions' => array_map(
                fn (Visibility $case) => ['value' => $case->value, 'label' => ucfirst($case->value)],
                Visibility::cases(),
            ),
            'organizationalUnitOptions' => OrganizationalUnit::query()->active()->workingOffices()->inOrder()->get(['id', 'name']),
        ];
    }
}
