<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "New until" and "Retires on" dates for systems, shown as badges in the
 * Systems Directory. Sets them for TRAINS and for OTRS, which it replaces
 * (OTRS stays open to staff as an archive), and notes the change in the
 * 3.0.0-beta.3 draft. An OTRS description an admin has edited is kept.
 */
return new class extends Migration
{
    private const NOTE = 'Systems Directory: a new system shows a "New" badge, one about to close shows "Retiring" with its date, and one kept only for its records shows "Archive".';

    private const OLD_DESCRIPTION = 'Online registration for employee training programs';

    private const ARCHIVE_DESCRIPTION = 'Archive of past training records. For new registrations, use TRAINS.';

    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->date('new_until')->nullable()->after('sort_order');
            $table->date('retires_on')->nullable()->after('new_until');
        });

        DB::table('applications')->where('short_name', 'TRAINS')->update(['new_until' => '2027-01-31', 'updated_at' => now()]);
        DB::table('applications')->where('short_name', 'OTRS')->update(['retires_on' => '2026-12-31', 'updated_at' => now()]);
        DB::table('applications')
            ->where('short_name', 'OTRS')
            ->where('description', self::OLD_DESCRIPTION)
            ->update(['description' => self::ARCHIVE_DESCRIPTION]);

        $changelog = DB::table('changelogs')->where('version', '3.0.0-beta.3')->where('status', 'draft')->first();

        if (! $changelog || DB::table('changelog_items')->where('changelog_id', $changelog->id)->where('description', self::NOTE)->exists()) {
            return;
        }

        DB::table('changelog_items')->insert([
            'changelog_id' => $changelog->id,
            'type' => 'feature',
            'description' => self::NOTE,
            'sort_order' => (int) DB::table('changelog_items')->where('changelog_id', $changelog->id)->max('sort_order') + 1,
        ]);
    }

    public function down(): void
    {
        DB::table('applications')
            ->where('short_name', 'OTRS')
            ->where('description', self::ARCHIVE_DESCRIPTION)
            ->update(['description' => self::OLD_DESCRIPTION]);

        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['new_until', 'retires_on']);
        });
    }
};
