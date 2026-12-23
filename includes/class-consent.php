<?php

declare(strict_types=1);

use YourPWR\Assessment\AssessmentLoader;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The wording and record of what someone agreed to on the About You page,
 * and the check that they are an adult.
 *
 * Wording. The three tick-boxes (privacy and health information, terms, and
 * "I am 18 or over") are built here from three settings: the name of the
 * business responsible for the answers, and the addresses of its privacy
 * policy and terms. The page shows exactly this wording.
 *
 * Record. Each wording is hashed. The first time a wording is shown, its full
 * text is added to a permanent list (yourpwr_consent_versions, no personal data).
 * When someone passes the About You page, a row is written to yourpwr_consent_log
 * with that hash, the name and addresses shown, which boxes they ticked and
 * when. It holds no answers, no contact details and no IP address. The row
 * belongs to the saved quiz while it exists, then to the report; it is deleted
 * with whichever it belongs to (YourPWR_Draft_Repository, YourPWR_Retention).
 *
 * Age. A person must tick "I am 18 or over" and give a year of birth that
 * makes them 18 or more. Anyone who does not is stopped with a plain message
 * and nothing is kept: the answers are cleared from the session and any saved
 * quiz is deleted. This applies whether or not save-and-resume is on.
 */
final class YourPWR_Consent
{
    public const OPTION_CONTROLLER = 'yourpwr_consent_controller_name';
    public const OPTION_PRIVACY_URL = 'yourpwr_consent_privacy_url';
    public const OPTION_TERMS_URL = 'yourpwr_consent_terms_url';
    public const OPTION_LINK_CHECKS = 'yourpwr_consent_link_checks';

    public const MIN_AGE = 18;

    public const FIELD_PRIVACY = 'PF018';
    public const FIELD_TERMS = 'PF019';
    public const FIELD_AGE = 'PF023';
    public const FIELD_REMINDER = 'PF022';
    public const FIELD_YEAR = 'PF005';

    private const SESSION_KEY = 'yourpwr_consent';


    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    /** Whether the controller name has been set by hand (as opposed to the default being used). */
    public static function controller_is_set(): bool
    {
        return trim((string) get_option(self::OPTION_CONTROLLER, '')) !== '';
    }

    /** The business responsible for the answers: the setting, else the edition's default. */
    public static function controller_name(): string
    {
        $name = trim((string) get_option(self::OPTION_CONTROLLER, ''));

        if ($name !== '') {
            return $name;
        }

        // The Synergy edition runs only on PRO360 sites. The generic edition is
        // sold to other businesses, so until they set the name it falls back to
        // the site title rather than naming a business they are not.
        if (YourPWR_Edition::current() === YourPWR_Edition::GENERIC) {
            $title = trim((string) get_bloginfo('name'));

            return $title !== '' ? $title : 'The business running this website';
        }

    }

    public static function privacy_url(): string
    {
        $url = trim((string) get_option(self::OPTION_PRIVACY_URL, ''));

        if ($url === '' && function_exists('get_privacy_policy_url')) {
            $url = (string) get_privacy_policy_url();
        }

        return $url;
    }

    public static function terms_url(): string
    {
        return trim((string) get_option(self::OPTION_TERMS_URL, ''));
    }

    /**
     * What still has to be filled in before the quiz may run. The consent
     * boxes name a business and link to its privacy policy and terms, so a
     * quiz without them would ask for consent to nothing. Empty when ready.
     *
     * The business name counts as set on the Synergy edition, which names its
     * own default. The privacy address counts as set when WordPress has a
     * Privacy Policy page chosen (Settings > Privacy), because that is what
     * the consent box then links to.
     *
     * @return array<string, string> setting key => plain-English name
     */
    public static function setup_missing(): array
    {
        $missing = [];

        if (!self::controller_is_set() && YourPWR_Edition::current() === YourPWR_Edition::GENERIC) {
            $missing['business'] = 'the name of the business responsible for the answers';
        }

        if (self::privacy_url() === '') {
            $missing['privacy'] = 'the address of your privacy policy';
        }

        if (self::terms_url() === '') {
            $missing['terms'] = 'the address of your terms and conditions';
        }

        return $missing;
    }

