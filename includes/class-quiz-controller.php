<?php

declare(strict_types=1);

use YourPWR\Loader\JsonLoader;
use YourPWR\Assessment\Assessment;
use YourPWR\Assessment\AssessmentLoader;
use YourPWR\Assessment\QuizController as EngineQuizController;
use YourPWR\Assessment\QuestionRenderer;
use YourPWR\Assessment\VisibilityEvaluator;
use YourPWR\Knowledge\ScopeStats;
use YourPWR\Reports\ReportBuilder;
use YourPWR\Reports\ReportDataBuilder;
use YourPWR\Reports\ProgressResolver;

if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- the quiz pages are built here from escaped parts and from the engine's renderers (which escape their own text); the finished HTML is printed once.

// Every quiz form that saves anything carries two checks that are both verified before the post is read: a WordPress nonce (visitors are not logged in, so it is the standard nonce for a logged-out visitor) and a token tied to the visitor's own quiz session (see form_token_field() and form_token_ok()). The values in quiz links (?src=, ?yourpwr_step=) only choose what to show and change no data.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- link values are read-only navigation.

/**
 * Runs the quiz and, on completion, generates and stores the report. This
 * is a near-direct port of the standalone build's tools/questionnaire.php
 * and tools/generate-report.php — same session-based page-by-page flow,
 * same engine classes underneath — adapted for WordPress in three ways:
 *
 *  - the page-navigation query var is "yourpwr_step" rather than "page", since
 *    "page" is already a reserved WordPress query var (pagination of a
 *    paginated post) and would collide with WP's own request parsing;
 *  - every route bypasses the active theme entirely (see YourPWR_Rewrite /
 *    template_redirect), so the quiz and report look the same whatever
 *    theme any given site runs;
 *  - a finished report is saved via YourPWR_Report_Repository rather than
 *    just echoed, and the browser is sent on to its permanent guid URL.
 *
 * A visit's working data is held by YourPWR_Session: a random token in a
 * cookie, with the data kept on the server. Every route here is sent with
 * no-cache headers, so a full-page caching plugin does not interfere.
 */
class YourPWR_Quiz_Controller
{
    private const ALLOWED_THEMES = ['green', 'ocean', 'lavender', 'amber'];

    /**
     * The "Your wellness advisor" line on the quiz welcome card: the advisor's
     * photo (or their initial) and name, shown only when an advisor is
     * attached to this visit. An unknown or missing advisor link shows
     * nothing, so the line also tells the site owner at a glance that a link
     * is working.
     */
    private static function welcome_advisor_html(): string
    {
        $id = YourPWR_Session::get('yourpwr_consultant_id');

        if (empty($id)) {
            return '';
        }

        $advisor = YourPWR_Wellness_Advisor::find_by_id((int) $id);

        if ($advisor === null || !YourPWR_Wellness_Advisor::is_active_advisor((int) $advisor['id'])) {
            return '';
        }

        $name = trim((string) ($advisor['name'] ?? ''));

        if ($name === '') {
            return '';
        }

        $photo = (string) ($advisor['image'] ?? '');
        $initial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($name, 0, 1)) : strtoupper(substr($name, 0, 1));

        $face = $photo !== ''
            ? '<img class="welcome-advisor-photo" src="' . esc_url($photo) . '" alt="" width="44" height="44" loading="lazy">'
            : '<span class="welcome-advisor-photo welcome-advisor-initial" aria-hidden="true">' . esc_html($initial) . '</span>';

        $text = '<p class="welcome-advisor-text"><span>Your ' . esc_html(YourPWR_Advisor_Title::lower()) . '</span><strong>' . esc_html($name) . '</strong>';

        // The whole pill opens the advisor's digital card in a new tab, when
        // they have one switched on. A new tab so nobody loses their place in
        // the quiz.
        if (class_exists('YourPWR_Business_Card') && YourPWR_Business_Card::is_enabled((int) $advisor['id'])) {
            return '<a class="welcome-advisor welcome-advisor--card" href="' . esc_url(YourPWR_Business_Card::url((int) $advisor['id'])) . '" target="_blank" rel="noopener">' . $face
                . $text . '<em class="welcome-advisor-go">View my digital card <span aria-hidden="true">&#8599;</span><span class="sr-only"> (opens in a new tab)</span></em></p></a>';
        }

