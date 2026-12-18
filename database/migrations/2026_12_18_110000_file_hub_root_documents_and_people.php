<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * File Hub, Drive style: documents can sit at the top level with no folder,
 * and access can name individual people as well as roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('file_hub_documents', function (Blueprint $table) {
            // null = the document sits at the top level ("My files"), outside any folder.
            $table->unsignedBigInteger('folder_id')->nullable()->change();
        });

        foreach (['folder' => 'file_hub_folders', 'document' => 'file_hub_documents'] as $kind => $parent) {
            Schema::create("file_hub_{$kind}_user_permissions", function (Blueprint $table) use ($kind, $parent) {
                $table->id();
                $table->foreignId("{$kind}_id")->constrained($parent)->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->boolean('can_view')->default(false);
                $table->boolean('can_download')->default(false);
                $table->boolean('can_upload')->default(false);
                $table->boolean('can_manage')->default(false);
                $table->timestamps();

                $table->unique(["{$kind}_id", 'user_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('file_hub_document_user_permissions');
        Schema::dropIfExists('file_hub_folder_user_permissions');
        // Leaves folder_id nullable: top-level documents may exist by now.
    }
};
