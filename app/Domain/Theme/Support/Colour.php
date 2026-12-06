<?php

declare(strict_types=1);

namespace App\Domain\Theme\Support;

/**
 * Colour arithmetic for the theme (Module 17 §5: "the system should generate
 * accessible derived variants" and check contrast). Colours are six-digit
 * hex strings (#RRGGBB) at the edges and [r, g, b] (0–255) inside.
 *
 * Contrast follows WCAG 2.x (relative luminance); "how different two colours
 * look" uses CIELAB distance (ΔE 1976), which is close enough to the eye for
 * grouping the colours of a logo.
 */
final class Colour
{
    /** WCAG AA for normal text. */
    public const AA = 4.5;

    /** @return array{0: int, 1: int, 2: int} */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    /** @param array{0: int|float, 1: int|float, 2: int|float} $rgb */
    public static function hex(array $rgb): string
    {
        return sprintf('#%02X%02X%02X', ...array_map(fn ($c) => max(0, min(255, (int) round($c))), $rgb));
    }

    public static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public static function contrast(string $a, string $b): float
    {
        [$la, $lb] = [self::luminance($a), self::luminance($b)];

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** @return array{0: float, 1: float, 2: float} hue 0–360, saturation and lightness 0–1 */
    public static function hsl(string $hex): array
    {
        [$r, $g, $b] = array_map(fn (int $c) => $c / 255, self::rgb($hex));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $d = $max - $min;
        if ($d < 1e-9) {
            return [0.0, 0.0, $l];
        }
        $s = $d / (1 - abs(2 * $l - 1));
        $h = match (true) {
            $max === $r => fmod(($g - $b) / $d + 6, 6),
            $max === $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        };

        return [$h * 60, min(1.0, $s), $l];
    }

    public static function fromHsl(float $h, float $s, float $l): string
    {
        $h = fmod(fmod($h, 360) + 360, 360);
        $s = max(0.0, min(1.0, $s));
        $l = max(0.0, min(1.0, $l));
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (true) {
            $h < 60 => [$c, $x, 0],
            $h < 120 => [$x, $c, 0],
            $h < 180 => [0, $c, $x],
            $h < 240 => [0, $x, $c],
            $h < 300 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return self::hex([($r + $m) * 255, ($g + $m) * 255, ($b + $m) * 255]);
    }

    /** How colourful a colour is, 0 (grey) to 1, independent of lightness. */
    public static function chroma(string $hex): float
    {
        $rgb = self::rgb($hex);

        return (max($rgb) - min($rgb)) / 255;
    }

    /** Black, white or grey to the eye. */
    public static function isNeutral(string $hex): bool
    {
        return self::chroma($hex) < 0.12;
    }

    /** @return array{0: float, 1: float, 2: float} CIELAB (D65) */
    public static function lab(string $hex): array
    {
        [$r, $g, $b] = array_map(function (int $c): float {
            $c /= 255;

            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));
        $x = ($r * 0.4124 + $g * 0.3576 + $b * 0.1805) / 0.95047;
        $y = $r * 0.2126 + $g * 0.7152 + $b * 0.0722;
        $z = ($r * 0.0193 + $g * 0.1192 + $b * 0.9505) / 1.08883;
        $f = fn (float $t): float => $t > 0.008856 ? $t ** (1 / 3) : 7.787 * $t + 16 / 116;

        return [116 * $f($y) - 16, 500 * ($f($x) - $f($y)), 200 * ($f($y) - $f($z))];
    }

    public static function distance(string $a, string $b): float
    {
        [$l1, $a1, $b1] = self::lab($a);
        [$l2, $a2, $b2] = self::lab($b);

        return sqrt(($l1 - $l2) ** 2 + ($a1 - $a2) ** 2 + ($b1 - $b2) ** 2);
    }

    public static function withLightness(string $hex, float $lightness): string
    {
        [$h, $s] = self::hsl($hex);

        return self::fromHsl($h, $s, $lightness);
    }

    /**
     * The same hue made darker (or lighter, when $against is dark) step by
     * step until it reaches $ratio against $against; the colour itself when
     * it already does.
     */
    public static function untilContrast(string $hex, string $against, float $ratio = self::AA): string
    {
        if (self::contrast($hex, $against) >= $ratio) {
            return strtoupper($hex);
        }
        [$h, $s, $l] = self::hsl($hex);
        $step = self::luminance($against) > 0.18 ? -0.01 : 0.01;
        for ($i = 0; $i < 100; $i++) {
            $l += $step;
            $candidate = self::fromHsl($h, $s, $l);
            if (self::contrast($candidate, $against) >= $ratio || $l <= 0 || $l >= 1) {
                return $candidate;
            }
        }

        return self::fromHsl($h, $s, $l);
    }

    /**
     * A plain name for a colour, for the reasons the advisor gives
     * ("the warm orange of your logo").
     */
    public static function name(string $hex): string
    {
        [$h, $s, $l] = self::hsl($hex);
        if (self::isNeutral($hex)) {
            return match (true) {
                $l < 0.2 => 'black',
                $l > 0.9 => 'white',
                default => 'grey',
            };
        }
        if ($h >= 15 && $h < 50 && ($l < 0.35 || $s < 0.45)) {
            return 'brown';
        }

        $name = match (true) {
            $h < 15 || $h >= 345 => 'red',
            $h < 40 => 'orange',
            $h < 50 => $l < 0.45 ? 'gold' : 'amber',
            $h < 70 => 'yellow',
            $h < 160 => 'green',
            $h < 195 => 'teal',
            $h < 235 => 'blue',
            $h < 260 => 'indigo',
            $h < 300 => 'purple',
            default => 'pink',
        };
        if ($l < 0.25) {
            return in_array($name, ['blue', 'indigo'], true) ? 'navy' : ($name === 'red' ? 'maroon' : "dark {$name}");
        }

        return $name;
    }
}
