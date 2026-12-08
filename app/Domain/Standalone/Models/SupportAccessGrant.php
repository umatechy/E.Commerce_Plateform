<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Models;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.7 (Phase X5b; decision D3): one time the owner of a store's own
 * server let the Umar Techy team into its admin, until `expires_at`, or until
 * they turned it off.
 *
 * @property int $id
 * @property int $store_id
 * @property string $email
 * @property ?int $granted_by_user_id
 * @property Carbon $expires_at
 * @property ?Carbon $ended_at
 * @property ?string $ended_reason turned_off | expired
 * @property ?int $ended_by_user_id
 * @property Carbon $created_at
 */
final class SupportAccessGrant extends Model
{
    protected $fillable = ['store_id', 'email', 'granted_by_user_id', 'expires_at', 'ended_at', 'ended_reason', 'ended_by_user_id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by_user_id');
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }
}
