<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\IconLibrary;
use YourPWR\Reports\FoodAvatars;
use YourPWR\Reports\BodySystemJourneyResolver;
use YourPWR\Reports\FoodPathwayResolver;
use YourPWR\Reports\Components\FoodJourneyDiagram;
use YourPWR\Reports\Components\NutrientJourneyDiagram;
use YourPWR\Reports\Components\NutrientPopover;
use YourPWR\Reports\Components\PathwayJourneyDiagram;
use YourPWR\Reports\Components\PathwayJourneyDiagramSimple;
use YourPWR\Reports\ReportStyle;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Renders the "at a glance" dashboard shown at the very top of the report,
 * above the longer-form Priority Foods / Wellness Priorities / Bioactives
 * sections. A personalised paragraph, the wellness ladder, the goals they
 * picked in the questionnaire, a body system heat grid + radar chart, a
 * key-mechanisms bar read-out, the top food matches and a handful of quick
 * actions.
 *
 * All figures are pre-computed by ReportDataBuilder::buildDashboard(); this
 * class only lays them out (and looks up icons by id via IconLibrary).
 */
class DashboardSection
{
    public function render(array $dashboard, ?string $knowledgePath = null, array $reportData = []): string
    {
        if (empty($dashboard)) {
            return '';
        }

        $html = '
        <section class="report-section dashboard-section">

            <h2>' . ReportStyle::text('dashboard.title') . '</h2>';


        $html .= $this->renderSuperSimple($dashboard, $knowledgePath, $reportData);

        $html .= '
        </section>';

        return $html;
    }

    /**
     * "Super Simple" — the third report detail level (Simon's call, 29 Sep
     * 2026, off the back of consultant feedback that both Highlights and
     * Full Detail were still too dense for some clients, particularly
     * older ones with no medical background): a large "Map of Your
     * Results" wheel and four click-to-expand "Key Highlights" cards —
     * deliberately reusing the exact same topSystem/topMechanisms/
     * topFoods/goalAlignment data (and the same icons) as the classic
     * dashboard's own renderSummary()/renderGoalAlignment() rather than
     * inventing a second data shape, so there's nothing new for
     * ReportDataBuilder to compute. Used to end with a fifth "What This
     * Means For You" card too — removed the same day, once its text
     * (the dashboard's own paragraph) moved up into the masthead lead
     * sentence for every detail level instead (see MastheadSection).
     *
     * Rendered unconditionally, alongside (not instead of) the classic
     * dashboard markup above — same "always in the DOM, CSS decides what
     * shows" approach the Highlights/Full-detail toggle already uses (see
     * .pwb-detail-only) — so switching into or out of this mode is instant,
     * no server round-trip. See .pwb-super-simple-only /
     * .pwb-classic-dashboard in pwb.css for the two mirror-image rules that
     * make this mode hide everything above and show only this block.
     */
    private function renderSuperSimple(array $dashboard, ?string $knowledgePath = null, array $reportData = []): string
    {
        if (empty($dashboard)) {
            return '';
        }

        $html = '
            <div class="pwb-super-simple-only pwb-super-simple">

                <p class="section-intro">' . ReportStyle::text('dashboard.simple') . '</p>';

        $html .= $this->renderSuperSimpleWheel($dashboard['radarSystems'] ?? [], $reportData);
        $html .= $this->renderSuperSimpleHighlights($dashboard, $knowledgePath, $reportData);

        // Same "switch the whole report to Full detail" behaviour as every
        // other data-detail-toggle-target link in the report (see
        // HighlightFoodsSection and ReportBuilder's own toggle script) —
        // nothing new to wire up client-side.
        $html .= '

            </div>';

        return $html;
    }

