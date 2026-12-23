<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The public business card page (see YourPWR_Business_Card).
 *
 * A small standalone document: its own styles, no theme, no scripts from
 * anywhere else, no cookies, no images from other websites. Laid out for a
 * phone first (about 400 px wide), light or dark to match the phone, and still
 * tidy on a desktop.
 *
 * It only prints what it is given. What the advisor chose to show is decided
 * before this class is called (YourPWR_Business_Card::card_data()), so a missing
 * value here always means "not shown".
 */
final class YourPWR_Card_Page
{
    /**
     * @param array<string, mixed> $card as returned by YourPWR_Business_Card::card_data()
     * @param array<string, mixed> $state shared (bool), me (bool), source (qr|link), error (string), values (array)
     */
    public static function render(array $card, array $state, bool $indexable): string
    {
        $id = (int) $card['id'];
        $name = (string) $card['name'];
        $first = YourPWR_Business_Card::first_name($name);
        $accent = (string) $card['accent'];
        $source = ($state['source'] ?? 'link') === 'qr' ? 'qr' : 'link';
        $cardUrl = YourPWR_Business_Card::url($id);
        $title = $name . ($card['role'] !== '' ? ' - ' . $card['role'] : '');

        $hasIcon = YourPWR_Business_Card::icon_jpeg($card) !== '';

        $head = '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
            . '<title>' . esc_html($title) . '</title>'
            . ($indexable ? '' : '<meta name="robots" content="noindex,nofollow">')
            . '<meta name="theme-color" content="' . esc_attr($accent) . '">'
            . '<meta property="og:type" content="profile">'
            . '<meta property="og:title" content="' . esc_attr($title) . '">'
            . ($card['bio'] !== '' ? '<meta property="og:description" content="' . esc_attr((string) $card['bio']) . '">' : '')
            . ($card['photo'] !== '' ? '<meta property="og:image" content="' . esc_url($card['photo']) . '">' : '')
            . '<link rel="manifest" href="' . esc_url(YourPWR_Business_Card::url($id, 'manifest.json')) . '">'
            . ($hasIcon ? '<link rel="icon" type="image/jpeg" href="' . esc_url(YourPWR_Business_Card::url($id, 'icon.jpg')) . '">' : '')
            . ($hasIcon
                ? '<link rel="apple-touch-icon" href="' . esc_url(YourPWR_Business_Card::url($id, 'icon.jpg')) . '">'
                : (function_exists('imagecreate') ? '<link rel="apple-touch-icon" href="' . esc_url(YourPWR_Business_Card::url($id, 'qr.png')) . '">' : ''))
            . YourPWR_Assets::css_file('card');

        $body = '<main class="c">'
            . self::header_view($card)
            . (!empty($state['shared']) ? '<p class="note ok" id="shared" role="status">Thank you. Your details have been shared with ' . esc_html($first) . '.</p>' . self::quiz_offer($card, (string) ($state['quiz'] ?? ''), $source) : '')
            . (!empty($state['me']) ? self::me_hint() : '')
            . self::actions($card, $source)
            . self::share_form($card, $state, $source)
            . self::qr_view($card)
            . self::footer_view()
            . '</main>'
            . self::script($card, !empty($state['me']));

        return '<!doctype html><html lang="en-GB"' . YourPWR_Assets::css_vars(['--a' => $accent]) . '><head>' . $head . '</head><body>' . $body . '</body></html>';
    }

    /** @param array<string, mixed> $card */
    private static function header_view(array $card): string
    {
        $name = (string) $card['name'];
        $photo = $card['photo'] !== ''
            ? '<img class="ph" src="' . esc_url($card['photo']) . '" alt="" width="112" height="112">'
            : '<span class="ph ini" aria-hidden="true">' . esc_html(self::initials($name)) . '</span>';

        $logo = is_array($card['logo'] ?? null)
            ? '<img class="lg" src="' . esc_url((string) $card['logo']['url']) . '" alt="' . esc_attr(trim((string) $card['org'] . ' logo')) . '"'
                . ((int) $card['logo']['w'] > 0 && (int) $card['logo']['h'] > 0 ? ' width="' . (int) $card['logo']['w'] . '" height="' . (int) $card['logo']['h'] . '"' : '') . '>'
            : '';
        $accreditations = '';

        foreach ((array) ($card['accreditations'] ?? []) as $line) {
            $accreditations .= '<li>' . esc_html((string) $line) . '</li>';
        }

        return '<header class="hd">' . $logo . $photo
            . '<h1>' . esc_html($name) . '</h1>'
            . ($card['role'] !== '' ? '<p class="role">' . esc_html((string) $card['role']) . '</p>' : '')
            . ($card['org'] !== '' ? '<p class="org">' . esc_html((string) $card['org']) . '</p>' : '')
            . ($card['bio'] !== '' ? '<p class="bio">' . nl2br(esc_html((string) $card['bio'])) . '</p>' : '')
            . ($accreditations !== '' ? '<ul class="acr" aria-label="Accreditations and registrations">' . $accreditations . '</ul>' : '')
            . '</header>';
    }

