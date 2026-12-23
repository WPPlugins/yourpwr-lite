<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Making sense of your options" (7 Oct 2026): a short, generic card just below
 * "Your Top Priority Foods". Same message for every person, and it never names a
 * product, supplement or nutrient (Simon's call: anything product-specific
 * creates compliance problems). It points the reader at their Wellness Advisor.
 *
 * The plugin sets $reportData['optionsSection'] only when the site has switched
 * the section on and this advisor hasn't opted out; the standalone engine never
 * sets it, so there it renders nothing. Needs an advisor to point to, so a
 * report without one shows nothing either.
 *
 * Shape: ['headline' => string, 'body' => string]
 */
final class OptionsCard
{
    public static function render(array $reportData): string
    {
        $section = $reportData['optionsSection'] ?? null;
        $consultant = $reportData['consultant'] ?? null;

        if (!is_array($section) || !is_array($consultant) || empty($consultant['name'])) {
            return '';
        }

        $headline = trim((string) ($section['headline'] ?? ''));
        $body = trim((string) ($section['body'] ?? ''));

        if ($headline === '' || $body === '') {
            return '';
        }

        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);

        $html = '<section class="pwb-options-card">'
            . '<div class="pwb-options-kicker">Your options</div>'
            . '<h2 class="pwb-options-title">' . $e($headline) . '</h2>'
            . '<p class="pwb-options-text">' . nl2br($e($body), false) . '</p>';


        // Lead with the advisor's contact routes (up to two); their own link follows.
        $buttons = '';
        $actions = AdvisorContact::actions($consultant, (string) ($reportData['reportUrl'] ?? ''));
        foreach (array_slice($actions, 0, 2) as $i => $action) {
            $buttons .= '<a class="ap-btn ' . ($i === 0 ? 'ap-btn--primary' : 'ap-btn--secondary') . '" href="' . $e($action['href']) . '"'
                . (!empty($action['external']) ? ' target="_blank" rel="noopener"' : '') . '>'
                . $e($action['label']) . '</a>';
        }


        if ($buttons !== '') {
            $html .= '<div class="pwb-options-actions">' . $buttons . '</div>';
        }

        return $html . '</section>';
    }
}
