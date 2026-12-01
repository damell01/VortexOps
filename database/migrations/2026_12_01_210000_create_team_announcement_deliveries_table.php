<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('team_announcement_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('team_announcements')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('channel', 32);
            $table->string('status', 20)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['announcement_id', 'user_id', 'channel'], 'team_announcement_delivery_unique');
            $table->index(['announcement_id', 'status']);
        });
        Schema::table('team_announcements', function (Blueprint $table) {
            $table->boolean('tracked_delivery')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('team_announcements', fn (Blueprint $table) => $table->dropColumn('tracked_delivery'));
        Schema::dropIfExists('team_announcement_deliveries');
    }
};
