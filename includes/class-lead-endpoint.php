<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The REST routes behind prospect follow-up (7 Oct 2026):
 *
 *   POST /yourpwr/v1/lead-action   a prospect's browser reports that the report
 *                              was opened, or a contact button tapped
 *   POST /yourpwr/v1/call-request  the "Request a call" form
 *   POST /yourpwr/v1/lead-status   a logged-in advisor changes a prospect's status
 *   POST /yourpwr/v1/guide-signup-status
 *                              a logged-in advisor marks a guide sign-up (who
 *                              ticked the contact box) New or Contacted
 *
 * The first two are public, like the other report endpoints (a prospect is
 * never logged in), and are protected the same way as YourPWR_Weekly_Optin_Endpoint:
 * the 32-character report guid is the capability, the advisor is always worked
 * out server-side from the report (never from the request), the action and
 * time choice are checked against fixed whitelists, free text is length-capped
 * and sanitised, and each route is rate-limited. The status route needs a
 * logged-in advisor and WordPress's own REST nonce.
 */
class YourPWR_Lead_Endpoint
{
    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void
    {
        register_rest_route('yourpwr/v1', '/lead-action', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_action'],
            'permission_callback' => '__return_true',
            'args'                => [
                'guid'   => ['required' => true, 'type' => 'string'],
                'action' => ['required' => true, 'type' => 'string'],
            ],
        ]);

        register_rest_route('yourpwr/v1', '/call-request', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_call_request'],
            'permission_callback' => '__return_true',
            'args'                => [
                'guid'  => ['required' => true, 'type' => 'string'],
                'phone' => ['required' => true, 'type' => 'string'],
            ],
        ]);

        register_rest_route('yourpwr/v1', '/lead-status', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_status'],
            'permission_callback' => static fn (): bool => is_user_logged_in(),
            'args'                => [
                'guid'   => ['required' => true, 'type' => 'string'],
                'status' => ['required' => true, 'type' => 'string'],
            ],
        ]);

        register_rest_route('yourpwr/v1', '/guide-signup-status', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_guide_signup_status'],
            'permission_callback' => static fn (): bool => is_user_logged_in(),
            'args'                => [
                'id'     => ['required' => true, 'type' => 'integer'],
                'status' => ['required' => true, 'type' => 'string'],
            ],
        ]);
    }

    /** Opens and contact taps. Always a quiet 200 for anything unusable. */
    public static function handle_action(WP_REST_Request $request)
    {
        $guid = (string) $request->get_param('guid');
        $action = (string) $request->get_param('action');

        $isOpen = $action === 'open';

        if (!preg_match('/^[a-f0-9]{32}$/', $guid) || (!$isOpen && !isset(YourPWR_Lead_Repository::ACTIONS[$action]))) {
            return new WP_REST_Response(['ok' => false], 400);
        }

        // Lite does not track opens or taps; nothing to record.

        return new WP_REST_Response(['ok' => true], 200);
    }

    public static function handle_call_request(WP_REST_Request $request)
    {
        $guid = (string) $request->get_param('guid');

        // Honeypot: real visitors never see or fill this field.
        if (trim((string) $request->get_param('website')) !== '') {
            return new WP_REST_Response(['ok' => true, 'message' => 'Thank you.'], 200);
        }

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return new WP_REST_Response(['ok' => false, 'message' => 'This report link is not valid.'], 400);
        }

        $phone = trim(preg_replace('/[^0-9+()\-\s]/', '', (string) $request->get_param('phone')) ?? '');
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return new WP_REST_Response(['ok' => false, 'message' => 'Please enter a phone number we can call you on.'], 400);
        }

        $time = (string) $request->get_param('time');
        if (!array_key_exists($time, YourPWR_Lead_Alerts::TIME_CHOICES)) {
            $time = '';
        }

        $note = mb_substr(sanitize_textarea_field((string) $request->get_param('note')), 0, 300);

        $lead = YourPWR_Lead_Repository::ensure($guid);

        if ($lead === null || empty($lead['consultant_id'])) {
            return new WP_REST_Response(['ok' => false, 'message' => ('We could not find your ' . YourPWR_Advisor_Title::get() . ' for this report.')], 404);
        }

        $consultant = YourPWR_Wellness_Advisor::find_by_id((int) $lead['consultant_id']);

        if ($consultant === null || !YourPWR_Lead_Features::request_call_active($consultant)) {
            return new WP_REST_Response(['ok' => false, 'message' => 'Call requests are not available on this report any more.'], 403);
        }

        if (!self::allow('callreq_' . $guid, 2, DAY_IN_SECONDS) || !self::allow_ip('callreq', 10, HOUR_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'message' => 'You have already sent a request. ' . self::first_name($consultant) . ' will be in touch.'], 429);
        }

        YourPWR_Lead_Repository::record_request($guid, $phone, $time, $note);

        $sent = YourPWR_Lead_Alerts::alert_request(YourPWR_Lead_Repository::find($guid) ?? $lead, $consultant, $phone, $time, $note);

        YourPWR_Logger::log('lead.call_requested', ['guid' => $guid, 'consultantId' => (int) $lead['consultant_id'], 'emailed' => $sent]);

        return new WP_REST_Response([
            'ok'      => true,
            'message' => 'Thank you. ' . self::first_name($consultant) . ' will be in touch to arrange a call.',
        ], 200);
    }

    public static function handle_status(WP_REST_Request $request)
    {
        $resolved = YourPWR_Portal_Controller::resolve_current_consultant();

        if ($resolved['status'] !== 'ok') {
            return new WP_REST_Response(['ok' => false], 403);
        }

        $guid = (string) $request->get_param('guid');
        $status = (string) $request->get_param('status');

        $ok = preg_match('/^[a-f0-9]{32}$/', $guid)
            && YourPWR_Lead_Repository::set_status($guid, (int) $resolved['consultant']['id'], $status);

        return new WP_REST_Response(['ok' => (bool) $ok], $ok ? 200 : 400);
    }

    /** An advisor marks one of their own opted-in guide sign-ups New or Contacted. */
    public static function handle_guide_signup_status(WP_REST_Request $request)
    {
        $resolved = YourPWR_Portal_Controller::resolve_current_consultant();

        if ($resolved['status'] !== 'ok') {
            return new WP_REST_Response(['ok' => false], 403);
        }

        $id = (int) $request->get_param('id');
        $status = (string) $request->get_param('status');

        $ok = $id > 0
            && YourPWR_Taster_Lead_Repository::set_status($id, (int) $resolved['consultant']['id'], $status);

        return new WP_REST_Response(['ok' => (bool) $ok], $ok ? 200 : 400);
    }

    private static function first_name(array $consultant): string
    {
        return \YourPWR\Reports\Components\AdvisorContact::firstName($consultant);
    }

    /** True while fewer than $max calls have been made under $key in $window seconds. */
    private static function allow(string $key, int $max, int $window): bool
    {
        $key = 'yourpwr_rl_' . md5($key);
        $count = (int) get_transient($key);

        if ($count >= $max) {
            return false;
        }

        set_transient($key, $count + 1, $window);

        return true;
    }

    /** Same, per visitor address (hashed with the site salt, never stored raw). */
    private static function allow_ip(string $bucket, int $max, int $window): bool
    {
        $ip = (string) (sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')));

        return self::allow($bucket . '_' . md5($ip . wp_salt()), $max, $window);
    }
}
