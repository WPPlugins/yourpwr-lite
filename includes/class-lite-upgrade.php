<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one gentle mention of YourPWR Pro inside YourPWR Lite.
 *
 * Two places, both small, neither blocks anything:
 * 1. an "Upgrade to Pro" link on this plugin's row in the Plugins list;
 * 2. a single line at the top of YourPWR's own admin screens, which the person can
 *    dismiss for good. Nothing is shown on any other admin screen, and nothing is
 *    ever shown to the people the plugin is used with (clients and visitors).
 *
 * It makes no request of any kind: the links only open when someone clicks them.
 */
class YourPWR_Lite_Upgrade
{
    public const URL = 'https://yourpwr.co.uk/pricing/';
    public const META_DISMISSED = 'yourpwr_lite_upgrade_dismissed';
    private const ACTION = 'yourpwr_lite_dismiss_upgrade';

    public static function register(): void
    {
        add_filter('plugin_action_links_' . plugin_basename(YOURPWR_PLUGIN_FILE), [self::class, 'row_link']);
        add_action('admin_notices', [self::class, 'notice']);
        add_action('admin_post_' . self::ACTION, [self::class, 'dismiss']);
    }

    /**
     * @param array<int|string, string> $links
     * @return array<int|string, string>
     */
    public static function row_link($links): array
    {
        $links = is_array($links) ? $links : [];
        $links['yourpwr_upgrade'] = '<a href="' . esc_url(self::URL) . '" target="_blank" rel="noopener" style="font-weight:600">'
            . esc_html__('Upgrade to Pro', 'yourpwr-lite') . '</a>';

        return $links;
    }

    /** Only on YourPWR's own screens, only for site administrators, and not again once dismissed. */
    public static function notice(): void
    {
        if (!current_user_can('manage_options') || get_user_meta(get_current_user_id(), self::META_DISMISSED, true) === '1') {
            return;
        }

        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads only which admin page is open.

        if ($page === '' || strpos($page, 'yourpwr') !== 0) {
            return;
        }

        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION), self::ACTION);

        echo '<div class="notice notice-info" style="padding:8px 12px"><p style="margin:0">'
            . esc_html__('YourPWR Pro adds the Full Details report, branded PDF reports and follow-up tools for your contacts.', 'yourpwr-lite')
            . ' <a href="' . esc_url(self::URL) . '" target="_blank" rel="noopener">' . esc_html__('See what Pro adds', 'yourpwr-lite') . '</a>'
            . ' &middot; <a href="' . esc_url($dismiss) . '">' . esc_html__('Dismiss', 'yourpwr-lite') . '</a>'
            . '</p></div>';
    }

    public static function dismiss(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do that.', 'yourpwr-lite'), '', ['response' => 403]);
        }

        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), self::ACTION)) {
            wp_die(esc_html__('That link has expired.', 'yourpwr-lite'), '', ['response' => 403]);
        }

        update_user_meta(get_current_user_id(), self::META_DISMISSED, '1');

        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url());
        exit;
    }
}
