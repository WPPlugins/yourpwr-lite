<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Public reference pages for the three layers of the science behind a report (Nov 2026):
 *
 *   /body-systems/                the ten body systems
 *   /body-systems/intestinal/     one body system: its pathways, the foods that reach them, the evidence
 *   /pathways/                    every pathway (125), grouped by body system
 *   /pathways/supports-gut-barrier-integrity/
 *   /compounds/                   every plant compound and nutrient group (177), grouped by category
 *   /compounds/beta-glucan/
 *
 * They are plain-English, educational pages that sit beside the Evidence Library (which stays the citation
 * record: one card per entry with its sources). Each page links across to the matching Library entry, and
 * the report's "See the science" links open the pathway page in a new tab. Available in Lite and Pro.
 *
 * Built like the Pro food pages (YourPWR_Food_Pages): a virtual page under its own address, taking over the
 * request and printing the site's header and footer around it. A site that already has a real page at
 * /body-systems/, /pathways/ or /compounds/ keeps it and that part stays off. Everything shown comes from
 * the taxonomy through YourPWR_Reference_Data; the page is drawn by YourPWR_Reference_Render.
 *
 * Search details: its own title, description, canonical address, breadcrumb and page structured data
 * (handed to Yoast SEO, Rank Math or Slim SEO when one is active, instead of printed twice) and an entry in
 * WordPress's own XML sitemap. An address for something that does not exist is a real 404.
 */
final class YourPWR_Reference_Pages
{
    public const QUERY_VAR = 'yourpwr_ref';
    public const HUB       = '_index';

    /** kind => first part of its address */
    public const BASES = [
        'system'   => 'body-systems',
        'pathway'  => 'pathways',
        'compound' => 'compounds',
    ];

    private const OPT_HASH    = 'yourpwr_reference_pages_rules_hash';
    private const OPT_BLOCKED = 'yourpwr_reference_pages_blocked';
    private const SITEMAP     = 'referencepages';

    private static ?array $current = null;

    // ------------------------------------------------------------------
    // Switching on
    // ------------------------------------------------------------------

    public static function enabled(): bool
    {
        $on = !class_exists('YourPWR_Settings') || YourPWR_Settings::reference_pages_enabled();

        return (bool) apply_filters('yourpwr_reference_pages_enabled', $on);
    }

    public static function register(): void
    {
        if (!self::enabled()) {
            // Switched off: take the addresses back out of WordPress's list, once.
            if (get_option(self::OPT_HASH) !== self::rules_hash()) {
                add_action('wp_loaded', [self::class, 'flush_once'], 99);
            }

            return;
        }

        add_action('init', [self::class, 'add_rules'], 20);
        add_filter('query_vars', [self::class, 'register_query_var']);
        add_filter('redirect_canonical', [self::class, 'keep_address'], 10, 2);
        add_filter('pre_handle_404', [self::class, 'accept_request'], 10, 2);
        add_action('template_redirect', [self::class, 'take_over'], 1);
        add_filter('ypwr_own_chrome', [self::class, 'use_site_chrome']);
        add_action('wp', [self::class, 'hook_seo']);
        add_action('wp_sitemaps_init', [self::class, 'register_sitemap']);
    }

    public static function register_query_var($vars)
    {
        $vars = is_array($vars) ? $vars : [];
        $vars[] = self::QUERY_VAR;

        return $vars;
    }

    // ------------------------------------------------------------------
    // Addresses
    // ------------------------------------------------------------------

    /** @return array<string,int> base => 1 for a part a real page already lives at */
    private static function blocked(): array
    {
        $b = get_option(self::OPT_BLOCKED, []);

        return is_array($b) ? $b : [];
    }

    public static function add_rules(): void
    {
        $blocked = self::blocked();
        foreach (self::BASES as $kind => $base) {
            if (!empty($blocked[$base])) {
                continue; // a page of the site's own lives there: leave it alone
            }
            add_rewrite_rule('^' . $base . '/?$', 'index.php?' . self::QUERY_VAR . '=' . $kind . '/' . self::HUB, 'top');
            add_rewrite_rule('^' . $base . '/([a-z0-9-]+)/?$', 'index.php?' . self::QUERY_VAR . '=' . $kind . '/$matches[1]', 'top');
        }

        if (get_option(self::OPT_HASH) !== self::rules_hash()) {
            add_action('wp_loaded', [self::class, 'flush_once'], 99);
        }
    }

