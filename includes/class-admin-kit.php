<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The shared look and building blocks for the site owner's YourPWR screens
 * (admin revamp, part 1).
 *
 * It does four things:
 *
 *   1. Loads one small stylesheet and one small script on YourPWR screens
 *      only (page slugs that start "pwb-"). Both are scoped to a ".ypwr"
 *      wrapper, so nothing else in wp-admin changes.
 *   2. Provides the pieces a screen is built from: the gradient banner,
 *      pill tabs, cards, chips, tiles, a progress bar, set-up steps and a
 *      "More detail" expander. All of them print escaped output, and the
 *      icons are fixed inline SVG (no outside requests).
 *   3. Sends the old Getting Started address to Home, which now carries the
 *      same help as a self-ticking checklist.
 *   4. Shows Debug Log and Test Generator in the menu only while debug
 *      logging is switched on (they stay reachable by their address).
 *
 * Nothing here saves or changes any setting.
 */
class YourPWR_Admin_Kit
{
    public const STYLE_HANDLE = 'yourpwr-admin-kit';
    public const SCRIPT_HANDLE = 'yourpwr-admin-kit';
    public const DEBUG_LOG_SLUG = 'yourpwr-debug-log';
    public const TEST_GENERATOR_SLUG = 'yourpwr-test-generator';
    public const OLD_GETTING_STARTED_SLUG = 'yourpwr-getting-started';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_hidden_pages']);
        add_action('admin_init', [self::class, 'redirect_old_pages']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        // Late, so every screen has already added its menu entry.
        add_action('admin_menu', [self::class, 'tidy_menu'], 999);
    }

    // ------------------------------------------------------------------
    // Wiring
    // ------------------------------------------------------------------

    /** Whether this request is for one of the plugin's own screens. */
    public static function is_plugin_screen(): bool
    {
        $page = sanitize_key(YourPWR_Request::get_text('page'));

        return $page !== '' && strpos($page, 'yourpwr-') === 0;
    }

    public static function enqueue(): void
    {
        if (!self::is_plugin_screen()) {
            return;
        }

        wp_enqueue_style(self::STYLE_HANDLE, YOURPWR_PLUGIN_URL . 'assets/admin/admin-kit.css', [], YOURPWR_PLUGIN_VERSION);
        wp_enqueue_script(self::SCRIPT_HANDLE, YOURPWR_PLUGIN_URL . 'assets/admin/admin-kit.js', [], YOURPWR_PLUGIN_VERSION, true);
    }

    /**
     * WordPress refuses an address that no screen has registered, before any
     * redirect can run. So the old Getting Started address is registered as
     * a hidden screen (it never appears in the menu); the redirect below
     * then sends it on to Home.
     */
    public static function add_hidden_pages(): void
    {
        add_submenu_page(
            'options.php',
            'Getting Started',
            'Getting Started',
            'edit_users',
            self::OLD_GETTING_STARTED_SLUG,
            '__return_null'
        );
    }

    /**
     * The Getting Started screen has been folded into Home (its steps are
     * now the Home checklist), so an old bookmark or link goes to Home.
     * Done on admin_init, before any output, so the redirect can be sent.
     */
    public static function redirect_old_pages(): void
    {
        $page = sanitize_key(YourPWR_Request::get_text('page'));


        if ($page !== self::OLD_GETTING_STARTED_SLUG || !current_user_can('edit_users')) {
            return;
        }

        wp_safe_redirect(self::home_url());
        exit;
    }

    public static function home_url(): string
    {
        return admin_url('admin.php?page=' . YourPWR_Wellness_Advisor::MENU_SLUG);
    }

    /**
     * Debug Log and Test Generator are tools for finding a problem, not
     * everyday screens, so they only show in the menu while debug logging
     * is on. Switching it on in Settings brings them back.
     */
    public static function tidy_menu(): void
    {
        if (self::debug_tools_visible()) {
            return;
        }

        remove_submenu_page(YourPWR_Wellness_Advisor::MENU_SLUG, self::DEBUG_LOG_SLUG);
    }

    public static function debug_tools_visible(): bool
    {
        return get_option(YourPWR_Settings::OPTION_ENABLE_LOGGING, '0') === '1';
    }

    // ------------------------------------------------------------------
    // Icons (fixed inline SVG, 24x24 viewbox, stroke only)
    // ------------------------------------------------------------------

