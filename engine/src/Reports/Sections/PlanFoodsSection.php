<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\ReportStyle;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Your ten foods" (the interactive plan, Oct 2026): the ten foods that make up
 * the person's PWR plan, what each adds, how much of it is an ordinary serving,
 * and what changes when they tick what they already eat or swap a food they
 * will not eat. Below the foods sit the finishing-touch boosts and a weekly
 * suggested weekly foods list, all worked out again after every change.
 *
 * The page carries the plan model the report stored when it was generated
 * (PwrScore::exportModel) and assets/js/pwr-plan.js redoes the plan maths in the
 * browser, with PwrPlanEngine, the twin of PlanModel. Without JavaScript, and
 * for a report generated before this existed (no stored model), the section is
 * a plain list of the ten foods, or absent.
 *
 * Ticks and swaps ("Not for me") are on for every plan. The report renderer says so in
 * $reportData['planSave']['swaps'], and the script simply does not draw the swap
 * controls if a report is ever built with it off.
 *
 * Escaping is htmlspecialchars, not esc_*, because this class also runs in the
 * standalone engine build with no WordPress functions.
 */
class PlanFoodsSection
{
    /**
     * @param string $aboveBase markup placed between the score and "The base" (the plate, see ReportBuilder)
     */
    public function render(array $reportData, string $aboveBase = ''): string
    {
        $pwr = $reportData['pwr'] ?? null;
        $model = is_array($pwr) ? ($pwr['model'] ?? null) : null;

        if (!is_array($model) || empty($model['plan'])) {
            return '';
        }

        $swaps = !empty($reportData['planSave']['swaps']);
        $byId = [];
        foreach ($model['foods'] as $f) {
            $byId[(string) $f['id']] = $f;
        }

        // Plain list: what a visitor without JavaScript sees, and what the
        // interactive version replaces.
        $cards = '';
        foreach ($model['plan'] as $id) {
            $f = $byId[(string) $id] ?? null;
            if ($f === null) {
                continue;
            }
            $sv = is_array($f['sv'] ?? null) ? $f['sv'] : null;
            $cards .= '
                <article class="pwr-ten-card">
                    <div class="pwr-ten-head"><h3>' . htmlspecialchars((string) $f['n']) . '</h3><span class="pwr-ten-grp">' . htmlspecialchars((string) $f['g']) . '</span>' . (!empty($f['st']) ? '<span class="pwr-star pwr-star--lg" style="cursor:default;">&#9733; Star PWR</span>' : '') . '</div>'
                . ($sv !== null ? '<p class="pwr-ten-serve"><b>A serving:</b> ' . htmlspecialchars((string) $sv[0]) . ' (' . htmlspecialchars((string) $sv[1]) . ' ' . htmlspecialchars((string) $sv[2]) . '), ' . self::frequency((int) $sv[3]) . '.</p>' : '')
                . '
                </article>';
        }

        $boosts = '';
        foreach ($pwr['boosts'] ?? [] as $i => $b) {
            $boosts .= '<li>' . ($i === 0 ? 'Add ' : 'Then ') . htmlspecialchars((string) $b['name']) . ' (+' . (int) $b['gain'] . ')</li>';
        }

        $data = [
            'model'  => $model,
            'state'  => $reportData['planState'] ?? null,
            'save'   => $reportData['planSave'] ?? ['enabled' => false, 'swaps' => false],
            'expect' => ['score' => (int) ($pwr['planScore'] ?? 0)],
            'pdf'    => $reportData['planPdf'] ?? null,
        ];
        $hasPdf = is_array($reportData['planPdf'] ?? null);

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        $steps = $swaps
            ? '<li><b>Tick what you already eat.</b> Press &ldquo;I already eat this&rdquo; on the foods that are already part of your week. The Today bar, the score and the body systems redraw as you tick.</li>
                    <li><b>Swap what you will not eat.</b> Press &ldquo;Not for me&rdquo; on any food. You see the alternatives and what each one does to your score before you choose.</li>
                    <li><b>Everything follows.</b> The boosts and the suggested foods list are worked out again after every change, and your choices are kept on this report&rsquo;s link.</li>'
            : '<li><b>Tick what you already eat.</b> Press &ldquo;I already eat this&rdquo; on the foods that are already part of your week. The Today bar, the score and the body systems redraw as you tick.</li>
                    <li><b>See what to add.</b> The suggested foods list leaves out the foods you already eat.</li>
                    <li><b>Everything follows.</b> The boosts and the list are worked out again after every change, and your ticks are kept on this report&rsquo;s link.</li>';

        $js = '';
        foreach (['pwr-plan-engine.js', 'pwr-plan.js'] as $file) {
            $path = __DIR__ . '/../../../assets/js/' . $file;
            if (is_readable($path)) {
                $js .= \YourPWR_Assets::script((string) file_get_contents($path));
            }
        }

        return '
        <section class="report-section pwr-ten-section" id="pwr-ten" aria-labelledby="pwr-ten-h">

            <h2 id="pwr-ten-h">' . ReportStyle::text('ten.title') . '</h2>

            <p class="section-intro">' . ReportStyle::text('ten.intro', ['score' => (string) (int) ($pwr['planScore'] ?? 0)]) . '</p>

            <details class="dashboard-card pwr-how" open>
                <summary id="pwr-how-h">Build your score: change the page and the numbers redraw</summary>
                <ol>
                    ' . $steps . '
                </ol>
            </details>

            <div class="pwr-ten-strip" id="pwrStrip" role="group" aria-label="Your scores"></div>

            <div class="pwr-ten-top">
                <div class="dashboard-card" id="pwrClimb"></div>
            </div>

            ' . ($aboveBase !== '' ? '<div class="pwr-ten-plate">' . $aboveBase . '</div>' : '') . '

            <div class="pwr-ten-step pwr-ten-split">
                <div class="pwr-ten-main">
                    <div class="pwr-ten-eyebrow">The base</div>
                    <h3>Your ten foods</h3>
                    <p class="section-intro" id="pwrCardsIntro">Eat these foods regularly.</p>
                    <div class="pwr-ten-cards" id="pwrCards">' . $cards . '
                    </div>
                    <div class="pwr-ten-aside" id="pwrAside"></div>
                </div>
                <aside class="pwr-ten-side" aria-label="Body systems covered, live">
                    <div class="dashboard-card pwr-live-systems" id="pwrSystems"></div>
                </aside>
            </div>

            <div class="pwr-ten-step">
                <div class="pwr-ten-eyebrow">Optional extras</div>
                <h3 id="pwrBoostTitle">Optional extras</h3>
                <p class="section-intro" id="pwrBoostIntro">' . ($boosts !== '' ? 'These foods add a little more to your plan, if you want them.' : '') . '</p>
                <div class="pwr-ten-boosts" id="pwrBoosts">' . ($boosts !== '' ? '<ul>' . $boosts . '</ul>' : '') . '</div>
            </div>

            <div class="pwr-ten-step pwr-ten-shop">
                <div class="pwr-ten-eyebrow">Your week</div>
                <h3>Suggested things to add to your weekly foods list</h3>
                <p class="section-intro" id="pwrShopIntro"></p>
                <div class="dashboard-card pwr-shop" id="pwrShop"></div>
            </div>

            <div class="pwr-ten-foot">
                <button type="button" class="pwr-link" data-pwr="reset">Start again</button>
                <span class="pwr-ten-note" id="pwrSaved" role="status"></span>
            </div>
            ' . ($hasPdf ? '<div class="pwr-pdf-row"><button type="button" class="pwr-pdf-btn" data-pwr="pdf">Update my food plan</button><span class="pwr-pdf-hint">Downloads Your PWR Food Plan as a PDF: your ten foods, your week and your suggested weekly foods list, with your swaps and ticks as they are now.</span></div>' : '') . '

            <p class="pwr-small-print">Servings are ordinary portion sizes and how often they are typically eaten, as general guidance. They do not change your score. A guide to food choice, not medical advice.</p>

            <div class="sr-only" id="pwrLive" aria-live="polite"></div>

            ' . \YourPWR_Assets::json($json, 'pwr-plan-data') . '
            ' . $js . '

        </section>';
    }

    private static function frequency(int $perWeek): string
    {
        return match (true) {
            $perWeek >= 7 => 'every day',
            $perWeek === 1 => 'once a week',
            $perWeek === 2 => 'twice a week',
            default => $perWeek . ' times a week',
        };
    }
}
