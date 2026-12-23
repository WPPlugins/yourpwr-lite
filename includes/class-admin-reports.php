<?php

declare(strict_types=1);

use YourPWR\Assessment\Assessment;
use YourPWR\Reports\ReportDataBuilder;

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation values on an administrator-only screen (page number, search, filters); each change is made through a link or form that carries its own nonce.

/**
 * The wp-admin "Reports" screen — a simple, read-only list of every
 * generated report (who, which consultant, when, last viewed), each
 * linking straight out to that report's own public /yourpwr/r/{guid}/ page.
 * Filed as its own submenu under the Consultants CPT's menu (rather than a
 * separate top-level menu) since the two are already presented together
 * conceptually — "consultants" and "the reports their prospects
 * generated" — and a plugin with exactly one other admin screen doesn't
 * need its own top-level slot.
 *
 * Otherwise deliberately thin — no bulk actions, no editing the actual
 * content of a report. Two exceptions, both added 23 Sep 2026 at Simon's
 * request, now that every report keeps its raw submitted answers
 * (rawAnswers/rawProfile — see YourPWR_Quiz_Controller::handle_generate()):
 *
 *  - "Refresh Report" (on the View Answers screen) re-runs those same raw
 *    answers through today's ReportDataBuilder and overwrites the stored
 *    payload in place, so a report generated before a scoring, copy, or
 *    product change picks up that change without the prospect having to
 *    retake the quiz. The scoring engine already skips any question id it
 *    no longer recognises (see HealthProfileBuilder::build()), so this
 *    degrades gracefully rather than erroring when the assessment itself
 *    has changed since — see YourPWR_Admin_Reports::handle_refresh()'s own
 *    docblock for the caveats worth knowing before using it.
 *  - "Delete Report" permanently removes a report row — no undo, and the
 *    guid immediately stops resolving anywhere (public page, admin
 *    View Answers, any link already sent by email).
 */
class YourPWR_Admin_Reports
{
    private const PER_PAGE = 20;

    // Administrators only. Report payloads carry a prospect's name and email,
    // and "edit_posts" (which Contributors and Authors have) is far too wide a
    // door: the page can be opened by its address even when the menu entry is
    // hidden. Wellness Advisors see their own prospects in the Advisor Hub, not here.
    private const CAPABILITY = 'manage_options';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'YourPWR Reports',
            'Reports',
            self::CAPABILITY,
            'yourpwr-reports',
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $action = sanitize_key(YourPWR_Request::get_text('action'));
        $guid = YourPWR_Request::get_text('guid');

        if ($action === 'refresh-report' && $guid !== '') {
            check_admin_referer('yourpwr_refresh_report_' . $guid);
            self::handle_refresh($guid);
            return;
        }

        if ($action === 'delete-report' && $guid !== '') {
            check_admin_referer('yourpwr_delete_report_' . $guid);
            self::handle_delete($guid);
            return;
        }

        if ($action === 'view-answers') {
            self::render_answers($guid);
            return;
        }

        $paged = max(1, YourPWR_Request::get_int('paged'));
        $search = YourPWR_Request::get_text('s');

        $result = YourPWR_Report_Repository::paginate($paged, self::PER_PAGE, $search);
        $items = $result['items'];
        $total = $result['total'];
        $totalPages = (int) ceil($total / self::PER_PAGE);

        // Consultant names are looked up once per page of results, not per
        // row query-by-query — a plain in-memory map keyed by post ID,
        // built from just the consultant_ids actually present on this
        // page.
        $consultantIds = array_unique(array_filter(array_map(
            static fn($row) => $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null,
            $items
        )));

        $consultantNames = [];
        foreach ($consultantIds as $id) {
            $consultant = YourPWR_Wellness_Advisor::find_by_id($id);
            $consultantNames[$id] = $consultant['name'] ?? ('(deleted ' . YourPWR_Advisor_Title::get() . ')');
        }

        $kit = YourPWR_Admin_Kit::class;
        $kit::open_page(
            'Reports',
            'Every report your visitors have received. Open one to see what they answered.',
            'doc',
            [['label' => 'Home', 'url' => $kit::home_url()]],
            [$kit::chip(number_format($total) . ($total === 1 ? ' report' : ' reports'), 'soft')]
        );

