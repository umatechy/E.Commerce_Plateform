<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.5 (Phase X4): every licence Umar Techy issued for a store's own
 * installation — what it grants, who issued it and the signed file itself,
 * so it can be downloaded again. A licence is public to its customer and
 * holds no secret; the signing key is never stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_licences', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique('uniq_store_licences_public_id'); // the licence_id inside the file
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('customer', 190);
            $table->string('package', 64);
            $table->json('addons');
            $table->json('domains');
            $table->string('updates_until', 16)->nullable();
            $table->string('key_id', 16);
            $table->longText('document'); // the signed licence file
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamps();
            $table->index(['store_id', 'created_at'], 'idx_store_licences_store_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_licences');
    }
};
