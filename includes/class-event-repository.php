<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A general-purpose event log — Simon's request, 30 Sep 2026: a wp-admin
 * Statistics page for Pro users showing "how the overall yourpwr is being
 * used by prospects — quizzes taken, completion rate, feedback submitted
 * (once that exists), times a game is played, evidence library searched
 * etc." Deliberately one generic table with a free-text event_type column,
 * the same shape YourPWR_Report_Repository/YourPWR_Progress_Repository use for
 * their own tables, rather than a bespoke table per thing being counted —
 * a brand new event type (another game, another catalogue page, whatever
 * comes next) is then just a new string passed to log() from wherever that
 * feature already lives, never a schema change or a new repository class.
 *
 * Deliberately NOT the same mechanism as YourPWR_Lite_Support::ping_usage()
 * (the existing anonymous "a quiz was completed" telemetry sent to
 * yourpwr.co.uk for adoption stats across every site running this plugin).
 * This table is local to each individual site's own database, scoped to
 * that site's own Wellness Advisors and their own prospects — the two
 * exist for different audiences (Simon, across all installs, vs. a Pro
 * site's own owner, about their own traffic) and neither should depend on
 * the other's availability or retention.
 *
 * consultant_id is nullable throughout: a quiz reached with no consultant
 * code attached, or a visit to one of the standalone catalogue pages
 * (Food Reference, Evidence Library, Vitamin & Mineral Reference — none of
 * which carry any consultant context today), simply logs with no
 * attribution rather than being dropped or guessed at.
 */
class YourPWR_Event_Repository
{
    private const DB_VERSION = '1.0.0';
    private const DB_VERSION_OPTION = 'yourpwr_events_db_version';

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_events';
    }

    /**
     * Creates (or upgrades) the events table. Safe to call on every
     * activation — dbDelta only applies the difference against what's
     * already there.
     */
    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charsetCollate = $wpdb->get_charset_collate();

        // meta: optional small JSON blob for event-specific extra context
        // (e.g. which body system a Wellness Maze session covered) —
        // nothing on the Statistics page's first version reads it, but
        // it's cheap to capture now rather than needing a column added
        // later for the first event type that wants one.
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_type VARCHAR(64) NOT NULL,
            consultant_id BIGINT UNSIGNED NULL,
            meta LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY event_type (event_type),
            KEY consultant_id (consultant_id),
            KEY created_at (created_at)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * The events that are logged because a page was loaded (a quiz welcome page,
     * a report, a game, a reference page). Those are the ones crawlers, link
     * scanners and link-preview fetchers also trigger, and the ones an advisor
     * or the site owner triggers when they open their own pages, so neither
     * counts as a visit. Everything else (a finished quiz, an email sent or
     * opened, a game completed in the browser) only happens through a real
     * action and is always counted.
     */
    private const VISIT_EVENTS = [
        'quiz_started', 'taster_started', 'report_viewed',
        'wellness_maze_played', 'trivia_ladder_played', 'word_search_played', 'food_fling_played',
        'evidence_library_viewed', 'food_reference_viewed', 'vitamin_mineral_reference_viewed',
    ];

    /** Whether this event should be recorded for the request that is running now. */
    public static function should_count(string $eventType): bool
    {
        if (!in_array($eventType, self::VISIT_EVENTS, true)) {
            return true;
        }

        return !self::is_automated() && !self::is_staff_visit();
    }

    /** A crawler, scanner, link-preview fetcher or script rather than a person's browser. */
    public static function is_automated(?string $userAgent = null): bool
    {
        $ua = $userAgent ?? (isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_USER_AGENT'])) : '');

        if ($ua === '') {
            return true;
        }

        return preg_match('/bot|crawl|spider|slurp|preview|fetch|monitor|uptime|headless|lighthouse|curl|wget|python|scanner|validator|go-http-client|java\/|okhttp|axios|httpclient|libwww|facebookexternalhit|whatsapp|skypeuri|bingpreview/i', $ua) === 1;
    }

    /** The site owner or an advisor opening their own pages, signed in. */
    public static function is_staff_visit(): bool
    {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
            return false;
        }

        $user = wp_get_current_user();

        if (user_can($user, 'manage_options')) {
            return true;
        }

        return class_exists('YourPWR_Activator') && in_array(YourPWR_Activator::WELLNESS_ADVISOR_ROLE, (array) $user->roles, true);
    }

    /**
     * The single write path every event-emitting call site uses. Never
     * throws and never returns anything for the caller to check — logging
     * a stat is always secondary to whatever the visitor actually came to
     * do (take the quiz, view a report, play a game), so a failed insert
     * here (a locked table, a full disk) must never be allowed to surface
     * as an error on the page that called it.
     */
    public static function log(string $eventType, ?int $consultantId = null, array $meta = []): void
    {
        global $wpdb;

        if (!self::should_count($eventType)) {
            return;
        }

        $wpdb->insert(
            self::table_name(),
            [
                'event_type'    => $eventType,
                'consultant_id' => $consultantId,
                'meta'          => !empty($meta) ? wp_json_encode($meta) : null,
                'created_at'    => current_time('mysql', true),
            ],
            ['%s', '%d', '%s', '%s']
        );
    }

    /** Removes every recorded event (the Statistics page's reset). Returns how many rows went. */
    public static function delete_all(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, emptied on the owner's request.
        $removed = $wpdb->query($wpdb->prepare('DELETE FROM %i', self::table_name()));

        return is_int($removed) ? $removed : 0;
    }

    /**
     * One row per (consultant_id, event_type) pair with its count, in the
     * given time window — the single query the Statistics admin page pivots
     * into both the site-wide totals and the per-advisor breakdown, rather
     * than running a separate query for each. A null consultant_id groups
     * together (its own row) as "no advisor attached".
     *
     * @return list<array{consultant_id: ?int, event_type: string, cnt: int}>
     */
    public static function grouped_counts(?string $since = null): array
    {
        global $wpdb;

        $table = self::table_name();

        if ($since !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read for the dashboard.
            $rows = $wpdb->get_results(
                $wpdb->prepare('SELECT consultant_id, event_type, COUNT(*) AS cnt FROM %i WHERE created_at >= %s GROUP BY consultant_id, event_type', $table, $since),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read for the dashboard.
            $rows = $wpdb->get_results(
                $wpdb->prepare('SELECT consultant_id, event_type, COUNT(*) AS cnt FROM %i GROUP BY consultant_id, event_type', $table),
                ARRAY_A
            );
        }

        if (!$rows) {
            return [];
        }

        return array_map(
            static fn (array $row): array => [
                'consultant_id' => $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null,
                'event_type'    => $row['event_type'],
                'cnt'           => (int) $row['cnt'],
            ],
            $rows
        );
    }

    /**
     * Events per day for the Dashboard graphs: one row per (day, event type)
     * with a count, for the given event types since a time, optionally for
     * one advisor only. Days are UTC dates, the same clock the events table
     * is written in.
     *
     * @param list<string> $eventTypes
     * @return list<array{day: string, event_type: string, cnt: int}>
     */
    public static function daily_counts(string $since, array $eventTypes, ?int $consultantId = null): array
    {
        global $wpdb;

        if ($eventTypes === []) {
            return [];
        }

        $table = self::table_name();
        // Each value is prepared on its own, so the list can be any length.
        $quoted = [];

        foreach ($eventTypes as $type) {
            $quoted[] = $wpdb->prepare('%s', (string) $type);
        }

        $in = implode(',', $quoted);
        $advisorSql = $wpdb->prepare(' AND 1 = %d', 1);

        if ($consultantId !== null) {
            $advisorSql .= $wpdb->prepare(' AND consultant_id = %d', $consultantId);
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT DATE(created_at) AS day, event_type, COUNT(*) AS cnt FROM %i WHERE created_at >= %s AND event_type IN (', $table, $since)
            . $in . ')' . $advisorSql
            . ' GROUP BY DATE(created_at), event_type ORDER BY day ASC',
            ARRAY_A
        );

        return array_map(
            static fn (array $row): array => ['day' => (string) $row['day'], 'event_type' => (string) $row['event_type'], 'cnt' => (int) $row['cnt']],
            $rows ?: []
        );
    }
}
