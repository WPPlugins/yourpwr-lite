<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The consultant who sent this person their quiz link (WordPress plugin
 * build only — the standalone engine has no concept of a consultant, so
 * callers simply never have consultant data to pass in).
 *
 * Two renderings share the same underlying data:
 *  - renderCompact(): a slim strip embedded directly in the masthead, at
 *    the very top of the report — "here's who this came from" right
 *    alongside the greeting, before anything else.
 *  - renderFull(): the fuller card near the end of the report, after the
 *    recommendations — "here's who to talk to about this" close.
 * Simon asked for the consultant to also appear at the top, embedded in
 * the masthead — this keeps the existing closing card too rather than
 * moving it, since a prospect who skims straight to the bottom for next
 * steps should still find the same contact details there.
 */
class ConsultantCard
{
    private const DEFAULT_LINK_LABEL = 'Visit my website';

    /**
     * The advisor's own link (label + URL), or null when they have none or
     * the URL isn't http(s). The only advisor-to-anything-they-sell link in
     * the generic edition.
     *
     * @return array{label: string, url: string}|null
     */
    private static function ownLink(array $consultant): ?array
    {
        $url = trim((string) ($consultant['linkUrl'] ?? ''));

        if ($url === '' || !preg_match('#^https?://#i', $url) || !AdvisorContact::allows($consultant, 'website')) {
            return null;
        }

        $label = trim((string) ($consultant['linkLabel'] ?? ''));

        return ['label' => $label !== '' ? $label : self::DEFAULT_LINK_LABEL, 'url' => $url];
    }

    /**
     * The advisor's digital card address when the plugin supplied one (only
     * when that advisor has a card switched on), else ''. The standalone
     * engine never sets it.
     */
    private static function cardUrl(array $consultant): string
    {
        $url = trim((string) ($consultant['cardUrl'] ?? ''));

        return preg_match('#^https?://#i', $url) === 1 ? $url : '';
    }

    /** Wraps the photo or name in a link to the digital card, opening in a new tab. */
    private static function cardLink(string $inner, string $url, string $name, string $class): string
    {
        if ($url === '') {
            return $inner;
        }

        return '<a class="' . $class . '" href="' . htmlspecialchars($url, ENT_QUOTES) . '" target="_blank" rel="noopener" aria-label="View ' . $name . '&#039;s digital card (opens in a new tab)">' . $inner . '</a>';
    }

