<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What this site calls the people its advisors look after (Nov 2026).
 *
 * A nutrition clinic says "clients", a physiotherapist or GP-led practice says "patients", a gym says
 * "members". The word is only ever shown: the stored stage key stays "client", so changing the word
 * never touches saved data. Everything the advisor reads in the hub (the Clients tab, the Make a client
 * button, the statistics) goes through here.
 */
final class YourPWR_Client_Word
{
    public const OPTION = 'yourpwr_client_word';
    public const DEFAULT = 'Client';
    public const MAX_LENGTH = 20;

    /** @var list<string> the words offered in Settings (a site can also type its own) */
    public const PRESETS = ['Client', 'Patient', 'Member', 'Athlete', 'Customer', 'Student'];

    /** @var string|null test and preview override */
    private static ?string $override = null;

    /** A typed word, cleaned: no markup, one word or short phrase, at most 20 characters. */
    public static function sanitise($raw): string
    {
        $text = is_scalar($raw) ? (string) $raw : '';
        $text = (string) preg_replace('/<[^>]*>?/', '', $text);
        $text = str_replace(['<', '>', '"', '\\'], '', $text);
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $text = function_exists('mb_substr') ? trim(mb_substr($text, 0, self::MAX_LENGTH)) : trim(substr($text, 0, self::MAX_LENGTH));

        return $text !== '' ? $text : self::DEFAULT;
    }

    /** "Client" */
    public static function get(): string
    {
        if (self::$override !== null) {
            return self::$override;
        }

        return function_exists('get_option') ? self::sanitise(get_option(self::OPTION, self::DEFAULT)) : self::DEFAULT;
    }

    /** "Clients" */
    public static function plural(): string
    {
        $word = self::get();
        $lower = strtolower($word);

        if (preg_match('/(s|x|z|ch|sh)$/', $lower) === 1) {
            return substr($lower, -1) === 's' && substr($lower, -2) !== 'ss' ? $word : $word . 'es';
        }

        if (preg_match('/[^aeiou]y$/', $lower) === 1) {
            return substr($word, 0, -1) . 'ies';
        }

        return $word . 's';
    }

    /** "client", for running text. */
    public static function lower(): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(self::get()) : strtolower(self::get());
    }

    /** "clients", for running text. */
    public static function pluralLower(): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(self::plural()) : strtolower(self::plural());
    }

    /** For tests and previews only. Pass null to go back to the site option. */
    public static function override(?string $word): void
    {
        self::$override = $word === null ? null : self::sanitise($word);
    }
}
