<?php
/**
 * Reads submitted form data in one place.
 *
 * Callers authorise the request first (a nonce and the user's capability, or for the
 * public quiz and card forms the visitor's own session / form token), then read the form through here. The data comes back
 * unslashed with null bytes, invalid UTF-8 and HTML tags removed, so nothing
 * "raw" travels further. Each field is then validated and sanitised with the
 * function that suits it (sanitize_email(), esc_url_raw(), absint(), an allowed-values list...)
 * by the code that uses it.
 *
 * @package YourPWR
 */

if (!defined('ABSPATH')) {
    exit;
}

final class YourPWR_Request
{
    /**
     * The submitted form, cleaned. Only call this once the request has been authorised (see the class note).
     *
     * @return array<string, mixed>
     */
    public static function post(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller has verified the nonce (see the class note).
        $data = isset($_POST) && is_array($_POST) ? wp_unslash($_POST) : [];

        return self::clean($data);
    }

    /**
     * One query-string value as clean text ('' when it is not there).
     * For read-only screens (which tab or record to show), not for actions.
     */
    public static function get_text(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: picks what to display, changes nothing.
        if (!isset($_GET[$key]) || !is_scalar($_GET[$key])) {
            return $default;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return sanitize_text_field(wp_unslash((string) $_GET[$key]));
    }

    /** Whether the query string carries this key at all (read-only screens only). */
    public static function has(string $key): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: picks what to display, changes nothing.
        return isset($_GET[$key]);
    }

    /** One query-string number (0 when it is not there). Read-only screens only. */
    public static function get_int(string $key): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: picks what to display, changes nothing.
        return isset($_GET[$key]) && is_scalar($_GET[$key]) ? absint(wp_unslash((string) $_GET[$key])) : 0;
    }

    /** The whole query string, cleaned. Read-only screens only (filters, paging), never for an action. */
    public static function query(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: picks what to display, changes nothing.
        $data = isset($_GET) && is_array($_GET) ? wp_unslash($_GET) : [];

        return self::clean($data);
    }

    /**
     * One uploaded file as a plain array ([] when there is none), with each part read on its own:
     * the name through sanitize_file_name(), the numbers as integers, the temporary path as a string.
     * Only call this after the nonce has been verified. The caller still checks the type and size
     * and that is_uploaded_file() agrees before it uses the file.
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}|array{}
     */
    public static function file(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller has verified the nonce (see the class note).
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key]) || !isset($_FILES[$key]['tmp_name']) || is_array($_FILES[$key]['tmp_name'])) {
            return [];
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is cleaned below; the temporary path is a server path, cast only.
        $file = $_FILES[$key];

        return [
            'name'     => sanitize_file_name(wp_unslash((string) ($file['name'] ?? ''))),
            'type'     => sanitize_text_field(wp_unslash((string) ($file['type'] ?? ''))),
            // A server path, not user text: cast only, then is_uploaded_file() decides.
            'tmp_name' => (string) wp_unslash($file['tmp_name']), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            'error'    => (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE),
            'size'     => max(0, (int) ($file['size'] ?? 0)),
        ];
    }

    /**
     * Cleans text, keeping arrays as arrays and everything else as it was.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function clean($value)
    {
        if (is_array($value)) {
            return array_map([self::class, 'clean'], $value);
        }

        if (!is_string($value)) {
            return $value;
        }

        return wp_strip_all_tags(wp_check_invalid_utf8(wp_kses_no_null($value)));
    }
}

/**
 * Prints markup the plugin has built itself (buttons, chips, icons, tiles, form fields...).
 *
 * Every piece that goes into that markup is escaped where it is put in (esc_html(), esc_attr(),
 * esc_url()), and the finished markup is then passed through wp_kses() with the list of tags and
 * attributes the plugin's own screens use. Nothing else (no script or style tags) gets through.
 */
final class YourPWR_Output
{
    /** @var array<string, array<string, bool>>|null */
    private static ?array $allowed = null;

