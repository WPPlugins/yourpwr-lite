<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- this class prints whole pages and page sections that it builds itself, with every piece of text escaped (esc_html, esc_attr, esc_url) at the point it is added; the pieces are joined and printed once.

/**
 * "Delete my details": lets a person remove what this site holds about them,
 * themselves, without writing to anyone.
 *
 * Two links, each carrying the secret that already identifies the thing:
 *
 *   /yourpwr/delete/report/{guid}/   a finished report (its 32-character address)
 *   /yourpwr/delete/saved/{token}/   an unfinished, saved quiz (its 64-character
 *                                resume link, from the quiz page, the resume
 *                                email or the reminder email)
 *
 * Opening a link only shows what will be deleted and asks. Nothing happens
 * until the button is pressed (a POST), so a mail scanner or a link preview
 * that fetches the page cannot delete anything.
 *
 * Deleting a report removes the report, its prospect record, progress
 * snapshot and consent record (YourPWR_Retention::delete_report, the same code the
 * daily clean-up and the wp-admin Delete button use), plus anything saved
 * under the same email address and that person's weekly-email sign-up for the
 * same advisor. Deleting a saved quiz removes the draft, its consent record
 * and its reminder. What cannot be reached from here is said plainly on the
 * page: copies the advisor has already made themselves.
 *
 * Switched on or off in Privacy settings (default on). When off, the links are
 * not shown and the pages say so.
 */
final class YourPWR_Data_Deletion
{
    public const OPTION_ENABLED = 'yourpwr_self_delete_enabled';
    private const NONCE_FIELD = 'yourpwr_delete_nonce';
    private const NONCE_ACTION = 'yourpwr_delete_data';

    public const KIND_REPORT = 'report';
    public const KIND_SAVED = 'saved';

    public static function enabled(): bool
    {
        return get_option(self::OPTION_ENABLED, '1') === '1';
    }

    public static function report_url(string $guid): string
    {
        return home_url('/yourpwr/delete/report/' . $guid . '/');
    }

    public static function saved_url(string $token): string
    {
        return home_url('/yourpwr/delete/saved/' . $token . '/');
    }

    /** The delete link for a resume link (or ''), so emails need no extra plumbing. */
    public static function saved_url_from_resume_link(string $link): string
    {
        if (!self::enabled() || preg_match('#/(?:yourpwr|pwb)/resume/([a-f0-9]{64})/#', $link, $m) !== 1) {
            return '';
        }

        return self::saved_url($m[1]);
    }

    /** The delete link for a report address (or ''). */
    public static function report_url_from_report_link(string $link): string
    {
        if (!self::enabled() || preg_match('#/(?:yourpwr|pwb)/r/([a-f0-9]{32})/#', $link, $m) !== 1) {
            return '';
        }

        return self::report_url($m[1]);
    }

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    /** Serves the confirm / done / not-found page for a delete link. Prints and returns. */
    public static function handle(string $kind, string $token): void
    {
        if (!headers_sent()) {
            nocache_headers();
            header('X-Robots-Tag: noindex, nofollow');
            header('Referrer-Policy: no-referrer');
        }

        $site = (string) get_bloginfo('name');

        if (!self::enabled()) {
            self::page(
                'Deleting your details here is not switched on',
                '<p>This website has not turned on self-service deleting. If you would like your details deleted, please contact ' . esc_html($site) . ' and ask them to delete them for you.</p>'
            );

            return;
        }

        $report = $kind === self::KIND_REPORT && preg_match('/^[a-f0-9]{32}$/', $token) === 1;
        $saved = $kind === self::KIND_SAVED && preg_match('/^[a-f0-9]{64}$/', $token) === 1;

        if (!$report && !$saved) {
            self::not_found();

            return;
        }

        $contact = null;
        $draft = null;

        if ($report) {
            $contact = YourPWR_Report_Repository::contact_for($token);
        } else {
            $draft = YourPWR_Draft_Service::enabled() ? YourPWR_Draft_Repository::find_by_token($token) : null;
        }

        if ($contact === null && $draft === null) {
            self::not_found();

            return;
        }

        $posted = false;

        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            if (!isset($_POST[self::NONCE_FIELD])
                || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
            ) {
                self::page(
                    'This page has timed out',
                    '<p>For your safety this page only works for a short time. Nothing has been deleted. Please open the link in your email again, and press the button.</p>'
                );

                return;
            }

            $posted = !empty($_POST['yourpwr_delete']);
        }

        if ($posted) {
            $done = $report ? self::delete_report($token) : self::delete_saved($token);
            self::forget_this_browser();

            if ($done) {
                self::done_page($report, $site);
            } else {
                self::not_found();
            }

            return;
        }

