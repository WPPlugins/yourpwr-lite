<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "See which foods support X, and why" — VitaminMineralSection's own
 * journey diagram, added 30 Sep 2026 after Simon pointed out that his
 * original ask ("the new pathway diagram... similar to the 'Show which
 * foods can support this pathway' toggle") had been answered instead with
 * the "Explore by body system" map (BodySystemJourneyModal) — a different,
 * already-existing feature. This is the thing actually asked for: the same
 * per-card, collapsed-by-default diagram treatment PathwaysSection gives
 * each mechanism (see PathwayJourneyDiagram), but for a single named
 * vitamin/mineral instead of a single mechanism.
 *
 * A third, independent sibling of PathwayJourneyDiagram/
 * PathwayJourneyDiagramSimple rather than a refactor of either — same
 * reasoning both of those already give in their own docblocks: each reads
 * related taxonomy data but aggregates/lays out in its own direction, and
 * keeping them independent means a change made for one's sake can never
 * disturb another's already-approved visual output. This one's topology is
 * the mirror of PathwayJourneyDiagramSimple's: that one is several
 * nutrients feeding ONE body system; this is ONE nutrient feeding several
 * body systems (a vitamin/mineral card is about a single named nutrient,
 * not a single body system).
 *
 * Three columns — Foods you eat -> this Vitamin/Mineral -> Body systems it
 * supports — matching BodySystemJourneyResolver::forNutrient()'s own data
 * shape (the mirror lookup of buildAllSimplified(), added alongside this
 * class). Foods are this person's OWN top matches for this nutrient
 * (already scored/ranked — see ReportDataBuilder::enrichNutrients()), not
 * the generic whole-catalogue list NutrientReferenceResolver builds for the
 * standalone reference page, so the diagram stays personalised like every
 * other part of this card.
 *
 * Visual language matches PathwayJourneyDiagram/PathwayJourneyDiagramSimple
 * exactly (thin capped-width links, white label chips, small identity
 * dots, the same strength-driven colour/width ramp) so all three journeys
 * read as one family even though each is independently implemented.
 */
final class NutrientJourneyDiagram
{
    /** Foods shown in the left column — same display-only cap the other
     *  two journey diagrams use on top of whatever the caller already
     *  trimmed its list to. */
    private const MAX_FOODS = 5;

    /** Body systems shown in the right column — a nutrient with mechanism
     *  links into many systems (e.g. a widely-acting vitamin) would
     *  otherwise draw a cluttered fan of nodes; this keeps only the
     *  strongest few, same reasoning as PathwayJourneyDiagramSimple's own
     *  MAX_NUTRIENTS cap. */
    private const MAX_SYSTEMS = 5;

    private const COLUMN_X = [
        'food'     => 14,
        'nutrient' => 460,
        'system'   => 790,
    ];

    // Matches PathwayJourneyDiagramSimple's own width — this diagram's
    // final column is also a body system name, so it needs the same room
    // for the longest one in the catalogue ("Brain & Nervous System").
    private const CANVAS_WIDTH = 980;
    private const ROW_HEIGHT = 46;
    private const TOP_PADDING = 30;
    private const BOTTOM_PADDING = 20;

    private const LINK_WIDTH_MIN = 2.0;
    private const LINK_WIDTH_MAX = 6.5;
    private const LINK_MIX_MIN = 18.0;
    private const LINK_MIX_MAX = 88.0;

    /**
     * @param array $nutrient {name, evidence, evidenceSource} — this
     *                        card's own enriched nutrient row (see
     *                        ReportDataBuilder::enrichNutrients()); only
     *                        these three keys are read.
     * @param array $foods list<array{id: string, name: string, score:
     *                     float}> — this person's own top food matches for
     *                     this nutrient, already ranked (typically
     *                     $item['foods'] as-is).
     * @param array $bodySystems list<array{id: string, name: string,
     *                           weight: float}> — BodySystemJourneyResolver::
     *                           forNutrient()'s own return shape.
     * @param array{primary:string,primaryHover:string,primarySoft:string,accent:string,surface:string,border:string,text:string,textMuted:string}|null $palette
     *                           Same PDF-mode switch as the other two
     *                           journey diagrams — see PathwayJourneyDiagram's
     *                           own docblock for the full reasoning. Null
     *                           (the default) is the web behaviour (CSS
     *                           var()/color-mix(), wrapped in the full
     *                           .pathway-journey-diagram block); a palette
     *                           switches to a bare, literally-coloured
     *                           <svg> only, for base64-embedding in a PDF.
     */
    public static function render(array $nutrient, array $foods, array $bodySystems, ?array $palette = null): string
    {
        $foods = array_slice($foods, 0, self::MAX_FOODS);
        $bodySystems = array_slice($bodySystems, 0, self::MAX_SYSTEMS);

        if (empty($foods) || empty($bodySystems)) {
            return '';
        }

        $nutrientName = (string) ($nutrient['name'] ?? '');

        // ---- shared strength domain across every link (food scores and
        // system weights alike), so colour/width mean the same thing at
        // every stage of the chain — same approach the other two journey
        // diagrams use. ----
        $allStrengths = [];
        foreach ($foods as $food) {
            $allStrengths[] = (float) ($food['score'] ?? 0);
        }
        foreach ($bodySystems as $system) {
            $allStrengths[] = (float) ($system['weight'] ?? 0);
        }

        $minS = min($allStrengths);
        $maxS = max($allStrengths);
        if ($maxS <= $minS) {
            $maxS = $minS + 1.0; // flat data — avoid a divide-by-zero, everything renders at the same mid strength
        }

        $foodY = self::columnPositions(count($foods));
        $nutrientY = self::columnPositions(1);
        $systemY = self::columnPositions(count($bodySystems));

        $maxRows = max(count($foods), count($bodySystems), 1);
        $height = self::TOP_PADDING + self::BOTTOM_PADDING + max(1, $maxRows - 1) * self::ROW_HEIGHT + self::ROW_HEIGHT;

        $svgRootAttrs = $palette === null
            ? 'class="pathway-journey-svg" viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '"'
            : 'viewBox="0 0 ' . self::CANVAS_WIDTH . ' ' . round($height) . '" width="' . self::CANVAS_WIDTH . '" height="' . round($height) . '"';
        $svg = '<svg ' . $svgRootAttrs . ' xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Diagram: foods leading through ' . htmlspecialchars($nutrientName, ENT_QUOTES) . ' to the body systems it supports">';

        $links = '';
        $nodes = '';

        // food -> nutrient links
        foreach ($foods as $i => $food) {
            $links .= self::renderLink(
                self::COLUMN_X['food'] + 8, $foodY[$i],
                self::COLUMN_X['nutrient'] - 8, $nutrientY[0],
                (float) ($food['score'] ?? 0), $minS, $maxS, $palette
            );
        }

        // nutrient -> system links
        foreach ($bodySystems as $i => $system) {
            $links .= self::renderLink(
                self::COLUMN_X['nutrient'] + 8, $nutrientY[0],
                self::COLUMN_X['system'] - 8, $systemY[$i],
                (float) ($system['weight'] ?? 0), $minS, $maxS, $palette
            );
        }

        // ---- nodes (drawn after links so chips sit on top) ----
        foreach ($foods as $i => $food) {
            $nodes .= self::renderNode(self::COLUMN_X['food'], $foodY[$i], (string) ($food['name'] ?? ''), 'food', $palette);
        }
        $nodes .= self::renderNode(self::COLUMN_X['nutrient'], $nutrientY[0], $nutrientName, 'nutrient', $palette);
        foreach ($bodySystems as $i => $system) {
            $nodes .= self::renderNode(self::COLUMN_X['system'], $systemY[$i], (string) ($system['name'] ?? ''), 'system', $palette);
        }

        $svg .= $links . $nodes . '</svg>';

        // PDF mode: bare SVG only, same convention as the other two journey diagrams.
        if ($palette !== null) {
            return $svg;
        }

        $evidence = htmlspecialchars((string) ($nutrient['evidence'] ?? ''), ENT_QUOTES);
        $evidenceSource = htmlspecialchars((string) ($nutrient['evidenceSource'] ?? ''), ENT_QUOTES);
        $evidenceTag = $evidence !== ''
            ? '<span class="pathway-journey-evidence-tag">Research strength: ' . $evidence . ($evidenceSource !== '' ? ' — Draws on: ' . $evidenceSource : '') . '</span>'
            : '';

        return '
                <div class="pathway-journey-diagram">
                    <div class="pathway-journey-col-labels">
                        <span>Foods you eat</span>
                        <span>' . htmlspecialchars($nutrientName) . '</span>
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
                        ' . $evidenceTag . '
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

        // 'nutrient' plays the same "emphasis" role 'mechanism' plays in
        // PathwayJourneyDiagram (the single, always-emphasised middle
        // node); 'compound'-style muted styling has no equivalent here
        // since this diagram has no compound column.
        $isEmphasis = $type === 'nutrient' || $type === 'system';
        $chipFill = $isEmphasis ? $palette['primarySoft'] : $palette['surface'];
        $chipStroke = $isEmphasis ? $palette['primarySoft'] : $palette['border'];
        $dotFill = match ($type) {
            'nutrient', 'system' => $palette['primary'],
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
