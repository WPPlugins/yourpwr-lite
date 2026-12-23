<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The advisor's digital business card (plan item 52, phase 1).
 *
 * Each Wellness Advisor can switch on a small public page of their own,
 * at /yourpwr/vc/{card-address}/, built to be opened from a QR code or a link on a
 * phone:
 *
 *   /yourpwr/vc/{slug}/              the card
 *   /yourpwr/vc/{slug}/contact.vcf   "Save contact": a contact file for the phone's address book
 *   /yourpwr/vc/{slug}/qr.svg        the card's QR code (also qr.png where the server can draw images)
 *   /yourpwr/vc/{slug}/icon.jpg      the advisor's photo as a small square, used as the card's icon
 *   /yourpwr/vc/{slug}/manifest.json and /sw.js
 *                                what lets the advisor add their own card to their home
 *                                screen and open it with no signal
 *
 * The card address is the advisor's own, permanent and separate from their
 * quiz code, so changing one never breaks the other. When an advisor changes it,
 * the last two old addresses keep working (they forward), because the old one
 * may already be printed on a card or a banner.
 *
 * What the card shows is the advisor's choice, field by field. Name, photo, role,
 * introduction, the quiz button, website, booking and social links are on by
 * default; email, phone, WhatsApp and address are OFF until the advisor ticks them,
 * because a QR code on a flyer is seen by strangers. Nothing is shown, in the page
 * or in the contact file, that the advisor has not ticked.
 *
 * The page is a lean standalone document (no theme, no tracking scripts, no
 * cookies, no third-party requests). It is asked not to be indexed by search
 * engines unless the advisor allows it.
 *
 * "Share your details": a visitor can send their own name and email to the advisor.
 * Two separate boxes: one REQUIRED box that names the advisor and agrees to share
 * the details with them, and one unticked box for emails. There is no cookie or
 * login, so spam is held back with: a signed time token (not too fast, not too
 * old), a hidden field that people never fill in, a limit per visitor address
 * (kept as a salted hash for an hour), a daily limit per advisor, and a
 * one-minute pause before the same address can be sent again. The advisor gets
 * one email (grouped if many arrive together); the person gets none.
 */
final class YourPWR_Business_Card
{
    public const META_ENABLED = 'yourpwr_card_enabled';
    public const META_SLUG = 'yourpwr_card_slug';
    public const META_FIELDS = 'yourpwr_card_fields';
    public const META_ROLE = 'yourpwr_card_role';
    public const META_BIO = 'yourpwr_card_bio';
    public const META_ADDRESS = 'yourpwr_card_address';
    public const META_ACCENT = 'yourpwr_card_accent';
    public const META_ALERTS_OFF = 'yourpwr_card_alerts_off';
    public const META_INDEX = 'yourpwr_card_index';
    public const META_ACCRED = 'yourpwr_card_accreditations';
    public const META_BUTTON_LABEL = 'yourpwr_card_button_label';
    public const META_BUTTON_URL = 'yourpwr_card_button_url';
    public const META_VIDEO = 'yourpwr_card_video';
    public const META_LOGO = 'yourpwr_card_logo';
    public const META_REQUIRE = 'yourpwr_card_require';
    public const META_INTEREST_MODE = 'yourpwr_card_interest_mode';
    public const META_INTEREST_LABEL = 'yourpwr_card_interest_label';
    public const META_EVENT_TAG = 'yourpwr_card_event_tag';
    public const META_INTEREST_OPTIONS = 'yourpwr_card_interest_options';

    public const OPTION_OLD_SLUGS = 'yourpwr_card_old_slugs';

    public const SLUG_MIN = 3;
    public const SLUG_MAX = 40;
    public const ROLE_MAX = 80;
    public const BIO_MAX = 300;
    public const ADDRESS_MAX = 200;
    public const ACCRED_LINES = 5;
    public const ACCRED_LINE_MAX = 100;
    public const BUTTON_LABEL_MAX = 40;
    public const URL_MAX = 300;
    public const INTEREST_LABEL_MAX = 60;
    public const INTEREST_OPTIONS_MAX = 8;
    public const INTEREST_OPTION_MAX = 60;

    /** What the share form must be given: an email address, a phone number, or either. */
    public const REQUIRE_CHOICES = ['email' => 'An email address', 'phone' => 'A phone number', 'either' => 'An email address or a phone number'];

    /** The interest list: none, the six mini-quiz topics, or the advisor's own lines. */
    public const INTEREST_MODES = ['off' => 'Do not ask', 'topics' => 'The mini-quiz topics', 'custom' => 'My own list'];

