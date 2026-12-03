<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('inventory_lot_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('inventory_lots')->restrictOnDelete();
            $table->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $table->decimal('quantity', 10, 2);
            $table->unique(['lot_id', 'location_id']);
            $table->index('location_id');
        });
    }
    public function down(): void { Schema::dropIfExists('inventory_lot_locations'); }
};
