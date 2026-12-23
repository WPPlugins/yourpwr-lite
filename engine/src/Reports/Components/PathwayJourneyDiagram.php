<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "See the nutritional journey" diagram inside a Pathways card — a
 * static, server-rendered SVG tracing this one mechanism's food -> compound
 * -> mechanism -> body system chain (Simon's request, 23 Sep 2026: a visual
 * companion to the existing text/chip journey in BodySystemJourneyModal).
 * Design approved 23 Sep 2026 off a Playwright-rendered D3 mockup — thin,
 * capped-width connecting lines (never a value-proportional "fat ribbon"
 * Sankey block: this report's whole visual language runs on generous
 * whitespace and thin marks), a white label "chip" behind each node so text
 * stays legible over whatever colour line passes behind it, and a small
 * coloured identity dot per node rather than filling the node itself.
 *
 * Deliberately hand-laid-out rather than a ported Sankey algorithm: nodes
 * within each column are simply evenly spaced (no value-proportional
 * height/spacing), which the thin-line treatment above already makes
 * visually fine — the mockup's own value-driven layout was mainly there to
 * feed a real JS Sankey library, not because the spacing itself needed to
 * carry meaning once the lines themselves are thin and coloured by
 * strength. This also sidesteps needing real text measurement (no
 * getComputedTextLength() equivalent server-side) — label width is
 * estimated from character count instead, generous enough for this
 * report's own type scale that a rare long name just wraps a line early
 * rather than actually overflowing its chip.
 *
 * Colour stays theme-aware exactly the way LadderSection's own score bands
 * do: color-mix(in srgb, var(--primary) X%, var(--surface)) with a PHP-
 * computed mix percentage, rather than an interpolated hex value baked in
 * at render time — so this diagram automatically follows whichever of the
 * report's 4 themes the viewer has picked, the same as every other score/
 * strength encoding in the report.
 */
final class PathwayJourneyDiagram
{
    /** Foods shown in the diagram itself — the resolver already caps at 10
     *  per mechanism for the text/chip journey view, but that many nodes
     *  makes a genuinely cluttered picture; this is a display-only cap on
     *  top of that, keeping the strongest few foods only. */
    private const MAX_FOODS = 5;

    private const COLUMN_X = [
        'food'      => 14,
        'compound'  => 300,
        'mechanism' => 566,
        'system'    => 800,
    ];

    private const CANVAS_WIDTH = 900;
    private const ROW_HEIGHT = 46;
    private const TOP_PADDING = 30;
    private const BOTTOM_PADDING = 20;

    private const LINK_WIDTH_MIN = 2.0;
    private const LINK_WIDTH_MAX = 6.5;
    private const LINK_MIX_MIN = 18.0;
    private const LINK_MIX_MAX = 88.0;

