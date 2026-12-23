<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The few things the rest of YourPWR Lite asks "the plugin as a whole".
 *
 * In the full plugin this is the licence client. Lite has no licence, no paid
 * features, no account and makes no outside request of any kind, so what is left
 * is small: which games are included, and an optional "Powered by" line that is
 * OFF until the site owner switches it on in Settings.
 */
class YourPWR_Lite_Support
{
    /** Option: '1' when the site owner has chosen to show the small credit line. */
    public const OPTION_POWERED_BY = 'yourpwr_show_powered_by';

    /** The two games that come with Lite. */
    public const FREE_GAMES = ['trivia_ladder', 'nutrient_invaders'];

    public static function game_available(string $slug): bool
    {
        return in_array($slug, self::FREE_GAMES, true);
    }

    /** Whether the request looks like a crawler or a link-preview fetcher (so it is not counted as a visit). */
    public static function is_bot(?string $userAgent = null): bool
    {
        $ua = $userAgent ?? (string) (sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')));

        if ($ua === '') {
            return true;
        }

        return (bool) preg_match('/bot|crawl|spider|slurp|preview|fetch|monitor|uptime|headless|lighthouse|curl|wget|python-requests|facebookexternalhit|whatsapp|skypeuri|bingpreview/i', $ua);
    }

    /** Whether the credit line is shown. Off unless the site owner turns it on. */
    public static function show_powered_by(): bool
    {
        return get_option(self::OPTION_POWERED_BY, '0') === '1';
    }

    /** The credit line, or '' when it is off. Safe to echo. */
    public static function powered_by_html(): string
    {
        if (!self::show_powered_by()) {
            return '';
        }

        return '<p class="pwr-powered-by" style="text-align:center;margin:24px 0 8px;font:500 12px/1.4 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#6b7a75;">'
            . 'Powered by <a href="https://yourpwr.co.uk" target="_blank" rel="noopener" style="color:#0b6b57;font-weight:700;text-decoration:none;">YourPWR</a></p>';
    }
}
