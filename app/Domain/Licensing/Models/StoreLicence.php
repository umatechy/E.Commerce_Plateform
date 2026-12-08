<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Models;

use App\Domain\Identity\Models\User;
use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.5 (Phase X4): a licence issued on the platform for a store's own
 * installation. A platform record about the store (Super Admin), not the
 * store's own data. `public_id` is the licence_id inside the signed file.
 *
 * @property int $id
 * @property string $public_id
 * @property int $store_id
 * @property string $customer
 * @property string $package
 * @property list<array{key: string, value: bool|int|string}> $addons
 * @property list<string> $domains
 * @property ?string $updates_until
 * @property string $key_id
 * @property string $document
 * @property ?int $issued_by_user_id
 * @property int $download_count
 * @property Carbon $created_at
 */
final class StoreLicence extends Model
{
    use HasPublicId;

    protected $fillable = ['public_id', 'store_id', 'customer', 'package', 'addons', 'domains', 'updates_until', 'key_id', 'document', 'issued_by_user_id'];

    protected function casts(): array
    {
        return ['addons' => 'array', 'domains' => 'array', 'download_count' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    /** The file name the customer's folder keeps it under. */
    public function fileName(): string
    {
        return "licence-store-{$this->store_id}-{$this->public_id}.json";
    }
}
