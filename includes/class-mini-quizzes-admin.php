<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * YourPWR > Mini-quizzes (wp-admin): the one place that names the short
 * quizzes (Sleep, Digestive, Energy, Stress & Calm, Joints & Muscles,
 * Everyday Eating), explains how they work, and gives a copy-ready link for
 * each one.
 *
 * A mini-quiz is opened by adding ?quiz=<id> to an advisor's own link (see
 * YourPWR_Quiz_Controller::start_requested_quiz), so the advisor stays
 * attached to whoever takes it. The same list is shown to advisors on the
 * Share tab of the Advisor Hub (YourPWR_Advisor_Hub), via catalogue() and
 * link_for().
 */
final class YourPWR_Mini_Quizzes_Admin
{
    public const SLUG = 'yourpwr-mini-quizzes';

    /** Plain-English line for each quiz, in the order they are shown. */
    private const BLURBS = [
        'sleep'     => 'How easily someone falls asleep, stays asleep and wakes up feeling rested.',
        'digestive' => 'Everyday gut comfort: bloating, regularity and how food sits.',
        'energy'    => 'Daytime energy, afternoon slumps and how people feel by the evening.',
        'stress'    => 'Stress, mood and how easily someone switches off and feels calm.',
        'joints'    => 'Aches, stiffness and how comfortably someone moves day to day.',
        'eating'    => 'Everyday eating habits: how regular, varied and balanced meals are.',
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu'], 12);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'Mini-quizzes',
            'Mini-quizzes',
            'edit_users',
            self::SLUG,
            [self::class, 'render']
        );
    }

    /**
     * The mini-quizzes this site has, in a friendly order.
     *
     * @return list<array{id: string, title: string, blurb: string, questions: int}>
     */
    public static function catalogue(): array
    {
        $topics = YourPWR_Business_Card::mini_quiz_topics();
        $order = array_merge(array_keys(self::BLURBS), array_diff(array_keys($topics), array_keys(self::BLURBS)));
        $out = [];

        foreach ($order as $id) {
            if (!isset($topics[$id])) {
                continue;
            }

            $definition = YourPWR_Quiz_Registry::definition($id);
            $out[] = [
                'id'        => $id,
                'title'     => $topics[$id],
                'blurb'     => self::BLURBS[$id] ?? 'A short check on one area of wellbeing.',
                'questions' => is_array($definition['questions'] ?? null) ? count($definition['questions']) : 0,
            ];
        }

        return $out;
    }

    /** The link that opens one mini-quiz with this advisor attached (or the plain quiz link when there is no advisor). */
    public static function link_for(string $quizId, string $advisorCode): string
    {
        if ($advisorCode === '') {
            return home_url('/yourpwr/quiz/' . rawurlencode($quizId) . '/');
        }

        // The quiz id is part of the address, not a query tag: some phones strip those.
        return YourPWR_Portal_Controller::prospect_url($advisorCode) . rawurlencode($quizId) . '/';
    }

    public static function render(): void
    {
        if (!current_user_can('edit_users')) {
            wp_die('You do not have permission to view this page.');
        }

        $kit = YourPWR_Admin_Kit::class;
        $quizzes = self::catalogue();
        $advisorIds = YourPWR_Wellness_Advisor::advisor_ids();
        $picked = YourPWR_Request::get_int('advisor');
        $advisorId = in_array($picked, $advisorIds, true) ? $picked : (int) ($advisorIds[0] ?? 0);
        $code = $advisorId > 0 ? YourPWR_Wellness_Advisor::code_for_user($advisorId) : '';
        $advisor = $advisorId > 0 ? get_userdata($advisorId) : false;
        $advisorName = $advisor instanceof WP_User ? ($advisor->display_name !== '' ? $advisor->display_name : $advisor->user_login) : '';

        $kit::open_page(
            'Mini-quizzes',
            'Short quizzes, about three minutes each, that bring new people to you and lead them on to the full assessment.',
            'sparkle',
            [['label' => 'Home', 'url' => $kit::home_url()], ['label' => 'Guide sign-ups', 'url' => admin_url('admin.php?page=' . YourPWR_Taster_Guide_Admin::SLUG)]],
            [$kit::chip(count($quizzes) . ' quizzes', 'soft')]
        );

        // ---- how they work
        $kit::card_open('How they work', 'info', 'A light first step for someone who is not ready for the 15-minute assessment.');
        echo '<ol class="ypwr-how">';
        echo '<li><strong>Copy a link below and share it.</strong> Put it in a message, a social post, an email signature or on a button on your website. The link carries the advisor, so anyone who goes on to ask for a guide or take the full assessment is theirs.</li>';
        echo '<li><strong>The person answers a few questions.</strong> About twelve to sixteen, on one area such as sleep. Their answers are not saved, and no report is made.</li>';
        echo '<li><strong>They see a result straight away.</strong> A short snapshot, a few food ideas, and a kind pointer to their GP where an answer suggests it. They can ask for a short guide by email, only after ticking their consent.</li>';
        echo '<li><strong>They can carry on.</strong> A button takes them into the full assessment with the answers they have already given filled in.</li>';
        echo '</ol>';
        echo '<p class="description">Everyone who asks for a guide shows up under <a href="' . esc_url(admin_url('admin.php?page=' . YourPWR_Taster_Guide_Admin::SLUG)) . '">Guide sign-ups</a>, and in the advisor\'s Hub.</p>';
        $kit::card_close();

        // ---- which advisor's links
        if (count($advisorIds) > 1) {
            echo '<form method="get" class="ypwr-inline-form"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '">';
            echo '<label for="ypwr-mq-advisor"><strong>Show the links for</strong></label> ';
            echo '<select id="ypwr-mq-advisor" name="advisor" onchange="this.form.submit()">';

            foreach ($advisorIds as $id) {
                $user = get_userdata($id);

                if ($user instanceof WP_User) {
                    echo '<option value="' . (int) $id . '"' . selected($id, $advisorId, false) . '>' . esc_html($user->display_name !== '' ? $user->display_name : $user->user_login) . '</option>';
                }
            }

            echo '</select> <noscript><button class="ypwr-btn is-ghost" type="submit">Show</button></noscript></form>';
        } elseif ($advisorName !== '') {
            echo '<p class="ypwr-mq-for">Links for <strong>' . esc_html($advisorName) . '</strong>. To use another advisor\'s links, they can copy theirs from their Advisor Hub (Share tab).</p>';
        }

        if ($code === '') {
            $kit::banner('<p>There is no advisor yet, so these links are not tied to anyone. <a href="' . esc_url(YourPWR_Advisor_Admin::page_url()) . ('">Add ' . YourPWR_Advisor_Title::a() . '</a> first so the links carry their name.</p>'), true);
        }

        // ---- the quizzes
        if ($quizzes === []) {
            $kit::banner('<p>No mini-quizzes were found on this site.</p>', true);
        } else {
            echo '<div class="ypwr-advisors">';

            foreach ($quizzes as $quiz) {
                $url = self::link_for($quiz['id'], $code);
                echo '<article class="ypwr-acard">';
                echo '<div class="ypwr-acard-top"><span class="ypwr-avatar">' . esc_html(mb_strtoupper(mb_substr($quiz['title'], 0, 1))) . '</span>';
                echo '<div class="ypwr-acard-id"><h3>' . esc_html($quiz['title']) . '</h3><p class="ypwr-acard-sub">' . esc_html($quiz['blurb']) . '</p>';
                YourPWR_Output::html($kit::chip($quiz['questions'] . ' questions', 'soft') . ' ' . $kit::chip('about 3 minutes', 'soft') . '</div></div>');
                YourPWR_Output::html($kit::copy_box('ypwr-mq-' . $quiz['id'], $url, $quiz['title'] . ' link'));
                YourPWR_Output::html('<div class="ypwr-acard-actions">' . $kit::button('Try it', $url, true, '_blank') . '</div>');
                echo '</article>';
            }

            echo '</div>';
        }

        $kit::card_open('Good to know', 'shield');
        echo '<p>These are short checks, not a diagnosis. The wording of the results is still marked as a draft awaiting review by a registered professional, so read each quiz through yourself before you promote it.</p>';
        echo '<p class="description">A link with no advisor attached (<code>' . esc_html(home_url('/yourpwr/quiz/sleep/')) . '</code>) also works, for a page on your site that is not tied to one person.</p>';
        $kit::card_close();

        $kit::close_page();
    }
}
