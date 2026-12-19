<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Notes the Agency Directory in the 3.0.0-beta.3 What's New draft. Nothing is
 * added twice.
 */
return new class extends Migration
{
    private const VERSION = '3.0.0-beta.3';

    /** @var array<int, array{type: string, description: string}> */
    private const ITEMS = [
        [
            'type' => 'feature',
            'description' => 'The Agency Directory: every government agency in Region VIII with its head and HRMO contacts, under Directory. Filter by field office or sector, search, and export the list. Staff of a field office can add and update the agencies of their own office.',
        ],
        [
            'type' => 'improvement',
            'description' => 'Opening a window no longer makes the page behind it shift sideways.',
        ],
    ];

    public function up(): void
    {
        $changelog = DB::table('changelogs')->where('version', self::VERSION)->first();

        if (! $changelog) {
            return;
        }

        DB::transaction(function () use ($changelog) {
            $added = false;

            foreach (self::ITEMS as $item) {
                $exists = DB::table('changelog_items')
                    ->where('changelog_id', $changelog->id)
                    ->where('description', $item['description'])
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('changelog_items')->insert([
                    'changelog_id' => $changelog->id,
                    'type' => $item['type'],
                    'description' => $item['description'],
                    'sort_order' => (int) DB::table('changelog_items')->where('changelog_id', $changelog->id)->max('sort_order') + 1,
                ]);

                $added = true;
            }

            if ($added) {
                DB::table('changelogs')->where('id', $changelog->id)->update(['updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // A published release keeps its items.
    }
};
