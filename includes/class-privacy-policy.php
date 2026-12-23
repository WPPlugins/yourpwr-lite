<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Privacy policy wording for the site, written from the site's own settings.
 *
 * The text says what this plugin really does on this site: which business is
 * named, how long reports, saved quizzes and weekly-email sign-ups are kept,
 * whether saving, reminders, weekly emails and the delete links are on. What
 * the plugin cannot know (the privacy email address, the postal address, the
 * web host, how long backups are kept) is left in [square brackets] for the
 * site owner to fill in.
 *
 * It is offered on YourPWR > Privacy > Policy text, on screen and as a
 * download (.html opens in Word and any browser; .txt is plain text). It is a
 * starting point to paste into the site's privacy policy, not legal advice,
 * and the page says so.
 *
 * The text is built as a short list of blocks (heading, paragraph, bullet
 * list, table) so the same wording can be shown on screen, saved as a web page
 * or saved as plain text without being written three times. In a block's text,
 * **double asterisks** mark a bold lead-in.
 */
final class YourPWR_Privacy_Policy
{
    /**
     * The look of the downloadable policy page, as style attributes on the tags this class writes. The page is a file
     * that is opened away from this site, so it carries its own styling. A fixed list, never built from anything typed in.
     */
    private const DOCUMENT_STYLES = [
        '<body>'          => '<body style="font-family:Arial,Helvetica,sans-serif;max-width:760px;margin:30px auto;padding:0 20px;color:#1f2933;line-height:1.55">',
        '<h1>'            => '<h1 style="font-size:24px">',
        '<h2>'            => '<h2 style="font-size:19px;margin-top:28px">',
        '<table>'         => '<table style="border-collapse:collapse;width:100%;margin:12px 0">',
        '<th>'            => '<th style="border:1px solid #c5ccd3;padding:6px 9px;text-align:left;vertical-align:top;font-size:14px;background:#eef1f4">',
        '<td>'            => '<td style="border:1px solid #c5ccd3;padding:6px 9px;text-align:left;vertical-align:top;font-size:14px">',
        '<mark>'          => '<mark style="background:#fff3b0;padding:0 2px">',
        '<p class="note">' => '<p style="background:#f4f6f8;border-left:4px solid #8a97a3;padding:10px 14px;font-size:14px">',
    ];

    /**
     * The facts the wording depends on, read from the site's settings.
     *
     * @return array<string, mixed>
     */
    public static function facts(): array
    {
        $sender = ['name' => '', 'address' => ''];

        return [
            'business' => YourPWR_Consent::controller_name(),
            'privacyUrl' => YourPWR_Consent::privacy_url(),
            'termsUrl' => YourPWR_Consent::terms_url(),
            'saveOn' => YourPWR_Settings::save_resume_enabled(),
            'deleteOn' => YourPWR_Data_Deletion::enabled(),
            'cleanupOn' => YourPWR_Retention::enabled(),
            'reportDays' => YourPWR_Retention::report_days(),
            'draftDays' => YourPWR_Draft_Repository::expiry_days(),
            'weeklyDays' => YourPWR_Retention::weekly_days(),
            'screeningOn' => YourPWR_Screening::enabled(),
                        'remindersOn' => false,
                        'weeklyOn' => false,
                        'alertsOn' => false,
            'callOn' => YourPWR_Settings::request_call_enabled(),
            'senderName' => (string) ($sender['name'] ?? ''),
            'senderAddress' => (string) ($sender['address'] ?? ''),
        ];
    }