        if (YourPWR_Request::get_text('deleted') === '1') {
            $kit::banner(esc_html('Report deleted.'), false, 'check');
        }

        ?>
        <?php if ($total > 0): ?>
            <div class="ypwr-tiles">
                <?php
                YourPWR_Output::html($kit::tile(self::list_url(), 'doc', number_format($total), $search !== '' ? 'Reports matching your search' : 'Reports in total'));
                if ($totalPages > 1) {
                    YourPWR_Output::html($kit::tile(self::list_url(), 'arrow', $paged . ' of ' . $totalPages, 'Page being shown'));
                }
                ?>
            </div>
        <?php endif; ?>

        <?php $kit::card_open('Find a report', 'edit', 'Search by name, email address or report ID.'); ?>
            <form method="get" class="ypwr-filter">
                <input type="hidden" name="page" value="yourpwr-reports">
                <label class="screen-reader-text" for="pwb-report-search">Search reports</label>
                <input type="search" id="pwb-report-search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Name, email or report ID">
                <input type="submit" class="ypwr-btn" value="Search Reports">
                <?php if ($search !== ''): ?>
                    <?php YourPWR_Output::html($kit::button('Clear search', self::list_url(), true)); ?>
                <?php endif; ?>
            </form>
        <?php $kit::card_close(); ?>

        <?php if (empty($items)): ?>
            <?php $kit::card_open('', ''); ?>
                <p><?php echo $search !== '' ? 'No reports match your search.' : 'No reports have been generated yet.'; ?></p>
            <?php $kit::card_close(); ?>
        <?php else: ?>