        return '<div class="welcome-advisor">' . $face . $text . '</p></div>';
    }

    /**
     * The quiz does not run until the business name and the privacy and terms
     * addresses are saved (YourPWR > Privacy), because the consent boxes need
     * them. Anyone who opens a quiz page before then sees a plain message
     * saying what is missing, on the page itself, whoever they are: the owner
     * needs to see it and a visitor is better told than shown a broken form.
     * Returns true when it has printed the message, and the caller must stop.
     */
    private static function stop_unless_ready(): bool
    {
        $missing = YourPWR_Consent::setup_missing();

        if ($missing === []) {
            return false;
        }

        if (!headers_sent()) {
            status_header(503);
            nocache_headers();
            header('Retry-After: 3600');
            header('X-Robots-Tag: noindex, nofollow');
        }

        $list = array_values($missing);
        $last = array_pop($list);
        $needs = $list === [] ? $last : implode(', ', $list) . ' and ' . $last;
        $adminUrl = admin_url('admin.php?page=' . (class_exists('YourPWR_Privacy_Settings') ? YourPWR_Privacy_Settings::PAGE_SLUG : 'yourpwr-privacy'));

        $owner = '<p><strong>If you run this website:</strong> these need to be set before this assessment can be used. Open <strong>YourPWR &rsaquo; Privacy</strong> in your WordPress admin and fill in '
            . esc_html($needs) . '. ';
        $owner .= current_user_can('manage_options')
            ? '<a href="' . esc_url($adminUrl) . '">Go to the Privacy settings</a>.'
            : '<a href="' . esc_url($adminUrl) . '">Log in to open the Privacy settings</a>.';
        $owner .= '</p>';

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>This assessment is not ready yet</title>';
        YourPWR_Assets::print_css_file('notice');
        echo '</head><body><h1>This assessment is not ready yet</h1>'
            . '<p>The website owner has not finished setting it up, so it cannot be used at the moment. Nothing you have entered has been saved. Please try again later.</p>';
        YourPWR_Output::html($owner);
        echo '</body></html>';

        return true;
    }

    /**
     * /yourpwr/q/{code}/ (and /yourpwr/q/{code}/{quiz}/ for a short quiz).
     *
     * The welcome page is shown at the advisor's own address, with no redirect (Nov 2026).
     * It used to redirect to /yourpwr/quiz/?yourpwr_step=WELCOME, which held the advisor only in the
     * visit: an advisor who clicked their own link and sent on the address they landed on
     * sent a link with no advisor in it, and the prospect came through unattached. An
     * address query tag is no safer (some phones with strict privacy settings strip them),
     * so the advisor stays in the path. The quiz's own links and forms are relative, so
     * the next page or answer posted from here comes back to this same address; those
     * carry on the quiz as it is rather than starting it again.
     *
     * @param string $quizFromPath a short quiz id taken from the address (/q/kim/sleep/), or ''
     */
    /** Set when a page link arrived without the visit cookie (see handle_consultant_entry()). */
    private static bool $cookieMissing = false;

    public static function handle_consultant_entry(string $code, string $quizFromPath = ''): void
    {
        if (self::stop_unless_ready()) {
            return;
        }

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        self::ensure_session();

        $consultant = YourPWR_Wellness_Advisor::find_by_code($code);

        // On Lite only the one included advisor works; any other advisor's
        // link behaves like an unknown code (the quiz still runs).
        if ($consultant !== null && !YourPWR_Wellness_Advisor::is_active_advisor((int) $consultant['id'])) {
            $consultant = null;
        }

        $isPost = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public link, no nonce possible; only decides whether this is a fresh arrival or a step of a quiz already running.
        $isStep = $isPost || isset($_GET['yourpwr_step']);
        // The same visit: it began at this address (this code, whether or not an advisor is behind it:
        // an unknown or inactive code still runs the quiz, so its steps must carry on too), or it is
        // attached to this advisor already.
        $sameAdvisor = (string) (YourPWR_Session::get('yourpwr_entry_code') ?? '') === strtolower($code)
            || ($consultant !== null && (int) (YourPWR_Session::get('yourpwr_consultant_id') ?? 0) === (int) $consultant['id']);

        // A step of the quiz under this address (an answer posted, a link to a page) carries on
        // as it is. Anything else is a fresh arrival and starts a visit, and so does a page link
        // opened by someone attached to a different advisor (a posted answer never does).
        // A page link opened with no visit cookie at all: the browser did not keep (or did not send) the one it was
        // given on the welcome page, so the quiz cannot carry on. Say so on the welcome page, rather than
        // showing it again as though the button had done nothing.
        self::$cookieMissing = !$isPost && isset($_GET['yourpwr_step']) && !YourPWR_Session::has_cookie();

        // A page link that arrives when this browser holds no visit at all (a cached copy of the welcome page
        // that never gave it one, or a visit that expired) is not "someone else's visit": there is nothing to
        // restart, so the visit begins here for this advisor and the link goes where it was going. Otherwise
        // the first press of Begin would only show the welcome page again.
        $noVisit = (string) (YourPWR_Session::get('yourpwr_entry_code') ?? '') === ''
            && YourPWR_Session::get('yourpwr_consultant_id') === null;

        if (!$isPost && (!$isStep || !$sameAdvisor)) {
            self::begin_advisor_visit($consultant, $quizFromPath, $code);

            if (!($isStep && $noVisit)) {
                unset($_GET['yourpwr_step']);
            }
        }

        self::render();
    }

    /**
     * Starts a fresh visit for an advisor (or for no one, when the code was not
     * recognised): attaches them to this session, clears any quiz in progress,
     * and applies the link's traffic tag and mini-quiz choice. Returns the
     * mini-quiz id that was started, if any.
     *
     * @param array<string, mixed>|null $consultant
     */
    private static function begin_advisor_visit(?array $consultant, string $quizFromPath = '', string $entryCode = ''): ?string
    {
        // An unrecognised code shouldn't block someone from taking the
        // quiz (and shouldn't reveal whether the code was ever valid) —
        // it just means no consultant gets attached to this session.
        YourPWR_Session::set('yourpwr_consultant_id', $consultant['id'] ?? null);
        YourPWR_Session::set('yourpwr_entry_code', strtolower($entryCode));

        // A fresh entry link starts a fresh quiz, even if this browser had
        // an unfinished one running from before — including any leftover
        // "fill in previous answers?" choice from an unrelated retake
        // attempt in the same browser session (see render()'s own
        // yourpwr_compare handling), which has no business surfacing here.
        YourPWR_Session::set('answers', []);
        YourPWR_Session::set('current_step', 'WELCOME');
        YourPWR_Session::forget('yourpwr_compare_code', 'yourpwr_pending_prefill_answers', 'yourpwr_prefill_sig', 'yourpwr_started_logged', 'yourpwr_quiz_id');

        // A new advisor link is a new visit: remember its traffic tag (?src=), if any.

        // ?quiz=sleep opens that mini-quiz instead of the full one, still with this advisor attached.
        // The short quiz can come from the address (/q/kim/sleep/) or, on older links, ?quiz=sleep.
        $args = self::link_args();
        if ($quizFromPath !== '') {
            $args['quiz'] = $quizFromPath;
        }

        return self::start_requested_quiz($args);
    }

    /**
     * If the advisor's link carries ?quiz={id} for one of the short mini-quizzes,
     * starts that quiz for this visit. Anything else (no id, an unknown id, the
     * full assessment's own id) leaves the visit on the full quiz. Returns the
     * id that was started, or null.
     *
     * @param array<string, mixed> $query
     */
    public static function start_requested_quiz(array $query): ?string
    {
        $id = isset($query['quiz']) && is_string($query['quiz']) ? strtolower(trim($query['quiz'])) : '';

        if ($id === '' || !YourPWR_Quiz_Registry::is_valid_id($id) || $id === YourPWR_Quiz_Registry::DEFAULT_ID || YourPWR_Quiz_Registry::taster($id) === null) {
            return null;
        }

        return YourPWR_Taster::start($id) ? $id : null;
    }

    /**
     * /yourpwr/quiz/{id}/ — starts a shorter quiz (a taster such as the Sleep
     * Check, see YourPWR_Taster) from its definition file. The visit starts afresh
     * on that quiz's welcome page; a Wellness Advisor already attached to this
     * visit stays attached. An id with no quiz behind it goes to the full quiz.
     */
    public static function handle_quiz_entry(string $id): void
    {
        if (self::stop_unless_ready()) {
            return;
        }

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        self::ensure_session();


        if (!YourPWR_Taster::start($id)) {
            wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=WELCOME'));
            exit;
        }

        wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=WELCOME'));
        exit;
    }

    /**
     * /yourpwr/resume/{token}/ — a saved-quiz link was opened. The browser keeps
     * the token in its cookie and is sent on to the quiz at the first page
     * that still needs an answer, so the secret does not stay in the address
     * bar or the browser history. An unknown, expired or switched-off link
     * gets a plain page and nothing else.
     */
    public static function handle_resume(string $token): void
    {
        if (self::stop_unless_ready()) {
            return;
        }

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        self::ensure_session();

        $draft = YourPWR_Draft_Service::enabled() ? YourPWR_Draft_Repository::find_by_token($token) : null;

        if ($draft === null) {
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><title>Link not available</title></head>'
                . '<body style="font-family:-apple-system,Helvetica,Arial,sans-serif;max-width:480px;margin:100px auto;text-align:center;color:#1f2933;padding:0 20px;">'
                . '<h1 style="font-size:22px;">This link is not available</h1>'
                . '<p style="color:#52606d;line-height:1.6;">It may have expired, or a newer link may have been sent since. Saved answers are deleted after a while.</p>'
                . '<p><a href="' . esc_url(home_url('/yourpwr/quiz/?yourpwr_step=WELCOME')) . '">Start the assessment</a></p>'
                . '</body></html>';

            return;
        }

        YourPWR_Draft_Service::adopt($token);

        // A fresh visit on this device: whatever was in this browser's session
        // is replaced by the saved answers.
        YourPWR_Session::forget('yourpwr_pending_prefill_answers');
        YourPWR_Session::set('answers', []);

        if (YourPWR_Quiz_Registry::exists($draft['quizId'])) {
            YourPWR_Session::set('yourpwr_quiz_id', $draft['quizId']);
        } else {
            YourPWR_Session::forget('yourpwr_quiz_id');
        }

        $loader = new AssessmentLoader(new JsonLoader(), YOURPWR_PLUGIN_DIR . 'knowledgebase');
        $loader->load();
        YourPWR_Quiz_Registry::apply(YourPWR_Quiz_Registry::current_id(), $loader);
        self::prepare_profile_fields($loader);

        $landing = YourPWR_Draft_Service::restore($draft, new EngineQuizController($loader));

        wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($landing)));
        exit;
    }

    public static function render(): void
    {
        if (self::stop_unless_ready()) {
            return;
        }

        // Every quiz page is unique to whoever's browser session it's
        // rendered for, so nothing about it should ever be cached — by a
        // caching plugin, a host-level page cache (several managed WP
        // hosts cache anonymous GET requests by default, with no plugin
        // involved), or a CDN in front of the site. Without this, the
        // first visitor's page at a given URL/step gets cached and every
        // subsequent visitor to that same URL is served THAT page
        // regardless of their own session state — which is exactly what
        // "pressing Continue always lands back on Welcome" looks like:
        // the redirect target was being served from cache, not actually
        // reflecting the session's real (correctly-advanced) step.
        nocache_headers();

        self::ensure_session();
        self::handle_theme_request();

        // A traffic tag on a direct link (/yourpwr/quiz/?src=facebook).

        // The result page of a taster offers the full assessment: same visit,
        // answers kept, the full question list from here on.
        if (sanitize_text_field(wp_unslash($_GET[YourPWR_Taster::CONTINUE_PARAM] ?? '')) === 'continue' && YourPWR_Taster::active()) {
            wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode(YourPWR_Taster::continue_to_full())));
            exit;
        }

        $root = YOURPWR_PLUGIN_DIR . 'knowledgebase';

        $loader = new AssessmentLoader(new JsonLoader(), $root);
        $loader->load();

        // A shorter quiz (taster or example) keeps only its own questions. The
        // session holds no quiz id unless something set one, so this is the
        // full quiz unless told otherwise.
        YourPWR_Quiz_Registry::apply(YourPWR_Quiz_Registry::current_id(), $loader);

        self::prepare_profile_fields($loader);

        $quiz = new EngineQuizController($loader);
        $renderer = new QuestionRenderer();

        // "Retake & compare" (Simon's call, 23 Sep 2026): a code carried on
        // the quiz's own opening link (see ProgressSection's "Your code"
        // callout on a previous report) — or, since 28 Sep 2026, typed in
        // by hand on the welcome card itself (below), for someone who saved
        // the code but not the link. Resolved right away, rather than left
        // until generation time as before, for two reasons: a mistyped
        // manual code can now be told apart from a real one immediately
        // (see $compareError below) instead of only failing silently 15
        // minutes later, and resolving it here is what makes the previous
        // report's raw answers available for the prefill choice below. The
        // resolved code itself still isn't read back again until
        // handle_generate() (via the session's yourpwr_compare_code), unchanged.
        $compareError = null;
        $hasPendingPrefill = false;

        if (isset($_GET['yourpwr_compare'])) {
            $compareCode = sanitize_text_field(wp_unslash($_GET['yourpwr_compare']));
            $snapshot = YourPWR_Progress_Repository::find_by_code($compareCode);

            if ($snapshot === null) {
                // Deliberately NOT the same "fail silently" philosophy as an
                // unrecognised consultant code (handle_consultant_entry()) —
                // that code is something a THIRD PARTY put in a link, so a
                // typo isn't the visitor's fault and shouldn't block them.
                // This one, the visitor typed themselves specifically to
                // retrieve their own past answers, so silently dropping it
                // and starting a blank quiz would look like their code
                // "didn't do anything" with no explanation why.
                $compareError = $compareCode;
            } else {
                // A fresh retake always starts a clean assessment, same as
                // handle_consultant_entry() does, so stale in-progress
                // answers from a different session never bleed into a
                // comparison run. Any previous raw answers go into their own
                // session key rather than straight into 'answers' — nothing
                // is actually prefilled until the visitor chooses that on
                // the welcome card, see the 'yourpwr_prefill' handling below.
                YourPWR_Session::set('yourpwr_compare_code', $compareCode);
                YourPWR_Session::set('answers', []);
                YourPWR_Session::set('current_step', 'WELCOME');
                YourPWR_Session::forget('yourpwr_pending_prefill_answers', 'yourpwr_prefill_sig', 'yourpwr_started_logged');

                $reportGuid = $snapshot['reportGuid'] ?? null;
                $previousReport = $reportGuid ? YourPWR_Report_Repository::find_by_guid_readonly($reportGuid) : null;
                $previousAnswers = $previousReport['reportData']['rawAnswers'] ?? null;

                if (!empty($previousAnswers)) {
                    YourPWR_Session::set('yourpwr_pending_prefill_answers', $previousAnswers);
                }

                // A retake stays with the Wellness Advisor the previous report
                // belonged to (7 Oct 2026, Simon's call): the retake link in a
                // report or a reminder email carries no advisor code of its
                // own, so without this the new report would lose its advisor.
                // Never overrides an advisor this visit already came in
                // through, and skips one who is no longer active.
                $previousAdvisorId = $previousReport['consultantId'] ?? null;
                if (empty(YourPWR_Session::get('yourpwr_consultant_id')) && $previousAdvisorId !== null && YourPWR_Wellness_Advisor::is_active_advisor((int) $previousAdvisorId)) {
                    YourPWR_Session::set('yourpwr_consultant_id', (int) $previousAdvisorId);
                }
            }
        }

        if (isset($_GET['yourpwr_step'])) {
            YourPWR_Session::set('current_step', strtoupper(sanitize_text_field(wp_unslash($_GET['yourpwr_step']))));

            // The other half of the prefill choice: the welcome card's own
            // two buttons (below) each carry yourpwr_prefill alongside the
            // yourpwr_step they were always going to navigate to anyway, so
            // choosing either one both advances the quiz AND settles
            // whether the session's yourpwr_pending_prefill_answers gets used.
            if (isset($_GET['yourpwr_prefill'])) {
                if ($_GET['yourpwr_prefill'] === '1' && !empty(YourPWR_Session::get('yourpwr_pending_prefill_answers'))) {
                    YourPWR_Session::set('answers', YourPWR_Session::get('yourpwr_pending_prefill_answers'));

                    // An earlier "passed the check-in" marker is never carried over: a retake is checked again.
                    $filled = (array) YourPWR_Session::get('answers', []);
                    unset($filled[YourPWR_Screening::ANSWER_KEY]);
                    YourPWR_Session::set('answers', $filled);

                    // Remember what the filled-in answers looked like, so the
                    // "your answers are filled in" note (retake_note_html())
                    // can tell when the person has started changing them.
                    YourPWR_Session::set('yourpwr_prefill_sig', self::answers_signature(YourPWR_Session::get('answers')));
                } elseif ($_GET['yourpwr_prefill'] !== '1') {
                    // "Start from scratch". (A page that is posted back to the same
                    // ?yourpwr_prefill=1 address must not clear it.)
                    YourPWR_Session::forget('yourpwr_prefill_sig');
                }

                YourPWR_Session::forget('yourpwr_pending_prefill_answers');
            }
        }

        $hasPendingPrefill = !empty(YourPWR_Session::get('yourpwr_pending_prefill_answers'));

        $stepId = YourPWR_Session::get('current_step') ?? 'WELCOME';

        // Save-and-resume (see YourPWR_Draft_Service). The welcome card's two
        // buttons come back here as ?yourpwr_resume=1 (continue) or =0 (start
        // again). Off, or with no saved draft, none of this does anything.
        $resumeDraft = null;

        if (YourPWR_Draft_Service::enabled()) {
            $resumeChoice = (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'GET' && isset($_GET['yourpwr_resume']))
                ? sanitize_text_field(wp_unslash((string) $_GET['yourpwr_resume']))
                : null;

            // "Email me a link" from the panel under a quiz page (checks its own nonce first).
            self::handle_email_link_panel($quiz, $stepId);

            if ($resumeChoice === '1') {
                $savedDraft = YourPWR_Draft_Service::current();
                $landing = $savedDraft !== null ? YourPWR_Draft_Service::restore($savedDraft, $quiz) : 'WELCOME';

                wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($landing)));
                exit;
            }

            if ($resumeChoice === '0') {
                YourPWR_Draft_Service::discard();
                YourPWR_Session::set('answers', []);
                YourPWR_Session::set('current_step', 'WELCOME');
                YourPWR_Session::forget('yourpwr_pending_prefill_answers');

                wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode((string) ($quiz->nextPageId('WELCOME') ?: 'WELCOME'))));
                exit;
            }

            if ($stepId !== 'WELCOME' && empty(YourPWR_Session::get('answers'))) {
                // The session lost the answers part-way through (it expired, or
                // the browser dropped it) but this browser still has a saved
                // draft: carry on from that rather than from nothing.
                $savedDraft = YourPWR_Draft_Service::current();

                if ($savedDraft !== null) {
                    YourPWR_Draft_Service::restore_answers_only($savedDraft);
                }
            }

            if ($stepId === 'WELCOME' && !$hasPendingPrefill) {
                $savedDraft = YourPWR_Draft_Service::current();

                if ($savedDraft !== null) {
                    $savedAt = strtotime($savedDraft['updatedAt'] . ' UTC');
                    $resumeDraft = [
                        'savedAgo' => human_time_diff($savedAt !== false ? $savedAt : time(), time()),
                        'days'     => YourPWR_Draft_Repository::expiry_days(),
                    ];
                }
            }
        }

        // "quiz_started" — logged exactly once per fresh quiz attempt,
        // right here rather than at handle_consultant_entry() or the
        // yourpwr_compare retake branch above, since both of those immediately
        // redirect back to this same render() at WELCOME anyway — one
        // choke point covers a consultant-linked start, a retake, AND a
        // visitor landing on /yourpwr/quiz/ directly with no code at all.
        // yourpwr_started_logged is cleared at both of those reset points
        // above so a genuinely fresh attempt in the same browser session
        // (a new consultant link, or a retake) logs its own new start
        // rather than being silently skipped because an earlier quiz in
        // this same session already set the flag.
        if ($stepId === 'WELCOME' && empty(YourPWR_Session::get('yourpwr_started_logged'))) {
            YourPWR_Session::set('yourpwr_started_logged', true);

            if (YourPWR_Taster::active()) {
                YourPWR_Event_Repository::log('taster_started', YourPWR_Session::get('yourpwr_consultant_id') ?? null, ['quiz' => YourPWR_Quiz_Registry::current_id()]);
            } else {
                YourPWR_Event_Repository::log('quiz_started', YourPWR_Session::get('yourpwr_consultant_id') ?? null);
            }

        }

        if (!YourPWR_Session::has('answers')) {
            YourPWR_Session::set('answers', []);
        }

        $answers = YourPWR_Session::get('answers');
        $errors = [];

        // The check-in (see YourPWR_Screening): nobody reaches the questions without passing it.
        if (isset($_GET['yourpwr_screen_retry'])) {
            YourPWR_Screening::clear_stopped();
        }

        $screenRedirect = YourPWR_Screening::gate($stepId, $answers);

        if ($screenRedirect !== null) {
            // Say why they were sent back (shown once on that page).
            YourPWR_Session::set('yourpwr_gate_notice', $screenRedirect === YourPWR_Screening::STEP ? 'screen' : 'profile');
            wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($screenRedirect)));
            exit;
        }

        if ($stepId === YourPWR_Screening::STEP) {
            // Switched off (or its wording unreadable): nothing to ask, carry on.
            if (!YourPWR_Screening::enabled()) {
                wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode((string) ($quiz->nextPageId('PROFILE') ?: 'PROFILE'))));
                exit;
            }

            self::handle_screening($quiz, $renderer, $root, $answers);

            return;
        }

        $page = $quiz->pageComponents($stepId, $answers);

        // The "email me the guide" form on a taster result is its own post, not
        // quiz answers: it is handled (and redirected) before anything else
        // reads the post, and only once the taster is fully answered.
        if (($page['type'] ?? '') === 'finish' && YourPWR_Taster_Guide::is_request()) {
            $incompleteForGuide = YourPWR_Draft_Service::first_incomplete_page($quiz, $answers);

            if ($incompleteForGuide !== $stepId) {
                wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($incompleteForGuide)));
                exit;
            }

            YourPWR_Taster_Guide::handle_request($answers);
        }

        if (self::is_post() && self::form_token_ok()) {
            [$answers, $errors] = self::handle_submission($quiz, $loader, $page, $stepId, $answers);
        } elseif (self::is_post()) {
            // A page was posted, but its nonce or token did not match: nothing was saved. Say so, rather than showing the page again as though Continue had done nothing.
            $check = self::form_check();
            YourPWR_Session::set('yourpwr_gate_notice', 'retry');
            self::log_rejection($stepId, $check);
        }

        // A taster has no review page and no report: its last page is the
        // result. Anyone who has not answered everything is sent back to the
        // first page that still needs an answer.
        if (($page['type'] ?? '') === 'finish' && YourPWR_Taster::active()) {
            $incomplete = YourPWR_Draft_Service::first_incomplete_page($quiz, $answers);

            if ($incomplete !== $stepId) {
                wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($incomplete)));
                exit;
            }

            $page['type'] = 'taster_result';

            if (empty(YourPWR_Session::get('yourpwr_taster_done'))) {
                YourPWR_Session::set('yourpwr_taster_done', true);
                YourPWR_Event_Repository::log('taster_completed', YourPWR_Session::get('yourpwr_consultant_id') ?? null, ['quiz' => YourPWR_Quiz_Registry::current_id()]);
            }
        }

        // The funnel: this page of the quiz was shown.

        $pages = [];
        foreach ($quiz->pages() as $quizPage) {
            $pages[] = $quiz->pageComponents($quizPage['id'], $answers);
        }

        $profile = [];
        foreach ($loader->profileFields()['fields'] as $field) {
            $profile[$field['key']] = $answers[$field['id']] ?? null;
        }

        $reviewData = [
            'pages'     => $pages,
            'questions' => $loader->questions(),
            'profile'   => $profile,
            'answers'   => $answers,
        ];

        // The "Need to stop?" panel (save-and-resume): only once a draft exists.
        $savePanel = null;

        if (YourPWR_Draft_Service::enabled() && in_array($page['type'] ?? '', ['profile', 'questions', 'finish'], true)) {
            $savePanel = YourPWR_Draft_Service::panel_data();
        }

        self::render_page($page, $answers, $errors, $reviewData, $quiz, $renderer, $root, $stepId, $compareError, $hasPendingPrefill, $resumeDraft, $savePanel);
    }

    /**
     * The "Email me a link" button in the save panel under a quiz page. The nonce is verified before anything else
     * is read from the request; a form with a missing or stale nonce is left to the quiz's own form check.
     */
    private static function handle_email_link_panel(EngineQuizController $quiz, string $stepId): void
    {
        if (!self::is_post()) {
            return;
        }

        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return;
        }

        $panelAction = isset($_GET['yourpwr_action']) ? sanitize_key(wp_unslash((string) $_GET['yourpwr_action'])) : '';

        if ($panelAction !== 'email_link') {
            return;
        }

        $panelToken = isset($_POST['yourpwr_panel_token']) ? sanitize_text_field(wp_unslash((string) $_POST['yourpwr_panel_token'])) : '';
        $result = YourPWR_Draft_Service::email_link_checked($panelToken);
        $savedDraft = YourPWR_Draft_Service::current();

        YourPWR_Session::set('yourpwr_flash', YourPWR_Draft_Service::flash_for(
            $result,
            $savedDraft !== null ? YourPWR_Draft_Service::mask_email((string) $savedDraft['email']) : '',
            YourPWR_Draft_Repository::expiry_days()
        ));

        $returnStep = isset($_POST['yourpwr_return_step']) ? strtoupper(sanitize_text_field(wp_unslash((string) $_POST['yourpwr_return_step']))) : '';
        $returnStep = $quiz->page($returnStep) !== null ? $returnStep : $stepId;

        wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($returnStep)));
        exit;
    }

    /**
     * @return array{0: array, 1: array} [$answers, $errors]
     */
    private static function handle_submission(EngineQuizController $quiz, AssessmentLoader $loader, array $page, string $stepId, array $answers): array
    {
        $errors = [];

        // The caller has already checked the nonce and the session token; the nonce is checked here too, before any posted value is read.
        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return [$answers, $errors];
        }

        // Only ids this quiz defines, with values of the right shape, are kept
        // (see YourPWR_Answer_Whitelist). Nonces, button names and anything else
        // posted no longer end up in the stored answers.
        $specs = YourPWR_Answer_Whitelist::specs($loader);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a public quiz form: the answers belong to this visitor's own session, and every value is checked against the quiz's question definitions by the whitelist.
        foreach (YourPWR_Answer_Whitelist::filter(YourPWR_Request::post(), $specs) as $key => $value) {
            $answers[$key] = $value;
        }

        // Profile fields shown on another page (the way-of-eating choice sits on
        // Nutrition & Digestion): unticking everything posts nothing at all, so
        // an empty submission has to clear the earlier answer.
        foreach ($page['components'] ?? [] as $component) {
            if (($component['type'] ?? '') !== 'profile' || !is_array($component['field'] ?? null)) {
                continue;
            }

            $fieldId = (string) ($component['field']['id'] ?? '');

            if ($fieldId !== '' && ($component['field']['type'] ?? '') === 'multi_select' && !isset($_POST[$fieldId])) {
                $answers[$fieldId] = [];
            }
        }

        if (($page['type'] ?? '') === 'profile') {
            $answers['PF018'] = isset($_POST['PF018']) ? '1' : '0';
            $answers['PF019'] = isset($_POST['PF019']) ? '1' : '0';
            // One box says "I am 18 or over, and I agree to the Terms". The age
            // answer is recorded from it, so the two stay separate in the record.
            $answers['PF023'] = $answers['PF019'];
            $answers['PF022'] = isset($_POST['PF022']) ? '1' : '0';
            $answers['PF014'] = isset($_POST['PF014']) && is_array($_POST['PF014']) ? array_map('sanitize_text_field', wp_unslash($_POST['PF014'])) : [];

            $profileFields = $loader->profileFields()['fields'] ?? [];

            foreach ($profileFields as $field) {
                if (empty($field['required'])) {
                    continue;
                }

                $fieldId = $field['id'];
                $value = $answers[$fieldId] ?? null;

                $isEmpty = match ($field['type']) {
                    'checkbox'     => empty($value),
                    'multi_select' => empty($value) || count($value) === 0,
                    default        => trim((string) $value) === '',
                };

                if ($isEmpty) {
                    $errors[$fieldId] = ['label' => $field['label'], 'message' => 'This field is required.'];
                }
            }

            if (count($answers['PF014'] ?? []) > 3) {
                $errors['PF014'] = ['label' => 'Primary wellness goals', 'message' => 'Select a maximum of 3 options.'];
            }

            // Adults only: the year of birth must make them 18 or over. The
            // "I am 18 or over" tick is one of the required fields above.
            $yearError = YourPWR_Consent::year_error($answers);

            if ($yearError !== null) {
                $errors[YourPWR_Consent::FIELD_YEAR] = ['label' => 'Year of birth', 'message' => $yearError];
            }

            // Under 18: nothing is kept. The answers are cleared from the
            // session, and any saved quiz for this browser is deleted.
            if (YourPWR_Consent::is_under_age($answers)) {
                $answers = [];
                YourPWR_Consent::forget();

                if (YourPWR_Draft_Service::current() !== null) {
                    YourPWR_Draft_Service::discard();
                }
            }
        }

        foreach ($page['components'] ?? [] as $component) {
            if (($component['type'] ?? '') !== 'question') {
                continue;
            }

            $question = $component['question'] ?? [];
            $followUp = $question['follow_up'] ?? null;

            if (!$followUp || empty($followUp['required'])) {
                continue;
            }

            $parentAnswer = $answers[$question['id']] ?? null;
            $showIf = $followUp['show_if'];
            $visible = match ($showIf['operator']) {
                'equals'   => (string) $parentAnswer === (string) $showIf['value'],
                'contains' => is_array($parentAnswer) && in_array((string) $showIf['value'], array_map('strval', $parentAnswer), true),
                default    => false,
            };

            if ($visible && trim((string) ($answers[$followUp['id']] ?? '')) === '') {
                $errors[$followUp['id']] = ['label' => $followUp['label'], 'message' => 'Please provide this additional information.'];
            }
        }

        foreach ($page['components'] ?? [] as $component) {
            if (($component['type'] ?? '') !== 'question') {
                continue;
            }

            $question = $component['question'] ?? [];

            if (empty($question['required']) || !VisibilityEvaluator::isVisible($question, $answers)) {
                continue;
            }

            $questionId = $question['id'];
            $value = $answers[$questionId] ?? null;

            $isEmpty = match ($question['answer_type'] ?? '') {
                'multi_select' => empty($value) || (is_array($value) && count($value) === 0),
                default        => trim((string) $value) === '',
            };

            if ($isEmpty) {
                $errors[$questionId] = ['label' => $question['question'] ?? 'This question', 'message' => 'Please answer this question before continuing.'];
            }
        }

        YourPWR_Session::set('answers', $answers);

        if (empty($errors)) {
            $nextStep = $quiz->nextPageId($stepId);

            // About You is followed by the check-in until it has been passed.
            if (($page['type'] ?? '') === 'profile') {
                YourPWR_Screening::clear_stopped();

                if (!YourPWR_Screening::passed($answers)) {
                    $nextStep = YourPWR_Screening::STEP;
                }
            }

            // What was agreed to and which wording was shown (the saved copy
            // below and the report both pick this up).
            if (($page['type'] ?? '') === 'profile') {
                YourPWR_Consent::remember($answers);
            }

            // Saved copy for save-and-resume (does nothing unless switched on).
            YourPWR_Draft_Service::after_section($page, $answers, (string) ($nextStep ?: $stepId));

            if ($nextStep) {
                YourPWR_Session::set('current_step', $nextStep);
                // The step is carried in the URL as well as the session —
                // belt and braces against any host-level or plugin page
                // cache that keys purely by URL (see the nocache_headers()
                // call in render(), which is the primary fix; this means a
                // cache that ignores those headers still serves a
                // per-step, rather than a single always-stale, page).
                wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . $nextStep));
                exit;
            }
        }

        return [$answers, $errors];
    }

    /** Session key for the token that ties a posted quiz form to the session that was shown it. */
    private const FORM_TOKEN_KEY = 'yourpwr_form_token';

    /** The WordPress nonce every quiz form carries beside the session token. */
    // The same field and action are used by the "Need to stop?" panel form (YourPWR_Draft_Service::panel_markup()).
    private const NONCE_FIELD = 'yourpwr_quiz_nonce';
    private const NONCE_ACTION = 'yourpwr_quiz_form';

    /** The visitor's form token: made once per quiz session, never shown anywhere but their own forms. */
    public static function form_token(): string
    {
        $token = YourPWR_Session::get(self::FORM_TOKEN_KEY);

        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(16));
            YourPWR_Session::set(self::FORM_TOKEN_KEY, $token);
        }

        return $token;
    }

    /** The hidden field every quiz form that saves answers carries. */
    public static function form_token_field(): string
    {
        return '<input type="hidden" name="yourpwr_form_token" value="' . esc_attr(self::form_token()) . '">'
            . '<input type="hidden" name="' . self::NONCE_FIELD . '" value="' . esc_attr(wp_create_nonce(self::NONCE_ACTION)) . '">';
    }

    /**
     * True when the posted token matches the one in this visitor's session. A post from
     * another site, or from a session that was never shown the form, fails this and is
     * ignored: nothing is saved, and the page simply shows again.
     */
    public static function form_token_ok(): bool
    {
        $check = self::form_check();

        return $check['nonce'] && $check['session'];
    }

    /**
     * The two halves of the form check, so a rejection can say which half failed: the WordPress nonce, and the
     * token held in the visitor's own session.
     *
     * @return array{nonce: bool, session: bool, posted: string}
     */
    private static function form_check(): array
    {
        // Public quiz form: the nonce is verified first, and the session token is read from the post only once it has passed.
        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return ['nonce' => false, 'session' => false, 'posted' => ''];
        }

        $expected = YourPWR_Session::get(self::FORM_TOKEN_KEY);
        $posted = isset($_POST['yourpwr_form_token']) ? sanitize_text_field(wp_unslash((string) $_POST['yourpwr_form_token'])) : '';
        $sessionOk = is_string($expected) && $expected !== '' && $posted !== '' && hash_equals($expected, $posted);

        return ['nonce' => true, 'session' => $sessionOk, 'posted' => $posted];
    }

    public static function register(): void
    {
        add_filter('nonce_user_logged_out', [self::class, 'plain_visitor_uid'], PHP_INT_MAX, 2);
    }

    /**
     * Keeps the quiz form's nonce the same for a visitor who is not signed in. WordPress makes a nonce from the
     * visitor's user id, and for someone not signed in a plugin can give them one of its own through the
     * `nonce_user_logged_out` filter (WooCommerce does, once it has started a shopping session for the visitor). If
     * that id appears between the page being shown and the form being sent, the nonce no longer matches and the
     * visitor's answers are thrown away for no reason. So for this one form, a visitor who is not signed in is always
     * the plain, unnamed visitor (id 0), both when the nonce is made and when it is checked. A signed-in user is
     * never affected, and no other nonce is touched.
     *
     * @param int|string $uid
     * @param int|string $action
     */
    public static function plain_visitor_uid($uid, $action = '')
    {
        return $action === self::NONCE_ACTION ? 0 : $uid;
    }

    /**
     * Writes one debug-log line for a refused quiz form: which half of the check failed, and enough about the
     * visit to tell a stored visit that was lost from a token that is merely different.
     *
     * @param array{nonce: bool, session: bool, posted: string} $check
     */
    private static function log_rejection(string $step, array $check): void
    {
        if (!YourPWR_Logger::enabled()) {
            return;
        }

        $expected = YourPWR_Session::get(self::FORM_TOKEN_KEY);
        // Only a short fingerprint of the token that came with a verified form is kept, for the log; nothing is saved from it.
        $posted = (string) ($check['posted'] ?? '');
        $print = static fn (string $v): string => $v === '' ? '' : substr(hash('sha256', $v), 0, 6);

        YourPWR_Logger::log('quiz.form_rejected', [
            'step'               => $step,
            'nonce_ok'           => $check['nonce'],
            'session_token_ok'   => $check['session'],
            'cookie_sent'        => YourPWR_Session::has_cookie(),
            'expected_present'   => is_string($expected) && $expected !== '',
            'expected_print'     => is_string($expected) ? $print($expected) : '',
            'posted_print'       => $print($posted),
        ] + YourPWR_Session::diagnose());
    }

    private static function is_post(): bool
    {
        return sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
    }

    private static function handle_theme_request(): void
    {
        if (!self::is_post()) {
            return;
        }

        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return;
        }

        $theme = isset($_POST['theme']) ? sanitize_text_field(wp_unslash((string) $_POST['theme'])) : '';

        if (self::form_token_ok() && $theme !== '' && in_array($theme, self::ALLOWED_THEMES, true)) {
            YourPWR_Session::set('theme', $theme);
        }
    }

    /**
     * The few plain values the quiz links carry in the query string (?src=, ?utm_source=,
     * ?utm_campaign=, ?quiz=), unslashed and sanitised. Public links cannot carry a nonce,
     * and the only thing they change is a tag remembered for this visit.
     *
     * @return array<string, string>
     */
    private static function link_args(): array
    {
        $out = [];

        foreach (['src', 'utm_source', 'utm_campaign', 'quiz'] as $key) {
            // Public link, no nonce possible; only short tags and ids are read.
            $value = YourPWR_Request::get_text($key);

            if ($value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * The check-in step (YourPWR_Screening). Passing it carries on to the first
     * question page. Two or more "Yes" answers clears the session answers and
     * any saved quiz, logs one count for the advisor, and shows the stop page.
     */
    private static function handle_screening(EngineQuizController $quiz, QuestionRenderer $renderer, string $root, array $answers): void
    {
        $stopped = YourPWR_Screening::is_stopped();

        if (!$stopped && ($answers[YourPWR_Consent::FIELD_PRIVACY] ?? '') !== '1') {
            YourPWR_Session::set('yourpwr_gate_notice', 'profile');
            wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=PROFILE'));
            exit;
        }

        $showError = false;

        if (!$stopped && self::is_post()) {
            $result = self::read_screening_post($answers);

            if ($result === null) {
                YourPWR_Session::set('yourpwr_gate_notice', 'retry');
                $check = self::form_check();
                self::log_rejection(YourPWR_Screening::STEP, $check);
            } else {
                if ($result['outcome'] === 'stopped') {
                    YourPWR_Session::set('answers', []);
                    YourPWR_Session::forget('yourpwr_pending_prefill_answers');
                    YourPWR_Consent::forget();

                    if (YourPWR_Draft_Service::current() !== null) {
                        YourPWR_Draft_Service::discard();
                    }

                    YourPWR_Screening::mark_stopped();
                    wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . YourPWR_Screening::STEP));
                    exit;
                }

                if ($result['outcome'] === 'clear') {
                    $answers = $result['answers'];
                    YourPWR_Session::set('answers', $answers);
                    $nextStep = (string) ($quiz->nextPageId('PROFILE') ?: 'PROFILE');

                    YourPWR_Draft_Service::after_section(['type' => 'screening'], $answers, $nextStep);

                    YourPWR_Session::set('current_step', $nextStep);
                    wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode($nextStep)));
                    exit;
                }

                $showError = true;
            }
        }

        $page = ['id' => YourPWR_Screening::STEP, 'type' => $stopped ? 'screening_stop' : 'screening'];

        self::render_page($page, $answers, $showError ? ['screening' => true] : [], ['pages' => [], 'questions' => [], 'profile' => [], 'answers' => $answers], $quiz, $renderer, $root, YourPWR_Screening::STEP);
    }

    /**
     * Reads the check-in answers from the posted form. Returns null, having read nothing, when the nonce or the
     * session token does not match.
     *
     * @param array<string, mixed> $answers
     * @return array<string, mixed>|null
     */
    private static function read_screening_post(array $answers): ?array
    {
        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return null;
        }

        if (!self::form_token_ok()) {
            return null;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the public check-in step: only yes/no answers are read, and handle_post() accepts nothing else.
        return YourPWR_Screening::handle_post(YourPWR_Request::post(), $answers);
    }

    /**
     * The quiet note shown when someone is sent back to the first pages. Only
     * shown on the page they were sent to, so a stale note can never appear
     * somewhere it does not fit.
     */
    public static function gate_notice_text(string $notice, string $stepId): string
    {
        if ($notice === 'retry') {
            return 'Your answers could not be saved just then, because your visit did not carry over. Please press Continue again. If it keeps happening, allow cookies from this site, or try a private window, and let the website owner know.';
        }

        if ($notice === 'profile' && $stepId === 'PROFILE') {
            return 'Please complete this page first. Once you press Continue, you can move between the sections.';
        }

        if ($notice === YourPWR_Taster::NOTICE && $stepId === 'PROFILE') {
            return 'Your answers from the short check are filled in for you. Add the rest of your details to carry on.';
        }

        if ($notice === 'screen' && $stepId === YourPWR_Screening::STEP) {
            return 'Please complete this short check-in first. Once you have continued, you can move between the sections.';
        }

        return '';
    }

    /**
     * A signature of the answers that ignores empty values, unticked boxes and
     * the check-in marker, so that only a real change to an answer alters it.
     */
    private static function answers_signature(array $answers): string
    {
        unset($answers[YourPWR_Screening::ANSWER_KEY]);

        $clean = [];

        foreach ($answers as $key => $value) {
            if (is_array($value)) {
                $value = array_values(array_filter(array_map('strval', $value), static fn ($v) => $v !== ''));
                sort($value);
            } else {
                $value = trim((string) $value);
            }

            if ($value === '' || $value === [] || $value === '0') {
                continue;
            }

            $clean[(string) $key] = $value;
        }

        ksort($clean);

        return md5((string) wp_json_encode($clean));
    }

    /**
     * A quiet line at the top of a section on a retake where the previous
     * answers were filled back in: nothing needs confirming section by section,
     * and the link goes straight to the end (or to the first page that still
     * needs an answer). It goes away as soon as any answer is changed.
     */
    private static function retake_note_html(array $page, array $answers, EngineQuizController $quiz, string $stepId): string
    {
        $type = (string) ($page['type'] ?? '');

        if (($type !== 'questions' && $type !== 'profile') || empty(YourPWR_Session::get('yourpwr_prefill_sig'))) {
            return '';
        }

        if (!hash_equals((string) YourPWR_Session::get('yourpwr_prefill_sig'), self::answers_signature($answers))) {
            return '';
        }

        $target = YourPWR_Draft_Service::first_incomplete_page($quiz, $answers);

        if ($target === '' || $target === $stepId) {
            return '';
        }

        return '<p class="pwr-retake-note" role="status">Your answers from last time are filled in. Change anything that is different now, or <a href="?yourpwr_step='
            . esc_attr($target) . '">skip to the end</a>.</p>';
    }

    private static function render_page(array $page, array $answers, array $errors, array $reviewData, EngineQuizController $quiz, QuestionRenderer $renderer, string $root, string $stepId, ?string $compareError = null, bool $hasPendingPrefill = false, ?array $resumeDraft = null, ?array $savePanel = null): void
    {
        $theme = YourPWR_Session::get('theme') ?? 'green';
        $isTaster = YourPWR_Taster::active();
        $assetsUrl = yourpwr_assets_base_url();
        $assetsVersion = yourpwr_assets_version();

        // Make the form token and store the visit BEFORE any of the page is sent. Waiting until the request ends has been
        // seen to lose the token on some hosts, so the next post would then be refused.
        self::form_token();
        YourPWR_Session::save();

        ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Personal Wellness Report</title>
<?php YourPWR_Assets::print_stylesheet('yourpwr-quiz', $assetsUrl . '/css/pwb.css', (string) $assetsVersion); ?>
</head>
<body class="theme-<?php echo esc_attr($theme); ?>">
<div class="container">

<?php
// Someone who clicked a later section before finishing the first pages was sent
// back here: say why, once, and quietly. Anything else clears it unseen.
$gateNotice = (string) (YourPWR_Session::get('yourpwr_gate_notice') ?? '');
YourPWR_Session::forget('yourpwr_gate_notice');
$gateNoticeText = self::gate_notice_text($gateNotice, $stepId);
if ($gateNoticeText !== ''): ?>
<p class="pwr-gate-notice" role="status"><?php echo esc_html($gateNoticeText); ?></p>
<?php endif; ?>

<?php if (self::$cookieMissing): ?>
<p class="pwr-gate-notice" role="status">If the Begin button brought you back here, your browser may not be keeping this visit. The assessment needs cookies from this site to be allowed. Please check your browser&rsquo;s cookie settings, or try a private window, then press Begin again.</p>
<?php endif; ?>

<?php YourPWR_Output::html(self::retake_note_html($page, $answers, $quiz, $stepId)); ?>

<?php switch ($page['type'] ?? 'questions'):
    case 'welcome': ?>

<div class="welcome-card">
    <?php YourPWR_Output::html(self::welcome_advisor_html()); ?>
    <div class="welcome-icon"><?php YourPWR_Output::html($renderer->renderIcon($page['icon'] ?? 'leaf')); ?></div>
    <?php YourPWR_Output::html($renderer->render($page, $answers, $errors, $reviewData)); ?>

    <?php if ($compareError !== null): ?>
    <p class="error">We couldn&rsquo;t find a saved code matching &ldquo;<?php echo esc_html($compareError); ?>&rdquo; &mdash; check for typos, or just begin to start fresh.</p>
    <?php endif; ?>

    <?php $nextStepId = esc_attr($quiz->nextPageId($stepId)); ?>

    <?php if ($resumeDraft !== null): ?>
    <p class="welcome-prefill-intro">You started this assessment <?php echo esc_html($resumeDraft['savedAgo']); ?> ago. Carry on where you left off, or start again. Your saved answers are kept for <?php echo (int) $resumeDraft['days']; ?> days after your last visit, and are deleted if you start again.</p>
    <div class="welcome-prefill-choice">
        <a class="next" href="?yourpwr_resume=1">Continue where I left off</a>
        <a class="next previous" href="?yourpwr_resume=0">Start again</a>
    </div>
    <?php elseif ($hasPendingPrefill): ?>
    <p class="welcome-prefill-intro">We found your previous answers. Fill them back in so you can review and update them, or start with a blank assessment.</p>
    <div class="welcome-prefill-choice">
        <a class="next" href="?yourpwr_step=<?php echo esc_attr($nextStepId); ?>&amp;yourpwr_prefill=1">Fill in my previous answers</a>
        <a class="next previous" href="?yourpwr_step=<?php echo esc_attr($nextStepId); ?>&amp;yourpwr_prefill=0">Start from scratch</a>
    </div>
    <?php else: ?>
    <a class="next" href="?yourpwr_step=<?php echo esc_attr($nextStepId); ?>"><?php echo $isTaster ? esc_html('Start the ' . YourPWR_Quiz_Registry::definition(YourPWR_Quiz_Registry::current_id())['title']) : 'Begin Assessment'; ?></a>
    <?php endif; ?>

    <?php if ($isTaster): ?>
    <?php YourPWR_Output::html(YourPWR_Taster::welcome_note_html()); ?>
    <?php else: ?>
    <p class="welcome-note">Your progress is saved automatically as you complete the assessment.</p>
    <?php endif; ?>

    <?php if (!empty($page['stats'])): ?>
    <div class="welcome-stats">
        <?php foreach ($page['stats'] as $stat): ?>
        <div class="stat">
            <strong><?php echo esc_html($stat['value']); ?></strong>
            <span><?php echo esc_html($stat['label']); ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!$isTaster): ?>
    <?php $scope = ScopeStats::compute($root); ?>
    <div class="scope-banner">
        <div class="scope-banner-label">The depth behind your Report</div>
        <div class="scope-banner-grid">
            <div class="scope-stat"><strong><?php echo number_format($scope['foods']); ?></strong><span>Foods analysed</span></div>
            <div class="scope-stat"><strong><?php echo number_format($scope['bodySystems']); ?></strong><span>Body systems reviewed</span></div>
            <div class="scope-stat"><strong><?php echo number_format($scope['mechanisms']); ?></strong><span>Nutritional pathways modelled</span></div>
            <div class="scope-stat"><strong><?php echo number_format($scope['bioactives']); ?></strong><span>Bioactive mechanisms mapped</span></div>
            <div class="scope-stat"><strong><?php echo number_format($scope['nutrients']); ?></strong><span>Vitamins &amp; minerals scored</span></div>
            <div class="scope-stat scope-stat-highlight scope-stat-wide3">
                <strong><?php echo number_format((int) floor($scope['foodPathways'] / 100) * 100); ?>+</strong>
                <span>Food pathways traced</span>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($isTaster): ?>
    <p class="welcome-privacy-note">Your answers are used only to give you this result, and are kept only for this visit. They are never sold or used for advertising, and are shared only with the business that runs this check and, if you came through one, your <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>.</p>
    <?php else: ?>
    <p class="welcome-privacy-note">Every score in your Report is calculated right here, by our own nutritional pathway engine &mdash; there&rsquo;s no AI involved. Your answers are used only to make your report; they are never sold or used for advertising, and are shared only with the business that runs this assessment and, if you came through one, your <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>.</p>
    <?php endif; ?>
    <?php if (!$isTaster && class_exists('YourPWR_Methodology') && ($methodologyModal = YourPWR_Methodology::modal_markup()) !== ''): ?>
    <p class="welcome-science-link">Want to see how it works? <button type="button" class="welcome-science-button" data-pwb-method-open aria-haspopup="dialog">See the science behind your report</button></p>
    <?php YourPWR_Output::html($methodologyModal); YourPWR_Assets::print_script(YourPWR_Methodology::modal_js(), ['id' => 'pwb-method-dialog-behaviour']); ?>
    <?php endif; ?>
    <p class="welcome-disclaimer">This assessment is for educational and general wellness purposes only. It does not diagnose, treat, or replace professional medical advice. If any of your answers raise a personal health concern, please speak to your GP or a qualified healthcare professional.</p>

    <?php if (!$isTaster): ?>
    <details class="welcome-retake"<?php echo $compareError !== null ? ' open' : ''; ?>>
        <summary>Retaking the assessment? Enter your saved code</summary>
        <form method="get" class="welcome-retake-form">
            <input type="hidden" name="yourpwr_step" value="WELCOME">
            <label for="yourpwr_compare" class="screen-reader-text">Your saved code</label>
            <input type="text" id="yourpwr_compare" name="yourpwr_compare" placeholder="e.g. 7K2M-9XQP" value="<?php echo esc_attr($compareError ?? ''); ?>">
            <button class="next" type="submit">Find my code</button>
        </form>
    </details>
    <?php endif; ?>
