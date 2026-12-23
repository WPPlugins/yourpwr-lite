<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Where the figures come from": a closing band for the web report that shows the breadth behind
 * the food figures (the eight national food composition tables, how many entries are cited, how
 * many published studies and reviews stand behind the foods).
 *
 * Every number is read from $scope (YourPWR\Knowledge\ScopeStats), which takes the source counts
 * from the "stats" block of knowledgebase/taxonomy/food-nutrition-facts.json, so nothing here is typed by hand. With no source
 * counts the band renders nothing rather than showing zeros.
 *
 * The flags are small inline SVG drawings (no image files, nothing to load). The PDF cannot show
 * them (Dompdf does not render SVG data URIs), so the PDF adds a plain-text line to its own scope
 * card instead; see YourPWR_PDF_Renderer::renderScopeStatsCard().
 */
final class SourcesBand
{
    /**
     * @return array<int,array{country:string,table:string,flag:string}>
     */
    public static function tables(): array
    {
        return [
        ['country' => 'United Kingdom', 'table' => 'CoFID', 'flag' => '<g transform="translate(0 0) scale(1.0000 1.0000)"><rect width="60" height="40" fill="#012169"/><path d="M0 0L60 40M60 0L0 40" stroke="#fff" stroke-width="8"/><path d="M0 0L60 40M60 0L0 40" stroke="#C8102E" stroke-width="3"/><path d="M30 0V40M0 20H60" stroke="#fff" stroke-width="13"/><path d="M30 0V40M0 20H60" stroke="#C8102E" stroke-width="8"/></g>'],
        ['country' => 'United States', 'table' => 'USDA', 'flag' => '<rect y="0.00" width="60" height="5.71" fill="#B22234"/><rect y="5.71" width="60" height="5.71" fill="#fff"/><rect y="11.43" width="60" height="5.71" fill="#B22234"/><rect y="17.14" width="60" height="5.71" fill="#fff"/><rect y="22.86" width="60" height="5.71" fill="#B22234"/><rect y="28.57" width="60" height="5.71" fill="#fff"/><rect y="34.29" width="60" height="5.71" fill="#B22234"/><rect width="25" height="22.9" fill="#3C3B6E"/><circle cx="3.0" cy="2.6" r=".75" fill="#fff"/><circle cx="7.4" cy="2.6" r=".75" fill="#fff"/><circle cx="11.8" cy="2.6" r=".75" fill="#fff"/><circle cx="16.2" cy="2.6" r=".75" fill="#fff"/><circle cx="20.6" cy="2.6" r=".75" fill="#fff"/><circle cx="3.0" cy="6.2" r=".75" fill="#fff"/><circle cx="7.4" cy="6.2" r=".75" fill="#fff"/><circle cx="11.8" cy="6.2" r=".75" fill="#fff"/><circle cx="16.2" cy="6.2" r=".75" fill="#fff"/><circle cx="20.6" cy="6.2" r=".75" fill="#fff"/><circle cx="3.0" cy="9.8" r=".75" fill="#fff"/><circle cx="7.4" cy="9.8" r=".75" fill="#fff"/><circle cx="11.8" cy="9.8" r=".75" fill="#fff"/><circle cx="16.2" cy="9.8" r=".75" fill="#fff"/><circle cx="20.6" cy="9.8" r=".75" fill="#fff"/><circle cx="3.0" cy="13.4" r=".75" fill="#fff"/><circle cx="7.4" cy="13.4" r=".75" fill="#fff"/><circle cx="11.8" cy="13.4" r=".75" fill="#fff"/><circle cx="16.2" cy="13.4" r=".75" fill="#fff"/><circle cx="20.6" cy="13.4" r=".75" fill="#fff"/>'],
        ['country' => 'Germany', 'table' => 'BLS', 'flag' => '<rect width="60" height="13.4" fill="#000"/><rect y="13.4" width="60" height="13.3" fill="#DD0000"/><rect y="26.7" width="60" height="13.3" fill="#FFCE00"/>'],
        ['country' => 'Canada', 'table' => 'CNF', 'flag' => '<rect width="60" height="40" fill="#fff"/><rect width="15" height="40" fill="#D52B1E"/><rect x="45" width="15" height="40" fill="#D52B1E"/><path d="M30 8l2.4 4.6 3-1.6-1.3 6 3.4-2.2.8 1.8 3.6-.4-2.4 4.8 1.2.9-6.6 5.4.4 2.4-6.4-1.2V33h-1.2v-3.9l-6.4 1.2.4-2.4-6.6-5.4 1.2-.9-2.4-4.8 3.6.4.8-1.8 3.4 2.2-1.3-6 3 1.6z" fill="#D52B1E"/>'],
        ['country' => 'France', 'table' => 'Ciqual', 'flag' => '<rect width="20" height="40" fill="#0055A4"/><rect x="20" width="20" height="40" fill="#fff"/><rect x="40" width="20" height="40" fill="#EF4135"/>'],
        ['country' => 'Sweden', 'table' => 'Livsmedelsverket', 'flag' => '<rect width="60" height="40" fill="#006AA7"/><rect x="18" width="7" height="40" fill="#FECC02"/><rect y="16.5" width="60" height="7" fill="#FECC02"/>'],
        ['country' => 'Norway', 'table' => 'Matvaretabellen', 'flag' => '<rect width="60" height="40" fill="#BA0C2F"/><rect x="16" width="10" height="40" fill="#fff"/><rect y="15" width="60" height="10" fill="#fff"/><rect x="18.5" width="5" height="40" fill="#00205B"/><rect y="17.5" width="60" height="5" fill="#00205B"/>'],
        ['country' => 'Australia &amp; NZ', 'table' => 'AFCD', 'flag' => '<rect width="60" height="40" fill="#012169"/><g transform="translate(0 0) scale(0.5000 0.5000)"><rect width="60" height="40" fill="#012169"/><path d="M0 0L60 40M60 0L0 40" stroke="#fff" stroke-width="8"/><path d="M0 0L60 40M60 0L0 40" stroke="#C8102E" stroke-width="3"/><path d="M30 0V40M0 20H60" stroke="#fff" stroke-width="13"/><path d="M30 0V40M0 20H60" stroke="#C8102E" stroke-width="8"/></g><polygon points="15.00,25.00 15.91,28.11 18.91,26.88 17.05,29.53 19.87,31.11 16.64,31.31 17.17,34.50 15.00,32.10 12.83,34.50 13.36,31.31 10.13,31.11 12.95,29.53 11.09,26.88 14.09,28.11" fill="#fff"/><polygon points="45.00,5.40 45.47,7.02 47.03,6.38 46.06,7.76 47.53,8.58 45.85,8.68 46.13,10.34 45.00,9.09 43.87,10.34 44.15,8.68 42.47,8.58 43.94,7.76 42.97,6.38 44.53,7.02" fill="#fff"/><polygon points="52.00,13.40 52.47,15.02 54.03,14.38 53.06,15.76 54.53,16.58 52.85,16.68 53.13,18.34 52.00,17.09 50.87,18.34 51.15,16.68 49.47,16.58 50.94,15.76 49.97,14.38 51.53,15.02" fill="#fff"/><polygon points="45.00,28.40 45.47,30.02 47.03,29.38 46.06,30.76 47.53,31.58 45.85,31.68 46.13,33.34 45.00,32.09 43.87,33.34 44.15,31.68 42.47,31.58 43.94,30.76 42.97,29.38 44.53,30.02" fill="#fff"/><polygon points="38.00,17.40 38.47,19.02 40.03,18.38 39.06,19.76 40.53,20.58 38.85,20.68 39.13,22.34 38.00,21.09 36.87,22.34 37.15,20.68 35.47,20.58 36.94,19.76 35.97,18.38 37.53,19.02" fill="#fff"/><polygon points="48.00,20.90 48.39,21.96 49.52,22.01 48.64,22.71 48.94,23.79 48.00,23.17 47.06,23.79 47.36,22.71 46.48,22.01 47.61,21.96" fill="#fff"/>'],
        ];
    }

