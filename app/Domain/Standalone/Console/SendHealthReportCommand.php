<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Console;

use App\Domain\Standalone\Services\HealthReporter;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.7 (Phase X5b; decision D9) — daily on a store's own server: the
 * health report to Umar Techy, only when the owner agreed to it.
 * `--show` prints what would be sent and sends nothing.
 */
final class SendHealthReportCommand extends Command
{
    protected $signature = 'standalone:health-report {--show : Print the report; send nothing}';

    protected $description = 'Send the daily health report to Umar Techy, if the owner agreed (Standalone Edition)';

    public function handle(HealthReporter $reporter): int
    {
        if (! Edition::isSingleStore()) {
            $this->line('The platform receives health reports; it sends none.');

            return self::SUCCESS;
        }
        if ($this->option('show')) {
            $this->line((string) json_encode($reporter->build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $sent = $reporter->send();
        $this->line(ucfirst($sent['result']).': '.$sent['message']);

        return $sent['result'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
