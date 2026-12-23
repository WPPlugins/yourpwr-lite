<?php

declare(strict_types=1);

namespace YourPWR\Recommendation;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Diet tags that exist in the data but are not offered to people for the moment.
 *
 * Nothing is deleted: the option stays in profile-fields.json, the tag stays on the foods in
 * taxonomy/foods.json, and an answer already saved with a hidden tag is still honoured. What hides is the
 * choice itself (the questionnaire, the advisor's weekly-email audience boxes), the "Not suitable for" tag
 * in the food popup and the explainer paragraph about it.
 *
 * Low-FODMAP is hidden (Nov 2026) until a dietitian has reviewed the list, because the 113 foods behind it
 * have no recorded source. To bring it back, return an empty list here or from the
 * "yourpwr_hidden_diet_tags" filter.
 */
final class HiddenDietTags
{
    /** @var string[] */
    private const HIDDEN = ['low_fodmap'];

    /**
     * @return string[]
     */
    public static function all(): array
    {
        $tags = self::HIDDEN;

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('yourpwr_hidden_diet_tags', $tags);
            $tags = is_array($filtered) ? array_values(array_map('strval', $filtered)) : $tags;
        }

        return $tags;
    }

    public static function isHidden(string $slug): bool
    {
        return in_array($slug, self::all(), true);
    }
}
