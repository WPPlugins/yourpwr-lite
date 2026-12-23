<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "go through your report with your Wellness Advisor" call to action
 * (7 Oct 2026): one place that works out the advisor's contact routes, so the
 * Action Plan step, the closing advisor card and the PDF all offer the same
 * thing.
 *
 * Routes, in order of preference: the advisor's own booking page (when they
 * have set one), then a pre-filled email (which carries the link to this
 * exact report, so the advisor can open it before replying), then a phone
 * call. Nothing is sent from here; these are plain links.
 *
 * Runs in the standalone engine too, which has no consultant: every method
 * then returns null / an empty list and callers render nothing.
 */
final class AdvisorContact
{
    /**
     * Whether the advisor has chosen to show this contact method ('email',
     * 'phone', 'whatsapp', 'booking', 'website', 'social') to prospects. With
     * no recorded choice everything they have filled in is shown.
     */
    public static function allows(array $consultant, string $method): bool
    {
        $methods = $consultant['contactMethods'] ?? null;

        return !is_array($methods) || in_array($method, $methods, true);
    }

    /** wa.me link to the advisor's WhatsApp, with a pre-written message, or ''. */
    public static function whatsappHref(array $consultant, string $reportUrl = ''): string
    {
        $digits = preg_replace('/\D+/', '', (string) ($consultant['whatsapp'] ?? ''));

        if ($digits === '' || !self::allows($consultant, 'whatsapp')) {
            return '';
        }

        $text = 'Hi ' . self::firstName($consultant) . ", I've just completed my personal wellness report and would like to go through it with you."
            . ($reportUrl !== '' ? ' My report: ' . $reportUrl : '');

        return 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);
    }

    /** First word of the advisor's name, or a neutral fallback. */
    public static function firstName(array $consultant): string
    {
        $name = trim((string) ($consultant['name'] ?? ''));

        if ($name === '') {
            return ('your ' . \YourPWR\Reports\AdvisorTitle::get());
        }

        $parts = preg_split('/\s+/', $name);

        return (string) ($parts[0] ?? $name);
    }

    /** Pre-filled email to the advisor, with the link to this report in it. */
    public static function emailHref(array $consultant, string $reportUrl): string
    {
        $email = trim((string) ($consultant['email'] ?? ''));

        if ($email === '' || !self::allows($consultant, 'email')) {
            return '';
        }

        $body = 'Hi ' . self::firstName($consultant) . ",\n\n"
            . "I've just completed my personal wellness report and would like to go through it with you. When are you free for a chat?\n\n"
            . ($reportUrl !== '' ? "My report: " . $reportUrl . "\n\n" : '')
            . 'Thanks';

        return 'mailto:' . $email
            . '?subject=' . rawurlencode('Booking time to go through my YourPWR report')
            . '&body=' . rawurlencode($body);
    }

    /**
     * @return list<array{label: string, href: string, primary: bool, external: bool}>
     */
    public static function actions(array $consultant, string $reportUrl = ''): array
    {
        $first = self::firstName($consultant);
        $actions = [];

        $booking = trim((string) ($consultant['bookingUrl'] ?? ''));
        if ($booking !== '' && preg_match('#^https?://#i', $booking) && self::allows($consultant, 'booking')) {
            $actions[] = ['label' => 'Book a time', 'href' => $booking, 'primary' => true, 'external' => true];
        }

        $whatsapp = self::whatsappHref($consultant, $reportUrl);
        if ($whatsapp !== '') {
            $actions[] = ['label' => 'WhatsApp ' . $first, 'href' => $whatsapp, 'primary' => empty($actions), 'external' => true];
        }

        $email = self::emailHref($consultant, $reportUrl);
        if ($email !== '') {
            $actions[] = ['label' => 'Email ' . $first, 'href' => $email, 'primary' => empty($actions), 'external' => false];
        }

        $phone = trim((string) ($consultant['phone'] ?? ''));
        if ($phone !== '' && self::allows($consultant, 'phone')) {
            $actions[] = ['label' => 'Call ' . $first, 'href' => 'tel:' . preg_replace('/[^0-9+]/', '', $phone), 'primary' => empty($actions), 'external' => false];
        }

        return $actions;
    }

    /**
     * The Action Plan step, or null when the report has no advisor (or the
     * advisor has no way to be reached).
     *
     * @return array<string, mixed>|null
     */
    public static function planStep(array $reportData): ?array
    {
        $consultant = $reportData['consultant'] ?? null;

        if (!is_array($consultant) || empty($consultant['name'])) {
            return null;
        }

        $actions = self::actions($consultant, (string) ($reportData['reportUrl'] ?? ''));

        // "Request a call" jumps to the form lower down the page (only offered
        // when the plugin has the form switched on for this report).
        if (RequestCallCard::enabled($reportData)) {
            $actions[] = ['label' => 'Request a call', 'href' => '#' . RequestCallCard::ANCHOR, 'primary' => empty($actions), 'external' => false];
        }

        if (empty($actions)) {
            return null;
        }

        $first = self::firstName($consultant);

        return [
            'id'       => 'w-advisor',
            'kind'     => 'advisor',
            'title'    => 'Book time with ' . $first . ' to go through your report',
            'why'      => 'Your results are personal, and a short conversation turns them into a plan that fits your life. ' . $first . ' can answer your questions and help you get started.',
            'chips'    => [],
            'evidence' => null,
            'foodId'   => '',
            'foodName' => '',
            'image'    => trim((string) ($consultant['image'] ?? '')),
            'actions'  => $actions,
        ];
    }
}
