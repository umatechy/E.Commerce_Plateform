<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * ADR-006 §3.1 — the edition this installation runs, read from
 * config/edition.php on every call (tests and the installer change it at
 * run time). One codebase and one release run both editions; nothing else
 * may decide the edition.
 */
final class Edition
{
    public const PLATFORM = 'platform';

    public const SINGLE = 'single';

    public static function mode(): string
    {
        $mode = (string) config('edition.mode', self::PLATFORM);

        if (! in_array($mode, [self::PLATFORM, self::SINGLE], true)) {
            throw new InvalidArgumentException("PLATFORM_MODE must be \"platform\" or \"single\", not \"{$mode}\".");
        }

        return $mode;
    }

    public static function isSingleStore(): bool
    {
        return self::mode() === self::SINGLE;
    }

    public static function isPlatform(): bool
    {
        return self::mode() === self::PLATFORM;
    }

    /**
     * The one store of a standalone installation. Its ID is the one it had
     * on the platform (Module 20 §50), so it is configured, never assumed.
     */
    public static function storeId(): int
    {
        if (! self::isSingleStore()) {
            throw new RuntimeException('Only the Standalone Edition has one store.');
        }

        $id = config('edition.store_id');

        if (! is_numeric($id) || (int) $id < 1) {
            throw new RuntimeException('PLATFORM_STORE_ID must name the store of this installation.');
        }

        return (int) $id;
    }

    /**
     * The paths that belong to the platform and do not exist in the
     * Standalone Edition (ADR-006 §3.3). API paths are under /api/v1/;
     * admin pages are on the admin host. A path matches itself and
     * everything under it.
     *
     * @return array{api: list<string>, admin: list<string>}
     */
    public static function platformOnlyPaths(): array
    {
        return [
            'api' => [
                'super-admin',          // Module 30: Umar Techy staff
                'auth/register',        // self sign-up
                'public/store-requests', // businesses asking Umar Techy for a store
                'public/tls-allowed',   // certificates on Umar Techy's proxy
                'public/installation-reports', // Phase X5b: stores' own servers report to the platform
                'partner',              // Umar Techy partners (resellers)
                'store/switch',         // one store: nothing to switch to
                'billing',              // Umar Techy's invoices to the store
                'apps',                 // the marketplace registry lives on the platform
            ],
            'admin' => [
                'super-admin',
                'register',
                'partners',
                'partner',
                'billing',
                'apps',
            ],
        ];
    }

    /** Whether a path (no leading slash) is one of the given prefixes or under one. */
    public static function matches(string $path, array $prefixes): bool
    {
        $path = trim($path, '/');

        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