    public static function flush_once(): void
    {
        $blocked = [];
        foreach (self::BASES as $base) {
            if (get_page_by_path($base)) {
                $blocked[$base] = 1;
            }
        }
        update_option(self::OPT_BLOCKED, $blocked, false);
        flush_rewrite_rules(false);
        update_option(self::OPT_HASH, self::rules_hash(), false);
    }

    private static function rules_hash(): string
    {
        return md5(implode('|', self::BASES) . '|' . YOURPWR_PLUGIN_VERSION . '|' . (get_option('permalink_structure') ? '1' : '0') . '|' . (self::enabled() ? 'on' : 'off'));
    }

    public static function url(string $kind, string $slug): string
    {
        if (!isset(self::BASES[$kind])) {
            return '';
        }
        if (get_option('permalink_structure')) {
            return home_url('/' . self::BASES[$kind] . '/' . $slug . '/');
        }

        return add_query_arg(self::QUERY_VAR, $kind . '/' . $slug, home_url('/'));
    }

    public static function hub_url(string $kind): string
    {
        if (!isset(self::BASES[$kind])) {
            return '';
        }

        return get_option('permalink_structure')
            ? home_url('/' . self::BASES[$kind] . '/')
            : add_query_arg(self::QUERY_VAR, $kind . '/' . self::HUB, home_url('/'));
    }

    /**
     * The address of a pathway's page, or '' when this site has none (the pages are off, or a real page of
     * the site's own sits at /pathways/). The report asks for it through this method.
     */
    public static function pathway_url(string $mechanismId): string
    {
        if (!self::enabled() || !empty(self::blocked()[self::BASES['pathway']])) {
            return '';
        }
        $slug = YourPWR_Reference_Data::slug_of('pathway', $mechanismId);

        return $slug !== '' ? self::url('pathway', $slug) : '';
    }

    /** The address of a compound's page, or '' (same rules as pathway_url()). */
    public static function compound_url(string $bioactiveId): string
    {
        if (!self::enabled() || !empty(self::blocked()[self::BASES['compound']])) {
            return '';
        }
        $slug = YourPWR_Reference_Data::slug_of('compound', $bioactiveId);

        return $slug !== '' ? self::url('compound', $slug) : '';
    }

    /** The address of a body system's page by its id (BS001...), or ''. */
    public static function system_url(string $bodySystemId): string
    {
        if (!self::enabled() || !empty(self::blocked()[self::BASES['system']])) {
            return '';
        }
        $slug = YourPWR_Reference_Data::slug_of('system', $bodySystemId);

        return $slug !== '' ? self::url('system', $slug) : '';
    }

    /**
     * Where a vitamin or mineral opens: its popup on the site's Vitamin and Mineral Reference page, when the
     * site has set that page up. '' when it has not, or the name is not one the reference knows.
     */
    public static function nutrient_url(string $name): string
    {
        if (!class_exists('YourPWR_Settings') || !method_exists('YourPWR_Settings', 'vitamin_mineral_reference_url')) {
            return '';
        }
        $page = YourPWR_Settings::vitamin_mineral_reference_url();
        $id = YourPWR_Reference_Data::nutrient_id($name);

        return ($page !== '' && $id !== '') ? $page . '#nutrient-' . $id : '';
    }

    /** The address of a body system's page by its name as the Evidence Library spells it, or ''. */
    public static function system_url_by_name(string $name): string
    {
        foreach (YourPWR_Reference_Data::index()['systems'] as $id => $row) {
            if (strcasecmp(trim((string) ($row['name'] ?? '')), trim($name)) === 0) {
                return self::system_url((string) $id);
            }
        }

        return '';
    }

