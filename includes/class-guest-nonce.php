<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Nonces for the forms that visitors who are not signed in send: the card's share form, the "delete my details"
 * page, the guide's request form and the guide's delete page (the quiz keeps its own, in YourPWR_Quiz_Controller).
 *
 * WordPress makes a nonce from the visitor's user id. For someone who is not signed in, a plugin may give them an
 * id of their own through the `nonce_user_logged_out` filter (WooCommerce does, once it has started a shopping
 * session for the visitor). If that id appears between the page being shown and the form being sent, the nonce no
 * longer matches and the visitor is turned away for no reason. So for these forms only, a visitor who is not signed
 * in is always the plain, unnamed visitor (id 0), both when the nonce is made and when it is checked. A signed-in
 * user is never affected, and no other nonce is touched.
 *
 * Each handler still verifies its own nonce, in its own function, before it reads anything that was posted.
 */
final class YourPWR_Guest_Nonce
{
    /** The nonce actions this class keeps steady for visitors who are not signed in. */
    public const ACTIONS = ['yourpwr_card_share', 'yourpwr_delete_data', 'yourpwr_guide_send', 'yourpwr_guide_delete'];

    public static function register(): void
    {
        add_filter('nonce_user_logged_out', [self::class, 'plain_visitor_uid'], PHP_INT_MAX, 2);
    }

    /**
     * @param int|string $uid
     * @param int|string $action
     * @return int|string
     */
    public static function plain_visitor_uid($uid, $action = '')
    {
        return in_array($action, self::ACTIONS, true) ? 0 : $uid;
    }

    /** A hidden form field carrying a fresh nonce for $action. */
    public static function field(string $name, string $action): string
    {
        return '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }
}
