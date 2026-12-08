<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Models;

use App\Domain\Identity\Models\User;
use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.8 (Phase X6; decision D7): a fee for a store's own server — the
 * one-time fee, or a change the customer asked for. Bug and security fixes
 * are free, so there is no "update" fee. Amounts are as agreed; this record
 * works out no tax.
 *
 * @property int $id
 * @property string $public_id
 * @property int $installation_id
 * @property int $store_id
 * @property string $kind one_time | change
 * @property string $description
 * @property int $amount_minor
 * @property string $currency
 * @property string $status due | paid | waived
 * @property ?Carbon $due_on
 * @property ?Carbon $paid_at
 * @property ?string $reference
 * @property ?int $recorded_by_user_id
 * @property ?int $settled_by_user_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class InstallationFee extends Model
{
    use HasPublicId;

    public const KINDS = ['one_time', 'change'];

    protected $fillable = ['installation_id', 'store_id', 'kind', 'description', 'amount_minor', 'currency', 'status', 'due_on', 'paid_at', 'reference', 'recorded_by_user_id', 'settled_by_user_id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'due_on' => 'date', 'paid_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
