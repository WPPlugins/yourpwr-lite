<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Holds what a visitor has done so far while they move between quiz pages
 * (their answers, the step they are on, which advisor sent them, a few
 * one-off notices).
 *
 * This replaces PHP's own sessions. Plugins are asked not to use them: they
 * lock a file on every request, they are switched off or stripped by many
 * hosts and caching layers, and WordPress's Site Health screen warns about
 * an active session. This is the approach WooCommerce takes instead:
 *
 *  - the browser holds one random, unguessable token in a cookie (HttpOnly,
 *    SameSite=Lax, and Secure on https) and nothing else;
 *  - the data lives on the server, in a transient named after a hash of that
 *    token, so the token cannot be used to read another visitor's data and a
 *    stored copy cannot be found by guessing;
 *  - a token that has no stored data behind it is never trusted: a fresh one
 *    is issued instead, so a visitor cannot be handed a token someone else
 *    chose;
 *  - the data is written once, when the request ends, and only the keys this
 *    request changed are applied to the stored copy, so two requests from the
 *    same browser at the same time (a page and a background call) cannot
 *    overwrite each other's changes;
 *  - it expires after a few hours without use.
 *
 * It is a short-lived working copy, not the saved quiz: a visitor who asks to
 * save and resume is handled by YourPWR_Draft_Service, which keeps its own
 * record. If the stored copy is lost (a cache flush, an expired transient)
 * the visitor simply starts the page again.
 */
final class YourPWR_Session
{
    public const COOKIE = 'yourpwr_sid';

    /** How long a visit is kept without any activity (seconds). */
    private const LIFETIME = 10800;

    /** Rewrite the stored copy at least this often while a visit is active, to keep it from expiring (seconds). */
    private const REFRESH_AFTER = 600;

    private const KEY_PREFIX = 'yourpwr_sess_';

    /** @var ?callable(string, string, array): void  For tests: replaces setcookie(). */
    public static $cookieWriter = null;

    private static bool $loaded = false;
    private static bool $hooked = false;
    private static ?string $token = null;

    /** @var array<string, mixed> What this request sees and changes. */
    private static array $data = [];

    /** @var array<string, mixed> What was read from storage at the start of the request. */
    private static array $base = [];

    private static int $touched = 0;

    /** Whether a stored copy was found behind the visit cookie when this request began (for the debug log). */
    private static bool $rowFound = false;

    /**
     * Begins (or continues) this visit. Routes that take part in the quiz call
     * this before they send anything to the browser, so the cookie can be set.
     */
    public static function start(): void
    {
        self::load();

        if (self::$token === null) {
            self::issue_token();
        }
    }

    /** @param mixed $default */
    public static function get(string $key, $default = null)
    {
        self::load();

        return self::$data[$key] ?? $default;
    }

    /** True when the key holds a value other than null. */
    public static function has(string $key): bool
    {
        self::load();

        return isset(self::$data[$key]);
    }

    /** @param mixed $value */
    public static function set(string $key, $value): void
    {
        self::load();
        self::$data[$key] = $value;

        if (self::$token === null) {
            self::issue_token();
        }
    }

    public static function forget(string ...$keys): void
    {
        self::load();

        foreach ($keys as $key) {
            unset(self::$data[$key]);
        }
    }

    /** Everything held for this visit (for diagnostics and tests). */
    public static function all(): array
    {
        self::load();

        return self::$data;
    }

    /** Replaces everything held for this visit (used when a visit is rebuilt from a saved quiz, and by tests). */
    public static function replace(array $data): void
    {
        self::load();
        self::$data = $data;
    }

    /** Ends this visit: the stored copy and the cookie both go. */
    public static function destroy(): void
    {
        self::load();

        if (self::$token !== null && function_exists('delete_transient')) {
            delete_transient(self::storage_key(self::$token));
        }

        self::$data = [];
        self::$base = [];
        self::$token = null;
        self::write_cookie('', time() - 3600);
        unset($_COOKIE[self::COOKIE]);
    }