    /**
     * The clickable "Map of Your Results" wheel — the trig layout and
     * IconLibrary-by-system-id icons shared by every detail level, plus
     * the same wheel-hub-person.png photo fragment in its hub. Tapping a
     * node "zooms in" on that system via a pure-CSS radio-button
     * technique (no JS needed — see the #{$idPrefix}-node-BS0xx rules in
     * pwb.css, one pair per taxonomy system id, since there are a fixed
     * 10 of them). Colour and status label both come from
     * LadderSection::bandFor(), so a score means the same thing here as
     * it does on the ladder and heat grid.
     *
     * Unified across all three detail levels 29 Sep 2026 (Simon's call):
     * until then this clickable version was Super Simple-only, and
     * Highlights/Full detail got an older, static, non-interactive wheel
     * instead (renderSystemWheel()'s own history) — an inconsistency with
     * no real reason behind it once Super Simple had proven the
     * interaction out. Both of this method's callers now build their
     * wheel from here; only the surrounding card chrome (label, caption,
     * container) still differs per caller.
     *
     * @param string $idPrefix Every caller MUST pass a distinct prefix.
     *     Super Simple, Highlights and Full detail's markup are ALL
     *     present in the same document at once (see ReportBuilder's own
     *     docblock on the client-side detail-level toggle — nothing is
     *     re-rendered server-side when it's flipped), and a radio
     *     input's [name]/[id] is matched document-wide, not scoped to
     *     whichever card happens to be visible. Two wheels sharing one
     *     prefix would fight over which node is "checked" and which zoom
     *     card shows, wherever they both appear. pwb.css needs one
     *     matching block of :checked-sibling rules per prefix actually in
     *     use — currently 'pwb-ss' (Super Simple) and 'pwb-map'
     *     (Highlights/Full detail, both fed by the one renderSystemWheel()
     *     call site) — see that file's own comment above those rules.
     *
     * Each zoom card's "See full details" button also carries
     * [data-scroll-target], pointing at that same system's #pwb-body-system-
     * BS0xx anchor on its BodySystemsSection card (see that class'
     * renderSystemCard()) — bug fix, 30 Sep 2026 (Simon reported the button
     * appeared to do nothing): switching to Full detail mode alone just made
     * the whole Super Simple/Highlights block (including the very zoom card
     * being looked at) disappear, while the matching Wellness Priorities
     * write-up rendered off-screen further up the page — visually
     * indistinguishable from the click doing nothing at all. See
     * ReportBuilder's detail-toggle script for the scroll-after-switch
     * handling this attribute drives.
     */
    private function renderInteractiveWheel(array $systems, string $idPrefix, array $detail = []): string
    {
        if (empty($systems)) {
            return '';
        }

        $systems = array_values($systems);
        $count = count($systems);
        $angleStep = (2 * M_PI) / $count;
        $startAngle = -M_PI / 2; // first node straight up, same convention as the radar

        // A maximal/severe persona flagging more than 7 systems gets a bit
        // more radius AND a wider frame (see $frameClass below), rather
        // than shrinking neighbouring nodes' labels into each other.
        $radiusPct = $count > 7 ? 40 : 34;

        $nodesHtml = '';
        $linesHtml = '';
        $zoomCardsHtml = '';
        $radiosHtml = '<input type="radio" id="' . $idPrefix . '-node-none" name="' . $idPrefix . '-wheel" class="pwb-ss-wheel-radio" checked>';

        foreach ($systems as $i => $system) {
            $angle = $startAngle + $i * $angleStep;
            $left = 50 + $radiusPct * cos($angle);
            $top = 50 + $radiusPct * sin($angle);

            $systemId = (string) ($system['id'] ?? '');
            // Falls back to a per-position id (never matches a real
            // taxonomy id, so simply never gets a static CSS zoom rule) —
            // only possible if radarSystems ever loses its 'id' field, not
            // a real-world case today.
            $safeId = $systemId !== '' ? $systemId : ('x' . $i);
            $band = LadderSection::bandFor((int) ($system['score'] ?? 0));
            $icon = $systemId !== '' ? IconLibrary::render($systemId, 'pwb-icon pwb-ss-node-icon-svg') : '';
            $shortName = str_replace(' System', '', $system['name'] ?? '');
            $score = max(0, min(100, (int) ($system['score'] ?? 0)));

            $linesHtml .= '<line x1="50" y1="50" x2="' . round($left, 2) . '" y2="' . round($top, 2) . '" />';
            $radiosHtml .= '<input type="radio" id="' . $idPrefix . '-node-' . htmlspecialchars($safeId) . '" name="' . $idPrefix . '-wheel" class="pwb-ss-wheel-radio">';

            $nodesHtml .= '
                        <label for="' . $idPrefix . '-node-' . htmlspecialchars($safeId) . '" class="pwb-ss-node" style="left:' . round($left, 2) . '%;top:' . round($top, 2) . '%;">
                            <div class="pwb-ss-node-badge" style="background:color-mix(in srgb, var(--primary) ' . $band['mix'] . ', var(--surface));">
                                <div class="pwb-ss-node-icon">' . $icon . '</div>
                                <div class="pwb-ss-node-score">' . $score . '</div>
                            </div>
                            <div class="pwb-ss-node-label">' . htmlspecialchars($shortName) . '</div>
                        </label>';

            // What is behind the score: the system's top pathways in plain English, each with a link to
            // its evidence (which opens in a new tab, so the results stay open).
            $pathItems = '';
            foreach (array_slice($detail[$systemId]['topMechanisms'] ?? [], 0, 3) as $mech) {
                $label = trim((string) ($mech['plainEnglish'] ?? ''));
                $label = $label !== '' ? $label : trim((string) ($mech['name'] ?? ''));
                if ($label === '') {
                    continue;
                }
                $pathItems .= '<li><span>' . htmlspecialchars($label, ENT_QUOTES) . '</span>' . JourneyMapSection::scienceLink((string) ($mech['mechanismId'] ?? '')) . '</li>';
            }
            $pathsHtml = $pathItems !== ''
                ? '<p class="pwb-ss-zoom-sub">What is behind this score</p><ul class="pwb-ss-zoom-paths">' . $pathItems . '</ul>'
                : '';

            $zoomCardsHtml .= '
                        <div class="pwb-ss-zoom-card" id="' . $idPrefix . '-zoom-' . htmlspecialchars($safeId) . '">
                            <label for="' . $idPrefix . '-node-none" class="pwb-ss-zoom-close" aria-label="Close">&times;</label>
                            <div class="pwb-ss-zoom-icon" style="background:color-mix(in srgb, var(--primary) ' . $band['mix'] . ', var(--surface));">' . $icon . '</div>
                            <div class="pwb-ss-zoom-name">' . htmlspecialchars($system['name'] ?? '') . '</div>
                            <div class="pwb-ss-zoom-score">' . $score . '/100 &middot; <strong>' . htmlspecialchars($band['label']) . '</strong></div>
                            <p class="pwb-ss-zoom-blurb">' . htmlspecialchars($system['summary'] ?? '') . '</p>
                            ' . $pathsHtml . '
                        </div>';
        }

        $frameClass = $count > 7 ? ' pwb-ss-wheel-frame-wide' : '';

        return '
                    ' . $radiosHtml . '
                    <div class="pwb-ss-wheel-frame' . $frameClass . '">
                        <svg class="pwb-ss-wheel-lines" viewBox="0 0 100 100" preserveAspectRatio="none">' . $linesHtml . '</svg>
                        <div class="pwb-ss-wheel-head" role="img" aria-label="A person, surrounded by their flagged body systems"></div>
                        ' . $nodesHtml . $zoomCardsHtml . '
                    </div>
                    <p class="pwb-ss-wheel-hint">Tap any circle to zoom in on that system.</p>';
    }

