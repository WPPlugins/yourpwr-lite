<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Draws the body-system, pathway and compound pages and their three hubs (see YourPWR_Reference_Pages for the
 * addresses, search details and sitemap, and YourPWR_Reference_Data for where every fact comes from).
 *
 * Wording rules for everything printed here:
 *  - it explains how food and the body connect, in general terms; it never says a food treats, prevents or
 *    cures anything, and never promises an effect on the reader;
 *  - drafted wording that still has a "check" note against it (copy.json) is shown to administrators only,
 *    highlighted, and never to a visitor;
 *  - an empty section is left out rather than shown with a stand-in line.
 */
final class YourPWR_Reference_Render
{
    /** Drafted items on the page being drawn that still need a look (administrators see a count). */
    private static int $flagged = 0;

    // ------------------------------------------------------------------
    // Entry point
    // ------------------------------------------------------------------

    /**
     * @param array{kind:string,hub:bool,slug:string,data:?array} $cur
     */
    public static function page(array $cur): string
    {
        $parts = self::parts($cur);

        return YourPWR_Assets::css_file('reference-pages') . $parts['body'] . ($parts['js'] !== '' ? wp_get_inline_script_tag($parts['js']) : '');
    }

    /**
     * Prints the page where it is called: the style and script through WordPress's printing functions, the
     * body (markup built above, every value escaped as it was put in) through YourPWR_Output::html().
     *
     * @param array{kind:string,hub:bool,slug:string,data:?array} $cur
     */
    public static function output(array $cur): void
    {
        $parts = self::parts($cur);

        YourPWR_Assets::print_css_file('reference-pages');
        YourPWR_Output::html($parts['body']);

        if ($parts['js'] !== '') {
            wp_print_inline_script_tag($parts['js']);
        }
    }

    /**
     * @param array{kind:string,hub:bool,slug:string,data:?array} $cur
     * @return array{body: string, js: string}
     */
    private static function parts(array $cur): array
    {
        self::$flagged = 0;

        if ($cur['hub']) {
            $html = match ($cur['kind']) {
                'system'  => self::hub_systems(),
                'pathway' => self::hub_pathways(),
                default   => self::hub_compounds(),
            };
        } elseif ($cur['kind'] === 'system') {
            $html = self::system((array) $cur['data']);
        } elseif ($cur['kind'] === 'pathway') {
            $html = self::pathway((array) $cur['data']);
        } else {
            $html = self::compound((array) $cur['data']);
        }

        return ['body' => self::admin_strip() . $html, 'js' => $cur['hub'] && $cur['kind'] !== 'system' ? self::hub_js() : ''];
    }

    // ------------------------------------------------------------------
    // Small pieces
    // ------------------------------------------------------------------

    private static function h(string $s): string
    {
        return esc_html($s);
    }

    private static function is_admin_viewer(): bool
    {
        return function_exists('current_user_can') && current_user_can('manage_options');
    }

    private static function quiz_url(): string
    {
        return (string) apply_filters('yourpwr_reference_quiz_url', home_url('/yourpwr/quiz/'));
    }

    /** The small "opens in a new tab" mark, with a text alternative for screen readers. */
    private static function ext(): string
    {
        return '<svg class="pwbr-ext" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><path d="M9 2h5v5M14 2 7.5 8.5M12 9.5V13a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h3.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="pwbr-sr"> (opens in a new tab)</span>';
    }

    /** A link to something outside the page's own section of the site, opening in a new tab. */
    private static function newtab_link(string $url, string $labelHtml): string
    {
        return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . $labelHtml . ' ' . self::ext() . '</a>';
    }

    private static function badge(string $evidence, bool $word = true): string
    {
        if ($evidence === '') {
            return '';
        }
        $cls = ['High' => 'high', 'Moderate' => 'mod', 'Low' => 'low'][$evidence] ?? 'mod';

        return '<span class="pwbr-badge pwbr-b-' . $cls . '">' . self::h($evidence) . ($word ? ' evidence' : '') . '</span>';
    }

    private static function crumbs(array $trail): string
    {
        $parts = ['<a href="' . esc_url(home_url('/')) . '">Home</a>'];
        $last = count($trail) - 1;
        foreach ($trail as $i => [$label, $url]) {
            $parts[] = ($i === $last || $url === '')
                ? '<span aria-current="page">' . self::h($label) . '</span>'
                : '<a href="' . esc_url($url) . '">' . self::h($label) . '</a>';
        }

        return '<nav class="pwbr-crumbs" aria-label="Breadcrumb">' . implode('<i>/</i>', $parts) . '</nav>';
    }

    /**
     * One drafted field as a paragraph. Wording with a "check" note against it is shown to administrators
     * only, highlighted; a visitor gets nothing for it.
     *
     * @param string $tag wrapping tag
     */
    private static function field(string $kind, string $id, string $field, string $tag = 'p', string $class = ''): string
    {
        $f = YourPWR_Reference_Data::copy_field($kind, $id, $field);
        if ($f['text'] === '') {
            return '';
        }
        $open = '<' . $tag . ($class !== '' ? ' class="' . esc_attr($class) . '"' : '') . '>';
        $close = '</' . $tag . '>';

        if ($f['check'] === '') {
            return $open . self::h($f['text']) . $close;
        }

        return self::flag($open . self::h($f['text']) . $close, $f['check']);
    }

