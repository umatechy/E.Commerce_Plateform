<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Console;

use App\Domain\Tenancy\Bundles\StoreBundleException;
use App\Domain\Tenancy\Bundles\StoreBundleExporter;
use App\Domain\Tenancy\Bundles\StoreBundleReadiness;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Services\StoreLifecycleService;
use App\Domain\Tenancy\Support\Edition;
use App\Domain\Tenancy\Support\StoreBundleMap;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.4 (Phase X2) — on the platform: write a store's bundle for its
 * own server. The key is printed once; it is not stored anywhere.
 */
final class ExportStoreBundleCommand extends Command
{
    protected $signature = 'stores:export
        {store : The store ID or slug}
        {--mode=new : "new" (catalogue and settings) or "move" (a running store with its customers and orders)}
        {--out= : Folder for the bundle (default storage/app/private/bundles)}
        {--check : Only show whether the store is ready}
        {--force : Skip the readiness checks (not in production)}';

    protected $description = 'Export a store as an encrypted bundle for its own installation (Standalone Edition)';

    public function handle(StoreBundleExporter $exporter, StoreBundleReadiness $readiness, StoreLifecycleService $lifecycle): int
    {
        if (! Edition::isPlatform()) {
            $this->error('Stores are exported from the platform, not from a store’s own installation.');

            return self::FAILURE;
        }

        $argument = (string) $this->argument('store');
        $store = Store::query()->withoutGlobalScopes()->where(ctype_digit($argument) ? 'id' : 'slug', $argument)->first();
        if ($store === null) {
            $this->error("No store {$argument}.");

            return self::FAILURE;
        }

        $mode = (string) $this->option('mode');
        if (! in_array($mode, [StoreBundleMap::MODE_NEW, StoreBundleMap::MODE_MOVE], true)) {
            $this->error('--mode is "new" or "move".');

            return self::FAILURE;
        }

        $check = $readiness->check($store);
        $this->table(['', 'Ready to leave the platform', ''], array_map(fn (array $c) => [
            $c['done'] ? '✓' : ($c['required'] ? '✗' : '–'),
            $c['message'],
            $c['required'] ? 'required' : 'advised',
        ], $check['checks']));

        if ($this->option('check')) {
            return $check['ready'] ? self::SUCCESS : self::FAILURE;
        }

        $force = (bool) $this->option('force');
        if ($force && app()->isProduction()) {
            $this->error('--force is refused in production: finish the store first.');

            return self::FAILURE;
        }

        try {
            $result = $exporter->export($store, $mode, (string) ($this->option('out') ?: storage_path('app/private/bundles')), skipReadiness: $force);
        } catch (StoreBundleException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = array_sum(array_column($result['manifest']['tables'], 'rows'));
        $this->newLine();
        $this->info("Bundle written: {$result['path']}");
        $this->line("Store {$store->id} ({$store->name}), mode {$mode}: {$rows} rows, ".count($result['manifest']['files']).' files.');
        foreach ($result['manifest']['missing_files'] as $missing) {
            $this->warn("Missing on the platform, not in the bundle: {$missing}");
        }
        // ADR-006 D-open-1: the store now lives on its own server; its copy here is kept MOVED_RETENTION_DAYS.
        if ($mode === StoreBundleMap::MODE_MOVE && $lifecycle->keepAfterMove($store, null)) {
            $this->line("The platform keeps this store's copy until ".$store->refresh()->retention_ends_at?->toDateString().' ('.StoreLifecycleService::MOVED_RETENTION_DAYS.' days), then archives it.');
        }
        $this->newLine();
        $this->warn('Bundle key — shown this once, stored nowhere. Keep it apart from the file:');
        $this->line($result['key']);

        return self::SUCCESS;
    }
}