    /**
     * @param array{name: string, email: string, phone: string, image: string, social: array<string, string>} $consultant
     */
    public static function renderCompact(array $consultant): string
    {
        $name = htmlspecialchars($consultant['name'] ?? '');

        $image = !empty($consultant['image'])
            ? '<img class="masthead-consultant-photo" src="' . htmlspecialchars($consultant['image']) . '" alt="' . $name . '" onerror="this.onerror=null;var d=document.createElement(\'div\');d.className=\'masthead-consultant-photo masthead-consultant-photo-placeholder\';this.replaceWith(d)">'
            : '<div class="masthead-consultant-photo masthead-consultant-photo-placeholder"></div>';

        $links = '';

        if (!empty($consultant['email']) && AdvisorContact::allows($consultant, 'email')) {
            $links .= '<a class="masthead-consultant-link" href="mailto:' . htmlspecialchars($consultant['email']) . '">' . htmlspecialchars($consultant['email']) . '</a>';
        }

        if (!empty($consultant['phone']) && AdvisorContact::allows($consultant, 'phone')) {
            $links .= '<a class="masthead-consultant-link" href="tel:' . htmlspecialchars(preg_replace('/\s+/', '', $consultant['phone'])) . '">' . htmlspecialchars($consultant['phone']) . '</a>';
        }

        $whatsappHref = AdvisorContact::whatsappHref($consultant);
        if ($whatsappHref !== '') {
            $links .= '<a class="masthead-consultant-link" href="' . htmlspecialchars($whatsappHref, ENT_QUOTES) . '" target="_blank" rel="noopener">WhatsApp</a>';
        }

        $socialLabels = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn'];

        foreach (AdvisorContact::allows($consultant, 'social') ? ($consultant['social'] ?? []) : [] as $network => $url) {
            if (empty($url)) {
                continue;
            }
            $label = $socialLabels[$network] ?? ucfirst($network);
            $links .= '<a class="masthead-consultant-link" href="' . htmlspecialchars($url) . '" target="_blank" rel="noopener">' . $label . '</a>';
        }

        $own = self::ownLink($consultant);
        if ($own !== null) {
            $links .= '<a class="masthead-consultant-link" href="' . htmlspecialchars($own['url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($own['label']) . '</a>';
        }

        $cardUrl = self::cardUrl($consultant);
        $image = self::cardLink($image, $cardUrl, $name, 'masthead-consultant-photo-link');
        $nameHtml = self::cardLink($name, $cardUrl, $name, 'masthead-consultant-name-link');

        return '
                <div class="masthead-consultant">
                    ' . $image . ('
                    <div class="masthead-consultant-info">
                        <div class="masthead-consultant-label">Your ' . \YourPWR\Reports\AdvisorTitle::get() . '</div>
                        <div class="masthead-consultant-name">') . $nameHtml . '</div>
                        <div class="masthead-consultant-links">' . $links . '</div>
                    </div>
                </div>';
    }

    /**
     * @param array{name: string, email: string, phone: string, image: string, social: array<string, string>} $consultant
     */
    public static function renderFull(array $consultant, string $reportUrl = ''): string
    {
        $name = htmlspecialchars($consultant['name'] ?? '');

        $image = !empty($consultant['image'])
            ? '<img class="pwb-consultant-photo" src="' . htmlspecialchars($consultant['image']) . '" alt="' . $name . '" onerror="this.onerror=null;var d=document.createElement(\'div\');d.className=\'pwb-consultant-photo pwb-consultant-photo-placeholder\';this.replaceWith(d)">'
            : '<div class="pwb-consultant-photo pwb-consultant-photo-placeholder"></div>';

        $contactLines = '';

        if (!empty($consultant['email']) && AdvisorContact::allows($consultant, 'email')) {
            $contactLines .= '<a class="pwb-consultant-contact-link" href="mailto:' . htmlspecialchars($consultant['email']) . '">' . htmlspecialchars($consultant['email']) . '</a>';
        }

        if (!empty($consultant['phone']) && AdvisorContact::allows($consultant, 'phone')) {
            $contactLines .= '<a class="pwb-consultant-contact-link" href="tel:' . htmlspecialchars(preg_replace('/\s+/', '', $consultant['phone'])) . '">' . htmlspecialchars($consultant['phone']) . '</a>';
        }

        $whatsappHrefFull = AdvisorContact::whatsappHref($consultant, $reportUrl);
        if ($whatsappHrefFull !== '') {
            $contactLines .= '<a class="pwb-consultant-contact-link" href="' . htmlspecialchars($whatsappHrefFull, ENT_QUOTES) . '" target="_blank" rel="noopener">WhatsApp</a>';
        }

        $socialLinks = '';
        $socialLabels = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn'];

        foreach (AdvisorContact::allows($consultant, 'social') ? ($consultant['social'] ?? []) : [] as $network => $url) {
            if (empty($url)) {
                continue;
            }
            $label = $socialLabels[$network] ?? ucfirst($network);
            $socialLinks .= '<a class="pwb-consultant-social-link" href="' . htmlspecialchars($url) . '" target="_blank" rel="noopener">' . $label . '</a>';
        }

        $own = self::ownLink($consultant);
        if ($own !== null) {
            $contactLines .= '<a class="pwb-consultant-contact-link" href="' . htmlspecialchars($own['url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($own['label']) . '</a>';
        }

        // "Go through this with me": the same booking / email / call routes the
        // Action Plan's advisor step offers (see AdvisorContact).
        $cta = '';
        $actions = AdvisorContact::actions($consultant, $reportUrl);
        if (!empty($actions)) {
            $buttons = '';
            foreach ($actions as $action) {
                $buttons .= '<a class="ap-btn ap-btn--' . (!empty($action['primary']) ? 'primary' : 'secondary') . '" href="'
                    . htmlspecialchars($action['href'], ENT_QUOTES) . '"'
                    . (!empty($action['external']) ? ' target="_blank" rel="noopener"' : '') . '>'
                    . htmlspecialchars($action['label']) . '</a>';
            }
            $cta = '<p class="pwb-consultant-cta-text">Want to go through your results together? ' . htmlspecialchars(AdvisorContact::firstName($consultant)) . ' would love to help you turn them into a plan.</p>'
                . '<div class="ap-actions pwb-consultant-cta">' . $buttons . '</div>';
        }

        $cardUrl = self::cardUrl($consultant);
        $image = self::cardLink($image, $cardUrl, $name, 'pwb-consultant-photo-link');
        $nameHtml = self::cardLink($name, $cardUrl, $name, 'pwb-consultant-name-link');
        $cardHint = $cardUrl !== ''
            ? '<a class="pwb-consultant-card-hint" href="' . htmlspecialchars($cardUrl, ENT_QUOTES) . '" target="_blank" rel="noopener">View my digital card <span aria-hidden="true">&#8599;</span><span class="sr-only"> (opens in a new tab)</span></a>'
            : '';

        return '
<section class="pwb-consultant-card">
    <div class="pwb-consultant-photo-wrap">' . $image . ('</div>
    <div class="pwb-consultant-body">
        <div class="pwb-consultant-label">Your ' . \YourPWR\Reports\AdvisorTitle::get() . '</div>
        <div class="pwb-consultant-name">') . $nameHtml . '</div>
        ' . $cardHint . '
        ' . $cta . '
        <div class="pwb-consultant-contacts">' . $contactLines . '</div>
        <div class="pwb-consultant-socials">' . $socialLinks . '</div>
    </div>
</section>';
    }
}
