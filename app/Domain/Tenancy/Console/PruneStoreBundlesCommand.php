<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Console;

use App\Domain\Tenancy\Models\StoreBundleExport;
use Illuminate\Console\Command;

/**
 * ADR-006 (Phase X2) — a store bundle holds a whole store; its file is kept
 * only StoreBundleExport::KEEP_DAYS, then removed. The record stays.
 */
final class PruneStoreBundlesCommand extends Command
{
    protected $signature = 'stores:prune-bundles';

    protected $description = 'Remove the files of store bundles past their keeping time';

    public function handle(): int
    {
        $removed = 0;
        StoreBundleExport::query()->whereNull('file_removed_at')->where('expires_at', '<=', now())->each(function (StoreBundleExport $export) use (&$removed) {
            if (is_file($export->path())) {
                @unlink($export->path());
            }
            $export->forceFill(['file_removed_at' => now()])->save();
            $removed++;
        });

        $this->info("{$removed} store bundle file(s) removed.");

        return self::SUCCESS;
    }
}
