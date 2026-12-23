<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Small YourPWR boxes on the main WordPress Dashboard, so a site owner sees
 * how things are going without opening the plugin. Four of them, each one
 * hideable with WordPress's own Screen Options (WordPress adds that for any
 * Dashboard widget):
 *
 *   1. YourPWR at a glance      quizzes started and completed, the completion
 *                               rate, reports viewed, and a small daily graph
 *   2. Latest prospects         the last five people to finish (Pro)
 *   3. Set-up progress          a short checklist that removes itself when done
 *   4. Your plan                Lite, trial or paid plan, advisors used, dates
 *
 * Who sees what: an administrator sees all of it for the whole site; an
 * advisor (someone with the Wellness Advisor role who can open the Dashboard
 * at all) sees only their own figures and prospects; anyone else sees none of
 * the YourPWR boxes.
 *
 * The figures come from the same event and report tables, and the same
 * "last 30 days" window, as the Statistics screen, so the numbers agree. They
 * are cached for ten minutes (the prospects list for two) so the Dashboard is
 * no slower than before. The graph is plain inline SVG with a text version
 * underneath, with no chart library and no outside requests. Styles are
 * printed with the first widget only, so no other admin screen carries them.
 *
 * Lite shows the figure it has (reports made) and a clear Pro note in place of
 * the Pro-only ones, matching the Statistics screen, which is a Pro feature.
 */
class YourPWR_Dashboard_Widgets
{
    public const ID_GLANCE = 'yourpwr_dw_glance';
    public const ID_PROSPECTS = 'yourpwr_dw_prospects';
    public const ID_SETUP = 'yourpwr_dw_setup';
    public const ID_PLAN = 'yourpwr_dw_plan';

    /** Set once the set-up checklist has been completed, so it stops checking. */
    public const OPTION_SETUP_DONE = 'yourpwr_dw_setup_done';

    private const DAYS = 30;
    private const CACHE_SECONDS = 600;
    private const PROSPECTS_CACHE_SECONDS = 120;
    private const PROSPECT_COUNT = 5;

