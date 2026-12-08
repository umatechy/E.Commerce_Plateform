<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Models;

use App\Domain\Tenancy\Support\BelongsToTenant;
use App\Support\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A product image (Phase B24). Only ProductImageService writes these,
 * after re-encoding the upload.
 *
 * @property int $id
 * @property string $public_id
 * @property int $store_id
 * @property int $product_id
 * @property ?int $product_variant_id
 * @property string $disk
 * @property string $path
 * @property ?string $alt
 * @property int $position
 * @property int $width
 * @property int $height
 * @property int $size_bytes
 * @property ?array<int, string> $sizes width => path of a smaller copy (Phase X7); null before it was optimized
 */
final class ProductImage extends Model
{
    use BelongsToTenant, HasPublicId;

    protected $table = 'product_images';

    protected $fillable = ['store_id', 'product_id', 'product_variant_id', 'disk', 'path', 'alt', 'position', 'width', 'height', 'size_bytes', 'sizes'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'width' => 'integer', 'height' => 'integer', 'size_bytes' => 'integer', 'sizes' => 'array'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function url(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }

    /**
     * Phase X7: the picture and its smaller copies for `<img srcset>`
     * ("…-320w.webp 320w, …, picture.webp 1600w"); null before it was optimized.
     */
    public function srcset(): ?string
    {
        if ($this->sizes === null || $this->sizes === []) {
            return null;
        }
        $storage = Storage::disk($this->disk);
        $entries = [];
        foreach ($this->sizes as $width => $path) {
            $entries[(int) $width] = $storage->url($path).' '.(int) $width.'w';
        }
        $entries[$this->width] = $this->url().' '.$this->width.'w';
        ksort($entries);

        return implode(', ', $entries);
    }

    /**
     * Phase X7: the smallest copy at least `$width` pixels wide (a cart line,
     * a thumbnail), or the picture itself.
     */
    public function urlFor(int $width): string
    {
        $sizes = $this->sizes ?? [];
        ksort($sizes, SORT_NUMERIC);
        foreach ($sizes as $w => $path) {
            if ((int) $w >= $width) {
                return Storage::disk($this->disk)->url($path);
            }
        }

        return $this->url();
    }

    /** @return list<string> every file of this picture */
    public function files(): array
    {
        return [$this->path, ...array_values($this->sizes ?? [])];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
