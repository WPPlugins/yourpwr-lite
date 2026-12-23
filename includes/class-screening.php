<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The check-in page at the start of the quiz (plan item 7: red-flag and
 * eating-disorder screening).
 *
 * Where it sits. Right after About You (so the person has already agreed to
 * the privacy wording) and before any question about food or health. It is a
 * step of its own handled here and in YourPWR_Quiz_Controller, not a page in
 * quiz-flow.json, so the scoring files, the question count and the review page
 * are untouched.
 *
 * What it asks. Five yes/no questions (knowledgebase/assessment/screening.json).
 * Two or more "Yes" answers stops the quiz and shows a kind message that points
 * to a GP and to support services. No score, food list or plan is produced.
 *
 * What it keeps. The answers to the five questions are NEVER stored: not in the
 * session, not in a saved quiz, not in the report. Only one marker is kept,
 * $answers['SCRN'] = 'clear', meaning "passed the check-in", so the person is
 * not asked again when they resume. When someone is stopped, the session
 * answers are cleared and any saved quiz is deleted, as for an under-18.
 *
 * What the advisor sees. A count only. A 'screening_flag' event is logged
 * against the advisor (no name, email or answers), and only when the person
 * ticked the privacy consent on About You.
 *
 * The switch. YourPWR > Privacy > "Show the check-in questions" (on by
 * default). With it off the step is skipped entirely.
 */
final class YourPWR_Screening
{
    public const OPTION_ENABLED = 'yourpwr_screening_enabled';
    public const STEP = 'SCREEN';
    public const ANSWER_KEY = 'SCRN';
    public const EVENT = 'screening_flag';

    private const SESSION_STOPPED = 'yourpwr_screen_stopped';

    /** @var array<string, mixed>|null|false false = not loaded yet */
    private static $config = false;

    private static ?string $fileOverride = null;

    /** For tests: read the wording from another file. Pass null to reset. */
    public static function set_file(?string $file): void
    {
        self::$fileOverride = $file;
        self::$config = false;
    }

    public static function enabled(): bool
    {
        // A taster (YourPWR_Taster) has no check-in: it makes no report, and the
        // food ideas on its result page say so. The full assessment asks it.
        if (class_exists('YourPWR_Taster') && YourPWR_Taster::active()) {
            return false;
        }

        return get_option(self::OPTION_ENABLED, '1') === '1' && self::config() !== null;
    }

