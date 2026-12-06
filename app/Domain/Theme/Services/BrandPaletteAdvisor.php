<?php

declare(strict_types=1);

namespace App\Domain\Theme\Services;

use App\Domain\Theme\Support\Colour;
use App\Domain\Theme\Support\ThemeCatalog;

/**
 * Phase B59 — from the colours of a logo to a storefront: which theme suits
 * it, and every colour the storefront uses (buttons, their text and hover,
 * links, background, panels, text, borders), worked out so text can be read
 * (Module 17 §5: accessible derived variants, WCAG AA 4.5:1).
 *
 * Nothing here is saved: the owner picks a suggestion and it goes into the
 * draft, where they can change any colour before publishing.
 */
final class BrandPaletteAdvisor
{
    /** Status colours stay the accessible ones every theme uses: they mean the same in every shop. */
    private const STATUS = ['success' => '#15803D', 'warning' => '#B45309', 'error' => '#B91C1C'];

    private const WHITE = '#FFFFFF';

    public function __construct(private readonly ThemeEntitlements $entitlements) {}

    /**
     * @param list<array{hex: string, share: float, neutral: bool, name: string}> $colours from LogoColours, largest first
     * @return array{brand: string, monochrome: bool, palettes: list<array<string, mixed>>, themes: list<array<string, mixed>>, recommended_theme: string|null}
     */
    public function advise(array $colours): array
    {
        $chromatic = array_values(array_filter($colours, fn (array $c) => ! $c['neutral']));
        // The brand colour: the most visible colourful one (a big, vivid area wins over a thin line).
        usort($chromatic, fn (array $a, array $b) => ($b['share'] * (0.5 + Colour::chroma($b['hex']))) <=> ($a['share'] * (0.5 + Colour::chroma($a['hex']))));
        $monochrome = $chromatic === [];
        $neutrals = array_values(array_filter($colours, fn (array $c) => $c['neutral']));
        usort($neutrals, fn (array $a, array $b) => Colour::luminance($a['hex']) <=> Colour::luminance($b['hex']));

        $brand = $monochrome ? ($neutrals[0]['hex'] ?? '#111827') : $chromatic[0]['hex'];
        if ($monochrome && Colour::luminance($brand) > 0.5) {
            $brand = '#111827'; // a white logo (for dark backgrounds): buttons still need a colour
        }
        $second = null;
        foreach (array_slice($chromatic, 1) as $c) {
            if ($this->hueGap($c['hex'], $brand) >= 25 && $c['share'] >= 0.05) {
                $second = $c['hex'];
                break;
            }
        }
        $darkest = $this->darkest($colours);

        $traits = $this->traits($brand, $chromatic, $monochrome);

        return [
            'brand' => $brand,
            'monochrome' => $monochrome,
            'palettes' => [
                $this->palette('clean', 'Clean', 'White background with your colour on buttons and links. Works for almost every shop.', $brand, $second, 'white', $brand),
                $this->palette('soft', 'Soft', 'A light tint of your colour behind everything: warm and friendly.', $brand, $second, 'tint', $brand),
                $this->palette('deep', 'Deep', $darkest !== null && ! $monochrome ? 'The darkest colour of your logo on buttons, your bright colour on links and details: strong and premium.' : 'Your colour, made deeper on buttons, with lighter details: strong and premium.', $darkest !== null && ! $monochrome ? $darkest : Colour::withLightness($brand, min(Colour::hsl($brand)[2], 0.28)), $monochrome ? null : $brand, 'white', $brand),
            ],
            ...$this->themes($traits, $brand),
        ];
    }

