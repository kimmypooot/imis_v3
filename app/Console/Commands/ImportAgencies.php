<?php

namespace App\Console\Commands;

use App\Enums\AgencySector;
use App\Enums\AuditEvent;
use App\Models\Agency;
use App\Models\OrganizationalUnit;
use App\Support\Audit\AuditLogger;
use Illuminate\Console\Command;

/**
 * One-time import of the legacy PSED agency directory from a CSV export
 * (columns as on the legacy page, without Action: FO/SO, Sector, Agency,
 * Agency Head, Position, Agency Contact, HRMO, HRMO Position, HRMO
 * Contact, Email). Re-running updates agencies by name.
 */
class ImportAgencies extends Command
{
    /** Legacy names that differ from the IMIS office names (Leyte I is Tacloban, Leyte II is Palo). */
    private const OFFICES = [
        'CSC Field Office - Leyte I' => 'CSC Field Office - Leyte (Tacloban)',
        'CSC Field Office - Leyte II' => 'CSC Field Office - Leyte (Palo)',
    ];

    protected $signature = 'imis:import-agencies {file : CSV with a header row}';

    protected $description = 'Import the legacy Directory of Government Agencies from a CSV file';

    public function handle(AuditLogger $audit): int
    {
        $handle = is_readable($this->argument('file')) ? fopen($this->argument('file'), 'r') : false;

        if (! $handle) {
            $this->error('Cannot read that file.');

            return self::FAILURE;
        }

        fgetcsv($handle);
        $count = 0;

        while (($r = fgetcsv($handle)) !== false) {
            $r = array_map('trim', array_pad($r, 10, ''));

            if ($r[2] === '') {
                continue;
            }

            $sector = AgencySector::tryFrom($r[1]);
            $office = OrganizationalUnit::query()->where('name', self::OFFICES[$r[0]] ?? $r[0])->first();

            if (! $sector || ! $office) {
                $this->warn("Skipped {$r[2]}: ".(! $sector ? "unknown sector '{$r[1]}'" : "no office matches '{$r[0]}'"));

                continue;
            }

            $agency = Agency::query()->updateOrCreate(
                ['name' => $r[2]],
                ['organizational_unit_id' => $office->id, 'sector' => $sector, 'contact_no' => $r[5] ?: null],
            );
            $agency->contacts()->delete();
            $agency->contacts()->createMany(array_values(array_filter([
                $r[3] !== '' ? ['role' => 'head', 'name' => $r[3], 'position_title' => $r[4] ?: null] : null,
                $r[6] !== '' ? ['role' => 'hrmo', 'name' => $r[6], 'position_title' => $r[7] ?: null, 'contact_nos' => $r[8] ?: null, 'emails' => $r[9] ?: null] : null,
            ])));
            $count++;
        }

        fclose($handle);
        $audit->record(AuditEvent::AgenciesImported, "Imported {$count} agencies from the legacy directory", null, ['count' => $count]);
        $this->info("Imported {$count} agencies.");

        return self::SUCCESS;
    }
}
