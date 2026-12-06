<?php

declare(strict_types=1);

namespace App\Domain\Theme\Services;

use App\Domain\Theme\Support\Colour;
use Illuminate\Validation\ValidationException;

/**
 * The colours of a logo (Phase B59, Module 17 §5–6). The image is shrunk to
 * at most 96 pixels a side, see-through pixels are skipped, a plain white,
 * black or grey background (most of the edge) is set aside, and the rest is
 * grouped into the few colours the eye sees, largest first.
 *
 * Only images the store uploaded are read (the controller checks that), so
 * nothing is fetched from another address.
 */
final class LogoColours
{
    private const SIDE = 96;

    /** Two pixels this close (ΔE) are one colour. */
    private const SAME = 14.0;

    /** A colour must cover this much of the logo to count. */
    private const MIN_SHARE = 0.03;

    private const MAX_COLOURS = 6;

    /**
     * @return array{colours: list<array{hex: string, share: float, neutral: bool, name: string}>, background: string|null}
     *
     * @throws ValidationException when the bytes are not an image with visible pixels
     */
    public function extract(string $bytes): array
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['logo_url' => 'The logo could not be read as an image.']);
        }
        imagepalettetotruecolor($image);
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::SIDE / max($width, $height));
        if ($scale < 1) {
            $small = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_NEAREST_NEIGHBOUR); // real pixels only: no blended edge colours
            if ($small !== false) {
                $image = $small;
                $width = imagesx($image);
                $height = imagesy($image);
            }
        }

        /** @var array<string, int> $counts hex => pixels */
        $counts = [];
        /** @var array<string, int> $edge hex => pixels on the border */
        $edge = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $c = imagecolorat($image, $x, $y);
                if ((($c >> 24) & 0x7F) > 64) {
                    continue; // half or more see-through
                }
                // 5 bits a channel: close shades share one bucket, the midpoint of it.
                $hex = Colour::hex([(($c >> 16) & 0xF8) | 4, (($c >> 8) & 0xF8) | 4, ($c & 0xF8) | 4]);
                $counts[$hex] = ($counts[$hex] ?? 0) + 1;
                if ($x === 0 || $y === 0 || $x === $width - 1 || $y === $height - 1) {
                    $edge[$hex] = ($edge[$hex] ?? 0) + 1;
                }
            }
        }
        if ($counts === []) {
            throw ValidationException::withMessages(['logo_url' => 'The logo has no visible colours.']);
        }

        $clusters = $this->group($counts);
        $background = $this->background($this->group($edge));
        if ($background !== null) {
            $clusters = array_values(array_filter($clusters, fn (array $c) => Colour::distance($c['hex'], $background) >= self::SAME));
        }
        if ($clusters === []) {
            // The logo is all background (a plain square): its colour is the logo's.
            $clusters = [['hex' => (string) $background, 'count' => 1]];
            $background = null;
        }

        $total = array_sum(array_column($clusters, 'count'));
        $colours = [];
        foreach ($clusters as $cluster) {
            $share = $cluster['count'] / $total;
            if ($share < self::MIN_SHARE && $colours !== []) {
                continue;
            }
            $colours[] = ['hex' => $cluster['hex'], 'share' => round($share, 3), 'neutral' => Colour::isNeutral($cluster['hex']), 'name' => Colour::name($cluster['hex'])];
            if (count($colours) === self::MAX_COLOURS) {
                break;
            }
        }

        return ['colours' => $colours, 'background' => $background];
    }

    /**
     * Greedy grouping: the most common colour starts a group, every bucket
     * close to it joins (weighted average), then the next one left.
     *
     * @param array<string, int> $counts
     * @return list<array{hex: string, count: int}> largest first
     */
    private function group(array $counts): array
    {
        arsort($counts);
        /** @var list<array{hex: string, count: int, sum: array{0: float, 1: float, 2: float}}> $groups */
        $groups = [];
        foreach ($counts as $hex => $count) {
            $hex = (string) $hex;
            foreach ($groups as $i => $group) {
                if (Colour::distance($group['hex'], $hex) < self::SAME) {
                    $rgb = Colour::rgb($hex);
                    $groups[$i]['count'] += $count;
                    $groups[$i]['sum'] = [$group['sum'][0] + $rgb[0] * $count, $group['sum'][1] + $rgb[1] * $count, $group['sum'][2] + $rgb[2] * $count];

                    continue 2;
                }
            }
            $rgb = Colour::rgb($hex);
            $groups[] = ['hex' => $hex, 'count' => $count, 'sum' => [(float) $rgb[0] * $count, (float) $rgb[1] * $count, (float) $rgb[2] * $count]];
        }

        $result = array_map(fn (array $g) => [
            'hex' => Colour::hex([$g['sum'][0] / $g['count'], $g['sum'][1] / $g['count'], $g['sum'][2] / $g['count']]),
            'count' => $g['count'],
        ], $groups);
        usort($result, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return $result;
    }

    /**
     * A plain white, black or grey that fills most of the border is a
     * background, not a brand colour. A coloured border (a badge logo) is
     * part of the brand and stays.
     *
     * @param list<array{hex: string, count: int}> $edge
     */
    private function background(array $edge): ?string
    {
        if ($edge === []) {
            return null;
        }
        $total = array_sum(array_column($edge, 'count'));
        $top = $edge[0];

        return $top['count'] / $total >= 0.6 && Colour::isNeutral($top['hex']) ? $top['hex'] : null;
    }
}
