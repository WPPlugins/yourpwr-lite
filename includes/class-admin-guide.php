<?php

declare(strict_types=1);


if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Marketing page under YourPWR (Simon, 4 Oct 2026): ready-to-use wording
 * and proof points for telling people about the assessment and the PWR Score,
 * with the numbers computed from the plugin's own knowledgebase (ScopeStats)
 * so they never go stale. Only registered where there is a Lite/Pro split to
 * describe. Read-only: nothing here saves anything.
 *
 * The Getting Started page that used to sit beside it is now the checklist on
 * Home (YourPWR_Wellness_Advisor::render_home_page()); its old address is sent
 * to Home by YourPWR_Admin_Kit.
 */
class YourPWR_Admin_Guide
{
    private const CAPABILITY = 'edit_users';
    /** Kept so older code that names it still works; the address redirects to Home. */
    public const GETTING_STARTED_SLUG = 'yourpwr-getting-started';
    public const MARKETING_SLUG = 'yourpwr-marketing';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu'], 6);
    }

    public static function add_menu(): void
    {
    }

    // ------------------------------------------------------------------
    // Marketing
    // ------------------------------------------------------------------


}
