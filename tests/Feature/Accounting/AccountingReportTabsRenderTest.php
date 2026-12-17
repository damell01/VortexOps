<?php

namespace Tests\Feature\Accounting;

use App\Filament\Pages\AccountingExpenses;
use App\Filament\Pages\AccountingReports;
use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every accounting report view opens for the owner and stays shut for people without access. */
class AccountingReportTabsRenderTest extends TestCase
{
    use RefreshDatabase;

    private const DATES = ['from' => '2026-12-01', 'until' => '2026-12-14'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.owner_email' => 'owner-tabs@example.test']);
        \App\Models\Setting::set('enabled_admin_modules', json_encode(array_keys(\App\Support\AdminModules::definitions())));
        \App\Support\AdminModules::flushMemo();
    }

    /** @return array<string, array<string, mixed>> */
    private function views(int $business): array
    {
        $views = [];
        foreach (['profit', 'sales', 'payroll', 'loans'] as $report) {
            $views[$report] = ['report' => $report, 'business' => $business] + self::DATES;
            $views[$report.' (original report)'] = ['report' => $report, 'business' => $business, 'classic' => 1] + self::DATES;
        }
        $views['expenses'] = ['report' => 'profit', 'worksheet' => 'expenses', 'business' => $business] + self::DATES;
        $views['profit overview'] = ['report' => 'profit', 'view' => 'dashboard', 'business' => $business] + self::DATES;

        return $views;
    }

    public function test_each_report_tab_renders_for_the_owner(): void
    {
        $business = Business::create(['name' => 'Tab render business']);
        $owner = User::factory()->create(['email' => 'owner-tabs@example.test']);
        $this->assertTrue($owner->isOwner());
        $this->actingAs($owner);

        foreach ($this->views($business->id) as $name => $query) {
            $response = $this->get(AccountingReports::getUrl($query, panel: 'admin'));
            $this->assertSame(200, $response->status(), $name.' should open for the owner');
            $response->assertSee('Tab render business');
            if (! isset($query['classic']) && ! isset($query['view'])) {
                // The interactive workbook: one page title, every tab and the exports.
                $response->assertSee('vxa-book', false)
                    ->assertSee('Accounting Reports')
                    ->assertSeeInOrder(['Totals / Profit', 'Sales', 'Payroll', 'Loans', 'Expenses'])
                    ->assertSee('Download CSV')->assertSee('Export workbook .xlsx')->assertSee('Original reports / PDF')
                    ->assertSee('Expand all')->assertSee('Filtered total');
            }
        }

        foreach (['profit', 'sales', 'payroll', 'loans', 'expenses'] as $sheet) {
            $this->getJson(route('accounting.workbook', ['sheet' => $sheet, 'business' => $business->id] + self::DATES))
                ->assertOk()->assertJsonStructure(['columns', 'rows']);
        }

        $this->get(AccountingExpenses::getUrl(panel: 'admin'))->assertOk();
    }

    public function test_report_tabs_refuse_people_without_access(): void
    {
        $business = Business::create(['name' => 'Tab render business']);
        $staff = User::factory()->create();
        $this->assertFalse(AccountingReports::canAccess());
        $this->actingAs($staff);
        $this->assertFalse(AccountingReports::canAccess());

        foreach ($this->views($business->id) as $name => $query) {
            $this->assertSame(403, $this->get(AccountingReports::getUrl($query, panel: 'admin'))->status(), $name.' should be refused');
        }
        foreach (['profit', 'sales', 'payroll', 'loans', 'expenses'] as $sheet) {
            $this->getJson(route('accounting.workbook', ['sheet' => $sheet, 'business' => $business->id] + self::DATES))
                ->assertForbidden();
        }
        $this->get(AccountingExpenses::getUrl(panel: 'admin'))->assertForbidden();
    }
}
