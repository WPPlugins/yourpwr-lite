<?php

declare(strict_types=1);

use YourPWR\Reports\EvidenceLibraryResolver;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Evidence Library's body-system pages (plan item 48, 26 Oct 2026).
 *
 * The Evidence Library lists about 300 mechanisms and compounds, each tagged
 * with every body system it touches (up to eight). Printed on one page that is
 * about 137,000 pixels tall. Here each entry gets ONE home: the page for the
 * body system it affects most. Every other system it touches lists it as a short
 * link to that home, so no card's text is repeated across pages (which search
 * engines would treat as duplicate content) and every entry is still reachable
 * from each system it matters to.
 *
 * "Affects most" comes from the curated weights in
 * taxonomy/body-systems-mechanisms.json: a mechanism's home is the system where
 * its weight is highest; a compound's home is the system where the weights of
 * the mechanisms it is linked to add up to the most.
 *
 * The routing, titles and sitemap come from YourPWR_Guide_Routing (shared with the
 * Food Guide). The page itself is drawn by YourPWR_Evidence_Library.
 */
class YourPWR_Evidence_Guide
{
    use YourPWR_Guide_Routing;

    public const QUERY_VAR = 'yourpwr_evidence_system';

    private const OPT_PAGES = 'yourpwr_evidence_guide_pages';
    private const OPT_HASH  = 'yourpwr_evidence_guide_rules_hash';
    private const SITEMAP   = 'evidenceguide';
    private const HUB_TITLE = 'Evidence Library';

    /** Short plain-English line for each body system, keyed by its id. */
    private const BLURBS = [
        'BS001' => 'How the body breaks down food and absorbs nutrients.',
        'BS002' => 'The gut lining and the gut microbiome, central to digestion, immunity and nutrient absorption.',
        'BS003' => 'The heart and blood vessels, which carry oxygen, nutrients and hormones around the body.',
        'BS004' => 'The brain and nerves, which govern mood, focus, sleep and the stress response.',
        'BS005' => 'The body\'s everyday defences, and how inflammation is managed.',
        'BS006' => 'The lungs and airways, which bring oxygen in and carry carbon dioxide out.',
        'BS007' => 'The kidneys and urinary tract, which filter waste from the blood and help regulate fluid balance.',
        'BS008' => 'The glands that produce the hormones regulating metabolism, energy and mood.',
        'BS009' => 'Bones, joints and connective tissue, which support movement and physical resilience.',
        'BS010' => 'The collagen and connective-tissue proteins that make up skin, hair and nails.',
    ];

    private static ?array $model = null;