    /**
     * Where a food page can send people next: the pathways and compounds this food is among the best
     * sources of, each with the address of its page. Empty when the pages are off.
     *
     * @return array{pathways:list<array{name:string,url:string}>,compounds:list<array{name:string,url:string}>}
     */
    public static function food_links(string $foodId, int $limit = 6): array
    {
        $out = ['pathways' => [], 'compounds' => []];
        if (!self::enabled()) {
            return $out;
        }
        foreach (YourPWR_Reference_Data::links_for_food($foodId, $limit) as $kind => $rows) {
            foreach ($rows as $id) {
                $url = $kind === 'pathways' ? self::pathway_url($id) : self::compound_url($id);
                $name = YourPWR_Reference_Data::name_of($kind === 'pathways' ? 'pathway' : 'compound', $id);
                if ($url !== '' && $name !== '') {
                    $out[$kind][] = ['name' => $name, 'url' => $url];
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // What this request is for
    // ------------------------------------------------------------------

    /** True when this request is for one of the three hubs or a page under them. */
    public static function is_reference_request(): bool
    {
        return (string) get_query_var(self::QUERY_VAR) !== '';
    }

    /**
     * What the request names: ['kind' => system|pathway|compound, 'hub' => bool, 'slug' => string,
     * 'data' => the system/pathway/compound or null for a hub], or null when it names nothing that exists.
     */
    public static function current(): ?array
    {
        if (!self::is_reference_request()) {
            return null;
        }
        if (self::$current !== null) {
            return self::$current ?: null;
        }

        $raw = (string) get_query_var(self::QUERY_VAR);
        [$kind, $slug] = array_pad(explode('/', $raw, 2), 2, '');
        $found = false;
        $data = null;

        if (isset(self::BASES[$kind]) && $slug !== '') {
            if ($slug === self::HUB) {
                $found = true;
            } elseif ($kind === 'system') {
                $data = YourPWR_Reference_Data::systems()[$slug] ?? null;
                $found = $data !== null;
            } elseif ($kind === 'pathway') {
                $data = YourPWR_Reference_Data::pathway($slug);
                $found = $data !== null;
            } else {
                $data = YourPWR_Reference_Data::compound($slug);
                $found = $data !== null;
            }
        }

        self::$current = $found ? ['kind' => $kind, 'hub' => $slug === self::HUB, 'slug' => $slug, 'data' => $data] : [];

        return self::$current ?: null;
    }

    /** WordPress would "correct" /pathways/some-slug to something else. */
    public static function keep_address($redirect, $requested)
    {
        return self::is_reference_request() ? false : $redirect;
    }

    /** A valid address is not a 404, although it matches no post. */
    public static function accept_request($preempt, $wp_query)
    {
        if (self::current() !== null) {
            // The request names no post, so WordPress would treat it as the blog home page.
            if ($wp_query instanceof WP_Query) {
                $wp_query->is_home = false;
            }

            return true;
        }

        return $preempt;
    }

    /** Our own header and footer, the same as the theme's other pages, rather than Elementor's. */
    public static function use_site_chrome($own)
    {
        return self::current() !== null ? true : $own;
    }

    public static function take_over(): void
    {
        if (!self::is_reference_request()) {
            return;
        }

        $cur = self::current();
        if ($cur === null) {
            // A made-up address: a real 404, not the home page.
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();

            return;
        }

        status_header(200);
        if (is_user_logged_in()) {
            nocache_headers(); // administrators see "needs a check" notes the visitors' copy does not
        }

        // Not get_header()/get_footer() when the theme has its own start and end
        // (it uses these because Elementor Pro swaps get_header() for its own).
        if (locate_template('parts/doc-start.php') !== '' && locate_template('parts/doc-end.php') !== '') {
            get_template_part('parts/doc-start');
            YourPWR_Reference_Render::output($cur);
            get_template_part('parts/doc-end');
        } else {
            get_header();
            YourPWR_Reference_Render::output($cur);
            get_footer();
        }

        exit;
    }

    // ------------------------------------------------------------------
    // Search details
    // ------------------------------------------------------------------

    private static function hub_name(string $kind): string
    {
        return ['system' => 'Body systems', 'pathway' => 'Pathways', 'compound' => 'Compounds'][$kind] ?? '';
    }

    /** Cuts a sentence to a description's length at a word boundary. */
    private static function trim_to(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if (function_exists('mb_strlen') && mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max - 1), " ,.;:") . '…';
        }

        return $text;
    }

    public static function seo_title(): string
    {
        $cur = self::current();
        if ($cur === null) {
            return '';
        }
        if ($cur['hub']) {
            return [
                'system'   => 'Body systems: how food supports each part of the body',
                'pathway'  => 'Pathways: how food supports the body, with the evidence',
                'compound' => 'Compounds in food: what each one does and where to find it',
            ][$cur['kind']];
        }

        $name = (string) $cur['data']['name'];

        return [
            'system'   => $name . ': how food supports it, with the evidence',
            'pathway'  => $name . ': foods, compounds and the evidence',
            'compound' => $name . ': what it does, where it is found and the evidence',
        ][$cur['kind']];
    }

    public static function seo_description(): string
    {
        $cur = self::current();
        if ($cur === null) {
            return '';
        }

        if ($cur['hub']) {
            return [
                'system'   => 'The ten body systems behind your wellness results, each with the pathways that matter most, the foods that help and the research behind them.',
                'pathway'  => 'Every pathway food can support in the body, in plain English: what it does, which foods and compounds are linked to it and how strong the research is.',
                'compound' => 'The plant compounds and nutrient groups in food, with what each one does, which foods are good sources and the research behind it.',
            ][$cur['kind']];
        }

        $d = $cur['data'];
        if ($cur['kind'] === 'system') {
            $intro = YourPWR_Reference_Data::copy_field('system', (string) $d['id'], 'intro')['text'] ?: (string) $d['description'];

            return self::trim_to($intro, 158);
        }

        $text = (string) $d['plain'];
        if ($d['evidence'] !== '') {
            $text .= ' Research strength: ' . $d['evidence'] . ($d['source'] !== '' ? ', drawing on ' . $d['source'] : '') . '.';
        }

        return self::trim_to($text, 300);
    }

    public static function canonical(): string
    {
        $cur = self::current();
        if ($cur === null) {
            return '';
        }

        return $cur['hub'] ? self::hub_url($cur['kind']) : self::url($cur['kind'], $cur['slug']);
    }

    public static function hook_seo(): void
    {
        if (self::current() === null) {
            return;
        }

        add_filter('document_title_parts', static function ($parts) {
            if (is_array($parts)) {
                $parts['title'] = self::seo_title();
            }

            return $parts;
        });

        if (defined('WPSEO_VERSION')) {
            add_filter('wpseo_title', static fn ($t) => self::seo_title() . ' | ' . get_bloginfo('name'));
            add_filter('wpseo_metadesc', static fn ($d) => self::seo_description());
            add_filter('wpseo_canonical', static fn ($u) => self::canonical());
            add_filter('wpseo_opengraph_url', static fn ($u) => self::canonical());
        } elseif (class_exists('RankMath')) {
            add_filter('rank_math/frontend/title', static fn ($t) => self::seo_title() . ' | ' . get_bloginfo('name'));
            add_filter('rank_math/frontend/description', static fn ($d) => self::seo_description());
            add_filter('rank_math/frontend/canonical', static fn ($u) => self::canonical());
        } elseif (defined('SLIM_SEO_VER') || class_exists('SlimSEO\\Plugin')) {
            add_filter('slim_seo_meta_title', static fn ($t) => self::seo_title(), 20);
            add_filter('slim_seo_meta_description', static fn ($d) => self::seo_description(), 20);
            add_filter('slim_seo_canonical_url', static fn ($u) => self::canonical(), 20);
        } else {
            remove_action('wp_head', 'rel_canonical');
            add_action('wp_head', [self::class, 'print_head_tags'], 1);
        }

        add_action('wp_head', [self::class, 'print_structured_data'], 5);
    }

    public static function print_head_tags(): void
    {
        $url = self::canonical();
        if ($url === '') {
            return;
        }
        $desc = self::seo_description();

        echo '<link rel="canonical" href="' . esc_url($url) . '">' . "\n";
        echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<meta property="og:type" content="article">' . "\n";
        echo '<meta property="og:title" content="' . esc_attr(self::seo_title()) . '">' . "\n";
        echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n";
        echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n";
        echo '<meta property="og:site_name" content="' . esc_attr(get_bloginfo('name')) . '">' . "\n";
    }

    /**
     * Search details: a breadcrumb through the layers (home, hub, body system, page) and a web page that
     * names its sources. A body system also lists its pathways.
     *
     * @return array<string,mixed>
     */
    public static function structured_graph(): array
    {
        $cur = self::current();
        $crumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => home_url('/')]];
        $graph = [];

        if ($cur === null) {
            return ['@context' => 'https://schema.org', '@graph' => []];
        }

        $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => self::hub_name($cur['kind']), 'item' => self::hub_url($cur['kind'])];

