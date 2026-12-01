<?php

use App\Console\Commands\SyncInventoryLots;
use App\Services\InventoryLotService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SyncInventoryLots::apply(app(InventoryLotService::class));
    }

    public function down(): void
    {
        // Reconciled lot quantities describe stock already sold or removed.
    }
};
