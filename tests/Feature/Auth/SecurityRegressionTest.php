<?php

namespace Tests\Feature\Auth;

use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Support\Impersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_privileged_accounts_are_protected_from_non_owner_management(): void
    {
        config(['app.owner_email' => 'owner@example.test']);
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $admin = User::factory()->create();
        $peer = User::factory()->create();
        $employee = User::factory()->create();
        $role = Role::findOrCreate('admin', 'web');
        $admin->assignRole($role);
        $peer->assignRole($role);

        $this->assertFalse(UserResource::mayManageAccount($admin, $owner));
        $this->assertFalse(UserResource::mayManageAccount($admin, $peer));
        $this->assertTrue(UserResource::mayManageAccount($admin, $employee));
        $this->assertTrue(UserResource::mayManageAccount($owner, $peer));
        $this->assertFalse(UserResource::mayManageAccount(null, $employee));
    }

    public function test_mandatory_password_endpoint_rejects_normal_sessions(): void
    {
        $user = User::factory()->create(['must_change_password' => false]);
        $before = $user->password;
        $this->actingAs($user)->post(route('account.password.update'), [
            'password' => 'different-test-password-123',
            'password_confirmation' => 'different-test-password-123',
        ])->assertForbidden();
        $this->assertSame($before, $user->fresh()->password);
    }

    public function test_changed_owner_password_prevents_impersonation_restore(): void
    {
        config(['app.owner_email' => 'owner@example.test']);
        $owner = User::factory()->create(['email' => 'owner@example.test']);
        $target = User::factory()->create();
        $this->actingAs($owner);
        Impersonation::start($owner, $target);
        $owner->forceFill(['password' => Hash::make('new-test-password-123')])->save();
        $this->assertNull(Impersonation::stop());
        $this->assertGuest();
        $this->assertFalse(Impersonation::active());
    }

    public function test_excel_export_binds_formula_like_text_as_text(): void
    {
        $sheet = (new \PhpOffice\PhpSpreadsheet\Spreadsheet())->getActiveSheet();
        foreach ([new \App\Exports\ShowsExport(collect()), new \App\Exports\PayoutsExport(collect())] as $export) {
            $cell = $sheet->getCell('A1');
            $export->bindValue($cell, '=1+1');
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
            $export->bindValue($cell, -12.50);
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC, $cell->getDataType());
        }
    }
}