    public static function render(array $scope): string
    {
        $s = (array) ($scope['sources'] ?? []);
        $entries = (int) ($s['tableEntriesCited'] ?? 0);
        $tables = (int) ($s['nationalTables'] ?? 0);
        $studies = (int) ($s['researchSources'] ?? 0);
        if ($entries <= 0 || $tables <= 0 || $studies <= 0) {
            return '';
        }

        $cards = '';
        foreach (self::tables() as $t) {
            $cards .= '<li class="sources-card"><svg class="sources-flag" viewBox="0 0 60 40" role="img" aria-label="Flag of ' . $t['country'] . '">' . $t['flag'] . '</svg>'
                . '<span class="sources-card-txt"><strong>' . $t['country'] . '</strong><span>' . $t['table'] . '</span></span></li>';
        }

        return '
        <section class="sources-band" aria-label="Where the figures come from">
            <div class="sources-band-label">Where the figures come from</div>
            <p class="sources-band-lead">Food figures are taken from official national food composition tables and cross-checked against each other. What each food may contribute links to published research.</p>
            <ul class="sources-stats">
                <li><b>' . number_format($entries) . '</b><span>nutrition table entries cited</span></li>
                <li><b>' . number_format($tables) . '</b><span>national food composition tables</span></li>
                <li><b>' . number_format($studies) . '</b><span>studies cited on the food pages</span></li>
            </ul>
            <ul class="sources-cards" aria-label="The national tables used">' . $cards . '</ul>
            <p class="sources-band-note">Some foods still carry approximate figures that have not yet been matched to a published entry; their food pages say so.</p>
        </section>';
    }
}
