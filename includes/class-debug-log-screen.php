<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The wp-admin screen for YourPWR_Logger — shows the trace log's most recent
 * lines and offers a one-click Clear, right next to YourPWR
 * Settings where the logging toggle itself lives (see class-settings.php).
 * Kept as its own screen rather than folded into Settings so viewing/
 * clearing the log doesn't require re-submitting (and re-validating) the
 * whole settings form.
 */
class YourPWR_Debug_Log_Screen
{
    private const CAPABILITY = 'manage_options';
    private const NONCE_ACTION = 'yourpwr_debug_log_clear';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'YourPWR Debug Log',
            'Debug Log',
            self::CAPABILITY,
            'yourpwr-debug-log',
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $cleared = false;

        if (
            isset($_POST['yourpwr_debug_log_nonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['yourpwr_debug_log_nonce'])), self::NONCE_ACTION)
            && isset($_POST['yourpwr_clear_log'])
        ) {
            YourPWR_Logger::clear();
            $cleared = true;
        }

        $enabled = YourPWR_Logger::enabled();
        $lines = YourPWR_Logger::tail(500);
        $sizeKb = round(YourPWR_Logger::sizeBytes() / 1024, 1);
        $settingsUrl = admin_url('admin.php?page=yourpwr-settings');
        $kit = YourPWR_Admin_Kit::class;

        $kit::open_page(
            'Debug Log',
            'A developer tool: the plugin\'s recent trace messages, for finding out why something is not working.',
            'bug',
            [
                ['label' => 'Home', 'url' => $kit::home_url()],
                ['label' => 'Settings', 'url' => $settingsUrl],
            ],
            [$enabled ? $kit::chip('Logging on', 'on') : $kit::chip('Logging off', 'off')]
        );

        if ($cleared) {
            $kit::banner('<p>Log cleared.</p>', false, 'check'); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text.
        }
        ?>
            <?php if (!$enabled): ?>
                <?php $kit::banner('<p>Debug logging is currently <strong>off</strong>, so nothing new is being recorded here. Turn it on from <a href="' . esc_url($settingsUrl) . '">YourPWR &rsaquo; Settings</a> before reproducing whatever you\'re investigating.</p>', true); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text; the URL is escaped. ?>
            <?php else: ?>
                <?php $kit::banner('<p>Debug logging is currently <strong>on</strong>. Turn it off again from <a href="' . esc_url($settingsUrl) . '">Settings</a> once you\'re done &mdash; this isn\'t meant to run indefinitely.</p>'); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text; the URL is escaped. ?>
            <?php endif; ?>

            <?php $kit::card_open('Recent log lines', 'doc', 'The newest lines are at the bottom.'); ?>
            <p class="description">
                Showing the most recent <?php echo count($lines); ?> line<?php echo count($lines) === 1 ? '' : 's'; ?>
                <?php if ($sizeKb > 0): ?>(<?php echo esc_html((string) $sizeKb); ?> KB kept)<?php endif; ?>.
            </p>

            <?php if (empty($lines)): ?>
                <p><em>No log entries yet.</em></p>
            <?php else: ?>
                <label class="screen-reader-text" for="ypwr-debug-log-text">Debug log</label>
                <textarea readonly rows="30" id="ypwr-debug-log-text" class="ypwr-logbox"><?php echo esc_textarea(implode("\n", $lines)); ?></textarea>
            <?php endif; ?>

            <form method="post" class="ypwr-form ypwr-actions" onsubmit="return confirm('Clear the debug log? This cannot be undone.');">
                <?php wp_nonce_field(self::NONCE_ACTION, 'yourpwr_debug_log_nonce'); ?>
                <button type="submit" name="yourpwr_clear_log" value="1" class="ypwr-btn is-ghost">Clear Log</button>
                <?php if (!empty($lines)): ?>
                    <button type="button" class="ypwr-btn is-ghost" data-ypwr-copy="ypwr-debug-log-text">Copy log</button>
                <?php endif; ?>
            </form>
            <?php $kit::card_close(); ?>
        <?php
        $kit::close_page();
    }
}
