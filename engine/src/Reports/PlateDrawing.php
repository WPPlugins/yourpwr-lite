<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The plate, drawn on the server for the Food Plan PDF. It is the same picture as the
 * one assets/js/pwr-plate.js draws in the browser (slices sized by weekly servings, or
 * the Eatwell Guide's segments, the foods' icons on each slice, the 5-a-day count in the
 * hub), as plain SVG that Dompdf can place as an image: no scripts, no CSS variables, no
 * text on a path.
 */
final class PlateDrawing
{
    /** Colours for each area (a fixed light palette, so the PDF prints the same everywhere). */
    public const COLOURS = [
        'veg' => ['#1c7f5a', '#ffffff', '#e3f1ea'],
        'fruit' => ['#a8427a', '#ffffff', '#f4e3ed'],
        'starch' => ['#c98f1a', '#2b1d04', '#f8efd9'],
        'protein' => ['#c2562c', '#ffffff', '#f8e7de'],
        'dairy' => ['#2f6fa3', '#ffffff', '#e0ecf6'],
        'oils' => ['#3b6a82', '#ffffff', '#e4edf2'],
        'cook' => ['#3b6a82', '#ffffff', '#e4edf2'],
        'drink' => ['#2a7f86', '#ffffff', '#e0f0f0'],
    ];

    private const GUIDE = ['fv' => 40, 'starch' => 38, 'protein' => 12, 'dairy' => 8, 'oils' => 1];
    private const ORDER = ['veg', 'fruit', 'starch', 'protein', 'dairy', 'oils'];
    private const NAMES = ['veg' => 'VEGETABLES', 'fruit' => 'FRUIT', 'starch' => 'STARCHY', 'protein' => 'PROTEIN', 'dairy' => 'DAIRY', 'oils' => 'OILS'];
    private const C = 270;
    private const R = 190;
    private const RI = 62;

    /**
     * @param array<string, int>      $servings weekly servings by area (veg, fruit, starch, protein, dairy)
     * @param array<string, string[]> $icons    area => shape keys of the foods on the plate, in order
     * @param array<string, string>   $shapes   shape key => inner SVG markup (FoodAvatars::shapeMarkup)
     * @param string                  $mode     'opt' (sized by your servings) or 'eat' (the Eatwell Guide's segments)
     */
    public static function svg(array $servings, array $icons, array $shapes, float $perDay, string $mode = 'opt'): string
    {
        $c = self::C;
        $total = array_sum(array_map('intval', $servings));
        $s = static fn(string $k): int => (int) ($servings[$k] ?? 0);
        $fvShare = ($s('veg') + $s('fruit')) > 0 ? $s('veg') / ($s('veg') + $s('fruit')) : 0.5;

        if ($mode === 'eat') {
            $angles = [self::GUIDE['fv'] * $fvShare, self::GUIDE['fv'] * (1 - $fvShare), self::GUIDE['starch'], self::GUIDE['protein'], self::GUIDE['dairy'], self::GUIDE['oils']];
            $angles = array_map(static fn($x) => $x / 99 * 360, $angles);
        } else {
            $angles = $total > 0
                ? array_map(static fn($k) => ($k === 'oils' ? 0 : $s($k)) / $total * 360, self::ORDER)
                : [0, 0, 0, 0, 0, 0];
        }

        $out = '<circle cx="' . $c . '" cy="' . $c . '" r="' . (self::R + 6) . '" fill="#ffffff" stroke="#d5e3dd" stroke-width="2"/>';

        if (array_sum($angles) < 1) {
            $out .= '<circle cx="' . $c . '" cy="' . $c . '" r="' . ((self::R + self::RI) / 2) . '" fill="none" stroke="#d5e3dd" stroke-width="' . (self::R - self::RI) . '" stroke-dasharray="6 6"/>'
                . '<text x="' . $c . '" y="' . ($c - 80) . '" text-anchor="middle" font-size="16" fill="#3d504a">No foods on the plate yet</text>';
        } else {
            $a0 = 0.0;
            $labels = '';
            $glyphs = '';
            foreach (self::ORDER as $i => $k) {
                $a = $angles[$i];
                $a1 = $a0 + $a;
                if ($a > 0.05) {
                    $here = $icons[$k] ?? [];
                    $solid = $mode === 'opt' || $here !== [] || $k === 'oils';
                    [$fill, $on, $tint] = self::COLOURS[$k];
                    if ($solid) {
                        $out .= '<path d="' . self::arc($a0, $a1, self::RI, self::R) . '" fill="' . $fill . '" stroke="#ffffff" stroke-width="4" stroke-linejoin="round"/>';
                    } else {
                        $out .= '<path d="' . self::arc($a0, $a1, self::RI, self::R) . '" fill="' . $tint . '" stroke="' . $fill . '" stroke-width="2" stroke-dasharray="5 4" stroke-linejoin="round"/>';
                    }
                    $mid = ($a0 + $a1) / 2;
                    $tc = $solid ? $on : '#12211d';
                    if ($k !== 'oils' && $a >= 14) {
                        [$lx, $ly] = self::pt($mid, (self::R + self::RI) / 2 - 8);
                        $big = $a >= 26;
                        $p = $mode === 'opt'
                            ? ($total > 0 ? (int) round(100 * $s($k) / $total) . '%' : '')
                            : (($k === 'veg' || $k === 'fruit') ? '' : self::GUIDE[$k] . '%');
                        if ($p !== '') {
                            $labels .= '<text x="' . round($lx, 1) . '" y="' . round($ly - ($big ? 2 : -5), 1) . '" text-anchor="middle" font-size="' . ($big ? 20 : 15) . '" font-weight="bold" fill="' . $tc . '">' . $p . '</text>';
                        }
                        if ($big) {
                            $labels .= '<text x="' . round($lx, 1) . '" y="' . round($ly + ($p !== '' ? 15 : 4), 1) . '" text-anchor="middle" font-size="10" fill="' . $tc . '">' . self::NAMES[$k] . '</text>';
                        }
                    }
                    if ($solid && $a >= 22 && $k !== 'oils') {
                        $cap = max(1, (int) floor(($a - 6) / 13));
                        $n = min(count($here), $cap);
                        for ($j = 0; $j < $n; $j++) {
                            [$ix, $iy] = self::pt($mid + ($j - ($n - 1) / 2) * 13, self::R - 28);
                            $inner = str_replace('currentColor', $on, $shapes[$here[$j]] ?? '');
                            $glyphs .= '<g transform="translate(' . round($ix - 15, 1) . ' ' . round($iy - 15, 1) . ') scale(0.3)" fill="none" stroke="' . $on . '" stroke-width="4.2" stroke-linecap="round" stroke-linejoin="round">' . $inner . '</g>';
                        }
                    }
                }
                $a0 = $a1;
            }
            $out .= $glyphs . $labels;

            $fvA = $angles[0] + $angles[1];
            if ($fvA > 18) {
                $out .= '<path d="' . self::arcLine(1.2, min($fvA, 359) - 1.2, self::R + 13) . '" fill="none" stroke="#3d504a" stroke-width="2" stroke-linecap="round"/>';
            }
        }

        $out .= '<circle cx="' . $c . '" cy="' . $c . '" r="' . (self::RI - 8) . '" fill="#08392f"/>'
            . '<text x="' . $c . '" y="' . ($c + 6) . '" text-anchor="middle" font-size="38" font-weight="bold" fill="#ffffff">' . number_format($perDay, 1) . '</text>'
            . '<text x="' . $c . '" y="' . ($c + 23) . '" text-anchor="middle" font-size="10" fill="#a9c7bd">of your</text>'
            . '<text x="' . $c . '" y="' . ($c + 40) . '" text-anchor="middle" font-size="15" font-weight="bold" fill="#e9a93a">5 a day</text>';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="30 28 480 484" width="480" height="484">' . $out . '</svg>';
    }

