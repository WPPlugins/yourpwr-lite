<?php

declare(strict_types=1);

use YourPWR\Reports\BodySystemJourneyResolver;
use YourPWR\Reports\FoodInfoModal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Everything the Food Guide needs that is not drawing the page itself:
 *
 *  - the food catalogue INDEX (id, name, scientific name, group) and the list of
 *    food GROUPS, read from taxonomy/foods.json and cached;
 *  - one real, crawlable page per food group, at /<food-guide-page>/<group>/,
 *    with its own title, description, canonical address and structured data;
 *  - two small public, cacheable REST routes: one returns a single food's full
 *    detail (what the "more information" popup shows), the other returns the
 *    compact search index.
 *
 * Why it exists (plan items 6 and 48, 26 Oct 2026): the Food Guide used to print
 * all 690 foods, and 6 MB of embedded popup data, on one page about 100,000
 * pixels tall. It now prints a hub of food groups; each group is its own page
 * of at most about 85 foods, and the popup data for a food is fetched the first
 * time that food is opened.
 *
 * How the group pages are routed: the page that holds the [yourpwr_food_reference]
 * shortcode is remembered the first time the shortcode renders on it (see
 * remember_page()); a rewrite rule is then added for <that page's address>/<group>/.
 * Nothing needs setting up by the site owner, and the page can be moved or
 * renamed (the rule follows the page's address). On a site with plain
 * permalinks the group address falls back to ?yourpwr_food_group=<group>.
 */
class YourPWR_Food_Guide
{
    use YourPWR_Guide_Routing;

    public const QUERY_VAR = 'yourpwr_food_group';

    private const OPT_PAGES = 'yourpwr_food_guide_pages';
    private const OPT_HASH  = 'yourpwr_food_guide_rules_hash';
    private const SITEMAP   = 'foodguide';
    private const HUB_TITLE = 'Food Guide';

    /** Index and detail data change only with a plugin release. */
    private const CACHE_SECONDS = 2592000; // 30 days

    /** A short, plain-English line for each group, shown on the hub and at the top of the group page. */
    private const BLURBS = [
        'Algae & Botanicals'       => 'Spirulina, chlorella and other nutrient-dense algae and concentrated whole foods that do not fit the usual produce groups.',
        'Beans & Legumes'          => 'Beans, lentils, peas and pulses: low-cost sources of fibre, plant protein, folate and minerals.',
        'Beverages'                => 'Tea, coffee and other drinks, and the plant compounds they provide.',
        'Dairy'                    => 'Milk, yoghurt, cheese and other dairy foods, a main source of calcium and protein for many people.',
        'Eggs'                     => 'Eggs and egg products: complete protein with choline, B vitamins and vitamin D.',
        'Fermented Foods'          => 'Foods made by natural fermentation, such as sauerkraut, kimchi and miso, studied for their links to gut health.',
        'Fish & Seafood'           => 'Oily and white fish and shellfish: protein, iodine, selenium and, in oily fish, omega-3 fats.',
        'Fruit'                    => 'Fresh, frozen and dried fruit, valued for vitamin C, fibre and plant compounds.',
        'Herbs & Spices'           => 'Culinary herbs and spices, eaten in small amounts but rich in plant compounds.',
        'Meat & Poultry'           => 'Meat and poultry: protein, iron, zinc and vitamin B12.',
        'Nuts & Seeds'             => 'Tree nuts and edible seeds: healthy fats, protein, fibre, vitamin E and minerals.',
        'Oils & Fats'              => 'Cooking oils and fats, and what each contributes in types of fat and vitamin E.',
        'Plant-Based Alternatives' => 'Plant-based substitutes for milk, meat and other foods, and how their nutrients compare.',
        'Sea Vegetables'           => 'Edible seaweeds, a natural source of iodine and minerals.',
        'Vegetables'               => 'Leafy greens, roots, brassicas and other vegetables: fibre, folate, vitamin K and plant compounds.',
        'Wholegrains'              => 'Whole cereal grains that keep their bran and germ: fibre, B vitamins and minerals.',
    ];

    private static ?array $index = null;
    private static ?array $groups = null;

    public static function register(): void
    {
        self::register_routing();
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    // ------------------------------------------------------------------
    // Data: index and groups
    // ------------------------------------------------------------------

    /**
     * @return array<int,array{id:string,name:string,sci:string,group:string,slug:string}>
     *         Every food, A to Z. No descriptions or nutrition: just enough to
     *         draw a tile and to search.
     */
    public static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $key = 'yourpwr_food_index_' . self::version();
        $cached = get_transient($key);
        if (is_array($cached) && $cached) {
            return self::$index = $cached;
        }

        $file = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/foods.json';
        $decoded = file_exists($file) ? json_decode((string) file_get_contents($file), true) : null;
        $foods = is_array($decoded) ? ($decoded['foods'] ?? []) : [];

        $index = [];
        foreach ($foods as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $group = (string) ($entry['foodGroupName'] ?? '');
            $index[] = [
                'id'    => $id,
                'name'  => (string) ($entry['name'] ?? $id),
                'sci'   => (string) ($entry['scientificName'] ?? ''),
                'group' => $group,
                'slug'  => self::group_slug($group),
            ];
        }

        usort($index, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        if ($index) {
            set_transient($key, $index, self::CACHE_SECONDS);
        }

        return self::$index = $index;
    }

    public static function group_slug(string $groupName): string
    {
        return sanitize_title(str_replace('&', 'and', $groupName));
    }

    /**
     * @return array<string,array{name:string,slug:string,count:int,blurb:string,sample:string[],ids:string[]}>
     *         Keyed by slug, A to Z by name.
     */
    public static function groups(): array
    {
        if (self::$groups !== null) {
            return self::$groups;
        }

        $groups = [];
        foreach (self::index() as $food) {
            if ($food['group'] === '') {
                continue;
            }
            $slug = $food['slug'];
            if (!isset($groups[$slug])) {
                $groups[$slug] = [
                    'name'   => $food['group'],
                    'slug'   => $slug,
                    'count'  => 0,
                    'blurb'  => self::BLURBS[$food['group']] ?? '',
                    'sample' => [],
                    'ids'    => [],
                ];
            }
            $groups[$slug]['count']++;
            $groups[$slug]['ids'][] = $food['id'];
            if (count($groups[$slug]['sample']) < 3) {
                $groups[$slug]['sample'][] = $food['id'];
            }
        }

        uasort($groups, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return self::$groups = $groups;
    }

    public static function version(): string
    {
        return defined('YOURPWR_PLUGIN_VERSION') ? (string) YOURPWR_PLUGIN_VERSION : '1';
    }

    // ------------------------------------------------------------------
    // Group pages: the routing, titles and sitemap come from YourPWR_Guide_Routing
    // ------------------------------------------------------------------

    public static function seo_description(array $group): string
    {
        return 'Browse ' . $group['count'] . ' foods in the ' . $group['name']
            . ' group: the nutrients each one provides, the body systems it supports and the evidence behind it.';
    }

    /** @return string[] The food names on a group page, for its item-list structured data. */
    public static function structured_items(array $group): array
    {
        $byId = [];
        foreach (self::index() as $food) {
            $byId[$food['id']] = $food['name'];
        }

        $names = [];
        foreach ($group['ids'] as $id) {
            if (isset($byId[$id])) {
                $names[] = $byId[$id];
            }
        }

        return $names;
    }

    // ------------------------------------------------------------------
    // REST: one food, and the search index
    // ------------------------------------------------------------------

    public static function register_routes(): void
    {
        register_rest_route('yourpwr/v1', '/food', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'rest_food'],
            'permission_callback' => '__return_true',
            'args'                => [
                'id' => [
                    'required'          => true,
                    'type'              => 'string',
                    'validate_callback' => static fn ($value) => (bool) preg_match('/^FD\d{1,5}$/', (string) $value),
                ],
            ],
        ]);

        register_rest_route('yourpwr/v1', '/body-system', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'rest_body_system'],
            'permission_callback' => '__return_true',
            'args'                => [
                'id' => [
                    'required'          => true,
                    'type'              => 'string',
                    'validate_callback' => static fn ($value) => (bool) preg_match('/^BS\d{3}$/', (string) $value),
                ],
            ],
        ]);

        register_rest_route('yourpwr/v1', '/food-index', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'rest_index'],
            'permission_callback' => '__return_true',
        ]);
    }

    public static function rest_food(WP_REST_Request $request)
    {
        $id = (string) $request->get_param('id');
        $data = self::food_data($id);

        if ($data === null) {
            return new WP_Error('yourpwr_food_not_found', 'No such food.', ['status' => 404]);
        }

        return self::cacheable(new WP_REST_Response($data, 200));
    }

    public static function rest_body_system(WP_REST_Request $request)
    {
        $data = self::body_system_data((string) $request->get_param('id'));

        if ($data === null) {
            return new WP_Error('yourpwr_body_system_not_found', 'No such body system.', ['status' => 404]);
        }

        return self::cacheable(new WP_REST_Response($data, 200));
    }

    public static function rest_index(WP_REST_Request $request)
    {
        $foods = [];
        foreach (self::index() as $food) {
            $foods[] = [$food['id'], $food['name'], $food['sci'], $food['group'], $food['slug']];
        }

        return self::cacheable(new WP_REST_Response(['v' => self::version(), 'foods' => $foods], 200));
    }

    private static function cacheable(WP_REST_Response $response): WP_REST_Response
    {
        // The address carries the plugin version (?v=), so a long life is safe:
        // a new release is a new address.
        $response->header('Cache-Control', 'public, max-age=604800');

        return $response;
    }

    /**
     * What the popup shows for one food. Built from the monograph, nutrition facts
     * and pathway files on the first request, then kept.
     */
    public static function food_data(string $id): ?array
    {
        $key = 'yourpwr_food_' . self::version() . '_' . $id;
        $cached = get_transient($key);
        if (is_array($cached) && $cached) {
            return $cached;
        }

        $record = YourPWR_Food_Reference::buildOne($id);
        if ($record === null) {
            return null;
        }

        $data = FoodInfoModal::buildData([$record], YOURPWR_PLUGIN_DIR . 'knowledgebase')[$id] ?? null;
        if (!is_array($data)) {
            return null;
        }

        set_transient($key, $data, self::CACHE_SECONDS);

        return $data;
    }

    /**
     * What the body-system overlay shows for one body system, in both of its
     * views ("full" = by mechanism, "simple" = by vitamin/mineral). The two
     * resolvers build all ten systems in one pass, so the first request
     * stores all ten and later ones are a single lookup.
     *
     * @return array{full:array,simple:array}|null
     */
    public static function body_system_data(string $id): ?array
    {
        $key = 'yourpwr_bs_' . self::version() . '_' . $id;
        $cached = get_transient($key);
        if (is_array($cached) && $cached) {
            return $cached;
        }

        $path = YOURPWR_PLUGIN_DIR . 'knowledgebase';
        $full = BodySystemJourneyResolver::buildAll($path);
        $simple = BodySystemJourneyResolver::buildAllSimplified($path);

        $result = null;
        foreach ($full as $bsId => $entry) {
            $pair = ['full' => $entry, 'simple' => $simple[$bsId] ?? new \stdClass()];
            set_transient('yourpwr_bs_' . self::version() . '_' . $bsId, $pair, self::CACHE_SECONDS);
            if ($bsId === $id) {
                $result = $pair;
            }
        }

        return $result;
    }
}
