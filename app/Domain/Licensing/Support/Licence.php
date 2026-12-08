<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Support;

/**
 * ADR-006 §3.5 (Phase X4) — what a licence says. The signed JSON is
 *
 *   { "licence": { …the fields below… }, "key_id": "…", "signature": "…" }
 *
 * - format: 1
 * - licence_id: a ULID; a reissued licence has a new one
 * - customer: the customer's business name (no personal data)
 * - store_id: the store's ID (kept from the platform)
 * - store_name
 * - domains: the store's own domains, lower case
 * - package: the package code (basic, business, premium…)
 * - addons: extra entitlements on top of the package (decision D12), each
 *   { key, value } where value is true (a feature) or a whole number or
 *   "unlimited" (a limit)
 * - updates_until: a release line such as "1.2", or null. Decision D7 makes
 *   bug and security fixes free and paid features come as add-ons, so it is
 *   normally null (every release may be installed).
 * - issued_at: ISO 8601, UTC
 */
final class Licence
{
    public const FORMAT = 1;

    /**
     * @param  list<string>  $domains
     * @param  list<array{key: string, value: bool|int|string}>  $addons
     */
    public function __construct(
        public readonly string $licenceId,
        public readonly string $customer,
        public readonly int $storeId,
        public readonly string $storeName,
        public readonly array $domains,
        public readonly string $package,
        public readonly array $addons,
        public readonly ?string $updatesUntil,
        public readonly string $issuedAt,
    ) {}

    /** @return array<string, mixed> the signed fields, in a fixed order */
    public function toArray(): array
    {
        return [
            'format' => self::FORMAT,
            'licence_id' => $this->licenceId,
            'customer' => $this->customer,
            'store_id' => $this->storeId,
            'store_name' => $this->storeName,
            'domains' => $this->domains,
            'package' => $this->package,
            'addons' => $this->addons,
            'updates_until' => $this->updatesUntil,
            'issued_at' => $this->issuedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws \InvalidArgumentException when a field is missing or of the wrong kind
     */
    public static function fromArray(array $data): self
    {
        if (($data['format'] ?? null) !== self::FORMAT) {
            throw new \InvalidArgumentException('This licence is in a format this release does not read.');
        }
        foreach (['licence_id', 'customer', 'store_name', 'package', 'issued_at'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                throw new \InvalidArgumentException("The licence has no {$field}.");
            }
        }
        if (! is_int($data['store_id'] ?? null) || ! is_array($data['domains'] ?? null) || ! is_array($data['addons'] ?? null)) {
            throw new \InvalidArgumentException('The licence has no store, domains or add-ons.');
        }
        $addons = [];
        foreach ($data['addons'] as $addon) {
            $value = $addon['value'] ?? null;
            if (! is_string($addon['key'] ?? null) || ! ($value === true || is_int($value) || $value === 'unlimited')) {
                throw new \InvalidArgumentException('An add-on of the licence is not readable.');
            }
            $addons[] = ['key' => $addon['key'], 'value' => $value];
        }

        return new self(
            $data['licence_id'], $data['customer'], $data['store_id'], $data['store_name'],
            array_values(array_map('strval', $data['domains'])), $data['package'], $addons,
            isset($data['updates_until']) ? (string) $data['updates_until'] : null, $data['issued_at'],
        );
    }

    /** The add-on for an entitlement key, if the licence has one. */
    public function addon(string $key): bool|int|string|null
    {
        foreach ($this->addons as $addon) {
            if ($addon['key'] === $key) {
                return $addon['value'];
            }
        }

        return null;
    }

    /** Whether a release (e.g. v1.2.3, 1.2.0-rc.1-4-gabc) may be installed under this licence. */
    public function allowsRelease(?string $release): bool
    {
        if ($this->updatesUntil === null || $release === null) {
            return true;
        }
        if (! preg_match('/^v?(\d+)\.(\d+)/', $release, $m) || ! preg_match('/^v?(\d+)\.(\d+)/', $this->updatesUntil, $u)) {
            return true; // an unnamed build (a commit hash): nothing to compare
        }

        return [(int) $m[1], (int) $m[2]] <= [(int) $u[1], (int) $u[2]];
    }

    /** The bytes that are signed: the fields as canonical JSON (keys sorted, no escaping of slashes or Unicode). */
    public static function canonical(array $licence): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($sort, $value);
        };

        return (string) json_encode($sort($licence), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
