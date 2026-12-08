<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Services;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Support\ImageOptimizer;
use App\Support\ImageReencoder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase B24 — the only writer of product images.
 *
 * Every upload is decoded and re-encoded before it is stored (see
 * App\Support\ImageReencoder): no metadata, and only real images.
 *
 * ADR-006 §3.9 (Phase X7, D11): it is then made light (App\Support\ImageOptimizer):
 * - no larger than storefront.images.stored_max_dimension;
 * - WebP where the server can write it;
 * - smaller copies for phones, listed in `sizes`.
 */
final class ProductImageService
{
    public function add(Product $product, UploadedFile $file, ?string $alt, ?int $variantId): ProductImage
    {
        if ($product->images()->count() >= (int) config('storefront.images.max_per_product')) {
            throw ValidationException::withMessages(['image' => 'This product already has the maximum number of images.']);
        }

        [$bytes, $extension] = $this->reencode($file);
        $optimized = app(ImageOptimizer::class)->optimize($bytes, $extension);

        $disk = (string) config('storefront.images.disk');
        $base = sprintf('stores/%s/products/%s/%s', $product->store->public_id, $product->public_id, Str::lower((string) Str::ulid()));
        [$path, $sizes] = $this->write($disk, $base, $optimized);
        $width = $optimized['width'];
        $height = $optimized['height'];
        $bytes = $optimized['bytes'];

        try {
            return DB::transaction(fn () => ProductImage::query()->create([
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'product_variant_id' => $variantId,
                'disk' => $disk,
                'path' => $path,
                'alt' => $alt,
                'position' => (int) $product->images()->max('position') + 1,
                'width' => $width,
                'height' => $height,
                'size_bytes' => strlen($bytes),
                'sizes' => $sizes,
            ]));
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete([$path, ...array_values($sizes)]); // never leave an orphaned file behind

            throw $e;
        }
    }

    public function remove(ProductImage $image): void
    {
        $image->delete();
        Storage::disk($image->disk)->delete($image->files());
    }

    /**
     * Phase X7: makes a picture stored before X7 light, as an upload is now.
     * The new files are written first; the row then points to them; the old
     * file goes last, so a shopper never meets a missing picture.
     *
     * @return bool false when it was already done or its file is missing
     */
    public function optimize(ProductImage $image): bool
    {
        $disk = Storage::disk($image->disk);
        if ($image->sizes !== null || ! $disk->exists($image->path)) {
            return false;
        }
        $extension = strtolower(pathinfo($image->path, PATHINFO_EXTENSION));
        $optimized = app(ImageOptimizer::class)->optimize((string) $disk->get($image->path), $extension === 'jpeg' ? 'jpg' : $extension);
        $base = (string) preg_replace('/\.[a-z0-9]+$/i', '', $image->path);
        // A new name when the format stays the same, so the old file is never overwritten in place.
        $base = $optimized['extension'] === $extension ? $base.'-o' : $base;
        $old = $image->files();
        [$path, $sizes] = $this->write($image->disk, $base, $optimized);

        try {
            $image->forceFill(['path' => $path, 'width' => $optimized['width'], 'height' => $optimized['height'], 'size_bytes' => strlen($optimized['bytes']), 'sizes' => $sizes])->save();
        } catch (\Throwable $e) {
            $disk->delete([$path, ...array_values($sizes)]);

            throw $e;
        }
        $disk->delete(array_values(array_diff($old, $image->files())));

        return true;
    }

    /**
     * @param  array{bytes: string, extension: string, width: int, height: int, sizes: array<int, string>}  $optimized
     * @return array{0: string, 1: array<int, string>} the picture's path, and width => path of its smaller copies
     */
    private function write(string $disk, string $base, array $optimized): array
    {
        $path = "{$base}.{$optimized['extension']}";
        $written = [];
        try {
            Storage::disk($disk)->put($path, $optimized['bytes'], ['visibility' => 'public']);
            $written[] = $path;
            $sizes = [];
            foreach ($optimized['sizes'] as $width => $bytes) {
                $sizes[$width] = $written[] = "{$base}-{$width}w.{$optimized['extension']}";
                Storage::disk($disk)->put($sizes[$width], $bytes, ['visibility' => 'public']);
            }
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($written);

            throw $e;
        }

        return [$path, $sizes];
    }

    /** @param list<string> $orderedPublicIds every image of the product, in the new order */
    public function reorder(Product $product, array $orderedPublicIds): void
    {
        $images = $product->images()->get()->keyBy('public_id');

        if (count($orderedPublicIds) !== $images->count() || array_diff($orderedPublicIds, $images->keys()->all()) !== []) {
            throw ValidationException::withMessages(['images' => 'List every image of this product exactly once.']);
        }

        DB::transaction(function () use ($images, $orderedPublicIds) {
            foreach ($orderedPublicIds as $position => $publicId) {
                $images[$publicId]->update(['position' => $position + 1]);
            }
        });
    }

    /** @return array{0: string, 1: string, 2: int, 3: int} bytes, extension, width, height */
    private function reencode(UploadedFile $file): array
    {
        return app(ImageReencoder::class)->reencode($file, (int) config('storefront.images.min_dimension'), (int) config('storefront.images.max_dimension'));
    }
}
