<?php

declare(strict_types=1);

namespace App\Support;

/**
 * ADR-006 §3.9 (Phase X7, decision D11) — a picture made light for shoppers.
 *
 * Takes the plain image bytes ImageReencoder produced (already checked to be
 * a real image, with no metadata) and returns:
 * - the picture itself, no larger than `stored_max_dimension` on its longest
 *   side;
 * - smaller copies at each configured width below that, for `srcset`, so a
 *   phone downloads a picture its screen can show rather than the full one.
 *
 * All of them are WebP when GD on this server can write WebP (it keeps
 * transparency). Otherwise they keep the uploaded format. A picture is never
 * made larger than it was.
 */
final class ImageOptimizer
{
    /**
     * @return array{bytes: string, extension: string, width: int, height: int, sizes: array<int, string>} sizes: width => bytes
     */
    public function optimize(string $bytes, string $extension): array
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new \InvalidArgumentException('The image could not be read.');
        }

        try {
            // A palette picture (a small PNG, a GIF-like PNG) cannot be written as WebP.
            if (! imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            $format = $this->webp() ? 'webp' : $extension;
            $main = $this->fit($image, (int) config('storefront.images.stored_max_dimension', 2048));
            $width = imagesx($main);
            $height = imagesy($main);
            $sizes = [];
            foreach ($this->widths() as $target) {
                if ($target >= $width) {
                    continue;
                }
                $copy = $this->scaled($main, $target, max(1, (int) round($height * $target / $width)));
                $sizes[$target] = $this->encode($copy, $format);
                imagedestroy($copy);
            }

            $encoded = $this->encode($main, $format);
            if ($main !== $image) {
                imagedestroy($main);
            }

            return ['bytes' => $encoded, 'extension' => $format, 'width' => $width, 'height' => $height, 'sizes' => $sizes];
        } finally {
            imagedestroy($image);
        }
    }

    public function webp(): bool
    {
        return (bool) config('storefront.images.webp', true) && function_exists('imagewebp') && (gd_info()['WebP Support'] ?? false) === true;
    }

    /** @return list<int> */
    private function widths(): array
    {
        $widths = array_values(array_unique(array_map('intval', (array) config('storefront.images.widths', []))));
        sort($widths);

        return array_values(array_filter($widths, fn (int $w) => $w >= 64));
    }

    /** The image itself when it fits, otherwise a copy scaled down to fit. */
    private function fit(\GdImage $image, int $max): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($max <= 0 || ($width <= $max && $height <= $max)) {
            return $image;
        }
        $ratio = min($max / $width, $max / $height);

        return $this->scaled($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
    }

    private function scaled(\GdImage $image, int $width, int $height): \GdImage
    {
        $copy = imagecreatetruecolor($width, $height);
        if ($copy === false) {
            throw new \RuntimeException('Not enough memory to resize the image.');
        }
        // Keep transparency (PNG and WebP).
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagefill($copy, 0, 0, (int) imagecolorallocatealpha($copy, 0, 0, 0, 127));
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $copy;
    }

    private function encode(\GdImage $image, string $format): string
    {
        $quality = (int) config('storefront.images.quality', 82);
        ob_start();
        match ($format) {
            'webp' => imagewebp($image, null, $quality),
            'png' => (function () use ($image) {
                imagesavealpha($image, true);
                imagepng($image, null, 6);
            })(),
            default => imagejpeg($image, null, $quality),
        };

        return (string) ob_get_clean();
    }
}