    /**
     * @param 'white'|'tint' $ground
     *
     * @return array{key: string, name: string, description: string, tokens: array<string, string>, adjusted: bool, checks: list<array{label: string, ratio: float, pass: bool}>}
     */
    private function palette(string $key, string $name, string $description, string $main, ?string $second, string $ground, string $tint): array
    {
        // Backgrounds, panels, borders and text take the brand's hue, very light or very dark.
        [$h, $s] = Colour::hsl($tint);
        $tintS = min($s, 0.6);

        $background = $ground === 'white' ? self::WHITE : Colour::fromHsl($h, $tintS * 0.6, 0.982);
        $surface = Colour::fromHsl($h, $tintS * 0.55, $ground === 'white' ? 0.972 : 0.95);
        $border = Colour::fromHsl($h, $tintS * 0.35, $ground === 'white' ? 0.9 : 0.87);
        $text = Colour::untilContrast(Colour::fromHsl($h, min($s, 0.3), 0.12), $surface, 7.0);
        $muted = Colour::untilContrast(Colour::fromHsl($h, min($s, 0.14), 0.4), $surface);

        [$primary, $foreground, $adjusted] = $this->button($main, $text);
        $hover = $this->hover($primary, $foreground);
        // Links and details sit on the background and on panels.
        $accent = Colour::untilContrast(Colour::untilContrast($second ?? $main, $background), $surface);
        $secondary = Colour::untilContrast($second ?? Colour::fromHsl($h, $s * 0.35, 0.42), $background);
        $adjusted = $adjusted || strcasecmp($primary, $main) !== 0;

        $tokens = [
            'primary' => $primary, 'primary_foreground' => $foreground, 'primary_hover' => $hover,
            'secondary' => $secondary, 'accent' => $accent,
            'background' => $background, 'surface' => $surface, 'text' => $text, 'muted' => $muted, 'border' => $border,
            ...self::STATUS,
        ];

        $checks = [];
        foreach ([
            ['Button text on the button', $foreground, $primary],
            ['Button text when pointed at', $foreground, $hover],
            ['Text on the background', $text, $background],
            ['Text on panels', $text, $surface],
            ['Muted text on panels', $muted, $surface],
            ['Links on the background', $accent, $background],
        ] as [$label, $fg, $bg]) {
            $ratio = Colour::contrast($fg, $bg);
            $checks[] = ['label' => $label, 'ratio' => round($ratio, 2), 'pass' => $ratio >= Colour::AA];
        }

        return ['key' => $key, 'name' => $name, 'description' => $description, 'tokens' => $tokens, 'adjusted' => $adjusted, 'checks' => $checks];
    }

    /**
     * The button colour and its text. White text when it can be read; dark
     * text on a light brand colour (yellow, light green) when that reads
     * better; otherwise the colour is made a little darker for white text.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function button(string $colour, string $dark): array
    {
        $colour = strtoupper($colour);
        if (Colour::contrast($colour, self::WHITE) >= Colour::AA) {
            return [$colour, self::WHITE, false];
        }
        if (Colour::hsl($colour)[2] >= 0.5 && Colour::contrast($colour, $dark) >= Colour::AA) {
            return [$colour, $dark, false];
        }
        $darker = Colour::untilContrast($colour, self::WHITE);

        return [$darker, self::WHITE, true];
    }

    /** Pointed at, the button gets a little darker (or lighter, when that keeps its text readable). */
    private function hover(string $primary, string $foreground): string
    {
        [$h, $s, $l] = Colour::hsl($primary);
        foreach ([$l - 0.08, $l + 0.08, $l - 0.04, $l + 0.04] as $candidate) {
            if ($candidate < 0 || $candidate > 1) {
                continue;
            }
            $hex = Colour::fromHsl($h, $s, $candidate);
            if (Colour::contrast($foreground, $hex) >= Colour::AA && strcasecmp($hex, $primary) !== 0) {
                return $hex;
            }
        }

        return $primary;
    }

    /** @param list<array{hex: string, share: float, neutral: bool, name: string}> $colours */
    private function darkest(array $colours): ?string
    {
        $dark = array_values(array_filter($colours, fn (array $c) => Colour::luminance($c['hex']) < 0.08 && $c['share'] >= 0.05));
        usort($dark, fn (array $a, array $b) => Colour::luminance($a['hex']) <=> Colour::luminance($b['hex']));

        return $dark[0]['hex'] ?? null;
    }

