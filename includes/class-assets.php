<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one place the plugin prints scripts and styles.
 *
 * Many YourPWR pages are complete HTML pages the plugin serves itself (the quiz, the
 * report, the guides, the Advisor Hub), and its games and reference pages are dropped into
 * a post by a shortcode. WordPress's own queue cannot print into either of those at the
 * right moment, so each helper here registers the script or style with WordPress and
 * prints it straight away with WordPress's own functions, and hands back the tag as a
 * string for the caller to place. Nothing in the plugin writes a script or style tag by
 * hand.
 *
 * Every call prints, even for a handle used before: one request can build several pages
 * (a report and its email, for example) and each one needs its own copy.
 */
final class YourPWR_Assets
{
    /** Counter that keeps every handle unique, so every call prints. */
    private static int $counter = 0;

    /**
     * Attributes that ask page-speed and caching plugins to leave a script alone (they would
     * otherwise delay or combine it, and the games and reports need it to run in place).
     */
    private const PROTECT = ['data-no-optimize' => '1', 'data-noptimize' => '1', 'data-cfasync' => 'false'];

    /**
     * Makes script text that is going inside a script tag unable to end the tag or open a comment, in any
     * capitals ("</script", "</SCRIPT", "<!--"). A "\\" before the slash or the bang is read by JavaScript as the
     * same character, so a string in the script keeps its meaning.
     */
    public static function safe_js(string $js): string
    {
        $js = (string) preg_replace('~</(script)~i', '<\\/$1', $js);

        return str_replace('<!--', '<\\!--', $js);
    }

    /**
     * Data for a script to read, as JSON that cannot break out of a script tag: "<", ">", "&", quotes and
     * apostrophes are written as \\u escapes, which JavaScript reads as the same characters.
     *
     * @param mixed $data
     */
    public static function js_json($data, string $fallback = 'null'): string
    {
        $json = wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return is_string($json) ? $json : $fallback;
    }

    /**
     * An inline script, as a tag.
     *
     * @param array<string, string> $attributes for example ['id' => 'pwr-hub-js']
     */
    public static function script(string $js, array $attributes = [], bool $protect = true): string
    {
        $js = self::safe_js($js);

        $tag = wp_get_inline_script_tag($js, ($protect ? self::PROTECT : []) + $attributes);

        // A script printed from a shortcode sits inside the page's content, and WordPress
        // runs its text-tidying filter (wptexturize) over all of that. When a script has both
        // "<" and "&&" in it, the filter reads part of the code as a tag and rewrites the "&&"
        // as "&#038;&#038;", which breaks the whole script (found on a block theme: voice-note
        // recording and the Files uploader stopped working). A script the filter would change is
        // therefore printed in the page footer instead, which no content filter touches.
        if (
            doing_filter('the_content')
            && has_filter('the_content', 'wptexturize') !== false
            && !did_action('wp_footer')
            && function_exists('wptexturize')
            && wptexturize($tag) !== $tag
        ) {
            if (self::$deferred === []) {
                add_action('wp_footer', [self::class, 'print_deferred'], 99);
            }

            self::$deferred[] = [$js, ($protect ? self::PROTECT : []) + $attributes];

            return '';
        }

        return $tag;
    }

    /** @var list<array{0: string, 1: array<string, string>}> scripts waiting for the page footer (see script()) */
    private static array $deferred = [];

    /** Prints the scripts script() held back, in the order they were asked for. */
    public static function print_deferred(): void
    {
        $scripts = self::$deferred;
        self::$deferred = [];

        foreach ($scripts as [$js, $attributes]) {
            wp_print_inline_script_tag($js, $attributes);
        }
    }

    /**
     * Prints an inline script where it is called (or in the page footer when the content filter would
     * damage it, see script()). WordPress writes the tag itself.
     *
     * @param array<string, string> $attributes
     */
    public static function print_script(string $js, array $attributes = [], bool $protect = true): void
    {
        $tag = self::script($js, $attributes, $protect);

        if ($tag === '') {
            return; // held back for the footer
        }

        $js = self::safe_js($js);
        wp_print_inline_script_tag($js, ($protect ? self::PROTECT : []) + $attributes);
    }

