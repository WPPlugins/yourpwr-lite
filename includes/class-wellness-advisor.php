<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A Wellness Advisor record — a native WordPress user carrying the
 * YourPWR_Activator::WELLNESS_ADVISOR_ROLE role, with everything specific to
 * being an advisor (prospect code, shop subdomain/region/language,
 * overrides, pinned recommendation, social links) stored as ordinary
 * user meta rather than on a separate custom post type.
 *
 * This replaces the earlier YourPWR_Consultant_CPT design (a `yourpwr_consultant`
 * post type with its own shadow WP user created purely so the advisor
 * could log in to the front-end portal — see YourPWR_Portal_Controller). That
 * split always meant two records per advisor that had to be kept in sync
 * by hand; here there is exactly one record, the WP user itself, and its
 * user ID doubles as the advisor ID everywhere (YourPWR_Portal_Controller's
 * "which advisor is this logged-in user" lookup is now a single
 * find_by_id(get_current_user_id()) call rather than a separate
 * find_by_wp_user_id() indirection).
 *
 * Removed 22 Sep 2026 at Simon's request, along with the `yourpwr_consultant`
 * post type itself — the 5 real advisors were recreated by hand as WP
 * users rather than migrated automatically (there wasn't enough real
 * report history yet for that to be worth building).
 *
 * Phone, Synergy shop subdomain and headshot are NOT this plugin's own
 * fields (updated 23 Sep 2026) — every Wellness Advisor is also a "Brand
 * Ambassador" (a separate WP role Simon's site already uses for other
 * purposes), and that role carries its own ACF field group on the User
 * profile with 'tm_phone', 'tm_shop' (the Synergy shop subdomain) and
 * 'tm_photo' (a media library attachment id). Rather than asking Simon to
 * fill in the same three facts twice, this reads those fields directly —
 * see phone()/shop_subdomain()/photo_url() below — and this plugin's own
 * "Wellness Advisor Details" section on the Edit User screen no longer
 * asks for them at all. A Gravatar (or nothing, if there isn't one) is
 * still the fallback for photo() when tm_photo is empty, e.g. before
 * someone's Brand Ambassador profile has been filled in.
 *
 * Deliberately preserves the exact same consumer-facing array shape
 * YourPWR_Consultant_CPT::to_array() returned (minus the now-meaningless
 * 'wpUserId' key, which nothing ever read) — every other file in this
 * plugin consumes only that array shape, never a raw WP_Post/WP_User or
 * meta value directly, so this rename+backing-store change needed no
 * logic changes anywhere else beyond the class name itself.
 */
class YourPWR_Wellness_Advisor
{
    private const NONCE_ACTION = 'yourpwr_advisor_save';
    private const NONCE_FIELD = 'yourpwr_advisor_nonce';

    /**
     * The top-level "YourPWR" wp-admin menu — replaces the
     * implicit menu the old `yourpwr_consultant` post type used to create.
     * YourPWR_Admin_Reports, YourPWR_Settings, YourPWR_Debug_Log_Screen and
     * YourPWR_Test_Generator each register their own screen as a submenu
     * under this same 'yourpwr-wellness-advisors' slug (the constant name is
     * legacy — it dates from when this same slug's own click-target was
     * the advisor list redirect below; renaming it now would mean
     * touching every one of those other classes for no functional gain).
     *
     * Until 29 Sep 2026, clicking "YourPWR" itself (rather
     * than one of its submenu items) landed on that same redirect —
     * straight past any actual page, into WordPress's own Users list.
     * Simon's own complaint: there was no real "home" for the plugin at
     * all, nowhere to see the installed version, licence status, or a
     * "what's new" note without already knowing which submenu to click.
     * render_home_page() below is that landing page now — free on every
     * tier, Lite included — and the old redirect moved to its own
     * distinct "Wellness Advisors" submenu entry instead of sitting on
     * the parent slug.
     */
    public const MENU_SLUG = 'yourpwr-wellness-advisors';

    /**
     * The advisor-list redirect's own slug, now that it's no longer
     * squatting on MENU_SLUG itself (see that constant's own docblock).
     */
    public const ADVISORS_LIST_SLUG = 'yourpwr-wellness-advisors-list';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu'], 5);
        add_action('admin_enqueue_scripts', [self::class, 'menu_icon_css']);
        add_action('admin_init', [self::class, 'maybe_redirect_to_users_list']);
        add_action('show_user_profile', [self::class, 'render_profile_fields']);
        add_action('edit_user_profile', [self::class, 'render_profile_fields']);
        add_action('personal_options_update', [self::class, 'save_profile_fields']);
        add_action('edit_user_profile_update', [self::class, 'save_profile_fields']);
        add_action('admin_notices', [self::class, 'render_queued_notice']);

    }

    /**
     * Where this site is on its plan, in a few words for messages: "Lite" or
     * "your Pro plan".
     */
    public static function plan_label(): string
    {
                return 'Lite';
    }

    /**
     * IDs of every user holding the advisor role, oldest account first.
     *
     * @return list<int>
     */
    public static function advisor_ids(): array
    {
        $ids = get_users(['role' => YourPWR_Activator::WELLNESS_ADVISOR_ROLE, 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC']);

        return array_values(array_map('intval', $ids));
    }

    /**
     * The advisor who takes prospects that arrive with no advisor link (7 Oct
     * 2026, Simon's call: the site's own owner stands in for them), or null
     * when nobody should. Set under Settings; the default, "auto", picks the
     * only active advisor if the site has just one, else the
     * site administrator who also holds the advisor role, else nobody, so a
     * multi-advisor site never hands organic prospects to an arbitrary advisor.
     */
    public static function default_advisor_id(): ?int
    {

        $setting = (string) get_option(YourPWR_Settings::OPTION_DEFAULT_ADVISOR, 'auto');

        if ($setting === 'none') {
            return null;
        }

        if (ctype_digit($setting)) {
            $id = (int) $setting;

            return self::find_by_id($id) !== null && self::is_active_advisor($id) ? $id : null;
        }

        $active = array_values(array_filter(self::advisor_ids(), [self::class, 'is_active_advisor']));

        if (count($active) === 1) {
            return $active[0];
        }

        foreach (get_users(['role' => 'administrator', 'fields' => 'ID', 'orderby' => 'ID', 'order' => 'ASC']) as $adminId) {
            if (in_array((int) $adminId, $active, true)) {
                return (int) $adminId;
            }
        }

        return null;
    }

    /**
     * Whether this advisor works on the current plan. There is no limit on the number of
     * advisors on any plan, so every advisor does; the check stays because many screens
     * ask it before they show or use an advisor.
     */
    public static function is_active_advisor(int $userId): bool
    {
        return true;
    }

    /**
     * WordPress shows a URL menu icon at its natural size, so the 40 pixel
     * (retina) PNG would be twice as big as the other menu icons. This sizes it
     * to the standard 20 pixels and keeps it level with the labels.
     */
    public static function menu_icon_css(): void
    {
        wp_enqueue_style('yourpwr-menu-icon', YOURPWR_PLUGIN_URL . 'assets/admin/menu-icon.css', [], YOURPWR_PLUGIN_VERSION);
    }

    public static function add_menu(): void
    {
        add_menu_page(
            'YourPWR',
            'YourPWR',
            'edit_users',
            self::MENU_SLUG,
            [self::class, 'render_home_page'],
            YOURPWR_PLUGIN_URL . 'assets/admin/menu-icon.png'
        );

        // Same slug as the parent menu_page() call above — WordPress's own
        // convention for renaming that auto-generated duplicate "index"
        // submenu entry rather than getting two "YourPWR" rows.
        // This is now the actual Home page content, not a redirect.
        add_submenu_page(
            self::MENU_SLUG,
            'YourPWR',
            'Home',
            'edit_users',
            self::MENU_SLUG,
            [self::class, 'render_home_page']
        );

        // The advisors screen (add and invite advisors, see who has logged in):
        // YourPWR_Advisor_Admin. The old "list" slug below still redirects here so
        // bookmarks keep working.
        add_submenu_page(
            self::MENU_SLUG,
            (YourPWR_Advisor_Title::plural()),
            (YourPWR_Advisor_Title::plural()),
            'edit_users',
            YourPWR_Advisor_Admin::SLUG,
            [YourPWR_Advisor_Admin::class, 'render']
        );
    }

    /**
     * Redirecting here has to happen on 'admin_init', not as the menu
     * page's own render callback (which is what both add_menu_page() calls
     * above passed until 27 Sep 2026, when this blanked the page instead
     * of navigating anywhere on a fresh install). By the time WordPress
     * calls a page's own callback, wp-admin/admin-header.php has already
     * sent the response's HTTP headers and opening HTML (the admin bar and
     * sidebar) to the browser, so a wp_safe_redirect() at that point can't
     * set a Location header — it fails silently ("headers already sent",
     * suppressed on any host with display_errors off) and the exit() right
     * after it just leaves a blank content area rather than an error.
     * 'admin_init' fires well before any of that output, so the redirect
     * still works. The '__return_null' page callback above is never
     * actually reached — add_submenu_page() just requires some callable —
     * because this always fires and exits first.
     *
     * Checks ADVISORS_LIST_SLUG now, not MENU_SLUG (29 Sep 2026) — see
     * MENU_SLUG's own docblock for why the click-target moved.
     */
    public static function maybe_redirect_to_users_list(): void
    {
        if (YourPWR_Request::get_text('page') !== self::ADVISORS_LIST_SLUG) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=' . YourPWR_Advisor_Admin::SLUG));
        exit;
    }

    /**
     * The plugin's new wp-admin landing page (29 Sep 2026, Simon's call) —
     * free on every tier, Lite included. Clicking "YourPWR" in
     * the left admin menu used to drop straight into WordPress's own
     * Users list with no plugin-branded page at all; this gives it an
     * actual home: installed version, Pro/Lite status, quick links to the
     * screens this plugin actually adds, and a short "what's new" note
     * (RELEASE_HIGHLIGHTS above) so a site owner can see what changed on
     * an update without hunting through GitHub Releases.
     */
    public static function render_home_page(): void
    {
        if (!current_user_can('edit_users')) {
            wp_die('You do not have permission to view this page.');
        }

        $installedVersion = YOURPWR_PLUGIN_VERSION;
        $advisorCount = count(get_users(['role' => YourPWR_Activator::WELLNESS_ADVISOR_ROLE, 'fields' => 'ID']));
        $kit = YourPWR_Admin_Kit::class;

        // The edition label in the banner.
        $chips = [$kit::chip('Version ' . $installedVersion, 'soft')];
        $chips[] = $kit::chip('Lite', 'off');

        $links = [
            ['label' => 'Reports', 'url' => admin_url('admin.php?page=yourpwr-reports')],
            ['label' => 'Settings', 'url' => admin_url('admin.php?page=yourpwr-settings')],
        ];

        $kit::open_page(
            'Welcome to YourPWR',
            'Run the wellness assessment on your own site, give every advisor their own link, and see the results here.',
            'home',
            $links,
            $chips
        );



        // ---- the set-up checklist ----
        $context = self::setup_context();
        $advisorId = $context['advisorId'];
        $advisor = $context['advisor'];
        $link = $context['link'];

        $steps = self::home_steps($advisor, $advisorId, $link);
        $total = count($steps);
        $doneCount = count(array_filter($steps, static fn (array $s): bool => $s['done']));
        $nextIndex = -1;

        foreach ($steps as $i => $s) {
            if (!$s['done']) {
                $nextIndex = $i;
                break;
            }
        }

        if ($doneCount < $total) {
            $kit::card_open('Get set up', 'check', 'The first three steps take about ten minutes in all, and each has a short guide that takes you to the right screen and says what to do. Nothing is public until they are done, and each step ticks itself off.', '', 'is-soft');
            $kit::progress($doneCount, $total, 'Set-up progress');
            $kit::card_close();
            echo '<ol class="ypwr-steps ypwr-checklist">';
            self::render_home_steps($steps, $nextIndex);
            echo '</ol>';
        } else {
            YourPWR_Output::html('<div class="ypwr-card is-soft ypwr-allset"><span class="ypwr-card-ico">' . $kit::icon('check') . '</span><div><h2>You are all set</h2><p>Every set-up step is done. Share your link and the results will appear under Reports.</p></div></div>');
            echo '<details class="ypwr-closed"><summary>Show the set-up checklist</summary><ol class="ypwr-steps ypwr-checklist" style="margin-top:14px">';
            self::render_home_steps($steps, -1);
            echo '</ol></details>';
        }

        // ---- your link ----
        if ($link !== '') {
            $kit::card_open('Your link', 'link', 'Send this to anyone you want to take the assessment. It is yours, so their results come to you.');
            YourPWR_Output::html($kit::copy_box('ypwr-home-link', $link, 'Your assessment link'));
            YourPWR_Output::html('<p>' . $kit::button('Open my link', $link, false, '_blank'));
            $hubUrl = YourPWR_Advisor_Hub::page_url();
            $hubButton = $hubUrl !== null
                ? $kit::button('Open the Advisor Hub', $hubUrl, true, '_blank')
                : $kit::button('Create the Advisor Hub page', YourPWR_Advisor_Hub::recreate_url(), true);
            YourPWR_Output::html($hubButton);
            echo '</p>';
            YourPWR_Output::html($kit::more('<p>Put <code>[yourpwr_prospect_url]</code> on any page to show the link, or <code>[yourpwr_prospect_qr]</code> to show a QR code that opens it. Advisors also find their link, QR code and prospect list in the Advisor Hub.</p>', 'Add it to a page'));
            $kit::card_close();
        }

        // ---- tiles ----
        echo '<div class="ypwr-tiles">';
        YourPWR_Output::html($kit::tile(admin_url('admin.php?page=' . YourPWR_Advisor_Admin::SLUG), 'users', (string) $advisorCount, $advisorCount === 1 ? (YourPWR_Advisor_Title::get() . ', manage and invite') : (YourPWR_Advisor_Title::plural() . ', manage and invite')));
        YourPWR_Output::html($kit::tile(admin_url('admin.php?page=' . YourPWR_Mini_Quizzes_Admin::SLUG), 'sparkle', 'Mini-quizzes', 'Six short quizzes to share'));
        YourPWR_Output::html($kit::tile(admin_url('admin.php?page=yourpwr-reports'), 'doc', 'Reports', 'Every report, who it is for and when'));
        YourPWR_Output::html($kit::tile(admin_url('admin.php?page=yourpwr-games'), 'game', 'Games', 'Games your visitors can play'));
        YourPWR_Output::html($kit::tile(admin_url('admin.php?page=yourpwr-settings'), 'gear', 'Settings', 'Defaults, emails and updates'));
        YourPWR_Output::html($kit::tile(admin_url('admin.php?page=' . YourPWR_Privacy_Settings::PAGE_SLUG), 'shield', 'Privacy', 'Consent wording and clean-up', YourPWR_Consent::setup_missing() !== []));
        echo '</div>';

        $kit::card_open('Want more?', 'sparkle', 'Pro adds the Full Details report, branded PDF reports, tasks and follow-up plans for your contacts, all six games and statistics.', $kit::chip('Pro', 'pro'), 'is-soft');
        YourPWR_Output::html('<p>' . $kit::button('See what Pro adds', YourPWR_Lite_Upgrade::URL, false, '_blank') . '</p>');
        $kit::card_close();

        // ---- good to know ----
        YourPWR_Output::html('<div class="ypwr-section-title">' . $kit::icon('book') . '<span>Good to know</span></div>');
        echo '<div class="ypwr-acc">';

        foreach (self::home_guides() as $guide) {
            echo '<details class="ypwr-closed"><summary>' . esc_html($guide[0]) . '</summary><div>' . wp_kses($guide[1], ['code' => [], 'strong' => [], 'a' => ['href' => [], 'target' => [], 'rel' => []]]) . '</div></details>';
        }

        echo '</div>';

        self::render_whats_new();
        $kit::close_page();
    }

    /**
     * The advisor the set-up steps are about (the logged-in advisor, else the
     * first one), and the link they share.
     *
     * @return array{advisorId: int, advisor: array<string, mixed>|null, link: string}
     */
    private static function setup_context(): array
    {
        $advisorIds = self::advisor_ids();
        $current = get_current_user_id();
        $advisorId = in_array($current, $advisorIds, true) ? $current : ($advisorIds[0] ?? 0);
        $advisor = $advisorId > 0 ? self::find_by_id($advisorId) : null;
        $link = $advisor !== null ? YourPWR_Portal_Controller::prospect_url(YourPWR_Portal_Controller::prospect_code($advisor)) : '';

        return ['advisorId' => $advisorId, 'advisor' => $advisor, 'link' => $link];
    }

    /**
     * Which of the guided set-up steps are done, for the guide card
     * (YourPWR_Setup_Guide). The same signals the Home checklist ticks from.
     *
     * @return array{business: bool, advisor: bool, details: bool, advisor_id: int}
     */
    public static function setup_state(): array
    {
        $context = self::setup_context();
        $id = $context['advisorId'];
        $has = $context['advisor'] !== null;

        return [
            'business' => YourPWR_Consent::setup_missing() === [],
            'advisor' => $has,
            'details' => $has && $id > 0 && (self::has_contact_route($id) || trim((string) get_user_meta($id, 'tm_photo', true)) !== ''),
            'advisor_id' => $id,
        ];
    }

    /**
     * The Home checklist. Every tick is worked out from what the site
     * already holds (the same signals the Dashboard set-up box uses), so a
     * step ticks itself once the thing is really done.
     *
     * @param array<string, mixed>|null $advisor
     * @return list<array{title: string, text: string, done: bool, actions: string}>
     */
    private static function home_steps(?array $advisor, int $advisorId, string $link): array
    {
        $kit = YourPWR_Admin_Kit::class;
        $hasAdvisor = $advisor !== null;
        $hubUrl = YourPWR_Advisor_Hub::page_url();
        $referenceSet = YourPWR_Settings::food_reference_url() !== ''
            || YourPWR_Settings::evidence_library_url() !== ''
            || YourPWR_Settings::vitamin_mineral_reference_url() !== '';
        $detailsDone = $hasAdvisor && ($advisorId > 0 && (self::has_contact_route($advisorId)
            || trim((string) get_user_meta($advisorId, 'tm_photo', true)) !== ''));

        return [
            [
                'title'   => 'Add your business details',
                'text'    => 'Your business name and the addresses of your privacy policy and terms. People see them before they start the assessment. About 3 minutes, and nothing is public until it is done.',
                'done'    => YourPWR_Consent::setup_missing() === [],
                'actions' => $kit::button('Show me how', YourPWR_Setup_Guide::url(admin_url('admin.php?page=' . YourPWR_Privacy_Settings::PAGE_SLUG), 'business')),
            ],
            [
                'title'   => ('Add your first ' . YourPWR_Advisor_Title::get()),
                'text'    => 'Each advisor gets their own link, QR code and prospect list. Working on your own? One button makes you the first. About 2 minutes.',
                'done'    => $hasAdvisor,
                'actions' => $kit::button('Show me how', YourPWR_Setup_Guide::url(admin_url('admin.php?page=' . YourPWR_Advisor_Admin::SLUG), 'advisor')),
            ],
            [
                'title'   => 'Add the advisor\'s details',
                'text'    => 'A photo, a phone or WhatsApp number and any links appear on every report so people know who to contact. About 3 minutes.',
                'done'    => $detailsDone,
                'actions' => $hasAdvisor
                    ? $kit::button('Show me how', YourPWR_Setup_Guide::url(YourPWR_Advisor_Admin::edit_url($advisorId), 'details'))
                    : '',
            ],
            [
                'title'   => 'Take the assessment yourself',
                'text'    => 'It takes about 15 minutes and is the best way to see what your prospects will see.',
                'done'    => YourPWR_Report_Repository::any_exist(),
                'actions' => $kit::button('Start the assessment', $link !== '' ? $link : home_url('/yourpwr/quiz/'), false, '_blank'),
            ],
            [
                'title'   => 'Check the Advisor Hub page',
                'text'    => 'The page your advisors log in to. It was created for you when the plugin was installed.',
                'done'    => $hubUrl !== null,
                'actions' => $hubUrl !== null
                    ? $kit::button('Open the hub', $hubUrl, true, '_blank')
                    : $kit::button('Create the page', YourPWR_Advisor_Hub::recreate_url()),
            ],
            [
                'title'   => 'Add the reference pages (optional)',
                'text'    => 'Put a reference shortcode on a page, then paste that page\'s address into Settings so every report links to it.',
                'done'    => $referenceSet,
                'actions' => $kit::button('Open Settings', admin_url('admin.php?page=yourpwr-settings#t-reports'), true),
            ],
        ];
    }

    /**
     * @param list<array{title: string, text: string, done: bool, actions: string}> $steps
     */
    private static function render_home_steps(array $steps, int $nextIndex): void
    {
        foreach ($steps as $i => $s) {
            YourPWR_Admin_Kit::step($i + 1, $s['title'], $s['text'], $s['done'], $i === $nextIndex, $s['done'] ? '' : $s['actions']);
        }
    }

    /**
     * The short explanations that used to be the Getting Started screen,
     * kept as expandable notes under the checklist. Fixed text, so it can
     * be written as markup.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function home_guides(): array
    {
        $guides = [
            [
                'Find your PWR Score and ten foods',
                '<p>Every report shows the PWR Score, a single number for the whole plan, and Your ten foods: ten foods chosen to work together, each with a serving, a shopping list for the week, and a few PWR Boosts as finishing touches. Clients tick what they already eat and the score redraws. Star PWR badges mark the all-round foods; a tap shows why.</p>',
            ],
            [
                'Share your link',
                '<p>Send the link, or use the QR code and shortcodes from the advisor portal. Add the shortcodes <code>[yourpwr_prospect_url]</code> and <code>[yourpwr_prospect_qr]</code> to any page on your site. The Mini-quizzes screen has a separate link for each of the six short quizzes.</p>',
            ],
            [
                'Let advisors use a digital business card',
                '<p>Each advisor can switch on a one-page card on the Advisor Hub\'s My card tab. It has a QR code, saves them to a phone\'s contacts in one tap, and lets a person share their own details back. Nothing private is shown unless the advisor ticks it. People who share their details appear on the Contacts tab, where each advisor can also move them along a Pipeline board; make sure your privacy policy and the business name are set first, because the sharing form needs them.</p>',
            ],
        ];


        $guides[] = [
            'Add the reference pages and games',
            '<p>Drop <code>[yourpwr_food_reference]</code>, <code>[yourpwr_evidence_library]</code> or <code>[yourpwr_vitamin_mineral_reference]</code> on a page to let people browse the catalogue. Put <code>[yourpwr_methodology]</code> on a page to explain how the PWR Score works, what it is not, and what has and has not been checked. Games are on the <a href="' . esc_url(admin_url('admin.php?page=yourpwr-games')) . '">Games</a> screen.</p>',
        ];

        return $guides;
    }

    /**
     * The Home page's "What's new" cards: the latest three main changes from
     * the YourPWR changelog (see YourPWR_Plugin_Changelog for where they come from and
     * how it falls back to a copy bundled with the plugin).
     */
    private static function render_whats_new(): void
    {
        $kit = YourPWR_Admin_Kit::class;
        $changes = YourPWR_Plugin_Changelog::main_changes(3);

        YourPWR_Output::html('<div class="ypwr-section-title">' . $kit::icon('sparkle') . '<span>What\'s new</span></div>');

        if ($changes['entries'] === []) {
            echo '<p>No release notes to show yet.</p>';

            return;
        }

        echo '<div class="ypwr-news">';

        foreach ($changes['entries'] as $entry) {
            echo '<div class="ypwr-news-card"><div class="ypwr-news-meta">';
            YourPWR_Output::html($kit::chip('v' . $entry['version'], 'soft'));

            if ($entry['tag'] !== '') {
                YourPWR_Output::html($kit::chip($entry['tag'], 'ok'));
            }


            echo '</div><h3>' . esc_html($entry['title']) . '</h3>';

            if ($entry['summary'] !== '') {
                echo '<p>' . esc_html($entry['summary']) . '</p>';
            }

            if ($entry['date'] !== '') {
                echo '<p class="ypwr-news-date">' . esc_html(mysql2date('j F Y', $entry['date'])) . '</p>';
            }

            echo '</div>';
        }

        echo '</div><p class="description">';
        echo $changes['source'] === 'live'
            ? 'Release notes are loaded from yourpwr.co.uk. Only a plain request is sent; nothing about this site is included.'
            : 'Release notes bundled with this version.';
        echo '</p>';
    }

    /**
     * A rejected-code (or similar) notice queued by save_profile_fields()
     * during the user-save request, surfaced on the very next admin page
     * load — the save handler runs just before WordPress's own redirect
     * back to the edit screen, so a transient is what actually carries the
     * message across that redirect, not anything added to this request's
     * own admin_notices output.
     */
    public static function render_queued_notice(): void
    {
        $userId = get_current_user_id();
        $message = get_transient('yourpwr_advisor_notice_' . $userId);

        if (!$message) {
            return;
        }

        delete_transient('yourpwr_advisor_notice_' . $userId);

        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    /**
     * The advisor's prospect code: their login name in the Synergy edition,
     * the stored (admin-editable) code otherwise.
     */
    public static function code_for_user(int $userId): string
    {
        if (YourPWR_Edition::code_is_login()) {
            $user = get_userdata($userId);

            return $user instanceof WP_User ? (string) $user->user_login : '';
        }

        $stored = (string) (get_user_meta($userId, '_yourpwr_code', true) ?: '');


        return $stored;
    }


    /**
     * What an advisor still has to add for prospects to know who to contact,
     * as label => done. Drives the Home checklist, the progress line on each
     * advisor's card and the advisor edit screen, so all three agree.
     *
     * @return array<string, bool>
     */
    public static function profile_items(int $userId): array
    {
        $photo = trim((string) get_user_meta($userId, 'tm_photo', true));

        return [
            'A photo'                          => $photo !== '',
            'A phone number or WhatsApp number' => self::phone($userId) !== '' || self::whatsapp($userId) !== '',
            'A booking link'                    => self::booking_url($userId) !== '',
        ];
    }

    /**
     * Whether prospects have at least one way to reach this advisor: a phone
     * number, WhatsApp, a booking link or the advisor's own link.
     */
    public static function has_contact_route(int $userId): bool
    {
        return self::phone($userId) !== ''
            || self::whatsapp($userId) !== ''
            || self::booking_url($userId) !== ''
            || self::link_url($userId) !== '';
    }

    public static function is_wellness_advisor(WP_User $user): bool
    {
        return in_array(YourPWR_Activator::WELLNESS_ADVISOR_ROLE, (array) $user->roles, true);
    }

    /**
     * @param int|null $excludeUserId When checking a code for uniqueness
     *                                 during save, the advisor being saved
     *                                 shouldn't count as a collision
     *                                 against its own (unchanged, or being
     *                                 re-validated) code.
     * @return array{id: int, name: string, email: string, phone: string, image: string, shopSubdomain: string, shopRegion: string, shopLanguage: string, productsOverride: string, pinnedProductId: ?string, pinnedPackId: ?string, linkLabel: string, linkUrl: string, social: array<string, string>}|null
     */
    public static function find_by_code(string $code, ?int $excludeUserId = null): ?array
    {
        // Synergy edition: the code IS the advisor's login name, so look
        // the user up by login. Logins may contain letters, numbers and
        // . _ - (the characters the entry URL accepts); anything else
        // can't be a code.
        if (YourPWR_Edition::code_is_login()) {
            if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $code)) {
                return null;
            }

            $loginUser = get_user_by('login', $code);

            if (!$loginUser instanceof WP_User
                || !self::is_wellness_advisor($loginUser)
                || ($excludeUserId !== null && (int) $loginUser->ID === $excludeUserId)
            ) {
                return null;
            }

            return self::to_array($loginUser);
        }


        // Same alphabet/length bounds as before: lowercase letters, numbers
        // and hyphens, 3-40 characters (sanitize_title()'s own output
        // alphabet — see save_profile_fields()'s own bounds).
        if (!preg_match('/^[a-z0-9-]{3,40}$/', $code)) {
            return null;
        }

        $args = [
            'meta_key'   => '_yourpwr_code', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one advisor looked up by their own code; at most one row.
            'meta_value' => $code, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one advisor looked up by their own code; at most one row.
            'number'     => 1,
            'fields'     => 'ID',
        ];

        if ($excludeUserId !== null) {
            $args['exclude'] = [$excludeUserId]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- excludes one user id from a small list.
        }

        $ids = get_users($args);

        if (empty($ids)) {
            return null;
        }

        $user = get_userdata((int) $ids[0]);

        if (!$user instanceof WP_User || !self::is_wellness_advisor($user)) {
            return null;
        }

        return self::to_array($user);
    }

    public static function find_by_id(int $id): ?array
    {
        $user = get_userdata($id);

        if (!$user instanceof WP_User || !self::is_wellness_advisor($user)) {
            return null;
        }

        return self::to_array($user);
    }

    private static function to_array(WP_User $user): array
    {
        $userId = $user->ID;

        // Shop country/language, the products override and any pinned
        // product/pack exist only in the Synergy edition. In the generic
        // edition the shop classes aren't even shipped, so none of this is
        // read — the keys are still present (empty) so callers needn't care.
        $shopRegion = '';
        $shopLanguage = '';
        $productsOverride = '';
        $pinnedProductId = null;
        $pinnedPackId = null;

        if (YourPWR_Edition::has_products()) {
            $shopRegion = get_user_meta($userId, 'yourpwr_shop_region', true) ?: YourPWR_Shop_Regions::DEFAULT_REGION;

            if (!YourPWR_Shop_Regions::exists($shopRegion)) {
                $shopRegion = YourPWR_Shop_Regions::DEFAULT_REGION;
            }

            $shopLanguage = get_user_meta($userId, 'yourpwr_shop_language', true) ?: '';

            if (!YourPWR_Shop_Regions::is_valid_language($shopRegion, $shopLanguage)) {
                $shopLanguage = YourPWR_Shop_Regions::default_language($shopRegion);
            }

            $productsOverride = get_user_meta($userId, 'yourpwr_products_override', true);
            if (!in_array($productsOverride, ['1', '0'], true)) {
                $productsOverride = '';
            }

            $pinnedRecommendation = get_user_meta($userId, 'yourpwr_pinned_recommendation', true) ?: '';
            if (preg_match('/^product:([A-Za-z0-9_-]+)$/', $pinnedRecommendation, $matches)) {
                $pinnedProductId = $matches[1];
            } elseif (preg_match('/^pack:([A-Za-z0-9_-]+)$/', $pinnedRecommendation, $matches)) {
                $pinnedPackId = $matches[1];
            }
        }



        return [
            'id'            => $userId,
            'name'          => $user->display_name,
            'email'         => $user->user_email,
            'phone'         => self::phone($userId),
            'linkLabel'     => self::link_label($userId),
            'linkUrl'       => self::link_url($userId),
            'bookingUrl'    => self::booking_url($userId),
            'whatsapp'      => self::whatsapp($userId),
            'contactMethods' => self::contact_methods($userId),
            'alertsOff'     => get_user_meta($userId, 'yourpwr_alerts_off', true) === '1',
            'requestCallOff' => get_user_meta($userId, 'yourpwr_request_call_off', true) === '1',
            'optionsHide'   => get_user_meta($userId, 'yourpwr_options_hide', true) === '1',
            'quizUrl'       => ($code = self::code_for_user($userId)) !== '' ? YourPWR_Portal_Controller::prospect_url($code) : '',
            'image'         => self::photo_url($userId),
            'shopSubdomain' => YourPWR_Edition::has_products() ? self::shop_subdomain($userId) : '',
            'shopRegion'    => $shopRegion,
            'shopLanguage'  => $shopLanguage,
            'productsOverride' => $productsOverride,
            'pinnedProductId' => $pinnedProductId,
            'pinnedPackId'  => $pinnedPackId,
            'weeklyClosingParagraph' => (string) (get_user_meta($userId, 'yourpwr_weekly_email_closing_paragraph', true) ?: ''),
            'social'        => array_filter([
                'facebook'  => get_user_meta($userId, 'fb_social', true) ?: '',
                'instagram' => get_user_meta($userId, 'ig_social', true) ?: '',
                'linkedin'  => get_user_meta($userId, 'li_social', true) ?: '',
            ]),
        ];
    }

    /**
     * The advisor's own "my website / my shop / book a call" link — one
     * label plus one URL, set per advisor (a Lite feature, row 25 of the
     * Lite/Pro list). In the generic edition this is the ONLY route from a
     * report to anything the advisor sells; the Synergy edition's shop
     * links are separate and unaffected. Returns '' for either part when
     * unset, and link_url() only ever returns an http(s) URL.
     */
    public const LINK_LABEL_DEFAULT = 'Visit my website';
    public const LINK_LABEL_MAX_LENGTH = 60;

    private static function link_label(int $userId): string
    {
        return (string) (get_user_meta($userId, 'yourpwr_link_label', true) ?: '');
    }

    private static function link_url(int $userId): string
    {
        $url = (string) (get_user_meta($userId, 'yourpwr_link_url', true) ?: '');

        return preg_match('#^https?://#i', $url) ? $url : '';
    }

    /**
     * The advisor's booking page (Calendly, Cal.com, their own diary page,
     * anything with a web address). Used by the "Book time with your Wellness
     * Advisor" step in the Action Plan and the closing advisor card; when it
     * is blank those fall back to a pre-filled email. A Lite feature. Only an
     * http(s) URL is ever returned.
     */
    public const BOOKING_URL_MAX_LENGTH = 300;

    /** Ways a prospect can reach the advisor, as shown in the contact areas of the report (key => label). */
    public const CONTACT_METHODS = [
        'email'    => 'Email',
        'phone'    => 'Phone call',
        'whatsapp' => 'WhatsApp',
        'booking'  => 'Book online (booking link)',
        'website'  => 'My own website link',
        'social'   => 'Social media links',
    ];

    public const OPTIONS_TEXT_MAX_LENGTH = 600;
    public const NUDGE_TEXT_MAX_LENGTH = 400;

    /**
     * A WhatsApp number as international digits ("447700900123"), or '' when
     * it isn't a usable one. UK is the default country: a number with no
     * country code ("07700 900123", "7700 900123") is read as a UK number.
     * Anything outside the UK needs "+" or "00" and its country code.
     */
    public static function normalise_whatsapp(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $raw);

        if (str_starts_with($raw, '+')) {
            // already international
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '44') && strlen($digits) === 12) {
            // UK number typed with its country code but no "+"
        } else {
            // UK national format: drop the leading trunk 0 and add 44
            $digits = '44' . ltrim($digits, '0');
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digits) ? $digits : '';
    }

    private static function whatsapp(int $userId): string
    {
        return self::normalise_whatsapp((string) (get_user_meta($userId, 'yourpwr_whatsapp', true) ?: ''));
    }

    /**
     * Which contact methods this advisor has chosen to show prospects, or
     * null when they have never chosen (everything they have filled in shows).
     *
     * @return list<string>|null
     */
    private static function contact_methods(int $userId): ?array
    {
        $stored = get_user_meta($userId, 'yourpwr_contact_methods', true);

        if (!is_string($stored) || $stored === '') {
            return null;
        }

        if ($stored === 'none') {
            return [];
        }

        return array_values(array_intersect(explode(',', $stored), array_keys(self::CONTACT_METHODS)));
    }

    private static function booking_url(int $userId): string
    {
        $url = (string) (get_user_meta($userId, 'yourpwr_booking_url', true) ?: '');

        return preg_match('#^https?://#i', $url) ? $url : '';
    }

    /**
     * The advisor's quiz link as a scannable QR code, with a PNG download for
     * printing or sharing. Shared by the admin screen and the front-end
     * profile form. Empty string when there is no link yet.
     */
    public static function qr_block(string $url): string
    {
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }

        $svg = YourPWR_Qr_Code::svg($url, 5);
        $download = '';

        if (function_exists('imagecreate')) {
            $png = YourPWR_Qr_Code::png($url, 10);
            if ($png !== '') {
                $download = '<a class="button button-small" style="margin-left:12px;vertical-align:middle;" download="my-quiz-qr-code.png" href="data:image/png;base64,' . esc_attr(base64_encode($png)) . '">Download QR code (PNG)</a>';
            }
        }

        return '<div class="pwr-qr" style="margin-top:10px;display:flex;align-items:center;flex-wrap:wrap;">'
            . '<span style="display:inline-block;width:130px;height:130px;">' . str_replace('<svg ', '<svg style="width:100%;height:100%" ', $svg) . '</span>'
            . $download
            . '</div>'
            . '<p class="description" style="margin-top:6px;">Print this on a card, flyer or poster, or share the image. Anyone who scans it lands on your quiz.</p>';
    }

    /**
     * The Brand Ambassador ACF field group's 'tm_phone' — see this class's
     * own docblock for why this plugin doesn't keep a separate phone
     * number of its own any more.
     */
    private static function phone(int $userId): string
    {
        return (string) (get_user_meta($userId, 'tm_phone', true) ?: '');
    }

    /**
     * The Brand Ambassador ACF field group's 'tm_shop' — the same Synergy
     * shop subdomain this plugin's own reports need for building product/
     * pack links (see YourPWR_Shop_Links), now sourced from the one place
     * Simon's site already keeps it rather than duplicated here.
     */
    private static function shop_subdomain(int $userId): string
    {
        return (string) (get_user_meta($userId, 'tm_shop', true) ?: '');
    }

    /**
     * The Brand Ambassador ACF field group's 'tm_photo' — a media library
     * attachment id (ACF's own raw storage for an Image field is always
     * just the attachment id, regardless of that field's "return format"
     * setting, which only affects what get_field() builds from it) — so
     * this reads the id straight off user meta and resolves it the same
     * way any other attachment id in this codebase would.
     *
     * Falls back to a Gravatar (or nothing, via the 'blank' default, if
     * this advisor has none) only when tm_photo is empty — before their
     * Brand Ambassador profile has a photo set, say.
     */
    private static function photo_url(int $userId): string
    {
        $stored = get_user_meta($userId, 'tm_photo', true);

        // tm_photo now holds the image's URL (written by the front-end
        // profile form, YourPWR_Advisor_Profile_Form). Older values are a media
        // library attachment id, still read below.
        if (is_string($stored) && preg_match('#^https?://#i', $stored)) {
            return esc_url_raw($stored);
        }

        $attachmentId = (int) $stored;

        if ($attachmentId > 0) {
            $url = wp_get_attachment_image_url($attachmentId, 'medium');

            if ($url) {
                return $url;
            }
        }

        return '';
    }

    /**
     * Active products/packs from the same catalogue ProductResolver/
     * PackResolver read at report-generation time, reduced to id => name
     * pairs for the "Pinned recommendation" dropdown below. Unchanged from
     * YourPWR_Consultant_CPT's own version of this method.
     *
     * @return array{products: array<string, string>, packs: array<string, string>}
     */
    private static function get_recommendation_catalogue(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $cache = ['products' => [], 'packs' => []];

        $productsPath = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/products.json';
        $packsPath = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/packs.json';

        if (is_readable($productsPath)) {
            $decoded = json_decode((string) file_get_contents($productsPath), true);
            foreach (($decoded['products'] ?? []) as $product) {
                if (($product['status'] ?? 'Active') === 'Active' && !empty($product['id']) && !empty($product['name'])) {
                    $cache['products'][$product['id']] = $product['name'];
                }
            }
        }

        if (is_readable($packsPath)) {
            $decoded = json_decode((string) file_get_contents($packsPath), true);
            foreach (($decoded['packs'] ?? []) as $pack) {
                if (($pack['status'] ?? 'Active') === 'Active' && !empty($pack['id']) && !empty($pack['name'])) {
                    $cache['packs'][$pack['id']] = $pack['name'];
                }
            }
        }

        return $cache;
    }

    /**
     * Queues one of the profile screen's small scripts (a file under assets/admin) for the footer.
     */
    private static function add_profile_js(string $file): void
    {
        wp_enqueue_script('yourpwr-profile-' . $file, YOURPWR_PLUGIN_URL . 'assets/admin/profile-' . $file . '.js', [], YOURPWR_PLUGIN_VERSION, true);
    }

    /**
     * Renders the "Wellness Advisor Details" section on WordPress's own
     * Edit User screen (both a person's own profile.php and an admin's
     * user-edit.php for someone else) — only for a user who already
     * carries the Wellness Advisor role, and only to someone who can
     * manage that role (an advisor viewing their own profile has no
     * wp-admin capabilities beyond WordPress's baseline "read", so they
     * never see or can submit these fields for themselves).
     */
    public static function render_profile_fields(WP_User $user): void
    {
        if (!self::is_wellness_advisor($user) || !current_user_can('edit_users')) {
            return;
        }

        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);

        $userId = $user->ID;
        $code = self::code_for_user($userId);
        $linkLabel = self::link_label($userId);
        $linkUrl = self::link_url($userId);
        $bookingUrl = self::booking_url($userId);
        $whatsappStored = (string) (get_user_meta($userId, 'yourpwr_whatsapp', true) ?: '');
        $contactMethods = self::contact_methods($userId) ?? array_keys(self::CONTACT_METHODS);
        $facebook = get_user_meta($userId, 'fb_social', true);
        $instagram = get_user_meta($userId, 'ig_social', true);
        $linkedin = get_user_meta($userId, 'li_social', true);

        $quizUrl = $code ? home_url('/yourpwr/q/' . rawurlencode((string) $code) . '/') : '(saved automatically once this is first saved)';
        ?>
        <h2><?php echo esc_html(YourPWR_Advisor_Title::get()); ?> Details</h2>
        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th><label for="yourpwr_code">Prospect code</label></th>
                    <td>
                        <input type="text" id="yourpwr_code" name="yourpwr_code" value="<?php echo esc_attr($code); ?>" class="regular-text" placeholder="e.g. janedoe or a brand name">
                        <p class="description">Letters, numbers and hyphens only, 3–40 characters — leave blank to have one generated automatically. Changing it later breaks any prospect link already sent out using the old code, so update anyone who has it if you do.</p>
                    </td>
                </tr>
                <tr>
                    <th><label>Prospect link</label></th>
                    <td>
                        <code id="yourpwr_prospect_link_text"><?php echo esc_html($quizUrl); ?></code>
                        <?php if ($code): ?>
                            <button type="button" class="button button-small" id="yourpwr_copy_prospect_link" style="margin-left:6px;vertical-align:baseline;">Copy</button>
                            <span id="yourpwr_copy_prospect_link_feedback" style="margin-left:6px;color:#00a32a;display:none;">Copied!</span>
                            <p class="description">Send this to a prospect. Their finished report will list this <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>'s contact details.</p>
                            <?php YourPWR_Output::html(self::qr_block($quizUrl)); ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><label for="yourpwr_link_url">Advisor's own link</label></th>
                    <td>
                        <input type="text" id="yourpwr_link_label" name="yourpwr_link_label" value="<?php echo esc_attr($linkLabel); ?>" class="regular-text" maxlength="<?php echo (int) self::LINK_LABEL_MAX_LENGTH; ?>" placeholder="Button text, e.g. <?php echo esc_attr(self::LINK_LABEL_DEFAULT); ?>"><br>
                        <input type="url" id="yourpwr_link_url" name="yourpwr_link_url" value="<?php echo esc_attr($linkUrl); ?>" class="regular-text" placeholder="https://" style="margin-top:6px;">
                        <p class="description">Optional. A link to this <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>'s own website, shop or booking page. It appears in their prospects' reports and the results email. Must start with http:// or https://. Leave the web address blank to show no link.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yourpwr_booking_url">Booking link</label></th>
                    <td>
                        <input type="url" id="yourpwr_booking_url" name="yourpwr_booking_url" value="<?php echo esc_attr($bookingUrl); ?>" class="regular-text" placeholder="https://" maxlength="<?php echo (int) self::BOOKING_URL_MAX_LENGTH; ?>">
                        <p class="description">Optional. Your diary or booking page (Calendly, Cal.com, your own site&hellip;). The Action Plan in every report suggests booking time with this <?php echo esc_html(YourPWR_Advisor_Title::get()); ?> to go through the results, and the button goes here. Leave blank and the button opens a pre-filled email instead.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yourpwr_whatsapp">WhatsApp number</label></th>
                    <td>
                        <input type="text" id="yourpwr_whatsapp" name="yourpwr_whatsapp" value="<?php echo esc_attr($whatsappStored); ?>" class="regular-text" placeholder="+44 7700 900123">
                        <p class="description">Optional. UK numbers work as you normally write them (07700 900123). For a number outside the UK, start with + and the country code. Leave blank to offer no WhatsApp button.</p>
                    </td>
                </tr>
                <tr>
                    <th>Contact preferences</th>
                    <td>
                        <input type="hidden" name="yourpwr_contact_methods_present" value="1">
                        <?php foreach (self::CONTACT_METHODS as $methodKey => $methodLabel): ?>
                            <label style="display:inline-block;min-width:230px;margin:0 12px 4px 0;">
                                <input type="checkbox" name="yourpwr_contact_methods[]" value="<?php echo esc_attr($methodKey); ?>" <?php checked(in_array($methodKey, $contactMethods, true)); ?>>
                                <?php echo esc_html($methodLabel); ?>
                            </label>
                        <?php endforeach; ?>
                        <p class="description">Which ways of reaching this <?php echo esc_html(YourPWR_Advisor_Title::get()); ?> to show their prospects in the report (the contact strip at the top, the closing card and the Action Plan buttons). A method only appears if its details are filled in above.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="fb_social">Facebook URL</label></th>
                    <td><input type="url" id="fb_social" name="fb_social" value="<?php echo esc_attr($facebook); ?>" class="regular-text"></td>
                </tr>
                <tr>
                    <th><label for="ig_social">Instagram URL</label></th>
                    <td><input type="url" id="ig_social" name="ig_social" value="<?php echo esc_attr($instagram); ?>" class="regular-text"></td>
                </tr>
                <tr>
                    <th><label for="li_social">LinkedIn URL</label></th>
                    <td><input type="url" id="li_social" name="li_social" value="<?php echo esc_attr($linkedin); ?>" class="regular-text"></td>
                </tr>
            </tbody>
        </table>
        <?php if ($code): ?>
        <?php self::add_profile_js('copy-link'); ?>
        <?php endif; ?>
        <?php self::add_profile_js('region-language'); ?>
        <?php
    }

    /**
     * Saves the fields rendered above — hung off personal_options_update
     * (own profile) and edit_user_profile_update (someone else's), which
     * WordPress calls partway through its own user-save flow, after the
     * core fields (including any role change) have already been applied.
     */
    public static function save_profile_fields(int $userId): void
    {
        if (!isset($_POST[self::NONCE_FIELD]) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)) {
            return;
        }

        if (!current_user_can('edit_users')) {
            return;
        }

        $user = get_userdata($userId);

        if (!$user instanceof WP_User || !self::is_wellness_advisor($user)) {
            return;
        }

        // Synergy: fb_social / ig_social / li_social belong to the ACF Brand
        // Ambassador box, so they are never written here (this screen doesn't draw
        // them). Only a field that was actually posted is ever saved, so a
        // missing input can never blank stored data.
        $fields = YourPWR_Edition::acf_owns_social_fields() ? [] : ['fb_social', 'ig_social', 'li_social'];

        foreach ($fields as $key) {
            if (isset($_POST[$key])) {
                update_user_meta($userId, $key, sanitize_text_field(wp_unslash($_POST[$key])));
            }
        }

        // The advisor's own link — label + URL, saved in every edition.
        // Only an http(s) URL is kept; a bad one is dropped with a notice
        // rather than stored (it is rendered as an href in reports/emails).
        $submittedLinkUrl = isset($_POST['yourpwr_link_url']) ? trim(sanitize_text_field(wp_unslash($_POST['yourpwr_link_url']))) : '';
        $cleanLinkUrl = $submittedLinkUrl !== '' ? esc_url_raw($submittedLinkUrl, ['http', 'https']) : '';
        if ($submittedLinkUrl !== '' && $cleanLinkUrl === '') {
            self::queue_notice("The advisor link \"" . esc_html($submittedLinkUrl) . "\" isn't a valid web address (it must start with http:// or https://) — it wasn't saved.");
        }
        update_user_meta($userId, 'yourpwr_link_url', $cleanLinkUrl);

        $submittedBooking = isset($_POST['yourpwr_booking_url']) ? trim(sanitize_text_field(wp_unslash($_POST['yourpwr_booking_url']))) : '';
        $cleanBooking = $submittedBooking !== '' ? esc_url_raw($submittedBooking, ['http', 'https']) : '';
        if ($submittedBooking !== '' && $cleanBooking === '') {
            self::queue_notice("The booking link \"" . esc_html($submittedBooking) . "\" isn't a valid web address (it must start with http:// or https://) — it wasn't saved.");
        }
        update_user_meta($userId, 'yourpwr_booking_url', mb_substr($cleanBooking, 0, self::BOOKING_URL_MAX_LENGTH));

        // WhatsApp number: kept only when it is a valid international number.
        $submittedWhatsapp = isset($_POST['yourpwr_whatsapp']) ? trim(sanitize_text_field(wp_unslash($_POST['yourpwr_whatsapp']))) : '';
        if ($submittedWhatsapp !== '' && self::normalise_whatsapp($submittedWhatsapp) === '') {
            self::queue_notice("The WhatsApp number \"" . esc_html($submittedWhatsapp) . "\" wasn't saved: it doesn't look like a valid number. UK numbers work as normal (07700 900123); for other countries start with + and the country code.");
            $submittedWhatsapp = '';
        }
        update_user_meta($userId, 'yourpwr_whatsapp', $submittedWhatsapp !== '' ? '+' . self::normalise_whatsapp($submittedWhatsapp) : '');

        // Contact preferences (only when the field was on the form).
        if (isset($_POST['yourpwr_contact_methods_present'])) {
            $chosen = isset($_POST['yourpwr_contact_methods']) ? array_map('sanitize_key', (array) wp_unslash($_POST['yourpwr_contact_methods'])) : [];
            $chosen = array_values(array_intersect($chosen, array_keys(self::CONTACT_METHODS)));
            update_user_meta($userId, 'yourpwr_contact_methods', empty($chosen) ? 'none' : implode(',', $chosen));
        }

        $submittedLinkLabel = isset($_POST['yourpwr_link_label']) ? sanitize_text_field(wp_unslash($_POST['yourpwr_link_label'])) : '';
        update_user_meta($userId, 'yourpwr_link_label', mb_substr($submittedLinkLabel, 0, self::LINK_LABEL_MAX_LENGTH));


        // Editable prospect code, same validation rules as before: 3-40
        // chars, unique across every OTHER advisor, falling back to
        // whatever was already saved (and telling the admin why) rather
        // than silently overwriting with something broken/empty/taken.
        // Synergy edition: the prospect code is the login name, nothing to save.
        if (YourPWR_Edition::code_is_login()) {
            return;
        }

        $existingCode = get_user_meta($userId, '_yourpwr_code', true) ?: '';
        $submittedCode = isset($_POST['yourpwr_code']) ? sanitize_title(wp_unslash($_POST['yourpwr_code'])) : '';

        if ($submittedCode === '' || $submittedCode === $existingCode) {
            // Nothing to validate or write.
        } elseif (mb_strlen($submittedCode) < 3 || mb_strlen($submittedCode) > 40) {
            self::queue_notice('Prospect code must be between 3 and 40 characters (letters, numbers, hyphens) — kept the previous code instead.');
        } elseif (self::find_by_code($submittedCode, $userId) !== null) {
            self::queue_notice("The prospect code \"{$submittedCode}\" is already used by another " . YourPWR_Advisor_Title::get() . " — kept the previous code instead.");
        } else {
            update_user_meta($userId, '_yourpwr_code', $submittedCode);
        }

        if (!get_user_meta($userId, '_yourpwr_code', true)) {
            $fromLogin = '';
            update_user_meta($userId, '_yourpwr_code', $fromLogin !== '' ? $fromLogin : self::generate_unique_code());
        }
    }

    /**
     * An advisor changing their own link code (from their profile). Same rules as the admin screens: 3-40
     * characters, unique across every other advisor. Links and QR codes already shared use the old code and
     * stop working, so the change only happens when the advisor has ticked the confirmation.
     *
     * @return array{changed: bool, message: string} message is empty when there is nothing to say
     */
    public static function change_own_code(int $userId, string $submitted, bool $confirmed): array
    {
        // Synergy edition: the prospect code is the login name, so there is nothing to change here.
        if (YourPWR_Edition::code_is_login()) {
            return ['changed' => false, 'message' => ''];
        }

        $existing = (string) (get_user_meta($userId, '_yourpwr_code', true) ?: '');
        $code = sanitize_title($submitted);

        if ($code === '' || $code === $existing) {
            return ['changed' => false, 'message' => ''];
        }

        if (!$confirmed) {
            return ['changed' => false, 'message' => 'Your link code was not changed: please tick the box to confirm that links and QR codes you have already shared will stop working.'];
        }

        if (mb_strlen($code) < 3 || mb_strlen($code) > 40) {
            return ['changed' => false, 'message' => 'Your link code was not changed: it must be between 3 and 40 characters (letters, numbers and hyphens).'];
        }

        if (self::find_by_code($code, $userId) !== null) {
            return ['changed' => false, 'message' => 'Your link code was not changed: "' . $code . '" is already used by someone else. Please choose another.'];
        }

        update_user_meta($userId, '_yourpwr_code', $code);

        return ['changed' => true, 'message' => ''];
    }

    /**
     * An 8-character, randomly generated, non-sequential code — see
     * YourPWR_Consultant_CPT's original docblock for the same method; the
     * reasoning (short enough for a business card, long enough not to be
     * guessed or walked, not the same as a report's own 32-character guid)
     * is unchanged.
     */
    public static function generate_unique_code(): string
    {
        do {
            $code = strtolower(substr(bin2hex(random_bytes(6)), 0, 8));
        } while (self::find_by_code($code) !== null);

        return $code;
    }

    /**
     * A rejected code change needs to reach the person who just clicked
     * Update — the profile-save hooks fire before WordPress's own redirect
     * back to the edit screen, so this queues a one-time admin notice via
     * a transient rather than trying to inject anything into that
     * response directly. Same mechanism YourPWR_Consultant_CPT used.
     */
    private static function queue_notice(string $message): void
    {
        set_transient('yourpwr_advisor_notice_' . get_current_user_id(), $message, 45);
    }
}
