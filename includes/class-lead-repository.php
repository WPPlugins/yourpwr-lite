<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One row per generated report, tracking where that prospect is with their
 * Wellness Advisor (7 Oct 2026): the advisor's status for them, what they
 * have done since (re-opened the report, tapped a contact button, asked for a
 * call), and the state of the follow-up reminders they agreed to.
 *
 * Kept apart from the reports table on purpose: a report is a frozen,
 * write-once snapshot, while a lead changes all the time. Rows are created
 * when the report is generated (see YourPWR_Quiz_Controller), and lazily for
 * reports that pre-date this feature (YourPWR_Lead_Repository::ensure(), and the
 * advisor portal's backfill), so a missing row always just means "new, no
 * activity".
 *
 * Everything here is scoped by consultant_id wherever a Wellness Advisor
 * acts on a row, so one advisor can never read or change another's leads.
 */
class YourPWR_Lead_Repository
{
    private const DB_VERSION = '1.0.0';
    private const DB_VERSION_OPTION = 'yourpwr_leads_db_version';

    public const STATUS_NEW = 'new';

    /** @var array<string, string> status key => label shown to the advisor */
    public const STATUSES = [
        'new'       => 'New',
        'contacted' => 'Contacted',
        'booked'    => 'Booked',
        'client'    => 'Client',
        'not_now'   => 'Not now',
    ];

    /**
     * The statuses with the site's own word for a client ("Patient", "Member" ...), for the lists and menus
     * the advisor reads. The stored key stays "client".
     *
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        $out = self::STATUSES;
        $out['client'] = YourPWR_Client_Word::get();

        return $out;
    }

    /** Contact actions a prospect can tap in the report (see YourPWR_Lead_Endpoint). */
    public const ACTIONS = [
        'book'     => 'Book a time',
        'whatsapp' => 'WhatsApp',
        'email'    => 'Email',
        'call'     => 'Call',
    ];

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_leads';
    }

    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charsetCollate = $wpdb->get_charset_collate();

        // reminder_consent: the prospect ticked the optional "remind me" box
        // in the quiz. Nothing in the nudge dispatcher touches a row without
        // it. reminder_token is its own random identifier (never the report
        // guid) so a forwarded stop link can't be used to open the report.
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            report_guid CHAR(32) NOT NULL,
            consultant_id BIGINT UNSIGNED NULL,
            person_name VARCHAR(190) NULL,
            person_email VARCHAR(190) NULL,
            person_mobile VARCHAR(40) NULL,
            top_priority VARCHAR(160) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            open_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_opened_at DATETIME NULL,
            last_action VARCHAR(20) NULL,
            last_action_at DATETIME NULL,
            action_count INT UNSIGNED NOT NULL DEFAULT 0,
            request_at DATETIME NULL,
            request_phone VARCHAR(40) NULL,
            request_time VARCHAR(40) NULL,
            request_note VARCHAR(500) NULL,
            last_open_alert_at DATETIME NULL,
            last_action_alert_at DATETIME NULL,
            reminder_consent TINYINT(1) NOT NULL DEFAULT 0,
            reminder_token CHAR(32) NULL,
            reminder_stopped_at DATETIME NULL,
            nudge_sent_at DATETIME NULL,
            retake_sent_at DATETIME NULL,
            report_created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY report_guid (report_guid),
            UNIQUE KEY reminder_token (reminder_token),
            KEY consultant_id (consultant_id),
            KEY status (status)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * Records the lead for a freshly generated report. Never throws: a
     * failed insert must not cost anyone their report.
     */
    public static function create_for_report(
        string $guid,
        ?int $consultantId,
        ?string $personName,
        ?string $personEmail,
        ?string $personMobile,
        string $topPriority,
        bool $reminderConsent,
        ?string $createdAt = null,
        ?string $reminderToken = null
    ): void {
        global $wpdb;

        // Reports with no advisor have nobody to follow them up.
        if ($consultantId === null || $consultantId <= 0) {
            return;
        }

        if (self::find($guid) !== null) {
            return;
        }

        $now = current_time('mysql', true);
        $suppress = $wpdb->suppress_errors(true);

        // A person who already has a stop link from an unfinished-quiz reminder
        // keeps that same link for their report reminders, so it keeps working
        // after they finish the quiz and the saved copy is gone.
        $token = null;
        if ($reminderConsent) {
            $token = bin2hex(random_bytes(16));

            if ($reminderToken !== null && preg_match('/^[a-f0-9]{32}$/', $reminderToken) === 1
                && $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE reminder_token = %s', self::table_name(), $reminderToken)) === '0') {
                $token = $reminderToken;
            }
        }

        $wpdb->insert(
            self::table_name(),
            [
                'report_guid'      => $guid,
                'consultant_id'    => $consultantId,
                'person_name'      => (string) $personName,
                'person_email'     => strtolower(trim((string) $personEmail)),
                'person_mobile'    => (string) $personMobile,
                'top_priority'     => mb_substr($topPriority, 0, 160),
                'status'           => 'new',
                'reminder_consent' => $reminderConsent ? 1 : 0,
                'reminder_token'   => $token,
                'report_created_at' => $createdAt ?? $now,
                'updated_at'       => $now,
            ]
        );

        $wpdb->suppress_errors($suppress);
    }

    /** @return array<string, mixed>|null */
    public static function find(string $guid): ?array
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE report_guid = %s', self::table_name(), $guid),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * The lead for a report, creating a bare one first when the report
     * pre-dates this feature. Null when the guid isn't a report at all.
     *
     * @return array<string, mixed>|null
     */
    public static function ensure(string $guid): ?array
    {
        global $wpdb;

        $lead = self::find($guid);

        if ($lead !== null) {
            return $lead;
        }

        $report = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT consultant_id, person_name, person_email, created_at FROM %i WHERE guid = %s', YourPWR_Report_Repository::table_name(), $guid
            ),
            ARRAY_A
        );

        if (!$report) {
            return null;
        }

        self::create_for_report(
            $guid,
            $report['consultant_id'] !== null ? (int) $report['consultant_id'] : null,
            $report['person_name'],
            $report['person_email'],
            null,
            '',
            false,
            (string) $report['created_at']
        );

        return self::find($guid);
    }

    /**
     * Fills in leads for this advisor's older reports (made before leads
     * existed), a page at a time, reading the mobile number and top priority
     * out of each stored report. Called when the advisor opens their list.
     */
    public static function backfill_for_consultant(int $consultantId, int $limit = 20): void
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT r.guid, r.person_name, r.person_email, r.payload, r.created_at
                 FROM %i r
                 LEFT JOIN %i l ON l.report_guid = r.guid
                 WHERE r.consultant_id = %d AND l.id IS NULL
                 ORDER BY r.created_at DESC
                 LIMIT %d', YourPWR_Report_Repository::table_name(), self::table_name(), $consultantId, $limit
            ),
            ARRAY_A
        );

        foreach ($rows ?: [] as $row) {
            $payload = json_decode((string) $row['payload'], true);
            $payload = is_array($payload) ? $payload : [];

            self::create_for_report(
                (string) $row['guid'],
                $consultantId,
                $row['person_name'],
                $row['person_email'],
                self::mobile_from_report($payload),
                self::top_priority_from_report($payload),
                false,
                (string) $row['created_at']
            );
        }
    }

    /** @param array<string, mixed> $reportData */
    public static function mobile_from_report(array $reportData): string
    {
        return mb_substr(trim((string) ($reportData['rawProfile']['mobile'] ?? '')), 0, 40);
    }

    /** @param array<string, mixed> $reportData */
    public static function top_priority_from_report(array $reportData): string
    {
        $top = $reportData['dashboard']['topSystem'] ?? null;

        if (!is_array($top)) {
            return '';
        }

        return trim((string) ($top['name'] ?? $top['label'] ?? ''));
    }

    public static function record_open(string $guid): void
    {
        global $wpdb;

        $now = current_time('mysql', true);

        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET open_count = open_count + 1, last_opened_at = %s, updated_at = %s WHERE report_guid = %s', self::table_name(), $now, $now, $guid
        ));
    }

    public static function record_action(string $guid, string $action): void
    {
        global $wpdb;

        if (!isset(self::ACTIONS[$action])) {
            return;
        }

        $now = current_time('mysql', true);

        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET action_count = action_count + 1, last_action = %s, last_action_at = %s, updated_at = %s WHERE report_guid = %s', self::table_name(), $action, $now, $now, $guid
        ));
    }

    public static function record_request(string $guid, string $phone, string $time, string $note): void
    {
        global $wpdb;

        $now = current_time('mysql', true);

        $wpdb->update(
            self::table_name(),
            [
                'request_at'    => $now,
                'request_phone' => mb_substr($phone, 0, 40),
                'request_time'  => mb_substr($time, 0, 40),
                'request_note'  => mb_substr($note, 0, 500),
                'updated_at'    => $now,
            ],
            ['report_guid' => $guid],
            ['%s', '%s', '%s', '%s', '%s'],
            ['%s']
        );
    }

    /** @param 'open'|'action' $kind */
    public static function mark_alerted(string $guid, string $kind): void
    {
        global $wpdb;

        $column = $kind === 'open' ? 'last_open_alert_at' : 'last_action_alert_at';

        $wpdb->update(self::table_name(), [$column => current_time('mysql', true)], ['report_guid' => $guid], ['%s'], ['%s']);
    }

    /**
     * Sets a lead's status, only when it belongs to $consultantId. The lead
     * row is created first for an older report, so changing the status of a
     * row the list showed as "New" always works.
     */
    public static function set_status(string $guid, int $consultantId, string $status): bool
    {
        global $wpdb;

        if (!isset(self::STATUSES[$status])) {
            return false;
        }

        $lead = self::ensure($guid);

        if ($lead === null || (int) $lead['consultant_id'] !== $consultantId) {
            return false;
        }

        $ok = $wpdb->update(
            self::table_name(),
            ['status' => $status, 'updated_at' => current_time('mysql', true)],
            ['report_guid' => $guid, 'consultant_id' => $consultantId],
            ['%s', '%s'],
            ['%s', '%d']
        ) !== false;

        // A prospect who becomes a client is added to the advisor's contacts at the Client stage.
        if ($ok && $status === 'client' && (string) ($lead['status'] ?? '') !== 'client' && class_exists('YourPWR_Clients')) {
            YourPWR_Clients::lead_became_client($guid, $consultantId);
        }

        return $ok;
    }

    /**
     * One page of an advisor's prospects, newest first, with whatever lead
     * data exists (a report with no lead row yet reads as "new").
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public static function list_for_consultant(int $consultantId, string $status, int $page, int $perPage): array
    {
        global $wpdb;

        $reports = YourPWR_Report_Repository::table_name();
        $leads = self::table_name();
        $offset = max(0, ($page - 1) * $perPage);

        $more = $wpdb->prepare(' AND 1 = %d', 1);

        if ($status !== '' && isset(self::STATUSES[$status])) {
            $more .= $wpdb->prepare(" AND COALESCE(l.status, 'new') = %s", $status);
        }

        $total = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i r LEFT JOIN %i l ON l.report_guid = r.guid WHERE r.consultant_id = %d', $reports, $leads, $consultantId) . $more
        );

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.guid, r.person_name, r.person_email, r.created_at, r.last_viewed_at,
                        COALESCE(l.status, 'new') AS status, l.person_mobile, l.top_priority,
                        COALESCE(l.open_count, 0) AS open_count, l.last_opened_at,
                        l.last_action, l.last_action_at, COALESCE(l.action_count, 0) AS action_count,
                        l.request_at, l.request_phone, l.request_time, l.request_note,
                        COALESCE(l.reminder_consent, 0) AS reminder_consent
                 FROM %i r LEFT JOIN %i l ON l.report_guid = r.guid
                 WHERE r.consultant_id = %d",
                $reports,
                $leads,
                $consultantId
            ) . $more . $wpdb->prepare(' ORDER BY r.created_at DESC LIMIT %d OFFSET %d', $perPage, $offset),
            ARRAY_A
        );

        return ['items' => $rows ?: [], 'total' => $total];
    }

    /** @return array<string, int> status key => count (every status present) */
    public static function counts_for_consultant(int $consultantId): array
    {
        global $wpdb;

        $reports = YourPWR_Report_Repository::table_name();
        $leads = self::table_name();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT COALESCE(l.status, 'new') AS status, COUNT(*) AS cnt
                 FROM %i r LEFT JOIN %i l ON l.report_guid = r.guid
                 WHERE r.consultant_id = %d GROUP BY COALESCE(l.status, 'new')", $reports, $leads, $consultantId
            ),
            ARRAY_A
        );

        $counts = array_fill_keys(array_keys(self::STATUSES), 0);

        foreach ($rows ?: [] as $row) {
            if (isset($counts[$row['status']])) {
                $counts[$row['status']] = (int) $row['cnt'];
            }
        }

        return $counts;
    }

    /**
     * The headline numbers for the advisor hub's Home tab.
     *
     * "calls" is people who asked for a call and are still "new" (nobody has
     * dealt with them yet); "active" is anyone who re-opened their report or
     * tapped a contact button in the last 7 days; "month" is reports made in
     * the last 30 days.
     *
     * @return array{total: int, new: int, calls: int, active: int, month: int}
     */
    public static function summary_for_consultant(int $consultantId): array
    {
        global $wpdb;

        $reports = YourPWR_Report_Repository::table_name();
        $leads = self::table_name();
        $weekAgo = gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS);
        $monthAgo = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS total,
                        SUM(COALESCE(l.status, 'new') = 'new') AS new_count,
                        SUM(COALESCE(l.status, 'new') = 'new' AND l.request_at IS NOT NULL) AS calls,
                        SUM(l.last_opened_at >= %s OR l.last_action_at >= %s) AS active,
                        SUM(r.created_at >= %s) AS month
                 FROM %i r LEFT JOIN %i l ON l.report_guid = r.guid
                 WHERE r.consultant_id = %d", $weekAgo, $weekAgo, $monthAgo, $reports, $leads, $consultantId
            ),
            ARRAY_A
        );

        return [
            'total'  => (int) ($row['total'] ?? 0),
            'new'    => (int) ($row['new_count'] ?? 0),
            'calls'  => (int) ($row['calls'] ?? 0),
            'active' => (int) ($row['active'] ?? 0),
            'month'  => (int) ($row['month'] ?? 0),
        ];
    }

    /**
     * Who to look at first: prospects still "new", the ones who asked for a
     * call at the top, then the most recently active, then the newest.
     * Same row shape as list_for_consultant().
     *
     * @return list<array<string, mixed>>
     */
    public static function attention_for_consultant(int $consultantId, int $limit = 5): array
    {
        global $wpdb;

        $reports = YourPWR_Report_Repository::table_name();
        $leads = self::table_name();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.guid, r.person_name, r.person_email, r.created_at, r.last_viewed_at,
                        COALESCE(l.status, 'new') AS status, l.person_mobile, l.top_priority,
                        COALESCE(l.open_count, 0) AS open_count, l.last_opened_at,
                        l.last_action, l.last_action_at, COALESCE(l.action_count, 0) AS action_count,
                        l.request_at, l.request_phone, l.request_time, l.request_note,
                        COALESCE(l.reminder_consent, 0) AS reminder_consent
                 FROM %i r LEFT JOIN %i l ON l.report_guid = r.guid
                 WHERE r.consultant_id = %d AND COALESCE(l.status, 'new') = 'new'
                 ORDER BY (l.request_at IS NOT NULL) DESC,
                          GREATEST(COALESCE(l.last_action_at, '1970-01-01'), COALESCE(l.last_opened_at, '1970-01-01'), COALESCE(l.request_at, '1970-01-01')) DESC,
                          r.created_at DESC
                 LIMIT %d", $reports, $leads, $consultantId, $limit
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }

    /**
     * Prospect and "still new" counts for every advisor at once, for the
     * admin's advisors overview.
     *
     * @return array<int, array{total: int, new: int}> advisor id => counts
     */
    public static function counts_by_advisor(): array
    {
        global $wpdb;

        $reports = YourPWR_Report_Repository::table_name();
        $leads = self::table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- both tables are the plugin's own; there is no user input.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT r.consultant_id, COUNT(*) AS total, SUM(COALESCE(l.status, 'new') = 'new') AS new_count
                 FROM %i r LEFT JOIN %i l ON l.report_guid = r.guid
                 WHERE r.consultant_id IS NOT NULL GROUP BY r.consultant_id",
                $reports,
                $leads
            ),
            ARRAY_A
        );

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[(int) $row['consultant_id']] = ['total' => (int) $row['total'], 'new' => (int) $row['new_count']];
        }

        return $out;
    }

    /**
     * Prospects waiting on the booking nudge: agreed to reminders, still
     * "new" (the advisor hasn't marked them contacted), haven't asked for a
     * call or tapped a contact button, and their report is between
     * $olderThanDays and $youngerThanDays days old (a nudge sent weeks late
     * would read oddly, so older ones are simply never sent).
     *
     * @return list<array<string, mixed>>
     */
    public static function due_booking_nudges(int $olderThanDays, int $youngerThanDays, int $limit): array
    {
        global $wpdb;

        $cutoff = gmdate('Y-m-d H:i:s', time() - $olderThanDays * DAY_IN_SECONDS);
        $floor = gmdate('Y-m-d H:i:s', time() - $youngerThanDays * DAY_IN_SECONDS);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE reminder_consent = 1 AND reminder_stopped_at IS NULL AND nudge_sent_at IS NULL
                   AND status = 'new' AND request_at IS NULL AND action_count = 0
                   AND consultant_id IS NOT NULL AND person_email <> ''
                   AND report_created_at <= %s AND report_created_at > %s
                 ORDER BY report_created_at ASC LIMIT %d", self::table_name(), $cutoff, $floor, $limit
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }

    /**
     * Prospects due the retake reminder: agreed to reminders, report old
     * enough, no reminder sent yet, and no newer report from the same email
     * address with the same advisor (they have already retaken).
     *
     * @return list<array<string, mixed>>
     */
    public static function due_retake_reminders(int $olderThanDays, int $youngerThanDays, int $limit): array
    {
        global $wpdb;

        $cutoff = gmdate('Y-m-d H:i:s', time() - $olderThanDays * DAY_IN_SECONDS);
        $floor = gmdate('Y-m-d H:i:s', time() - $youngerThanDays * DAY_IN_SECONDS);
        $leads = self::table_name();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT l.* FROM %i l
                 WHERE l.reminder_consent = 1 AND l.reminder_stopped_at IS NULL AND l.retake_sent_at IS NULL
                   AND l.consultant_id IS NOT NULL AND l.person_email <> ''
                   AND l.report_created_at <= %s AND l.report_created_at > %s
                   AND NOT EXISTS (
                       SELECT 1 FROM %i n
                       WHERE n.person_email = l.person_email AND n.consultant_id = l.consultant_id
                         AND n.report_created_at > l.report_created_at
                   )
                 ORDER BY l.report_created_at ASC LIMIT %d", $leads, $cutoff, $floor, $leads, $limit
            ),
            ARRAY_A
        );

        return $rows ?: [];
    }

    public static function mark_nudge_sent(string $guid): void
    {
        global $wpdb;

        $wpdb->update(self::table_name(), ['nudge_sent_at' => current_time('mysql', true)], ['report_guid' => $guid], ['%s'], ['%s']);
    }

    public static function mark_retake_sent(string $guid): void
    {
        global $wpdb;

        $wpdb->update(self::table_name(), ['retake_sent_at' => current_time('mysql', true)], ['report_guid' => $guid], ['%s'], ['%s']);
    }

    /**
     * Stops every reminder for the person behind this token (and any other
     * lead with the same email and advisor, so a retake doesn't restart
     * them). True when the token matched a lead, including one already
     * stopped, so reusing a link never shows an error.
     */
    public static function stop_reminders_by_token(string $token): bool
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return false;
        }

        $leads = self::table_name();

        $lead = $wpdb->get_row(
            $wpdb->prepare('SELECT person_email, consultant_id FROM %i WHERE reminder_token = %s', $leads, $token),
            ARRAY_A
        );

        if (!$lead) {
            return false;
        }

        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET reminder_stopped_at = %s WHERE reminder_stopped_at IS NULL AND (reminder_token = %s OR (person_email = %s AND consultant_id = %d))', $leads, current_time('mysql', true), $token, (string) $lead['person_email'], (int) $lead['consultant_id']
        ));

        return true;
    }

    /** The email address behind a reminder stop code, or null if no report lead has it. */
    public static function email_for_reminder_token(string $token): ?string
    {
        global $wpdb;

        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        $email = $wpdb->get_var(
            $wpdb->prepare('SELECT person_email FROM %i WHERE reminder_token = %s LIMIT 1', self::table_name(), $token)
        );

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * Stops every report reminder for this email address and advisor. Used when
     * someone stops the unfinished-quiz reminder, so one click covers both.
     */
    public static function stop_reminders_for(string $email, int $consultantId): void
    {
        global $wpdb;

        $email = strtolower(trim($email));

        if ($email === '' || $consultantId <= 0) {
            return;
        }

        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET reminder_stopped_at = %s WHERE reminder_stopped_at IS NULL AND person_email = %s AND consultant_id = %d', self::table_name(), current_time('mysql', true), $email, $consultantId
        ));
    }
}
