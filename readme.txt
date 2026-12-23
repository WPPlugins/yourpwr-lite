=== YourPWR Lite ===
Contributors: pro360group
Tags: quiz, wellness, health, lead generation, business card
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.30.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A wellness quiz and plain-English report for wellness professionals, with a digital business card and guides. Everything stays on your site.

== Description ==

YourPWR Lite puts a personal wellness quiz in front of your clients and gives each of them a clear report, with your name and contact details on it so they know who to talk to next.

**What you get**

* The full adaptive quiz: a short profile first, then sixty-eight questions across eight sections, with a safety check built in.
* A plain-English Super Simple report for each client: a map of their results, a few click-to-open key highlights, a PWR Score, ten foods they can tick off, and a first-week action plan. It is drawn from a fixed, published method. There is no AI and no guesswork.
* A short guide for each client, opened as a page on your site.
* Your details on every report: name, contact details and a button to your website.
* Reference guides as pages on your own site: the Evidence Library, the Food & Nutrition Guide and the Vitamins & Minerals Guide.
* Two games (Trivia Ladder and Nutrient Invaders) and six short mini-quizzes that bring in new prospects.
* The Advisor Hub: new prospects and call-back requests in one place, each with their top priority.
* A digital business card for you, with a QR code, a one-tap "save to contacts" and a home-screen shortcut, plus a contact book with search, tags and notes. There is no limit on how many people it can hold.

**Your clients' information stays with you**

Quiz answers, reports and contacts are stored on your own WordPress site and are never sent to us or anyone else. You choose how long they are kept. WordPress's own export and erase tools cover data requests, and the plugin adds a privacy policy suggestion you can use.

The quiz stays switched off for visitors until you have entered your business name and the addresses of your privacy policy and terms, because it collects personal information.

**Good to know**

* Lite works for one advisor or for a whole team: add as many advisors as you need, each with their own link and prospect list.
* Lite never creates or edits user accounts. Add the person under Users > Add New as usual, then choose them on the Wellness Advisors screen to give them the advisor role. Email and password changes are made on their ordinary WordPress profile.
* Reports and guides are shown as web pages. Lite does not make PDF files.
* A "Powered by YourPWR" line on public pages is switched off by default. You can turn it on under the YourPWR settings if you would like to help others find the plugin.
* The quiz, the reports and the guides are complete pages served by the plugin, so they look the same in any theme. The Advisor Hub, the games and the reference guides are shortcodes that work in any theme and any page builder.

**What YourPWR Lite adds to your site**

* A "Wellness Advisor" user role, and a page called Advisor Hub with the [yourpwr_advisor_hub] shortcode. The page is made once, when you activate the plugin, and you can edit or move it.
* Public pages under the address /yourpwr/ on your site: the quiz, each client's report, the guides and the business card. They are served by the plugin, not stored as WordPress pages.
* Its own database tables for quiz progress, reports, contacts, notes, consent records and simple counts such as "quiz started". They are created when you activate the plugin. They stay when you deactivate or delete the plugin, so nobody's reports are lost by accident, unless you tick "Delete all YourPWR data when the plugin is deleted" under YourPWR > Settings > Privacy & advanced.
* One daily background job (WP-Cron) that tidies up: it deletes unfinished quiz drafts, and reports once they are older than your retention period (365 days unless you change it under YourPWR > Privacy, where you can also switch it off).
* Two cookies, only on visitors who take the quiz. "yourpwr_sid" holds a random code for the visit and expires after a few hours without use. "yourpwr_draft" is set only when a visitor chooses to save their quiz and come back later. Neither holds a name, an email address or any answer: the answers stay on your site, and the cookie is only a key to them. Both are HttpOnly.
* Emails sent from your own site with wp_mail(), the same way WordPress sends its own: the link a client asks for to resume a saved quiz, a client's report if they ask for it, the guide a prospect requests, messages sent through your business card, and notices to you about new prospects and call requests. Nothing is sent from any other server.
* An optional debug log, switched off by default, in a protected folder inside your uploads folder. It records what the plugin did, not what clients typed.

**Third-party code and fonts**

* QR code generator by Kazuhiko Arase, MIT licence (the licence file is in vendor/qrcode-generator). It is included in the plugin and runs on your server, so no address or code is sent to a QR service.
* The fonts Bricolage Grotesque, Literata and IBM Plex Mono, under the SIL Open Font License (the licences are in assets/fonts/licences). They are files inside the plugin, not loaded from Google or any other site.

**Privacy and outside services**

YourPWR Lite does not connect to any outside service. It makes no requests to us, to a licence or update server, to an analytics or advertising service, or to a font, image or QR code service. It does not use Gravatar for advisors without a photo. There are links to yourpwr.co.uk in the admin screens that you can click if you want to read about Pro, and an optional "Powered by YourPWR" line on public pages (off by default); following a link is the only time anything is sent, and by you.

**Looking for more?**

YourPWR Pro is a separate plugin with the Full Details report, PDF reports, all six games, follow-up tasks and webhooks. Lite is a complete tool in its own right and has no locked features and no time limit.

== Installation ==

1. Go to Plugins > Add New Plugin, search for YourPWR Lite, then press Install Now and Activate.
2. Open YourPWR in the admin menu and enter your business name and the addresses of your privacy policy and terms.
3. Add your name and contact details as the advisor (the checklist on YourPWR > Home walks you through it).
4. Copy your assessment link from YourPWR > Home, then open it and take the quiz yourself to see what your clients will see. To show the link or a QR code on a page of your site, add the shortcode [yourpwr_prospect_url] or [yourpwr_prospect_qr].

== Frequently Asked Questions ==

= Is it really free? =

Yes. There is no card, no licence key and no time limit.

= Does it send anything to you? =

No. Lite makes no requests to us or to any other service. Fonts and every other file are included in the plugin.

= Does it use cookies? =

Yes, two, and only for people taking the quiz: a visit code that expires after a few hours, and a saved-quiz code that is set only if the visitor asks to save and come back later. Neither contains personal details. Because the quiz asks for consent before it collects anything, and the cookies are needed to make the quiz work, check what your own cookie notice needs to say about them.

= Where is my clients' information kept? =

On your own WordPress site, in its database. You decide how long it is kept.

= Does it work with my theme? =

Yes. The quiz, report and guides are complete pages the plugin serves itself under /yourpwr/ on your site, so your theme does not change how they look. The Advisor Hub, games and reference guides are shortcodes that work in any theme and any page builder.

= Has a nutritionist or dietitian reviewed the wording? =

Not yet. A registered nutritionist or dietitian has not yet reviewed the wording or the method, and the "How your PWR Score works" page in the plugin says so openly. Until that review is done, please treat YourPWR as general food and wellbeing guidance, not professional advice. The reviewer's name and the date will be added to that page when the review is complete.

= Can I move to Pro later? =

Yes. Pro is a separate plugin from yourpwr.co.uk. It picks up the same settings, advisor and prospects, so nothing is lost.

= Which PHP version do I need? =

PHP 8.1 or newer.

== Screenshots ==

1. A client's report, with body-system priorities and the PWR Score.
2. The Advisor Hub: new prospects and call-back requests in one place.
3. The digital business card, with a QR code and a one-tap "save to contacts".
4. The quiz your clients take: sixty-eight questions across eight sections.

== Changelog ==

= 2.30.8 =
* First release of YourPWR Lite on WordPress.org.

== Upgrade Notice ==

= 2.30.8 =
First release of YourPWR Lite.
