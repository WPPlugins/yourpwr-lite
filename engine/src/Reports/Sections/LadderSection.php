<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\IconLibrary;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "ladder" chart — a restyled reimagining of the older banded/tiered
 * body-system graphic several consultants already show their own clients
 * (Simon's screenshot: four stacked support bands, orange, with a scored
 * marker per body system). Consultants who are used to that visual asked
 * for something they still recognise, so this keeps the same idea — one
 * vertical track per body system, banded into four support tiers, with a
 * marker showing where that system's score lands — but restyled with the
 * report's own theme colours instead of the original's fixed orange, so
 * it re-themes correctly under all four report themes.
 *
 * Deliberately shown in BOTH the "Highlights only" and "Full detail" view
 * modes (Simon's explicit call) rather than being hidden by the detail
 * toggle like the deeper analysis sections — this is the chart consultants
 * already talk their clients through, so it stays visible regardless of
 * which of those two modes a prospect lands on. See ReportBuilder for how
 * the pwb-detail-only class is used for the sections that DO get hidden.
 *
 * The THIRD mode, "Super Simple" (added 29 Sep 2026), is the one exception:
 * it replaces this ladder — along with the rest of the classic dashboard —
 * with its own large "Map of Your Results" wheel instead, precisely
 * because consultants found even this restyled chart too "science
 * looking" for some clients. See DashboardSection::renderSuperSimple() and
 * .pwb-classic-dashboard in pwb.css for how that mode hides this section.
 *
 * Rendered by, and positioned inside, DashboardSection itself (directly
 * under its "A quick read of where you stand today" intro, full width,
 * ahead of the card grid below — Simon's own placement call) rather than
 * as its own top-level report-section: this returns just the inner
 * card, no <section>/<h2> of its own, so DashboardSection can slot it
 * straight in without a second competing heading.
 *
 * Fed straight from the dashboard's own heatMap data (same
 * id/name/score/top shape DashboardSection::renderHeatMap() already
 * uses) rather than a new data shape, so there's nothing new for
 * ReportDataBuilder to compute.
 */
class LadderSection
{
    /**
     * Support bands, ordered top (needs most support) to bottom (needs
     * least) to match the legend's reading order. Scores in this system
     * run 0-100, higher meaning "your answers suggest this system could
     * benefit from more dietary support" (see the heat grid's own
     * caption) — so the highest scores sit in the top band here, exactly
     * as they did in the original 0-12 graphic.
     *
     * The labels say what to DO, not how the person is doing (Simon, Oct 2026:
     * "it's about advice, not judgement"), so there is no grade in them.
     *
     * Colour stays a single hue (--primary) at four intensities via
     * color-mix() rather than reaching for --accent — this project's own
     * convention (see pwb.css's THEMES comment) reserves accent
     * for decorative touches and keeps every score/heat encoding, this
     * one included, to one hue so "more colour = more support needed"
     * means the same thing everywhere it appears in the report.
     */
    private const BANDS = [
        ['label' => 'Start here', 'min' => 75, 'mix' => '85%'],
        ['label' => 'Worth working on', 'min' => 50, 'mix' => '55%'],
        ['label' => 'Keep going', 'min' => 25, 'mix' => '30%'],
        ['label' => 'Maintain', 'min' => 0, 'mix' => '12%'],
    ];

    /**
     * The band (label + color-mix intensity) a given 0-100 score falls
     * into — pulled out of BANDS above so other sections can colour and
     * label a score exactly the way the ladder itself does, rather than
     * inventing a second "what does this score mean" vocabulary. First
     * user: DashboardSection's "Super Simple" wheel and its per-system
     * zoom cards (added 29 Sep 2026), which needed the same four bands
     * this chart already uses.
     *
     * @return array{label: string, mix: string}
     */
    public static function bandFor(int $score): array
    {
        foreach (self::BANDS as $band) {
            if ($score >= $band['min']) {
                return ['label' => $band['label'], 'mix' => $band['mix']];
            }
        }

        // Unreachable — the last band's min is 0 and $score is never
        // negative — kept only so this has a guaranteed return value.
        return self::BANDS[count(self::BANDS) - 1];
    }

    public function render(array $heatMap): string
    {
        if (empty($heatMap)) {
            return '';
        }

        $legend = '';
        foreach (self::BANDS as $band) {
            $legend .= '
                        <div class="ladder-legend-row">
                            <span class="ladder-legend-swatch" style="background:color-mix(in srgb, var(--primary) ' . $band['mix'] . ', var(--surface))"></span>
                            <span class="ladder-legend-label">' . htmlspecialchars($band['label']) . '</span>
                        </div>';
        }

        $columns = '';
        foreach ($heatMap as $cell) {
            $columns .= $this->renderColumn($cell);
        }

        return '
                <div class="ladder-block">
                    <div class="dashboard-card-label">Your Wellness Ladder</div>
                    <p class="dashboard-card-caption">The same body systems shown as a tiered ladder — the higher a marker sits, the more support your answers suggest that system could use right now.</p>
                    <div class="ladder-card">
                        <div class="ladder-legend">' . $legend . '
                        </div>
                        <div class="ladder-columns">' . $columns . '
                        </div>
                    </div>
                </div>';
    }

    private function renderColumn(array $cell): string
    {
        $score = max(0, min(100, (int) ($cell['score'] ?? 0)));
        $icon = !empty($cell['id']) ? IconLibrary::render($cell['id'], 'pwb-icon ladder-column-icon') : '';
        $topClass = !empty($cell['top']) ? ' ladder-column-top' : '';

        $bands = '';
        foreach (self::BANDS as $band) {
            $bands .= '<div class="ladder-track-band" style="background:color-mix(in srgb, var(--primary) ' . $band['mix'] . ', var(--surface))"></div>';
        }

        return '
                    <div class="ladder-column' . $topClass . '">
                        <div class="ladder-track">
                            ' . $bands . '
                            <div class="ladder-marker" style="bottom:' . $score . '%">
                                <span class="ladder-marker-score">' . $score . '</span>
                            </div>
                        </div>
                        <div class="ladder-column-icon-wrap">' . $icon . '</div>
                        <div class="ladder-column-name">' . htmlspecialchars($cell['name'] ?? '') . '</div>
                    </div>';
    }
}
