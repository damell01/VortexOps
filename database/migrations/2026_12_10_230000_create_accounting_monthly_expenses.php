<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('accounting_monthly_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->date('month');
            foreach (['covered_salaries','covered_expenses','other_salaries','other_expenses'] as $field) {
                $table->decimal($field,14,2);
            }
            $table->text('notes');
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['business_id','month']);
        });
    }
    public function down(): void { Schema::dropIfExists('accounting_monthly_expenses'); }
};
