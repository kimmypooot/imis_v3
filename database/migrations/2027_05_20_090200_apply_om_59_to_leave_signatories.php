<?php

use App\Support\Settings\SettingRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CSC OM No. 59, s. 2026: the Assistant Commissioner setting used by the
 * leave signatories, and the note in the 3.0.0-beta.3 What's New draft.
 */
return new class extends Migration
{
    private const DESCRIPTION = 'Printed vacation and forced leave forms now name the recommender and approver set by CSC OM No. 59, s. 2026, and HRD staff can no longer record decisions on their own leave.';

    public function up(): void
    {
        SettingRegistry::sync();

        $changelog = DB::table('changelogs')->where('version', '3.0.0-beta.3')->first();

        if (! $changelog || DB::table('changelog_items')->where('changelog_id', $changelog->id)->where('description', self::DESCRIPTION)->exists()) {
            return;
        }

        DB::table('changelog_items')->insert([
            'changelog_id' => $changelog->id,
            'type' => 'improvement',
            'description' => self::DESCRIPTION,
            'sort_order' => (int) DB::table('changelog_items')->where('changelog_id', $changelog->id)->max('sort_order') + 1,
        ]);
        DB::table('changelogs')->where('id', $changelog->id)->update(['updated_at' => now()]);
    }

    public function down(): void
    {
        // The setting row is harmless to keep, and a published release keeps its items.
    }
};
