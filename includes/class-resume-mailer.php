<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The email that carries a "carry on later" link for a saved quiz.
 *
 * It goes only to the address the person gave on the About You page, only
 * when they press "Email me a link", and says plainly what it is, that it
 * holds their answers, and that it should not be forwarded. It is a
 * one-off message they asked for, not marketing, so it has no unsubscribe
 * footer; it names who sent it.
 */
final class YourPWR_Resume_Mailer
{
    /**
     * @param string $to          the address from About You
     * @param string $link        the full resume link (holds the secret token)
     * @param string $expiresAt   when the saved answers expire, UTC "Y-m-d H:i:s"
     * @param string $firstName   used in the greeting; may be empty
     */
    public static function send(string $to, string $link, string $expiresAt, string $firstName = ''): bool
    {
        if (!is_email($to)) {
            return false;
        }

        $subject = 'Your saved wellness assessment';

        add_filter('wp_mail_content_type', [self::class, 'html_content_type']);

        try {
            $sent = wp_mail($to, $subject, self::body_html($link, $expiresAt, $firstName));
        } finally {
            remove_filter('wp_mail_content_type', [self::class, 'html_content_type']);
        }

        YourPWR_Logger::log('resume.mail', ['result' => (bool) $sent]);

        return (bool) $sent;
    }

    public static function html_content_type(): string
    {
        return 'text/html';
    }

    public static function body_html(string $link, string $expiresAt, string $firstName = ''): string
    {
        $time = strtotime($expiresAt . ' UTC');
        $until = $time !== false ? gmdate('j F Y', $time) : '';
        $name = trim($firstName);

        $identity = ['name' => YourPWR_Consent::controller_name(), 'address' => ''];
        $sender = esc_html(get_bloginfo('name'))
            . ($identity['name'] !== '' ? ', ' . esc_html($identity['name']) : '')
            . ($identity['address'] !== '' ? ', ' . esc_html($identity['address']) : '');

        $deleteUrl = YourPWR_Data_Deletion::saved_url_from_resume_link($link);

        $button = '<a href="' . esc_url($link) . '" style="display:inline-block;padding:12px 22px;background:#2f7d52;border-radius:999px;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;">Carry on with my assessment</a>';

        return '<div style="font-family:-apple-system,Helvetica,Arial,sans-serif;max-width:520px;color:#1f2933;line-height:1.6;font-size:15px;">'
            . '<p>' . ($name !== '' ? 'Hi ' . esc_html($name) . ',' : 'Hello,') . '</p>'
            . '<p>You asked us to email you a link so you can carry on with your wellness assessment later. Your answers so far are saved.</p>'
            . '<p style="margin:22px 0;">' . $button . '</p>'
            . '<p>' . ($until !== '' ? 'Your saved answers are kept until <strong>' . esc_html($until) . '</strong>, or longer if you carry on before then, and are deleted after that.' : 'Your saved answers are deleted automatically if you do not come back.') . '</p>'
            . '<p style="color:#52606d;font-size:13px;">This link opens your saved answers, so please do not forward it or share it. If you did not ask for it, you can ignore this email and nothing will happen.'
            . ($deleteUrl !== '' ? ' You can <a href="' . esc_url($deleteUrl) . '">delete your saved answers</a> now.' : '') . '</p>'
            . '<p style="color:#52606d;font-size:12px;margin-top:24px;">Sent by ' . $sender . '.</p>'
            . '</div>';
    }
}
