<?php

declare(strict_types=1);

namespace YourPWR\Reports;

use YourPWR\Recommendation\HiddenDietTags;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "More information" popup shown when someone clicks a food tile in
 * "Your Top Priority Foods" (HighlightFoodsSection) — Simon's request:
 * "if people see a food in the list, by clicking a 'more information'
 * link would give information on that food, plus an image and a
 * nutritional breakdown."
 *
 * This is a static generated report with no backend to fetch from, so
 * the food data (description, active compounds, avatar SVG, nutrition
 * facts) is embedded straight into the page as a small JS data object
 * (window.YOURPWR_FOOD_DATA) keyed by food id, and a single shared modal
 * element is populated from it client-side rather than one modal per
 * tile. Neither existing popover pattern in this codebase (ExplainerPopover,
 * MechanismPopover — both no-JS <details>/<summary>) suits an image +
 * text + data-table popup, so this is a new hand-rolled vanilla-JS
 * overlay, following the same pattern already used for the theme picker
 * and detail-level toggle scripts in ReportBuilder.
 *
 * Only covers foods actually shown in the Top Priority Foods strip
 * (Simon's chosen scope — not the deeper Full Detail food cards), so the
 * embedded data stays small (at most HighlightFoodsSection::MAX_FOODS
 * entries) rather than all 120 foods in the catalogue.
 */
final class FoodInfoModal
{
    /**
     * @param array $foods The same food records HighlightFoodsSection
     *                       renders tiles for (already trimmed to the
     *                       Top Priority Foods list by the caller).
     * @param string|null $knowledgePath When given, each food's linked
     *                       wellness pathways (mechanisms + body systems,
     *                       via FoodPathwayResolver) are resolved and
     *                       embedded too — Simon's request to surface the
     *                       real bioactive/mechanism links in this popup,
     *                       not just the free-text "active compounds"
     *                       list. Optional and backward compatible: the
     *                       existing per-report call sites that don't
     *                       pass it simply keep showing the popup as it
     *                       was before.
     * @return array<string,array> Food id => display data for the modal.
     */
    public static function buildData(array $foods, ?string $knowledgePath = null): array
    {
        $data = [];

        $pathwaysByFood = $knowledgePath !== null
            ? FoodPathwayResolver::buildAll($knowledgePath)
            : [];

        // Allergen/dietary-suitability tags live only in taxonomy/foods.json
        // (Simon's request, 23 Sep 2026: "we have more information about
        // the food - ie allergen/food preference suitability, it would be
        // good to add that as well"). Neither call site's own food record
        // (the report's monograph-based $food, nor the Food Reference
        // page's catalogue record) currently carries these through, so
        // they're read directly here off the same $knowledgePath already
        // used for pathway resolution, rather than threading a new field
        // through ReportDataBuilder/FoodResolver and YourPWR_Food_Reference — a
        // food's allergens/dietaryExclusions are a fixed property of the
        // food itself, not something that varies per report.
        $suitabilityByFood = $knowledgePath !== null
            ? self::loadSuitability($knowledgePath)
            : [];

        foreach ($foods as $food) {

            $id = $food['id'] ?? null;

            if (!$id) {
                continue;
            }

            $suitability = $suitabilityByFood[$id] ?? ['allergens' => [], 'dietaryExclusions' => []];

            $data[$id] = [
                'name'            => $food['identity']['name'] ?? $food['name'] ?? 'Unknown',
                'scientificName'  => $food['identity']['scientificName'] ?? '',
                'commonNames'     => $food['identity']['commonNames'] ?? '',
                'foodGroup'       => $food['classification']['foodGroup'] ?? '',
                'description'     => $food['knowledge']['description'] ?? '',
                'activeCompounds' => $food['knowledge']['activeCompounds'] ?? [],
                'avatar'          => FoodAvatars::render($id, 'pwb-food-modal-avatar'),
                'nutrition'       => $food['nutrition'] ?? null,
                'evidence'        => $food['evidence'] ?? '',
                'evidenceSource'  => $food['evidenceSource'] ?? '',
                // PWR points for THIS person (absent for the fallback
                // foods this person is excluded from, which carry none).
                'pwrPoints'       => isset($food['pwrPoints']) ? (int) $food['pwrPoints'] : null,
                'pwrBand'         => $food['pwrBand'] ?? '',
                // The food's own page, when this site has food pages and the food has one. Null
                // everywhere else, so the popup shows no link.
                'pageUrl'         => function_exists('apply_filters') ? apply_filters('yourpwr_food_page_url', null, (string) $id) : null,
                'allergens'         => array_map([self::class, 'labelize'], $suitability['allergens']),
                'dietaryExclusions' => array_map([self::class, 'labelize'], array_values(array_filter(
                    $suitability['dietaryExclusions'],
                    static fn ($tag): bool => !HiddenDietTags::isHidden((string) $tag)
                ))),
                // A food entirely absent from $pathwaysByFood (no
                // food-bioactives.json or food-nutrients.json entries at
                // all) is exactly as "no observed benefit" as one that
                // resolved to zero pathways after lookup — both mean
                // "nothing on file for this food yet", so both get the
                // same true flag rather than the absent one silently
                // rendering as neither a pathway list nor a caveat.
                'pathways'        => $knowledgePath !== null ? ($pathwaysByFood[$id]['pathways'] ?? []) : null,
                'noObservedBenefit' => $knowledgePath !== null ? ($pathwaysByFood[$id]['noObservedBenefit'] ?? true) : null,
            ];
        }

        return $data;
    }

    /**
     * @return array<string, array{allergens: string[], dietaryExclusions: string[]}>
     *         Keyed by food id, raw slugs (not yet labelized).
     */
    private static function loadSuitability(string $knowledgePath): array
    {
        $foodsFile = rtrim($knowledgePath, '/') . '/taxonomy/foods.json';

        if (!file_exists($foodsFile)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($foodsFile), true);
        $foods = is_array($decoded) ? ($decoded['foods'] ?? []) : [];

        $result = [];
        foreach ($foods as $entry) {
            $id = $entry['id'] ?? null;
            if (!$id) {
                continue;
            }
            $result[$id] = [
                'allergens'         => $entry['allergens'] ?? [],
                'dietaryExclusions' => $entry['dietaryExclusions'] ?? [],
            ];
        }

        return $result;
    }

    /**
     * Turns a taxonomy slug ("tree_nuts", "low_fodmap") into a readable
     * label ("Tree Nuts", "Low FODMAP"). Deliberately independent of the
     * survey form's own option labels (dietaryPreferenceLabels/
     * allergyLabels in ReportDataBuilder) — those describe a PERSON's
     * selected restrictions/preferences and live in WordPress-side form
     * config; this describes a FOOD's fixed tags and has no such config to
     * read, so it's generated directly from the taxonomy slug instead.
     */
    private static function labelize(string $slug): string
    {
        $overrides = [
            'low_fodmap'  => 'Low FODMAP (guide only)',
            'no_red_meat' => 'No Red Meat',
            'keto'        => 'Keto',
            'paleo'       => 'Paleo',
        ];

        if (isset($overrides[$slug])) {
            return $overrides[$slug];
        }

        return ucwords(str_replace('_', ' ', $slug));
    }

    /**
     * Emits the embedded data as a small inline script. Kept separate
     * from the modal markup/behaviour script below so the data blob sits
     * right after the foods section it describes, while the shared modal
     * shell and its script can live once, near the end of the page.
     */
    public static function renderDataScript(array $foods, ?string $knowledgePath = null): string
    {
        $data = self::buildData($foods, $knowledgePath);

        $json = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($json === false) {
            $json = '{}';
        }

        return "\n" . \YourPWR_Assets::script("window.YOURPWR_FOOD_DATA = {$json};") . "\n";
    }

    /**
     * The single shared, hidden modal shell — populated from
     * window.YOURPWR_FOOD_DATA by renderScript()'s behaviour below whenever a
     * "More information" trigger is clicked. Rendered once per report,
     * near the end of the page (see ReportBuilder).
     */
    public static function renderModalMarkup(): string
    {
        return '
<div class="pwb-food-modal-overlay" id="pwbFoodModalOverlay" hidden>
    <div class="pwb-food-modal" role="dialog" aria-modal="true" aria-labelledby="pwbFoodModalTitle">
        <button type="button" class="pwb-food-modal-close" aria-label="Close">&times;</button>

        <div class="pwb-food-modal-header">
            <div class="pwb-food-modal-avatar-wrap" id="pwbFoodModalAvatar"></div>
            <div class="pwb-food-modal-heading">
                <h3 id="pwbFoodModalTitle"></h3>
                <p class="pwb-food-modal-scientific" id="pwbFoodModalScientific"></p>
                <p class="pwb-food-modal-group" id="pwbFoodModalGroup"></p>
                <p class="pwb-food-modal-evidence" id="pwbFoodModalEvidence"></p>
                <p class="pwb-food-modal-pwr" id="pwbFoodModalPwr"></p>
                <p class="pwb-food-modal-page" id="pwbFoodModalPage" hidden></p>
            </div>
        </div>

        <p class="pwb-food-modal-description" id="pwbFoodModalDescription"></p>

        <div class="pwb-food-modal-suitability" id="pwbFoodModalSuitability"></div>

        <div class="pwb-food-modal-compounds" id="pwbFoodModalCompounds"></div>

        <div class="pwb-food-modal-nutrition-block" style="margin-bottom:16px;">
            <div class="pwb-food-modal-nutrition" id="pwbFoodModalNutrition"></div>

            <p class="pwb-food-modal-caveat" style="margin-top:12px;">
                Nutrition values are typical figures per 100g, for general guidance only — not a certified nutrition label. Actual values vary with variety, ripeness, preparation and brand.
            </p>
            <p class="pwb-food-modal-caveat pwb-food-modal-attribution" style="margin-top:6px;">
                Nutrition data comes from published national food composition tables: McCance and Widdowson\'s The Composition of Foods Integrated Dataset (CoFID) 2021, Crown copyright, used under the Open Government Licence v3.0; USDA FoodData Central; and, for some foods, the German BLS 4.0, Canadian Nutrient File 2026, French Ciqual 2020, Swedish Food Agency database, Norwegian Food Composition Table 2026 and Australian Food Composition Database. Each food names the entry it was taken from and lists similar entries in other countries\' tables, or says when its figures are approximate. Full credits are on each food\'s page.
            </p>
        </div>

        <div class="pwb-food-modal-pathways" id="pwbFoodModalPathways"></div>
    </div>
</div>

<div class="pwb-food-journey-overlay" id="pwbFoodJourneyOverlay" hidden>
    <div class="pwb-food-journey-modal" role="dialog" aria-modal="true" aria-labelledby="pwbFoodJourneyTitle">
        <div class="pwb-food-journey-header">
            <button type="button" class="pwb-food-journey-back">&larr; Back to food card</button>
            <h3 id="pwbFoodJourneyTitle"></h3>
            <button type="button" class="pwb-food-journey-close" aria-label="Close">&times;</button>
        </div>
        <p class="pwb-food-journey-intro">
            Follow this food\'s journey from the compounds it contains, through to the mechanisms in the body they support, and the body systems they belong to. Tap any step below to trace just that path.
        </p>
        <div class="pwb-food-journey-body" id="pwbFoodJourneyBody"></div>
    </div>
</div>';
    }

    /**
     * Open/close/populate behaviour. Delegated (event delegation on
     * document, rather than one listener per tile) so it works
     * regardless of how many "More information" triggers exist or when
     * they were added to the page.
     */
    public static function renderScript(): string
    {
        $js = '(function () {
    var overlay = document.getElementById(\'pwbFoodModalOverlay\');

    if (!overlay) {
        return;
    }

    var modal        = overlay.querySelector(\'.pwb-food-modal\');
    var avatarWrap    = document.getElementById(\'pwbFoodModalAvatar\');
    var titleEl        = document.getElementById(\'pwbFoodModalTitle\');
    var scientificEl   = document.getElementById(\'pwbFoodModalScientific\');
    var groupEl         = document.getElementById(\'pwbFoodModalGroup\');
    var evidenceEl      = document.getElementById(\'pwbFoodModalEvidence\');
    var descriptionEl  = document.getElementById(\'pwbFoodModalDescription\');
    var suitabilityEl  = document.getElementById(\'pwbFoodModalSuitability\');
    var compoundsEl    = document.getElementById(\'pwbFoodModalCompounds\');
    var pathwaysEl     = document.getElementById(\'pwbFoodModalPathways\');
    var nutritionEl    = document.getElementById(\'pwbFoodModalNutrition\');
    var closeBtn        = overlay.querySelector(\'.pwb-food-modal-close\');

    var journeyOverlay = document.getElementById(\'pwbFoodJourneyOverlay\');
    var journeyTitleEl = document.getElementById(\'pwbFoodJourneyTitle\');
    var journeyBodyEl  = document.getElementById(\'pwbFoodJourneyBody\');
    var journeyCloseBtn = journeyOverlay ? journeyOverlay.querySelector(\'.pwb-food-journey-close\') : null;
    var journeyBackBtn  = journeyOverlay ? journeyOverlay.querySelector(\'.pwb-food-journey-back\') : null;
    var journeyActiveFilter = null;

    var lastFocused = null;

    function nutritionRow(label, value) {
        if (value === undefined || value === null) {
            return \'\';
        }
        return \'<tr><th scope="row">\' + label + \'</th><td>\' + value + \'</td></tr>\';
    }

    function escText(value) {
        return String(value).replace(/&/g, \'&amp;\').replace(/</g, \'&lt;\').replace(/>/g, \'&gt;\').replace(/"/g, \'&quot;\');
    }

    // Which published entry these figures came from, or an honest "approximate".
    function sourceLine(nutrition) {
        var src = nutrition.source ? String(nutrition.source) : \'\';
        if (src === \'\' || src.indexOf(\'typical value\') === 0) {
            return \'Source: approximate figures, not yet matched to a published food composition entry.\';
        }
        var line = \'Source: \' + escText(src) + \'.\';
        if (nutrition.sourceMatch) {
            line += \' Closest available match (\' + escText(String(nutrition.sourceMatch).replace(/^close:\\s*/, \'\')) + \').\';
        }
        return line + alsoLine(nutrition);
    }

    // Other countries\' tables that list a similar entry whose figures agree with ours.
    function alsoLine(nutrition) {
        var ids = Array.isArray(nutrition.alsoIn) ? nutrition.alsoIn : [];
        if (!ids.length) {
            return \'\';
        }
        var labels = {
            CoFID: \'UK (CoFID)\', USDA: \'USA (USDA)\', BLS: \'Germany (BLS)\', CNF: \'Canada (CNF)\', CIQUAL: \'France (Ciqual)\',
            SLV: \'Sweden (Swedish Food Agency)\', NOR: \'Norway (Norwegian Food Safety Authority)\', AFCD: \'Australia and New Zealand (AFCD)\'
        };
        var own = String(nutrition.sourceId || \'\').split(\':\')[0];
        var ownFamily = own.indexOf(\'USDA\') === 0 ? \'USDA\' : own;
        var seen = {};
        var out = [];
        [\'CoFID\', \'USDA\', \'BLS\', \'CNF\', \'CIQUAL\', \'SLV\', \'NOR\', \'AFCD\'].forEach(function (family) {
            ids.forEach(function (id) {
                var prefix = String(id).split(\':\')[0];
                var f = prefix.indexOf(\'USDA\') === 0 ? \'USDA\' : prefix;
                if (f === family && f !== ownFamily && !seen[f]) {
                    seen[f] = true;
                    out.push(labels[f]);
                }
            });
        });
        return out.length ? \' Similar entries also appear in: \' + escText(out.join(\', \')) + \'.\' : \'\';
    }

    function renderNutrition(nutrition) {
        if (!nutrition) {
            return \'<p class="pwb-food-modal-no-data">No nutrition data available for this food yet.</p>\';
        }

        var note = nutrition.note ? \' <span class="pwb-food-modal-note">(\' + nutrition.note + \')</span>\' : \'\';

        var rows =
            nutritionRow(\'Energy\', nutrition.kcal !== undefined ? nutrition.kcal + \' kcal\' : null) +
            nutritionRow(\'Protein\', nutrition.protein !== undefined ? nutrition.protein + \'g\' : null) +
            nutritionRow(\'Carbohydrates\', nutrition.carbs !== undefined ? nutrition.carbs + \'g\' : null) +
            nutritionRow(\'&nbsp;&nbsp;of which sugars\', nutrition.sugars !== undefined ? nutrition.sugars + \'g\' : null) +
            nutritionRow(\'Fat\', nutrition.fat !== undefined ? nutrition.fat + \'g\' : null) +
            nutritionRow(\'&nbsp;&nbsp;of which saturates\', nutrition.saturates !== undefined ? nutrition.saturates + \'g\' : null) +
            nutritionRow(\'Fibre\', nutrition.fibre !== undefined ? nutrition.fibre + \'g\' : null) +
            nutritionRow(\'Salt\', nutrition.salt !== undefined ? nutrition.salt + \'g\' : null);

        var table =
            \'<h4>Typical nutrition per 100g\' + note + \'</h4>\' +
            \'<table class="pwb-food-modal-nutrition-table"><tbody>\' + rows + \'</tbody></table>\';

        table += \'<p class="pwb-food-modal-caveat pwb-food-modal-source">\' + sourceLine(nutrition) + \'</p>\';

        if (nutrition.highlights && nutrition.highlights.length) {
            var items = nutrition.highlights.map(function (h) {
                var name = h[0], amount = h[1], pct = h[2];
                var pctText = (pct && pct !== \'-\') ? \' (\' + pct + \' RI)\' : \'\';
                return \'<li><strong>\' + name + \'</strong>: \' + amount + pctText + \'</li>\';
            }).join(\'\');

            table += \'<h4 class="pwb-food-modal-highlights-heading">Standout nutrients</h4><ul class="pwb-food-modal-highlights">\' + items + \'</ul>\';
        }

        return table;
    }

    function renderSuitability(allergens, dietaryExclusions) {
        var hasAllergens = allergens && allergens.length;
        var hasExclusions = dietaryExclusions && dietaryExclusions.length;

        if (!hasAllergens && !hasExclusions) {
            return \'<p class="pwb-food-modal-suitability-clear">No known allergens on file, and no dietary preference exclusions on file.</p>\';
        }

        var html = \'\';

        if (hasAllergens) {
            html += \'<div class="pwb-food-modal-suitability-row pwb-food-modal-suitability-allergens">\' +
                \'<span class="pwb-food-modal-suitability-label">Contains:</span> \' +
                allergens.map(function (a) { return \'<span class="pwb-food-modal-tag pwb-food-modal-tag-allergen">\' + a + \'</span>\'; }).join(\' \') +
                \'</div>\';
        }

        if (hasExclusions) {
            html += \'<div class="pwb-food-modal-suitability-row pwb-food-modal-suitability-exclusions">\' +
                \'<span class="pwb-food-modal-suitability-label">Not suitable for:</span> \' +
                dietaryExclusions.map(function (d) { return \'<span class="pwb-food-modal-tag pwb-food-modal-tag-exclusion">\' + d + \'</span>\'; }).join(\' \') +
                \'</div>\';
        }

        return html;
    }


    /* ---- "Which top pathways does this food support": food -> pathways -> body systems.
       A browser copy of Components\\FoodJourneyDiagram (same layout, same CSS classes),
       so the graph can be drawn for any food from the embedded data. Shown at the top of
       the pathways in this popup and in the Super Simple food picker. Display only. ---- */
    function fgEsc(s) {
        return String(s).replace(/&/g, \'&amp;\').replace(/</g, \'&lt;\').replace(/>/g, \'&gt;\').replace(/"/g, \'&quot;\');
    }

    function fgWrap(label) {
        var words = String(label).split(\' \'), lines = [], cur = \'\';
        words.forEach(function (w) {
            if (cur === \'\') { cur = w; }
            else if ((cur + \' \' + w).length <= 22) { cur += \' \' + w; }
            else { lines.push(cur); cur = w; }
        });
        lines.push(cur);
        return lines.length <= 2 ? lines : [lines[0], lines.slice(1).join(\' \')];
    }

    function fgRows(n) {
        var out = [], i;
        if (n <= 1) { return [53]; }
        for (i = 0; i < n; i++) { out.push(53 + i * 46); }
        return out;
    }

    function fgR(v, d) { var k = Math.pow(10, d || 0); return Math.round(v * k) / k; }

    function fgLink(x1, y1, x2, y2, s, minS, maxS) {
        var f = Math.max(0, Math.min(1, (s - minS) / (maxS - minS)));
        var w = 2 + f * 4.5, mix = 18 + f * 70, mx = x1 + (x2 - x1) / 2;
        return \'<path class="pathway-journey-link" d="M \' + fgR(x1, 1) + \' \' + fgR(y1, 1) + \' C \' + fgR(mx, 1) + \' \' + fgR(y1, 1) + \', \' + fgR(mx, 1) + \' \' + fgR(y2, 1) + \', \' + fgR(x2, 1) + \' \' + fgR(y2, 1) +
            \'" style="stroke:color-mix(in srgb, var(--primary) \' + fgR(mix, 1) + \'%, var(--surface));stroke-width:\' + fgR(w, 2) + \';" />\';
    }

    function fgNode(x, y, label, type) {
        var lines = fgWrap(label), lh = 13, tbh = lines.length * lh, sy = y - tbh / 2 + lh * 0.78, maxLen = 0, spans = \'\';
        lines.forEach(function (l, i) {
            maxLen = Math.max(maxLen, l.length);
            spans += \'<tspan x="\' + fgR(x + 12, 1) + \'" y="\' + fgR(sy + i * lh, 1) + \'">\' + fgEsc(l) + \'</tspan>\';
        });
        var cw = Math.max(46, maxLen * 6.4) + 20, ch = tbh + 14;
        return \'<g class="pathway-journey-node pathway-journey-node-\' + type + \'">\' +
            \'<rect class="pathway-journey-chip" x="\' + fgR(x - 6, 1) + \'" y="\' + fgR(y - ch / 2, 1) + \'" width="\' + fgR(cw, 1) + \'" height="\' + fgR(ch, 1) + \'" rx="8"></rect>\' +
            \'<circle class="pathway-journey-dot pathway-journey-dot-\' + type + \'" cx="\' + fgR(x, 1) + \'" cy="\' + fgR(y, 1) + \'" r="3.6"></circle>\' +
            \'<text class="pathway-journey-label">\' + spans + \'</text></g>\';
    }

    function renderFoodGraph(foodName, pathways) {
        pathways = (pathways || []).slice(0, 5);
        if (!foodName || !pathways.length) { return \'\'; }

        var weight = {}, order = [];
        pathways.forEach(function (p) {
            (p.bodySystems || []).forEach(function (s) {
                if (!(s in weight)) { weight[s] = 0; order.push(s); }
                weight[s] = Math.max(weight[s], +p.strength || 0);
            });
        });
        order = order.map(function (s, i) { return [s, i]; })
            .sort(function (a, b) { return (weight[b[0]] - weight[a[0]]) || (a[1] - b[1]); })
            .slice(0, 5).map(function (x) { return x[0]; });
        if (!order.length) { return \'\'; }

        var all = pathways.map(function (p) { return +p.strength || 0; }).concat(order.map(function (s) { return weight[s]; }));
        var minS = Math.min.apply(null, all), maxS = Math.max.apply(null, all);
        if (maxS <= minS) { maxS = minS + 1; }

        var py = fgRows(pathways.length), sy = fgRows(order.length), fy = fgRows(1)[0];
        var rows = Math.max(pathways.length, order.length, 1);
        var height = 30 + 20 + Math.max(1, rows - 1) * 46 + 46;
        var links = \'\', nodes = \'\';

        pathways.forEach(function (p, i) {
            links += fgLink(22, fy, 372, py[i], +p.strength || 0, minS, maxS);
        });
        pathways.forEach(function (p, i) {
            (p.bodySystems || []).forEach(function (s) {
                var j = order.indexOf(s);
                if (j < 0) { return; }
                links += fgLink(388, py[i], 782, sy[j], +p.strength || 0, minS, maxS);
            });
        });
        nodes += fgNode(14, fy, foodName, \'food\');
        pathways.forEach(function (p, i) { nodes += fgNode(380, py[i], p.name || \'\', \'mechanism\'); });
        order.forEach(function (s, j) { nodes += fgNode(790, sy[j], s, \'system\'); });

        var svg = \'<svg class="pathway-journey-svg" viewBox="0 0 980 \' + Math.round(height) + \'" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Diagram: \' + fgEsc(foodName) + \' leading through the top pathways it supports to the body systems they help">\' + links + nodes + \'</svg>\';

        return \'<div class="pathway-journey-diagram">\' +
            \'<div class="pathway-journey-col-labels"><span>\' + fgEsc(foodName) + \'</span><span>Top pathways it supports</span><span>Body systems supported</span></div>\' +
            svg +
            \'<div class="pathway-journey-legend"><span class="pathway-journey-legend-label">Link strength / evidence weight:</span>\' +
            \'<span class="pathway-journey-legend-ramp">\' +
            \'<span class="pathway-journey-ramp-swatch" style="background:color-mix(in srgb, var(--primary) 18%, var(--surface))"></span>\' +
            \'<span class="pathway-journey-ramp-swatch" style="background:color-mix(in srgb, var(--primary) 53%, var(--surface))"></span>\' +
            \'<span class="pathway-journey-ramp-swatch" style="background:color-mix(in srgb, var(--primary) 88%, var(--surface))"></span></span>\' +
            \'<span>weaker &rarr; stronger</span></div></div>\';
    }

    window.PwbFoodGraph = { render: renderFoodGraph };

    function renderPathways(pathways, noObservedBenefit, foodName) {
        if (noObservedBenefit) {
            return \'<p class="pwb-food-modal-no-data">We don\\\'t yet have an established wellness pathway on file for this food — that\\\'s a gap in our data, not a sign it has no value in a healthy diet.</p>\';
        }

        if (!pathways || !pathways.length) {
            return \'\';
        }

        var items = pathways.map(function (p) {
            var systems = (p.bodySystems || []).join(\', \');
            var compounds = (p.compounds || []).join(\', \');
            return \'<li class="pwb-food-modal-pathway">\' +
                \'<div class="pwb-food-modal-pathway-name">\' + p.name + \'</div>\' +
                (p.plainEnglish ? \'<div class="pwb-food-modal-pathway-plain">\' + p.plainEnglish + \'</div>\' : \'\') +
                \'<div class="pwb-food-modal-pathway-meta">\' +
                    \'<span class="pwb-food-modal-pathway-systems">\' + systems + \'</span>\' +
                    (p.evidence ? \'<span class="pwb-food-modal-pathway-evidence">Research strength: \' + p.evidence + (p.evidenceSource ? \' — Draws on: \' + p.evidenceSource : \'\') + \'</span>\' : \'\') +
                \'</div>\' +
                (compounds ? \'<div class="pwb-food-modal-pathway-compounds">Via: \' + compounds + \'</div>\' : \'\') +
                \'</li>\';
        }).join(\'\');

        var graph = renderFoodGraph(foodName, pathways);

        return (graph ? \'<h4>Top pathways this food supports</h4>\' + graph : \'\') +
            \'<h4>Wellness pathways this food supports</h4><ul class="pwb-food-modal-pathway-list">\' + items + \'</ul>\' +
            \'<button type="button" class="pwb-food-journey-trigger">Explore the full nutrition journey &rarr;</button>\';
    }

    function journeyChip(type, value) {
        return \'<span class="pwb-food-journey-chip pwb-food-journey-chip-\' + type +
            \'" data-pwb-journey-type="\' + type + \'" data-pwb-journey-value="\' + value.replace(/"/g, \'&quot;\') + \'">\' +
            value + \'</span>\';
    }

    function journeyArrow() {
        return \'<span class="pwb-food-journey-arrow" aria-hidden="true">&rarr;</span>\';
    }

    /**
     * Renders one connected step-flow row per pathway: Food -> Compound(s)
     * -> Mechanism -> Body System(s). Every food/compound/mechanism/body
     * system chip carries the raw values it represents so applyJourneyFilter()
     * can dim every row that doesn\'t share a clicked value, tracing that
     * one thread through however many pathways the food has — this is the
     * "graphically traverse food -> bioactive -> mechanism -> body system"
     * request, kept as plain chip rows (no chart library) rather than a
     * node-graph, in line with the rest of this popup\'s hand-rolled style.
     */
    function renderJourney(foodName, pathways) {
        if (!pathways || !pathways.length) {
            return \'<p class="pwb-food-modal-no-data">We don\\\'t yet have an established wellness pathway on file for this food.</p>\';
        }

        var rows = pathways.map(function (p, index) {
            var compounds = p.compounds || [];
            var systems = p.bodySystems || [];

            var compoundChips = compounds.map(function (c) { return journeyChip(\'compound\', c); }).join(\'\');
            var systemChips = systems.map(function (s) { return journeyChip(\'bodysystem\', s); }).join(\'\');

            var meta = (p.evidence ? \'<span class="pwb-food-journey-evidence">Research strength: \' + p.evidence + (p.evidenceSource ? \' — Draws on: \' + p.evidenceSource : \'\') + \'</span>\' : \'\') +
                (p.plainEnglish ? \'<span class="pwb-food-journey-plain">\' + p.plainEnglish + \'</span>\' : \'\');

            return \'<div class="pwb-food-journey-row" data-pwb-journey-row="\' + index + \'" \' +
                \'data-pwb-journey-compounds="\' + compounds.join(\'|\').replace(/"/g, \'&quot;\') + \'" \' +
                \'data-pwb-journey-mechanism="\' + p.name.replace(/"/g, \'&quot;\') + \'" \' +
                \'data-pwb-journey-bodysystems="\' + systems.join(\'|\').replace(/"/g, \'&quot;\') + \'">\' +
                \'<div class="pwb-food-journey-chain">\' +
                    journeyChip(\'food\', foodName) + journeyArrow() +
                    compoundChips + journeyArrow() +
                    journeyChip(\'mechanism\', p.name) + journeyArrow() +
                    systemChips +
                \'</div>\' +
                (meta ? \'<div class="pwb-food-journey-meta">\' + meta + \'</div>\' : \'\') +
                \'</div>\';
        }).join(\'\');

        return \'<div class="pwb-food-journey-reset-row">\' +
                \'<button type="button" class="pwb-food-journey-reset" hidden>Show all pathways &times;</button>\' +
            \'</div>\' +
            rows;
    }

    function applyJourneyFilter() {
        var rows = journeyBodyEl.querySelectorAll(\'.pwb-food-journey-row\');
        var resetBtn = journeyBodyEl.querySelector(\'.pwb-food-journey-reset\');
        var chips = journeyBodyEl.querySelectorAll(\'.pwb-food-journey-chip\');

        chips.forEach(function (chip) {
            var isActive = journeyActiveFilter &&
                chip.getAttribute(\'data-pwb-journey-type\') === journeyActiveFilter.type &&
                chip.getAttribute(\'data-pwb-journey-value\') === journeyActiveFilter.value;
            chip.classList.toggle(\'is-active\', !!isActive);
        });

        if (!journeyActiveFilter) {
            rows.forEach(function (row) { row.classList.remove(\'is-dimmed\'); row.classList.remove(\'is-highlighted\'); });
            if (resetBtn) { resetBtn.hidden = true; }
            return;
        }

        if (resetBtn) { resetBtn.hidden = false; }

        rows.forEach(function (row) {
            var matches = false;

            if (journeyActiveFilter.type === \'compound\') {
                matches = (row.getAttribute(\'data-pwb-journey-compounds\') || \'\').split(\'|\').indexOf(journeyActiveFilter.value) !== -1;
            } else if (journeyActiveFilter.type === \'mechanism\') {
                matches = row.getAttribute(\'data-pwb-journey-mechanism\') === journeyActiveFilter.value;
            } else if (journeyActiveFilter.type === \'bodysystem\') {
                matches = (row.getAttribute(\'data-pwb-journey-bodysystems\') || \'\').split(\'|\').indexOf(journeyActiveFilter.value) !== -1;
            } else {
                matches = true; // \'food\' chip — every row matches, nothing to trace beyond itself
            }

            row.classList.toggle(\'is-highlighted\', matches);
            row.classList.toggle(\'is-dimmed\', !matches);
        });
    }

    function openJourneyModal() {
        var data = (window.YOURPWR_FOOD_DATA || {})[currentFoodId];

        if (!data || !journeyOverlay) {
            return;
        }

        journeyActiveFilter = null;
        journeyTitleEl.textContent = (data.name || \'\') + \' — nutrition journey\';
        journeyBodyEl.innerHTML = renderJourney(data.name || \'\', data.pathways);

        overlay.hidden = true;
        journeyOverlay.hidden = false;
    }

    function closeJourneyModal(returnToCard) {
        journeyOverlay.hidden = true;
        journeyActiveFilter = null;

        if (returnToCard) {
            overlay.hidden = false;
        } else {
            closeModal();
        }
    }

    var currentFoodId = null;

    function populate(foodId) {
        var data = (window.YOURPWR_FOOD_DATA || {})[foodId];

        if (!data) {
            return false;
        }

        currentFoodId = foodId;

        avatarWrap.innerHTML = data.avatar || \'\';
        titleEl.textContent = data.name || \'\';
        scientificEl.textContent = data.scientificName || \'\';
        scientificEl.style.display = data.scientificName ? \'\' : \'none\';
        groupEl.textContent = data.foodGroup || \'\';
        groupEl.style.display = data.foodGroup ? \'\' : \'none\';
        // "Evidence: High — Draws on: NHS" — this food\'s own evidence rating,
        // shown alongside its name/group rather than mixed in with the
        // per-pathway evidence badges further down (see renderPathways),
        // which grade a specific mechanism, not the food as a whole.
        var evidenceText = data.evidence
            ? \'Research strength: \' + data.evidence + (data.evidenceSource ? \' — Draws on: \' + data.evidenceSource : \'\')
            : \'\';
        evidenceEl.textContent = evidenceText;
        evidenceEl.style.display = evidenceText ? \'\' : \'none\';
        var pwrEl = document.getElementById(\'pwbFoodModalPwr\');
        if (pwrEl) {
            var pwrText = (data.pwrPoints !== null && data.pwrPoints !== undefined)
                ? \'For you: \' + data.pwrPoints + \' PWR points\' + \'\'
                : \'\';
            pwrEl.textContent = pwrText;
            pwrEl.style.display = pwrText ? \'\' : \'none\';
        }
        // Link to the food\'s own page, only where one exists (see \'pageUrl\' in buildData).
        var pageEl = document.getElementById(\'pwbFoodModalPage\');
        if (pageEl) {
            pageEl.textContent = \'\';
            if (data.pageUrl && /^https?:\\/\\//.test(data.pageUrl)) {
                var pageLink = document.createElement(\'a\');
                pageLink.href = data.pageUrl;
                pageLink.target = \'_blank\';
                pageLink.rel = \'noopener\';
                pageLink.title = \'Opens in a new tab\';
                pageLink.textContent = \'See the full page for \' + (data.name || \'this food\') + \' \\u2192\';
                pageEl.appendChild(pageLink);
                pageEl.hidden = false;
            } else {
                pageEl.hidden = true;
            }
        }
        descriptionEl.textContent = data.description || \'\';
        descriptionEl.style.display = data.description ? \'\' : \'none\';

        suitabilityEl.innerHTML = renderSuitability(data.allergens, data.dietaryExclusions);

        if (data.activeCompounds && data.activeCompounds.length) {
            compoundsEl.innerHTML = \'<h4>Active compounds</h4><ul>\' +
                data.activeCompounds.map(function (c) { return \'<li>\' + c + \'</li>\'; }).join(\'\') +
                \'</ul>\';
            compoundsEl.style.display = \'\';
        } else {
            compoundsEl.innerHTML = \'\';
            compoundsEl.style.display = \'none\';
        }

        nutritionEl.innerHTML = renderNutrition(data.nutrition);

        var pathwaysHtml = renderPathways(data.pathways, data.noObservedBenefit, data.name);
        pathwaysEl.innerHTML = pathwaysHtml;
        pathwaysEl.style.display = pathwaysHtml ? \'\' : \'none\';
        modal.classList.toggle(\'pwb-food-modal--wide\', pathwaysHtml.indexOf(\'pathway-journey-svg\') > -1);

        return true;
    }

    function showModal() {
        if (overlay.hidden) {
            lastFocused = document.activeElement;
        }
        overlay.hidden = false;
        document.body.classList.add(\'pwb-modal-open\');
        closeBtn.focus();
    }

    // Reference pages (Food Guide, Vitamin and Mineral Guide) do not embed
    // the whole catalogue any more: they set window.YOURPWR_FOOD_ENDPOINT and
    // each food is fetched the first time it is opened, then kept in
    // window.YOURPWR_FOOD_DATA so the second open is instant. A report page
    // embeds its data and never sets the endpoint, so for it nothing here
    // changes.
    var wantedFoodId = null;

    function loadFood(foodId, done) {
        var base = window.YOURPWR_FOOD_ENDPOINT;

        if (!base || !window.fetch) {
            done(false);
            return;
        }

        var url = base + (base.indexOf(\'?\') === -1 ? \'?\' : \'&\') +
            \'id=\' + encodeURIComponent(foodId) +
            \'&v=\' + encodeURIComponent(window.YOURPWR_FOOD_VER || \'\');

        fetch(url, { credentials: \'same-origin\' })
            .then(function (r) {
                if (!r.ok) { throw new Error(\'bad status\'); }
                return r.json();
            })
            .then(function (d) {
                if (!d || typeof d !== \'object\' || !d.name) { throw new Error(\'bad data\'); }
                window.YOURPWR_FOOD_DATA = window.YOURPWR_FOOD_DATA || {};
                window.YOURPWR_FOOD_DATA[foodId] = d;
                done(true);
            })
            .catch(function () { done(false); });
    }

    function showMessage(title, text) {
        currentFoodId = null;
        avatarWrap.innerHTML = \'\';
        titleEl.textContent = title;
        [scientificEl, groupEl, evidenceEl, compoundsEl, pathwaysEl, suitabilityEl].forEach(function (el) {
            el.innerHTML = \'\';
            el.style.display = \'none\';
        });
        var pwrEl = document.getElementById(\'pwbFoodModalPwr\');
        if (pwrEl) { pwrEl.style.display = \'none\'; }
        descriptionEl.textContent = text;
        descriptionEl.style.display = text ? \'\' : \'none\';
        nutritionEl.innerHTML = \'\';
        modal.classList.remove(\'pwb-food-modal--wide\');
    }

    function openModal(foodId) {
        wantedFoodId = foodId;

        if (populate(foodId)) {
            showModal();
            return;
        }

        if (!window.YOURPWR_FOOD_ENDPOINT) {
            return;
        }

        showMessage(\'Loading…\', \'\');
        showModal();

        loadFood(foodId, function (ok) {
            // Closed, or a different food opened, while this one loaded.
            if (wantedFoodId !== foodId || overlay.hidden) {
                return;
            }
            if (!ok || !populate(foodId)) {
                showMessage(\'Sorry, we could not load that food\', \'Please check your connection and try again.\');
            }
        });
    }

    function closeModal() {
        wantedFoodId = null;
        overlay.hidden = true;
        document.body.classList.remove(\'pwb-modal-open\');
        if (lastFocused && typeof lastFocused.focus === \'function\') {
            lastFocused.focus();
        }
    }

    document.addEventListener(\'click\', function (e) {
        var trigger = e.target.closest(\'[data-pwb-food-info]\');
        if (trigger) {
            e.preventDefault();
            openModal(trigger.getAttribute(\'data-pwb-food-info\'));
            return;
        }

        var pick = e.target.closest(\'[data-pwb-food-graph]\');
        if (pick) {
            var pid = pick.getAttribute(\'data-pwb-food-graph\');
            var pdata = (window.YOURPWR_FOOD_DATA || {})[pid];
            var box = pick.closest(\'.pwb-ss-food-picker\');
            var target = box ? box.querySelector(\'.pwb-ss-food-graph\') : null;
            if (pdata && target) {
                var g = renderFoodGraph(pdata.name, pdata.pathways);
                target.innerHTML = g || \'<p class="pwb-food-modal-no-data">No pathway graph on file for this food yet.</p>\';
                box.querySelectorAll(\'[data-pwb-food-graph]\').forEach(function (b) {
                    b.setAttribute(\'aria-pressed\', b === pick ? \'true\' : \'false\');
                });
                var more = box.querySelector(\'[data-pwb-food-info]\');
                if (more) { more.setAttribute(\'data-pwb-food-info\', pid); more.textContent = \'More about \' + pdata.name + \' \\u2192\'; }
            }
            return;
        }

        if (e.target.closest(\'.pwb-food-journey-trigger\')) {
            openJourneyModal();
            return;
        }

        var journeyChipEl = e.target.closest(\'.pwb-food-journey-chip\');
        if (journeyChipEl && journeyOverlay && !journeyOverlay.hidden) {
            var type = journeyChipEl.getAttribute(\'data-pwb-journey-type\');
            var value = journeyChipEl.getAttribute(\'data-pwb-journey-value\');

            if (journeyActiveFilter && journeyActiveFilter.type === type && journeyActiveFilter.value === value) {
                journeyActiveFilter = null; // clicking the same chip again clears the trace
            } else {
                journeyActiveFilter = { type: type, value: value };
            }

            applyJourneyFilter();
            return;
        }

        if (e.target.closest(\'.pwb-food-journey-reset\')) {
            journeyActiveFilter = null;
            applyJourneyFilter();
            return;
        }

        if (journeyOverlay && !journeyOverlay.hidden &&
            (e.target === journeyOverlay || e.target.closest(\'.pwb-food-journey-close\'))) {
            closeJourneyModal(false);
            return;
        }

        if (journeyOverlay && !journeyOverlay.hidden && e.target.closest(\'.pwb-food-journey-back\')) {
            closeJourneyModal(true);
            return;
        }

        if (e.target === overlay || e.target.closest(\'.pwb-food-modal-close\')) {
            closeModal();
        }
    });

    document.addEventListener(\'keydown\', function (e) {
        if (e.key !== \'Escape\') {
            return;
        }

        if (journeyOverlay && !journeyOverlay.hidden) {
            closeJourneyModal(true);
        } else if (!overlay.hidden) {
            closeModal();
        }
    });
})();';

        return "\n" . \YourPWR_Assets::script($js);
    }
}
