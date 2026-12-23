<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Storage for the consent record.
 *
 * yourpwr_consent_log   one row per saved quiz or report: which wording was shown
 *                   and which boxes were ticked, and when. It holds no
 *                   answers, no contact details and no IP address. The row is
 *                   deleted with the draft or report it belongs to.
 * yourpwr_consent_versions  the exact wording behind each wording_hash, so a log
 *                   row can be explained later. It holds no personal data and
 *                   is kept permanently.
 *
 * Writing is done by YourPWR_Consent when the About You page passes and when a
 * report is made. Deleting is here (a draft's rows go with the draft) and in
 * YourPWR_Retention (a report's rows go with the report).
 */
class YourPWR_Consent_Repository
{
    private const DB_VERSION = '1.0.0';
    private const DB_VERSION_OPTION = 'yourpwr_consent_db_version';

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function log_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_consent_log';
    }

    public static function versions_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_consent_versions';
    }

    /**
     * Removes the consent rows made for a draft. Rows already attached to a
     * report (report_guid set) are left; they are deleted with that report.
     */
    public static function delete_for_draft(int $draftId): void
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE draft_id = %d AND report_guid IS NULL', self::log_table(), $draftId
            )
        );
    }

    /**
     * Writes one consent row and returns its id (null if the insert failed).
     * Either draft_id (a saved unfinished quiz) or report_guid (a finished
     * report) is normally set. The row holds no answers, no contact details
     * and no IP address.
     *
     * @param array{draft_id?: ?int, report_guid?: ?string, quiz_id: string, wording_hash: string, controller_name: string, privacy_url: string, terms_url: string, ticked_privacy: bool, ticked_terms: bool, ticked_age: bool, ticked_reminder: bool} $row
     */
    public static function add_log(array $row): ?int
    {
        global $wpdb;

        $ok = $wpdb->insert(
            self::log_table(),
            [
                'draft_id'        => $row['draft_id'] ?? null,
                'report_guid'     => $row['report_guid'] ?? null,
                'quiz_id'         => $row['quiz_id'],
                'wording_hash'    => $row['wording_hash'],
                'controller_name' => $row['controller_name'],
                'privacy_url'     => $row['privacy_url'],
                'terms_url'       => $row['terms_url'],
                'ticked_privacy'  => !empty($row['ticked_privacy']) ? 1 : 0,
                'ticked_terms'    => !empty($row['ticked_terms']) ? 1 : 0,
                'ticked_age'      => !empty($row['ticked_age']) ? 1 : 0,
                'ticked_reminder' => !empty($row['ticked_reminder']) ? 1 : 0,
                'consented_at'    => gmdate('Y-m-d H:i:s'),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s']
        );

        return $ok ? (int) $wpdb->insert_id : null;
    }

    /** Attaches an existing row (made for a draft) to the report the draft became. */
    public static function attach_report(int $id, string $guid): bool
    {
        global $wpdb;

        $ok = $wpdb->update(self::log_table(), ['report_guid' => $guid], ['id' => $id], ['%s'], ['%d']);

        return $ok !== false && $ok > 0;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::log_table(), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Keeps the permanent list of wordings up to date: adds a wording the
     * first time it is shown, and notes the day it was last shown. The list
     * holds no personal data.
     *
     * @param array{wording_hash: string, wording_text: string, controller_name: string, privacy_url: string, terms_url: string} $w
     */
    public static function register_version(array $w): void
    {
        global $wpdb;

        $table = self::versions_table();
        $now = gmdate('Y-m-d H:i:s');
        $today = gmdate('Y-m-d');

        $existing = $wpdb->get_row(
            $wpdb->prepare('SELECT last_seen FROM %i WHERE wording_hash = %s', $table, $w['wording_hash']),
            ARRAY_A
        );

        if (!is_array($existing)) {
            $wpdb->insert(
                $table,
                [
                    'wording_hash'    => $w['wording_hash'],
                    'wording_text'    => $w['wording_text'],
                    'controller_name' => $w['controller_name'],
                    'privacy_url'     => $w['privacy_url'],
                    'terms_url'       => $w['terms_url'],
                    'first_seen'      => $now,
                    'last_seen'       => $now,
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );

            return;
        }

        // One write a day at most: this runs on every About You submission.
        if (substr((string) $existing['last_seen'], 0, 10) !== $today) {
            $wpdb->update($table, ['last_seen' => $now], ['wording_hash' => $w['wording_hash']], ['%s'], ['%s']);
        }
    }

    public static function install(): void
    {
        global $wpdb;

        $log = self::log_table();
        $versions = self::versions_table();
        $charsetCollate = $wpdb->get_charset_collate();

        $logSql = "CREATE TABLE {$log} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            draft_id BIGINT UNSIGNED NULL,
            report_guid CHAR(32) NULL,
            quiz_id VARCHAR(40) NOT NULL,
            wording_hash CHAR(64) NOT NULL,
            controller_name VARCHAR(190) NOT NULL,
            privacy_url VARCHAR(255) NOT NULL,
            terms_url VARCHAR(255) NOT NULL,
            ticked_privacy TINYINT(1) NOT NULL DEFAULT 0,
            ticked_terms TINYINT(1) NOT NULL DEFAULT 0,
            ticked_age TINYINT(1) NOT NULL DEFAULT 0,
            ticked_reminder TINYINT(1) NOT NULL DEFAULT 0,
            consented_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY draft_id (draft_id),
            KEY report_guid (report_guid),
            KEY wording_hash (wording_hash)
        ) {$charsetCollate};";

        $versionsSql = "CREATE TABLE {$versions} (
            wording_hash CHAR(64) NOT NULL,
            wording_text LONGTEXT NOT NULL,
            controller_name VARCHAR(190) NOT NULL,
            privacy_url VARCHAR(255) NOT NULL,
            terms_url VARCHAR(255) NOT NULL,
            first_seen DATETIME NOT NULL,
            last_seen DATETIME NOT NULL,
            PRIMARY KEY  (wording_hash)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($logSql);
        dbDelta($versionsSql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * The consent rows for a finished report, for "export my data" requests.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows_for_report(string $guid): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE report_guid = %s ORDER BY id ASC', self::log_table(), $guid),
            ARRAY_A
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * The consent rows for a saved quiz that has not become a report yet.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows_for_draft(int $draftId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE draft_id = %d AND report_guid IS NULL ORDER BY id ASC', self::log_table(), $draftId),
            ARRAY_A
        );

        return is_array($rows) ? array_values($rows) : [];
    }
}
