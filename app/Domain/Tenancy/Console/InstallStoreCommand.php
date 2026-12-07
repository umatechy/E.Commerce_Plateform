<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Console;

use App\Domain\Domains\Models\DomainStatus;
use App\Domain\Domains\Models\DomainType;
use App\Domain\Infrastructure\Services\HostingPreflight;
use App\Domain\Tenancy\Bundles\StoreBundleException;
use App\Domain\Tenancy\Bundles\StoreBundleImporter;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-006 §3.6 (Phase X3) — the first install of a store's own server, in
 * one command, on an empty database:
 *
 *   1. the edition and the key are set (PLATFORM_MODE=single, the store's ID, APP_KEY);
 *   2. the database is reached and holds no store yet;
 *   3. migrations and the release's reference data (permissions, packages, themes, help);
 *   4. the hosting check (`hosting:preflight`): nothing required may be missing;
 *   5. the store bundle is imported (its key from --key, STORE_BUNDLE_KEY, or asked for, hidden);
 *   6. the addresses of the shop and the admin, and what is left to do by hand.
 *
 * It stops at the first problem and says what to fix. Run it again after
 * fixing: steps 1–4 are safe to repeat, and the import refuses a database
 * that already holds a store.
 */
final class InstallStoreCommand extends Command
{
    protected $signature = 'store:install
        {bundle : Path to the store bundle (.utbundle)}
        {--key= : The bundle key (else STORE_BUNDLE_KEY, else asked for without echo)}
        {--skip-preflight : Leave out the hosting check (only for a test machine)}';

    protected $description = 'Install a store on its own server from its bundle (Standalone Edition, first install)';

    public function handle(HostingPreflight $preflight, StoreBundleImporter $importer): int
    {
        $bundle = (string) $this->argument('bundle');

        $this->step(1, 'Edition and key');
        if (! Edition::isSingleStore()) {
            return $this->stop('This is not a store’s own installation. In .env set PLATFORM_MODE=single and PLATFORM_STORE_ID=<the store’s ID>.');
        }
        if ((string) config('app.key') === '') {
            return $this->stop('APP_KEY is empty. Run: php artisan key:generate --force');
        }
        if (! is_file($bundle)) {
            return $this->stop("No bundle at {$bundle}.");
        }
        $this->line('  Store '.Edition::storeId().', '.config('app.url'));

        $this->step(2, 'Database');
        try {
            DB::connection()->getPdo();
        } catch (\Throwable) {
            return $this->stop('The database could not be reached. Check DB_HOST, DB_DATABASE, DB_USERNAME and DB_PASSWORD in .env.');
        }
        if (Schema::hasTable('stores') && DB::table('stores')->exists()) {
            return $this->stop('This database already holds a store: it is installed. Use the update script for a new release.');
        }

        $this->step(3, 'Tables and reference data');
        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            return $this->stop('The migrations did not finish. Fix the error above and run this again.');
        }
        if ($this->call('db:seed', ['--force' => true]) !== self::SUCCESS) {
            return $this->stop('The reference data could not be loaded. Fix the error above and run this again.');
        }

        $this->step(4, 'Hosting check');
        if ($this->option('skip-preflight')) {
            $this->warn('  Left out (--skip-preflight). Run php artisan hosting:preflight before the store goes live.');
        } else {
            $failed = 0;
            foreach ($preflight->run() as $row) {
                $mark = $row['passed'] ? 'PASS' : ($row['required'] ? 'FAIL' : 'WARN');
                $this->line("  {$mark}  {$row['name']}: {$row['detail']}");
                $failed += ! $row['passed'] && $row['required'] ? 1 : 0;
            }
            if ($failed > 0) {
                return $this->stop("{$failed} required check(s) failed. Fix them, then run this again.");
            }
        }

        $this->step(5, 'Store');
        $key = (string) ($this->option('key') ?: getenv('STORE_BUNDLE_KEY') ?: $this->secret('Bundle key'));
        try {
            $result = $importer->import($bundle, $key);
        } catch (StoreBundleException $e) {
            return $this->stop($e->getMessage());
        }
        $this->line("  {$result['store']['name']}: {$result['rows']} rows and {$result['files']} files ({$result['mode']}).");
        foreach ($result['warnings'] as $warning) {
            $this->warn("  {$warning}");
        }

        $this->step(6, 'Ready');
        $admin = rtrim((string) config('app.url'), '/');
        $this->line('  Shop:  '.$this->shopAddress((int) $result['store']['id'], $admin));
        $this->line("  Admin: {$admin}/login");
        $this->newLine();
        $this->line('  Still to do by hand:');
        $this->line('  - DNS at the registrar: the shop domain and the admin address point to this server; a certificate for both.');
        // Installed by install.sh: ~/shop/releases/<release>, with ~/shop/current pointing at the live one.
        $shop = basename(dirname(base_path())) === 'releases' ? dirname(base_path(), 2) : null;
        $this->line('  - One cron entry, every minute: '.($shop !== null ? "sh {$shop}/current/deploy/hostinger/cron.sh" : 'php '.base_path('artisan').' schedule:run'));
        $this->line('  - The team signs in with their own email and password, and sets up two-step sign-in again.');
        $this->info('Installed.');

        return self::SUCCESS;
    }

    private function shopAddress(int $storeId, string $admin): string
    {
        $domain = DB::table('domains')->where('store_id', $storeId)->where('domain_type', DomainType::CustomDomain->value)
            ->where('status', DomainStatus::Active->value)->orderByDesc('is_primary')->orderBy('id')->value('hostname');
        if ($domain !== null) {
            return "https://{$domain}";
        }
        $slug = DB::table('stores')->where('id', $storeId)->value('slug');

        return "{$admin}/shop/{$slug} (no domain of its own yet: add it under Domains)";
    }

    private function step(int $number, string $title): void
    {
        $this->newLine();
        $this->info("[{$number}/6] {$title}");
    }

    private function stop(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
