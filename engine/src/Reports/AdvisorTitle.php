<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What this site calls its advisors (Nov 2026).
 *
 * "Wellness Advisor" is the default, but a nutritionist, personal trainer or life coach
 * does not want their own prospects reading about their "Wellness Advisor". The site
 * administrator can rename the title in Settings, and every place that used to say
 * "Wellness Advisor" (the report, the PDF, the emails and the admin screens) reads it
 * from here instead.
 *
 * Only words the reader sees go through this class. The WordPress role, the post types,
 * stored keys and every class or function name keep their original identifiers, so
 * renaming the title never touches saved data.
 *
 * The engine also runs outside WordPress (tests and previews). There is no site option
 * then, so the default is used unless a test sets one with override().
 */
final class AdvisorTitle
{
    public const OPTION = 'yourpwr_advisor_title';
    public const DEFAULT = 'Wellness Advisor';
    public const MAX_LENGTH = 30;
    /** Set to '1' when the site owner has confirmed they hold the qualification a protected title implies. */
    public const OPTION_ATTESTED = 'yourpwr_advisor_title_attested';

    /** @var string|null Test and preview override; null means use the site option. */
    private static ?string $override = null;

    /**
     * Cleans a typed title: no markup, single spaces, at most 30 characters, and the
     * default when nothing usable is left.
     */
    public static function sanitise($raw): string
    {
        $text = is_scalar($raw) ? (string) $raw : '';
        $text = (string) preg_replace('/<[^>]*>?/', '', $text);
        // Characters that could break out of markup or an attribute wherever the title lands.
        $text = str_replace(['<', '>', '"', '\\'], '', $text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (function_exists('mb_substr')) {
            $text = trim(mb_substr($text, 0, self::MAX_LENGTH));
        } else {
            $text = trim(substr($text, 0, self::MAX_LENGTH));
        }

        return $text !== '' ? $text : self::DEFAULT;
    }

    /**
     * Titles that are protected by law or by a register in the UK (dietitian is a protected
     * title under HCPC rules, "Registered Nutritionist" under the UKVRN, and RD, RDN, RNutr
     * and ANutr are registration marks). Using one without the qualification can be an offence,
     * so Settings asks the site owner to confirm before it saves one.
     *
     * Returns the matched term (for the warning text), or null when the title is not protected.
     */
    public static function protectedMatch(string $title): ?string
    {
        $text = strtolower($title);
        $patterns = [
            'dietitian' => '/\bdieti[ct]ian/',
            'dietetic' => '/\bdietetic/',
            'registered nutritionist' => '/\bregistered\s+(nutritionist|nutrition|dietitian|dietician)/',
            'RD / RDN' => '/(?<![a-z])rdn?(?![a-z])/',
            'RNutr / ANutr' => '/(?<![a-z])[ra]nutr(?![a-z])/',
            'HCPC registered' => '/\bhcpc\b/',
        ];

        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $name;
            }
        }

        return null;
    }

    /** The saved title, e.g. "Nutritionist". */
    public static function get(): string
    {
        if (self::$override !== null) {
            return self::$override;
        }

        if (function_exists('get_option')) {
            return self::sanitise(get_option(self::OPTION, self::DEFAULT));
        }

        return self::DEFAULT;
    }

    /** "Nutritionist" => "your Nutritionist". */
    public static function your(): string
    {
        return 'your ' . self::get();
    }

    /** "Nutritionist" => "Your Nutritionist" (start of a sentence or a heading). */
    public static function yourCap(): string
    {
        return 'Your ' . self::get();
    }

    /** "Nutritionist" => "a Nutritionist"; "Advisor" => "an Advisor". */
    public static function a(): string
    {
        return self::article(self::get()) . ' ' . self::get();
    }

    /** Same as a() with a capital, for the start of a sentence. */
    public static function aCap(): string
    {
        return ucfirst(self::a());
    }

    /** "Nutritionist" => "Nutritionists"; "Life Coach" => "Life Coaches". */
    public static function plural(): string
    {
        return self::pluralise(self::get());
    }

    /** Lower-case plural for running text: "nutritionists". */
    public static function pluralLower(): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(self::plural()) : strtolower(self::plural());
    }

    /** Lower-case singular for running text: "nutritionist". */
    public static function lower(): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(self::get()) : strtolower(self::get());
    }

    /** HTML-safe title for report and PDF markup. */
    public static function html(): string
    {
        return htmlspecialchars(self::get(), ENT_QUOTES);
    }

    public static function article(string $title): string
    {
        $first = strtolower((string) preg_replace('/^[^A-Za-z]+/', '', $title));
        if ($first === '') {
            return 'a';
        }

        // Vowel letters that start with a consonant sound, and the reverse.
        if (preg_match('/^(uni|use|usu|eu|one|once)/', $first) === 1) {
            return 'a';
        }
        if (preg_match('/^(hour|honest|honour|heir)/', $first) === 1) {
            return 'an';
        }

        return strpos('aeiou', $first[0]) !== false ? 'an' : 'a';
    }

    public static function pluralise(string $title): string
    {
        $lower = strtolower($title);
        $last = substr($lower, -1);

        if (preg_match('/(s|x|z|ch|sh)$/', $lower) === 1) {
            // Already ends in "s" ("Wellness Guides" is fine, but "Chiropractics" is not
            // ours to guess): leave a final "s" alone, add "es" to the rest.
            return $last === 's' && substr($lower, -2) !== 'ss' ? $title : $title . 'es';
        }
        if (preg_match('/[^aeiou]y$/', $lower) === 1) {
            return substr($title, 0, -1) . 'ies';
        }

        return $title . 's';
    }

    /** For tests and previews only. Pass null to go back to the site option. */
    public static function override(?string $title): void
    {
        self::$override = $title === null ? null : self::sanitise($title);
    }
}
