<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\Payout;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use App\Models\WeeklyPayoutBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ReconcileAccountingWorkbookTest extends TestCase
{
    use RefreshDatabase;

    public function test_cli_matches_cached_workbook_metrics_and_rejects_a_real_difference(): void
    {
        $business = Business::create(['name' => 'Workbook fixture business']);
        $streamer = Streamer::create([
            'name' => 'Workbook fixture member', 'business_id' => $business->id,
            'member_type' => 'streamer', 'streamer_type' => 'in_house', 'status' => 'active',
            'payout_type' => 'profit_share',
        ]);
        $show = Show::withoutEvents(fn () => Show::create([
            'title' => 'Workbook fixture show', 'show_date' => '2025-01-10',
            'status' => 'draft', 'completed_earnings' => 1000,
        ]));
        DB::table('shows')->where('id', $show->id)->update(['is_operational' => true]);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $run = WeeklyPayoutBatch::create([
            'business_id' => $business->id, 'week_start' => '2025-01-05',
            'week_end' => '2025-01-11', 'status' => 'paid',
        ]);
        $payout = Payout::create([
            'show_id' => $show->id, 'streamer_id' => $streamer->id, 'weekly_payout_batch_id' => $run->id,
            'payout_type' => 'profit_share', 'status' => 'paid', 'gross_show_revenue' => 1000,
            'product_cost' => 300, 'hours_worked' => 3, 'burden_amount' => 100,
            'calculated_payout' => 110, 'loan_repayment_deducted' => 5, 'ledger_charges_deducted' => 10,
            'tips_included' => 25,
        ]);
        DB::table('accounting_monthly_expenses')->insert([
            'business_id' => $business->id, 'month' => '2025-01-01', 'covered_salaries' => 60,
            'other_salaries' => 80, 'covered_expenses' => 25, 'other_expenses' => 15,
            'notes' => 'Synthetic workbook fixture', 'updated_by' => User::factory()->create()->id,
        ]);
        $payoutBefore = $payout->fresh()->getRawOriginal();
        $expenses = fn () => (array) DB::table('accounting_monthly_expenses')->where('business_id', $business->id)->sole();
        $expensesBefore = $expenses();

        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('TotalsProfit Report');
        $sheet->setCellValue('A6', 2025);
        // Known expected values, not computed by the reporting code under test.
        foreach (['B9'=>1000, 'C9'=>300, 'D9'=>600, 'E9'=>3, 'F9'=>333.33,
            'G9'=>500, 'H9'=>100, 'I9'=>200, 'J9'=>'=D9/B9',
            'M8'=>60, 'N8'=>80, 'O8'=>25, 'P8'=>15, 'Q8'=>15, 'R8'=>420] as $cell => $value) {
            $sheet->setCellValue($cell, $value);
        }
        $workbook = tempnam(sys_get_temp_dir(), 'vx-workbook-fixture-');
        $this->assertIsString($workbook);
        $args = ['business' => (string) $business->id, 'workbook' => $workbook, '--year' => 2025];

        try {
            (new Xlsx($book))->save($workbook);
            $this->artisan('accounting:reconcile-workbook', $args)
                ->expectsOutputToContain('0 missing or differing metrics')->assertSuccessful();

            $this->artisan('accounting:reconcile-workbook', $args + ['--month' => ['2025-01']])
                ->expectsOutput('Matched months: 2025-01')->expectsOutput('Skipped months: none')->assertSuccessful();
            $this->artisan('accounting:reconcile-workbook', $args + ['--month' => ['2025-01', '2025-02']])
                ->expectsOutput('Matched months: 2025-01')->expectsOutput('Skipped months: 2025-02')->assertFailed();
            $this->artisan('accounting:reconcile-workbook', $args + ['--month' => ['2026-01']])
                ->expectsOutput('Use --month=YYYY-MM within the selected --year.')->assertFailed();

            $sheet->setCellValue('B10', 0);
            $sheet->setCellValue('E10', 0);
            $sheet->setCellValue('M9', 12);
            (new Xlsx($book))->save($workbook);
            $this->artisan('accounting:reconcile-workbook', $args + ['--month' => ['2025-02', '2025-01']])
                ->expectsOutput('Zero hours; review monthly expenses separately: 2025-02')
                ->expectsOutput('Matched months: 2025-01')->expectsOutput('Skipped months: 2025-02')->assertFailed();

            $sheet->setCellValue('R8', 421);
            (new Xlsx($book))->save($workbook);
            $this->artisan('accounting:reconcile-workbook', $args)
                ->expectsOutputToContain('1 missing or differing metrics')->assertFailed();

            $sheet->setCellValue('E9', null);
            (new Xlsx($book))->save($workbook);
            $this->artisan('accounting:reconcile-workbook', $args)->assertFailed();

            $this->assertSame($payoutBefore, $payout->fresh()->getRawOriginal());
            $this->assertSame($expensesBefore, $expenses());
            $this->assertDatabaseCount('payouts', 1);
        } finally {
            $book->disconnectWorksheets();
            @unlink($workbook);
        }
    }
}
