<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The part the Food Guide (YourPWR_Food_Guide) and the Evidence Library
 * (YourPWR_Evidence_Guide) share: giving each "group" of a reference page its own
 * real address, so search engines can list each one.
 *
 *  - The page that holds the shortcode is remembered the first time the
 *    shortcode renders on it, and a rewrite rule is added for
 *    <that page's address>/<group>/. Nothing needs setting up by the site
 *    owner, and the rule follows the page if it is renamed or moved. On a site
 *    with plain permalinks the group address falls back to ?<query var>=<group>.
 *  - A group page gets its own title, description, canonical address,
 *    breadcrumb and item-list structured data (handed to Yoast SEO, Rank Math
 *    or Slim SEO when one of them is active, instead of printed twice), and an
 *    entry in the XML sitemap (WordPress's own, or Slim SEO's, which replaces
 *    it).
 *  - An address for a group that does not exist is a real 404.
 *
 * Each class that uses this trait gets its OWN copy of the static properties
 * below, so the two guides never share state. The using class must define:
 *
 *   const QUERY_VAR, OPT_PAGES, OPT_HASH, SITEMAP, HUB_TITLE;
 *   static groups(): array   (keyed by slug: name, slug, count, blurb)
 *   static seo_description(array $group): string
 *   static structured_items(array $group): string[]   (names for the item list)
 */
trait YourPWR_Guide_Routing
{
    private static ?array $pageIds = null;

    public static function register_routing(): void
    {
        add_action('init', [self::class, 'add_rules'], 20);
        add_filter('query_vars', [self::class, 'register_query_var']);
        add_action('template_redirect', [self::class, 'check_group_exists'], 1);
        add_filter('redirect_canonical', [self::class, 'keep_group_address'], 10, 2);
        add_action('wp', [self::class, 'hook_seo']);
        add_action('wp_sitemaps_init', [self::class, 'register_sitemap']);
        // Slim SEO switches WordPress's own sitemap off and builds /sitemap.xml
        // itself; this action fires inside each page's entry there.
        add_action('slim_seo_sitemap_post', [self::class, 'slim_seo_sitemap_entries']);
    }

    private static function slim_seo_active(): bool
    {
        return defined('SLIM_SEO_VER') || class_exists('SlimSEO\\Plugin');
    }

