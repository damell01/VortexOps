<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingReportsAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_includes_exactly_one_livewire_runtime(): void
    {
        $this->withoutVite();
        $this->assertSame(1, preg_match_all(
            '~<script\b[^>]*\bsrc=["\x27][^"\x27]*/livewire(?:-[^/"\x27?]+)?/livewire(?:\.min)?\.js(?:\?[^"\x27]*)?["\x27]~i',
            $this->get('/admin/login')->assertOk()->getContent(),
        ));
    }

    public function test_native_accounting_report_includes_exactly_one_livewire_runtime(): void
    {
        $this->withoutVite();
        config(['app.owner_email' => 'accounting-runtime-owner@example.test']);
        \App\Models\Setting::set('enabled_admin_modules', json_encode(['reporting']));
        \App\Support\AdminModules::flushMemo();
        $business = Business::create(['name' => 'Expense Runtime Test']);
        $owner = User::factory()->create(['email' => config('app.owner_email')]);
        $owner->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));

        $scriptHookRoutes = [];
        $assetFlags = [];
        $scriptAlreadyRendered = static function (): ?bool {
            $assets = app(\Livewire\Mechanisms\FrontendAssets\FrontendAssets::class);
            if (!property_exists($assets, 'hasRenderedScripts')) {
                return null;
            }
            return (bool) (new \ReflectionProperty($assets, 'hasRenderedScripts'))->getValue($assets);
        };
        \Filament\Support\Facades\FilamentView::registerRenderHook(
            \Filament\View\PanelsRenderHook::HEAD_START,
            function () use (&$assetFlags, $scriptAlreadyRendered): string {
                $assetFlags['head_start'] = $scriptAlreadyRendered();
                return '';
            },
        );
        \Filament\Support\Facades\FilamentView::registerRenderHook(
            \Filament\View\PanelsRenderHook::SCRIPTS_BEFORE,
            function () use (&$scriptHookRoutes, &$assetFlags, $scriptAlreadyRendered): string {
                $assetFlags['scripts_before'] = $scriptAlreadyRendered();
                $scriptHookRoutes[] = request()->route()?->getName();
                return '<!-- accounting-script-hook-test-probe -->';
            },
        );

        $page = $this->actingAs($owner)->get(route('filament.admin.pages.accounting-reports', [
            'report' => 'profit', 'business' => $business->id,
            'from' => '2024-10-01', 'until' => '2024-10-31', 'expense_month' => '2024-10',
        ]))->assertOk()->assertSee('id="expense-editor"', false);
        $this->assertSame(1, preg_match_all(
            '~<script\b[^>]*\bsrc=["\x27][^"\x27]*/livewire(?:-[^/"\x27?]+)?/livewire(?:\.min)?\.js(?:\?[^"\x27]*)?["\x27]~i',
            $page->getContent(),
        ), json_encode([
            'request_route' => app('router')->currentRouteName(),
            'script_hook_routes' => $scriptHookRoutes,
            'livewire_scripts_rendered_flags' => $assetFlags,
            'script_hook_marker_count' => substr_count($page->getContent(), '<!-- accounting-script-hook-test-probe -->'),
            'runtime_text_marker_count' => substr_count($page->getContent(), 'livewire.js'),
        ], JSON_THROW_ON_ERROR));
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

    public function test_sales_workbook_and_csv_share_channel_and_streamer_filters(): void
    {
        $business = Business::create(['name' => 'Workbook business']);
        $accountant = User::factory()->create();
        $accountant->assignRole(User::ACCOUNTING_ROLE);
        $accountant->accountingBusinesses()->attach($business);
        $streamer = \App\Models\Streamer::create(['name' => 'Workbook host', 'business_id' => $business->id]);

        foreach (['Included match', 'Excluded match'] as $index => $name) {
            $channel = \App\Models\WhatnotChannel::create(['name' => 'Workbook channel '.$index, 'status' => 'active']);
            $show = \App\Models\Show::withoutEvents(fn () => \App\Models\Show::create([
                'title' => $name, 'show_date' => '2026-12-03', 'status' => 'reconciled',
                'is_operational' => true, 'whatnot_channel_id' => $channel->id, 'show_duration' => 120,
                'whatnot_net' => 160, 'completed_earnings' => 180, 'whatnot_fees' => 20, 'tips' => 10,
                'created_by' => $accountant->id,
            ]));
            $show->streamers()->attach($streamer, ['is_primary' => true]);
            if ($index === 0) $selected = $channel->id;
        }

        $params = ['report'=>'sales','business'=>$business->id,'from'=>'2026-12-01','until'=>'2026-12-31',
            'streamer'=>$streamer->id,'channels'=>[$selected],'group'=>'timeline'];
        $this->actingAs($accountant)->get(route('accounting.reports',$params))
            ->assertOk()->assertSee('Expand all')->assertSee('Filtered total')
            ->assertSee('Included match')->assertDontSee('Excluded match')->assertSee('$180.00');
        $csv = $this->get(route('accounting.reports.download',$params))->assertOk()->streamedContent();
        $this->assertStringContainsString('Included match',$csv);
        $this->assertStringNotContainsString('Excluded match',$csv);
    }

    public function test_workbook_scopes_every_sheet_and_excel_to_assigned_business(): void
    {
        $business = Business::create(['name'=>'Workbook']);
        $outside = Business::create(['name'=>'Other business']);
        $user = User::factory()->create();
        $user->assignRole(User::ACCOUNTING_ROLE);
        $user->accountingBusinesses()->attach($business);
        $this->actingAs($user);
        $dates = ['from'=>'2026-12-01','until'=>'2026-12-14'];
        foreach (['profit','sales','payroll','loans','expenses','xlsx'] as $sheet) {
            $url = fn($id) => route('accounting.workbook',['sheet'=>$sheet] + $dates + ['business'=>$id]);
            $this->getJson($url($outside->id))->assertUnprocessable();
            $response = $this->getJson($url($business->id))->assertOk();
            if ($sheet === 'xlsx') {
                $response->assertDownload('Accounting-2026-12-14.xlsx');
                $this->assertStringStartsWith('PK',$response->streamedContent());
            } else {
                $response->assertJsonStructure(['columns','rows']);
            }
        }
    }

    public function test_december_workbook_uses_business_revenue_and_excludes_rollups(): void
    {
        $row = (object)['streamer'=>'Nat','hours'=>10,'business'=>150,'basis'=>300,'gross'=>1000];
        $data = \App\Http\Controllers\AccountingWorkbookController::project('profit',
            \App\Services\AccountingProfitReport::COLUMNS,collect([$row,(object)['streamer'=>'Total']]),collect());
        $this->assertCount(1,$data['rows']);
        $this->assertEquals(15,$data['rows'][0]['profit_hour']);
        $this->assertEquals(15,$data['rows'][0]['margin']);
    }
}
