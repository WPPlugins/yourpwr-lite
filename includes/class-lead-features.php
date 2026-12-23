<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which prospect follow-up features are live for a given Wellness Advisor
 * (7 Oct 2026). One rule everywhere: the site switch is on (YourPWR_Settings, all
 * on by default) AND the advisor hasn't switched it off on their profile AND
 * the advisor has a way for it to work (an email address to alert, a contact
 * route to nudge towards).
 *
 * Features: lead list, booking nudge, request-a-call form.
 *
 * Takes the consultant array YourPWR_Wellness_Advisor::find_by_id() returns.
 */
class YourPWR_Lead_Features
{



    /** The in-report "request a call" form. Needs an email to deliver the request to. */
    public static function request_call_active(?array $consultant): bool
    {
        return self::usable($consultant)
            && YourPWR_Settings::request_call_enabled()
            && empty($consultant['requestCallOff'])
            && trim((string) ($consultant['email'] ?? '')) !== '';
    }

    /**
     * An advisor who is actually active (on a Lite site only the one included
     * advisor is), so nothing is sent on behalf of one who isn't.
     */
    private static function usable(?array $consultant): bool
    {
        return $consultant !== null
            && isset($consultant['id'])
            && YourPWR_Wellness_Advisor::is_active_advisor((int) $consultant['id']);
    }
}
