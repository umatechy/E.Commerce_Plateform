<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.7 (Phase X5b).
 *
 * On a store's own server:
 * - support_access_grants: each time the owner let the Umar Techy team into
 *   the admin (decision D3): until when, and when and why it ended.
 * - standalone_installations: the owner's consent to the daily health
 *   report (decision D9) and how the last one went. One row per store.
 *
 * On the platform:
 * - installation_reports: the health reports received from stores' own
 *   servers. No personal data is in them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_access_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('email', 190);
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_reason', 16)->nullable(); // turned_off | expired
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['store_id', 'ended_at'], 'idx_support_access_grants_store_ended');
            $table->index(['ended_at', 'expires_at'], 'idx_support_access_grants_expiry');
        });

        Schema::create('standalone_installations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique('uniq_standalone_installations_store')->constrained()->cascadeOnDelete();
            $table->boolean('health_report_consent')->default(false);
            $table->timestamp('consent_changed_at')->nullable();
            $table->foreignId('consent_changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_report_at')->nullable();
            $table->string('last_report_result', 16)->nullable(); // sent | failed
            $table->string('last_report_error', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('installation_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('licence_id', 26);
            $table->string('release', 64)->nullable();
            $table->string('overall_status', 16)->nullable();
            $table->json('payload');
            $table->timestamp('received_at');
            $table->index(['store_id', 'received_at'], 'idx_installation_reports_store_received');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installation_reports');
        Schema::dropIfExists('standalone_installations');
        Schema::dropIfExists('support_access_grants');
    }
};
