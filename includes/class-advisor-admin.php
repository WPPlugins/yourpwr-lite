<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * YourPWR > Wellness Advisors (wp-admin): the site admin's one screen for
 * the people who use the front-facing Advisor Hub (see YourPWR_Advisor_Hub).
 *
 *  - A directory: one card per advisor with their contact details, status,
 *    prospect numbers and how much of their profile is filled in.
 *  - A styled edit screen per advisor (hidden from the menu, reached from the
 *    card) holding just the details that appear on reports: name, photo,
 *    phone, WhatsApp, booking and own links, social links, contact
 *    preferences and the prospect code. The long WordPress profile (with the
 *    Pro-only per-advisor settings) stays available from a link on that screen.
 *  - Add an advisor by name and email. The account is created with the
 *    Wellness Advisor role and a random password, and (unless unticked) a
 *    welcome email goes out with a link to set their own password and the
 *    address of the hub. The admin never sees or sets a password.
 *  - Resend the invite (a set-password link only lasts 24 hours, WordPress's
 *    own rule for these links).
 *
 * There is no limit on the number of advisors, on any plan.
 */
final class YourPWR_Advisor_Admin
{
    public const SLUG = 'yourpwr-advisors';
    public const EDIT_SLUG = 'yourpwr-advisor-edit';

