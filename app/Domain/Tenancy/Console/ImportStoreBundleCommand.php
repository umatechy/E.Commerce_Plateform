<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Console;

use App\Domain\Tenancy\Bundles\StoreBundleException;
use App\Domain\Tenancy\Bundles\StoreBundleImporter;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.4 (Phase X2) — on a store's own installation
 * (PLATFORM_MODE=single, migrated and seeded, empty): load its bundle.
 * The key is asked for without echo unless given with --key.
 */
final class ImportStoreBundleCommand extends Command
{
    protected $signature = 'stores:import
        {bundle : Path to the .utbundle file}
        {--key= : The bundle key (asked for, hidden, when left out)}';

    protected $description = 'Import a store bundle into this store’s own installation (Standalone Edition)';

    public function handle(StoreBundleImporter $importer): int
    {
        $path = (string) $this->argument('bundle');
        if (! is_file($path)) {
            $this->error("No file at {$path}.");

            return self::FAILURE;
        }

        $key = (string) ($this->option('key') ?: $this->secret('Bundle key'));

        try {
            $result = $importer->import($path, $key);
        } catch (StoreBundleException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Store {$result['store']['id']} ({$result['store']['name']}) imported, mode {$result['mode']}: {$result['rows']} rows, {$result['files']} files.");
        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }
        $this->line('The team signs in with their own email and password, and sets up two-step sign-in again (it does not move between servers).');

        return self::SUCCESS;
    }
}
