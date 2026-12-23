<?php

namespace Tests\Feature\Inventory;

use App\Filament\Resources\InventoryItemResource\Pages\CreateInventoryItem;
use App\Filament\Resources\InventoryItemResource\Pages\EditInventoryItem;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Choosing "case" or "single item" for an item sticks, wherever it is chosen. */
class CaseOrSingleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAdminModules();
        $this->actingAs(User::factory()->create(['email' => config('app.owner_email')]));
        InventoryLocation::create(['name' => 'Main Storage', 'type' => 'main_storage', 'status' => 'active']);
    }

    public function test_creating_an_item_saves_the_choice_and_the_item_page_shows_it(): void
    {
        foreach ([1 => true, 0 => false] as $choice => $expected) {
            Livewire::test(CreateInventoryItem::class)
                ->fillForm(['name' => "Choice {$choice}", 'is_container' => $choice, 'average_cost' => 1])
                ->call('create')->assertHasNoFormErrors();
            $item = Product::firstWhere('name', "Choice {$choice}");
            $this->assertSame($expected, $item->is_container);
            $this->get(\App\Filament\Resources\InventoryItemResource::getUrl('view', ['record' => $item]))
                ->assertOk()->assertSee($expected ? 'Case / container' : 'Single item');
        }
    }

    public function test_editing_switches_between_case_and_single_and_loads_the_saved_choice(): void
    {
        $item = Product::create(['name' => 'Switcher', 'is_container' => true, 'is_active' => true, 'product_type' => 'Case']);

        Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
            ->assertSchemaStateSet(['is_container' => 1])
            ->fillForm(['is_container' => 0])->call('save')->assertHasNoFormErrors();

        $item->refresh();
        $this->assertFalse($item->is_container);
        // A Type of "Case" no longer contradicts the choice.
        $this->assertSame('Single', $item->product_type);

        Livewire::test(EditInventoryItem::class, ['record' => $item->getRouteKey()])
            ->assertSchemaStateSet(['is_container' => 0])
            ->fillForm(['is_container' => 1])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($item->fresh()->is_container);
        $this->assertSame('Case', $item->fresh()->product_type);
    }

    public function test_a_case_or_single_type_from_a_sheet_sets_the_choice_and_other_types_do_not(): void
    {
        $item = Product::create(['name' => 'Typed', 'is_container' => false, 'is_active' => true]);
        $item->update(['product_type' => 'case']);
        $this->assertTrue($item->fresh()->is_container);
        $item->update(['product_type' => 'Single']);
        $this->assertFalse($item->fresh()->is_container);
        $item->update(['product_type' => 'Box']);
        $this->assertFalse($item->fresh()->is_container);
        $item->update(['is_container' => true]);
        $this->assertSame('Box', $item->fresh()->product_type);
    }
}