    /**
     * @param array $mechanism One row from BodySystemJourneyResolver's
     *                         'mechanisms' list for this body system
     *                         (mechanismId, name, weight, compounds, foods
     *                         — each food carrying score + compoundStrengths).
     * @param string $systemName The body system's display name (the
     *                           diagram's final column/node).
     * @param array{primary:string,primaryHover:string,primarySoft:string,accent:string,surface:string,border:string,text:string,textMuted:string}|null $palette
     *                           PDF-mode switch (23 Sep 2026, added for
     *                           YourPWR_Pdf_Renderer's own "top priority
     *                           system" journey section). Null (the
     *                           default) is the original, unchanged web
     *                           behaviour: every colour is a CSS
     *                           color-mix()/var() string resolved by the
     *                           browser from whichever of the report's 4
     *                           themes the viewer has picked (see this
     *                           class's own docblock), and the return
     *                           value is the full wrapped
     *                           .pathway-journey-diagram block (labels,
     *                           svg, legend).
     *
     *                           Passing a palette switches to a
     *                           standalone-image mode instead: Dompdf (the
     *                           PDF engine) can neither parse color-mix()
     *                           nor lay out the flex-based label/legend
     *                           rows, and has no renderer for a bare
     *                           <svg> tag typed directly into the page —
     *                           only for one used as an actual <img> src
     *                           (see YourPWR_Pdf_Renderer's own docblock on
     *                           its body-system radar for the same
     *                           constraint). So in this mode every colour
     *                           is resolved here, in PHP, to a literal
     *                           rgb()/hex value from the given theme's
     *                           palette, and the return value is just the
     *                           bare <svg>...</svg> markup (explicit
     *                           width/height, no external class
     *                           dependency) — ready for the caller to
     *                           base64-embed as a data-URI <img>, with its
     *                           own plain-HTML title/legend/evidence text
     *                           built around it the way every other
     *                           PDF section is.
     */
    public static function render(array $mechanism, string $systemName, ?array $palette = null): string
    {
        $foods = array_slice($mechanism['foods'] ?? [], 0, self::MAX_FOODS);

        if (empty($foods)) {
            return '';
        }

        // ---- collect the compounds actually used by the foods shown
        // (not $mechanism['compounds'] wholesale — a compound only reached
        // via a food we've trimmed off above shouldn't appear as an
        // orphan node with nothing feeding it). ----
        $compoundStrength = []; // name => max strength across shown foods

        foreach ($foods as $food) {
            foreach ($food['compoundStrengths'] ?? [] as $compound => $strength) {
                $compoundStrength[$compound] = max($compoundStrength[$compound] ?? 0.0, (float) $strength);
            }
        }

        if (empty($compoundStrength)) {
            return '';
        }

        // Ordered by the average row-position of the foods that connect to
        // each compound (a simple barycenter heuristic), rather than
        // first-seen order — with 5+ foods and their compounds each having
        // several links, first-seen order produces a visibly tangled fan
        // of crossing lines; sorting compounds to sit near the foods that
        // feed them most keeps the same information with a much calmer
        // picture, no real Sankey crossing-minimisation needed for a
        // diagram this small.
        $compounds = self::orderByBarycenter($compoundStrength, $foods);

        // Mechanism -> system link weight: the curated clinical weight
        // already used to order mechanisms for this body system (see
        // BodySystemJourneyResolver), falling back to the strongest
        // compound link on the rare row where that weight is 0/absent
        // (an older or hand-added mechanism entry with no weight set)
        // rather than drawing an invisible zero-width final link.
        $mechanismWeight = (float) ($mechanism['weight'] ?? 0);
        if ($mechanismWeight <= 0) {
            $mechanismWeight = max($compoundStrength);
        }

        // ---- shared strength domain across every link in this one
        // diagram, so colour/width mean the same thing at every stage of
        // the chain rather than each column re-scaling to its own range. ----
        $allStrengths = array_values($compoundStrength);
        foreach ($foods as $food) {
            foreach ($food['compoundStrengths'] ?? [] as $s) {
                $allStrengths[] = (float) $s;
            }
        }
        $allStrengths[] = $mechanismWeight;

        $minS = min($allStrengths);
        $maxS = max($allStrengths);
        if ($maxS <= $minS) {
            $maxS = $minS + 1.0; // flat data — avoid a divide-by-zero, everything renders at the same mid strength
        }

        // ---- node y-positions: evenly spaced within each column ----
        $foodY = self::columnPositions(count($foods));
        $compoundY = self::columnPositions(count($compounds));
        $mechanismY = self::columnPositions(1);
        $systemY = self::columnPositions(1);

        $compoundIndex = array_flip($compounds);

        $maxRows = max(count($foods), count($compounds), 1);
        $height = self::TOP_PADDING + self::BOTTOM_PADDING + max(1, $maxRows - 1) * self::ROW_HEIGHT + self::ROW_HEIGHT;

        $svgRootAttrs = $palette === null
            ? 'class="pathway-journey-svg" viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '"'
            : 'viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '" width="' . self::CANVAS_WIDTH . '" height="' . round($height) . '"';
        $svg = '<svg ' . $svgRootAttrs . ' xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Diagram: foods leading through active compounds to the ' . htmlspecialchars($mechanism['name'] ?? '', ENT_QUOTES) . ' mechanism, supporting the ' . htmlspecialchars($systemName, ENT_QUOTES) . '">';

        $links = '';
        $nodes = '';

        // food -> compound links
        foreach ($foods as $i => $food) {
            $fy = $foodY[$i];
            foreach ($food['compoundStrengths'] ?? [] as $compound => $strength) {
                $ci = $compoundIndex[$compound] ?? null;
                if ($ci === null) {
                    continue;
                }
                $links .= self::renderLink(
                    self::COLUMN_X['food'] + 8, $fy,
                    self::COLUMN_X['compound'] - 8, $compoundY[$ci],
                    (float) $strength, $minS, $maxS, $palette
                );
            }
        }

        // compound -> mechanism links
        foreach ($compounds as $ci => $compound) {
            $links .= self::renderLink(
                self::COLUMN_X['compound'] + 8, $compoundY[$ci],
                self::COLUMN_X['mechanism'] - 8, $mechanismY[0],
                $compoundStrength[$compound], $minS, $maxS, $palette
            );
        }

        // mechanism -> system link
        $links .= self::renderLink(
            self::COLUMN_X['mechanism'] + 8, $mechanismY[0],
            self::COLUMN_X['system'] - 8, $systemY[0],
            $mechanismWeight, $minS, $maxS, $palette
        );

        // ---- nodes (drawn after links so chips sit on top) ----
        foreach ($foods as $i => $food) {
            $nodes .= self::renderNode(self::COLUMN_X['food'], $foodY[$i], (string) $food['name'], 'food', $palette);
        }
        foreach ($compounds as $ci => $compound) {
            $nodes .= self::renderNode(self::COLUMN_X['compound'], $compoundY[$ci], (string) $compound, 'compound', $palette);
        }
        $nodes .= self::renderNode(self::COLUMN_X['mechanism'], $mechanismY[0], (string) ($mechanism['name'] ?? ''), 'mechanism', $palette);
        $nodes .= self::renderNode(self::COLUMN_X['system'], $systemY[0], $systemName, 'system', $palette);

        $svg .= $links . $nodes . '</svg>';

        // PDF mode: hand back the bare, self-contained SVG only — no
        // wrapping .pathway-journey-diagram/col-labels/legend markup,
        // since those lean on flexbox and color-mix() (see this method's
        // own docblock on the $palette parameter). YourPWR_Pdf_Renderer
        // base64-embeds this as a data-URI <img> and builds its own
        // plain-HTML title/evidence line around it.
        if ($palette !== null) {
            return $svg;
        }

        $evidence = htmlspecialchars($mechanism['evidence'] ?? '', ENT_QUOTES);
        $evidenceSource = htmlspecialchars($mechanism['evidenceSource'] ?? '', ENT_QUOTES);
        $evidenceTag = $evidence !== ''
            ? '<span class="pathway-journey-evidence-tag">Research strength: ' . $evidence . ($evidenceSource !== '' ? ' — Draws on: ' . $evidenceSource : '') . '</span>'
            : '';

        return '
                <div class="pathway-journey-diagram">
                    <div class="pathway-journey-col-labels">
                        <span>Foods you eat</span>
                        <span>Active compounds</span>
                        <span>Mechanism</span>
                        <span>Body system</span>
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
                        ' . $evidenceTag . '
                    </div>
                </div>';
    }