</div>

<?php break;

    case 'profile': ?>

<form method="post" novalidate>
<input type="hidden" name="theme" value="<?php echo esc_attr($theme); ?>">
<?php YourPWR_Output::html(self::form_token_field()); ?>
<?php YourPWR_Output::html($renderer->render($page, $answers, $errors, $reviewData)); ?>

<?php if (!empty($errors)): ?>
<div class="error"><strong>Please correct the highlighted fields.</strong></div>
<?php foreach ($errors as $error): ?>
<div class="error"><strong><?php echo esc_html($error['label']); ?>:</strong> <?php echo esc_html($error['message']); ?></div>
<?php endforeach; ?>
<?php endif; ?>

<div class="nav-buttons">
<?php if ($previous = $quiz->previousPageId($stepId)): ?>
<a class="next previous" href="?yourpwr_step=<?php echo esc_attr($previous); ?>">Previous</a>
<?php else: ?>
<div></div>
<?php endif; ?>
<button class="next" type="submit">Continue</button>
</div>
</form>

<?php break;

    case 'questions': ?>

<form method="post" novalidate>
<input type="hidden" name="theme" value="<?php echo esc_attr($theme); ?>">
<?php YourPWR_Output::html(self::form_token_field()); ?>
<?php YourPWR_Output::html($renderer->render($page, $answers, $errors, $reviewData)); ?>

