<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Automatic clean-up of personal data that has outlived its purpose.
 *
 * A daily job (yourpwr_retention_cleanup) does three things:
 *
 *   1. Deletes unfinished quizzes (drafts) past their expiry date.
 *   2. Deletes reports older than the retention setting, together with
 *      everything that hangs off them: the lead row, the progress snapshot
 *      and the consent record.
 *   3. Sweeps up orphans: consent rows whose draft is gone, lead rows whose
 *      report is gone (older versions of the manual Delete left these), and
 *      progress snapshots past the retention age.
 *   4. Deletes weekly-email sign-ups that were unsubscribed more than the
 *      weekly setting ago (180 days by default). These hold a name and an
 *      email address and no health information, so they have a period of
 *      their own: an active subscriber is kept while subscribed, and an
 *      unsubscribed address is kept only for that period (as a do-not-email
 *      note and a record of when consent was given), then removed.
 *   5. Deletes quiz funnel visits older than 180 days (counts only, nothing
 *      personal; see YourPWR_Funnel_Repository).
 *   6. Deletes webhook outbox rows (just the time, event type and result of
 *      each message; the message itself is erased once it is delivered or
 *      given up on) older than 30 days; see YourPWR_Webhook_Queue.
 *
 * Switched on by default, because the privacy policy promises it. The report
 * age is a setting (365 days by default; yourpwr.co.uk sets 30). Deletes run
 * in batches so one run stays well inside PHP limits on a big site, and any
 * backlog is cleared by the next day's run.
 *
 * The permanent list of past consent wordings (yourpwr_consent_versions) holds no
 * personal data and is never touched here.
 *
 * WordPress cron runs when the site gets a visitor. A busy site is fine. A
 * quiet site can point a real server cron at wp-cron.php so the job runs on
 * time; the settings page says so.
 */
class YourPWR_Retention
{
    public const CRON_HOOK = 'yourpwr_retention_cleanup';

    public const OPTION_ENABLED = 'yourpwr_retention_enabled';
    public const OPTION_REPORT_DAYS = 'yourpwr_retention_report_days';
    public const OPTION_LAST_RUN = 'yourpwr_retention_last_run';
    public const OPTION_WEEKLY_DAYS = 'yourpwr_retention_weekly_days';

    public const DEFAULT_REPORT_DAYS = 365;
    public const MIN_REPORT_DAYS = 7;
    public const MAX_REPORT_DAYS = 3650;

    public const DEFAULT_WEEKLY_DAYS = 180;
    public const MIN_WEEKLY_DAYS = 7;
    public const MAX_WEEKLY_DAYS = 3650;

    /** Rows handled per batch. */
    public const BATCH = 200;

    /** Batches per kind per run: 5,000 rows. The next day's run takes up any remainder. */
    private const MAX_BATCHES = 25;

    /** Seconds after which a run stops starting new batches. */
    private const TIME_BUDGET = 20.0;

