<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Streamer Supervisor role (User::SHOW_SUPERVISOR_ROLE), so it can be
 * picked on the Users screen. What it allows lives in code; see
 * User::isShowSupervisor().
 */
return new class extends Migration {
    public function up(): void
    {
        Role::findOrCreate('streamer_supervisor', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Do not delete a role that may have been assigned to people.
    }
};
