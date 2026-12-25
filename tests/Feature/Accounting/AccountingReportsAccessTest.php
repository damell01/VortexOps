<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingReportsAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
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
            $this->actingAs($accountant)->followingRedirects()->get(route('accounting.reports',$params))->assertOk()->assertDontSee('Outside');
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
        $this->actingAs($accountant)->followingRedirects()->get(route('accounting.reports',$params))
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
        foreach (['profit','sales','payroll','loans','expenses','refunds','fulfillment','streamer','xlsx'] as $sheet) {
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

    public function test_accounting_workbook_exposes_report_views_and_specific_exports(): void
    {
        $business = Business::create(['name'=>'Report workspace']);
        $accountant = User::factory()->create();
        $accountant->assignRole(User::ACCOUNTING_ROLE);
        $accountant->accountingBusinesses()->attach($business);
        $this->actingAs($accountant)->get(route('filament.admin.pages.accounting-reports',[
            'report'=>'profit','business'=>$business->id,'from'=>'2026-12-01','until'=>'2026-12-18',
        ]))->assertOk()
            ->assertSee('Totals / Profit')
            ->assertSee('Dashboard')
            ->assertSee('Spreadsheet')
            ->assertSee('Streamer detail')
            ->assertSee('Shows / Work')
            ->assertSee('Monthly totals')
            ->assertSee('Filtered rows · CSV')
            ->assertSee('Grouped totals · CSV')
            ->assertSee('All reports · Excel')
            ->assertSee('Hourly GMV')
            ->assertSee('Profit Per Hour')
            ->assertSee('Net Profit Margin');
    }


    public function test_workbook_payroll_preserves_recorded_fulfillment_work_details(): void
    {
        $row = (object)['streamer'=>'Packer','net'=>25,'member_type'=>'fulfillment',
            'work_date'=>'2026-12-08','work_title'=>'Card show',
            'recorded_hours'=>0,'recorded_shipments'=>30,'pwe_count'=>10,'label_count'=>20];
        $data = \App\Http\Controllers\AccountingWorkbookController::project('payroll',
            ['streamer'=>'Streamer','net'=>'Recorded net payout'], collect([$row]), collect());
        $this->assertSame('PWE count',$data['columns']['pwe_count']);
        $this->assertSame('Label count',$data['columns']['label_count']);
        $this->assertSame(30,$data['rows'][0]['recorded_shipments']);
        $this->assertSame(25,$data['rows'][0]['net']);
    }


    public function test_refunds_are_scoped_to_the_approved_recorded_business(): void
    {
        $business = Business::create(['name'=>'Assigned refunds']);
        $outside = Business::create(['name'=>'Other refunds']);
        $channel = \App\Models\WhatnotChannel::create(['name'=>'Refund channel','status'=>'active']);
        foreach ([[$business,'local-order','approved'],[$outside,'foreign-order','approved'],[$business,'pending-order','pending']] as [$owner,$order,$status]) {
            $entry = \App\Models\WhatnotLedgerEntry::create(['whatnot_channel_id'=>$channel->id,
                'created_date'=>'2026-12-03 12:00:00','amount'=>-25,'whatnot_order_id'=>$order,
                'transaction_type'=>'refund','dedup_key'=>$order,'status'=>'completed','raw_data'=>[]]);
            \Illuminate\Support\Facades\DB::table('ledger_attributions')->insert([
                'whatnot_ledger_entry_id'=>$entry->id,'category'=>'refunds','target'=>'house',
                'business_id'=>$owner->id,'status'=>$status,'reason'=>'Accounting test',
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        }

        $result = \App\Http\Controllers\AccountingWorkbookController::refunds($business->id,['from'=>'2026-12-01','until'=>'2026-12-18']);
        $this->assertSame(['local-order'],$result['rows']->pluck('order_id')->all());
        $this->assertEquals(-25,$result['rows']->first()['amount']);
    }

}
