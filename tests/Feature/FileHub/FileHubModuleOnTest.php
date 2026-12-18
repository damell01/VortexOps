<?php

namespace Tests\Feature\FileHub;

use App\Models\Setting;
use App\Support\AdminModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FileHubModuleOnTest extends TestCase
{
    use RefreshDatabase;

    private function runTurnOn(): void
    {
        (require database_path('migrations/2026_12_18_100000_turn_on_file_hub.php'))->up();
        AdminModules::flushMemo();
    }

    public function test_file_hub_is_on_by_default(): void
    {
        DB::table('settings')->where('key', 'enabled_admin_modules')->delete();
        cache()->forget('setting:enabled_admin_modules');
        AdminModules::flushMemo();

        $this->assertTrue(AdminModules::isEnabled('files'));
    }

    public function test_a_saved_module_list_gets_file_hub_once_and_keeps_the_rest(): void
    {
        Setting::set('enabled_admin_modules', json_encode(['streams', 'inventory']));
        $this->runTurnOn();

        $this->assertSame(['streams', 'inventory', 'files'], json_decode(DB::table('settings')->where('key', 'enabled_admin_modules')->value('value'), true));
        $this->assertTrue(AdminModules::isEnabled('files'));
        $this->assertTrue(AdminModules::isEnabled('streams'));
        $this->assertFalse(AdminModules::isEnabled('payouts'));
    }

    public function test_the_owner_can_still_switch_it_off(): void
    {
        Setting::set('enabled_admin_modules', json_encode(['streams']));
        AdminModules::flushMemo();

        $this->assertFalse(AdminModules::isEnabled('files'));
    }
}
