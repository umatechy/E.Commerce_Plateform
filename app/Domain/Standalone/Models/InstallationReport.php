<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.7 (Phase X5b; decision D9): on the platform, a health report a
 * store's own server sent, with its owner's consent. No personal data.
 *
 * @property int $id
 * @property int $store_id
 * @property string $licence_id
 * @property ?string $release
 * @property ?string $overall_status
 * @property array<string, mixed> $payload
 * @property Carbon $received_at
 */
final class InstallationReport extends Model
{
    public $timestamps = false;

    /** Reports are kept this long (installations:prune-reports). */
    public const KEEP_DAYS = 180;

    protected $fillable = ['store_id', 'licence_id', 'release', 'overall_status', 'payload', 'received_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'received_at' => 'datetime'];
    }
}
