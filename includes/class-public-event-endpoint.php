<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The one public, unauthenticated write path into YourPWR_Event_Repository —
 * every other event type (quiz_started, quiz_completed, report_viewed, the
 * three reference pages' own *_viewed events) is logged from PHP that
 * already runs on the server for some other reason (rendering a shortcode,
 * saving a report), so it never needs a network round-trip of its own. A
 * small number of events only exist as something that happens entirely in
 * the visitor's browser after the page has already loaded — finishing the
 * Wellness Maze game, typing into one of the three reference pages' own
 * client-side search/filter boxes — and those need somewhere to report in.
 *
 * Deliberately a REST route rather than a new YourPWR_Rewrite pattern or an
 * admin-ajax action: no session, no nonce, no logged-in user is required or
 * expected (a prospect browsing a consultant's public site is anonymous
 * throughout), and the WordPress REST API already gives a plain JSON POST
 * endpoint with none of that machinery needed.
 *
 * Security posture for a route ANYONE on the internet can call, logged in
 * or not, from this site or curl: event_type is checked against a fixed
 * whitelist (self::ALLOWED_EVENT_TYPES) — never a free-text value straight
 * from the request — so this can only ever add rows shaped exactly like
 * every other call site's, never an arbitrary event_type string or
 * attacker-controlled meta payload. No consultant_id or meta is accepted
 * from the client at all (both nullable in YourPWR_Event_Repository already);
 * none of today's client-side events need either, so there is nothing here
 * for a bad actor to inject before a real need for one is designed and
 * whitelisted properly.
 *
 * Same "must never break the visitor's actual experience" principle as
 * YourPWR_Event_Repository::log() itself: called with sendBeacon()/fetch() and
 * its response is never awaited or acted on by the caller, so a failure
 * here (this route disabled, a network hiccup, this route's own hourly
 * limit per visitor, rate limiting from a security plugin) silently costs nothing but one uncounted stat.
 */
class YourPWR_Public_Event_Endpoint
{
    /** The most events one visitor address can log in an hour. */
    private const MAX_PER_HOUR = 200;

    private const ALLOWED_EVENT_TYPES = [
        'wellness_maze_completed',
        'evidence_library_searched',
        'food_reference_searched',
        'vitamin_mineral_reference_searched',
        'trivia_ladder_completed',
        'word_search_completed',
        'food_fling_completed',
    ];

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'register_route']);
    }

    public static function register_route(): void
    {
        register_rest_route('yourpwr/v1', '/event', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle'],
            'permission_callback' => '__return_true',
            'args'                => [
                'event_type' => [
                    'required' => true,
                    'type'     => 'string',
                ],
            ],
        ]);
    }

    /**
     * Always returns 200 with a plain {"logged": bool} body — even a
     * rejected event_type isn't treated as a hard request error, since the
     * caller never inspects this response (see this class' own docblock).
     * @return WP_REST_Response
     */
    public static function handle(WP_REST_Request $request)
    {
        // Anyone can call this route, so one visitor can only add so many rows an hour. A real
        // visitor never gets near it; the pages send one event per game or search.
        if (!YourPWR_Rate_Limit::allow('event', self::MAX_PER_HOUR, HOUR_IN_SECONDS)) {
            return new WP_REST_Response(['logged' => false], 429);
        }

        $eventType = (string) $request->get_param('event_type');

        if (!in_array($eventType, self::ALLOWED_EVENT_TYPES, true)) {
            return new WP_REST_Response(['logged' => false], 400);
        }

        YourPWR_Event_Repository::log($eventType);

        return new WP_REST_Response(['logged' => true], 200);
    }
}