    /**
     * What the debug log records when a quiz form is refused, to tell a lost stored visit from a token that is
     * simply different. Nothing secret: counts, yes/no answers and a short fingerprint of each token.
     *
     * @return array<string, mixed>
     */
    public static function diagnose(): array
    {
        self::load();

        $probe = 'yourpwr_selftest';
        $roundtrip = false;

        if (function_exists('set_transient') && function_exists('get_transient')) {
            set_transient($probe, 'ok', 60);
            $roundtrip = get_transient($probe) === 'ok';
            delete_transient($probe);
        }

        // The same probe written twice: the second write is an update of an existing transient, which is what a visit's later pages do.
        $update = false;

        if (function_exists('set_transient') && function_exists('get_transient')) {
            set_transient($probe . '_u', 'one', 60);
            set_transient($probe . '_u', 'two', 60);
            $update = get_transient($probe . '_u') === 'two';
            delete_transient($probe . '_u');
        }

        $last = function_exists('get_option') ? get_option('yourpwr_session_last_save', null) : null;

        return [
            'update_roundtrip'   => $update,
            'last_save'          => is_array($last) ? $last : null,
            'cookie_tokens'      => count(self::candidate_tokens()),
            'stored_visit_found' => self::$rowFound,
            'transient_roundtrip' => $roundtrip,
            'object_cache'       => function_exists('wp_using_ext_object_cache') ? wp_using_ext_object_cache() : null,
        ];
    }

    /** True when the browser sent a session cookie (a visit may be in progress). */
    public static function has_cookie(): bool
    {
        return self::candidate_tokens() !== [];
    }

    /** Writes this request's changes to storage. Runs by itself when the request ends. */
    public static function save(): void
    {
        if (!self::$loaded || self::$token === null || !function_exists('set_transient')) {
            self::note('skip-not-loaded', 0, false, false);

            return;
        }

        $changed = self::$data !== self::$base;

        if (!$changed && (self::$touched === 0 || time() - self::$touched < self::REFRESH_AFTER)) {
            return;
        }

        if (!$changed && self::$data === []) {
            return;
        }

        $stored = self::read(self::$token) ?? [];

        foreach (self::$data as $key => $value) {
            if (!array_key_exists($key, self::$base) || self::$base[$key] !== $value) {
                $stored[$key] = $value;
            }
        }

        foreach (array_keys(self::$base) as $key) {
            if (!array_key_exists($key, self::$data)) {
                unset($stored[$key]);
            }
        }

        if ($stored === []) {
            if (function_exists('delete_transient')) {
                delete_transient(self::storage_key(self::$token));
            }

            return;
        }

        $existed = self::$rowFound || self::$touched > 0;
        $ok = set_transient(self::storage_key(self::$token), ['t' => time(), 'd' => $stored], self::LIFETIME);

        // With the debug log on, keep a note of how this write went, for the next refused form to report (see diagnose()).
        if (method_exists('YourPWR_Logger', 'enabled') && YourPWR_Logger::enabled()) {
            $back = function_exists('get_transient') ? get_transient(self::storage_key(self::$token)) : null;
            self::note($existed ? 'wrote-update' : 'wrote-new', count($stored), (bool) $ok, is_array($back) && isset($back['d']) && $back['d'] === $stored, isset($stored['yourpwr_form_token']));
        }

        self::$base = self::$data;
        self::$touched = time();
    }

    /** Debug-log aid: remembers how the latest save went (only when the debug log is on). */
    private static function note(string $outcome, int $keys, bool $returned, bool $readback, bool $hasToken = false): void
    {
        if (!function_exists('update_option') || !method_exists('YourPWR_Logger', 'enabled') || !YourPWR_Logger::enabled()) {
            return;
        }

        update_option('yourpwr_session_last_save', [
            't'              => time(),
            'outcome'        => $outcome,
            'returned'       => $returned,
            'readback'       => $readback,
            'keys'           => $keys,
            'has_form_token' => $hasToken,
            'request'        => isset($_SERVER['REQUEST_METHOD']) ? substr(strtoupper(sanitize_key(wp_unslash((string) $_SERVER['REQUEST_METHOD']))), 0, 8) : '',
        ], false);
    }

    /**
     * wp_redirect filter: stores this visit, then hands the address back unchanged.
     *
     * @param mixed $location
     * @return mixed
     */
    public static function save_before_redirect($location)
    {
        self::save();

        return $location;
    }

