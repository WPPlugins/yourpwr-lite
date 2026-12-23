<?php

declare(strict_types=1);


if (!defined('ABSPATH')) {
    exit;
}

/**
 * The taster guide ("Top Tips for Better Sleep" and any later guide) as a
 * document: one HTML builder, used both for the emailed PDF and for the web
 * page a Lite site serves instead.
 *
 * It is a trait on YourPWR_Pdf_Renderer so it can use that class's page hero,
 * stylesheet, footer and remote-image helper, which are private there, without
 * editing a 6,000-line file. The Dompdf rules in that class apply here too:
 * tables not flexbox, literal colours, SVG only as an <img> data URI.
 *
 * Input is the "view" built by YourPWR_Taster_Guide::view(): all text and choices
 * are already resolved there, so nothing in this file reads answers or options.
 */
trait YourPWR_Guide_Pages
{
    /**
     * The guide as an HTML document.
     *
     * $full false is the short version every site can send (cover, the
     * person's priorities, the GP page and the next step); true is the full
     * guide, which is a Pro feature like the other PDFs.
     *
     * @param array<string, mixed> $view
     */
    public static function guide_html(array $view, bool $full = true): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $pages = [self::guideCoverPage($view, $full)];

        if ($full) {
            $pages[] = self::guideBasicsPage($view);
        }

        if (!empty($view['priorities'])) {
            $pages[] = self::guidePriorityPage($view, $full ? null : 3);
        }

        if ($full) {
            foreach ((array) ($view['chapters'] ?? []) as $chapter) {
                if (!empty($chapter['tips'])) {
                    $pages[] = self::guideChapterPage($chapter);
                }
            }

            $pages[] = self::guideFoodsPage($view);
            $pages[] = self::guideExtrasPage($view);
        }

        $pages[] = self::guideGpPage($view);

        if ($full) {
            $pages[] = self::guideDiaryPage($view);
        }

        $pages[] = self::guideNextStepPage($view, $full);

        if ($full) {
            $pages[] = self::guideSourcesPage($view);
        }