    /**
     * The policy wording as blocks.
     *
     * @param array<string, mixed>|null $facts null reads the site's settings
     * @return list<array{0: string, 1: mixed, 2?: mixed}>
     */
    public static function blocks(?array $facts = null): array
    {
        $f = $facts ?? self::facts();
        $biz = (string) $f['business'];
        // Details only the site owner knows. Left as [square brackets] in the draft the plugin
        // offers; filled in (by the "facts" passed in) when a finished page is made.
        $v = static fn (string $key, string $fallback): string => trim((string) ($f[$key] ?? '')) !== '' ? trim((string) $f[$key]) : $fallback;
        // A feature the owner has said is on (true), off (false) or has not said (null: the draft keeps a [bracket] note).
        $gate = static function (string $key, string $text, string $note) use ($f): ?string {
            $on = $f[$key] ?? null;

            return $on === false ? null : ($on === true ? $text : '[' . $note . '] ' . $text);
        };
        $privacyEmail = $v('privacyEmail', '[privacy email address]');
        $postal = $v('postalAddress', '[postal address]');
        $cookieUrl = $v('cookieUrl', '[cookie policy link]');
        $dpo = $v('dpoEmail', '');
        $emailHeading = $f['remindersOn'] && $f['weeklyOn'] ? 'Reminder emails and weekly emails' : ($f['weeklyOn'] ? 'Weekly emails' : 'Reminder emails');
        $out = [];

        // ---- About this policy ------------------------------------------------
        $siteName = $v('siteName', '[website address]');
        $out[] = ['h', 'About this policy'];
        $out[] = ['p', $biz . ' ("we", "us", "our") runs ' . $siteName . ', including the wellness assessment and the personalised report it creates. This policy explains what personal information we collect, why, who can see it, how long we keep it and what rights you have over it.' . ($v('updatedOn', '') !== '' ? ' It was last updated on ' . $v('updatedOn', '') . '.' : '')];
        $out[] = ['p', 'If you have any questions about this policy or how we handle your information, contact us at ' . $privacyEmail . '.' . ($dpo !== '' ? ' Our Data Protection Officer can be reached at ' . $dpo . '.' : '')];

        $short = [
            'You choose whether to take the assessment. We use your answers only to create your report, and only because you give your explicit consent.',
            'We do not sell your information and we do not use your answers for advertising.',
            ('Your report and answers are seen by us, by the services that run this website for us, and by ' . YourPWR_Advisor_Title::a() . ' only if you came to us through that advisor.'),
            $f['deleteOn'] ? 'You can delete your report and details yourself, or ask us to.' : 'You can ask us to delete your report and details.',
            'The assessment is for adults aged 18 or over, and it is wellness guidance, not medical advice.',
        ];
        $out[] = ['h', 'The short version'];
        $out[] = ['ul', $short];

        // ---- What we collect ------------------------------------------------
        $out[] = ['h', 'What information we collect and why'];
        $out[] = ['p', 'When you take the wellness assessment we collect the answers you give, so we can create your personalised report. Your answers can include health and lifestyle information, such as medical history, symptoms, allergies, mood and dietary choices, and anything you choose to add in your own words. This is health information, which the law treats as special category data.'];
        $out[] = ['p', 'We also collect:'];

        $collected = [
            'your first name, and your last name and mobile number if you give them',
            'your email address, so we can send your report',
            'your year of birth and biological sex, which the report uses',
            'your wellness goals and any way of eating you follow',
            'a record of what you agreed to: the wording you saw, which boxes you ticked, which business was named as responsible, and the time. It holds no answers, contact details or IP address.',
        ];

        if ($f['callOn']) {
            $collected[] = 'if you ask us to call you, the number, time of day and note you type in';
        }

        if (!empty($f['screeningOn'])) {
            $collected[] = ('five short check-in questions about eating, asked before the assessment. We do not keep your answers to these. If they suggest the assessment may not be right for you, we stop and show you where to find support, and the only thing recorded is a count of how many people were stopped, shown to the ' . YourPWR_Advisor_Title::get() . ' without your name or answers');
        }

        $collected[] = ('if you come to us through ' . YourPWR_Advisor_Title::a() . ', a note of which advisor, and how many times the report has been opened and whether a contact button was tapped (see "Who can see your information")');
        $out[] = ['ul', $collected];

        $out[] = ['p', 'We use this to create and show your report, email it to you, let you come back to it' . ($f['remindersOn'] || $f['weeklyOn'] ? ', and, only if you agree, send the emails described below' : '') . '. We do not use your answers for advertising, and we do not sell them.'];
        $out[] = ['p', 'We do not store your IP address with your answers or your report. To stop abuse, short-lived counters use a scrambled form of the address that cannot be turned back into it, and they expire within the hour. Our web host\'s server logs may record IP addresses as part of running the website.'];

        // ---- Legal basis ----------------------------------------------------
        $out[] = ['h', 'Our legal basis: your explicit consent'];
        $out[] = ['p', 'We use your answers only because you give us your explicit consent. Before you start, you tick a box that says so, names ' . $biz . ' as the business responsible, and links to this policy. Nothing is saved, and no report is made, until you have ticked it.'];

        if ($f['remindersOn'] || $f['weeklyOn']) {
            $second = $f['weeklyOn'] ? ' (or, for the weekly email, sign up for it on your report)' : '';
            $out[] = ['p', 'The emails described under "' . $emailHeading . '" are separate. We send them only if you tick a different, optional box' . $second . ', and ticking it is never a condition of getting your report.'];
        }

        $withdraw = $f['deleteOn']
            ? 'You can withdraw your consent at any time. The simplest way is the "Delete this report and my details" link at the bottom of your report, which removes it straight away. You can also email ' . $privacyEmail . '.'
            : 'You can withdraw your consent at any time by emailing ' . $privacyEmail . '.';
        $out[] = ['p', $withdraw . ' Withdrawing does not affect anything we did before you withdrew, and you do not need to give a reason.'];

        // ---- Who can see ----------------------------------------------------
        $out[] = ['h', 'Who can see your information'];
        $out[] = ['p', 'Your report and answers are seen only by the people and services needed to provide it:'];

        $events = [];

        if ($f['alertsOn']) {
            $events[] = 'when you open your report again';
            $events[] = 'when you tap one of their contact buttons';
        }

        if ($f['callOn']) {
            $events[] = 'when you ask for a call';
        }

        $alerts = '';

        if ($events !== []) {
            $last = array_pop($events);
            $alerts = ' Unless we have switched this off, they are also emailed ' . ($events === [] ? $last : implode(', ', $events) . ' and ' . $last) . '.';
        }

        $out[] = ['ul', [
            ('**Your ' . YourPWR_Advisor_Title::get() . ', if you came through one.** If you started the assessment from an advisor\'s link, your report and answers are shared with that advisor, and the consent box names them. They get an email with a summary of your report that includes the answers you submitted, your name and contact details, and they can see your report from their own account on this website.') . $alerts . ' They use this to follow up with you, and they are responsible for how they look after anything they keep outside this website. ' . $v('advisorContact', '[Advisor name or "each advisor"] can be contacted at [contact route].') . '',
            '**' . $biz . '**, the business responsible for this website, which can see the same information in its administration area.',
            '**Services that run the website for us:** our web host, ' . $v('hostName', '[host name]') . ', which stores the site\'s database; and ' . $v('emailProvider', '[email provider or "our email sender"]') . ', which delivers the emails we send you. They handle your information only on our instructions. ' . $v('transferNote', '[Say whether any of them is outside the UK and what safeguards apply.]'),
        ]];
        $out[] = ['p', 'Your report is not public. It lives at a long, random web address that cannot be guessed, so anyone you share that link with can open it. Please keep it to yourself if you want it kept private.'];
        $out[] = ['p', 'The assessment and your report use no advertising or analytics services and load no fonts or scripts from other companies, and we do not sell or share your information for marketing. Your report may link to shops or other websites; when you follow a link, that website\'s own policy applies.'];

        // ---- Saving a quiz --------------------------------------------------
        if ($f['saveOn']) {
            $days = (int) $f['draftDays'];
            $out[] = ['h', 'Saving your quiz to finish later'];
            $out[] = ['p', 'If you stop part-way through, your answers so far are saved on this website for ' . $days . ' days after your last visit, so you can carry on later. We start saving only after you have ticked the consent boxes on the About You page, and only if you reach that page.'];
            $out[] = ['p', 'How it works:'];

            $saving = [
                'Your answers are stored on our server, not in your browser. Your browser keeps one small cookie, called yourpwr_draft, that holds a random code. We store only a scrambled form of that code, so the saved answers cannot be found from the code alone.',
                'You can ask us to email you a link that opens your saved answers on any device, or copy the link yourself. Anyone who has the link can open your saved answers, so please do not share it.',
                'Your saved answers are deleted when your report is made, when you choose to start again, ' . ($f['deleteOn'] ? 'when you use the "delete your saved answers" link on the quiz page or in the emails we send, ' : '') . ($f['cleanupOn'] ? 'or automatically after ' . $days . ' days without a visit, whichever comes first.' : 'or when we delete them.'),
            ];

            if ($f['remindersOn']) {
                $saving[] = 'If you ticked the optional reminder box, we send one email about two days before your saved answers would be deleted, with a link to carry on. Nothing else is sent about a saved quiz.';
            }

            $out[] = ['ul', $saving];
            $out[] = ['p', 'If you do not want anything saved, simply finish the quiz in one go or close it before the About You page.'];
        }

        // ---- Emails ---------------------------------------------------------
        if ($f['remindersOn'] || $f['weeklyOn']) {
            $out[] = ['h', $emailHeading];
            $out[] = ['p', 'We send these only if you ask for them. ' . ($f['saveOn'] ? 'Your report email, and the email with a link to your saved answers if you request it, are' : 'Your report email is') . ' not marketing and ' . ($f['saveOn'] ? 'are' : 'is') . ' sent whether or not you tick anything.'];

            if ($f['remindersOn']) {
                $kinds = [];

                if ($f['saveOn']) {
                    $kinds[] = 'a nudge to finish your assessment, about two days before your saved answers are deleted (only if you leave the quiz part-way)';
                }

                $kinds[] = ('a nudge to book time with your ' . YourPWR_Advisor_Title::get() . ', about three days after your report is made');
                $retake = $gate('retakeOn', 'a prompt to retake the quiz, about ten weeks after your report is made', 'if retake prompts are on for your advisors');

                if ($retake !== null) {
                    $kinds[] = $retake;
                }


                $out[] = ['p', '**Reminder emails.** On the About You page there is an optional box, unticked, that says exactly which reminders you would get and who they are from. If you tick it, we may send up to ' . (['one', 'two', 'three'][count($kinds) - 1] ?? 'a few') . ' ' . (count($kinds) === 1 ? 'email' : 'emails') . ' over the following months' . (count($kinds) === 1 ? ':' : ', one of each kind:')];
                $out[] = ['ul', $kinds];
                $out[] = ['p', 'They come from ' . (($f['reminderFromAdvisor'] ?? null) === true ? ('your ' . YourPWR_Advisor_Title::get() . ', sent through ') . $biz : (($f['reminderFromAdvisor'] ?? null) === false ? $biz : '[advisor name, if any, and] ' . $biz)) . ', and replies go to your advisor. Every one of them has a link at the bottom that stops all of these reminders at once, with no login and no questions. Stopping them does not delete your report.'];
            }

            if ($f['weeklyOn']) {
                $sender = $f['senderName'] !== '' || $f['senderAddress'] !== ''
                    ? trim($f['senderName'] . ($f['senderName'] !== '' && $f['senderAddress'] !== '' ? ', ' : '') . $f['senderAddress'])
                    : '[sender business name and postal address]';
                $out[] = ['p', '**Weekly food highlight email.** Separately, your report offers an optional weekly email from your advisor. If you sign up we keep your name, email address and your advisor\'s name so we can send it. Each email has an unsubscribe link, and a tiny invisible image that tells us whether the email was opened. If you unsubscribe we stop sending. We then keep your name, email address and the record of when you signed up for ' . (int) $f['weeklyDays'] . ' days, so that you are not signed up again by mistake and so that we can answer a complaint, and then delete them. The emails are sent by ' . $sender . '.'];
            }
        }

        // ---- Digital business cards ----------------------------------------
        $cardText = $gate('cardsOn', (YourPWR_Advisor_Title::aCap() . ' can have a page of their own, opened from a QR code or a link, that shows the details they have chosen to show and lets you save them to your phone\'s contacts. The page sets no cookies and uses no analytics. We count only how many times a card was opened (from a QR code or from a link) and how many times it was saved, as totals with no information about you.'), 'Include this section if your advisors use the digital business card.');

        if ($cardText !== null) {
            $out[] = ['h', 'Digital business cards'];
            $out[] = ['p', $cardText];
            $out[] = ['p', 'If you use "Share your details", you give your name and an email address or a phone number (the card says which it needs), and may add the other one, a company, a job title, a message and, if the advisor asks, what you are interested in. Two separate boxes appear: one, which you must tick to send anything, agrees to share these details with that advisor so they can get in touch; the other, unticked, agrees to emails from them. We keep what you typed, which box you ticked and the wording you saw, and your advisor can see it and add private notes and a status. To stop the form being misused we keep a scrambled code made from your connection address for one hour, which cannot be turned back into the address, and we limit how many forms one connection or one card can send in a day. We email your advisor to tell them; we do not email you. Ask us or your advisor to delete your details at any time.'];
        }

        // ---- Guides by email -------------------------------------------------
        $guideKeep = $f['cleanupOn']
            ? 'we delete your details ' . (int) $f['weeklyDays'] . ' days after you asked, and the link in your email stops working then'
            : 'we keep your details until we delete them';
        $guideText = $gate('guidesOn', 'After a short quiz (a "taster"), you can ask for a guide by email. We do not save your quiz answers. To send the guide we keep your email address, your first name if you gave one, which tips and food ideas matched your answers, any "worth mentioning to your GP" note shown on your results, your result band (such as "Room to improve"), the date, which advisor\'s link you came through if any, and which boxes you ticked and the wording you saw. Two separate boxes appear: one, which you must tick to be sent the guide; the other, unticked, agrees to hear from your advisor or us about wellness. The email has a private link to open the guide, stop any further contact or delete your details. We tell the website\'s owner when someone asks for a guide. Your advisor is told, and sees your first name, email address and which guide you asked for, only if you ticked the second box. If you did not tick it, ' . $guideKeep . '. You can ask us or your advisor to delete your details at any time.', 'Include this section if your quizzes offer a guide by email.');

        if ($guideText !== null) {
            $out[] = ['h', 'Guides by email'];
            $out[] = ['p', $guideText];
        }

        // ---- Intake forms (Pro) -----------------------------------------------

        // ---- Contact lists kept by advisors ---------------------------------
        $contactText = $gate('contactsOn', (YourPWR_Advisor_Title::aCap() . ' can also keep people in a contact list on this website: people they type in themselves, people they add from a prospect or a guide sign-up, and people they bring in from a spreadsheet or a phone-book file. Only a name and email address (and a phone number if one was given) are copied from a prospect or guide sign-up, never the answers to a quiz. The advisor can add tags, a status, dated notes about each person, which only they can see. The advisor can also move each person along stages they name (a pipeline). People added or imported by an advisor have not agreed to anything through this website, and are never counted as agreeing to emails. The advisor is responsible for having a proper reason to hold their details and to contact them. Ask us or your advisor to delete your details at any time.'), 'Include this section if your advisors use the Contacts tab.');

        if ($contactText !== null && ($f['proPlan'] ?? null) === true) {
            // A finished page for a Pro site says what the site does, not "if your site has the Pro plan".
            $contactText = str_replace([' and, if your site has the Pro plan,', ', and on the Pro plan the website'], [' and', ', and the website'], $contactText);
        }

        if ($contactText !== null) {
            $out[] = ['h', ('Contact lists kept by ' . YourPWR_Advisor_Title::plural())];
            $out[] = ['p', $contactText];
        }

        // ---- Feedback --------------------------------------------------------

        // ---- Everything else on the website -------------------------------------
        $siteText = $gate('siteWide', 'Outside the assessment, depending on how you use this website, we may also collect your email address and what you write when you sign up to something, get in touch or leave feedback, and technical and usage information collected automatically when you browse the website (see "Cookies and similar technologies" below).', 'Include this section if it matches your website, and edit it to say what your website really does.');

        if ($siteText !== null) {
            $out[] = ['h', 'Other information on this website'];
            $out[] = ['p', $siteText];
            $out[] = ['p', 'We use this for marketing and promotional communications, for collecting and displaying customer testimonials and feedback, and for protecting our website and services from misuse. We rely on your consent for marketing communications, which you can withdraw at any time, and on our legitimate interests for protecting the website and improving our services.'];
            $out[] = ['p', 'We may share this information (never your assessment answers, your report or your health information, which are not shared this way) with advertising and marketing service providers, to run and measure our marketing, and with analytics providers, to understand how our website is used. We may also disclose personal information where the law requires it, or to establish, exercise or defend our legal rights.'];
            $out[] = ['p', 'We keep general account and marketing information for between 90 days and 2 years after an account becomes idle, depending on the type of information and why we hold it. We may keep anonymised or aggregated information, which no longer identifies you, indefinitely.'];
        }

        // ---- Retention ------------------------------------------------------
        $out[] = ['h', 'How long we keep things'];
        $out[] = ['p', $f['cleanupOn']
            ? 'We delete personal information automatically once it is no longer needed' . ($f['deleteOn'] ? ', and you can delete it sooner yourself.' : '.')
            : 'We keep personal information until we delete it' . ($f['deleteOn'] ? ', and you can delete it sooner yourself.' : '.')];

        $reportHow = $f['cleanupOn'] ? (int) $f['reportDays'] . ' days after it was made' : 'Until we delete it';
        $reportThen = $f['cleanupOn'] ? 'Deleted automatically, all together' : 'Deleted by us, all together';
        $rows = [
            ['Your report, with the answers, contact details, your advisor\'s record of you and your progress snapshot', $reportHow, $reportThen],
        ];

        if ($f['saveOn']) {
            $rows[] = ['A saved, unfinished quiz', $f['cleanupOn'] ? (int) $f['draftDays'] . ' days after your last visit' : 'Until we delete it', $f['cleanupOn'] ? 'Deleted automatically, or sooner when your report is made' : 'Deleted when your report is made, or by us'];
        }

        if (($cardLabel = $gate('cardsOn', 'Details you shared on an advisor\'s card, with the advisor\'s notes and status', 'If your advisors use the business card')) !== null) {
            $rows[] = [$cardLabel, 'Until you or the advisor delete them, or the advisor\'s account is removed', 'Deleted by the advisor, or by us when you ask. Not removed by the automatic clean-up of reports'];
        }

        if (($guideLabel = $gate('guidesOn', 'Guide request (email address, first name, tips matched, band, advisor)', 'If your quizzes offer a guide by email')) !== null) {
            $rows[] = [
                $guideLabel,
                $f['cleanupOn'] ? 'If you did not agree to hear from your advisor: ' . (int) $f['weeklyDays'] . ' days after you asked. If you did: until you or the advisor delete it' : 'Until we delete it',
                $f['cleanupOn'] ? 'Deleted automatically, or when you use the link in your email' : 'Deleted by us, or when you use the link in your email',
            ];
        }


        $rows[] = ['The record of what you agreed to', 'As long as the report or saved quiz it belongs to', 'Deleted with it'];
        $rows[] = ['The list of consent wordings we have used', 'Kept', 'Contains no personal information'];
        $rows[] = ['Anonymous counts, such as how many assessments were started', 'Kept', 'Contain nothing that identifies you'];

        if ($f['weeklyOn']) {
            $rows[] = [
                'Weekly email sign-up (name, email address, your advisor)',
                'While you are subscribed, then ' . ($f['cleanupOn'] ? (int) $f['weeklyDays'] . ' days after you unsubscribe' : 'until we delete it'),
                $f['cleanupOn'] ? 'Deleted automatically' : 'Deleted by us',
            ];
        }

        $out[] = ['table', ['What', 'How long', 'Then'], $rows];
        $out[] = ['p', ('Emails already sent to you, and copies your ' . YourPWR_Advisor_Title::get() . ' holds outside this website, are not removed by these deletions. Our web host\'s routine backups keep copies for up to ') . $v('backupDays', '[number]') . ' days, after which they are replaced.'];

        // ---- Rights ---------------------------------------------------------
        $out[] = ['h', $f['deleteOn'] ? 'Your rights, including deleting your own details' : 'Your rights'];

        if ($f['deleteOn']) {
            $links = 'The bottom of your report has a "Delete this report and my details" link, ' . ($f['saveOn'] ? 'the quiz page has a "delete your saved answers" link while you have saved answers, ' : '') . 'and the emails we send about them carry the same links.';
            $out[] = ['p', 'You can delete your own information without asking us. ' . $links . ' Each link first shows what will be deleted and asks you to confirm, and nothing is deleted until you do.'];
        }

        $out[] = ['p', 'You also have the right to:'];
        $out[] = ['ul', [
            'ask for a copy of the information we hold about you',
            'have anything wrong corrected',
            'have your information deleted',
            'ask us to restrict how we use it, or to give it to you in a form you can move elsewhere',
            'withdraw your consent at any time, as described above',
        ]];
        $out[] = ['p', 'To use any of these, email ' . $privacyEmail . ' or write to ' . $postal . (', and tell us the email address you used. We will reply within one month. Your ' . YourPWR_Advisor_Title::get() . ' can pass a request on to us if you prefer to ask them.')];
        $out[] = ['p', 'If you are unhappy with how we have handled your information, you can complain to the Information Commissioner\'s Office at ico.org.uk. We would be glad to put things right first.'];

        // ---- Cookies --------------------------------------------------------
        $out[] = ['h', 'Cookies and similar technologies'];
        $out[] = ['p', 'The assessment and your report use only what they need to work. They set no advertising, analytics or tracking cookies.'];

        $cookies = [
            ['yourpwr_sid', 'Holds a random code that keeps your answers together while you move between quiz pages. The answers themselves stay on the website\'s server', 'Until you close your browser', 'Cookie'],
        ];

        if ($f['saveOn']) {
            $cookies[] = ['yourpwr_draft', 'Holds a random code that finds your saved quiz. Set only after you tick the consent boxes', (int) $f['draftDays'] . ' days after your last visit', 'Cookie, sent only to this website\'s assessment pages'];
        }

        $cookies[] = ['pwbReportTheme', 'Remembers the light or dark colours you chose for your report', 'Until you clear your browser\'s site data', 'Browser storage on your device'];
        $cookies[] = ['Action plan ticks', 'Remember the steps you have ticked on your action plan', 'Until you clear your browser\'s site data', 'Browser storage on your device; not sent to us'];

        if ($f['alertsOn']) {
            $cookies[] = ['Report visit marker', 'Stops your advisor being told about more than one visit per browser session', 'Until you close the tab', 'Browser storage on your device'];
        }

        $out[] = ['table', ['Name', 'What it does', 'How long', 'Where it lives'], $cookies];
        $out[] = ['p', 'The foods you tick or swap in your ten-food plan are saved with your report on our server, so they are there when you come back.'];
        $out[] = ['p', 'Our website may set other cookies that are not part of the assessment; see ' . $cookieUrl . '.'];

        // ---- Age ------------------------------------------------------------
        $out[] = ['h', 'Age: 18 or over only'];
        $out[] = ['p', 'The assessment is for adults. Before you can continue you must tick the box saying you are 18 or over (the same box as agreeing to the Terms and Conditions) and give your year of birth. If your year of birth shows you are under 18, we stop, clear what you entered, and do not save it or make a report. The assessment is not designed for children, and we do not knowingly collect information from anyone under 18. If you believe a child has used it, tell us at ' . $privacyEmail . ' and we will delete what we hold.'];

        // ---- Not medical advice ---------------------------------------------
        $out[] = ['h', 'Wellness guidance, not medical advice'];
        $out[] = ['p', ('The assessment and your report give general wellness and nutrition guidance. They do not diagnose, treat or replace advice from your GP or another qualified healthcare professional. Where your answers suggest something worth mentioning to your GP, your report says so. ' . YourPWR_Advisor_Title::plural() . ' do not use what you tell us to diagnose or treat you.')];

        $out[] = ['h', 'Keeping your information secure'];
        $out[] = ['p', 'We use reasonable technical and organisational measures to protect the personal information we hold from loss, misuse and unauthorised access or change. No method of transmission or storage is completely secure, so we cannot guarantee absolute security, and anything you send us is at your own risk.'];

        $out[] = ['h', 'Links to other websites'];
        $out[] = ['p', 'Our website may link to websites we do not run. This policy does not cover them, and we are not responsible for their content or how they handle your information. Please read the privacy policy of every website you visit.'];

        $notice = $v('noticeDays', '');
        $out[] = ['h', 'Changes to this policy'];
        $out[] = ['p', 'We may update this policy from time to time. Where we make a material change, we will give ' . ($notice !== '' ? 'at least ' . $notice . ' days\' notice before it takes effect' : '[say how much notice you give] before it takes effect') . '.'];

        return $out;
    }

