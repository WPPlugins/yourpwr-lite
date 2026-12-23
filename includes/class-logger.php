<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Optional, wp-admin-toggleable trace log for the report-generation and
 * follow-up-email pipeline — off by default (Simon's ask, 22 Sep 2026,
 * after chasing a bug where a prospect ended up with two identical PDFs
 * and no way to tell why from wp-admin alone). Before this, the only way
 * to find out what actually happened during a specific report/email was
 * to locate and read the site's own PHP error log — something most hosts
 * don't make easy to get to, and which mixes this plugin's own output in
 * with everything else on the site.
 *
 * This keeps its own short trace instead, switched on from the YourPWR
 * Settings screen and viewable (and clearable) from its own "Debug Log"
 * screen right next to it. Every event this plugin can usefully trace — a
 * report being generated, each follow-up email attempted, and any failure
 * along the way — is only ever recorded while logging is turned on; the
 * intent is to switch it on while actively investigating something, then
 * back off again, not to leave it running indefinitely.
 *
 * The trace is kept in the site's database (one option, never loaded on
 * ordinary page views), not in a file, so it cannot be fetched from a
 * public address whatever the web server does with .htaccess. It holds
 * only the newest entries, and any email address in an entry is shortened
 * ("a***@example.com") before it is kept, so the log is useful for
 * following what happened without storing people's addresses.
 */
class YourPWR_Logger
{
    /** The option the trace lives in. Removed on uninstall with the plugin's other options. */
    public const OPTION = 'yourpwr_debug_log';

    // Only the newest entries are kept, and each is cut short, so the trace
    // stays small: it is a debugging aid meant to be switched on briefly,
    // not a permanent audit trail.
    private const MAX_ENTRIES = 300;

    private const MAX_ENTRY_CHARS = 1000;

    public static function enabled(): bool
    {
        return get_option(YourPWR_Settings::OPTION_ENABLE_LOGGING, '0') === '1';
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function log(string $event, array $context = []): void
    {
        if (!self::enabled()) {
            return;
        }

        $line = sprintf(
            '[%s] %s%s',
            gmdate('Y-m-d H:i:s') . ' UTC',
            $event,
            empty($context) ? '' : ' ' . wp_json_encode($context)
        );
        $line = self::mask_emails($line);
        $line = function_exists('mb_substr') ? mb_substr($line, 0, self::MAX_ENTRY_CHARS) : substr($line, 0, self::MAX_ENTRY_CHARS);

        $entries = self::entries();
        $entries[] = $line;
        $entries = array_slice($entries, -self::MAX_ENTRIES);

        // Not autoloaded: it is only ever read on the Debug Log screen.
        update_option(self::OPTION, $entries, false);
    }

    /**
     * @return string[] Most recent lines last, capped to the last $lines.
     */
    public static function tail(int $lines = 500): array
    {
        return array_slice(self::entries(), -max(1, $lines));
    }

    public static function clear(): void
    {
        delete_option(self::OPTION);
        self::remove_old_files();
    }

    public static function sizeBytes(): int
    {
        return strlen(implode("\n", self::entries()));
    }

    /**
     * Shortens every email address to its first letter and its domain, so a logged line
     * never holds a whole address.
     */
    public static function mask_emails(string $text): string
    {
        return (string) preg_replace('/([A-Za-z0-9])[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/', '$1***@$2', $text);
    }

    /** @return string[] */
    private static function entries(): array
    {
        $stored = get_option(self::OPTION, []);

        return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
    }

    /**
     * Earlier versions wrote the trace to a file in the uploads folder. Anything left there is
     * removed, with the folder, the next time the log is cleared (and when the plugin is removed).
     */
    private static function remove_old_files(): void
    {
        $upload = wp_upload_dir(null, false);

        if (!empty($upload['error']) || empty($upload['basedir'])) {
            return;
        }

        $dir = rtrim((string) $upload['basedir'], '/\\') . '/pwb-logs';

        if (!is_dir($dir)) {
            return;
        }

        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        global $wp_filesystem;

        if (WP_Filesystem() && is_object($wp_filesystem)) {
            $wp_filesystem->delete($dir, true);
        }
    }
}
