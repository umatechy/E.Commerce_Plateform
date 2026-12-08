<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.7 (Phase X5b; decision D9): on a store's own server, whether its
 * owner agreed to the daily health report, and how the last one went.
 *
 * @property int $id
 * @property int $store_id
 * @property bool $health_report_consent
 * @property ?Carbon $consent_changed_at
 * @property ?int $consent_changed_by_user_id
 * @property ?Carbon $last_report_at
 * @property ?string $last_report_result sent | failed
 * @property ?string $last_report_error
 */
final class StandaloneInstallation extends Model
{
    protected $fillable = ['store_id', 'health_report_consent', 'consent_changed_at', 'consent_changed_by_user_id', 'last_report_at', 'last_report_result', 'last_report_error'];

    protected $attributes = ['health_report_consent' => false];

    protected function casts(): array
    {
        return ['health_report_consent' => 'boolean', 'consent_changed_at' => 'datetime', 'last_report_at' => 'datetime'];
    }

    public static function forStore(int $storeId): self
    {
        return self::query()->firstOrCreate(['store_id' => $storeId]);
    }
}
