<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\FoodAvatars;
use YourPWR\Reports\ReportStyle;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Your map" (the second chapter of the Super Simple journey, Oct 2026):
 * the person's three biggest priorities, each as one card that runs from the
 * body system, to the pathways behind it in plain words, to the foods that do the
 * most for that system on its own.
 *
 * The foods are drawn by assets/js/pwr-plan.js from the plan model (they are the
 * single foods that cover most of THIS system), so they always agree with the
 * ten-food plan and the score below. The markup here carries a plain list
 * built from the report's own per-system foods as the starting point and for a
 * visitor without JavaScript.
 *
 * Super Simple only: Full Details has the same journey step as the fuller
 * Wellness Priorities cards (BodySystemsSection), which carry the same
 * per-system food hook.
 *
 * Escaping is htmlspecialchars, not esc_*, because this class also runs in the
 * standalone engine build with no WordPress functions.
 */
class JourneyMapSection
{
    private const CARDS = 3;

    public function render(array $reportData): string
    {
        $systems = array_values($reportData['bodySystems'] ?? []);

        if ($systems === []) {
            return '';
        }

        $cards = '';
        foreach (array_slice($systems, 0, self::CARDS) as $i => $system) {
            $cards .= $this->renderCard($system, $i + 1);
        }

        return '
        <section class="report-section pwr-map-section pwb-super-simple-only" id="pwr-map" aria-labelledby="pwr-map-h">

            <h2 id="pwr-map-h">' . ReportStyle::text('journey.title') . '</h2>

            <p class="section-intro">' . ReportStyle::text('journey.intro') . '</p>

            <p class="pwr-map-live" data-pwr-maplive role="status" aria-live="polite" hidden></p>

            <div class="pwr-map-cards">' . $cards . '
            </div>

        </section>';
    }

