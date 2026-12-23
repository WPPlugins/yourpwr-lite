<?php

declare(strict_types=1);

use YourPWR\Loader\MonographParser;
use YourPWR\Reports\FoodAvatars;
use YourPWR\Reports\FoodInfoModal;
use YourPWR\Reports\BodySystemJourneyModal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * [yourpwr_food_reference] — a standalone, searchable "browse every food in
 * our database" page, dropped into any ordinary WordPress page the same
 * way the portal shortcodes are (see YourPWR_Portal_Shortcodes's own
 * docblock for that pattern).
 *
 * Simon's request (22 Sep 2026): a place people can search the whole
 * food catalogue and click through to the same "more information" popup
 * already used elsewhere in the report, now showing the real linked
 * bioactive/nutrient -> mechanism -> body system pathways too (see
 * FoodInfoModal's pathways block, and FoodPathwayResolver).
 *
 * Deliberately a SEPARATE page rather than a section embedded inside
 * every generated report: the catalogue is identical for every visitor
 * (it doesn't depend on anyone's quiz answers), so it lives here and the
 * report links to it (see ReportBuilder's "Explore the full Food
 * Reference" link, gated on YourPWR_Settings::food_reference_url()) instead
 * of re-sending the same food data inside every single person's own
 * report page. Simon's call, 22 Sep 2026.
 *
 * 26 Oct 2026 (plan items 6 and 48): no longer one page of 690 foods with
 * 6 MB of popup data embedded. The page is a hub of food groups, each
 * group has its own address (see YourPWR_Food_Guide), and a food's popup data
 * is fetched from a small cacheable route the first time that food is
 * opened. See render() below.
 */
class YourPWR_Food_Reference
{
    private static bool $assetsPrinted = false;
    private static bool $modalPrinted = false;
    private static bool $endpointPrinted = false;
    private static int $instanceCount = 0;

    // Statistics page event (YourPWR_Event_Repository, added 30 Sep 2026) — one
    // per page load, not one per shortcode instance: this page has no
    // consultant context of its own (Simon's example list explicitly named
    // "evidence library searched", not "loaded twice on the same page"),
    // and the shortcode can legitimately appear more than once on the same
    // page (see $instanceCount just above, which exists for that same
    // reason) — logged only the first time render() actually has a
    // catalogue to show, same guard shape as $assetsPrinted/$modalPrinted.
    private static bool $viewLogged = false;

    public static function register(): void
    {
        add_shortcode('yourpwr_food_reference', [self::class, 'render']);
    }

    /**
     * 26 Oct 2026 (plan items 6 and 48): the page no longer prints 690 foods
     * and 6 MB of popup data in one go. It has three shapes:
     *
     *  - "hub": the food groups as cards, with a search over every food.
     *  - "group": one food group's tiles, on its own address
     *    (/food-guide/fish-and-seafood/), see YourPWR_Food_Guide.
     *  - "all": the old single page of every food with group chips. Only used
     *    where group pages are not possible (the shortcode in a post or a
     *    widget rather than a page).
     *
     * Tiles are drawn from the light index (YourPWR_Food_Guide::index()), and a
     * food's popup data is fetched the first time that food is opened.
     */
    public static function render($atts = []): string
    {
        $index = YourPWR_Food_Guide::index();

        if (empty($index)) {
            return '<p class="pwb-food-ref-empty">The food reference isn\'t available right now — please check back later.</p>';
        }

        if (!self::$viewLogged) {
            self::$viewLogged = true;
            YourPWR_Event_Repository::log('food_reference_viewed');
        }

        YourPWR_Food_Guide::remember_page();

        $group = YourPWR_Food_Guide::current_group();
        $mode = $group !== null ? 'group' : (YourPWR_Food_Guide::is_guide_page() ? 'hub' : 'all');

        self::$instanceCount++;
        $instanceId = 'pwbFoodRef' . self::$instanceCount;

        $html = self::assets() . self::food_endpoint_script();

        if ($mode === 'group') {
            $html .= self::renderGroup($group, $index, $instanceId);
        } elseif ($mode === 'hub') {
            $html .= self::renderHub($index, $instanceId);
        } else {
            $html .= self::renderAll($index, $instanceId);
        }

        $html .= self::behaviourScript($instanceId, $mode);

        // The shared popup shell and its script are only ever needed once per
        // page. There is no data script any more: each food is fetched when
        // opened (see FoodInfoModal's loadFood()).
        if (!self::$modalPrinted) {
            self::$modalPrinted = true;
            $html .= '<div class="theme-green">';
            $html .= FoodInfoModal::renderModalMarkup();
            $html .= '</div>';
            $html .= FoodInfoModal::renderScript();

            // The body-system map (hub and legacy page only) shares the same
            // "print once" rule: the overlay it opens, and the data behind
            // it, only need to exist once per page.
            if ($mode !== 'group') {
                // No data script: each body system is fetched when its
                // overlay is first opened (see food_endpoint_script()).
                $html .= '<div class="theme-green">';
                $html .= BodySystemJourneyModal::renderModalMarkup();
                $html .= '</div>';
                $html .= BodySystemJourneyModal::renderScript();
            }
        }

        $html .= YourPWR_Lite_Support::powered_by_html();

        return $html;
    }

    private static function renderHub(array $index, string $instanceId): string
    {
        $groups = YourPWR_Food_Guide::groups();

        $cards = '';
        foreach ($groups as $g) {
            $icons = '';
            foreach ($g['sample'] as $foodId) {
                $icons .= FoodAvatars::render($foodId, 'pwb-icon pwb-food-ref-card-icon');
            }
            $cards .= '
            <a class="pwb-food-ref-group-card" href="' . esc_url(YourPWR_Food_Guide::group_url($g['slug'])) . '">
                <span class="pwb-food-ref-group-card-icons">' . $icons . '</span>
                <span class="pwb-food-ref-group-card-name">' . esc_html($g['name']) . '</span>
                <span class="pwb-food-ref-group-card-count">' . (int) $g['count'] . ' foods</span>
                <span class="pwb-food-ref-group-card-blurb">' . esc_html($g['blurb']) . '</span>
            </a>';
        }

        return '
<div class="theme-green pwb-food-ref" id="' . $instanceId . '" data-pwb-food-ref-mode="hub">

    <div class="pwb-food-ref-tabs">
        <button type="button" class="pwb-food-ref-tab is-active" data-pwb-food-ref-tab="browse">Food groups</button>
        <button type="button" class="pwb-food-ref-tab" data-pwb-food-ref-tab="bodymap">By Body System</button>
    </div>

    <div class="pwb-food-ref-panel" data-pwb-food-ref-panel="browse">

        <div class="pwb-food-ref-search-row">
            <input type="search" class="pwb-food-ref-search" placeholder="Search all ' . count($index) . ' foods by name..." aria-label="Search all foods">
        </div>

        <div class="pwb-food-ref-results" data-pwb-food-ref-results hidden>
            <p class="pwb-food-ref-count" data-pwb-food-ref-count></p>
            <div class="pwb-food-ref-result-list" data-pwb-food-ref-result-list></div>
        </div>

        <div data-pwb-food-ref-groups>
            <p class="pwb-food-ref-count">' . count($index) . ' foods in ' . count($groups) . ' groups. Pick a group to browse it.</p>
            <div class="pwb-food-ref-group-grid">' . $cards . '</div>
        </div>

    </div>

    <div class="pwb-food-ref-panel" data-pwb-food-ref-panel="bodymap" hidden>' . BodySystemJourneyModal::renderMap() . '</div>

</div>';
    }

    private static function renderGroup(array $group, array $index, string $instanceId): string
    {
        $tiles = '';
        foreach ($index as $food) {
            if ($food['slug'] === $group['slug']) {
                $tiles .= self::renderTile($food);
            }
        }

        $groups = YourPWR_Food_Guide::groups();
        $slugs = array_keys($groups);
        $pos = array_search($group['slug'], $slugs, true);
        $prev = $pos !== false && $pos > 0 ? $groups[$slugs[$pos - 1]] : null;
        $next = $pos !== false && $pos < count($slugs) - 1 ? $groups[$slugs[$pos + 1]] : null;

        $others = '';
        foreach ($groups as $g) {
            if ($g['slug'] === $group['slug']) {
                continue;
            }
            $others .= '<a class="pwb-food-ref-more-link" href="' . esc_url(YourPWR_Food_Guide::group_url($g['slug'])) . '">' . esc_html($g['name']) . '</a>';
        }

        $prevNext = '';
        if ($prev) {
            $prevNext .= '<a class="pwb-food-ref-prev" href="' . esc_url(YourPWR_Food_Guide::group_url($prev['slug'])) . '">&larr; ' . esc_html($prev['name']) . '</a>';
        }
        if ($next) {
            $prevNext .= '<a class="pwb-food-ref-next" href="' . esc_url(YourPWR_Food_Guide::group_url($next['slug'])) . '">' . esc_html($next['name']) . ' &rarr;</a>';
        }

        return '
<div class="theme-green pwb-food-ref" id="' . $instanceId . '" data-pwb-food-ref-mode="group">

    <nav class="pwb-food-ref-crumbs" aria-label="Breadcrumb">
        <a href="' . esc_url(YourPWR_Food_Guide::hub_url()) . '">All food groups</a>
        <span aria-hidden="true">&rsaquo;</span>
        <span>' . esc_html($group['name']) . '</span>
    </nav>

    ' . ($group['blurb'] !== '' ? '<p class="pwb-food-ref-group-intro">' . esc_html($group['blurb']) . ' Tap a food for its nutrients, the body systems it supports and where the information comes from.</p>' : '') . '

    <div class="pwb-food-ref-search-row">
        <input type="search" class="pwb-food-ref-search" placeholder="Search the ' . (int) $group['count'] . ' foods in this group..." aria-label="Search this group">
    </div>

    <p class="pwb-food-ref-count" data-pwb-food-ref-count></p>

    <div class="pwb-food-ref-grid">' . $tiles . '</div>

    <p class="pwb-food-ref-no-results" hidden>No foods in this group match your search.</p>

    <div class="pwb-food-ref-prevnext">' . $prevNext . '</div>

    <nav class="pwb-food-ref-more" aria-label="Other food groups">
        <h3>Other food groups</h3>
        <div class="pwb-food-ref-more-links">' . $others . '</div>
    </nav>

</div>';
    }

    private static function renderAll(array $index, string $instanceId): string
    {
        $tiles = '';
        foreach ($index as $food) {
            $tiles .= self::renderTile($food);
        }

        $groupButtons = '<button type="button" class="pwb-food-ref-filter-chip is-active" data-pwb-food-ref-group="">All foods</button>';
        foreach (YourPWR_Food_Guide::groups() as $g) {
            $groupButtons .= '<button type="button" class="pwb-food-ref-filter-chip" data-pwb-food-ref-group="' . esc_attr($g['name']) . '">' . esc_html($g['name']) . '</button>';
        }

        return '
<div class="theme-green pwb-food-ref" id="' . $instanceId . '" data-pwb-food-ref-mode="all">

    <div class="pwb-food-ref-tabs">
        <button type="button" class="pwb-food-ref-tab is-active" data-pwb-food-ref-tab="browse">All Foods</button>
        <button type="button" class="pwb-food-ref-tab" data-pwb-food-ref-tab="bodymap">By Body System</button>
    </div>

    <div class="pwb-food-ref-panel" data-pwb-food-ref-panel="browse">

        <div class="pwb-food-ref-search-row">
            <input type="search" class="pwb-food-ref-search" placeholder="Search foods by name..." aria-label="Search foods">
        </div>

        <div class="pwb-food-ref-filters">' . $groupButtons . '</div>

        <p class="pwb-food-ref-count" data-pwb-food-ref-count></p>

        <div class="pwb-food-ref-grid">' . $tiles . '</div>

        <p class="pwb-food-ref-no-results" hidden>No foods match your search.</p>

    </div>

    <div class="pwb-food-ref-panel" data-pwb-food-ref-panel="bodymap" hidden>' . BodySystemJourneyModal::renderMap() . '</div>

</div>';
    }

    /**
     * Tells the popup where to fetch a food from (and the search where to
     * fetch the index from, and where the body-system map fetches a body
     * system from). Printed once per page, and also used by the Vitamin and
     * Mineral Guide, so neither page has to embed the food data or the
     * body-system data any more.
     */
    public static function food_endpoint_script(): string
    {
        if (self::$endpointPrinted || !function_exists('rest_url')) {
            return '';
        }
        self::$endpointPrinted = true;

        $food = json_encode(rest_url('yourpwr/v1/food'));
        $idx = json_encode(rest_url('yourpwr/v1/food-index'));
        $bodySystem = json_encode(rest_url('yourpwr/v1/body-system'));
        $ver = json_encode(YourPWR_Food_Guide::version());

        return YourPWR_Assets::script(
            'window.YOURPWR_FOOD_ENDPOINT = ' . ($food !== false ? $food : 'null')
            . '; window.YOURPWR_FOOD_INDEX_ENDPOINT = ' . ($idx !== false ? $idx : 'null')
            . '; window.YOURPWR_BODYSYSTEM_ENDPOINT = ' . ($bodySystem !== false ? $bodySystem : 'null')
            . '; window.YOURPWR_FOOD_VER = ' . ($ver !== false ? $ver : '""') . ';',
            ['id' => 'pwb-food-endpoints']
        );
    }

    /** @return array<int,array> The raw entries of taxonomy/foods.json. */
    private static function foodEntries(): array
    {
        $foodsFile = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/foods.json';
        if (!file_exists($foodsFile)) {
            return [];
        }

        $foodsData = json_decode((string) file_get_contents($foodsFile), true);

        return is_array($foodsData) ? ($foodsData['foods'] ?? []) : [];
    }

    private static function nutritionLookup(): array
    {
        $nutritionFile = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/food-nutrition-facts.json';
        if (!file_exists($nutritionFile)) {
            return [];
        }

        $nutritionData = json_decode((string) file_get_contents($nutritionFile), true);

        return is_array($nutritionData) ? ($nutritionData['facts'] ?? []) : [];
    }

    /** One catalogue record in the shape FoodInfoModal::buildData() expects. */
    private static function makeRecord(array $entry, ?array $monograph, array $nutritionLookup): array
    {
        $id = (string) $entry['id'];

        return [
            'id'         => $id,
            'identity'   => [
                'name'           => $entry['name'] ?? ($monograph['identity']['name'] ?? $id),
                'scientificName' => $entry['scientificName'] ?? ($monograph['identity']['scientificName'] ?? ''),
                'commonNames'    => $monograph['identity']['commonNames'] ?? '',
            ],
            'classification' => [
                'foodGroup' => $entry['foodGroupName'] ?? ($monograph['classification']['foodGroup'] ?? ''),
            ],
            'knowledge'  => [
                'description'     => $monograph['knowledge']['description'] ?? '',
                'activeCompounds' => $monograph['knowledge']['activeCompounds'] ?? [],
            ],
            'nutrition'  => $nutritionLookup[$id] ?? null,
        ];
    }

    /**
     * One food's record, parsing only that food's monograph. Used by the
     * on-demand food route (YourPWR_Food_Guide::food_data()).
     */
    public static function buildOne(string $id): ?array
    {
        foreach (self::foodEntries() as $entry) {
            if (($entry['id'] ?? null) !== $id) {
                continue;
            }

            $monograph = null;
            if (class_exists(MonographParser::class)) {
                $file = YOURPWR_PLUGIN_DIR . 'knowledgebase/monographs/' . ($entry['monograph'] ?? '');
                if (empty($entry['monograph']) || !is_file($file)) {
                    $matches = glob(YOURPWR_PLUGIN_DIR . 'knowledgebase/monographs/' . $id . '-*.md') ?: [];
                    $file = $matches[0] ?? '';
                }
                if ($file !== '' && is_file($file)) {
                    $monograph = (new MonographParser())->parse($file);
                }
            }

            return self::makeRecord($entry, $monograph, self::nutritionLookup());
        }

        return null;
    }

    /**
     * Builds the full ~690-food catalogue in the same record shape
     * FoodInfoModal::buildData() expects. No page uses this on a normal view
     * any more (the Food Guide and Vitamin and Mineral Guide fetch one food at
     * a time, see buildOne()); kept for anything that still wants every food
     * at once, such as the Wellness Maze.
     */
    public static function buildCatalogue(): array
    {
        $foodIndex = self::foodEntries();
        if (!$foodIndex) {
            return [];
        }

        $nutritionLookup = self::nutritionLookup();

        $monographLookup = [];
        if (class_exists(MonographParser::class)) {
            $parser = new MonographParser();
            foreach (glob(YOURPWR_PLUGIN_DIR . 'knowledgebase/monographs/FD*.md') ?: [] as $file) {
                $parsed = $parser->parse($file);
                if ($parsed !== null) {
                    $monographLookup[$parsed['id']] = $parsed;
                }
            }
        }

        $catalogue = [];

        foreach ($foodIndex as $entry) {
            $id = $entry['id'] ?? null;
            if (!$id) {
                continue;
            }

            $catalogue[] = self::makeRecord($entry, $monographLookup[$id] ?? null, $nutritionLookup);
        }

        usort($catalogue, static fn ($a, $b) => strcasecmp($a['identity']['name'], $b['identity']['name']));

        return $catalogue;
    }

    /** @param array{id:string,name:string,sci:string,group:string,slug:string} $food */
    private static function renderTile(array $food): string
    {
        $id = htmlspecialchars($food['id']);
        $name = htmlspecialchars($food['name']);
        $group = htmlspecialchars($food['group']);
        $icon = FoodAvatars::render($food['id'], 'pwb-icon pwb-food-ref-icon');
        $searchKey = htmlspecialchars(strtolower($food['name'] . ' ' . $food['sci']));

        return '
            <button type="button" class="pwb-food-ref-tile" data-pwb-food-info="' . $id . '" data-pwb-food-ref-group="' . $group . '" data-pwb-food-ref-search="' . $searchKey . '">
                <span class="pwb-food-ref-tile-icon">' . $icon . '</span>
                <span class="pwb-food-ref-tile-name">' . $name . '</span>
                <span class="pwb-food-ref-tile-group">' . $group . '</span>
            </button>';
    }

    /**
     * Inline styles + script printed once even if the shortcode is used
     * more than once on the same page — same guard pattern
     * YourPWR_Portal_Shortcodes uses for its own styles.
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

        // The public, unauthenticated statistics endpoint (see
        // YourPWR_Public_Event_Endpoint) this page's own behaviourScript()
        // posts 'food_reference_searched' to — embedded here, once per
        // page alongside the stylesheet link, since rest_url() is only
        // resolvable server-side. Same window global name Wellness Maze's
        // own dataScript() sets, so either feature rendering first on a
        // page satisfies both.
        if (function_exists('rest_url')) {
            $endpointJson = json_encode(rest_url('yourpwr/v1/event'));
            // id + data-no-optimize/-noptimize/-cfasync: YourPWR_Assets::script()
            // adds them to every inline script element this plugin prints.
            $html .= YourPWR_Assets::script('window.YOURPWR_EVENT_ENDPOINT = window.YOURPWR_EVENT_ENDPOINT || ' . ($endpointJson !== false ? $endpointJson : 'null') . ';', ['id' => 'pwb-food-ref-event-endpoint']);
        }

        return $html;
    }

    private static function behaviourScript(string $instanceId, string $mode): string
    {
        $js = '(function () {
    var container = document.getElementById("__ID__");
    if (!container) { return; }

    // A link such as page/#food-ID (from the body-system, pathway and compound pages) opens that item.
    var deep = /^#food-([A-Za-z0-9]+)$/.exec(window.location.hash || "");
    if (deep) {
        window.addEventListener("load", function () {
            window.setTimeout(function () {
                var opener = document.createElement("button");
                opener.type = "button";
                opener.hidden = true;
                opener.setAttribute("data-pwb-food-info", deep[1]);
                document.body.appendChild(opener);
                opener.click();
                opener.remove();
            }, 250);
        });
    }

    var mode = container.getAttribute("data-pwb-food-ref-mode");
    var searchInput = container.querySelector(".pwb-food-ref-search");
    var countEl = container.querySelector("[data-pwb-food-ref-count]");
    var tabButtons = container.querySelectorAll(".pwb-food-ref-tab");
    var panels = container.querySelectorAll(".pwb-food-ref-panel");

    // Statistics page event (YourPWR_Event_Repository, added 30 Sep 2026) —
    // debounced so a visitor typing a whole search term doesn\'t log one
    // event per keystroke; fires at most once per pause in typing, and
    // never for an empty box (clearing the field isn\'t "searching").
    // Fire-and-forget, same as Wellness Maze\'s own postEvent() — a stats
    // call must never affect what the visitor sees or does here.
    var searchEventTimer = null;
    function logSearchEvent() {
        if (!window.YOURPWR_EVENT_ENDPOINT || !searchInput.value.trim()) { return; }
        try {
            fetch(window.YOURPWR_EVENT_ENDPOINT, {
                method: "POST",
                headers: {"Content-Type": "application/json"},
                body: JSON.stringify({event_type: "food_reference_searched"}),
                keepalive: true
            }).catch(function () {});
        } catch (e) {}
    }

    function plural(n) { return n + (n === 1 ? " food" : " foods"); }

    if (mode === "hub") {
        var results = container.querySelector("[data-pwb-food-ref-results]");
        var list = container.querySelector("[data-pwb-food-ref-result-list]");
        var groupsBox = container.querySelector("[data-pwb-food-ref-groups]");
        var foods = null;
        var loadState = "idle";
        var MAX_SHOWN = 60;

        var waiting = [];
        function finishLoad() {
            var fns = waiting; waiting = [];
            fns.forEach(function (fn) { fn(); });
        }
        function loadIndex(done) {
            if (foods) { done(); return; }
            waiting.push(done);
            if (loadState === "loading") { return; }
            loadState = "loading";
            var url = window.YOURPWR_FOOD_INDEX_ENDPOINT;
            if (!url || !window.fetch) { loadState = "failed"; finishLoad(); return; }
            url += (url.indexOf("?") === -1 ? "?" : "&") + "v=" + encodeURIComponent(window.YOURPWR_FOOD_VER || "");
            fetch(url, {credentials: "same-origin"})
                .then(function (r) { if (!r.ok) { throw new Error("bad status"); } return r.json(); })
                .then(function (d) { foods = (d && d.foods) || []; loadState = "ready"; finishLoad(); })
                .catch(function () { loadState = "failed"; finishLoad(); });
        }

        function showResults() {
            var term = (searchInput.value || "").trim().toLowerCase();
            if (!term) {
                results.hidden = true;
                groupsBox.hidden = false;
                return;
            }
            groupsBox.hidden = true;
            results.hidden = false;

            if (loadState === "failed") {
                countEl.textContent = "Search is not available right now. You can still browse by group.";
                list.innerHTML = "";
                groupsBox.hidden = false;
                return;
            }
            if (!foods) {
                countEl.textContent = "Searching...";
                return;
            }

            // Name matches first (names that start with the term before names
            // that merely contain it), then matches on the scientific name.
            function rank(f) {
                var n = f[1].toLowerCase();
                if (n.indexOf(term) === 0) { return 0; }
                if (n.indexOf(term) !== -1) { return 1; }
                return 2;
            }
            var hits = foods.filter(function (f) {
                return (f[1] + " " + f[2]).toLowerCase().indexOf(term) !== -1;
            }).sort(function (a, b) { return rank(a) - rank(b); });

            list.innerHTML = "";
            hits.slice(0, MAX_SHOWN).forEach(function (f) {
                var b = document.createElement("button");
                b.type = "button";
                b.className = "pwb-food-ref-result";
                b.setAttribute("data-pwb-food-info", f[0]);
                var n = document.createElement("span");
                n.className = "pwb-food-ref-result-name";
                n.textContent = f[1];
                var g = document.createElement("span");
                g.className = "pwb-food-ref-result-group";
                g.textContent = f[3];
                b.appendChild(n);
                b.appendChild(g);
                list.appendChild(b);
            });

            if (!hits.length) {
                countEl.textContent = "No foods match your search.";
            } else if (hits.length > MAX_SHOWN) {
                countEl.textContent = "Showing the first " + MAX_SHOWN + " of " + hits.length + " foods. Type more to narrow it down.";
            } else {
                countEl.textContent = plural(hits.length);
            }
        }

        searchInput.addEventListener("input", function () {
            if ((searchInput.value || "").trim()) { loadIndex(showResults); }
            showResults();
            clearTimeout(searchEventTimer);
            searchEventTimer = setTimeout(logSearchEvent, 800);
        });
        searchInput.addEventListener("focus", function () { loadIndex(function () {}); }, {once: true});
    } else {
        var filterChips = container.querySelectorAll(".pwb-food-ref-filter-chip");
        var tiles = container.querySelectorAll(".pwb-food-ref-tile");
        var noResultsEl = container.querySelector(".pwb-food-ref-no-results");
        var activeGroup = "";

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

            countEl.textContent = plural(visible);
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

        applyFilter();
    }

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
})();';

        return YourPWR_Assets::script(
            "\n" . str_replace('__ID__', esc_js($instanceId), $js) . "\n",
            ['id' => $instanceId . '-behaviour']
        );
    }
}