    public static function register(): void
    {
        add_action('wp_dashboard_setup', [self::class, 'setup']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_css']);
    }

    /** The boxes' small stylesheet, on the dashboard screen only. */
    public static function enqueue_css(string $hook = ''): void
    {
        if ($hook !== 'index.php' || self::scope() === null) {
            return;
        }

        wp_enqueue_style('yourpwr-dashboard-widgets', YOURPWR_PLUGIN_URL . 'assets/admin/dashboard-widgets.css', [], YOURPWR_PLUGIN_VERSION);
    }

    // ------------------------------------------------------------- set-up

    public static function setup(): void
    {
        $scope = self::scope();

        if ($scope === null) {
            return;
        }

                wp_add_dashboard_widget(self::ID_GLANCE, 'YourPWR at a glance', [self::class, 'render_glance']);

        // Owner-only boxes.
        if ($scope['site']) {
            if (!self::setup_is_done()) {
                wp_add_dashboard_widget(self::ID_SETUP, 'YourPWR set-up progress', [self::class, 'render_setup']);
            }

        }
    }

    /**
     * Who is looking: 'site' means the whole site (administrators), otherwise
     * one advisor's own figures. Null means no YourPWR boxes for this person.
     *
     * @return array{site: bool, advisor: ?int}|null
     */
    public static function scope(): ?array
    {
        if (!is_user_logged_in()) {
            return null;
        }

        if (current_user_can('manage_options')) {
            return ['site' => true, 'advisor' => null];
        }

        $user = wp_get_current_user();

        if (YourPWR_Wellness_Advisor::is_wellness_advisor($user) && YourPWR_Wellness_Advisor::is_active_advisor((int) $user->ID)) {
            return ['site' => false, 'advisor' => (int) $user->ID];
        }

        return null;
    }

    private static function scope_key(array $scope): string
    {
        return $scope['site'] ? 'site' : 'a' . (int) $scope['advisor'];
    }

    // -------------------------------------------------------------- data

    /** Start of the window, the same way the Statistics screen works it out. */
    private static function since(): string
    {
        return gmdate('Y-m-d H:i:s', strtotime('-' . self::DAYS . ' days'));
    }

    /**
     * The figures for the "at a glance" box.
     *
     * @return array{started: int, completed: int, viewed: int, rate: ?int, reports: int, days: list<array{day: string, started: int, completed: int}>}
     */
    public static function glance_data(?int $advisorId): array
    {
                $key = 'yourpwr_dw_glance_' . ($advisorId === null ? 'site' : 'a' . $advisorId) . '_l';
        $cached = get_transient($key);

        if (is_array($cached)) {
            return $cached;
        }

        $since = self::since();
        $started = 0;
        $completed = 0;
        $viewed = 0;
        $days = [];

        $data = [
            'started'   => $started,
            'completed' => $completed,
            'viewed'    => $viewed,
            'rate'      => $started > 0 ? (int) round(($completed / $started) * 100) : null,
            'reports'   => YourPWR_Report_Repository::count_since($since, $advisorId),
            'days'      => array_values($days),
        ];

        set_transient($key, $data, self::CACHE_SECONDS);

        return $data;
    }


    /**
     * The set-up steps, each with whether it is done.
     *
     * @return list<array{label: string, done: bool, url: string}>
     */
    public static function setup_steps(): array
    {
        $hasAdvisor = YourPWR_Wellness_Advisor::advisor_ids() !== [];

        return [
            [
                'label' => 'Add your business name and the addresses of your privacy policy and terms',
                'done'  => YourPWR_Consent::setup_missing() === [],
                'url'   => admin_url('admin.php?page=' . YourPWR_Privacy_Settings::PAGE_SLUG),
            ],
            [
                'label' => ('Add your first ' . YourPWR_Advisor_Title::get()),
                'done'  => $hasAdvisor,
                'url'   => admin_url('admin.php?page=' . YourPWR_Advisor_Admin::SLUG),
            ],
            [
                'label' => 'Take the quiz yourself to see what your clients see',
                'done'  => YourPWR_Report_Repository::any_exist(),
                'url'   => home_url('/yourpwr/quiz/'),
            ],
        ];
    }

    private static function setup_is_done(): bool
    {
        if (get_option(self::OPTION_SETUP_DONE) === '1') {
            return true;
        }

        foreach (self::setup_steps() as $step) {
            if (!$step['done']) {
                return false;
            }
        }

        update_option(self::OPTION_SETUP_DONE, '1', false);

        return true;
    }

    // ------------------------------------------------------------ widgets

    public static function render_glance(): void
    {
        $scope = self::scope();

        if ($scope === null) {
            return;
        }

        $data = self::glance_data($scope['advisor']);
        $link = $scope['site'] ? admin_url('admin.php?page=yourpwr-reports') : YourPWR_Advisor_Hub::url();

        echo '<div class="pwr-dw">';
        echo '<div class="pwr-dw-tiles">';
        YourPWR_Output::html(self::tile((string) number_format_i18n($data['reports']), 'Reports made, last ' . self::DAYS . ' days'));
        echo '</div>';
        echo '<p class="pwr-dw-more"><span>Last ' . (int) self::DAYS . ' days</span><a href="' . esc_url($link) . '">' . ($scope['site'] ? 'View all reports' : 'Open your hub') . '</a></p>';
        echo '</div>';
    }


    public static function render_setup(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $steps = self::setup_steps();
        $done = count(array_filter($steps, static fn (array $s): bool => $s['done']));
        $total = count($steps);
        $percent = $total > 0 ? (int) round(($done / $total) * 100) : 0;

        echo '<div class="pwr-dw">';
        echo '<p class="pwr-dw-progress-text">' . (int) $done . ' of ' . (int) $total . ' done</p>';
        echo '<div class="pwr-dw-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $percent . '" aria-label="Set-up progress"><span style="width:' . (int) $percent . '%"></span></div>';
        echo '<ul class="pwr-dw-steps">';

        foreach ($steps as $step) {
            echo '<li class="' . ($step['done'] ? 'is-done' : 'is-todo') . '">'
                . '<span class="pwr-dw-tick" aria-hidden="true">' . ($step['done'] ? '&#10003;' : '') . '</span>'
                . '<span>' . ($step['done'] ? esc_html($step['label']) : '<a href="' . esc_url($step['url']) . '">' . esc_html($step['label']) . '</a>') . '</span>'
                . ($step['done'] ? '<span class="screen-reader-text"> (done)</span>' : '')
                . '</li>';
        }

        echo '</ul>';
        echo '<p class="pwr-dw-more"><span>This box goes away when every step is done.</span></p>';
        echo '</div>';
    }


    // ---------------------------------------------------------- building

    private static function tile(string $value, string $label): string
    {
        return '<div class="pwr-dw-tile"><span class="pwr-dw-num">' . esc_html($value) . '</span><span class="pwr-dw-label">' . esc_html($label) . '</span></div>';
    }


}
