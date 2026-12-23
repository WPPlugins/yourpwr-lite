<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}


/**
 * [yourpwr_evidence_library] — a standalone, searchable "here's exactly what
 * backs every recommendation" trust page, dropped into any ordinary
 * WordPress page the same way [yourpwr_food_reference] is (see
 * YourPWR_Food_Reference's own docblock for that established pattern, which
 * this class deliberately mirrors closely — same shortcode/assets/
 * behaviour-script shape, same "print assets once" guard).
 *
 * Simon's request, 23 Sep 2026, off the back of the "Evidence: Moderate —
 * Source: NHS" badges now shown throughout the report (mechanism popovers,
 * pathway cards, bioactive cards, the food modal): a dedicated page
 * cataloguing every one of those citations in one place, so a prospect (or
 * a sceptical Wellness Advisor) can browse the underlying evidence
 * independently of taking the quiz.
 *
 * Deliberately a separate page rather than embedded in every report, for
 * the same reason the Food Reference catalogue is: the list of sourced
 * mechanisms is identical for every visitor — it doesn't depend on
 * anyone's quiz answers — so it's built once here rather than re-sent
 * inside every single generated report.
 */
class YourPWR_Evidence_Library
{
    private static bool $assetsPrinted = false;
    private static int $instanceCount = 0;

    // Statistics page event (YourPWR_Event_Repository, added 30 Sep 2026) — see
    // the matching flag/comment on YourPWR_Food_Reference for why this is once
    // per page load rather than once per shortcode instance.
    private static bool $viewLogged = false;

    public static function register(): void
    {
        add_shortcode('yourpwr_evidence_library', [self::class, 'render']);
    }

    /**
     * 26 Oct 2026 (plan item 48): no longer one page of about 300 cards. It has
     * three shapes:
     *
     *  - "hub": the body systems as cards, the sources strip, and a search over
     *    every entry (see YourPWR_Evidence_Guide).
     *  - "group": the entries whose home is one body system, on its own address
     *    (/evidence-library/immune-system/), plus short links to the entries
     *    homed elsewhere that also touch this system.
     *  - "all": the old single page. Only used where group pages are not
     *    possible (the shortcode in a post or a widget rather than a page).
     */
    public static function render($atts = []): string
    {
        $model = YourPWR_Evidence_Guide::model();

        if (empty($model['entries'])) {
            return '<p class="pwb-evidence-lib-empty">The evidence library isn\'t available right now — please check back later.</p>';
        }

        if (!self::$viewLogged) {
            self::$viewLogged = true;
            YourPWR_Event_Repository::log('evidence_library_viewed');
        }

        YourPWR_Evidence_Guide::remember_page();

        $group = YourPWR_Evidence_Guide::current_group();
        $mode = $group !== null
            ? (YourPWR_Evidence_Guide::is_entry($group) ? 'entry' : 'group')
            : (YourPWR_Evidence_Guide::is_guide_page() ? 'hub' : 'all');

        self::$instanceCount++;
        $instanceId = 'pwbEvidenceLib' . self::$instanceCount;

        $html = self::assets();

        if ($mode === 'entry') {
            $html .= self::renderEntry($group, $model, $instanceId);
        } elseif ($mode === 'group') {
            $html .= self::renderGroup($group, $model, $instanceId);
        } elseif ($mode === 'hub') {
            $html .= self::renderHub($model, $instanceId);
        } else {
            $html .= self::renderAll($model, $instanceId);
        }

        $html .= self::behaviourScript($instanceId);
        $html .= YourPWR_Lite_Support::powered_by_html();

        return $html;
    }

    private static function gradeChips(array $grades): string
    {
        $chips = '<button type="button" class="pwb-evidence-lib-filter-chip is-active" data-pwb-evidence-lib-grade="">All evidence levels</button>';
        foreach (array_keys($grades) as $grade) {
            $chips .= '<button type="button" class="pwb-evidence-lib-filter-chip" data-pwb-evidence-lib-grade="' . esc_attr($grade) . '">' . esc_html($grade) . '</button>';
        }

        return $chips;
    }

    private static function intro(): string
    {
        return '
    <div class="pwb-evidence-lib-intro">
        <p>Every recommendation in your Personal Wellness Report is grounded in a specific, named source — never a vague "studies show". Below is the full library of mechanisms behind those recommendations, each with the evidence grade and source shown on the report itself.</p>
    </div>';
    }

