<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        $permissions = [
            'employee_loans.view',
            'employee_loans.create',
            'employee_loans.update',
            'employee_loans.delete',
            'employee_loans.restore',
            'employee_loans.approve',
        ];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        // Attach to common admin-style roles when present.
        foreach (['Admin', 'Owner', 'admin', 'owner', 'Business Owner'] as $roleName) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->givePermissionTo($permissions);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        $permissions = [
            'employee_loans.view',
            'employee_loans.create',
            'employee_loans.update',
            'employee_loans.delete',
            'employee_loans.restore',
            'employee_loans.approve',
        ];

        Permission::whereIn('name', $permissions)->delete();
    }
};