    /** An address that is safe to store and link to: http or https only, else empty. */
    public static function clean_url(string $url): string
    {
        $url = trim($url);

        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }

        return esc_url_raw($url);
    }

    // ------------------------------------------------------------------
    // Soft checks on the policy and terms addresses
    //
    // Nothing here blocks a save. A policy on another website is legitimate
    // (a group of sites sharing one policy, a hosted policy service), so the
    // aim is only to say what looks wrong in plain words.
    // ------------------------------------------------------------------

    /** Hosts that are obviously stand-ins, not a real policy page. */
    private const PLACEHOLDER_HOSTS = [
        'example.com', 'example.org', 'example.net', 'domain.com', 'yourdomain.com', 'yourwebsite.com',
        'yoursite.com', 'mywebsite.com', 'website.com', 'mybusiness.co.uk', 'yourbusiness.co.uk', 'mybusiness.com', 'yourbusiness.com',
    ];

    public static function link_host(string $url): string
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', $host) ?? $host;
    }

    public static function is_placeholder_host(string $host): bool
    {
        if ($host === '') {
            return false;
        }

        foreach (self::PLACEHOLDER_HOSTS as $p) {
            if ($host === $p || str_ends_with($host, '.' . $p)) {
                return true;
            }
        }

        return (bool) preg_match('/\.(example|test|invalid|localhost)$/', $host);
    }

    /** True when the address is on this site's own domain (or a subdomain of it, or the reverse). */
    public static function is_same_site_host(string $host, string $siteHost): bool
    {
        if ($host === '' || $siteHost === '') {
            return true;
        }

        return $host === $siteHost || str_ends_with($host, '.' . $siteHost) || str_ends_with($siteHost, '.' . $host);
    }

    /**
     * Loads the address once and remembers whether it worked. Called when the
     * settings are saved, never when a page is viewed. Skipped when WordPress
     * cannot make web requests (the unit tests).
     */
    public static function check_link_now(string $url): void
    {
        $checks = get_option(self::OPTION_LINK_CHECKS, []);
        $checks = is_array($checks) ? $checks : [];
        unset($checks[md5($url)]);


        update_option(self::OPTION_LINK_CHECKS, array_slice($checks, -10, null, true), false);
    }

    /**
     * Plain-English notes about one saved address. Empty when it looks fine.
     *
     * @return list<string>
     */
    public static function link_notes(string $url): array
    {
        $url = trim($url);

        if ($url === '') {
            return [];
        }

        $host = self::link_host($url);
        $siteHost = self::link_host((string) home_url());
        $notes = [];
        // A site that really is on a .test or .localhost address is not told its own address is a placeholder.
        $placeholder = self::is_placeholder_host($host) && $host !== $siteHost;

        if ($placeholder) {
            $notes[] = 'This looks like a placeholder address. Replace it with the real page before the quiz goes live.';
        } elseif (!self::is_same_site_host($host, $siteHost)) {
            $notes[] = 'This page is on another website (' . $host . '). Check that it covers the quiz on this site and names who is responsible for the answers.';
        }

        if (!$placeholder) {
            $checks = get_option(self::OPTION_LINK_CHECKS, []);
            $check = is_array($checks) ? ($checks[md5($url)] ?? null) : null;

            if (is_array($check)) {
                $code = (int) ($check['code'] ?? 0);

                if ($code === 0 || $code === 404 || $code === 410 || $code >= 500) {
                    $notes[] = 'This address did not load when it was checked, so people may see an error when they click it.';
                } elseif ($code === 401 || $code === 403 || $code === 429) {
                    $notes[] = 'The site refused the automatic check of this address. Open it in a browser to make sure it loads.';
                } elseif ($code >= 400) {
                    $notes[] = 'This address returned an error when it was checked, so people may see an error when they click it.';
                }
            }
        }

        return $notes;
    }

    // ------------------------------------------------------------------
    // Wording
    // ------------------------------------------------------------------

    /**
     * The Wellness Advisor looking after this visit, or null. The same person
     * the report step uses, so the box names whoever will actually receive the
     * report and answers.
     *
     * @return array<string, mixed>|null
     */
    public static function visit_advisor(): ?array
    {
        $id = YourPWR_Session::get('yourpwr_consultant_id') ?? YourPWR_Wellness_Advisor::default_advisor_id();

        return $id ? YourPWR_Wellness_Advisor::find_by_id((int) $id) : null;
    }

    /** The advisor's name as it can be shown to a visitor, or '' when there is none. */
    private static function advisor_name(?array $advisor): string
    {
        return $advisor !== null ? trim((string) ($advisor['name'] ?? '')) : '';
    }

    /** Whether the optional reminder box is offered for this advisor (site and advisor both have reminders on). */
    private static function reminder_offered(?array $advisor): bool
    {
        // Lite sends no reminder emails, so the box is never offered.
                return false;
    }

    /**
     * The words beside the optional reminder box. It says how many emails can
     * follow, who they are from and what each is, built from what is switched
     * on for this advisor, so the box never promises less than can be sent.
     */
    public static function reminder_text(array $advisor): string
    {
        $items = [];

        if (YourPWR_Draft_Service::enabled()) {
            $items[] = 'a nudge to finish my assessment if I leave it part-way';
        }

        $items[] = ('a nudge to book time with my ' . YourPWR_Advisor_Title::get());

        $last = array_pop($items);
        $list = $items === [] ? $last : implode(', ', $items) . ' and ' . $last;
        $count = count($items) + 1;
        $howMany = $count === 1 ? 'a reminder' : 'up to ' . ($count === 2 ? 'two' : 'three') . ' reminders';

        $from = self::advisor_name($advisor);
        $from = $from !== '' ? $from . ' and ' . self::controller_name() : self::controller_name();

        return 'Optional: email me ' . $howMany . ' over the next few months from ' . $from . ': ' . $list . '. Every email has a link to stop them.';
    }

    /**
     * The wording as it stands for this visit.
     *
     * @return array{privacy: string, terms: string, age: string, reminder: string, privacy_html: string, terms_html: string, age_html: string, controller_name: string, privacy_url: string, terms_url: string, hash: string, text: string}
     */
    public static function wording(): array
    {
        return self::wording_for(self::visit_advisor());
    }

    /**
     * The wording for a given advisor (null for none). The privacy box names the
     * advisor when there is one, because the report and answers go to them; the
     * reminder box is included only when it is offered. Every variant has its
     * own hash, so a person's record shows exactly what they saw.
     *
     * @param array<string, mixed>|null $advisor
     * @param bool|null $reminderOffered override for previews; null works it out
     */
    public static function wording_for(?array $advisor, ?bool $reminderOffered = null): array
    {
        $controller = self::controller_name();
        $privacyUrl = self::privacy_url();
        $termsUrl = self::terms_url();

        $savesDraft = YourPWR_Draft_Service::enabled();
        $days = $savesDraft ? YourPWR_Draft_Repository::expiry_days() : 0;

        $advisorName = self::advisor_name($advisor);
        $shareText = $advisorName !== '' ? ', and to share my report and answers with ' . $advisorName . (', my ' . YourPWR_Advisor_Title::get()) : '';

        $offered = ($reminderOffered ?? self::reminder_offered($advisor)) && $advisor !== null;
        $reminder = $offered ? self::reminder_text($advisor) : '';

        $privacyMid = ' to collect and use the health and lifestyle information in this assessment, such as medical history, symptoms, allergies, mood and dietary choices (including any answers I choose to add in my own words), to create my personalised report';
        // Mentioned only while the delete links are switched on, so the box never promises one that is not there.
        $deleteText = class_exists('YourPWR_Data_Deletion') && YourPWR_Data_Deletion::enabled()
            ? ', and delete my report and any saved answers from this website myself'
            : '';
        $privacyEnd = '. I can withdraw my consent at any time' . $deleteText . '.';
        $privacySave = $savesDraft
            ? ' If I stop part-way, my answers may be saved on this website for ' . $days . ' days so that I can carry on later.'
            : '';

        $privacy = 'I have read the Privacy Policy, and I give my explicit consent for ' . $controller . $privacyMid . $shareText . $privacyEnd . $privacySave;
        // One tick covers both the age confirmation and the terms (23 Oct 2026,
        // to keep About You short). The age line is therefore the same box as
        // the terms line; both answers are still recorded separately.
        $ageLead = 'I am ' . self::MIN_AGE . ' or over, and I agree to the ';
        $terms = $ageLead . 'Terms and Conditions.';
        $age = $terms;

        $privacyHtml = 'I have read the ' . self::link_html('Privacy Policy', $privacyUrl) . ', and I give my explicit consent for '
            . esc_html($controller . $privacyMid . $shareText . $privacyEnd . $privacySave);
        $termsHtml = esc_html($ageLead) . self::link_html('Terms and Conditions', $termsUrl) . '.';

        $lines = [$privacy, $terms];
        if ($reminder !== '') {
            $lines[] = $reminder;
        }
        $text = implode("\n", $lines);

        return [
            'privacy'         => $privacy,
            'terms'           => $terms,
            'age'             => $age,
            'reminder'        => $reminder,
            'privacy_html'    => $privacyHtml,
            'terms_html'      => $termsHtml,
            'age_html'        => $termsHtml,
            'controller_name' => $controller,
            'privacy_url'     => $privacyUrl,
            'terms_url'       => $termsUrl,
            'hash'            => hash('sha256', $controller . "\n" . $privacyUrl . "\n" . $termsUrl . "\n" . $text),
            'text'            => $text,
        ];
    }

    private static function link_html(string $text, string $url): string
    {
        $url = self::clean_url($url);

        if ($url === '') {
            return esc_html($text);
        }

        return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html($text) . '</a>';
    }

    /**
     * The profile-field changes that put this wording on the About You page.
     *
     * @return array<string, array{label: string, label_html: string}>
     */
    public static function field_overrides(): array
    {
        $w = self::wording();

        return [
            self::FIELD_PRIVACY => ['label' => $w['privacy'], 'label_html' => $w['privacy_html']],
            self::FIELD_TERMS   => ['label' => $w['terms'], 'label_html' => $w['terms_html']],
        ] + ($w['reminder'] !== '' ? [self::FIELD_REMINDER => ['label' => $w['reminder'], 'label_html' => esc_html($w['reminder'])]] : []);
    }

    public static function apply_to(AssessmentLoader $loader): void
    {
        $loader->withProfileFieldOverrides(self::field_overrides());
    }

    // ------------------------------------------------------------------
    // Age
    // ------------------------------------------------------------------

    /**
     * Why the About You answers do not pass the age check, or null when they do.
     * The tick itself is a required field, so a missing tick is caught with the
     * other required fields; this checks the year of birth.
     */
    public static function year_error(array $answers): ?string
    {
        $raw = trim((string) ($answers[self::FIELD_YEAR] ?? ''));

        if ($raw === '') {
            return null; // the required-field check reports it
        }

        $thisYear = (int) gmdate('Y');

        if (!preg_match('/^\d{4}$/', $raw) || (int) $raw < 1900 || (int) $raw > $thisYear) {
            return 'Please enter a valid year of birth, for example 1980.';
        }

        if ($thisYear - (int) $raw < self::MIN_AGE) {
            return 'This assessment is for people aged ' . self::MIN_AGE . ' or over.';
        }

        return null;
    }

    /** Whether the year of birth given is under the minimum age (a valid year, just too recent). */
    public static function is_under_age(array $answers): bool
    {
        $raw = trim((string) ($answers[self::FIELD_YEAR] ?? ''));

        if (!preg_match('/^\d{4}$/', $raw)) {
            return false;
        }

        $year = (int) $raw;
        $thisYear = (int) gmdate('Y');

        return $year >= 1900 && $year <= $thisYear && $thisYear - $year < self::MIN_AGE;
    }

    /** Whether the required boxes are all ticked (the age answer comes from the combined age and terms tick). */
    public static function boxes_ticked(array $answers): bool
    {
        return ($answers[self::FIELD_PRIVACY] ?? '') === '1'
            && ($answers[self::FIELD_TERMS] ?? '') === '1'
            && ($answers[self::FIELD_AGE] ?? '') === '1';
    }

    // ------------------------------------------------------------------
    // The record
    // ------------------------------------------------------------------

    /**
     * Called when the About You page passes its checks. Remembers, for this
     * visit, which wording was shown and what was ticked, and makes sure that
     * wording is in the permanent list. Never throws.
     */
    public static function remember(array $answers): void
    {
        try {
            $w = self::wording();

            YourPWR_Consent_Repository::register_version([
                'wording_hash'    => $w['hash'],
                'wording_text'    => $w['text'],
                'controller_name' => $w['controller_name'],
                'privacy_url'     => $w['privacy_url'],
                'terms_url'       => $w['terms_url'],
            ]);

            YourPWR_Session::set(self::SESSION_KEY, [
                'hash'            => $w['hash'],
                'controller_name' => $w['controller_name'],
                'privacy_url'     => $w['privacy_url'],
                'terms_url'       => $w['terms_url'],
                'ticked_privacy'  => ($answers[self::FIELD_PRIVACY] ?? '') === '1',
                'ticked_terms'    => ($answers[self::FIELD_TERMS] ?? '') === '1',
                'ticked_age'      => ($answers[self::FIELD_AGE] ?? '') === '1',
                'ticked_reminder' => ($answers[self::FIELD_REMINDER] ?? '') === '1',
            ]);
        } catch (\Throwable $e) {
            YourPWR_Logger::log('consent.remember_failed', ['error' => $e->getMessage()]);
        }
    }

    /** Forgets what was remembered (under-age, or the quiz is over). */
    public static function forget(): void
    {
        YourPWR_Session::forget(self::SESSION_KEY);
    }

    /**
     * Writes the consent row for a saved quiz and returns its id, or null.
     */
    public static function write_for_draft(int $draftId, array $answers, string $quizId): ?int
    {
        return self::write($answers, $quizId, $draftId, null);
    }

    /**
     * Ties the consent record to a finished report. If the saved quiz already
     * has a row, it is attached; otherwise (save-and-resume off, or no saved
     * quiz) a row is written now. Never throws, never blocks the report.
     *
     * @param array|null $draft the saved quiz for this browser, if any
     */
    public static function attach_to_report(string $guid, array $answers, string $quizId, ?array $draft = null): void
    {
        try {
            $consentId = $draft['consentId'] ?? null;

            if ($consentId !== null && YourPWR_Consent_Repository::attach_report((int) $consentId, $guid)) {
                return;
            }

            self::write($answers, $quizId, null, $guid);
        } catch (\Throwable $e) {
            YourPWR_Logger::log('consent.attach_failed', ['guid' => $guid, 'error' => $e->getMessage()]);
        }
    }

    private static function write(array $answers, string $quizId, ?int $draftId, ?string $guid): ?int
    {
        $seen = YourPWR_Session::get(self::SESSION_KEY) ?? null;

        // No record from this visit (a session that lost it): describe what is
        // known now. The answers still show what was ticked.
        if (!is_array($seen) || !isset($seen['hash'])) {
            if (!self::boxes_ticked($answers)) {
                return null; // nothing was agreed to, so there is nothing to record
            }

            self::remember($answers);
            $seen = YourPWR_Session::get(self::SESSION_KEY) ?? null;

            if (!is_array($seen)) {
                return null;
            }
        }

        try {
            return YourPWR_Consent_Repository::add_log([
                'draft_id'        => $draftId,
                'report_guid'     => $guid,
                'quiz_id'         => $quizId,
                'wording_hash'    => (string) $seen['hash'],
                'controller_name' => (string) $seen['controller_name'],
                'privacy_url'     => (string) $seen['privacy_url'],
                'terms_url'       => (string) $seen['terms_url'],
                'ticked_privacy'  => !empty($seen['ticked_privacy']),
                'ticked_terms'    => !empty($seen['ticked_terms']),
                'ticked_age'      => !empty($seen['ticked_age']),
                'ticked_reminder' => !empty($seen['ticked_reminder']),
            ]);
        } catch (\Throwable $e) {
            YourPWR_Logger::log('consent.write_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