    private static function renderHub(array $model, string $instanceId): string
    {
        $cards = '';
        foreach ($model['groups'] as $g) {
            $others = count($g['also']);
            $cards .= '
            <a class="pwb-evidence-lib-system-card" href="' . esc_url(YourPWR_Evidence_Guide::group_url($g['slug'])) . '">
                <span class="pwb-evidence-lib-system-card-name">' . esc_html($g['name']) . '</span>
                <span class="pwb-evidence-lib-system-card-count">' . (int) $g['count'] . ' entries'
                    . ($others > 0 ? ' <span class="pwb-evidence-lib-system-card-more">+ ' . $others . ' related</span>' : '') . '</span>
                <span class="pwb-evidence-lib-system-card-blurb">' . esc_html($g['blurb']) . '</span>
            </a>';
        }

        $total = count($model['entries']);
        $template = esc_attr(YourPWR_Evidence_Guide::group_url('__SLUG__'));

        return '
<div class="theme-green pwb-evidence-lib" id="' . $instanceId . '" data-pwb-evidence-lib-mode="hub" data-pwb-evidence-lib-group-url="' . $template . '">
    ' . self::intro() . '

    ' . self::renderSourceStrip($model['sources']) . '

    <div class="pwb-evidence-lib-search-row">
        <input type="search" class="pwb-evidence-lib-search" placeholder="Search all ' . $total . ' entries by name or topic..." aria-label="Search the evidence library">
    </div>

    <div class="pwb-evidence-lib-results" data-pwb-evidence-lib-results hidden>
        <p class="pwb-evidence-lib-count" data-pwb-evidence-lib-count></p>
        <div class="pwb-evidence-lib-result-list" data-pwb-evidence-lib-result-list></div>
    </div>

    <div data-pwb-evidence-lib-systems-box>
        <p class="pwb-evidence-lib-count">' . $total . ' entries across ' . count($model['groups']) . ' body systems. Pick a body system to read its entries.</p>
        <div class="pwb-evidence-lib-system-grid">' . $cards . '</div>
    </div>

</div>';
    }

