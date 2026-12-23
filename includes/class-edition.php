<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which edition of the plugin this is.
 *
 * YourPWR Lite is always the general edition: it recommends foods, never products, and
 * links to no shop. Several screens ask this class so that the code they share with the
 * full plugin stays in one place, and in Lite every answer is fixed.
 */
class YourPWR_Edition
{
    public const GENERIC = 'generic';

    public static function current(): string
    {
        return self::GENERIC;
    }

    /** An advisor's prospect code is a stored code with its own editing field. */
    public static function code_is_login(): bool
    {
        return false;
    }

    /** The plugin draws and saves the advisor's social links itself. */
    public static function acf_owns_social_fields(): bool
    {
        return false;
    }

    /** No product, pack or shop recommendations anywhere. */
    public static function has_products(): bool
    {
        return false;
    }
}
