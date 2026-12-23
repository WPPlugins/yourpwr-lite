<?php

declare(strict_types=1);

use YourPWR\Reports\Components\AdvisorContact;

if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- this class prints whole pages and page sections that it builds itself, with every piece of text escaped (esc_html, esc_attr, esc_url) at the point it is added; the pieces are joined and printed once.

/**
 * The email-the-guide step at the end of a taster (plan item 1, lead magnet).
 *
 * After the Sleep Check result, a visitor can ask for the "Top Tips for Better
 * Sleep" guide by email. The guide is a redesigned, personalised document: the
 * pages that matter most for them come first (chosen from their taster
 * answers), the foods are the ones the engine picked for them, and it ends with
 * a link to the full assessment and the contact details of their Wellness
 * Advisor, or the site's default contact when there is no advisor.
 *
 * Nothing here is specific to sleep. Each taster that offers a guide has one
 * definition file, knowledgebase/guides/{quiz id}.json (tips, the answers that
 * make each one a priority, foods, GP page, diary, wording). A later taster
 * (Energy, Digestive) only needs its own file; this class and its templates are
 * unchanged.
 *
 * What is stored, and what is not: YourPWR_Taster_Lead_Repository keeps name, email,
 * the advisor, the result band, a small snapshot (which tips were put first and
 * which foods and GP notes were shown) and the consent. The answers
 * themselves are not kept. The emailed link opens the same guide again from the
 * snapshot, so the contact details on it are always the advisor's current ones.
 *
 * Consent: ticking the first box is required and covers sending the guide. The
 * second box is separate, unticked, and covers hearing from the advisor or
 * business by email afterwards. The wording shown is hashed and stored with the
 * request so it can be explained later.
 *
 * Routes: the form posts back to the quiz's result page (handled in
 * YourPWR_Quiz_Controller before any answers are touched) and the emailed link is
 * /yourpwr/guide/{token}/ (see YourPWR_Rewrite and serve() below).
 */
class YourPWR_Taster_Guide
{
    public const OPTION_CONTACT_NAME = 'yourpwr_guide_contact_name';
    public const OPTION_CONTACT_ROLE = 'yourpwr_guide_contact_role';
    public const OPTION_CONTACT_EMAIL = 'yourpwr_guide_contact_email';
    public const OPTION_CONTACT_PHONE = 'yourpwr_guide_contact_phone';
    public const OPTION_CONTACT_URL = 'yourpwr_guide_contact_url';
    public const OPTION_CONTACT_IMAGE = 'yourpwr_guide_contact_image';
    public const OPTION_NOTIFY_ENABLED = 'yourpwr_guide_notify_enabled';
    public const OPTION_NOTIFY_EMAIL = 'yourpwr_guide_notify_email';

    public const ACTION_FIELD = 'yourpwr_guide_action';
    public const ACTION_SEND = 'send';

    private const SESSION_CSRF = 'yourpwr_guide_csrf';

    /** The WordPress nonce on the request form and on the delete page (made with YourPWR_Guest_Nonce, so it stays valid for visitors who are not signed in). */
    private const NONCE_FIELD = 'yourpwr_guide_nonce';
    private const NONCE_SEND = 'yourpwr_guide_send';
    private const NONCE_DELETE = 'yourpwr_guide_delete';
    private const SESSION_FLASH = 'yourpwr_guide_flash';
    private const SESSION_COUNT = 'yourpwr_guide_requests';
    private const MAX_REQUESTS_PER_SESSION = 5;
    private const RESEND_SECONDS = 60;
    private const PRIORITY_COUNT = 3;
    private const PRIORITY_MIN = 3;

    /** @var array<string, array<string, mixed>|null> */
    private static array $cache = [];

    // ------------------------------------------------------------------
    // The definition
    // ------------------------------------------------------------------

