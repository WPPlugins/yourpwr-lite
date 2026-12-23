<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Storage for unfinished quizzes (save-and-resume).
 *
 * One row per quiz someone has started and not yet finished. The visit's session
 * stays the working store while the quiz runs; this table is the saved copy
 * that lets a person come back later. A row is created only after the person
 * has ticked the consent boxes, and is deleted when the report is made or
 * when it expires.
 *
 * Tokens are never stored, only their SHA-256 hashes:
 *  - token_hash       the token in the browser cookie and Copy link
 *  - mail_token_hash  the token in the most recent emailed link, replaced
 *                     each time a new link is sent so an older email stops
 *                     working
 *
 * Either token opens the draft (see find_by_token()). mail_sent_count and
 * mail_last_sent limit how often a link can be emailed.
 *
 * answers is JSON limited to ids the quiz defines (see
 * YourPWR_Answer_Whitelist). email is copied from the About You answer; there is
 * no separate email field. expires_at moves forward each time the draft is
 * saved, so a draft is kept for the expiry period after the person's last
 * visit and then removed.
 *
 * Reminder (Phase 6). A person who ticked the optional reminder box and gave an
 * email address gets one email, about two days before the saved answers expire.
 * reminder_token is the random code in that email's stop link (only in the
 * emailed link, never in the browser). reminder_sent_at makes it one email per
 * saved quiz. reminder_stopped_at is set when the person uses the stop link and
 * is never cleared: that saved quiz never emails them again.
 *
 * Every read treats an expired row as absent, even before the clean-up job
 * removes it.
 */
class YourPWR_Draft_Repository
{
    private const DB_VERSION = '1.2.0';
    private const DB_VERSION_OPTION = 'yourpwr_drafts_db_version';

