<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bundles;

use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\StoreBundleMap;
use App\Domain\Tenancy\Support\StoreDataMap;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * ADR-006 §3.4 (Phase X2) — writes a store bundle: the store's rows, the
 * platform rows it points to (named by natural key), its files, and a
 * manifest with a SHA-256 for every entry, zipped and then encrypted with a
 * key made for this bundle alone.
 *
 * Reads only. The store keeps running on the platform; what happens to it
 * after a move is a separate step (the platform copy is closed by the team).
 */
final class StoreBundleExporter
{
    public const FORMAT = 1;

    /** Rows read and written per round, so a large store never sits in memory whole. */
    private const CHUNK = 500;

    /** @var array<string, list<int|string>> exported primary keys, per table (for children) */
    private array $exportedIds = [];

    /** @var array<int, true> users referenced by exported rows */
    private array $userIds = [];

    public function __construct(
        private readonly StoreBundleReadiness $readiness,
        private readonly BundleCipher $cipher,
    ) {}

    /**
     * @return array{path: string, key: string, manifest: array<string, mixed>}
     */
    public function export(Store $store, string $mode, string $directory, bool $skipReadiness = false): array
    {
        $tables = StoreBundleMap::tablesFor($mode);
        // Decisions below read the store as it is now, not as a caller loaded it earlier.
        $store = Store::query()->withoutGlobalScopes()->findOrFail($store->id);

        // Module 20 §51 "Freeze/Controlled Cutover": a running store is closed on the platform
        // first, so no order or customer is taken there while it moves.
        if ($mode === StoreBundleMap::MODE_MOVE && $store->isOperational()) {
            throw new StoreBundleException('Close the store on the platform first (Store life → Close for the owner), so nothing is ordered there while it moves. It opens again on its own server.');
        }

        if (! $skipReadiness) {
            $readiness = $this->readiness->check($store);
            if (! $readiness['ready']) {
                $missing = collect($readiness['checks'])->filter(fn ($c) => $c['required'] && ! $c['done'])->pluck('message')->implode(' ');
                throw new StoreBundleException("The store is not ready to leave the platform. Still to do: {$missing}");
            }
        }

        $this->exportedIds = [];
        $this->userIds = [];
        $work = storage_path('app/private/bundle-work/'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($work.'/data');
        File::ensureDirectoryExists($directory);

        try {
            $manifest = [
                'kind' => 'umar-techy-store-bundle',
                'format' => self::FORMAT,
                'mode' => $mode,
                'created_at' => now()->toIso8601String(),
                'release' => config('edition.release'),
                'store' => ['id' => $store->id, 'public_id' => $store->public_id, 'name' => $store->name, 'slug' => $store->slug],
                'migrations' => DB::table('migrations')->orderBy('id')->pluck('migration')->all(),
                'tables' => [],
                'files' => [],
                'missing_files' => [],
                'encrypted_columns' => [],
                'references' => [],
            ];

            $subscriptionId = $store->currentSubscription()->withoutGlobalScopes()->value('id');
            $manifest['tables']['stores'] = $this->write($work, 'stores', DB::table('stores')->where('id', $store->id), $mode);

            foreach ($tables as $table) {
                $query = DB::table($table)->where($table === 'audit_logs' ? 'chain_key' : 'store_id', $table === 'audit_logs' ? "store:{$store->id}" : $store->id);
                foreach (StoreBundleMap::ROW_FILTERS[$table] ?? [] as $filter) {
                    $filter[1] === 'null' ? $query->whereNull($filter[0]) : $query->where($filter[0], $filter[1], $filter[2]);
                }
                if ($table === 'subscriptions') {
                    $query->where('id', $subscriptionId);
                }
                $manifest['tables'][$table] = $this->write($work, $table, $query, $mode);
            }

            foreach (StoreBundleMap::childrenFor($mode) as $child) {
                [$column, $parent] = StoreBundleMap::CHILDREN[$child];
                $ids = $this->idsOf($parent);
                $query = DB::table($child)->whereIn($column, $ids === [] ? [0] : $ids);
                $manifest['tables'][$child] = $this->write($work, $child, $query, $mode);
            }

            // The store's own audit chain and ticket numbers continue on the new server.
            $manifest['tables']['audit_chain_heads'] = $this->write($work, 'audit_chain_heads', DB::table('audit_chain_heads')->where('chain_key', "store:{$store->id}"), $mode);
            if ($mode === StoreBundleMap::MODE_MOVE) {
                $manifest['tables']['support_ticket_sequences'] = $this->write($work, 'support_ticket_sequences', DB::table('support_ticket_sequences')->where('key', "store:{$store->id}"), $mode);
            }

            $manifest['references'] = $this->references($work, $manifest);
            $manifest['tables']['users'] = $this->writeUsers($work, $store);

            foreach (array_keys($manifest['tables']) as $table) {
                if (EncryptedColumns::of($table) !== [] && $table !== 'users') {
                    $manifest['encrypted_columns'][$table] = EncryptedColumns::of($table);
                }
            }

            $zipPath = $work.'/bundle.zip';
            $zip = new ZipArchive;
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new StoreBundleException('The bundle file could not be created.');
            }
            foreach (array_keys($manifest['tables']) as $table) {
                $zip->addFile("{$work}/data/{$table}.jsonl", "data/{$table}.jsonl");
            }
            [$manifest['files'], $manifest['missing_files']] = $this->addFiles($zip, $tables);
            $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if ($zip->close() !== true) {
                throw new StoreBundleException('The bundle file could not be written.');
            }

            $key = BundleCipher::newKey();
            $path = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.sprintf('store-%d-%s-%s-%s.utbundle', $store->id, $store->slug, $mode, now()->format('Ymd-His'));
            $this->cipher->encrypt($zipPath, $path, $key);

            return ['path' => $path, 'key' => $key, 'manifest' => $manifest];
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * Writes one table as JSON lines, in primary-key order.
     *
     * @return array{rows: int, sha256: string}
     */
    private function write(string $work, string $table, \Illuminate\Database\Query\Builder $query, string $mode): array
    {
        $file = "{$work}/data/{$table}.jsonl";
        $out = fopen($file, 'wb') ?: throw new StoreBundleException("The bundle could not write {$table}.");
        $encrypted = EncryptedColumns::of($table);
        $resets = $mode === StoreBundleMap::MODE_NEW ? (StoreBundleMap::NEW_STORE_RESETS[$table] ?? []) : [];
        $userColumns = $this->userColumns($table);
        $key = Schema::hasColumn($table, 'id') ? 'id' : null;
        $rows = 0;

        try {
            $each = $key !== null ? $query->lazyById(self::CHUNK, $key) : $query->orderBy(Schema::getColumnListing($table)[0])->lazy(self::CHUNK);
            foreach ($each as $row) {
                $row = (array) $row;
                foreach ($encrypted as $column) {
                    if ($table !== 'users' && isset($row[$column]) && $row[$column] !== '') {
                        $row[$column] = Crypt::decryptString((string) $row[$column]);
                    }
                }
                foreach ($resets as $column => $value) {
                    if (array_key_exists($column, $row)) {
                        $row[$column] = $value;
                    }
                }
                foreach ($userColumns as $column) {
                    if (isset($row[$column])) {
                        $this->userIds[(int) $row[$column]] = true;
                    }
                }
                if ($key !== null) {
                    $this->exportedIds[$table][] = $row[$key];
                }
                fwrite($out, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
                $rows++;
            }
        } finally {
            fclose($out);
        }

        return ['rows' => $rows, 'sha256' => hash_file('sha256', $file)];
    }

    /** Columns of a table that point at users (real foreign keys). @return list<string> */
    private function userColumns(string $table): array
    {
        $columns = [];
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['foreign_table'] === 'users' && count($foreignKey['columns']) === 1) {
                $columns[] = $foreignKey['columns'][0];
            }
        }

        return $columns;
    }

    /**
     * The store's team keep their accounts (password, not two-step sign-in:
     * its secret was encrypted with the platform's key, so they enrol again
     * on first sign-in). Anyone else a row points to — Umar Techy staff who
     * prepared the store — is kept only as "Umar Techy team", who cannot sign
     * in, so history and foreign keys stay whole without their details.
     *
     * @return array{rows: int, sha256: string}
     */
    private function writeUsers(string $work, Store $store): array
    {
        $members = DB::table('store_user')->where('store_id', $store->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_unique([...$members, ...array_keys($this->userIds)]));
        $file = "{$work}/data/users.jsonl";
        $out = fopen($file, 'wb') ?: throw new StoreBundleException('The bundle could not write users.');
        $rows = 0;

        try {
            foreach (DB::table('users')->whereIn('id', $ids === [] ? [0] : $ids)->orderBy('id')->lazyById(self::CHUNK) as $user) {
                $user = (array) $user;
                $user['mfa_secret'] = null;
                $user['mfa_confirmed_at'] = null;
                $user['mfa_last_used_step'] = null;
                $user['remember_token'] = null;
                $user['platform_role'] = null;
                if (! in_array((int) $user['id'], $members, true)) {
                    $user['name'] = 'Umar Techy team';
                    $user['email'] = "team-{$user['public_id']}@umartechy.invalid";
                    $user['password'] = null;
                    $user['is_active'] = 0;
                    $user['admin_preferences'] = null;
                }
                fwrite($out, json_encode($user, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
                $rows++;
            }
        } finally {
            fclose($out);
        }

        return ['rows' => $rows, 'sha256' => hash_file('sha256', $file)];
    }

    /**
     * Platform rows the store points to, by natural key; the packages the
     * store's subscription names travel whole (with what they include), so
     * the store keeps exactly the features it had.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, array<string, string>>
     */
    private function references(string $work, array &$manifest): array
    {
        $references = [];
        foreach (StoreBundleMap::REFERENCES as $table => [$naturalKey, $users]) {
            $ids = [];
            foreach ($users as [$referringTable, $column]) {
                foreach ($this->column($work, $referringTable, $column) as $id) {
                    $ids[$id] = true;
                }
            }
            $references[$table] = DB::table($table)->whereIn('id', array_keys($ids) ?: [0])->pluck($naturalKey, 'id')->mapWithKeys(fn ($value, $id) => [(string) $id => (string) $value])->all();
        }

        $packageIds = array_map('intval', array_keys($references['packages']));
        $manifest['tables']['packages'] = $this->write($work, 'packages', DB::table('packages')->whereIn('id', $packageIds ?: [0]), StoreBundleMap::MODE_MOVE);
        $manifest['tables']['package_entitlements'] = $this->write($work, 'package_entitlements', DB::table('package_entitlements')->whereIn('package_id', $packageIds ?: [0]), StoreBundleMap::MODE_MOVE);

        return $references;
    }

    /** The values of one column of a table already written. @return list<string> */
    private function column(string $work, string $table, string $column): array
    {
        $file = "{$work}/data/{$table}.jsonl";
        if (! is_file($file)) {
            return [];
        }
        $values = [];
        foreach (new \SplFileObject($file) as $line) {
            if (trim((string) $line) === '') {
                continue;
            }
            $row = json_decode((string) $line, true, 512, JSON_THROW_ON_ERROR);
            if (isset($row[$column])) {
                $values[] = (string) $row[$column];
            }
        }

        return $values;
    }

    /**
     * The files the exported rows point to (pictures, media, return photos,
     * shipping labels), under files/<disk>/<path>.
     *
     * @param  list<string>  $tables
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function addFiles(ZipArchive $zip, array $tables): array
    {
        $files = [];
        $missing = [];
        foreach (StoreDataMap::FILES as $table => $spec) {
            if (! in_array($table, $tables, true) || $this->idsOf($table) === []) {
                continue;
            }
            [$diskColumn, $pathColumn] = $spec;
            $fixedDisk = $spec[2] ?? null;
            $setColumn = StoreDataMap::FILE_SETS[$table][1] ?? null;
            foreach (array_chunk($this->idsOf($table), self::CHUNK) as $ids) {
                foreach (DB::table($table)->whereIn('id', $ids)->get() as $row) {
                    $row = (array) $row;
                    $disk = $diskColumn !== null ? ($row[$diskColumn] ?? null) : $fixedDisk;
                    if ($disk === null) {
                        continue;
                    }
                    $this->addFile($zip, (string) $disk, $row[$pathColumn] ?? null, $files, $missing);
                    // Phase X7: the picture's smaller copies go with it.
                    $set = $setColumn === null ? [] : (json_decode((string) ($row[$setColumn] ?? ''), true) ?: []);
                    foreach (is_array($set) ? $set : [] as $path) {
                        $this->addFile($zip, (string) $disk, is_string($path) ? $path : null, $files, $missing);
                    }
                }
            }
        }

        return [$files, $missing];
    }

    /**
     * @param  array<string, string>  $files
     * @param  list<string>  $missing
     */
    private function addFile(ZipArchive $zip, string $disk, ?string $path, array &$files, array &$missing): void
    {
        if ($path === null || $path === '') {
            return;
        }
        $name = "files/{$disk}/{$path}";
        if (isset($files[$name])) {
            return;
        }
        if (! Storage::disk($disk)->exists($path)) {
            $missing[] = $name;

            return;
        }
        $contents = Storage::disk($disk)->get($path);
        $zip->addFromString($name, (string) $contents);
        $files[$name] = hash('sha256', (string) $contents);
    }

    /** @return list<int|string> the primary keys exported for a table so far */
    private function idsOf(string $table): array
    {
        return $this->exportedIds[$table] ?? [];
    }
}