    /**
     * Holds an inline script for the page footer. For a card that is built as a string and then passed through
     * YourPWR_Output::html(): that filter keeps only the plugin's own markup and strips script tags, which would
     * leave the script's text showing on the page. The footer is printed after all of that, so the script runs.
     * If the footer has already been printed the script is printed straight away.
     *
     * @param array<string, string> $attributes
     */
    public static function footer_script(string $js, array $attributes = [], bool $protect = true): void
    {
        $js = self::safe_js($js);
        $attributes = ($protect ? self::PROTECT : []) + $attributes;

        if (did_action('wp_footer')) {
            wp_print_inline_script_tag($js, $attributes);

            return;
        }

        if (self::$deferred === []) {
            add_action('wp_footer', [self::class, 'print_deferred'], 99);
        }

        self::$deferred[] = [$js, $attributes];
    }

    /** Prints a stylesheet file's tag where it is called. */
    public static function print_stylesheet(string $handle, string $url, string $version = ''): void
    {
        $handle = $handle . '-' . (++self::$counter);

        wp_register_style($handle, $url, [], $version !== '' ? $version : self::version());
        wp_print_styles($handle);
    }

    /** Prints a script file's tag where it is called. */
    public static function print_script_file(string $handle, string $url, string $version = '', bool $in_footer = true): void
    {
        $handle = $handle . '-' . (++self::$counter);

        wp_register_script($handle, $url, [], $version !== '' ? $version : self::version(), $in_footer);
        wp_print_scripts($handle);
    }

    /**
     * Data for a script to read: a JSON block (a script tag of type application/json).
     * The text must already be JSON; "<", ">" and "&" are made safe here.
     */
    public static function json(string $json, string $id): string
    {
        $json = str_replace(['<', '>', '&'], ['\\u003C', '\\u003E', '\\u0026'], $json);

        return wp_get_inline_script_tag($json, ['type' => 'application/json', 'id' => $id] + self::PROTECT);
    }

    /** Prints a JSON block for a script to read (see json()). */
    public static function print_json(string $json, string $id): void
    {
        $json = str_replace(['<', '>', '&'], ['\\u003C', '\\u003E', '\\u0026'], $json);

        wp_print_inline_script_tag($json, ['type' => 'application/json', 'id' => $id] + self::PROTECT);
    }

    /** The address of one of the plugin's own stylesheets: assets/css/<name>.css. */
    public static function css_url(string $name): string
    {
        return YOURPWR_PLUGIN_URL . 'assets/css/' . sanitize_file_name($name) . '.css';
    }

    /** One of the plugin's own stylesheets (assets/css/<name>.css), as a tag. */
    public static function css_file(string $name): string
    {
        return self::stylesheet('yourpwr-' . $name, self::css_url($name));
    }

    /** Prints one of the plugin's own stylesheets (assets/css/<name>.css) where it is called. */
    public static function print_css_file(string $name): void
    {
        self::print_stylesheet('yourpwr-' . $name, self::css_url($name));
    }

    /**
     * A style attribute that sets CSS custom properties (for example the advisor's accent colour), for the one
     * element the stylesheet reads them from. Only names of the form --name and colour values are accepted;
     * anything else is left out. The result is escaped and starts with a space, ready to place inside a tag.
     *
     * @param array<string, string> $vars
     */
    public static function css_vars(array $vars): string
    {
        $parts = [];

        foreach ($vars as $name => $value) {
            $color = sanitize_hex_color((string) $value);

            if (preg_match('/^--[a-z][a-z0-9-]*$/', (string) $name) === 1 && $color !== null && $color !== '') {
                $parts[] = $name . ':' . $color;
            }
        }

        return $parts === [] ? '' : ' style="' . esc_attr(implode(';', $parts)) . '"';
    }

    /** A stylesheet file, as a tag. */
    public static function stylesheet(string $handle, string $url, string $version = ''): string
    {
        $handle = $handle . '-' . (++self::$counter);

        wp_register_style($handle, $url, [], $version !== '' ? $version : self::version());

        ob_start();
        wp_print_styles($handle);

        return (string) ob_get_clean();
    }

    /** A script file, as a tag. */
    public static function script_file(string $handle, string $url, string $version = '', bool $in_footer = true): string
    {
        $handle = $handle . '-' . (++self::$counter);

        wp_register_script($handle, $url, [], $version !== '' ? $version : self::version(), $in_footer);

        ob_start();
        wp_print_scripts($handle);

        return (string) ob_get_clean();
    }

    private static function version(): string
    {
        return defined('YOURPWR_PLUGIN_VERSION') ? (string) YOURPWR_PLUGIN_VERSION : '1';
    }
}
