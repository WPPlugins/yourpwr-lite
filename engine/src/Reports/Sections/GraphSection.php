<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\IconLibrary;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "Graph" view of the Super Simple results map (Nov 2026): the same body systems and scores as
 * the wheel, drawn as one column per system, banded into the four support bands, with a card for
 * each system underneath. It is an option next to the wheel, not a replacement: DashboardSection
 * puts a "Wheel | Graph" switch above the two, and the site setting says which one opens first.
 *
 * It exists because people who were used to the older banded results chart (nine columns, a
 * rating band down the side, the rating for each system listed below) asked for something they
 * recognise, and the wheel replaces that chart in Super Simple. Everything new in the report
 * (the PWR Score, the ten foods, the plate) sits underneath, unchanged.
 *
 * Fed by the same radarSystems list as the wheel, and bands from LadderSection::bandFor(), so a
 * score means the same thing in both views. Nothing here changes a score.
 *
 * A column is 20 cells of 5 points each, filled from the bottom up to the score, so the four
 * bands (0-24, 25-49, 50-74, 75-100) are five cells each. Colour is one hue (--primary) at
 * different strengths, as everywhere else in the report, so it re-themes with the report.
 */
class GraphSection
{
    /**
     * Band tints for the track, top (most support) to bottom, as a percentage of --primary mixed
     * into the surface. Lighter than the ladder's, because the filled cells draw in solid
     * --primary on top of them.
     */
    private const TINTS = ['75' => '34%', '50' => '24%', '25' => '15%', '0' => '7%'];

    /**
     * @param array<int, array<string, mixed>>  $systems the radarSystems list the wheel uses
     * @param array<string, array<string, mixed>> $detail  body-system id => the report's full entry (pathways)
     */
    public function render(array $systems, array $detail = []): string
    {
        $systems = array_values($systems);

        if ($systems === []) {
            return '';
        }

        $bands = [
            ['min' => 75, 'label' => 'Start here'],
            ['min' => 50, 'label' => 'Worth working on'],
            ['min' => 25, 'label' => 'Keep going'],
            ['min' => 0, 'label' => 'Maintain'],
        ];

        $legend = '';
        foreach ($bands as $b) {
            $legend .= '<div class="pwb-gr-band" style="--tint:color-mix(in srgb, var(--primary) ' . self::TINTS[(string) $b['min']] . ', var(--surface))"><span>' . htmlspecialchars($b['label']) . '</span></div>';
        }

        $heads = '';
        $scores = '';
        $tracks = '';
        $cards = '';

        foreach ($systems as $i => $system) {
            $systemId = (string) ($system['id'] ?? '');
            $safeId = $systemId !== '' ? $systemId : ('x' . $i);
            $score = max(0, min(100, (int) ($system['score'] ?? 0)));
            $cells = (int) ceil($score / 5);
            $band = LadderSection::bandFor($score);
            $name = (string) ($system['name'] ?? '');
            $shortName = trim(str_replace(' System', '', $name));
            $icon = $systemId !== '' ? IconLibrary::render($systemId, 'pwb-icon pwb-gr-icon-svg') : '';
            $anchor = 'pwb-gr-card-' . htmlspecialchars($safeId, ENT_QUOTES);
            $label = htmlspecialchars($name, ENT_QUOTES) . ', ' . $score . ' out of 100, ' . htmlspecialchars($band['label'], ENT_QUOTES);

            $heads .= '<a class="pwb-gr-head" href="#' . $anchor . '" data-pwb-gr="' . $anchor . '" aria-label="' . $label . '">'
                . '<span class="pwb-gr-icon">' . $icon . '</span><span class="pwb-gr-name">' . htmlspecialchars($shortName) . '</span></a>';
            $scores .= '<div class="pwb-gr-score">' . $score . '</div>';
            $tracks .= '<a class="pwb-gr-track" href="#' . $anchor . '" data-pwb-gr="' . $anchor . '" tabindex="-1" aria-hidden="true">'
                . '<span class="pwb-gr-fill" style="height:' . ($cells * 5) . '%"></span></a>';

            $pathItems = '';
            foreach (array_slice($detail[$systemId]['topMechanisms'] ?? [], 0, 3) as $mech) {
                $text = trim((string) ($mech['plainEnglish'] ?? ''));
                $text = $text !== '' ? $text : trim((string) ($mech['name'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $pathItems .= '<li><span>' . htmlspecialchars($text, ENT_QUOTES) . '</span>' . JourneyMapSection::scienceLink((string) ($mech['mechanismId'] ?? '')) . '</li>';
            }

            $cards .= '
                    <details class="pwb-gr-card" id="' . $anchor . '">
                        <summary>
                            <span class="pwb-gr-card-icon" style="background:color-mix(in srgb, var(--primary) ' . $band['mix'] . ', var(--surface))">' . $icon . '</span>
                            <span class="pwb-gr-card-title"><strong>' . htmlspecialchars($name) . '</strong><em>' . htmlspecialchars($band['label']) . ' &middot; ' . $score . '/100</em></span>
                            <span class="pwb-gr-card-plus" aria-hidden="true"></span>
                        </summary>
                        <div class="pwb-gr-card-body">
                            <p>' . htmlspecialchars((string) ($system['summary'] ?? '')) . '</p>'
                . ($pathItems !== '' ? '<p class="pwb-gr-card-sub">What is behind this score</p><ul class="pwb-ss-zoom-paths">' . $pathItems . '</ul>' : '')
                . '
                        </div>
                    </details>';
        }

        $n = count($systems);
        $js = '(function(){var r=document.querySelector(".pwb-gr");if(!r)return;r.addEventListener("click",function(e){var a=e.target.closest("[data-pwb-gr]");if(!a)return;var c=document.getElementById(a.getAttribute("data-pwb-gr"));if(!c)return;e.preventDefault();c.open=true;c.scrollIntoView({behavior:"smooth",block:"center"});});})();';

        return '
                    <div class="pwb-gr" style="--n:' . $n . '">
                        <div class="pwb-gr-chart">
                            <div class="pwb-gr-corner"></div>
                            <div class="pwb-gr-heads">' . $heads . '</div>
                            <div class="pwb-gr-bands">' . $legend . '</div>
                            <div class="pwb-gr-cols">
                                <div class="pwb-gr-scores">' . $scores . '</div>
                                <div class="pwb-gr-tracks">' . $tracks . '</div>
                            </div>
                        </div>
                        <p class="pwb-gr-hint">Each column fills towards the top as a system could use more support. Tap a column or a card for what is behind the score.</p>
                        <div class="pwb-gr-cards">' . $cards . '
                        </div>
                    </div>
                    ' . (class_exists('\YourPWR_Assets') ? \YourPWR_Assets::script($js) : (function_exists('wp_get_inline_script_tag') ? wp_get_inline_script_tag($js) : ''));
    }
}