    private function renderCard(array $system, int $rank): string
    {
        $id = htmlspecialchars((string) ($system['id'] ?? ''), ENT_QUOTES);
        $name = htmlspecialchars((string) ($system['name'] ?? ''), ENT_QUOTES);

        $paths = '';
        $mechIds = [];
        foreach (array_slice($system['topMechanisms'] ?? [], 0, 3) as $m) {
            if (($m['mechanismId'] ?? '') !== '') {
                $mechIds[] = (string) $m['mechanismId'];
            }
            $plain = trim((string) ($m['plainEnglish'] ?? ''));
            $formal = trim((string) ($m['name'] ?? ''));
            if ($plain === '' && $formal === '') {
                continue;
            }
            $science = self::scienceLink((string) ($m['mechanismId'] ?? ''));

            // Practitioner style: the formal pathway name leads, with its research strength and
            // where it draws on; the plain-English line follows. The same facts as the default
            // style, in the other order and with the rating on show.
            if (ReportStyle::isPractitioner() && $formal !== '') {
                $strength = trim((string) ($m['evidence'] ?? ''));
                $source = trim((string) ($m['evidenceSource'] ?? ''));
                $paths .= '
                    <li class="pwr-map-path pwr-map-path--lead">
                        <span class="pwr-map-path-lead">' . htmlspecialchars($formal, ENT_QUOTES) . '</span>'
                    . ($plain !== '' ? '<span class="pwr-map-path-plain">' . htmlspecialchars($plain, ENT_QUOTES) . '</span>' : '')
                    . ($strength !== '' ? '<span class="pwr-map-path-strength">Research strength: ' . htmlspecialchars($strength, ENT_QUOTES) . ($source !== '' ? ' &mdash; draws on ' . htmlspecialchars($source, ENT_QUOTES) : '') . '</span>' : '')
                    . ($science !== '' ? $science : '') . '
                    </li>';
                continue;
            }

            $paths .= '
                    <li class="pwr-map-path">
                        <span class="pwr-map-path-plain">' . htmlspecialchars($plain !== '' ? $plain : $formal, ENT_QUOTES) . '</span>'
                . ($plain !== '' && $formal !== '' ? '<span class="pwr-map-path-formal">' . htmlspecialchars($formal, ENT_QUOTES) . '</span>' : '')
                . ($science !== '' ? $science : '') . '
                    </li>';
        }

        $chips = '';
        foreach (array_slice($system['topFoods'] ?? [], 0, 4) as $food) {
            $fid = (string) ($food['id'] ?? '');
            $icon = $fid !== '' ? '<span class="food-group-icon">' . FoodAvatars::render($fid) . '</span>' : '';
            $chips .= $fid !== ''
                ? '<button type="button" class="body-food-chip body-food-chip-clickable" data-pwb-food-info="' . htmlspecialchars($fid, ENT_QUOTES) . '">' . $icon . htmlspecialchars((string) $food['name'], ENT_QUOTES) . '<span class="info-icon">ⓘ</span></button>'
                : '<span class="body-food-chip">' . htmlspecialchars((string) $food['name'], ENT_QUOTES) . '</span>';
        }

        $summary = trim((string) ($system['summary'] ?? ''));

        // The picture (Nov 2026): body system, then the pathways behind it, then the foods that
        // supply them, joined by lines. pwr-plan.js draws it from the plan model, so the lines
        // are the same food-to-pathway strengths that make up the score, and they redraw when a
        // food is ticked. Empty (and hidden) until then: without JavaScript the plain words and
        // the food chips below are the whole card.
        $flow = $mechIds !== []
            ? '
                    <div class="pwr-flow" data-pwr-flow="' . $id . '" data-pwr-mechs="' . htmlspecialchars(implode(',', $mechIds), ENT_QUOTES) . '" hidden></div>'
            : '';

        // Full Details is a Pro reading mode: Lite has no link across to it.
        $fullLink = '';

        return '
                <article class="dashboard-card pwr-map-card" data-pwr-map="' . $id . '">
                    <div class="pwr-map-head">
                        <span class="pwr-map-rank" aria-label="Priority ' . $rank . '">' . $rank . '</span>
                        <h3>' . $name . '</h3>
                    </div>'
            . ($summary !== '' ? '
                    <p class="pwr-map-summary">' . htmlspecialchars($summary, ENT_QUOTES) . '</p>' : '')
            . $flow
            . ($paths !== '' ? '
                    <details class="pwr-map-words" open>
                        <summary class="pwr-map-label">' . ReportStyle::text('journey.words') . '</summary>
                        <ul class="pwr-map-paths">' . $paths . '
                        </ul>
                    </details>' : '') . '
                    <div class="pwr-map-label" data-pwr-foods-label>Best foods for your ' . $name . '</div>
                    <div class="body-food-row pwr-map-foods" data-pwr-sysfoods="' . $id . '" data-pwr-n="4">' . $chips . '</div>
' . $fullLink . '
                </article>';
    }

    /**
     * "See the science" for a pathway: a link to its page (the plain-English pathway page, else its entry
     * in the Evidence Library), when the site has one set up (Simon, Oct 2026: link to the evidence
     * wherever we can). The library gives every pathway an #ev-<id> anchor. Empty
     * when there is no library page, as in the standalone engine build.
     */
    public static function scienceLink(string $mechanismId, string $label = ''): string
    {
        if ($label === '') {
            $label = ReportStyle::text('journey.science');
        }

        if ($mechanismId === '') {
            return '';
        }

        // The plain-English pathway page comes first when the site has one (Nov 2026): it explains the
        // pathway and leads on to the evidence behind it.
        $target = '';
        if (class_exists('YourPWR_Reference_Pages') && method_exists('YourPWR_Reference_Pages', 'pathway_url')) {
            $target = \YourPWR_Reference_Pages::pathway_url($mechanismId);
        }

        // Otherwise the entry's own Evidence Library page, or the old anchor on the library page.
        if ($target === '' && class_exists('YourPWR_Settings') && method_exists('YourPWR_Settings', 'evidence_library_url')) {
            $url = \YourPWR_Settings::evidence_library_url();
            if ($url !== '') {
                $target = $url . '#ev-' . strtolower($mechanismId);
                if (method_exists('YourPWR_Settings', 'evidence_entry_url')) {
                    $entryUrl = \YourPWR_Settings::evidence_entry_url($mechanismId);
                    if ($entryUrl !== '') {
                        $target = $entryUrl;
                    }
                }
            }
        }

        if ($target === '') {
            return '';
        }

        return '<a class="mechanism-science-link" href="' . htmlspecialchars($target, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($label, ENT_QUOTES) . ' ' . ReportStyle::newTabMark() . '</a>';
    }
}