    /** Prints $html, keeping only the tags and attributes in allowed_html(). */
    public static function html(string $html): void
    {
        // The plugin's own markup uses a few inline style properties core's list leaves out (display, box-sizing,
        // white-space). They are allowed for this call only. 'data' is allowed as an address start so the QR
        // code's download link (a data: address built by the plugin) keeps working.
        add_filter('safe_style_css', [self::class, 'safe_style_properties']);
        add_filter('safecss_filter_attr_allow_css', [self::class, 'allow_css'], 10, 2);
        echo wp_kses($html, self::allowed_html(), array_merge(wp_allowed_protocols(), ['data']));
        remove_filter('safe_style_css', [self::class, 'safe_style_properties']);
        remove_filter('safecss_filter_attr_allow_css', [self::class, 'allow_css'], 10);
    }

    /**
     * Writes a response that is a file, not a piece of a web page: a CSV or text download, or the file a visitor's
     * browser saves. Whatever goes in has been built from values already made safe for that file type (a CSV
     * quoted cell by cell, text with its HTML escaped), and HTML-escaping a download would corrupt it
     * ("&quot;" in a spreadsheet), so it is written to the output stream as it is.
     */
    public static function stream(string $content): void
    {
        try {
            $out = new SplFileObject('php://output', 'w');
            $out->fwrite($content);
        } catch (RuntimeException $e) {
            return;
        }
    }

    /**
     * Prints a small standalone page (its own head, a style block and a body): the notices that are shown outside
     * the site's theme. The title is escaped here, the style printed by WordPress, the body through html().
     */
    public static function document(string $title, string $stylesheet, string $bodyHtml, bool $noReferrer = false): void
    {
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">';

        if ($noReferrer) {
            echo '<meta name="referrer" content="no-referrer">';
        }

        echo '<title>' . esc_html($title) . '</title>';
        YourPWR_Assets::print_css_file($stylesheet);
        echo '</head><body>';
        self::html($bodyHtml);
        echo '</body></html>';
    }