    /**
     * What to check before publishing, as short items. Shown on the page, not
     * in the download.
     *
     * @return list<array{0: string, 1: string}> bold lead-in, then the text
     */
    public static function checklist(): array
    {
        return [
            ['Fill in the brackets.', 'Every [square bracket] is something the plugin cannot know: your privacy email address, postal address, web host, email provider, how long the host keeps backups, and your cookie policy link.'],
            ['Match the numbers.', 'The periods in the text come from the settings on the Settings tab. If you change a setting, download the text again and update your policy.'],
            ['Say who "we" is.', 'The consent box names the business responsible for the answers. If you run the assessment on your own site as a sole practitioner, that is you. If you work through another business\'s site, you need to agree who is responsible, whether you are joint controllers, and say so plainly. Ask your solicitor.'],
            ['Special category data.', 'Health answers need an explicit-consent basis, which the consent box gives. If you also keep notes on a client outside this plugin, your own policy needs to cover that separately.'],
            ['Your own copies.', 'Advisors receive an email when a prospect asks for a call, and can see the report in their account. The delete link removes the site\'s copy, not the email or anything saved elsewhere. Say how you handle those and how long you keep them.'],
            ['Requests for a copy or for deletion.', 'You are responsible for these, not your advisors. In WordPress go to Tools, Export Personal Data or Erase Personal Data, enter the email address the person used, and follow the steps. The plugin adds their reports, answers, saved quizzes, guide requests, details shared on a business card and consent records to the export, and deletes all of them on an erase. Reply within one month. Neither can reach copies outside the website, such as the email an advisor was sent, so tell the advisor too.'],
            ['Service providers and transfers.', 'List your web host and email sender, and say whether either processes data outside the UK. Check the hosting and email agreements are in place.'],
            ['Business cards.', 'People who share their details through an advisor\'s digital card are kept until the advisor or you delete them: the automatic clean-up of reports does not touch them. Anyone who gave only a phone number cannot be found by the WordPress export and erase tools, which work from an email address, so the advisor finds and deletes those from their Contacts tab when asked. Tell your advisors they are responsible for those people, for using the details only as the person agreed (the second box covers emails), and for deleting them when asked. Keep or remove the business card section in the policy text to match whether your advisors use it.'],
            ['Contact lists and imports.', 'Advisors can add people to their Contacts by hand, from a prospect or guide sign-up, or by importing a spreadsheet or phone-book file (up to 5,000 people at a time, which they can undo). Imported people are marked as imported and never count as having agreed to emails. Their tags, dated notes, tasks, stage history and the dates and names of any voice notes are included in the WordPress export and erase tools (by email address), and an advisor can also download or erase everything they hold about one person from that person\'s page; the recordings themselves are deleted by the erase tool but cannot be put in the export file. Notes, tasks and voice notes about a client can include information about their health. That is special category data: tell your advisors to record only what they need, and make sure your policy and your lawful basis cover it. These are not removed by the automatic clean-up of reports, and are deleted with the person. Tell your advisors to import only people they have a proper reason to hold, to email only people who agreed or whom they have another lawful reason to contact, and to delete people when asked. The details of an import (the uploaded rows) are removed after seven days.'],
            ['Debug logging.', 'Leave it off. When on, the log can include names and email addresses.'],
            ['Cookies.', 'The list covers the assessment only. Check it against your site\'s cookie notice and the rest of your site.'],
            ['Children and registration.', 'The assessment is for adults and checks age by a tick and year of birth, which does not prove who is using it. Consider whether a children\'s code assessment is needed, and a data protection impact assessment because the data is health information. Check whether you need to pay the ICO\'s data protection fee.'],
            ['Review.', 'Re-read this wording when you change a setting, and when the ICO updates its guidance.'],
        ];
    }

