<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.9 (Phase X7, decision D11) — product pictures are stored at a
 * sensible size, as WebP where the server can write it, with smaller copies
 * for phones. `sizes` maps a width to its file: {"320": "stores/…-320w.webp"}.
 * Null for a picture not optimized yet (`images:optimize` does those).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->json('sizes')->nullable()->after('size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->dropColumn('sizes');
        });
    }
};
