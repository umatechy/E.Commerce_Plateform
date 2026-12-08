<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Services;

use App\Domain\Licensing\Support\Licence;
use App\Domain\Packages\Models\EntitlementType;
use App\Domain\Packages\Models\Package;
use App\Domain\Packages\Models\PackageEntitlement;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Support\Arr;

/**
 * ADR-006 §3.5 (Phase X4; decision D12) — what a store's own installation may
 * use under its licence: the entitlements of the licence's package, with the
 * licence's add-ons on top. EntitlementService asks this only when the
 * licence is valid; otherwise the store keeps the package it came with.
 */
final class LicensedEntitlements
{
    /** @var array<string, Package|null> package code => the package, as found here */
    private array $packages = [];

    /** Whether this installation has the licence's package (the release seeds them; the bundle brings the store's own). */
    public function knowsPackage(Licence $licence): bool
    {
        return $this->package($licence->package) !== null;
    }

    /**
     * @return array{type: string, enforcement: ?string, period: ?string, boolean_value: bool, limit_value: ?int, is_unlimited: bool}|null
     */
    public function entitlementFor(Licence $licence, string $key): ?array
    {
        $own = $this->package($licence->package)?->entitlements->firstWhere('key', $key);
        $addon = $licence->addon($key);

        if ($addon === null) {
            return $own === null ? null : self::shape($own);
        }

        // The add-on's kind (feature or limit), period and enforcement come
        // from how the packages define this key; the add-on gives the value.
        $definition = $own ?? PackageEntitlement::query()->where('key', $key)->orderBy('id')->first();
        $base = $definition !== null ? self::shape($definition) : [
            'type' => $addon === true ? EntitlementType::Feature->value : EntitlementType::UsageLimit->value,
            'enforcement' => null, 'period' => null, 'boolean_value' => false, 'limit_value' => null, 'is_unlimited' => false,
        ];

        if ($base['type'] === EntitlementType::Feature->value) {
            // A feature add-on turns the feature on; a number for a feature means nothing.
            return [...$base, 'boolean_value' => $addon === true];
        }
        // A limit the package does not set is no limit at all (EntitlementService::limitFor),
        // so an add-on has nothing to raise: keep it unlimited.
        if ($own === null) {
            return null;
        }
        if ($addon === 'unlimited') {
            return [...$base, 'limit_value' => null, 'is_unlimited' => true];
        }
        if (is_int($addon)) {
            // An add-on raises a limit; it never lowers what the package gives.
            if ($base['is_unlimited'] || $base['limit_value'] === null || $base['limit_value'] >= $addon) {
                return $base;
            }

            return [...$base, 'limit_value' => $addon, 'is_unlimited' => false];
        }

        return $base; // `true` for a limit: nothing to add
    }

    /**
     * For screens that list a package (the navigation, usage): on a store's
     * own installation with a valid licence for this store, the licence's
     * package and the feature add-ons it turns on. Null otherwise.
     *
     * @return array{package: Package, licence: Licence, features: array<string, bool>}|null
     */
    public function current(?int $storeId): ?array
    {
        if ($storeId === null || ! Edition::isSingleStore()) {
            return null;
        }
        $licence = app(InstalledLicence::class)->valid()?->licence;
        $package = $licence !== null && $licence->storeId === $storeId ? $this->package($licence->package) : null;
        if ($package === null) {
            return null;
        }

        $features = [];
        foreach ($package->entitlements as $entitlement) {
            if ($entitlement->type === EntitlementType::Feature) {
                $features[$entitlement->key] = (bool) $entitlement->boolean_value;
            }
        }
        foreach ($licence->addons as $addon) {
            if ($addon['value'] === true && (array_key_exists($addon['key'], $features) || PackageEntitlement::query()->where('key', $addon['key'])->where('type', EntitlementType::Feature->value)->exists())) {
                $features[$addon['key']] = true;
            }
        }

        return ['package' => $package, 'licence' => $licence, 'features' => $features];
    }

    private function package(string $code): ?Package
    {
        if (! array_key_exists($code, $this->packages)) {
            $this->packages[$code] = Package::query()->where('code', $code)->with('entitlements')->first();
        }

        return $this->packages[$code];
    }

    /** @return array{type: string, enforcement: ?string, period: ?string, boolean_value: bool, limit_value: ?int, is_unlimited: bool} */
    private static function shape(PackageEntitlement $row): array
    {
        /** @var array{type: string, enforcement: ?string, period: ?string, boolean_value: bool, limit_value: ?int, is_unlimited: bool} */
        return Arr::only($row->toArray(), ['type', 'enforcement', 'period', 'boolean_value', 'limit_value', 'is_unlimited']);
    }
}
