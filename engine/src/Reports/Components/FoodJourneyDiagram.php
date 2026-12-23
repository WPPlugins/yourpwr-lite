<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Why this food suits you" — a Key Highlights card diagram (Top Food
 * Match), added 7 Oct 2026. The fourth sibling of PathwayJourneyDiagram /
 * PathwayJourneyDiagramSimple / NutrientJourneyDiagram and built the same
 * way (independent class, same visual language, same PDF palette switch),
 * with the remaining topology: ONE food feeding several pathways, which in
 * turn feed several body systems.
 *
 * Three columns — This food -> Pathways it supports -> Body systems
 * supported. Data is FoodPathwayResolver::forFood()'s own pathways list
 * (already ordered strongest-first; each carries its own strength 1-5 and
 * the body-system NAMES the mechanism supports). A body system's weight is
 * the strongest pathway reaching it.
 *
 * Display only: never a scoring input.
 */
final class FoodJourneyDiagram
{
    private const MAX_PATHWAYS = 5;
    private const MAX_SYSTEMS = 5;

    private const COLUMN_X = [
        'food'    => 14,
        'pathway' => 380,
        'system'  => 790,
    ];

    private const CANVAS_WIDTH = 980;
    private const ROW_HEIGHT = 46;
    private const TOP_PADDING = 30;
    private const BOTTOM_PADDING = 20;

    private const LINK_WIDTH_MIN = 2.0;
    private const LINK_WIDTH_MAX = 6.5;
    private const LINK_MIX_MIN = 18.0;
    private const LINK_MIX_MAX = 88.0;

    /**
     * @param string $foodName display name of the food
     * @param array  $pathways list<array{name: string, strength: float|int, bodySystems: list<string>}>
     *                         FoodPathwayResolver::forFood()['pathways'] as-is
     * @param array|null $palette PDF-mode switch, same as the other journey diagrams
     */
    public static function render(string $foodName, array $pathways, ?array $palette = null): string
    {
        $pathways = array_slice($pathways, 0, self::MAX_PATHWAYS);

        if ($foodName === '' || empty($pathways)) {
            return '';
        }

        // Body systems reached by the shown pathways, weighted by the
        // strongest pathway that reaches each, strongest first.
        $systemWeight = [];
        foreach ($pathways as $p) {
            foreach ($p['bodySystems'] ?? [] as $systemName) {
                $systemName = (string) $systemName;
                $systemWeight[$systemName] = max($systemWeight[$systemName] ?? 0.0, (float) ($p['strength'] ?? 0));
            }
        }
        arsort($systemWeight);
        $systemWeight = array_slice($systemWeight, 0, self::MAX_SYSTEMS, true);
        $systemNames = array_keys($systemWeight);

        if (empty($systemNames)) {
            return '';
        }

        $allStrengths = array_merge(
            array_map(static fn ($p) => (float) ($p['strength'] ?? 0), $pathways),
            array_values($systemWeight)
        );
        $minS = min($allStrengths);
        $maxS = max($allStrengths);
        if ($maxS <= $minS) {
            $maxS = $minS + 1.0;
        }

        $pathwayY = self::columnPositions(count($pathways));
        $systemY = self::columnPositions(count($systemNames));
        $foodY = self::columnPositions(1);

        $maxRows = max(count($pathways), count($systemNames), 1);
        $height = self::TOP_PADDING + self::BOTTOM_PADDING + max(1, $maxRows - 1) * self::ROW_HEIGHT + self::ROW_HEIGHT;

        $svgRootAttrs = $palette === null
            ? 'class="pathway-journey-svg" viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '"'
            : 'viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '" width="' . self::CANVAS_WIDTH . '" height="' . round($height) . '"';
        $svg = '<svg ' . $svgRootAttrs . ' xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Diagram: ' . htmlspecialchars($foodName, ENT_QUOTES) . ' leading through the pathways it supports to the body systems they help">';

        $links = '';
        $nodes = '';

        foreach ($pathways as $i => $p) {
            $links .= self::renderLink(
                self::COLUMN_X['food'] + 8, $foodY[0],
                self::COLUMN_X['pathway'] - 8, $pathwayY[$i],
                (float) ($p['strength'] ?? 0), $minS, $maxS, $palette
            );
        }

        foreach ($pathways as $i => $p) {
            foreach ($p['bodySystems'] ?? [] as $systemName) {
                $j = array_search((string) $systemName, $systemNames, true);
                if ($j === false) {
                    continue;
                }
                $links .= self::renderLink(
                    self::COLUMN_X['pathway'] + 8, $pathwayY[$i],
                    self::COLUMN_X['system'] - 8, $systemY[$j],
                    (float) ($p['strength'] ?? 0), $minS, $maxS, $palette
                );
            }
        }

        $nodes .= self::renderNode(self::COLUMN_X['food'], $foodY[0], $foodName, 'food', $palette);
        foreach ($pathways as $i => $p) {
            $nodes .= self::renderNode(self::COLUMN_X['pathway'], $pathwayY[$i], (string) ($p['name'] ?? ''), 'mechanism', $palette);
        }
        foreach ($systemNames as $j => $systemName) {
            $nodes .= self::renderNode(self::COLUMN_X['system'], $systemY[$j], $systemName, 'system', $palette);
        }

        $svg .= $links . $nodes . '</svg>';

        if ($palette !== null) {
            return $svg;
        }

        return '
                <div class="pathway-journey-diagram">
                    <div class="pathway-journey-col-labels">
                        <span>' . htmlspecialchars($foodName) . '</span>
                        <span>Top pathways it supports</span>
                        <span>Body systems supported</span>
                    </div>
                    ' . $svg . '
                    <div class="pathway-journey-legend">
                        <span class="pathway-journey-legend-label">Link strength / evidence weight:</span>
                        <span class="pathway-journey-legend-ramp">
                            <span class="pathway-journey-ramp-swatch" style="background:color-mix(in srgb, var(--primary) ' . self::LINK_MIX_MIN . '%, var(--surface))"></span>
                            <span class="pathway-journey-ramp-swatch" style="background:color-mix(in srgb, var(--primary) ' . round((self::LINK_MIX_MIN + self::LINK_MIX_MAX) / 2) . '%, var(--surface))"></span>
                            <span class="pathway-journey-ramp-swatch" style="background:color-mix(in srgb, var(--primary) ' . self::LINK_MIX_MAX . '%, var(--surface))"></span>
                        </span>
                        <span>weaker &rarr; stronger</span>
                    </div>
                </div>';
    }

