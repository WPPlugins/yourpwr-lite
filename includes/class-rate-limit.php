<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A small per-visitor limit for the public routes that write something.
 *
 * It counts requests from one visitor address inside a time window, using a WordPress
 * transient. The address is never stored: only a salted hash of it is part of the
 * transient's name, and the count expires by itself when the window ends.
 */
final class YourPWR_Rate_Limit
{
    /**
     * True while this visitor has made fewer than $max requests to $bucket inside the
     * window, and counts this one. False once the limit is reached.
     */
    public static function allow(string $bucket, int $max, int $window): bool
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $key = 'yourpwr_rl_' . md5($bucket . '|' . $ip . wp_salt());
        $count = (int) get_transient($key);

        if ($count >= $max) {
            return false;
        }

        set_transient($key, $count + 1, $window);

        return true;
    }
}