    /** Where an introduction video may be: it is only linked to, never loaded into the card. */
    public const VIDEO_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'vimeo.com', 'www.vimeo.com'];


    public const DEFAULT_ACCENT = '#0b6b57';

    /** Seconds before a form can be sent, and how long its token lasts. */
    public const TOKEN_MIN_AGE = 3;
    public const TOKEN_MAX_AGE = 86400;

    public const RATE_LIMIT = 5;
    public const RATE_WINDOW = 3600;
    public const DEFAULT_DAILY_CAP = 50;
    public const RESEND_GUARD = 60;

    /** More than this many shares within GROUP_WINDOW seconds are reported in one email. */
    public const GROUP_AFTER = 5;
    public const GROUP_WINDOW = 600;

    public const PHOTO_MAX_BYTES = 51200;

    private const FILES = ['contact.vcf', 'qr.svg', 'qr.png', 'icon.jpg', 'manifest.json', 'sw.js'];

    /**
     * What an advisor can show on their card. The name is always shown.
     *
     * @var array<string, array{label: string, default: bool, hint: string}>
     */
    public const FIELDS = [
        'photo'    => ['label' => 'My photo', 'default' => true, 'hint' => 'Only a photo kept on this website is shown.'],
        'role'     => ['label' => 'My role', 'default' => true, 'hint' => ''],
        'bio'      => ['label' => 'My introduction', 'default' => true, 'hint' => ''],
        'quiz'     => ['label' => 'A button for my wellness quiz', 'default' => true, 'hint' => ''],
        'website'  => ['label' => 'My website link', 'default' => true, 'hint' => 'The link set on My profile.'],
        'booking'  => ['label' => 'My booking link', 'default' => true, 'hint' => 'The link set on My profile.'],
        'social'   => ['label' => 'My social media links', 'default' => true, 'hint' => 'Facebook, Instagram and LinkedIn, as set on My profile.'],
        'accreditations' => ['label' => 'My accreditations and registrations', 'default' => true, 'hint' => 'The lines you write under Your words.'],
        'button'   => ['label' => 'My own button', 'default' => true, 'hint' => 'The label and link you write under Your words.'],
        'video'    => ['label' => 'A link to my introduction video', 'default' => true, 'hint' => 'Opens YouTube or Vimeo. Nothing from them loads until it is tapped.'],
        'email'    => ['label' => 'My email address', 'default' => false, 'hint' => 'Anyone who sees the card, or the QR code, will see this.'],
        'phone'    => ['label' => 'My phone number', 'default' => false, 'hint' => 'Anyone who sees the card, or the QR code, will see this.'],
        'whatsapp' => ['label' => 'My WhatsApp number', 'default' => false, 'hint' => 'Anyone who sees the card, or the QR code, will see this.'],
        'address'  => ['label' => 'My address', 'default' => false, 'hint' => 'One line. Anyone who sees the card, or the QR code, will see this.'],
    ];

    public static function register(): void
    {
        add_action('delete_user', [self::class, 'on_delete_user'], 10, 2);
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public static function is_enabled(int $advisorId): bool
    {
        return get_user_meta($advisorId, self::META_ENABLED, true) === '1';
    }

    /** @return list<string> the field keys shown on this advisor's card */
    public static function visible_fields(int $advisorId): array
    {
        $stored = get_user_meta($advisorId, self::META_FIELDS, true);

        if (!is_array($stored)) {
            return array_keys(array_filter(self::FIELDS, static fn (array $f): bool => $f['default']));
        }

        return array_values(array_intersect(array_map('strval', $stored), array_keys(self::FIELDS)));
    }

    /**
     * @return array{role: string, bio: string, address: string, accent: string, alertsOff: bool, index: bool, accreditations: string, buttonLabel: string, buttonUrl: string, videoUrl: string, require: string, interestMode: string, interestLabel: string, interestOptions: string, eventTag: string}
     */
    public static function settings(int $advisorId): array
    {
        $accent = (string) get_user_meta($advisorId, self::META_ACCENT, true);
        $require = (string) get_user_meta($advisorId, self::META_REQUIRE, true);
        $mode = (string) get_user_meta($advisorId, self::META_INTEREST_MODE, true);

        return [
            'role'            => (string) get_user_meta($advisorId, self::META_ROLE, true),
            'bio'             => (string) get_user_meta($advisorId, self::META_BIO, true),
            'address'         => (string) get_user_meta($advisorId, self::META_ADDRESS, true),
            'accent'          => preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : '',
            'alertsOff'       => get_user_meta($advisorId, self::META_ALERTS_OFF, true) === '1',
            'index'           => get_user_meta($advisorId, self::META_INDEX, true) === '1',
            'accreditations'  => (string) get_user_meta($advisorId, self::META_ACCRED, true),
            'buttonLabel'     => (string) get_user_meta($advisorId, self::META_BUTTON_LABEL, true),
            'buttonUrl'       => (string) get_user_meta($advisorId, self::META_BUTTON_URL, true),
            'videoUrl'        => (string) get_user_meta($advisorId, self::META_VIDEO, true),
            'require'         => isset(self::REQUIRE_CHOICES[$require]) ? $require : 'email',
            'interestMode'    => isset(self::INTEREST_MODES[$mode]) ? $mode : 'off',
            'interestLabel'   => (string) get_user_meta($advisorId, self::META_INTEREST_LABEL, true),
            'interestOptions' => (string) get_user_meta($advisorId, self::META_INTEREST_OPTIONS, true),
            'eventTag'        => YourPWR_Contact_Repository::tag_text((string) get_user_meta($advisorId, self::META_EVENT_TAG, true)),
        ];
    }

    /**
     * Saves the "My card" form. $post is the posted fields (already unslashed).
     * Everything that is acceptable is saved; the problems found are returned in
     * plain words (empty list when all was fine).
     *
     * @param array<string, mixed> $post
     * @return list<string>
     */
    public static function save_settings(int $advisorId, array $post): array
    {
        $problems = [];
        $chosen = isset($post['fields']) && is_array($post['fields']) ? array_map('strval', $post['fields']) : [];
        update_user_meta($advisorId, self::META_FIELDS, array_values(array_intersect($chosen, array_keys(self::FIELDS))));

        update_user_meta($advisorId, self::META_ROLE, self::text((string) ($post['role'] ?? ''), self::ROLE_MAX));
        update_user_meta($advisorId, self::META_BIO, self::text((string) ($post['bio'] ?? ''), self::BIO_MAX, true));
        update_user_meta($advisorId, self::META_ADDRESS, self::text((string) ($post['address'] ?? ''), self::ADDRESS_MAX));
        update_user_meta($advisorId, self::META_ALERTS_OFF, !empty($post['alerts_off']) ? '1' : '0');
        update_user_meta($advisorId, self::META_INDEX, !empty($post['index']) ? '1' : '0');
        update_user_meta($advisorId, self::META_ENABLED, !empty($post['enabled']) ? '1' : '0');

        $accent = (string) ($post['accent'] ?? '');
        update_user_meta($advisorId, self::META_ACCENT, preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : '');

        update_user_meta($advisorId, self::META_ACCRED, self::accreditation_lines((string) ($post['accreditations'] ?? '')));

        $buttonUrl = self::web_address((string) ($post['button_url'] ?? ''));
        $buttonLabel = self::text((string) ($post['button_label'] ?? ''), self::BUTTON_LABEL_MAX);

        if (trim((string) ($post['button_url'] ?? '')) !== '' && $buttonUrl === '') {
            $problems[] = 'Your own button needs a web address that starts with https:// (or http://).';
        }

        update_user_meta($advisorId, self::META_BUTTON_URL, $buttonUrl);
        update_user_meta($advisorId, self::META_BUTTON_LABEL, $buttonUrl !== '' ? $buttonLabel : '');

        $video = self::video_address((string) ($post['video_url'] ?? ''));

        if (trim((string) ($post['video_url'] ?? '')) !== '' && $video === '') {
            $problems[] = 'The video link must be a YouTube or Vimeo address that starts with https://.';
        }

        update_user_meta($advisorId, self::META_VIDEO, $video);

        $require = (string) ($post['require'] ?? 'email');
        update_user_meta($advisorId, self::META_REQUIRE, isset(self::REQUIRE_CHOICES[$require]) ? $require : 'email');

        $mode = (string) ($post['interest_mode'] ?? 'off');
        update_user_meta($advisorId, self::META_INTEREST_MODE, isset(self::INTEREST_MODES[$mode]) ? $mode : 'off');
        update_user_meta($advisorId, self::META_INTEREST_LABEL, self::text((string) ($post['interest_label'] ?? ''), self::INTEREST_LABEL_MAX));
        update_user_meta($advisorId, self::META_INTEREST_OPTIONS, self::interest_lines((string) ($post['interest_options'] ?? '')));

        if ($mode === 'custom' && self::parse_interest_lines(self::interest_lines((string) ($post['interest_options'] ?? ''))) === []) {
            $problems[] = 'To use your own list of interests, write at least one line in it.';
        }

        update_user_meta($advisorId, self::META_EVENT_TAG, YourPWR_Contact_Repository::tag_text((string) ($post['event_tag'] ?? '')));

        self::ensure_slug($advisorId);

        return $problems;
    }

    /** One line per accreditation, at most ACCRED_LINES lines of ACCRED_LINE_MAX characters. */
    public static function accreditation_lines(string $raw): string
    {
        $out = [];

        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = self::text($line, self::ACCRED_LINE_MAX);

            if ($line !== '') {
                $out[] = $line;
            }

            if (count($out) >= self::ACCRED_LINES) {
                break;
            }
        }

        return implode("\n", $out);
    }

    /** The lines of an interest list, trimmed and counted, as stored text. */
    public static function interest_lines(string $raw): string
    {
        $out = [];

        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = self::text($line, self::INTEREST_OPTION_MAX + 40);

            if ($line !== '') {
                $out[] = $line;
            }

            if (count($out) >= self::INTEREST_OPTIONS_MAX) {
                break;
            }
        }

        return implode("\n", $out);
    }

    /**
     * Turns the stored lines into choices. A line is "Label" or "Label | quiz-id";
     * the id (for example sleep) is kept only if it is a real mini-quiz.
     *
     * @return list<array{label: string, quiz: string}>
     */
    public static function parse_interest_lines(string $stored): array
    {
        $out = [];
        $seen = [];

        foreach (preg_split('/\R/', $stored) ?: [] as $line) {
            $quiz = '';
            $label = $line;

            if (strpos($line, '|') !== false) {
                $cut = strrpos($line, '|');
                $label = substr($line, 0, (int) $cut);
                $quiz = strtolower(trim(substr($line, (int) $cut + 1)));
            }

            $label = self::text($label, self::INTEREST_OPTION_MAX);

            if ($label === '' || isset($seen[strtolower($label)])) {
                continue;
            }

            $seen[strtolower($label)] = true;
            $out[] = ['label' => $label, 'quiz' => self::mini_quiz($quiz) ? $quiz : ''];
        }

        return $out;
    }

    /** True when the id is one of the short mini-quizzes (not the full assessment). */
    public static function mini_quiz(string $id): bool
    {
        return $id !== '' && $id !== YourPWR_Quiz_Registry::DEFAULT_ID && YourPWR_Quiz_Registry::is_valid_id($id) && YourPWR_Quiz_Registry::taster($id) !== null;
    }

    /** The mini-quizzes' own names, by id. @return array<string, string> */
    public static function mini_quiz_topics(): array
    {
        $out = [];

        foreach (YourPWR_Quiz_Registry::ids() as $id) {
            if (self::mini_quiz($id)) {
                $out[$id] = (string) (YourPWR_Quiz_Registry::definition($id)['title'] ?? $id);
            }
        }

        return $out;
    }

    /**
     * What the "What are you interested in?" list offers on this advisor's card:
     * the question, and the choices (empty when it is switched off).
     *
     * @return array{label: string, options: list<array{label: string, quiz: string}>}
     */
    public static function interest_choices(int $advisorId): array
    {
        $s = self::settings($advisorId);
        $label = $s['interestLabel'] !== '' ? $s['interestLabel'] : 'What are you interested in?';

        if ($s['interestMode'] === 'topics') {
            $options = [];

            foreach (self::mini_quiz_topics() as $id => $title) {
                $options[] = ['label' => $title, 'quiz' => $id];
            }

            return ['label' => $label, 'options' => $options];
        }

        if ($s['interestMode'] === 'custom') {
            return ['label' => $label, 'options' => self::parse_interest_lines($s['interestOptions'])];
        }

        return ['label' => $label, 'options' => []];
    }

    /** A web address (http or https) safe to put in a link, or ''. */
    public static function web_address(string $url): string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > self::URL_MAX || !preg_match('#^https?://[^\s\x00-\x1F\x7F<>"\\\\]+$#i', $url)) {
            return '';
        }

        $host = (string) wp_parse_url($url, PHP_URL_HOST);

        return $host !== '' && strpos($url, '@') === false ? $url : '';
    }

    /** A YouTube or Vimeo address, or ''. */
    public static function video_address(string $url): string
    {
        $url = self::web_address($url);

        if ($url === '') {
            return '';
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

        return in_array($host, self::VIDEO_HOSTS, true) ? $url : '';
    }

    // ------------------------------------------------------------------
    // The card address
    // ------------------------------------------------------------------

    /** The advisor's card address, made from their name the first time it is needed. */
    public static function ensure_slug(int $advisorId): string
    {
        $slug = (string) get_user_meta($advisorId, self::META_SLUG, true);

        if ($slug !== '') {
            return $slug;
        }

        $advisor = YourPWR_Wellness_Advisor::find_by_id($advisorId);
        $base = sanitize_title((string) ($advisor['name'] ?? ''));
        $base = trim(substr($base, 0, 30), '-');
        $base = strlen($base) >= self::SLUG_MIN ? $base : 'advisor';

        $slug = $base;

        for ($i = 2; self::taken($slug, $advisorId); $i++) {
            $slug = $base . '-' . $i;
        }

        update_user_meta($advisorId, self::META_SLUG, $slug);

        return $slug;
    }

    /**
     * Changes the card address. The old one keeps forwarding (the last two are
     * remembered). Returns an error in plain words, or null on success.
     */
    public static function set_slug(int $advisorId, string $wanted): ?string
    {
        $current = self::ensure_slug($advisorId);
        $slug = sanitize_title($wanted);

        if ($slug === $current) {
            return null;
        }

        if (strlen($slug) < self::SLUG_MIN || strlen($slug) > self::SLUG_MAX || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            return 'Use ' . self::SLUG_MIN . ' to ' . self::SLUG_MAX . ' letters, numbers and hyphens for the card address.';
        }

        if (self::taken($slug, $advisorId)) {
            return 'That card address is already used by someone else. Please choose another.';
        }

        $old = self::old_slugs();
        unset($old[$slug]); // taking back one of their own old addresses
        $old[$current] = $advisorId;

        // Keep only the last two old addresses for this advisor.
        $mine = array_keys(array_filter($old, static fn ($owner): bool => (int) $owner === $advisorId));

        while (count($mine) > 2) {
            unset($old[array_shift($mine)]);
        }

        update_option(self::OPTION_OLD_SLUGS, $old, false);
        update_user_meta($advisorId, self::META_SLUG, $slug);

        return null;
    }

    /** @return array<string, int> old address => advisor id */
    public static function old_slugs(): array
    {
        $old = get_option(self::OPTION_OLD_SLUGS, []);

        return is_array($old) ? array_map('intval', $old) : [];
    }

    /** Whether the address belongs to anyone other than $exceptAdvisorId (now or as a forwarding address). */
    private static function taken(string $slug, int $exceptAdvisorId): bool
    {
        $owner = self::current_owner($slug);

        if ($owner !== null && $owner !== $exceptAdvisorId) {
            return true;
        }

        $old = self::old_slugs();

        return isset($old[$slug]) && $old[$slug] !== $exceptAdvisorId;
    }

    private static function current_owner(string $slug): ?int
    {
        $ids = get_users(['meta_key' => self::META_SLUG, 'meta_value' => $slug, 'number' => 1, 'fields' => 'ID']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one user looked up by their own card address; at most one row.

        return is_array($ids) && $ids !== [] ? (int) $ids[0] : null;
    }

    /**
     * Who an address belongs to: the advisor and whether it is their current
     * address (false means it is an old one that should forward).
     *
     * @return array{id: int, current: bool}|null
     */
    public static function owner_of(string $slug): ?array
    {
        $owner = self::current_owner($slug);

        if ($owner !== null) {
            return ['id' => $owner, 'current' => true];
        }

        $old = self::old_slugs();

        return isset($old[$slug]) ? ['id' => $old[$slug], 'current' => false] : null;
    }

    /** The card's full address, with optional query arguments. @param array<string, string> $args */
    public static function url(int $advisorId, string $file = '', array $args = []): string
    {
        $url = home_url('/yourpwr/vc/' . self::ensure_slug($advisorId) . '/' . $file);

        return $args === [] ? $url : $url . '?' . http_build_query($args, '', '&');
    }

    /** The address printed in the QR code: the card, tagged as arriving by QR. */
    public static function qr_target(int $advisorId): string
    {
        return self::url($advisorId, '', ['s' => 'qr']);
    }

    // ------------------------------------------------------------------
    // What the card shows
    // ------------------------------------------------------------------

    /**
     * The details to show: only fields the advisor ticked, and only when they
     * actually have a value. This is the one place that decides, for the page
     * and for the contact file alike.
     *
     * @return array<string, mixed>|null null when the advisor does not exist
     */
    public static function card_data(int $advisorId): ?array
    {
        $advisor = YourPWR_Wellness_Advisor::find_by_id($advisorId);

        if ($advisor === null) {
            return null;
        }

        $show = array_flip(self::visible_fields($advisorId));
        $s = self::settings($advisorId);

        $photo = isset($show['photo']) ? self::own_photo_url((string) ($advisor['image'] ?? '')) : '';
        $whatsapp = isset($show['whatsapp']) ? preg_replace('/\D+/', '', (string) ($advisor['whatsapp'] ?? '')) : '';
        $social = [];

        if (isset($show['social'])) {
            foreach ((array) ($advisor['social'] ?? []) as $network => $url) {
                $url = (string) $url;

                if (preg_match('#^https?://#i', $url) && in_array($network, ['facebook', 'instagram', 'linkedin'], true)) {
                    $social[(string) $network] = $url;
                }
            }
        }

        $accreditations = isset($show['accreditations']) ? array_values(array_filter(array_map('trim', preg_split('/\R/', $s['accreditations']) ?: []), static fn (string $l): bool => $l !== '')) : [];
        $buttonUrl = isset($show['button']) ? self::web_address($s['buttonUrl']) : '';
        $video = isset($show['video']) ? self::video_address($s['videoUrl']) : '';
        $logo = null;
        $linkUrl = isset($show['website']) ? (string) ($advisor['linkUrl'] ?? '') : '';
        $quizUrl = isset($show['quiz']) ? (string) ($advisor['quizUrl'] ?? '') : '';

        return [
            'id'       => $advisorId,
            'name'     => trim((string) $advisor['name']),
            'org'      => (string) apply_filters('yourpwr_card_org', (string) get_bloginfo('name'), $advisorId),
            'role'     => isset($show['role']) ? $s['role'] : '',
            'bio'      => isset($show['bio']) ? $s['bio'] : '',
            'photo'    => $photo,
            'email'    => isset($show['email']) ? trim((string) ($advisor['email'] ?? '')) : '',
            'phone'    => isset($show['phone']) ? trim((string) ($advisor['phone'] ?? '')) : '',
            'whatsapp' => (string) $whatsapp,
            'address'  => isset($show['address']) ? $s['address'] : '',
            'quizUrl'  => preg_match('#^https?://#i', $quizUrl) ? $quizUrl : '',
            'website'  => ['url' => preg_match('#^https?://#i', $linkUrl) ? $linkUrl : '', 'label' => (string) ($advisor['linkLabel'] ?? '') !== '' ? (string) $advisor['linkLabel'] : 'Visit my website'],
            'booking'  => isset($show['booking']) ? (string) ($advisor['bookingUrl'] ?? '') : '',
            'social'   => $social,
            'accreditations' => $accreditations,
            'button'   => ['url' => $buttonUrl, 'label' => $buttonUrl !== '' ? ($s['buttonLabel'] !== '' ? $s['buttonLabel'] : 'Find out more') : ''],
            'video'    => $video,
            'logo'     => $logo,
            'require'  => $s['require'],
            'interest' => self::interest_choices($advisorId),
            'accent'   => self::site_accent(),
        ];
    }

    // ------------------------------------------------------------------
    // The logo (Pro)
    // ------------------------------------------------------------------

    /**
     * The advisor's logo as saved, or null when there is none or the file is no
     * longer in this website's uploads. (Whether the licence allows showing it is
     * decided by the caller.)
     *
     * @return array{url: string, w: int, h: int}|null
     */
    public static function logo(int $advisorId): ?array
    {
        $stored = get_user_meta($advisorId, self::META_LOGO, true);

        if (!is_array($stored) || self::own_photo_url((string) ($stored['url'] ?? '')) === '') {
            return null;
        }

        return ['url' => (string) $stored['url'], 'w' => max(0, (int) ($stored['w'] ?? 0)), 'h' => max(0, (int) ($stored['h'] ?? 0))];
    }


    /** Removes the saved logo and its file (only a file this feature saved, inside the uploads folder). */
    public static function delete_logo(int $advisorId): void
    {
        $stored = get_user_meta($advisorId, self::META_LOGO, true);

        if (is_array($stored) && !empty($stored['file']) && function_exists('wp_get_upload_dir')) {
            $uploads = wp_get_upload_dir();
            $real = realpath((string) $stored['file']);
            $base = realpath((string) ($uploads['basedir'] ?? ''));

            if ($real !== false && $base !== false && strpos($real, $base . DIRECTORY_SEPARATOR) === 0 && strpos(basename($real), 'pwr-card-logo-' . $advisorId . '-') === 0) {
                wp_delete_file($real);
            }
        }

        delete_user_meta($advisorId, self::META_LOGO);
    }

    private static function site_accent(): string
    {
        $accent = class_exists('YourPWR_Advisor_Hub') ? YourPWR_Advisor_Hub::accent() : self::DEFAULT_ACCENT;

        return preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? strtolower($accent) : self::DEFAULT_ACCENT;
    }

    /** The photo address, only if the picture is kept on this website (no outside requests). */
    public static function own_photo_url(string $url): string
    {
        if ($url === '' || !function_exists('wp_get_upload_dir')) {
            return '';
        }

        $uploads = wp_get_upload_dir();
        $base = (string) ($uploads['baseurl'] ?? '');

        return $base !== '' && strpos($url, $base . '/') === 0 ? $url : '';
    }

    /**
     * The photo as a small square JPEG for the card's icon, or '' when the
     * card shows no photo (or the server cannot draw images).
     *
     * @param array<string, mixed> $card
     */
    public static function icon_jpeg(array $card): string
    {
        return (string) ($card['photo'] ?? '') !== '' ? self::photo_jpeg((string) $card['photo']) : '';
    }

    /** A small JPEG of the photo for the contact file (at most about 50 KB), or ''. */
    public static function photo_jpeg(string $url): string
    {
        if (self::own_photo_url($url) === '' || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return '';
        }

        $uploads = wp_get_upload_dir();
        $path = (string) $uploads['basedir'] . substr($url, strlen((string) $uploads['baseurl']));
        $real = realpath($path);
        $baseReal = realpath((string) $uploads['basedir']);

        if ($real === false || $baseReal === false || strpos($real, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_file($real) || filesize($real) > 8 * 1024 * 1024) {
            return '';
        }

        $cacheKey = 'yourpwr_card_photo_' . md5($real . '|' . (string) filemtime($real));
        $cached = get_transient($cacheKey);

        if (is_string($cached) && $cached !== '') {
            $bytes = base64_decode($cached, true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the plugin's own cached image data, never code.

            return $bytes !== false ? $bytes : '';
        }

        $data = (string) file_get_contents($real);
        $src = @imagecreatefromstring($data);

        if ($src === false) {
            return '';
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $target = min(256, $side);
        $dst = imagecreatetruecolor($target, $target);
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), $target, $target, $side, $side);
        imagedestroy($src);

        $out = '';

        foreach ([82, 72, 62, 52, 42] as $quality) {
            ob_start();
            imagejpeg($dst, null, $quality);
            $out = (string) ob_get_clean();

            if (strlen($out) <= self::PHOTO_MAX_BYTES) {
                break;
            }
        }

        imagedestroy($dst);

        if (strlen($out) > self::PHOTO_MAX_BYTES) {
            return '';
        }

        set_transient($cacheKey, base64_encode($out), DAY_IN_SECONDS);

        return $out;
    }

    /** The contact file for a card. */
    public static function vcard(array $card): string
    {
        $urls = [];

        if ($card['website']['url'] !== '') {
            $urls[] = $card['website']['url'];
        }

        if ($card['booking'] !== '') {
            $urls[] = $card['booking'];
        }

        foreach ($card['social'] as $url) {
            $urls[] = $url;
        }

        return YourPWR_Card_Vcard::build([
            'name'     => $card['name'],
            'role'     => $card['role'],
            'org'      => $card['org'],
            'bio'      => $card['bio'],
            'accreditations' => $card['accreditations'],
            'email'    => $card['email'],
            'phone'    => $card['phone'],
            'whatsapp' => $card['whatsapp'],
            'address'  => $card['address'],
            'urls'     => $urls,
            'card_url' => self::url((int) $card['id']),
            'photo'    => $card['photo'] !== '' ? self::photo_jpeg($card['photo']) : '',
            'uid'      => 'urn:uuid:' . self::uuid((int) $card['id']),
        ]);
    }

    /** A stable id for this advisor's contact entry, so saving the card twice updates one entry. */
    private static function uuid(int $advisorId): string
    {
        $h = md5('pwr-card|' . home_url('/') . '|' . $advisorId);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-a' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    /** The share form's nonce: the field it travels in, the action it is made for (see YourPWR_Guest_Nonce), and the marker route() sets when it did not verify. */
    public const NONCE_FIELD = 'yourpwr_card_nonce';
    public const NONCE_ACTION = 'yourpwr_card_share';
    private const EXPIRED_KEY = '__expired';

    /**
     * What the share form posted. When its nonce does not verify (the page was open too long, or the nonce did not
     * carry over) nothing is read, and the marker tells handle_share() to show the form again.
     *
     * @return array<string, mixed>
     */
    private static function posted_share(): array
    {
        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            return [self::EXPIRED_KEY => '1'];
        }

        return YourPWR_Request::post(); // handle_share() validates every field
    }

    /**
     * Answers a /yourpwr/vc/ request. Returns false when there is nothing here (the
     * caller then shows the site's own "not found" page).
     */
    public static function route(string $slug, string $file): bool
    {
        $query = [];

        foreach (['s', 'me', 'shared', 'q'] as $key) {
            if (YourPWR_Request::has($key)) {
                $query[$key] = YourPWR_Request::get_text($key);
            }
        }

        $post = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST' ? self::posted_share() : [];

        $response = self::respond($slug, $file, (string) (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET'))), $query, is_array($post) ? $post : [], self::client_ip());

        if ($response === null) {
            return false;
        }

        status_header($response['status']);

        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }

        if (sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'HEAD') {
            YourPWR_Output::stream((string) $response['body']);
        }

        return true;
    }

    /**
     * Works out the answer to a request without sending anything, so it can be
     * checked directly.
     *
     * @param array<string, string> $query the few query arguments the card reads: s, me, shared, q
     * @param array<string, mixed> $post
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public static function respond(string $slug, string $file, string $method, array $query, array $post, string $ip = ''): ?array
    {
        if ($file !== '' && !in_array($file, self::FILES, true)) {
            return null;
        }

        $owner = self::owner_of($slug);

        if ($owner === null) {
            return null;
        }

        $advisorId = $owner['id'];

        if (!YourPWR_Wellness_Advisor::is_active_advisor($advisorId) || !self::is_enabled($advisorId)) {
            return null;
        }

        // An old address forwards to the current one, keeping the file and the QR/link tag.
        if (!$owner['current']) {
            $args = isset($query['s']) ? ['s' => $query['s']] : [];

            return ['status' => 301, 'headers' => ['Location' => self::url($advisorId, $file, $args)], 'body' => ''];
        }

        $card = self::card_data($advisorId);

        if ($card === null) {
            return null;
        }

        $method = strtoupper($method);
        $counts = $method === 'GET' && !YourPWR_Lite_Support::is_bot() && (int) get_current_user_id() !== $advisorId;
        $source = $query['s'] ?? '';

        if ($method === 'POST') {
            return $file === '' ? self::handle_share($card, $post, $ip) : ['status' => 405, 'headers' => ['Allow' => 'GET, HEAD'], 'body' => ''];
        }

        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return ['status' => 405, 'headers' => ['Allow' => 'GET, HEAD'], 'body' => ''];
        }

        switch ($file) {
            case 'contact.vcf':
                if ($counts && $source !== 'app') {
                    YourPWR_Contact_Repository::bump($advisorId, 'saves');
                }

                return [
                    'status'  => 200,
                    'headers' => [
                        'Content-Type'           => 'text/vcard; charset=utf-8',
                        'Content-Disposition'    => 'inline; filename="' . self::file_name($card['name']) . '.vcf"',
                        'Cache-Control'          => 'no-cache',
                        'X-Content-Type-Options' => 'nosniff',
                    ],
                    'body'    => self::vcard($card),
                ];

            case 'qr.svg':
                return [
                    'status'  => 200,
                    'headers' => ['Content-Type' => 'image/svg+xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff'],
                    'body'    => YourPWR_Qr_Code::svg(self::qr_target($advisorId), 8, 4, '#111111', 'QR code for ' . $card['name'] . '\'s business card', true),
                ];

            case 'qr.png':
                if (!function_exists('imagecreate')) {
                    return null;
                }

                return [
                    'status'  => 200,
                    'headers' => ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff'],
                    'body'    => YourPWR_Qr_Code::png(self::qr_target($advisorId), 12, 24, '#111111'),
                ];

            case 'icon.jpg':
                $icon = self::icon_jpeg($card);

                if ($icon === '') {
                    return null;
                }

                return [
                    'status'  => 200,
                    'headers' => ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff'],
                    'body'    => $icon,
                ];

            case 'manifest.json':
                return [
                    'status'  => 200,
                    'headers' => ['Content-Type' => 'application/manifest+json; charset=utf-8', 'Cache-Control' => 'no-cache', 'X-Content-Type-Options' => 'nosniff'],
                    'body'    => self::manifest($card, $advisorId),
                ];

            case 'sw.js':
                return [
                    'status'  => 200,
                    'headers' => ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'no-cache', 'X-Content-Type-Options' => 'nosniff'],
                    'body'    => self::service_worker($advisorId),
                ];
        }

        // The card itself.
        if ($counts && !isset($query['me']) && $source !== 'app' && !isset($query['shared'])) {
            YourPWR_Contact_Repository::bump($advisorId, $source === 'qr' ? 'views_qr' : 'views_link');
        }

        $state = [
            'shared' => isset($query['shared']),
            'me'     => isset($query['me']),
            'source' => $source === 'qr' ? 'qr' : 'link',
            'quiz'   => isset($query['q']) && self::mini_quiz((string) $query['q']) ? (string) $query['q'] : '',
        ];

        return self::page_response($card, $state, 200);
    }

    /**
     * @param array<string, mixed> $card
     * @param array<string, mixed> $state
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function page_response(array $card, array $state, int $status): array
    {
        $index = self::settings((int) $card['id'])['index'];

        return [
            'status'  => $status,
            'headers' => [
                'Content-Type'           => 'text/html; charset=utf-8',
                'Cache-Control'          => 'no-cache, must-revalidate, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy'        => 'strict-origin-when-cross-origin',
            ] + ($index ? [] : ['X-Robots-Tag' => 'noindex, nofollow']),
            'body'    => YourPWR_Card_Page::render($card, $state, $index),
        ];
    }

    private static function file_name(string $name): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

        return $clean !== '' ? $clean : 'contact';
    }

    /** @param array<string, mixed> $card */
    private static function manifest(array $card, int $advisorId): string
    {
        $first = trim(strtok((string) $card['name'], ' ') ?: (string) $card['name']);
        $scope = home_url('/yourpwr/vc/' . self::ensure_slug($advisorId) . '/');

        return (string) wp_json_encode([
            'name'             => $card['name'],
            'short_name'       => function_exists('mb_substr') ? mb_substr($first, 0, 12) : substr($first, 0, 12),
            'description'      => 'Digital business card',
            'start_url'        => self::url($advisorId, '', ['s' => 'app']),
            'scope'            => $scope,
            'display'          => 'standalone',
            'background_color' => '#ffffff',
            'theme_color'      => $card['accent'],
            'icons'            => array_merge(
                self::icon_jpeg($card) !== '' ? [['src' => self::url($advisorId, 'icon.jpg'), 'sizes' => '256x256', 'type' => 'image/jpeg', 'purpose' => 'any']] : [],
                [['src' => self::url($advisorId, 'qr.svg'), 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any']]
            ),
        ]);
    }

    /**
     * The offline helper: network first, so a visitor online always sees the
     * current card, with the last copy to fall back on. It only ever touches
     * this one card's address, and only GET requests.
     */
    private static function service_worker(int $advisorId): string
    {
        $slug = self::ensure_slug($advisorId);
        $scope = (string) wp_parse_url(home_url('/yourpwr/vc/' . $slug . '/'), PHP_URL_PATH);
        $pre = [
            self::url($advisorId, '', ['s' => 'app']),
            self::url($advisorId, 'contact.vcf', ['s' => 'app']),
            self::url($advisorId, 'qr.svg'),
        ];
        $keys = [self::url($advisorId), self::url($advisorId, 'contact.vcf'), self::url($advisorId, 'qr.svg')];

        return "'use strict';\n"
            . 'var CACHE=' . wp_json_encode('pwr-card-' . $slug . '-v1') . ',SCOPE=' . wp_json_encode($scope) . ',PRE=' . wp_json_encode($pre) . ',KEYS=' . wp_json_encode($keys) . ";\n"
            . "self.addEventListener('install',function(e){e.waitUntil(caches.open(CACHE).then(function(c){return Promise.all(PRE.map(function(u,i){return fetch(u).then(function(r){if(r.ok){return c.put(KEYS[i],r);}}).catch(function(){});}));}).then(function(){return self.skipWaiting();}));});\n"
            . "self.addEventListener('activate',function(e){e.waitUntil(caches.keys().then(function(ks){return Promise.all(ks.filter(function(k){return k.indexOf('pwr-card-')===0&&k!==CACHE;}).map(function(k){return caches.delete(k);}));}).then(function(){return self.clients.claim();}));});\n"
            . "self.addEventListener('fetch',function(e){var r=e.request;if(r.method!=='GET'){return;}var u=new URL(r.url);if(u.origin!==location.origin||u.pathname.indexOf(SCOPE)!==0){return;}var key=u.origin+u.pathname;e.respondWith(fetch(r).then(function(res){if(res.ok&&!u.searchParams.has('shared')){var copy=res.clone();caches.open(CACHE).then(function(c){c.put(key,copy);});}return res;}).catch(function(){return caches.match(key).then(function(m){return m||Response.error();});}));});\n";
    }

    // ------------------------------------------------------------------
    // Sharing details back
    // ------------------------------------------------------------------

    /** The two sentences beside the tick boxes, and the record of exactly what was shown. @return array<string, string> */
    public static function consent_wording(string $advisorName): array
    {
        $name = trim($advisorName) !== '' ? trim($advisorName) : 'this advisor';
        $controller = YourPWR_Consent::controller_name();
        $privacy = YourPWR_Consent::privacy_url();
        $terms = YourPWR_Consent::terms_url();

        $share = 'I agree to share the details I have typed here with ' . $name . ', so that they can get in touch with me. I have read the Privacy Policy.';
        $email = 'I would also like ' . $name . ' to email me with news and offers. I can say stop at any time.';
        $notice = $controller . ' keeps these details on ' . $name . '\'s behalf.';

        return [
            'share'           => $share,
            'email'           => $email,
            'notice'          => $notice,
            'controller_name' => $controller,
            'privacy_url'     => $privacy,
            'terms_url'       => $terms,
            'hash'            => hash('sha256', $controller . "\n" . $privacy . "\n" . $terms . "\n" . $share . "\n" . $email . "\n" . $notice),
        ];
    }

    /** Whether the share form can be shown: the business name and privacy address must be set first. */
    public static function share_available(): bool
    {
        return YourPWR_Consent::setup_missing() === [];
    }

    /** A signed token for the form: when the page was made, signed so it cannot be invented. */
    public static function make_token(int $advisorId, ?int $now = null): string
    {
        $t = $now ?? time();

        return $t . '.' . hash_hmac('sha256', 'yourpwr_card|' . $advisorId . '|' . $t, wp_salt('auth'));
    }

    /** @return string ok, bad, early or expired */
    public static function check_token(string $token, int $advisorId, ?int $now = null): string
    {
        $now = $now ?? time();

        if (!preg_match('/^(\d{9,11})\.([a-f0-9]{64})$/', $token, $m)) {
            return 'bad';
        }

        if (!hash_equals(hash_hmac('sha256', 'yourpwr_card|' . $advisorId . '|' . $m[1], wp_salt('auth')), $m[2])) {
            return 'bad';
        }

        $age = $now - (int) $m[1];

        if ($age < self::TOKEN_MIN_AGE) {
            return 'early';
        }

        return $age > self::TOKEN_MAX_AGE ? 'expired' : 'ok';
    }

    /**
     * @param array<string, mixed> $card
     * @param array<string, mixed> $post
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function handle_share(array $card, array $post, string $ip): array
    {
        $advisorId = (int) $card['id'];

        if (isset($post[self::EXPIRED_KEY])) {
            return self::page_response($card, [
                'shared' => false,
                'me'     => false,
                'source' => 'link',
                'error'  => 'This page had been open for a while, so nothing was sent. Please fill it in again and press the button.',
                'values' => [],
            ], 200);
        }

        $result = self::submit($advisorId, $post, $ip);

        // A robot, a repeat within a minute, or a repeat of someone already saved: look the same as success.
        if (in_array($result['status'], ['ok', 'spam', 'repeat'], true)) {
            $args = ['shared' => '1'] + ($result['quiz'] !== '' ? ['q' => $result['quiz']] : []);

            return ['status' => 303, 'headers' => ['Location' => self::url($advisorId, '', $args) . '#shared', 'Cache-Control' => 'no-store'], 'body' => ''];
        }

        $state = [
            'shared' => false,
            'me'     => false,
            'source' => ($post['yourpwr_c_src'] ?? '') === 'qr' ? 'qr' : 'link',
            'error'  => $result['message'],
            'values' => self::posted_values($post),
        ];

        return self::page_response($card, $state, 200);
    }

    /**
     * What a visitor typed, kept so a mistake does not lose it. @param array<string, mixed> $post
     * @return array<string, string>
     */
    private static function posted_values(array $post): array
    {
        $out = [];

        foreach (['name', 'email', 'phone', 'company', 'job_title', 'message', 'interest'] as $key) {
            $out[$key] = (string) ($post['yourpwr_c_' . $key] ?? '');
        }

        $out['consent_share'] = !empty($post['yourpwr_c_consent_share']) ? '1' : '';
        $out['consent_email'] = !empty($post['yourpwr_c_consent_email']) ? '1' : '';

        return $out;
    }

    /**
     * Checks and stores one "share my details" form.
     *
     * Statuses: ok (saved), repeat (already saved a moment ago), spam (a robot:
     * told nothing), and the problems the person can fix: token, rate, cap,
     * consent, name, email, error. 'message' is what to show them.
     *
     * @param array<string, mixed> $post
     * @return array{status: string, message: string, contactId: ?int, quiz: string}
     */
    public static function submit(int $advisorId, array $post, string $ip, ?int $now = null): array
    {
        $now = $now ?? time();
        $fail = static fn (string $status, string $message): array => ['status' => $status, 'message' => $message, 'contactId' => null, 'quiz' => ''];

        $advisor = YourPWR_Wellness_Advisor::find_by_id($advisorId);

        if ($advisor === null || !self::is_enabled($advisorId) || !self::share_available()) {
            return $fail('error', 'Sorry, details cannot be shared on this card right now.');
        }

        // A hidden field people never see: only a robot fills it in.
        if (trim((string) ($post['yourpwr_c_url'] ?? '')) !== '') {
            return $fail('spam', '');
        }

        $token = self::check_token((string) ($post['yourpwr_c_token'] ?? ''), $advisorId, $now);

        if ($token === 'bad') {
            return $fail('spam', '');
        }

        if ($token === 'early') {
            return $fail('token', 'That was very quick. Please check your details and press the button again.');
        }

        if ($token === 'expired') {
            return $fail('token', 'This page was open for a long time. Please reload it and try again.');
        }

        if (!self::allow_ip($ip, $now)) {
            return $fail('rate', 'Too many attempts from this connection. Please try again in an hour, or contact the advisor another way.');
        }

        $name = self::text((string) ($post['yourpwr_c_name'] ?? ''), 100);
        $rawEmail = trim((string) ($post['yourpwr_c_email'] ?? ''));
        $email = strtolower(trim(sanitize_email($rawEmail)));
        $phone = preg_replace('/[^0-9+()\-. ]/', '', (string) ($post['yourpwr_c_phone'] ?? '')) ?? '';
        $phone = trim($phone);
        $hasPhone = YourPWR_Card_Vcard::phone($phone) !== '';
        $require = self::settings($advisorId)['require'];

        if ($name === '') {
            return $fail('name', 'Please enter your name.');
        }

        // An email that was typed must be a real one, whatever the card asks for.
        if ($rawEmail !== '' && ($email === '' || !is_email($email) || strlen($email) > 190)) {
            return $fail('email', 'Please enter a valid email address.');
        }

        if ($phone !== '' && !$hasPhone) {
            return $fail('phone', 'Please enter a phone number with at least five digits, or leave it empty.');
        }

        if ($require === 'email' && $email === '') {
            return $fail('email', 'Please enter a valid email address.');
        }

        if ($require === 'phone' && !$hasPhone) {
            return $fail('phone', 'Please enter a phone number.');
        }

        if ($require === 'either' && $email === '' && !$hasPhone) {
            return $fail('contact', 'Please give an email address or a phone number.');
        }

        if (empty($post['yourpwr_c_consent_share'])) {
            return $fail('consent', 'Please tick the box to agree to share your details, or leave this form blank.');
        }

        $interest = '';
        $quiz = '';
        $asked = trim((string) ($post['yourpwr_c_interest'] ?? ''));

        if ($asked !== '') {
            foreach (self::interest_choices($advisorId)['options'] as $option) {
                if ($option['label'] === $asked) {
                    $interest = $option['label'];
                    $quiz = $option['quiz'];
                    break;
                }
            }
        }

        $cap = (int) apply_filters('yourpwr_card_daily_cap', self::DEFAULT_DAILY_CAP, $advisorId);

        if ($cap > 0 && YourPWR_Contact_Repository::recent_count($advisorId, 86400) >= $cap) {
            return $fail('cap', 'This card cannot take any more details today. Please contact ' . self::first_name((string) $advisor['name']) . ' another way.');
        }

        $guardKey = 'yourpwr_cardre_' . md5($advisorId . '|' . ($email !== '' ? $email : $phone));

        if (get_transient($guardKey)) {
            return $fail('repeat', '');
        }

        set_transient($guardKey, 1, self::RESEND_GUARD);

        $wording = self::consent_wording((string) $advisor['name']);

        YourPWR_Consent_Repository::register_version([
            'wording_hash'    => $wording['hash'],
            'wording_text'    => $wording['share'] . "\n" . $wording['email'] . "\n" . $wording['notice'],
            'controller_name' => $wording['controller_name'],
            'privacy_url'     => $wording['privacy_url'],
            'terms_url'       => $wording['terms_url'],
        ]);

        $eventTag = YourPWR_Contact_Repository::tag_text((string) get_user_meta($advisorId, self::META_EVENT_TAG, true));
        $fields = [
            'name'                 => $name,
            'email'                => $email,
            'phone'                => $phone,
            'company'              => self::text((string) ($post['yourpwr_c_company'] ?? ''), 100),
            'job_title'            => self::text((string) ($post['yourpwr_c_job_title'] ?? ''), 100),
            'message'              => self::text((string) ($post['yourpwr_c_message'] ?? ''), 500, true),
            'source'               => 'card',
            'source_ref'           => ($post['yourpwr_c_src'] ?? '') === 'qr' ? 'qr' : 'link',
            'interest'             => $interest,
            'tags'                 => $eventTag,
            'consent_share'        => true,
            'consent_email'        => $email !== '' && !empty($post['yourpwr_c_consent_email']),
            'consent_wording_hash' => $wording['hash'],
            'consent_at'           => gmdate('Y-m-d H:i:s', $now),
        ];

        $existing = $email !== '' ? YourPWR_Contact_Repository::find_by_email($advisorId, $email) : YourPWR_Contact_Repository::find_by_phone($advisorId, $phone);

        if ($existing !== null) {
            // The same person again: bring their record up to date, but no second alert.
            YourPWR_Contact_Repository::update((int) $existing['id'], $advisorId, [
                'person_name'          => $fields['name'],
                'person_phone'         => $fields['phone'] !== '' ? $fields['phone'] : (string) $existing['person_phone'],
                'message'              => $fields['message'] !== '' ? $fields['message'] : (string) $existing['message'],
                'interest'             => $interest !== '' ? $interest : (string) ($existing['interest'] ?? ''),
                'consent_share'        => 1,
                'consent_email'        => $fields['consent_email'] ? 1 : (int) $existing['consent_email'],
                'consent_wording_hash' => $wording['hash'],
                'consent_at'           => $fields['consent_at'],
            ]);

            if ($eventTag !== '') {
                YourPWR_Contact_Repository::add_tags((int) $existing['id'], $advisorId, $eventTag);
            }

            return ['status' => 'ok', 'message' => '', 'contactId' => (int) $existing['id'], 'quiz' => $quiz];
        }

        $id = YourPWR_Contact_Repository::create($fields + ['advisor_id' => $advisorId]);

        if ($id === null) {
            return $fail('error', 'Sorry, your details could not be saved. Please try again.');
        }

        YourPWR_Contact_Repository::bump($advisorId, 'shares');

        $contact = YourPWR_Contact_Repository::find($id, $advisorId);

        if ($contact !== null) {
            self::alert_advisor($advisor, $contact);
        }

        return ['status' => 'ok', 'message' => '', 'contactId' => $id, 'quiz' => $quiz];
    }

    /** True while this visitor address has made fewer than RATE_LIMIT attempts this hour. The address is stored only as a salted hash. */
    private static function allow_ip(string $ip, int $now): bool
    {
        $ip = $ip !== '' ? $ip : 'unknown';
        $key = 'yourpwr_cardrl_' . substr(hash_hmac('sha256', $ip, wp_salt('auth')), 0, 32);
        $count = (int) get_transient($key);

        if ($count >= self::RATE_LIMIT) {
            return false;
        }

        set_transient($key, $count + 1, self::RATE_WINDOW);

        return true;
    }

    /** The visitor's address. Proxy headers are ignored unless a site adds a filter, because they can be faked. */
    public static function client_ip(): string
    {
        $ip = (string) apply_filters('yourpwr_card_client_ip', (string) (sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''))));

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    // ------------------------------------------------------------------
    // Telling the advisor
    // ------------------------------------------------------------------

    /**
     * One email per new contact. If more than GROUP_AFTER arrive within
     * GROUP_WINDOW seconds, one grouped email says so (once per window) and the
     * rest stay quiet. The advisor can switch the emails off.
     *
     * @param array<string, mixed> $advisor
     * @param array<string, mixed> $contact
     */
    private static function alert_advisor(array $advisor, array $contact): void
    {
        $advisorId = (int) $advisor['id'];
        $to = trim((string) ($advisor['email'] ?? ''));

        if ($to === '' || self::settings($advisorId)['alertsOff']) {
            return;
        }

        $recent = YourPWR_Contact_Repository::recent_count($advisorId, self::GROUP_WINDOW);
        $first = esc_html(self::first_name((string) $advisor['name']));
        $hub = esc_url(YourPWR_Advisor_Hub::url('contacts'));
        $button = '<p style="margin:16px 0;"><a href="' . $hub . '" style="display:inline-block;background:#0b6b57;color:#fff;text-decoration:none;font-weight:700;padding:10px 16px;border-radius:8px;">Open your contacts</a></p>';

        if ($recent > self::GROUP_AFTER) {
            $flag = 'yourpwr_cardgrp_' . $advisorId;

            if (get_transient($flag)) {
                return;
            }

            set_transient($flag, 1, self::GROUP_WINDOW);

            $subject = 'Several people have shared their details on your card';
            $body = '<p>Hi ' . $first . ',</p><p>' . (int) $recent . ' people have shared their details through your business card in the last few minutes. They are all in your contacts.</p>' . $button;
        } else {
            $name = esc_html((string) $contact['person_name']);
            $subject = self::subject_text((string) $contact['person_name']) . ' shared their details with you';
            $rows = [
                'Email' => (string) $contact['person_email'],
                'Phone' => (string) $contact['person_phone'],
                'Company' => (string) $contact['company'],
                'Job title' => (string) $contact['job_title'],
                'Interested in' => (string) ($contact['interest'] ?? ''),
                'Message' => (string) $contact['message'],
                'Happy to get emails' => !empty($contact['consent_email']) ? 'Yes' : 'No',
            ];
            $list = '';

            foreach ($rows as $label => $value) {
                if (trim($value) !== '') {
                    $list .= '<tr><td style="padding:2px 12px 2px 0;color:#52606d;">' . esc_html($label) . '</td><td style="padding:2px 0;">' . nl2br(esc_html($value)) . '</td></tr>';
                }
            }

            $body = '<p>Hi ' . $first . ',</p><p><strong>' . $name . '</strong> has shared their details with you through your business card.</p>'
                . '<table role="presentation" style="border-collapse:collapse;font-size:15px;">' . $list . '</table>' . $button;
        }

        $body .= '<p style="color:#7b8794;font-size:12px;">You are getting this because card alerts are switched on. You can turn them off on My card in your Advisor Hub.</p>';

        add_filter('wp_mail_content_type', [self::class, 'html_content_type']);
        $sent = wp_mail($to, $subject, $body);
        remove_filter('wp_mail_content_type', [self::class, 'html_content_type']);

        YourPWR_Logger::log('card.alert', ['advisor' => $advisorId, 'result' => (bool) $sent]);
    }

    public static function html_content_type(): string
    {
        return 'text/html';
    }

    // ------------------------------------------------------------------
    // Housekeeping
    // ------------------------------------------------------------------

    /**
     * When an advisor's account is deleted: their card contacts go to another
     * ADVISOR if one was chosen to take over, and are otherwise deleted. They are
     * other people's details, so they are not left behind with no owner.
     */
    public static function on_delete_user($userId, $reassign = null): void
    {
        $userId = (int) $userId;
        $to = $reassign !== null && (int) $reassign > 0 && YourPWR_Wellness_Advisor::is_active_advisor((int) $reassign) ? (int) $reassign : null;

        YourPWR_Contact_Repository::release_advisor($userId, $to);
        self::delete_logo($userId);

        $old = self::old_slugs();
        $kept = array_filter($old, static fn ($owner): bool => (int) $owner !== $userId);

        if (count($kept) !== count($old)) {
            update_option(self::OPTION_OLD_SLUGS, $kept, false);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    public static function first_name(string $name): string
    {
        $first = trim(strtok(trim($name), ' ') ?: $name);

        return $first !== '' ? $first : 'the advisor';
    }

    /** A value for a subject line: no line breaks, kept short. */
    private static function subject_text(string $value): string
    {
        $value = trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));

        return function_exists('mb_substr') ? mb_substr($value, 0, 60) : substr($value, 0, 60);
    }

    /** Plain text from a form: tags removed, control characters removed, cut to length. */
    private static function text(string $value, int $max, bool $multiline = false): string
    {
        $value = $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value));

        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
}