    /** @return array<int, float> row index => y position */
    private static function columnPositions(int $count): array
    {
        if ($count <= 1) {
            return [0 => self::TOP_PADDING + (self::ROW_HEIGHT / 2)];
        }

        $positions = [];
        for ($i = 0; $i < $count; $i++) {
            $positions[$i] = self::TOP_PADDING + (self::ROW_HEIGHT / 2) + $i * self::ROW_HEIGHT;
        }

        return $positions;
    }

    private static function renderLink(float $x1, float $y1, float $x2, float $y2, float $strength, float $minS, float $maxS, ?array $palette = null): string
    {
        $fraction = ($strength - $minS) / ($maxS - $minS);
        $fraction = max(0.0, min(1.0, $fraction));

        $width = self::LINK_WIDTH_MIN + $fraction * (self::LINK_WIDTH_MAX - self::LINK_WIDTH_MIN);
        $mix = self::LINK_MIX_MIN + $fraction * (self::LINK_MIX_MAX - self::LINK_MIX_MIN);

        $midX = $x1 + ($x2 - $x1) / 2;
        $d = 'M ' . round($x1, 1) . ' ' . round($y1, 1)
            . ' C ' . round($midX, 1) . ' ' . round($y1, 1) . ', ' . round($midX, 1) . ' ' . round($y2, 1) . ', ' . round($x2, 1) . ' ' . round($y2, 1);

        if ($palette === null) {
            return '<path class="pathway-journey-link" d="' . $d . '"'
                . ' style="stroke:color-mix(in srgb, var(--primary) ' . round($mix, 1) . '%, var(--surface));stroke-width:' . round($width, 2) . ';" />';
        }

        $stroke = self::mixColor($palette['primary'], $palette['surface'], $mix);

        return '<path d="' . $d . '" fill="none" stroke-linecap="round" opacity="0.9"'
            . ' stroke="' . $stroke . '" stroke-width="' . round($width, 2) . '" />';
    }

