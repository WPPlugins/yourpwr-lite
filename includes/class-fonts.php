<?php
/**
 * Bundled web fonts for the front-end games.
 *
 * The games used to pull Bricolage Grotesque, Literata and IBM Plex Mono from
 * Google Fonts, which sent every player's IP address to Google and made the
 * "nothing hosted anywhere but this site" claim untrue. The same three
 * families now ship inside the plugin (assets/fonts/, SIL Open Font License)
 * and are loaded from the site's own domain.
 *
 * @package YourPWR
 */

if (! defined('ABSPATH')) {
    exit;
}

class YourPWR_Fonts
{
    /** True once the stylesheet link has been printed on this request. */
    private static bool $printed = false;

    /**
     * The <link> tag that loads the bundled fonts, or an empty string if it
     * has already been printed on this page (several games can share a page).
     */
    public static function stylesheet_tag(): string
    {
        if (self::$printed) {
            return '';
        }

        self::$printed = true;

        $base = rtrim(YOURPWR_PLUGIN_URL, '/') . '/assets/fonts/';
        $ver  = defined('YOURPWR_PLUGIN_VERSION') ? rawurlencode((string) YOURPWR_PLUGIN_VERSION) : '1';

        // Preload the two files almost every game needs on first paint: the
        // Latin subset of the display face and of the body face.
        return '<link rel="preload" href="' . esc_url($base . 'bricolage-grotesque-latin.woff2') . '" as="font" type="font/woff2" crossorigin>'
            . '<link rel="preload" href="' . esc_url($base . 'literata-latin.woff2') . '" as="font" type="font/woff2" crossorigin>'
            . YourPWR_Assets::stylesheet('yourpwr-fonts', $base . 'pwr-fonts.css', $ver);
    }
}