<?php if (!empty($errors)): ?>
<div class="error"><strong>Please answer all required questions before continuing.</strong></div>
<?php endif; ?>

<div class="nav-buttons">
<?php if ($previous = $quiz->previousPageId($stepId)): ?>
<a class="next previous" href="?yourpwr_step=<?php echo esc_attr($previous); ?>">Previous</a>
<?php else: ?>
<div></div>
<?php endif; ?>
<button class="next" type="submit">Continue</button>
</div>
</form>

<?php break;

    case 'screening': ?>

<?php YourPWR_Output::html(YourPWR_Screening::render_questions(!empty($errors['screening']))); ?>

<?php break;

    case 'screening_stop': ?>

<?php YourPWR_Output::html(YourPWR_Screening::render_stop()); ?>

<?php break;

    case 'taster_result': ?>

<?php YourPWR_Output::html(YourPWR_Taster::render_result($answers)); ?>

<?php break;

    case 'finish': ?>

<?php YourPWR_Output::html($renderer->render($page, $answers, $errors, $reviewData)); ?>

<?php
// "Building your report" screen: shown the moment the final button is pressed, so the
// wait for the report (scoring, PDF, emails) is not a blank page.
\YourPWR\Reports\Components\GeneratingOverlay::output(
    $root,
    'a.next[href="generate/"]',
    count(array_filter($answers, static fn($v) => $v !== null && $v !== '' && $v !== []))
);
?>