    /**
     * @param array<int, string> $properties
     * @return array<int, string>
     */
    public static function safe_style_properties(array $properties): array
    {
        return array_merge($properties, ['display', 'box-sizing', 'white-space', 'visibility', 'cursor', 'vertical-align', 'text-overflow', 'word-break', 'overflow-wrap', 'position', 'top', 'left', 'right', 'bottom', 'z-index', 'opacity', 'transform', 'transition', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-dasharray', 'fill']);
    }

    /**
     * Lets a style declaration through when its only brackets are colour functions (rgb(), rgba(), hsl(), hsla(),
     * color-mix()) that WordPress's own check does not recognise. Anything else with a bracket, a backslash, an
     * ampersand, an equals sign or a comment is still refused.
     */
    public static function allow_css($allow, $css_test_string): bool
    {
        if ($allow === true) {
            return true;
        }

        $rest = preg_replace('/\b(?:rgb|rgba|hsl|hsla|color-mix)(\((?:[^()]|(?1))*\))/', '', (string) $css_test_string);

        return $rest !== null && preg_match('%[\\\\(&=}]|/\*%', $rest) !== 1;
    }

    /**
     * The tags and attributes the plugin's own screens use.
     *
     * @return array<string, array<string, bool>>
     */
    public static function allowed_html(): array
    {
        if (self::$allowed !== null) {
            return self::$allowed;
        }

        $global = array_fill_keys([
            'aria-controls', 'aria-current', 'aria-describedby', 'aria-details', 'aria-expanded', 'aria-hidden', 'aria-label',
            'aria-labelledby', 'aria-live', 'aria-pressed', 'aria-selected', 'aria-checked', 'aria-disabled', 'aria-required',
            'aria-invalid', 'aria-modal', 'aria-haspopup', 'aria-valuemin', 'aria-valuemax', 'aria-valuenow', 'aria-valuetext',
            'aria-busy', 'aria-atomic', 'aria-sort', 'aria-multiselectable', 'aria-orientation', 'aria-owns', 'aria-posinset',
            'aria-setsize', 'aria-colcount', 'aria-rowcount', 'class', 'data-*', 'dir', 'hidden', 'id', 'lang', 'role', 'style',
            'tabindex', 'title', 'draggable',
        ], true);

        $events = array_fill_keys(['onclick', 'onchange', 'onfocus', 'onsubmit', 'oninput'], true);

        $tags = [
            'a' => ['href', 'target', 'rel', 'download', 'name', 'hreflang', 'type'],
            'abbr' => [], 'b' => [], 'blockquote' => ['cite'], 'br' => [], 'caption' => [], 'cite' => [], 'code' => [],
            'dd' => [], 'del' => [], 'div' => [], 'dl' => [], 'dt' => [], 'em' => [], 'figcaption' => [], 'figure' => [],
            'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [], 'hr' => [], 'i' => [], 'ins' => [],
            'kbd' => [], 'li' => ['value'], 'mark' => [], 'ol' => ['start', 'type', 'reversed'], 'p' => [], 'pre' => [], 's' => [],
            'small' => [], 'span' => [], 'strong' => [], 'sub' => [], 'sup' => [], 'u' => [], 'ul' => [], 'time' => ['datetime'],
            'details' => ['open', 'name'], 'dialog' => ['open'], 'summary' => [], 'header' => [], 'footer' => [], 'section' => [], 'article' => [], 'aside' => [],
            'nav' => [], 'main' => [], 'noscript' => [], 'label' => ['for'], 'fieldset' => ['disabled'], 'legend' => [], 'datalist' => [],
            'table' => ['border', 'cellpadding', 'cellspacing', 'width'], 'thead' => [], 'tbody' => [], 'tfoot' => [],
            'tr' => [], 'th' => ['scope', 'colspan', 'rowspan', 'abbr', 'width'], 'td' => ['colspan', 'rowspan', 'headers', 'width'],
            'colgroup' => ['span'], 'col' => ['span', 'width'],
            'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes', 'referrerpolicy'],
            'audio' => ['controls', 'src', 'preload', 'loop', 'muted'], 'source' => ['src', 'type'],
            'form' => ['action', 'method', 'enctype', 'novalidate', 'autocomplete', 'target', 'name', 'accept-charset'],
            'input' => ['type', 'name', 'value', 'placeholder', 'readonly', 'required', 'checked', 'disabled', 'maxlength', 'minlength',
                'min', 'max', 'step', 'size', 'pattern', 'autocomplete', 'accept', 'multiple', 'list', 'form', 'inputmode', 'for', 'autofocus', 'width', 'height'],
            'select' => ['name', 'required', 'disabled', 'multiple', 'size', 'autocomplete', 'form'],
            'option' => ['value', 'selected', 'disabled', 'label'], 'optgroup' => ['label', 'disabled'],
            'textarea' => ['name', 'rows', 'cols', 'placeholder', 'maxlength', 'minlength', 'readonly', 'required', 'disabled', 'wrap', 'autocomplete', 'form'],
            'button' => ['type', 'name', 'value', 'disabled', 'form', 'formaction'],
            'progress' => ['value', 'max'], 'meter' => ['value', 'min', 'max', 'low', 'high', 'optimum'],
            'svg' => ['viewbox', 'viewBox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'width', 'height', 'xmlns',
                'focusable', 'preserveaspectratio', 'preserveAspectRatio', 'version', 'x', 'y', 'fill-rule', 'clip-rule', 'opacity', 'shape-rendering'],
            'g' => ['fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'transform', 'opacity', 'fill-rule', 'clip-rule', 'clip-path'],
            'path' => ['d', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'transform', 'opacity', 'fill-rule', 'clip-rule', 'fill-opacity', 'stroke-opacity', 'stroke-dasharray'],
            'circle' => ['cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'opacity', 'transform', 'fill-opacity', 'stroke-dasharray'],
            'ellipse' => ['cx', 'cy', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'opacity', 'transform'],
            'rect' => ['x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'opacity', 'transform', 'fill-opacity'],
            'line' => ['x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-linecap', 'opacity', 'stroke-dasharray', 'transform'],
            'polyline' => ['points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'transform'],
            'polygon' => ['points', 'fill', 'stroke', 'stroke-width', 'stroke-linejoin', 'opacity', 'transform'],
            'text' => ['x', 'y', 'dx', 'dy', 'fill', 'text-anchor', 'font-size', 'font-weight', 'font-family', 'transform', 'dominant-baseline', 'opacity'],
            'tspan' => ['x', 'y', 'dx', 'dy', 'fill', 'font-size', 'font-weight'],
            'title' => [], 'desc' => [], 'defs' => [],
            'lineargradient' => ['id', 'x1', 'y1', 'x2', 'y2', 'gradientunits', 'gradienttransform'],
            'stop' => ['offset', 'stop-color', 'stop-opacity'],
        ];

        $allowed = [];

        foreach ($tags as $tag => $attributes) {
            $allowed[$tag] = array_fill_keys($attributes, true) + $global + $events;
        }

        self::$allowed = $allowed;

        return self::$allowed;
    }
}