    /**
     * @param array $compoundStrength compound name => strength (defines the
     *                                 final compound set/order source)
     * @param array $foods The (already-capped) food rows in their existing
     *                     row order — that row index is the "position" each
     *                     compound's barycenter is averaged from.
     * @return string[] compound names, reordered
     */
    private static function orderByBarycenter(array $compoundStrength, array $foods): array
    {
        $positions = []; // compound => [food row indexes that link to it]

        foreach ($foods as $i => $food) {
            foreach (array_keys($food['compoundStrengths'] ?? []) as $compound) {
                $positions[$compound][] = $i;
            }
        }

        $compounds = array_keys($compoundStrength);

        usort($compounds, static function (string $a, string $b) use ($positions): int {
            $avgA = array_sum($positions[$a] ?? [0]) / max(1, count($positions[$a] ?? [0]));
            $avgB = array_sum($positions[$b] ?? [0]) / max(1, count($positions[$b] ?? [0]));

            return $avgA <=> $avgB;
        });

        return $compounds;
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
        // ~6.4px per character at this label's font size/weight, generous
        // enough that a slightly-wide character set doesn't overflow the
        // chip — see this class's own docblock on why an estimate (rather
        // than real text measurement) is good enough here.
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

        // Literal-colour equivalent of the 3 CSS rules this node's classes
        // resolve to (.pathway-journey-chip, .pathway-journey-dot(-*),
        // .pathway-journey-label — see pwb.css) — no external stylesheet
        // exists once this is standing alone as a base64 image.
        $isEmphasis = $type === 'mechanism' || $type === 'system';
        $chipFill = $isEmphasis ? $palette['primarySoft'] : $palette['surface'];
        $chipStroke = $isEmphasis ? $palette['primarySoft'] : $palette['border'];
        $dotFill = match ($type) {
            'compound' => $palette['accent'],
            'mechanism', 'system' => $palette['primary'],
            default => $palette['textMuted'],
        };
        $labelFill = $isEmphasis ? $palette['primaryHover'] : $palette['text'];

        // One <text x= y=> element per line rather than a single <text>
        // with positioned <tspan> children: Dompdf's SVG renderer
        // (php-svg-lib) doesn't honour x/y on <tspan> at all — every
        // tspan collapses to the same spot regardless of its own
        // coordinates (confirmed empirically 23 Sep 2026 building this
        // PDF path; the web report's own tspan-based text above is
        // unaffected since browsers handle this correctly). A bare
        // <text x= y=> per line sidesteps the gap entirely.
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

        // Long names (rare — most mechanism/food names are short) collapse
        // to 2 lines with the remainder folded into the second, rather
        // than growing the chip indefinitely.
        return [
            $lines[0],
            implode(' ', array_slice($lines, 1)),
        ];
    }
}