    /**
     * Setup checks for the top of the Policy text tab.
     *
     * @return list<array{0: string, 1: bool, 2: string}> label, ok, what to do
     */
    public static function status(): array
    {
        $missing = YourPWR_Consent::setup_missing();

        return [
            ['Business name', !isset($missing['business']), 'Enter it on the Settings tab. The quiz will not run without it.'],
            ['Privacy policy address', !isset($missing['privacy']), 'Enter it on the Settings tab. The quiz will not run without it.'],
            ['Terms and conditions address', !isset($missing['terms']), 'Enter it on the Settings tab. The quiz will not run without it.'],
            ['Automatic clean-up', YourPWR_Retention::enabled(), 'It is off, so the retention periods in this text say "until we delete it". Switch it on in the Settings tab to match the usual promise.'],
        ];
    }

    // ------------------------------------------------------------------
    // Output
    // ------------------------------------------------------------------

    /** The wording as HTML to put inside a page: headings, paragraphs, lists and tables. */
    public static function to_fragment_html(?array $facts = null): string
    {
        $html = '';

        foreach (self::blocks($facts) as $block) {
            switch ($block[0]) {
                case 'h':
                    $html .= '<h2>' . self::inline((string) $block[1]) . '</h2>';
                    break;
                case 'p':
                    $html .= '<p>' . self::inline((string) $block[1]) . '</p>';
                    break;
                case 'ul':
                    $html .= '<ul>';
                    foreach ((array) $block[1] as $item) {
                        $html .= '<li>' . self::inline((string) $item) . '</li>';
                    }
                    $html .= '</ul>';
                    break;
                case 'table':
                    $html .= '<table><thead><tr>';
                    foreach ((array) $block[1] as $head) {
                        $html .= '<th>' . self::inline((string) $head) . '</th>';
                    }
                    $html .= '</tr></thead><tbody>';
                    foreach ((array) $block[2] as $row) {
                        $html .= '<tr>';
                        foreach ((array) $row as $cell) {
                            $html .= '<td>' . self::inline((string) $cell) . '</td>';
                        }
                        $html .= '</tr>';
                    }
                    $html .= '</tbody></table>';
                    break;
            }
        }

        return $html;
    }