    /**
     * The guide for a quiz, or null when that quiz has none or its file is
     * unreadable or incomplete.
     *
     * @return array<string, mixed>|null
     */
    public static function definition(string $quizId): ?array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $quizId)) {
            return null;
        }

        if (array_key_exists($quizId, self::$cache)) {
            return self::$cache[$quizId];
        }

        $path = YOURPWR_PLUGIN_DIR . 'knowledgebase/guides/' . $quizId . '.json';
        $guide = null;

        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);

            if (is_array($decoded) && !empty($decoded['title']) && !empty($decoded['tips']) && is_array($decoded['tips']) && ($decoded['quiz'] ?? '') === $quizId) {
                $guide = $decoded;
            }
        }

        return self::$cache[$quizId] = $guide;
    }

    /** Whether the current taster visit offers a guide. */
    public static function offered(): bool
    {
        return YourPWR_Taster::active() && self::definition(YourPWR_Quiz_Registry::current_id()) !== null;
    }

    // ------------------------------------------------------------------
    // Personalisation
    // ------------------------------------------------------------------

    /**
     * What the person's answers say about the guide: the result band, the tips
     * to put first (with the reason shown under each), the foods and the GP
     * notes. Small enough to store; holds no answers.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $answers
     * @param array{band: ?array, answered?: int, flags: list<string>, foods: list<array{name: string, group: string}>} $result
     * @return array<string, mixed>
     */
    public static function snapshot(array $guide, array $answers, array $result): array
    {
        [$priorities, $defaults] = self::pick_priorities($guide, $answers);
        $band = is_array($result['band'] ?? null) ? $result['band'] : [];

        return [
            'v'          => 1,
            'quiz_id'    => (string) $guide['quiz'],
            'first_name' => trim((string) ($answers['PF001'] ?? '')),
            'band'       => [
                'key'     => (string) ($band['key'] ?? ''),
                'label'   => (string) ($band['label'] ?? ''),
                'summary' => (string) ($band['summary'] ?? ''),
            ],
            'priorities' => $priorities,
            'defaults'   => $defaults,
            'foods'      => array_values(array_map(
                static fn(array $f): array => ['name' => (string) ($f['name'] ?? ''), 'group' => (string) ($f['group'] ?? '')],
                (array) ($result['foods'] ?? [])
            )),
            'flags'      => array_values(array_map('strval', (array) ($result['flags'] ?? []))),
        ];
    }

    /**
     * The tips to put first. A tip is a priority when one of its triggers is met
     * (an answer at or above the trigger's level); how strongly decides the
     * order. If fewer than three tips qualify, the guide's own default tips
     * (the ones with a default_rank) fill the gap, and when nothing qualifies at
     * all the page says these are good starting points for almost everyone.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $answers
     * @return array{0: list<array{id: string, reason: string}>, 1: bool} [priorities, all defaults]
     */
    private static function pick_priorities(array $guide, array $answers): array
    {
        $scored = [];

        foreach ((array) $guide['tips'] as $order => $tip) {
            $best = null;

            foreach ((array) ($tip['triggers'] ?? []) as $trigger) {
                $q = (string) ($trigger['q'] ?? '');

                if ($q === '' || !isset($answers[$q]) || !is_numeric($answers[$q])) {
                    continue;
                }

                $value = (float) $answers[$q];
                $min = (float) ($trigger['min'] ?? 1);

                // The strongest trigger the answer reaches wins, so the reason
                // quoted back is the most specific one that is true.
                if ($value + 1e-9 >= $min && ($best === null || $min > $best['min'])) {
                    $best = ['min' => $min, 'value' => $value, 'reason' => (string) ($trigger['reason'] ?? '')];
                }
            }

            if ($best !== null) {
                $scored[] = [
                    'id'       => (string) $tip['id'],
                    'reason'   => $best['reason'],
                    'strength' => $best['value'] * (float) ($tip['weight'] ?? 1),
                    'rank'     => (int) ($tip['default_rank'] ?? 99),
                    'order'    => $order,
                ];
            }
        }

        usort($scored, static fn(array $a, array $b): int => [$b['strength'], $a['rank'], $a['order']] <=> [$a['strength'], $b['rank'], $b['order']]);

        $chosen = array_slice($scored, 0, self::PRIORITY_COUNT);
        $triggered = count($chosen);
        $out = array_map(static fn(array $s): array => ['id' => $s['id'], 'reason' => $s['reason']], $chosen);

        if ($triggered < self::PRIORITY_MIN) {
            $defaults = [];

            foreach ((array) $guide['tips'] as $order => $tip) {
                $rank = (int) ($tip['default_rank'] ?? 99);

                if ($rank < 99 && !in_array((string) $tip['id'], array_column($out, 'id'), true)) {
                    $defaults[] = ['id' => (string) $tip['id'], 'rank' => $rank, 'order' => $order];
                }
            }

            usort($defaults, static fn(array $a, array $b): int => [$a['rank'], $a['order']] <=> [$b['rank'], $b['order']]);

            foreach ($defaults as $d) {
                if (count($out) >= self::PRIORITY_MIN) {
                    break;
                }

                $out[] = ['id' => $d['id'], 'reason' => ''];
            }
        }

        return [$out, $triggered === 0];
    }

    /**
     * Everything the document needs, resolved: wording from the guide, the
     * person's snapshot, and the contact card.
     *
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $contact
     * @return array<string, mixed>
     */
    public static function view(array $guide, array $snapshot, array $contact, string $quizUrl, string $manageUrl = ''): array
    {
        $tipsById = [];

        foreach ((array) $guide['tips'] as $tip) {
            $tipsById[(string) $tip['id']] = $tip;
        }

        $priorities = [];
        $priorityIds = [];

        foreach ((array) ($snapshot['priorities'] ?? []) as $p) {
            $id = (string) ($p['id'] ?? '');

            if (isset($tipsById[$id])) {
                $tip = $tipsById[$id];
                $tip['reason'] = (string) ($p['reason'] ?? '');
                $priorities[] = $tip;
                $priorityIds[] = $id;
            }
        }

        $chapters = [];

        foreach ((array) ($guide['chapters'] ?? []) as $chapter) {
            $tips = [];

            foreach ((array) $guide['tips'] as $tip) {
                if (($tip['chapter'] ?? '') === ($chapter['id'] ?? null) && !in_array((string) $tip['id'], $priorityIds, true)) {
                    $tips[] = $tip;
                }
            }

            $chapters[] = ['id' => (string) $chapter['id'], 'title' => (string) $chapter['title'], 'intro' => (string) ($chapter['intro'] ?? ''), 'tips' => $tips];
        }

        $foods = (array) ($guide['foods'] ?? []);
        $foods['personal'] = (array) ($snapshot['foods'] ?? []);

        $gp = (array) ($guide['gp'] ?? []);
        $gp['flags'] = (array) ($snapshot['flags'] ?? []);

        $next = (array) ($guide['next_step'] ?? []);
        $next['url'] = $quizUrl;

        $band = (array) ($snapshot['band'] ?? []);

        return [
            'brand'                   => self::brand_name(),
            'title'                   => (string) $guide['title'],
            'subtitle'                => (string) ($guide['subtitle'] ?? ''),
            'snapshot_label'          => (string) (YourPWR_Quiz_Registry::taster((string) $guide['quiz'])['snapshot'] ?? 'Your snapshot'),
            'first_name'              => (string) ($snapshot['first_name'] ?? ''),
            'band'                    => $band,
            'intro'                   => (array) ($guide['intro'] ?? []),
            'quiz_title'              => (string) (YourPWR_Quiz_Registry::definition((string) $guide['quiz'])['title'] ?? 'check'),
            'how'                     => (array) ($guide['how_it_works'] ?? $guide['how_sleep_works'] ?? []),
            'priorities_heading'      => $priorities !== [] && empty($snapshot['defaults']) ? 'Your priorities' : 'Good places to start',
            'priorities_are_defaults' => !empty($snapshot['defaults']),
            'priorities'              => $priorities,
            'chapters'                => $chapters,
            'foods'                   => $foods,
            'extras'                  => (array) ($guide['extras'] ?? []),
            'gp'                      => $gp,
            'diary'                   => (array) ($guide['diary'] ?? []),
            'next_step'               => $next,
            'contact'                 => $contact,
            'sources'                 => (array) ($guide['sources'] ?? []),
            'disclaimer'              => (string) ($guide['disclaimer'] ?? ''),
            'manage_url'              => $manageUrl,
        ];
    }

    private static function brand_name(): string
    {
        return trim((string) get_bloginfo('name'));
    }

    // ------------------------------------------------------------------
    // Who the guide comes from
    // ------------------------------------------------------------------

    /**
     * The contact card for a guide: the visit's Wellness Advisor when there is
     * one (name, photo and whichever contact routes they have chosen to show),
     * otherwise the default contact an administrator saved under YourPWR >
     * Settings, otherwise just the site's name.
     *
     * @return array{source: string, label: string, name: string, role: string, email: string, phone: string, whatsapp: string, booking: string, website: string, image: string, quiz_url: string, advisor_id: ?int}
     */
    public static function contact(?int $advisorId): array
    {
        $blank = ['source' => 'none', 'label' => 'Get in touch', 'name' => '', 'role' => '', 'email' => '', 'phone' => '', 'whatsapp' => '', 'booking' => '', 'website' => '', 'image' => '', 'quiz_url' => '', 'advisor_id' => null];

        if ($advisorId !== null && $advisorId > 0 && YourPWR_Wellness_Advisor::is_active_advisor($advisorId)) {
            $advisor = YourPWR_Wellness_Advisor::find_by_id($advisorId);

            if (is_array($advisor) && trim((string) ($advisor['name'] ?? '')) !== '') {
                $allows = static fn(string $m): bool => class_exists(AdvisorContact::class) ? AdvisorContact::allows($advisor, $m) : true;
                $pick = static fn(string $key, string $method): string => $allows($method) ? trim((string) ($advisor[$key] ?? '')) : '';

                return array_merge($blank, [
                    'source'     => 'advisor',
                    'label'      => ('Your ' . YourPWR_Advisor_Title::get()),
                    'name'       => trim((string) $advisor['name']),
                    'email'      => $pick('email', 'email'),
                    'phone'      => $pick('phone', 'phone'),
                    'whatsapp'   => $pick('whatsapp', 'whatsapp'),
                    'booking'    => $pick('bookingUrl', 'booking'),
                    'website'    => $pick('linkUrl', 'website'),
                    'image'      => trim((string) ($advisor['image'] ?? '')),
                    'quiz_url'   => trim((string) ($advisor['quizUrl'] ?? '')),
                    'advisor_id' => (int) $advisor['id'],
                ]);
            }
        }

        $name = trim((string) get_option(self::OPTION_CONTACT_NAME, ''));
        $url = trim((string) get_option(self::OPTION_CONTACT_URL, ''));

        if ($name !== '') {
            return array_merge($blank, [
                'source'  => 'default',
                'label'   => 'Get in touch',
                'name'    => $name,
                'role'    => trim((string) get_option(self::OPTION_CONTACT_ROLE, '')),
                'email'   => trim((string) get_option(self::OPTION_CONTACT_EMAIL, '')),
                'phone'   => trim((string) get_option(self::OPTION_CONTACT_PHONE, '')),
                'website' => preg_match('#^https?://#i', $url) ? $url : '',
                'image'   => trim((string) get_option(self::OPTION_CONTACT_IMAGE, '')),
            ]);
        }

        $site = self::brand_name();

        return $site !== '' ? array_merge($blank, ['name' => $site]) : $blank;
    }

    /** Where the guide's "take the full assessment" button goes. */
    public static function quiz_url(array $contact): string
    {
        return $contact['quiz_url'] !== '' ? $contact['quiz_url'] : home_url('/yourpwr/quiz/');
    }

    /** The name people are asked to agree to hear from: the advisor, or the site's default contact. */
    private static function contact_phrase(array $contact): string
    {
        return $contact['name'] !== '' ? $contact['name'] : 'us';
    }

    // ------------------------------------------------------------------
    // The form on the result page
    // ------------------------------------------------------------------

    /** @return array{guide: string, marketing: string, hash: string} The two consent labels as shown, and their hash. */
    public static function consent_wording(array $guide, array $contact): array
    {
        $offer = (array) ($guide['offer'] ?? []);
        $guideLabel = (string) ($offer['consent_guide'] ?? 'Please email me the guide.');
        $marketing = str_replace('{contact}', self::contact_phrase($contact), (string) ($offer['consent_marketing'] ?? ''));

        return [
            'guide'     => $guideLabel,
            'marketing' => $marketing,
            'hash'      => hash('sha256', $guideLabel . '|' . $marketing . '|' . YourPWR_Consent::controller_name() . '|' . YourPWR_Consent::privacy_url()),
        ];
    }

    private static function csrf_token(): string
    {
        if (empty(YourPWR_Session::get(self::SESSION_CSRF)) || !is_string(YourPWR_Session::get(self::SESSION_CSRF))) {
            YourPWR_Session::set(self::SESSION_CSRF, bin2hex(random_bytes(16)));
        }

        return YourPWR_Session::get(self::SESSION_CSRF);
    }

    /** "ann@example.com" shown as "a**@example.com". */
    public static function mask_email(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false || $at < 1) {
            return '';
        }

        return substr($email, 0, 1) . str_repeat('*', min(6, max(2, $at - 1))) . substr($email, $at);
    }

    /**
     * The "email me the guide" section shown on the taster result page, or ''
     * when this taster has no guide. After a send it shows a confirmation with
     * a link to open the guide now; after a problem it shows what to fix, with
     * the email typed so far kept.
     */
    public static function render_section(): string
    {
        $quizId = YourPWR_Quiz_Registry::current_id();
        $guide = self::definition($quizId);

        if ($guide === null || !YourPWR_Taster::active()) {
            return '';
        }

        $offer = (array) ($guide['offer'] ?? []);
        $flash = YourPWR_Session::has(self::SESSION_FLASH) && is_array(YourPWR_Session::get(self::SESSION_FLASH)) ? YourPWR_Session::get(self::SESSION_FLASH) : null;
        YourPWR_Session::forget(self::SESSION_FLASH);

        $html = '<section class="taster-guide" id="taster-guide"><h2>' . esc_html((string) ($offer['heading'] ?? 'Get your free guide')) . '</h2>';

        if ($flash !== null && ($flash['type'] ?? '') === 'ok') {
            $html .= '<div class="taster-guide-ok" role="status"><p><strong>On its way.</strong> We have emailed your guide to '
                . esc_html((string) ($flash['email'] ?? 'you')) . '. If it does not arrive in a few minutes, please check your junk folder.</p>';

            if (!empty($flash['url'])) {
                $html .= '<p><a class="next" href="' . esc_url((string) $flash['url']) . '">Open my guide now</a></p>';
            }

            return $html . '</div></section>';
        }

        $html .= '<p>' . esc_html((string) ($offer['text'] ?? '')) . '</p>';

        if ($flash !== null && ($flash['type'] ?? '') === 'error') {
            $html .= '<div class="taster-guide-error" role="alert"><p>' . esc_html((string) ($flash['message'] ?? 'Something went wrong. Please try again.')) . '</p></div>';
        }

        $contact = self::contact(self::session_advisor_id());
        $wording = self::consent_wording($guide, $contact);
        $email = (string) ($flash['values']['email'] ?? '');
        $privacy = YourPWR_Consent::privacy_url();

        $html .= '<form class="taster-guide-form" method="post" action="?yourpwr_step=FINISH#taster-guide">';
        $html .= '<input type="hidden" name="' . self::ACTION_FIELD . '" value="' . self::ACTION_SEND . '">';
        $html .= '<input type="hidden" name="yourpwr_guide_csrf" value="' . esc_attr(self::csrf_token()) . '">';
        $html .= YourPWR_Guest_Nonce::field(self::NONCE_FIELD, self::NONCE_SEND);
        // Hidden from people; a bot that fills every field gives itself away.
        $html .= '<div class="taster-guide-hp" aria-hidden="true"><label>Leave this empty <input type="text" name="yourpwr_guide_website" value="" tabindex="-1" autocomplete="off"></label></div>';
        $html .= '<p><label for="yourpwr_guide_email">' . esc_html((string) ($offer['email_label'] ?? 'Your email address')) . '</label>'
            . '<input type="email" id="yourpwr_guide_email" name="yourpwr_guide_email" value="' . esc_attr($email) . '" autocomplete="email" required></p>';
        $html .= '<p class="taster-guide-check"><label><input type="checkbox" name="yourpwr_guide_consent" value="1" required> '
            . esc_html($wording['guide']) . ($privacy !== '' ? ' <a href="' . esc_url($privacy) . '" target="_blank" rel="noopener">Privacy notice</a>' : '') . '</label></p>';

        if ($wording['marketing'] !== '') {
            $html .= '<p class="taster-guide-check"><label><input type="checkbox" name="yourpwr_guide_marketing" value="1"> ' . esc_html($wording['marketing']) . '</label></p>';
        }

        $html .= '<p><button type="submit" class="next">' . esc_html((string) ($offer['button'] ?? 'Email me the guide')) . '</button></p>';
        $html .= '</form></section>';

        return $html;
    }

    private static function session_advisor_id(): ?int
    {
        $id = YourPWR_Session::get('yourpwr_consultant_id') ?? null;

        if (empty($id)) {
            $id = YourPWR_Wellness_Advisor::default_advisor_id();
        }

        return empty($id) ? null : (int) $id;
    }

    // ------------------------------------------------------------------
    // The request
    // ------------------------------------------------------------------

    /** Whether the current request is the guide form being posted. */
    public static function is_request(): bool
    {
        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return false;
        }

        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_SEND)
        ) {
            return false;
        }

        return sanitize_text_field(wp_unslash($_POST[self::ACTION_FIELD] ?? '')) === self::ACTION_SEND
            && self::offered();
    }

    /**
     * Handles the posted form, then redirects back to the result page with a
     * message. Never returns. Called by YourPWR_Quiz_Controller before it looks at
     * the post as quiz answers, only once the taster's answers are complete.
     *
     * @param array<string, mixed> $answers
     */
    public static function handle_request(array $answers): void
    {
        $back = home_url('/yourpwr/quiz/?yourpwr_step=FINISH') . '#taster-guide';
        $quizId = YourPWR_Quiz_Registry::current_id();
        $guide = self::definition($quizId);
        $taster = YourPWR_Taster::block();

        $fail = static function (string $message, string $email = '') use ($back): void {
            YourPWR_Session::set(self::SESSION_FLASH, ['type' => 'error', 'message' => $message, 'values' => ['email' => $email]]);
            wp_safe_redirect($back);
            exit;
        };

        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_SEND)
        ) {
            $fail('This page had timed out, so nothing was sent. Please try again.');

            return;
        }

        if ($guide === null || $taster === null) {
            wp_safe_redirect($back);
            exit;
        }

        $email = trim(sanitize_text_field(wp_unslash($_POST['yourpwr_guide_email'] ?? '')));
        $sent = sanitize_text_field(wp_unslash($_POST['yourpwr_guide_csrf'] ?? ''));
        $expected = (string) (YourPWR_Session::get(self::SESSION_CSRF) ?? '');

        if ($expected === '' || !hash_equals($expected, $sent)) {
            $fail('Your session had expired, so nothing was sent. Please try again.', $email);
        }

        // A filled-in hidden field means a bot: act as if it worked.
        if (trim(sanitize_text_field(wp_unslash($_POST['yourpwr_guide_website'] ?? ''))) !== '') {
            wp_safe_redirect($back);
            exit;
        }

        $count = (int) (YourPWR_Session::get(self::SESSION_COUNT) ?? 0);

        if ($count >= self::MAX_REQUESTS_PER_SESSION) {
            $fail('That is quite a few requests. Please check your inbox, or try again later.', $email);
        }

        if (!is_email($email) || strlen($email) > 190) {
            $fail('Please enter a valid email address.', $email);
        }

        if (empty($_POST['yourpwr_guide_consent'])) {
            $fail('Please tick the box to say you would like the guide emailed to you.', $email);
        }

        YourPWR_Session::set(self::SESSION_COUNT, $count + 1);

        $email = sanitize_email($email);
        $result = YourPWR_Taster::result($answers, $taster);
        $snapshot = self::snapshot($guide, $answers, $result);
        $advisorId = self::session_advisor_id();
        $contact = self::contact($advisorId);
        $wording = self::consent_wording($guide, $contact);
        $marketing = !empty($_POST['yourpwr_guide_marketing']) && $wording['marketing'] !== '';
        $name = $snapshot['first_name'] !== '' ? mb_substr($snapshot['first_name'], 0, 190) : null;

        $lead = YourPWR_Taster_Lead_Repository::upsert([
            'quiz_id'       => $quizId,
            'consultant_id' => $contact['advisor_id'],
            'name'          => $name,
            'email'         => $email,
            'band_key'      => $snapshot['band']['key'] !== '' ? $snapshot['band']['key'] : null,
            'snapshot'      => $snapshot,
            'marketing'     => $marketing,
            'wording_hash'  => $wording['hash'],
            'controller'    => YourPWR_Consent::controller_name(),
        ]);

        if ($lead === null) {
            $fail('Sorry, we could not save your request. Please try again in a moment.', $email);
        }

        $url = self::guide_url((string) $lead['token']);

        // A double click, or a refresh, must not send the email twice.
        if (!YourPWR_Taster_Lead_Repository::sent_recently($quizId, $email, self::RESEND_SECONDS)) {
            if (!self::send_guide_email($lead, $guide, $contact, $snapshot)) {
                $fail('Sorry, we could not send the email just now. Please try again in a moment.', $email);
            }

            YourPWR_Taster_Lead_Repository::mark_sent((int) $lead['id']);
            YourPWR_Event_Repository::log('taster_guide_requested', $contact['advisor_id'], ['quiz' => $quizId, 'marketing' => $marketing ? 1 : 0]);
            self::notify($lead, $guide, $contact, $snapshot, $marketing);
        }

        YourPWR_Session::set(self::SESSION_FLASH, ['type' => 'ok', 'email' => self::mask_email($email), 'url' => $url]);
        wp_safe_redirect($back);
        exit;
    }

    public static function guide_url(string $token): string
    {
        return home_url('/yourpwr/guide/' . $token . '/');
    }

    // ------------------------------------------------------------------
    // The emails
    // ------------------------------------------------------------------

    /**
     * The email to the person: a button to open their guide, a line about the
     * full assessment, and (if they asked) how to stop hearing from the
     * advisor. A link rather than an attachment, so it is light and gets through
     * spam filters; the link opens a PDF where the site can make one.
     *
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $snapshot
     */
    private static function send_guide_email(array $lead, array $guide, array $contact, array $snapshot): bool
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $mail = (array) ($guide['email'] ?? []);
        $token = (string) $lead['token'];
        $guideUrl = self::guide_url($token);
        $quizUrl = self::quiz_url($contact);
        $first = trim((string) ($snapshot['first_name'] ?? ''));
        $controller = YourPWR_Consent::controller_name();

        $card = '';
        if ($contact['name'] !== '' && $contact['source'] !== 'none') {
            // Leave out any contact detail that is just the name again (an advisor
            // whose display name is their email address would otherwise appear twice).
            $bits = array_values(array_filter(
                [$contact['email'], $contact['phone']],
                static fn($b): bool => $b !== '' && strcasecmp(trim((string) $b), (string) $contact['name']) !== 0
            ));
            $card = '<p style="margin:22px 0 0;padding:14px 16px;background:#f7f9f8;border:1px solid #d9e2e0;border-radius:8px;font-size:14px;color:#3e4c59;">'
                . '<strong style="color:#14532d;">' . $e($contact['label']) . ': ' . $e($contact['name']) . '</strong>'
                . ($bits ? '<br>' . $e(implode('  |  ', $bits)) : '') . '</p>';
        }

        $stop = '';
        if (!empty($lead['marketing_optin'])) {
            $stop = '<p style="font-size:12px;color:#7b8794;">You asked to hear from ' . $e(self::contact_phrase($contact))
                . ' by email. <a href="' . $e(self::guide_url($token) . '?do=stop') . '" style="color:#2f7d52;">Stop these emails</a>.</p>';
        }

        $body = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;color:#1f2933;line-height:1.55;">'
            . '<h1 style="font-size:22px;color:#14532d;margin:0 0 12px;">' . $e($guide['title']) . '</h1>'
            . '<p>' . ($first !== '' ? 'Hi ' . $e($first) . ',' : 'Hello,') . '</p>'
            . '<p>' . $e($mail['intro'] ?? '') . '</p>'
            // Table-based button: Outlook ignores padding on an inline-block link, so the
            // padding sits on the cell and the link sits inside it.
            . '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:22px 0;"><tr>'
            . '<td bgcolor="#2f7d52" style="background:#2f7d52;border-radius:8px;padding:12px 22px;">'
            . '<a href="' . $e($guideUrl) . '" style="color:#ffffff;text-decoration:none;font-weight:bold;font-size:16px;">'
            . $e($mail['button'] ?? 'Open my guide') . '</a></td></tr></table>'
            . '<p style="font-size:14px;color:#52606d;">' . $e($mail['quiz_text'] ?? '') . ' <a href="' . $e($quizUrl) . '" style="color:#2f7d52;">' . $e($mail['quiz_button'] ?? 'Take the full assessment') . '</a></p>'
            . $card
            . '<hr style="border:0;border-top:1px solid #e2e8e5;margin:26px 0 14px;">'
            . '<p style="font-size:12px;color:#7b8794;">' . $e($guide['disclaimer'] ?? '') . '</p>'
            . $stop
            . '<p style="font-size:12px;color:#7b8794;">We hold your email address to send you this guide' . ($controller !== '' ? ' (' . $e($controller) . ')' : '') . '. '
            . '<a href="' . $e(self::guide_url($token) . '?do=delete') . '" style="color:#7b8794;">Delete my details</a>.</p>'
            . '</div>';

        $ok = wp_mail((string) $lead['person_email'], (string) ($mail['subject'] ?? $guide['title']), $body, ['Content-Type: text/html; charset=UTF-8']);

        if (!$ok) {
            YourPWR_Logger::log('taster_guide.mail_failed', ['quiz' => $guide['quiz']]);
        }

        return (bool) $ok;
    }

    /**
     * Tells the site (always, unless switched off) and the advisor (only when the
     * person ticked the box to hear from them) that someone asked for a guide.
     *
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $guide
     * @param array<string, mixed> $contact
     * @param array<string, mixed> $snapshot
     */
    private static function notify(array $lead, array $guide, array $contact, array $snapshot, bool $marketing): void
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $title = (string) $guide['title'];
        $band = (string) ($snapshot['band']['label'] ?? '');
        $name = trim((string) ($lead['person_name'] ?? ''));

        $body = '<p>' . $e($name !== '' ? $name : 'Someone') . ' (' . $e($lead['person_email']) . ') asked for the guide <strong>' . $e($title) . '</strong>.</p>'
            . '<p>Result: ' . $e($band !== '' ? $band : 'not recorded') . '. Advisor: ' . $e($contact['source'] === 'advisor' ? $contact['name'] : 'none') . '.</p>'
            . '<p>' . ($marketing ? 'They ticked the box to hear from ' . $e(self::contact_phrase($contact)) . ' by email.' : 'They did not tick the box to hear from us by email, so please do not contact them about anything else.') . '</p>'
            . '';

        if (get_option(self::OPTION_NOTIFY_ENABLED, '1') !== '0') {
            $to = trim((string) get_option(self::OPTION_NOTIFY_EMAIL, ''));
            $to = is_email($to) ? $to : (string) get_option('admin_email', '');

            if (is_email($to)) {
                wp_mail($to, 'New guide request: ' . $title, $body, ['Content-Type: text/html; charset=UTF-8']);
            }
        }

        if ($marketing && $contact['source'] === 'advisor' && is_email($contact['email'])) {
            $adminAddress = strtolower((string) get_option('admin_email', ''));

            if (strtolower($contact['email']) !== $adminAddress) {
                wp_mail($contact['email'], 'New guide request: ' . $title, $body, ['Content-Type: text/html; charset=UTF-8']);
            }
        }
    }

    // ------------------------------------------------------------------
    // The link in the email
    // ------------------------------------------------------------------

    /**
     * Serves /yourpwr/guide/{token}/: the guide (a PDF where the site makes PDFs,
     * a web page otherwise), or ?do=stop / ?do=delete for the two things the
     * footer of the email offers.
     */
    public static function serve(string $token): void
    {
        $lead = YourPWR_Taster_Lead_Repository::find_by_token($token);

        if ($lead === null) {
            self::page('Link not recognised', 'This link does not match a guide request. It may have been deleted, or the link may be incomplete.', 404);
            return;
        }

        $action = sanitize_key(YourPWR_Request::get_text('do'));

        if ($action === 'stop') {
            YourPWR_Taster_Lead_Repository::stop_marketing($token);
            self::page('Emails stopped', 'You will not get any more emails from us about this. Your guide is still available at the same link.');
            return;
        }

        if ($action === 'delete') {
            if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST') {
                if (!isset($_POST[self::NONCE_FIELD])
                    || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_DELETE)
                ) {
                    self::page('This page has timed out', 'For your safety this page only works for a short time. Nothing has been deleted. Please open the link in your email again, and press the button.');
                    return;
                }

                YourPWR_Taster_Lead_Repository::delete_by_token($token);
                self::page('Your details have been deleted', 'We have deleted your email address and the record of your guide request. The link in your email no longer works.');
                return;
            }

            self::page(
                'Delete my details?',
                'This deletes your email address and the record of your guide request. The guide link in your email will stop working. Your quiz answers are not stored with it.',
                200,
                '<form method="post" action="?do=delete" style="margin-top:20px;">' . YourPWR_Guest_Nonce::field(self::NONCE_FIELD, self::NONCE_DELETE) . '<button type="submit" style="background:#b42318;color:#fff;border:0;border-radius:8px;padding:11px 22px;font-size:15px;cursor:pointer;">Yes, delete my details</button></form>'
            );
            return;
        }

        $guide = self::definition((string) $lead['quiz_id']);
        $snapshot = json_decode((string) ($lead['snapshot'] ?? ''), true);

        if ($guide === null || !is_array($snapshot)) {
            self::page('Guide unavailable', 'Sorry, we cannot show this guide right now. Please try again later.', 404);
            return;
        }

        $advisorId = !empty($lead['consultant_id']) ? (int) $lead['consultant_id'] : null;
        $contact = self::contact($advisorId);
        $view = self::view($guide, $snapshot, $contact, self::quiz_url($contact), self::guide_url($token));

        YourPWR_Taster_Lead_Repository::mark_opened((int) $lead['id']);

        // Lite shows the short guide as a web page. There are no PDFs in YourPWR Lite.

        header('Content-Type: text/html; charset=UTF-8');
        header('X-Robots-Tag: noindex');
        YourPWR_Output::stream(str_replace('<head>', '<head><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">', YourPWR_Guide_Document::guide_html($view, false)));
    }

    private static function page(string $heading, string $message, int $status = 200, string $extra = ''): void
    {
        if (function_exists('status_header')) {
            status_header($status);
        }

        header('Content-Type: text/html; charset=UTF-8');
        header('X-Robots-Tag: noindex');

        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . esc_html($heading) . '</title></head>'
            . '<body style="font-family:-apple-system,Helvetica,Arial,sans-serif;max-width:480px;margin:100px auto;text-align:center;color:#1f2933;padding:0 20px;">'
            . '<h1 style="font-size:22px;">' . esc_html($heading) . '</h1>'
            . '<p style="color:#52606d;line-height:1.6;">' . esc_html($message) . '</p>';
        YourPWR_Output::html($extra);
        echo '</body></html>';
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    /** Saves the guide settings from the Settings form. */
    public static function save_settings(array $post): void
    {
        $text = static fn(string $key): string => sanitize_text_field(trim((string) ($post[$key] ?? '')));

        update_option(self::OPTION_CONTACT_NAME, mb_substr($text('yourpwr_guide_contact_name'), 0, 120));
        update_option(self::OPTION_CONTACT_ROLE, mb_substr($text('yourpwr_guide_contact_role'), 0, 120));

        $email = sanitize_email(trim((string) ($post['yourpwr_guide_contact_email'] ?? '')));
        update_option(self::OPTION_CONTACT_EMAIL, is_email($email) ? $email : '');
        update_option(self::OPTION_CONTACT_PHONE, mb_substr($text('yourpwr_guide_contact_phone'), 0, 40));
        update_option(self::OPTION_CONTACT_URL, esc_url_raw(trim((string) ($post['yourpwr_guide_contact_url'] ?? ''))));
        update_option(self::OPTION_CONTACT_IMAGE, esc_url_raw(trim((string) ($post['yourpwr_guide_contact_image'] ?? ''))));
        update_option(self::OPTION_NOTIFY_ENABLED, isset($post['yourpwr_guide_notify_enabled']) ? '1' : '0');

        $notify = sanitize_email(trim((string) ($post['yourpwr_guide_notify_email'] ?? '')));
        update_option(self::OPTION_NOTIFY_EMAIL, is_email($notify) ? $notify : '');
    }

    /** The table row for the Settings screen. */
    public static function settings_row(): void
    {
        $get = static fn(string $key): string => (string) get_option($key, '');
        $notifyOn = get_option(self::OPTION_NOTIFY_ENABLED, '1') !== '0';
        ?>
        <tr>
            <th scope="row">Free guides (taster sign-ups)</th>
            <td>
                <p style="margin-top:0;">
                    The short taster quizzes can email the visitor a guide. It ends with contact details: their <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>'s if they came through an advisor's link, otherwise the default contact below.
                </p>
                <p>
                    <label for="yourpwr_guide_contact_name">Default contact: name</label><br>
                    <input type="text" class="regular-text" name="yourpwr_guide_contact_name" id="yourpwr_guide_contact_name" value="<?php echo esc_attr($get(self::OPTION_CONTACT_NAME)); ?>" placeholder="For example: Jane Smith">
                </p>
                <p>
                    <label for="yourpwr_guide_contact_role">Role or line under the name (optional)</label><br>
                    <input type="text" class="regular-text" name="yourpwr_guide_contact_role" id="yourpwr_guide_contact_role" value="<?php echo esc_attr($get(self::OPTION_CONTACT_ROLE)); ?>" placeholder="For example: <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>">
                </p>
                <p>
                    <label for="yourpwr_guide_contact_email">Email</label><br>
                    <input type="email" class="regular-text" name="yourpwr_guide_contact_email" id="yourpwr_guide_contact_email" value="<?php echo esc_attr($get(self::OPTION_CONTACT_EMAIL)); ?>">
                </p>
                <p>
                    <label for="yourpwr_guide_contact_phone">Phone</label><br>
                    <input type="text" class="regular-text" name="yourpwr_guide_contact_phone" id="yourpwr_guide_contact_phone" value="<?php echo esc_attr($get(self::OPTION_CONTACT_PHONE)); ?>">
                </p>
                <p>
                    <label for="yourpwr_guide_contact_url">Website or booking link</label><br>
                    <input type="url" class="regular-text" name="yourpwr_guide_contact_url" id="yourpwr_guide_contact_url" value="<?php echo esc_attr($get(self::OPTION_CONTACT_URL)); ?>">
                </p>
                <p>
                    <label for="yourpwr_guide_contact_image">Photo or logo (web address of an image in your Media Library)</label><br>
                    <input type="url" class="regular-text" name="yourpwr_guide_contact_image" id="yourpwr_guide_contact_image" value="<?php echo esc_attr($get(self::OPTION_CONTACT_IMAGE)); ?>">
                </p>
                <p>
                    <label for="yourpwr_guide_notify_enabled">
                        <input type="checkbox" name="yourpwr_guide_notify_enabled" id="yourpwr_guide_notify_enabled" value="1" <?php checked($notifyOn); ?>>
                        Email me each time someone asks for a guide
                    </label><br>
                    <label for="yourpwr_guide_notify_email">Send those to</label>
                    <input type="email" class="regular-text" name="yourpwr_guide_notify_email" id="yourpwr_guide_notify_email" value="<?php echo esc_attr($get(self::OPTION_NOTIFY_EMAIL)); ?>" placeholder="<?php echo esc_attr((string) get_option('admin_email', '')); ?>">
                </p>
                <p class="description">
                    <?php echo esc_html(YourPWR_Advisor_Title::aCap()); ?>'s own name, photo and contact choices (their profile) are used instead of this contact whenever the visit came through their link. They are told about a request only when the visitor also ticked the separate box to hear from them. See <a href="<?php echo esc_url(admin_url('admin.php?page=' . YourPWR_Taster_Guide_Admin::SLUG)); ?>">Guide sign-ups</a> for the list.
                </p>
            </td>
        </tr>
        <?php
    }
}
