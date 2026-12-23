<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The guided set-up (Simon, 19 Nov 2026): the first steps of the Home
 * checklist take the owner to the right screen and, once there, a card at the
 * top says in plain words what to do on that screen, how long it takes, and
 * what to do if they are stuck. When the step is done it says so and offers
 * the next one.
 *
 * Why it exists: the first few days of a trial are when people give up. The
 * steps that need real decisions (business details, the first advisor, the
 * advisor's own details) are the ones that were being put off.
 *
 * Nothing here saves anything and nothing is shown unless the address carries
 * ypwr_guide=<step>, which only the Home checklist's buttons add, so ordinary
 * visits to these screens look exactly as before.
 */
final class YourPWR_Setup_Guide
{
    public const ARG = 'ypwr_guide';

    /** The guided steps in order. */
    public const STEPS = ['business', 'advisor', 'details'];

    /** Adds the guide marker to an admin address. */
    public static function url(string $url, string $step): string
    {
        return in_array($step, self::STEPS, true) ? add_query_arg(self::ARG, $step, $url) : $url;
    }

    /**
     * The screen (admin page slug) each step is done on.
     */
    public static function page_for(string $step): string
    {
        switch ($step) {
            case 'business':
                return YourPWR_Privacy_Settings::PAGE_SLUG;
            case 'advisor':
                return YourPWR_Advisor_Admin::SLUG;
            default:
                return YourPWR_Advisor_Admin::EDIT_SLUG;
        }
    }

    /**
     * The words for each step. Fixed text: $how items and $note may hold
     * simple links, so they are written as markup and checked by wp_kses.
     *
     * @return array{title: string, minutes: int, reassure: string, how: list<string>, note: string}
     */
    public static function copy(string $step): array
    {
        $title = YourPWR_Advisor_Title::get();
        $policyTab = admin_url('admin.php?page=' . YourPWR_Privacy_Settings::PAGE_SLUG . '&tab=policy');

        if ($step === 'business') {
            return [
                'title' => 'Add your business details',
                'minutes' => 3,
                'reassure' => 'Nothing is public yet. Until these three boxes are filled in, the assessment stays switched off for visitors, so you can take your time and nobody will see anything half-finished.',
                'how' => [
                    'In the box called <strong>Privacy and consent wording</strong>, below, type your business name. Use the name as it appears in your privacy policy. If you work for yourself, that is usually your own name or the name you trade under.',
                    'Paste in the web address of your <strong>privacy policy</strong> page. No privacy policy yet? Open the <a href="' . esc_url($policyTab) . '">Policy text</a> tab: it writes wording that matches your settings, ready to paste into a new page on your site (in WordPress, Pages, then Add New Page). Publish the page, then copy its address and paste it here.',
                    'Do the same for your <strong>terms and conditions</strong>: any published page on your site that sets out your terms will do. A short first version is fine, and you can improve it later.',
                    'Press <strong>Save privacy settings</strong> at the bottom of the page.',
                ],
                'note' => 'These are your own legal pages. The wording we write is a starting point, not legal advice, so have your pages read by someone qualified before you invite real clients. You can do that during your trial.',
            ];
        }

        if ($step === 'advisor') {
            return [
                'title' => 'Add your first ' . $title,
                'minutes' => 2,
                'reassure' => 'There is no limit on how many you add, and you can change or remove them at any time.',
                'how' => [
                    '<strong>Working on your own?</strong> Press <strong>Make me ' . esc_html(YourPWR_Advisor_Title::a()) . '</strong> in the box below. It uses the WordPress login you are using now, and you keep full access to everything else on your site.',
                    '<strong>Adding someone else?</strong> Use the <strong>Add an advisor</strong> form further down: their first name and email, then <strong>Add advisor</strong>. They are emailed a link to choose their own password.',
                    'Each one gets their own assessment link and QR code, and their own list of prospects.',
                ],
                'note' => 'The form for a new person needs an email address that has no account on your site yet. For yourself, use the Make me button instead.',
            ];
        }

        return [
            'title' => 'Add the details clients will see',
            'minutes' => 3,
            'reassure' => 'These appear on every report so people know who to contact. Fill in what you are happy to share and leave the rest.',
            'how' => [
                'Check the <strong>full name</strong> and <strong>first name</strong>. The first name is used in friendly lines such as &ldquo;Hi Jane&rdquo;.',
                'Add a <strong>phone number</strong> or a <strong>WhatsApp number</strong>, or a <strong>booking link</strong> from your diary page. Each way of reaching you only appears on a report when it is filled in and ticked.',
                'Add a <strong>photo</strong> if you like (a square face photo looks best). It is optional, but people respond to a face.',
                'Press <strong>Save changes</strong> at the bottom of the page.',
            ],
            'note' => 'You can come back and change any of this whenever you like.',
        ];
    }

    /** Whether a step is done, from what the site already holds. */
    public static function is_done(string $step): bool
    {
        $state = YourPWR_Wellness_Advisor::setup_state();

        return !empty($state[$step]);
    }

    /** The step after $step that is not done yet, or null. */
    public static function next_after(string $step): ?string
    {
        $i = array_search($step, self::STEPS, true);

        if ($i === false) {
            return null;
        }

        for ($j = $i + 1; $j < count(self::STEPS); $j++) {
            if (!self::is_done(self::STEPS[$j])) {
                return self::STEPS[$j];
            }
        }

        return null;
    }

    /** Where a step is done. */
    public static function step_url(string $step): string
    {
        $state = YourPWR_Wellness_Advisor::setup_state();

        if ($step === 'details') {
            $id = (int) ($state['advisor_id'] ?? 0);

            return $id > 0
                ? self::url(YourPWR_Advisor_Admin::edit_url($id), 'details')
                : self::url(YourPWR_Advisor_Admin::page_url(), 'advisor');
        }

        return self::url(admin_url('admin.php?page=' . self::page_for($step)), $step);
    }

    /**
     * Draws the card for the step in the address, when this screen is where
     * that step is done. Called from the top of every YourPWR admin screen.
     */
    public static function render(): void
    {
        $step = sanitize_key(YourPWR_Request::get_text(self::ARG));

        if (!in_array($step, self::STEPS, true)
            || YourPWR_Request::get_text('page') !== self::page_for($step)
            || YourPWR_Request::get_text('tab') === 'policy'
            || !current_user_can('edit_users')) {
            return;
        }

        YourPWR_Output::html(self::card($step));
    }

    /** The card's markup. Separate from render() so it can be checked on its own. */
    public static function card(string $step): string
    {
        $kit = YourPWR_Admin_Kit::class;
        $copy = self::copy($step);
        $number = (int) array_search($step, self::STEPS, true) + 1;
        $total = count(self::STEPS);
        $done = self::is_done($step);
        $next = self::next_after($step);
        $homeUrl = $kit::home_url();

        $allowed = ['a' => ['href' => []], 'strong' => []];
        $items = '';

        foreach ($copy['how'] as $line) {
            $items .= '<li>' . wp_kses($line, $allowed) . '</li>';
        }

        $out = '<div class="ypwr-card is-soft ypwr-guide">';
        $out .= '<p class="ypwr-guide-meta">' . $kit::chip('Set-up step ' . $number . ' of ' . $total, 'attn') . ' '
            . $kit::chip('About ' . $copy['minutes'] . ' minutes', 'soft')
            . ($done ? ' ' . $kit::chip('Done', 'ok') : '') . '</p>';
        $out .= '<h2>' . esc_html($copy['title']) . '</h2>';

        if ($done) {
            $out .= '<p><strong>That step is done.</strong> '
                . ($next !== null ? 'Next up: ' . esc_html(self::copy($next)['title']) . '.' : 'Your set-up steps are all done. Take the assessment yourself to see what your clients will see.') . '</p>';
        } else {
            $out .= '<p class="ypwr-guide-reassure">' . esc_html($copy['reassure']) . '</p>';
            $out .= '<ol class="ypwr-how">' . $items . '</ol>';
            $out .= '<p class="description">' . wp_kses($copy['note'], $allowed) . '</p>';
        }

        $out .= '<div class="ypwr-step-actions">';

        if ($next !== null) {
            $out .= $kit::button($done ? 'Next: ' . self::copy($next)['title'] : 'Skip this for now', self::step_url($next), !$done ? true : false);
        } elseif ($done) {
            $out .= $kit::button('Back to the checklist', $homeUrl);
        }

        if ($next !== null || !$done) {
            $out .= $kit::button('Back to the checklist', $homeUrl, true);
        }

        $out .= '</div></div>';

        return $out;
    }

}