<?php break;
endswitch; ?>

<?php if ($savePanel !== null): ?>
<?php $savePanelHtml = YourPWR_Draft_Service::panel_markup($savePanel, $stepId); ?>
<?php YourPWR_Output::html($savePanelHtml); ?>
<?php if (strpos($savePanelHtml, 'pwr-copy-link') !== false): ?>
<?php YourPWR_Assets::print_script(YourPWR_Draft_Service::panel_js()); ?>
<?php endif; ?>
<?php endif; ?>

</div>
<?php // The script sits at the end of the page (it used to be deferred in the head): pwb.js reads the page as soon as it runs. ?>
<?php YourPWR_Assets::print_script_file('yourpwr-quiz', $assetsUrl . '/js/pwb.js', (string) $assetsVersion); ?>
</body>
</html>
<?php
    }

    /**
     * The quiz's "Generate My Wellness Report" link on the finish page
     * (see QuestionRenderer::renderReview()) points here. Re-validates
     * that every required question is answered — reachable directly via a
     * bookmark or a stale back-button, same guard the original
     * generate-report.php had — then builds, saves and redirects to the
     * report's own permanent URL rather than just echoing the HTML.
     */
    public static function handle_generate(): void
    {
        if (self::stop_unless_ready()) {
            return;
        }

        nocache_headers();
        self::ensure_session();

        // A taster makes no report: its result page is its end.
        if (YourPWR_Taster::active()) {
            wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=FINISH'));
            exit;
        }

        $answers = YourPWR_Session::get('answers') ?? [];

        // The session may have lost the answers while this browser still holds
        // a saved draft (save-and-resume, when switched on).
        if (empty($answers)) {
            $savedDraft = YourPWR_Draft_Service::current();

            if ($savedDraft !== null) {
                YourPWR_Draft_Service::restore_answers_only($savedDraft);
                $answers = YourPWR_Session::get('answers') ?? [];
            }
        }

        if (empty($answers)) {
            wp_die('No assessment found in this session. Please start the assessment again.');
        }

        // Nobody gets a report without having passed the check-in (see YourPWR_Screening).
        if (!YourPWR_Screening::passed($answers)) {
            wp_safe_redirect(home_url('/yourpwr/quiz/?yourpwr_step=' . rawurlencode((string) YourPWR_Screening::gate('FINISH', $answers))));
            exit;
        }

        $root = YOURPWR_PLUGIN_DIR . 'knowledgebase';

        $loader = new AssessmentLoader(new JsonLoader(), $root);
        $loader->load();
        self::prepare_profile_fields($loader);
        $quiz = new EngineQuizController($loader);

        $profile = [];
        foreach ($loader->profileFields()['fields'] as $field) {
            $profile[$field['key']] = $answers[$field['id']] ?? null;
        }

        $missingCount = 0;

        foreach ($quiz->pages() as $quizPage) {
            $page = $quiz->pageComponents($quizPage['id'], $answers);

            foreach ($page['components'] ?? [] as $component) {
                $type = $component['type'] ?? '';

                if ($type === 'profile') {
                    $field = $component['field'] ?? [];
                    if (empty($field['required'])) {
                        continue;
                    }
                    $value = $profile[$field['key'] ?? ''] ?? '';
                    $isEmpty = match ($field['type'] ?? '') {
                        'checkbox'     => empty($value) || (string) $value === '0',
                        'multi_select' => empty($value) || (is_array($value) && count($value) === 0),
                        default        => trim((string) $value) === '',
                    };
                    if ($isEmpty) {
                        $missingCount++;
                    }
                } elseif ($type === 'question') {
                    $question = $component['question'] ?? [];
                    if (empty($question['required']) || !VisibilityEvaluator::isVisible($question, $answers)) {
                        continue;
                    }
                    $value = $answers[$question['id']] ?? null;
                    $isEmpty = match ($question['answer_type'] ?? '') {
                        'multi_select' => empty($value) || (is_array($value) && count($value) === 0),
                        default        => trim((string) $value) === '',
                    };
                    if ($isEmpty) {
                        $missingCount++;
                    }
                }
            }
        }

        if ($missingCount > 0) {
            $plural = $missingCount === 1 ? 'question' : 'questions';
            wp_die(esc_html("Your Personal Wellness Report can't be generated yet — {$missingCount} required {$plural} still need answering. Please go back and complete the assessment before generating your report."));
        }

        $assessment = new Assessment(
            assessment: ['theme' => YourPWR_Session::get('theme') ?? 'green'],
            person: $profile,
            answers: $answers,
            bodySystems: [],
            preferences: $profile['dietary_preferences'] ?? [],
            restrictions: $answers['SAF006'] ?? [],
            goals: $answers['PF014'] ?? []
        );

        // Looked up before generation (rather than after, as before) —
        // ProductResolver/PackResolver need the consultant's shop region
        // (and, now, any pinned product/pack override) now, since which
        // products/packs get chosen has to happen at generation time (see
        // ReportDataBuilder::build()'s own docblock). Everything else
        // about the consultant (contact card, shop link rewriting) still
        // only matters at display time, unchanged.
        $consultantId = YourPWR_Session::get('yourpwr_consultant_id') ?? YourPWR_Wellness_Advisor::default_advisor_id();
        $consultant = $consultantId ? YourPWR_Wellness_Advisor::find_by_id((int) $consultantId) : null;
        $shopRegion = $consultant['shopRegion'] ?? null;
        $pinnedProductId = $consultant['pinnedProductId'] ?? null;
        $pinnedPackId = $consultant['pinnedPackId'] ?? null;

        $reportData = (new ReportDataBuilder())->build($assessment, $shopRegion, $pinnedProductId, $pinnedPackId, YourPWR_Edition::has_products());
        $reportData['theme'] = 'theme-' . (YourPWR_Session::get('theme') ?? 'green');

        // "Retake & compare" (Simon's call, 23 Sep 2026) — see
        // ProgressSection for how these three keys get rendered. Every
        // report gets a fresh code + retake link regardless of whether
        // this one itself was a retake; a report generated FROM a valid
        // code additionally gets the full before/after comparison.
        $compareCode = YourPWR_Session::get('yourpwr_compare_code') ?? null;

        // Also decides the usage ping's event name below (quiz_retaken vs
        // quiz_completed, Simon's call 28 Sep 2026) — deliberately keyed
        // off the snapshot actually resolving, not just a code being
        // present in the session, so a stale/unrecognised code (which
        // renders as a first-time report either way, per the comment
        // below) is counted as a completion, not a retake.
        $isRetake = false;

        if ($compareCode !== null) {
            $previousSnapshot = YourPWR_Progress_Repository::find_by_code($compareCode);

            if ($previousSnapshot !== null) {
                $isRetake = true;

                $reportData['progress'] = ProgressResolver::compare(
                    $reportData['dashboard']['radarSystems'] ?? [],
                    $previousSnapshot['scores'],
                    $previousSnapshot['createdAt']
                );
            }
            // An unrecognised/expired code shouldn't block the report —
            // it just means this one renders as if it were a first-time
            // report (the compact "save your code" callout instead of a
            // comparison), same philosophy as an unrecognised consultant
            // code above.
        }

        $reportData['progressCode'] = YourPWR_Progress_Repository::save(
            $reportData['dashboard']['radarSystems'] ?? []
        );
        $reportData['retakeUrl'] = home_url('/yourpwr/quiz/?yourpwr_step=WELCOME&yourpwr_compare=' . rawurlencode($reportData['progressCode']));

        // The raw questionnaire answers/profile, frozen exactly as submitted
        // — never live-refreshed like the commercial fields
        // YourPWR_Report_Live_Data touches, since this is a historical record of
        // what this person actually said on this date, not a fact about
        // today's catalogue. Not shown anywhere in the prospect-facing
        // report or PDF (Simon's call, 21 Sep 2026: keep those premium and
        // free of a 68-question data dump) — only surfaced to a consultant
        // via the admin Reports screen's "View Answers" link
        // (YourPWR_Admin_Reports::render_answers()), to help them talk through
        // the report with the prospect.
        $reportData['rawAnswers'] = $answers;
        $reportData['rawProfile'] = $profile;

        // Shop/factsheet links are no longer rewritten here at generation
        // time — YourPWR_Report_Live_Data re-resolves shopUrl/factsheetUrl
        // (along with price and image) fresh, against the consultant
        // attached to the report, every time it's viewed (see
        // YourPWR_Report_Renderer). Storing the raw, un-rewritten catalogue
        // values here keeps the frozen snapshot a true "what the engine
        // matched", with nothing baked in that could go stale.
        $personName = trim((string) ($profile['first_name'] ?? '') . ' ' . (string) ($profile['last_name'] ?? '')) ?: null;
        $personEmail = $profile['email'] ?? null;

        $guid = YourPWR_Report_Repository::save($reportData, $consultant['id'] ?? null, $personName, $personEmail);

        // Backfilled here rather than passed to the progressCode save()
        // call above, because the guid doesn't exist yet at that point —
        // see attach_report_guid()'s own docblock. This is what lets a
        // future retake resolve "your previous answers" from this code
        // (render()'s yourpwr_compare handling), not just the scores.
        YourPWR_Progress_Repository::attach_report_guid($reportData['progressCode'], $guid);

        // The record of what this person agreed to goes with the report, and is
        // deleted with it. Done before the saved quiz is cleared below, which
        // would otherwise take its consent row with it. Never blocks the report.
        YourPWR_Consent::attach_to_report($guid, $answers, YourPWR_Quiz_Registry::current_id(), YourPWR_Draft_Service::current());

        // The prospect's lead record, for their advisor's prospect list, alerts
        // and (only if they ticked the optional "remind me" box, which is only
        // offered when reminders apply) reminder emails. Never blocks the report.
        try {
            // Someone who already used the stop link in an unfinished-quiz
            // reminder is not signed up again by the tick still saved in their
            // answers; one who did not keeps the same stop link for the report
            // reminders (the saved quiz, and its link's code, go when they finish).
            $savedQuiz = YourPWR_Draft_Service::current();
            $stoppedEarlier = $savedQuiz !== null && $savedQuiz['reminderStoppedAt'] !== null;

            YourPWR_Lead_Repository::create_for_report(
                $guid,
                isset($consultant['id']) ? (int) $consultant['id'] : null,
                $personName,
                $personEmail,
                YourPWR_Lead_Repository::mobile_from_report($reportData),
                YourPWR_Lead_Repository::top_priority_from_report($reportData),
                false,
                null,
                $savedQuiz['reminderToken'] ?? null
            );
        } catch (\Throwable $e) {
            YourPWR_Logger::log('lead.create_failed', ['guid' => $guid, 'error' => $e->getMessage()]);
        }

                // The site's own local record of the completion. Nothing leaves the site.
        YourPWR_Event_Repository::log($isRetake ? 'quiz_retaken' : 'quiz_completed', $consultant['id'] ?? null);

        YourPWR_Logger::log('report_generated', [
            'guid' => $guid,
            'personName' => $personName,
            'personEmail' => $personEmail,
            'consultantId' => $consultant['id'] ?? null,
            'consultantEmail' => $consultant['email'] ?? null,
        ]);

        // Follow-up emails (prospect + consultant, each with a PDF summary
        // attached) use their own live-refreshed COPY of the report data —
        // built the same way YourPWR_Report_Renderer builds one for a page
        // view (see YourPWR_Report_Live_Data), just happening to run at the
        // very moment this report is generated rather than later when
        // someone opens the link. What's actually SAVED above stays the
        // raw, un-rewritten snapshot either way.
        $emailReportData = $reportData;
        if ($consultant !== null) {
            $emailReportData['consultant'] = $consultant;
        }
        $emailReportData = YourPWR_Report_Live_Data::refresh($emailReportData, $consultant);

        // Never let a mail-sending problem cost someone their own report —
        // this always finishes with the redirect below regardless of
        // whether either email actually went out.
        try {
            YourPWR_Report_Mailer::send($emailReportData, $guid, $consultant, $personName, $personEmail);
        } catch (\Throwable $e) {
            error_log('[YourPWR] Report follow-up email failed for guid ' . $guid . ': ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records a failed send so the site owner can find the cause.
            YourPWR_Logger::log('mailer.exception', ['guid' => $guid, 'error' => $e->getMessage()]);
        }

        // The quiz session has done its job — the report now lives
        // independently at its own guid URL, so there's nothing left for
        // this browser's quiz state to hold onto.
        YourPWR_Session::forget('answers', 'current_step', 'yourpwr_compare_code');
        YourPWR_Consent::forget();

        // The saved draft (save-and-resume) has done its job too.
        YourPWR_Draft_Service::complete();

        wp_safe_redirect(home_url('/yourpwr/r/' . $guid . '/'));
        exit;
    }

    /**
     * The optional "remind me about my report" tick-box (PF022) is only shown
     * when reminders can actually be sent for this visit: they came through a
     * Wellness Advisor's link, and that advisor and the site both have the
     * reminder emails switched on.
     */
    /**
     * Everything that adjusts the About You fields for this visit: puts this
     * site's consent wording on the tick-boxes, and hides the reminder
     * tick-box unless reminders can be sent.
     */
    private static function prepare_profile_fields(AssessmentLoader $loader): void
    {
        YourPWR_Consent::apply_to($loader);
        self::hide_reminder_field_unless_offered($loader);
    }

    private static function hide_reminder_field_unless_offered(AssessmentLoader $loader): void
    {
                // Lite sends no reminder emails, so the "remind me" tick-box is never offered.
                $loader->withoutProfileFields(['PF022']);
    }

    private static function ensure_session(): void
    {
        YourPWR_Session::start();
    }
}
