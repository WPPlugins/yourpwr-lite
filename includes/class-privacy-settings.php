<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * YourPWR > Privacy: the settings that decide what personal information the
 * plugin keeps and for how long, what people agree to, and whether they can
 * delete their own details. They used to sit on the main Settings page;
 * the option names are unchanged, so nothing needs moving or re-saving.
 *
 * Saving unfinished quizzes, the consent wording (business name, privacy and
 * terms addresses), letting people delete their own details, and the
 * automatic clean-up periods.
 */
final class YourPWR_Privacy_Settings
{
    public const PAGE_SLUG = 'yourpwr-privacy';

    private const CAPABILITY = 'manage_options';
    private const NONCE_ACTION = 'yourpwr_privacy_save';
    private const DOWNLOAD_NONCE = 'yourpwr_download_policy';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
        add_action('admin_post_yourpwr_download_policy', [self::class, 'download']);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'YourPWR Privacy',
            'Privacy',
            self::CAPABILITY,
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    /** Saves a posted form. Public so it can be exercised without the admin screen. */
    public static function save(array $post): void
    {
        update_option(YourPWR_Settings::OPTION_SAVE_RESUME_ENABLED, isset($post['yourpwr_save_resume_enabled']) ? '1' : '0');
        update_option(YourPWR_Data_Deletion::OPTION_ENABLED, isset($post['yourpwr_self_delete_enabled']) ? '1' : '0');
        update_option(YourPWR_Screening::OPTION_ENABLED, isset($post['yourpwr_screening_enabled']) ? '1' : '0');
        update_option(YourPWR_Consent::OPTION_CONTROLLER, mb_substr(sanitize_text_field(trim((string) ($post['yourpwr_consent_controller_name'] ?? ''))), 0, 190));
        update_option(YourPWR_Consent::OPTION_PRIVACY_URL, YourPWR_Consent::clean_url((string) ($post['yourpwr_consent_privacy_url'] ?? '')));
        update_option(YourPWR_Consent::OPTION_TERMS_URL, YourPWR_Consent::clean_url((string) ($post['yourpwr_consent_terms_url'] ?? '')));
        YourPWR_Consent::check_link_now((string) get_option(YourPWR_Consent::OPTION_PRIVACY_URL, ''));
        YourPWR_Consent::check_link_now((string) get_option(YourPWR_Consent::OPTION_TERMS_URL, ''));
        update_option(YourPWR_Retention::OPTION_ENABLED, isset($post['yourpwr_retention_enabled']) ? '1' : '0');
        update_option(YourPWR_Retention::OPTION_REPORT_DAYS, YourPWR_Retention::clamp_report_days((int) ($post['yourpwr_retention_report_days'] ?? 0)));
        update_option(YourPWR_Retention::OPTION_WEEKLY_DAYS, YourPWR_Retention::clamp_weekly_days((int) ($post['yourpwr_retention_weekly_days'] ?? 0)));

        $submittedDraftDays = (int) ($post['yourpwr_draft_expiry_days'] ?? 0);
        update_option(
            YourPWR_Draft_Repository::OPTION_EXPIRY_DAYS,
            max(1, min(90, $submittedDraftDays > 0 ? $submittedDraftDays : YourPWR_Draft_Repository::DEFAULT_EXPIRY_DAYS))
        );
    }

    /**
     * Things that make the current settings unsafe to rely on, as plain
     * sentences for the top of the page.
     *
     * @return list<string>
     */
    public static function warnings(): array
    {
        $warnings = [];
        $missing = YourPWR_Consent::setup_missing();

        if ($missing !== []) {
            $list = array_values($missing);
            $last = array_pop($list);
            $warnings[] = 'The quiz is switched off until you save ' . ($list === [] ? $last : implode(', ', $list) . ' and ' . $last) . ' below. Anyone who opens it is told it is not ready yet.';
        }

        if (!YourPWR_Retention::enabled()) {
            $warnings[] = 'Automatic clean-up is off. Reports and saved answers are being kept until someone deletes them by hand, which is unlikely to match what your privacy policy says.';
        }

        return $warnings;
    }

