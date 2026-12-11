<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingReportsAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_expenses_are_not_grantable_to_an_administrator(): void
    {
        $this->withoutVite();
        config(['app.owner_email' => 'accounting-owner@example.test']);
        $this->enableAdminModules();
        $owner = User::factory()->create(['email' => config('app.owner_email')]);
        $owner->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $admin = User::factory()->create();
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
        $expensePage = \App\Filament\Pages\AccountingExpenses::class;
        $reportPage = \App\Filament\Pages\AccountingReports::class;
        $url = $expensePage::getUrl(panel: 'admin');

        $this->actingAs($owner)->get($url)->assertOk();
        filament()->setCurrentPanel(filament()->getPanel('admin'));
        $this->assertNotContains($expensePage, \App\Filament\Resources\RoleResource::roleControlledPages());

        // Existing role settings must not grant access, even if the saved list named it.
        \App\Support\NavVisibility::setVisibleForRole('admin', [$expensePage, $reportPage]);
        \App\Support\NavVisibility::flushMemo();
        $this->actingAs($admin)->get($url)->assertForbidden();
        $reportUrl = $reportPage::getUrl(panel: 'admin');
        $this->get($reportUrl)->assertOk()->assertSee('Accounting Reports');
        $this->assertTrue($reportPage::shouldRegisterNavigation());

        \App\Support\NavVisibility::setHiddenForRole('admin', [$reportPage]);
        \App\Support\NavVisibility::flushMemo();
        $this->assertFalse($reportPage::shouldRegisterNavigation());
        $this->get($reportUrl)->assertForbidden();
    }

    public function test_report_routes_require_accounting_role_and_assigned_business(): void
    {
        $business = Business::create(['name'=>'Assigned']);
        $foreign = Business::create(['name'=>'Outside']);
        $ordinary = User::factory()->create();
        $accountant = User::factory()->create();
        $accountant->assignRole(User::ACCOUNTING_ROLE);
        $accountant->accountingBusinesses()->attach($business);
        foreach (['sales','payroll','profit'] as $report) {
            $params = ['report'=>$report,'business'=>$business->id,'from'=>'2026-11-01','until'=>'2026-11-30'];
            $this->actingAs($ordinary)->get(route('accounting.reports',$params))->assertForbidden();
            $this->get(route('accounting.reports.download',$params))->assertForbidden();
            $this->actingAs($accountant)->get(route('accounting.reports',$params))->assertOk()->assertDontSee('Outside');
            $this->get(route('accounting.reports.download',$params))->assertOk()->assertDownload('accounting-'.$report.'.csv');
            foreach (['xlsx','pdf'] as $format) {
                $this->actingAs($ordinary)->get(route('accounting.reports.download',$params+['format'=>$format]))->assertForbidden();
                $this->actingAs($accountant)->get(route('accounting.reports.download',$params+['format'=>$format]))->assertOk()->assertDownload('accounting-'.$report.'.'.$format);
                $this->getJson(route('accounting.reports.download',['business'=>$foreign->id,'format'=>$format]+$params))->assertUnprocessable();
            }
            $this->getJson(route('accounting.reports',['business'=>$foreign->id]+$params))->assertUnprocessable();
            $this->getJson(route('accounting.reports.download',['business'=>$foreign->id]+$params))->assertUnprocessable();
        }
    }
}
