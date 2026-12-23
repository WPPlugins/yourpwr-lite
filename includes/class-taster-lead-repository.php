<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * People who asked for a taster's guide by email (for example the Sleep Check's
 * "Top Tips for Better Sleep"), from the bottom of their taster result.
 *
 * One row per (quiz, email address). Asking again for the same guide refreshes
 * the row and keeps its token rather than adding a second row.
 *
 * What is kept, and why:
 *  - name and email, to send the guide and to answer a request about them;
 *  - the advisor the visit belonged to, if any;
 *  - the result band (for example "Room to improve") and a small "snapshot" of
 *    the personalisation (which tips were put first, which foods were shown), so
 *    the same guide can be opened again from the emailed link;
 *  - which wording they agreed to, and whether they ticked the separate,
 *    optional box to hear from the advisor or business by email.
 * The quiz answers themselves are NOT kept.
 *
 * An advisor sees only the people who ticked the optional box (and only their
 * own). They can mark a sign-up New or Contacted; nothing else about the row,
 * and never the token, is shown to them.
 *
 * The token in the emailed link is the only thing that opens the guide again,
 * stops the marketing emails or deletes the row. It is never reused.
 */
class YourPWR_Taster_Lead_Repository
{
    private const DB_VERSION = '1.2.0';

    /** What an advisor can mark a guide sign-up as. */
    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted'];
    private const DB_VERSION_OPTION = 'yourpwr_taster_leads_db_version';

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_taster_leads';
    }

    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            quiz_id VARCHAR(40) NOT NULL,
            consultant_id BIGINT UNSIGNED NULL,
            person_name VARCHAR(190) NULL,
            person_email VARCHAR(190) NOT NULL,
            band_key VARCHAR(40) NULL,
            snapshot LONGTEXT NULL,
            marketing_optin TINYINT(1) NOT NULL DEFAULT 0,
            marketing_stopped_at DATETIME NULL,
            token CHAR(32) NOT NULL,
            wording_hash CHAR(64) NULL,
            controller_name VARCHAR(190) NULL,
            consented_at DATETIME NOT NULL,
            guide_sent_at DATETIME NULL,
            send_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_opened_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            advisor_status VARCHAR(20) NOT NULL DEFAULT 'new',
            advisor_status_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY quiz_email (quiz_id, person_email(120)),
            UNIQUE KEY token (token),
            KEY consultant_id (consultant_id),
            KEY created_at (created_at)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        // Only record the version once the table is really there, so a failed create is retried
        // on the next load instead of being treated as done.
        if (self::table_ready()) {
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
        }
    }

    /** True when the leads table can be read. */
    private static function table_ready(): bool
    {
        global $wpdb;

        $table = self::table_name();
        $quiet = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
        $wpdb->last_error = '';
        $wpdb->get_var($wpdb->prepare('SELECT id FROM %i LIMIT 1', $table));
        $failed = !empty($wpdb->last_error);
        if ($quiet !== null) {
            $wpdb->suppress_errors((bool) $quiet);
        }

        return !$failed;
    }

    /** A fresh random token (32 hex characters). */
    public static function new_token(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Creates the row, or refreshes the existing row for this email and quiz.
     * A refresh keeps the token, replaces the snapshot and consent, and turns
     * marketing on or off to match the box as ticked this time.
     *
     * @param array{quiz_id: string, consultant_id: ?int, name: ?string, email: string, band_key: ?string, snapshot: array<string, mixed>, marketing: bool, wording_hash: ?string, controller: ?string} $data
     * @return array<string, mixed>|null The stored row, or null if saving failed.
     */
    public static function upsert(array $data): ?array
    {
        global $wpdb;

        $table = self::table_name();
        $email = strtolower(trim($data['email']));
        $now = current_time('mysql', true);
        $snapshot = wp_json_encode($data['snapshot']);

        $existing = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE quiz_id = %s AND person_email = %s', $table, $data['quiz_id'], $email),
            ARRAY_A
        );

        $fields = [
            'consultant_id'        => $data['consultant_id'],
            'person_name'          => $data['name'],
            'band_key'             => $data['band_key'],
            'snapshot'             => $snapshot !== false ? $snapshot : null,
            'marketing_optin'      => $data['marketing'] ? 1 : 0,
            'marketing_stopped_at' => null,
            'wording_hash'         => $data['wording_hash'],
            'controller_name'      => $data['controller'],
            'consented_at'         => $now,
        ];

        if ($existing) {
            $wpdb->update($table, $fields, ['id' => $existing['id']]);

            return self::find_by_token((string) $existing['token']);
        }

        $token = self::new_token();

        $ok = $wpdb->insert($table, array_merge($fields, [
            'quiz_id'      => $data['quiz_id'],
            'person_email' => $email,
            'token'        => $token,
            'created_at'   => $now,
        ]));

        return $ok ? self::find_by_token($token) : null;
    }

    /** @return array<string, mixed>|null */
    public static function find_by_token(string $token): ?array
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE token = %s', self::table_name(), $token),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Whether a guide for this address and quiz went out within the last
     * $seconds, so a double click or a refresh does not send it twice.
     */
    public static function sent_recently(string $quizId, string $email, int $seconds): bool
    {
        global $wpdb;

        $since = gmdate('Y-m-d H:i:s', time() - $seconds);

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE quiz_id = %s AND person_email = %s AND guide_sent_at IS NOT NULL AND guide_sent_at > %s', self::table_name(), $quizId, strtolower(trim($email)), $since
            )
        ) > 0;
    }

    public static function mark_sent(int $id): void
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET guide_sent_at = %s, send_count = send_count + 1 WHERE id = %d', self::table_name(), current_time('mysql', true), $id
            )
        );
    }

    public static function mark_opened(int $id): void
    {
        global $wpdb;

        $wpdb->update(self::table_name(), ['last_opened_at' => current_time('mysql', true)], ['id' => $id]);
    }

    /**
     * Turns off the optional marketing emails for this person. True when the
     * token matched a row (even if it was already off), false otherwise.
     */
    public static function stop_marketing(string $token): bool
    {
        global $wpdb;

        $row = self::find_by_token($token);

        if ($row === null) {
            return false;
        }

        if ((int) $row['marketing_optin'] === 1) {
            $wpdb->update(
                self::table_name(),
                ['marketing_optin' => 0, 'marketing_stopped_at' => current_time('mysql', true)],
                ['id' => $row['id']]
            );
        }

        return true;
    }

    public static function delete_by_token(string $token): bool
    {
        global $wpdb;

        $row = self::find_by_token($token);

        if ($row === null) {
            return false;
        }

        $wpdb->delete(self::table_name(), ['id' => $row['id']], ['%d']);

        return true;
    }

    /** Deletes every row for an email address. Returns how many were removed. */
    public static function delete_by_email(string $email): int
    {
        global $wpdb;

        $removed = $wpdb->delete(self::table_name(), ['person_email' => strtolower(trim($email))], ['%s']);

        return is_int($removed) ? $removed : 0;
    }

    /** @return list<array<string, mixed>> */
    public static function find_by_email(string $email): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE person_email = %s ORDER BY id ASC', self::table_name(), strtolower(trim($email))),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Rows for the admin list, newest first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function list(int $page, int $perPage, ?string $quizId = null, bool $marketingOnly = false): array
    {
        global $wpdb;

        $table = self::table_name();
        $more = $wpdb->prepare(' AND 1 = %d', 1);

        if ($quizId !== null && $quizId !== '') {
            $more .= $wpdb->prepare(' AND quiz_id = %s', $quizId);
        }

        if ($marketingOnly) {
            $more .= $wpdb->prepare(' AND marketing_optin = %d', 1);
        }

        $offset = max(0, ($page - 1) * $perPage);

        // $more is built above from fixed pieces, each prepared with its own value.
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE 1=1', $table) . $more);
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE 1=1', $table) . $more . $wpdb->prepare(' ORDER BY id DESC LIMIT %d OFFSET %d', $perPage, $offset), ARRAY_A);

        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    /**
     * The advisor's own opted-in sign-ups, newest first. Never includes the token.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function list_for_consultant(int $consultantId, int $page, int $perPage, ?string $status = null): array
    {
        global $wpdb;

        $table = self::table_name();
        $more = $wpdb->prepare(' AND 1 = %d', 1);

        if ($status !== null && isset(self::STATUSES[$status])) {
            $more .= $wpdb->prepare(' AND advisor_status = %s', $status);
        }

        $offset = max(0, ($page - 1) * $perPage);
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE consultant_id = %d AND marketing_optin = 1', $table, $consultantId) . $more);
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT id, quiz_id, person_name, person_email, band_key, last_opened_at, advisor_status, advisor_status_at, created_at FROM %i WHERE consultant_id = %d AND marketing_optin = 1', $table, $consultantId)
            . $more . $wpdb->prepare(' ORDER BY id DESC LIMIT %d OFFSET %d', $perPage, $offset),
            ARRAY_A
        );

        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    /**
     * Counts of the advisor's opted-in sign-ups by status, plus "all".
     *
     * @return array<string, int>
     */
    public static function counts_for_consultant(int $consultantId): array
    {
        global $wpdb;

        $counts = ['all' => 0];
        foreach (array_keys(self::STATUSES) as $key) {
            $counts[$key] = 0;
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT advisor_status, COUNT(*) AS n FROM %i WHERE consultant_id = %d AND marketing_optin = 1 GROUP BY advisor_status', self::table_name(), $consultantId
            ),
            ARRAY_A
        );

        foreach (is_array($rows) ? $rows : [] as $row) {
            $key = isset(self::STATUSES[(string) $row['advisor_status']]) ? (string) $row['advisor_status'] : 'new';
            $n = (int) $row['n'];
            $counts['all'] += $n;
            $counts[$key] += $n;
        }

        return $counts;
    }

    /** Sign-ups from this advisor's visits who did not tick the box. A number only. */
    public static function others_count_for_consultant(int $consultantId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE consultant_id = %d AND marketing_optin = 0', self::table_name(), $consultantId
            )
        );
    }

    /**
     * Marks one of this advisor's opted-in sign-ups. False when the status is
     * unknown, the row is someone else's, or the person no longer allows contact.
     */
    /**
     * One of this advisor's opted-in guide sign-ups (the ones they can see), or null.
     *
     * @return array<string, mixed>|null
     */
    public static function find_for_consultant(int $id, int $consultantId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT id, quiz_id, person_name, person_email, marketing_optin, marketing_stopped_at FROM %i WHERE id = %d AND consultant_id = %d AND marketing_optin = 1', self::table_name(), $id, $consultantId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    public static function set_status(int $id, int $consultantId, string $status): bool
    {
        global $wpdb;

        if (!isset(self::STATUSES[$status])) {
            return false;
        }

        $table = self::table_name();
        $owned = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE id = %d AND consultant_id = %d AND marketing_optin = 1', $table, $id, $consultantId)
        );

        if ($owned === 0) {
            return false;
        }

        $wpdb->update(
            $table,
            ['advisor_status' => $status, 'advisor_status_at' => current_time('mysql', true)],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );

        return true;
    }

    /**
     * Rows with no marketing permission (never given, or since withdrawn) that
     * were made before $cutoff (a "Y-m-d H:i:s" UTC string) are deleted: once
     * the guide has gone out there is no reason to keep the address.
     */
    public static function purge_without_marketing(string $cutoff): int
    {
        global $wpdb;

        $removed = $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE marketing_optin = 0 AND created_at < %s', self::table_name(), $cutoff)
        );

        return is_int($removed) ? $removed : 0;
    }
}
