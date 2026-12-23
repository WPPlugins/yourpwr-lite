<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Advisor Hub (7 Oct 2026): the one front-facing page a Wellness Advisor
 * lives in, so the site admin never has to send anyone into wp-admin.
 *
 * Activation creates an ordinary WordPress page, "Advisor Hub", holding the
 * [yourpwr_advisor_hub] shortcode. It therefore sits inside the site's own theme
 * (header, menu, footer) and the admin can move it, rename it or add it to a
 * menu like any other page. The shortcode renders:
 *
 *   - logged out:      a login form (with lost password)
 *   - logged in advisor: an app-style area with tabs, Home / Prospects /
 *                      Share / My profile / Help
 *   - logged in other: a short explanation (admins get links to manage advisors)
 *
 * Everything is resolved from the logged-in session through
 * YourPWR_Portal_Controller::resolve_current_consultant(), never from a request
 * value, so one advisor can never see another's data. The page is sent with
 * no-cache headers (it carries a security token and one person's data).
 *
 * "Keep advisors out of wp-admin" (on by default, a setting): a user whose
 * ONLY role is Wellness Advisor is sent to the hub after login, has no admin
 * bar and is redirected away from wp-admin. Anyone with another role (an
 * administrator who is also an advisor, a shop manager) is left alone.
 *
 * The old /yourpwr/portal/ URL and the separate shortcodes keep working;
 * /yourpwr/portal/ forwards to the hub when there is one.
 */
final class YourPWR_Advisor_Hub
{
    public const SHORTCODE = 'yourpwr_advisor_hub';

    public const OPTION_PAGE_ID = 'yourpwr_hub_page_id';
    public const OPTION_PAGE_CREATED = 'yourpwr_hub_page_created';
    public const OPTION_LOCKDOWN = 'yourpwr_hub_lockdown';
    public const OPTION_ACCENT = 'yourpwr_hub_accent';
    public const OPTION_WELCOME_TEXT = 'yourpwr_hub_welcome_text';

    public const DEFAULT_ACCENT = '#2f7d52';
    public const WELCOME_TEXT_MAX = 600;

    public const META_LAST_LOGIN = 'yourpwr_last_login';

    private const RECREATE_ACTION = 'yourpwr_hub_recreate';

    /** @var array<string, string> */
    public const TABS = [
        'home'      => 'Home',
        'prospects' => 'Prospects',
        'clients'   => 'Clients', // the label is the site's own word, see with_labels()
        'guides'    => 'Guide sign-ups',
        'contacts'  => 'Contacts',
        'share'     => 'Share',
        'posts'     => 'Social posts',
        'card'      => 'My card',
        'profile'   => 'My profile',
        'help'      => 'Help',
    ];

    /**
     * The tabs this site shows. Files is part of Pro, so Lite sites do not
     * get the tab at all.
     *
     * @return array<string, string>
     */
    public static function tabs(): array
    {
        return self::with_labels(self::TABS);
    }

    /**
     * The tab names as this site reads them: the Clients tab takes the site's own word for a client.
     *
     * @param array<string, string> $tabs
     * @return array<string, string>
     */
    private static function with_labels(array $tabs): array
    {
        $tabs['clients'] = YourPWR_Client_Word::plural();

        return $tabs;
    }

    public static function register(): void
    {
        add_shortcode(self::SHORTCODE, [self::class, 'render']);

        // The hub page is made once, when the plugin is activated (see
        // YourPWR_Activator), and never as a side effect of someone visiting the
        // site. Sites that were updated rather than activated pick it up the next
        // time an administrator opens wp-admin.
        add_action('admin_init', [self::class, 'maybe_create_page'], 30);

        add_action('template_redirect', [self::class, 'send_no_cache_headers'], 1);
        add_filter('wp_robots', [self::class, 'robots']);

        add_filter('login_redirect', [self::class, 'login_redirect'], 20, 3);
        add_filter('show_admin_bar', [self::class, 'admin_bar']);
        add_action('admin_init', [self::class, 'keep_out_of_admin'], 1);
        add_action('wp_login_failed', [self::class, 'login_failed']);
        add_action('wp_login', [self::class, 'record_login'], 10, 2);

        add_action('admin_post_' . self::RECREATE_ACTION, [self::class, 'handle_recreate']);

        // Hub forms post to the hub page itself and are handled here, after the other hubs have registered.
        add_action('init', [self::class, 'maybe_dispatch'], 30);
    }

    /**
     * Where an Advisor Hub form or download link points.
     *
     * Posting to wp-admin/admin-post.php is unreliable for advisors: many "keep members out of
     * wp-admin" plugins and snippets send non-admins from there to the home page, so a save quietly
     * does nothing. The hub posts to its own page instead, and maybe_dispatch() hands the request to
     * the same handlers admin-post.php would have. Inside wp-admin, admin-post.php is still used.
     */
    public static function post_url(): string
    {
        if (function_exists('is_admin') && is_admin()) {
            return admin_url('admin-post.php');
        }

        return self::page_url() ?? home_url('/');
    }

    /**
     * Runs a hub action that arrived on an ordinary page instead of admin-post.php.
     *
     * Only for logged-in people and only for actions this plugin registered for admin-post.php. Those
     * handlers already check who is asking and the nonce themselves, exactly as when they are reached
     * through admin-post.php, so this adds no new way in.
     */
    public static function maybe_dispatch(): void
    {
        if ((function_exists('is_admin') && is_admin()) || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }

        $method = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')));

        if ($method !== 'POST' && $method !== 'GET') {
            return;
        }

        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification

        if ($action === '' || strpos($action, 'yourpwr_') !== 0 || !is_user_logged_in() || !has_action('admin_post_' . $action)) {
            return;
        }

        do_action('admin_post_' . $action); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own admin_post_{action} hook, which the hub forms are registered on.
    }

    // ------------------------------------------------------------- the page

    /**
     * Makes (or finds) the hub page, once. Only an administrator in wp-admin
     * can trigger it, so a visitor on the public site, or a request to
     * admin-ajax.php, never creates content.
     */
    public static function maybe_create_page(): void
    {
        if (get_option(self::OPTION_PAGE_CREATED) === '1') {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        self::set_up_page();
    }

    /**
     * The one place the hub page is looked for and, failing that, made. Used
     * on activation and by maybe_create_page(). Safe to call twice: a page
     * already adopted or created is left alone.
     */
    public static function set_up_page(): int
    {
        if (self::adopt_page() > 0) {
            return (int) get_option(self::OPTION_PAGE_ID, 0);
        }

        // Two requests arriving together must not each create a page:
        // add_option() only succeeds once.
        if (!add_option('yourpwr_hub_page_lock', (string) time(), '', false)) {
            return 0;
        }

        $id = self::ensure_page();

        if ($id === 0) {
            delete_option('yourpwr_hub_page_lock'); // try again next time
        }

        return $id;
    }

    /**
     * A page already living at /advisor-hub/ (a theme can make one from its
     * own template) is the hub page, even though it was not created here.
     * Without this the plugin has no hub address: logins go to the old portal
     * URL and the hub page is cached and indexed like any other.
     *
     * Returns the adopted page's ID, or 0 when there is nothing to adopt.
     */
    public static function adopt_page(): int
    {
        $id = (int) get_option(self::OPTION_PAGE_ID, 0);
        $status = $id > 0 ? get_post_status($id) : false;

        if ($status === 'publish') {
            if (get_option(self::OPTION_PAGE_CREATED) !== '1') {
                update_option(self::OPTION_PAGE_CREATED, '1');
            }

            return $id;
        }

        $page = get_page_by_path('advisor-hub', OBJECT, 'page');

        if ($page instanceof WP_Post && $page->post_status === 'publish') {
            update_option(self::OPTION_PAGE_ID, (int) $page->ID);
            update_option(self::OPTION_PAGE_CREATED, '1');

            return (int) $page->ID;
        }

        return 0;
    }

    /**
     * The hub page's ID, creating it if the site has none. Never recreates a
     * page the admin has since trashed or deleted unless $force (the Settings
     * "Create the page again" button).
     */
    public static function ensure_page(bool $force = false): int
    {
        $existing = (int) get_option(self::OPTION_PAGE_ID, 0);
        $status = $existing > 0 ? get_post_status($existing) : false;

        if ($status !== false && $status !== 'trash') {
            update_option(self::OPTION_PAGE_CREATED, '1');

            return $existing;
        }

        if (!$force && get_option(self::OPTION_PAGE_CREATED) === '1') {
            return 0;
        }

        // A page that already holds the shortcode (placed by hand) is used as is.
        $found = get_posts([
            'post_type'        => 'page',
            'post_status'      => ['publish', 'draft', 'private'],
            's'                => '[' . self::SHORTCODE . ']',
            'numberposts'      => 5,
        ]);

        foreach ($found as $post) {
            if ($post instanceof WP_Post && has_shortcode($post->post_content, self::SHORTCODE)) {
                update_option(self::OPTION_PAGE_ID, (int) $post->ID);
                update_option(self::OPTION_PAGE_CREATED, '1');

                return (int) $post->ID;
            }
        }

        $id = wp_insert_post([
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'post_title'     => 'Advisor Hub',
            'post_name'      => 'advisor-hub',
            'post_content'   => "<!-- wp:shortcode -->\n[" . self::SHORTCODE . "]\n<!-- /wp:shortcode -->",
            'comment_status' => 'closed',
            'ping_status'    => 'closed',
        ], true);

        if (is_wp_error($id) || (int) $id === 0) {
            return 0;
        }

        add_post_meta((int) $id, '_yourpwr_hub_page', '1', true);
        update_option(self::OPTION_PAGE_ID, (int) $id);
        update_option(self::OPTION_PAGE_CREATED, '1');

        return (int) $id;
    }

    public static function handle_recreate(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to do that.');
        }

        check_admin_referer(self::RECREATE_ACTION);

        self::ensure_page(true);

        wp_safe_redirect(add_query_arg('yourpwr_hub', 'created', admin_url('admin.php?page=yourpwr-settings')));
        exit;
    }

    public static function recreate_url(): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . self::RECREATE_ACTION), self::RECREATE_ACTION);
    }

    /** The hub's address, or null when the site has no published hub page. */
    public static function page_url(): ?string
    {
        $id = (int) get_option(self::OPTION_PAGE_ID, 0);

        if ($id <= 0 || get_post_status($id) !== 'publish') {
            return null;
        }

        $url = get_permalink($id);

        return $url ? (string) $url : null;
    }

    /**
     * A link into the hub (a tab, plus any extra query args); falls back to
     * the old portal address when there is no hub page.
     *
     * @param array<string, string> $args
     */
    public static function url(string $tab = 'home', array $args = []): string
    {
        $base = self::page_url() ?? home_url('/yourpwr/portal/');

        if ($tab !== 'home' && isset(self::tabs()[$tab])) {
            $args = ['yourpwr_tab' => $tab] + $args;
        }

        return $args ? add_query_arg($args, $base) : $base;
    }

    public static function lockdown_enabled(): bool
    {
        return get_option(self::OPTION_LOCKDOWN, '1') === '1';
    }

    public static function accent(): string
    {
        return self::DEFAULT_ACCENT;
    }

    /** Whether this request is the hub page (or any page that holds its shortcode). */
    private static function is_hub_request(): bool
    {
        if (!function_exists('is_page') || !is_page()) {
            return false;
        }

        $post = get_queried_object();

        if (!$post instanceof WP_Post) {
            return false;
        }

        return (int) $post->ID === (int) get_option(self::OPTION_PAGE_ID, 0)
            || has_shortcode((string) $post->post_content, self::SHORTCODE);
    }

    public static function send_no_cache_headers(): void
    {
        if (!self::is_hub_request()) {
            return;
        }

        // Core's own no-cache headers. The plugin sets no global constants: caching plugins and hosts that
        // honour Cache-Control skip the page, and LiteSpeed's documented hook is told as well.
        nocache_headers();
        do_action('litespeed_control_set_nocache', 'YourPWR Advisor Hub'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented hook for keeping a page out of its cache.
    }

    /**
     * @param array<string, mixed> $robots
     * @return array<string, mixed>
     */
    public static function robots(array $robots): array
    {
        if (self::is_hub_request()) {
            $robots['noindex'] = true;
            $robots['nofollow'] = true;
            unset($robots['max-image-preview']);
        }

        return $robots;
    }

    // ---------------------------------------------------- login and wp-admin

    /** Someone whose only role is Wellness Advisor: the people kept out of wp-admin. */
    public static function is_pure_advisor(WP_User $user): bool
    {
        $roles = array_values((array) $user->roles);

        return $roles === [YourPWR_Activator::WELLNESS_ADVISOR_ROLE];
    }

    /**
     * @param string|mixed $redirectTo
     * @param string|mixed $requested
     * @param WP_User|WP_Error|mixed $user
     * @return string|mixed
     */
    public static function login_redirect($redirectTo, $requested, $user)
    {
        if (!$user instanceof WP_User || !self::lockdown_enabled() || !self::is_pure_advisor($user)) {
            return $redirectTo;
        }

        $hub = self::page_url();

        if ($hub === null) {
            return $redirectTo;
        }

        $requested = (string) $requested;

        if ($requested === '' || strpos($requested, admin_url()) === 0 || strpos((string) $redirectTo, admin_url()) === 0) {
            return $hub;
        }

        return $redirectTo;
    }

    /** @param bool|mixed $show */
    public static function admin_bar($show)
    {
        if (!self::lockdown_enabled() || !is_user_logged_in()) {
            return $show;
        }

        return self::is_pure_advisor(wp_get_current_user()) ? false : $show;
    }

    public static function keep_out_of_admin(): void
    {
        if (!self::lockdown_enabled() || !is_user_logged_in() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }

        global $pagenow;

        // Form handlers some themes and plugins post to must keep working.
        $allowed = ['admin-post.php', 'admin-ajax.php', 'async-upload.php'];
        // Lite does not change emails or passwords itself, so advisors use WordPress's own profile screen for that.
        $allowed[] = 'profile.php';

        if (in_array($pagenow, $allowed, true)) {
            return;
        }

        if (!self::is_pure_advisor(wp_get_current_user())) {
            return;
        }

        // No hub page (deleted or unpublished): leave them where they are
        // rather than lock them out of everything.
        $hub = self::page_url();

        if ($hub === null) {
            return;
        }

        wp_safe_redirect($hub);
        exit;
    }

    /**
     * A wrong password on the hub's own login form comes back to the hub with
     * a message, rather than landing on wp-login.php.
     */
    public static function login_failed(string $username): void
    {
        $hub = self::page_url();
        $referer = wp_get_referer();

        if ($hub === null || !$referer || strpos($referer, $hub) !== 0) {
            return;
        }

        wp_safe_redirect(add_query_arg('yourpwr_login', 'failed', $hub));
        exit;
    }

    /** @param WP_User|mixed $user */
    public static function record_login(string $userLogin, $user): void
    {
        if ($user instanceof WP_User && YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            update_user_meta((int) $user->ID, self::META_LAST_LOGIN, time());
        }
    }

    // --------------------------------------------------------------- render

    /** @param array<string, mixed>|string $atts */
    public static function render($atts = []): string
    {
        $resolved = YourPWR_Portal_Controller::resolve_current_consultant();
                $style = YourPWR_Assets::css_file('portal') . YourPWR_Assets::css_file('hub') . YourPWR_Assets::css_file('hub-clients');

        if ($resolved['status'] === 'not_logged_in') {
            return $style . self::wrap(self::login_view());
        }

        if ($resolved['status'] === 'not_linked') {
            return $style . self::wrap(self::not_advisor_view());
        }

        $consultant = $resolved['consultant'];
        $summary = YourPWR_Lead_Repository::summary_for_consultant((int) $consultant['id']);
        $tab = sanitize_key(YourPWR_Request::get_text('yourpwr_tab', 'home'));
        $tab = isset(self::tabs()[$tab]) ? $tab : 'home';

        switch ($tab) {
            case 'prospects':
                $paged = max(1, YourPWR_Request::get_int('paged'));
                $content = YourPWR_Portal_Controller::render_reports_card($consultant, $paged, YourPWR_Portal_Controller::PER_PAGE);
                break;
            case 'clients':
                $content = YourPWR_Clients::view($consultant);
                break;
            case 'guides':
                $paged = max(1, YourPWR_Request::get_int('paged'));
                $content = YourPWR_Portal_Controller::render_guide_signups_card($consultant, $paged, YourPWR_Portal_Controller::PER_PAGE);
                break;
            case 'contacts':
                $content = YourPWR_Card_Hub::contacts_view($consultant);
                break;
            case 'card':
                $content = YourPWR_Card_Hub::card_view($consultant);
                break;
            case 'share':
                $content = self::share_view($consultant);
                break;
            case 'posts':
                $content = YourPWR_Share_Posts::view($consultant);
                break;
            case 'profile':
                $content = self::profile_preview($consultant)
                    . '<div class="pwr-hub-card">' . YourPWR_Advisor_Profile_Form::render(['hub' => '1']) . '</div>';
                break;
            case 'help':
                $content = self::help_view($consultant);
                break;
            default:
                $content = self::home_view($consultant);
        }

        $tasksDue = 0;

        $html = self::header_view($consultant, $summary)
                        . self::nav_view($tab, $summary, 0, self::guides_new((int) $consultant['id']), (int) YourPWR_Contact_Repository::counts_for_advisor((int) $consultant['id'])['new'], $tasksDue)
            . '<div class="pwr-hub-body">' . $content . '</div>'
            . YourPWR_Lite_Support::powered_by_html();

        return $style . self::wrap($html, true);
    }

    private static function wrap(string $inner, bool $app = false): string
    {
        $data = '';
        $script = '';

        if ($app) {
            $data = ' data-rest="' . esc_attr(rest_url('yourpwr/v1/lead-status')) . '" data-nonce="' . esc_attr(wp_create_nonce('wp_rest')) . '"';
            $script = YourPWR_Assets::script(self::js(), ['id' => 'pwr-hub-js']);
        }

        return '<div class="pwr-hub" id="pwr-hub"' . $data . self::accent_vars() . '>' . $inner . '</div>' . $script;
    }

    /** The hub's colours as a style attribute: the accent and the shades the stylesheet works from. */
    private static function accent_vars(): string
    {
        $accent = self::accent();

        return YourPWR_Assets::css_vars([
            '--a'  => $accent,
            '--ad' => self::mix($accent, '#000000', 0.30),
            '--dp' => self::mix($accent, '#000000', 0.5),
            '--as' => self::mix($accent, '#ffffff', 0.91),
            '--am' => self::mix($accent, '#ffffff', 0.76),
        ]);
    }

    /**
     * @param array<string, mixed> $consultant
     * @param array{total:int,new:int,calls:int,active:int,month:int} $summary
     */
    private static function header_view(array $consultant, array $summary): string
    {
        $first = \YourPWR\Reports\Components\AdvisorContact::firstName($consultant);
        $name = trim((string) ($consultant['name'] ?? ''));
        $initial = strtoupper(mb_substr($name !== '' ? $name : $first, 0, 1));
        $image = trim((string) ($consultant['image'] ?? ''));

        $avatar = $image !== ''
            ? '<img class="pwr-hub-avatar" src="' . esc_url($image) . '" alt="">'
            : '<span class="pwr-hub-avatar" aria-hidden="true">' . esc_html($initial) . '</span>';

        $links = '';
        if (current_user_can('manage_options')) {
            $links .= '<a href="' . esc_url(admin_url('admin.php?page=' . YourPWR_Advisor_Admin::SLUG)) . '">Manage advisors</a>';
        }
        $links .= '<a href="' . esc_url(wp_logout_url(self::url())) . '">Log out</a>';

        $welcome = trim((string) get_option(self::OPTION_WELCOME_TEXT, ''));

        return '<header class="pwr-hub-hero"><div class="pwr-hub-hero-main">' . $avatar
            . '<div class="pwr-hub-hero-text"><span class="pwr-hub-eyebrow">' . esc_html(date_i18n('l j F', time())) . '</span>'
            . '<h2>Hello, ' . esc_html($first) . '</h2>'
            . '<p>' . esc_html(self::headline($summary)) . '</p>'
            . ($welcome !== '' ? '<p class="pwr-hub-welcome">' . esc_html($welcome) . '</p>' : '')
            . '</div></div>'
            . '<div class="pwr-hub-hero-links">' . $links . '</div></header>';
    }

    /** The one-line status under the greeting. @param array{total:int,new:int,calls:int,active:int,month:int} $summary */
    private static function headline(array $summary): string
    {
        if ($summary['calls'] > 0) {
            return ($summary['calls'] === 1 ? '1 prospect has' : $summary['calls'] . ' prospects have') . ' asked for a call. A quick reply today goes a long way.';
        }

        if ($summary['new'] > 0) {
            return 'You have ' . ($summary['new'] === 1 ? '1 new prospect' : $summary['new'] . ' new prospects') . ' waiting to hear from you.';
        }

        if ($summary['total'] > 0) {
            return 'You are all caught up. Nice work.';
        }

        return 'Share your link to welcome your first prospect.';
    }


    /** How many opted-in guide sign-ups this advisor has not yet marked as contacted. */
    private static function guides_new(int $consultantId): int
    {
        return (int) (YourPWR_Taster_Lead_Repository::counts_for_consultant($consultantId)['new'] ?? 0);
    }

    /** @param array{total:int,new:int,calls:int,active:int,month:int} $summary */
    private static function nav_view(string $current, array $summary, int $filesNew = 0, int $guidesNew = 0, int $contactsNew = 0, int $tasksDue = 0): string
    {
        $icons = ['home' => 'home', 'prospects' => 'users', 'clients' => 'users', 'guides' => 'guide', 'contacts' => 'contact', 'tasks' => 'check', 'forms' => 'forms', 'team' => 'users', 'cover' => 'users', 'card' => 'card', 'funnel' => 'funnel', 'share' => 'share', 'posts' => 'image', 'files' => 'folder', 'profile' => 'user', 'help' => 'help'];
        $out = '<nav class="pwr-hub-nav" aria-label="Advisor Hub">';

        foreach (self::tabs() as $key => $label) {
            $badge = '';

            if ($key === 'prospects' && $summary['new'] > 0) {
                $badge = '<span class="pwr-hub-badge">' . (int) $summary['new'] . '</span>';
            }

            if ($key === 'guides' && $guidesNew > 0) {
                $badge = '<span class="pwr-hub-badge" title="New guide sign-ups">' . $guidesNew . '</span>';
            }

            if ($key === 'contacts' && $contactsNew > 0) {
                $badge = '<span class="pwr-hub-badge" title="New contacts">' . $contactsNew . '</span>';
            }

            if ($key === 'tasks' && $tasksDue > 0) {
                $badge = '<span class="pwr-hub-badge" title="Due today or overdue">' . $tasksDue . '</span>';
            }

            if ($key === 'files' && $filesNew > 0) {
                $badge = '<span class="pwr-hub-badge" title="New files">' . $filesNew . '</span>';
            }

            $out .= '<a href="' . esc_url(self::url($key)) . '"' . ($key === $current ? ' class="is-active" aria-current="page"' : '') . '>'
                . self::icon($icons[$key]) . '<span>' . esc_html($label) . '</span>' . $badge . '</a>';
        }

        return $out . '</nav>';
    }

    // ------------------------------------------------------------- login

    private static function login_view(): string
    {
        $failed = YourPWR_Request::get_text('yourpwr_login') === 'failed';
        $hub = self::url();

        ob_start();
        ?>
        <div class="pwr-hub-login">
            <span class="pwr-hub-login-ico"><?php YourPWR_Output::html(self::icon('lock', 26)); ?></span>
            <h2>Advisor login</h2>
            <p class="pwr-hub-sub">Welcome back. Log in to see your prospects, your link and your profile.</p>
            <?php if ($failed): ?>
                <p class="pwr-hub-alert" role="alert">That username or password wasn't right. Please try again.</p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(site_url('wp-login.php', 'login_post')); ?>">
                <label for="pwr-hub-user">Username or email</label>
                <input type="text" name="log" id="pwr-hub-user" autocomplete="username" required>
                <label for="pwr-hub-pass">Password</label>
                <input type="password" name="pwd" id="pwr-hub-pass" autocomplete="current-password" required>
                <label class="pwr-hub-check"><input type="checkbox" name="rememberme" value="forever"> Keep me logged in on this device</label>
                <input type="hidden" name="redirect_to" value="<?php echo esc_url($hub); ?>">
                <button type="submit" class="pwr-hub-btn">Log in</button>
            </form>
            <p class="pwr-hub-sub pwr-hub-center"><a href="<?php echo esc_url(wp_lostpassword_url($hub)); ?>">Forgotten your password?</a></p>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private static function not_advisor_view(): string
    {
        $logout = '<a href="' . esc_url(wp_logout_url(self::url())) . '">Log out</a>';

        if (current_user_can('manage_options')) {
            $out = '<div class="pwr-hub-card"><h2>Advisor Hub</h2>'
                . ('<p>This is the page your ' . esc_html(YourPWR_Advisor_Title::plural()) . ' log in to. You are signed in as a site administrator, which isn\'t an advisor account, so there is nothing to show here for you yet.</p>')
                . ('<p>To use the hub yourself, give your own account the ' . esc_html(YourPWR_Advisor_Title::get()) . ' role as well (Users, then Edit, then add the role). To bring someone else on board, add them as an advisor and they get an email with a link to set their password.</p>')
                . '<p><a class="pwr-hub-btn" href="' . esc_url(admin_url('admin.php?page=' . YourPWR_Advisor_Admin::SLUG)) . '">Manage advisors</a> '
                . '<a class="pwr-hub-btn pwr-hub-btn-ghost" href="' . esc_url(get_edit_user_link(get_current_user_id())) . '">Edit my account</a></p>'
                . '<p class="pwr-hub-sub">' . $logout . '</p></div>';

            return $out;
        }

        $user = wp_get_current_user();

        if (YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            return '<div class="pwr-hub-card"><h2>Your advisor account isn\'t ready yet</h2>'
                . ('<p>Your account has the ' . esc_html(YourPWR_Advisor_Title::get()) . ' role, but its profile is not set up on this site yet. Please contact the site administrator.</p>')
                . '<p class="pwr-hub-sub">' . $logout . '</p></div>';
        }

        return ('<div class="pwr-hub-card"><h2>This page is for ' . esc_html(YourPWR_Advisor_Title::plural()) . '</h2>')
            . ('<p>You are logged in, but your account isn\'t set up as ' . esc_html(YourPWR_Advisor_Title::a()) . '. Please contact the site administrator if you think it should be.</p>')
            . '<p class="pwr-hub-sub">' . $logout . '</p></div>';
    }

    // -------------------------------------------------------------- home

    /** @param array<string, mixed> $consultant */
    private static function home_view(array $consultant): string
    {
        $id = (int) $consultant['id'];

        YourPWR_Lead_Repository::backfill_for_consultant($id);

        $summary = YourPWR_Lead_Repository::summary_for_consultant($id);
        $attention = YourPWR_Lead_Repository::attention_for_consultant($id, 5);
        $now = time();

        $tiles = [
            ['n' => $summary['new'], 'l' => 'New prospects', 'ico' => 'spark', 'hot' => $summary['new'] > 0, 'href' => self::url('prospects', ['yourpwr_status' => 'new'])],
            ['n' => $summary['calls'], 'l' => 'Asked for a call', 'ico' => 'phone', 'hot' => $summary['calls'] > 0, 'href' => self::url('prospects', ['yourpwr_status' => 'new'])],
            ['n' => $summary['total'], 'l' => 'All prospects', 'ico' => 'users', 'hot' => false, 'href' => self::url('prospects')],
        ];

        $clientsNow = YourPWR_Clients::count($id);
        $tiles[] = ['n' => $clientsNow, 'l' => YourPWR_Client_Word::plural(), 'ico' => 'users', 'hot' => false, 'href' => self::url('clients')];

        $guidesNew = self::guides_new($id);
        $tiles[] = ['n' => $guidesNew, 'l' => 'New guide sign-ups', 'ico' => 'guide', 'hot' => $guidesNew > 0, 'href' => self::url('guides', ['yourpwr_status' => 'new'])];

        $contactsNew = (int) YourPWR_Contact_Repository::counts_for_advisor($id)['new'];
        $tiles[] = ['n' => $contactsNew, 'l' => 'New card contacts', 'ico' => 'contact', 'hot' => $contactsNew > 0, 'href' => self::url('contacts', ['yourpwr_status' => 'new'])];


        ob_start();
        ?>
        <div class="pwr-hub-tiles">
            <?php foreach ($tiles as $tile): ?>
                <a class="pwr-hub-tile<?php echo !empty($tile['hot']) ? ' is-hot' : ''; ?>" href="<?php echo esc_url($tile['href']); ?>">
                    <span class="pwr-hub-tile-ico"><?php YourPWR_Output::html(self::icon($tile['ico'], 18)); ?></span>
                    <span class="pwr-hub-tile-n"><?php echo (int) $tile['n']; ?></span>
                    <span class="pwr-hub-tile-l"><?php echo esc_html($tile['l']); ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <?php YourPWR_Output::html(YourPWR_Clients::home_card($id)); ?>

        <?php YourPWR_Output::html(self::checklist_view($consultant, $summary)); ?>

        <div class="pwr-hub-card">
            <div class="pwr-hub-card-head">
                <h3>Needs your attention</h3>
                <a href="<?php echo esc_url(self::url('prospects')); ?>">See all prospects</a>
            </div>
            <?php if (empty($attention)): ?>
                <div class="pwr-hub-empty">
                    <?php YourPWR_Output::html(self::empty_art()); ?>
                    <p><strong><?php echo $summary['total'] === 0 ? 'No prospects yet' : 'All caught up'; ?></strong><br>
                    <span class="pwr-hub-sub"><?php echo $summary['total'] === 0
                        ? 'Share your link and their report will appear here as soon as they finish the quiz.'
                        : 'Everyone has been marked as contacted. New prospects will show up here.'; ?></span></p>
                    <?php if ($summary['total'] === 0): ?>
                        <p><a class="pwr-hub-btn" href="<?php echo esc_url(self::url('share')); ?>">Get my link</a></p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php foreach ($attention as $row): ?>
                    <?php
                    $created = strtotime((string) $row['created_at'] . ' UTC');
                    $lines = YourPWR_Portal_Controller::activity_lines($row, $now);
                    $detail = trim(($row['top_priority'] ? (string) $row['top_priority'] . ' is their top priority. ' : '') . ($created ? 'Report ' . human_time_diff($created, $now) . ' ago' : ''));
                    ?>
                    <div class="pwr-hub-lead<?php echo !empty($row['request_at']) ? ' is-hot' : ''; ?>">
                        <?php YourPWR_Output::html(YourPWR_Portal_Controller::avatar_html((string) $row['person_name'])); ?>
                        <div class="pwr-hub-lead-main">
                            <strong><?php echo esc_html($row['person_name'] ?: '(not given)'); ?></strong>
                            <span class="pwr-hub-sub"><?php echo esc_html($detail); ?></span>
                            <?php foreach ($lines as $line): ?>
                                <span class="pwb-leads-badge<?php echo $line['hot'] ? ' is-hot' : ''; ?>"><?php echo esc_html($line['text']); ?></span>
                            <?php endforeach; ?>
                        </div>
                        <div class="pwr-hub-lead-actions">
                            <?php YourPWR_Output::html(YourPWR_Portal_Controller::prospect_actions($row, $consultant)); ?>
                            <button type="button" class="pwb-portal-btn is-ghost pwr-hub-done" data-pwr-done="<?php echo esc_attr($row['guid']); ?>"><?php YourPWR_Output::html(YourPWR_Portal_Controller::btn_icon('check')); ?>Mark contacted</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php YourPWR_Output::html(self::link_card($consultant, true)); ?>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * "Finish setting up": only while something useful is still missing.
     *
     * @param array<string, mixed> $consultant
     * @param array{total:int,new:int,calls:int,active:int,month:int} $summary
     */
    private static function checklist_view(array $consultant, array $summary): string
    {
        $id = (int) $consultant['id'];
        $meta = static fn (string $key): string => trim((string) get_user_meta($id, $key, true));

        $items = [
            'A photo, so prospects see a friendly face'      => $meta('tm_photo') !== '',
            'A phone number or WhatsApp for prospects to use' => $meta('tm_phone') !== '' || $meta('yourpwr_whatsapp') !== '',
            'A booking link, so they can book time with you' => $meta('yourpwr_booking_url') !== '',
            'Your first prospect'                            => $summary['total'] > 0,
        ];

        $done = count(array_filter($items));

        if ($done === count($items)) {
            return '';
        }

        $out = '<div class="pwr-hub-card pwr-hub-checklist"><div class="pwr-hub-card-head"><h3>Finish setting up</h3><span class="pwr-hub-sub">' . $done . ' of ' . count($items) . ' done</span></div>'
            . '<div class="pwr-hub-progress"><span style="width:' . (int) round($done / count($items) * 100) . '%"></span></div><ul>';

        foreach ($items as $label => $ok) {
            $out .= '<li class="' . ($ok ? 'is-done' : '') . '"><span class="pwr-hub-tick" aria-hidden="true">' . ($ok ? '&#10003;' : '') . '</span>' . esc_html($label) . '</li>';
        }

        return $out . '</ul><p><a class="pwr-hub-btn pwr-hub-btn-ghost" href="' . esc_url(self::url('profile')) . '">Open my profile</a></p></div>';
    }

    // ------------------------------------------------------------- share

    /** @param array<string, mixed> $consultant */
    private static function link_card(array $consultant, bool $compact = false): string
    {
        $url = YourPWR_Portal_Controller::prospect_url(YourPWR_Portal_Controller::prospect_code($consultant));

        $out = '<div class="pwr-hub-card"><div class="pwr-hub-card-head"><h3>Your prospect link</h3>'
            . ($compact ? '<a href="' . esc_url(self::url('share')) . '">QR code and messages</a>' : '') . '</div>'
            . '<p class="pwr-hub-sub">Send this to a prospect and their finished report will list your contact details.</p>'
            . '<div class="pwr-hub-copy"><input type="text" readonly value="' . esc_attr($url) . '" aria-label="Your prospect link" onclick="this.select();">'
            . '<button type="button" class="pwr-hub-btn" data-pwr-copy="' . esc_attr($url) . '">Copy link</button></div>'
            . '<p class="pwr-hub-sub">Your code: <strong>' . esc_html(YourPWR_Portal_Controller::prospect_code($consultant)) . '</strong></p></div>';

        return $out;
    }

    /** @param array<string, mixed> $consultant */
    private static function share_view(array $consultant): string
    {
        $url = YourPWR_Portal_Controller::prospect_url(YourPWR_Portal_Controller::prospect_code($consultant));
        $svg = YourPWR_Qr_Code::dataUri($url, 10, 4);
        $png = '';

        if (function_exists('imagepng') && function_exists('imagecreatetruecolor')) {
            try {
                $png = 'data:image/png;base64,' . base64_encode(YourPWR_Qr_Code::png($url, 10, 24));
            } catch (\Throwable $e) {
                $png = '';
            }
        }

        $name = trim((string) ($consultant['name'] ?? ''));
        $image = trim((string) ($consultant['image'] ?? ''));
        $avatar = $image !== ''
            ? '<img class="pwr-hub-avatar" src="' . esc_url($image) . '" alt="">'
            : '<span class="pwr-hub-avatar" aria-hidden="true">' . esc_html(strtoupper(mb_substr($name !== '' ? $name : 'A', 0, 1))) . '</span>';
        $shortUrl = preg_replace('#^https?://#', '', $url);

        $message = 'Hi! I thought you might like this quick Personal Wellness Report quiz. It only takes a few minutes and gives you a personalised report. Have a go here: ' . $url;

        ob_start();
        YourPWR_Output::html(self::link_card($consultant));
        ?>
        <div class="pwr-hub-card pwr-hub-share-grid">
            <div>
                <h3>Your QR code</h3>
                <p class="pwr-hub-sub">Print it, put it on a flyer or show it on screen. Anyone who scans it starts the quiz with you as their advisor.</p>
                <div class="pwr-hub-bizcard">
                    <div class="pwr-hub-bizcard-top"><?php YourPWR_Output::html($avatar); ?>
                        <div><strong><?php echo esc_html($name); ?></strong><span>Your <?php echo esc_html(YourPWR_Advisor_Title::get()); ?></span></div></div>
                    <img class="pwr-hub-qr" src="<?php echo esc_attr($png !== '' ? $png : $svg); ?>" width="180" height="180" alt="QR code linking to your prospect quiz">
                    <p class="pwr-hub-bizcard-cta">Scan for your free<br>Personal Wellness Report</p>
                    <span class="pwr-hub-bizcard-url"><?php echo esc_html($shortUrl); ?></span>
                </div>
                <p>
                    <?php if ($png !== ''): ?>
                        <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_attr($png); ?>" download="my-wellness-quiz-qr.png">Download PNG</a>
                    <?php endif; ?>
                    <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_attr($svg); ?>" download="my-wellness-quiz-qr.svg">Download SVG</a>
                </p>
            </div>
            <div>
                <h3>Send a message</h3>
                <p class="pwr-hub-sub">Edit the words if you like, then pick where to send it.</p>
                <textarea id="pwr-hub-msg" rows="7" data-pwr-link="<?php echo esc_attr($url); ?>"><?php echo esc_textarea($message); ?></textarea>
                <p>
                    <button type="button" class="pwr-hub-btn" data-pwr-send="whatsapp"><?php YourPWR_Output::html(YourPWR_Portal_Controller::btn_icon('chat')); ?>WhatsApp</button>
                    <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" data-pwr-send="sms"><?php YourPWR_Output::html(YourPWR_Portal_Controller::btn_icon('phone')); ?>Text message</button>
                    <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" data-pwr-send="email"><?php YourPWR_Output::html(YourPWR_Portal_Controller::btn_icon('mail')); ?>Email</button>
                    <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" data-pwr-copy-from="#pwr-hub-msg">Copy words</button>
                    <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" data-pwr-native hidden>More&hellip;</button>
                </p>
                <p class="pwr-hub-sub">Tip: you can also try the quiz yourself, in a private window, to see exactly what a prospect sees. <a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Open my quiz link</a></p>
            </div>
        </div>
        <?php
        YourPWR_Output::html(self::mini_quizzes_card($consultant));
        return (string) ob_get_clean();
    }

    /**
     * "Short quizzes to share": a link for each of the mini-quizzes, tied to
     * this advisor, so anyone they send it to stays theirs.
     *
     * @param array<string, mixed> $consultant
     */
    private static function mini_quizzes_card(array $consultant): string
    {
        $quizzes = YourPWR_Mini_Quizzes_Admin::catalogue();

        if ($quizzes === []) {
            return '';
        }

        $code = YourPWR_Portal_Controller::prospect_code($consultant);
        $out = '<div class="pwr-hub-card"><div class="pwr-hub-card-head"><h3>Short quizzes to share</h3><span class="pwr-hub-sub">About three minutes each</span></div>'
            . '<p class="pwr-hub-sub">A light first step for someone not ready for the full assessment. They see a quick result and food ideas, can ask for a short guide by email, and can carry on into the full assessment. Each link is yours, so anyone who goes on is yours too.</p>';

        foreach ($quizzes as $quiz) {
            $url = YourPWR_Mini_Quizzes_Admin::link_for($quiz['id'], $code);
            $out .= '<div class="pwr-hub-mini"><div><strong>' . esc_html($quiz['title']) . '</strong><span class="pwr-hub-sub">' . esc_html($quiz['blurb']) . '</span></div>'
                . '<div class="pwr-hub-copy"><input type="text" readonly value="' . esc_attr($url) . '" aria-label="' . esc_attr($quiz['title'] . ' link') . '" onclick="this.select();">'
                . '<button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" data-pwr-copy="' . esc_attr($url) . '">Copy link</button>'
                . '<a class="pwr-hub-btn pwr-hub-btn-ghost" href="' . esc_url($url) . '" target="_blank" rel="noopener">Try it</a></div></div>';
        }

        return $out . '</div>';
    }

    /**
     * "How prospects see you": the advisor's own contact card as it appears in
     * every report, so they can see at once what their profile changes do.
     *
     * @param array<string, mixed> $consultant
     */
    private static function profile_preview(array $consultant): string
    {
        $name = trim((string) ($consultant['name'] ?? ''));
        $image = trim((string) ($consultant['image'] ?? ''));
        $avatar = $image !== ''
            ? '<img class="pwr-hub-avatar" src="' . esc_url($image) . '" alt="">'
            : '<span class="pwr-hub-avatar" aria-hidden="true">' . esc_html(strtoupper(mb_substr($name !== '' ? $name : 'A', 0, 1))) . '</span>';

        $chips = '';
        foreach (\YourPWR\Reports\Components\AdvisorContact::actions($consultant, '') as $i => $action) {
            $chips .= '<span class="pwr-hub-chip' . ($i === 0 ? ' is-primary' : '') . '">' . esc_html((string) $action['label']) . '</span>';
        }

        if ($chips === '') {
            $chips = '<span class="pwr-hub-sub">Add a phone number, WhatsApp or booking link below and your contact buttons appear here.</span>';
        }

        return '<div class="pwr-hub-card pwr-hub-preview"><div class="pwr-hub-card-head"><h3>How prospects see you</h3><span class="pwr-hub-sub">At the end of every report</span></div>'
            . '<div class="pwr-hub-preview-body">' . $avatar
            . '<div><strong>' . esc_html($name) . ('</strong><span class="pwr-hub-sub">Your ' . esc_html(YourPWR_Advisor_Title::get()) . '</span><div class="pwr-hub-chips">') . $chips . '</div></div></div></div>';
    }

    // -------------------------------------------------------------- help

    /** @param array<string, mixed> $consultant */
    private static function help_view(array $consultant): string
    {
        $adminEmail = (string) get_option('admin_email', '');


        $sections = [
            'How do prospects find me?' => '<p>Through your own link or QR code (see the Share tab). When someone takes the quiz from it, their report shows your name, photo and contact details, and it appears in your Prospects list.</p>',
            'What happens when someone takes the quiz?' => '<p>They answer a set of questions and get a personal wellness report. If they gave an email address, the report is emailed to them and you get a short notification too. You can open their report from the Prospects tab to see exactly what they saw.</p>',
            'What do the statuses mean?' => '<p><strong>New</strong> is someone you haven\'t been in touch with yet. Move them to <strong>Contacted</strong> once you have talked, <strong>Booked</strong> when they have a time with you, and <strong>Not now</strong> when it is not the right moment. Changing a status only changes your own list.</p>',
                        'Asking for a call' => '<p>Each report can offer a "Request a call" form, so a prospect can leave their number and a good time. You are emailed when someone asks, and the request shows in your Prospects list.</p>',
            'Keeping it professional' => '<p>Only message people who have taken the quiz from your link, keep to what is in their report, and avoid making health claims of your own. If someone asks you to stop contacting them, please do.</p>',
        ];

        $out = '<div class="pwr-hub-steps">'
            . '<div class="pwr-hub-step"><span class="pwr-hub-step-n">1</span><strong>Share your link</strong><span class="pwr-hub-sub">Send your link or QR code to someone you would like to help.</span></div>'
            . '<div class="pwr-hub-step"><span class="pwr-hub-step-n">2</span><strong>They take the quiz</strong><span class="pwr-hub-sub">They get a personal wellness report with your contact details.</span></div>'
            . '<div class="pwr-hub-step"><span class="pwr-hub-step-n">3</span><strong>You follow up</strong><span class="pwr-hub-sub">See who is waiting in Prospects and reach out in one tap.</span></div>'
            . '</div><div class="pwr-hub-card"><h3>Common questions</h3>';

        foreach ($sections as $title => $body) {
            $out .= '<details><summary>' . esc_html($title) . '</summary>' . $body . '</details>';
        }

        $out .= '</div><div class="pwr-hub-card"><h3>Need a hand?</h3><p>';
        $out .= $adminEmail !== ''
            ? 'Get in touch with the site administrator: <a href="mailto:' . esc_attr($adminEmail) . '">' . esc_html($adminEmail) . '</a>.'
            : 'Please contact the site administrator.';
        $out .= '</p></div>';

        return $out;
    }

    // -------------------------------------------------------------- bits

    private static function icon(string $name, int $size = 20): string
    {
        $paths = [
            'home'  => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
            'users' => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"/><path d="M16 5.2a3.2 3.2 0 010 5.6M18 14.3c2 .7 3.5 2.7 3.5 5.7"/>',
            'share' => '<circle cx="6" cy="12" r="2.6"/><circle cx="18" cy="6" r="2.6"/><circle cx="18" cy="18" r="2.6"/><path d="M8.3 10.8l7.4-3.6M8.3 13.2l7.4 3.6"/>',
            'folder' => '<path d="M3 7a2 2 0 012-2h4.2l2 2.4H19a2 2 0 012 2V17a2 2 0 01-2 2H5a2 2 0 01-2-2z"/>',
            'user'  => '<circle cx="12" cy="8" r="3.6"/><path d="M4.5 20c0-4 3.4-6.5 7.5-6.5s7.5 2.5 7.5 6.5"/>',
            'help'  => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.6 2.6 0 115 .6c0 1.7-2.5 2-2.5 3.9M12 17.2v.1"/>',
            'image' => '<rect x="3.5" y="4.5" width="17" height="15" rx="2.5"/><circle cx="9" cy="10" r="1.8"/><path d="M4 17l5-4.5 3.5 3 3-2.5L20 16"/>',
            'spark' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 16l.7 1.8L21.5 18.5l-1.8.7L19 21l-.7-1.8-1.8-.7 1.8-.7z"/>',
            'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
            'pulse' => '<path d="M3 12h4l2.5-6 4 12 2.5-6H21"/>',
            'funnel' => '<path d="M3 5h18l-7 8v6l-4-2v-4z"/>',
            'guide' => '<path d="M5 4.5A1.5 1.5 0 016.5 3H19v15H6.5A1.5 1.5 0 005 19.5z"/><path d="M5 19.5A1.5 1.5 0 006.5 21H19v-3"/><path d="M9 8h6M9 11.5h4"/>',
            'lock'  => '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
            'card'  => '<rect x="3" y="5" width="18" height="14" rx="2.5"/><circle cx="9" cy="11" r="2.2"/><path d="M5.8 16c.4-1.6 1.7-2.4 3.2-2.4s2.8.8 3.2 2.4M14.5 10h4M14.5 13.5h3"/>',
            'forms' => '<rect x="5" y="3.5" width="14" height="17" rx="2.5"/><path d="M9 8h6M9 12h6M9 16h3"/>',
            'check' => '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8.5 12.3l2.5 2.5 4.6-5"/>',
            'contact' => '<path d="M5 4h11a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5z"/><path d="M18 8h2M18 12h2M18 16h2"/><circle cx="11" cy="10.5" r="2.2"/><path d="M7.4 16.5c.5-1.7 1.8-2.5 3.6-2.5s3.1.8 3.6 2.5"/>',
        ];

        return '<svg viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($paths[$name] ?? '') . '</svg>';
    }

    /** A small friendly illustration for "nothing here yet". */
    private static function empty_art(): string
    {
        return '<svg class="pwr-hub-empty-art" viewBox="0 0 120 90" width="120" height="90" aria-hidden="true">'
            . '<circle cx="60" cy="48" r="34" fill="var(--as)"/><circle cx="60" cy="48" r="22" fill="var(--am)"/>'
            . '<path d="M46 50l10 10 20-22" fill="none" stroke="var(--a)" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>'
            . '<circle cx="100" cy="20" r="4" fill="var(--am)"/><circle cx="18" cy="26" r="3" fill="var(--am)"/><circle cx="102" cy="70" r="2.5" fill="var(--as)"/>'
            . '</svg>';
    }

    /** Mixes a #rrggbb colour with another by $ratio (0 = $hex, 1 = $with). */
    private static function mix(string $hex, string $with, float $ratio): string
    {
        $parse = static function (string $h): array {
            $h = ltrim($h, '#');
            if (strlen($h) === 3) {
                $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
            }

            return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
        };

        [$r1, $g1, $b1] = $parse($hex);
        [$r2, $g2, $b2] = $parse($with);

        return sprintf(
            '#%02x%02x%02x',
            (int) round($r1 + ($r2 - $r1) * $ratio),
            (int) round($g1 + ($g2 - $g1) * $ratio),
            (int) round($b1 + ($b2 - $b1) * $ratio)
        );
    }

        private static function js(): string
    {
        return '(function(){
var root=document.getElementById(\'pwr-hub\');if(!root){return;}
function copyText(t,btn){
 function done(){if(btn){var o=btn.textContent;btn.textContent=\'Copied\';setTimeout(function(){btn.textContent=o;},1400);}}
 if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done,fallback);}else{fallback();}
 function fallback(){var a=document.createElement(\'textarea\');a.value=t;a.style.position=\'fixed\';a.style.opacity=\'0\';document.body.appendChild(a);a.select();try{document.execCommand(\'copy\');done();}catch(e){}document.body.removeChild(a);}
}
function message(){var m=document.getElementById(\'pwr-hub-msg\');if(!m){return \'\';}var t=m.value.trim(),l=m.getAttribute(\'data-pwr-link\')||\'\';if(l&&t.indexOf(l)===-1){t+=\' \'+l;}return t;}
var nat=root.querySelector(\'[data-pwr-native]\');
if(nat&&navigator.share){nat.hidden=false;}
root.addEventListener(\'click\',function(e){
 var el=e.target.closest?e.target.closest(\'[data-pwr-copy],[data-pwr-copy-from],[data-pwr-send],[data-pwr-native],[data-pwr-done]\'):null;if(!el){return;}
 if(el.hasAttribute(\'data-pwr-copy\')){copyText(el.getAttribute(\'data-pwr-copy\'),el);return;}
 if(el.hasAttribute(\'data-pwr-copy-from\')){var s=root.querySelector(el.getAttribute(\'data-pwr-copy-from\'));if(s){copyText(s.value,el);}return;}
 if(el.hasAttribute(\'data-pwr-native\')){navigator.share({text:message()}).catch(function(){});return;}
 if(el.hasAttribute(\'data-pwr-send\')){
  var k=el.getAttribute(\'data-pwr-send\'),t=encodeURIComponent(message()),u=\'\';
  if(k===\'whatsapp\'){u=\'https://wa.me/?text=\'+t;}
  else if(k===\'sms\'){u=\'sms:?&body=\'+t;}
  else{u=\'mailto:?subject=\'+encodeURIComponent(\'A quick wellness quiz you might like\')+\'&body=\'+t;}
  if(k===\'whatsapp\'){window.open(u,\'_blank\',\'noopener\');}else{window.location.href=u;}
  return;
 }
 if(el.hasAttribute(\'data-pwr-done\')){
  el.disabled=true;
  fetch(root.getAttribute(\'data-rest\'),{method:\'POST\',credentials:\'same-origin\',headers:{\'Content-Type\':\'application/json\',\'X-WP-Nonce\':root.getAttribute(\'data-nonce\')},body:JSON.stringify({guid:el.getAttribute(\'data-pwr-done\'),status:\'contacted\'})})
  .then(function(r){if(!r.ok){throw new Error();}var row=el.closest(\'.pwr-hub-lead\');if(row){row.classList.add(\'is-done\');setTimeout(function(){row.parentNode&&row.parentNode.removeChild(row);},900);}})
  .catch(function(){el.disabled=false;el.textContent=\'Try again\';});
 }
});
var form=root.querySelector(\'.pwr-profile-form[data-pwr-tabs]\');
if(form){
 var sets=form.querySelectorAll(\'fieldset[data-pwr-section]\');
 if(sets.length>1){
  form.classList.add(\'has-tabs\');
  var bar=document.createElement(\'div\');bar.className=\'pwr-hub-subnav\';
  var want=(location.hash||\'\').replace(\'#\',\'\');
  var show=function(id){for(var i=0;i<sets.length;i++){var on=sets[i].getAttribute(\'data-pwr-section\')===id;sets[i].hidden=!on;}
   var bs=bar.querySelectorAll(\'button\');for(var j=0;j<bs.length;j++){bs[j].classList.toggle(\'is-active\',bs[j].getAttribute(\'data-id\')===id);}};
  for(var i=0;i<sets.length;i++){(function(f){var b=document.createElement(\'button\');b.type=\'button\';b.textContent=f.getAttribute(\'data-pwr-title\');b.setAttribute(\'data-id\',f.getAttribute(\'data-pwr-section\'));b.addEventListener(\'click\',function(){show(f.getAttribute(\'data-pwr-section\'));});bar.appendChild(b);})(sets[i]);}
  form.insertBefore(bar,form.firstChild);
  var first=sets[0].getAttribute(\'data-pwr-section\');
  for(var k=0;k<sets.length;k++){if(sets[k].getAttribute(\'data-pwr-section\')===want){first=want;}}
  show(first);
 }
}
})();';
    }
}
