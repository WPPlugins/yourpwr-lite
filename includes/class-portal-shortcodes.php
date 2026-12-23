<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads only read-only navigation values (the report filter); nothing is changed here.

/**
 * Three front-end shortcodes so a Wellness Advisor's own prospect link, QR
 * code, and list of completed reports can be dropped into any ordinary
 * WordPress page or post — not just the fixed /yourpwr/portal/ page a logged-in
 * advisor is redirected to (see YourPWR_Portal_Controller, which owns that full
 * page and shares its rendering methods with these shortcodes, so both
 * surfaces always look and behave the same way).
 *
 * [yourpwr_prospect_url]      the copyable prospect link + their raw code
 * [yourpwr_prospect_qr]       just the QR code image (size="150" attribute)
 * [yourpwr_prospect_reports]  their own prospects' reports table + paging
 *
 * All three resolve "whose data" the exact same way the full portal page
 * does — via YourPWR_Portal_Controller::resolve_current_consultant(), strictly
 * from the logged-in WP session, never from a shortcode attribute or
 * request value — so embedding one of these on a public page can never
 * show one advisor another advisor's link, code, or prospects. A visitor
 * who isn't logged in (or isn't linked to a Wellness Advisor profile) sees
 * a short, non-revealing message instead of the shortcode's real content.
 */
class YourPWR_Portal_Shortcodes
{
    private static bool $stylesPrinted = false;

    public static function register(): void
    {
        add_shortcode('yourpwr_prospect_url', [self::class, 'render_url']);
        add_shortcode('yourpwr_prospect_qr', [self::class, 'render_qr']);
        add_shortcode('yourpwr_prospect_reports', [self::class, 'render_reports']);
    }

    public static function render_url($atts): string
    {
        $atts = shortcode_atts(['show_code' => 'yes'], (array) $atts, 'yourpwr_prospect_url');
        $showCode = !in_array(strtolower((string) $atts['show_code']), ['no', '0', 'false'], true);

        return self::with_consultant(function (array $consultant) use ($showCode): string {
            return YourPWR_Portal_Controller::render_link_card($consultant, true, false, $showCode);
        });
    }

    public static function render_qr($atts): string
    {
        $atts = shortcode_atts(['size' => '150'], (array) $atts, 'yourpwr_prospect_qr');
        $size = max(50, min(600, (int) $atts['size']));

        return self::with_consultant(function (array $consultant) use ($size): string {
            $code = YourPWR_Portal_Controller::prospect_code($consultant);
            $quizUrl = YourPWR_Portal_Controller::prospect_url($code);

            return '
                <div class="pwb-portal-card">
                    <img class="pwb-portal-qr" src="' . esc_attr(YourPWR_Qr_Code::dataUri($quizUrl, 5, 3)) . '" width="' . $size . '" height="' . $size . '" alt="QR code linking to your prospect quiz">
                </div>';
        });
    }

    public static function render_reports($atts): string
    {
        $atts = shortcode_atts(['per_page' => (string) YourPWR_Portal_Controller::PER_PAGE], (array) $atts, 'yourpwr_prospect_reports');
        $perPage = max(1, (int) $atts['per_page']);

        return self::with_consultant(function (array $consultant) use ($perPage): string {
            $paged = max(1, YourPWR_Request::get_int('paged'));

            return YourPWR_Portal_Controller::render_reports_card($consultant, $paged, $perPage);
        });
    }

    /**
     * Shared "resolve the current advisor, print the shared CSS once,
     * hand off to the actual renderer" plumbing for all three shortcodes —
     * keeps the not-logged-in / not-linked messaging identical across all
     * three rather than three separately-maintained copies of it.
     */
    private static function with_consultant(callable $render): string
    {
        $resolved = YourPWR_Portal_Controller::resolve_current_consultant();

        if ($resolved['status'] === 'not_logged_in') {
            return self::styles_once() . '<p class="pwb-portal-notice">'
                . '<a href="' . esc_url(wp_login_url(self::current_url())) . '">Log in</a> to see this.'
                . '</p>';
        }

        if ($resolved['status'] === 'not_linked') {
            return self::styles_once() . ('<p class="pwb-portal-notice">Your account isn\'t linked to ' . esc_html(YourPWR_Advisor_Title::a()) . ' profile yet.</p>');
        }

        return self::styles_once() . $render($resolved['consultant']);
    }

    /**
     * The portal card/table/button CSS printed once, inline, the first
     * time any of these shortcodes runs during a page render — an
     * arbitrary theme page has no reason to already carry these rules the
     * way the portal page's own self-contained shell does (see
     * YourPWR_Portal_Controller::render_shell()), and printing it once here
     * rather than per-shortcode avoids three duplicate style blocks when
     * a page uses more than one of them together.
     */
    private static function styles_once(): string
    {
        if (self::$stylesPrinted) {
            return '';
        }

        self::$stylesPrinted = true;

        return YourPWR_Assets::css_file('portal');
    }

    /**
     * Where a not-logged-in visitor gets sent back to after logging in —
     * the page the shortcode is actually embedded on, not a hardcoded
     * portal URL, so this reads right wherever an advisor drops it.
     */
    private static function current_url(): string
    {
        // The standard WP idiom for "the URL of the page currently being
        // rendered" — same mechanism render_reports_card()'s own
        // pagination links rely on (add_query_arg() with no base argument
        // falls back to $_SERVER['REQUEST_URI']), so a not-logged-in
        // visitor gets sent back to wherever this shortcode was actually
        // embedded, not a hardcoded portal URL.
        return add_query_arg(null, null);
    }
}
