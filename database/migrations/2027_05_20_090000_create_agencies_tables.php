<?php

use App\Enums\PermissionName;
use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Directory of Government Agencies in Region VIII: an agency and its
 * contacts (heads and HRMOs, any number each).
 */
return new class extends Migration
{
    private const PERMISSIONS = [PermissionName::AgencyDirectoryView, PermissionName::AgencyDirectoryManage];

    public function up(): void
    {
        Schema::create('agencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizational_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sector');
            $table->string('name');
            $table->string('contact_no')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();

            $table->unique('name');
            $table->index(['organizational_unit_id', 'sector']);
        });

        Schema::create('agency_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->enum('role', ['head', 'hrmo']);
            $table->string('name');
            $table->string('position_title')->nullable();
            $table->string('contact_nos')->nullable();
            $table->string('emails')->nullable();
            $table->boolean('is_current')->default(true);
            $table->timestamps();
        });

        $ids = [];

        foreach (self::PERMISSIONS as $permission) {
            $ids[$permission->value] = Permission::query()->firstOrCreate(
                ['name' => $permission->value],
                [
                    'display_name' => str($permission->value)->replace('.', ' ')->headline(),
                    'description' => "Permission to {$permission->value}.",
                ],
            )->id;
        }

        // Every staff account can look an agency up; keeping the directory is separate.
        Role::baseline()->permissions()->syncWithoutDetaching([$ids[PermissionName::AgencyDirectoryView->value]]);
        PermissionCache::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_contacts');
        Schema::dropIfExists('agencies');

        Permission::query()->whereIn('name', array_map(fn (PermissionName $p) => $p->value, self::PERMISSIONS))
            ->get()->each(function (Permission $permission) {
                $permission->roles()->detach();
                $permission->delete();
            });

        PermissionCache::flush();
    }
};
