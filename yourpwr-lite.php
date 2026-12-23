<?php

/**
 * Plugin Name:       YourPWR Lite
 * Plugin URI:        https://yourpwr.co.uk/lite/
 * Description:       A personal wellness quiz and report for wellness professionals: the full adaptive quiz, a plain-English report for each client, reference guides, two games and a digital business card.
 * Version:           2.30.8
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            Pro360 Group Ltd
 * Author URI:        https://yourpwr.co.uk
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       yourpwr-lite
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// Only one copy of this plugin can run on a site: the two editions (and any
// stray second folder left by a manual upload) declare the same classes and
// constants, so loading a second copy would be a fatal "cannot redeclare"
// error that takes the whole site down. Whichever copy WordPress loads
// first wins; any later one stops here and says so in wp-admin instead.
if (defined('YOURPWR_PLUGIN_FILE')) {
    $yourpwr_duplicate_file = __FILE__;
    add_action('admin_notices', static function () use ($yourpwr_duplicate_file): void {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        printf(
            '<div class="notice notice-error"><p><strong>%s</strong> is already running from <code>%s</code>, so this second copy (<code>%s</code>) has not been loaded. Only one copy can be active at a time &mdash; deactivate and delete one of them under Plugins.</p></div>',
            esc_html('YourPWR'),
            esc_html(plugin_basename((string) constant('YOURPWR_PLUGIN_FILE'))),
            esc_html(plugin_basename($yourpwr_duplicate_file))
        );
    });

    // Lite does not run beside Pro: if Pro is the copy that is running, activating Lite is refused.
    if (strpos(plugin_basename((string) constant('YOURPWR_PLUGIN_FILE')), 'yourpwr-lite/') !== 0) {
        add_action('activate_' . plugin_basename(__FILE__), static function (): void {
            deactivate_plugins(plugin_basename(__FILE__));
            wp_die(
                esc_html('YourPWR Lite was not activated, because the full YourPWR plugin is already active and does the same job and more. Deactivate YourPWR first if you want to use Lite instead.'),
                esc_html('YourPWR Lite'),
                ['back_link' => true]
            );
        });
    }

    return;
}

define('YOURPWR_PLUGIN_FILE', __FILE__);
define('YOURPWR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('YOURPWR_PLUGIN_URL', plugin_dir_url(__FILE__));


// Read straight from the header comment above (get_file_data() is a core
// WP function, available this early) rather than a second hardcoded
// string — a literal YOURPWR_PLUGIN_VERSION constant would inevitably drift
// out of sync with the header on some future version bump.
define('YOURPWR_PLUGIN_VERSION', get_file_data(__FILE__, ['Version' => 'Version'])['Version'] ?? '');

// Everything under engine/assets/ (CSS, JS, product/pack images, factsheet
// PDFs) is served straight from the plugin's own folder — see
// yourpwr_assets_base_url() in engine/autoload.php, which every report/quiz
// template calls rather than hardcoding a path, so this is the one place
// that needs to know the plugin lives in WordPress at all.
define('YOURPWR_ASSETS_BASE_URL', YOURPWR_PLUGIN_URL . 'engine/assets');

require_once YOURPWR_PLUGIN_DIR . 'engine/autoload.php';


require_once YOURPWR_PLUGIN_DIR . 'includes/class-assets.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-rate-limit.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-request.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-edition.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-session.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-lite-support.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-guide-document.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-activator.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-report-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-progress-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-draft-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-consent-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-quiz-registry.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-taster.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-taster-lead-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-taster-guide.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-taster-guide-admin.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-mini-quizzes-admin.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-answer-whitelist.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-resume-mailer.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-draft-service.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-event-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-public-event-endpoint.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-wellness-advisor.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-settings.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-advisor-profile-form.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-logger.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-debug-log-screen.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-report-live-data.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-qr-code.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-card-vcard.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-client-word.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-pipeline.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-contact-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-card-page.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-business-card.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-report-mailer.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-lead-repository.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-clients.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-lead-features.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-lead-alerts.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-lead-endpoint.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-plan-state-endpoint.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-data-deletion.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-privacy-tools.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-privacy-policy.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-privacy-settings.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-retention.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-consent.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-screening.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-rewrite.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-guest-nonce.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-quiz-controller.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-report-renderer.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-portal-controller.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-portal-shortcodes.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-advisor-hub.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-share-posts.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-card-hub.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-contact-import.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-board-hub.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-contacts-hub.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-advisor-admin.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/trait-guide-routing.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-food-guide.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-food-reference.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-evidence-guide.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-evidence-library.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-reference-data.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-reference-pages.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-reference-render.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-methodology.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-vitamin-mineral-reference.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-admin-reports.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-dashboard-widgets.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-admin-games.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-admin-kit.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-setup-guide.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-admin-guide.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-fonts.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-changelog.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-trivia-ladder.php';
require_once YOURPWR_PLUGIN_DIR . 'includes/class-nutrient-invaders.php';

// Existing sites: move the plugin's data across from its first internal names before anything else reads it.

register_activation_hook(YOURPWR_PLUGIN_FILE, [YourPWR_Activator::class, 'activate']);
register_deactivation_hook(YOURPWR_PLUGIN_FILE, [YourPWR_Activator::class, 'deactivate']);

add_action('init', [YourPWR_Rewrite::class, 'register']);
add_filter('query_vars', [YourPWR_Rewrite::class, 'register_query_vars']);
add_action('template_redirect', [YourPWR_Rewrite::class, 'dispatch']);
YourPWR_Wellness_Advisor::register();
YourPWR_Advisor_Profile_Form::register();
YourPWR_Portal_Shortcodes::register();
YourPWR_Advisor_Hub::register();
YourPWR_Business_Card::register();
YourPWR_Card_Hub::register();
YourPWR_Contacts_Hub::register();
YourPWR_Clients::register();
YourPWR_Advisor_Admin::register();
YourPWR_Food_Guide::register();
YourPWR_Food_Reference::register();
YourPWR_Evidence_Guide::register();
YourPWR_Evidence_Library::register();
YourPWR_Reference_Pages::register();
YourPWR_Methodology::register();
YourPWR_Vitamin_Mineral_Reference::register();
YourPWR_Public_Event_Endpoint::register();
YourPWR_Lead_Endpoint::register();
YourPWR_Quiz_Controller::register();
YourPWR_Guest_Nonce::register();
YourPWR_Plan_State_Endpoint::register();
YourPWR_Retention::register();
YourPWR_Admin_Reports::register();
YourPWR_Dashboard_Widgets::register();
YourPWR_Taster_Guide_Admin::register();
YourPWR_Mini_Quizzes_Admin::register();
YourPWR_Admin_Games::register();
YourPWR_Admin_Kit::register();
YourPWR_Admin_Guide::register();
YourPWR_Settings::register();
YourPWR_Privacy_Settings::register();
YourPWR_Privacy_Tools::register();
YourPWR_Trivia_Ladder::register();
YourPWR_Nutrient_Invaders::register();
YourPWR_Debug_Log_Screen::register();
require_once YOURPWR_PLUGIN_DIR . 'includes/class-lite-upgrade.php';
YourPWR_Lite_Upgrade::register();
// One-click updates for the copy of Lite that is downloaded from yourpwr.co.uk. The build
// listed on WordPress.org leaves this out, because WordPress.org updates its own plugins.

/*
|--------------------------------------------------------------------------
| Upgrade guard
|--------------------------------------------------------------------------
| If this plugin is updated on a site (a new version shipped with a
| changed reports-table schema, for instance) without the update going
| through a fresh activate/deactivate cycle, this catches that on the next
| load and brings the table up to date — the same idea WooCommerce and
| other data-owning plugins use, since WordPress itself has no "on update"
| hook that fires reliably for a manually-uploaded plugin zip.
*/
add_action('plugins_loaded', function (): void {
    if (get_option('yourpwr_reports_db_version') !== YourPWR_Report_Repository::db_version()) {
        YourPWR_Report_Repository::install();
    }

    if (get_option('yourpwr_progress_db_version') !== YourPWR_Progress_Repository::db_version()) {
        YourPWR_Progress_Repository::install();
    }

    if (get_option('yourpwr_events_db_version') !== YourPWR_Event_Repository::db_version()) {
        YourPWR_Event_Repository::install();
    }

    if (get_option('yourpwr_leads_db_version') !== YourPWR_Lead_Repository::db_version()) {
        YourPWR_Lead_Repository::install();

        // The same update added a new URL (/yourpwr/reminders/stop/...), which only
        // works once WordPress's rewrite cache is rebuilt. 'init' priority 99
        // runs after YourPWR_Rewrite::register() so the new rule is included.
        add_action('init', static function (): void {
            flush_rewrite_rules();
        }, 99);
    }

    if (get_option('yourpwr_drafts_db_version') !== YourPWR_Draft_Repository::db_version()) {
        YourPWR_Draft_Repository::install();

        // The same update added a new URL (/yourpwr/resume/...), which only works
        // once WordPress's rewrite cache is rebuilt.
        add_action('init', static function (): void {
            flush_rewrite_rules();
        }, 99);
    }

    // The "Delete my details" pages (/yourpwr/delete/...) and the short quizzes
    // (/yourpwr/quiz/{id}/) are new URLs: rebuild WordPress's rewrite cache once
    // so they work after an update.
    // Version 3: /yourpwr/quiz/{id}/ (the Sleep Check and the other short quizzes).
    // Version 5: /yourpwr/vc/{card}/ (the advisor's digital business card).
    // Version 6: /yourpwr/vc/{card}/icon.jpg (the card's photo icon).
    // Version 7: the plugin's pages moved from /pwb/ to /yourpwr/ (Pro still answers the old address).
    // Version 8: /yourpwr/cal/{token}/calendar.ics (the follow-up calendar feed, Pro).
    // Version 9: /yourpwr/q/{code}/{quiz}/ (a short quiz named in the advisor's own address).
    // Version 10: /yourpwr/f/{form}/ (an advisor's own forms, Pro).
    if (get_option('yourpwr_rewrite_rules_version') !== '11') {
        update_option('yourpwr_rewrite_rules_version', '11');

        add_action('init', static function (): void {
            flush_rewrite_rules();
        }, 99);
    }

    if (get_option('yourpwr_contacts_db_version') !== YourPWR_Contact_Repository::db_version()) {
        YourPWR_Contact_Repository::install();
    }

    if (get_option('yourpwr_consent_db_version') !== YourPWR_Consent_Repository::db_version()) {
        YourPWR_Consent_Repository::install();
    }




    if (get_option('yourpwr_taster_leads_db_version') !== YourPWR_Taster_Lead_Repository::db_version()) {
        YourPWR_Taster_Lead_Repository::install();
    }


    // Same upgrade-guard idea for the Wellness Advisor role — a site that
    // updates this plugin's files without a fresh activate/deactivate
    // cycle (a manually-uploaded zip, see the block above) still needs the
    // role to exist before anyone can link a Wellness Advisor's account to
    // it. register_wellness_advisor_role() is idempotent either way.
    if (get_role(YourPWR_Activator::WELLNESS_ADVISOR_ROLE) === null) {
        add_role(YourPWR_Activator::WELLNESS_ADVISOR_ROLE, (YourPWR_Advisor_Title::get()), ['read' => true]);
    }
});
