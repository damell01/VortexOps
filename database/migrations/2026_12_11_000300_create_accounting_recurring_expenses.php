<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('accounting_recurring_expenses',function(Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->string('description',250);
            $table->string('category',40);
            $table->decimal('amount',14,2);
            $table->date('starts_on');
            $table->date('ends_before')->nullable();
            $table->timestamps();
            $table->index(['business_id','starts_on','ends_before'],'accounting_recurring_period');
        });
    }
    public function down(): void { Schema::dropIfExists('accounting_recurring_expenses'); }
};