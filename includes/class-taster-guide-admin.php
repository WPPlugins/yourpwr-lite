<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * YourPWR > Guide sign-ups: everyone who asked for a taster's guide by email,
 * newest first, with a CSV download. Holds email addresses, so it is for
 * administrators only (manage_options), not advisors.
 *
 * Marketing is shown plainly: a person who did not tick the optional box may be
 * sent the guide but must not be sent anything else, and the list says so, so
 * an export cannot be mistaken for a mailing list.
 */
class YourPWR_Taster_Guide_Admin
{
    public const SLUG = 'yourpwr-guide-signups';
    private const CAPABILITY = 'manage_options';
    private const PER_PAGE = 50;
    private const EXPORT_ACTION = 'yourpwr_guide_export';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu'], 20);
        add_action('admin_init', [self::class, 'maybe_export']);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'Guide sign-ups',
            'Guide sign-ups',
            self::CAPABILITY,
            self::SLUG,
            [self::class, 'render']
        );
    }

    /** @param array<string, mixed> $row */
    private static function advisor_name(array $row): string
    {
        if (empty($row['consultant_id'])) {
            return '';
        }

        $advisor = YourPWR_Wellness_Advisor::find_by_id((int) $row['consultant_id']);

        return is_array($advisor) ? (string) ($advisor['name'] ?? '') : '';
    }

    /** A spreadsheet treats a cell starting with = + - or @ as a formula. */
    private static function csv_safe(string $value): string
    {
        return $value !== '' && strpos('=+-@', $value[0]) !== false ? "'" . $value : $value;
    }

    public static function maybe_export(): void
    {
        if (YourPWR_Request::get_text('page') !== self::SLUG || YourPWR_Request::get_text('action') !== self::EXPORT_ACTION) {
            return;
        }

        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to do that.');
        }

        if (!wp_verify_nonce(YourPWR_Request::get_text('_wpnonce'), self::EXPORT_ACTION)) {
            wp_die('That link has expired. Please go back and try again.');
        }

        $marketingOnly = YourPWR_Request::get_text('marketing') !== '';
        $rows = YourPWR_Taster_Lead_Repository::list(1, 100000, null, $marketingOnly)['rows'];

        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="guide-signups-' . gmdate('Y-m-d') . '.csv"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Requested (UTC)', 'Guide', 'Name', 'Email', 'Result', 'Advisor', 'OK to email about other things', 'Guide emailed', 'Guide opened']);

        foreach ($rows as $row) {
            fputcsv($out, [
                (string) $row['created_at'],
                self::csv_safe((string) $row['quiz_id']),
                self::csv_safe((string) ($row['person_name'] ?? '')),
                self::csv_safe((string) $row['person_email']),
                self::csv_safe((string) ($row['band_key'] ?? '')),
                self::csv_safe(self::advisor_name($row)),
                !empty($row['marketing_optin']) ? 'Yes' : 'No',
                (string) ($row['guide_sent_at'] ?? ''),
                (string) ($row['last_opened_at'] ?? ''),
            ]);
        }

        exit; // php://output closes with the request.
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $page = max(1, YourPWR_Request::get_int('paged'));
        $marketingOnly = YourPWR_Request::get_text('marketing') !== '';
        $data = YourPWR_Taster_Lead_Repository::list($page, self::PER_PAGE, null, $marketingOnly);
        $pages = max(1, (int) ceil($data['total'] / self::PER_PAGE));
        $base = admin_url('admin.php?page=' . self::SLUG);
        $export = wp_nonce_url(add_query_arg(['action' => self::EXPORT_ACTION, 'marketing' => $marketingOnly ? 1 : 0], $base), self::EXPORT_ACTION);
        $kit = YourPWR_Admin_Kit::class;

        $kit::open_page(
            'Guide sign-ups',
            'People who asked for a taster\'s guide by email, newest first.',
            'book',
            [['label' => 'Home', 'url' => $kit::home_url()]],
            [$kit::chip((int) $data['total'] . ' in this list', 'soft')]
        );

        $kit::banner('<p>People who asked for a taster\'s guide by email. A guide request is permission to send that guide only. Contact someone about anything else only if the last column says <strong>Yes</strong>.</p>', true, 'mail'); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text.

        $kit::card_open('Sign-ups', 'users', $marketingOnly ? 'Showing only people who said yes to emails.' : 'Showing everyone who asked for a guide.');
        ?>
        <p class="ypwr-toolbar">
            <?php YourPWR_Output::html($kit::button($marketingOnly ? 'Show everyone' : 'Show only those who said yes to emails', $marketingOnly ? $base : add_query_arg('marketing', 1, $base), true)); ?>
            <?php YourPWR_Output::html($kit::button('Download CSV', $export)); ?>
            <span class="ypwr-toolbar-count"><?php echo (int) $data['total']; ?> in this list</span>
        </p>
        <div class="ypwr-table-wrap">
            <table class="widefat striped">
                <thead><tr>
                    <th>Requested</th><th>Guide</th><th>Name</th><th>Email</th><th>Result</th><th>Advisor</th><th>OK to email about other things</th><th>Opened</th>
                </tr></thead>
                <tbody>
                <?php if ($data['rows'] === []): ?>
                    <tr><td colspan="8">Nobody has asked for a guide yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($data['rows'] as $row): ?>
                    <tr>
                        <td><?php echo esc_html((string) $row['created_at']); ?></td>
                        <td><?php echo esc_html((string) $row['quiz_id']); ?></td>
                        <td><?php echo esc_html((string) ($row['person_name'] ?? '')); ?></td>
                        <td><?php echo esc_html((string) $row['person_email']); ?></td>
                        <td><?php echo esc_html((string) ($row['band_key'] ?? '')); ?></td>
                        <td><?php echo esc_html(self::advisor_name($row)); ?></td>
                        <td><?php echo !empty($row['marketing_optin']) ? '<strong>Yes</strong>' : 'No'; ?></td>
                        <td><?php echo !empty($row['last_opened_at']) ? esc_html((string) $row['last_opened_at']) : '&mdash;'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <p class="ypwr-pager">
                <?php for ($i = 1; $i <= $pages; $i++): ?>
                    <?php YourPWR_Output::html($kit::button((string) $i, add_query_arg(['paged' => $i, 'marketing' => $marketingOnly ? 1 : 0], $base), $i !== $page)); ?>
                <?php endfor; ?>
            </p>
        <?php endif; ?>
        <?php
        $kit::card_close();
        $kit::close_page();
    }
}
