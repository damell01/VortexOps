<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('streamers', fn (Blueprint $table) => $table->string('ledger_charge_policy', 20)->default('default'));
    }
    public function down(): void {
        Schema::table('streamers', fn (Blueprint $table) => $table->dropColumn('ledger_charge_policy'));
    }
};