    private function hueGap(string $a, string $b): float
    {
        $gap = abs(Colour::hsl($a)[0] - Colour::hsl($b)[0]);

        return min($gap, 360 - $gap);
    }

    /**
     * @param list<array{hex: string, share: float, neutral: bool, name: string}> $chromatic
     * @return array{monochrome: bool, vivid: bool, warm: bool, earthy: bool, cool: bool, multicolour: bool, muted: bool}
     */
    private function traits(string $brand, array $chromatic, bool $monochrome): array
    {
        [$h, $s, $l] = Colour::hsl($brand);
        $warm = ! $monochrome && ($h < 60 || $h >= 320);

        return [
            'monochrome' => $monochrome,
            'vivid' => ! $monochrome && $s >= 0.6 && $l >= 0.3 && $l <= 0.7,
            'warm' => $warm,
            'earthy' => ! $monochrome && $h >= 15 && $h < 60 && ($l < 0.4 || $s < 0.5),
            'cool' => ! $monochrome && $h >= 170 && $h < 300,
            'multicolour' => count(array_filter($chromatic, fn (array $c) => $c['share'] >= 0.08)) >= 3,
            'muted' => ! $monochrome && $s < 0.35,
        ];
    }

    /**
     * Each system theme scored against the logo, with the reason in plain
     * words. The recommendation is the best theme the package includes; a
     * better one outside the package is shown, marked with its tier.
     *
     * @param array<string, bool> $t
     * @return array{themes: list<array<string, mixed>>, recommended_theme: string|null}
     */
    private function themes(array $t, string $brand): array
    {
        $colour = Colour::name($brand);
        $rules = [
            'default' => [60 + ($t['cool'] || $t['muted'] ? 8 : 0), "A calm, familiar look that lets your {$colour} logo lead. A safe choice for any shop."],
            'minimal' => [40 + ($t['monochrome'] ? 50 : 0) + ($t['muted'] ? 20 : 0) - ($t['vivid'] ? 20 : 0), $t['monochrome'] ? 'Your logo is black and white: a quiet black-and-white theme with plenty of space makes it stand out.' : 'Quiet and spacious: your logo is the only strong colour on the page.'],
            'modern' => [45 + ($t['cool'] ? 30 : 0) + ($t['vivid'] ? 10 : 0) + ($t['multicolour'] ? 5 : 0) - ($t['earthy'] ? 15 : 0), "The {$colour} of your logo reads as fresh and confident; rounded cards and smooth motion match it."],
            'boutique' => [35 + ($t['earthy'] ? 45 : 0) + ($t['warm'] && $t['muted'] ? 15 : 0) - ($t['vivid'] ? 15 : 0) - ($t['cool'] ? 10 : 0), "The warm {$colour} of your logo suits an elegant, soft look with gold details. Good for fashion, fragrance and gifts."],
            'bold' => [35 + ($t['vivid'] && $t['warm'] ? 35 : 0) + ($t['multicolour'] ? 20 : 0) + ($t['vivid'] ? 10 : 0) - ($t['monochrome'] ? 25 : 0) - ($t['earthy'] ? 10 : 0), "The bright {$colour} of your logo has energy; strong colour and big type carry it. Good for sales, gadgets and young brands."],
        ];

        $themes = [];
        foreach (ThemeCatalog::keys() as $key) {
            if (! isset($rules[$key])) {
                continue;
            }
            $definition = ThemeCatalog::get($key);
            [$score, $reason] = $rules[$key];
            $themes[] = [
                'key' => $key,
                'name' => $definition['name'],
                'tier' => $definition['tier'],
                'included' => $this->entitlements->allows(ThemeCatalog::requiredFeature($key)),
                'score' => max(0, min(100, $score)),
                'reason' => $reason,
            ];
        }
        usort($themes, fn (array $a, array $b) => $b['score'] <=> $a['score']);
        $included = array_values(array_filter($themes, fn (array $theme) => $theme['included']));

        return ['themes' => $themes, 'recommended_theme' => $included[0]['key'] ?? null];
    }
}