    /** admin-post handler: sends the policy wording as a file. */
    public static function download(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to download this.');
        }

        check_admin_referer(self::DOWNLOAD_NONCE);

        $format = (YourPWR_Request::get_text('format') === 'txt') ? 'txt' : 'html';
        $file = YourPWR_Privacy_Policy::file_for($format);

        nocache_headers();
        header('Content-Type: ' . $file['mime']);
        header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
        header('X-Content-Type-Options: nosniff');
        YourPWR_Output::stream((string) $file['body']);
        exit;
    }

    /** The Policy text tab: setup checks, the wording made from this site's settings, downloads and the pre-publish checklist. */
    private static function render_policy(): void
    {
        $baseUrl = admin_url('admin.php?page=' . self::PAGE_SLUG);
        $htmlUrl = wp_nonce_url(admin_url('admin-post.php?action=yourpwr_download_policy&format=html'), self::DOWNLOAD_NONCE);
        $txtUrl = wp_nonce_url(admin_url('admin-post.php?action=yourpwr_download_policy&format=txt'), self::DOWNLOAD_NONCE);
        $status = YourPWR_Privacy_Policy::status();
        $facts = YourPWR_Privacy_Policy::facts();
        $text = YourPWR_Privacy_Policy::to_text($facts);
        $kses = [
            'h2' => [], 'p' => [], 'ul' => [], 'li' => [], 'strong' => [], 'mark' => [],
            'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => [], 'td' => [],
        ];
        $kit = YourPWR_Admin_Kit::class;
        ?>
        <?php $kit::card_open('Policy wording', 'doc', 'A draft of a complete privacy policy page, made from the settings on this site.', '', 'is-soft'); ?>
        <p>
            A complete draft privacy policy page that says what this plugin does on this site, using the settings on the <a href="<?php echo esc_url($baseUrl); ?>">Settings tab</a>. Download it, fill in the highlighted [square brackets], keep or delete each section marked "Include this section if...", and use it to replace your whole privacy policy page rather than patching the old one. It is a starting point, <strong>not legal advice</strong>: a solicitor or data protection adviser should read your finished policy.
        </p>
        <?php $kit::card_close(); ?>

        <?php $kit::card_open('Setup checks', 'check', 'These need to be in place before the wording below is accurate.'); ?>
        <div class="ypwr-table-wrap">
        <table class="widefat striped ypwr-checks-table">
            <tbody>
                <?php foreach ($status as $row): ?>
                    <tr>
                        <td class="ypwr-checks-state"><?php YourPWR_Output::html($row[1] ? $kit::chip('Done', 'ok') : $kit::chip('Needs attention', 'attn')); ?></td>
                        <td><strong><?php echo esc_html($row[0]); ?></strong><?php if (!$row[1]): ?><br><span class="description"><?php echo esc_html($row[2]); ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php $kit::card_close(); ?>

        <?php $kit::card_open('Your policy wording', 'copy', 'Download it or copy it, then use it as your whole privacy policy page.'); ?>
        <p class="ypwr-toolbar">
            <?php YourPWR_Output::html($kit::button('Download as a web page (.html)', $htmlUrl)); ?>
            <?php YourPWR_Output::html($kit::button('Download as plain text (.txt)', $txtUrl, true)); ?>
            <button type="button" class="ypwr-btn is-ghost" id="pwr-copy-policy">Copy the text</button>
            <span id="pwr-copy-policy-done" class="description" role="status" aria-live="polite"></span>
        </p>
        <p class="description">The .html file opens in Word, Google Docs and any browser. Text in <mark>[square brackets]</mark> is something only you can fill in.</p>

        <div class="ypwr-policy-preview">
            <?php echo wp_kses(YourPWR_Privacy_Policy::to_fragment_html($facts), $kses); ?>
        </div>
        <textarea id="pwr-policy-text" class="ypwr-offscreen" readonly aria-hidden="true" tabindex="-1"><?php echo esc_textarea($text); ?></textarea>
        <?php $kit::card_close(); ?>

        <?php $kit::card_open('Before you publish', 'alert', 'Run through these before the policy goes live.'); ?>
        <ul class="ypwr-list">
            <?php foreach (YourPWR_Privacy_Policy::checklist() as $item): ?>
                <li><strong><?php echo esc_html($item[0]); ?></strong> <?php echo esc_html($item[1]); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php $kit::card_close(); ?>

        <?php
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $saved = false;

        if (isset($_POST['yourpwr_privacy_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['yourpwr_privacy_nonce'])), self::NONCE_ACTION)) {
            self::save(YourPWR_Request::post()); // nonce verified just above; save() sanitises each field.
            $saved = true;
        }

        $saveResumeEnabled = YourPWR_Settings::save_resume_enabled();
        $selfDeleteEnabled = YourPWR_Data_Deletion::enabled();
        $consentOptionController = (string) get_option(YourPWR_Consent::OPTION_CONTROLLER, '');
        $consentOptionPrivacy = (string) get_option(YourPWR_Consent::OPTION_PRIVACY_URL, '');
        $consentOptionTerms = (string) get_option(YourPWR_Consent::OPTION_TERMS_URL, '');
        $consentWording = YourPWR_Consent::wording_for(null);
        $consentWordingAdvisor = YourPWR_Consent::wording_for(['name' => '[advisor name]'], false);
        $retentionEnabled = YourPWR_Retention::enabled();
        $retentionReportDays = YourPWR_Retention::report_days();
        $draftExpiryDays = YourPWR_Draft_Repository::expiry_days();
        $retentionLastRun = YourPWR_Retention::last_run();
        $retentionNext = wp_next_scheduled(YourPWR_Retention::CRON_HOOK);
        $retentionWeeklyDays = YourPWR_Retention::weekly_days();
        $warnings = self::warnings();
        $tab = (YourPWR_Request::get_text('tab') === 'policy') ? 'policy' : 'settings';
        $baseUrl = admin_url('admin.php?page=' . self::PAGE_SLUG);
        $kit = YourPWR_Admin_Kit::class;

        $chips = [$retentionEnabled ? $kit::chip('Clean-up on', 'on') : $kit::chip('Clean-up off', 'attn')];

        $kit::open_page(
            'Privacy',
            'What the plugin keeps about the people who take the assessment, for how long, and what they agree to.',
            'shield',
            [
                ['label' => 'Home', 'url' => $kit::home_url()],
                ['label' => 'Settings', 'url' => admin_url('admin.php?page=yourpwr-settings')],
            ],
            $chips
        );

        if ($saved) {
            $kit::banner('<p>Privacy settings saved.</p>', false, 'check');
        }
        ?>
        <nav class="ypwr-nav ypwr-nav-links" aria-label="Privacy sections">
            <a href="<?php echo esc_url($baseUrl); ?>" class="ypwr-tab <?php echo $tab === 'settings' ? 'is-active nav-tab-active' : ''; ?>"<?php echo $tab === 'settings' ? ' aria-current="page"' : ''; ?>><?php YourPWR_Output::html($kit::icon('gear')); ?><span>Settings</span></a>
            <a href="<?php echo esc_url($baseUrl . '&tab=policy'); ?>" class="ypwr-tab <?php echo $tab === 'policy' ? 'is-active nav-tab-active' : ''; ?>"<?php echo $tab === 'policy' ? ' aria-current="page"' : ''; ?>><?php YourPWR_Output::html($kit::icon('doc')); ?><span>Policy text</span></a>
        </nav>
        <?php if ($tab === 'policy'): ?>
            <?php self::render_policy(); ?>
        <?php else: ?>
            <?php ob_start(); ?>
            <p>
                Your privacy policy needs to say the same things as the settings on this page, and the <a href="<?php echo esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG . '&tab=policy')); ?>">Policy text</a> tab writes that wording for you.
                Reminder emails and prospect alerts are under <a href="<?php echo esc_url(admin_url('admin.php?page=yourpwr-settings')); ?>">Settings</a>.
            </p>
            <p>
                When someone emails you asking for a copy of their details or for them to be deleted, use <a href="<?php echo esc_url(admin_url('export-personal-data.php')); ?>">Tools &rsaquo; Export Personal Data</a> or <a href="<?php echo esc_url(admin_url('erase-personal-data.php')); ?>">Erase Personal Data</a> and enter their email address. YourPWR's reports, answers, saved quizzes, guide requests and consent records are included.
            </p>
            <?php $introMore = (string) ob_get_clean(); ?>
            <?php $kit::card_open('What this page covers', 'info', 'What the plugin keeps about the people who take the assessment, for how long, what they agree to, and whether they can delete their own details.', '', 'is-soft'); ?>
            <?php YourPWR_Output::html($kit::more($introMore, 'Where to find the rest')); ?>
            <?php $kit::card_close(); ?>

            <?php foreach ($warnings as $warning): ?>
                <?php $kit::banner('<p>' . esc_html($warning) . '</p>', true); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped on this line. ?>
            <?php endforeach; ?>

            <form method="post" class="ypwr-form">
                <?php wp_nonce_field(self::NONCE_ACTION, 'yourpwr_privacy_nonce'); ?>

                <?php $kit::card_open('Quiz behaviour', 'check', 'Whether people can save a quiz part-way through, and the check-in questions.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">Saving unfinished quizzes</th>
                            <td>
                                <label class="ypwr-check" for="yourpwr_save_resume_enabled">
                                    <input type="checkbox" id="yourpwr_save_resume_enabled" name="yourpwr_save_resume_enabled" value="1" <?php checked($saveResumeEnabled); ?>>
                                    <span>Let people stop part-way through and carry on later from the same device</span>
                                </label>
                                <p class="description">Off by default, so you can update your privacy policy and cookie notice first. Your privacy policy needs to say this before you switch it on.</p>
                                <?php ob_start(); ?>
                                <p>When on, the quiz keeps a saved copy of someone's answers for <?php echo (int) YourPWR_Draft_Repository::expiry_days(); ?> days after their last visit, then deletes it. A saved copy is only started once they have ticked the privacy and terms boxes, and it is deleted when their report is made or if they choose to start again.</p>
                                <?php YourPWR_Output::html($kit::more((string) ob_get_clean())); ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Check-in questions</th>
                            <td>
                                <label class="ypwr-check" for="yourpwr_screening_enabled">
                                    <input type="checkbox" id="yourpwr_screening_enabled" name="yourpwr_screening_enabled" value="1" <?php checked(get_option(YourPWR_Screening::OPTION_ENABLED, '1') === '1'); ?>>
                                    <span>Ask five short eating check-in questions before the quiz</span>
                                </label>
                                <p class="description">On by default. Right after About You, people answer five yes/no questions about how they feel about eating.</p>
                                <?php ob_start(); ?>
                                <p>If two or more answers are &ldquo;Yes&rdquo;, the quiz stops and shows a kind message pointing to their GP and to support services, with no score, food list or plan. The answers are never saved, and the advisor only sees a count of how many people were stopped (Statistics page), and only when the person ticked the privacy box. Turn this off only if your own intake already screens people. The wording is a draft and should be read by a registered dietitian or nutritionist before you rely on it.</p>
                                <?php YourPWR_Output::html($kit::more((string) ob_get_clean())); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Privacy and consent wording', 'shield', 'The business name and links people see when they agree.'); ?>
                <div class="ypwr-subfield">
                    <label for="yourpwr_consent_controller_name">Business responsible for the answers</label>
                    <input type="text" class="regular-text" id="yourpwr_consent_controller_name" name="yourpwr_consent_controller_name" maxlength="190" value="<?php echo esc_attr($consentOptionController); ?>" placeholder="<?php echo esc_attr($consentWording['controller_name']); ?>">
                </div>
                <div class="ypwr-subfield">
                    <label for="yourpwr_consent_privacy_url">Privacy policy address</label>
                    <input type="url" class="regular-text" id="yourpwr_consent_privacy_url" name="yourpwr_consent_privacy_url" value="<?php echo esc_attr($consentOptionPrivacy); ?>" placeholder="<?php echo esc_attr($consentWording['privacy_url'] !== '' ? $consentWording['privacy_url'] : 'https://example.com/privacy-policy/'); ?>">
                <?php foreach (YourPWR_Consent::link_notes($consentOptionPrivacy) as $note) { $kit::banner('<p>' . esc_html($note) . '</p>', true); } ?>
                </div>
                <div class="ypwr-subfield">
                    <label for="yourpwr_consent_terms_url">Terms and conditions address</label>
                    <input type="url" class="regular-text" id="yourpwr_consent_terms_url" name="yourpwr_consent_terms_url" value="<?php echo esc_attr($consentOptionTerms); ?>" placeholder="https://example.com/terms/">
                <?php foreach (YourPWR_Consent::link_notes($consentOptionTerms) as $note) { $kit::banner('<p>' . esc_html($note) . '</p>', true); } ?>
                </div>
                <p class="description">
                    These are shown on the About You page and recorded when someone agrees. Use the full legal name of the business, as it appears in your privacy policy. Leave an address empty and that phrase shows without a link. When you change anything here, people who agree afterwards are recorded against the new wording; earlier records keep the wording they saw.
                </p>
                <?php if (!YourPWR_Consent::controller_is_set() && YourPWR_Edition::current() === YourPWR_Edition::GENERIC): ?>
                    <?php $kit::banner('<p>No business name saved yet, so your site title is being used. Enter your registered business name above.</p>', true); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text. ?>
                <?php endif; ?>
                <div class="ypwr-preview">
                    <p class="description"><strong>What people see now</strong> (wording version <?php echo esc_html(substr($consentWording['hash'], 0, 8)); ?>):</p>
                    <ul class="ypwr-list">
                        <li><?php echo wp_kses($consentWording['privacy_html'], ['a' => ['href' => [], 'target' => [], 'rel' => []]]); ?></li>
                        <li><?php echo wp_kses($consentWording['terms_html'], ['a' => ['href' => [], 'target' => [], 'rel' => []]]); ?></li>
                    </ul>
                    <p class="description"><strong>When someone comes through <?php echo esc_html(YourPWR_Advisor_Title::a()); ?></strong>, the first box also says their report and answers are shared with that advisor, and the optional reminder box is offered if reminders are on:</p>
                    <ul class="ypwr-list">
                        <li><?php echo wp_kses($consentWordingAdvisor['privacy_html'], ['a' => ['href' => [], 'target' => [], 'rel' => []]]); ?></li>
                    </ul>
                </div>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Deleting your own details', 'trash', 'Whether people can remove their own report and saved answers.', $selfDeleteEnabled ? $kit::chip('On', 'on') : $kit::chip('Off', 'off')); ?>
                <label class="ypwr-check" for="yourpwr_self_delete_enabled">
                    <input type="checkbox" id="yourpwr_self_delete_enabled" name="yourpwr_self_delete_enabled" value="1" <?php checked($selfDeleteEnabled); ?>>
                    <span>Let people delete their own report and saved answers</span>
                </label>
                <?php ob_start(); ?>
                <p>
                    On by default. When on, a "Delete this report and my details" link sits at the bottom of every report, a "delete your saved answers" link is under the saved-quiz panel, and the same links appear in the emails that carry a report or a saved-quiz link. The link first shows what will go and asks; nothing is deleted until the person presses the button. Deleting removes the report, the answers, contact details, the advisor's record of the prospect, any saved quiz under the same email address, and the consent record. Anything an advisor has already copied elsewhere, such as notes or an email, is theirs to remove. The consent wording mentions this when it is on.
                </p>
                <?php $deleteMore = (string) ob_get_clean(); ?>
                <p class="description">On by default. A &ldquo;Delete this report and my details&rdquo; link goes at the bottom of every report; nothing is deleted until the person presses the button.</p>
                <?php YourPWR_Output::html($kit::more($deleteMore)); ?>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Automatic clean-up', 'update', 'Delete old reports and unfinished quizzes without anyone having to remember.', $retentionEnabled ? $kit::chip('On', 'on') : $kit::chip('Off', 'attn')); ?>
                <label class="ypwr-check" for="yourpwr_retention_enabled">
                    <input type="checkbox" id="yourpwr_retention_enabled" name="yourpwr_retention_enabled" value="1" <?php checked($retentionEnabled); ?>>
                    <span>Delete old reports and unfinished quizzes automatically, once a day</span>
                </label>
                <div class="ypwr-inline-fields">
                    <div class="ypwr-subfield">
                        <label for="yourpwr_retention_report_days">Keep each report for (days)</label>
                        <input type="number" class="small-text" id="yourpwr_retention_report_days" name="yourpwr_retention_report_days" min="<?php echo (int) YourPWR_Retention::MIN_REPORT_DAYS; ?>" max="<?php echo (int) YourPWR_Retention::MAX_REPORT_DAYS; ?>" value="<?php echo (int) $retentionReportDays; ?>">
                    </div>
                    <div class="ypwr-subfield">
                        <label for="yourpwr_draft_expiry_days">Keep an unfinished quiz for (days after the last answer)</label>
                        <input type="number" class="small-text" id="yourpwr_draft_expiry_days" name="yourpwr_draft_expiry_days" min="1" max="90" value="<?php echo (int) $draftExpiryDays; ?>">
                    </div>
                    <div class="ypwr-subfield">
                        <label for="yourpwr_retention_weekly_days">Keep a guide request that did not agree to emails for (days)</label>
                        <input type="number" class="small-text" id="yourpwr_retention_weekly_days" name="yourpwr_retention_weekly_days" min="<?php echo (int) YourPWR_Retention::MIN_WEEKLY_DAYS; ?>" max="<?php echo (int) YourPWR_Retention::MAX_WEEKLY_DAYS; ?>" value="<?php echo (int) $retentionWeeklyDays; ?>">
                    </div>
                </div>
                <?php ob_start(); ?>
                <p>
                    When a report is deleted, so are its prospect follow-up record, its progress snapshot and its consent record. The default is 365 days for reports and 14 days for unfinished quizzes. A guide request that did not agree to emails is kept for the number of days above (180 by default), then deleted. Whatever you set here, your privacy policy must state the same periods. Deleting is permanent.
                </p>
                <?php $retentionMore = (string) ob_get_clean(); ?>
                <p class="description">Whatever you set here, your privacy policy must state the same periods. Deleting is permanent.</p>
                <?php YourPWR_Output::html($kit::more($retentionMore)); ?>
                <?php if (!$retentionEnabled): ?>
                    <?php $kit::banner('<p>Automatic clean-up is off. Reports and saved answers are being kept until someone deletes them by hand, which is unlikely to match what your privacy policy says.</p>', true); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed text. ?>
                <?php endif; ?>
                <p class="description">
                    <?php if ($retentionLastRun !== null): ?>
                        Last run: <?php echo esc_html((string) $retentionLastRun['at']); ?> UTC. Removed: <?php echo (int) $retentionLastRun['drafts']; ?> unfinished quizzes, <?php echo (int) $retentionLastRun['reports']; ?> reports, <?php echo (int) $retentionLastRun['orphans']; ?> leftover records, <?php echo (int) ($retentionLastRun['guides'] ?? 0); ?> old guide requests.
                    <?php else: ?>
                        Has not run yet.
                    <?php endif; ?>
                    <?php if ($retentionNext): ?>
                        Next run: <?php echo esc_html(gmdate('Y-m-d H:i', (int) $retentionNext)); ?> UTC.
                    <?php endif; ?>
                    WordPress runs the job when someone visits your site. On a quiet site, ask your host to run <code>wp-cron.php</code> from a real server cron job every hour, so the clean-up is never late.
                </p>
                <?php $kit::card_close(); ?>

                <div class="ypwr-savebar">
                    <p data-ypwr-clean>Changes apply to the whole site as soon as you save.</p>
                    <p class="ypwr-dirty" data-ypwr-dirty hidden>You have changes that are not saved yet.</p>
                    <?php submit_button('Save privacy settings', 'primary ypwr-btn', 'submit', false); ?>
                </div>
            </form>
        <?php endif; ?>
        <?php
        $kit::close_page();
    }
}
