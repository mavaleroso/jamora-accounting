<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'payroll.view',
            'payroll.manage',
            'payroll.run',
            'payroll.shared-programs.manage',
            'libraries.employees.manage',
            'compliance.view',
            'compliance.manage',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $role = Role::query()->firstOrCreate(
            ['name' => 'Payroll Only', 'guard_name' => 'web'],
            ['description' => 'Payroll, Employee Directory, Benefits Administration, and Compliance Management access.']
        );

        $role->update([
            'description' => 'Payroll, Employee Directory, Benefits Administration, and Compliance Management access.',
        ]);

        $role->syncPermissions($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::query()->where('name', 'Payroll Only')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