    /** @return array<string, mixed>|null null when the wording file is missing or unusable (the step is then skipped, and logged) */
    public static function config(): ?array
    {
        if (self::$config !== false) {
            return self::$config;
        }

        $file = self::$fileOverride ?? (YOURPWR_PLUGIN_DIR . 'knowledgebase/assessment/screening.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        $ok = is_array($data)
            && is_array($data['questions'] ?? null) && $data['questions'] !== []
            && is_array($data['options'] ?? null) && count($data['options']) >= 2
            && is_array($data['page'] ?? null)
            && is_array($data['stop'] ?? null)
            && (int) ($data['threshold'] ?? 0) >= 1;

        if (!$ok) {
            YourPWR_Logger::log('screening.config_unusable', ['file' => basename($file)]);

            return self::$config = null;
        }

        return self::$config = $data;
    }

    /** True when the check-in is not needed (switched off) or has been passed. */
    public static function passed(array $answers): bool
    {
        return !self::enabled() || ($answers[self::ANSWER_KEY] ?? '') === 'clear';
    }

    /**
     * Where to send someone who tries to reach a later page without passing the
     * check-in: back to About You if they have not agreed yet, else the
     * check-in. Null when they can carry on.
     */
    public static function gate(string $stepId, array $answers): ?string
    {
        if (!self::enabled() || in_array($stepId, ['WELCOME', 'PROFILE', self::STEP], true) || self::passed($answers)) {
            return null;
        }

        return ($answers[YourPWR_Consent::FIELD_PRIVACY] ?? '') === '1' ? self::STEP : 'PROFILE';
    }

    /**
     * Reads a posted check-in.
     *
     * @return array{complete: bool, flagged: bool}
     */
    public static function evaluate(array $post): array
    {
        $config = self::config() ?? ['questions' => [], 'options' => [], 'threshold' => 99];
        $allowed = array_map(static fn (array $o): string => (string) $o['value'], $config['options']);
        $yes = 0;
        $complete = true;

        foreach ($config['questions'] as $question) {
            $value = $post[$question['id']] ?? null;

            if (!is_string($value) || !in_array($value, $allowed, true)) {
                $complete = false;

                continue;
            }

            if ($value === 'yes') {
                $yes++;
            }
        }

        return ['complete' => $complete, 'flagged' => $complete && $yes >= (int) $config['threshold']];
    }

    /**
     * Handles a posted check-in. Returns the answers to carry on with, and what
     * to show.
     *
     * @return array{answers: array, outcome: string} outcome: 'incomplete', 'clear' or 'stopped'
     */
    public static function handle_post(array $post, array $answers): array
    {
        $result = self::evaluate($post);

        if (!$result['complete']) {
            return ['answers' => $answers, 'outcome' => 'incomplete'];
        }

        if ($result['flagged']) {
            self::record_flag($answers);

            return ['answers' => [], 'outcome' => 'stopped'];
        }

        $answers[self::ANSWER_KEY] = 'clear';

        return ['answers' => $answers, 'outcome' => 'clear'];
    }

    /** One count for the advisor, and only if the person agreed to the privacy wording. Never a name, email or answer. */
    private static function record_flag(array $answers): void
    {
        if (($answers[YourPWR_Consent::FIELD_PRIVACY] ?? '') !== '1') {
            return;
        }

        $advisorId = YourPWR_Session::has('yourpwr_consultant_id') ? (int) YourPWR_Session::get('yourpwr_consultant_id') : null;

        YourPWR_Event_Repository::log(self::EVENT, $advisorId !== null && $advisorId > 0 ? $advisorId : null);
    }

    public static function mark_stopped(): void
    {
        YourPWR_Session::set(self::SESSION_STOPPED, 1);
    }

    public static function clear_stopped(): void
    {
        YourPWR_Session::forget(self::SESSION_STOPPED);
    }

    public static function is_stopped(): bool
    {
        return !empty(YourPWR_Session::get(self::SESSION_STOPPED));
    }

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    /** The questions page. $showError adds the "answer every question" message. */
    public static function render_questions(bool $showError): string
    {
        $c = self::config();

        if ($c === null) {
            return '';
        }

        $page = $c['page'];
        $h = static fn ($v): string => esc_html((string) $v);
        $out = '<section class="section screening-section" aria-labelledby="pwrScreenTitle">';
        $out .= '<div class="section-header"><div class="section-intro"><div class="section-text">';
        $out .= '<h1 id="pwrScreenTitle">' . $h($page['title'] ?? '') . '</h1>';

        foreach ((array) ($page['intro'] ?? []) as $para) {
            $out .= '<p class="section-subtitle">' . $h($para) . '</p>';
        }

        $out .= '</div></div></div>';
        $out .= '<form method="post" novalidate>';
        $out .= '<input type="hidden" name="theme" value="' . esc_attr((string) (YourPWR_Session::get('theme') ?? 'green')) . '">';
        $out .= YourPWR_Quiz_Controller::form_token_field();

        if (!empty($page['question_legend'])) {
            $out .= '<p class="screening-legend"><strong>' . $h($page['question_legend']) . '</strong></p>';
        }

        foreach ($c['questions'] as $question) {
            $id = (string) $question['id'];
            $out .= '<fieldset class="question screening-question"><legend class="question-text">' . $h($question['text']) . '</legend><div class="answers">';

            foreach ($c['options'] as $option) {
                $out .= '<label class="radio"><input type="radio" name="' . esc_attr($id) . '" value="' . esc_attr((string) $option['value']) . '" required> ' . $h($option['label']) . '</label>';
            }

            $out .= '</div></fieldset>';
        }

        if ($showError) {
            $out .= '<div class="error" role="alert"><strong>' . $h($page['error'] ?? 'Please answer every question before continuing.') . '</strong></div>';
        }

        $out .= '<div class="nav-buttons"><a class="next previous" href="?yourpwr_step=PROFILE">Previous</a>';
        $out .= '<button class="next" type="submit">' . $h($page['continue_label'] ?? 'Continue') . '</button></div>';
        $out .= '</form></section>';

        return $out;
    }

    /** The stop-and-refer page. */
    public static function render_stop(): string
    {
        $c = self::config();

        if ($c === null) {
            return '';
        }

        $stop = $c['stop'];
        $h = static fn ($v): string => esc_html((string) $v);
        $out = '<section class="section screening-section screening-stop" aria-labelledby="pwrScreenStopTitle">';
        $out .= '<div class="section-header"><div class="section-intro"><div class="section-text">';
        $out .= '<h1 id="pwrScreenStopTitle">' . $h($stop['title'] ?? '') . '</h1>';

        foreach ((array) ($stop['paragraphs'] ?? []) as $para) {
            $out .= '<p class="section-subtitle">' . $h($para) . '</p>';
        }

        $out .= '</div></div></div><ul class="screening-support">';

        foreach ((array) ($stop['support'] ?? []) as $item) {
            $out .= '<li><strong>' . $h($item['name'] ?? '') . '</strong><br>' . $h($item['detail'] ?? '');

            if (!empty($item['url'])) {
                $out .= '<br><a href="' . esc_url((string) $item['url']) . '" target="_blank" rel="noopener noreferrer">' . $h($item['link_label'] ?? $item['url']) . '</a>';
            }

            $out .= '</li>';
        }

        $out .= '</ul>';

        if (!empty($stop['closing'])) {
            $out .= '<p class="section-subtitle">' . $h($stop['closing']) . '</p>';
        }

        if (!empty($stop['mistake_label'])) {
            $out .= '<p class="screening-mistake"><a href="?yourpwr_step=PROFILE&amp;yourpwr_screen_retry=1">' . $h($stop['mistake_label']) . '</a></p>';
        }

        return $out . '</section>';
    }
}