    /** For tests: forgets everything held in memory, as a brand-new request would. */
    public static function reset(): void
    {
        self::$rowFound = false;
        self::$loaded = false;
        self::$token = null;
        self::$data = [];
        self::$base = [];
        self::$touched = 0;
    }

    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        self::$loaded = true;

        if (!self::$hooked) {
            self::$hooked = true;
            register_shutdown_function([self::class, 'save']);

            // WordPress's own shutdown action runs earlier than PHP's shutdown functions, while the database is certain to be open.
            if (function_exists('add_action')) {
                add_action('shutdown', [self::class, 'save'], 0);
            }

            // Also write before any redirect goes out. The write above happens
            // when the request ends, which on some hosts is after the browser
            // has been sent the redirect and has already asked for the next
            // page, so that page would not see what this request just stored.
            if (function_exists('add_filter')) {
                add_filter('wp_redirect', [self::class, 'save_before_redirect'], 1);
            }
        }

        // Normally one token. A browser that still holds an older copy of the cookie (set at another
        // path, say) sends two with the same name and PHP keeps only the first, which may be the stale
        // one: so every token sent is tried, and the first with a stored visit behind it is used.
        $token = null;
        $row = null;

        foreach (self::candidate_tokens() as $candidate) {
            $found = self::read_row($candidate);

            if ($found !== null) {
                $token = $candidate;
                $row = $found;
                break;
            }
        }

        // A token with nothing stored behind it is not trusted (see the class notes).
        if ($token === null || $row === null) {
            return;
        }

        $_COOKIE[self::COOKIE] = $token;
        self::$rowFound = true;
        self::$token = $token;
        self::$data = $row['d'];
        self::$base = $row['d'];
        self::$touched = $row['t'];
    }

    private static function issue_token(): void
    {
        self::$token = bin2hex(random_bytes(16));
        $_COOKIE[self::COOKIE] = self::$token;
        self::write_cookie(self::$token, 0);
    }

    /** @param mixed $value */
    /** The visitor's session cookie, unslashed and sanitised (it is only ever used if it is exactly 32 hex characters). */
    private static function cookie_value(): ?string
    {
        return isset($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : null;
    }

    /**
     * Every well-formed visit token the browser sent, the one PHP read first, then any others sent
     * under the same cookie name.
     *
     * @return list<string>
     */
    private static function candidate_tokens(): array
    {
        $found = [];
        $first = self::valid_token(self::cookie_value());

        if ($first !== null) {
            $found[] = $first;
        }

        $raw = isset($_SERVER['HTTP_COOKIE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_COOKIE'])) : '';

        foreach ($raw === '' ? [] : explode(';', $raw) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) === 2 && $pair[0] === self::COOKIE) {
                $token = self::valid_token($pair[1]);

                if ($token !== null && !in_array($token, $found, true)) {
                    $found[] = $token;
                }
            }
        }

        return $found;
    }

    private static function valid_token($value): ?string
    {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/', $value) === 1 ? $value : null;
    }

    private static function storage_key(string $token): string
    {
        return self::KEY_PREFIX . substr(hash('sha256', $token), 0, 40);
    }

    /** @return ?array{t: int, d: array<string, mixed>} */
    private static function read_row(string $token): ?array
    {
        if (!function_exists('get_transient')) {
            return null;
        }

        $row = get_transient(self::storage_key($token));

        if (!is_array($row) || !isset($row['d']) || !is_array($row['d'])) {
            return null;
        }

        return ['t' => (int) ($row['t'] ?? 0), 'd' => $row['d']];
    }

    /** @return ?array<string, mixed> */
    private static function read(string $token): ?array
    {
        $row = self::read_row($token);

        return $row === null ? null : $row['d'];
    }

    private static function write_cookie(string $value, int $expires): void
    {
        $options = [
            'expires'  => $expires,
            'path'     => defined('COOKIEPATH') && COOKIEPATH !== '' ? COOKIEPATH : '/',
            'secure'   => function_exists('is_ssl') ? is_ssl() : true,
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        if (self::$cookieWriter !== null) {
            (self::$cookieWriter)(self::COOKIE, $value, $options);

            return;
        }

        if (!headers_sent()) {
            setcookie(self::COOKIE, $value, $options);
        }
    }
}
