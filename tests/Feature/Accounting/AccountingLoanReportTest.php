<?php

namespace Tests\Feature\Accounting;

use App\Models\Business;
use App\Models\Streamer;
use App\Models\StreamerLoan;
use App\Services\AccountingLoanReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingLoanReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_inclusive_payment_dates_and_sources_reconcile_to_the_period_total(): void
    {
        $loan = $this->loan($this->streamer('Avery'));
        $loan->recordManualPayment(12.34, '2026-11-24');
        $loan->payments()->createMany([
            ['amount' => 20.01, 'payment_date' => '2026-11-30', 'source' => 'payroll', 'note' => 'Manual deduction override'],
            ['amount' => 3.45, 'payment_date' => '2026-11-27', 'source' => 'legacy_import'],
            ['amount' => 4, 'payment_date' => '2026-11-23', 'source' => 'manual'],
            ['amount' => 5, 'payment_date' => '2026-12-01', 'source' => 'payroll'],
        ]);
        $loan->update(['remaining_balance' => 55.20]);

        $row = app(AccountingLoanReport::class)->between('2026-11-24', '2026-11-30')->sole();

        $this->assertSame(12.34, $row['period_manual_payments']);
        $this->assertSame(20.01, $row['period_payroll_payments']);
        $this->assertSame(3.45, $row['period_other_payments']);
        $this->assertSame(35.80, $row['period_total_payments']);
        $this->assertSame(44.80, $row['lifetime_recorded_payments']);
        $this->assertEquals(0.0, $row['unreconciled_balance_difference']);
    }

    public function test_missing_history_is_exposed_as_a_difference_in_a_current_snapshot(): void
    {
        $loan = $this->loan($this->streamer('Avery'));
        $loan->created_at = '2026-12-10 12:00:00';
        $loan->save();
        $loan->recordManualPayment(25, '2026-12-11');
        $loan->update(['remaining_balance' => 0, 'status' => 'paid_off']);

        $row = app(AccountingLoanReport::class)->between('2026-11-24', '2026-11-30')->sole();

        $this->assertSame('2026-12-10', $row['created_date']);
        $this->assertSame(0.0, $row['current_balance']);
        $this->assertSame('paid_off', $row['current_status']);
        $this->assertSame(0.0, $row['period_total_payments']);
        $this->assertSame(25.0, $row['lifetime_recorded_payments']);
        $this->assertSame(75.0, $row['unreconciled_balance_difference']);
        $this->assertSame(1, $loan->payments()->count());
    }

    public function test_filters_use_current_business_and_streamer_identity(): void
    {
        $previousBusiness = Business::create(['name' => 'Previous business']);
        $currentBusiness = Business::create(['name' => 'Current business']);
        $streamer = $this->streamer('Avery', $previousBusiness->id);
        $loan = $this->loan($streamer);
        $loan->recordManualPayment(10, '2026-11-25');
        $streamer->update(['business_id' => $currentBusiness->id]);
        $other = $this->loan($this->streamer('Morgan', $currentBusiness->id));
        $unassigned = $this->loan($this->streamer('Casey'));
        $report = app(AccountingLoanReport::class);

        $this->assertSame([$loan->id, $other->id, $unassigned->id], $report->between('2026-11-24', '2026-11-30')->pluck('loan_id')->all());
        $this->assertTrue($report->between('2026-11-24', '2026-11-30', $previousBusiness->id)->isEmpty());
        $row = $report->between('2026-11-25', '2026-11-25', $currentBusiness->id, $streamer->id)->sole();
        $this->assertSame($loan->id, $row['loan_id']);
        $this->assertSame($currentBusiness->id, $row['current_business_id']);
        $this->assertSame(10.0, $row['period_total_payments']);
    }

    private function streamer(string $name, ?int $businessId = null): Streamer
    {
        return Streamer::create([
            'name' => $name,
            'email' => strtolower($name).'@example.com',
            'status' => 'active',
            'business_id' => $businessId,
        ]);
    }

    private function loan(Streamer $streamer): StreamerLoan
    {
        return $streamer->loans()->create([
            'label' => 'Advance',
            'original_amount' => 100,
            'weekly_repayment' => 10,
            'remaining_balance' => 100,
        ]);
    }
}
