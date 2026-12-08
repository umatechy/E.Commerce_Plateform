<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.8 (Phase X6) — on the platform, the Installations register.
 *
 * - installations: one row per store that runs on its own server. Records
 *   the customer, domain, hosting, the release the team last put there,
 *   and whether a daily health report is expected.
 * - installation_events: what the team did there (installed, updated,
 *   rolled back) and notes, with the release.
 * - installation_fees: the one-time fee and paid changes (decision D7: bug
 *   and security fixes are free, so an update is never a fee by itself).
 *   Amounts are as agreed with the customer; no tax is worked out here.
 *
 * Every table carries store_id so the data maps decide about it with the
 * store. No password or key of the customer's server is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installations', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('customer_name', 160);
            $table->string('shop_domain', 190);
            $table->string('admin_url', 255)->nullable();
            $table->string('hosting', 16); // umar_techy | customer (decision D2, D10)
            $table->string('hosting_provider', 80)->nullable();
            $table->string('status', 16)->default('preparing'); // preparing | live | retired
            $table->string('release', 40)->nullable(); // what the team last put there
            $table->timestamp('installed_at')->nullable();
            $table->timestamp('last_update_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->boolean('expects_reports')->default(false); // the owner agreed to the health report (D9)
            $table->date('last_alert_on')->nullable(); // at most one alert a day
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'hosting'], 'idx_installations_status_hosting');
        });

        Schema::create('installation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // installed | updated | rolled_back | note
            $table->string('release', 40)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('happened_at');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['installation_id', 'happened_at'], 'idx_installation_events_when');
        });

        Schema::create('installation_fees', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('installation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // one_time | change
            $table->string('description', 200);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 16)->default('due'); // due | paid | waived
            $table->date('due_on')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('reference', 120)->nullable(); // the payment's reference, as received
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('settled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['installation_id', 'status'], 'idx_installation_fees_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installation_fees');
        Schema::dropIfExists('installation_events');
        Schema::dropIfExists('installations');
    }
};