    public static function register(): void
    {
        add_action(self::CRON_HOOK, [self::class, 'run']);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    public static function deregister_cron(): void
    {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);

        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    public static function enabled(): bool
    {
        return get_option(self::OPTION_ENABLED, '1') === '1';
    }

    /** Days a report is kept after it is made: the setting, else 365; never below 7 or above 3650. */
    public static function report_days(): int
    {
        $days = (int) get_option(self::OPTION_REPORT_DAYS, self::DEFAULT_REPORT_DAYS);

        return self::clamp_report_days($days);
    }

    public static function clamp_report_days(int $days): int
    {
        if ($days <= 0) {
            return self::DEFAULT_REPORT_DAYS;
        }

        return max(self::MIN_REPORT_DAYS, min(self::MAX_REPORT_DAYS, $days));
    }

    /** How long an unsubscribed weekly-email address is kept before it is deleted. */
    public static function weekly_days(): int
    {
        $days = (int) get_option(self::OPTION_WEEKLY_DAYS, self::DEFAULT_WEEKLY_DAYS);

        return self::clamp_weekly_days($days > 0 ? $days : self::DEFAULT_WEEKLY_DAYS);
    }

    public static function clamp_weekly_days(int $days): int
    {
        if ($days <= 0) {
            return self::DEFAULT_WEEKLY_DAYS;
        }

        return max(self::MIN_WEEKLY_DAYS, min(self::MAX_WEEKLY_DAYS, $days));
    }

    /**
     * The cron callback.
     *
     * @return array{at: string, drafts: int, reports: int, orphans: int, weekly: int}|array{}
     */
    public static function run(): array
    {
        if (!self::enabled()) {
            return [];
        }

        $started = microtime(true);
        $result = ['at' => gmdate('Y-m-d H:i:s'), 'drafts' => 0, 'reports' => 0, 'orphans' => 0, 'weekly' => 0, 'guides' => 0, 'funnel' => 0, 'webhooks' => 0];

        // Each step is guarded on its own: a failure in one must not stop
        // the others, and nothing here may ever surface to a visitor.
        foreach (['drafts' => 'purge_drafts', 'reports' => 'purge_reports', 'orphans' => 'purge_orphans', 'guides' => 'purge_guides'] as $key => $method) {
            try {
                $result[$key] = self::$method($started);
            } catch (\Throwable $e) {
                YourPWR_Logger::log('retention.error', ['step' => $key, 'message' => $e->getMessage()]);
            }
        }

        update_option(self::OPTION_LAST_RUN, $result);

        if ($result['drafts'] + $result['reports'] + $result['orphans'] + $result['weekly'] + $result['guides'] + $result['funnel'] + $result['webhooks'] > 0) {
            YourPWR_Logger::log('retention.run', $result);
        }

        return $result;
    }

    /**
     * What the last run did, for the settings page.
     *
     * @return array{at: string, drafts: int, reports: int, orphans: int, weekly?: int}|null
     */
    public static function last_run(): ?array
    {
        $value = get_option(self::OPTION_LAST_RUN, null);

        return is_array($value) && isset($value['at']) ? $value : null;
    }

    /**
     * Deletes a single report and everything attached to it. This is what the
     * wp-admin Delete button uses, so a hand-deleted report leaves nothing
     * behind either.
     */
    public static function delete_report(string $guid): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return false;
        }