    /** @param array<string, mixed> $card */
    private static function actions(array $card, string $source): string
    {
        $id = (int) $card['id'];
        $out = '<nav class="ac" aria-label="Contact ' . esc_attr($card['name']) . '">';

        $out .= self::button(YourPWR_Business_Card::url($id, 'contact.vcf'), 'Save contact', 'add', true, 'contact.vcf');

        if ($card['quizUrl'] !== '') {
            $out .= self::button(self::tag_url((string) $card['quizUrl'], $source === 'qr' ? 'card-qr' : 'card'), 'Take my wellness quiz', 'spark', true);
        }

        if ($card['phone'] !== '') {
            $tel = YourPWR_Card_Vcard::phone((string) $card['phone']);
            $out .= self::button($tel !== '' ? 'tel:' . $tel : '', 'Call ' . $card['phone'], 'phone');
        }

        if ($card['whatsapp'] !== '') {
            $out .= self::button('https://wa.me/' . $card['whatsapp'], 'WhatsApp', 'chat');
        }

        if ($card['email'] !== '') {
            $out .= self::button('mailto:' . $card['email'], 'Email ' . $card['email'], 'mail');
        }

        if ($card['booking'] !== '') {
            $out .= self::button((string) $card['booking'], 'Book a call', 'cal');
        }

        if ($card['website']['url'] !== '') {
            $out .= self::button((string) $card['website']['url'], (string) $card['website']['label'], 'globe');
        }

        if (!empty($card['button']['url'])) {
            $out .= self::button((string) $card['button']['url'], (string) $card['button']['label'], 'star');
        }

        if (!empty($card['video'])) {
            $out .= self::button((string) $card['video'], 'Watch my introduction', 'play');
        }

        foreach ((array) $card['social'] as $network => $url) {
            $out .= self::button((string) $url, ucfirst((string) $network), 'link');
        }

        if ($card['address'] !== '') {
            $out .= '<p class="adr">' . esc_html((string) $card['address']) . '</p>';
        }

        return $out . '</nav>';
    }

