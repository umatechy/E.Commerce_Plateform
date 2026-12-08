<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Console;

use App\Domain\Licensing\Services\LicenceIssuer;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.5 (Phase X4) — on the platform: issue a store's licence and write
 * the file, for the team's VS Code tasks. Super Admin → the store → "Its own
 * server" does the same on screen.
 *
 *   php artisan licence:issue 12 --customer="Ali Traders" --package=business \
 *       --addon=custom_domain --addon=products_limit=5000 --domain=alitraders.pk --out=licence.json
 */
final class LicenceIssueCommand extends Command
{
    protected $signature = 'licence:issue
        {store : The store\'s ID}
        {--customer= : The customer\'s business name (default: the store\'s name)}
        {--package= : The package code (default: the store\'s current package)}
        {--addon=* : An add-on: a feature key, or key=number, or key=unlimited}
        {--domain=* : A domain of the store (default: the store\'s own domains)}
        {--updates-until= : A release line such as 1.2 (default: every release)}
        {--out= : Where to write the licence file (default: storage/app/private/licences/)}';

    protected $description = 'Issue a signed licence for a store\'s own installation (platform)';

    public function handle(LicenceIssuer $issuer): int
    {
        if (Edition::isSingleStore()) {
            $this->error('Licences are issued on the Umar Techy platform, not on a store\'s own server.');

            return self::FAILURE;
        }
        $store = Store::query()->withoutGlobalScopes()->find((int) $this->argument('store'));
        if ($store === null) {
            $this->error('There is no store '.$this->argument('store').'.');

            return self::FAILURE;
        }

        $package = (string) ($this->option('package') ?: $store->currentSubscription()->withoutTenantScope()->with('package')->first()?->package?->code);
        $addons = array_map(function (string $addon): array {
            [$key, $value] = array_pad(explode('=', $addon, 2), 2, null);

            return ['key' => trim($key), 'value' => $value === null ? true : trim($value)];
        }, (array) $this->option('addon'));
        $domains = (array) $this->option('domain') ?: $issuer->storeDomains($store);

        try {
            $record = $issuer->issue($store, (string) ($this->option('customer') ?: $store->name), $package, $addons, $domains, $this->option('updates-until') ?: null, null);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $out = (string) ($this->option('out') ?: storage_path('app/private/licences/'.$record->fileName()));
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0750, true);
        }
        file_put_contents($out, $record->document);

        $this->info("Licence {$record->public_id} issued for store {$store->id} ({$store->name}).");
        $this->line('  Package: '.$record->package.($record->addons === [] ? '' : ' + '.implode(', ', array_map(fn (array $a) => $a['value'] === true ? $a['key'] : "{$a['key']}={$a['value']}", $record->addons))));
        $this->line('  Domains: '.($record->domains === [] ? '(none)' : implode(', ', $record->domains)));
        $this->line("  File:    {$out}");
        $this->line('On the store\'s server: php artisan licence:install <file>');

        return self::SUCCESS;
    }
}
