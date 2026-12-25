<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CSC OM No. 59, s. 2026, V.A: each office's annual forced leave schedule,
 * one line per person per year.
 */
return new class extends Migration
{
    private const DESCRIPTION = 'Forced leave schedule: heads of office enter their office\'s dates for the year, with work arrangement, credit equivalent and service coverage, for approval by the authority the rules name.';

    public function up(): void
    {
        Schema::create('forced_leave_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->json('dates');
            $table->string('coverage', 300);
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'year']);
        });

        $changelog = DB::table('changelogs')->where('version', '3.0.0-beta.3')->first();

        if ($changelog) {
            DB::table('changelog_items')->insert([
                'changelog_id' => $changelog->id,
                'type' => 'feature',
                'description' => self::DESCRIPTION,
                'sort_order' => (int) DB::table('changelog_items')->where('changelog_id', $changelog->id)->max('sort_order') + 1,
            ]);
            DB::table('changelogs')->where('id', $changelog->id)->update(['updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('forced_leave_schedules');
    }
};
