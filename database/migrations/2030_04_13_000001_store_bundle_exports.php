<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.4 (Phase X2): a record of every store bundle made on the
 * platform — who made it, when, which mode, its size and checksum, and
 * whether its file is still kept (bundles are removed after a few days).
 * The bundle key is never stored: it is shown once to the person who made it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_bundle_exports', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique('uniq_store_bundle_exports_public_id');
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 8); // new | move
            $table->string('file_name', 190);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->unsignedInteger('row_count');
            $table->unsignedInteger('file_count');
            $table->string('release', 64)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('file_removed_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'created_at'], 'idx_store_bundle_exports_store_created');
            $table->index(['file_removed_at', 'expires_at'], 'idx_store_bundle_exports_expiry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_bundle_exports');
    }
};
