<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The body-map explorer: a stylized human silhouette with one clickable
 * hotspot per body system (plus a text legend for the same 10 systems,
 * since several of them — Immune, Glandular — don't have one obvious
 * anatomical spot, and a legend keeps the map usable on a touch screen
 * regardless). Clicking either opens this class's own overlay, walking the
 * body system -> mechanism -> compound -> food chain the opposite
 * direction from FoodInfoModal's food -> compound -> mechanism -> body
 * system journey (see BodySystemJourneyResolver).
 *
 * Simon's request, 23 Sep 2026: "it would be nice to be able to show the
 * journey by also clicking on a stylized map of the body... so if people
 * say to themselves 'I have digestive issues', they can map which foods
 * are beneficial." Currently only wired into the Food Reference page
 * (Simon's choice, over a separate shortcode) — see YourPWR_Food_Reference.
 *
 * A food chip here carries the same data-pwb-food-info attribute
 * FoodInfoModal's tiles use, so clicking one opens the existing shared
 * food-info popup on top of this overlay via that class's own document
 * click-delegation — nothing extra to wire up. This overlay is
 * deliberately left open underneath rather than hidden (contrast
 * FoodInfoModal's own food-card <-> nutrition-journey pair, which swap
 * places with a "Back" link) since both can sensibly stay visible at
 * once; the food-info overlay's z-index is raised so it stacks on top.
 */
final class BodySystemJourneyModal
{
    // The ten body systems, in the order the "Explore by body system" list shows them.
    // (left and top are not used in YourPWR Lite, which shows the list without a picture.)
    private const HOTSPOTS = [
        ['id' => 'BS006', 'left' => 41.24, 'top' => 21.73, 'label' => 'Respiratory System'],
        ['id' => 'BS004', 'left' => 58.48, 'top' => 21.75, 'label' => 'Brain & Nervous System'],
        ['id' => 'BS009', 'left' => 27.40, 'top' => 30.53, 'label' => 'Structural System'],
        ['id' => 'BS003', 'left' => 72.48, 'top' => 30.55, 'label' => 'Circulatory System'],
        ['id' => 'BS008', 'left' => 22.18, 'top' => 44.67, 'label' => 'Glandular System'],
        ['id' => 'BS010', 'left' => 77.65, 'top' => 44.66, 'label' => 'Skin, Hair & Nails'],
        ['id' => 'BS005', 'left' => 27.44, 'top' => 58.88, 'label' => 'Immune System'],
        ['id' => 'BS001', 'left' => 72.42, 'top' => 58.91, 'label' => 'Digestive System'],
        ['id' => 'BS002', 'left' => 41.24, 'top' => 67.66, 'label' => 'Intestinal System'],
        ['id' => 'BS007', 'left' => 58.40, 'top' => 67.71, 'label' => 'Urinary System'],
    ];

    public static function renderDataScript(string $knowledgePath): string
    {
        $data = BodySystemJourneyResolver::buildAll($knowledgePath);
        $simpleData = BodySystemJourneyResolver::buildAllSimplified($knowledgePath);

        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $simpleJson = json_encode($simpleData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            $json = '{}';
        }

        if ($simpleJson === false) {
            $simpleJson = '{}';
        }

        // Two parallel datasets, same keys (body system id) — the
        // "By mechanism" view (existing) and the new, simpler
        // "By vitamin/mineral" view (30 Sep 2026, Simon's request), see
        // BodySystemJourneyResolver::buildAllSimplified()'s own docblock.
        // renderScript()'s toggle below switches which one openForBodySystem()
        // reads from without needing a second overlay/modal instance.
        return "\n" . \YourPWR_Assets::script("window.YOURPWR_BODYSYSTEM_DATA = {$json};\nwindow.YOURPWR_BODYSYSTEM_DATA_SIMPLE = {$simpleJson};") . "\n";
    }

    /**
     * The map + legend, shown inline on the page (not inside the overlay
     * — this is the trigger, the overlay is the destination).
     */
    public static function renderMap(): string
    {
        $hotspotButtons = '';
        $legendItems = '';
        $number = 0;

        foreach (self::HOTSPOTS as $spot) {
            $number++;
            $id = htmlspecialchars($spot['id']);
            $label = htmlspecialchars($spot['label']);
            $style = 'left:' . $spot['left'] . '%;top:' . $spot['top'] . '%;';

            $hotspotButtons .= '
                <button type="button" class="pwb-bodymap-hotspot" style="' . $style . '" aria-label="' . $label . '" data-pwb-bodysystem="' . $id . '"></button>';

            $legendItems .= '
                <button type="button" class="pwb-bodymap-legend-item" data-pwb-bodysystem="' . $id . '">
                    <span class="pwb-bodymap-legend-num">' . $number . '</span>
                    <span class="pwb-bodymap-legend-name">' . $label . '</span>
                </button>';
        }

        // YourPWR Lite shows the list of body systems without the picture.
        $figureHtml = '';

        return "
<div class=\"pwb-bodymap\">
    <div class=\"pwb-bodymap-intro\">
        <h3>Explore by body system</h3>
        <p>Have a particular concern in mind — digestion, sleep, joints? Tap a body system below to see the foods that support it, and the compounds and mechanisms that connect them.</p>
    </div>
    <div class=\"pwb-bodymap-layout\">
        {$figureHtml}
        <div class=\"pwb-bodymap-legend\">{$legendItems}</div>
    </div>
</div>";
    }

    public static function renderModalMarkup(): string
    {
        return '
<div class="pwb-bodysystem-journey-overlay" id="pwbBodySystemJourneyOverlay" hidden>
    <div class="pwb-bodysystem-journey-modal" role="dialog" aria-modal="true" aria-labelledby="pwbBodySystemJourneyTitle">
        <div class="pwb-food-journey-header">
            <span></span>
            <h3 id="pwbBodySystemJourneyTitle"></h3>
            <button type="button" class="pwb-food-journey-close" aria-label="Close">&times;</button>
        </div>
        <p class="pwb-bodysystem-journey-description" id="pwbBodySystemJourneyDescription"></p>
        <div class="pwb-bodysystem-journey-view-toggle" role="group" aria-label="Journey detail level">
            <button type="button" class="pwb-bodysystem-journey-view-option is-active" data-pwb-journey-view="simple">By vitamin/mineral</button>
            <button type="button" class="pwb-bodysystem-journey-view-option" data-pwb-journey-view="mechanism">By mechanism</button>
        </div>
        <p class="pwb-food-journey-intro" id="pwbBodySystemJourneyIntro">
            Tap any vitamin or mineral below to trace just the foods that reach this system through it.
        </p>
        <div class="pwb-food-journey-reset-row">
            <button type="button" class="pwb-bodysystem-journey-reset" hidden>Show all foods &times;</button>
        </div>
        <div class="pwb-bodysystem-journey-body" id="pwbBodySystemJourneyBody"></div>
    </div>
</div>';
    }

    public static function renderScript(): string
    {
        $js = '(function () {
    var overlay = document.getElementById(\'pwbBodySystemJourneyOverlay\');

    if (!overlay) {
        return;
    }

    var titleEl       = document.getElementById(\'pwbBodySystemJourneyTitle\');
    var descriptionEl = document.getElementById(\'pwbBodySystemJourneyDescription\');
    var introEl       = document.getElementById(\'pwbBodySystemJourneyIntro\');
    var bodyEl        = document.getElementById(\'pwbBodySystemJourneyBody\');
    var closeBtn      = overlay.querySelector(\'.pwb-food-journey-close\');
    var viewButtons   = overlay.querySelectorAll(\'.pwb-bodysystem-journey-view-option\');

    var activeFilter = null;
    var lastFocused = null;
    // "By vitamin/mineral" (the new, simpler journey) is the default view
    // (30 Sep 2026, Simon\'s own choice) — "By mechanism" is the existing,
    // more technical journey, one click away via the toggle in the
    // overlay header.
    var currentView = \'simple\';
    var currentBodySystemId = null;

    var VIEW_INTROS = {
        simple: \'Tap any vitamin or mineral below to trace just the foods that reach this system through it.\',
        mechanism: \'Tap any compound below to trace just the foods that reach this system through it.\'
    };

    function chip(type, value) {
        return \'<span class="pwb-food-journey-chip pwb-food-journey-chip-\' + type +
            \'" data-pwb-journey-type="\' + type + \'" data-pwb-journey-value="\' + value.replace(/"/g, \'&quot;\') + \'">\' +
            value + \'</span>\';
    }

    function foodChip(food) {
        // The simplified view\'s own food rows carry no per-compound
        // strengths (there\'s no compound layer to filter by there — see
        // renderBodySimple() below), so data-pwb-journey-compounds is
        // only added when the data actually has it.
        var extra = food.compounds
            ? \' data-pwb-journey-compounds="\' + food.compounds.join(\'|\').replace(/"/g, \'&quot;\') + \'"\'
            : \'\';

        return \'<button type="button" class="pwb-food-journey-chip pwb-food-journey-chip-food pwb-bodysystem-journey-food" \' +
            \'data-pwb-food-info="\' + food.id + \'"\' + extra + \'>\' +
            food.name + \'</button>\';
    }

    function arrow() {
        return \'<span class="pwb-food-journey-arrow" aria-hidden="true">&rarr;</span>\';
    }

    function renderBody(data) {
        if (!data.mechanisms || !data.mechanisms.length) {
            return \'<p class="pwb-food-modal-no-data">We don\\\'t yet have foods linked to this body system on file.</p>\';
        }

        return data.mechanisms.map(function (m, index) {
            var compoundChips = (m.compounds || []).map(function (c) { return chip(\'compound\', c); }).join(\'\');
            var foodChips = (m.foods || []).map(foodChip).join(\'\');

            var meta = (m.evidence ? \'<span class="pwb-food-journey-evidence">Research strength: \' + m.evidence + (m.evidenceSource ? \' — Draws on: \' + m.evidenceSource : \'\') + \'</span>\' : \'\') +
                (m.plainEnglish ? \'<span class="pwb-food-journey-plain">\' + m.plainEnglish + \'</span>\' : \'\');

            return \'<div class="pwb-food-journey-row" data-pwb-journey-row="\' + index + \'">\' +
                \'<div class="pwb-food-journey-chain">\' +
                    chip(\'mechanism\', m.name) + arrow() +
                    compoundChips + arrow() +
                    foodChips +
                \'</div>\' +
                (meta ? \'<div class="pwb-food-journey-meta">\' + meta + \'</div>\' : \'\') +
                \'</div>\';
        }).join(\'\');
    }

    /**
     * The "By vitamin/mineral" view (30 Sep 2026, Simon\'s request: a
     * simpler journey than the mechanism-based one above — "foods->
     * vitamins->body system"). Same row/chain markup, just two nodes per
     * row (nutrient -> foods) instead of three (mechanism -> compounds ->
     * foods) — see BodySystemJourneyResolver::buildAllSimplified()\'s own
     * docblock for why the mechanism layer is collapsed out entirely
     * rather than just hidden.
     */
    function renderBodySimple(data) {
        if (!data.nutrients || !data.nutrients.length) {
            return \'<p class="pwb-food-modal-no-data">We don\\\'t yet have foods linked to this body system on file.</p>\';
        }

        return data.nutrients.map(function (n, index) {
            var foodChips = (n.foods || []).map(foodChip).join(\'\');

            var meta = (n.evidence ? \'<span class="pwb-food-journey-evidence">Research strength: \' + n.evidence + (n.evidenceSource ? \' — Draws on: \' + n.evidenceSource : \'\') + \'</span>\' : \'\') +
                (n.plainEnglish ? \'<span class="pwb-food-journey-plain">\' + n.plainEnglish + \'</span>\' : \'\');

            return \'<div class="pwb-food-journey-row" data-pwb-journey-row="\' + index + \'">\' +
                \'<div class="pwb-food-journey-chain">\' +
                    chip(\'nutrient\', n.name) + arrow() +
                    foodChips +
                \'</div>\' +
                (meta ? \'<div class="pwb-food-journey-meta">\' + meta + \'</div>\' : \'\') +
                \'</div>\';
        }).join(\'\');
    }

    function applyFilter() {
        var rows = bodyEl.querySelectorAll(\'.pwb-food-journey-row\');
        var resetBtn = overlay.querySelector(\'.pwb-bodysystem-journey-reset\');
        var chips = bodyEl.querySelectorAll(\'.pwb-food-journey-chip\');
        var foodChips = bodyEl.querySelectorAll(\'.pwb-bodysystem-journey-food\');

        chips.forEach(function (c) {
            var isActive = activeFilter &&
                c.getAttribute(\'data-pwb-journey-type\') === activeFilter.type &&
                c.getAttribute(\'data-pwb-journey-value\') === activeFilter.value;
            c.classList.toggle(\'is-active\', !!isActive);
        });

        if (!activeFilter) {
            rows.forEach(function (r) { r.classList.remove(\'is-dimmed\'); });
            foodChips.forEach(function (f) { f.classList.remove(\'is-dimmed\'); });
            if (resetBtn) { resetBtn.hidden = true; }
            return;
        }

        if (resetBtn) { resetBtn.hidden = false; }

        if (activeFilter.type === \'mechanism\' || activeFilter.type === \'nutrient\') {
            // Same "dim any row whose lead chip doesn\'t match" behaviour
            // for both — a nutrient row (simplified view) is the exact
            // structural equivalent of a mechanism row (mechanism view),
            // just one column shorter.
            rows.forEach(function (r) {
                var matches = r.querySelector(\'.pwb-food-journey-chip-\' + activeFilter.type + \'[data-pwb-journey-value="\' + CSS.escape(activeFilter.value) + \'"]\');
                r.classList.toggle(\'is-dimmed\', !matches);
            });
            return;
        }

        // Compound filter: keep every row visible (a compound can appear in
        // several mechanisms), but dim the individual food chips within
        // each row that didn\'t come from the clicked compound.
        rows.forEach(function (r) { r.classList.remove(\'is-dimmed\'); });
        foodChips.forEach(function (f) {
            var matches = (f.getAttribute(\'data-pwb-journey-compounds\') || \'\').split(\'|\').indexOf(activeFilter.value) !== -1;
            f.classList.toggle(\'is-dimmed\', !matches);
        });
    }

    function datasetForView(view) {
        return (view === \'simple\' ? window.YOURPWR_BODYSYSTEM_DATA_SIMPLE : window.YOURPWR_BODYSYSTEM_DATA) || {};
    }

    function renderCurrent(data) {
        activeFilter = null;
        titleEl.textContent = data.name || \'\';
        descriptionEl.textContent = data.description || \'\';
        descriptionEl.style.display = data.description ? \'\' : \'none\';
        bodyEl.innerHTML = currentView === \'simple\' ? renderBodySimple(data) : renderBody(data);
        applyFilter();
    }

    function setView(view) {
        if (view !== \'simple\' && view !== \'mechanism\' || view === currentView) {
            return;
        }

        currentView = view;

        viewButtons.forEach(function (btn) {
            btn.classList.toggle(\'is-active\', btn.getAttribute(\'data-pwb-journey-view\') === view);
        });

        if (introEl) {
            introEl.textContent = VIEW_INTROS[view];
        }

        if (currentBodySystemId) {
            var data = datasetForView(view)[currentBodySystemId];
            if (data) {
                renderCurrent(data);
            }
        }
    }

    function showOverlay() {
        if (!overlay.hidden) {
            return;
        }

        lastFocused = document.activeElement;
        overlay.hidden = false;
        document.body.classList.add(\'pwb-modal-open\');
        closeBtn.focus();
    }

    function showMessage(text) {
        bodyEl.innerHTML = \'<p class="pwb-food-modal-no-data">\' + text + \'</p>\';
    }

    // Reports embed the data in the page (window.YOURPWR_BODYSYSTEM_DATA). The
    // reference pages do not: they set window.YOURPWR_BODYSYSTEM_ENDPOINT, and a
    // body system (both of its views, about 30 KB) is fetched the first time
    // it is opened, then kept in the same window objects so the second open
    // is instant.
    var inflight = {};

    function loadBodySystem(bodySystemId, done) {
        var base = window.YOURPWR_BODYSYSTEM_ENDPOINT;

        if (!base || !window.fetch) {
            done(false);
            return;
        }

        if (inflight[bodySystemId]) {
            inflight[bodySystemId].push(done);
            return;
        }

        inflight[bodySystemId] = [done];

        var url = base + (base.indexOf(\'?\') === -1 ? \'?\' : \'&\') +
            \'id=\' + encodeURIComponent(bodySystemId) +
            \'&v=\' + encodeURIComponent(window.YOURPWR_FOOD_VER || \'\');

        function finish(ok) {
            var waiting = inflight[bodySystemId] || [];
            delete inflight[bodySystemId];
            waiting.forEach(function (cb) { cb(ok); });
        }

        fetch(url, { credentials: \'same-origin\' })
            .then(function (r) { if (!r.ok) { throw new Error(\'http \' + r.status); } return r.json(); })
            .then(function (d) {
                window.YOURPWR_BODYSYSTEM_DATA = window.YOURPWR_BODYSYSTEM_DATA || {};
                window.YOURPWR_BODYSYSTEM_DATA_SIMPLE = window.YOURPWR_BODYSYSTEM_DATA_SIMPLE || {};
                window.YOURPWR_BODYSYSTEM_DATA[bodySystemId] = d.full || {};
                window.YOURPWR_BODYSYSTEM_DATA_SIMPLE[bodySystemId] = d.simple || {};
                finish(true);
            })
            .catch(function () { finish(false); });
    }

    function openForBodySystem(bodySystemId, label) {
        var data = datasetForView(currentView)[bodySystemId];

        currentBodySystemId = bodySystemId;

        if (data) {
            renderCurrent(data);
            showOverlay();
            return;
        }

        if (!window.YOURPWR_BODYSYSTEM_ENDPOINT) {
            return;
        }

        // Not fetched yet: open straight away with the system\'s name and a
        // loading line, so a tap always gets an immediate answer.
        activeFilter = null;
        titleEl.textContent = label || \'\';
        descriptionEl.textContent = \'\';
        descriptionEl.style.display = \'none\';
        showMessage(\'Loading\\u2026\');
        showOverlay();

        loadBodySystem(bodySystemId, function (ok) {
            if (currentBodySystemId !== bodySystemId || overlay.hidden) {
                return;
            }

            var loaded = datasetForView(currentView)[bodySystemId];

            if (ok && loaded) {
                renderCurrent(loaded);
            } else {
                showMessage(\'Sorry, we could not load that body system. Please close this and try again.\');
            }
        });
    }

    function closeOverlay() {
        overlay.hidden = true;
        activeFilter = null;
        document.body.classList.remove(\'pwb-modal-open\');
        if (lastFocused && typeof lastFocused.focus === \'function\') {
            lastFocused.focus();
        }
    }

    document.addEventListener(\'click\', function (e) {
        var trigger = e.target.closest(\'[data-pwb-bodysystem]\');
        if (trigger) {
            var nameEl = trigger.querySelector(\'.pwb-bodymap-legend-name\');
            openForBodySystem(
                trigger.getAttribute(\'data-pwb-bodysystem\'),
                trigger.getAttribute(\'aria-label\') || (nameEl ? nameEl.textContent : \'\')
            );
            return;
        }

        if (!overlay.hidden) {
            var viewToggle = e.target.closest(\'[data-pwb-journey-view]\');
            if (viewToggle) {
                setView(viewToggle.getAttribute(\'data-pwb-journey-view\'));
                return;
            }

            var journeyChip = e.target.closest(\'.pwb-food-journey-chip:not([data-pwb-food-info])\');
            if (journeyChip && bodyEl.contains(journeyChip)) {
                var type = journeyChip.getAttribute(\'data-pwb-journey-type\');
                var value = journeyChip.getAttribute(\'data-pwb-journey-value\');

                activeFilter = (activeFilter && activeFilter.type === type && activeFilter.value === value)
                    ? null
                    : { type: type, value: value };

                applyFilter();
                return;
            }

            if (e.target.closest(\'.pwb-bodysystem-journey-reset\')) {
                activeFilter = null;
                applyFilter();
                return;
            }

            if (e.target === overlay || e.target.closest(\'.pwb-food-journey-close\')) {
                closeOverlay();
            }
        }
    });

    document.addEventListener(\'keydown\', function (e) {
        // The map\'s hotspots and legend items are real <button> elements
        // now (previously the hotspot was an SVG <g>, which needed this
        // handler to get Enter/Space activation at all) — native button
        // semantics already fire a click on Enter/Space, so all that\'s
        // left to wire up by hand here is Escape.
        if (e.key === \'Escape\' && !overlay.hidden) {
            closeOverlay();
        }
    });
})();';

        return "\n" . \YourPWR_Assets::script($js);
    }
}
