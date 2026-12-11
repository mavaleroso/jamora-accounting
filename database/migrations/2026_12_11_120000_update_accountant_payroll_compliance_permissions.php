<?php

use App\Enums\RoleEnum;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $accountant = Role::query()->where('name', RoleEnum::Accountant->value)->where('guard_name', 'web')->first();
        if (! $accountant) {
            return;
        }

        foreach (['payroll.run', 'compliance.verify'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $accountant->givePermissionTo(['payroll.run', 'compliance.verify']);
        $accountant->revokePermissionTo(['portal.view', 'attendance.punch', 'leave.file']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $accountant = Role::query()->where('name', RoleEnum::Accountant->value)->where('guard_name', 'web')->first();
        if (! $accountant) {
            return;
        }

        $accountant->revokePermissionTo(['payroll.run', 'compliance.verify']);
        $accountant->givePermissionTo(['portal.view', 'attendance.punch', 'leave.file']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