    /**
     * Super Simple's own card chrome around the shared wheel above —
     * label, caption (with the score-meaning explainer folded in, since
     * Super Simple has no separate "Body Systems" heat-grid card to carry
     * it — see renderHeatMap()'s own caption for the Highlights/Full
     * detail equivalent), and the centred .pwb-ss-section wrapper.
     */
    private function renderSuperSimpleWheel(array $systems, array $reportData = []): string
    {
        // The pathways behind each system's score come from the same list the map below uses.
        $detail = [];
        foreach (($reportData['bodySystems'] ?? []) as $bodySystem) {
            if (($bodySystem['id'] ?? '') !== '') {
                $detail[(string) $bodySystem['id']] = $bodySystem;
            }
        }

        $wheelHtml = $this->renderInteractiveWheel($systems, 'pwb-ss', $detail);

        if ($wheelHtml === '') {
            return '';
        }

        // The same systems as a column graph, with a card for each underneath. It is an option next
        // to the wheel (a "Wheel | Graph" switch, pure CSS), and the site setting says which one a
        // report opens on. See GraphSection.
        $graphHtml = (new GraphSection())->render($systems, $detail);
        $graphFirst = $graphHtml !== '' && ($reportData['mapViewDefault'] ?? 'wheel') === 'graph';

        $switch = $graphHtml !== ''
            ? '
                    <input type="radio" name="pwb-ss-view" id="pwb-ss-view-wheel" class="pwb-ss-view-radio"' . ($graphFirst ? '' : ' checked') . '>
                    <input type="radio" name="pwb-ss-view" id="pwb-ss-view-graph" class="pwb-ss-view-radio"' . ($graphFirst ? ' checked' : '') . '>
                    <div class="pwb-ss-view-tabs" role="group" aria-label="Show the results as">
                        <span class="pwb-ss-view-lab">Show as</span>
                        <label for="pwb-ss-view-wheel" class="pwb-ss-view-tab">Wheel</label>
                        <label for="pwb-ss-view-graph" class="pwb-ss-view-tab">Graph</label>
                    </div>'
            : '';

        return '
                <div class="pwb-ss-section">
                    <div class="dashboard-card-label pwb-ss-centered">The Map of Your Results</div>
                    <p class="dashboard-card-caption pwb-ss-centered">Every body system your answers have flagged, shown together — the higher the score, the more your answers suggest that system could benefit from dietary support.</p>
                    ' . $switch . '
                    <div class="pwb-ss-view-wheel">' . $wheelHtml . '</div>'
            . ($graphHtml !== '' ? '
                    <div class="pwb-ss-view-graph">' . $graphHtml . '</div>' : '') . '
                </div>';
    }

    /**
     * "Key Highlights" — up to four click-to-expand cards (Top Priority,
     * Top Food Match, Key Pathway, Your Goal), 2x2. Deliberately mirrors
     * renderSummary()'s own topSystem/topMechanism/topFood card data (same
     * icons, same headline text) rather than a fresh data pass — this is
     * the same information already trusted enough to lead the classic
     * dashboard, just made expandable and given a fourth card
     * (goalAlignment, which the classic dashboard shows separately via
     * renderGoalAlignment()) since Super Simple has no separate goals row
     * of its own. Gracefully drops any card whose underlying data is
     * missing, same as renderSummary() does.
     */
    private function renderSuperSimpleHighlights(array $dashboard, ?string $knowledgePath = null, array $reportData = []): string
    {
        $topSystem = $dashboard['topSystem'] ?? null;
        $topMechanism = ($dashboard['topMechanisms'] ?? [])[0] ?? null;
        $topFood = ($dashboard['topFoods'] ?? [])[0] ?? null;
        $goalAlignment = $dashboard['goalAlignment'] ?? null;
        $topVitamin = $dashboard['topVitamin'] ?? null;
        $topMineral = $dashboard['topMineral'] ?? null;

        $cards = [];

        if ($topSystem) {
            $score = (int) round($topSystem['score'] ?? 0);
            $cards[] = [
                'icon'   => IconLibrary::render($topSystem['id'] ?? ''),
                'tag'    => 'Top Priority',
                'title'  => $topSystem['name'] ?? '',
                'teaser' => 'Scored ' . $score . '/100 &mdash; the highest of any body system in your results.',
                'detail' => $topSystem['summary'] ?? ($dashboard['paragraph'] ?? ''),
                'diagram' => $this->highlightSystemDiagram($topSystem, $knowledgePath),
            ];
        }

        if ($topFood) {
            $icon = !empty($topFood['id'])
                ? FoodAvatars::render($topFood['id'])
                : (!empty($topFood['foodGroupId'])
                    ? IconLibrary::render($topFood['foodGroupId'])
                    : IconLibrary::render('CHECK'));

            $cards[] = [
                'icon'   => $icon,
                'tag'    => 'Top Food Match',
                'title'  => $topFood['name'] ?? '',
                'teaser' => htmlspecialchars($topFood['recommendation'] ?? 'A strong match') . ' for your profile.',
                // Reports with the interactive plan have no separate "Top Priority Foods"
                // strip any more: the ten foods and the evidence behind each are below.
                'detail' => is_array($reportData['pwr']['model'] ?? null)
                    ? 'One of the ten foods in your plan — see Your ten foods below.'
                    : 'One of the foods your results point to most strongly — see Top Priority Foods below for the full list and the reasoning behind each one.',
                'diagram' => $this->highlightFoodDiagram($topFood, $knowledgePath),
                'picker'  => $this->foodGraphPicker($reportData, (string) ($topFood['id'] ?? ''), $this->highlightFoodDiagram($topFood, $knowledgePath)),
            ];
        }

        if ($topMechanism) {
            $cards[] = [
                'icon'   => IconLibrary::render('TARGET'),
                'tag'    => 'Key Pathway',
                'title'  => $topMechanism['name'] ?? '',
                'teaser' => 'The mechanism driving most of what you\'ll see below.',
                'detail' => 'One of the nutritional pathways your answers point to most strongly — see Wellness Priorities below for the full explanation.',
                'diagram' => $this->highlightPathwayDiagram($topMechanism, $reportData['bodySystems'] ?? [], $knowledgePath),
            ];
        }

        if ($goalAlignment) {
            $goalIcon = !empty($goalAlignment['goalId']) ? IconLibrary::render($goalAlignment['goalId']) : IconLibrary::render('CHECK');

            $cards[] = [
                'icon'   => $goalIcon,
                'tag'    => 'Your Goal',
                'title'  => $goalAlignment['goalName'] ?? '',
                // 'teaser' is echoed unescaped by the template below (it's
                // built from static copy plus this one dynamic value), so
                // that value is escaped here; 'detail' is different — the
                // template runs htmlspecialchars() on the WHOLE string
                // before printing it, so escaping goalName/systemName again
                // here would double-escape (e.g. turn "&" into "&amp;amp;")
                // for a goal or system name containing one — left as plain
                // values for that single escaping pass to handle.
                'teaser' => 'Lines up closely with your ' . htmlspecialchars($goalAlignment['systemName'] ?? '') . ' priority.',
                'detail' => 'You told us ' . ($goalAlignment['goalName'] ?? '') . ' is a goal of yours — that lines up closely with your ' . ($goalAlignment['systemName'] ?? '') . ' priority above.',
            ];
        }

        // Key Vitamin / Key Mineral (Simon's call, 30 Sep 2026): named
        // vitamins/minerals are more recognisable to a lay reader than the
        // abstract pathways/bioactives above, so the single strongest of
        // each — already resolved by ReportDataBuilder — gets its own
        // card here too. No evidence badge/citations on this simpler
        // surface, consistent with the plain-text cards above; the fuller
        // sourced popover lives on the Top Nutrients bar list and Your Top
        // Takeaways cards instead.
        if ($topVitamin) {
            $foodSourcesLine = !empty($topVitamin['foodSources'])
                ? ' Good food sources: ' . $topVitamin['foodSources']
                : '';

            $cards[] = [
                'icon'   => IconLibrary::render('VITAMIN'),
                'tag'    => 'Key Vitamin',
                'title'  => $topVitamin['name'] ?? '',
                'teaser' => htmlspecialchars($topVitamin['plainEnglish'] ?: 'One of the vitamins your results point to most strongly.'),
                'detail' => trim(($topVitamin['plainEnglish'] ?? '') . $foodSourcesLine),
                'diagram' => $this->highlightNutrientDiagram($topVitamin, $reportData['vitamins'] ?? [], $knowledgePath),
            ];
        }

        if ($topMineral) {
            $foodSourcesLine = !empty($topMineral['foodSources'])
                ? ' Good food sources: ' . $topMineral['foodSources']
                : '';

            $cards[] = [
                'icon'   => IconLibrary::render('MINERAL'),
                'tag'    => 'Key Mineral',
                'title'  => $topMineral['name'] ?? '',
                'teaser' => htmlspecialchars($topMineral['plainEnglish'] ?: 'One of the minerals your results point to most strongly.'),
                'detail' => trim(($topMineral['plainEnglish'] ?? '') . $foodSourcesLine),
                'diagram' => $this->highlightNutrientDiagram($topMineral, $reportData['minerals'] ?? [], $knowledgePath),
            ];
        }

        if (empty($cards)) {
            return '';
        }

        // Cards sit two to a row (not two independent columns) so that an
        // opened card can take the full row width: the journey diagrams
        // inside are far too wide for a half-width card. See
        // .pwb-ss-hl-row in pwb.css.
        $rows = '';
        foreach (array_chunk($cards, 2) as $pair) {
            $rows .= '<div class="pwb-ss-hl-row">';
            foreach ($pair as $card) {
                $diagramHtml = !empty($card['diagram'])
                    ? '<div class="pwb-ss-hl-diagram">' . $card['diagram'] . '</div>'
                    : '';

                // The Top Food Match card of a report with the ten-foods plan swaps its
                // graph for any of the ten foods (see foodGraphPicker()).
                if (!empty($card['picker'])) {
                    $diagramHtml = $card['picker'];
                }

                $rows .= '
                        <details class="pwb-ss-hl-card">
                            <summary>
                                <div class="pwb-ss-hl-top">
                                    <div class="pwb-ss-hl-icon">' . $card['icon'] . '</div>
                                    <div class="pwb-ss-hl-tag">' . htmlspecialchars($card['tag']) . '</div>
                                    <div class="pwb-ss-hl-expand"><span class="pwb-ss-hl-expand-text pwb-ss-hl-expand-open">Click to expand</span><span class="pwb-ss-hl-expand-text pwb-ss-hl-expand-close">Click to close</span><span class="pwb-ss-hl-chevron" aria-hidden="true">&#9662;</span></div>
                                </div>
                                <div class="pwb-ss-hl-title">' . htmlspecialchars($card['title']) . '</div>
                                <div class="pwb-ss-hl-teaser">' . $card['teaser'] . '</div>
                            </summary>
                            <div class="pwb-ss-hl-detail">
                                <p>' . htmlspecialchars($card['detail']) . '</p>
                                ' . $diagramHtml . '
                            </div>
                        </details>';
            }
            $rows .= '</div>';
        }

        return '
                <div class="pwb-ss-section">
                    <div class="dashboard-card-label">Key Highlights</div>
                    <p class="dashboard-card-caption">Click any card to expand it for more detail.</p>
                    <div class="pwb-ss-hl-rows">' . $rows . '</div>
                </div>';
    }

    /**
     * Journey diagrams for the Key Highlights cards, one helper per card
     * type (added 7 Oct 2026). Each reuses the matching journey diagram
     * from the detailed sections of the report, and returns '' when its
     * data is missing, in which case the card is simply text-only, as
     * before. The knowledge path is null in any context without the
     * plugin's knowledgebase, so every helper bails out on it first.
     */
    private function highlightSystemDiagram(array $topSystem, ?string $knowledgePath): string
    {
        if ($knowledgePath === null || empty($topSystem['id'])) {
            return '';
        }

        $journey = BodySystemJourneyResolver::forBodySystemSimplified($knowledgePath, (string) $topSystem['id']);

        return PathwayJourneyDiagramSimple::render($journey, (string) ($topSystem['name'] ?? ''));
    }

    private function highlightPathwayDiagram(array $topMechanism, array $bodySystems, ?string $knowledgePath): string
    {
        $mechanismId = (string) ($topMechanism['mechanismId'] ?? '');

        if ($knowledgePath === null || $mechanismId === '') {
            return '';
        }

        // The body system this pathway sits under in the person's own
        // results: the first (strongest) system listing it.
        foreach ($bodySystems as $system) {
            foreach ($system['pathways'] ?? [] as $pathway) {
                if (($pathway['mechanismId'] ?? '') !== $mechanismId || empty($system['id'])) {
                    continue;
                }

                foreach (BodySystemJourneyResolver::forBodySystem($knowledgePath, (string) $system['id'])['mechanisms'] ?? [] as $row) {
                    if (($row['mechanismId'] ?? '') === $mechanismId) {
                        return PathwayJourneyDiagram::render($row, (string) ($system['name'] ?? ''));
                    }
                }

                return '';
            }
        }

        return '';
    }

    /**
     * Super Simple "Top Food Match" card: chips for the ten plan foods that swap the
     * pathways graph underneath (drawn in the browser from the food-popup data, see
     * FoodInfoModal), starting with the top food's server-drawn graph. '' for a report
     * without the plan, or when there is no data to draw from.
     */
    private function foodGraphPicker(array $reportData, string $startId, string $startDiagram): string
    {
        $model = $reportData['pwr']['model'] ?? null;

        if (!is_array($model) || empty($model['plan']) || $startId === '') {
            return '';
        }

        $names = [];
        foreach ($model['foods'] ?? [] as $f) {
            $names[(string) $f['id']] = (string) ($f['n'] ?? '');
        }

        $chips = '';
        $startName = '';
        foreach ($model['plan'] as $id) {
            $id = (string) $id;
            if (empty($names[$id])) {
                continue;
            }
            $on = $id === $startId;
            if ($on) {
                $startName = $names[$id];
            }
            $chips .= '<button type="button" class="pwb-ss-food-chip" data-pwb-food-graph="' . htmlspecialchars($id, ENT_QUOTES) . '" aria-pressed="' . ($on ? 'true' : 'false') . '">' . htmlspecialchars($names[$id]) . '</button>';
        }

        if ($chips === '' || $startName === '') {
            return '';
        }

        return '<div class="pwb-ss-food-picker">'
            . '<p class="pwb-ss-food-picker-label">Pick any of your ten foods to see the top pathways it supports</p>'
            . '<div class="pwb-ss-food-chips">' . $chips . '</div>'
            . '<div class="pwb-ss-food-graph pwb-ss-hl-diagram">' . $startDiagram . '</div>'
            . '<button type="button" class="pwb-ss-card-link" data-pwb-food-info="' . htmlspecialchars($startId, ENT_QUOTES) . '">More about ' . htmlspecialchars($startName) . ' &rarr;</button>'
            . '</div>';
    }

    private function highlightFoodDiagram(array $topFood, ?string $knowledgePath): string
    {
        if ($knowledgePath === null || empty($topFood['id'])) {
            return '';
        }

        $pathways = FoodPathwayResolver::forFood($knowledgePath, (string) $topFood['id'])['pathways'] ?? [];

        return FoodJourneyDiagram::render((string) ($topFood['name'] ?? ''), $pathways);
    }

    /**
     * @param array $card  $dashboard['topVitamin'] / ['topMineral']
     * @param array $rows  $reportData['vitamins'] / ['minerals'], the enriched
     *                     rows that carry this person's own food matches
     */
    private function highlightNutrientDiagram(array $card, array $rows, ?string $knowledgePath): string
    {
        $nutrientId = (string) ($card['id'] ?? '');

        if ($knowledgePath === null || $nutrientId === '') {
            return '';
        }

        foreach ($rows as $row) {
            if ((string) ($row['nutrientId'] ?? '') !== $nutrientId || empty($row['foods'])) {
                continue;
            }

            return NutrientJourneyDiagram::render(
                $row,
                $row['foods'],
                BodySystemJourneyResolver::forNutrient($knowledgePath, $nutrientId)
            );
        }

        return '';
    }

    // "What This Means For You" used to live here as its own click-to-
    // expand card, hidden behind a "tap to see the full explanation"
    // teaser — removed (29 Sep 2026, Simon's call): its text was the
    // dashboard's own personalised paragraph, which now renders directly
    // and visibly in the masthead lead sentence instead (see
    // MastheadSection), for every detail level, not just Super Simple.
    // Keeping this card too would just show the same sentence twice.

    // SYNERGY EDITION ONLY — unreachable in the generic edition: renders the product strip and program card; with no product/pack data (always the case in generic) it returns an empty string.
    /**
     * The single top-pick product card (and its optional companion pack
     * card) — previously rendered inline inside render()'s dashboard-grid,
     * now called separately by ReportBuilder so it can be positioned right
     * after Top Priority Foods rather than ahead of it (Simon's call, 22
     * Sep 2026: foods lead, products follow, consistently in both
     * Highlights and Full detail — see the note in render() above).
     *
     * Rendered as its own full-width section rather than back inside
     * dashboard-grid — .dashboard-card's own styling (background, border,
     * padding) doesn't depend on a grid parent, so this reads identically
     * outside one; only the `grid-column:1/-1` rule on
     * .dashboard-product-strip is now a no-op, which is harmless since a
     * plain block element is already full width.
     */
    public function renderTopPick(array $dashboard): string
    {
        $currencySymbol = $dashboard['currencySymbol'] ?? '£';

        $productStrip = $this->renderProductStrip(
            $dashboard['topProduct'] ?? null,
            $dashboard['supplementationIntro'] ?? '',
            $currencySymbol
        );
        $packCard = $this->renderPackCard($dashboard['recommendedPack'] ?? null, $currencySymbol);

        if ($productStrip === '' && $packCard === '') {
            return '';
        }

        return '
        <div class="dashboard-top-pick">' . $productStrip . $packCard . '
        </div>';
    }


    // SYNERGY EDITION ONLY — unreachable in the generic edition: only called with a product, and generic never produces one.
    /**
     * The product strip — the single top-scoring product from
     * ProductResolver, already ranked and allergy/dietary-excluded for this
     * person by ReportDataBuilder. Deliberately singular (not a top-5 list
     * like Foods/Bioactives/Nutrients above): this is a recommendation, not
     * a leaderboard. Carries the compliance-framing intro paragraph
     * (approved copy, see ReportDataBuilder::buildDashboard()) directly
     * above the product itself, and the auto-generated "why this was
     * selected" sentence (buildProductWhySelected(), built from this
     * person's own matched mechanisms) rather than generic marketing copy.
     * Renders nothing if no product could be matched (e.g. every product
     * was excluded by the person's own allergies/dietary preferences) —
     * a false "no exclusions" strip would be worse than no strip at all.
     */
    private function renderProductStrip(?array $product, string $intro, string $currencySymbol): string
    {
        if ($product === null) {
            return '';
        }

        $image = !empty($product['image'])
            ? '<img class="product-strip-image" src="' . yourpwr_assets_base_url() . '/images/products/' . htmlspecialchars($product['image']) . '" alt="' . htmlspecialchars($product['name'] ?? '') . '">'
            : '<div class="product-strip-image product-strip-image-placeholder"></div>';

        $metaParts = array_filter([
            $product['format'] ?? null,
            $product['servingSize'] ?? null,
            !empty($product['lastsDays']) ? 'Lasts ~' . (int) $product['lastsDays'] . ' days' : null,
        ]);

        $claims = '';
        foreach (array_slice($product['claims'] ?? [], 0, 4) as $claim) {
            $claims .= '
                                <li>
                                    <span class="product-strip-claim-icon">' . IconLibrary::render('CHECK', 'pwb-icon') . '</span>
                                    <span>' . htmlspecialchars($claim) . '</span>
                                </li>';
        }

        $why = !empty($product['whySelected'])
            ? '<p class="product-strip-why">' . htmlspecialchars($product['whySelected']) . '</p>'
            : '';

        // Price, shop link and image are re-resolved against the live
        // catalogue on every view (see YourPWR_Report_Live_Data) — a product
        // that's since been discontinued is flagged 'liveUnavailable'
        // rather than quietly showing its last-known frozen price, which
        // would be misleading. The recommendation itself (why it was
        // matched, its claims) stays visible either way.
        if (!empty($product['liveUnavailable'])) {
            $pricing = '';
            $moreInfo = '<p class="product-strip-unavailable-note">This product is no longer available for purchase. Please contact your consultant for current alternatives.</p>';
        } else {
            $pricing = $this->renderProductPricing($product, $currencySymbol)
                . $this->renderQuantityPricing($product, $currencySymbol);

            // "More information" only appears once there's somewhere real to
            // send someone — an empty shopUrl (every product's default until
            // Simon supplies the real Synergy shop links) means no link rather
            // than a dead href. Opens in a new tab so leaving the report to
            // browse the shop doesn't lose the person's own results.
            $moreInfo = !empty($product['shopUrl'])
                ? '<a class="product-strip-more-info" href="' . htmlspecialchars($product['shopUrl']) . '" target="_blank" rel="noopener">More information</a>'
                : '';
        }

        return '
                <div class="dashboard-card dashboard-product-strip">
                    <div class="dashboard-card-label">Recommended For You</div>
                    <p class="product-strip-intro">' . htmlspecialchars($intro) . '</p>
                    <div class="product-strip-card">
                        <div class="product-strip-image-wrap">' . $image . '</div>
                        <div class="product-strip-body">
                            <div class="product-strip-name">' . htmlspecialchars($product['name'] ?? '') . '</div>
                            <div class="product-strip-meta">' . htmlspecialchars(implode(' · ', $metaParts)) . '</div>
                            ' . $why . '
                            <ul class="product-strip-claims">' . $claims . '
                            </ul>
                            ' . $pricing . '
                            ' . $moreInfo . '
                        </div>
                    </div>
                </div>';
    }

    // SYNERGY EDITION ONLY — unreachable in the generic edition: only called with a pack, and generic never produces one.
    /**
     * The optional "program" pack — a curated multi-product bundle Synergy
     * sells alongside individual products (see PackResolver), offered here
     * directly beside the single top product it complements. Deliberately
     * lighter-weight than the product strip above it (no claims list, no
     * "why selected" mechanism explanation) so it reads as a genuine
     * optional extra, not a second, competing recommendation. Renders
     * nothing when no pack matched this person's selected goals — most
     * people will see no pack card at all, which is the expected case.
     */
    private function renderPackCard(?array $pack, string $currencySymbol): string
    {
        if ($pack === null) {
            return '';
        }

        $image = !empty($pack['image'])
            ? '<img class="product-strip-image" src="' . yourpwr_assets_base_url() . '/images/packs/' . htmlspecialchars($pack['image']) . '" alt="' . htmlspecialchars($pack['name'] ?? '') . '">'
            : '<div class="product-strip-image product-strip-image-placeholder"></div>';

        $contents = '';
        foreach ($pack['products'] ?? [] as $item) {
            $label = htmlspecialchars($item['name'] ?? $item['productId']);
            if (($item['quantity'] ?? 1) > 1) {
                $label = (int) $item['quantity'] . '&times; ' . $label;
            }
            $contents .= '
                                <li>
                                    <span class="product-strip-claim-icon">' . IconLibrary::render('CHECK', 'pwb-icon') . '</span>
                                    <span>' . $label . '</span>
                                </li>';
        }

        $goalNote = !empty($pack['matchedGoalName'])
            ? '<p class="product-strip-why">A focused Synergy program built specifically for ' . htmlspecialchars($pack['matchedGoalName']) . ', one of your selected goals.</p>'
            : '';

        // See renderProductStrip() above — same live-refresh/unavailable
        // handling, applied to the pack.
        if (!empty($pack['liveUnavailable'])) {
            $pricing = '';
            $moreInfo = '<p class="product-strip-unavailable-note">This program is no longer available for purchase. Please contact your consultant for current alternatives.</p>';
        } else {
            $pricing = $this->renderPackPricing($pack, $currencySymbol);

            $moreInfo = !empty($pack['shopUrl'])
                ? '<a class="product-strip-more-info" href="' . htmlspecialchars($pack['shopUrl']) . '" target="_blank" rel="noopener">More information</a>'
                : '';
        }

        return '
                <div class="dashboard-card dashboard-product-strip dashboard-pack-card">
                    <div class="dashboard-card-label">Optional Program</div>
                    <p class="product-strip-intro">Alongside your recommended product, this bundled Synergy program is worth considering too:</p>
                    <div class="product-strip-card">
                        <div class="product-strip-image-wrap">' . $image . '</div>
                        <div class="product-strip-body">
                            <div class="product-strip-name">' . htmlspecialchars($pack['name'] ?? '') . '</div>
                            ' . $goalNote . '
                            <ul class="product-strip-claims">' . $contents . '
                            </ul>
                            ' . $pricing . '
                            ' . $moreInfo . '
                        </div>
                    </div>
                </div>';
    }

    // SYNERGY EDITION ONLY — unreachable in the generic edition: pack pricing; only reached from renderPackCard().
    /**
     * Pack pricing — same one-off / subscribe & save shape as
     * renderProductPricing(), plus a "saving" line when every constituent
     * product in the pack carries a real cost (PackResolver returns null
     * for 'saving' while products.json still holds its £50 placeholder
     * across the board, so this stays hidden rather than showing a
     * meaningless figure until Simon supplies real product prices).
     */
    private function renderPackPricing(array $pack, string $currencySymbol): string
    {
        if (!isset($pack['priceOneOff'])) {
            return '';
        }

        $oneOff = $this->formatPrice($pack['priceOneOff'], $currencySymbol);
        $subscription = isset($pack['priceSubscription']) ? $this->formatPrice($pack['priceSubscription'], $currencySymbol) : null;

        $html = '
                            <div class="product-strip-pricing">
                                <div class="product-price-option product-price-oneoff">
                                    <div class="product-price-label">One-off</div>
                                    <div class="product-price-value">' . $oneOff . '</div>
                                </div>';

        if ($subscription !== null) {
            $html .= '
                                <div class="product-price-option product-price-subscription">
                                    <div class="product-price-label">Subscribe &amp; Save</div>
                                    <div class="product-price-value">' . $subscription . '</div>
                                    <div class="product-price-note">10% off, free shipping — cancel anytime</div>
                                </div>';
        }

        if (!empty($pack['saving'])) {
            $html .= '
                                <div class="product-price-option product-price-saving">
                                    <div class="product-price-label">Bundled saving</div>
                                    <div class="product-price-value">' . $this->formatPrice($pack['saving'], $currencySymbol) . '</div>
                                    <div class="product-price-note">vs. buying these products separately</div>
                                </div>';
        }

        $html .= '
                            </div>';

        return $html;
    }

    /**
     * Pricing block: one-off price, the subscribe & save price (already
     * computed as 10% off by ProductResolver, alongside the fixed free-
     * shipping/cancel-anytime policy text — never a second stored price to
     * drift out of sync with the one-off figure), and a per-day figure
     * worked out from the standard daily serving so cost is comparable
     * across products regardless of format or container size. All three
     * are currently the same £50 placeholder cost across every product —
     * Simon is supplying the real price list.
     */
    private function renderProductPricing(array $product, string $currencySymbol): string
    {
        if (!isset($product['priceOneOff'])) {
            return '';
        }

        $oneOff = $this->formatPrice($product['priceOneOff'], $currencySymbol);
        $subscription = isset($product['priceSubscription']) ? $this->formatPrice($product['priceSubscription'], $currencySymbol) : null;
        $perDay = isset($product['pricePerDay']) ? $this->formatPrice($product['pricePerDay'], $currencySymbol) : null;

        $html = '
                            <div class="product-strip-pricing">
                                <div class="product-price-option product-price-oneoff">
                                    <div class="product-price-label">One-off</div>
                                    <div class="product-price-value">' . $oneOff . '</div>
                                </div>';

        if ($subscription !== null) {
            $html .= '
                                <div class="product-price-option product-price-subscription">
                                    <div class="product-price-label">Subscribe &amp; Save</div>
                                    <div class="product-price-value">' . $subscription . '</div>
                                    <div class="product-price-note">10% off, free shipping — cancel anytime</div>
                                </div>';
        }

        if ($perDay !== null) {
            $html .= '
                                <div class="product-price-option product-price-per-day">
                                    <div class="product-price-label">Works out at</div>
                                    <div class="product-price-value">' . $perDay . '<span class="product-price-per-day-unit">/day</span></div>
                                </div>';
        }

        $html .= '
                            </div>';

        return $html;
    }

    private function formatPrice(float $amount, string $currencySymbol = '£'): string
    {
        return $currencySymbol . number_format($amount, 2);
    }

    // SYNERGY EDITION ONLY — unreachable in the generic edition: product price-tier block; only reached from renderProductStrip().
    /**
     * Same "Buy more, save more" block as ProductSection::
     * renderQuantityPricing() — kept as its own copy for the same reason
     * renderProductPricing() already is here (each section owns its
     * card-rendering end to end), producing identical markup/CSS classes.
     * See ProductSection's copy for the full explanation of what this is
     * and why it only shows up for products with a genuine multi-buy step.
     */
    private function renderQuantityPricing(array $product, string $currencySymbol): string
    {
        $tiers = $product['quantityPricing'] ?? null;

        if (empty($tiers) || !is_array($tiers)) {
            return '';
        }

        // Highlight whichever tier is the best PER-UNIT value, not simply
        // the biggest pack — Synergy's own pricelist occasionally has a
        // larger multi-buy work out worse per unit than a smaller one (e.g.
        // ProArgi-9+ in Ireland: the 4-pack is worse value than the 3-pack),
        // so "highest quantity" would wrongly badge the pricier option.
        $bestValueQuantity = null;
        $bestPerUnit = null;

        foreach ($tiers as $tier) {
            $quantity = (int) ($tier['quantity'] ?? 0);
            $perUnit = $quantity > 0 ? ((float) ($tier['priceOneOff'] ?? 0) / $quantity) : null;

            if ($quantity < 1 || $perUnit === null) {
                continue;
            }

            if ($bestPerUnit === null || $perUnit < $bestPerUnit) {
                $bestPerUnit = $perUnit;
                $bestValueQuantity = $quantity;
            }
        }

        $rows = '';

        foreach ($tiers as $tier) {
            $quantity = (int) ($tier['quantity'] ?? 0);

            if ($quantity < 1) {
                continue;
            }

            $isBest = $quantity === $bestValueQuantity;
            $perUnitOneOff = $this->formatPrice((float) ($tier['priceOneOff'] ?? 0) / $quantity, $currencySymbol);
            $perUnitSubscription = isset($tier['priceSubscription'])
                ? $this->formatPrice((float) $tier['priceSubscription'] / $quantity, $currencySymbol)
                : null;
            $saving = (int) ($tier['savingPercent'] ?? 0);

            $rows .= '
                                    <div class="quantity-pricing-row' . ($isBest ? ' quantity-pricing-row-best' : '') . '">
                                        <span class="quantity-pricing-qty">' . ($quantity === 1 ? '1 (single)' : $quantity . '-pack') . '</span>
                                        <span class="quantity-pricing-price">
                                            <span class="quantity-pricing-oneoff">' . $perUnitOneOff . '</span>'
                . ($perUnitSubscription !== null ? '<span class="quantity-pricing-sub">' . $perUnitSubscription . ' Subscribe &amp; Save</span>' : '') . '
                                            <span class="quantity-pricing-perunit">/unit</span>
                                        </span>'
                . ($saving > 0 ? '<span class="quantity-pricing-badge">Save ' . $saving . '%</span>' : '') . '
                                    </div>';
        }

        if ($rows === '') {
            return '';
        }

        return '
                            <div class="quantity-pricing">
                                <div class="quantity-pricing-label">Buy more, save more</div>
                                ' . $rows . '
                            </div>';
    }

}
