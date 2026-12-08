<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Console;

use App\Domain\Licensing\Services\InstalledLicence;
use App\Domain\Licensing\Services\LicensedEntitlements;
use App\Domain\Licensing\Support\Licence;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.5 (Phase X4) — on a store's own server: is the licence valid,
 * what does it give, and does this release and domain match it. Exit 0 when
 * valid, 1 otherwise (for the update task).
 */
final class LicenceStatusCommand extends Command
{
    protected $signature = 'licence:status
        {--json : As JSON, for scripts}
        {--for-update : For update.sh: also exit 1 when this release is newer than the updates of the licence}';

    protected $description = 'Show the licence of this store\'s own server (Standalone Edition)';

    public function handle(InstalledLicence $installed): int
    {
        $check = $installed->check();
        if ($check === null) {
            $this->line('This is the platform: it issues licences and needs none.');

            return self::SUCCESS;
        }
        $releaseRefused = $check->valid && $check->licence !== null && $this->option('for-update')
            && ! $check->licence->allowsRelease(is_string($release = config('edition.release')) ? $release : null);
        if ($this->option('json')) {
            $this->line((string) json_encode([...$check->toArray(), 'warnings' => $check->licence ? self::warnings($check->licence) : []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $check->valid && ! $releaseRefused ? self::SUCCESS : self::FAILURE;
        }
        if (! $check->valid) {
            $this->error($check->message);

            return self::FAILURE;
        }

        $licence = $check->licence;
        assert($licence instanceof Licence);
        $this->info('The licence is valid.');
        $this->table(['', ''], [
            ['Licence', $licence->licenceId],
            ['Customer', $licence->customer],
            ['Store', "{$licence->storeName} ({$licence->storeId})"],
            ['Package', $licence->package.(app(LicensedEntitlements::class)->knowsPackage($licence) ? '' : ' (not in this release: the store keeps the package it came with)')],
            ['Add-ons', $licence->addons === [] ? 'none' : implode(', ', array_map(fn (array $a) => $a['value'] === true ? $a['key'] : "{$a['key']}={$a['value']}", $licence->addons))],
            ['Domains', $licence->domains === [] ? 'none' : implode(', ', $licence->domains)],
            ['Updates', $licence->updatesUntil === null ? 'every release' : "releases up to {$licence->updatesUntil}"],
            ['Issued', $licence->issuedAt],
        ]);
        foreach (self::warnings($licence) as $warning) {
            $this->warn($warning);
        }
        if ($releaseRefused) {
            $this->error('Update stopped: the licence does not cover this release.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * What does not match, without making the licence invalid: the release
     * is past the licence's updates, or the shop's address is not one of its
     * domains.
     *
     * @return list<string>
     */
    public static function warnings(Licence $licence): array
    {
        $warnings = [];
        $release = config('edition.release');
        if (! $licence->allowsRelease(is_string($release) ? $release : null)) {
            $warnings[] = "This release ({$release}) is newer than the licence's updates (up to {$licence->updatesUntil}). Ask Umar Techy to extend it.";
        }
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if ($licence->domains !== [] && $host !== '' && ! in_array($host, $licence->domains, true)
            && ! in_array(preg_replace('/^www\./', '', $host), $licence->domains, true)
            && Edition::isSingleStore() && ! in_array($host, ['localhost', '127.0.0.1'], true)) {
            $warnings[] = "The shop's address ({$host}) is not one of the licence's domains (".implode(', ', $licence->domains).'). Ask Umar Techy to add it.';
        }

        return $warnings;
    }
}