    /** @return int[] */
    private static function page_ids(): array
    {
        if (self::$pageIds !== null) {
            return self::$pageIds;
        }

        $ids = [];
        foreach ((array) get_option(self::OPT_PAGES, []) as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return self::$pageIds = array_values(array_unique($ids));
    }

    /**
     * Called by the shortcode every time it renders on a page. The first time
     * it sees a page it records it and adds that page's group rules straight
     * away.
     */
    public static function remember_page(): void
    {
        if (!function_exists('is_singular') || !is_singular('page')) {
            return;
        }

        $id = (int) get_queried_object_id();
        if ($id < 1 || in_array($id, self::page_ids(), true)) {
            return;
        }

        $ids = self::page_ids();
        $ids[] = $id;
        self::$pageIds = $ids;
        update_option(self::OPT_PAGES, $ids, false);

        self::add_rules();
        flush_rewrite_rules(false);
        update_option(self::OPT_HASH, self::rules_hash(), false);
    }

    /** True when the page being shown is one that carries the shortcode. */
    public static function is_guide_page(): bool
    {
        if (!function_exists('is_singular') || !is_singular('page')) {
            return false;
        }

        return in_array((int) get_queried_object_id(), self::page_ids(), true);
    }

    /** The address a page's group rules hang off, or null if it cannot take rules. */
    private static function page_uri(int $id): ?string
    {
        $post = get_post($id);
        if (!$post || $post->post_type !== 'page' || $post->post_status !== 'publish') {
            return null;
        }
        if ((int) get_option('page_on_front') === $id) {
            return null; // the home page has no address to hang a sub-address off
        }

        $uri = get_page_uri($post);

        return is_string($uri) && $uri !== '' ? $uri : null;
    }

    public static function add_rules(): void
    {
        foreach (self::page_ids() as $id) {
            $uri = self::page_uri($id);
            if ($uri === null) {
                continue;
            }
            add_rewrite_rule(
                '^' . preg_quote($uri, '#') . '/([a-z0-9-]+)/?$',
                'index.php?page_id=' . $id . '&' . self::QUERY_VAR . '=$matches[1]',
                'top'
            );
        }

        // If a page was renamed or moved, the stored rules are out of date:
        // flush once, late enough that every rule has been added.
        if (function_exists('current_action') && current_action() === 'init' && get_option(self::OPT_HASH) !== self::rules_hash()) {
            add_action('wp_loaded', [self::class, 'flush_once'], 99);
        }
    }

    public static function flush_once(): void
    {
        flush_rewrite_rules(false);
        update_option(self::OPT_HASH, self::rules_hash(), false);
    }

    private static function rules_hash(): string
    {
        $uris = [];
        foreach (self::page_ids() as $id) {
            $uri = self::page_uri($id);
            if ($uri !== null) {
                $uris[$id] = $uri;
            }
        }

        return md5((string) wp_json_encode($uris));
    }

    public static function register_query_var($vars)
    {
        $vars = is_array($vars) ? $vars : [];
        $vars[] = self::QUERY_VAR;

        return $vars;
    }

    /** The group being shown on this request, or null for the hub. */
    public static function current_group(): ?array
    {
        if (!self::is_guide_page()) {
            return null;
        }

        $slug = (string) get_query_var(self::QUERY_VAR);
        if ($slug === '') {
            return null;
        }

        return self::groups()[$slug] ?? null;
    }

    /** An address for a group that does not exist is a real 404, not the hub page. */
    public static function check_group_exists(): void
    {
        if (!self::is_guide_page()) {
            return;
        }

        $slug = (string) get_query_var(self::QUERY_VAR);
        if ($slug === '' || isset(self::groups()[$slug])) {
            return;
        }

        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /** WordPress would "correct" /food-guide/fish-and-seafood/ back to /food-guide/. */
    public static function keep_group_address($redirect, $requested)
    {
        if (get_query_var(self::QUERY_VAR) !== '') {
            return false;
        }

        return $redirect;
    }

    /** Address of the hub page (the page the shortcode is on). */
    public static function hub_url(): string
    {
        $id = (int) get_queried_object_id();

        return $id > 0 ? (string) get_permalink($id) : '';
    }

    public static function group_url(string $slug): string
    {
        $id = (int) get_queried_object_id();
        if ($id < 1) {
            return '';
        }

        $base = (string) get_permalink($id);

        if (get_option('permalink_structure') && self::page_uri($id) !== null) {
            return trailingslashit($base) . $slug . '/';
        }

        return add_query_arg(self::QUERY_VAR, $slug, $base);
    }

    // ------------------------------------------------------------------
    // Search engine details for a group page
    // ------------------------------------------------------------------

    public static function seo_title(array $group, string $pageTitle): string
    {
        return $group['name'] . ' – ' . ($pageTitle !== '' ? $pageTitle : self::HUB_TITLE);
    }

    public static function hook_seo(): void
    {
        $group = self::current_group();
        if ($group === null) {
            return;
        }

        add_filter('document_title_parts', [self::class, 'filter_title_parts']);
        add_filter('the_title', [self::class, 'filter_page_heading'], 10, 2);

        // Yoast SEO and Rank Math own the title, description and canonical when
        // they are active: give them our values rather than printing duplicates.
        if (defined('WPSEO_VERSION')) {
            add_filter('wpseo_title', [self::class, 'filter_seo_plugin_title']);
            add_filter('wpseo_metadesc', [self::class, 'filter_seo_plugin_description']);
            add_filter('wpseo_canonical', [self::class, 'filter_seo_plugin_canonical']);
            add_filter('wpseo_opengraph_url', [self::class, 'filter_seo_plugin_canonical']);
        } elseif (class_exists('RankMath')) {
            add_filter('rank_math/frontend/title', [self::class, 'filter_seo_plugin_title']);
            add_filter('rank_math/frontend/description', [self::class, 'filter_seo_plugin_description']);
            add_filter('rank_math/frontend/canonical', [self::class, 'filter_seo_plugin_canonical']);
        } elseif (self::slim_seo_active()) {
            add_filter('slim_seo_meta_title', [self::class, 'filter_slim_seo_title'], 20);
            add_filter('slim_seo_meta_description', [self::class, 'filter_seo_plugin_description'], 20);
            add_filter('slim_seo_canonical_url', [self::class, 'filter_seo_plugin_canonical'], 20);
        } else {
            remove_action('wp_head', 'rel_canonical');
            add_action('wp_head', [self::class, 'print_head_tags'], 1);
        }

        add_action('wp_head', [self::class, 'print_structured_data'], 5);
    }

    private static function page_title(): string
    {
        $id = (int) get_queried_object_id();

        return $id > 0 ? html_entity_decode((string) get_post_field('post_title', $id), ENT_QUOTES, 'UTF-8') : '';
    }

    public static function filter_title_parts($parts)
    {
        $group = self::current_group();
        if ($group !== null && is_array($parts)) {
            $parts['title'] = self::seo_title($group, self::page_title());
        }

        return $parts;
    }

    public static function filter_seo_plugin_title($title)
    {
        $group = self::current_group();

        return $group !== null ? self::seo_title($group, self::page_title()) . ' | ' . get_bloginfo('name') : $title;
    }

    /**
     * Slim SEO passes either the whole title or only its page part, and the
     * documentation does not say which. So the site name is added only when
     * the title it handed us already carried it.
     */
    public static function filter_slim_seo_title($title)
    {
        $group = self::current_group();
        if ($group === null) {
            return $title;
        }

        $new = self::seo_title($group, self::page_title());
        $site = (string) get_bloginfo('name');

        if ($site !== '' && is_string($title) && stripos($title, $site) !== false) {
            $separator = (string) apply_filters('document_title_separator', '-'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter, used to match the site's title separator.
            $new .= ' ' . trim($separator) . ' ' . $site;
        }

        return $new;
    }

    public static function filter_seo_plugin_description($desc)
    {
        $group = self::current_group();

        return $group !== null ? self::seo_description($group) : $desc;
    }

    public static function filter_seo_plugin_canonical($url)
    {
        $group = self::current_group();

        return $group !== null ? self::group_url($group['slug']) : $url;
    }

    /** The main heading of a group page is the group's name, not the hub page's title. */
    public static function filter_page_heading($title, $id = 0)
    {
        $group = self::current_group();

        if ($group !== null && in_the_loop() && is_main_query() && (int) $id === (int) get_queried_object_id()) {
            return esc_html((string) $group['name']);
        }

        return $title;
    }

    public static function print_head_tags(): void
    {
        $group = self::current_group();
        if ($group === null) {
            return;
        }

        echo '<link rel="canonical" href="' . esc_url(self::group_url($group['slug'])) . '">' . "\n";
        echo '<meta name="description" content="' . esc_attr(self::seo_description($group)) . '">' . "\n";
    }

    public static function print_structured_data(): void
    {
        $group = self::current_group();
        if ($group === null) {
            return;
        }

        $items = [];
        $position = 1;
        foreach (self::structured_items($group) as $name) {
            $items[] = ['@type' => 'ListItem', 'position' => $position++, 'name' => $name];
        }

        $data = [
            '@context' => 'https://schema.org',
            '@graph'   => [
                [
                    '@type'           => 'BreadcrumbList',
                    'itemListElement' => [
                        ['@type' => 'ListItem', 'position' => 1, 'name' => self::page_title() ?: self::HUB_TITLE, 'item' => self::hub_url()],
                        ['@type' => 'ListItem', 'position' => 2, 'name' => $group['name'], 'item' => self::group_url($group['slug'])],
                    ],
                ],
                [
                    '@type'           => 'ItemList',
                    'name'            => $group['name'],
                    'numberOfItems'   => count($items),
                    'itemListElement' => $items,
                ],
            ],
        ];

        // A guide whose group pages are not all lists of items (the Evidence Library's
        // entry pages) can hand back its own graph for a group.
        if (method_exists(self::class, 'structured_graph')) {
            $own = self::structured_graph($group);
            if (is_array($own)) {
                $data = $own;
            }
        }

        $json = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        if (is_string($json)) {
            wp_print_inline_script_tag($json, ['type' => 'application/ld+json']);
        }
    }

    // ------------------------------------------------------------------
    // Sitemap (WordPress's own, and Slim SEO's; Yoast and Rank Math keep their own)
    // ------------------------------------------------------------------

    public static function register_sitemap($sitemaps): void
    {
        if (!class_exists('WP_Sitemaps_Provider') || !function_exists('wp_register_sitemap_provider')) {
            return;
        }

        require_once YOURPWR_PLUGIN_DIR . 'includes/class-food-guide-sitemap.php';
        wp_register_sitemap_provider(self::SITEMAP, new YourPWR_Food_Guide_Sitemap(self::SITEMAP, [self::class, 'all_group_urls']));
    }

    /** @return string[] The group-page addresses under one guide page. */
    private static function group_urls_for(int $id): array
    {
        if (self::page_uri($id) === null || !get_option('permalink_structure')) {
            return [];
        }

        $base = trailingslashit((string) get_permalink($id));
        $urls = [];
        foreach (self::groups() as $group) {
            $urls[] = $base . $group['slug'] . '/';
        }

        return $urls;
    }

    /** @return string[] Every group-page address, for the sitemap. */
    public static function all_group_urls(): array
    {
        $urls = [];

        foreach (self::page_ids() as $id) {
            foreach (self::group_urls_for($id) as $url) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * Slim SEO's sitemap: its action fires once per page, after that page's
     * <url> entry is written but before it is closed. For a guide page the
     * entry is closed here, every group address is written after it, and the
     * last one is left open for Slim SEO to close.
     */
    public static function slim_seo_sitemap_entries($post): void
    {
        if (!($post instanceof WP_Post) || !in_array((int) $post->ID, self::page_ids(), true)) {
            return;
        }

        $urls = self::group_urls_for((int) $post->ID);
        if (!$urls) {
            return;
        }

        echo "\t</url>\n";
        $last = count($urls) - 1;
        foreach ($urls as $i => $url) {
            echo "\t<url>\n";
            echo "\t\t<loc>", esc_url($url), "</loc>\n";
            if ($i < $last) {
                echo "\t</url>\n";
            }
        }
    }
}
