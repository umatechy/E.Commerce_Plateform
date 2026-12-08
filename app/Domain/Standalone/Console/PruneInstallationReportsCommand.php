<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Console;

use App\Domain\Standalone\Models\InstallationReport;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.7 (Phase X5b) — daily on the platform: health reports older than
 * InstallationReport::KEEP_DAYS are removed.
 */
final class PruneInstallationReportsCommand extends Command
{
    protected $signature = 'installations:prune-reports';

    protected $description = 'Remove old health reports of stores\' own servers (platform)';

    public function handle(): int
    {
        $removed = InstallationReport::query()->where('received_at', '<', now()->subDays(InstallationReport::KEEP_DAYS))->delete();
        $this->info("Removed {$removed} old report(s).");

        return self::SUCCESS;
    }
}