    /**
     * Drafted wording that still needs a check, wrapped for the administrators who may see it. A visitor
     * gets '' so nothing unchecked reaches the page they see.
     */
    private static function flag(string $html, string $note): string
    {
        if (!self::is_admin_viewer()) {
            return '';
        }
        self::$flagged++;

        return '<div class="pwbr-check"><b>Needs a check</b> <span>(only administrators see this)</span><div>' . $html . '</div><p>' . self::h($note) . '</p></div>';
    }

    private static function admin_strip(): string
    {
        if (self::$flagged < 1 || !self::is_admin_viewer()) {
            return '';
        }

        return '<div class="pwbr-adminstrip" role="note">' . self::h(sprintf(
            /* translators: %d: how many drafted items on this page still need a check. */
            _n('%d drafted item on this page still needs a check. Only administrators can see it, and it is highlighted below.', '%d drafted items on this page still need a check. Only administrators can see them, and they are highlighted below.', self::$flagged, 'yourpwr-lite'),
            self::$flagged
        )) . '</div>';
    }

    /** "A, B and C" */
    private static function human_list(array $items): string
    {
        $items = array_values(array_filter(array_map('strval', $items)));
        $n = count($items);
        if ($n === 0) {
            return '';
        }
        if ($n === 1) {
            return $items[0];
        }

        return implode(', ', array_slice($items, 0, $n - 1)) . ' and ' . $items[$n - 1];
    }

    /** @return string[] */
    private static function names(array $rows, int $limit): array
    {
        return array_slice(array_map(static fn ($r) => (string) $r['name'], $rows), 0, $limit);
    }

    private static function ucfirst(string $s): string
    {
        return $s === '' ? '' : strtoupper(substr($s, 0, 1)) . substr($s, 1);
    }

    private static function cta(string $heading, string $text): string
    {
        return '<div class="pwbr-cta"><div class="pwbr-kick">Your results</div><h2>' . self::h($heading) . '</h2><p>' . self::h($text) . '</p>'
            . '<a class="pwbr-btn" href="' . esc_url(self::quiz_url()) . '">Take the quiz</a><small>Free. About ten minutes.</small></div>';
    }

    /**
     * Where the matching Evidence Library page is, and the label for it ('' when the site has none).
     *
     * @return array{url:string}
     */
    private static function library_link(string $kind, string $id, string $name): array
    {
        if (!class_exists('YourPWR_Settings') || !class_exists('YourPWR_Evidence_Guide')) {
            return ['url' => ''];
        }
        $library = YourPWR_Settings::evidence_library_url();
        if ($library === '') {
            return ['url' => ''];
        }

        $url = $kind === 'system'
            ? YourPWR_Evidence_Guide::system_url_for($library, $name)
            : YourPWR_Settings::evidence_entry_url($id);

        return ['url' => $url !== '' ? $url : $library];
    }

