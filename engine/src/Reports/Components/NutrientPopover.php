<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

use YourPWR\Reports\NutrientSignal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A vitamin/mineral's info popover — the same <details class=
 * "mechanism-popover"> pattern MechanismPopover uses for mechanism
 * evidence pills (same CSS, no new styles: .mechanism-popover/
 * .mechanism-card/.mechanism-evidence/.tag-evidence-toggle/
 * .pwb-evidence-lib-citations*), adapted to a vitamin/mineral's own
 * content shape — plainEnglish, food sources and a deficiency signal,
 * rather than a mechanism's guardrail.
 *
 * Originally a private method on DashboardSection (task 105, 30 Sep
 * 2026); extracted here once the new Vitamins & Minerals section
 * (VitaminMineralSection) needed the exact same popover behind a third
 * kind of trigger, so all three surfaces (Top Takeaways hero cards, the
 * Full-Detail Top Nutrients bar list, and the new section's own cards)
 * share one implementation rather than three copies.
 *
 * $triggerHtml is whatever the calling surface wants as the clickable
 * summary (an info icon, a small tag, a "Learn more" link) so the same
 * popover body can sit behind different triggers in different places
 * without duplicating the popover markup itself. Falls back to
 * returning $triggerHtml completely unwrapped when the nutrient has no
 * name or no content worth showing, rather than an empty/useless
 * popover.
 */
class NutrientPopover
{
    public static function render(array $nutrient, string $triggerHtml): string
    {
        $name = htmlspecialchars($nutrient['name'] ?? '');

        if ($name === '') {
            return $triggerHtml;
        }

        $plainEnglish = trim($nutrient['plainEnglish'] ?? '');
        $foodSources = trim($nutrient['foodSources'] ?? '');
        $evidence = trim($nutrient['evidence'] ?? '');
        $evidenceSource = trim($nutrient['evidenceSource'] ?? '');

        $bodyHtml = '';

        if ($plainEnglish !== '') {
            $bodyHtml .= '<p>' . htmlspecialchars($plainEnglish) . '</p>';
        }

        if ($foodSources !== '') {
            $bodyHtml .= '<p><strong>Food sources:</strong> ' . htmlspecialchars($foodSources) . '</p>';
        }

        $bodyHtml .= NutrientSignal::html($nutrient);

        $citationItems = '';
        foreach ($nutrient['citations'] ?? [] as $citation) {
            $citationTitle = htmlspecialchars($citation['title'] ?? '');
            $citationUrl = htmlspecialchars($citation['url'] ?? '');

            if ($citationTitle === '' || $citationUrl === '') {
                continue;
            }

            $citationMeta = trim(($citation['publication'] ?? '') . (!empty($citation['year']) ? ' (' . (int) $citation['year'] . ')' : ''));

            $citationItems .= '
                    <li class="pwb-evidence-lib-citation">
                        <a href="' . $citationUrl . '" target="_blank" rel="noopener noreferrer">' . $citationTitle . '</a>'
                        . ($citationMeta !== '' ? '<span class="pwb-evidence-lib-citation-meta"> — ' . htmlspecialchars($citationMeta) . '</span>' : '')
                        . '</li>';
        }

        $citationsHtml = $citationItems !== ''
            ? '
                <div class="pwb-evidence-lib-citations">
                    <p class="pwb-evidence-lib-citations-label">Sources</p>
                    <ul class="pwb-evidence-lib-citations-list">' . $citationItems . '</ul>
                </div>'
            : '';

        if ($bodyHtml === '' && $citationsHtml === '') {
            return $triggerHtml;
        }

        $evidenceHtml = $evidence !== ''
            ? '<p class="mechanism-evidence">Research strength: ' . htmlspecialchars($evidence) . ($evidenceSource !== '' ? ' — Draws on: ' . htmlspecialchars($evidenceSource) : '') . '</p>'
            : '';

        return '
                    <details class="mechanism-popover">
                        <summary class="tag-evidence-toggle">' . $triggerHtml . '</summary>
                        <div class="mechanism-card">
                            <h5>' . $name . '</h5>
                            ' . $evidenceHtml . $bodyHtml . $citationsHtml . '
                        </div>
                    </details>';
    }
}
