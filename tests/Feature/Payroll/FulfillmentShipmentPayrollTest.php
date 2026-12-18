<?php

namespace Tests\Feature\Payroll;

use App\Models\{Business,FulfillmentRun,Payout,Shipment,Show,User,WeeklyPayoutBatch};
use App\Services\FulfillmentShipmentPayroll;
use App\Support\PaymentStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FulfillmentShipmentPayrollTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(int $workers = 1): array
    {
        $business = Business::create(['name'=>'Fulfillment test business']);
        PaymentStructure::saveDefaults('fulfillment',['payout_type'=>'pwe_labels','pwe_rate'=>0.20,'label_rate'=>0.35,'hourly_rate'=>15],$business->id);
        $show = Show::create(['title'=>'Packing fixture','show_date'=>'2026-10-20','status'=>'reconciled','is_operational'=>true]);
        $run = FulfillmentRun::create(['show_id'=>$show->id,'status'=>'completed','ready_at'=>'2026-10-20 12:00','started_at'=>'2026-10-20 13:00','finished_at'=>'2026-10-20 14:00','payroll_split_method'=>$workers===1?'single':'even']);
        $profiles=[];
        for ($i=0;$i<$workers;$i++) {
            $user=User::factory()->create();
            $user->assignRole(Role::findOrCreate('fulfillment','web'));
            $profile=$user->streamer()->firstOrFail();
            $profile->update(['business_id'=>$business->id,'compensation_override_fields'=>[]]);
            $profiles[]=$profile;
            $run->packers()->attach($user->id);
        }
        foreach (['PWE','PWE','Ground Advantage','Ground Advantage','Ground Advantage'] as $i=>$type) {
            Shipment::create(['show_id'=>$show->id,'buyer_username'=>'buyer'.$i,'item_count'=>1,'status'=>'label_created',
                'raw_payload'=>['shipment_id'=>'fixture-'.$i,'shipping_service'=>$type]]);
        }
        $batch=WeeklyPayoutBatch::create(['business_id'=>$business->id,'week_start'=>'2026-10-19','week_end'=>'2026-10-25','status'=>'draft']);
        return [$batch,$show,$run,$profiles];
    }

    public function test_single_worker_whatnot_counts_and_repeat_sync(): void
    {
        [$batch,$show,$run,$profiles]=$this->fixture();
        $service=app(FulfillmentShipmentPayroll::class);
        $this->assertSame([],$service->sync($batch));
        $line=$batch->payouts()->where('payout_type',FulfillmentShipmentPayroll::TYPE)->sole();
        $this->assertSame(2,$line->pwe_count);
        $this->assertSame(3,$line->label_count);
        $this->assertEquals(1.45,(float)$line->calculated_payout);
        $service->sync($batch);
        $this->assertSame(1,$batch->payouts()->count());
        $this->assertSame($line->id,$batch->payouts()->sole()->id);
    }

    public function test_even_split_conserves_imported_counts(): void
    {
        [$batch,$show,$run]=$this->fixture(2);
        $run->update([
            'payroll_handoff_at'=>now(),
            'payroll_allocations'=>\App\Services\FulfillmentShipmentAllocation::resolve($run->packers()->pluck('users.id')->all(),2,3,'even'),
        ]);
        $this->assertSame([],app(FulfillmentShipmentPayroll::class)->sync($batch));
        $this->assertSame(2,$batch->payouts()->count());
        $this->assertEquals(2,$batch->payouts()->sum('pwe_count'));
        $this->assertEquals(3,$batch->payouts()->sum('label_count'));
        $this->assertSame(145,(int) round((float)$batch->payouts()->sum('calculated_payout') * 100));
    }

    public function test_reassigned_pool_show_requires_explicit_review(): void
    {
        [$batch]=$this->fixture(2);
        $this->assertNotEmpty(app(FulfillmentShipmentPayroll::class)->sync($batch));
        $this->assertSame(0,$batch->payouts()->count());
    }

    public function test_incomplete_classification_creates_no_pay(): void
    {
        [$batch,$show]=$this->fixture();
        Shipment::where('show_id',$show->id)->firstOrFail()->update(['raw_payload'=>['shipment_id'=>'unknown','shipping_service'=>'unknown']]);
        $this->assertNotEmpty(app(FulfillmentShipmentPayroll::class)->sync($batch));
        $this->assertSame(0,$batch->payouts()->count());
    }

    public function test_readiness_does_not_create_payouts_and_detects_missing_or_changed_counts(): void
    {
        [$batch,$show]=$this->fixture();
        $service=app(FulfillmentShipmentPayroll::class);
        $this->assertNotEmpty($service->sync($batch,true));
        $this->assertSame(0,$batch->payouts()->count());
        $this->assertSame([],$service->sync($batch));
        $this->assertSame([],$service->sync($batch,true));
        Shipment::where('show_id',$show->id)->firstOrFail()->update([
            'raw_payload'=>['shipment_id'=>'fixture-0','shipping_service'=>'Ground Advantage'],
        ]);
        $this->assertNotEmpty($service->sync($batch,true));
        $this->assertSame(2,$batch->payouts()->sole()->pwe_count);
        $this->assertSame(3,$batch->payouts()->sole()->label_count);
    }

    public function test_unreconciled_fulfillment_blocks_even_forced_finalization(): void
    {
        [$batch]=$this->fixture();
        try {
            app(\App\Services\PayoutService::class)->finalizeBatch($batch,true);
            $this->fail('Missing fulfillment compensation must block finalization.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('fulfillment payout', $e->getMessage());
        }
        $this->assertSame('draft',$batch->fresh()->status);
        $this->assertSame(0,$batch->payouts()->count());
    }

    public function test_closed_run_is_not_changed(): void
    {
        [$batch,$show]=$this->fixture();
        $service=app(FulfillmentShipmentPayroll::class);
        $service->sync($batch);
        $line=$batch->payouts()->sole();
        $batch->update(['status'=>'finalized']);
        Shipment::where('show_id',$show->id)->delete();
        $this->assertSame([],$service->sync($batch));
        $this->assertEquals(1.45,(float)$line->fresh()->calculated_payout);
        $this->assertSame(1,$batch->payouts()->count());
    }
}