    public static function register(): void
    {
        self::register_routing();
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function version(): string
    {
        return defined('YOURPWR_PLUGIN_VERSION') ? (string) YOURPWR_PLUGIN_VERSION : '1';
    }

    public static function group_slug(string $name): string
    {
        return sanitize_title(str_replace('&', 'and', $name));
    }

    /**
     * @return array{
     *   entries: array<string,array>,           id => entry (as EvidenceLibraryResolver gives it) plus 'home' (slug)
     *   groups: array<string,array>,            slug => id, name, slug, blurb, count, ids (home entries), also (ids homed elsewhere)
     *   sources: array, grades: array
     * }
     */
    public static function model(): array
    {
        if (self::$model !== null) {
            return self::$model;
        }

        $knowledgePath = YOURPWR_PLUGIN_DIR . 'knowledgebase';
        $data = EvidenceLibraryResolver::buildAll($knowledgePath);

        $weights = self::mechanismWeights($knowledgePath . '/taxonomy');
        $bioactiveScores = self::bioactiveScores($knowledgePath . '/taxonomy', $weights);

        $groups = [];
        foreach ($data['bodySystems'] as $bs) {
            $slug = self::group_slug($bs['name']);
            $groups[$slug] = [
                'id'    => $bs['id'],
                'name'  => $bs['name'],
                'slug'  => $slug,
                'blurb' => self::BLURBS[$bs['id']] ?? '',
                'count' => 0,
                'ids'   => [],
                'also'  => [],
            ];
        }
        $slugById = [];
        foreach ($groups as $slug => $g) {
            $slugById[$g['id']] = $slug;
        }

        $entries = [];
        foreach ($data['entries'] as $entry) {
            $ids = array_column($entry['bodySystems'], 'id');
            if (!$ids) {
                continue; // no system, so nowhere to list it
            }

            // Highest score wins; ties go to the system listed first.
            $best = $ids[0];
            $bestScore = -1;
            foreach ($ids as $bsId) {
                $score = $entry['type'] === 'bioactive'
                    ? ($bioactiveScores[$entry['id']][$bsId] ?? 0)
                    : ($weights[$entry['id']][$bsId] ?? 0);
                if ($score > $bestScore) {
                    $best = $bsId;
                    $bestScore = $score;
                }
            }

            $entry['home'] = $slugById[$best] ?? '';
            if ($entry['home'] === '') {
                continue;
            }
            $entries[$entry['id']] = $entry;

            foreach ($ids as $bsId) {
                $slug = $slugById[$bsId] ?? null;
                if ($slug === null) {
                    continue;
                }
                if ($bsId === $best) {
                    $groups[$slug]['ids'][] = $entry['id'];
                    $groups[$slug]['count']++;
                } else {
                    $groups[$slug]['also'][] = $entry['id'];
                }
            }
        }

        // Each entry's own address. A name shared by two entries (or with a body
        // system) puts the id on every one of them, so no address depends on
        // which entry happened to be listed first.
        $count = [];
        foreach ($entries as $entry) {
            $base = self::group_slug($entry['name']);
            $count[$base] = ($count[$base] ?? 0) + 1;
        }
        foreach ($entries as $id => $entry) {
            $base = self::group_slug($entry['name']);
            $taken = $base === '' || $count[$base] > 1 || isset($groups[$base]);
            $entries[$id]['slug'] = $taken ? trim($base . '-' . strtolower($id), '-') : $base;
        }

        return self::$model = [
            'entries' => $entries,
            'groups'  => $groups,
            'sources' => $data['sources'],
            'grades'  => $data['evidenceGrades'],
        ];
    }

    /** @return array<string,array<string,int|float>> mechanism id => body system id => curated weight */
    private static function mechanismWeights(string $taxonomyPath): array
    {
        $rows = self::readJson($taxonomyPath . '/body-systems-mechanisms.json')['bodySystems'] ?? [];

        $weights = [];
        foreach ($rows as $row) {
            foreach ($row['mechanisms'] ?? [] as $m) {
                if (isset($m['id'])) {
                    $weights[$m['id']][$row['id']] = (int) ($m['weight'] ?? 0);
                }
            }
        }

        return $weights;
    }

    /** @return array<string,array<string,int>> bioactive id => body system id => summed weight of its linked mechanisms */
    private static function bioactiveScores(string $taxonomyPath, array $weights): array
    {
        $mechanisms = self::readJson($taxonomyPath . '/mechanisms.json')['mechanisms'] ?? [];
        $systemsOf = [];
        foreach ($mechanisms as $m) {
            $systemsOf[$m['id']] = $m['primaryBodySystems'] ?? [];
        }

        $scores = [];
        foreach (self::readJson($taxonomyPath . '/bioactive-mechanisms.json')['relationships'] ?? [] as $rel) {
            $bioactive = $rel['bioactive'] ?? null;
            $mechanism = $rel['mechanism'] ?? null;
            if (!$bioactive || !$mechanism) {
                continue;
            }
            foreach ($systemsOf[$mechanism] ?? [] as $bsId) {
                $scores[$bioactive][$bsId] = ($scores[$bioactive][$bsId] ?? 0) + ($weights[$mechanism][$bsId] ?? 1);
            }
        }

        return $scores;
    }

    private static function readJson(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    // Required by YourPWR_Guide_Routing -------------------------------------

    /** Whether each entry has a page of its own (Settings, on by default). */
    public static function entry_pages_on(): bool
    {
        return !class_exists('YourPWR_Settings') || YourPWR_Settings::evidence_entry_pages_enabled();
    }

    /**
     * Every address the routing knows: the body systems and, when entry pages
     * are on, one page per entry (flat, straight under the library page). An
     * entry's pseudo-group has kind 'entry'; a body system has no kind.
     *
     * @return array<string,array> slug => group (name, slug, blurb, count ...)
     */
    public static function groups(): array
    {
        $model = self::model();
        $groups = $model['groups'];

        if (!self::entry_pages_on()) {
            return $groups;
        }

        foreach ($model['entries'] as $entry) {
            $groups[$entry['slug']] = [
                'id'    => $entry['id'],
                'name'  => $entry['name'],
                'slug'  => $entry['slug'],
                'blurb' => $entry['plainEnglish'],
                'count' => 0,
                'ids'   => [],
                'also'  => [],
                'kind'  => 'entry',
            ];
        }

        return $groups;
    }

    public static function is_entry(array $group): bool
    {
        return ($group['kind'] ?? '') === 'entry';
    }

    /** The entry shown by an entry page's pseudo-group. */
    public static function entry_of(array $group): ?array
    {
        return self::is_entry($group) ? (self::model()['entries'][$group['id']] ?? null) : null;
    }

    public static function entry_slug(string $id): string
    {
        return self::model()['entries'][$id]['slug'] ?? '';
    }

    /** The address of an entry's page, from inside the library page (hub, system or entry). */
    public static function entry_url(string $id): string
    {
        $slug = self::entry_slug($id);

        return $slug !== '' ? self::group_url($slug) : '';
    }

    /**
     * The address of an entry's page from the library page's own address (as the
     * report has it in Settings), or '' when that cannot be relied on: the
     * address is not a page whose entry addresses exist yet. Entry addresses
     * only exist for a page that has shown the shortcode once.
     */
    public static function entry_url_for(string $libraryUrl, string $id): string
    {
        $slug = self::entry_slug($id);
        if ($libraryUrl === '' || $slug === '' || !self::entry_pages_on() || !function_exists('url_to_postid')) {
            return '';
        }

        $pageId = (int) url_to_postid($libraryUrl);
        if ($pageId < 1 || !in_array($pageId, self::page_ids(), true) || self::page_uri($pageId) === null) {
            return '';
        }

        if (get_option('permalink_structure')) {
            return trailingslashit((string) get_permalink($pageId)) . $slug . '/';
        }

        return add_query_arg(self::QUERY_VAR, $slug, (string) get_permalink($pageId));
    }

    /**
     * The address of a body system's Evidence Library page from the library page's own address,
     * or '' when that cannot be relied on (same rule as entry_url_for()).
     */
    public static function system_url_for(string $libraryUrl, string $systemName): string
    {
        $slug = self::group_slug($systemName);
        if ($libraryUrl === '' || $slug === '' || !function_exists('url_to_postid')) {
            return '';
        }

        $pageId = (int) url_to_postid($libraryUrl);
        if ($pageId < 1 || !in_array($pageId, self::page_ids(), true) || self::page_uri($pageId) === null) {
            return '';
        }

        if (get_option('permalink_structure')) {
            return trailingslashit((string) get_permalink($pageId)) . $slug . '/';
        }

        return add_query_arg(self::QUERY_VAR, $slug, (string) get_permalink($pageId));
    }

    /** The heading and title of an entry page say what the page is for. */
    public static function seo_title(array $group, string $pageTitle): string
    {
        $suffix = $pageTitle !== '' ? $pageTitle : self::HUB_TITLE;

        return self::is_entry($group)
            ? $group['name'] . ': what the evidence says – ' . $suffix
            : $group['name'] . ' – ' . $suffix;
    }

    public static function seo_description(array $group): string
    {
        $entry = self::entry_of($group);
        if ($entry !== null) {
            $text = trim($entry['plainEnglish']) . ' Research strength: ' . $entry['evidence'] . ', drawing on ' . $entry['evidenceSource'] . '.';
            if (function_exists('mb_strlen') && mb_strlen($text) > 300) {
                $text = rtrim(mb_substr($text, 0, 297), " ,.;:") . '...';
            }

            return $text;
        }

        return 'The ' . $group['count'] . ' mechanisms and compounds with the strongest link to the '
            . strtolower($group['name']) . ', each with its evidence grade, named source and citations.';
    }

    /** @return string[] */
    public static function structured_items(array $group): array
    {
        $entry = self::entry_of($group);
        if ($entry !== null) {
            return array_values(array_filter(array_map(static fn ($c) => (string) ($c['title'] ?? ''), $entry['citations'] ?? [])));
        }

        $entries = self::model()['entries'];
        $names = [];
        foreach ($group['ids'] as $id) {
            if (isset($entries[$id])) {
                $names[] = $entries[$id]['name'];
            }
        }

        return $names;
    }

    /**
     * Search details for an entry's own page: a breadcrumb through its main body
     * system and a web page that cites its sources. A body-system page returns
     * null and keeps the shared breadcrumb and item list from the routing trait.
     *
     * @return array|null The structured-data graph, or null to use the shared one.
     */
    public static function structured_graph(array $group): ?array
    {
        $entry = self::entry_of($group);
        if ($entry === null) {
            return null;
        }

        $home = self::model()['groups'][$entry['home']] ?? null;
        $crumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => self::page_title() ?: self::HUB_TITLE, 'item' => self::hub_url()]];
        if ($home !== null) {
            $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $home['name'], 'item' => self::group_url($home['slug'])];
        }
        $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $entry['name'], 'item' => self::group_url($entry['slug'])];

        $citations = [];
        foreach ($entry['citations'] ?? [] as $citation) {
            if (!empty($citation['title']) && !empty($citation['url'])) {
                $citations[] = ['@type' => 'CreativeWork', 'name' => (string) $citation['title'], 'url' => (string) $citation['url']];
            }
        }

        $page = [
            '@type'       => 'WebPage',
            'name'        => self::seo_title($group, self::page_title()),
            'url'         => self::group_url($entry['slug']),
            'description' => self::seo_description($group),
        ];
        if ($citations) {
            $page['citation'] = $citations;
        }
        $meta = self::meta();
        if ($meta['sourcesChecked'] !== '') {
            $page['dateModified'] = $meta['sourcesChecked'];
        }
        if (isset($meta['reviews'][$entry['id']])) {
            $review = $meta['reviews'][$entry['id']];
            $page['reviewedBy'] = ['@type' => 'Person', 'name' => $review['name']] + ($review['role'] !== '' ? ['jobTitle' => $review['role']] : []);
            $page['lastReviewed'] = $review['date'];
        }

        return ['@context' => 'https://schema.org', '@graph' => [['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs], $page]];
    }

    // What links to what, for an entry's own page ------------------------------

    private static ?array $relations = null;

    /**
     * Built once from the taxonomy files.
     *
     * @return array{
     *   mechanismsOf: array<string,list<string>>,   bioactive id => mechanism ids, strongest first
     *   bioactivesOf: array<string,list<string>>,   mechanism id => bioactive ids, strongest first
     *   foodsOf: array<string,list<array{id:string,name:string,slug:string,strength:int}>>, entry id => foods, strongest first
     *   why: array<string,string>                   mechanism id => "why it matters" text
     * }
     */
    public static function relations(): array
    {
        if (self::$relations !== null) {
            return self::$relations;
        }

        $dir = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy';

        $foods = [];
        foreach (self::readJson($dir . '/foods.json')['foods'] ?? [] as $food) {
            $id = (string) ($food['id'] ?? '');
            if ($id !== '') {
                $foods[$id] = ['id' => $id, 'name' => (string) ($food['name'] ?? ''), 'slug' => sanitize_title((string) ($food['slug'] ?? $food['name'] ?? $id))];
            }
        }

        $mechanismsOf = [];
        $bioactivesOf = [];
        $pairs = [];
        foreach (self::readJson($dir . '/bioactive-mechanisms.json')['relationships'] ?? [] as $rel) {
            $b = (string) ($rel['bioactive'] ?? '');
            $m = (string) ($rel['mechanism'] ?? '');
            if ($b !== '' && $m !== '') {
                $pairs[] = [$b, $m, (int) ($rel['strength'] ?? 0)];
            }
        }
        usort($pairs, static fn ($a, $b) => $b[2] <=> $a[2]);
        foreach ($pairs as [$b, $m]) {
            $mechanismsOf[$b][] = $m;
            $bioactivesOf[$m][] = $b;
        }

        $strength = [];
        foreach (self::readJson($dir . '/food-bioactives.json')['relationships'] ?? [] as $rel) {
            $f = (string) ($rel['food'] ?? '');
            $b = (string) ($rel['bioactive'] ?? '');
            if (isset($foods[$f]) && $b !== '') {
                $strength[$b][$f] = max($strength[$b][$f] ?? 0, (int) ($rel['strength'] ?? 0));
            }
        }
        foreach (self::readJson($dir . '/food-mechanisms.json')['relationships'] ?? [] as $row) {
            $f = (string) ($row['foodId'] ?? '');
            foreach ($row['mechanisms'] ?? [] as $mech) {
                $m = (string) ($mech['id'] ?? '');
                if (isset($foods[$f]) && $m !== '') {
                    $strength[$m][$f] = max($strength[$m][$f] ?? 0, (int) ($mech['strength'] ?? 0));
                }
            }
        }
        $foodsOf = [];
        foreach ($strength as $entryId => $byFood) {
            arsort($byFood);
            foreach ($byFood as $f => $st) {
                $foodsOf[$entryId][] = $foods[$f] + ['strength' => $st];
            }
        }

        $why = [];
        $content = self::readJson($dir . '/mechanism-content.json');
        foreach (($content['mechanisms'] ?? []) as $id => $row) {
            if (!empty($row['whyItMatters'])) {
                $why[(string) $id] = (string) $row['whyItMatters'];
            }
        }

        return self::$relations = [
            'mechanismsOf' => $mechanismsOf,
            'bioactivesOf' => $bioactivesOf,
            'foodsOf'      => $foodsOf,
            'why'          => $why,
        ];
    }

    // Trust details on an entry's page (Nov 2026) -------------------------------

    private static ?array $meta = null;

    /**
     * knowledgebase/evidence-meta.json: the date the sources were last checked and
     * any professional sign-offs. Both are blank until someone has really done
     * them, and nothing is shown for a blank value.
     *
     * @return array{sourcesChecked:string, reviews:array<string,array{name:string,role:string,date:string}>}
     */
    public static function meta(): array
    {
        if (self::$meta !== null) {
            return self::$meta;
        }

        $raw = self::readJson(YOURPWR_PLUGIN_DIR . 'knowledgebase/evidence-meta.json');
        $checked = (string) ($raw['sourcesChecked'] ?? '');
        $reviews = [];
        foreach ((array) ($raw['reviews'] ?? []) as $id => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $date = (string) ($row['date'] ?? '');
            if ($name !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
                $reviews[(string) $id] = ['name' => $name, 'role' => trim((string) ($row['role'] ?? '')), 'date' => $date];
            }
        }

        return self::$meta = [
            'sourcesChecked' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $checked) === 1 ? $checked : '',
            'reviews'        => $reviews,
        ];
    }

    /** "2026-11-01" => "1 November 2026" (English, whatever the site language). */
    public static function format_date(string $ymd): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) !== 1) {
            return ''; // strtotime() would read a blank as "today"
        }

        $t = strtotime($ymd . ' 12:00:00 UTC');

        return $t === false ? '' : gmdate('j F Y', $t);
    }

    /**
     * What kind of source a citation is, read only from its own title and address, and
     * '' when that does not say. Nothing is guessed: a "journal article" with no clue in
     * its title is left unlabelled.
     */
    public static function source_type(array $citation): string
    {
        // A source that was added from PubMed or an authority fact sheet records what it is.
        $recorded = [
            'meta-analysis'     => 'Meta-analysis',
            'systematic-review' => 'Systematic review',
            'randomised-trial'  => 'Randomised trial',
            'narrative-review'  => 'Review article',
            'fact-sheet'        => 'Authority fact sheet',
        ][(string) ($citation['studyType'] ?? '')] ?? '';
        if ($recorded !== '') {
            return $recorded;
        }

        $title = strtolower((string) ($citation['title'] ?? ''));
        $host = strtolower((string) wp_parse_url((string) ($citation['url'] ?? ''), PHP_URL_HOST));

        if (strpos($host, 'eur-lex.europa.eu') !== false) {
            return 'EU legislation';
        }
        if (preg_match('/meta-?analys[ie]s/', $title) === 1) {
            return 'Meta-analysis';
        }
        if (strpos($title, 'systematic review') !== false) {
            return 'Systematic review';
        }
        if (preg_match('/randomi[sz]ed/', $title) === 1) {
            return 'Randomised trial';
        }
        if (preg_match('/\b(guideline|guidelines|position statement|consensus statement)\b/', $title) === 1) {
            return 'Guideline';
        }
        if (preg_match('/\breview\b/', $title) === 1) {
            return 'Review article';
        }

        return '';
    }

    /**
     * A DOI link for a citation, but only where the address itself plainly carries the
     * DOI (doi.org, Frontiers, Springer, Nature). Otherwise '' - a DOI is never worked
     * out any other way, so one that is shown always leads somewhere real.
     */
    public static function source_doi(array $citation): string
    {
        $url = (string) ($citation['url'] ?? '');
        $doi = '';

        $recordedDoi = (string) ($citation['doi'] ?? '');
        if ($recordedDoi !== '' && preg_match('#^10\.\d{4,9}/\S+$#', $recordedDoi) === 1) {
            return 'https://doi.org/' . $recordedDoi;
        }

        if (preg_match('#^https?://(?:dx\.)?doi\.org/(10\.\d{4,9}/[^\s?\#]+)$#i', $url, $m) === 1) {
            $doi = $m[1];
        } elseif (preg_match('#^https?://(?:www\.)?frontiersin\.org/.*?/articles/(10\.\d{4,9}/[^/?\#]+)#i', $url, $m) === 1) {
            $doi = $m[1];
        } elseif (preg_match('#^https?://link\.springer\.com/(?:article|chapter)/(10\.\d{4,9}/[^?\#]+?)/?(?:[?\#]|$)#i', $url, $m) === 1) {
            $doi = $m[1];
        } elseif (preg_match('#^https?://(?:www\.)?nature\.com/articles/(s\d{5}-\d{3}-\d{4,5}-[0-9a-z])/?(?:[?\#]|$)#i', $url, $m) === 1) {
            $doi = '10.1038/' . $m[1];
        }

        return $doi !== '' ? 'https://doi.org/' . $doi : '';
    }

    /**
     * One plain sentence saying what an entry's sources are made of, so a reader can see how
     * much of it is human research and how much is background. Only sources that record what
     * they are (the ones added from PubMed and the NIH fact sheets) are counted; older ones
     * are mentioned as "other sources". '' when nothing is recorded.
     */
    public static function evidence_mix(array $citations): string
    {
        $types = ['meta-analysis' => 0, 'systematic-review' => 0, 'randomised-trial' => 0];
        $human = 0;
        $background = 0;
        $factSheets = 0;
        $other = 0;

        foreach ($citations as $citation) {
            $type = (string) ($citation['studyType'] ?? '');
            if ($type === 'fact-sheet') {
                $factSheets++;
            } elseif ($type === '' || empty($citation['evidenceBasis'])) {
                $other++;
            } elseif ($citation['evidenceBasis'] === 'human') {
                $human++;
                if (isset($types[$type])) {
                    $types[$type]++;
                }
            } else {
                $background++;
            }
        }

        if ($human + $background + $factSheets === 0) {
            return '';
        }

        $plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
        $parts = [];

        if ($human > 0) {
            $kinds = [];
            if ($types['meta-analysis'] > 0) {
                $kinds[] = $plural($types['meta-analysis'], 'meta-analysis', 'meta-analyses');
            }
            if ($types['systematic-review'] > 0) {
                $kinds[] = $plural($types['systematic-review'], 'systematic review', 'systematic reviews');
            }
            if ($types['randomised-trial'] > 0) {
                $kinds[] = $plural($types['randomised-trial'], 'randomised trial', 'randomised trials');
            }
            $parts[] = ($human === 1 ? '1 source studied' : $human . ' sources studied') . ' people' . ($kinds !== [] ? ' (' . implode(', ', $kinds) . ')' : '');
        }
        if ($background > 0) {
            $parts[] = $plural($background, 'is a background review', 'are background reviews') . ' that explain' . ($background === 1 ? 's' : '') . ' the science';
        }
        if ($factSheets > 0) {
            $parts[] = $plural($factSheets, 'is an authority fact sheet', 'are authority fact sheets');
        }
        if ($other > 0) {
            $parts[] = $plural($other, 'other source', 'other sources');
        }

        return 'What the sources are: ' . implode('; ', $parts) . '.';
    }

    // REST: the search index --------------------------------------------

    public static function register_routes(): void
    {
        register_rest_route('yourpwr/v1', '/evidence-index', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'rest_index'],
            'permission_callback' => '__return_true',
        ]);

        // Every entry with its sources, in one plain list. The monthly source check reads this
        // instead of walking about 300 pages.
        register_rest_route('yourpwr/v1', '/evidence-citations', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'rest_citations'],
            'permission_callback' => '__return_true',
        ]);
    }

    /** Every entry's sources as plain data: id, name, body system, page address and each source. */
    public static function rest_citations(WP_REST_Request $request)
    {
        $model = self::model();
        $libraryUrl = class_exists('YourPWR_Settings') ? YourPWR_Settings::evidence_library_url() : '';

        $rows = [];
        foreach ($model['entries'] as $entry) {
            $sources = [];
            foreach ($entry['citations'] ?? [] as $citation) {
                $row = ['title' => (string) ($citation['title'] ?? ''), 'url' => (string) ($citation['url'] ?? '')];
                if (!empty($citation['pmid'])) {
                    $row['pmid'] = (string) $citation['pmid'];
                }
                if (!empty($citation['studyType'])) {
                    $row['type'] = (string) $citation['studyType'];
                }
                $doi = self::source_doi($citation);
                if ($doi !== '') {
                    $row['doi'] = $doi;
                }
                $sources[] = $row;
            }
            $rows[] = [
                'id'      => $entry['id'],
                'name'    => $entry['name'],
                'type'    => $entry['type'],
                'system'  => $model['groups'][$entry['home']]['name'] ?? '',
                'page'    => $libraryUrl !== '' ? self::entry_url_for($libraryUrl, $entry['id']) : '',
                'sources' => $sources,
            ];
        }

        $response = new WP_REST_Response([
            'v'              => self::version(),
            'sourcesChecked' => self::meta()['sourcesChecked'],
            'count'          => count($rows),
            'entries'        => $rows,
        ], 200);
        $response->header('Cache-Control', 'public, max-age=3600');

        return $response;
    }

    /** Compact list for the hub's search: one row per entry. */
    public static function rest_index(WP_REST_Request $request)
    {
        $model = self::model();

        $rows = [];
        foreach ($model['entries'] as $entry) {
            $home = $model['groups'][$entry['home']] ?? null;
            $rows[] = [
                $entry['id'],
                $entry['name'],
                $entry['category'],
                $entry['plainEnglish'],
                $entry['evidence'],
                $entry['home'],
                $home['name'] ?? '',
                self::entry_pages_on() ? $entry['slug'] : '',
            ];
        }

        $response = new WP_REST_Response(['v' => self::version(), 'entries' => $rows], 200);
        // The address carries the plugin version (?v=), so a long life is safe.
        $response->header('Cache-Control', 'public, max-age=604800');

        return $response;
    }
}
