<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Services;

use App\Domain\Compliance\Services\AuditLogger;
use App\Domain\Domains\Models\DomainStatus;
use App\Domain\Domains\Models\DomainType;
use App\Domain\Identity\Models\User;
use App\Domain\Licensing\Models\StoreLicence;
use App\Domain\Licensing\Support\Licence;
use App\Domain\Packages\Models\EntitlementType;
use App\Domain\Packages\Models\Package;
use App\Domain\Packages\Support\FeatureAvailability;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ADR-006 §3.5 (Phase X4) — on the platform: issue a store's licence. It
 * checks what is asked for (a package that exists, add-ons that are real
 * entitlements, domains that are host names), signs it, keeps a record and
 * writes the audit log. Used by Super Admin and by `licence:issue`.
 */
final class LicenceIssuer
{
    public function __construct(
        private readonly LicenceSigner $signer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What a licence can add (decision D12): every entitlement the packages
     * define, except features that are not in the platform yet.
     *
     * @return list<array{key: string, type: string, period: ?string}>
     */
    public function addonCatalogue(): array
    {
        return DB::table('package_entitlements')
            ->select('key', 'type', DB::raw('MIN(period) as period'))
            ->groupBy('key', 'type')->orderBy('type')->orderBy('key')->get()
            ->reject(fn ($row) => $row->type === EntitlementType::Feature->value && FeatureAvailability::isComingSoon((string) $row->key))
            ->map(fn ($row) => ['key' => (string) $row->key, 'type' => (string) $row->type, 'period' => $row->period !== null ? (string) $row->period : null])
            ->values()->all();
    }

    /** The store's own domains (not its platform subdomain), lower case. @return list<string> */
    public function storeDomains(Store $store): array
    {
        return DB::table('domains')->where('store_id', $store->id)
            ->where('domain_type', DomainType::CustomDomain->value)
            ->whereNotIn('status', [DomainStatus::Removed->value, DomainStatus::Disabled->value])
            ->orderByDesc('is_primary')->orderBy('id')
            ->pluck('normalized_hostname')->map(fn ($h) => strtolower((string) $h))->unique()->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $addons  the add-ons as asked for (checked here)
     * @param  list<string>  $domains
     *
     * @throws \InvalidArgumentException with a message for the person issuing it
     * @throws \RuntimeException when the platform has no signing key
     */
    public function issue(Store $store, string $customer, string $packageCode, array $addons, array $domains, ?string $updatesUntil, ?User $by): StoreLicence
    {
        $customer = trim($customer);
        if ($customer === '' || mb_strlen($customer) > 190) {
            throw new \InvalidArgumentException('Give the customer\'s business name (up to 190 characters).');
        }
        if (! Package::query()->where('code', $packageCode)->exists()) {
            throw new \InvalidArgumentException("There is no package \"{$packageCode}\".");
        }
        if ($updatesUntil !== null && $updatesUntil !== '' && ! preg_match('/^\d{1,3}\.\d{1,3}$/', $updatesUntil)) {
            throw new \InvalidArgumentException('"Updates until" is a release line such as 1.2, or empty for every release.');
        }

        $licence = new Licence(
            licenceId: (string) Str::ulid(),
            customer: $customer,
            storeId: $store->id,
            storeName: $store->name,
            domains: $this->cleanDomains($domains),
            package: $packageCode,
            addons: $this->cleanAddons($addons),
            updatesUntil: $updatesUntil === '' ? null : $updatesUntil,
            issuedAt: now()->utc()->format('Y-m-d\TH:i:s\Z'),
        );
        $document = $this->signer->sign($licence);

        $record = StoreLicence::query()->create([
            'public_id' => $licence->licenceId,
            'store_id' => $store->id,
            'customer' => $licence->customer,
            'package' => $licence->package,
            'addons' => $licence->addons,
            'domains' => $licence->domains,
            'updates_until' => $licence->updatesUntil,
            'key_id' => $document['key_id'],
            'document' => (string) json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
            'issued_by_user_id' => $by?->id,
        ]);
        $this->audit->record('super_admin.store.licence_issued', [
            'licence' => $licence->licenceId, 'package' => $licence->package,
            'addons' => array_column($licence->addons, 'key'), 'domains' => $licence->domains,
        ], $store, $store->id);

        return $record;
    }

    /** @param list<string> $domains @return list<string> */
    private function cleanDomains(array $domains): array
    {
        $clean = [];
        foreach ($domains as $domain) {
            $host = strtolower(trim((string) $domain));
            $host = (string) preg_replace('#^https?://#', '', $host);
            $host = rtrim(explode('/', $host)[0], '.');
            if ($host === '') {
                continue;
            }
            if (! preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
                throw new \InvalidArgumentException("\"{$domain}\" is not a domain name.");
            }
            $clean[] = $host;
        }
        $clean = array_values(array_unique($clean));
        if (count($clean) > 10) {
            throw new \InvalidArgumentException('A licence names at most 10 domains.');
        }

        return $clean;
    }

    /**
     * @param  list<array<string, mixed>>  $addons  the add-ons as asked for (checked here)
     * @return list<array{key: string, value: bool|int|string}>
     */
    private function cleanAddons(array $addons): array
    {
        $types = array_column($this->addonCatalogue(), 'type', 'key');
        $clean = [];
        foreach ($addons as $addon) {
            $key = (string) ($addon['key'] ?? '');
            $value = $addon['value'] ?? null;
            if (! isset($types[$key])) {
                throw new \InvalidArgumentException("\"{$key}\" is not something a licence can add.");
            }
            if (isset($clean[$key])) {
                throw new \InvalidArgumentException("\"{$key}\" is listed twice.");
            }
            if ($types[$key] === EntitlementType::Feature->value) {
                if ($value !== true && $value !== 'true' && $value !== 1 && $value !== '1') {
                    throw new \InvalidArgumentException("\"{$key}\" is a feature: it is added, or not listed.");
                }
                $clean[$key] = true;

                continue;
            }
            if ($value === 'unlimited') {
                $clean[$key] = 'unlimited';

                continue;
            }
            if (is_string($value) && ctype_digit($value)) {
                $value = (int) $value;
            }
            if (! is_int($value) || $value < 1 || $value > 100_000_000) {
                throw new \InvalidArgumentException("Give \"{$key}\" a whole number from 1, or \"unlimited\".");
            }
            $clean[$key] = $value;
        }
        ksort($clean);

        return array_map(fn (string $key, bool|int|string $value) => ['key' => $key, 'value' => $value], array_keys($clean), array_values($clean));
    }
}