    /** @return array<string, string> name => svg path markup */
    private static function icon_paths(): array
    {
        return [
            'home'    => '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
            'gear'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
            'users'   => '<path d="M17 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9.5" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/>',
            'doc'     => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/>',
            'check'   => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
            'link'    => '<path d="M10 14a4.5 4.5 0 0 0 6.4 0l3-3a4.5 4.5 0 0 0-6.4-6.4l-1 1"/><path d="M14 10a4.5 4.5 0 0 0-6.4 0l-3 3a4.5 4.5 0 0 0 6.4 6.4l1-1"/>',
            'mail'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
            'shield'  => '<path d="M12 3l8 3v6c0 4.5-3.2 8.3-8 9-4.8-.7-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
            'sparkle' => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 16l.7 2 2 .7-2 .7-.7 2-.7-2-2-.7 2-.7z"/>',
            'game'    => '<rect x="2.5" y="7" width="19" height="11" rx="5"/><path d="M8 10.5v4M6 12.5h4"/><circle cx="15.5" cy="11.5" r="1"/><circle cx="18" cy="13.5" r="1"/>',
            'key'     => '<circle cx="8" cy="15" r="4"/><path d="M10.8 12.2L20 3"/><path d="M16 7l3 3"/>',
            'image'   => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-8 9"/>',
            'bell'    => '<path d="M18 16v-5a6 6 0 0 0-12 0v5l-2 2h16z"/><path d="M10 21a2 2 0 0 0 4 0"/>',
            'update'  => '<path d="M21 12a9 9 0 0 1-15.5 6.2"/><path d="M3 12A9 9 0 0 1 18.5 5.8"/><path d="M18 2v4h-4M6 22v-4h4"/>',
            'bolt'    => '<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>',
            'globe'   => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
            'book'    => '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 19V5"/>',
            'card'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6.5 16c.5-1.5 1.5-2 2.5-2s2 .5 2.5 2M14 10h4M14 13h3"/>',
            'chart'   => '<path d="M4 20V4"/><path d="M4 20h16"/><path d="M8 16v-5M12 16V8M16 16v-8"/>',
            'info'    => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="8" r=".6"/>',
            'alert'   => '<path d="M12 3L2 20h20z"/><path d="M12 10v4"/><circle cx="12" cy="17" r=".6"/>',
            'arrow'   => '<path d="M5 12h14M13 6l6 6-6 6"/>',
            'copy'    => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/>',
            'bug'     => '<rect x="8" y="8" width="8" height="11" rx="4"/><path d="M12 8V5M9 5l3 2 3-2M4 13h4M16 13h4M5 19l3-2M19 19l-3-2"/>',
            'phone'   => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
            'edit'    => '<path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16z"/><path d="M14 6l4 4"/>',
            'camera'  => '<path d="M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13" r="3.5"/>',
            'plus'    => '<path d="M12 5v14M5 12h14"/>',
            'user'    => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
            'chat'    => '<path d="M4 5h16v11H9l-5 4z"/>',
            'back'    => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
            'trash'   => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/><path d="M10 11v6M14 11v6"/>',
        ];
    }

    /** An inline icon. Unknown names give an empty string. */
    public static function icon(string $name): string
    {
        $paths = self::icon_paths();

        if (!isset($paths[$name])) {
            return '';
        }

        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . $paths[$name]
            . '</svg>';
    }

    // ------------------------------------------------------------------
    // Pieces
    // ------------------------------------------------------------------

