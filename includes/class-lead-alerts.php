<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The emails to a Wellness Advisor about what one of their prospects has just
 * done (7 Oct 2026): re-opened their report, tapped a contact button, or
 * asked for a call. The "quiz completed" email already exists
 * (YourPWR_Report_Mailer::send_consultant_email()); these are the follow-ups that
 * tell the advisor who is warm right now.
 *
 * Every alert is rate-limited per prospect (see the *_COOLDOWN constants), so
 * someone refreshing a page ten times sends one email, not ten. Nothing here
 * ever contacts the prospect.
 *
 * Alerts go only to the advisor's own account email, and only mention
 * details the prospect already gave that advisor (name, email, mobile, and
 * for a call request the number, time and note they typed in).
 */
class YourPWR_Lead_Alerts
{



    public const TIME_CHOICES = [
        ''          => 'No preference',
        'morning'   => 'Morning',
        'afternoon' => 'Afternoon',
        'evening'   => 'Evening',
    ];



    /**
     * A prospect used the "Request a call" form. Always sent (the request
     * itself is the signal, and it is not subject to the cooldowns).
     *
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $consultant
     */
    public static function alert_request(array $lead, array $consultant, string $phone, string $time, string $note): bool
    {
        $name = self::display_name($lead);

        $details = '<p><strong>' . esc_html($name) . '</strong> has asked for a call.</p><table cellpadding="4" cellspacing="0" style="font-size:14px;">'
            . '<tr><td style="color:#52606d;">Phone</td><td><strong>' . esc_html($phone) . '</strong></td></tr>'
            . '<tr><td style="color:#52606d;">Best time</td><td>' . esc_html(self::TIME_CHOICES[$time] ?? self::TIME_CHOICES['']) . '</td></tr>'
            . (trim((string) ($lead['person_email'] ?? '')) !== '' ? '<tr><td style="color:#52606d;">Email</td><td>' . esc_html((string) $lead['person_email']) . '</td></tr>' : '')
            . '</table>'
            . ($note !== '' ? '<p style="margin-top:12px;">Their message:<br><em>' . nl2br(esc_html($note)) . '</em></p>' : '');

        $callHref = 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
        $extra = '<p style="margin:16px 0;"><a href="' . esc_url($callHref) . '" style="' . self::button_style() . '">Call ' . esc_html($name) . '</a></p>';

        $headers = [];
        $personEmail = trim((string) ($lead['person_email'] ?? ''));
        if ($personEmail !== '' && is_email($personEmail)) {
            $headers[] = 'Reply-To: ' . $name . ' <' . $personEmail . '>';
        }

        return self::send($consultant, $name . ' asked for a call', $details . $extra, $lead, $headers);
    }

    /**
     * @param array<string, mixed> $consultant
     * @param array<string, mixed> $lead
     * @param list<string> $headers
     */
    private static function send(array $consultant, string $subject, string $bodyHtml, array $lead, array $headers = []): bool
    {
        $to = trim((string) ($consultant['email'] ?? ''));

        if ($to === '') {
            return false;
        }

        $guid = (string) ($lead['report_guid'] ?? '');
        $reportUrl = $guid !== '' ? home_url('/yourpwr/r/' . $guid . '/') : '';
        $first = \YourPWR\Reports\Components\AdvisorContact::firstName($consultant);

        $buttons = '';

        $waDigits = self::international_digits((string) ($lead['person_mobile'] ?? ''));
        if ($waDigits !== '') {
            $buttons .= '<a href="' . esc_url('https://wa.me/' . $waDigits) . '" style="' . self::button_style() . '">WhatsApp ' . esc_html(self::display_name($lead)) . '</a> ';
        }

        if ($reportUrl !== '') {
            $buttons .= '<a href="' . esc_url($reportUrl) . '" style="' . self::button_style(true) . '">Open their report</a> ';
        }

        $buttons .= '<a href="' . esc_url(home_url('/yourpwr/portal/')) . '" style="' . self::button_style(true) . '">Your prospect list</a>';

        $body = '<p>Hi ' . esc_html($first) . ',</p>'
            . $bodyHtml
            . '<p style="margin:16px 0;">' . $buttons . '</p>'
                        . '<p style="color:#7b8794;font-size:12px;">You are getting this because someone asked for a call through the report on your site.</p>';

        add_filter('wp_mail_content_type', [self::class, 'html_content_type']);
        $sent = wp_mail($to, $subject, $body, $headers);
        remove_filter('wp_mail_content_type', [self::class, 'html_content_type']);

        YourPWR_Logger::log('lead_alert.sent', ['guid' => $guid, 'subject' => $subject, 'result' => $sent]);

        return (bool) $sent;
    }

    public static function html_content_type(): string
    {
        return 'text/html';
    }

    /** @return string international digits for a wa.me link, or '' */
    public static function international_digits(string $mobile): string
    {
        return YourPWR_Wellness_Advisor::normalise_whatsapp($mobile);
    }

    private static function button_style(bool $secondary = false): string
    {
        return $secondary
            ? 'display:inline-block;padding:9px 16px;margin:2px 4px 2px 0;border:2px solid #2f7d52;border-radius:999px;color:#2f7d52;text-decoration:none;font-weight:bold;font-size:14px;'
            : 'display:inline-block;padding:9px 16px;margin:2px 4px 2px 0;border:2px solid #2f7d52;background:#2f7d52;border-radius:999px;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;';
    }

    /** @param array<string, mixed> $lead */
    private static function display_name(array $lead): string
    {
        $name = trim((string) ($lead['person_name'] ?? ''));

        return $name !== '' ? $name : 'A prospect';
    }

}
