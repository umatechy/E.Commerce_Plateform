<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Models;

use App\Domain\Identity\Models\User;
use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-006 §3.4 (Phase X2): a store bundle made on the platform. A platform
 * record about the store (Super Admin), not the store's own data; the key is
 * never stored.
 *
 * @property int $id
 * @property string $public_id
 * @property int $store_id
 * @property string $mode new | move
 * @property string $file_name
 * @property int $size_bytes
 * @property string $sha256
 * @property int $row_count
 * @property int $file_count
 * @property ?string $release
 * @property ?int $created_by_user_id
 * @property int $download_count
 * @property ?\Illuminate\Support\Carbon $last_downloaded_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property ?\Illuminate\Support\Carbon $file_removed_at
 */
final class StoreBundleExport extends Model
{
    use HasPublicId;

    /** Bundles are kept this long, then their files are removed (stores:prune-bundles). */
    public const KEEP_DAYS = 7;

    protected $fillable = ['store_id', 'mode', 'file_name', 'size_bytes', 'sha256', 'row_count', 'file_count', 'release', 'created_by_user_id', 'expires_at'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer', 'row_count' => 'integer', 'file_count' => 'integer', 'download_count' => 'integer',
            'last_downloaded_at' => 'datetime', 'expires_at' => 'datetime', 'file_removed_at' => 'datetime',
        ];
    }

    public static function directory(): string
    {
        return storage_path('app/private/bundles');
    }

    public function path(): string
    {
        return self::directory().DIRECTORY_SEPARATOR.$this->file_name;
    }

    public function available(): bool
    {
        return $this->file_removed_at === null && $this->expires_at->isFuture() && is_file($this->path());
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
