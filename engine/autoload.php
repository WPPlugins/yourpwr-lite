<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/*
|--------------------------------------------------------------------------
| YourPWR\ PSR-4 autoloader
|--------------------------------------------------------------------------
| The engine classes (YourPWR\...) are identical to the standalone build this
| plugin was cut from, still namespaced YourPWR\ and still laid out PSR-4 style
| under engine/src/. Rather than ship Composer's vendor/ directory (which
| would need `composer install` run on every site this plugin lands on, and
| pulls in opis/json-schema — a schema-validation dependency the runtime
| report/quiz flow never actually calls), this plugin ships a tiny
| hand-rolled PSR-4 loader for just the YourPWR\ prefix. No other dependency is
| required at runtime.
*/

if (!function_exists('yourpwr_assets_base_url')) {
    /**
     * Where the report/quiz HTML should point for engine/assets/... —
     * "../engine/assets" in the original standalone build (the generated
     * HTML file always sat one level above engine/), but an arbitrary,
     * plugin-controlled URL once assets are served through WordPress. The
     * plugin bootstrap defines YOURPWR_ASSETS_BASE_URL before rendering
     * anything; this falls back to the old relative path only if nothing
     * has set it, so the engine's report classes need no WordPress
     * awareness of their own beyond calling this function.
     */
    function yourpwr_assets_base_url(): string
    {
        return defined('YOURPWR_ASSETS_BASE_URL') ? YOURPWR_ASSETS_BASE_URL : '../engine/assets';
    }
}

if (!function_exists('yourpwr_assets_version')) {
    /**
     * A cache-busting value for the ?ver= query string on the shared
     * pwb.css/pwb.js links (see ReportBuilder and
     * YourPWR_Quiz_Controller) — without this, updating either file on a live
     * site changes nothing about the URL the browser or a caching plugin
     * requests it at, so both a visitor's browser cache and a caching/
     * minification plugin (e.g. WP Rocket) can keep serving whatever they
     * last generated for that exact URL indefinitely. WP Rocket in
     * particular only knows to clear its own minified/combined cache on
     * a real WordPress plugin update (the upgrader_process_complete
     * hook) — a plugin deployed by replacing files directly (as this one
     * is, via git) never fires that, so its cache can silently drift out
     * of sync with what's actually on disk (22 Sep 2026: this is exactly
     * what caused a Firefox-only broken layout Simon hit — Chrome was
     * still serving an old cached/compressed copy that happened to still
     * work, Firefox's copy of the same stale cache didn't).
     *
     * Uses the later of the CSS/JS files' own filesystem mtimes rather
     * than the plugin's version string, so this busts automatically on
     * every real change to either file — including a hotfix that doesn't
     * warrant its own version bump — without anyone needing to remember
     * to update it by hand. Falls back to the current time if the files
     * can't be stat'd for some reason, which still busts the cache; it
     * just won't be stable across requests until that's resolved.
     */
    function yourpwr_assets_version(): string
    {
        static $version = null;

        if ($version !== null) {
            return $version;
        }

        $cssPath = __DIR__ . '/assets/css/pwb.css';
        $jsPath = __DIR__ . '/assets/js/pwb.js';

        $cssTime = is_file($cssPath) ? filemtime($cssPath) : false;
        $jsTime = is_file($jsPath) ? filemtime($jsPath) : false;

        $latest = max($cssTime ?: 0, $jsTime ?: 0);

        $version = (string) ($latest ?: time());

        return $version;
    }
}

spl_autoload_register(function (string $class): void {

    // The short global name the plugin's own screens, PDFs and emails use for the
    // Advisor title helper (the logic lives in YourPWR\Reports\AdvisorTitle so the
    // report can use it too).
    if ($class === 'YourPWR_Advisor_Title') {
        class_alias(\YourPWR\Reports\AdvisorTitle::class, 'YourPWR_Advisor_Title');
        return;
    }

    $prefix = 'YourPWR\\';

    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require $path;
    }
});
