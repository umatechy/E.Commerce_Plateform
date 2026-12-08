<?php

declare(strict_types=1);

namespace App\Domain\Licensing\Console;

use App\Domain\Licensing\Services\InstalledLicence;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.5 (Phase X4) — on a store's own server: check a licence file and
 * put it in place. An invalid file is refused and the licence there stays.
 */
final class LicenceInstallCommand extends Command
{
    protected $signature = 'licence:install {file : The licence file from Umar Techy}';

    protected $description = 'Install the licence of this store\'s own server (Standalone Edition)';

    public function handle(InstalledLicence $installed): int
    {
        if (! Edition::isSingleStore()) {
            $this->error('A licence is installed on a store\'s own server (PLATFORM_MODE=single), not on the platform.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (! is_file($file) || filesize($file) > 64 * 1024) {
            $this->error("No licence file at {$file}.");

            return self::FAILURE;
        }

        $check = $installed->install((string) file_get_contents($file));
        if (! $check->valid || $check->licence === null) {
            $this->error('Not installed: '.$check->message);

            return self::FAILURE;
        }

        $licence = $check->licence;
        $this->info("Licence {$licence->licenceId} installed: {$licence->customer}, package {$licence->package}.");
        foreach (LicenceStatusCommand::warnings($licence) as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }
}
