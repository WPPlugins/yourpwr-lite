<?php

declare(strict_types=1);

use YourPWR\Reports\IconLibrary;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/trait-guide-pages.php';

/**
 * The short guide ("Top Tips for Better Sleep" and any later guide) as a web page.
 *
 * YourPWR Lite makes no PDFs. A person who asks for a guide is emailed a link, and the
 * link opens this page. The page layout itself lives in YourPWR_Guide_Pages; this class only
 * adds the small helpers it draws with (the page header band, its icon and the stylesheet).
 */
class YourPWR_Guide_Document
{
    use YourPWR_Guide_Pages;

    /**
     * One small hand-drawn line icon per section, 24x24, stroke drawn in
     * whatever colour heroIconBadgeDataUri() is asked for — not
     * IconLibrary::render(), which only covers the web report's own
     * per-body-system/food/goal icon set (see IconLibrary's own
     * docblock), not this document's section identities.
     */
    private static function heroIconMarkup(string $key): string
    {
        return match ($key) {
            'contents' => '<circle cx="4" cy="6" r="1" fill="currentColor" stroke="none"/><line x1="9" y1="6" x2="21" y2="6"/><circle cx="4" cy="12" r="1" fill="currentColor" stroke="none"/><line x1="9" y1="12" x2="21" y2="12"/><circle cx="4" cy="18" r="1" fill="currentColor" stroke="none"/><line x1="9" y1="18" x2="21" y2="18"/>',
            'intro' => '<path d="M12 6c-2-1.5-5-2-8-1v13c3-1 6-.5 8 1 2-1.5 5-2 8-1V5c-3-1-6-.5-8 1z"/><line x1="12" y1="6" x2="12" y2="19"/>',
            'highlights' => '<line x1="5" y1="20" x2="5" y2="12"/><line x1="12" y1="20" x2="12" y2="6"/><line x1="19" y1="20" x2="19" y2="15"/>',
            'deepdive' => '<circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="0.5" fill="currentColor"/>',
            'journey' => '<path d="M4 18c3 0 3-5 6-5s3 5 6 5 3-9 6-9"/><circle cx="4" cy="18" r="1.4" fill="currentColor" stroke="none"/><circle cx="20" cy="9" r="1.4" fill="currentColor" stroke="none"/>',
            'tryweek' => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 12l2.5 2.5L16 9"/>',
            'recommendation' => '<path d="M6 8h12l-1 12H7L6 8z"/><path d="M9 8a3 3 0 0 1 6 0"/>',
            'evidence' => '<path d="M9 3h6M10 3v6l-5 9a1.5 1.5 0 0 0 1.3 2.2h11.4A1.5 1.5 0 0 0 19 18l-5-9V3"/>',
            'foods' => '<path d="M12 9.2c-3.1-2.4-7.3-1-8.3 3.1-1 4.3 2.3 8.7 5.3 8.7 1 0 1.6-.5 3-.5s2 .5 3 .5c3 0 6.3-4.4 5.3-8.7-1-4.1-5.2-5.5-8.3-3.1z"/><path d="M12 9.2V5"/><path d="M12 5.2c1.5-1.7 3.8-1.4 3.8-1.4"/>',
            // Same tilted two-tone capsule as engine/src/Reports/IconLibrary.php's
            // own 'VITAMIN' icon (30 Sep 2026) — kept as a literal copy
            // rather than a shared reference since this file's icons are
            // hand-typed inline path strings, same pattern every other
            // case in this match() already follows.
            'vitamins' => '<g transform="rotate(-35 12 12)"><rect x="5" y="9" width="14" height="6" rx="3"/><line x1="12" y1="9" x2="12" y2="15"/></g>',
            // Half-dial gauge for the PWR Score page.
            'score' => '<path d="M4 17a8 8 0 0 1 16 0"/><line x1="12" y1="17" x2="16" y2="11"/><circle cx="12" cy="17" r="1.2" fill="currentColor" stroke="none"/>',
            'closing' => '<path d="M12 20s-7-4.5-9.5-9A5 5 0 0 1 12 6a5 5 0 0 1 9.5 5c-2.5 4.5-9.5 9-9.5 9z"/>',
            // A speech-bubble-with-a-list glyph for the Wellness Advisor
            // Briefing page — see renderAdvisorBriefingPage()'s own
            // docblock. Deliberately distinct from 'highlights' (plain bar
            // chart) since this page isn't a data summary, it's a
            // conversation-prep tool.
            'briefing' => '<path d="M4 5h16v10H9l-4 4V5z"/><line x1="8" y1="9" x2="16" y2="9"/><line x1="8" y1="12.5" x2="13" y2="12.5"/>',
            default => '',
        };
    }

