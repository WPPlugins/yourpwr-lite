<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Storage for "retake & compare" snapshots (Simon's call, 23 Sep 2026) —
 * the body-system scores a report was generated with, keyed by a short
 * random code rather than an account, since the quiz has none. A separate
 * table from YourPWR_Report_Repository's own `yourpwr_reports` on purpose: a
 * snapshot is a small, disposable comparison point (scores only), not a
 * full report payload, and keeping the two independent means a change to
 * one's schema or retention policy never touches the other.
 *
 * The code is the only way back to a snapshot — there is deliberately no
 * recovery path (no account, no email requirement), so a lost code means a
 * lost comparison. ProgressSection's own CTA text says this plainly.
 */
class YourPWR_Progress_Repository
{
    private const DB_VERSION = '1.0.0';
    private const DB_VERSION_OPTION = 'yourpwr_progress_db_version';

    // Excludes visually ambiguous characters (0/O, 1/I/L) — this code gets
    // hand-typed back in on a retake far more plausibly than a report guid
    // ever does (someone jotting it on a sticky note, not just clicking a
    // saved link), so the alphabet itself avoids the classic transcription
    // mistakes rather than relying on the person to get it exactly right.
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_progress_snapshots';
    }

    /**
     * Creates (or upgrades) the snapshots table. Safe to call on every
     * activation — dbDelta only applies the difference against what's
     * already there.
     */
    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charsetCollate = $wpdb->get_charset_collate();

        // report_guid is nullable and purely informational (which report
        // this snapshot was generated alongside, for admin debugging) —
        // never looked up by it, so no index needed beyond the code itself.
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(20) NOT NULL,
            scores LONGTEXT NOT NULL,
            report_guid CHAR(32) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * Eight characters from a 31-symbol alphabet is ~39 bits of randomness
     * — far more than enough to make guessing a stranger's code
     * impractical (this isn't secret data, but it IS someone else's
     * wellness scores, so a code should never be practically guessable),
     * formatted with a dash purely for readability when read aloud or
     * jotted down.
     */
    public static function generate_code(): string
    {
        $alphabetLength = strlen(self::CODE_ALPHABET);
        $raw = '';

        for ($i = 0; $i < 8; $i++) {
            $raw .= self::CODE_ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        return substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }

    /**
     * Normalises whatever a person typed/pasted back in — case, stray
     * spaces, a missing or extra dash — into the canonical stored format,
     * so a retake isn't derailed by "pwb-7k2m-9xqp" vs "PWB-7K2M-9XQP".
     */
    public static function normalise_code(string $code): string
    {
        $stripped = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $code) ?? '');

        if (strlen($stripped) !== 8) {
            return strtoupper(trim($code));
        }

        return substr($stripped, 0, 4) . '-' . substr($stripped, 4, 4);
    }

    /**
     * Saves a new snapshot and returns its code. $scores is stored exactly
     * as ReportDataBuilder computed it (dashboard.radarSystems) — a frozen
     * record of this specific report's body-system scores, never
     * recomputed later even if the scoring engine changes (see
     * ProgressResolver's own docblock for why that matters).
     *
     * @param list<array{id: ?string, name: string, score: int}> $scores
     */
    public static function save(array $scores, ?string $reportGuid = null): string
    {
        global $wpdb;

        // Practically unreachable (39 bits of space), but a duplicate code
        // would silently merge two strangers' comparisons — worth the
        // trivial cost of checking rather than assuming.
        do {
            $code = self::generate_code();
        } while (self::find_by_code($code) !== null);

        $wpdb->insert(
            self::table_name(),
            [
                'code'        => $code,
                'scores'      => wp_json_encode($scores),
                'report_guid' => $reportGuid,
                'created_at'  => current_time('mysql', true),
            ],
            ['%s', '%s', '%s', '%s']
        );

        return $code;
    }

    /**
     * Backfills report_guid onto an already-saved snapshot. Needed because
     * save() below has to run BEFORE the report guid exists (progressCode
     * has to be baked into $reportData before YourPWR_Report_Repository::save()
     * persists it — see YourPWR_Quiz_Controller::handle_generate()), so the two
     * saves can't happen in guid-then-snapshot order the way you'd expect.
     * Added 28 Sep 2026 alongside the retake "fill in previous answers?"
     * feature, which is what actually reads this column back — until then
     * report_guid was defined in the schema and documented as "purely
     * informational" but no call site ever actually set it, so it was
     * always null on every row regardless of that documentation.
     */
    public static function attach_report_guid(string $code, string $reportGuid): void
    {
        global $wpdb;

        $wpdb->update(
            self::table_name(),
            ['report_guid' => $reportGuid],
            ['code' => self::normalise_code($code)],
            ['%s'],
            ['%s']
        );
    }

    /**
     * @return array{scores: list<array{id: ?string, name: string, score: int}>, createdAt: string, reportGuid: ?string}|null
     */
    public static function find_by_code(string $code): ?array
    {
        global $wpdb;

        $normalised = self::normalise_code($code);

        if (!preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $normalised)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT scores, created_at, report_guid FROM %i WHERE code = %s', self::table_name(), $normalised
            ),
            ARRAY_A
        );

        if (!$row) {
            return null;
        }

        $scores = json_decode($row['scores'], true);

        if (!is_array($scores)) {
            return null;
        }

        return [
            'scores'     => $scores,
            'createdAt'  => $row['created_at'],
            // Was purely informational until 28 Sep 2026 (never looked up
            // by) — now also how a retake resolves "your previous answers"
            // for the prefill-or-start-fresh choice on the welcome step
            // (see YourPWR_Quiz_Controller::render()), via
            // YourPWR_Report_Repository::find_by_guid_readonly().
            'reportGuid' => $row['report_guid'],
        ];
    }

    /**
     * Progress snapshots made alongside a report, for "export my data"
     * requests.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows_for_report(string $guid): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE report_guid = %s ORDER BY id ASC', self::table_name(), $guid),
            ARRAY_A
        );

        return is_array($rows) ? array_values($rows) : [];
    }
}