    public const DEFAULT_EXPIRY_DAYS = 14;
    public const OPTION_EXPIRY_DAYS = 'yourpwr_draft_expiry_days';

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_drafts';
    }

    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            token_hash CHAR(64) NOT NULL,
            mail_token_hash CHAR(64) NULL,
            quiz_id VARCHAR(40) NOT NULL,
            def_version VARCHAR(20) NOT NULL,
            answers LONGTEXT NOT NULL,
            current_step VARCHAR(40) NOT NULL,
            context TEXT NULL,
            email VARCHAR(190) NULL,
            reminder_consent TINYINT(1) NOT NULL DEFAULT 0,
            consent_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            completed_at DATETIME NULL,
            mail_sent_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
            mail_last_sent DATETIME NULL,
            reminder_token CHAR(32) NULL,
            reminder_sent_at DATETIME NULL,
            reminder_stopped_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY mail_token_hash (mail_token_hash),
            KEY expires_at (expires_at),
            KEY reminder_token (reminder_token)
        ) {$charsetCollate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /** Days a draft is kept after its last save: the setting, else 14; never below 1 or above 90. */
    public static function expiry_days(): int
    {
        $days = (int) get_option(self::OPTION_EXPIRY_DAYS, self::DEFAULT_EXPIRY_DAYS);

        return max(1, min(90, $days > 0 ? $days : self::DEFAULT_EXPIRY_DAYS));
    }

    public static function hash_token(string $token): string
    {
        return hash('sha256', $token);
    }

    /** A new random token. The caller gives it to the browser and stores only its hash. */
    public static function new_token(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function expiry_from_now(): string
    {
        return gmdate('Y-m-d H:i:s', time() + self::expiry_days() * 86400);
    }

    /**
     * Creates a draft and returns its id (null if the insert failed).
     *
     * @param array{token_hash: string, quiz_id: string, def_version: string, answers: array, current_step: string, context?: array, email?: ?string, reminder_consent?: bool, consent_id?: ?int} $row
     */
    public static function create(array $row): ?int
    {
        global $wpdb;

        $now = self::now();

        $ok = $wpdb->insert(
            self::table_name(),
            [
                'token_hash'       => $row['token_hash'],
                'quiz_id'          => $row['quiz_id'],
                'def_version'      => $row['def_version'],
                'answers'          => wp_json_encode($row['answers']),
                'current_step'     => $row['current_step'],
                'context'          => wp_json_encode($row['context'] ?? []),
                'email'            => $row['email'] ?? null,
                'reminder_consent' => !empty($row['reminder_consent']) ? 1 : 0,
                'consent_id'       => $row['consent_id'] ?? null,
                'created_at'       => $now,
                'updated_at'       => $now,
                'expires_at'       => self::expiry_from_now(),
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']
        );

        return $ok ? (int) $wpdb->insert_id : null;
    }

    /**
     * The live draft for a cookie or link token, or null if there is none or
     * it has expired.
     *
     * @return array{id: int, quizId: string, defVersion: string, answers: array, currentStep: string, context: array, email: ?string, reminderConsent: bool, consentId: ?int, createdAt: string, updatedAt: string, expiresAt: string, mailSentCount: int, mailLastSent: ?string, reminderToken: ?string, reminderSentAt: ?string, reminderStoppedAt: ?string}|null
     */
    public static function find_by_token(string $token): ?array
    {
        global $wpdb;

        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        $table = self::table_name();
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE (token_hash = %s OR mail_token_hash = %s) AND completed_at IS NULL AND expires_at > %s LIMIT 1', $table, self::hash_token($token), self::hash_token($token), self::now()
            ),
            ARRAY_A
        );

        return is_array($row) ? self::hydrate($row) : null;
    }

    private static function hydrate(array $row): array
    {
        $answers = json_decode((string) $row['answers'], true);
        $context = json_decode((string) ($row['context'] ?? ''), true);

        return [
            'id'              => (int) $row['id'],
            'quizId'          => (string) $row['quiz_id'],
            'defVersion'      => (string) $row['def_version'],
            'answers'         => is_array($answers) ? $answers : [],
            'currentStep'     => (string) $row['current_step'],
            'context'         => is_array($context) ? $context : [],
            'email'           => $row['email'] !== null ? (string) $row['email'] : null,
            'reminderConsent' => (int) $row['reminder_consent'] === 1,
            'consentId'       => $row['consent_id'] !== null ? (int) $row['consent_id'] : null,
            'createdAt'       => (string) $row['created_at'],
            'updatedAt'       => (string) $row['updated_at'],
            'expiresAt'       => (string) $row['expires_at'],
            'mailSentCount'   => (int) ($row['mail_sent_count'] ?? 0),
            'mailLastSent'    => isset($row['mail_last_sent']) && $row['mail_last_sent'] !== null ? (string) $row['mail_last_sent'] : null,
            'reminderToken'     => isset($row['reminder_token']) && $row['reminder_token'] !== null ? (string) $row['reminder_token'] : null,
            'reminderSentAt'    => isset($row['reminder_sent_at']) && $row['reminder_sent_at'] !== null ? (string) $row['reminder_sent_at'] : null,
            'reminderStoppedAt' => isset($row['reminder_stopped_at']) && $row['reminder_stopped_at'] !== null ? (string) $row['reminder_stopped_at'] : null,
        ];
    }

    /** Saves the latest answers and moves the expiry date forward. */
    public static function save(int $id, array $answers, string $currentStep, array $context, ?string $email, bool $reminderConsent): bool
    {
        global $wpdb;

        $ok = $wpdb->update(
            self::table_name(),
            [
                'answers'          => wp_json_encode($answers),
                'current_step'     => $currentStep,
                'context'          => wp_json_encode($context),
                'email'            => $email,
                'reminder_consent' => $reminderConsent ? 1 : 0,
                'updated_at'       => self::now(),
                'expires_at'       => self::expiry_from_now(),
            ],
            ['id' => $id],
            ['%s', '%s', '%s', '%s', '%d', '%s', '%s'],
            ['%d']
        );

        return $ok !== false;
    }

    /**
     * Records that a resume link was emailed: the new link's token replaces the
     * previous one (so an older email stops working), and the send is counted
     * for the rate limit.
     */
    public static function record_mail_sent(int $id, string $mailToken): void
    {
        global $wpdb;

        $table = self::table_name();

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET mail_token_hash = %s, mail_sent_count = mail_sent_count + 1, mail_last_sent = %s WHERE id = %d', $table, self::hash_token($mailToken), self::now(), $id
            )
        );
    }

    /** Links a draft to its consent row (made just after the draft). */
    public static function set_consent_id(int $id, int $consentId): void
    {
        global $wpdb;

        $wpdb->update(self::table_name(), ['consent_id' => $consentId], ['id' => $id], ['%d'], ['%d']);
    }

    public static function delete(int $id): void
    {
        global $wpdb;

        // The consent record made for this draft goes with it, unless it has
        // since been attached to a report (that one lives and dies with the report).
        if (class_exists('YourPWR_Consent_Repository')) {
            YourPWR_Consent_Repository::delete_for_draft($id);
        }

        $wpdb->delete(self::table_name(), ['id' => $id], ['%d']);
    }

    /**
     * Deletes every saved quiz on this email address, with its consent record.
     * Used when someone deletes their report: anything saved under the same
     * address goes too. Returns how many went.
     */
    public static function delete_for_email(string $email): int
    {
        global $wpdb;

        $email = strtolower(trim($email));

        if ($email === '') {
            return 0;
        }

        $table = self::table_name();
        $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE LOWER(email) = %s', $table, $email));

        foreach ($ids as $id) {
            self::delete((int) $id);
        }

        return count($ids);
    }

    /**
     * Deletes drafts past their expiry date, oldest first, at most $limit at a
     * time. Returns how many went. The daily clean-up job calls this with a
     * larger limit; it is also called in small doses when a new draft is made
     * so a quiet site never holds expired answers for long.
     */
    public static function delete_expired(int $limit = 50): int
    {
        global $wpdb;

        $table = self::table_name();
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE expires_at <= %s ORDER BY expires_at ASC LIMIT %d', $table, self::now(), max(1, $limit)
            )
        );

        foreach ($ids as $id) {
            self::delete((int) $id);
        }

        return count($ids);
    }

    // ------------------------------------------------------------------
    // Unfinished-quiz reminder
    // ------------------------------------------------------------------

    /**
     * Saved quizzes due their one reminder: the person ticked the reminder box,
     * gave an email address, has not stopped reminders, has not had this one
     * yet, the saved answers expire within $beforeExpiryDays days (but have not
     * expired), and they last visited at least $idleDays days ago (so a very
     * short expiry setting never sends a reminder straight after they leave).
     *
     * @return list<array<string, mixed>> hydrated drafts, soonest-to-expire first
     */
    public static function due_reminders(int $beforeExpiryDays, int $idleDays, int $limit): array
    {
        global $wpdb;

        $table = self::table_name();
        $now = time();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
                 WHERE reminder_consent = 1 AND reminder_sent_at IS NULL AND reminder_stopped_at IS NULL
                   AND completed_at IS NULL AND email IS NOT NULL AND email <> ''
                   AND expires_at > %s AND expires_at <= %s AND updated_at <= %s
                 ORDER BY expires_at ASC LIMIT %d", $table, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + max(0, $beforeExpiryDays) * 86400), gmdate('Y-m-d H:i:s', $now - max(0, $idleDays) * 86400), max(1, $limit)
            ),
            ARRAY_A
        );

        return array_map([self::class, 'hydrate'], is_array($rows) ? $rows : []);
    }

    /**
     * Claims the reminder for a draft before it is sent, so two overlapping
     * cron runs cannot both send it. Stores the new link token (replacing any
     * earlier emailed link, as a new "email me a link" does) and the stop code
     * (kept if one already exists). True when this caller won the claim.
     */
    public static function claim_reminder(int $id, string $mailToken, string $stopToken): bool
    {
        global $wpdb;

        $table = self::table_name();

        $changed = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET reminder_sent_at = %s, mail_token_hash = %s, reminder_token = COALESCE(reminder_token, %s)
                 WHERE id = %d AND reminder_sent_at IS NULL AND reminder_stopped_at IS NULL AND completed_at IS NULL', $table, self::now(), self::hash_token($mailToken), $stopToken, $id
            )
        );

        return is_numeric($changed) && (int) $changed > 0;
    }

    /** Gives the reminder back when the email could not be sent, so the next run tries again. */
    public static function release_reminder(int $id): void
    {
        global $wpdb;

        $table = self::table_name();
        $wpdb->query($wpdb->prepare('UPDATE %i SET reminder_sent_at = NULL WHERE id = %d', $table, $id));
    }

    /** The stop code stored for a draft (the claim keeps an existing one), or null. */
    public static function reminder_token_for(int $id): ?string
    {
        global $wpdb;

        $table = self::table_name();
        $token = $wpdb->get_var($wpdb->prepare('SELECT reminder_token FROM %i WHERE id = %d', $table, $id));

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * Stops reminders for the saved quiz behind this stop code. Returns the
     * email address and advisor on the draft (so the caller can stop the same
     * person's report reminders), or null when no saved quiz has this code.
     * Matching a quiz that is already stopped still counts, so reusing a link
     * never errors.
     *
     * @return array{email: string, context: array}|null
     */
    public static function stop_reminder_by_token(string $token): ?array
    {
        global $wpdb;

        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }

        $table = self::table_name();
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, email, context FROM %i WHERE reminder_token = %s LIMIT 1', $table, $token), ARRAY_A);

        if (!is_array($row)) {
            return null;
        }

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET reminder_stopped_at = %s WHERE id = %d AND reminder_stopped_at IS NULL', $table, self::now(), (int) $row['id']
            )
        );

        $context = json_decode((string) ($row['context'] ?? ''), true);

        return ['email' => (string) ($row['email'] ?? ''), 'context' => is_array($context) ? $context : []];
    }

    /** Stops reminders for every saved quiz on this email address (used when a report-reminder stop link is used). */
    public static function stop_reminders_for_email(string $email): void
    {
        global $wpdb;

        $email = strtolower(trim($email));

        if ($email === '') {
            return;
        }

        $table = self::table_name();
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET reminder_stopped_at = %s WHERE reminder_stopped_at IS NULL AND LOWER(email) = %s', $table, self::now(), $email
            )
        );
    }

    /**
     * Saved quizzes on an email address (any capitals), for "export my data"
     * requests.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows_for_email(string $email): array
    {
        global $wpdb;

        $email = strtolower(trim($email));

        if ($email === '') {
            return [];
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE LOWER(email) = %s ORDER BY created_at ASC, id ASC', self::table_name(), $email),
            ARRAY_A
        );

        return is_array($rows) ? array_values(array_map([self::class, 'hydrate'], $rows)) : [];
    }
}
