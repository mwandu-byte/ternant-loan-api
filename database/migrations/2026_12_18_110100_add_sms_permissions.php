<?php

use App\Support\BusinessOwnerRole;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * sms.send lets a business user message customers and manage the
     * business's sender ID and credit top-ups. Deployments only run
     * migrations, so the owner role gets it here; a fresh unseeded
     * database is left to the seeders.
     */
    public function up(): void
    {
        if (! Permission::where('guard_name', 'api')->exists()) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::firstOrCreate(['name' => 'sms.send', 'guard_name' => 'api']);

        foreach ([BusinessOwnerRole::NAME, 'admin'] as $roleName) {
            Role::where('name', $roleName)->where('guard_name', 'api')->first()?->givePermissionTo('sms.send');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'sms.send')->where('guard_name', 'api')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
