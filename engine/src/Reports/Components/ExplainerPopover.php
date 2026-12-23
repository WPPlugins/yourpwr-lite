<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

use YourPWR\Recommendation\HiddenDietTags;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Small, reusable "What does this mean?" expandable explainers — plain
 * <details>/<summary> so they work with no JS, styled as an inline text
 * link rather than the bigger pill-style toggle used by .expand-more.
 *
 * Each method is a single, hand-written source of truth for one piece of
 * explanatory copy, shared between the questionnaire (QuestionRenderer,
 * next to where a choice is made) and the report (MastheadSection, next to
 * where its effect is visible) so the wording never drifts between the two
 * places it appears.
 */
final class ExplainerPopover
{
    /**
     * Explains how declared allergies (SAF006) and dietary preferences
     * (PF020) remove foods from recommendations, plus the reasoning/
     * caveats behind the less obvious ones (low-FODMAP's serving-size
     * simplification, halal/kosher removing only the foods never permitted). Keep this in sync with FoodResolver's actual
     * behaviour and foods.json's "allergens"/"dietaryExclusions" tagging —
     * it's describing real logic, not aspirational copy.
     */
    public static function foodExclusions(string $groupName = 'food-exclusions'): string
    {
        $lowFodmap = '<strong>Low-FODMAP</strong> is more of a judgement call than the others. How much FODMAP a food contains genuinely depends on portion size, which we don&rsquo;t model yet, so we&rsquo;ve erred on the side of caution: a food is excluded if it&rsquo;s commonly a trigger at a typical serving, even where a smaller amount might be fine. The list is our own editorial guide: it is not taken from any FODMAP database and has not been clinically reviewed. Treat it as a helpful starting point rather than a clinically supervised low-FODMAP plan, and use a registered dietitian or the Monash University FODMAP Diet app for portion-by-portion ratings.';

        $paragraphs = [
            'We remove any food from your recommendations that conflicts with an allergy or dietary preference you told us about — so a peanut allergy means peanuts (and anything made from them) never appear here, even if they would otherwise be a strong match for your results.',
            '<strong>Vegetarian, vegan, pescatarian and no red meat</strong> are based on each food&rsquo;s actual animal content &mdash; vegan also removes dairy and eggs, pescatarian keeps fish but not meat or poultry.',
            '<strong>Gluten-free and dairy-free</strong> remove any food already flagged as containing gluten or milk &mdash; the same check used for allergies.',
            '<strong>Keto</strong> keeps foods that are low in net carbohydrate &mdash; carbohydrate minus fibre, judged per 100g (a little tighter for drinks and fruit, a little looser for nuts and seeds). Herbs and spices are used in such small amounts that they&rsquo;re always kept. It&rsquo;s a food-level guide, not a prescribed ketogenic plan.',
            '<strong>Paleo</strong> removes grains, beans and lentils, soya, dairy and refined seed oils, along with heavily processed alternatives made from them. Meat, fish, eggs, vegetables, fruit, nuts, seeds, potatoes and honey stay in.',
            '<strong>Halal and kosher</strong> remove the foods those traditions never permit &mdash; pork and pork products, blood, gelatine and alcohol-based foods, and for kosher also shellfish, fish without fins and scales, and animals such as rabbit and camel. We can&rsquo;t tell from a food how an animal was slaughtered or whether a product is certified, so meat and fish that is permitted stays in: buy it halal- or kosher-certified.',
        ];

        // Low-FODMAP is hidden for the moment (see HiddenDietTags), so its paragraph goes with it.
        if (!HiddenDietTags::isHidden('low_fodmap')) {
            array_splice($paragraphs, 3, 0, [rtrim(trim($lowFodmap), ',')]);
        }

        $body = '';

        foreach ($paragraphs as $paragraph) {
            // Content is hand-authored above, not user/request data, so the
            // inline <strong>/&mdash; markup is intentional and safe as-is.
            $body .= '<p>' . $paragraph . '</p>';
        }

        return '
        <details class="explainer-popover" name="' . htmlspecialchars($groupName) . '">
            <summary class="explainer-toggle">What does this mean? <span class="expand-chevron">&#9662;</span></summary>
            <div class="explainer-body">
                <h5>How we choose your foods</h5>
                ' . $body . '
            </div>
        </details>';
    }
}