    /**
     * The sign-up form, or nothing when the business has not yet named itself
     * and its privacy policy (consent to share cannot name a controller that is
     * not set).
     *
     * @param array<string, mixed> $card
     * @param array<string, mixed> $state
     */
    private static function share_form(array $card, array $state, string $source): string
    {
        if (!YourPWR_Business_Card::share_available()) {
            return '';
        }

        $id = (int) $card['id'];
        $first = YourPWR_Business_Card::first_name((string) $card['name']);
        $w = YourPWR_Business_Card::consent_wording((string) $card['name']);
        $v = is_array($state['values'] ?? null) ? $state['values'] : [];
        $val = static fn (string $k): string => esc_attr((string) ($v[$k] ?? ''));
        $error = (string) ($state['error'] ?? '');
        $open = $error !== '';
        $require = in_array($card['require'] ?? 'email', ['email', 'phone', 'either'], true) ? (string) $card['require'] : 'email';
        $interest = '';
        $choices = is_array($card['interest'] ?? null) ? $card['interest'] : ['label' => '', 'options' => []];

        if (!empty($choices['options'])) {
            $picked = (string) ($v['interest'] ?? '');
            $interest = '<label>' . esc_html((string) $choices['label']) . ' <span class="opt">(optional)</span><select name="yourpwr_c_interest"><option value="">Choose one</option>';

            foreach ($choices['options'] as $option) {
                $interest .= '<option value="' . esc_attr((string) $option['label']) . '"' . ($picked === (string) $option['label'] ? ' selected' : '') . '>' . esc_html((string) $option['label']) . '</option>';
            }

            $interest .= '</select></label>';
        }

        // The words "Privacy Policy" inside the sentence become the link (so they are not said twice).
        $shareHtml = esc_html($w['share']);

        if ($w['privacy_url'] !== '') {
            $shareHtml = str_replace('Privacy Policy', '<a href="' . esc_url($w['privacy_url']) . '" target="_blank" rel="noopener">Privacy Policy</a>', $shareHtml);
        }

        $form = '<details class="sh" id="share"' . ($open ? ' open' : '') . '>'
            . '<summary>Share your details with ' . esc_html($first) . '</summary>'
            . '<form method="post" action="' . esc_url($id > 0 ? YourPWR_Business_Card::url($id) : '') . '#share" novalidate>'
            . YourPWR_Guest_Nonce::field(YourPWR_Business_Card::NONCE_FIELD, YourPWR_Business_Card::NONCE_ACTION)
            . ($error !== '' ? '<p class="note err" role="alert">' . esc_html($error) . '</p>' : '')
            . '<label>Your name<input name="yourpwr_c_name" type="text" autocomplete="name" maxlength="100" required value="' . $val('name') . '"></label>'
            . ($require === 'either' ? '<p class="fine">Please give an email address, a phone number, or both.</p>' : '')
            . '<label>Your email' . ($require === 'email' ? '' : ' <span class="opt">(' . ($require === 'either' ? 'email or phone' : 'optional') . ')</span>') . '<input name="yourpwr_c_email" type="email" autocomplete="email" maxlength="190"' . ($require === 'email' ? ' required' : '') . ' value="' . $val('email') . '"></label>'
            . '<label>Phone' . ($require === 'phone' ? '' : ' <span class="opt">(' . ($require === 'either' ? 'email or phone' : 'optional') . ')</span>') . '<input name="yourpwr_c_phone" type="tel" autocomplete="tel" maxlength="30"' . ($require === 'phone' ? ' required' : '') . ' value="' . $val('phone') . '"></label>'
            . '<label>Company <span class="opt">(optional)</span><input name="yourpwr_c_company" type="text" autocomplete="organization" maxlength="100" value="' . $val('company') . '"></label>'
            . '<label>Job title <span class="opt">(optional)</span><input name="yourpwr_c_job_title" type="text" autocomplete="organization-title" maxlength="100" value="' . $val('job_title') . '"></label>'
            . $interest
            . '<label>A message <span class="opt">(optional)</span><textarea name="yourpwr_c_message" rows="3" maxlength="500">' . esc_html((string) ($v['message'] ?? '')) . '</textarea></label>'
            . '<div class="hp" aria-hidden="true"><label>Leave this empty<input name="yourpwr_c_url" type="text" tabindex="-1" autocomplete="off"></label></div>'
            . '<label class="ck"><input type="checkbox" name="yourpwr_c_consent_share" value="1" required' . (!empty($v['consent_share']) ? ' checked' : '') . '><span>' . $shareHtml . '</span></label>'
            . '<label class="ck"><input type="checkbox" name="yourpwr_c_consent_email" value="1"' . (!empty($v['consent_email']) ? ' checked' : '') . '><span>' . esc_html($w['email']) . '</span></label>'
            . '<p class="fine">' . esc_html($w['notice']) . '</p>'
            . '<input type="hidden" name="yourpwr_c_token" value="' . esc_attr(YourPWR_Business_Card::make_token($id)) . '">'
            . '<input type="hidden" name="yourpwr_c_src" value="' . esc_attr($source) . '">'
            . '<button type="submit" class="b pri">Share my details</button>'
            . '</form></details>';

        return $form;
    }

    /**
     * After someone has shared their details: if they chose a topic that has a
     * matching mini-quiz, a button for it. It goes through this advisor's own quiz
     * link, so the advisor stays attached to the visit. Nothing is shown when the
     * advisor has hidden their quiz button.
     *
     * @param array<string, mixed> $card
     */
    private static function quiz_offer(array $card, string $quiz, string $source): string
    {
        if ($quiz === '' || $card['quizUrl'] === '' || !YourPWR_Business_Card::mini_quiz($quiz)) {
            return '';
        }

        $title = (string) (YourPWR_Quiz_Registry::definition($quiz)['title'] ?? '');

        if ($title === '') {
            return '';
        }

        $url = (string) $card['quizUrl'] . (strpos((string) $card['quizUrl'], '?') === false ? '?' : '&') . 'quiz=' . rawurlencode($quiz) . '&src=' . rawurlencode($source === 'qr' ? 'card-qr' : 'card');

        return '<nav class="ac" aria-label="Try a quick quiz">' . self::button($url, 'Try the ' . $title . ' (2 minutes)', 'spark', true) . '</nav>';
    }