        if ($report) {
            self::confirm_report($token, $contact, $site);
        } else {
            self::confirm_saved($token, $site);
        }
    }

    /** @param array{email: string, consultantId: ?int} $contact */
    private static function confirm_report(string $guid, array $contact, string $site): void
    {
        $advisorName = '';

        if ($contact['consultantId'] !== null) {
            $advisor = YourPWR_Wellness_Advisor::find_by_id($contact['consultantId']);
            $advisorName = $advisor !== null ? trim((string) ($advisor['name'] ?? '')) : '';
        }

        $body = '<p>This permanently deletes what ' . esc_html($site) . ' holds about your report:</p>'
            . '<ul>'
            . '<li>your report, and the answers it was made from</li>'
            . '<li>your name, email address and phone number, if you gave them</li>'
                        . '<li>any saved quiz linked to your address</li>'
            . '<li>the record of what you agreed to</li>'
            . '</ul>'
            . '<p>Anyone with the link to your report will no longer be able to open it. This cannot be undone.</p>';

        if ($advisorName !== '') {
            $body .= '<p>' . esc_html($advisorName) . ' will no longer see your report or details here. If they have kept a copy somewhere else, such as an email or their own notes, please ask them directly to delete it.</p>';
        }

        self::page(
            'Delete your report and details?',
            $body . self::form('Yes, delete everything', home_url('/yourpwr/r/' . $guid . '/'), 'No, keep my report')
        );
    }

    private static function confirm_saved(string $token, string $site): void
    {
        $body = '<p>This permanently deletes the answers ' . esc_html($site) . ' has saved so you could carry on later, along with the reminder email if you asked for one and the record of what you agreed to.</p>'
            . '<p>The link you were sent will stop working. You can start the assessment again at any time. This cannot be undone.</p>';

        self::page(
            'Delete your saved answers?',
            $body . self::form('Yes, delete my saved answers', YourPWR_Draft_Service::resume_url($token), 'No, keep them and carry on')
        );
    }

    private static function done_page(bool $report, string $site): void
    {
        $text = $report
            ? 'Your report and details have been deleted from ' . esc_html($site) . ', and the link to your report no longer works.'
            : 'Your saved answers have been deleted from ' . esc_html($site) . ', and the link you were sent no longer works.';

        self::page(
            'Deleted',
            '<p>' . $text . '</p>'
            . '<p>Only anonymous counts are kept, such as how many assessments were started, and they contain nothing about you. Copies in the website\'s routine backups are replaced over time.</p>'
            . '<p><a href="' . esc_url(home_url('/yourpwr/quiz/?yourpwr_step=WELCOME')) . '">Start the assessment again</a></p>'
        );
    }

    private static function not_found(): void
    {
        self::page(
            'Nothing to delete',
            '<p>This link does not match anything held now. It may already have been deleted, or the saved answers may have expired and been deleted automatically.</p>'
        );
    }

    private static function form(string $button, string $keepUrl, string $keepLabel): string
    {
        return '<form method="post" style="margin:24px 0 0;">'
            . '<input type="hidden" name="yourpwr_delete" value="1">'
            . YourPWR_Guest_Nonce::field(self::NONCE_FIELD, self::NONCE_ACTION)
            . '<button type="submit" style="font:inherit;font-weight:bold;padding:12px 22px;border:0;border-radius:999px;background:#b32d2e;color:#ffffff;cursor:pointer;">' . esc_html($button) . '</button>'
            . '</form>'
            . '<p style="margin-top:16px;"><a href="' . esc_url($keepUrl) . '">' . esc_html($keepLabel) . '</a></p>';
    }

    private static function page(string $heading, string $bodyHtml): void
    {
        YourPWR_Output::document(
            $heading,
            'notice',
            '<h1>' . esc_html($heading) . '</h1>' . $bodyHtml,
            true
        );
    }

    // ------------------------------------------------------------------
    // The deleting
    // ------------------------------------------------------------------

    /**
     * Deletes a report and everything held under the same person. True when
     * there was a report to delete.
     */
    public static function delete_report(string $guid): bool
    {
        $contact = YourPWR_Report_Repository::contact_for($guid);

        if ($contact === null) {
            return false;
        }

        $deleted = YourPWR_Retention::delete_report($guid);

        if ($contact['email'] !== '') {
            YourPWR_Draft_Repository::delete_for_email($contact['email']);
        }

        YourPWR_Event_Repository::log('data_deleted', $contact['consultantId'], ['kind' => self::KIND_REPORT]);

        return $deleted;
    }

    /** Deletes a saved quiz (found by its resume or reminder-email link). True when one was found. */
    public static function delete_saved(string $token): bool
    {
        $draft = YourPWR_Draft_Repository::find_by_token($token);

        if ($draft === null) {
            return false;
        }

        $current = YourPWR_Draft_Service::current();
        $thisBrowser = $current !== null && $current['id'] === $draft['id'];

        YourPWR_Draft_Repository::delete($draft['id']);
        YourPWR_Event_Repository::log('data_deleted', YourPWR_Draft_Service::consultant_id($draft['context']), ['kind' => self::KIND_SAVED]);

        if ($thisBrowser) {
            YourPWR_Draft_Service::forget_cookie();
        }

        return true;
    }

    /** The answers held in this browser's session go too, so nothing is left on a shared computer. */
    private static function forget_this_browser(): void
    {
        if (!YourPWR_Session::has_cookie()) {
            return;
        }

        foreach (['answers', 'current_step', 'yourpwr_pending_prefill_answers', 'yourpwr_compare_code', 'yourpwr_panel_token', 'yourpwr_flash'] as $key) {
            YourPWR_Session::forget($key);
        }

        YourPWR_Consent::forget();
    }
}
