<?php

declare(strict_types=1);

use YourPWR\Knowledge\ScopeStats;
use YourPWR\Scoring\PwrScore;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * [yourpwr_methodology] - a public page that explains, in plain English, how the
 * PWR Score is built, where the information comes from, what has been checked
 * and what has not, with a technical appendix for dietitians and clinics.
 * Plan item #13 ("Methodology and validation page").
 *
 * Dropped into any ordinary WordPress page, the same way [yourpwr_evidence_library]
 * is. The wording lives in knowledgebase/content/methodology.json so it can be
 * reviewed and changed without touching code. Every figure in it is written as
 * a {token} and filled in here from the plugin's own data (question counts,
 * pathway counts, evidence ratings, the score ceiling), so the page
 * cannot say "125 pathways" after the catalogue has grown to 130.
 *
 * REVIEW. While no registered professional has reviewed the page, it shows
 * no review banner at all (the "What is still to be checked" section and the
 * FAQ say where things stand, without a stark notice at the top). Once the
 * 'review' block in methodology.json is filled in and set to "reviewed" (with
 * a name and a date), a notice at the top names the reviewer. A review applies
 * to the wording as it stood on that date, so a change to the file means a new
 * review.
 */
final class YourPWR_Methodology
{
    public const SHORTCODE = 'yourpwr_methodology';

    private static bool $assetsPrinted = false;

    /** @var array<string, mixed>|false|null false = not loaded yet, null = unusable */
    private static $content = false;
    private static ?string $fileOverride = null;

    /** @var array<string, string>|null */
    private static ?array $facts = null;

    public static function register(): void
    {
        add_shortcode(self::SHORTCODE, [self::class, 'render']);
    }

    /** For tests: read the wording from another file. Pass null to reset. */
    public static function set_file(?string $file): void
    {
        self::$fileOverride = $file;
        self::$content = false;
        self::$facts = null;
    }

