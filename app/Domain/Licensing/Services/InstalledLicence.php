<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Services;

use App\Domain\Licensing\Support\LicenceCheck;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ADR-006 §3.5 (Phase X4) — the licence of this installation (Standalone
 * Edition only): read from config('licence.path'), checked offline, and the
 * answer kept until the file changes. A missing or invalid licence never
 * stops the store: the admin sees a warning and the store keeps the package
 * it came with (its subscription row).
 */
final class InstalledLicence
{
    /** @var array{0: string, 1: LicenceCheck}|null the file's fingerprint and its check */
    private static ?array $memo = null;

    public function __construct(private readonly LicenceVerifier $verifier) {}

    public function path(): string
    {
        return (string) config('licence.path');
    }

    /** The installation's licence, checked; null on the platform (it has no licence). */
    public function check(): ?LicenceCheck
    {
        if (! Edition::isSingleStore()) {
            return null;
        }
        $path = $this->path();
        clearstatcache(true, $path);
        if (! is_file($path)) {
            self::$memo = null;

            return LicenceCheck::missing();
        }
        $fingerprint = $path.'|'.filemtime($path).'|'.filesize($path).'|'.Edition::storeId().'|'.md5(serialize(config('licence.public_keys')));
        if (self::$memo !== null && self::$memo[0] === $fingerprint) {
            return self::$memo[1];
        }
        $check = $this->verifier->verify((string) file_get_contents($path), Edition::storeId());
        self::$memo = [$fingerprint, $check];

        return $check;
    }

    /** The valid licence's check, or null (missing, invalid or the platform). */
    public function valid(): ?LicenceCheck
    {
        $check = $this->check();

        return $check !== null && $check->valid ? $check : null;
    }

    /**
     * Checks a licence file and, when it is this store's, puts it in place
     * (replacing the one there). An invalid file is not installed.
     */
    public function install(string $json): LicenceCheck
    {
        $check = $this->verifier->verify($json, Edition::storeId());
        if (! $check->valid) {
            return $check;
        }
        $path = $this->path();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }
        $tmp = $path.'.tmp';
        file_put_contents($tmp, $json, LOCK_EX);
        @chmod($tmp, 0640);
        rename($tmp, $path);
        self::forget();
        $this->forgetEntitlements(Edition::storeId());

        return $check;
    }

    /** The store's cached entitlements, so the new licence counts at once. */
    public function forgetEntitlements(int $storeId): void
    {
        foreach (DB::table('package_entitlements')->distinct()->pluck('key') as $key) {
            Cache::forget("tenant:{$storeId}:entitlement:{$key}");
        }
    }

    /** For tests and after an install: read the file again next time. */
    public static function forget(): void
    {
        self::$memo = null;
    }
}
