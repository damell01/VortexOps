<?php

use App\Support\AdminModules;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * File Hub is ready for everyone, so its module is on. Each person still sees
 * only the folders and documents their roles can open. The owner can switch
 * it off again under Modules; this runs once and never turns it back on.
 */
return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('settings')->where('key', 'enabled_admin_modules')->first();
        if (! $row) {
            return; // No saved choice: the defaults already include File Hub.
        }

        $enabled = json_decode((string) $row->value, true);
        $enabled = is_array($enabled) ? $enabled : AdminModules::defaultEnabledSlugs();

        if (! in_array('files', $enabled, true)) {
            $enabled[] = 'files';
            DB::table('settings')->where('key', 'enabled_admin_modules')->update(['value' => json_encode(array_values($enabled)), 'updated_at' => now()]);
        }

        cache()->forget('setting:enabled_admin_modules');
    }

    public function down(): void
    {
    }
};