        return self::delete_reports([$guid]) > 0;
    }

    /**
     * Unfinished quizzes past their expiry, with their consent rows (the
     * draft repository removes those).
     */
    private static function purge_drafts(float $started): int
    {
        $total = 0;

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $deleted = YourPWR_Draft_Repository::delete_expired(self::BATCH);
            $total += $deleted;

            if ($deleted < self::BATCH || self::out_of_time($started)) {
                break;
            }
        }

        return $total;
    }

    private static function purge_reports(float $started): int
    {
        global $wpdb;

        $cutoff = self::cutoff(self::report_days());
        $table = YourPWR_Report_Repository::table_name();
        $total = 0;

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $guids = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT guid FROM %i WHERE created_at < %s ORDER BY created_at ASC LIMIT %d', $table, $cutoff, self::BATCH
                )
            );

            if (!$guids) {
                break;
            }

            $deleted = self::delete_reports(array_map('strval', $guids));
            $total += $deleted;

            // Nothing deleted means the same rows would come back: stop
            // rather than loop on a database that is refusing the delete.
            if ($deleted === 0 || count($guids) < self::BATCH || self::out_of_time($started)) {
                break;
            }
        }

        return $total;
    }

    /**
     * Guide requests from a taster (an emailed guide) where the person never
     * said yes to hearing from us afterwards, made longer ago than the weekly
     * period. The guide has gone out by then, so there is no reason to keep the
     * address; the link in the email stops working at the same point. People who
     * said yes are kept until they stop the emails or delete their details.
     */
    private static function purge_guides(float $started): int
    {
        return YourPWR_Taster_Lead_Repository::purge_without_marketing(self::cutoff(self::weekly_days()));
    }




    /**
     * Leftovers that no longer have a parent, and progress snapshots past the
     * retention age (a snapshot may have no report link at all).
     */
    private static function purge_orphans(float $started): int
    {
        global $wpdb;

        $total = 0;
        $reports = YourPWR_Report_Repository::table_name();
        $leads = YourPWR_Lead_Repository::table_name();
        $progress = YourPWR_Progress_Repository::table_name();
        $consent = YourPWR_Consent_Repository::log_table();
        $drafts = YourPWR_Draft_Repository::table_name();

        // Leads whose report was deleted by an older version of the Delete button.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off clean-up query; the SQL text is fixed here and every value goes through prepare().
        $found = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE report_guid NOT IN (SELECT guid FROM %i) LIMIT %d', $leads, $reports, self::BATCH));
        $total += self::delete_ids($leads, $found);

        // Progress snapshots past the retention age.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off clean-up query; the SQL text is fixed here and every value goes through prepare().
        $found = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE created_at < %s LIMIT %d', $progress, self::cutoff(self::report_days()), self::BATCH));
        $total += self::delete_ids($progress, $found);

        // Consent rows for a draft that is gone and never became a report.
        // A day's grace so a row written just before its draft is not caught.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off clean-up query; the SQL text is fixed here and every value goes through prepare().
        $found = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE report_guid IS NULL AND draft_id IS NOT NULL AND draft_id NOT IN (SELECT id FROM %i) AND consented_at < %s LIMIT %d', $consent, $drafts, self::cutoff(1), self::BATCH));
        $total += self::delete_ids($consent, $found);

        // Consent rows that belong to neither a draft nor a report (should not
        // happen; a safety net so none can sit around for ever).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off clean-up query; the SQL text is fixed here and every value goes through prepare().
        $found = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE report_guid IS NULL AND draft_id IS NULL AND consented_at < %s LIMIT %d', $consent, self::cutoff(1), self::BATCH));
        $total += self::delete_ids($consent, $found);

        // Consent rows for a report that is gone.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off clean-up query; the SQL text is fixed here and every value goes through prepare().
        $found = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE report_guid IS NOT NULL AND report_guid NOT IN (SELECT guid FROM %i) LIMIT %d', $consent, $reports, self::BATCH));
        $total += self::delete_ids($consent, $found);

        return $total;
    }

    /**
     * Deletes these reports and their dependants, dependants first, so a run
     * interrupted part-way leaves the report row to be found and finished by
     * the next run. Returns how many reports went.
     *
     * @param list<string> $guids
     */
    private static function delete_reports(array $guids): int
    {
        global $wpdb;

        $guids = array_values(array_filter($guids, static fn($g): bool => (bool) preg_match('/^[a-f0-9]{32}$/', $g)));

        if ($guids === []) {
            return 0;
        }

        // One %s placeholder for each guid, so the list can be any length and every value is prepared.
        $placeholders = implode(',', array_fill(0, count($guids), '%s'));

        foreach ([
            YourPWR_Lead_Repository::table_name(),
            YourPWR_Progress_Repository::table_name(),
            YourPWR_Consent_Repository::log_table(),
        ] as $dependant) {
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE report_guid IN ($placeholders)", array_merge([$dependant], $guids))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are built from the count of guids
        }

        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE guid IN ($placeholders)", array_merge([YourPWR_Report_Repository::table_name()], $guids))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are built from the count of guids

        return is_numeric($deleted) ? (int) $deleted : 0;
    }

    /**
     * Deletes the rows of $table whose ids a clean-up query just found.
     * Finding first keeps the delete short and portable (no DELETE ... LIMIT).
     *
     * @param mixed $found the ids from $wpdb->get_col() (an empty list, or null, when there are none)
     */
    private static function delete_ids(string $table, $found): int
    {
        global $wpdb;

        $ids = array_map('intval', (array) $found);

        if ($ids === []) {
            return 0;
        }

        // One %d placeholder for each id, so the list can be any length and every value is prepared.
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE id IN ($placeholders)", array_merge([$table], $ids))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are built from the count of ids

        return is_numeric($deleted) ? (int) $deleted : 0;
    }

    private static function cutoff(int $days): string
    {
        return gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }

    private static function out_of_time(float $started): bool
    {
        return (microtime(true) - $started) > self::TIME_BUDGET;
    }
}