    private const INVITE_ACTION = 'yourpwr_advisor_invite';
    private const MAKE_ME_ACTION = 'yourpwr_advisor_make_me';
    private const RESEND_ACTION = 'yourpwr_advisor_resend';
    private const SAVE_ACTION = 'yourpwr_advisor_admin_save';
    private const META_INVITED_AT = 'yourpwr_invited_at';
    private const NAME_MAX = 80;
    private const PHONE_MAX = 40;

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_edit_page']);
        add_action('admin_post_' . self::INVITE_ACTION, [self::class, 'handle_invite']);
        add_action('admin_post_' . self::MAKE_ME_ACTION, [self::class, 'handle_make_me']);
        add_action('admin_post_' . self::RESEND_ACTION, [self::class, 'handle_resend']);
        add_action('admin_post_' . self::SAVE_ACTION, [self::class, 'handle_save']);
        // Keep "Wellness Advisors" lit in the menu while the hidden edit screen is open.
        add_filter('parent_file', [self::class, 'menu_parent']);
        add_filter('submenu_file', [self::class, 'menu_sub']);
    }

    public static function page_url(array $args = []): string
    {
        return add_query_arg($args, admin_url('admin.php?page=' . self::SLUG));
    }

    /** The styled edit screen for one advisor. */
    public static function edit_url(int $userId): string
    {
        return admin_url('admin.php?page=' . self::EDIT_SLUG . '&user=' . $userId);
    }

    /**
     * WordPress refuses a page= address no screen has registered, so the edit
     * screen is registered under a hidden parent. It never shows in the menu.
     */
    public static function add_edit_page(): void
    {
        add_submenu_page(
            'options.php',
            'Edit advisor',
            'Edit advisor',
            'edit_users',
            self::EDIT_SLUG,
            [self::class, 'render_edit']
        );
    }

    private static function on_edit_screen(): bool
    {
        $page = sanitize_key(YourPWR_Request::get_text('page'));

        return $page === self::EDIT_SLUG;
    }

    public static function menu_parent($parent)
    {
        return self::on_edit_screen() ? YourPWR_Wellness_Advisor::MENU_SLUG : $parent;
    }

    public static function menu_sub($sub)
    {
        return self::on_edit_screen() ? self::SLUG : $sub;
    }

    // ---------------------------------------------------------------- page

    public static function render(): void
    {
        if (!current_user_can('edit_users')) {
            wp_die('You do not have permission to view this page.');
        }

        $kit = YourPWR_Admin_Kit::class;
        $ids = YourPWR_Wellness_Advisor::advisor_ids();
        $canCreate = current_user_can('create_users');
        $hubUrl = YourPWR_Advisor_Hub::page_url();
        $hubId = (int) get_option(YourPWR_Advisor_Hub::OPTION_PAGE_ID, 0);
        $counts = YourPWR_Lead_Repository::counts_by_advisor();
        $codeIsLogin = YourPWR_Edition::code_is_login();
        $notice = self::take_notice();
        $now = time();

        $links = [['label' => 'Home', 'url' => $kit::home_url()]];

        if ($canCreate) {
            $links[] = ['label' => 'Add an advisor', 'url' => '#ypwr-add-advisor'];
        }

        $chips = [$kit::chip(count($ids) . (count($ids) === 1 ? ' advisor' : ' advisors'), 'soft')];
        $kit::open_page((YourPWR_Advisor_Title::plural()), 'The people who share your assessment link. Open a card to change the details on their reports.', 'users', $links, $chips);

        if ($notice !== null) {
            $kit::banner(esc_html($notice['message']), $notice['type'] !== 'success', $notice['type'] === 'success' ? 'check' : '');
        }

        // ---- the owner who is also the advisor: no second account needed
        $me = wp_get_current_user();

        if ($me instanceof WP_User && $me->ID > 0 && !YourPWR_Wellness_Advisor::is_wellness_advisor($me)) {
            $kit::card_open('Are you ' . YourPWR_Advisor_Title::a() . ' yourself?', 'user', 'Working on your own, or taking prospects yourself? Use the login you are on now.', '', empty($ids) ? 'is-soft' : '');
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::MAKE_ME_ACTION); ?>">
                <input type="hidden" name="guided" value="<?php echo YourPWR_Request::get_text(YourPWR_Setup_Guide::ARG) === 'advisor' ? '1' : '0'; ?>">
                <?php wp_nonce_field(self::MAKE_ME_ACTION); ?>
                <p>This adds the role to your own account, so you keep full access to the rest of your site and nobody needs a second email address. You get your own assessment link and QR code straight away.</p>
                <p><button type="submit" class="ypwr-btn"><?php echo esc_html('Make me ' . YourPWR_Advisor_Title::a()); ?></button></p>
            </form>
            <?php
            $kit::card_close();
        }

        if (empty($ids)) {
            $kit::card_open('No advisors yet', 'users', 'Add the first one below. They get a welcome email with a link to choose a password.');
            $kit::card_close();
        } else {
            $view = self::directory_view($ids, $counts);
            self::render_toolbar($view);

            if (empty($view['rows'])) {
                echo '<p class="ypwr-adv-none">No ' . esc_html(YourPWR_Advisor_Title::plural()) . ' match that search. <a href="' . esc_url(self::page_url()) . '">Show everyone</a></p>';
            } else {
                echo '<div class="ypwr-advisors">';

                foreach ($view['rows'] as $user) {
                    self::render_card($user, $counts[(int) $user->ID] ?? ['total' => 0, 'new' => 0], $now);
                }

                echo '</div>';
                self::render_pager($view);
            }
        }

        // ---- add an advisor
        echo '<div id="ypwr-add-advisor">';
        $kit::card_open('Add an advisor', 'plus', 'They get their own link, QR code and prospect list.');

        // Lite does not create accounts: the site owner adds the person under Users > Add New, then picks them here.
        if (!current_user_can('promote_users')) {
            echo '<p>Your account can\'t change user roles, so you can\'t add advisors here.</p>';
        } else {
            $candidates = get_users([
                'exclude' => $ids,
                'orderby' => 'display_name',
                'number'  => 200,
                'fields'  => ['ID', 'display_name', 'user_email'],
            ]);
            ?>
            <p>Add the person under <a href="<?php echo esc_url(admin_url('user-new.php')); ?>">Users &rsaquo; Add New</a> first, then choose them here to make them <?php echo esc_html(YourPWR_Advisor_Title::a()); ?>.</p>
            <?php if (empty($candidates)): ?>
                <p class="description">Everyone with an account on this site is already <?php echo esc_html(YourPWR_Advisor_Title::a()); ?>.</p>
            <?php else: ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::INVITE_ACTION); ?>">
                <?php wp_nonce_field(self::INVITE_ACTION); ?>
                <p>
                    <label for="yourpwr_adv_user" class="screen-reader-text">Person to add</label>
                    <select id="yourpwr_adv_user" name="user_id" required>
                        <option value="">Choose a person&hellip;</option>
                        <?php foreach ($candidates as $candidate): ?>
                            <option value="<?php echo (int) $candidate->ID; ?>"><?php echo esc_html($candidate->display_name . ' (' . $candidate->user_email . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p><button type="submit" class="ypwr-btn">Add advisor</button></p>
            </form>
            <?php endif; ?>
            <?php
        }

        $kit::card_close();
        echo '</div>';

        // ---- the hub page
        $kit::card_open('Advisor Hub', 'globe', 'The page your advisors log in to, so none of them ever needs the WordPress admin.');

        if ($hubUrl !== null) {
            YourPWR_Output::html($kit::copy_box('ypwr-adv-hub-url', $hubUrl, 'Advisor Hub address'));
            YourPWR_Output::html('<p>' . $kit::button('Open the hub', $hubUrl, false, '_blank'));

            if ($hubId > 0) {
                YourPWR_Output::html(' ' . $kit::button('Edit the page', (string) (get_edit_post_link($hubId, 'raw') ?: '#'), true));
            }

            echo '</p>';
            echo ('<p class="description">It is an ordinary page on your site, so you can add it to a menu or move it. People who only have the ' . esc_html(YourPWR_Advisor_Title::get()) . ' role are sent straight to it after logging in')
                . (YourPWR_Advisor_Hub::lockdown_enabled() ? '' : ' (currently switched off)')
                . '; change that under <a href="' . esc_url(admin_url('admin.php?page=yourpwr-settings')) . '">Settings</a>.</p>';
        } else {
            echo '<p><strong>There is no published Advisor Hub page.</strong> Create it again and advisors can log in and use it.</p>';
            YourPWR_Output::html('<p>' . $kit::button('Create the Advisor Hub page', YourPWR_Advisor_Hub::recreate_url()) . '</p>');
        }

        $kit::card_close();
        $kit::close_page();
    }

    private const PER_PAGE = 30;

    private const FILTERS = [
        'all'        => 'Everyone',
        'never'      => 'Not logged in yet',
        'loggedin'   => 'Has logged in',
        'prospects'  => 'Has prospects',
        'new'        => 'Has new prospects',
        'noprospects' => 'No prospects yet',
        'incomplete' => 'Profile not complete',
    ];

    private const SORTS = [
        'name'      => 'Name A to Z',
        'name_desc' => 'Name Z to A',
        'prospects' => 'Most prospects',
        'new'       => 'Most new prospects',
        'login'     => 'Logged in most recently',
        'login_old' => 'Not logged in for longest',
        'profile'   => 'Profile least complete',
    ];

    /**
     * The advisors to show on this page of the directory: searched (name, username, email,
     * link code), filtered, sorted and cut into pages from the query string. Read-only, so it
     * changes nothing and needs no nonce.
     *
     * @param list<int> $ids
     * @param array<int, array{total: int, new: int}> $counts
     * @return array{rows: list<WP_User>, total: int, matched: int, page: int, pages: int, s: string, show: string, orderby: string}
     */
    private static function directory_view(array $ids, array $counts): array
    {
        $s = trim(YourPWR_Request::get_text('s'));
        $show = YourPWR_Request::get_text('show', 'all');
        $orderby = YourPWR_Request::get_text('orderby', 'name');
        $show = array_key_exists($show, self::FILTERS) ? $show : 'all';
        $orderby = array_key_exists($orderby, self::SORTS) ? $orderby : 'name';

        cache_users($ids);
        update_meta_cache('user', $ids);

        $needle = function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s);
        $lower = static fn (string $v): string => function_exists('mb_strtolower') ? mb_strtolower($v) : strtolower($v);
        $needsProfile = $show === 'incomplete' || $orderby === 'profile';
        $entries = [];

        foreach ($ids as $id) {
            $user = get_userdata($id);

            if (!($user instanceof WP_User)) {
                continue;
            }

            $name = $user->display_name !== '' ? $user->display_name : $user->user_login;
            $stat = $counts[$id] ?? ['total' => 0, 'new' => 0];
            $last = (int) get_user_meta($id, YourPWR_Advisor_Hub::META_LAST_LOGIN, true);

            if ($needle !== '') {
                $haystack = $lower($name . ' ' . $user->user_login . ' ' . $user->user_email . ' ' . YourPWR_Wellness_Advisor::code_for_user($id));

                if (strpos($haystack, $needle) === false) {
                    continue;
                }
            }

            $missing = 0;

            if ($needsProfile) {
                $items = YourPWR_Wellness_Advisor::profile_items($id);
                $missing = count($items) - count(array_filter($items));
            }

            $keep = match ($show) {
                'never'       => $last === 0,
                'loggedin'    => $last > 0,
                'prospects'   => (int) $stat['total'] > 0,
                'new'         => (int) $stat['new'] > 0,
                'noprospects' => (int) $stat['total'] === 0,
                'incomplete'  => $missing > 0,
                default       => true,
            };

            if (!$keep) {
                continue;
            }

            $entries[] = ['user' => $user, 'name' => $lower($name), 'total' => (int) $stat['total'], 'new' => (int) $stat['new'], 'last' => $last, 'missing' => $missing];
        }

        usort($entries, static function (array $a, array $b) use ($orderby): int {
            $byName = strcmp($a['name'], $b['name']);

            return match ($orderby) {
                'name_desc' => -$byName,
                'prospects' => ($b['total'] <=> $a['total']) ?: $byName,
                'new'       => ($b['new'] <=> $a['new']) ?: $byName,
                'login'     => ($b['last'] <=> $a['last']) ?: $byName,
                'login_old' => ($a['last'] <=> $b['last']) ?: $byName,
                'profile'   => ($b['missing'] <=> $a['missing']) ?: $byName,
                default     => $byName,
            };
        });

        $matched = count($entries);
        $pages = max(1, (int) ceil($matched / self::PER_PAGE));
        $page = min($pages, max(1, (int) YourPWR_Request::get_text('paged', '1')));
        $slice = array_slice($entries, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return [
            'rows'    => array_map(static fn (array $e): WP_User => $e['user'], $slice),
            'total'   => count($ids),
            'matched' => $matched,
            'page'    => $page,
            'pages'   => $pages,
            's'       => $s,
            'show'    => $show,
            'orderby' => $orderby,
        ];
    }

    /** @param array{total: int, matched: int, s: string, show: string, orderby: string} $view */
    private static function render_toolbar(array $view): void
    {
        $filtered = $view['s'] !== '' || $view['show'] !== 'all' || $view['orderby'] !== 'name';

        // A handful of advisors need no search box.
        if ($view['total'] <= 8 && !$filtered) {
            return;
        }
        ?>
        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="ypwr-adv-toolbar">
            <input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>">
            <p class="ypwr-adv-field ypwr-adv-search">
                <label for="ypwr-adv-s">Search</label>
                <input type="search" id="ypwr-adv-s" name="s" value="<?php echo esc_attr($view['s']); ?>" placeholder="Name, email or link code">
            </p>
            <p class="ypwr-adv-field">
                <label for="ypwr-adv-show">Show</label>
                <select id="ypwr-adv-show" name="show">
                    <?php foreach (self::FILTERS as $value => $label): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($view['show'], $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p class="ypwr-adv-field">
                <label for="ypwr-adv-orderby">Sort by</label>
                <select id="ypwr-adv-orderby" name="orderby">
                    <?php foreach (self::SORTS as $value => $label): ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($view['orderby'], $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p class="ypwr-adv-actions">
                <button type="submit" class="ypwr-btn">Apply</button>
                <?php if ($filtered): ?>
                    <a class="ypwr-btn is-ghost" href="<?php echo esc_url(self::page_url()); ?>">Clear</a>
                <?php endif; ?>
            </p>
        </form>
        <p class="ypwr-adv-count"><?php
            echo esc_html($view['matched'] === $view['total']
                ? 'Showing all ' . number_format($view['total']) . ' ' . ($view['total'] === 1 ? YourPWR_Advisor_Title::get() : YourPWR_Advisor_Title::plural())
                : number_format($view['matched']) . ' of ' . number_format($view['total']) . ' ' . YourPWR_Advisor_Title::plural() . ' match');
        ?></p>
        <?php
    }

    /** @param array{page: int, pages: int, matched: int, s: string, show: string, orderby: string} $view */
    private static function render_pager(array $view): void
    {
        if ($view['pages'] <= 1) {
            return;
        }

        $args = ['s' => $view['s'], 'show' => $view['show'], 'orderby' => $view['orderby']];
        $link = static fn (int $page, string $label, bool $current = false): string => $current
            ? '<span class="ypwr-btn" aria-current="page">' . esc_html($label) . '</span>'
            : '<a class="ypwr-btn is-ghost" href="' . esc_url(self::page_url($args + ['paged' => $page])) . '">' . esc_html($label) . '</a>';

        echo '<p class="ypwr-adv-pager">';

        if ($view['page'] > 1) {
            YourPWR_Output::html($link($view['page'] - 1, 'Previous'));
        }

        for ($p = 1; $p <= $view['pages']; $p++) {
            if ($p === 1 || $p === $view['pages'] || abs($p - $view['page']) <= 2) {
                YourPWR_Output::html($link($p, (string) $p, $p === $view['page']));
            } elseif (abs($p - $view['page']) === 3) {
                echo '<span class="ypwr-adv-gap">&hellip;</span>';
            }
        }

        if ($view['page'] < $view['pages']) {
            YourPWR_Output::html($link($view['page'] + 1, 'Next'));
        }

        echo '</p>';
    }

    /**
     * One advisor's card in the directory.
     *
     * @param array{total: int, new: int} $stat
     */
    private static function render_card(WP_User $user, array $stat, int $now): void
    {
        $kit = YourPWR_Admin_Kit::class;
        $id = (int) $user->ID;
        $info = YourPWR_Wellness_Advisor::find_by_id($id);
        $active = YourPWR_Wellness_Advisor::is_active_advisor($id);
        $last = (int) get_user_meta($id, YourPWR_Advisor_Hub::META_LAST_LOGIN, true);
        $invited = (int) get_user_meta($id, self::META_INVITED_AT, true);
        $name = $user->display_name !== '' ? $user->display_name : $user->user_login;
        $hasPhoto = trim((string) get_user_meta($id, 'tm_photo', true)) !== '';
        $photo = $hasPhoto && $info !== null ? (string) $info['image'] : '';
        $phone = $info !== null ? trim((string) $info['phone']) : '';
        $whatsapp = $info !== null ? trim((string) $info['whatsapp']) : '';
        $site = $info !== null ? trim((string) ($info['linkUrl'] ?? '')) : '';
        $code = YourPWR_Wellness_Advisor::code_for_user($id);
        $items = YourPWR_Wellness_Advisor::profile_items($id);
        $done = count(array_filter($items));
        $editUrl = self::edit_url($id);

        if (!$active) {
            $status = $kit::chip('Not active on this plan', 'off');
        } elseif ($last === 0) {
            $status = $kit::chip('Not logged in yet', 'attn');
        } else {
            $status = $kit::chip('Active', 'ok');
        }

        echo '<article class="ypwr-acard' . ($active ? '' : ' is-inactive') . '">';
        echo '<div class="ypwr-acard-top"><span class="ypwr-avatar">';

        if ($photo !== '') {
            echo '<img src="' . esc_url($photo) . '" alt="">';
        } else {
            echo esc_html(self::initials($name));
        }

        echo '</span><div class="ypwr-acard-id"><h3><a href="' . esc_url($editUrl) . '">' . esc_html($name) . '</a></h3>';
        echo '<p class="ypwr-acard-sub">' . ($code !== '' ? 'Link code: <code>' . esc_html($code) . '</code>' : 'No link code yet') . '</p>';
        YourPWR_Output::html($status . '</div></div>');

        echo '<ul class="ypwr-acard-contact">';
        YourPWR_Output::html('<li>' . $kit::icon('mail') . '<a href="mailto:' . esc_attr($user->user_email) . '">' . esc_html($user->user_email) . '</a></li>');
        YourPWR_Output::html($phone !== ''
            ? '<li>' . $kit::icon('phone') . '<a href="tel:' . esc_attr(preg_replace('/[^0-9+]/', '', $phone)) . '">' . esc_html($phone) . '</a></li>'
            : '<li class="is-missing">' . $kit::icon('phone') . 'No phone number yet</li>');

        if ($whatsapp !== '') {
            YourPWR_Output::html('<li>' . $kit::icon('chat') . 'WhatsApp ' . esc_html($whatsapp) . '</li>');
        }

        if ($site !== '') {
            YourPWR_Output::html('<li>' . $kit::icon('link') . '<a href="' . esc_url($site) . '" target="_blank" rel="noopener">' . esc_html((string) preg_replace('#^https?://(www\.)?#i', '', rtrim($site, '/'))) . '</a></li>');
        }

        $quizUrl = $code !== '' ? YourPWR_Portal_Controller::prospect_url($code) : '';

        if ($quizUrl !== '') {
            YourPWR_Output::html('<li class="ypwr-acard-quiz">' . $kit::icon('link') . '<span>Quiz link: <a href="' . esc_url($quizUrl) . '" target="_blank" rel="noopener">' . esc_html((string) preg_replace('#^https?://(www\.)?#i', '', rtrim($quizUrl, '/'))) . '</a></span></li>');
        }

        echo '</ul>';

        echo '<div class="ypwr-acard-stats"><span><b>' . (int) $stat['total'] . '</b> ' . ((int) $stat['total'] === 1 ? 'prospect' : 'prospects') . '</span>';
        echo '<span><b>' . (int) $stat['new'] . '</b> new</span>';
        echo '<span>' . ($last > 0
            ? 'Last login ' . esc_html(human_time_diff($last, $now)) . ' ago'
            : ($invited > 0 ? 'Invited ' . esc_html(human_time_diff($invited, $now)) . ' ago' : 'Never logged in')) . '</span></div>';

        $kit::progress($done, count($items), $done === count($items) ? 'Profile complete' : 'Profile');

        YourPWR_Output::html('<div class="ypwr-acard-actions">' . $kit::button('Edit details', $editUrl));

        if ($quizUrl !== '') {
            YourPWR_Output::html($kit::button('Open quiz link', $quizUrl, true, '_blank'));
        }

        if ($active && current_user_can('edit_user', $id)) {
            YourPWR_Output::html($kit::button('Resend invite', wp_nonce_url(admin_url('admin-post.php?action=' . self::RESEND_ACTION . '&user=' . $id), self::RESEND_ACTION), true));
        }

        echo '</div></article>';
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $out = '';

        foreach (array_slice(array_filter($parts), 0, 2) as $part) {
            $out .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $out !== '' ? $out : '?';
    }

    // ----------------------------------------------------------- edit screen

    public static function render_edit(): void
    {
        $userId = YourPWR_Request::get_int('user');
        $user = $userId > 0 ? get_userdata($userId) : false;

        if (!current_user_can('edit_users') || ($userId > 0 && !current_user_can('edit_user', $userId))) {
            wp_die('You do not have permission to view this page.');
        }

        if (!$user instanceof WP_User || !YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            wp_die(esc_html('That person is not ' . YourPWR_Advisor_Title::a() . '.') . ' <a href="' . esc_url(self::page_url()) . '">Back to the advisors</a>.', 'Not an advisor', ['response' => 404]);
        }

        $kit = YourPWR_Admin_Kit::class;
        $notice = self::take_notice();
        $name = $user->display_name !== '' ? $user->display_name : $user->user_login;
        $meta = static fn (string $key): string => trim((string) get_user_meta($userId, $key, true));
        $info = YourPWR_Wellness_Advisor::find_by_id($userId);
        $code = YourPWR_Wellness_Advisor::code_for_user($userId);
        $quizUrl = $info !== null ? (string) $info['quizUrl'] : '';
        $hasPhoto = $meta('tm_photo') !== '';
        $photo = $hasPhoto && $info !== null ? (string) $info['image'] : '';
        $contactMethods = $info !== null && is_array($info['contactMethods']) ? $info['contactMethods'] : array_keys(YourPWR_Wellness_Advisor::CONTACT_METHODS);
        $socialOwned = YourPWR_Edition::acf_owns_social_fields();
        $items = YourPWR_Wellness_Advisor::profile_items($userId);
        $done = count(array_filter($items));
        $active = YourPWR_Wellness_Advisor::is_active_advisor($userId);
        $last = (int) get_user_meta($userId, YourPWR_Advisor_Hub::META_LAST_LOGIN, true);

        $status = !$active ? $kit::chip('Not active on this plan', 'off') : ($last === 0 ? $kit::chip('Not logged in yet', 'attn') : $kit::chip('Active', 'ok'));

        $kit::open_page(
            $name,
            'These details appear on every report this advisor sends, so prospects know who to contact.',
            'user',
            [['label' => 'All advisors', 'url' => self::page_url()]],
            [$status, $kit::chip($done . ' of ' . count($items) . ' profile steps done', $done === count($items) ? 'ok' : 'soft')],
            (YourPWR_Advisor_Title::get())
        );

        if ($notice !== null) {
            $kit::banner(esc_html($notice['message']), $notice['type'] !== 'success', $notice['type'] === 'success' ? 'check' : '');
        }

        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" class="ypwr-form">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE_ACTION); ?>">
            <input type="hidden" name="user" value="<?php echo (int) $userId; ?>">
            <?php wp_nonce_field(self::SAVE_ACTION); ?>

            <?php $kit::card_open('About them', 'user', 'Their name, photo and the phone number prospects see.'); ?>
            <table class="form-table ypwr-fields" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="ypwr_full_name">Full name</label></th>
                        <td><input type="text" id="ypwr_full_name" name="full_name" class="regular-text" maxlength="<?php echo (int) self::NAME_MAX; ?>" value="<?php echo esc_attr($meta('full_name') ?: $user->display_name); ?>">
                            <p class="description">Shown on reports and in the Advisor Hub.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ypwr_first_name">First name</label></th>
                        <td><input type="text" id="ypwr_first_name" name="tm_name" class="regular-text" maxlength="<?php echo (int) self::NAME_MAX; ?>" value="<?php echo esc_attr($meta('tm_name') ?: $user->first_name); ?>">
                            <p class="description">Used in friendly lines such as &ldquo;Hi Jane&rdquo;.</p></td>
                    </tr>
                    <tr>
                        <th scope="row">Email</th>
                        <td><?php echo esc_html($user->user_email); ?>
                            <p class="description">Their account email. Prospect notifications go here. To change it, use <a href="<?php echo esc_url(get_edit_user_link($userId)); ?>">their WordPress profile</a>.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ypwr_phone">Phone</label></th>
                        <td><input type="text" id="ypwr_phone" name="tm_phone" class="regular-text" maxlength="<?php echo (int) self::PHONE_MAX; ?>" value="<?php echo esc_attr($meta('tm_phone')); ?>" placeholder="07700 900123">
                            <p class="description">Optional. Shown as a &ldquo;call&rdquo; button on reports when &ldquo;Phone call&rdquo; is ticked below.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ypwr_photo">Photo</label></th>
                        <td>
                            <div class="ypwr-photo-row">
                                <span class="ypwr-avatar is-large"><?php echo $photo !== '' ? wp_kses_post('<img src="' . esc_url($photo) . '" alt="">') : esc_html(self::initials($name)); ?></span>
                                <div>
                                    <input type="file" id="ypwr_photo" name="tm_photo" accept="image/png,image/gif,image/jpeg">
                                    <p class="description">A PNG, GIF or JPG up to 8 MB. A square face photo looks best.</p>
                                    <?php if ($hasPhoto): ?>
                                        <label class="ypwr-check"><input type="checkbox" name="remove_photo" value="1"><span>Remove the current photo</span></label>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <?php $kit::card_close(); ?>


            <?php $kit::card_open('Their assessment link', 'link', 'What they send to a prospect. Their finished report lists this advisor\'s details.'); ?>
            <table class="form-table ypwr-fields" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="ypwr_code">Link code</label></th>
                        <td>
                            <?php if (YourPWR_Edition::code_is_login()): ?>
                                <input type="text" id="ypwr_code" value="<?php echo esc_attr($code); ?>" class="regular-text" readonly>
                                <p class="description">This is the advisor's username, so it can't be changed here.</p>
                            <?php else: ?>
                                <input type="text" id="ypwr_code" name="yourpwr_code" value="<?php echo esc_attr($code); ?>" class="regular-text" placeholder="e.g. janedoe or a brand name">
                                <p class="description">Letters, numbers and hyphens only, 3 to 40 characters. Changing it later breaks any link already sent out with the old code, so tell anyone who has it.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if ($quizUrl !== ''): ?>
                    <tr>
                        <th scope="row">Link and QR code</th>
                        <td>
                            <?php YourPWR_Output::html($kit::copy_box('ypwr-edit-link', $quizUrl, 'Assessment link')); ?>
                            <div class="ypwr-qr-wrap"><?php YourPWR_Output::html(YourPWR_Wellness_Advisor::qr_block($quizUrl)); ?></div>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php $kit::card_close(); ?>

            <?php $kit::card_open('How prospects reach them', 'chat', 'Each method appears on reports only when its details are filled in and it is ticked.'); ?>
            <table class="form-table ypwr-fields" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="ypwr_whatsapp">WhatsApp number</label></th>
                        <td><input type="text" id="ypwr_whatsapp" name="yourpwr_whatsapp" class="regular-text" value="<?php echo esc_attr($meta('yourpwr_whatsapp')); ?>" placeholder="+44 7700 900123">
                            <p class="description">Optional. UK numbers work as you normally write them (07700 900123); for another country start with + and the country code.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ypwr_booking">Booking link</label></th>
                        <td><input type="url" id="ypwr_booking" name="yourpwr_booking_url" class="regular-text" placeholder="https://" maxlength="<?php echo (int) YourPWR_Wellness_Advisor::BOOKING_URL_MAX_LENGTH; ?>" value="<?php echo esc_attr($meta('yourpwr_booking_url')); ?>">
                            <p class="description">Optional. A diary or booking page (Calendly, Cal.com, their own site). The Action Plan suggests booking time with this advisor and the button goes here. Leave it blank and the button opens a pre-filled email instead.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ypwr_link_label">Their own link</label></th>
                        <td>
                            <div class="ypwr-subfield"><label for="ypwr_link_label">Button text</label>
                                <input type="text" id="ypwr_link_label" name="yourpwr_link_label" class="regular-text" maxlength="<?php echo (int) YourPWR_Wellness_Advisor::LINK_LABEL_MAX_LENGTH; ?>" value="<?php echo esc_attr($meta('yourpwr_link_label')); ?>" placeholder="<?php echo esc_attr(YourPWR_Wellness_Advisor::LINK_LABEL_DEFAULT); ?>"></div>
                            <div class="ypwr-subfield"><label for="ypwr_link_url">Web address</label>
                                <input type="url" id="ypwr_link_url" name="yourpwr_link_url" class="regular-text" placeholder="https://" value="<?php echo esc_attr($meta('yourpwr_link_url')); ?>"></div>
                            <p class="description">Optional. Their own website, shop or booking page. Leave the web address blank to show no link.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Show on reports</th>
                        <td>
                            <input type="hidden" name="yourpwr_contact_methods_present" value="1">
                            <div class="ypwr-checks">
                                <?php foreach (YourPWR_Wellness_Advisor::CONTACT_METHODS as $methodKey => $methodLabel): ?>
                                    <label class="ypwr-check"><input type="checkbox" name="yourpwr_contact_methods[]" value="<?php echo esc_attr($methodKey); ?>" <?php checked(in_array($methodKey, $contactMethods, true)); ?>><span><?php echo esc_html($methodLabel); ?></span></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="description">Which ways of reaching this advisor appear on the report: the contact strip at the top, the closing card and the Action Plan buttons.</p>
                        </td>
                    </tr>
                    <?php if (!$socialOwned): ?>
                        <?php foreach (['fb_social' => 'Facebook', 'ig_social' => 'Instagram', 'li_social' => 'LinkedIn'] as $key => $label): ?>
                        <tr>
                            <th scope="row"><label for="ypwr_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?> link</label></th>
                            <td><input type="url" id="ypwr_<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($key); ?>" class="regular-text" placeholder="https://" value="<?php echo esc_attr($meta($key)); ?>"></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php $kit::card_close(); ?>

            <div class="ypwr-savebar">
                <p>Changes show on this advisor's reports straight away.</p>
                <button type="submit" class="ypwr-btn">Save changes</button>
            </div>
        </form>

        <?php
        $kit::card_open('More options', 'gear', 'Other ways to manage this advisor.');
        echo '<p>';

        if ($active) {
            YourPWR_Output::html($kit::button('Resend the welcome email', wp_nonce_url(admin_url('admin-post.php?action=' . self::RESEND_ACTION . '&user=' . $userId), self::RESEND_ACTION), true) . ' ');
        }

        YourPWR_Output::html($kit::button('Full WordPress profile', get_edit_user_link($userId), true) . ' ');
        YourPWR_Output::html($kit::button('Back to all advisors', self::page_url()));
        echo '</p>';
        $kit::card_close();
        $kit::close_page();
    }

    // ------------------------------------------------------------ handlers

    /** Saves the edit screen. Mirrors what the advisor's own profile form accepts. */
    public static function handle_save(): void
    {
        check_admin_referer(self::SAVE_ACTION);

        $post = YourPWR_Request::post();

        $userId = absint($post['user'] ?? 0);

        if (!current_user_can('edit_users') || !current_user_can('edit_user', $userId)) {
            wp_die('You do not have permission to do that.');
        }

        $user = get_userdata($userId);

        if (!$user instanceof WP_User || !YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            self::finish('error', ('That user isn\'t ' . YourPWR_Advisor_Title::a() . '.'));
        }

        $back = self::edit_url($userId);
        $errors = [];
        $text = static fn (string $key, int $max): string => mb_substr(sanitize_text_field((string) ($post[$key] ?? '')), 0, $max);
        $url = static function (string $key, string $label) use (&$errors, $post): ?string {
            $raw = trim((string) ($post[$key] ?? ''));
            $clean = $raw !== '' ? esc_url_raw($raw, ['http', 'https']) : '';

            if ($raw !== '' && $clean === '') {
                $errors[] = 'The ' . $label . ' "' . $raw . '" isn\'t a valid web address (it must start with http:// or https://), so it wasn\'t saved.';

                return null;
            }

            return $clean;
        };

        // ---- who they are
        $first = $text('tm_name', self::NAME_MAX);
        $full = $text('full_name', self::NAME_MAX);
        update_user_meta($userId, 'tm_name', $first);
        update_user_meta($userId, 'full_name', $full);
        update_user_meta($userId, 'tm_phone', $text('tm_phone', self::PHONE_MAX));


        // ---- photo
        if (!empty($post['remove_photo'])) {
            delete_user_meta($userId, 'tm_photo');
        }

        $photoFile = YourPWR_Request::file('tm_photo');
        if ($photoFile !== [] && $photoFile['name'] !== '' && $photoFile['error'] !== UPLOAD_ERR_NO_FILE) {
            $photo = YourPWR_Advisor_Profile_Form::store_photo($userId, $photoFile);

            if (is_wp_error($photo)) {
                $errors[] = str_replace(['Your photo', 'Your other changes'], ['The photo', 'The other changes'], $photo->get_error_message());
            } else {
                update_user_meta($userId, 'tm_photo', $photo);
            }
        }

        // ---- prospect code
        if (!YourPWR_Edition::code_is_login() && isset($post['yourpwr_code'])) {
            $existing = (string) (get_user_meta($userId, '_yourpwr_code', true) ?: '');
            $submitted = sanitize_title(wp_unslash((string) $post['yourpwr_code']));

            if ($submitted !== '' && $submitted !== $existing) {
                if (mb_strlen($submitted) < 3 || mb_strlen($submitted) > 40) {
                    $errors[] = 'The link code must be between 3 and 40 characters (letters, numbers, hyphens), so the previous code was kept.';
                } elseif (YourPWR_Wellness_Advisor::find_by_code($submitted, $userId) !== null) {
                    $errors[] = 'The link code "' . $submitted . '" is already used by another advisor, so the previous code was kept.';
                } else {
                    update_user_meta($userId, '_yourpwr_code', $submitted);
                }
            }
        }

        // ---- manager (Pro+)

        // ---- ways to reach them
        $link = $url('yourpwr_link_url', 'link');

        if ($link !== null) {
            update_user_meta($userId, 'yourpwr_link_url', $link);
        }

        update_user_meta($userId, 'yourpwr_link_label', $text('yourpwr_link_label', YourPWR_Wellness_Advisor::LINK_LABEL_MAX_LENGTH));

        $booking = $url('yourpwr_booking_url', 'booking link');

        if ($booking !== null) {
            update_user_meta($userId, 'yourpwr_booking_url', mb_substr($booking, 0, YourPWR_Wellness_Advisor::BOOKING_URL_MAX_LENGTH));
        }

        $rawWhatsapp = $text('yourpwr_whatsapp', 40);
        $normWhatsapp = YourPWR_Wellness_Advisor::normalise_whatsapp($rawWhatsapp);

        if ($rawWhatsapp !== '' && $normWhatsapp === '') {
            $errors[] = 'The WhatsApp number "' . $rawWhatsapp . '" wasn\'t saved: it doesn\'t look like a valid number. UK numbers work as normal (07700 900123); for other countries start with + and the country code.';
        } else {
            update_user_meta($userId, 'yourpwr_whatsapp', $normWhatsapp !== '' ? '+' . $normWhatsapp : '');
        }

        if (isset($post['yourpwr_contact_methods_present'])) {
            $chosen = isset($post['yourpwr_contact_methods']) ? array_map('sanitize_key', (array) $post['yourpwr_contact_methods']) : [];
            $chosen = array_values(array_intersect($chosen, array_keys(YourPWR_Wellness_Advisor::CONTACT_METHODS)));
            update_user_meta($userId, 'yourpwr_contact_methods', empty($chosen) ? 'none' : implode(',', $chosen));
        }

        if (!YourPWR_Edition::acf_owns_social_fields()) {
            foreach (['fb_social' => 'Facebook link', 'ig_social' => 'Instagram link', 'li_social' => 'LinkedIn link'] as $key => $label) {
                if (!isset($post[$key])) {
                    continue;
                }

                $clean = $url($key, $label);

                if ($clean !== null) {
                    update_user_meta($userId, $key, $clean);
                }
            }
        }

        $name = $full !== '' ? $full : $user->display_name;

        if ($errors === []) {
            self::finish('success', 'Saved. ' . $name . '\'s details are up to date.', $back);
        }

        self::finish('warning', 'Saved, with ' . (count($errors) === 1 ? 'one problem' : count($errors) . ' problems') . ': ' . implode(' ', $errors), $back);
    }



    // Lite: gives an existing account the advisor role. It never creates or edits an account.
    public static function handle_invite(): void
    {
        if (!current_user_can('promote_users')) {
            wp_die('You do not have permission to change user roles.');
        }

        check_admin_referer(self::INVITE_ACTION);

        $post = YourPWR_Request::post();
        $userId = absint($post['user_id'] ?? 0);

        if ($userId <= 0 || !current_user_can('promote_user', $userId)) {
            wp_die('You do not have permission to do that.');
        }

        $user = get_userdata($userId);

        if (!$user instanceof WP_User) {
            self::finish('error', 'Please choose a person from the list.');
        }

        if (YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            self::finish('error', $user->display_name . ' is already ' . YourPWR_Advisor_Title::a() . '.');
        }

        $user->add_role(YourPWR_Activator::WELLNESS_ADVISOR_ROLE);

        if (trim((string) get_user_meta($userId, 'tm_name', true)) === '') {
            update_user_meta($userId, 'tm_name', $user->first_name !== '' ? $user->first_name : $user->display_name);
        }

        if (trim((string) get_user_meta($userId, 'full_name', true)) === '') {
            update_user_meta($userId, 'full_name', $user->display_name);
        }

        // A saved profile normally mints the prospect code; do it now so the advisor has a working link at once.
        if (!YourPWR_Edition::code_is_login() && !get_user_meta($userId, '_yourpwr_code', true)) {
            update_user_meta($userId, '_yourpwr_code', YourPWR_Wellness_Advisor::generate_unique_code());
        }

        self::finish('success', $user->display_name . ' is now ' . YourPWR_Advisor_Title::a() . '. Send them the Advisor Hub address so they can log in.');
    }

    /**
     * Gives the logged-in site owner the advisor role on top of the role they
     * already have, so a person working alone does not need a second account.
     * The Add an advisor form cannot do this: it refuses an email that already
     * has an account.
     */
    public static function handle_make_me(): void
    {
        if (!current_user_can('edit_users')) {
            wp_die('You do not have permission to do that.');
        }

        check_admin_referer(self::MAKE_ME_ACTION);

        $post = YourPWR_Request::post();
        $user = wp_get_current_user();

        if (!$user instanceof WP_User || $user->ID <= 0) {
            wp_die('You need to be logged in to do that.');
        }

        $userId = (int) $user->ID;

        if (!YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            $user->add_role(YourPWR_Activator::WELLNESS_ADVISOR_ROLE);
        }

        $first = trim((string) get_user_meta($userId, 'tm_name', true));

        if ($first === '') {
            update_user_meta($userId, 'tm_name', $user->first_name !== '' ? $user->first_name : $user->display_name);
        }

        if (trim((string) get_user_meta($userId, 'full_name', true)) === '') {
            update_user_meta($userId, 'full_name', $user->display_name);
        }

        // A saved profile normally mints the prospect code; do it now so the link works at once.
        if (!YourPWR_Edition::code_is_login() && !get_user_meta($userId, '_yourpwr_code', true)) {
            update_user_meta($userId, '_yourpwr_code', YourPWR_Wellness_Advisor::generate_unique_code());
        }

        $guided = ($post['guided'] ?? '') === '1';
        $to = $guided ? YourPWR_Setup_Guide::url(self::edit_url($userId), 'details') : self::page_url();

        self::finish('success', 'You are now ' . YourPWR_Advisor_Title::a() . ' on this site. Your own link and QR code are ready.' . ($guided ? ' Next, add the details people will see.' : ''), $to);
    }

    public static function handle_resend(): void
    {
        check_admin_referer(self::RESEND_ACTION);

        $userId = YourPWR_Request::get_int('user');

        if (!current_user_can('edit_user', $userId)) {
            wp_die('You do not have permission to do that.');
        }

        $user = get_userdata($userId);

        if (!$user instanceof WP_User || !YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            self::finish('error', ('That user isn\'t ' . YourPWR_Advisor_Title::a() . '.'));
        }

        if (self::send_invite($user)) {
            self::finish('success', 'A new welcome email has been sent to ' . $user->user_email . '.');
        }

        self::finish('warning', 'The email could not be sent. Please check this site can send email.');
    }

    // --------------------------------------------------------------- email

    public static function send_invite(WP_User $user): bool
    {
        $key = get_password_reset_key($user);

        if (is_wp_error($key)) {
            return false;
        }

        $setUrl = network_site_url('wp-login.php?action=rp&key=' . rawurlencode($key) . '&login=' . rawurlencode($user->user_login), 'login');
        $hubUrl = YourPWR_Advisor_Hub::page_url() ?? wp_login_url();
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $first = trim((string) get_user_meta($user->ID, 'tm_name', true)) ?: $user->display_name;
        $intro = trim((string) get_option(YourPWR_Advisor_Hub::OPTION_WELCOME_TEXT, ''));

        $button = static fn (string $href, string $label, bool $primary): string => '<a href="' . esc_url($href) . '" style="display:inline-block;padding:11px 20px;margin:2px 8px 6px 0;border:2px solid #2f7d52;border-radius:999px;font-weight:bold;font-size:15px;text-decoration:none;'
            . ($primary ? 'background:#2f7d52;color:#ffffff;' : 'color:#2f7d52;') . '">' . esc_html($label) . '</a>';

        $body = '<div style="font-family:-apple-system,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:#1f2933;max-width:560px;">'
            . '<p>Hi ' . esc_html($first) . ',</p>'
            . ('<p>You have been set up as ' . esc_html(YourPWR_Advisor_Title::a()) . ' on <strong>') . esc_html($site) . '</strong>. Your Advisor Hub is where you will find your prospects, your personal link and QR code, and your profile, all on one page.</p>'
            . ($intro !== '' ? '<p>' . nl2br(esc_html($intro)) . '</p>' : '')
            . '<p><strong>First, choose your password:</strong></p>'
            . '<p>' . $button($setUrl, 'Set my password', true) . '</p>'
            . '<p>Your username is <strong>' . esc_html($user->user_login) . '</strong>. After setting a password, you can log in any time here:</p>'
            . '<p>' . $button($hubUrl, 'Open my Advisor Hub', false) . '</p>'
            . '<p style="color:#52606d;font-size:13px;">The password link works for 24 hours. If it has expired, open the Advisor Hub and choose "Forgotten your password?", or ask for another invite.</p>'
            . '</div>';

        $filter = static fn (): string => 'text/html';
        add_filter('wp_mail_content_type', $filter);

        $sent = wp_mail($user->user_email, 'Your Advisor Hub on ' . $site, $body);

        remove_filter('wp_mail_content_type', $filter);

        if ($sent) {
            update_user_meta((int) $user->ID, self::META_INVITED_AT, time());
        }

        YourPWR_Logger::log('advisor.invite', ['user' => (int) $user->ID, 'result' => (bool) $sent]);

        return (bool) $sent;
    }

    // ------------------------------------------------------------- helpers


    /** Stores a one-time message and returns to the page. Never returns. */
    private static function finish(string $type, string $message, string $to = ''): void
    {
        set_transient('yourpwr_adv_notice_' . get_current_user_id(), ['type' => $type, 'message' => $message], 60);

        wp_safe_redirect($to !== '' ? $to : self::page_url());
        exit;
    }

    /** @return array{type: string, message: string}|null */
    private static function take_notice(): ?array
    {
        $key = 'yourpwr_adv_notice_' . get_current_user_id();
        $notice = get_transient($key);

        if (!is_array($notice) || !isset($notice['type'], $notice['message'])) {
            return null;
        }

        delete_transient($key);

        return ['type' => (string) $notice['type'], 'message' => (string) $notice['message']];
    }
}
