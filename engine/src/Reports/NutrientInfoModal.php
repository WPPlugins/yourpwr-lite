<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "click a tile" popup for [yourpwr_vitamin_mineral_reference] — the
 * nutrient-side counterpart to FoodInfoModal, same "no backend to fetch
 * from" approach: the whole catalogue (already built by
 * NutrientReferenceResolver) is embedded once as a small JS data object
 * (window.YOURPWR_NUTRIENT_DATA) keyed by nutrient id, and a single shared
 * modal element is populated from it client-side whenever a tile is
 * clicked.
 *
 * Deliberately simpler than FoodInfoModal — there's no second "journey"
 * drill-down popup here, since the reference page's own "By Body System"
 * tab (BodySystemJourneyModal, reused as-is) already covers tracing a
 * nutrient through to the body systems and foods it connects to. This
 * modal's own "Best food sources" chips instead link straight into the
 * existing FoodInfoModal for that food — both modals' triggers share the
 * same data-pwb-food-info attribute and FoodInfoModal's own document-level
 * click delegation, so nothing extra needs wiring up for that hand-off; see
 * YourPWR_Vitamin_Mineral_Reference for why FoodInfoModal's own markup/data/
 * script are printed on this page too, and pwb.css's own comment on
 * .pwb-nutrient-modal-overlay for why this modal's overlay is kept at a
 * lower z-index than .pwb-food-modal-overlay (so that hand-off always
 * stacks the food popup on top rather than the two competing).
 */
final class NutrientInfoModal
{
    /**
     * @param array $entries NutrientReferenceResolver::buildAll()'s
     *                       'entries' list — already shaped exactly as
     *                       this modal needs, so this just re-keys it by
     *                       id for O(1) client-side lookup.
     * @return array<string,array> nutrient id => display data for the modal.
     */
    public static function buildData(array $entries): array
    {
        $data = [];

        foreach ($entries as $entry) {
            $id = $entry['id'] ?? null;

            if (!$id) {
                continue;
            }

            $data[$id] = [
                'name'             => $entry['name'] ?? 'Unknown',
                'type'             => $entry['type'] ?? '',
                'subcategory'      => $entry['subcategory'] ?? '',
                'plainEnglish'     => $entry['plainEnglish'] ?? '',
                'primaryAction'    => $entry['primaryAction'] ?? '',
                'description'      => $entry['description'] ?? '',
                'evidence'         => $entry['evidence'] ?? '',
                'evidenceSource'   => $entry['evidenceSource'] ?? '',
                'foodSourcesText'  => $entry['foodSourcesText'] ?? '',
                'signalLines'      => NutrientSignal::lines($entry),
                'citations'        => $entry['citations'] ?? [],
                'bodySystems'      => $entry['bodySystems'] ?? [],
                'foods'            => $entry['foods'] ?? [],
            ];
        }

        return $data;
    }

    public static function renderDataScript(array $entries): string
    {
        $data = self::buildData($entries);

        $json = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        if ($json === false) {
            $json = '{}';
        }

        return "\n" . \YourPWR_Assets::script("window.YOURPWR_NUTRIENT_DATA = {$json};") . "\n";
    }

    /**
     * The single shared, hidden modal shell — populated from
     * window.YOURPWR_NUTRIENT_DATA by renderScript()'s behaviour below.
     * Reuses FoodInfoModal's own .pwb-food-modal/.pwb-food-modal-* content
     * classes as-is (same visual language, no new CSS needed for any of
     * the inner layout) — only the outer overlay gets its own class, so it
     * can sit at its own z-index rather than FoodInfoModal's.
     */
    public static function renderModalMarkup(): string
    {
        return '
<div class="pwb-nutrient-modal-overlay" id="pwbNutrientModalOverlay" hidden>
    <div class="pwb-food-modal" role="dialog" aria-modal="true" aria-labelledby="pwbNutrientModalTitle">
        <button type="button" class="pwb-food-modal-close pwb-nutrient-modal-close" aria-label="Close">&times;</button>

        <div class="pwb-food-modal-header">
            <div class="pwb-food-modal-avatar-wrap" id="pwbNutrientModalIcon"></div>
            <div class="pwb-food-modal-heading">
                <h3 id="pwbNutrientModalTitle"></h3>
                <p class="pwb-food-modal-group" id="pwbNutrientModalType"></p>
                <p class="pwb-food-modal-evidence" id="pwbNutrientModalEvidence"></p>
            </div>
        </div>

        <p class="pwb-food-modal-description" id="pwbNutrientModalSummary"></p>

        <p class="pwb-food-modal-description" id="pwbNutrientModalAction"></p>

        <div class="pwb-food-modal-compounds" id="pwbNutrientModalBodysystems"></div>

        <div class="pwb-food-modal-compounds" id="pwbNutrientModalFoods"></div>

        <p class="pwb-evidence-lib-guardrail" id="pwbNutrientModalDeficiency"></p>

        <div id="pwbNutrientModalCitations"></div>

    </div>
</div>';
    }

