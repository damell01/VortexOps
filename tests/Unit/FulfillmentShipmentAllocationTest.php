<?php

namespace Tests\Unit;

use App\Services\FulfillmentShipmentAllocation;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FulfillmentShipmentAllocationTest extends TestCase
{
    public function test_even_split_conserves_each_category(): void
    {
        $this->assertSame([2=>['pwe'=>23,'labels'=>40],5=>['pwe'=>22,'labels'=>40]],
            FulfillmentShipmentAllocation::resolve([5,2],45,80,'even'));
    }

    public function test_single_worker_gets_verified_counts_including_zero(): void
    {
        $this->assertSame([7=>['pwe'=>0,'labels'=>12]],
            FulfillmentShipmentAllocation::resolve([7],0,12,'single'));
    }

    public function test_custom_counts_must_reconcile(): void
    {
        $this->expectException(ValidationException::class);
        FulfillmentShipmentAllocation::resolve([2,5],10,10,'custom',[
            2=>['pwe'=>10,'labels'=>10],5=>['pwe'=>10,'labels'=>10],
        ]);
    }

    public function test_custom_allocations_can_be_unequal(): void
    {
        $rows = [2=>['pwe'=>1,'labels'=>9],5=>['pwe'=>9,'labels'=>1]];
        $this->assertSame($rows,FulfillmentShipmentAllocation::resolve([2,5],10,10,'custom',$rows));
    }

    public function test_custom_split_requires_every_contributor(): void
    {
        $this->expectException(ValidationException::class);
        FulfillmentShipmentAllocation::resolve([2,5],10,10,'custom',[2=>['pwe'=>10,'labels'=>10]]);
    }
}
