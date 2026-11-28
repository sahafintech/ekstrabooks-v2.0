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
            'salary_advances.approve',
            'salary_advances.reject',
        ];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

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

        Permission::whereIn('name', [
            'salary_advances.approve',
            'salary_advances.reject',
        ])->delete();
    }
};