    /** @param list<array<string,mixed>> $citations */
    private static function sources(array $citations, string $kind, string $id, string $name, string $evidence, string $source, string $lede = ''): string
    {
        $guideExists = class_exists('YourPWR_Evidence_Guide');
        $items = '';
        foreach ($citations as $c) {
            $title = trim((string) ($c['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $url = (string) ($c['url'] ?? '');
            $meta = [];
            if (!empty($c['publication'])) {
                $meta[] = (string) $c['publication'];
            }
            if (!empty($c['year'])) {
                $meta[] = (string) $c['year'];
            }
            $type = $guideExists ? YourPWR_Evidence_Guide::source_type($c) : '';
            $doi = $guideExists ? YourPWR_Evidence_Guide::source_doi($c) : '';

            $items .= '<li><div class="pwbr-cite-main">'
                . ($url !== '' ? '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . self::h($title) . ' ' . self::ext() . '</a>' : self::h($title))
                . ($meta ? '<small>' . self::h(implode(', ', $meta)) . '</small>' : '')
                . '</div>'
                . ($type !== '' ? '<span class="pwbr-tag">' . self::h($type) . '</span>' : '')
                . ($doi !== '' ? '<a class="pwbr-doi" href="' . esc_url($doi) . '" target="_blank" rel="noopener noreferrer">DOI ' . self::ext() . '</a>' : '')
                . '</li>';
        }

        $mix = $guideExists ? YourPWR_Evidence_Guide::evidence_mix($citations) : '';
        $checked = $guideExists ? YourPWR_Evidence_Guide::format_date(YourPWR_Evidence_Guide::meta()['sourcesChecked']) : '';
        $link = self::library_link($kind, $id, $name);
        $method = class_exists('YourPWR_Settings') ? YourPWR_Settings::evidence_method_url() : '';

        $intro = $lede !== '' ? '<p class="pwbr-lede">' . self::h($lede) . '</p>' : '';
        if ($evidence !== '') {
            $intro = '<p class="pwbr-lede">Research strength: ' . self::badge($evidence, false) . '.'
                . ($source !== '' ? ' The rating draws on ' . self::h($source) . '.' : '') . '</p>';
        }

        $html = '<section class="pwbr-card" id="evidence"><h2>Evidence and sources</h2>' . $intro
            . ($mix !== '' ? '<p>' . self::h($mix) . '</p>' : '')
            . ($items !== '' ? '<ul class="pwbr-cites">' . $items . '</ul>' : ($lede === '' ? '<p>The sources behind this page are listed in the Evidence Library.</p>' : ''))
            . ($checked !== '' ? '<p class="pwbr-note">Source links last checked on ' . self::h($checked) . '.</p>' : '');

        $links = '';
        if ($link['url'] !== '') {
            $links .= '<a class="pwbr-btn pwbr-btn-ghost" href="' . esc_url($link['url']) . '" target="_blank" rel="noopener noreferrer">See this in the Evidence Library ' . self::ext() . '</a>';
        }
        if ($method !== '') {
            $links .= '<a class="pwbr-link" href="' . esc_url($method) . '" target="_blank" rel="noopener noreferrer">How research strength is rated ' . self::ext() . '</a>';
        }
        if ($links !== '') {
            $html .= '<div class="pwbr-actions">' . $links . '</div>';
        }

        $feedback = class_exists('YourPWR_Settings') ? YourPWR_Settings::evidence_feedback_link($name) : '';
        if ($feedback !== '') {
            $html .= '<p class="pwbr-note"><a href="' . esc_url($feedback) . '">Spot an error? Tell us.</a></p>';
        }

        return $html . '<p class="pwbr-note">This page is general information about food and wellbeing. It is not medical advice and does not replace advice from your doctor or dietitian.</p></section>';
    }

    /** Strength bars for foods. */
    private static function food_bars(array $foods): string
    {
        $html = '<ul class="pwbr-foods">';
        foreach ($foods as $f) {
            $pct = max(10, min(100, (int) $f['strength'] * 20));
            $name = $f['url'] !== '' ? self::newtab_link($f['url'], self::h($f['name'])) : '<span>' . self::h($f['name']) . '</span>';
            $html .= '<li>' . $name . '<small>' . self::h($f['group']) . '</small>'
                . '<div class="pwbr-bar" aria-hidden="true"><i style="width:' . $pct . '%"></i></div>'
                . '<b>' . self::h($f['word']) . '</b></li>';
        }

        return $html . '</ul>';
    }

    private static function chips(array $rows, string $kind, string $suffix = ''): string
    {
        $html = '<ul class="pwbr-chips">';
        foreach ($rows as $r) {
            $url = YourPWR_Reference_Pages::url($kind, (string) $r['slug']);
            $html .= '<li><a href="' . esc_url($url) . '">' . self::h((string) $r['name']) . '</a></li>';
        }

        return $html . $suffix . '</ul>';
    }

    private static function toc(array $items): string
    {
        $html = '<nav class="pwbr-card pwbr-toc" aria-label="On this page"><div class="pwbr-kick">On this page</div>';
        foreach ($items as [$id, $label]) {
            $html .= '<a href="#' . esc_attr($id) . '">' . self::h($label) . '</a>';
        }

        return $html . '</nav>';
    }

    private static function wrap(string $hero, string $main, string $aside, string $class): string
    {
        return '<main id="main" class="pwbr ' . esc_attr($class) . '">' . $hero
            . '<div class="pwbr-wrap pwbr-body"><div class="pwbr-main">' . $main . '</div><aside class="pwbr-side">' . $aside . '</aside></div></main>';
    }

    // ------------------------------------------------------------------
    // Body system page
    // ------------------------------------------------------------------

    /** The compounds that appear most often among a system's strongest pathways. */
    private static function system_compounds(array $system, int $limit): array
    {
        $count = [];
        $index = YourPWR_Reference_Data::index();
        foreach (array_slice((array) $system['pathways'], 0, 6) as $p) {
            foreach ((array) ($index['pathways'][$p['id']]['compounds'] ?? []) as [$cid, $st]) {
                if ((int) $st >= YourPWR_Reference_Data::STRONG) {
                    $count[(string) $cid] = ($count[(string) $cid] ?? 0) + 1;
                }
            }
        }
        arsort($count);

        $out = [];
        foreach (array_keys($count) as $cid) {
            $out[] = ['id' => $cid, 'name' => YourPWR_Reference_Data::name_of('compound', $cid), 'slug' => YourPWR_Reference_Data::slug_of('compound', $cid)];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private static function system(array $s): string
    {
        $id = (string) $s['id'];
        $systems = YourPWR_Reference_Data::systems();
        $total = count($systems);
        $pathways = (array) $s['pathways'];
        $foods = YourPWR_Reference_Data::foods_of((array) $s['foods'], 12);
        $intro = YourPWR_Reference_Data::copy_field('system', $id, 'intro')['text'];
        if ($intro === '') {
            $intro = (string) $s['description'];
        }

        $gradeBits = [];
        foreach (YourPWR_Reference_Data::GRADES as $g) {
            if (!empty($s['grades'][$g])) {
                $gradeBits[] = (int) $s['grades'][$g] . ' ' . $g;
            }
        }

        // Hero
        $hero = '<section class="pwbr-hero"><div class="pwbr-wrap pwbr-hero-in"><div class="pwbr-hero-copy">'
            . self::crumbs([['Body systems', YourPWR_Reference_Pages::hub_url('system')], [(string) $s['name'], '']])
            . '<div class="pwbr-kick">Body system ' . (int) $s['n'] . ' of ' . $total . '</div>'
            . '<h1>' . self::h((string) $s['name']) . '</h1>'
            . '<p class="pwbr-lead">' . self::h($intro) . '</p>'
            . '<div class="pwbr-actions"><a class="pwbr-btn" href="' . esc_url(self::quiz_url()) . '">See how you score for this system</a>'
            . '<a class="pwbr-link" href="#evidence">Jump to the evidence</a></div>'
            . '</div></div></section>';

        $facts = '<div class="pwbr-facts"><div class="pwbr-wrap">'
            . '<div><b>' . count($pathways) . '</b><span>pathways behind this system</span></div>'
            . ($gradeBits ? '<div><b>' . self::h(implode(' · ', $gradeBits)) . '</b><span>evidence ratings across its pathways</span></div>' : '')
            . ($s['source'] !== '' ? '<div><b>' . self::h((string) $s['source']) . '</b><span>main evidence source</span></div>' : '')
            . '</div></div>';

        // How food reaches this system
        $compounds = self::system_compounds($s, 3);
        $chain = '<div class="pwbr-chain" role="list">'
            . '<div role="listitem"><small>1. Foods</small><b>' . self::h(self::human_list(self::names($foods, 3))) . '</b></div><i aria-hidden="true">&rarr;</i>'
            . '<div role="listitem"><small>2. Compounds</small><b>' . self::h($compounds ? self::human_list(array_column($compounds, 'name')) : 'Plant compounds and nutrients') . '</b></div><i aria-hidden="true">&rarr;</i>'
            . '<div role="listitem"><small>3. Pathways</small><b>' . self::h(self::human_list(self::names($pathways, 2))) . '</b></div><i aria-hidden="true">&rarr;</i>'
            . '<div role="listitem"><small>4. System</small><b>' . self::h((string) $s['name']) . '</b></div></div>';
        // What the system is (drafted from the site owner's own texts, shown only once checked)
        $what = self::field('system', $id, 'what', 'p', 'pwbr-lede');
        $parts = YourPWR_Reference_Data::copy_list('system', $id, 'parts');
        $partsHtml = '';
        if ($parts['items']) {
            $partsList = '<h3>Main parts</h3><ul class="pwbr-parts">' . implode('', array_map(static fn ($t) => '<li>' . self::h($t) . '</li>', $parts['items'])) . '</ul>';
            $partsHtml = $parts['check'] === '' ? $partsList : self::flag($partsList, $parts['check']);
        }
        $whatTitle = YourPWR_Reference_Data::copy_field('system', $id, 'whatTitle')['text'];
        $whatBlock = ($what . $partsHtml) !== ''
            ? '<section class="pwbr-card" id="what"><h2>' . self::h($whatTitle !== '' ? $whatTitle : 'About this system') . '</h2>' . $what . $partsHtml . '</section>'
            : '';

        $how = self::field('system', $id, 'how', 'p', 'pwbr-lede');
        $main = $whatBlock . '<section class="pwbr-card" id="how"><h2>How food reaches this system</h2>' . $how . $chain . '</section>';

        // Pathways
        $cards = '';
        $rows = '';
        foreach ($pathways as $i => $p) {
            $row = YourPWR_Reference_Data::index()['pathways'][$p['id']] ?? [];
            $plain = (string) ($row['plain'] ?? '');
            $url = YourPWR_Reference_Pages::url('pathway', (string) $p['slug']);
            if ($i < 3) {
                $cards .= '<a class="pwbr-pcard" href="' . esc_url($url) . '"><span class="pwbr-pcard-top"><b>' . self::h((string) $p['name']) . '</b>' . self::badge((string) $p['evidence']) . '</span>'
                    . ($plain !== '' ? '<span class="pwbr-pcard-text">' . self::h($plain) . '</span>' : '')
                    . '<span class="pwbr-more">Read about this pathway &rarr;</span></a>';
            } else {
                $rows .= '<li><a href="' . esc_url($url) . '">' . self::h((string) $p['name']) . '</a>' . self::badge((string) $p['evidence'], false) . '</li>';
            }
        }
        if ($cards !== '') {
            $main .= '<section class="pwbr-card" id="pathways"><h2>The ' . count($pathways) . ' pathways in this system</h2>'
                . '<p class="pwbr-lede">Each pathway is one way food can support this part of the body. They are listed with the one that matters most to this system first.</p>'
                . '<div class="pwbr-pcards">' . $cards . '</div>'
                . ($rows !== '' ? '<ul class="pwbr-prows">' . $rows . '</ul>' : '') . '</section>';
        }

        // Foods
        if ($foods) {
            $chipHtml = '<ul class="pwbr-chips">';
            foreach ($foods as $f) {
                $n = (int) ($s['foods'][array_search($f['id'], array_column($s['foods'], 0), true)][1] ?? 0);
                $label = self::h($f['name']);
                $chipHtml .= '<li>' . ($f['url'] !== '' ? self::newtab_link($f['url'], $label) : '<span>' . $label . '</span>')
                    . ($n > 0 ? '<small>' . $n . ' of ' . count($pathways) . '</small>' : '') . '</li>';
            }
            $chipHtml .= '</ul>';
            $main .= '<section class="pwbr-card" id="foods"><h2>Foods that reach several of these pathways</h2>'
                . '<p class="pwbr-lede">These foods are strongly linked to more than one of the pathways above. The figure shows how many.</p>'
                . $chipHtml
                . '<p class="pwbr-note">Based on curated food-to-pathway links. A strong link means the food is a good source of what the pathway draws on. It is not a promise of any effect on you.</p></section>';
        }

        // Small changes (drafted, shown only once checked)
        $tips = YourPWR_Reference_Data::copy_list('system', $id, 'tips');
        if ($tips['items']) {
            $list = '<ul class="pwbr-tips">' . implode('', array_map(static fn ($t) => '<li>' . self::h($t) . '</li>', $tips['items'])) . '</ul>';
            $block = $tips['check'] === '' ? $list : self::flag($list, $tips['check']);
            if ($block !== '') {
                $main .= '<section class="pwbr-card" id="tips"><h2>Small changes that suit this system</h2>' . $block . '</section>';
            }
        }

        $main .= self::sources([], 'system', $id, (string) $s['name'], '', '', 'Every pathway on this page shows how strong its research is and links to the studies behind it.'
            . ($s['source'] !== '' ? ' Most of the ratings in this system draw on ' . $s['source'] . '.' : ''));

        // Aside
        $toc = $whatBlock !== '' ? [['what', $whatTitle !== '' ? $whatTitle : 'About this system']] : [];
        $toc[] = ['how', 'How food reaches this system'];
        if ($cards !== '') {
            $toc[] = ['pathways', 'The pathways'];
        }
        if ($foods) {
            $toc[] = ['foods', 'Foods that can help'];
        }
        if (isset($block) && $block !== '') {
            $toc[] = ['tips', 'Small changes'];
        }
        $toc[] = ['evidence', 'Evidence and sources'];

        $others = '';
        foreach ($systems as $slug => $o) {
            if ($slug !== $s['slug']) {
                $others .= '<a href="' . esc_url(YourPWR_Reference_Pages::url('system', (string) $slug)) . '">' . self::h((string) $o['name']) . '</a>';
            }
        }
        $aside = self::toc($toc)
            . self::cta('How does your ' . strtolower((string) $s['name']) . ' score?', 'A short quiz shows which of these pathways matter most for you, and the foods that cover the most between them.')
            . '<nav class="pwbr-card pwbr-others" aria-label="Other body systems"><div class="pwbr-kick">Other body systems</div>' . $others
            . '<a href="' . esc_url(YourPWR_Reference_Pages::hub_url('system')) . '"><b>All ten body systems</b></a></nav>';

        return self::wrap($hero . $facts, $main, $aside, 'pwbr-system');
    }

    // ------------------------------------------------------------------
    // Pathway page
    // ------------------------------------------------------------------

    /** The sentence that says how food connects to a pathway, built only from the data. */
    private static function diet_line(array $p, array $foods): string
    {
        $parts = [];
        if ($p['foodCount'] > 0 && $foods) {
            $groups = [];
            foreach ($foods as $f) {
                if ($f['group'] !== '' && !in_array($f['group'], $groups, true)) {
                    $groups[] = $f['group'];
                }
            }
            $s = number_format_i18n((int) $p['foodCount']) . ' foods in the database behind this site\'s reports are linked to this pathway'
                . ($p['strongFoods'] > 0 ? ', ' . number_format_i18n((int) $p['strongFoods']) . ' of them strongly' : '')
                . '. The strongest links are ' . self::human_list(self::names($foods, 4)) . '.';
            if (count($groups) > 1) {
                $s .= ' They come from groups such as ' . strtolower(self::human_list(array_slice($groups, 0, 3))) . '.';
            }
            $parts[] = $s;
        }
        if ($p['compounds']) {
            $parts[] = 'They act mainly through compounds such as ' . self::human_list(self::names($p['compounds'], 3)) . '.';
        }
        if ($p['nutrients']) {
            $parts[] = ($p['foodCount'] > 0 ? 'The pathway also' : 'The pathway') . ' draws on nutrients such as ' . self::human_list(self::names($p['nutrients'], 4)) . '.';
        }

        return implode(' ', $parts);
    }

    private static function pathway(array $p): string
    {
        $id = (string) $p['id'];
        $foods = YourPWR_Reference_Data::foods_of((array) $p['foods'], 8);
        $home = $p['systems'][0] ?? null;

        $trail = [['Pathways', YourPWR_Reference_Pages::hub_url('pathway')]];
        if ($home !== null) {
            $trail = [['Body systems', YourPWR_Reference_Pages::hub_url('system')], [(string) $home['name'], YourPWR_Reference_Pages::url('system', (string) $home['slug'])]];
        }
        $trail[] = [(string) $p['name'], ''];

        $partOf = '';
        foreach ($p['systems'] as $sys) {
            $partOf .= '<a class="pwbr-pill" href="' . esc_url(YourPWR_Reference_Pages::url('system', (string) $sys['slug'])) . '">' . self::h((string) $sys['name']) . '</a>';
        }

        $hero = '<section class="pwbr-hero"><div class="pwbr-wrap pwbr-hero-in"><div class="pwbr-hero-copy">'
            . self::crumbs($trail)
            . '<div class="pwbr-kick">Pathway</div>'
            . '<h1>' . self::h((string) $p['name']) . '</h1>'
            . ($p['plain'] !== '' ? '<p class="pwbr-lead">' . self::h((string) $p['plain']) . '</p>' : '')
            . '<div class="pwbr-badges">' . self::badge((string) $p['evidence'])
            . ($p['source'] !== '' ? '<span class="pwbr-badge pwbr-b-src">Source: ' . self::h((string) $p['source']) . '</span>' : '')
            . ($p['maturity'] !== '' ? '<span class="pwbr-badge pwbr-b-src">' . self::h((string) $p['maturity']) . '</span>' : '') . '</div>'
            . ($partOf !== '' ? '<div class="pwbr-partof"><span>Part of:</span>' . $partOf . '</div>' : '')
            . '</div></div></section>';

        // Why it matters: the curated line when there is one, otherwise the pathway's own description.
        $why = (string) $p['why'] !== '' ? (string) $p['why'] : (string) $p['description'];
        $drafted = YourPWR_Reference_Data::copy_field('pathway', $id, 'why');
        $whyHtml = '';
        if ($why !== '') {
            $whyHtml .= '<p class="pwbr-lede">' . self::h($why) . '</p>';
        }
        if ($p['why'] === '' && $drafted['text'] !== '') {
            // No curated line exists: a drafted one stands in, but only once it has been checked.
            $draftHtml = '<p class="pwbr-lede">' . self::h($drafted['text']) . '</p>';
            $whyHtml = $drafted['check'] === '' ? $draftHtml . ($p['description'] !== '' ? '<p>' . self::h((string) $p['description']) . '</p>' : '') : $whyHtml . self::flag($draftHtml, $drafted['check']);
        } elseif ($p['why'] !== '' && $p['description'] !== '' && $p['description'] !== $why) {
            $whyHtml .= '<p>' . self::h((string) $p['description']) . '</p>';
        }
        $dietLine = self::diet_line($p, $foods);
        $main = '<section class="pwbr-card" id="why"><h2>What this pathway does</h2>' . $whyHtml
            . ($dietLine !== '' ? '<div class="pwbr-soft"><div class="pwbr-kick">How diet fits in</div><p>' . self::h($dietLine) . '</p></div>' : '') . '</section>';

        $toc = [['why', 'What this pathway does']];

        if ($p['compounds']) {
            $more = $p['compoundCount'] - count($p['compounds']);
            $main .= '<section class="pwbr-card" id="compounds"><h2>Compounds in food linked to this pathway</h2>'
                . '<p class="pwbr-lede">These are the natural compounds in food that this pathway draws on. Each has its own page.</p>'
                . self::chips(array_slice((array) $p['compounds'], 0, 8), 'compound',
                    $more > 0 ? '<li class="pwbr-chip-more">' . self::h(number_format_i18n($more)) . ' more compounds</li>' : '')
                . '</section>';
            $toc[] = ['compounds', 'Compounds'];
        }

        if ($p['nutrients']) {
            $chips = '<ul class="pwbr-chips">' . implode('', array_map(static function ($n) {
                $url = YourPWR_Reference_Pages::nutrient_url((string) $n['name']);

                return '<li>' . ($url !== '' ? self::newtab_link($url, self::h((string) $n['name'])) : '<span>' . self::h((string) $n['name']) . '</span>') . '</li>';
            }, (array) $p['nutrients'])) . '</ul>';
            $main .= '<section class="pwbr-card" id="nutrients"><h2>Vitamins and minerals linked to this pathway</h2>' . $chips . '</section>';
            $toc[] = ['nutrients', 'Vitamins and minerals'];
        }

        if ($foods) {
            $main .= '<section class="pwbr-card" id="foods"><h2>Foods that link to this pathway</h2>'
                . '<p class="pwbr-lede">' . self::h(number_format_i18n((int) $p['foodCount'])) . ' foods have a link to this pathway. These ' . count($foods) . ' have the strongest.</p>'
                . self::food_bars($foods)
                . '<p class="pwbr-note">The bar shows how strongly a food is linked to this pathway in the curated data. It is a guide to food choices, not a promise of any effect on you.</p></section>';
            $toc[] = ['foods', 'Foods'];
        }

        $main .= self::sources((array) $p['citations'], 'pathway', $id, (string) $p['name'], (string) $p['evidence'], (string) $p['source']);
        $toc[] = ['evidence', 'Evidence and sources'];

        $related = YourPWR_Reference_Data::related_pathways($id, 3);
        if ($related) {
            $cards = '';
            foreach ($related as $r) {
                $cards .= '<a class="pwbr-pcard" href="' . esc_url(YourPWR_Reference_Pages::url('pathway', (string) $r['slug'])) . '"><span class="pwbr-pcard-top"><b>' . self::h((string) $r['name']) . '</b></span>'
                    . ($r['evidence'] !== '' ? '<span class="pwbr-pcard-text">' . self::h($r['evidence']) . ' evidence</span>' : '') . '</a>';
            }
            $main .= '<section class="pwbr-card" id="related"><h2>Related pathways' . ($home !== null ? ' in the ' . self::h((string) $home['name']) : '') . '</h2><div class="pwbr-pcards pwbr-pcards-3">' . $cards . '</div></section>';
            $toc[] = ['related', 'Related pathways'];
        }

        $aside = self::toc($toc) . self::cta('Does this pathway matter for you?', 'The quiz shows which pathways are worth your focus, and which foods cover several at once.');
        if ($home !== null) {
            $aside .= '<nav class="pwbr-card pwbr-others" aria-label="Back to the body system"><div class="pwbr-kick">Back to the system</div>'
                . '<a href="' . esc_url(YourPWR_Reference_Pages::url('system', (string) $home['slug'])) . '"><b>&larr; ' . self::h((string) $home['name']) . '</b></a>'
                . '<p class="pwbr-note">See every pathway behind this part of the body.</p></nav>';
        }

        return self::wrap($hero, $main, $aside, 'pwbr-pathway');
    }

    // ------------------------------------------------------------------
    // Compound page
    // ------------------------------------------------------------------

    private static function compound(array $c): string
    {
        $id = (string) $c['id'];
        $foods = YourPWR_Reference_Data::foods_of((array) $c['foods'], 8);

        $hero = '<section class="pwbr-hero"><div class="pwbr-wrap pwbr-hero-in"><div class="pwbr-hero-copy">'
            . self::crumbs([['Compounds', YourPWR_Reference_Pages::hub_url('compound')], [(string) $c['name'], '']])
            . '<div class="pwbr-kick">' . self::h($c['category'] !== '' ? $c['category'] : 'Compound') . ($c['subcategory'] !== '' ? ' &middot; ' . self::h((string) $c['subcategory']) : '') . '</div>'
            . '<h1>' . self::h((string) $c['name']) . '</h1>'
            . ($c['plain'] !== '' ? '<p class="pwbr-lead">' . self::h((string) $c['plain']) . '</p>' : '')
            . '<div class="pwbr-badges">' . self::badge((string) $c['evidence'])
            . ($c['source'] !== '' ? '<span class="pwbr-badge pwbr-b-src">Source: ' . self::h((string) $c['source']) . '</span>' : '')
            . ($c['maturity'] !== '' ? '<span class="pwbr-badge pwbr-b-src">' . self::h((string) $c['maturity']) . '</span>' : '') . '</div>'
            . ($c['aliases'] ? '<p class="pwbr-also">Also known as ' . self::h(self::human_list((array) $c['aliases'])) . '</p>' : '')
            . '</div></div></section>';

        $toc = [];
        $main = '';

        $body = '';
        if ($c['action'] !== '') {
            $body .= '<p class="pwbr-lede">' . self::h((string) $c['action']) . '</p>';
        }
        if ($c['description'] !== '') {
            $body .= '<p>' . self::h((string) $c['description']) . '</p>';
        }
        if ($body !== '') {
            $main .= '<section class="pwbr-card" id="what"><h2>What it does</h2>' . $body . '</section>';
            $toc[] = ['what', 'What it does'];
        }

        if ($c['pathways']) {
            $items = '';
            foreach ($c['pathways'] as $p) {
                $row = YourPWR_Reference_Data::index()['pathways'][$p['id']] ?? [];
                $items .= '<li><a href="' . esc_url(YourPWR_Reference_Pages::url('pathway', (string) $p['slug'])) . '">' . self::h((string) $p['name']) . '</a>'
                    . '<small>' . self::h((string) ($row['plain'] ?? '')) . '</small>'
                    . '<b>' . self::h(YourPWR_Reference_Data::STRENGTH_WORDS[(int) $p['strength']] ?? '') . ' link</b></li>';
            }
            $main .= '<section class="pwbr-card" id="pathways"><h2>Pathways it supports</h2>'
                . '<p class="pwbr-lede">These are the ways this compound is linked to the body, strongest link first.</p><ul class="pwbr-plist">' . $items . '</ul></section>';
            $toc[] = ['pathways', 'Pathways'];
        }

        if ($foods) {
            $main .= '<section class="pwbr-card" id="foods"><h2>Foods that contain it</h2>'
                . '<p class="pwbr-lede">' . self::h(number_format_i18n((int) $c['foodCount'])) . ' foods are linked to ' . self::h((string) $c['name']) . '. These ' . count($foods) . ' are the best sources in the data.</p>'
                . self::food_bars($foods)
                . '<p class="pwbr-note">The bar shows how good a source each food is in the curated data. Amounts vary with the variety, growing conditions and how the food is prepared.</p></section>';
            $toc[] = ['foods', 'Foods'];
        }

        $main .= self::sources((array) $c['citations'], 'compound', $id, (string) $c['name'], (string) $c['evidence'], (string) $c['source']);
        $toc[] = ['evidence', 'Evidence and sources'];

        $related = YourPWR_Reference_Data::related_compounds($id, 8);
        if ($related) {
            $main .= '<section class="pwbr-card" id="related"><h2>More ' . self::h(strtolower((string) $c['category'])) . '</h2>' . self::chips($related, 'compound') . '</section>';
            $toc[] = ['related', 'Related compounds'];
        }

        $aside = self::toc($toc) . self::cta('Which foods suit you?', 'The quiz shows which compounds and pathways are worth your focus, and the foods that supply them.')
            . '<nav class="pwbr-card pwbr-others" aria-label="All compounds"><div class="pwbr-kick">Browse</div>'
            . '<a href="' . esc_url(YourPWR_Reference_Pages::hub_url('compound')) . '"><b>All compounds</b></a>'
            . '<a href="' . esc_url(YourPWR_Reference_Pages::hub_url('pathway')) . '"><b>All pathways</b></a>'
            . '<a href="' . esc_url(YourPWR_Reference_Pages::hub_url('system')) . '"><b>All body systems</b></a></nav>';

        return self::wrap($hero, $main, $aside, 'pwbr-compound');
    }

    // ------------------------------------------------------------------
    // Hubs
    // ------------------------------------------------------------------

    private static function hub_hero(string $title, string $lead, array $trail): string
    {
        return '<section class="pwbr-hero pwbr-hero-hub"><div class="pwbr-wrap pwbr-hero-in"><div class="pwbr-hero-copy">'
            . self::crumbs($trail) . '<h1>' . self::h($title) . '</h1><p class="pwbr-lead">' . self::h($lead) . '</p></div></div></section>';
    }

    private static function hub_systems(): string
    {
        $cards = '';
        foreach (YourPWR_Reference_Data::systems() as $slug => $s) {
            $intro = YourPWR_Reference_Data::copy_field('system', (string) $s['id'], 'intro')['text'] ?: (string) $s['description'];
            $first = (string) preg_replace('/^(.+?[.!?])\s.*$/s', '$1', $intro);
            $cards .= '<a class="pwbr-scard" href="' . esc_url(YourPWR_Reference_Pages::url('system', (string) $slug)) . '"><small>' . (int) $s['n'] . ' of ' . count(YourPWR_Reference_Data::systems()) . '</small>'
                . '<b>' . self::h((string) $s['name']) . '</b><span>' . self::h($first) . '</span>'
                . '<em>' . count($s['pathways']) . ' pathways</em></a>';
        }

        $hero = self::hub_hero('Body systems', 'The ten parts of the body behind your wellness results. Each page shows the pathways that matter most, the foods that help and the research behind them.', [['Body systems', '']]);

        return '<main id="main" class="pwbr pwbr-hubpage">' . $hero . '<div class="pwbr-wrap pwbr-single"><div class="pwbr-scards">' . $cards . '</div>'
            . '<p class="pwbr-note">General information about food and wellbeing, not medical advice.</p></div></main>';
    }

    /** Every list hub is a search box and groups of links; this is the shared part. */
    private static function list_hub(string $title, string $lead, array $trail, string $searchLabel, array $groups, int $total): string
    {
        $html = '<main id="main" class="pwbr pwbr-hubpage">' . self::hub_hero($title, $lead, $trail) . '<div class="pwbr-wrap pwbr-single">'
            . '<div class="pwbr-hubtools"><label class="pwbr-sr" for="pwbr-q">' . self::h($searchLabel) . '</label>'
            . '<input type="search" id="pwbr-q" class="pwbr-search" placeholder="' . esc_attr(sprintf('Search %s %s', number_format_i18n($total), strtolower($title))) . '" autocomplete="off" hidden>'
            . '<p class="pwbr-status" id="pwbr-status" aria-live="polite"></p></div>';

        foreach ($groups as $g) {
            $html .= '<section class="pwbr-group"><h2 class="pwbr-grouphead" id="g-' . esc_attr(sanitize_title($g['label'])) . '">' . self::h($g['label'])
                . ' <small>' . count($g['rows']) . '</small></h2><ul class="pwbr-hublist">';
            foreach ($g['rows'] as $r) {
                $html .= '<li data-n="' . esc_attr(strtolower($r['name'] . ' ' . $r['plain'])) . '"><a href="' . esc_url($r['url']) . '">' . self::h($r['name']) . '</a>'
                    . ($r['evidence'] !== '' ? self::badge($r['evidence'], false) : '')
                    . ($r['plain'] !== '' ? '<span>' . self::h($r['plain']) . '</span>' : '') . '</li>';
            }
            $html .= '</ul></section>';
        }

        return $html . '<p class="pwbr-none" id="pwbr-none" hidden>Nothing matches that search. Try a shorter word.</p>'
            . '<p class="pwbr-note">General information about food and wellbeing, not medical advice.</p></div></main>';
    }

    private static function hub_pathways(): string
    {
        $index = YourPWR_Reference_Data::index();
        $groups = [];
        $total = 0;
        foreach (YourPWR_Reference_Data::systems() as $slug => $s) {
            $rows = [];
            foreach ($s['pathways'] as $p) {
                // each pathway is listed once, under the system it matters most to
                if (($index['pathways'][$p['id']]['systems'][0][0] ?? '') !== $s['id']) {
                    continue;
                }
                $row = $index['pathways'][$p['id']];
                $rows[] = ['name' => (string) $p['name'], 'plain' => (string) $row['plain'], 'evidence' => (string) $row['evidence'], 'url' => YourPWR_Reference_Pages::url('pathway', (string) $p['slug'])];
            }
            if ($rows) {
                $groups[] = ['label' => (string) $s['name'], 'rows' => $rows];
                $total += count($rows);
            }
        }

        return self::list_hub('Pathways', 'Every way food can support the body, in plain English: what it does, which foods and compounds are linked to it and how strong the research is.', [['Pathways', '']], 'Search pathways', $groups, $total);
    }

    private static function hub_compounds(): string
    {
        $by = [];
        foreach ((array) YourPWR_Reference_Data::index()['compounds'] as $id => $c) {
            $by[(string) $c['category'] !== '' ? (string) $c['category'] : 'Other'][] = [
                'name'     => (string) $c['name'],
                'plain'    => (string) $c['plain'],
                'evidence' => (string) $c['evidence'],
                'url'      => YourPWR_Reference_Pages::url('compound', (string) $c['slug']),
            ];
        }
        ksort($by);
        $groups = [];
        $total = 0;
        foreach ($by as $label => $rows) {
            usort($rows, static fn ($a, $b) => strcmp($a['name'], $b['name']));
            $groups[] = ['label' => (string) $label, 'rows' => $rows];
            $total += count($rows);
        }

        return self::list_hub('Compounds', 'The plant compounds and nutrient groups in food, with what each one does, which foods are good sources and the research behind it.', [['Compounds', '']], 'Search compounds', $groups, $total);
    }

    private static function hub_js(): string
    {
        return '(function () {
  var root = document.querySelector(\'.pwbr-hubpage\');
  var q = document.getElementById(\'pwbr-q\');
  if (!root || !q) { return; }
  var status = document.getElementById(\'pwbr-status\');
  var none = document.getElementById(\'pwbr-none\');
  var groups = [].slice.call(root.querySelectorAll(\'.pwbr-group\'));
  q.hidden = false;
  function render() {
    var term = q.value.trim().toLowerCase(), shown = 0, all = 0;
    groups.forEach(function (g) {
      var rows = [].slice.call(g.querySelectorAll(\'li\')), visible = 0;
      rows.forEach(function (r) {
        var show = !term || r.dataset.n.indexOf(term) !== -1;
        r.hidden = !show;
        all++;
        if (show) { visible++; }
      });
      g.hidden = visible === 0;
      shown += visible;
    });
    none.hidden = shown !== 0;
    status.textContent = term ? shown + \' of \' + all + \' match\' : \'\';
  }
  q.addEventListener(\'input\', render);
})();';
    }

    // ------------------------------------------------------------------
    // Look
    // ------------------------------------------------------------------

    }
