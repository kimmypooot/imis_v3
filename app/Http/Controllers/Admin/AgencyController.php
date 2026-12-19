<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AgencySector;
use App\Enums\AuditEvent;
use App\Enums\Status;
use App\Enums\UnitType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agency\SaveAgencyRequest;
use App\Models\Agency;
use App\Models\OrganizationalUnit;
use App\Policies\AgencyPolicy;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Directory of Government Agencies in Region VIII. Listing, searching and
 * filtering happen in the page (a few hundred rows).
 */
class AgencyController extends Controller
{
    public function index(): Response
    {
        return $this->page('Admin/Agencies/Index');
    }

    /** The read-only copy staff see in the portal. */
    public function directory(): Response
    {
        return $this->page('Agencies/Index');
    }

    private function page(string $component): Response
    {
        $this->authorize('viewAny', Agency::class);

        $user = request()->user();

        return Inertia::render($component, [
            'agencies' => Agency::query()->with('contacts', 'organizationalUnit:id,name,short_name')->orderBy('name')->get(),
            'fieldOffices' => OrganizationalUnit::query()
                ->whereIn('unit_type', [UnitType::FieldOffice->value, UnitType::SatelliteOffice->value])
                ->where('plantilla_only', false)
                ->orderBy('name')->get(['id', 'name', 'short_name']),
            'sectors' => AgencySector::options(),
            'statusOptions' => Status::options(),
            'canManage' => $user->can('manage', Agency::class),
            'ownOfficeId' => app(AgencyPolicy::class)->ownOfficeId($user),
        ]);
    }

    public function store(SaveAgencyRequest $request): RedirectResponse
    {
        $agency = $this->save(new Agency, $request);

        $this->audit()->record(AuditEvent::AgencySaved, "Added agency {$agency->name}", $agency);

        return back()->with('status', "**{$agency->name}** was added.");
    }

    public function update(SaveAgencyRequest $request, Agency $agency): RedirectResponse
    {
        $this->save($agency, $request);

        $this->audit()->record(AuditEvent::AgencySaved, "Changed agency {$agency->name}", $agency);

        return back()->with('status', "**{$agency->name}** was saved.");
    }

    public function destroy(Agency $agency): RedirectResponse
    {
        $this->authorize('manage', Agency::class);

        $agency->delete();

        $this->audit()->record(AuditEvent::AgencyDeleted, "Deleted agency {$agency->name}", null, ['agency_id' => $agency->id]);

        return back()->with('status', "**{$agency->name}** was deleted.");
    }

    private function save(Agency $agency, SaveAgencyRequest $request): Agency
    {
        $data = $request->validated();

        $agency->fill($data)->save();
        $agency->contacts()->delete();
        $agency->contacts()->createMany($data['contacts'] ?? []);

        return $agency;
    }
}
