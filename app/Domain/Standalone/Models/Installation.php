<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Store;
use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * ADR-006 §3.8 (Phase X6): on the platform, a store that runs on its own
 * server. A platform record (Super Admin), not the store's data; it never
 * goes into a bundle and holds no password or key of the server.
 *
 * @property int $id
 * @property string $public_id
 * @property int $store_id
 * @property string $customer_name
 * @property string $shop_domain
 * @property ?string $admin_url
 * @property string $hosting umar_techy | customer
 * @property ?string $hosting_provider
 * @property string $status preparing | live | retired
 * @property ?string $release
 * @property ?Carbon $installed_at
 * @property ?Carbon $last_update_at
 * @property ?Carbon $retired_at
 * @property bool $expects_reports
 * @property ?Carbon $last_alert_on
 * @property ?string $notes
 * @property ?int $created_by_user_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Installation extends Model
{
    use HasPublicId;

    public const HOSTING = ['umar_techy', 'customer'];

    public const STATUSES = ['preparing', 'live', 'retired'];

    /** A live installation that expects reports and sent none for this long is "silent". */
    public const SILENT_AFTER_HOURS = 48;

    protected $fillable = [
        'store_id', 'customer_name', 'shop_domain', 'admin_url', 'hosting', 'hosting_provider', 'status', 'release',
        'installed_at', 'last_update_at', 'retired_at', 'expects_reports', 'last_alert_on', 'notes', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'installed_at' => 'datetime', 'last_update_at' => 'datetime', 'retired_at' => 'datetime',
            'expects_reports' => 'boolean', 'last_alert_on' => 'date',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return HasMany<InstallationEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(InstallationEvent::class);
    }

    /** @return HasMany<InstallationFee, $this> */
    public function fees(): HasMany
    {
        return $this->hasMany(InstallationFee::class);
    }
}