    /** @param array<string, mixed> $card */
    private static function qr_view(array $card): string
    {
        $id = (int) $card['id'];
        $svg = YourPWR_Qr_Code::svg(YourPWR_Business_Card::qr_target($id), 6, 4, '#111111', 'QR code for ' . $card['name'] . '\'s business card', true);
        $svg = str_replace('<svg ', '<svg class="qr" ', $svg);

        return '<details class="qd"><summary>Show my QR code</summary>'
            . '<div class="qb">' . $svg . '</div>'
            . '<p class="fine">Point a phone camera at this to open this card.</p>'
            . '<button type="button" class="b" data-copy="' . esc_attr(YourPWR_Business_Card::url($id)) . '">Copy card link</button>'
            . '</details>';
    }

    private static function me_hint(): string
    {
        return '<p class="note" id="me">This is your own card. To keep it on your phone, add it to your home screen: on an iPhone tap the Share button, then Add to Home Screen; on Android open the browser menu, then Add to Home screen or Install app. It will open with no signal.</p>';
    }

    private static function footer_view(): string
    {
        $privacy = YourPWR_Consent::privacy_url();

        return '<footer class="ft">'
            . ($privacy !== '' ? '<a href="' . esc_url($privacy) . '">Privacy</a>' : '')
            . YourPWR_Lite_Support::powered_by_html()
            . '</footer>';
    }

    /**
     * A little script: copy the link, and (only on the advisor's own phone,
     * opened with ?me=1) register the offline helper. Nothing is stored on a
     * visitor's phone otherwise.
     *
     * @param array<string, mixed> $card
     */
    private static function script(array $card, bool $me): string
    {
        $js = "document.addEventListener('click',function(e){var b=e.target.closest('[data-copy]');if(!b){return;}var t=b.getAttribute('data-copy'),o=b.textContent;function d(){b.textContent='Copied';setTimeout(function(){b.textContent=o;},1400);}if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(d,function(){});}else{var a=document.createElement('textarea');a.value=t;document.body.appendChild(a);a.select();try{document.execCommand('copy');d();}catch(x){}document.body.removeChild(a);}});";

        if ($me) {
            $js .= "if('serviceWorker' in navigator){navigator.serviceWorker.register(" . wp_json_encode(YourPWR_Business_Card::url((int) $card['id'], 'sw.js')) . ").catch(function(){});}";
        }

        return YourPWR_Assets::script($js);
    }

    private static function button(string $href, string $label, string $icon, bool $primary = false, string $download = ''): string
    {
        if ($href === '') {
            return '';
        }

        return '<a class="b' . ($primary ? ' pri' : '') . '" href="' . esc_url($href) . '"'
            . ($download !== '' ? ' download="' . esc_attr($download) . '"' : '')
            . (preg_match('#^https?://#i', $href) && strpos($href, home_url('/')) !== 0 ? ' rel="noopener" target="_blank"' : '')
            . '>' . self::icon($icon) . '<span>' . esc_html($label) . '</span></a>';
    }

    /** Adds the funnel's source tag to the quiz address, so quiz starts can be traced back to the card. */
    private static function tag_url(string $url, string $src): string
    {
        return $url . (strpos($url, '?') === false ? '?' : '&') . 'src=' . rawurlencode($src);
    }

    private static function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $a = function_exists('mb_substr') ? mb_substr((string) ($parts[0] ?? ''), 0, 1) : substr((string) ($parts[0] ?? ''), 0, 1);
        $b = count($parts) > 1 ? (function_exists('mb_substr') ? mb_substr((string) end($parts), 0, 1) : substr((string) end($parts), 0, 1)) : '';

        return strtoupper($a . $b);
    }

    private static function icon(string $name): string
    {
        $paths = [
            'add'   => '<circle cx="10" cy="8" r="3.4"/><path d="M3.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><path d="M19 7v6M16 10h6"/>',
            'spark' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/>',
            'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
            'chat'  => '<path d="M4 5h16v11H9l-5 4z"/>',
            'mail'  => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
            'cal'   => '<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
            'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3.2 3 14.8 0 18M12 3c-3 3.2-3 14.8 0 18"/>',
            'link'  => '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3A4 4 0 0 0 11 18.7l1-1"/>',
            'star'  => '<path d="M12 3.5l2.6 5.4 5.9.8-4.3 4.1 1 5.9-5.2-2.8-5.2 2.8 1-5.9-4.3-4.1 5.9-.8z"/>',
            'play'  => '<circle cx="12" cy="12" r="9"/><path d="M10 8.5v7l6-3.5z"/>',
        ];

        return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
    }

    }
