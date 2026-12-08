<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Models;

use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.8 (Phase X6): what the team did on a store's own server.
 *
 * @property int $id
 * @property int $installation_id
 * @property int $store_id
 * @property string $kind installed | updated | rolled_back | note
 * @property ?string $release
 * @property ?string $note
 * @property Carbon $happened_at
 * @property ?int $recorded_by_user_id
 * @property Carbon $created_at
 */
final class InstallationEvent extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['installed', 'updated', 'rolled_back', 'note'];

    protected $fillable = ['installation_id', 'store_id', 'kind', 'release', 'note', 'happened_at', 'recorded_by_user_id'];

    protected function casts(): array
    {
        return ['happened_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