    /** The picture as an image source Dompdf can place. */
    public static function dataUri(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** @return array{0: float, 1: float} */
    private static function pt(float $angle, float $r): array
    {
        $t = ($angle - 90) * M_PI / 180;

        return [self::C + $r * cos($t), self::C + $r * sin($t)];
    }

    private static function arc(float $a0, float $a1, float $r0, float $r1): string
    {
        if ($a1 - $a0 >= 359.9) {
            $a1 = $a0 + 359.9;
        }
        [$x0, $y0] = self::pt($a0, $r1);
        [$x1, $y1] = self::pt($a1, $r1);
        [$x2, $y2] = self::pt($a1, $r0);
        [$x3, $y3] = self::pt($a0, $r0);
        $large = ($a1 - $a0) > 180 ? 1 : 0;
        $f = static fn(float $n): string => number_format($n, 1, '.', '');

        return 'M' . $f($x3) . ' ' . $f($y3) . 'L' . $f($x0) . ' ' . $f($y0) . 'A' . $r1 . ' ' . $r1 . ' 0 ' . $large . ' 1 ' . $f($x1) . ' ' . $f($y1)
            . 'L' . $f($x2) . ' ' . $f($y2) . 'A' . $r0 . ' ' . $r0 . ' 0 ' . $large . ' 0 ' . $f($x3) . ' ' . $f($y3) . 'Z';
    }

    private static function arcLine(float $a0, float $a1, float $r): string
    {
        [$x0, $y0] = self::pt($a0, $r);
        [$x1, $y1] = self::pt($a1, $r);
        $f = static fn(float $n): string => number_format($n, 1, '.', '');

        return 'M' . $f($x0) . ' ' . $f($y0) . 'A' . $r . ' ' . $r . ' 0 ' . (($a1 - $a0) > 180 ? 1 : 0) . ' 1 ' . $f($x1) . ' ' . $f($y1);
    }
}