    private static function renderGroup(array $group, array $model, string $instanceId): string
    {
        $cards = '';
        $entryPages = YourPWR_Evidence_Guide::entry_pages_on();
        foreach ($group['ids'] as $id) {
            if (isset($model['entries'][$id])) {
                $cards .= $entryPages
                    ? self::renderCompactCard($model['entries'][$id])
                    : self::renderCard($model['entries'][$id], true);
            }
        }

        // Entries homed on another page that also touch this system: a short
        // link each, not a second copy of the card.
        $also = '';
        foreach ($group['also'] as $id) {
            $e = $model['entries'][$id] ?? null;
            if ($e === null) {
                continue;
            }
            $home = $model['groups'][$e['home']] ?? null;
            if ($home === null) {
                continue;
            }
            $alsoUrl = $entryPages
                ? YourPWR_Evidence_Guide::entry_url($id)
                : YourPWR_Evidence_Guide::group_url($home['slug']) . '#ev-' . strtolower($id);
            $also .= '<li><a href="' . esc_url($alsoUrl) . '">' . esc_html($e['name']) . '</a>'
                . ' <span class="pwb-evidence-lib-also-meta">' . esc_html($e['evidence']) . ' evidence &middot; ' . ($entryPages ? 'main body system: ' : 'main page: ') . esc_html($home['name']) . '</span></li>';
        }

        $groups = $model['groups'];
        $slugs = array_keys($groups);
        $pos = array_search($group['slug'], $slugs, true);
        $prev = $pos !== false && $pos > 0 ? $groups[$slugs[$pos - 1]] : null;
        $next = $pos !== false && $pos < count($slugs) - 1 ? $groups[$slugs[$pos + 1]] : null;

        $prevNext = '';
        if ($prev) {
            $prevNext .= '<a class="pwb-evidence-lib-prev" href="' . esc_url(YourPWR_Evidence_Guide::group_url($prev['slug'])) . '">&larr; ' . esc_html($prev['name']) . '</a>';
        }
        if ($next) {
            $prevNext .= '<a class="pwb-evidence-lib-next" href="' . esc_url(YourPWR_Evidence_Guide::group_url($next['slug'])) . '">' . esc_html($next['name']) . ' &rarr;</a>';
        }

        $others = '';
        foreach ($groups as $g) {
            if ($g['slug'] !== $group['slug']) {
                $others .= '<a class="pwb-evidence-lib-more-link" href="' . esc_url(YourPWR_Evidence_Guide::group_url($g['slug'])) . '">' . esc_html($g['name']) . '</a>';
            }
        }

        $alsoCount = count($group['also']);
        $intro = ($group['blurb'] !== '' ? esc_html($group['blurb']) . ' ' : '')
            . 'These ' . (int) $group['count'] . ' mechanisms and compounds have their strongest link to this system, each with its evidence grade and source.'
            . ($alsoCount > 0 ? ' ' . $alsoCount . ' more that also touch it are listed at the bottom of the page.' : '');

        $systemGuide = class_exists('YourPWR_Reference_Pages') ? YourPWR_Reference_Pages::system_url_by_name((string) $group['name']) : '';

        $gradesHere = [];
        foreach ($group['ids'] as $id) {
            $g = $model['entries'][$id]['evidence'] ?? '';
            if ($g !== '') {
                $gradesHere[$g] = ($gradesHere[$g] ?? 0) + 1;
            }
        }

        return '
<div class="theme-green pwb-evidence-lib" id="' . $instanceId . '" data-pwb-evidence-lib-mode="group">

    <nav class="pwb-evidence-lib-crumbs" aria-label="Breadcrumb">
        <a href="' . esc_url(YourPWR_Evidence_Guide::hub_url()) . '">All body systems</a>
        <span aria-hidden="true">&rsaquo;</span>
        <span>' . esc_html($group['name']) . '</span>
    </nav>

    <p class="pwb-evidence-lib-group-intro">' . $intro . '</p>'
        . ($systemGuide !== '' ? '
    <p class="pwb-evidence-lib-entry-note pwb-evidence-lib-guide-link"><a href="' . esc_url($systemGuide) . '">Read the plain-English guide to the ' . esc_html(strtolower($group['name'])) . ' &rarr;</a></p>' : '') . '

    <div class="pwb-evidence-lib-search-row">
        <input type="search" class="pwb-evidence-lib-search" placeholder="Search this page..." aria-label="Search this body system">
    </div>

    <div class="pwb-evidence-lib-filters">
        <div class="pwb-evidence-lib-filter-group">' . self::gradeChips($gradesHere) . '</div>
    </div>

    <p class="pwb-evidence-lib-count" data-pwb-evidence-lib-count></p>

    <div class="pwb-evidence-lib-grid">' . $cards . '</div>

    <p class="pwb-evidence-lib-no-results" hidden>Nothing matches your search or filters.</p>

    ' . ($also !== '' ? '
    <section class="pwb-evidence-lib-also">
        <h3>Also relevant to the ' . esc_html(strtolower($group['name'])) . '</h3>
        <p>These entries have their main page under another body system but also touch this one.</p>
        <ul class="pwb-evidence-lib-also-list">' . $also . '</ul>
    </section>' : '') . '

    <div class="pwb-evidence-lib-prevnext">' . $prevNext . '</div>

    <nav class="pwb-evidence-lib-more" aria-label="Other body systems">
        <h3>Other body systems</h3>
        <div class="pwb-evidence-lib-more-links">' . $others . '</div>
    </nav>

</div>';
    }

    /**
     * What a body-system page shows for each entry once entry pages are on: the
     * name, the strength badge, the plain-English line and a link to the entry's
     * own page, in place of the full card (sources, tags and all) that now lives
     * there. Carries the same data attributes, so the page's search and filter
     * work as before, and keeps the old #ev- anchor so earlier links still land.
     */
    private static function renderCompactCard(array $entry): string
    {
        $type = $entry['type'] ?? 'mechanism';
        $typeLabel = $type === 'bioactive' ? 'Bioactive' : 'Mechanism';
        $searchKey = esc_attr(strtolower($entry['name'] . ' ' . $entry['category'] . ' ' . $entry['plainEnglish']));
        $systemIds = esc_attr(implode('|', array_column($entry['bodySystems'], 'id')));
        $url = esc_url(YourPWR_Evidence_Guide::entry_url($entry['id']));

        return '
        <div class="pwb-evidence-lib-card pwb-evidence-lib-card--compact" id="ev-' . esc_attr(strtolower((string) $entry['id'])) . '" data-pwb-evidence-lib-grade="' . esc_attr($entry['evidence']) . '" data-pwb-evidence-lib-systems="' . $systemIds . '" data-pwb-evidence-lib-search="' . $searchKey . '">
            <div class="pwb-evidence-lib-card-top">
                <h3 class="pwb-evidence-lib-card-title"><a href="' . $url . '">' . esc_html($entry['name']) . '</a></h3>
                <div class="pwb-evidence-lib-badges">
                    <span class="pwb-evidence-lib-type-tag pwb-evidence-lib-type-tag--' . esc_attr($type) . '">' . $typeLabel . '</span>
                    <span class="tag tag-evidence">Research strength: ' . esc_html($entry['evidence']) . '</span>
                </div>
            </div>
            <p class="pwb-evidence-lib-summary">' . esc_html($entry['plainEnglish']) . '</p>
            <a class="pwb-evidence-lib-readmore" href="' . $url . '">Read the evidence &rarr;</a>
        </div>';
    }

    /** One entry's own page: its summary, strength, sources, foods and related entries. */
    private static function renderEntry(array $group, array $model, string $instanceId): string
    {
        $entry = YourPWR_Evidence_Guide::entry_of($group);
        if ($entry === null) {
            return '';
        }

        $rel = YourPWR_Evidence_Guide::relations();
        $id = (string) $entry['id'];
        $isMechanism = ($entry['type'] ?? 'mechanism') === 'mechanism';
        $home = $model['groups'][$entry['home']] ?? null;
        $grade = (string) $entry['evidence'];

        $strengthLine = [
            'High'     => 'High means a larger body of consistent published research sits behind it.',
            'Moderate' => 'Moderate means there is useful published research, though it is less extensive or less consistent.',
            'Low'      => 'Low means the research so far is limited or early.',
        ][$grade] ?? '';

        // Sources
        $sources = '';
        foreach ($entry['citations'] ?? [] as $citation) {
            $title = (string) ($citation['title'] ?? '');
            $url = (string) ($citation['url'] ?? '');
            if ($title === '' || $url === '') {
                continue;
            }
            $meta = trim((string) ($citation['publication'] ?? '') . (!empty($citation['year']) ? ' (' . (int) $citation['year'] . ')' : ''));
            $kind = YourPWR_Evidence_Guide::source_type($citation);
            $doi = YourPWR_Evidence_Guide::source_doi($citation);
            $sources .= '<li class="pwb-evidence-lib-citation">'
                . ($kind !== '' ? '<span class="pwb-evidence-lib-source-kind">' . esc_html($kind) . '</span> ' : '')
                . '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($title) . '</a>'
                . ($meta !== '' ? '<span class="pwb-evidence-lib-citation-meta"> — ' . esc_html($meta) . '</span>' : '')
                . ($doi !== '' ? ' <a class="pwb-evidence-lib-doi" href="' . esc_url($doi) . '" target="_blank" rel="noopener noreferrer">DOI</a>' : '')
                . '</li>';
        }

        $mixLine = YourPWR_Evidence_Guide::evidence_mix((array) ($entry['citations'] ?? []));

        $evidenceMeta = YourPWR_Evidence_Guide::meta();
        $checkedOn = YourPWR_Evidence_Guide::format_date($evidenceMeta['sourcesChecked']);
        $review = $evidenceMeta['reviews'][$id] ?? null;
        $methodUrl = class_exists('YourPWR_Settings') ? YourPWR_Settings::evidence_method_url() : '';
        $feedbackUrl = class_exists('YourPWR_Settings') ? YourPWR_Settings::evidence_feedback_link((string) $entry['name']) : '';

        // Foods
        $foodsHtml = '';
        $foods = $rel['foodsOf'][$id] ?? [];
        if ($foods) {
            $chips = '';
            foreach (array_slice($foods, 0, 12) as $food) {
                $chips .= '<span class="pwb-evidence-lib-food-chip">' . esc_html($food['name']) . '</span>';
            }
            $more = count($foods) - 12;
            $foodsHtml = '
    <section class="pwb-evidence-lib-entry-section">
        <h2>' . ($isMechanism ? 'Foods that contribute to this' : 'Foods that contain it') . '</h2>
        <div class="pwb-evidence-lib-food-chips">' . $chips . '</div>'
                . ($more > 0 ? '<p class="pwb-evidence-lib-entry-note">and ' . $more . ' more in the food database.</p>' : '') . '
    </section>';
        }

        // Related entries
        $relatedIds = $isMechanism ? ($rel['bioactivesOf'][$id] ?? []) : ($rel['mechanismsOf'][$id] ?? []);
        $relatedItems = '';
        foreach (array_slice($relatedIds, 0, 8) as $relatedId) {
            $r = $model['entries'][$relatedId] ?? null;
            if ($r === null) {
                continue;
            }
            $relatedItems .= '<li><a href="' . esc_url(YourPWR_Evidence_Guide::entry_url($relatedId)) . '">' . esc_html($r['name']) . '</a>'
                . ' <span class="pwb-evidence-lib-also-meta">' . esc_html($r['evidence']) . ' evidence</span></li>';
        }
        $relatedHtml = $relatedItems !== '' ? '
    <section class="pwb-evidence-lib-entry-section">
        <h2>' . ($isMechanism ? 'Compounds linked to this pathway' : 'Pathways this compound is linked to') . '</h2>
        <ul class="pwb-evidence-lib-also-list">' . $relatedItems . '</ul>
    </section>' : '';

        // Body systems
        $systemTags = '';
        foreach ($entry['bodySystems'] as $bs) {
            $systemTags .= '<a class="pwb-evidence-lib-system-tag" href="' . esc_url(YourPWR_Evidence_Guide::group_url(YourPWR_Evidence_Guide::group_slug($bs['name']))) . '">' . esc_html($bs['name']) . '</a>';
        }

        // More from the same body system: the next few entries after this one.
        $siblings = '';
        if ($home !== null) {
            $ids = $home['ids'];
            $pos = array_search($id, $ids, true);
            $picked = [];
            if ($pos !== false && count($ids) > 1) {
                for ($i = 1; $i < count($ids) && count($picked) < 5; $i++) {
                    $picked[] = $ids[($pos + $i) % count($ids)];
                }
            }
            foreach ($picked as $siblingId) {
                $sib = $model['entries'][$siblingId] ?? null;
                if ($sib !== null) {
                    $siblings .= '<li><a href="' . esc_url(YourPWR_Evidence_Guide::entry_url($siblingId)) . '">' . esc_html($sib['name']) . '</a></li>';
                }
            }
        }

        $why = $isMechanism ? ($rel['why'][$id] ?? '') : '';
        // The plain-English reference page for this pathway or compound, when the site has them on.
        $guideUrl = '';
        if (class_exists('YourPWR_Reference_Pages')) {
            $guideUrl = $isMechanism ? YourPWR_Reference_Pages::pathway_url($id) : YourPWR_Reference_Pages::compound_url($id);
        }
        $typeLabel = $isMechanism ? 'Mechanism' : 'Bioactive';

        return '
<div class="theme-green pwb-evidence-lib pwb-evidence-lib--entry" id="' . $instanceId . '" data-pwb-evidence-lib-mode="entry">

    <nav class="pwb-evidence-lib-crumbs" aria-label="Breadcrumb">
        <a href="' . esc_url(YourPWR_Evidence_Guide::hub_url()) . '">All body systems</a>
        <span aria-hidden="true">&rsaquo;</span>'
        . ($home !== null ? '
        <a href="' . esc_url(YourPWR_Evidence_Guide::group_url($home['slug'])) . '">' . esc_html($home['name']) . '</a>
        <span aria-hidden="true">&rsaquo;</span>' : '') . '
        <span>' . esc_html($entry['name']) . '</span>
    </nav>

    <div class="pwb-evidence-lib-badges">
        <span class="pwb-evidence-lib-type-tag pwb-evidence-lib-type-tag--' . esc_attr($entry['type']) . '">' . $typeLabel . '</span>
        <span class="tag tag-evidence">Research strength: ' . esc_html($grade) . ' — Draws on: ' . esc_html($entry['evidenceSource']) . '</span>
    </div>
    ' . ($entry['category'] !== '' ? '<p class="pwb-evidence-lib-category">' . esc_html($entry['category']) . '</p>' : '') . '

    <p class="pwb-evidence-lib-entry-lead">' . esc_html($entry['plainEnglish']) . '</p>'
        . ($entry['guardrail'] !== '' ? '<p class="pwb-evidence-lib-guardrail">' . esc_html($entry['guardrail']) . '</p>' : '')
        . ($guideUrl !== '' ? '<p class="pwb-evidence-lib-entry-note pwb-evidence-lib-guide-link"><a href="' . esc_url($guideUrl) . '">Read the plain-English guide to ' . esc_html((string) $entry['name']) . ' &rarr;</a></p>' : '')
        . ($why !== '' ? '
    <section class="pwb-evidence-lib-entry-section">
        <h2>Why it matters</h2>
        <p>' . esc_html($why) . '</p>
    </section>' : '') . '

    <section class="pwb-evidence-lib-entry-section">
        <h2>How strong is the evidence?</h2>
        <p>Research strength: <strong>' . esc_html($grade) . '</strong>. ' . esc_html($strengthLine) . ' It draws on ' . esc_html($entry['evidenceSource']) . '.</p>
        <p>This is our own editorial rating of how strong the published research is. It is not a formal systematic review, and it is not a promise of what will change for any one person.'
        . ($methodUrl !== '' ? ' <a class="pwb-evidence-lib-method-link" href="' . esc_url($methodUrl) . '">How we rate the evidence</a>' : '') . '</p>
    </section>'
        . ($sources !== '' ? '
    <section class="pwb-evidence-lib-entry-section">
        <h2>Sources</h2>'
            . ($mixLine !== '' ? '
        <p class="pwb-evidence-lib-entry-note pwb-evidence-lib-mix">' . esc_html($mixLine) . '</p>' : '') . '
        <ul class="pwb-evidence-lib-citations-list">' . $sources . '</ul>'
            . ($checkedOn !== '' ? '
        <p class="pwb-evidence-lib-entry-note">Source links last checked: ' . esc_html($checkedOn) . '.</p>' : '') . '
    </section>' : '')
        . ($review !== null ? '
    <section class="pwb-evidence-lib-entry-section pwb-evidence-lib-review">
        <h2>Professional review</h2>
        <p>Reviewed by ' . esc_html($review['name']) . ($review['role'] !== '' ? ', ' . esc_html($review['role']) : '') . ', on ' . esc_html(YourPWR_Evidence_Guide::format_date($review['date'])) . '.</p>
    </section>' : '')
        . $foodsHtml . $relatedHtml
        . ($systemTags !== '' ? '
    <section class="pwb-evidence-lib-entry-section">
        <h2>Body systems it touches</h2>
        <div class="pwb-evidence-lib-systems">' . $systemTags . '</div>
    </section>' : '')
        . ($siblings !== '' ? '
    <section class="pwb-evidence-lib-entry-section">
        <h2>More from the ' . esc_html(strtolower($home['name'])) . '</h2>
        <ul class="pwb-evidence-lib-also-list">' . $siblings . '</ul>
    </section>' : '') . '

    ' . ($feedbackUrl !== '' ? '<p class="pwb-evidence-lib-entry-note pwb-evidence-lib-feedback">Spot an error, or know of better research? <a href="' . esc_url($feedbackUrl, ['http', 'https', 'mailto']) . '">Tell us</a>.</p>
    ' : '') . '<p class="pwb-evidence-lib-entry-note">General information about food and wellbeing, not medical advice. If you have a health condition or take medication, speak to your GP or a qualified health professional before changing your diet.</p>

</div>';
    }

    private static function renderAll(array $model, string $instanceId): string
    {
        $systemChips = '<button type="button" class="pwb-evidence-lib-filter-chip is-active" data-pwb-evidence-lib-system="">All body systems</button>';
        foreach ($model['groups'] as $g) {
            $systemChips .= '<button type="button" class="pwb-evidence-lib-filter-chip" data-pwb-evidence-lib-system="' . esc_attr($g['id']) . '">' . esc_html($g['name']) . '</button>';
        }

        $cards = '';
        foreach ($model['entries'] as $entry) {
            $cards .= self::renderCard($entry, false);
        }

        return '
<div class="theme-green pwb-evidence-lib" id="' . $instanceId . '" data-pwb-evidence-lib-mode="all">
    ' . self::intro() . '

    ' . self::renderSourceStrip($model['sources']) . '

    <div class="pwb-evidence-lib-search-row">
        <input type="search" class="pwb-evidence-lib-search" placeholder="Search by name or topic..." aria-label="Search the evidence library">
    </div>

    <div class="pwb-evidence-lib-filters">
        <div class="pwb-evidence-lib-filter-group">' . self::gradeChips($model['grades']) . '</div>
        <div class="pwb-evidence-lib-filter-group">' . $systemChips . '</div>
    </div>

    <p class="pwb-evidence-lib-count" data-pwb-evidence-lib-count></p>

    <div class="pwb-evidence-lib-grid">' . $cards . '</div>

    <p class="pwb-evidence-lib-no-results" hidden>Nothing matches your search or filters.</p>

</div>';
    }

    /**
     * The "sourced from" trust strip — a quick-scan summary (e.g. "40 from
     * NHS") ahead of the full searchable list, so the credibility signal
     * lands even for a visitor who never scrolls further or uses a filter.
     */
    private static function renderSourceStrip(array $sources): string
    {
        if (empty($sources)) {
            return '';
        }

        $items = '';
        foreach ($sources as $source => $count) {
            $items .= '
            <div class="pwb-evidence-lib-source-item">
                <span class="pwb-evidence-lib-source-count">' . (int) $count . '</span>
                <span class="pwb-evidence-lib-source-name">' . esc_html($source) . '</span>
            </div>';
        }

        return '
    <div class="pwb-evidence-lib-source-strip">' . $items . '
    </div>';
    }

    /**
     * @param bool $linkTags True on the group pages: each body-system tag then links
     *                       to that system's page.
     */
    private static function renderCard(array $entry, bool $linkTags = false): string
    {
        $name = esc_html($entry['name']);
        $category = esc_html($entry['category']);
        $summary = esc_html($entry['plainEnglish']);
        $evidence = esc_html($entry['evidence']);
        $source = esc_html($entry['evidenceSource']);
        $guardrail = esc_html($entry['guardrail']);
        // 'mechanism' or 'bioactive' (see EvidenceLibraryResolver) — shown
        // as a small type pill so a visitor can tell "Bile Acid Binding"
        // (a pathway) apart from "Beta-glucan" (a compound) at a glance,
        // now that both appear in the same list.
        $type = $entry['type'] ?? 'mechanism';
        $typeLabel = $type === 'bioactive' ? 'Bioactive' : 'Mechanism';

        $searchKey = esc_attr(strtolower($entry['name'] . ' ' . $entry['category'] . ' ' . $entry['plainEnglish']));
        $systemIds = esc_attr(implode('|', array_column($entry['bodySystems'], 'id')));

        $systemTags = '';
        foreach ($entry['bodySystems'] as $bs) {
            if ($linkTags) {
                $systemTags .= '<a class="pwb-evidence-lib-system-tag" href="' . esc_url(YourPWR_Evidence_Guide::group_url(YourPWR_Evidence_Guide::group_slug($bs['name']))) . '">' . esc_html($bs['name']) . '</a>';
            } else {
                $systemTags .= '<span class="pwb-evidence-lib-system-tag">' . esc_html($bs['name']) . '</span>';
            }
        }

        $guardrailHtml = $guardrail !== ''
            ? '<p class="pwb-evidence-lib-guardrail">' . $guardrail . '</p>'
            : '';

        // Real, specific citations (Simon's call, 26 Sep 2026) — separate
        // from, and additional to, the general "Evidence: X — Draws on: Y"
        // badge above, which stays a named body rather than a citation
        // (see mechanisms-schema.json/bioactive-schema.json). Only shown
        // once a citation has actually been individually verified for this
        // entry; an entry with none yet just shows the badge, same as
        // before this feature existed, rather than an empty placeholder.
        $citationsHtml = '';
        $citations = $entry['citations'] ?? [];
        if (!empty($citations)) {
            $citationItems = '';
            $citationMore = max(0, count($citations) - 5);
            foreach (array_slice($citations, 0, 5) as $citation) {
                $citationTitle = esc_html($citation['title'] ?? '');
                $citationUrl = esc_url($citation['url'] ?? '');

                if ($citationTitle === '' || $citationUrl === '') {
                    continue;
                }

                $citationMeta = trim(($citation['publication'] ?? '') . (!empty($citation['year']) ? ' (' . (int) $citation['year'] . ')' : ''));

                $citationItems .= '
                    <li class="pwb-evidence-lib-citation">
                        <a href="' . $citationUrl . '" target="_blank" rel="noopener noreferrer">' . $citationTitle . '</a>'
                        . ($citationMeta !== '' ? '<span class="pwb-evidence-lib-citation-meta"> — ' . esc_html($citationMeta) . '</span>' : '')
                        . '</li>';
            }

            if ($citationItems !== '') {
                $citationsHtml = '
            <div class="pwb-evidence-lib-citations">
                <p class="pwb-evidence-lib-citations-label">Sources</p>
                <ul class="pwb-evidence-lib-citations-list">' . $citationItems . '</ul>'
                    . ($citationMore > 0 ? '
                <p class="pwb-evidence-lib-entry-note">' . (int) $citationMore . ' more ' . ($citationMore === 1 ? 'source is' : 'sources are') . ' listed on its own page.</p>' : '') . '
            </div>';
            }
        }

        return '
        <div class="pwb-evidence-lib-card" id="ev-' . esc_attr(strtolower((string) $entry['id'])) . '" data-pwb-evidence-lib-grade="' . $evidence . '" data-pwb-evidence-lib-systems="' . $systemIds . '" data-pwb-evidence-lib-search="' . $searchKey . '">
            <div class="pwb-evidence-lib-card-top">
                <h3 class="pwb-evidence-lib-card-title">' . $name . '</h3>
                <div class="pwb-evidence-lib-badges">
                    <span class="pwb-evidence-lib-type-tag pwb-evidence-lib-type-tag--' . esc_attr($type) . '">' . $typeLabel . '</span>
                    <span class="tag tag-evidence">Research strength: ' . $evidence . ' — Draws on: ' . $source . '</span>
                </div>
            </div>
            <p class="pwb-evidence-lib-category">' . $category . '</p>
            <p class="pwb-evidence-lib-summary">' . $summary . '</p>
            <div class="pwb-evidence-lib-systems">' . $systemTags . '</div>
            ' . $guardrailHtml . $citationsHtml . '
        </div>';
    }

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
        // 'evidence_library_searched' to.
        if (function_exists('rest_url')) {
            $endpointJson = json_encode(rest_url('yourpwr/v1/event'));
            // id + data-no-optimize/-noptimize/-cfasync: YourPWR_Assets::script()
            // adds them to every inline script element this plugin prints — a
            // live site's "combine JavaScript files" optimizer can silently
            // sweep an unmarked inline script like this into one big bundle
            // with every other script on the page, which then fails to parse.
            $html .= YourPWR_Assets::script('window.YOURPWR_EVENT_ENDPOINT = window.YOURPWR_EVENT_ENDPOINT || ' . ($endpointJson !== false ? $endpointJson : 'null') . ';', ['id' => 'pwb-evidence-lib-event-endpoint']);
        }

        // Where the hub's search fetches its index from (see YourPWR_Evidence_Guide).
        if (function_exists('rest_url')) {
            $idx = json_encode(rest_url('yourpwr/v1/evidence-index'));
            $ver = json_encode(YourPWR_Evidence_Guide::version());
            $html .= YourPWR_Assets::script('window.YOURPWR_EVIDENCE_INDEX_ENDPOINT = ' . ($idx !== false ? $idx : 'null') . '; window.YOURPWR_EVIDENCE_VER = ' . ($ver !== false ? $ver : '""') . ';', ['id' => 'pwb-evidence-lib-index-endpoint']);
        }

        return $html;
    }

    private static function behaviourScript(string $instanceId): string
    {
        $js = '(function () {
    var container = document.getElementById("__ID__");
    if (!container) { return; }

    var mode = container.getAttribute("data-pwb-evidence-lib-mode");
    var searchInput = container.querySelector(".pwb-evidence-lib-search");
    var countEl = container.querySelector("[data-pwb-evidence-lib-count]");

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
                body: JSON.stringify({event_type: "evidence_library_searched"}),
                keepalive: true
            }).catch(function () {});
        } catch (e) {}
    }

    function plural(n) { return n + (n === 1 ? " entry" : " entries"); }

    if (mode === "hub") {
        var results = container.querySelector("[data-pwb-evidence-lib-results]");
        var list = container.querySelector("[data-pwb-evidence-lib-result-list]");
        var systemsBox = container.querySelector("[data-pwb-evidence-lib-systems-box]");
        var urlTemplate = container.getAttribute("data-pwb-evidence-lib-group-url") || "";
        var entries = null;
        var loadState = "idle";
        var waiting = [];
        var MAX_SHOWN = 40;

        function finishLoad() {
            var fns = waiting; waiting = [];
            fns.forEach(function (fn) { fn(); });
        }
        function loadIndex(done) {
            if (entries) { done(); return; }
            waiting.push(done);
            if (loadState === "loading") { return; }
            loadState = "loading";
            var url = window.YOURPWR_EVIDENCE_INDEX_ENDPOINT;
            if (!url || !window.fetch) { loadState = "failed"; finishLoad(); return; }
            url += (url.indexOf("?") === -1 ? "?" : "&") + "v=" + encodeURIComponent(window.YOURPWR_EVIDENCE_VER || "");
            fetch(url, {credentials: "same-origin"})
                .then(function (r) { if (!r.ok) { throw new Error("bad status"); } return r.json(); })
                .then(function (d) { entries = (d && d.entries) || []; loadState = "ready"; finishLoad(); })
                .catch(function () { loadState = "failed"; finishLoad(); });
        }

        function snippet(text) {
            text = text || "";
            return text.length > 150 ? text.slice(0, 147).replace(/\\s+\\S*$/, "") + "..." : text;
        }

        function showResults() {
            var term = (searchInput.value || "").trim().toLowerCase();
            if (!term) {
                results.hidden = true;
                systemsBox.hidden = false;
                return;
            }
            systemsBox.hidden = true;
            results.hidden = false;

            if (loadState === "failed") {
                countEl.textContent = "Search is not available right now. You can still browse by body system.";
                list.innerHTML = "";
                systemsBox.hidden = false;
                return;
            }
            if (!entries) {
                countEl.textContent = "Searching...";
                return;
            }

            // Names that start with the term first, then names that contain it,
            // then matches in the category or the plain-English summary.
            function rank(e) {
                var n = e[1].toLowerCase();
                if (n.indexOf(term) === 0) { return 0; }
                if (n.indexOf(term) !== -1) { return 1; }
                return 2;
            }
            var hits = entries.filter(function (e) {
                return (e[1] + " " + e[2] + " " + e[3]).toLowerCase().indexOf(term) !== -1;
            }).sort(function (a, b) { return rank(a) - rank(b); });

            list.innerHTML = "";
            hits.slice(0, MAX_SHOWN).forEach(function (e) {
                var a = document.createElement("a");
                a.className = "pwb-evidence-lib-result";
                a.href = e[7] ? urlTemplate.replace("__SLUG__", e[7]) : urlTemplate.replace("__SLUG__", e[5]) + "#ev-" + String(e[0]).toLowerCase();
                var n = document.createElement("span");
                n.className = "pwb-evidence-lib-result-name";
                n.textContent = e[1];
                var m = document.createElement("span");
                m.className = "pwb-evidence-lib-result-meta";
                m.textContent = e[4] + " evidence · " + e[6];
                var t = document.createElement("span");
                t.className = "pwb-evidence-lib-result-text";
                t.textContent = snippet(e[3]);
                a.appendChild(n);
                a.appendChild(m);
                a.appendChild(t);
                list.appendChild(a);
            });

            if (!hits.length) {
                countEl.textContent = "No entries match your search.";
            } else if (hits.length > MAX_SHOWN) {
                countEl.textContent = "Showing the first " + MAX_SHOWN + " of " + hits.length + " entries. Type more to narrow it down.";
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

        // An earlier link to /evidence-library/#ev-<id> (from a report made before
        // entries had pages) goes straight to that entry\'s page.
        var oldLink = /^#ev-([a-z0-9]+)$/i.exec(window.location.hash || "");
        if (oldLink) {
            loadIndex(function () {
                var want = oldLink[1].toLowerCase();
                for (var i = 0; entries && i < entries.length; i++) {
                    if (String(entries[i][0]).toLowerCase() === want) {
                        window.location.replace(urlTemplate.replace("__SLUG__", entries[i][7] || entries[i][5]) + (entries[i][7] ? "" : "#ev-" + want));
                        return;
                    }
                }
            });
        }
        return;
    }

    var gradeChips = container.querySelectorAll(".pwb-evidence-lib-filter-chip[data-pwb-evidence-lib-grade]");
    var systemChips = container.querySelectorAll(".pwb-evidence-lib-filter-chip[data-pwb-evidence-lib-system]");
    var cards = container.querySelectorAll(".pwb-evidence-lib-card");
    var noResultsEl = container.querySelector(".pwb-evidence-lib-no-results");
    var activeGrade = "";
    var activeSystem = "";

    function applyFilter() {
        var term = (searchInput.value || "").trim().toLowerCase();
        var visible = 0;

        cards.forEach(function (card) {
            var matchesGrade = !activeGrade || card.getAttribute("data-pwb-evidence-lib-grade") === activeGrade;
            var matchesSystem = !activeSystem || (card.getAttribute("data-pwb-evidence-lib-systems") || "").split("|").indexOf(activeSystem) !== -1;
            var matchesSearch = !term || card.getAttribute("data-pwb-evidence-lib-search").indexOf(term) !== -1;
            var show = matchesGrade && matchesSystem && matchesSearch;
            card.style.display = show ? "" : "none";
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

    gradeChips.forEach(function (chip) {
        chip.addEventListener("click", function () {
            gradeChips.forEach(function (c) { c.classList.remove("is-active"); });
            chip.classList.add("is-active");
            activeGrade = chip.getAttribute("data-pwb-evidence-lib-grade") || "";
            applyFilter();
        });
    });

    systemChips.forEach(function (chip) {
        chip.addEventListener("click", function () {
            systemChips.forEach(function (c) { c.classList.remove("is-active"); });
            chip.classList.add("is-active");
            activeSystem = chip.getAttribute("data-pwb-evidence-lib-system") || "";
            applyFilter();
        });
    });

    applyFilter();
})();';

        return YourPWR_Assets::script(
            "\n" . str_replace('__ID__', esc_js($instanceId), $js) . "\n",
            ['id' => $instanceId . '-behaviour']
        );
    }
}