    /** A complete web page for download. */
    public static function to_html_document(?array $facts = null): string
    {
        $f = $facts ?? self::facts();
        $title = 'Privacy policy wording for ' . $f['business'];

        $page = '<!DOCTYPE html><html lang="en-GB"><head><meta charset="UTF-8"><title>' . esc_html($title) . '</title></head><body>'
            . '<h1>' . esc_html($title) . '</h1>'
            . '<p class="note">Made by the YourPWR plugin on ' . esc_html(gmdate('j F Y')) . ' from this site\'s settings. Replace everything highlighted in [square brackets] with your own details, keep or delete each section marked "Include this section if...", then use it as your whole privacy policy page. It is a starting point, not legal advice: have a solicitor or data protection adviser read your finished policy.</p>'
            . self::to_fragment_html($f)
            . '</body></html>';

        return strtr($page, self::DOCUMENT_STYLES);
    }

    /** The wording as plain text. */
    public static function to_text(?array $facts = null): string
    {
        $f = $facts ?? self::facts();
        $text = 'PRIVACY POLICY WORDING FOR ' . strtoupper((string) $f['business']) . "\n"
            . 'Made by the YourPWR plugin on ' . gmdate('j F Y') . " from this site's settings.\n"
            . "Replace everything in [square brackets] with your own details, keep or delete each section marked \"Include this section if...\", then use it as your whole privacy policy page.\n"
            . "It is a starting point, not legal advice: have a solicitor or data protection adviser read your finished policy.\n";

        foreach (self::blocks($f) as $block) {
            switch ($block[0]) {
                case 'h':
                    $text .= "\n\n" . (string) $block[1] . "\n" . str_repeat('-', strlen((string) $block[1])) . "\n";
                    break;
                case 'p':
                    $text .= "\n" . self::plain((string) $block[1]) . "\n";
                    break;
                case 'ul':
                    $text .= "\n";
                    foreach ((array) $block[1] as $item) {
                        $text .= '- ' . self::plain((string) $item) . "\n";
                    }
                    break;
                case 'table':
                    $text .= "\n";
                    $heads = (array) $block[1];
                    foreach ((array) $block[2] as $row) {
                        $row = (array) $row;
                        $parts = [];
                        foreach ($row as $i => $cell) {
                            $parts[] = ($i === 0 ? '' : ($heads[$i] ?? '') . ': ') . self::plain((string) $cell);
                        }
                        $text .= '- ' . implode('. ', $parts) . "\n";
                    }
                    break;
            }
        }

        return $text;
    }

    /**
     * One download: file name, content type and body. Public so it can be
     * checked without the admin screen.
     *
     * @return array{filename: string, mime: string, body: string}
     */
    public static function file_for(string $format, ?array $facts = null): array
    {
        $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($host)), '-');
        $base = 'privacy-policy-wording' . ($slug !== '' ? '-' . $slug : '');

        if ($format === 'txt') {
            return ['filename' => $base . '.txt', 'mime' => 'text/plain; charset=utf-8', 'body' => self::to_text($facts)];
        }

        return ['filename' => $base . '.html', 'mime' => 'text/html; charset=utf-8', 'body' => self::to_html_document($facts)];
    }

    // ------------------------------------------------------------------
    // Text helpers
    // ------------------------------------------------------------------

    /** Escapes text, then turns **bold** into <strong> and highlights [placeholders]. */
    private static function inline(string $text): string
    {
        $html = esc_html($text);
        $html = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html);

        return (string) preg_replace('/\[([^\]]+)\]/', '<mark>[$1]</mark>', $html);
    }

    private static function plain(string $text): string
    {
        return (string) preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
    }
}
