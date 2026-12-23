<?php

declare(strict_types=1);

use YourPWR\Assessment\QuizController as EngineQuizController;
use YourPWR\Assessment\VisibilityEvaluator;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Save-and-resume for the quiz.
 *
 * The visit's session (see YourPWR_Session) is still where a quiz runs. This class keeps a saved copy
 * (a "draft", see YourPWR_Draft_Repository) that survives the session, so a
 * person can close the browser and carry on later from the same device.
 *
 * When it is switched on:
 *  - a draft is created when the About You page is submitted with the
 *    consent boxes ticked, and the browser gets a cookie holding a random
 *    token (only the token's hash is stored);
 *  - every later section that passes its checks saves the answers and moves
 *    the expiry date forward;
 *  - coming back, the welcome page offers Continue or Start again; Continue
 *    puts the answers back in the session and lands on the first page that
 *    still needs an answer;
 *  - generating the report deletes the draft.
 *
 * A draft never blocks or breaks the quiz: every save is wrapped so a problem
 * is logged and the quiz carries on from the session as it always has.
 *
 * Off by default for now (see YourPWR_Settings::save_resume_enabled()) until the
 * privacy policy and cookie notice that describe it are live.
 */
final class YourPWR_Draft_Service
{
    public const COOKIE = 'yourpwr_draft';

    /** @var ?callable(string, string, array): void  For tests: replaces setcookie(). */
    public static $cookieWriter = null;

    private static ?array $cache = null;
    private static bool $cached = false;

    public static function enabled(): bool
    {
        // A taster is not saved: it is a few minutes long and makes no report.
        if (class_exists('YourPWR_Taster') && YourPWR_Taster::active()) {
            return false;
        }

        return YourPWR_Settings::save_resume_enabled();
    }

    /** For tests and after any change to the stored draft. */
    public static function reset_cache(): void
    {
        self::$cache = null;
        self::$cached = false;
    }

    /** The token in this browser's cookie, if it is the right shape. */
    public static function cookie_token(): ?string
    {
        $token = isset($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : null;

        return is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) === 1 ? $token : null;
    }

    /** The live draft for this browser, or null. Off means always null. */
    public static function current(): ?array
    {
        if (!self::enabled()) {
            return null;
        }

        if (self::$cached) {
            return self::$cache;
        }

        $token = self::cookie_token();
        self::$cache = $token !== null ? YourPWR_Draft_Repository::find_by_token($token) : null;
        self::$cached = true;

        return self::$cache;
    }

    /**
     * Called by the quiz each time a section passes its checks.
     *
     * @param array $page      the page just submitted (its "type" is used)
     * @param array $answers   all answers so far
     * @param string $nextStep the page the person goes to next
     */
    public static function after_section(array $page, array $answers, string $nextStep): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            $draft = self::current();
            $context = self::context();
            $email = self::email($answers);
            $reminder = ($answers['PF022'] ?? '') === '1';

            if ($draft !== null) {
                YourPWR_Draft_Repository::save($draft['id'], $answers, $nextStep, $context, $email, $reminder);
                self::reset_cache();

                return;
            }

            // A new draft only starts from the About You page, and only once
            // the consent boxes on it are ticked and the age check is passed.
            if (($page['type'] ?? '') !== 'profile'
                || !YourPWR_Consent::boxes_ticked($answers)
                || YourPWR_Consent::year_error($answers) !== null) {
                return;
            }

            self::start($answers, $nextStep, $context, $email, $reminder);
        } catch (\Throwable $e) {
            YourPWR_Logger::log('draft.save_failed', ['error' => $e->getMessage()]);
        }
    }

    private static function start(array $answers, string $nextStep, array $context, ?string $email, bool $reminder): void
    {
        $quizId = YourPWR_Quiz_Registry::current_id();
        $definition = YourPWR_Quiz_Registry::definition($quizId);
        $token = YourPWR_Draft_Repository::new_token();

        $id = YourPWR_Draft_Repository::create([
            'token_hash'       => YourPWR_Draft_Repository::hash_token($token),
            'quiz_id'          => $quizId,
            'def_version'      => $definition['version'] ?? '1',
            'answers'          => $answers,
            'current_step'     => $nextStep,
            'context'          => $context,
            'email'            => $email,
            'reminder_consent' => $reminder,
        ]);

        if ($id === null) {
            return;
        }

        // No saved quiz without its consent record: if the record cannot be
        // written, the saved copy is dropped and the quiz carries on from the
        // session alone.
        $consentId = YourPWR_Consent::write_for_draft($id, $answers, $quizId);

        if ($consentId === null) {
            YourPWR_Draft_Repository::delete($id);
            YourPWR_Logger::log('draft.no_consent_row', ['draft' => $id]);

            return;
        }

        YourPWR_Draft_Repository::set_consent_id($id, $consentId);

        self::set_cookie($token);
        self::reset_cache();

        // A little housekeeping each time a draft is made, so expired answers
        // never sit around on a quiet site. The daily job does the real work.
        YourPWR_Draft_Repository::delete_expired(50);

        YourPWR_Event_Repository::log('draft_started', self::consultant_id($context));
    }

    /**
     * Puts a draft's answers back into the session. Returns the page to land
     * on: the first page that still has a required question unanswered.
     */
    public static function restore(array $draft, EngineQuizController $quiz): string
    {
        $answers = $draft['answers'];

        YourPWR_Session::set('answers', $answers);

        if (YourPWR_Quiz_Registry::exists($draft['quizId'])) {
            YourPWR_Session::set('yourpwr_quiz_id', $draft['quizId']);
        }

        $context = $draft['context'];

        // An advisor link followed on this visit wins over the one saved.
        if (empty(YourPWR_Session::get('yourpwr_consultant_id'))) {
            $advisorId = self::consultant_id($context);

            if ($advisorId !== null && YourPWR_Wellness_Advisor::is_active_advisor($advisorId)) {
                YourPWR_Session::set('yourpwr_consultant_id', $advisorId);
            }
        }

        if (empty(YourPWR_Session::get('theme')) && is_string($context['theme'] ?? null) && $context['theme'] !== '') {
            YourPWR_Session::set('theme', $context['theme']);
        }

        if (empty(YourPWR_Session::get('yourpwr_compare_code')) && is_string($context['compare_code'] ?? null) && $context['compare_code'] !== '') {
            YourPWR_Session::set('yourpwr_compare_code', $context['compare_code']);
        }

        YourPWR_Session::forget('yourpwr_pending_prefill_answers');


        $landing = self::first_incomplete_page($quiz, $answers);
        YourPWR_Session::set('current_step', $landing);

        YourPWR_Event_Repository::log('draft_resumed', self::consultant_id($context));

        return $landing;
    }

    /** Silent restore of answers only, when the session has lost them but this browser still has a draft. */
    public static function restore_answers_only(array $draft): void
    {
        YourPWR_Session::set('answers', $draft['answers']);

        if (YourPWR_Quiz_Registry::exists($draft['quizId'])) {
            YourPWR_Session::set('yourpwr_quiz_id', $draft['quizId']);
        }
    }

    /** "Start again": removes the saved draft and the cookie. */
    public static function discard(): void
    {
        $draft = self::current();

        if ($draft !== null) {
            YourPWR_Draft_Repository::delete($draft['id']);
            YourPWR_Event_Repository::log('draft_discarded', self::consultant_id($draft['context']));
        }

        self::clear_cookie();
        self::reset_cache();
    }

    /** The report has been made: the draft has done its job. */
    public static function complete(): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            $draft = self::current();

            if ($draft !== null) {
                YourPWR_Draft_Repository::delete($draft['id']);
                YourPWR_Event_Repository::log('draft_completed', self::consultant_id($draft['context']));
            }

            self::clear_cookie();
            self::reset_cache();
        } catch (\Throwable $e) {
            YourPWR_Logger::log('draft.complete_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The first page, in quiz order, that still has a required question
     * unanswered. If everything is answered, the finish page; if the quiz has
     * none, its last page.
     */
    public static function first_incomplete_page(EngineQuizController $quiz, array $answers): string
    {
        $lastId = 'WELCOME';

        foreach ($quiz->pages() as $quizPage) {
            $id = (string) ($quizPage['id'] ?? '');
            $type = (string) ($quizPage['type'] ?? '');

            if ($type === 'welcome') {
                continue;
            }

            if ($type === 'finish') {
                return $id;
            }

            $lastId = $id;

            if (!self::page_complete($quiz->pageComponents($id, $answers), $answers)) {
                return $id;
            }
        }

        return $lastId;
    }

    /** True when every required, visible field and question on the page has an answer. */
    public static function page_complete(array $page, array $answers): bool
    {
        foreach ($page['components'] ?? [] as $component) {
            $type = $component['type'] ?? '';

            if ($type === 'profile') {
                $field = $component['field'] ?? [];

                if (empty($field['required'])) {
                    continue;
                }

                $value = $answers[$field['id'] ?? ''] ?? null;
                $empty = match ($field['type'] ?? '') {
                    'checkbox'     => empty($value) || (string) $value === '0',
                    'multi_select' => empty($value) || (is_array($value) && count($value) === 0),
                    default        => trim((string) (is_array($value) ? '' : $value)) === '',
                };

                if ($empty) {
                    return false;
                }

                continue;
            }

            if ($type !== 'question') {
                continue;
            }

            $question = $component['question'] ?? [];

            if (!VisibilityEvaluator::isVisible($question, $answers)) {
                continue;
            }

            if (!empty($question['required'])) {
                $value = $answers[$question['id']] ?? null;
                $empty = match ($question['answer_type'] ?? '') {
                    'multi_select' => empty($value) || (is_array($value) && count($value) === 0),
                    default        => trim((string) (is_array($value) ? '' : $value)) === '',
                };

                if ($empty) {
                    return false;
                }
            }

            $followUp = $question['follow_up'] ?? null;

            if ($followUp && !empty($followUp['required'])) {
                $parent = $answers[$question['id']] ?? null;
                $showIf = $followUp['show_if'] ?? [];
                $shown = match ($showIf['operator'] ?? '') {
                    'equals'   => (string) (is_array($parent) ? '' : $parent) === (string) ($showIf['value'] ?? ''),
                    'contains' => is_array($parent) && in_array((string) ($showIf['value'] ?? ''), array_map('strval', $parent), true),
                    default    => false,
                };

                if ($shown && trim((string) ($answers[$followUp['id']] ?? '')) === '') {
                    return false;
                }
            }
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Carrying on from another place: emailed link and copy link
    // ------------------------------------------------------------------

    /** Seconds between two emailed links for the same draft. */
    public const MAIL_MIN_INTERVAL = 600;

    /** Emailed links allowed for one draft in total. */
    public const MAIL_MAX = 5;

    /** The address a resume link lives at. The token is a secret: never log it. */
    public static function resume_url(string $token): string
    {
        return home_url('/yourpwr/resume/' . $token . '/');
    }

    /**
     * A resume link was opened in this browser: remember the token in the
     * cookie so the quiz finds the draft from now on.
     */
    public static function adopt(string $token): void
    {
        self::set_cookie($token);
        self::reset_cache();
    }

    /** "t***@example.com": enough to recognise, not enough to read out. */
    public static function mask_email(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false || $at < 1) {
            return '';
        }

        return substr($email, 0, 1) . '***' . substr($email, $at);
    }

    /**
     * Emails the person a link to carry on with. One request, one of:
     * sent, no_draft, no_email, too_soon, limit, failed.
     *
     * The old emailed link only stops working once the new one has actually
     * been sent, so a failed send changes nothing.
     */
    public static function email_link(): string
    {
        try {
            $draft = self::current();

            if ($draft === null) {
                return 'no_draft';
            }

            if ($draft['email'] === null || $draft['email'] === '') {
                return 'no_email';
            }

            if ($draft['mailSentCount'] >= self::MAIL_MAX) {
                return 'limit';
            }

            if ($draft['mailLastSent'] !== null) {
                $last = strtotime($draft['mailLastSent'] . ' UTC');

                if ($last !== false && time() - $last < self::MAIL_MIN_INTERVAL) {
                    return 'too_soon';
                }
            }

            $token = YourPWR_Draft_Repository::new_token();
            $first = is_string($draft['answers']['PF001'] ?? null) ? (string) $draft['answers']['PF001'] : '';

            if (!YourPWR_Resume_Mailer::send($draft['email'], self::resume_url($token), $draft['expiresAt'], $first)) {
                return 'failed';
            }

            YourPWR_Draft_Repository::record_mail_sent($draft['id'], $token);
            self::reset_cache();
            YourPWR_Event_Repository::log('draft_link_emailed', self::consultant_id($draft['context']));

            return 'sent';
        } catch (\Throwable $e) {
            YourPWR_Logger::log('draft.email_failed', ['error' => $e->getMessage()]);

            return 'failed';
        }
    }

    /** The checked form of email_link(): the form's token must match the one in the session. */
    public static function email_link_checked(string $postedToken): string
    {
        $expected = YourPWR_Session::has('yourpwr_panel_token') && is_string(YourPWR_Session::get('yourpwr_panel_token')) ? YourPWR_Session::get('yourpwr_panel_token') : '';

        if ($expected === '' || !hash_equals($expected, $postedToken)) {
            return 'failed';
        }

        return self::email_link();
    }

    /**
     * What the "Need to stop?" panel under a quiz page shows, or null when
     * there is nothing to show (switched off, or no saved draft yet).
     *
     * @return array{canEmail: bool, maskedEmail: string, link: string, days: int, until: string, flash: ?array{type: string, text: string}, panelToken: string, deleteUrl: string, reminder: bool}|null
     */
    public static function panel_data(): ?array
    {
        $draft = self::current();
        $token = self::cookie_token();

        if ($draft === null || $token === null) {
            return null;
        }

        if (empty(YourPWR_Session::get('yourpwr_panel_token')) || !is_string(YourPWR_Session::get('yourpwr_panel_token'))) {
            YourPWR_Session::set('yourpwr_panel_token', bin2hex(random_bytes(16)));
        }

        $flash = null;

        if (YourPWR_Session::has('yourpwr_flash') && is_array(YourPWR_Session::get('yourpwr_flash'))) {
            $flash = YourPWR_Session::get('yourpwr_flash');
            YourPWR_Session::forget('yourpwr_flash');
        }

        $until = strtotime($draft['expiresAt'] . ' UTC');

        return [
            'canEmail'    => $draft['email'] !== null && $draft['email'] !== '',
            'maskedEmail' => self::mask_email((string) $draft['email']),
            'link'        => self::resume_url($token),
            'days'        => YourPWR_Draft_Repository::expiry_days(),
            'until'       => $until !== false ? gmdate('j F Y', $until) : '',
            'flash'       => $flash,
            'panelToken'  => YourPWR_Session::get('yourpwr_panel_token'),
            'deleteUrl'   => class_exists('YourPWR_Data_Deletion') && YourPWR_Data_Deletion::enabled() ? YourPWR_Data_Deletion::saved_url($token) : '',
            // They ticked the reminder box and have not stopped it: say so, so the email is no surprise.
            'reminder'    => $draft['reminderConsent'] && $draft['reminderStoppedAt'] === null
                && $draft['reminderSentAt'] === null && $draft['email'] !== null && $draft['email'] !== '',
        ];
    }

    /** The message shown after an "Email me a link" press. */
    public static function flash_for(string $result, string $maskedEmail, int $days): array
    {
        return match ($result) {
            'sent'     => ['type' => 'ok', 'text' => 'We have emailed a link to ' . $maskedEmail . '. It works for ' . $days . ' days after your last visit. If it does not arrive, check your junk folder.'],
            'too_soon' => ['type' => 'warn', 'text' => 'A link was emailed a moment ago. Please check your inbox and junk folder, and wait a few minutes before asking for another.'],
            'limit'    => ['type' => 'warn', 'text' => 'The most links we can email for one saved assessment have been sent. You can use Copy link instead.'],
            'no_email' => ['type' => 'warn', 'text' => 'We do not have an email address for this assessment. You can use Copy link instead.'],
            default    => ['type' => 'warn', 'text' => 'We could not send the email just now. You can use Copy link instead, or try again in a few minutes.'],
        };
    }

    /** The "Need to stop?" panel as HTML, with its script. Everything printed is escaped. */
    public static function panel_html(array $p, string $returnStep): string
    {
        $markup = self::panel_markup($p, $returnStep);

        return $markup . (strpos($markup, 'pwr-copy-link') !== false ? YourPWR_Assets::script(self::panel_js()) : '');
    }

    /** The script that copies the saved-answers link. */
    public static function panel_js(): string
    {
        return '(function(){var b=document.getElementById("pwr-copy-link");if(!b)return;var m=document.getElementById("pwr-copy-msg");var f=document.getElementById("pwr-copy-field");'
            . 'function fallback(){f.hidden=false;f.focus();f.select();m.textContent="Press Ctrl+C (or hold and copy) to copy the link";}'
            . 'b.addEventListener("click",function(){var l=b.getAttribute("data-link");if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(l).then(function(){m.textContent="Link copied"},fallback);}else{fallback();}});})();';
    }

    /** The panel without its script: print it with YourPWR_Output::html(), and panel_js() with YourPWR_Assets::print_script(). */
    public static function panel_markup(array $p, string $returnStep): string
    {
        $html = '<div class="save-later" style="margin-top:28px;padding:16px 18px;border:1px solid rgba(127,127,127,.35);border-radius:12px;font-size:.92rem;line-height:1.5;">'
            . '<strong>Need to stop?</strong> Your answers are saved. You can carry on within ' . (int) $p['days'] . ' days of your last visit'
            . ($p['until'] !== '' ? ' (until ' . esc_html($p['until']) . ' if you do not come back sooner)' : '') . '.';

        if (is_array($p['flash'] ?? null)) {
            $html .= '<p role="status" style="margin:10px 0 0;font-weight:600;">' . esc_html((string) ($p['flash']['text'] ?? '')) . '</p>';
        }

        if (!empty($p['reminder'])) {
            $html .= '<p style="margin:10px 0 0;font-size:.9rem;">You asked for a reminder, so we will email you once, a couple of days before your saved answers are deleted. The email has a link to stop it.</p>';
        }

        $html .= '<div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px;align-items:center;">';

        if ($p['canEmail']) {
            $html .= '<form method="post" action="?yourpwr_action=email_link" style="margin:0;">'
                . '<input type="hidden" name="yourpwr_panel_token" value="' . esc_attr($p['panelToken']) . '">'
                . '<input type="hidden" name="yourpwr_quiz_nonce" value="' . esc_attr(wp_create_nonce('yourpwr_quiz_form')) . '">'
                . '<input type="hidden" name="yourpwr_return_step" value="' . esc_attr($returnStep) . '">'
                . '<button class="next previous" type="submit">Email me a link</button></form>';
        }

        $html .= '<button class="next previous" type="button" id="pwr-copy-link" data-link="' . esc_attr($p['link']) . '">Copy link</button>'
            . '<span id="pwr-copy-msg" role="status" style="font-weight:600;"></span></div>'
            . '<p style="margin:10px 0 0;font-size:.85rem;opacity:.85;">The link opens your saved answers, so please do not share it.'
            . (!empty($p['deleteUrl']) ? ' You can also <a href="' . esc_url((string) $p['deleteUrl']) . '">delete your saved answers</a> now.' : '')
            . '</p>'
            . '<input type="text" id="pwr-copy-field" readonly hidden value="' . esc_attr($p['link']) . '" style="width:100%;margin-top:8px;" aria-label="Your link">'
            . '</div>';

        return $html;
    }

    /** What is kept alongside the answers so a resumed visit looks the same. */
    private static function context(): array
    {
        return [
            'consultant_id' => YourPWR_Session::has('yourpwr_consultant_id') ? (int) YourPWR_Session::get('yourpwr_consultant_id') : null,
            'theme'         => YourPWR_Session::has('theme') && is_string(YourPWR_Session::get('theme')) ? YourPWR_Session::get('theme') : null,
            'compare_code'  => YourPWR_Session::has('yourpwr_compare_code') && is_string(YourPWR_Session::get('yourpwr_compare_code')) ? YourPWR_Session::get('yourpwr_compare_code') : null,
            // The funnel visit (a random key, nothing personal), so a quiz resumed
            // from the emailed link carries on the same visit instead of
            // leaving it looking as if the person gave up.
        ];
    }

    public static function consultant_id(array $context): ?int
    {
        $id = $context['consultant_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    private static function email(array $answers): ?string
    {
        $email = $answers['PF003'] ?? null;

        if (!is_string($email)) {
            return null;
        }

        $email = trim($email);

        return $email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    private static function cookie_path(): string
    {
        $path = function_exists('wp_parse_url') ? wp_parse_url(home_url('/yourpwr/'), PHP_URL_PATH) : null;

        return is_string($path) && $path !== '' ? $path : '/yourpwr/';
    }

    private static function write_cookie(string $value, int $expires): void
    {
        $options = [
            'expires'  => $expires,
            'path'     => self::cookie_path(),
            'secure'   => function_exists('is_ssl') ? is_ssl() : true,
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        if (self::$cookieWriter !== null) {
            (self::$cookieWriter)(self::COOKIE, $value, $options);

            return;
        }

        if (!headers_sent()) {
            setcookie(self::COOKIE, $value, $options);
        }
    }

    private static function set_cookie(string $token): void
    {
        $_COOKIE[self::COOKIE] = $token;
        self::write_cookie($token, time() + YourPWR_Draft_Repository::expiry_days() * 86400);
    }

    /** Forgets the saved quiz in this browser (after it has been deleted). */
    public static function forget_cookie(): void
    {
        self::clear_cookie();
        self::reset_cache();
    }

    private static function clear_cookie(): void
    {
        unset($_COOKIE[self::COOKIE]);
        self::write_cookie('', time() - 86400);
    }
}