    /**
     * Open/close/populate behaviour. Delegated (event delegation on
     * document) same as FoodInfoModal's own script, so it works regardless
     * of how many tiles exist or when they were added to the page.
     */
    public static function renderScript(): string
    {
        $js = '(function () {
    var overlay = document.getElementById(\'pwbNutrientModalOverlay\');

    if (!overlay) {
        return;
    }

    var iconWrap   = document.getElementById(\'pwbNutrientModalIcon\');
    var titleEl    = document.getElementById(\'pwbNutrientModalTitle\');
    var typeEl     = document.getElementById(\'pwbNutrientModalType\');
    var evidenceEl = document.getElementById(\'pwbNutrientModalEvidence\');
    var summaryEl  = document.getElementById(\'pwbNutrientModalSummary\');
    var actionEl   = document.getElementById(\'pwbNutrientModalAction\');
    var bodyEl     = document.getElementById(\'pwbNutrientModalBodysystems\');
    var foodsEl    = document.getElementById(\'pwbNutrientModalFoods\');
    var deficEl    = document.getElementById(\'pwbNutrientModalDeficiency\');
    var citeEl     = document.getElementById(\'pwbNutrientModalCitations\');
    // Its own distinct class (.pwb-nutrient-modal-close, alongside the
    // shared .pwb-food-modal-close for styling) — reusing FoodInfoModal\'s
    // close-button class alone would mean clicking a food popup opened
    // from inside this modal (see the food-chip hand-off above) also
    // matches FoodInfoModal\'s OWN close handler and this one, closing both
    // overlays on what should only dismiss the one on top.
    var closeBtn   = overlay.querySelector(\'.pwb-nutrient-modal-close\');

    var lastFocused = null;

    function esc(s) {
        var d = document.createElement(\'div\');
        d.textContent = s || \'\';
        return d.innerHTML;
    }

    // Same rotated-capsule glyph as the PDF\'s own "Vitamins & Minerals"
    // page hero (see class-pdf-renderer.php\'s heroIconMarkup(\'vitamins\'))
    // — one consistent icon for both vitamins and minerals, since the
    // type/subcategory text right next to it already says which this is.
    var PILL_ICON = \'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="44" height="44">\' +
        \'<g transform="rotate(-35 12 12)"><rect x="5" y="9" width="14" height="6" rx="3"></rect><line x1="12" y1="9" x2="12" y2="15"></line></g></svg>\';

    function renderBodySystems(bodySystems) {
        if (!bodySystems || !bodySystems.length) {
            return \'\';
        }

        var chips = bodySystems.map(function (bs) {
            return \'<span class="tag">\' + esc(bs.name) + \'</span>\';
        }).join(\' \');

        return \'<h4>Body systems supported</h4><div class="tag-row">\' + chips + \'</div>\';
    }

    function renderFoods(foods, foodSourcesText) {
        if (foods && foods.length) {
            var chips = foods.map(function (f) {
                return \'<button type="button" class="body-food-chip body-food-chip-clickable" data-pwb-food-info="\' + f.id + \'">\' + esc(f.name) + \'<span class="info-icon">ⓘ</span></button>\';
            }).join(\'\');

            return \'<h4>Best food sources</h4><div class="body-food-row">\' + chips + \'</div>\';
        }

        if (foodSourcesText) {
            return \'<h4>Food sources</h4><p>\' + esc(foodSourcesText) + \'</p>\';
        }

        return \'\';
    }

    function renderCitations(citations) {
        if (!citations || !citations.length) {
            return \'\';
        }

        var items = citations.map(function (c) {
            if (!c.title || !c.url) {
                return \'\';
            }
            var meta = [c.publication, c.year ? \'(\' + c.year + \')\' : \'\'].filter(Boolean).join(\' \');
            return \'<li class="pwb-evidence-lib-citation"><a href="\' + c.url + \'" target="_blank" rel="noopener noreferrer">\' + esc(c.title) + \'</a>\' +
                (meta ? \'<span class="pwb-evidence-lib-citation-meta"> — \' + esc(meta) + \'</span>\' : \'\') + \'</li>\';
        }).join(\'\');

        if (!items) {
            return \'\';
        }

        return \'<div class="pwb-evidence-lib-citations"><p class="pwb-evidence-lib-citations-label">Sources</p><ul class="pwb-evidence-lib-citations-list">\' + items + \'</ul></div>\';
    }

    function populate(id) {
        var data = (window.YOURPWR_NUTRIENT_DATA || {})[id];

        if (!data) {
            return false;
        }

        var isVitamin = data.type !== \'mineral\';

        iconWrap.innerHTML = PILL_ICON;

        titleEl.textContent = data.name || \'\';

        var typeText = (isVitamin ? \'Vitamin\' : \'Mineral\') + (data.subcategory ? \' — \' + data.subcategory : \'\');
        typeEl.textContent = typeText;

        var evidenceText = data.evidence
            ? \'Research strength: \' + data.evidence + (data.evidenceSource ? \' — Draws on: \' + data.evidenceSource : \'\')
            : \'\';
        evidenceEl.textContent = evidenceText;
        evidenceEl.style.display = evidenceText ? \'\' : \'none\';

        summaryEl.textContent = data.plainEnglish || data.description || \'\';
        summaryEl.style.display = summaryEl.textContent ? \'\' : \'none\';

        var actionText = (data.primaryAction && data.primaryAction !== summaryEl.textContent) ? data.primaryAction : \'\';
        actionEl.textContent = actionText;
        actionEl.style.display = actionText ? \'\' : \'none\';

        bodyEl.innerHTML = renderBodySystems(data.bodySystems);
        bodyEl.style.display = (data.bodySystems && data.bodySystems.length) ? \'\' : \'none\';

        foodsEl.innerHTML = renderFoods(data.foods, data.foodSourcesText);

        var sigLines = data.signalLines || [];
        var sigHtml = \'\';
        for (var si = 0; si < sigLines.length; si++) {
            sigHtml += \'<p><strong>\' + esc(sigLines[si][0]) + \':</strong> \' + esc(sigLines[si][1]) + \'</p>\';
        }
        deficEl.innerHTML = sigHtml;
        deficEl.style.display = sigHtml ? \'\' : \'none\';

        citeEl.innerHTML = renderCitations(data.citations);

        return true;
    }

    function openModal(id) {
        if (!populate(id)) {
            return;
        }

        lastFocused = document.activeElement;
        overlay.hidden = false;
        document.body.classList.add(\'pwb-modal-open\');
        closeBtn.focus();
    }

    function closeModal() {
        overlay.hidden = true;
        document.body.classList.remove(\'pwb-modal-open\');
        if (lastFocused && typeof lastFocused.focus === \'function\') {
            lastFocused.focus();
        }
    }

    document.addEventListener(\'click\', function (e) {
        var trigger = e.target.closest(\'[data-pwb-nutrient-info]\');
        if (trigger) {
            e.preventDefault();
            openModal(trigger.getAttribute(\'data-pwb-nutrient-info\'));
            return;
        }

        if (e.target === overlay || e.target.closest(\'.pwb-nutrient-modal-close\')) {
            closeModal();
        }
    });

    document.addEventListener(\'keydown\', function (e) {
        if (e.key === \'Escape\' && !overlay.hidden) {
            closeModal();
        }
    });
})();';

        return "\n" . \YourPWR_Assets::script($js);
    }
}