    private static function heroIconBadgeDataUri(string $key, string $iconColor, string $borderColor): ?string
    {
        $inner = self::heroIconMarkup($key);

        if ($inner === '') {
            return null;
        }

        $size = 52;
        $iconSize = 24;
        $offset = (int) round(($size - $iconSize) / 2);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" width="' . $size . '" height="' . $size . '">'
            . '<circle cx="' . ($size / 2) . '" cy="' . ($size / 2) . '" r="' . ($size / 2 - 1) . '" fill="#ffffff" stroke="' . $borderColor . '" stroke-width="1"/>'
            . '<g transform="translate(' . $offset . ',' . $offset . ')"><svg width="' . $iconSize . '" height="' . $iconSize . '" viewBox="0 0 24 24" fill="none" stroke="' . $iconColor . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $inner . '</svg></g>'
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Every page from Contents onward opens with one of these — a kicker,
     * a title, and a small icon badge, on a tinted background. Green (the
     * report's one established brand colour) for every page except Try
     * This Week, which deliberately borrows the same warm terracotta
     * already used for food chips/pinned-product accents elsewhere in
     * this file, so the one page that's a call to action reads as
     * visually distinct from the more clinical pages around it.
     *
     * The tint is a CSS linear-gradient (the same background-image
     * mechanism this file's own pre-existing `.masthead` rule already
     * used successfully — a real flat colour wash on a table would work
     * identically, the gradient is purely a nicety), NOT the earlier
     * flat-colour-plus-wavy-lines SVG background image this method
     * started with: that never actually rendered at all. A background
     * image built from a base64 SVG data: URI — on a <table> or a <div>,
     * inline style or CSS class, scaled or at native size, it made no
     * difference — silently produced nothing (Dompdf drew the element's
     * border and text but skipped the image entirely), while the exact
     * same data: URI used as a genuine <img> element renders fine
     * (proven throughout this file already — see e.g. iconBadgeDataUri())
     * and a linear-gradient background-image renders fine too. Caught
     * from this file's own test render, 24 Sep 2026, right after the
     * Contents/hero-band restructure: every "hero band" page came out
     * with a plain white background and only the border-bottom visible.
     * The decorative wavy "pathway lines" motif that background image
     * used to carry is dropped rather than reworked into an <img> —
     * doing that without also being able to layer it BEHIND the kicker/
     * title text would mean absolute positioning, which this file
     * already deliberately avoids (see this class's own top-of-file
     * docblock) — so the badge icon on the right is this header's only
     * illustration now. See heroIconBadgeDataUri() for that.
     */
    private static function renderPageHero(string $kicker, string $title, string $iconKey, string $accent = 'green'): string
    {
        // A third, deliberately distinct tone for the Wellness Advisor
        // Briefing page (see renderAdvisorBriefingPage()) — a calm slate
        // blue, never used anywhere else in this document, so the one
        // page that's advisor-only and never shown to the prospect reads
        // as visibly different at a glance from both the green
        // prospect-facing pages and the terracotta "Try This Week" CTA.
        $lineColor = match ($accent) {
            'accent' => '#c2703d',
            'advisor' => '#2c5282',
            default => '#2f7d52',
        };
        $tintColor = match ($accent) {
            'accent' => '#fbeee3',
            'advisor' => '#eaf1fb',
            default => '#eef6f0',
        };
        $titleColor = match ($accent) {
            'accent' => '#8a4b26',
            'advisor' => '#1a365d',
            default => '#14532d',
        };
        $badgeBorder = match ($accent) {
            'accent' => '#f0dcc9',
            'advisor' => '#cddbf0',
            default => '#d9e2e0',
        };

        $badgeUri = self::heroIconBadgeDataUri($iconKey, $lineColor, $badgeBorder);
        $badge = $badgeUri !== null
            ? '<img src="' . $badgeUri . '" width="52" height="52" alt="">'
            : '';

        $kicker = htmlspecialchars($kicker);
        $title = htmlspecialchars($title);

        return "<table class=\"page-hero\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"background-color:{$tintColor};background-image:linear-gradient(135deg,{$tintColor} 0%,#ffffff 100%);border-bottom:3px solid {$lineColor};\">
<tr>
    <td style=\"padding:22px 44px;\">
        <div class=\"hero-kicker\" style=\"color:{$lineColor};\">{$kicker}</div>
        <div class=\"hero-title\" style=\"color:{$titleColor};\">{$title}</div>
    </td>
    <td style=\"width:76px;padding:22px 32px 22px 0;text-align:right;vertical-align:middle;\">{$badge}</td>
</tr>
</table>";
    }
}
