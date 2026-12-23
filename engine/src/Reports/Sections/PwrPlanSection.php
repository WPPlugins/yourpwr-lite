<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\ReportStyle;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Your PWR Score" and "PWR Boosts" (4 Oct 2026, from the approved concept
 * boards): the person-level plan score as a hero number, how well the plan
 * covers each of their body-system priorities, and the foods that would lift
 * the score most, each with the pathways it adds and the evidence behind them.
 *
 * Both the score and every boost are free on Lite: showing someone what one
 * more food does to their score is what sells the product, so this section
 * has no licence check.
 *
 * Reads $reportData['pwr'] (see YourPWR\Scoring\PwrScore); renders nothing when
 * that is missing, e.g. a report generated before the PWR Score existed.
 * Escaping is htmlspecialchars, not esc_*, because this class also runs in
 * the standalone engine build with no WordPress functions.
 */
class PwrPlanSection
{
    public const SMALL_PRINT = 'Potential benefits, based on published nutrition research. A guide to food choice, not medical advice.';

    private const SCORE_PRINT = 'The PWR Score is a guide to food choice, not a diagnosis or medical advice. Potential benefits are based on published nutrition research.';

    public function render(array $reportData): string
    {
        $pwr = $reportData['pwr'] ?? null;

        if (!is_array($pwr) || empty($pwr['planScore'])) {
            return '';
        }

        $score = (int) $pwr['planScore'];
        $band = $pwr['planBand'] ?? ['key' => 'supportive', 'label' => 'Supportive'];
        $foodCount = count($pwr['planFoodIds'] ?? []);
        $systems = $pwr['systems'] ?? [];
        $scope = $reportData['scope'] ?? [];

        $builtFrom = '';
        if (!empty($scope['bodySystems']) && !empty($scope['mechanisms'])) {
            $compounds = (int) ($scope['bioactives'] ?? 0) + (int) ($scope['nutrients'] ?? 0);
            $builtFrom = 'Built from ' . (int) $scope['bodySystems'] . ' body systems, '
                . (int) $scope['mechanisms'] . ' biological pathways'
                . ($compounds > 0 ? ' and ' . $compounds . ' food compounds' : '')
                . ', and weighted to your own priorities.';
        }

        $bandLabel = (string) $band['label'];

        // A report with the interactive ten-food plan (see PlanFoodsSection) carries its
        // boosts there, so here the score and the coverage are the whole section, in the
        // same layout in every reading mode, and the page's script keeps them current as
        // the visitor ticks and swaps foods.
        if (is_array($pwr['model'] ?? null)) {
            return '
        <section class="report-section pwr-plan-section" id="pwr-score">

            <h2>' . ReportStyle::text('heading.title') . '</h2>

            <p class="section-intro">' . ReportStyle::text('heading.intro') . '</p>

            <div class="pwr-plan-grid">

                <div class="dashboard-card pwr-score-card">'
                    . $this->renderScoreCore($score, $band, $foodCount, count($systems), true) .
                    ($builtFrom !== '' ? '
                    <p class="pwr-score-built">' . htmlspecialchars($builtFrom) . '</p>' : '') . '
                </div>

                <div class="dashboard-card pwr-coverage-card">
                    <div class="pwr-eyebrow">How much of each priority is covered</div>
                    <ul class="pwr-coverage-list">' . $this->renderCoverage($systems, true) . '
                    </ul>'
                    . $this->renderOpportunity($pwr['opportunity'] ?? null) . '
                </div>

            </div>

            <p class="pwr-small-print">' . htmlspecialchars(self::SCORE_PRINT) . '</p>

        </section>';
        }

        // Two layouts of the same data, both in the DOM, with the
        // reading-mode body class deciding which one shows (the same approach
        // the rest of the report uses, so switching mode is instant):
        //   Full detail   .pwb-detail-only         score and coverage cards, then
        //                                          the full boost cards
        //   Super Simple  .pwb-super-simple-only   the score and coverage alone,
        //                                          full width
        // (Simon's call, 5 Oct 2026; the middle "Top Highlights" layout was
        // removed on 28 Oct 2026.)
        $html = '
        <section class="report-section pwr-plan-section" id="pwr-score">

            <h2>Your PWR Score</h2>

            <p class="section-intro">One number for your whole plan. It rises as the foods you choose cover more of your body-system priorities, weighted by how much each one matters to you. A second food doing the same job barely moves it.</p>
';

        // The Full Details layout (score and coverage cards, then the boost cards)
        // belongs to the full-detail report, which the Lite plugin does not include.

        $html .= '
            <div class="pwb-super-simple-only pwr-mode-simple">

                <div class="dashboard-card pwr-simple-card">'
                    . $this->renderScoreCore($score, $band, $foodCount, count($systems)) . '
                    <div class="pwr-eyebrow pwr-pair-subhead">How well your plan covers each priority</div>
                    <ul class="pwr-coverage-list pwr-coverage-list--wide">' . $this->renderCoverage($systems) . '
                    </ul>'
                    . $this->renderSimpleTeaser($pwr['boosts'] ?? []) . '
                </div>

            </div>

            <p class="pwr-small-print">' . htmlspecialchars(self::SCORE_PRINT) . '</p>

        </section>';

        return $html;
    }

    /**
     * The hero number, band, meter and one-line basis shared by both
     * layouts, so the score reads the same wherever it appears.
     */
    private function renderScoreCore(int $score, array $band, int $foodCount, int $systemCount, bool $interactive = false): string
    {
        $pct = rtrim(rtrim(number_format(max(0, min(100, $score / 10)), 1, '.', ''), '0'), '.') ?: '0';

        // No grade or band word anywhere (Simon, Oct 2026: "it's about advice,
        // not judgement"): just the number, its scale and what it is based on.
        // With the interactive plan the headline is TODAY's score, which starts
        // at zero; the page script fills it in. Until it does (and for a
        // visitor without JavaScript) the card shows the projected figure,
        // labelled as such, so it is never a bare zero with nothing to act on.
        if ($interactive) {
            return '
                    <div class="pwr-eyebrow" data-pwr-live="eyebrow">Projected score with your ' . ($foodCount === 10 ? 'ten' : $foodCount) . ' foods</div>
                    <div class="pwr-score-row">
                        <div class="pwr-score-number" data-pwr-live="score">' . $score . '</div>
                        <span class="pwr-score-of">out of 1000</span>
                    </div>
                    <div class="pwr-meter" role="img" aria-label="PWR Score ' . $score . ' out of 1000">
                        <div class="pwr-meter-ghost" data-pwr-live="ghost" style="width:' . $pct . '%"></div>
                        <div class="pwr-meter-fill" data-pwr-live="meter" style="width:' . $pct . '%"></div>
                    </div>
                    <div class="pwr-meter-scale"><span>0</span><span>1000</span></div>
                    <p class="pwr-score-basis" data-pwr-live="basis">Based on your ' . $foodCount . ' foods and your ' . $systemCount . ' body-system priorities.</p>
                    <div class="pwr-projected" data-pwr-live="projected-box" hidden>
                        <div><span class="pwr-projected-l">Projected if you ate all ' . ($foodCount === 10 ? 'ten' : $foodCount) . '</span><b class="pwr-projected-v" data-pwr-live="projected">' . $score . '</b></div>
                        <button type="button" class="pwr-btn pwr-btn--quiet" data-pwr="preview" aria-pressed="false">Preview all ' . ($foodCount === 10 ? 'ten' : $foodCount) . '</button>
                    </div>';
        }

        return '
                    <div class="pwr-eyebrow">Your PWR Plan Score</div>
                    <div class="pwr-score-row">
                        <div class="pwr-score-number" data-pwr-live="score">' . $score . '</div>
                        <span class="pwr-score-of">out of 1000</span>
                    </div>
                    <div class="pwr-meter" role="img" aria-label="PWR Plan Score ' . $score . ' out of 1000">
                        <div class="pwr-meter-fill" data-pwr-live="meter" style="width:' . $pct . '%"></div>
                    </div>
                    <div class="pwr-meter-scale"><span>0</span><span>1000</span></div>
                    <p class="pwr-score-basis" data-pwr-live="basis">Based on your ' . $foodCount . ' foods and your ' . $systemCount . ' body-system priorities.</p>';
    }

    /**
     * Super Simple keeps boosts out of the way but leaves a way in: one line
     * naming the biggest boost, with a button across to the boosts in Full Details.
     */
    private function renderSimpleTeaser(array $boosts): string
    {
        if ($boosts === []) {
            return '';
        }

        $b = $boosts[0];

        return '
                    <div class="pwr-simple-teaser">
                        <p><strong>Biggest boost:</strong> add ' . htmlspecialchars((string) $b['name']) . ', <strong>+' . (int) $b['gain'] . ' points</strong>.</p>
                    </div>';
    }

    private function pct(int $points): string
    {
        return rtrim(rtrim(number_format(max(0, min(100, $points / 10)), 1, '.', ''), '0'), '.') ?: '0';
    }

    private function renderCoverage(array $systems, bool $interactive = false): string
    {
        $rows = '';

        foreach ($systems as $s) {
            $coverage = (int) $s['coverage'];
            $ghost = $interactive ? '<span class="pwr-coverage-ghost" style="width:' . $coverage . '%"></span>' : '';
            $rows .= '
                        <li class="pwr-coverage-row" data-pwr-sys="' . htmlspecialchars((string) ($s['id'] ?? '')) . '">
                            <span class="pwr-coverage-priority" title="Your priority for this system">' . (int) $s['priority'] . '</span>
                            <span class="pwr-coverage-name">' . htmlspecialchars((string) $s['name']) . '</span>
                            <span class="pwr-coverage-bar">' . $ghost . '<span class="pwr-coverage-fill" style="width:' . $coverage . '%"></span></span>
                            <span class="pwr-coverage-pct">' . $coverage . '%</span>
                        </li>';
        }

        return $rows;
    }

    private function renderOpportunity(?array $opportunity): string
    {
        if ($opportunity === null) {
            return '';
        }

        return '
                    <p class="pwr-opportunity"><strong>Biggest opportunity: ' . htmlspecialchars((string) $opportunity['name']) . '.</strong> Your ten foods would cover ' . (int) $opportunity['coverage'] . '% of it, and it is priority ' . (int) $opportunity['priority'] . ' for you.</p>';
    }

}
