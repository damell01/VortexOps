<?php

namespace Tests\Feature\Shows;

use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryLot;
use App\Models\InventoryStock;
use App\Models\Setting;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class StreamerReportFifoTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(?float $manualCost = null, string $policy = 'on_submit'): array
    {
        Notification::fake();
        Setting::set('show_inventory_posting_policy', $policy);
        Setting::set('show_report_review_policy', 'required');
        $streamer = Streamer::create(['name' => 'Average cost tester', 'status' => 'active']);
        $location = InventoryLocation::create(['name' => 'Average cost warehouse', 'type' => 'main_storage', 'status' => 'active', 'streamer_id' => $streamer->id]);
        $item = InventoryItem::create(['name' => 'Average cost hobby box', 'unit_cost' => 80, 'sale_price' => 150, 'is_active' => true]);
        $service = app(InventoryService::class);
        $service->addStock($item, $location, 10, unitCost: 100, receivedAt: now()->subDays(10));
        $service->addStock($item, $location, 10, unitCost: 50, receivedAt: now()->subDays(5));
        $show = Show::create(['title' => 'Average cost test show', 'show_date' => now()->toDateString(), 'status' => 'draft', 'created_by' => User::factory()->create()->id]);
        $entry = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'pending', 'product_cost' => 5 * ($manualCost ?? 75)]);
        $line = $entry->items()->create(['inventory_item_id' => $item->id, 'inventory_location_id' => $location->id, 'item_name' => $item->name, 'quantity' => 5, 'disposition' => 'sold', 'unit_cost' => $manualCost]);
        return [$item, $location, $entry, $line];
    }

    private function assertInventory($item, $location, float $quantity, float $average): void
    {
        $this->assertEquals($quantity, (float) InventoryStock::where('inventory_item_id', $item->id)->where('inventory_location_id', $location->id)->sum('quantity'));
        $this->assertEquals($quantity, (float) InventoryLot::where('product_id', $item->id)->sum('remaining_quantity'));
        $this->assertEqualsWithDelta($average, (float) $item->fresh()->average_cost, 0.0001);
    }

    public function test_submission_retry_rejection_resubmission_and_approval(): void
    {
        [$item, $location, $entry, $line] = $this->scenario();
        $this->assertInventory($item, $location, 20, 75);
        $this->assertSame([], $entry->submitReport());
        $this->assertInventory($item, $location, 15, 75);
        $this->assertEquals(375, $line->fresh()->fifo_cost_total);
        $this->assertEquals(375, $entry->fresh()->product_cost);
        $this->assertEquals(5, $line->fresh()->deducted_quantity);
        $this->assertSame([], $entry->postInventoryMovements());
        $this->assertInventory($item, $location, 15, 75);
        $this->assertEquals(375, $entry->fresh()->product_cost);
        $entry->rejectByAdmin('Revise quantity');
        $this->assertInventory($item, $location, 20, 75);
        $this->assertEquals(0, $line->fresh()->deducted_quantity);
        $this->assertNull($line->fresh()->fifo_cost_total);
        $line->fresh()->update(['quantity' => 12]);
        $this->assertSame([], $entry->fresh()->submitReport());
        $this->assertInventory($item, $location, 8, 75);
        $this->assertEquals(900, $line->fresh()->fifo_cost_total);
        $this->assertEquals(900, $entry->fresh()->product_cost);
        $this->assertSame([], $entry->fresh()->approveByAdmin());
        $this->assertSame('admin_approved', $entry->fresh()->status);
        $this->assertInventory($item, $location, 8, 75);
        $this->assertEquals(900, $entry->fresh()->product_cost);
    }

    public function test_manual_report_cost_does_not_override_physical_lot_cost(): void
    {
        [$item, $location, $entry, $line] = $this->scenario(42);
        $this->assertSame([], $entry->submitReport());
        $this->assertInventory($item, $location, 15, 75);
        $this->assertEquals(42, $line->fresh()->unit_cost);
        $this->assertNull($line->fresh()->fifo_cost_total);
        $this->assertEquals(210, $entry->fresh()->product_cost);
        $entry->rejectByAdmin('Test restoration');
        $this->assertInventory($item, $location, 20, 75);
        $this->assertEquals(42, $line->fresh()->unit_cost);
    }

    public function test_approval_posting_policy_defers_average_cost_until_approval(): void
    {
        [$item, $location, $entry, $line] = $this->scenario(null, 'on_approval');
        $this->assertSame([], $entry->submitReport());
        $this->assertInventory($item, $location, 20, 75);
        $this->assertNull($line->fresh()->fifo_cost_total);
        $this->assertSame([], $entry->fresh()->approveByAdmin());
        $this->assertInventory($item, $location, 15, 75);
        $this->assertEquals(375, $entry->fresh()->product_cost);
        $this->assertEquals(375, $line->fresh()->fifo_cost_total);
    }
}
