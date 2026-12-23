<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Storage for generated reports.
 *
 * Deliberately a plain custom table rather than a custom post type — every
 * quiz completion writes one of these, nobody ever needs to hand-edit one
 * in wp-admin, and the payload is a chunk of computed JSON rather than
 * "content". A dedicated table with the guid as a real indexed, unique
 * column keeps lookups fast regardless of how many reports pile up, and
 * keeps wp_posts/wp_postmeta free of what would otherwise be a lot of
 * large, write-once blobs.
 */
class YourPWR_Report_Repository
{
    private const DB_VERSION = '1.1.0';
    private const DB_VERSION_OPTION = 'yourpwr_reports_db_version';

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_reports';
    }

    /**
     * Creates (or upgrades) the reports table. Safe to call on every
     * activation — dbDelta only applies the difference against what's
     * already there.
     */
    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charsetCollate = $wpdb->get_charset_collate();

        // guid: the 32-character, cryptographically random public
        // identifier used in the report's URL — unique and indexed so a
        // lookup by guid is a single fast key lookup, never a table scan.
        // plan_state (1.1.0): what the visitor has ticked and swapped on the
        // report's interactive ten-food plan, kept apart from the frozen
        // payload so saving it never rewrites the report itself.
        // consultant_id: the yourpwr_consultant post this report belongs to,
        // nullable because someone may reach the quiz with no consultant
        // code at all (e.g. a direct/organic link).
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            guid CHAR(32) NOT NULL,
            consultant_id BIGINT UNSIGNED NULL,
            person_name VARCHAR(190) NULL,
            person_email VARCHAR(190) NULL,
            payload LONGTEXT NOT NULL,
            plan_state LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            last_viewed_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY guid (guid),
            KEY consultant_id (consultant_id)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * Generates a report's public identifier: 32 characters, drawn from a
     * cryptographically secure source (never uniqid(), which is
     * time-based and guessable) so a report link can't be walked or
     * brute-forced by anyone who finds one.
     */
    public static function generate_guid(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Saves a newly generated report and returns its guid.
     *
     * @param array<string, mixed> $reportData The full data array ReportBuilder renders from —
     *                                          stored as-is so the report can be re-rendered
     *                                          later without recomputing anything.
     */
    public static function save(array $reportData, ?int $consultantId, ?string $personName, ?string $personEmail): string
    {
        global $wpdb;

        $guid = self::generate_guid();

        $wpdb->insert(
            self::table_name(),
            [
                'guid'           => $guid,
                'consultant_id'  => $consultantId,
                'person_name'    => $personName,
                'person_email'   => $personEmail,
                'payload'        => wp_json_encode($reportData),
                'created_at'     => current_time('mysql', true),
            ],
            ['%s', '%d', '%s', '%s', '%s', '%s']
        );

        return $guid;
    }

    /**
     * @return array{reportData: array<string, mixed>, consultantId: ?int}|null
     */
    public static function find_by_guid(string $guid): ?array
    {
        global $wpdb;

        // Report guids are always exactly 32 lowercase hex characters — a
        // request with anything else can't possibly match a real row, so
        // reject it before it ever reaches the database.
        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE guid = %s', self::table_name(), $guid
            ),
            ARRAY_A
        );

        if (!$row) {
            return null;
        }

        $wpdb->update(
            self::table_name(),
            ['last_viewed_at' => current_time('mysql', true)],
            ['id' => $row['id']],
            ['%s'],
            ['%d']
        );

        // Statistics page event (YourPWR_Event_Repository, added 30 Sep 2026) —
        // this method only runs from the prospect-facing report page (see
        // this method's own contrast with find_by_guid_readonly() below,
        // used by wp-admin instead), so every call here genuinely is a
        // prospect or consultant opening a report, including every repeat
        // view of an already-generated one — same "how much is this report
        // actually being looked at" intent as the reports list's own
        // last_viewed_at column just above, just accumulated as a count
        // rather than overwritten as a timestamp.
        YourPWR_Event_Repository::log(
            'report_viewed',
            $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null
        );

        $reportData = json_decode($row['payload'], true);

        if (!is_array($reportData)) {
            return null;
        }

        return [
            'reportData'   => $reportData,
            'consultantId' => $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null,
        ];
    }

    /**
     * Same lookup as find_by_guid(), minus the last_viewed_at bump —
     * find_by_guid() is called from the prospect-facing report page, where
     * a fetch genuinely means "someone viewed this report", but the admin
     * Reports screen's "View Answers" link (YourPWR_Admin_Reports) uses this
     * one instead so Simon or a consultant checking a prospect's raw
     * answers never overwrites the "Last Viewed" column with their own
     * admin visit.
     *
     * @return array{reportData: array<string, mixed>, consultantId: ?int}|null
     */
    public static function find_by_guid_readonly(string $guid): ?array
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE guid = %s', self::table_name(), $guid
            ),
            ARRAY_A
        );

        if (!$row) {
            return null;
        }

        $reportData = json_decode($row['payload'], true);

        if (!is_array($reportData)) {
            return null;
        }

        return [
            'reportData'   => $reportData,
            'consultantId' => $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null,
        ];
    }

    /**
     * Who a report belongs to, for deleting everything held about them: the
     * address it was made for and the advisor it came through. Null when there
     * is no such report.
     *
     * @return array{email: string, consultantId: ?int}|null
     */
    public static function contact_for(string $guid): ?array
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT person_email, consultant_id FROM %i WHERE guid = %s', self::table_name(), $guid),
            ARRAY_A
        );

        if (!is_array($row)) {
            return null;
        }

        return [
            'email'        => strtolower(trim((string) ($row['person_email'] ?? ''))),
            'consultantId' => $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null,
        ];
    }

    /**
     * The visitor's saved ticks and swaps for this report's ten-food plan,
     * or null when nothing has been saved (or the report does not exist).
     *
     * @return array<string, mixed>|null
     */
    public static function get_plan_state(string $guid): ?array
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return null;
        }

        $raw = $wpdb->get_var(
            $wpdb->prepare('SELECT plan_state FROM %i WHERE guid = %s', self::table_name(), $guid)
        );

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $state = json_decode($raw, true);

        return is_array($state) ? $state : null;
    }

    /**
     * @param array<string, mixed>|null $state null clears it
     */
    public static function set_plan_state(string $guid, ?array $state): bool
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return false;
        }

        $updated = $wpdb->update(
            self::table_name(),
            ['plan_state' => $state === null ? null : wp_json_encode($state)],
            ['guid' => $guid],
            ['%s'],
            ['%s']
        );

        return $updated !== false;
    }

    /**
     * Overwrites a report's stored payload in place — everything else
     * about the row (guid, consultant_id, person_name/email, created_at)
     * stays exactly as it was, since Simon's "Report Refresh" button
     * (YourPWR_Admin_Reports) is meant to update what a report SHOWS as the
     * system evolves, not to re-log a fresh submission. Used instead of a
     * second save() so a refreshed report keeps its original URL, its
     * original "Generated" date, and its place in search results.
     *
     * @param array<string, mixed> $reportData
     */
    public static function update_payload(string $guid, array $reportData): bool
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return false;
        }

        $updated = $wpdb->update(
            self::table_name(),
            ['payload' => wp_json_encode($reportData)],
            ['guid' => $guid],
            ['%s'],
            ['%s']
        );

        return $updated !== false;
    }

    /**
     * Permanently removes a report — Simon's "Delete Report" wp-admin
     * action (YourPWR_Admin_Reports). There's no undo: the guid stops
     * resolving anywhere (the public report page, admin "View Answers",
     * any previously-sent email link) the moment this runs.
     */
    public static function delete(string $guid): bool
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return false;
        }

        $deleted = $wpdb->delete(
            self::table_name(),
            ['guid' => $guid],
            ['%s']
        );

        return $deleted !== false && $deleted > 0;
    }

    /**
     * Powers the wp-admin "Reports" list screen — every generated report,
     * newest first, with an optional search against the person's name/
     * email (a consultant looking for "did Jane Smith complete this?").
     * Deliberately returns only the lightweight list columns rather than
     * the full JSON payload for every row — a site with thousands of
     * completed quizzes shouldn't have to load every one's report data
     * just to render a paginated table of who took it and when.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function paginate(int $page, int $perPage, string $search = ''): array
    {
        global $wpdb;

        $table = self::table_name();
        $offset = max(0, ($page - 1) * $perPage);

        $where = $wpdb->prepare(' WHERE 1 = %d', 1);

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where .= $wpdb->prepare(' AND (person_name LIKE %s OR person_email LIKE %s OR guid LIKE %s)', $like, $like, $like);
        }

        // $where was built from fixed fragments, each prepared with its own values.
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table) . $where);

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT id, guid, consultant_id, person_name, person_email, created_at, last_viewed_at FROM %i', $table)
            . $where . $wpdb->prepare(' ORDER BY created_at DESC LIMIT %d OFFSET %d', $perPage, $offset),
            ARRAY_A
        );

        return [
            'items' => $rows ?: [],
            'total' => $total,
        ];
    }

    /**
     * The same shape as paginate(), scoped to a single consultant — powers
     * a Wellness Advisor's own front-end portal (YourPWR_Portal_Controller),
     * which must only ever show a Wellness Advisor their own prospects'
     * reports, never anyone else's.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function paginate_for_consultant(int $consultantId, int $page, int $perPage): array
    {
        global $wpdb;

        $table = self::table_name();
        $offset = max(0, ($page - 1) * $perPage);

        $total = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE consultant_id = %d', $table, $consultantId
        ));

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, guid, consultant_id, person_name, person_email, created_at, last_viewed_at
                 FROM %i
                 WHERE consultant_id = %d
                 ORDER BY created_at DESC
                 LIMIT %d OFFSET %d', $table, $consultantId, $perPage, $offset
            ),
            ARRAY_A
        );

        return [
            'items' => $rows ?: [],
            'total' => $total,
        ];
    }

    /**
     * Reports made for an email address (any capitals), oldest first, whole
     * rows. For "export my data" requests (YourPWR_Privacy_Tools).
     *
     * @return list<array<string, mixed>>
     */
    public static function rows_for_email(string $email, int $limit, int $offset = 0): array
    {
        global $wpdb;

        $email = strtolower(trim($email));

        if ($email === '') {
            return [];
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE LOWER(person_email) = %s ORDER BY created_at ASC, id ASC LIMIT %d OFFSET %d', self::table_name(), $email, max(1, $limit), max(0, $offset)
            ),
            ARRAY_A
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * The addresses (guids) of reports made for an email address, for
     * "erase my data" requests.
     *
     * @return list<string>
     */
    public static function guids_for_email(string $email, int $limit): array
    {
        global $wpdb;

        $email = strtolower(trim($email));

        if ($email === '') {
            return [];
        }

        $guids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT guid FROM %i WHERE LOWER(person_email) = %s ORDER BY created_at ASC, id ASC LIMIT %d', self::table_name(), $email, max(1, $limit)
            )
        );

        return array_values(array_map('strval', (array) $guids));
    }

    /** Reports made since a time (UTC "Y-m-d H:i:s"), optionally for one advisor. */
    public static function count_since(string $since, ?int $consultantId = null): int
    {
        global $wpdb;

        $table = self::table_name();

        if ($consultantId !== null) {
            return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE created_at >= %s AND consultant_id = %d', $table, $since, $consultantId));
        }

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE created_at >= %s', $table, $since));
    }

    /** Whether any report has been made yet. */
    public static function any_exist(): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; there is no user input.
        return (bool) $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', self::table_name()));
    }

    /**
     * The newest reports, lightly: no report data, no count. For the
     * Dashboard widget.
     *
     * @return list<array<string, mixed>>
     */
    public static function latest(int $limit, ?int $consultantId = null): array
    {
        global $wpdb;

        $table = self::table_name();
        $limit = max(1, min(20, $limit));

        if ($consultantId !== null) {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT person_name, consultant_id, created_at FROM %i WHERE consultant_id = %d ORDER BY created_at DESC LIMIT %d', $table, $consultantId, $limit), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare('SELECT person_name, consultant_id, created_at FROM %i ORDER BY created_at DESC LIMIT %d', $table, $limit), ARRAY_A);
        }

        return $rows ?: [];
    }
}
