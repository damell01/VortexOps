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
