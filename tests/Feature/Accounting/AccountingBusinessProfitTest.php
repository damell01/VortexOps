<?php
namespace Tests\Feature\Accounting;
use App\Models\Business;
use App\Models\User;
use App\Services\AccountingBusinessProfit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
class AccountingBusinessProfitTest extends TestCase
{
    use RefreshDatabase;
    public function test_expense_reconciliation_and_missing_months(): void
    {
        $business = Business::create(['name'=>'VCX']);
        $user = User::factory()->create();
        DB::table('accounting_monthly_expenses')->insert(['business_id'=>$business->id,'month'=>'2026-11-01','covered_salaries'=>100,'covered_expenses'=>50,'other_salaries'=>200,'other_expenses'=>25,'notes'=>'Fixture','updated_by'=>$user->id]);
        $rows = collect([(object)['month'=>'2026-11 subtotal','business'=>1000,'burden'=>300]]);
        $service = app(AccountingBusinessProfit::class);
        $result = $service->monthly($business->id,'2026-11-01','2026-11-30',$rows);
        $this->assertEquals(150,$result->first()->burden_balance);
        $this->assertEquals(925,$result->first()->profit);
        $this->assertEquals(925,$result->last()->profit);
        $this->assertNull($service->monthly($business->id,'2026-11-02','2026-11-30',$rows)->first()->profit);
        $this->assertNull($service->monthly($business->id,'2026-11-01','2026-12-31',$rows)->last()->profit);
        $foreign = Business::create(['name'=>'Other']);
        $this->assertNull($service->monthly($foreign->id,'2026-11-01','2026-11-30',$rows)->first()->profit);
    }

    public function test_fulfillment_and_clock_wages_are_classified_once(): void
    {
        $business = Business::create(['name'=>'Fulfillment accounting fixture']);
        $user = User::factory()->create();
        $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate('fulfillment','web'));
        $worker = $user->streamer()->firstOrFail();
        $worker->update(['business_id'=>$business->id]);
        $batch = \App\Models\WeeklyPayoutBatch::create(['business_id'=>$business->id,'week_start'=>'2026-11-09','week_end'=>'2026-11-15','status'=>'draft']);
        foreach (['fulfillment_shipments'=>40,'clocked_time'=>60] as $type=>$amount) {
            \App\Models\Payout::create(['streamer_id'=>$worker->id,'weekly_payout_batch_id'=>$batch->id,'payout_type'=>$type,'calculated_payout'=>$amount,'status'=>'draft']);
        }
        $batch->update(['status'=>'finalized']);
        $key = ['business_id'=>$business->id,'month'=>'2026-11-01'];
        DB::table('accounting_monthly_expenses')->insert($key+['covered_salaries'=>100,'covered_expenses'=>50,'other_salaries'=>200,'other_expenses'=>25,'notes'=>'Fixture','updated_by'=>$user->id]);
        $rows = collect([(object)['month'=>'2026-11 subtotal','business'=>1000,'burden'=>300]]);
        $service = app(AccountingBusinessProfit::class);
        $read = fn () => $service->monthly($business->id,'2026-11-01','2026-11-30',$rows)->first();
        $this->assertEquals(100,$read()->recorded_compensation);
        $this->assertNull($read()->profit);
        DB::table('accounting_monthly_expenses')->where($key)->update(['payroll_selection'=>json_encode(['fulfillment_shipments'=>'other_salaries','clocked_time'=>'covered_salaries'])]);
        $result = $read();
        $this->assertEquals(160,$result->covered_salaries);
        $this->assertEquals(240,$result->other_salaries);
        $this->assertEquals(825,$result->profit);
        $this->assertEquals(100,$result->recorded_compensation);
        DB::table('accounting_monthly_expenses')->where($key)->update(['payroll_selection'=>json_encode(['fulfillment_shipments'=>'external','clocked_time'=>'external'])]);
        $this->assertEquals(925,$read()->profit);
        $this->assertEquals(100,$read()->recorded_compensation);
    }

    public function test_weekly_burden_allowance_is_an_automatic_offset_once_in_pay_period_end_month(): void
    {
        $business = Business::create(['name'=>'Burden accounting fixture']);
        $user = User::factory()->create();
        $member = \App\Models\Streamer::create(['name'=>'Burden fixture member','business_id'=>$business->id,'status'=>'active']);
        $batch = \App\Models\WeeklyPayoutBatch::create([
            'business_id'=>$business->id,'week_start'=>'2026-10-29','week_end'=>'2026-11-04','status'=>'draft',
        ]);
        \App\Models\Payout::create([
            'streamer_id'=>$member->id,'weekly_payout_batch_id'=>$batch->id,
            'payout_type'=>'weekly_burden_allowance','calculated_payout'=>200,
            'loan_repayment_deducted'=>30,'ledger_charges_deducted'=>20,'status'=>'draft',
        ]);
        $key = ['business_id'=>$business->id,'month'=>'2026-11-01'];
        DB::table('accounting_monthly_expenses')->insert($key+[
            'covered_salaries'=>100,'covered_expenses'=>50,'other_salaries'=>200,'other_expenses'=>25,'notes'=>'Fixture','updated_by'=>$user->id,
        ]);
        $rows = collect([(object)['month'=>'2026-11 subtotal','business'=>1000,'burden'=>300]]);
        $service = app(AccountingBusinessProfit::class);
        $read = fn () => $service->monthly($business->id,'2026-11-01','2026-11-30',$rows)->first();
        $this->assertNull($read()->profit);
        $this->assertEquals(100,$read()->covered_salaries);
        $batch->update(['status'=>'finalized']);
        // The gross allowance (before personal deductions) offsets burden
        // exactly once, irrespective of stale/imported optional mappings.
        foreach ([[], ['weekly_burden_allowance'=>'external'], ['weekly_burden_allowance'=>'other_salaries'],
            ['weekly_burden_allowance'=>'covered_salaries']] as $selection) {
            DB::table('accounting_monthly_expenses')->where($key)->update(['payroll_selection'=>json_encode($selection)]);
            $result = $read();
            $this->assertEquals(350,$result->covered_salaries);
            $this->assertEquals(200,$result->other_salaries);
            $this->assertEquals(-100,$result->burden_balance);
            $this->assertEquals(675,$result->profit);
            $this->assertEquals(250,$result->recorded_compensation);
            $this->assertSame('Recorded inputs complete',$result->status);
        }
        $october = $service->monthly($business->id,'2026-10-01','2026-10-31',collect())->first();
        $this->assertEquals(0,$october->recorded_compensation);
    }

    public function test_missing_expenses_do_not_hide_complete_revenue_totals(): void
    {
        $business = Business::create(['name'=>'VCX']);
        $rows = collect([
            (object)['month'=>'2026-10 subtotal','business'=>1000,'burden'=>300],
            (object)['month'=>'2026-11 subtotal','business'=>2000,'burden'=>600],
        ]);
        $result = app(AccountingBusinessProfit::class)->monthly($business->id,'2026-10-01','2026-11-30',$rows);
        $this->assertEquals(1000,$result->first()->business_revenue);
        $this->assertEquals(3000,$result->last()->business_revenue);
        $this->assertEquals(900,$result->last()->burden);
        $this->assertNull($result->last()->covered_expenses);
        $this->assertNull($result->last()->profit);
        $this->assertEquals('Incomplete selected period',$result->last()->status);
    }
}
