<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bundles;

use App\Domain\Domains\Models\DomainStatus;
use App\Domain\Domains\Models\DomainType;
use App\Domain\Domains\Models\SslStatus;
use App\Domain\Packages\Models\SubscriptionStatus;
use App\Domain\Tenancy\Models\StoreStatus;
use App\Domain\Tenancy\Support\Edition;
use App\Domain\Tenancy\Support\StoreBundleMap;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

/**
 * ADR-006 §3.4 (Phase X2) — loads a store bundle into a store's own
 * installation (PLATFORM_MODE=single). Everything is checked before a row is
 * written: the key, every checksum, the release (it must know every
 * migration the platform had), an empty installation, and the platform rows
 * the store points to. Then the rows go in, in one transaction, with their
 * IDs — the store keeps its Store ID (Module 20 §50) — and the files follow.
 */
final class StoreBundleImporter
{
    private const CHUNK = 200;

    /** @var array<string, list<string>> */
    private array $columns = [];

    public function __construct(private readonly BundleCipher $cipher) {}

    /**
     * @return array{store: array<string, mixed>, mode: string, rows: int, files: int, warnings: list<string>}
     */
    public function import(string $bundlePath, string $key): array
    {
        $work = storage_path('app/private/bundle-work/'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($work);

        try {
            $zipPath = $work.'/bundle.zip';
            $this->cipher->decrypt($bundlePath, $zipPath, $key);
            $zip = new ZipArchive;
            if ($zip->open($zipPath) !== true) {
                throw new StoreBundleException('The store bundle is damaged: it could not be opened after decryption.');
            }

            try {
                $manifest = $this->manifest($zip);
                $this->verify($zip, $manifest);
                $this->assertCanImport($manifest);
                $warnings = [];
                $rows = $this->load($zip, $manifest, $warnings);
                $files = $this->restoreFiles($zip, $manifest);
            } finally {
                $zip->close();
            }

            Cache::flush();

            return ['store' => $manifest['store'], 'mode' => $manifest['mode'], 'rows' => $rows, 'files' => $files, 'warnings' => [...$warnings, ...array_map(fn ($f) => "Not on the platform when exported, so not restored: {$f}", $manifest['missing_files'] ?? [])]];
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** @return array<string, mixed> */
    private function manifest(ZipArchive $zip): array
    {
        $raw = $zip->getFromName('manifest.json');
        $manifest = $raw === false ? null : json_decode($raw, true);

        if (! is_array($manifest) || ($manifest['kind'] ?? null) !== 'umar-techy-store-bundle') {
            throw new StoreBundleException('This file is not a store bundle (no manifest).');
        }
        if (($manifest['format'] ?? null) !== StoreBundleExporter::FORMAT) {
            throw new StoreBundleException("This bundle is in format {$manifest['format']}; this release reads format ".StoreBundleExporter::FORMAT.'. Install the release the bundle was made for, or a newer one.');
        }

        return $manifest;
    }

    /** Every data file and every stored file must be exactly what the manifest says. @param array<string, mixed> $manifest */
    private function verify(ZipArchive $zip, array $manifest): void
    {
        foreach ($manifest['tables'] as $table => $entry) {
            $data = $zip->getFromName("data/{$table}.jsonl");
            if ($data === false || hash('sha256', $data) !== $entry['sha256']) {
                throw new StoreBundleException("The store bundle is damaged: the data of {$table} does not match its checksum.");
            }
        }
        foreach ($manifest['files'] as $name => $sha256) {
            $data = $zip->getFromName($name);
            if ($data === false || hash('sha256', $data) !== $sha256) {
                throw new StoreBundleException("The store bundle is damaged: {$name} does not match its checksum.");
            }
        }
    }

    /** @param array<string, mixed> $manifest */
    private function assertCanImport(array $manifest): void
    {
        $storeId = (int) $manifest['store']['id'];

        if (! Edition::isSingleStore()) {
            throw new StoreBundleException('A store bundle is imported only into a store’s own installation: set PLATFORM_MODE=single.');
        }
        if (Edition::storeId() !== $storeId) {
            throw new StoreBundleException("This bundle holds store {$storeId}; set PLATFORM_STORE_ID={$storeId} (the store keeps its ID).");
        }
        if (DB::table('stores')->exists()) {
            throw new StoreBundleException('This installation already holds a store. A bundle is imported only into an empty installation.');
        }

        $known = DB::table('migrations')->pluck('migration')->flip();
        $unknown = array_values(array_filter($manifest['migrations'], fn (string $m) => ! $known->has($m)));
        if ($unknown !== []) {
            throw new StoreBundleException('This installation runs an older release than the platform that made the bundle ('.count($unknown).' database changes missing, first: '.$unknown[0].'). Install the same release or a newer one, run the migrations, then import.');
        }

        foreach (['permissions', 'themes'] as $table) {
            [$naturalKey] = StoreBundleMap::REFERENCES[$table];
            $have = DB::table($table)->pluck($naturalKey)->flip();
            $absent = array_values(array_filter(array_values($manifest['references'][$table] ?? []), fn ($k) => ! $have->has($k)));
            if ($absent !== []) {
                throw new StoreBundleException("This installation is missing {$table} the store uses (".implode(', ', array_slice($absent, 0, 5)).'). Run the seeders of this release first.');
            }
        }

        foreach (array_keys($manifest['files']) as $name) {
            $disk = explode('/', $name)[1] ?? '';
            if (config("filesystems.disks.{$disk}") === null) {
                throw new StoreBundleException("The bundle has files on the disk \"{$disk}\", which this installation does not configure.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<string>  $warnings
     */
    private function load(ZipArchive $zip, array $manifest, array &$warnings): int
    {
        $driver = DB::connection()->getDriverName();
        $foreignKeysOff = in_array($driver, ['mysql', 'mariadb'], true);
        $total = 0;

        if ($foreignKeysOff) {
            // Rows reference each other in every direction (a store's creator, a product's
            // category); they are complete only together, so order is not forced row by row.
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        }

        try {
            DB::transaction(function () use ($zip, $manifest, &$warnings, &$total) {
                $packageIds = $this->loadPackages($zip);
                $references = [
                    'permissions' => $this->targetIds('permissions', $manifest),
                    'themes' => $this->targetIds('themes', $manifest),
                    'packages' => $packageIds,
                ];

                foreach (array_keys($manifest['tables']) as $table) {
                    if (in_array($table, ['packages', 'package_entitlements'], true)) {
                        continue;
                    }
                    $total += $this->loadTable($zip, $table, $manifest, $references, $warnings);
                }

                $this->settle((int) $manifest['store']['id']);
            });
        } finally {
            if ($foreignKeysOff) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        return $total;
    }

    /**
     * The store's package(s) as the platform defined them: matched by code,
     * created when this installation does not have them, and given exactly
     * the entitlements the store had. Returns bundle package id => local id.
     *
     * @return array<string, int>
     */
    private function loadPackages(ZipArchive $zip): array
    {
        $map = [];
        $packages = $this->rows($zip, 'packages');
        $entitlements = $this->rows($zip, 'package_entitlements');

        foreach ($packages as $package) {
            $localId = DB::table('packages')->where('code', $package['code'])->value('id');
            $values = array_intersect_key($package, array_flip($this->columnsOf('packages')));
            unset($values['id']);
            if ($localId === null) {
                $localId = DB::table('packages')->insertGetId($values);
            } else {
                DB::table('packages')->where('id', $localId)->update($values);
            }
            $map[(string) $package['id']] = (int) $localId;

            DB::table('package_entitlements')->where('package_id', $localId)->delete();
            $own = array_values(array_filter($entitlements, fn (array $e) => (string) $e['package_id'] === (string) $package['id']));
            $rows = array_map(function (array $e) use ($localId) {
                $e = array_intersect_key($e, array_flip($this->columnsOf('package_entitlements')));
                unset($e['id']);

                return [...$e, 'package_id' => $localId];
            }, $own);
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::table('package_entitlements')->insert($chunk);
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, int> bundle id => local id
     */
    private function targetIds(string $table, array $manifest): array
    {
        [$naturalKey] = StoreBundleMap::REFERENCES[$table];
        $local = DB::table($table)->pluck('id', $naturalKey);
        $map = [];
        foreach ($manifest['references'][$table] ?? [] as $bundleId => $natural) {
            $map[(string) $bundleId] = (int) $local[$natural];
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, array<string, int>>  $references
     * @param  list<string>  $warnings
     */
    private function loadTable(ZipArchive $zip, string $table, array $manifest, array $references, array &$warnings): int
    {
        $columns = array_flip($this->columnsOf($table));
        $encrypted = $manifest['encrypted_columns'][$table] ?? [];
        $remaps = [];
        foreach (StoreBundleMap::REFERENCES as $refTable => [, $users]) {
            foreach ($users as [$referringTable, $column]) {
                if ($referringTable === $table) {
                    $remaps[$column] = $refTable;
                }
            }
        }

        $batch = [];
        $count = 0;
        $dropped = [];
        foreach ($this->stream($zip, $table) as $row) {
            foreach (array_keys(array_diff_key($row, $columns)) as $column) {
                $dropped[$column] = true;
            }
            $row = array_intersect_key($row, $columns);
            foreach ($encrypted as $column) {
                if (isset($row[$column]) && $row[$column] !== '') {
                    $row[$column] = Crypt::encryptString((string) $row[$column]);
                }
            }
            foreach ($remaps as $column => $refTable) {
                if (isset($row[$column])) {
                    $row[$column] = $references[$refTable][(string) $row[$column]] ?? throw new StoreBundleException("{$table}.{$column} points to a {$refTable} row the bundle does not name.");
                }
            }
            $batch[] = $row;
            $count++;
            if (count($batch) === self::CHUNK) {
                DB::table($table)->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table($table)->insert($batch);
        }
        if ($dropped !== []) {
            $warnings[] = "{$table}: this release no longer has ".implode(', ', array_keys($dropped)).'; those values were not imported.';
        }

        return $count;
    }

    /**
     * What is different on the store's own server: Umar Techy does not bill
     * it (its licence decides, ADR-006 §3.5), and its own domain is served
     * by this installation, live as soon as its DNS points here.
     */
    private function settle(int $storeId): void
    {
        // A moved store was closed on the platform for the move (Module 20 §51); it opens here.
        DB::table('stores')->where('id', $storeId)->whereIn('status', [StoreStatus::Cancelled->value, StoreStatus::Suspended->value])->update([
            'status' => DB::raw("CASE WHEN activated_at IS NULL THEN '".StoreStatus::PendingSetup->value."' ELSE '".StoreStatus::Active->value."' END"),
        ]);
        DB::table('stores')->where('id', $storeId)->update([
            'status_before_hold' => null, 'closed_at' => null, 'closure_reason' => null,
            'suspended_at' => null, 'suspension_reason' => null, 'suspension_note' => null,
            'retention_ends_at' => null, 'retention_reminded_at' => null,
        ]);

        DB::table('subscriptions')->where('store_id', $storeId)->update([
            'status' => SubscriptionStatus::Active->value,
            'scheduled_package_id' => null,
            'cancel_at_period_end' => false,
            'cancellation_requested_at' => null,
            'billing_suspended_at' => null,
            'grace_period_ends_at' => null,
            'trial_ends_at' => null,
        ]);

        // The platform's own subdomain (store.<platform domain>) means nothing on the store's own server.
        DB::table('domains')->where('store_id', $storeId)->where('domain_type', DomainType::PlatformSubdomain->value)
            ->update(['status' => DomainStatus::Disabled->value, 'is_primary' => false]);

        $domains = DB::table('domains')->where('store_id', $storeId)->where('domain_type', DomainType::CustomDomain->value)
            ->whereNotIn('status', [DomainStatus::Removed->value, DomainStatus::Disabled->value]);
        $domains->clone()->update([
            'status' => DomainStatus::Active->value,
            'ssl_status' => SslStatus::Active->value,
            'verified_at' => DB::raw('COALESCE(verified_at, CURRENT_TIMESTAMP)'),
        ]);
        if (! $domains->clone()->where('is_primary', true)->exists()) {
            DB::table('domains')->where('store_id', $storeId)->update(['is_primary' => false]);
            $first = $domains->clone()->orderBy('id')->value('id');
            if ($first !== null) {
                DB::table('domains')->where('id', $first)->update(['is_primary' => true]);
            }
        }
    }

    /** @param array<string, mixed> $manifest */
    private function restoreFiles(ZipArchive $zip, array $manifest): int
    {
        $count = 0;
        foreach (array_keys($manifest['files']) as $name) {
            [, $disk, $path] = explode('/', $name, 3);
            Storage::disk($disk)->put($path, (string) $zip->getFromName($name));
            $count++;
        }

        return $count;
    }

    /** @return list<array<string, mixed>> */
    private function rows(ZipArchive $zip, string $table): array
    {
        return iterator_to_array($this->stream($zip, $table), false);
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function stream(ZipArchive $zip, string $table): \Generator
    {
        $handle = $zip->getStream("data/{$table}.jsonl");
        if ($handle === false) {
            return;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }
                try {
                    yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    throw new StoreBundleException("The store bundle is damaged: a row of {$table} is not readable.");
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }
}
