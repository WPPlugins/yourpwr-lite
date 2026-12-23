<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "simpler" journey diagram Simon asked for, 30 Sep 2026: "somehow
 * linking foods->vitamins->body system - simpler than the more complex
 * Foods->active compounds->mechanisms->body system". A deliberately
 * separate, independent sibling of PathwayJourneyDiagram rather than a
 * refactor of it — same reasoning as BodySystemJourneyResolver's own
 * docblock on staying independent from FoodPathwayResolver: this way a
 * change made for one journey's sake can never disturb the other's
 * already-approved visual output.
 *
 * Three columns instead of four (Food -> Vitamin/Mineral -> Body System
 * — the mechanism layer is collapsed out entirely, matching
 * BodySystemJourneyResolver::buildAllSimplified()'s own data shape), and
 * ONE diagram covers a whole body system's several nutrients rather than
 * one diagram per mechanism the way PathwayJourneyDiagram works — a
 * body system's "By vitamin/mineral" journey is naturally a handful of
 * named nutrients feeding into one system, not one diagram per nutrient.
 *
 * Visual language matches PathwayJourneyDiagram exactly (thin capped-
 * width links, white label chips, small identity dots, the same
 * strength-driven colour/width ramp) so the two journeys read as one
 * family even though they're independently implemented.
 */
final class PathwayJourneyDiagramSimple
{
    /** Nutrients shown as the diagram's middle column. */
    private const MAX_NUTRIENTS = 5;

    /** Candidate foods gathered per nutrient before the global top-food
     *  cut below — generous enough that the strongest foods across
     *  several nutrients aren't missed just because one nutrient's own
     *  top pick crowded out a food that matters more overall. */
    private const MAX_FOOD_CANDIDATES_PER_NUTRIENT = 5;

    /** Foods actually drawn in the diagram, across ALL nutrients shown —
     *  a per-nutrient cap alone could add up to a cluttered picture with
     *  5 nutrients on screen at once, so this bounds the total. */
    private const MAX_FOODS_TOTAL = 8;

    private const COLUMN_X = [
        'food'     => 14,
        'nutrient' => 460,
        'system'   => 790,
    ];

    // Wider than PathwayJourneyDiagram's own 900 (which is fine for a
    // single mechanism name, its own longest-label column) — this
    // diagram's final column is a body system name, and the longest one
    // in the catalogue ("Brain & Nervous System", 22 characters) needs
    // more room to avoid its own chip clipping past the canvas edge.
    private const CANVAS_WIDTH = 980;
    private const ROW_HEIGHT = 46;
    private const TOP_PADDING = 30;
    private const BOTTOM_PADDING = 20;

    private const LINK_WIDTH_MIN = 2.0;
    private const LINK_WIDTH_MAX = 6.5;
    private const LINK_MIX_MIN = 18.0;
    private const LINK_MIX_MAX = 88.0;

    /**
     * @param array $bodySystemJourney BodySystemJourneyResolver::
     *                                 forBodySystemSimplified()'s own
     *                                 return shape — {name, description,
     *                                 nutrients: [{nutrientId, name,
     *                                 type, weight, foods: [{id, name,
     *                                 score}]}]}.
     * @param string $systemName The body system's display name (the
     *                           diagram's final column/node).
     * @param array{primary:string,primaryHover:string,primarySoft:string,accent:string,surface:string,border:string,text:string,textMuted:string}|null $palette
     *                           Same PDF-mode switch as
     *                           PathwayJourneyDiagram's own $palette
     *                           parameter — see that class's docblock
     *                           for the full reasoning (Dompdf can't
     *                           parse color-mix()/flexbox, so a palette
     *                           resolves every colour to a literal
     *                           rgb()/hex value and this returns the
     *                           bare <svg> only).
     */
    public static function render(array $bodySystemJourney, string $systemName, ?array $palette = null): string
    {
        $nutrients = array_slice($bodySystemJourney['nutrients'] ?? [], 0, self::MAX_NUTRIENTS);

        if (empty($nutrients)) {
            return '';
        }

        // ---- gather candidate foods per nutrient, then cut to the
        // global top set actually drawn (a food can support several
        // nutrients — its best score across them decides whether it
        // makes the final cut). ----
        $foodBest = []; // foodId => ['name' => ..., 'score' => best across nutrients seen]
        $nutrientFoodCandidates = []; // nutrientId => [foodId => score]

        foreach ($nutrients as $nutrient) {
            $nutrientId = $nutrient['nutrientId'] ?? $nutrient['name'];
            $candidates = array_slice($nutrient['foods'] ?? [], 0, self::MAX_FOOD_CANDIDATES_PER_NUTRIENT);

            foreach ($candidates as $food) {
                $foodId = $food['id'] ?? null;
                if ($foodId === null) {
                    continue;
                }

                $score = (float) ($food['score'] ?? 0);
                $nutrientFoodCandidates[$nutrientId][$foodId] = $score;

                if (!isset($foodBest[$foodId]) || $score > $foodBest[$foodId]['score']) {
                    $foodBest[$foodId] = ['name' => (string) ($food['name'] ?? $foodId), 'score' => $score];
                }
            }
        }

        if (empty($foodBest)) {
            return '';
        }

        uasort($foodBest, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $selectedFoodIds = array_slice(array_keys($foodBest), 0, self::MAX_FOODS_TOTAL);
        $selectedFoodSet = array_flip($selectedFoodIds);

        // Foods in barycenter order (near the nutrients that feed them
        // most), same tangle-reducing heuristic PathwayJourneyDiagram
        // uses for its own middle column.
        $foods = self::orderFoodsByBarycenter($selectedFoodIds, $nutrients, $nutrientFoodCandidates);

        if (empty($foods)) {
            return '';
        }

        $foodIndex = array_flip($foods);

        // Only nutrients that still have at least one food surviving the
        // global cut are worth a row — a nutrient whose only candidates
        // all lost out to stronger foods elsewhere would otherwise draw
        // as an orphan node with nothing feeding it.
        $nutrientRows = [];
        foreach ($nutrients as $nutrient) {
            $nutrientId = $nutrient['nutrientId'] ?? $nutrient['name'];
            $links = array_intersect_key($nutrientFoodCandidates[$nutrientId] ?? [], $selectedFoodSet);

            if (empty($links)) {
                continue;
            }

            $nutrientRows[] = ['nutrient' => $nutrient, 'foodLinks' => $links];
        }

        if (empty($nutrientRows)) {
            return '';
        }

        // ---- shared strength domain across every link, food score and
        // the nutrient->system weight, so colour/width mean the same
        // thing at every stage of the chain (same approach
        // PathwayJourneyDiagram uses). ----
        $allStrengths = [];
        foreach ($nutrientRows as $row) {
            foreach ($row['foodLinks'] as $score) {
                $allStrengths[] = $score;
            }
            $allStrengths[] = (float) ($row['nutrient']['weight'] ?? 0);
        }

        $minS = min($allStrengths);
        $maxS = max($allStrengths);
        if ($maxS <= $minS) {
            $maxS = $minS + 1.0;
        }

        $foodY = self::columnPositions(count($foods));
        $nutrientY = self::columnPositions(count($nutrientRows));
        $systemY = self::columnPositions(1);

        $maxRows = max(count($foods), count($nutrientRows), 1);
        $height = self::TOP_PADDING + self::BOTTOM_PADDING + max(1, $maxRows - 1) * self::ROW_HEIGHT + self::ROW_HEIGHT;

        $svgRootAttrs = $palette === null
            ? 'class="pathway-journey-svg" viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '"'
            : 'viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '" width="' . self::CANVAS_WIDTH . '" height="' . round($height) . '"';
        $svg = '<svg ' . $svgRootAttrs . ' xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Diagram: foods leading through vitamins and minerals to the ' . htmlspecialchars($systemName, ENT_QUOTES) . '">';

        $links = '';
        $nodes = '';

        // food -> nutrient links
        foreach ($nutrientRows as $ni => $row) {
            $ny = $nutrientY[$ni];

            foreach ($row['foodLinks'] as $foodId => $score) {
                $fi = $foodIndex[$foodId] ?? null;
                if ($fi === null) {
                    continue;
                }

                $links .= self::renderLink(
                    self::COLUMN_X['food'] + 8, $foodY[$fi],
                    self::COLUMN_X['nutrient'] - 8, $ny,
                    (float) $score, $minS, $maxS, $palette
                );
            }
        }

        // nutrient -> system links
        foreach ($nutrientRows as $ni => $row) {
            $weight = (float) ($row['nutrient']['weight'] ?? 0);
            if ($weight <= 0) {
                $weight = $minS;
            }

            $links .= self::renderLink(
                self::COLUMN_X['nutrient'] + 8, $nutrientY[$ni],
                self::COLUMN_X['system'] - 8, $systemY[0],
                $weight, $minS, $maxS, $palette
            );
        }

        // ---- nodes (drawn after links so chips sit on top) ----
        foreach ($foods as $fi => $foodId) {
            $nodes .= self::renderNode(self::COLUMN_X['food'], $foodY[$fi], $foodBest[$foodId]['name'], 'food', $palette);
        }
        foreach ($nutrientRows as $ni => $row) {
            $nodes .= self::renderNode(self::COLUMN_X['nutrient'], $nutrientY[$ni], (string) ($row['nutrient']['name'] ?? ''), 'nutrient', $palette);
        }
        $nodes .= self::renderNode(self::COLUMN_X['system'], $systemY[0], $systemName, 'system', $palette);

        $svg .= $links . $nodes . '</svg>';

        // PDF mode: bare SVG only, same convention as PathwayJourneyDiagram.
        if ($palette !== null) {
            return $svg;
        }

        return '
                <div class="pathway-journey-diagram">
                    <div class="pathway-journey-col-labels">
                        <span>Foods you eat</span>
                        <span>Vitamin / mineral</span>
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
                    </div>
                </div>';
    }

    /**
     * @param string[] $foodIds
     * @param array $nutrients the (already-capped) nutrient rows in their
     *                         existing order — that row index is the
     *                         "position" each food's barycenter is
     *                         averaged from.
     * @param array $nutrientFoodCandidates nutrientId => [foodId => score]
     * @return string[] food ids, reordered
     */
    private static function orderFoodsByBarycenter(array $foodIds, array $nutrients, array $nutrientFoodCandidates): array
    {
        $positions = []; // foodId => [nutrient row indexes that link to it]

        foreach ($nutrients as $i => $nutrient) {
            $nutrientId = $nutrient['nutrientId'] ?? $nutrient['name'];
            foreach (array_keys($nutrientFoodCandidates[$nutrientId] ?? []) as $foodId) {
                $positions[$foodId][] = $i;
            }
        }

        usort($foodIds, static function (string $a, string $b) use ($positions): int {
            $avgA = array_sum($positions[$a] ?? [0]) / max(1, count($positions[$a] ?? [0]));
            $avgB = array_sum($positions[$b] ?? [0]) / max(1, count($positions[$b] ?? [0]));

            return $avgA <=> $avgB;
        });

        return $foodIds;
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

        $isEmphasis = $type === 'nutrient' || $type === 'system';
        $chipFill = $isEmphasis ? $palette['primarySoft'] : $palette['surface'];
        $chipStroke = $isEmphasis ? $palette['primarySoft'] : $palette['border'];
        $dotFill = match ($type) {
            'nutrient', 'system' => $palette['primary'],
            default => $palette['textMuted'],
        };
        $labelFill = $isEmphasis ? $palette['primaryHover'] : $palette['text'];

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
