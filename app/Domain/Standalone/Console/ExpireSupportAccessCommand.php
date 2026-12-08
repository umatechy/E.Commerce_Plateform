<?php

declare(strict_types=1);

namespace App\Domain\Standalone\Console;

use App\Domain\Standalone\Services\SupportAccess;
use App\Domain\Tenancy\Support\Edition;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.7 (Phase X5b; decision D3) — every few minutes on a store's own
 * server: support access whose time is up ends (the team's account is
 * suspended and signed out).
 */
final class ExpireSupportAccessCommand extends Command
{
    protected $signature = 'support-access:expire';

    protected $description = 'End Umar Techy support access whose time is up (Standalone Edition)';

    public function handle(SupportAccess $support): int
    {
        if (! Edition::isSingleStore()) {
            return self::SUCCESS;
        }
        $ended = $support->expire();
        if ($ended > 0) {
            $this->info("Support access ended: {$ended}.");
        }

        return self::SUCCESS;
    }
}
