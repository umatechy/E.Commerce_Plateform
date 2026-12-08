<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Console;

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Services\ProductImageService;
use Illuminate\Console\Command;

/**
 * ADR-006 §3.9 (Phase X7, decision D11) — makes the pictures stored before
 * X7 as light as a new upload: no larger than the stored size, WebP where
 * the server can write it, and smaller copies for phones.
 *
 * Safe to run again and to stop: a picture that is done is skipped, and its
 * old file is removed only after the new ones are in place. Run once after
 * the X7 update, on the platform and on each store's own server: install.sh
 * runs it on a first install; after an update the team runs the task
 * "Optimize product pictures" once the update is checked, because the old
 * files go and a rollback with the database could no longer show them.
 * `--limit` caps one run, for a slow server.
 */
final class OptimizeProductImagesCommand extends Command
{
    protected $signature = 'images:optimize {--store= : Only this store id} {--limit=0 : At most this many pictures (0: all)}';

    protected $description = 'Store product pictures at a light size, as WebP, with smaller copies for phones';

    public function handle(ProductImageService $images): int
    {
        $limit = max(0, (int) $this->option('limit'));
        $done = 0;
        $skipped = 0;
        $failed = 0;

        $query = ProductImage::query()->withoutTenantScope()->whereNull('sizes')->orderBy('id')
            ->when($this->option('store') !== null, fn ($q) => $q->where('store_id', (int) $this->option('store')));

        foreach ($query->lazyById(100) as $image) {
            if ($limit > 0 && $done + $skipped + $failed >= $limit) {
                break;
            }
            try {
                $images->optimize($image) ? $done++ : $skipped++;
            } catch (\Throwable $e) {
                $failed++;
                $this->warn("Picture {$image->public_id} (store {$image->store_id}): {$e->getMessage()}");
            }
        }

        $this->info("Pictures made light: {$done}. Skipped (file missing): {$skipped}. Failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
