<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_business_user', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'business_id']);
        });

        Role::findOrCreate(User::ACCOUNTING_ROLE, 'web');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_business_user');
    }
};