    /**
     * Opens a screen: WordPress's .wrap, the .ypwr wrapper and the gradient
     * banner. Close with close_page(). The hidden rule after the banner is
     * where WordPress drops its notices, so they never land inside it.
     *
     * @param list<array{label: string, url: string}> $links Small pill links on the right of the banner.
     * @param list<string>                            $chips Already-escaped chips shown under the subtitle.
     */
    public static function open_page(string $title, string $subtitle, string $icon, array $links = [], array $chips = [], string $eyebrow = 'YourPWR'): void
    {
        echo '<div class="wrap"><div class="ypwr">';
        echo '<header class="ypwr-hero"><div class="ypwr-hero-main">';
        YourPWR_Output::html('<span class="ypwr-hero-ico">' . self::icon($icon) . '</span>');
        echo '<div><span class="ypwr-eyebrow">' . esc_html($eyebrow) . '</span>';
        echo '<h1>' . esc_html($title) . '</h1>';

        if ($subtitle !== '') {
            echo '<p>' . esc_html($subtitle) . '</p>';
        }

        if ($chips !== []) {
            YourPWR_Output::html('<p class="ypwr-hero-chips">' . implode(' ', $chips) . '</p>');
        }

        echo '</div></div>';

        if ($links !== []) {
            echo '<nav class="ypwr-hero-links" aria-label="Quick links">';

            foreach ($links as $link) {
                echo '<a href="' . esc_url($link['url']) . '">' . esc_html($link['label']) . '</a>';
            }

            echo '</nav>';
        }

        echo '</header><hr class="wp-header-end">';

        // The guided set-up card, only on the screens the Home checklist links to.
        if (class_exists('YourPWR_Setup_Guide')) {
            YourPWR_Setup_Guide::render();
        }
    }

    public static function close_page(): void
    {
        echo '</div></div>';
    }

    /** A small rounded label. $tone: on, ok, off, pro, attn or soft. Returns escaped HTML. */
    public static function chip(string $text, string $tone = ''): string
    {
        $tone = in_array($tone, ['on', 'ok', 'off', 'pro', 'attn', 'soft'], true) ? ' is-' . $tone : '';

        return '<span class="ypwr-chip' . $tone . '">' . esc_html($text) . '</span>';
    }

    /**
     * The "Pro" label that sits beside a Pro-only setting. Empty where the
     * edition has no Lite/Pro split. Returns escaped HTML.
     */
    public static function pro_chip(): string
    {

        return '';
    }

    /**
     * Pill tabs. Each tab names a panel; the script shows one panel at a
     * time and keeps the arrow keys working. Without JavaScript the tab row
     * is hidden and every panel is shown one after another under its title.
     *
     * @param list<array{id: string, label: string, icon: string}> $tabs
     */
    public static function tabs(array $tabs, string $label = 'Sections'): void
    {
        echo '<div class="ypwr-nav" role="tablist" aria-label="' . esc_attr($label) . '">';

        foreach ($tabs as $i => $tab) {
            $id = sanitize_key($tab['id']);
            echo '<button type="button" role="tab" class="ypwr-tab' . ($i === 0 ? ' is-active' : '') . '" id="ypwr-tab-' . esc_attr($id) . '" aria-controls="ypwr-panel-' . esc_attr($id) . '" aria-selected="' . ($i === 0 ? 'true' : 'false') . '" tabindex="' . ($i === 0 ? '0' : '-1') . '" data-ypwr-tab="' . esc_attr($id) . '">';
            YourPWR_Output::html(self::icon($tab['icon']) . '<span>' . esc_html($tab['label']) . '</span></button>');
        }

        echo '</div>';
    }

    public static function panel_open(string $id, string $title, bool $first = false): void
    {
        $id = sanitize_key($id);
        echo '<section class="ypwr-panel' . ($first ? ' is-active' : '') . '" id="ypwr-panel-' . esc_attr($id) . '" role="tabpanel" aria-labelledby="ypwr-tab-' . esc_attr($id) . '" tabindex="-1">';
        echo '<h2 class="ypwr-panel-title">' . esc_html($title) . '</h2>';
    }

    public static function panel_close(): void
    {
        echo '</section>';
    }

    /**
     * Opens a card. $headExtra is already-escaped HTML (usually a chip)
     * placed beside the heading.
     */
    public static function card_open(string $title, string $icon = '', string $sub = '', string $headExtra = '', string $class = ''): void
    {
        echo '<div class="ypwr-card' . ($class !== '' ? ' ' . esc_attr($class) : '') . '">';

        if ($title === '') {
            return;
        }

        echo '<div class="ypwr-card-head">';

        if ($icon !== '') {
            YourPWR_Output::html('<span class="ypwr-card-ico">' . self::icon($icon) . '</span>');
        }

        YourPWR_Output::html('<div><h2>' . esc_html($title) . ($headExtra !== '' ? ' ' . $headExtra : '') . '</h2>');

        if ($sub !== '') {
            echo '<p class="ypwr-sub">' . esc_html($sub) . '</p>';
        }

        echo '</div></div>';
    }

    public static function card_close(): void
    {
        echo '</div>';
    }

