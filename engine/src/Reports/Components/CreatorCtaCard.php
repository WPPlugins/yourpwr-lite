<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

use YourPWR\Reports\ReportStyle;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Creator style's closing card: "What to do next" with the site's one button (Nov 2026).
 *
 * The Creator style replaces the advisor's call form with a single call to action in the site's
 * own words, pointing at the site's own link (see ReportStyle::cta()). It renders nothing when no
 * link has been set, because a button that goes nowhere is worse than none.
 *
 * It sits where the call form sits in the other styles, so it is the last prompt a reader
 * reaches, and the same button is offered at the top of the report (MastheadSection).
 * Escaping is htmlspecialchars, not esc_*, because this class also runs in the standalone engine.
 */
final class CreatorCtaCard
{
    public const ANCHOR = 'next-step';

    public static function button(string $class = 'ap-btn ap-btn--primary'): string
    {
        $cta = ReportStyle::cta();
        if ($cta === null) {
            return '';
        }

        return '<a class="' . htmlspecialchars($class, ENT_QUOTES) . '" href="' . htmlspecialchars($cta['url'], ENT_QUOTES)
            . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($cta['text'], ENT_QUOTES) . '</a>';
    }

    public static function render(): string
    {
        $button = self::button();
        if ($button === '') {
            return '';
        }

        return '
<section class="pwb-call-card pwb-cta-card" id="' . self::ANCHOR . '">
    <div class="pwb-call-kicker">' . ReportStyle::text('call.kicker') . '</div>
    <p class="pwb-cta-action">' . $button . '</p>
</section>';
    }
}