    /** @return array<string, mixed>|null null when the wording file is missing or unusable */
    public static function content(): ?array
    {
        if (self::$content !== false) {
            return self::$content;
        }

        $file = self::$fileOverride ?? (YOURPWR_PLUGIN_DIR . 'knowledgebase/content/methodology.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        $ok = is_array($data)
            && is_array($data['page'] ?? null)
            && is_array($data['sections'] ?? null) && $data['sections'] !== []
            && is_array($data['review'] ?? null);

        if (!$ok && class_exists('YourPWR_Logger')) {
            YourPWR_Logger::log('methodology.content_unusable', ['file' => basename($file)]);
        }

        return self::$content = $ok ? $data : null;
    }

    public static function render($atts = []): string
    {
        $content = self::content();

        if ($content === null) {
            return '<p class="pwb-method-empty">This page is not available right now. Please check back later.</p>';
        }

        $html = self::assets();
        $html .= self::body($content);
        $html .= YourPWR_Lite_Support::powered_by_html();

        return $html;
    }

    /**
     * The same page as a pop-up, for the quiz's welcome page: a button opens
     * it over the quiz and closing it returns to exactly where the person
     * was, so nobody leaves the assessment to read how it works. It carries
     * its own content, so no separate page needs to be set up. Returns the
     * button's target and its script; '' when the wording file is unusable
     * (the welcome page then shows no link at all, never a dead one).
     */
    public static function render_modal(): string
    {
        $markup = self::modal_markup();

        return $markup === '' ? '' : $markup . YourPWR_Assets::script(self::modal_js(), ['id' => 'pwb-method-dialog-behaviour']);
    }

    /** The dialog itself (no script): print it with YourPWR_Output::html() and the script with modal_js(). */
    public static function modal_markup(): string
    {
        $content = self::content();

        if ($content === null) {
            return '';
        }

        return '<dialog class="pwb-method-dialog" id="pwbMethodDialog" aria-labelledby="pwbMethodTitle">'
            . '<div class="pwb-method-dialog-bar"><button type="button" class="pwb-method-close" data-pwb-method-close>Close</button></div>'
            . '<div class="pwb-method-dialog-body">' . self::body($content)
            . '<p class="pwb-method-dialog-return"><button type="button" class="next" data-pwb-method-close>Back to the assessment</button></p></div>'
            . '</dialog>';
    }

    /** The script that opens and closes the dialog. */
    public static function modal_js(): string
    {
        return '(function(){var d=document.getElementById("pwbMethodDialog");if(!d){return;}'
            . 'function openIt(){if(typeof d.showModal==="function"){d.showModal();}else{d.setAttribute("open","");}d.scrollTop=0;}'
            . 'function closeIt(){if(typeof d.close==="function"){d.close();}else{d.removeAttribute("open");}}'
            . 'document.querySelectorAll("[data-pwb-method-open]").forEach(function(b){b.addEventListener("click",openIt);});'
            . 'd.querySelectorAll("[data-pwb-method-close]").forEach(function(b){b.addEventListener("click",closeIt);});'
            . 'd.addEventListener("click",function(e){if(e.target===d){closeIt();}});'
            . '})();';
    }

    /** The page itself, without the stylesheet link or the footer. */
    private static function body(array $content): string
    {
        $facts = self::facts();
        $page = $content['page'];

        $html = '<div class="theme-green pwb-method">';

        $html .= '<header class="pwb-method-head">';
        $html .= '<h1 class="pwb-method-title" id="pwbMethodTitle">' . self::text((string) ($page['title'] ?? ''), $facts) . '</h1>';

        if (!empty($page['lede'])) {
            $html .= '<p class="pwb-method-lede">' . self::text((string) $page['lede'], $facts) . '</p>';
        }

        $html .= '</header>';
        $html .= self::review_notice($content['review']);

        // A short contents list, so a long page is easy to move around.
        $toc = '';
        foreach ($content['sections'] as $section) {
            if (!empty($section['id']) && !empty($section['title'])) {
                $toc .= '<li><a href="#pwb-method-' . esc_attr((string) $section['id']) . '">' . self::text((string) $section['title'], $facts) . '</a></li>';
            }
        }

        if (!empty($content['appendix']['title'])) {
            $toc .= '<li><a href="#pwb-method-appendix">' . self::text((string) $content['appendix']['title'], $facts) . '</a></li>';
        }

        if ($toc !== '') {
            $html .= '<nav class="pwb-method-toc" aria-label="On this page"><ul>' . $toc . '</ul></nav>';
        }

        foreach ($content['sections'] as $section) {
            $html .= self::render_section($section, $facts);
        }

        if (!empty($content['appendix']) && is_array($content['appendix'])) {
            $html .= self::render_appendix($content['appendix'], $facts);
        }

        return $html . '</div>';
    }

    // ------------------------------------------------------------------
    // The review notice
    // ------------------------------------------------------------------

    private static function review_notice(array $review): string
    {
        if (self::is_reviewed($review)) {
            $who = trim((string) $review['reviewer_name']);
            $role = trim((string) ($review['reviewer_role'] ?? ''));
            $reg = trim((string) ($review['registration'] ?? ''));
            $scope = trim((string) ($review['scope'] ?? ''));
            $version = trim((string) ($review['reviewed_plugin_version'] ?? ''));

            $line = 'Reviewed by ' . $who;
            $line .= $role !== '' ? ', ' . $role : '';
            $line .= $reg !== '' ? ' (' . $reg . ')' : '';
            $line .= ' on ' . self::review_date((string) $review['review_date']) . '.';

            $extra = '';
            if ($scope !== '') {
                $extra .= '<p>' . esc_html($scope) . '</p>';
            }

            if ($version !== '') {
                $extra .= '<p>This review applies to the wording in plugin version ' . esc_html($version) . '.</p>';
            }

            return '<aside class="pwb-method-review pwb-method-review--done" role="note"><p class="pwb-method-review-title">'
                . esc_html($line) . '</p>' . $extra . '</aside>' . self::feedback_prompt();
        }

        // Not reviewed yet: no banner. Where the feedback form is part of the plugin (Pro), a
        // gentle invitation to comment is shown; elsewhere (Lite) nothing is shown.
        return self::feedback_prompt();
    }

    /** The "Give feedback" box. Empty where the feedback form is not part of the plugin (the Lite build). */
    private static function feedback_prompt(): string
    {

        return '';
    }

    /** True only when the review is marked done AND a name and a real date are given. */
    public static function is_reviewed(array $review): bool
    {
        return ($review['status'] ?? '') === 'reviewed'
            && trim((string) ($review['reviewer_name'] ?? '')) !== ''
            && strtotime((string) ($review['review_date'] ?? '')) !== false
            && trim((string) ($review['review_date'] ?? '')) !== '';
    }

    private static function review_date(string $date): string
    {
        $ts = strtotime($date);

        return $ts === false ? $date : gmdate('j F Y', $ts);
    }

    // ------------------------------------------------------------------
    // Sections
    // ------------------------------------------------------------------

    private static function render_section(array $section, array $facts): string
    {
        $id = esc_attr((string) ($section['id'] ?? ''));

        $out = '<section class="pwb-method-section" id="pwb-method-' . $id . '">';
        $out .= '<h2 class="pwb-method-h2">' . self::text((string) ($section['title'] ?? ''), $facts) . '</h2>';
        $out .= self::paragraphs($section['paragraphs'] ?? [], $facts);

        if (!empty($section['steps']) && is_array($section['steps'])) {
            $out .= '<ol class="pwb-method-steps">';
            foreach ($section['steps'] as $step) {
                $out .= '<li class="pwb-method-step"><h3 class="pwb-method-h3">' . self::text((string) ($step['title'] ?? ''), $facts) . '</h3>'
                    . '<p>' . self::text((string) ($step['text'] ?? ''), $facts) . '</p></li>';
            }
            $out .= '</ol>';
        }

        $out .= self::bullets($section['bullets'] ?? [], $facts);

        foreach ((array) ($section['blocks'] ?? []) as $block) {
            $out .= '<div class="pwb-method-block"><h3 class="pwb-method-h3">' . self::text((string) ($block['title'] ?? ''), $facts) . '</h3>'
                . self::paragraphs($block['paragraphs'] ?? [], $facts)
                . self::bullets($block['bullets'] ?? [], $facts) . '</div>';
        }

        $out .= self::paragraphs($section['paragraphs_after'] ?? [], $facts);

        return $out . '</section>';
    }

    private static function render_appendix(array $appendix, array $facts): string
    {
        $out = '<section class="pwb-method-section pwb-method-appendix" id="pwb-method-appendix">';
        $out .= '<h2 class="pwb-method-h2">' . self::text((string) ($appendix['title'] ?? ''), $facts) . '</h2>';

        if (!empty($appendix['intro'])) {
            $out .= '<p>' . self::text((string) $appendix['intro'], $facts) . '</p>';
        }

        foreach ((array) ($appendix['blocks'] ?? []) as $block) {
            $out .= '<div class="pwb-method-block"><h3 class="pwb-method-h3">' . self::text((string) ($block['title'] ?? ''), $facts) . '</h3>'
                . self::paragraphs($block['paragraphs'] ?? [], $facts)
                . self::bullets($block['bullets'] ?? [], $facts);

            $out .= '</div>';
        }

        return $out . '</section>';
    }

    private static function paragraphs($items, array $facts): string
    {
        $out = '';
        foreach ((array) $items as $p) {
            $out .= '<p>' . self::text((string) $p, $facts) . '</p>';
        }

        return $out;
    }

    private static function bullets($items, array $facts): string
    {
        if (!is_array($items) || $items === []) {
            return '';
        }

        $out = '<ul class="pwb-method-list">';
        foreach ($items as $item) {
            $out .= '<li>' . self::text((string) $item, $facts) . '</li>';
        }

        return $out . '</ul>';
    }

    // ------------------------------------------------------------------
    // Figures
    // ------------------------------------------------------------------

    /** Fill the {tokens} in a piece of wording and make it safe to print. */
    public static function text(string $text, array $facts): string
    {
        return esc_html(self::fill($text, $facts));
    }

    /** @param array<string, string> $facts */
    public static function fill(string $text, array $facts): string
    {
        return preg_replace_callback(
            '/\{([A-Za-z]+)\}/',
            static fn (array $m): string => $facts[$m[1]] ?? $m[0],
            $text
        ) ?? $text;
    }

    /**
     * Every figure the wording may use, worked out from the plugin's own data.
     *
     * @return array<string, string>
     */
    public static function facts(): array
    {
        if (self::$facts !== null) {
            return self::$facts;
        }

        $cacheKey = 'yourpwr_methodology_facts_' . md5((defined('YOURPWR_PLUGIN_VERSION') ? YOURPWR_PLUGIN_VERSION : '') . '|' . PwrScore::SCALE_VERSION);

        if (self::$fileOverride === null && function_exists('get_transient')) {
            $cached = get_transient($cacheKey);
            if (is_array($cached) && $cached !== []) {
                return self::$facts = $cached;
            }
        }

        $facts = self::compute_facts();

        if (self::$fileOverride === null && function_exists('set_transient') && $facts !== []) {
            set_transient($cacheKey, $facts, DAY_IN_SECONDS);
        }

        return self::$facts = $facts;
    }

    /** @return array<string, string> */
    private static function compute_facts(): array
    {
        $kb = YOURPWR_PLUGIN_DIR . 'knowledgebase';
        $fmt = static fn (int $n): string => function_exists('number_format_i18n') ? number_format_i18n($n) : number_format($n);
        $read = static function (string $rel) use ($kb): array {
            $file = $kb . '/' . $rel;
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

            return is_array($data) ? $data : [];
        };

        $facts = [
            'ceiling' => rtrim(rtrim(number_format(PwrScore::POINTS_CEILING, 2, '.', ''), '0'), '.'),
            'scaleVersion' => (string) PwrScore::SCALE_VERSION,
            'pluginVersion' => defined('YOURPWR_PLUGIN_VERSION') ? (string) YOURPWR_PLUGIN_VERSION : '',
        ];

        try {
            $stats = ScopeStats::compute($kb);
        } catch (\Throwable $e) {
            $stats = [];
        }

        foreach (['questions', 'sections', 'bodySystems', 'mechanisms', 'bioactives', 'nutrients', 'foods'] as $key) {
            if (isset($stats[$key])) {
                $facts[$key] = $fmt((int) $stats[$key]);
            }
        }

        $systems = $read('taxonomy/body-systems.json')['bodySystems'] ?? [];
        $names = array_values(array_filter(array_map(static fn ($s) => (string) ($s['name'] ?? ''), $systems)));
        if ($names !== []) {
            $last = array_pop($names);
            // Semicolons, because one name (Skin, Hair & Nails) has commas of its own.
            $facts['bodySystemNames'] = $names === [] ? $last : implode('; ', $names) . '; and ' . $last;
        }

        $mechanisms = $read('taxonomy/mechanisms.json')['mechanisms'] ?? [];
        $grades = ['High' => 0, 'Moderate' => 0, 'Low' => 0];
        $sources = [];
        $cited = 0;

        foreach ($mechanisms as $m) {
            $g = (string) ($m['evidence'] ?? '');
            if (isset($grades[$g])) {
                $grades[$g]++;
            }

            $s = (string) ($m['evidenceSource'] ?? '');
            if ($s !== '') {
                $sources[$s] = ($sources[$s] ?? 0) + 1;
            }

            foreach ((array) ($m['citations'] ?? []) as $c) {
                if (!empty($c['title']) && !empty($c['url'])) {
                    $cited++;
                    break;
                }
            }
        }

        $facts['evHigh'] = $fmt($grades['High']);
        $facts['evModerate'] = $fmt($grades['Moderate']);
        $facts['evLow'] = $fmt($grades['Low']);
        $facts['mechCitations'] = $fmt($cited);
        $facts['citedPhrase'] = $mechanisms !== [] && $cited === count($mechanisms)
            ? 'Every pathway also lists'
            : $fmt($cited) . ' of the ' . $fmt(count($mechanisms)) . ' pathways also list';

        // Only the bodies behind more than one pathway: a one-off (a single journal) is not an "authority".
        arsort($sources);
        $sourceNames = array_keys(array_filter($sources, static fn (int $n): bool => $n > 1));
        if ($sourceNames !== []) {
            $last = array_pop($sourceNames);
            $facts['evidenceSources'] = $sourceNames === [] ? $last : implode(', ', $sourceNames) . ' and ' . $last;
        }

        $nutrition = $read('taxonomy/food-nutrition-facts.json');
        $foodIds = array_column($read('taxonomy/foods.json')['foods'] ?? [], 'id');
        $withFacts = array_intersect(array_keys((array) ($nutrition['facts'] ?? [])), $foodIds);
        $facts['nutritionFoods'] = $fmt(count($withFacts));
        $facts['nutritionVersion'] = (string) ($nutrition['version'] ?? '');

        return $facts;
    }

    // ------------------------------------------------------------------
    // Assets
    // ------------------------------------------------------------------

    private static function assets(): string
    {
        if (self::$assetsPrinted) {
            return '';
        }

        self::$assetsPrinted = true;

        $assetsUrl = defined('YOURPWR_ASSETS_BASE_URL') ? YOURPWR_ASSETS_BASE_URL : '';
        $assetsVersion = function_exists('yourpwr_assets_version') ? yourpwr_assets_version() : '1';

        return $assetsUrl !== ''
            ? YourPWR_Assets::stylesheet('yourpwr-pwb', $assetsUrl . '/css/pwb.css', (string) $assetsVersion)
            : '';
    }
}
