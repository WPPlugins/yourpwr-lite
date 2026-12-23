<?php

declare(strict_types=1);

use YourPWR\Reports\NutrientReferenceResolver;
use YourPWR\Reports\NutrientInfoModal;
use YourPWR\Reports\FoodInfoModal;
use YourPWR\Reports\BodySystemJourneyModal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * [yourpwr_vitamin_mineral_reference] — a standalone, searchable "browse every
 * vitamin and mineral in our database" page, the nutrient-side counterpart
 * to YourPWR_Food_Reference (see that class's own docblock for the pattern
 * this mirrors).
 *
 * Simon's request (30 Sep 2026): "so, lets now talk about the vitamin/
 * mineral knowledgebase, similar to the Food Reference. I think that would
 * be really useful for people to be able to explore." Three follow-up
 * decisions, all Simon's own choices: each tile opens a click-to-open
 * popup (like Food Reference's tile + FoodInfoModal pattern, hence the new
 * NutrientInfoModal here rather than reusing the smaller inline
 * NutrientPopover <details> already used inside the personalised report);
 * a "By Body System" tab is included, reusing the simplified Food ->
 * Vitamin/Mineral -> Body System journey view built earlier this session
 * (BodySystemJourneyResolver::buildAllSimplified(), via
 * BodySystemJourneyModal — its own view toggle already defaults to this
 * "By vitamin/mineral" view, which is exactly this page's own focus); and
 * this lives on its own new page/shortcode rather than as a third tab
 * bolted onto Food Reference, since a vitamin/mineral catalogue and a food
 * catalogue are two different "look something up" starting points even
 * though they share a lot of the same underlying data.
 *
 * Same "no backend to fetch from" approach as YourPWR_Food_Reference/
 * YourPWR_Evidence_Library: the whole ~29-entry vitamin/mineral catalogue
 * (NutrientReferenceResolver::buildAll()) is embedded once as JSON and
 * searched/filtered client-side. FoodInfoModal is ALSO printed on this
 * page (reusing YourPWR_Food_Reference::buildCatalogue() for its data) so a
 * "Best food sources" chip inside a nutrient's own popup can open the same
 * rich food popup used everywhere else on the site, rather than a
 * cut-down duplicate.
 */
class YourPWR_Vitamin_Mineral_Reference
{
    private static bool $assetsPrinted = false;
    private static bool $modalPrinted = false;
    private static int $instanceCount = 0;

    // Statistics page event (YourPWR_Event_Repository, added 30 Sep 2026) — see
    // the matching flag/comment on YourPWR_Food_Reference for why this is once
    // per page load rather than once per shortcode instance.
    private static bool $viewLogged = false;

    public static function register(): void
    {
        add_shortcode('yourpwr_vitamin_mineral_reference', [self::class, 'render']);
    }

    public static function render($atts = []): string
    {
        $knowledgePath = YOURPWR_PLUGIN_DIR . 'knowledgebase';

        $catalogue = NutrientReferenceResolver::buildAll($knowledgePath);
        $entries = $catalogue['entries'] ?? [];

        if (empty($entries)) {
            return '<p class="pwb-food-ref-empty">The vitamin &amp; mineral reference isn\'t available right now — please check back later.</p>';
        }

        if (!self::$viewLogged) {
            self::$viewLogged = true;
            YourPWR_Event_Repository::log('vitamin_mineral_reference_viewed');
        }

        $tiles = '';
        foreach ($entries as $entry) {
            $tiles .= self::renderTile($entry);
        }

        self::$instanceCount++;
        $instanceId = 'pwbNutrientRef' . self::$instanceCount;

        $html = self::assets();

        $html .= '
<div class="theme-green pwb-food-ref pwb-nutrient-ref" id="' . $instanceId . '">

    <div class="pwb-food-ref-tabs">
        <button type="button" class="pwb-food-ref-tab is-active" data-pwb-food-ref-tab="browse">All Vitamins &amp; Minerals</button>
        <button type="button" class="pwb-food-ref-tab" data-pwb-food-ref-tab="bodymap">By Body System</button>
    </div>

    <div class="pwb-food-ref-panel" data-pwb-food-ref-panel="browse">

        <div class="pwb-food-ref-search-row">
            <input type="search" class="pwb-food-ref-search" placeholder="Search vitamins and minerals by name..." aria-label="Search vitamins and minerals">
        </div>

        <div class="pwb-food-ref-filters">
            <button type="button" class="pwb-food-ref-filter-chip is-active" data-pwb-food-ref-group="">All</button>
            <button type="button" class="pwb-food-ref-filter-chip" data-pwb-food-ref-group="vitamin">Vitamins</button>
            <button type="button" class="pwb-food-ref-filter-chip" data-pwb-food-ref-group="mineral">Minerals</button>
        </div>

        <p class="pwb-food-ref-count" data-pwb-food-ref-count></p>

        <div class="pwb-food-ref-grid">' . $tiles . '</div>

        <p class="pwb-food-ref-no-results" hidden>No vitamins or minerals match your search.</p>

    </div>

    <div class="pwb-food-ref-panel" data-pwb-food-ref-panel="bodymap" hidden>' . BodySystemJourneyModal::renderMap() . '</div>

</div>';

        $html .= self::behaviourScript($instanceId);

        // The shared modals + their embedded data + open/close/populate
        // scripts are only ever needed once per page, even if this
        // shortcode is placed more than once — same guard YourPWR_Food_Reference
        // uses for its own FoodInfoModal/BodySystemJourneyModal printing.
        if (!self::$modalPrinted) {
            self::$modalPrinted = true;

            $html .= NutrientInfoModal::renderDataScript($entries);
            $html .= '<div class="theme-green">';
            $html .= NutrientInfoModal::renderModalMarkup();
            $html .= '</div>';
            $html .= NutrientInfoModal::renderScript();

            // The "best food sources" chips open the shared food popup. It
            // used to embed the whole catalogue (about 6 MB) for that; now
            // YourPWR_Food_Reference prints the address each food is fetched
            // from, when it is opened (plan item 6, 26 Oct 2026).
            $html .= class_exists('YourPWR_Food_Reference') ? YourPWR_Food_Reference::food_endpoint_script() : '';
            $html .= '<div class="theme-green">';
            $html .= FoodInfoModal::renderModalMarkup();
            $html .= '</div>';
            $html .= FoodInfoModal::renderScript();

            // The body-system overlay fetches its data when opened (the
            // address is printed with the food one above).
            $html .= '<div class="theme-green">';
            $html .= BodySystemJourneyModal::renderModalMarkup();
            $html .= '</div>';
            $html .= BodySystemJourneyModal::renderScript();
        }

        $html .= YourPWR_Lite_Support::powered_by_html();

        return $html;
    }

    private static function renderTile(array $entry): string
    {
        $id = htmlspecialchars($entry['id']);
        $name = htmlspecialchars($entry['name']);
        $type = ($entry['type'] ?? '') === 'mineral' ? 'mineral' : 'vitamin';
        $typeLabel = $type === 'mineral' ? 'Mineral' : 'Vitamin';
        $subcategory = strtolower($entry['subcategory'] ?? '');
        $searchKey = htmlspecialchars(strtolower($entry['name']) . ' ' . $subcategory);

        // Same rotated-capsule glyph used in the modal header and the
        // PDF's own "Vitamins & Minerals" page hero — one consistent icon
        // for both types, since the "Vitamin"/"Mineral" text under each
        // tile already tells them apart. Reuses .pwb-food-ref-tile-icon's
        // existing 44x44/accent-colour styling as-is, no new CSS needed.
        $icon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><g transform="rotate(-35 12 12)"><rect x="5" y="9" width="14" height="6" rx="3"></rect><line x1="12" y1="9" x2="12" y2="15"></line></g></svg>';

        return '
            <button type="button" class="pwb-food-ref-tile" data-pwb-nutrient-info="' . $id . '" data-pwb-food-ref-group="' . $type . '" data-pwb-food-ref-search="' . $searchKey . '">
                <span class="pwb-food-ref-tile-icon">' . $icon . '</span>
                <span class="pwb-food-ref-tile-name">' . $name . '</span>
                <span class="pwb-food-ref-tile-group">' . $typeLabel . '</span>
            </button>';
    }

    /**
     * Inline styles printed once even if the shortcode is used more than
     * once on the same page — same guard pattern YourPWR_Food_Reference uses
     * for its own styles (and, before that, YourPWR_Portal_Shortcodes).
     */
    private static function assets(): string
    {
        if (self::$assetsPrinted) {
            return '';
        }

        self::$assetsPrinted = true;

        $assetsUrl = defined('YOURPWR_ASSETS_BASE_URL') ? YOURPWR_ASSETS_BASE_URL : '';
        $assetsVersion = function_exists('yourpwr_assets_version') ? yourpwr_assets_version() : '1';

        $html = $assetsUrl !== ''
            ? YourPWR_Assets::stylesheet('yourpwr-pwb', $assetsUrl . '/css/pwb.css', (string) $assetsVersion)
            : '';

        // See the matching block on YourPWR_Food_Reference::assets() for why
        // this is here — the public statistics endpoint URL, embedded once
        // per page for this page's own behaviourScript() to post
        // 'vitamin_mineral_reference_searched' to.
        if (function_exists('rest_url')) {
            $endpointJson = YourPWR_Assets::js_json(rest_url('yourpwr/v1/event'));
            // id + data-no-optimize/-noptimize/-cfasync: YourPWR_Assets::script()
            // adds them to every inline script element this plugin prints.
            $html .= YourPWR_Assets::script('window.YOURPWR_EVENT_ENDPOINT = window.YOURPWR_EVENT_ENDPOINT || ' . $endpointJson . ';', ['id' => 'pwb-vit-min-ref-event-endpoint']);
        }

        return $html;
    }

    /**
     * Identical filter/tab logic to YourPWR_Food_Reference's own
     * behaviourScript() — kept as its own copy rather than a shared helper
     * (same independence reasoning BodySystemJourneyResolver's own
     * docblock gives for staying separate from FoodPathwayResolver): this
     * page's markup only coincidentally matches Food Reference's today,
     * and a change made for one page's sake should never risk the other's
     * already-approved behaviour.
     */
    private static function behaviourScript(string $instanceId): string
    {
        return YourPWR_Assets::script('
(function () {
    var container = document.getElementById("' . $instanceId . '");
    if (!container) { return; }

    // A link such as page/#nutrient-ID (from the body-system, pathway and compound pages) opens that item.
    var deep = /^#nutrient-([A-Za-z0-9]+)$/.exec(window.location.hash || "");
    if (deep) {
        window.addEventListener("load", function () {
            window.setTimeout(function () {
                var opener = document.createElement("button");
                opener.type = "button";
                opener.hidden = true;
                opener.setAttribute("data-pwb-nutrient-info", deep[1]);
                document.body.appendChild(opener);
                opener.click();
                opener.remove();
            }, 250);
        });
    }

    var searchInput = container.querySelector(".pwb-food-ref-search");
    var filterChips = container.querySelectorAll(".pwb-food-ref-filter-chip");
    var tiles = container.querySelectorAll(".pwb-food-ref-tile");
    var countEl = container.querySelector("[data-pwb-food-ref-count]");
    var noResultsEl = container.querySelector(".pwb-food-ref-no-results");
    var tabButtons = container.querySelectorAll(".pwb-food-ref-tab");
    var panels = container.querySelectorAll(".pwb-food-ref-panel");
    var activeGroup = "";

    // Statistics page event (YourPWR_Event_Repository, added 30 Sep 2026) — see
    // the matching block in YourPWR_Food_Reference::behaviourScript() for why
    // this is debounced and only fires for a non-empty search box.
    var searchEventTimer = null;
    function logSearchEvent() {
        if (!window.YOURPWR_EVENT_ENDPOINT || !searchInput.value.trim()) { return; }
        try {
            fetch(window.YOURPWR_EVENT_ENDPOINT, {
                method: "POST",
                headers: {"Content-Type": "application/json"},
                body: JSON.stringify({event_type: "vitamin_mineral_reference_searched"}),
                keepalive: true
            }).catch(function () {});
        } catch (e) {}
    }

    function applyFilter() {
        var term = (searchInput.value || "").trim().toLowerCase();
        var visible = 0;

        tiles.forEach(function (tile) {
            var matchesGroup = !activeGroup || tile.getAttribute("data-pwb-food-ref-group") === activeGroup;
            var matchesSearch = !term || tile.getAttribute("data-pwb-food-ref-search").indexOf(term) !== -1;
            var show = matchesGroup && matchesSearch;
            tile.style.display = show ? "" : "none";
            if (show) { visible++; }
        });

        countEl.textContent = visible + (visible === 1 ? " item" : " items");
        noResultsEl.hidden = visible !== 0;
    }

    searchInput.addEventListener("input", function () {
        applyFilter();
        clearTimeout(searchEventTimer);
        searchEventTimer = setTimeout(logSearchEvent, 800);
    });

    filterChips.forEach(function (chip) {
        chip.addEventListener("click", function () {
            filterChips.forEach(function (c) { c.classList.remove("is-active"); });
            chip.classList.add("is-active");
            activeGroup = chip.getAttribute("data-pwb-food-ref-group") || "";
            applyFilter();
        });
    });

    tabButtons.forEach(function (btn) {
        btn.addEventListener("click", function () {
            var target = btn.getAttribute("data-pwb-food-ref-tab");

            tabButtons.forEach(function (b) { b.classList.remove("is-active"); });
            btn.classList.add("is-active");

            panels.forEach(function (p) {
                p.hidden = p.getAttribute("data-pwb-food-ref-panel") !== target;
            });
        });
    });

    applyFilter();
})();
', ['id' => $instanceId . '-behaviour']);
    }
}
