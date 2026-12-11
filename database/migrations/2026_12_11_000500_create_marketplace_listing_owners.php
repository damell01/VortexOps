<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_listing_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatnot_channel_id')->constrained()->cascadeOnDelete();
            $table->string('listing_id');
            $table->char('listing_key', 64);
            $table->foreignId('streamer_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('verified_by');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['whatnot_channel_id', 'listing_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_listing_owners');
    }
};