        $page = [
            '@type'       => $cur['hub'] ? 'CollectionPage' : 'WebPage',
            'name'        => self::seo_title(),
            'url'         => self::canonical(),
            'description' => self::seo_description(),
            'inLanguage'  => 'en-GB',
            'isPartOf'    => ['@type' => 'WebSite', 'name' => get_bloginfo('name'), 'url' => home_url('/')],
        ];

        if (!$cur['hub']) {
            $d = $cur['data'];
            $page['about'] = ['@type' => 'Thing', 'name' => (string) $d['name']];

            if ($cur['kind'] === 'pathway' && !empty($d['systems'][0])) {
                $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => (string) $d['systems'][0]['name'], 'item' => self::url('system', (string) $d['systems'][0]['slug'])];
            }
            $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => (string) $d['name'], 'item' => self::canonical()];

            $citations = [];
            foreach ((array) ($d['citations'] ?? []) as $c) {
                if (!empty($c['title']) && !empty($c['url'])) {
                    $citations[] = ['@type' => 'CreativeWork', 'name' => (string) $c['title'], 'url' => (string) $c['url']];
                }
            }
            if ($citations) {
                $page['citation'] = $citations;
            }
            if (class_exists('YourPWR_Evidence_Guide')) {
                $checked = YourPWR_Evidence_Guide::meta()['sourcesChecked'];
                if ($checked !== '') {
                    $page['dateModified'] = $checked;
                }
            }
            $graph[] = $page;

            if ($cur['kind'] === 'system') {
                $items = [];
                foreach ((array) $d['pathways'] as $i => $p) {
                    $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => (string) $p['name'], 'url' => self::url('pathway', (string) $p['slug'])];
                }
                $graph[] = ['@type' => 'ItemList', 'name' => (string) $d['name'] . ' pathways', 'numberOfItems' => count($items), 'itemListElement' => $items];
            }
        } else {
            $graph[] = $page;
        }

        $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs];

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }

    public static function print_structured_data(): void
    {
        $json = wp_json_encode(self::structured_graph(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        if (is_string($json)) {
            wp_print_inline_script_tag($json, ['type' => 'application/ld+json']);
        }
    }

    // ------------------------------------------------------------------
    // Sitemap (WordPress's own; Yoast and Rank Math keep their own)
    // ------------------------------------------------------------------

    public static function register_sitemap($sitemaps): void
    {
        if (!class_exists('WP_Sitemaps_Provider') || !function_exists('wp_register_sitemap_provider')) {
            return;
        }

        require_once YOURPWR_PLUGIN_DIR . 'includes/class-food-guide-sitemap.php';
        wp_register_sitemap_provider(self::SITEMAP, new YourPWR_Food_Guide_Sitemap(self::SITEMAP, [self::class, 'all_urls']));
    }

    /** @return string[] */
    public static function all_urls(): array
    {
        if (!get_option('permalink_structure')) {
            return [];
        }

        $blocked = self::blocked();
        $urls = [];
        foreach (self::BASES as $kind => $base) {
            if (!empty($blocked[$base])) {
                continue;
            }
            $urls[] = self::hub_url($kind);
            foreach (array_keys(YourPWR_Reference_Data::slugs($kind)) as $slug) {
                $urls[] = self::url($kind, (string) $slug);
            }
        }

        return $urls;
    }
}
