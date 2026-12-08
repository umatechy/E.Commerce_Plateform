<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Console;

use App\Domain\Standalone\Services\InstallationRegister;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.8 (Phase X6) — daily on the platform, after the health reports
 * of the morning have come in: a critical alert for each live installation
 * whose newest report is critical, or that expects reports and sent none for
 * two days (InstallationRegister::watch). The alert goes through the outbox
 * and CriticalAlertNotifier, like every other critical alert.
 */
final class WatchInstallationsCommand extends Command
{
    protected $signature = 'installations:watch';

    protected $description = 'Alert about stores\' own servers that report a critical problem or stopped reporting (platform)';

    public function handle(InstallationRegister $register): int
    {
        if (! Edition::isPlatform()) {
            $this->line('Only the platform watches installations.');

            return self::SUCCESS;
        }
        $this->info('Installation alerts raised: '.$register->watch());

        return self::SUCCESS;
    }
}