        <?php $kit::card_open('Submitted reports', 'users', 'Newest first.'); ?>
            <div class="ypwr-table-wrap">
            <table class="widefat">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th><?php echo esc_html(YourPWR_Advisor_Title::get()); ?></th>
                        <th>Generated</th>
                        <th>Last Viewed</th>
                        <th>Report</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $row): ?>
                    <?php
                    $reportUrl = home_url('/yourpwr/r/' . $row['guid'] . '/');
                    $consultantId = $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null;
                    $consultantName = $consultantId !== null ? ($consultantNames[$consultantId] ?? '') : '—';
                    ?>
                    <tr>
                        <td class="ypwr-name"><?php echo esc_html($row['person_name'] ?: '(not given)'); ?></td>
                        <td><?php echo $row['person_email'] ? esc_html($row['person_email']) : '—'; ?></td>
                        <td><?php echo esc_html($consultantName); ?></td>
                        <td><?php echo esc_html(self::format_datetime($row['created_at'])); ?></td>
                        <td><?php YourPWR_Output::html($row['last_viewed_at'] ? esc_html(self::format_datetime($row['last_viewed_at'])) : $kit::chip('Never', 'off')); ?></td>
                        <td class="ypwr-actions">
                            <a class="ypwr-btn is-ghost is-small" href="<?php echo esc_url($reportUrl); ?>" target="_blank" rel="noopener">View Report</a>
                            <a class="ypwr-btn is-ghost is-small" href="<?php echo esc_url(self::answers_url($row['guid'], $search, $paged)); ?>">View Answers</a>
                            <a class="ypwr-btn is-ghost is-small is-danger" href="<?php echo esc_url(self::delete_url($row['guid'])); ?>" onclick="return confirm('Permanently delete this report? This cannot be undone.');">Delete</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="ypwr-pager">
                    <span class="ypwr-pager-count"><?php echo number_format($total); ?> item<?php echo $total === 1 ? '' : 's'; ?></span>
                    <span class="ypwr-pager-links">
                        <?php
                        $baseArgs = ['page' => 'yourpwr-reports'];
                        if ($search !== '') {
                            $baseArgs['s'] = $search;
                        }
                        for ($i = 1; $i <= $totalPages; $i++):
                            $url = add_query_arg(array_merge($baseArgs, ['paged' => $i]), admin_url('admin.php'));
                            $class = $i === $paged ? 'ypwr-pill is-current' : 'ypwr-pill';
                            ?>
                            <a class="<?php echo esc_attr($class); ?>" href="<?php echo esc_url($url); ?>"><?php echo (int) $i; ?></a>
                        <?php endfor; ?>
                    </span>
                </div>
            <?php endif; ?>
        <?php $kit::card_close(); ?>

        <?php endif; ?>
        <?php
        $kit::close_page();
    }

    private static function format_datetime(?string $mysqlDatetime): string
    {
        if (!$mysqlDatetime) {
            return '—';
        }

        $timestamp = strtotime($mysqlDatetime . ' UTC');

        if ($timestamp === false) {
            return '—';
        }

        return date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $timestamp, false);
    }

    private static function answers_url(string $guid, string $search, int $paged): string
    {
        $args = [
            'page'      => 'yourpwr-reports',
            'action'    => 'view-answers',
            'guid'      => $guid,
            'paged'     => $paged,
        ];

        if ($search !== '') {
            $args['s'] = $search;
        }

        return add_query_arg($args, admin_url('admin.php'));
    }

    private static function refresh_url(string $guid): string
    {
        $url = add_query_arg(
            [
                'page'      => 'yourpwr-reports',
                'action'    => 'refresh-report',
                'guid'      => $guid,
            ],
            admin_url('admin.php')
        );

        return wp_nonce_url($url, 'yourpwr_refresh_report_' . $guid);
    }

    private static function delete_url(string $guid): string
    {
        $url = add_query_arg(
            [
                'page'      => 'yourpwr-reports',
                'action'    => 'delete-report',
                'guid'      => $guid,
            ],
            admin_url('admin.php')
        );

        return wp_nonce_url($url, 'yourpwr_delete_report_' . $guid);
    }

    private static function list_url(): string
    {
        return add_query_arg(
            ['page' => 'yourpwr-reports'],
            admin_url('admin.php')
        );
    }

    /**
     * Simon's request (21 Sep 2026): a consultant talking a prospect
     * through their report benefits from seeing exactly what they
     * answered, but that 68-question data dump has no place in the
     * prospect-facing report or PDF (which are meant to stay premium and
     * uncluttered) — so it lives here instead, one click away from the
     * report list, visible only to whoever can already see this admin
     * screen.
     *
     * Reads YourPWR_Report_Repository::find_by_guid_readonly() rather than
     * find_by_guid() so an admin/consultant checking answers never
     * overwrites the "Last Viewed" column, which is meant to reflect the
     * prospect's own visits to their report.
     */
    private static function render_answers(string $guid): void
    {
        $found = $guid !== '' ? YourPWR_Report_Repository::find_by_guid_readonly($guid) : null;
        $kit = YourPWR_Admin_Kit::class;
        $heroLinks = [['label' => 'All reports', 'url' => self::list_url()]];

        $reportData = $found !== null ? $found['reportData'] : [];
        $rawAnswers = $reportData['rawAnswers'] ?? null;
        $rawProfile = $reportData['rawProfile'] ?? null;
        $canRefresh = is_array($rawAnswers) && is_array($rawProfile);

        $personName = '';
        if ($canRefresh) {
            $personName = trim((string) ($rawProfile['first_name'] ?? '') . ' ' . (string) ($rawProfile['last_name'] ?? ''));
        }

        $chips = [];
        if ($found !== null) {
            $chips[] = $canRefresh ? $kit::chip('Answers on file', 'ok') : $kit::chip('No answers kept', 'attn');

            if ($found['consultantId'] !== null) {
                $advisor = YourPWR_Wellness_Advisor::find_by_id($found['consultantId']);
                $chips[] = $kit::chip('Advisor: ' . ($advisor['name'] ?? ('(deleted ' . YourPWR_Advisor_Title::get() . ')')), 'soft');
            }
        }

        $kit::open_page(
            $personName !== '' ? $personName : 'Submitted Answers',
            $found === null ? 'This report could not be opened.' : 'What this person told us when they took the assessment.',
            'doc',
            $heroLinks,
            $chips,
            'Submitted Answers'
        );

        if (YourPWR_Request::get_text('refreshed') === '1') {
            $kit::banner(esc_html('Report refreshed against today\'s scoring, copy and product catalogue.'), false, 'check');
        }

        if (YourPWR_Request::get_text('refresh_failed') === '1') {
            $message = YourPWR_Request::get_text('error', 'Something went wrong.');
            $kit::banner(esc_html('Could not refresh this report: ' . $message . ' The report was left unchanged.'), true);
        }

        if ($found === null) {
            $kit::banner(esc_html('That report could not be found.'), true);
            $kit::close_page();
            return;
        }

        $reportUrl = home_url('/yourpwr/r/' . $guid . '/');

        $kit::card_open('Report actions', 'bolt', 'Open the report, update it, or remove it.');
        echo '<div class="ypwr-action-row">';
        echo '<a class="ypwr-btn is-ghost" href="' . esc_url($reportUrl) . '" target="_blank" rel="noopener">View Report</a>';

        if ($canRefresh) {
            echo '<a class="ypwr-btn" href="' . esc_url(self::refresh_url($guid)) . '" onclick="return confirm(\'Refresh this report against today\\\'s scoring, copy and product catalogue? The prospect and consultant will see the updated version next time they open it.\');">Refresh Report</a>';
        }

        echo '<a class="ypwr-btn is-ghost is-danger" href="' . esc_url(self::delete_url($guid)) . '" onclick="return confirm(\'Permanently delete this report? This cannot be undone.\');">Delete Report</a>';
        echo '</div>';
        $kit::card_close();

        if (!$canRefresh) {
            $kit::banner(esc_html('This report was generated before answers started being kept for this screen, so there\'s nothing to show here (and it predates Report Refresh, so it can\'t be regenerated this way either). The report itself (scores and recommendations) is unaffected.'), true);
            $kit::close_page();
            return;
        }

        $knowledgePath = YOURPWR_PLUGIN_DIR . 'knowledgebase/assessment';
        $profileFields = json_decode((string) file_get_contents($knowledgePath . '/profile-fields.json'), true)['fields'] ?? [];
        $questions = json_decode((string) file_get_contents($knowledgePath . '/questions.json'), true) ?? [];

        // The profile answers are split into contact details, consent and
        // everything else purely for display; each row is formatted exactly
        // as before.
        $contactKeys = ['first_name', 'last_name', 'email', 'mobile'];
        $consentKeys = ['age_confirmation', 'privacy_consent', 'terms_consent', 'reminder_consent'];
        $fieldsIn = static fn(array $keys): array => array_values(array_filter($profileFields, static fn($field) => in_array($field['key'] ?? '', $keys, true)));
        $aboutFields = array_values(array_filter($profileFields, static fn($field) => !in_array($field['key'] ?? '', array_merge($contactKeys, $consentKeys), true)));

        $contactRows = self::format_profile_answers($fieldsIn($contactKeys), $rawProfile);
        $consentRows = self::format_profile_answers($fieldsIn($consentKeys), $rawProfile);
        $aboutRows = self::format_profile_answers($aboutFields, $rawProfile);

        if (!empty($contactRows) || !empty($consentRows)) {
            echo '<div class="ypwr-two">';

            if (!empty($contactRows)) {
                $kit::card_open('Contact', 'mail', 'How to reach them.');
                YourPWR_Output::html(self::render_answer_table($contactRows));
                $kit::card_close();
            }

            if (!empty($consentRows)) {
                $kit::card_open('Consent', 'shield', 'What they agreed to.');
                YourPWR_Output::html(self::render_answer_table($consentRows));
                $kit::card_close();
            }

            echo '</div>';
        }

        if (!empty($aboutRows) || (empty($contactRows) && empty($consentRows))) {
            $kit::card_open('About this person', 'user');
            YourPWR_Output::html(self::render_answer_table($aboutRows));
            $kit::card_close();
        }

        $sections = [
            'ENERGY'     => 'Energy & Foundations',
            'NUTRITION'  => 'Nutrition',
            'MIND'       => 'Mind',
            'BODY'       => 'Body',
            'LIFESTYLE'  => 'Lifestyle',
            'SLEEP'      => 'Sleep',
            'MEDICAL'    => 'Medical',
        ];

        $sectionIcons = [
            'ENERGY'    => 'bolt',
            'NUTRITION' => 'check',
            'MIND'      => 'chat',
            'BODY'      => 'user',
            'LIFESTYLE' => 'globe',
            'SLEEP'     => 'bell',
            'MEDICAL'   => 'shield',
        ];

        foreach ($sections as $page => $label) {
            $rows = self::format_question_answers($questions, $page, $rawAnswers);

            if (empty($rows)) {
                continue;
            }

            $kit::card_open($label, $sectionIcons[$page] ?? 'doc');
            YourPWR_Output::html(self::render_answer_table($rows));
            $kit::card_close();
        }

        $kit::close_page();
    }

    /**
     * Re-runs a report's originally-submitted answers through today's
     * ReportDataBuilder — same construction YourPWR_Quiz_Controller::
     * handle_generate() does at first-generation time — and overwrites
     * the stored payload with the result. Everything commercial (price,
     * shop links, images) is already re-resolved live on every view
     * regardless (see YourPWR_Report_Live_Data), so what this actually picks
     * up is everything that ISN'T live: scoring/weighting changes, new or
     * edited copy, a consultant's product/pack pin changed since, body
     * system descriptions, and so on.
     *
     * Worth knowing before using it: if the assessment's questions have
     * changed since this person answered (a question renamed, removed,
     * or added), the rebuild can only use answers that still exist —
     * HealthProfileBuilder::build() silently skips any answer whose
     * question id it no longer recognises, and a newly-added question
     * simply has no historical answer to draw on — so a refreshed report
     * can genuinely score differently to the one originally emailed. That
     * won't error, but it's a real behaviour change to be aware of,
     * which is why this is a manual, one-report-at-a-time button rather
     * than something that runs automatically.
     */
    private static function handle_refresh(string $guid): void
    {
        $found = YourPWR_Report_Repository::find_by_guid_readonly($guid);

        if ($found === null) {
            wp_die('That report could not be found.');
        }

        $reportData = $found['reportData'];
        $rawAnswers = $reportData['rawAnswers'] ?? null;
        $rawProfile = $reportData['rawProfile'] ?? null;

        if (!is_array($rawAnswers) || !is_array($rawProfile)) {
            self::redirect_to_answers($guid, ['refresh_failed' => '1', 'error' => 'this report predates Report Refresh (no stored answers to rebuild from)']);
            return;
        }

        try {
            $bareTheme = preg_replace('/^theme-/', '', (string) ($reportData['theme'] ?? 'theme-green'));

            $consultant = $found['consultantId'] !== null
                ? YourPWR_Wellness_Advisor::find_by_id($found['consultantId'])
                : null;

            $assessment = new Assessment(
                assessment: ['theme' => $bareTheme],
                person: $rawProfile,
                answers: $rawAnswers,
                bodySystems: [],
                preferences: $rawProfile['dietary_preferences'] ?? [],
                restrictions: $rawAnswers['SAF006'] ?? [],
                goals: $rawAnswers['PF014'] ?? []
            );

            $newReportData = (new ReportDataBuilder())->build(
                $assessment,
                $consultant['shopRegion'] ?? null,
                $consultant['pinnedProductId'] ?? null,
                $consultant['pinnedPackId'] ?? null,
                YourPWR_Edition::has_products()
            );

            $newReportData['theme'] = 'theme-' . $bareTheme;

            // Frozen exactly as they were — a refresh recomputes what the
            // engine makes of the answers, it never changes what was
            // actually submitted.
            $newReportData['rawAnswers'] = $rawAnswers;
            $newReportData['rawProfile'] = $rawProfile;

            // Same reasoning for the "retake & compare" fields (Simon's
            // call, 23 Sep 2026, added alongside Report Refresh): a refresh
            // updates what this report SHOWS, it never mints a new retake
            // code or discards a comparison someone may already be relying
            // on. Older reports predating this feature simply won't have
            // these keys, which ProgressSection already handles (renders
            // nothing rather than a broken callout).
            if (isset($reportData['progressCode'])) {
                $newReportData['progressCode'] = $reportData['progressCode'];
            }
            if (isset($reportData['retakeUrl'])) {
                $newReportData['retakeUrl'] = $reportData['retakeUrl'];
            }
            if (isset($reportData['progress'])) {
                $newReportData['progress'] = $reportData['progress'];
            }

            if (!YourPWR_Report_Repository::update_payload($guid, $newReportData)) {
                throw new \RuntimeException('the database update did not complete');
            }
        } catch (\Throwable $e) {
            error_log('[YourPWR] Report refresh failed for guid ' . $guid . ': ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records a failed refresh so the site owner can find the cause.
            self::redirect_to_answers($guid, ['refresh_failed' => '1', 'error' => $e->getMessage()]);
            return;
        }

        self::redirect_to_answers($guid, ['refreshed' => '1']);
    }

    private static function handle_delete(string $guid): void
    {
        // Removes the report's lead, progress snapshot and consent record too.
        YourPWR_Retention::delete_report($guid);

        wp_safe_redirect(add_query_arg(
            ['page' => 'yourpwr-reports', 'deleted' => '1'],
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * @param array<string, string> $extraArgs
     */
    private static function redirect_to_answers(string $guid, array $extraArgs): void
    {
        wp_safe_redirect(add_query_arg(
            array_merge(
                [
                    'page'      => 'yourpwr-reports',
                    'action'    => 'view-answers',
                    'guid'      => $guid,
                ],
                $extraArgs
            ),
            admin_url('admin.php')
        ));
        exit;
    }

    /**
     * @param array<int, array{id: string, key: string, label: string, type: string, options?: array}> $fields
     * @param array<string, mixed> $profile
     * @return array<int, array{label: string, value: string}>
     */
    private static function format_profile_answers(array $fields, array $profile): array
    {
        $rows = [];

        foreach ($fields as $field) {
            $key = $field['key'] ?? '';
            $value = $profile[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $rows[] = [
                'label' => $field['label'] ?? $key,
                'value' => self::format_answer_value($field, $value),
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $questions
     * @param array<string, mixed> $answers
     * @return array<int, array{label: string, value: string}>
     */
    private static function format_question_answers(array $questions, string $page, array $answers): array
    {
        $rows = [];

        foreach ($questions as $question) {
            if (($question['page'] ?? '') !== $page) {
                continue;
            }

            $value = $answers[$question['id'] ?? ''] ?? null;
            $isEmpty = is_array($value) ? empty($value) : ($value === null || $value === '');

            if ($isEmpty) {
                continue;
            }

            $rows[] = [
                'label' => $question['question'] ?? $question['id'] ?? '',
                'value' => self::format_answer_value($question, $value, 'answer_options', 'stored_values'),
            ];
        }

        return $rows;
    }

    /**
     * Resolves a stored value (or array of values, for a multi-select) back
     * to its human-readable label — profile fields keep their labels under
     * options[]['value'/'label'], questions.json keeps parallel
     * answer_options/stored_values arrays instead, hence the two optional
     * key-name parameters rather than one shared shape.
     *
     * @param array<string, mixed> $field
     * @param mixed $value
     */
    private static function format_answer_value(array $field, $value, ?string $labelsKey = null, ?string $valuesKey = null): string
    {
        $type = $field['type'] ?? $field['answer_type'] ?? '';

        if ($type === 'checkbox') {
            return ((string) $value === '1') ? 'Yes' : 'No';
        }

        $lookup = static function ($stored) use ($field, $labelsKey, $valuesKey): string {
            if ($labelsKey !== null && $valuesKey !== null) {
                // questions.json shape: parallel answer_options/stored_values arrays.
                foreach ($field[$valuesKey] ?? [] as $i => $storedValue) {
                    if ((string) $storedValue === (string) $stored) {
                        return (string) ($field[$labelsKey][$i] ?? $stored);
                    }
                }
                return (string) $stored;
            }

            // profile-fields.json shape: options[]['value'/'label'].
            foreach ($field['options'] ?? [] as $option) {
                if ((string) ($option['value'] ?? '') === (string) $stored) {
                    return (string) ($option['label'] ?? $stored);
                }
            }
            return (string) $stored;
        };

        if (is_array($value)) {
            return implode(', ', array_map($lookup, $value));
        }

        return $lookup($value);
    }

    /**
     * @param array<int, array{label: string, value: string}> $rows
     */
    private static function render_answer_table(array $rows): string
    {
        if (empty($rows)) {
            return '<p><em>Nothing recorded.</em></p>';
        }

        $html = '<div class="ypwr-table-wrap"><table class="widefat ypwr-answers"><tbody>';

        foreach ($rows as $row) {
            $value = $row['value'] === 'Yes'
                ? YourPWR_Admin_Kit::chip('Yes', 'ok')
                : ($row['value'] === 'No' ? YourPWR_Admin_Kit::chip('No', 'off') : esc_html($row['value']));
            $html .= '<tr><td>' . esc_html($row['label']) . '</td><td>' . $value . '</td></tr>';
        }

        $html .= '</tbody></table></div>';

        return $html;
    }
}
