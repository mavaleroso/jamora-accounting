<?php

use App\Enums\RoleEnum;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Employee records, shift library & rosters, timekeeping management (adding time records and approving timesheets),
 * and performance reviews are owner-only (RoleEnum::OWNER_ONLY) and no longer granted to the Accountant role.
 */
return new class extends Migration
{
    private const REVOKED_FROM_ACCOUNTANT = [
        'libraries.employees.manage',
        'libraries.shifts.manage',
        'roster.manage',
        'attendance.manage',
        'evaluations.manage',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $accountant = Role::query()
            ->where('name', RoleEnum::Accountant->value)
            ->where('guard_name', 'web')
            ->first();

        if ($accountant) {
            $existing = Permission::query()
                ->where('guard_name', 'web')
                ->whereIn('name', self::REVOKED_FROM_ACCOUNTANT)
                ->pluck('name')
                ->all();

            if ($existing !== []) {
                $accountant->revokePermissionTo($existing);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $accountant = Role::query()
            ->where('name', RoleEnum::Accountant->value)
            ->where('guard_name', 'web')
            ->first();

        if ($accountant) {
            $existing = Permission::query()
                ->where('guard_name', 'web')
                ->whereIn('name', self::REVOKED_FROM_ACCOUNTANT)
                ->pluck('name')
                ->all();

            if ($existing !== []) {
                $accountant->givePermissionTo($existing);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
