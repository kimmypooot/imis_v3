<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CSC OM No. 59, s. 2026: the written cancellation or recall order for service
 * exigency, and a supporting document on a manual leave credit entry.
 */
return new class extends Migration
{
    private const DESCRIPTION = 'Forced leave: recalls for service exigency record the written order and keep the days from forfeiture; the compliance report shows what is to be forfeited; leave credit entries can carry a supporting document, and employees are told of adjustments.';

    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->json('recall_order')->nullable();
            $table->decimal('exigency_days', 8, 3)->nullable();
        });
        Schema::table('leave_ledger_entries', function (Blueprint $table) {
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
        });

        $changelog = DB::table('changelogs')->where('version', '3.0.0-beta.3')->first();

        if ($changelog) {
            DB::table('changelog_items')->insert([
                'changelog_id' => $changelog->id,
                'type' => 'improvement',
                'description' => self::DESCRIPTION,
                'sort_order' => (int) DB::table('changelog_items')->where('changelog_id', $changelog->id)->max('sort_order') + 1,
            ]);
            DB::table('changelogs')->where('id', $changelog->id)->update(['updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('leave_applications', fn (Blueprint $table) => $table->dropColumn(['recall_order', 'exigency_days']));
        Schema::table('leave_ledger_entries', fn (Blueprint $table) => $table->dropColumn(['document_path', 'document_name']));
    }
};