    /**
     * A banner (trial, Lite, warning). $html is already-escaped markup.
     */
    public static function banner(string $html, bool $warn = false, string $icon = ''): void
    {
        $icon = $icon !== '' ? $icon : ($warn ? 'alert' : 'info');
        echo '<div class="ypwr-banner' . ($warn ? ' is-warn' : '') . '" role="' . ($warn ? 'alert' : 'note') . '">';
        YourPWR_Output::html('<span class="ypwr-banner-ico">' . self::icon($icon) . '</span><div>' . $html . '</div></div>');
    }

    /**
     * A link tile (an icon, a figure and a label). $hot draws attention to
     * something that needs doing.
     */
    public static function tile(string $url, string $icon, string $figure, string $label, bool $hot = false, string $target = ''): string
    {
        return '<a class="ypwr-tile' . ($hot ? ' is-hot' : '') . '" href="' . esc_url($url) . '"' . ($target === '_blank' ? ' target="_blank" rel="noopener"' : '') . '>'
            . '<span class="ypwr-tile-ico">' . self::icon($icon) . '</span>'
            . '<span class="ypwr-tile-n">' . esc_html($figure) . '</span>'
            . '<span class="ypwr-tile-l">' . esc_html($label) . '</span></a>';
    }

    /** A pill button or link. $ghost gives the outlined style. Returns escaped HTML. */
    public static function button(string $label, string $url, bool $ghost = false, string $target = ''): string
    {
        return '<a class="ypwr-btn' . ($ghost ? ' is-ghost' : '') . '" href="' . esc_url($url) . '"' . ($target === '_blank' ? ' target="_blank" rel="noopener"' : '') . '>' . esc_html($label) . '</a>';
    }

    /** A progress bar with an accessible value. */
    public static function progress(int $done, int $total, string $label): void
    {
        $pct = $total > 0 ? (int) round(($done / $total) * 100) : 0;
        echo '<div class="ypwr-progress-line"><span>' . esc_html($label) . '</span><small>' . esc_html($done . ' of ' . $total) . '</small></div>';
        echo '<div class="ypwr-progress" role="progressbar" aria-valuemin="0" aria-valuemax="' . (int) $total . '" aria-valuenow="' . (int) $done . '" aria-label="' . esc_attr($label) . '"><span style="width:' . (int) $pct . '%"></span></div>';
    }

    /**
     * One set-up step card. $actionsHtml is already-escaped markup (buttons).
     *
     * @param bool $next Whether this is the step to do next (drawn with a ring).
     */
    public static function step(int $number, string $title, string $text, bool $done, bool $next, string $actionsHtml = '', string $textHtml = ''): void
    {
        echo '<li class="ypwr-step' . ($done ? ' is-done' : '') . ($next ? ' is-next' : '') . '">';
        YourPWR_Output::html('<span class="ypwr-step-n" aria-hidden="true">' . ($done ? self::icon('check') : (int) $number) . '</span>');
        YourPWR_Output::html('<h3>' . esc_html($title) . ' ' . ($done ? self::chip('Done', 'ok') : ($next ? self::chip('Next', 'attn') : '')) . '</h3>');
        YourPWR_Output::html('<p>' . ($textHtml !== '' ? $textHtml : esc_html($text)) . '</p>');

        if ($actionsHtml !== '') {
            YourPWR_Output::html('<div class="ypwr-step-actions">' . $actionsHtml . '</div>');
        }

        echo '</li>';
    }

    /**
     * A "More detail" expander for the longer explanation behind a setting.
     * $html is already-escaped markup.
     */
    public static function more(string $html, string $summary = 'More detail'): string
    {
        return '<details class="ypwr-more"><summary>' . esc_html($summary) . '</summary><div class="ypwr-more-body">' . $html . '</div></details>';
    }

    /**
     * A copy-to-clipboard row: a read-only box and a button. The script
     * does the copying; without JavaScript the box can still be selected.
     */
    public static function copy_box(string $id, string $value, string $label): string
    {
        $id = sanitize_html_class($id);

        return '<div class="ypwr-copy">'
            . '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . '<input type="text" readonly id="' . esc_attr($id) . '" value="' . esc_attr($value) . '" onfocus="this.select()">'
            . '<button type="button" class="ypwr-btn is-ghost" data-ypwr-copy="' . esc_attr($id) . '">Copy</button></div>';
    }
}