    private static function renderNode(float $x, float $y, string $label, string $type, ?array $palette = null): string
    {
        $lines = self::wrapLabel($label);
        $lineHeight = 13;
        $textBlockHeight = count($lines) * $lineHeight;
        $textStartY = $y - ($textBlockHeight / 2) + ($lineHeight * 0.78);

        $maxLineLen = 0;
        foreach ($lines as $line) {
            $maxLineLen = max($maxLineLen, mb_strlen($line));
        }
        $chipWidth = max(46, $maxLineLen * 6.4) + 20;
        $chipHeight = $textBlockHeight + 14;
        $chipX = $x - 6;
        $chipY = $y - ($chipHeight / 2);

        if ($palette === null) {
            $tspans = '';
            foreach ($lines as $li => $line) {
                $tspans .= '<tspan x="' . round($x + 12, 1) . '" y="' . round($textStartY + $li * $lineHeight, 1) . '">' . htmlspecialchars($line, ENT_QUOTES) . '</tspan>';
            }

            $dotClass = 'pathway-journey-dot pathway-journey-dot-' . $type;

            return '<g class="pathway-journey-node pathway-journey-node-' . $type . '">'
                . '<rect class="pathway-journey-chip" x="' . round($chipX, 1) . '" y="' . round($chipY, 1) . '" width="' . round($chipWidth, 1) . '" height="' . round($chipHeight, 1) . '" rx="8"></rect>'
                . '<circle class="' . $dotClass . '" cx="' . round($x, 1) . '" cy="' . round($y, 1) . '" r="3.6"></circle>'
                . '<text class="pathway-journey-label">' . $tspans . '</text>'
                . '</g>';
        }

        $isEmphasis = $type === 'mechanism' || $type === 'system';
        $chipFill = $isEmphasis ? $palette['primarySoft'] : $palette['surface'];
        $chipStroke = $isEmphasis ? $palette['primarySoft'] : $palette['border'];
        $dotFill = match ($type) {
            'mechanism', 'system' => $palette['primary'],
            default => $palette['textMuted'],
        };
        $labelFill = $isEmphasis ? $palette['primaryHover'] : $palette['text'];

        // One <text x= y=> element per line rather than a single <text>
        // with positioned <tspan> children — Dompdf's SVG renderer doesn't
        // honour x/y on <tspan> (see PathwayJourneyDiagram's own docblock
        // on this same workaround).
        $texts = '';
        foreach ($lines as $li => $line) {
            $texts .= '<text x="' . round($x + 12, 1) . '" y="' . round($textStartY + $li * $lineHeight, 1) . '" fill="' . $labelFill . '" style="font-size:11.5px;font-weight:600;font-family:DejaVu Sans, Arial, sans-serif;">' . htmlspecialchars($line, ENT_QUOTES) . '</text>';
        }

        return '<g>'
            . '<rect fill="' . $chipFill . '" stroke="' . $chipStroke . '" stroke-width="1" x="' . round($chipX, 1) . '" y="' . round($chipY, 1) . '" width="' . round($chipWidth, 1) . '" height="' . round($chipHeight, 1) . '" rx="8"></rect>'
            . '<circle fill="' . $dotFill . '" cx="' . round($x, 1) . '" cy="' . round($y, 1) . '" r="3.6"></circle>'
            . $texts
            . '</g>';
    }

    /** Linear sRGB blend matching color-mix(in srgb, $hexA $percentA%, $hexB) closely enough for this diagram's purposes. */
    private static function mixColor(string $hexA, string $hexB, float $percentA): string
    {
        $t = max(0.0, min(100.0, $percentA)) / 100.0;
        [$r1, $g1, $b1] = self::hexToRgb($hexA);
        [$r2, $g2, $b2] = self::hexToRgb($hexB);

        $r = (int) round($r1 * $t + $r2 * (1 - $t));
        $g = (int) round($g1 * $t + $g2 * (1 - $t));
        $b = (int) round($b1 * $t + $b2 * (1 - $t));

        return 'rgb(' . $r . ',' . $g . ',' . $b . ')';
    }

    /** @return array{0:int,1:int,2:int} */
    private static function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
        ];
    }

    /** @return string[] up to 2 lines */
    private static function wrapLabel(string $label): array
    {
        $wrapped = wordwrap($label, 22, "\n", false);
        $lines = explode("\n", $wrapped);

        if (count($lines) <= 2) {
            return $lines;
        }

        return [
            $lines[0],
            implode(' ', array_slice($lines, 1)),
        ];
    }
}