        // The PDF engine reads its stylesheet from the page itself. The web page Lite serves links the same rules as a file.
        $style = YourPWR_Assets::css_file('guide-document');

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . $e($view['title'] ?? 'Guide') . '</title>'
            . $style . '</head><body>' . implode('', $pages) . '</body></html>';
    }


    /** @param array<string, mixed> $view */
    private static function guideCoverPage(array $view, bool $full = true): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $first = trim((string) ($view['first_name'] ?? ''));
        $band = (array) ($view['band'] ?? []);
        $intro = (array) ($view['intro'] ?? []);

        $bandHtml = '';
        if (!empty($band['label'])) {
            $bandHtml = '<table width="100%" cellpadding="0" cellspacing="0" class="gd-bandbox"><tr><td>'
                . '<div class="gd-bandlabel">' . $e($view['snapshot_label'] ?? 'Your snapshot') . '</div>'
                . '<div class="gd-bandname">' . $e($band['label']) . '</div>'
                . (!empty($band['summary']) ? '<div class="gd-bandsummary">' . $e($band['summary']) . '</div>' : '')
                . '</td></tr></table>';
        }

        $paras = '';
        $introParagraphs = (array) ($intro['paragraphs'] ?? []);
        $lastIndex = count($introParagraphs) - 1;
        foreach ($introParagraphs as $i => $p) {
            $paras .= '<p>' . $e($p) . ($full && $i === $lastIndex && !empty($intro['full_extra']) ? ' ' . $e($intro['full_extra']) : '') . '</p>';
        }

        return '<div class="gd-cover">'
            . '<div class="gd-cover-kicker">' . $e($view['brand'] ?? '') . '</div>'
            . '<div class="gd-cover-title">' . $e($view['title'] ?? '') . '</div>'
            . '<div class="gd-cover-sub">' . $e($view['subtitle'] ?? '') . '</div>'
            . '<div class="gd-cover-for">' . ($first !== '' ? 'Prepared for ' . $e($first) . ' &middot; ' : '') . $e(gmdate('j F Y')) . '</div>'
            . '</div>'
            . '<div class="pdf-page-body gd-cover-body">'
            . $bandHtml
            . '<div class="section-title">' . $e($intro['heading'] ?? 'How to use this guide') . '</div>'
            . $paras
            . '</div>';
    }

    /** @param array<string, mixed> $view */
    private static function guideBasicsPage(array $view): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $how = (array) ($view['how'] ?? []);

        $paras = '';
        foreach ((array) ($how['paragraphs'] ?? []) as $p) {
            $paras .= '<p>' . $e($p) . '</p>';
        }

        $facts = '';
        foreach ((array) ($how['facts'] ?? []) as $f) {
            $facts .= '<li>' . $e($f) . '</li>';
        }

        return '<div class="pdf-page">' . self::renderPageHero('The basics', (string) ($how['heading'] ?? 'The basics'), 'intro')
            . '<div class="pdf-page-body">' . $paras
            . ($facts !== '' ? '<div class="section-title">' . $e($how['facts_heading'] ?? 'Good to know') . '</div><ul class="gd-list">' . $facts . '</ul>' : '')
            . '</div></div>';
    }

    /** @param array<string, mixed> $view */
    private static function guidePriorityPage(array $view, ?int $limit = null): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $cards = '';
        $tips = array_slice((array) $view['priorities'], 0, $limit);

        foreach ($tips as $i => $tip) {
            $cards .= self::guideTipCard($tip, true, $i + 1);
        }

        $lead = !empty($view['priorities_are_defaults'])
            ? 'Your answers did not point to one clear problem, so these are good places to start for almost everyone.'
            : 'These are chosen from the answers you gave in the ' . (string) ($view['quiz_title'] ?? 'check') . '. Start with the first one or two, give each about two weeks, then add another.';

        return '<div class="pdf-page">' . self::renderPageHero('Picked for you', (string) ($view['priorities_heading'] ?? 'Your priorities'), 'highlights')
            . '<div class="pdf-page-body"><p class="pwr-note">' . $e($lead) . '</p>' . $cards . '</div></div>';
    }

    /** @param array<string, mixed> $chapter */
    private static function guideChapterPage(array $chapter): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $cards = '';

        foreach ((array) $chapter['tips'] as $tip) {
            $cards .= self::guideTipCard($tip, false, null);
        }

        return '<div class="pdf-page">' . self::renderPageHero('More ideas', (string) $chapter['title'], 'tryweek')
            . '<div class="pdf-page-body">'
            . (!empty($chapter['intro']) ? '<p class="pwr-note">' . $e($chapter['intro']) . '</p>' : '')
            . $cards . '</div></div>';
    }

    /**
     * @param array<string, mixed> $tip
     */
    private static function guideTipCard(array $tip, bool $priority, ?int $number): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $paras = '';
        foreach ((array) ($tip['paragraphs'] ?? []) as $p) {
            $paras .= '<p class="gd-p">' . $e($p) . '</p>';
        }

        $do = '';
        foreach ((array) ($tip['do'] ?? []) as $d) {
            $do .= '<li>' . $e($d) . '</li>';
        }

        $badge = $priority && $number !== null
            ? '<span class="gd-badge">' . (int) $number . '</span> '
            : '';
        $reason = $priority && !empty($tip['reason'])
            ? '<div class="gd-reason">' . $e($tip['reason']) . '</div>'
            : '';
        $note = !empty($tip['note']) ? '<p class="gd-note">' . $e($tip['note']) . '</p>' : '';

        return '<table width="100%" cellpadding="0" cellspacing="0" class="gd-card' . ($priority ? ' gd-card-priority' : '') . '"><tr><td>'
            . '<div class="gd-card-title">' . $badge . $e($tip['title'] ?? '') . '</div>'
            . $reason . $paras
            . ($do !== '' ? '<ul class="gd-list">' . $do . '</ul>' : '')
            . $note
            . '</td></tr></table>';
    }

    /** @param array<string, mixed> $view */
    private static function guideFoodsPage(array $view): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $foods = (array) ($view['foods'] ?? []);

        $personal = '';
        if (!empty($foods['personal'])) {
            $rows = '';
            foreach ((array) $foods['personal'] as $f) {
                $rows .= '<tr><td class="gd-food-name">' . $e($f['name'] ?? '') . '</td><td class="gd-food-why">' . $e($f['group'] ?? '') . '</td></tr>';
            }
            $personal = '<div class="section-title">' . $e($foods['personal_heading'] ?? 'Foods picked for you') . '</div>'
                . '<p class="pwr-note">' . $e($foods['personal_intro'] ?? '') . '</p>'
                . '<table width="100%" cellpadding="0" cellspacing="0" class="gd-foods">' . $rows . '</table>';
        }

        $rows = '';
        foreach ((array) ($foods['list'] ?? []) as $f) {
            $rows .= '<tr><td class="gd-food-name">' . $e($f['name'] ?? '') . '</td><td class="gd-food-why">' . $e($f['why'] ?? '') . '</td></tr>';
        }

        return '<div class="pdf-page">' . self::renderPageHero('Food', (string) ($foods['heading'] ?? 'Eating well'), 'foods')
            . '<div class="pdf-page-body"><p class="pwr-note">' . $e($foods['intro'] ?? '') . '</p>'
            . $personal
            . '<div class="section-title">' . $e($foods['list_heading'] ?? 'Everyday foods to know') . '</div>'
            . '<table width="100%" cellpadding="0" cellspacing="0" class="gd-foods">' . $rows . '</table>'
            . (!empty($foods['note']) ? '<p class="gd-note">' . $e($foods['note']) . '</p>' : '')
            . '</div></div>';
    }

    /** @param array<string, mixed> $view */
    private static function guideExtrasPage(array $view): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $extras = (array) ($view['extras'] ?? []);
        $items = '';

        foreach ((array) ($extras['items'] ?? []) as $it) {
            $items .= '<table width="100%" cellpadding="0" cellspacing="0" class="gd-card"><tr><td>'
                . '<div class="gd-card-title">' . $e($it['title'] ?? '') . '</div>'
                . '<p class="gd-p">' . $e($it['text'] ?? '') . '</p></td></tr></table>';
        }

        return '<div class="pdf-page">' . self::renderPageHero('Worth knowing', (string) ($extras['heading'] ?? 'Gadgets, scents and supplements'), 'evidence')
            . '<div class="pdf-page-body"><p class="pwr-note">' . $e($extras['intro'] ?? '') . '</p>' . $items . '</div></div>';
    }

    /** @param array<string, mixed> $view */
    private static function guideGpPage(array $view): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $gp = (array) ($view['gp'] ?? []);

        $flags = '';
        if (!empty($gp['flags'])) {
            $lines = '';
            foreach ((array) $gp['flags'] as $f) {
                $lines .= '<p class="gd-p">' . $e($f) . '</p>';
            }
            $flags = '<table width="100%" cellpadding="0" cellspacing="0" class="gd-flag"><tr><td>'
                . '<div class="gd-card-title">From your answers</div>' . $lines . '</td></tr></table>';
        }

        $items = '';
        foreach ((array) ($gp['items'] ?? []) as $it) {
            $items .= '<tr><td class="gd-food-name">' . $e($it['title'] ?? '') . '</td><td class="gd-food-why">' . $e($it['text'] ?? '') . '</td></tr>';
        }

        return '<div class="pdf-page">' . self::renderPageHero('Your health', (string) ($gp['heading'] ?? 'When to talk to your GP'), 'closing')
            . '<div class="pdf-page-body"><p class="pwr-note">' . $e($gp['intro'] ?? '') . '</p>'
            . $flags
            . '<table width="100%" cellpadding="0" cellspacing="0" class="gd-foods">' . $items . '</table>'
            . (!empty($gp['medicines_note']) ? '<p class="gd-note">' . $e($gp['medicines_note']) . '</p>' : '')
            . '</div></div>';
    }

    /** @param array<string, mixed> $view */
    private static function guideDiaryPage(array $view): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $diary = (array) ($view['diary'] ?? []);
        $columns = (array) ($diary['columns'] ?? []);
        $rowsCount = max(1, (int) ($diary['rows'] ?? 7));

        $head = '';
        foreach ($columns as $c) {
            $head .= '<td class="gd-d-h">' . $e($c) . '</td>';
        }

        $body = '';
        $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        for ($i = 0; $i < $rowsCount; $i++) {
            $cells = '<td class="gd-d-c gd-d-day">' . $e($days[$i % 7]) . '</td>';
            for ($c = 1; $c < count($columns); $c++) {
                $cells .= '<td class="gd-d-c">&nbsp;</td>';
            }
            $body .= '<tr>' . $cells . '</tr>';
        }

        return '<div class="pdf-page">' . self::renderPageHero('Try it for a week', (string) ($diary['heading'] ?? 'Your diary'), 'score')
            . '<div class="pdf-page-body"><p class="pwr-note">' . $e($diary['intro'] ?? '') . '</p>'
            . '<table width="100%" cellpadding="0" cellspacing="0" class="gd-diary"><tr>' . $head . '</tr>' . $body . '</table>'
            . '<p class="pwr-small">' . $e($diary['tip'] ?? 'Tip: fill it in each morning while it is fresh.') . '</p>'
            . '</div></div>';
    }

    /** @param array<string, mixed> $view */
    private static function guideNextStepPage(array $view, bool $full = true): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $next = (array) ($view['next_step'] ?? []);
        $url = (string) ($next['url'] ?? '');

        $qr = '';
        if ($url !== '' && class_exists('YourPWR_Qr_Code')) {
            try {
                $svg = YourPWR_Qr_Code::svg($url, 4);
                if ($svg !== '') {
                    $qr = '<td class="gd-qr"><img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" width="92" height="92" alt=""></td>';
                }
            } catch (\Throwable $e2) {
                $qr = '';
            }
        }

        $button = $url !== ''
            ? '<table cellpadding="0" cellspacing="0" class="gd-cta"><tr><td class="gd-cta-btn"><a href="' . $e($url) . '" style="color:#ffffff;text-decoration:none;">' . $e($next['button'] ?? 'Take the full assessment') . '</a></td></tr></table>'
            . '<p class="pwr-small">' . $e($url) . '</p>'
            : '';

        return '<div class="pdf-page">' . self::renderPageHero('Next step', (string) ($next['heading'] ?? 'Ready for the full picture?'), 'recommendation', 'accent')
            . '<div class="pdf-page-body">'
            . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td><p>' . $e($next['text'] ?? '') . '</p>' . $button . '</td>' . $qr . '</tr></table>'
            . self::guideContactCard((array) ($view['contact'] ?? []))
            . ($full ? '' : '<p class="pwr-small">' . $e($view['disclaimer'] ?? '') . '</p>' . (!empty($view['manage_url']) ? '<p class="pwr-small">Open this guide again, stop emails from us or delete your details: ' . $e($view['manage_url']) . '</p>' : ''))
            . '</div></div>';
    }

    /**
     * The advisor's (or the site's default) contact card.
     *
     * @param array<string, mixed> $c
     */
    private static function guideContactCard(array $c): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        if (empty($c['name'])) {
            return '';
        }

                $image = !empty($c['image'])
                    ? '<img class="gd-contact-photo" src="' . esc_url((string) $c['image']) . '" width="64" height="64" alt="">'
                    : '';

        $lines = [];
        $add = static function (string $label, string $value, ?string $href = null) use (&$lines, $e): void {
            if ($value === '') {
                return;
            }
            $text = $href !== null ? '<a href="' . $e($href) . '" style="color:#2f7d52;text-decoration:none;">' . $e($value) . '</a>' : $e($value);
            $lines[] = '<tr><td class="gd-c-label">' . $e($label) . '</td><td class="gd-c-value">' . $text . '</td></tr>';
        };

        $add('Email', (string) ($c['email'] ?? ''), !empty($c['email']) ? 'mailto:' . $c['email'] : null);
        $add('Phone', (string) ($c['phone'] ?? ''));
        $add('WhatsApp', (string) ($c['whatsapp'] ?? ''));
        $add('Book a chat', (string) ($c['booking'] ?? ''), (string) ($c['booking'] ?? '') ?: null);
        $add('Website', (string) ($c['website'] ?? ''), (string) ($c['website'] ?? '') ?: null);

        return '<table width="100%" cellpadding="0" cellspacing="0" class="gd-contact"><tr>'
            . '<td class="gd-contact-photo-cell">' . $image . '</td>'
            . '<td><div class="gd-contact-label">' . $e($c['label'] ?? ('Your ' . YourPWR_Advisor_Title::get())) . '</div>'
            . '<div class="gd-contact-name">' . $e($c['name']) . '</div>'
            . (!empty($c['role']) ? '<div class="gd-contact-role">' . $e($c['role']) . '</div>' : '')
            . ($lines ? '<table cellpadding="0" cellspacing="0" class="gd-c-table">' . implode('', $lines) . '</table>' : '')
            . '</td></tr></table>';
    }

    /** @param array<string, mixed> $view */
    private static function guideSourcesPage(array $view): string
    {
        $e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $items = '';

        foreach ((array) ($view['sources'] ?? []) as $s) {
            $items .= '<li>' . $e($s['label'] ?? '') . '<br><span class="pwr-small">' . $e($s['url'] ?? '') . '</span></li>';
        }

        return '<div class="pdf-page">' . self::renderPageHero('Further reading', 'Sources and a note', 'evidence')
            . '<div class="pdf-page-body">'
            . ($items !== '' ? '<ul class="gd-list">' . $items . '</ul>' : '')
            . '<p class="pwr-small">' . $e($view['disclaimer'] ?? '') . '</p>'
            . (!empty($view['manage_url']) ? '<p class="pwr-small">Open this guide again, stop emails from us or delete your details: ' . $e($view['manage_url']) . '</p>' : '')
            . '</div></div>';
    }
}
