<?php

namespace App\Livewire;

use App\Support\InventoryHistory;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class InventoryItemHistory extends Component
{
    #[Locked]
    public ?int $itemId = null;

    #[On('vx-open-item-history')]
    public function show(int $itemId): void
    {
        abort_unless(auth()->check(), 403);
        $this->itemId = $itemId;
    }

    public function close(): void
    {
        $this->itemId = null;
    }

    public function render()
    {
        return view('livewire.inventory-item-history', $this->itemId === null
            ? ['item' => null, 'movements' => collect()]
            : InventoryHistory::data($this->itemId));
    }
}
