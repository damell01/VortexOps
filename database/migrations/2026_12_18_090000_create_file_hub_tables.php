<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * File Hub: folders, documents, their stored versions, role permissions on
 * both, and each person's favorites, recent views and shares.
 *
 * Users, roles and the activity log are the app's existing tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roles = config('permission.table_names.roles', 'roles');

        Schema::create('file_hub_folders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('file_hub_folders')->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('color', 20)->nullable();
            // false = this folder has its own role rows; true = it follows its parent.
            // Top-level folders always have their own.
            $table->boolean('inherits_permissions')->default(true);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['parent_id', 'archived_at']);
        });

        Schema::create('file_hub_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('folder_id')->constrained('file_hub_folders')->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('tags')->nullable();
            $table->string('extension', 20)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->boolean('inherits_permissions')->default(true);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['folder_id', 'archived_at']);
            $table->index('name');
            $table->index('updated_at');
        });

        Schema::create('file_hub_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('file_hub_documents')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('disk', 40);
            // Random name under the File Hub disk; never the uploaded name.
            $table->string('path');
            $table->string('original_name');
            $table->string('extension', 20)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->char('checksum', 64)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['document_id', 'version_number']);
        });

        foreach (['folder' => 'file_hub_folders', 'document' => 'file_hub_documents'] as $kind => $parent) {
            Schema::create("file_hub_{$kind}_permissions", function (Blueprint $table) use ($kind, $parent, $roles) {
                $table->id();
                $table->foreignId("{$kind}_id")->constrained($parent)->cascadeOnDelete();
                $table->foreignId('role_id')->constrained($roles)->cascadeOnDelete();
                $table->boolean('can_view')->default(false);
                $table->boolean('can_download')->default(false);
                $table->boolean('can_upload')->default(false);
                $table->boolean('can_manage')->default(false);
                $table->timestamps();

                $table->unique(["{$kind}_id", 'role_id']);
            });
        }

        Schema::create('file_hub_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('file_hub_documents')->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('file_hub_folders')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'document_id']);
            $table->unique(['user_id', 'folder_id']);
        });

        Schema::create('file_hub_recent_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained('file_hub_documents')->cascadeOnDelete();
            $table->timestamp('viewed_at');

            $table->unique(['user_id', 'document_id']);
            $table->index(['user_id', 'viewed_at']);
        });

        Schema::create('file_hub_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('file_hub_documents')->cascadeOnDelete();
            $table->foreignId('shared_with')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('message', 500)->nullable();
            $table->timestamps();

            $table->unique(['document_id', 'shared_with']);
            $table->index(['shared_with', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['file_hub_shares', 'file_hub_recent_views', 'file_hub_favorites', 'file_hub_document_permissions', 'file_hub_folder_permissions', 'file_hub_versions', 'file_hub_documents', 'file_hub_folders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
