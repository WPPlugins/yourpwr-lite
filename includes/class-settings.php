<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Site-wide YourPWR settings — deliberately its own small screen
 * (rather than folding this into the Consultants CPT or the Reports list)
 * because this is the start of a set of options that will eventually
 * distinguish a "basic" install from a "pro" one (Simon's own framing): for
 * now every option here is available to everyone, but the shape — one
 * option per row, each with a plain on/off or dropdown control — is built
 * to grow rather than to be reworked later.
 *
 * Filed under Settings (manage_options) rather than under the Consultants
 * menu (edit_posts) — a consultant who can add/edit other consultants
 * shouldn't necessarily also control what every report on the site shows.
 */
class YourPWR_Settings
{
    public const OPTION_INCLUDE_PRODUCTS = 'yourpwr_include_products';
    public const OPTION_DEFAULT_DETAIL_LEVEL = 'yourpwr_default_detail_level';
    /** Which view of the results map a report opens on: 'wheel' (the default) or 'graph'. */
    public const OPTION_DEFAULT_MAP_VIEW = 'yourpwr_default_map_view';

    /** What a report opens in when nothing has been chosen (no visitor question, advisor or site setting). */
    public const DETAIL_LEVEL_FALLBACK = 'supersimple';
    public const OPTION_ENABLE_LOGGING = 'yourpwr_enable_logging';
    /** Read by uninstall.php (which runs without this class), so keep the name in step. */
    public const OPTION_DELETE_ON_UNINSTALL = 'yourpwr_delete_data_on_uninstall';
    public const OPTION_FOOD_REFERENCE_URL = 'yourpwr_food_reference_url';
    public const OPTION_EVIDENCE_LIBRARY_URL = 'yourpwr_evidence_library_url';
    public const OPTION_EVIDENCE_ENTRY_PAGES = 'yourpwr_evidence_entry_pages';
    public const OPTION_REFERENCE_PAGES = 'yourpwr_reference_pages_on';
    public const OPTION_EVIDENCE_METHOD_URL = 'yourpwr_evidence_method_url';
    public const OPTION_EVIDENCE_FEEDBACK = 'yourpwr_evidence_feedback';
    public const OPTION_VITAMIN_MINERAL_REFERENCE_URL = 'yourpwr_vitamin_mineral_reference_url';
    public const OPTION_OPTIONS_SECTION_ENABLED = 'yourpwr_options_section_enabled';
    public const OPTION_OPTIONS_SECTION_HEADLINE = 'yourpwr_options_section_headline';
    public const OPTION_OPTIONS_SECTION_BODY = 'yourpwr_options_section_body';
    public const OPTION_DEFAULT_ADVISOR = 'yourpwr_default_advisor';
    public const OPTION_REQUEST_CALL_ENABLED = 'yourpwr_request_call_enabled';
    public const OPTION_SAVE_RESUME_ENABLED = 'yourpwr_save_resume_enabled';
    public const OPTIONS_SECTION_DEFAULT_HEADLINE = 'Making sense of your options';





    /** The wording shown for the options section until the site writes its own. */
    public static function options_section_default_body(): string
    {
        return 'There is a lot of wellness advice out there, and much of it is confusing or conflicting. Whatever you are thinking of changing or adding to your routine, it helps to talk it through with someone who can look at your results with you. ' . YourPWR_Advisor_Title::yourCap() . ' can help you work out what makes sense for you, and what to be careful of.';
    }

    private const CAPABILITY = 'manage_options';
    private const NONCE_ACTION = 'yourpwr_settings_save';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'YourPWR Settings',
            'Settings',
            self::CAPABILITY,
            'yourpwr-settings',
            [self::class, 'render']
        );
    }

    /**
     * Whether the products/packs recommendation content (the dashboard's
     * top product strip, its optional program card, and the "Recommended
     * Products" section further down) should appear anywhere a report is
     * shown or generated — the web report, the emailed PDF, and the
     * follow-up emails alike.
     *
     * A consultant's own choice (see YourPWR_Wellness_Advisor's
     * 'yourpwr_products_override' meta — "Site default" / "Always show" /
     * "Never show") always wins when they've set one, since Simon's own
     * framing is that some consultants will want recommendations and some
     * won't. This site-wide option is what a consultant left on "Site
     * default" gets, and it's also the only thing that applies to a report
     * with no consultant at all (the bare /yourpwr/quiz/ link) — there's no
     * per-consultant override to consult in that case.
     *
     * @param array<string, mixed>|null $consultant
     */
    public static function products_enabled(?array $consultant = null): bool
    {
        // The generic edition has no products at all (see YourPWR_Edition), so
        // no site setting or advisor override can switch them on. Also
        // strips any product data a report stored by an older build carries.
        if (!YourPWR_Edition::has_products()) {
            return false;
        }

        $override = $consultant['productsOverride'] ?? '';

        if ($override === '1' || $override === '0') {
            return $override === '1';
        }

        return get_option(self::OPTION_INCLUDE_PRODUCTS, '1') === '1';
    }

    /**
     * Strips product/pack recommendation content out of a report data
     * array when this report's consultant (or, absent an override, the
     * site-wide default above) has products turned off — called at every
     * point a report actually gets rendered (the web report, the PDF)
     * rather than baked into the stored/frozen report itself, so a change
     * — flipping the site default, or a single consultant's own override —
     * takes effect on every matching report immediately, old and new
     * alike, consistent with how price/shop-link/image are already
     * re-resolved live on every view rather than frozen at generation time
     * (see YourPWR_Report_Live_Data's own docblock). Reads the consultant
     * straight off $reportData['consultant'] — already attached there by
     * the time this runs, at both call sites (the report page, the PDF).
     *
     * @param array<string, mixed> $reportData
     * @return array<string, mixed>
     */
    public static function apply_product_visibility(array $reportData): array
    {
        if (self::products_enabled($reportData['consultant'] ?? null)) {
            return $reportData;
        }

        unset($reportData['products']);

        if (isset($reportData['dashboard']) && is_array($reportData['dashboard'])) {
            unset($reportData['dashboard']['topProduct'], $reportData['dashboard']['recommendedPack']);
        }

        return $reportData;
    }

    /**
     * The report's starting "Highlights only" / "Full detail" state — a
     * live, client-side toggle a prospect can flip for themselves once
     * they're looking at the report (see ReportBuilder), so this only
     * ever decides where that toggle opens, never what it can be changed
     * to. Same tri-state pattern as products_enabled() above: a
     * consultant's own choice ('yourpwr_detail_level_override' — "Site
     * default" / "Highlights" / "Detailed") always wins when they've set
     * one, and this site-wide option is the fallback for a consultant
     * left on "Site default" and for a report with no consultant at all.
     *
     * Third value 'supersimple' added 29 Sep 2026 (Simon's call) alongside
     * 'highlights'/'detailed' — same tri-state precedence, just one more
     * option at both the consultant-override and site-default levels. See
     * DashboardSection::renderSuperSimple() for what this mode shows.
     *
     * @param array<string, mixed>|null $consultant
     */
    /**
     * "Top Highlights" was taken out (Simon's call, 28 Oct 2026): the report has
     * two views, Super Simple and Full Details. A site, advisor or report that
     * still has the old value saved opens in Super Simple, the nearer of the two.
     */
    public static function normalise_detail_level($level): string
    {
        $level = (string) $level;

        if ($level === 'highlights') {
            return 'supersimple';
        }

        return in_array($level, ['detailed', 'supersimple'], true) ? $level : '';
    }

    /** The site's chosen starting view for the results map: 'wheel' or 'graph'. */
    public static function map_view_default(): string
    {
        return get_option(self::OPTION_DEFAULT_MAP_VIEW, 'wheel') === 'graph' ? 'graph' : 'wheel';
    }

    public static function detail_level_default(?array $consultant = null): string
    {
        return 'supersimple';
    }

    /**
     * The report's ACTUAL starting detail level, for a specific report —
     * built on top of detail_level_default() above rather than replacing
     * it. Since 26 Sep 2026 the visitor themselves is asked "give me
     * everything" vs "highlights only" right at quiz start (profile field
     * PF021 — see ReportDataBuilder::build(), which freezes their answer
     * onto $reportData['reportStyle']), and Simon's call is that their own
     * choice should win over a consultant's or the site's own default,
     * not just decide where a toggle they can still flip starts.
     *
     * A report generated before this field existed simply has no
     * 'reportStyle' at all, so this falls back to the exact same
     * consultant-override-then-site-default chain detail_level_default()
     * already provided — nothing about an old report's behaviour changes.
     *
     * Used for both live decisions this now drives: which state the web
     * report opens in (see YourPWR_Report_Renderer), and which of YourPWR_Pdf_Renderer's
     * two PDF layouts actually gets built (a 'supersimple' reportStyle
     * falls through to the full PDF here, same as a 'supersimple' site/
     * consultant default already does — there's no dedicated Super Simple
     * PDF layout, since a static page can't offer its click-to-zoom map or
     * click-to-expand cards anyway).
     *
     * PF021 itself now defaults to 'supersimple' (Simon's call, 29 Sep
     * 2026 — see profile-fields.json and QuestionRenderer's own single_select
     * 'default' handling), so most visitors will freeze exactly that value
     * onto their report unless they actively pick something else.
     *
     * @param array<string, mixed> $reportData
     */
    public static function effective_detail_level(array $reportData): string
    {
        $stored = $reportData['reportStyle'] ?? null;

        if (self::normalise_detail_level($stored) !== '') {
            return self::normalise_detail_level($stored);
        }

        return self::detail_level_default($reportData['consultant'] ?? null);
    }



    /**
     * The "Making sense of your options" section under Top Priority Foods
     * (7 Oct 2026): a short, deliberately generic message, the same for every
     * person, that points to the Wellness Advisor. It never names a product,
     * supplement or nutrient. Off by default (some sites, such as ones with
     * compliance rules, don't want it); on a Pro site each advisor can also
     * switch it off for their own prospects. See Components\\OptionsCard.
     */
    public static function options_section_enabled(): bool
    {
        return get_option(self::OPTION_OPTIONS_SECTION_ENABLED, '0') === '1';
    }




    public static function request_call_enabled(): bool
    {
        return get_option(self::OPTION_REQUEST_CALL_ENABLED, '1') === '1';
    }

    /**
     * Save-and-resume for the quiz (see YourPWR_Draft_Service). Off by default
     * until the age check, consent record and automatic clean-up are in; the
     * default becomes on once they are.
     */
    public static function save_resume_enabled(): bool
    {
        return get_option(self::OPTION_SAVE_RESUME_ENABLED, '0') === '1';
    }

    /**
     * What the "Making sense of your options" card shows for a report whose
     * advisor is $consultant, or null for no card: no advisor, the site switch
     * is off, or the advisor opted out. One place so the web report and the PDF agree.
     *
     * @return array<string, string>|null
     */
    public static function options_section_for(?array $consultant): ?array
    {
        if ($consultant === null || !self::options_section_enabled() || !empty($consultant['optionsHide'])) {
            return null;
        }

        $section = self::options_section_content();

        return $section;
    }

    /** @return array{headline: string, body: string} site-wide wording, defaulted when blank */
    public static function options_section_content(): array
    {
        $headline = trim((string) get_option(self::OPTION_OPTIONS_SECTION_HEADLINE, ''));
        $body = trim((string) get_option(self::OPTION_OPTIONS_SECTION_BODY, ''));

        return [
            'headline' => $headline !== '' ? $headline : self::OPTIONS_SECTION_DEFAULT_HEADLINE,
            'body' => $body !== '' ? $body : self::options_section_default_body(),
        ];
    }

    /**
     * The URL of the standalone [yourpwr_food_reference] page (see
     * YourPWR_Food_Reference) — a plain WordPress option rather than
     * anything hardcoded, since Simon creates that page himself (any
     * slug he likes) and pastes its URL in here once. Reports only show
     * the "Explore the full Food Reference" link (see ReportBuilder)
     * when this is actually set, so nothing broken shows up before he's
     * created that page.
     */
    public static function food_reference_url(): string
    {
        return trim((string) get_option(self::OPTION_FOOD_REFERENCE_URL, ''));
    }

    /**
     * The URL of the standalone [yourpwr_evidence_library] page (see
     * YourPWR_Evidence_Library) — same pattern as food_reference_url() above:
     * Simon creates the page himself and pastes its URL in here once.
     * Reports only show the "Explore the Evidence Library" link (see
     * ReportBuilder) once this is actually set.
     */
    public static function evidence_library_url(): string
    {
        return trim((string) get_option(self::OPTION_EVIDENCE_LIBRARY_URL, ''));
    }

    /**
     * Whether every entry in the Evidence Library gets a page of its own
     * (Nov 2026), on top of the body-system pages. On by default; the switch
     * is for a site owner who would rather keep the library to the
     * body-system pages. See YourPWR_Evidence_Guide.
     */
    public static function evidence_entry_pages_enabled(): bool
    {
        return get_option(self::OPTION_EVIDENCE_ENTRY_PAGES, '1') === '1';
    }

    /**
     * Whether the body-system, pathway and compound pages (/body-systems/, /pathways/, /compounds/) are
     * switched on. On by default, in Lite and Pro; see YourPWR_Reference_Pages.
     */
    public static function reference_pages_enabled(): bool
    {
        return get_option(self::OPTION_REFERENCE_PAGES, '1') === '1';
    }


    /** The page that explains how the research strength is rated (the [yourpwr_methodology] page), or ''. */
    public static function evidence_method_url(): string
    {
        return trim((string) get_option(self::OPTION_EVIDENCE_METHOD_URL, ''));
    }

    /**
     * Where "Spot an error? Tell us" on an evidence page goes: an email address or a page
     * address typed in Settings. Returns a ready link target, or '' when none is set (the
     * link is then left out). An email address gets the page's name as its subject.
     */
    public static function evidence_feedback_link(string $entryName = ''): string
    {
        $to = trim((string) get_option(self::OPTION_EVIDENCE_FEEDBACK, ''));
        if ($to === '') {
            return '';
        }

        if (function_exists('is_email') && is_email($to)) {
            return 'mailto:' . $to . '?subject=' . rawurlencode('Evidence page' . ($entryName !== '' ? ': ' . $entryName : ''));
        }

        return preg_match('#^https?://#i', $to) === 1 ? $to : '';
    }

    /**
     * The address of one evidence entry's own page (for example a mechanism
     * the report is explaining), or '' when it has none: the setting is off,
     * no Evidence Library page is set, or that page has not been opened yet
     * (the page's addresses only exist once its shortcode has rendered once),
     * in which case the caller falls back to the library address itself.
     */
    public static function evidence_entry_url(string $entryId): string
    {
        if ($entryId === '' || !self::evidence_entry_pages_enabled() || !class_exists('YourPWR_Evidence_Guide')) {
            return '';
        }

        return YourPWR_Evidence_Guide::entry_url_for(self::evidence_library_url(), $entryId);
    }

    /**
     * The URL of the standalone [yourpwr_vitamin_mineral_reference] page (see
     * YourPWR_Vitamin_Mineral_Reference) — same pattern as food_reference_url()/
     * evidence_library_url() above: Simon creates the page himself and
     * pastes its URL in here once. Reports only show the "Explore the
     * Vitamin & Mineral Reference" link (see ReportBuilder) once this is
     * actually set.
     */
    public static function vitamin_mineral_reference_url(): string
    {
        return trim((string) get_option(self::OPTION_VITAMIN_MINERAL_REFERENCE_URL, ''));
    }







    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $advisorTitleNotice = '';

        if (isset($_POST['yourpwr_settings_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['yourpwr_settings_nonce'])), self::NONCE_ACTION)) {
            // The checkbox isn't rendered in the generic edition, so don't
            // let its absence overwrite the stored choice with '0'.
            if (YourPWR_Edition::has_products()) {
                $includeProducts = isset($_POST['yourpwr_include_products']) ? '1' : '0';
                update_option(self::OPTION_INCLUDE_PRODUCTS, $includeProducts);
            }

            $submittedDetailLevel = sanitize_text_field(wp_unslash($_POST['yourpwr_default_detail_level'] ?? ''));
            $defaultDetailLevel = self::normalise_detail_level($submittedDetailLevel) ?: self::DETAIL_LEVEL_FALLBACK;
            update_option(self::OPTION_DEFAULT_DETAIL_LEVEL, $defaultDetailLevel);

            update_option(self::OPTION_DEFAULT_MAP_VIEW, (sanitize_text_field(wp_unslash($_POST['yourpwr_default_map_view'] ?? '')) === 'graph') ? 'graph' : 'wheel');

            $enableLogging = isset($_POST['yourpwr_enable_logging']) ? '1' : '0';
            update_option(self::OPTION_ENABLE_LOGGING, $enableLogging);
            update_option(self::OPTION_DELETE_ON_UNINSTALL, isset($_POST['yourpwr_delete_data_on_uninstall']) ? '1' : '0');
            update_option(YourPWR_Lite_Support::OPTION_POWERED_BY, isset($_POST['yourpwr_show_powered_by']) ? '1' : '0');

            $foodReferenceUrl = trim(esc_url_raw(wp_unslash($_POST['yourpwr_food_reference_url'] ?? '')));
            update_option(self::OPTION_FOOD_REFERENCE_URL, $foodReferenceUrl);

            $evidenceLibraryUrl = trim(esc_url_raw(wp_unslash($_POST['yourpwr_evidence_library_url'] ?? '')));
            update_option(self::OPTION_EVIDENCE_LIBRARY_URL, $evidenceLibraryUrl);
            update_option(self::OPTION_EVIDENCE_ENTRY_PAGES, isset($_POST['yourpwr_evidence_entry_pages']) ? '1' : '0');
            update_option(self::OPTION_REFERENCE_PAGES, isset($_POST['yourpwr_reference_pages']) ? '1' : '0');
            update_option(self::OPTION_EVIDENCE_METHOD_URL, trim(esc_url_raw(wp_unslash($_POST['yourpwr_evidence_method_url'] ?? ''))));
            $feedbackRaw = trim(sanitize_text_field(wp_unslash($_POST['yourpwr_evidence_feedback'] ?? '')));
            update_option(self::OPTION_EVIDENCE_FEEDBACK, is_email($feedbackRaw) ? sanitize_email($feedbackRaw) : trim(esc_url_raw($feedbackRaw)));

            $vitaminMineralReferenceUrl = trim(esc_url_raw(wp_unslash($_POST['yourpwr_vitamin_mineral_reference_url'] ?? '')));
            update_option(self::OPTION_VITAMIN_MINERAL_REFERENCE_URL, $vitaminMineralReferenceUrl);


            // What the site calls its advisors (shown in reports, PDFs, emails and these screens).
            // A protected professional title (dietitian, RD, Registered Nutritionist...) is only
            // saved when the site owner ticks the box confirming they hold the qualification;
            // otherwise the previous title stays and a notice explains why.
            $newAdvisorTitle = YourPWR_Advisor_Title::sanitise(sanitize_text_field(wp_unslash($_POST['yourpwr_advisor_title'] ?? '')));
            $protectedTerm = YourPWR_Advisor_Title::protectedMatch($newAdvisorTitle);
            $titleAttested = !empty($_POST['yourpwr_advisor_title_attest']);

            if ($protectedTerm !== null && !$titleAttested) {
                $advisorTitleNotice = 'The title "' . $newAdvisorTitle . '" was not saved because it is a protected professional title (' . $protectedTerm . '). Tick the confirmation box if you hold that qualification, or choose another title such as Nutritionist or Personal Trainer.';
            } else {
                update_option(YourPWR_Advisor_Title::OPTION, $newAdvisorTitle);
                update_option(YourPWR_Advisor_Title::OPTION_ATTESTED, $protectedTerm !== null ? '1' : '0');
            }
            YourPWR_Activator::sync_role_name();

            // What the advisors call the people they look after.
            update_option(YourPWR_Client_Word::OPTION, YourPWR_Client_Word::sanitise(sanitize_text_field(wp_unslash($_POST['yourpwr_client_word'] ?? ''))));

            $submittedDefaultAdvisor = sanitize_text_field(wp_unslash($_POST['yourpwr_default_advisor'] ?? 'auto'));
            update_option(
                self::OPTION_DEFAULT_ADVISOR,
                ($submittedDefaultAdvisor === 'none' || ctype_digit($submittedDefaultAdvisor)) ? $submittedDefaultAdvisor : 'auto'
            );
            YourPWR_Taster_Guide::save_settings(YourPWR_Request::post()); // nonce verified above; save_settings() sanitises each field.
            update_option(YourPWR_Advisor_Hub::OPTION_LOCKDOWN, isset($_POST['yourpwr_hub_lockdown']) ? '1' : '0');
            update_option(YourPWR_Advisor_Hub::OPTION_WELCOME_TEXT, mb_substr(sanitize_textarea_field(wp_unslash($_POST['yourpwr_hub_welcome_text'] ?? '')), 0, YourPWR_Advisor_Hub::WELCOME_TEXT_MAX));
            $submittedHubPage = absint(wp_unslash($_POST['yourpwr_hub_page_id'] ?? 0));
            if ($submittedHubPage === 0 || (get_post_type($submittedHubPage) === 'page' && get_post_status($submittedHubPage) === 'publish')) {
                update_option(YourPWR_Advisor_Hub::OPTION_PAGE_ID, $submittedHubPage);
            }
            update_option(self::OPTION_REQUEST_CALL_ENABLED, isset($_POST['yourpwr_request_call_enabled']) ? '1' : '0');
            update_option(self::OPTION_OPTIONS_SECTION_ENABLED, isset($_POST['yourpwr_options_section_enabled']) ? '1' : '0');
            update_option(self::OPTION_OPTIONS_SECTION_HEADLINE, sanitize_text_field(wp_unslash($_POST['yourpwr_options_section_headline'] ?? '')));
            update_option(self::OPTION_OPTIONS_SECTION_BODY, sanitize_textarea_field(wp_unslash($_POST['yourpwr_options_section_body'] ?? '')));



            echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
            if ($advisorTitleNotice !== '') {
                echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html($advisorTitleNotice) . '</p></div>';
            }
        }

        $includeProducts = self::products_enabled();
        $defaultMapView = self::map_view_default();
        $defaultDetailLevel = self::normalise_detail_level(get_option(self::OPTION_DEFAULT_DETAIL_LEVEL, self::DETAIL_LEVEL_FALLBACK)) ?: self::DETAIL_LEVEL_FALLBACK;
        $enableLogging = get_option(self::OPTION_ENABLE_LOGGING, '0') === '1';
        $deleteOnUninstall = get_option(self::OPTION_DELETE_ON_UNINSTALL, '0') === '1';
        $foodReferenceUrl = self::food_reference_url();
        $evidenceLibraryUrl = self::evidence_library_url();
        $evidenceMethodUrl = self::evidence_method_url();
        $evidenceFeedback = trim((string) get_option(self::OPTION_EVIDENCE_FEEDBACK, ''));
        $vitaminMineralReferenceUrl = self::vitamin_mineral_reference_url();
        $defaultAdvisorSetting = (string) get_option(self::OPTION_DEFAULT_ADVISOR, 'auto');
        $advisorChoices = [];
        foreach (YourPWR_Wellness_Advisor::advisor_ids() as $advisorId) {
            $advisorUser = get_userdata($advisorId);
            if ($advisorUser instanceof WP_User) {
                $advisorChoices[$advisorId] = $advisorUser->display_name;
            }
        }
        $hubLockdown = YourPWR_Advisor_Hub::lockdown_enabled();
        $hubPageId = (int) get_option(YourPWR_Advisor_Hub::OPTION_PAGE_ID, 0);
        $hubWelcome = trim((string) get_option(YourPWR_Advisor_Hub::OPTION_WELCOME_TEXT, ''));
        $requestCallEnabled = self::request_call_enabled();
        $optionsEnabled = self::options_section_enabled();
        $optionsContent = [
            'headline' => trim((string) get_option(self::OPTION_OPTIONS_SECTION_HEADLINE, '')),
            'body' => trim((string) get_option(self::OPTION_OPTIONS_SECTION_BODY, '')),
        ];

        $installedVersion = YOURPWR_PLUGIN_VERSION;

        if (YourPWR_Request::get_text('yourpwr_hub') === 'created') {
            echo '<div class="notice notice-success is-dismissible"><p>The Advisor Hub page is ready: <a href="' . esc_url((string) YourPWR_Advisor_Hub::page_url()) . '">open it</a>.</p></div>';
        }

        $kit = YourPWR_Admin_Kit::class;

        $chips = [$kit::chip('Version ' . $installedVersion, 'soft')];
        $chips[] = $kit::chip('Lite', 'off');

        $kit::open_page(
            'Settings',
            'Choose how reports, emails and your advisors work. Nothing changes until you press Save.',
            'gear',
            [
                ['label' => 'Home', 'url' => $kit::home_url()],
                ['label' => 'Privacy', 'url' => admin_url('admin.php?page=' . YourPWR_Privacy_Settings::PAGE_SLUG)],
            ],
            $chips
        );

        ?>
            <form method="post" class="ypwr-form">
                <?php wp_nonce_field(self::NONCE_ACTION, 'yourpwr_settings_nonce'); ?>

                <?php
                $kit::tabs([
                    ['id' => 'advisors', 'label' => 'Advisors & hub', 'icon' => 'users'],
                    ['id' => 'reports', 'label' => 'Reports', 'icon' => 'doc'],
                    ['id' => 'emails', 'label' => 'Emails & follow-up', 'icon' => 'mail'],
                    ['id' => 'pdf', 'label' => 'PDF & branding', 'icon' => 'image'],
                    ['id' => 'advanced', 'label' => 'Privacy & advanced', 'icon' => 'shield'],
                ], 'Settings sections');
                ?>

                <?php // ================= ADVISORS & HUB ================= ?>
                <?php $kit::panel_open('advisors', 'Advisors & hub', true); ?>

                <?php $kit::card_open('What you call your advisors', 'users', 'The title people see in reports, PDFs, emails and these screens.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="yourpwr_advisor_title">Advisor title</label></th>
                            <td>
                                <input type="text" class="regular-text" name="yourpwr_advisor_title" id="yourpwr_advisor_title" maxlength="<?php echo (int) YourPWR_Advisor_Title::MAX_LENGTH; ?>" value="<?php echo esc_attr(YourPWR_Advisor_Title::get()); ?>" placeholder="<?php echo esc_attr(YourPWR_Advisor_Title::DEFAULT); ?>">
                                <p class="description">Use whatever suits you, for example Nutritionist, Personal Trainer or Life Coach. Up to <?php echo (int) YourPWR_Advisor_Title::MAX_LENGTH; ?> characters. Leave it empty to go back to <?php echo esc_html(YourPWR_Advisor_Title::DEFAULT); ?>.</p>
                                <p class="description"><label><input type="checkbox" name="yourpwr_advisor_title_attest" value="1" <?php checked(get_option(YourPWR_Advisor_Title::OPTION_ATTESTED, '0') === '1'); ?>> I confirm that I hold any professional registration or qualification this title implies. Titles such as dietitian, Registered Nutritionist, RD, RDN, RNutr and ANutr are legally protected in the UK and can only be used by people on the relevant register.</label></p>
                                <?php YourPWR_Output::html($kit::more('<p>It replaces the default title everywhere it appears: on the report ("Your Nutritionist"), in the PDF, in the emails your prospects receive, and on the admin screens. The advisor role in WordPress is renamed to match. Nothing already saved is changed, so you can switch back at any time.</p>')); ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_client_word">What you call your clients</label></th>
                            <td>
                                <input type="text" class="regular-text" name="yourpwr_client_word" id="yourpwr_client_word" list="yourpwr-client-words" maxlength="<?php echo (int) YourPWR_Client_Word::MAX_LENGTH; ?>" value="<?php echo esc_attr(YourPWR_Client_Word::get()); ?>" placeholder="<?php echo esc_attr(YourPWR_Client_Word::DEFAULT); ?>">
                                <datalist id="yourpwr-client-words"><?php foreach (YourPWR_Client_Word::PRESETS as $word): ?><option value="<?php echo esc_attr($word); ?>"></option><?php endforeach; ?></datalist>
                                <p class="description">One word, singular. For example Client, Patient, Member or Athlete. It is used in your advisors&rsquo; hub: the tab, the Make a client button, the statistics and the stage in the pipeline. A prospect is someone who has taken the quiz; a client is someone your advisor now looks after. Leave it empty to go back to <?php echo esc_html(YourPWR_Client_Word::DEFAULT); ?>.</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Who looks after your prospects', 'users', 'Choose who gets the people who take the assessment without an advisor\'s link.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="yourpwr_default_advisor">Prospects with no advisor link</label></th>
                            <td>
                                <select name="yourpwr_default_advisor" id="yourpwr_default_advisor">
                                    <option value="auto" <?php selected($defaultAdvisorSetting, 'auto'); ?>>Automatic (recommended)</option>
                                    <option value="none" <?php selected($defaultAdvisorSetting, 'none'); ?>>No advisor</option>
                                    <?php foreach ($advisorChoices as $advisorId => $advisorName): ?>
                                        <option value="<?php echo (int) $advisorId; ?>" <?php selected($defaultAdvisorSetting, (string) $advisorId); ?>><?php echo esc_html($advisorName); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Someone who visits the quiz directly, or retakes an old report, has no advisor. This picks who looks after them.</p>
                                <?php YourPWR_Output::html($kit::more(('<p>That advisor\'s contact details, call-request form and reminders go to the person, and they appear in that advisor\'s prospect list.</p><p><strong>Automatic</strong> uses the site\'s only advisor, or else the site administrator if they also hold the ' . YourPWR_Advisor_Title::get() . ' role, and otherwise nobody.</p>'))); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Advisor Hub', 'globe', 'The page your advisors log in to, with their prospects, link and profile in one place.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="yourpwr_hub_page_id">Hub page</label></th>
                            <td>
                                <?php
                                wp_dropdown_pages([
                                    'name'              => 'yourpwr_hub_page_id',
                                    'id'                => 'yourpwr_hub_page_id',
                                    'selected'          => absint($hubPageId),
                                    'show_option_none'  => '(none)',
                                    'option_none_value' => '0',
                                ]);
                                ?>
                                <?php if (YourPWR_Advisor_Hub::page_url() === null): ?>
                                    <a class="ypwr-btn is-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::recreate_url()); ?>">Create the page again</a>
                                <?php endif; ?>
                                <p class="description">Created for you when the plugin was installed. It holds the <code>[yourpwr_advisor_hub]</code> shortcode. You can rename it, move it, add it to a menu, or choose a different page that holds the shortcode.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Keep advisors out of WordPress</th>
                            <td>
                                <label for="yourpwr_hub_lockdown" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_hub_lockdown" name="yourpwr_hub_lockdown" value="1" <?php checked($hubLockdown); ?>>
                                    <span>Send advisors to the hub after they log in, hide the admin bar, and redirect wp-admin to the hub</span>
                                </label>
                                <p class="description">Only affects people whose one and only role is <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>. Administrators and anyone with another role are left alone.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_hub_welcome_text">Welcome message</label></th>
                            <td>
                                <textarea class="large-text" rows="2" name="yourpwr_hub_welcome_text" id="yourpwr_hub_welcome_text" maxlength="<?php echo (int) YourPWR_Advisor_Hub::WELCOME_TEXT_MAX; ?>" placeholder="Your prospects, your link and your profile, all in one place."><?php echo esc_textarea($hubWelcome); ?></textarea>
                                <p class="description">Shown at the top of the hub and in the welcome email to a new advisor. Optional.</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Free guides (taster sign-ups)', 'book', 'The short taster quizzes can email a visitor a guide.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <?php YourPWR_Taster_Guide::settings_row(); ?>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::panel_close(); ?>

                <?php // ================= REPORTS ================= ?>
                <?php $kit::panel_open('reports', 'Reports'); ?>



                <?php $kit::card_open('Results map', 'doc', 'Choose which view of the results map a report opens on.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="yourpwr_default_map_view">Opens on</label></th>
                            <td>
                                <select name="yourpwr_default_map_view" id="yourpwr_default_map_view">
                                    <option value="wheel" <?php selected($defaultMapView, 'wheel'); ?>>Wheel (default)</option>
                                    <option value="graph" <?php selected($defaultMapView, 'graph'); ?>>Graph</option>
                                </select>
                                <p class="description">Every report has a Wheel | Graph switch above the results map, so the reader can change it. This only sets which one they see first.</p>
                                <?php YourPWR_Output::html($kit::more('<p>The <strong>Graph</strong> shows one column for each body system, filled up to its score and banded Start here, Worth working on, Keep going and Maintain, with a card for each system underneath. It suits people who are used to a banded results chart. Everything else in the report is the same either way.</p>')); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Reference pages', 'book', 'Link every report to pages on your own site where people can browse the foods, evidence and nutrients.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="yourpwr_food_reference_url">Food Reference page</label></th>
                            <td>
                                <input type="url" class="regular-text" name="yourpwr_food_reference_url" id="yourpwr_food_reference_url" value="<?php echo esc_attr($foodReferenceUrl); ?>" placeholder="https://example.com/food-reference/">
                                <p class="description">Add a page with <code>[yourpwr_food_reference]</code> on it, then paste its address here. Reports then show an &ldquo;Explore the full Food Reference&rdquo; link. Leave blank to hide it.</p>
                                <?php YourPWR_Output::html($kit::more('<p>The shortcode shows a searchable, clickable list of every food in the database.</p>')); ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_evidence_library_url">Evidence Library page</label></th>
                            <td>
                                <input type="url" class="regular-text" name="yourpwr_evidence_library_url" id="yourpwr_evidence_library_url" value="<?php echo esc_attr($evidenceLibraryUrl); ?>" placeholder="https://example.com/evidence-library/">
                                <p class="description">Add a page with <code>[yourpwr_evidence_library]</code> on it, then paste its address here. Reports then show an &ldquo;Explore the Evidence Library&rdquo; link. Leave blank to hide it.</p>
                                <?php YourPWR_Output::html($kit::more('<p>The shortcode shows a searchable, filterable list of every sourced mechanism behind the report\'s &ldquo;Evidence&rdquo; and &ldquo;Source&rdquo; badges.</p>')); ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Evidence entry pages</th>
                            <td>
                                <label for="yourpwr_evidence_entry_pages" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_evidence_entry_pages" name="yourpwr_evidence_entry_pages" value="1" <?php checked(self::evidence_entry_pages_enabled()); ?>>
                                    <span>Give every entry in the Evidence Library a page of its own</span>
                                </label>
                                <p class="description">Each mechanism or compound then has its own address, with its sources, the foods that supply it and links to related entries, and the report links straight to it. The body-system pages list the entries as short links. Turn off to keep the library to the body-system pages.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Body system, pathway and compound pages</th>
                            <td>
                                <label for="yourpwr_reference_pages" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_reference_pages" name="yourpwr_reference_pages" value="1" <?php checked(self::reference_pages_enabled()); ?>>
                                    <span>Publish plain-English pages for every body system, pathway and compound, under <code>/body-systems/</code>, <code>/pathways/</code> and <code>/compounds/</code></span>
                                </label>
                                <p class="description">The ten body-system pages, the pathway pages and the compound pages explain how food and the body connect, with the foods linked to each, the strength of the research and the sources. They sit beside the Evidence Library, link to its entries, and the report's "See the science" links open the pathway page. A page of your own already at one of those addresses keeps it and that part stays off. Turn off if you would rather not publish them.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_evidence_method_url">Evidence method page</label></th>
                            <td>
                                <input type="url" class="regular-text" name="yourpwr_evidence_method_url" id="yourpwr_evidence_method_url" value="<?php echo esc_attr($evidenceMethodUrl); ?>" placeholder="https://example.com/how-we-rate-evidence/">
                                <p class="description">Add a page with <code>[yourpwr_methodology]</code> on it, then paste its address here. Each Evidence Library entry page then links to it beside the research strength, so readers can see how it is rated. Leave blank to hide the link.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_evidence_feedback">Evidence feedback address</label></th>
                            <td>
                                <input type="text" class="regular-text" name="yourpwr_evidence_feedback" id="yourpwr_evidence_feedback" value="<?php echo esc_attr($evidenceFeedback); ?>" placeholder="you@example.com or https://example.com/contact/">
                                <p class="description">An email address or a page address. Each Evidence Library entry page then shows a &ldquo;Spot an error? Tell us&rdquo; link to it. Leave blank to hide the link.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_vitamin_mineral_reference_url">Vitamin &amp; Mineral Reference page</label></th>
                            <td>
                                <input type="url" class="regular-text" name="yourpwr_vitamin_mineral_reference_url" id="yourpwr_vitamin_mineral_reference_url" value="<?php echo esc_attr($vitaminMineralReferenceUrl); ?>" placeholder="https://example.com/vitamin-mineral-reference/">
                                <p class="description">Add a page with <code>[yourpwr_vitamin_mineral_reference]</code> on it, then paste its address here. Reports then show an &ldquo;Explore the Vitamin &amp; Mineral Reference&rdquo; link. Leave blank to hide it.</p>
                                <?php YourPWR_Output::html($kit::more('<p>The shortcode shows a searchable, clickable list of every vitamin and mineral in the database, plus a &ldquo;By Body System&rdquo; tab.</p>')); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="description">
                    Trivia Ladder and Nutrient Invaders each have their own screenshot, description and shortcode on the <a href="<?php echo esc_url(admin_url('admin.php?page=yourpwr-games')); ?>">Games</a> page under YourPWR.
                </p>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('&ldquo;Making sense of your options&rdquo; message', 'info', 'A short, general message under Top Priority Foods inviting people to talk their results through with their advisor.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">Show the message</th>
                            <td>
                                <label for="yourpwr_options_section_enabled" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_options_section_enabled" name="yourpwr_options_section_enabled" value="1" <?php checked($optionsEnabled); ?>>
                                    <span>Show &ldquo;Making sense of your options&rdquo; under Top Priority Foods</span>
                                </label>
                                <p class="description">Off by default. It is the same for everyone and never names a product, supplement or nutrient.</p>
                                <?php YourPWR_Output::html($kit::more('<p>The message comes with the advisor\'s booking and contact buttons.</p>')); ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_options_section_headline">Headline</label></th>
                            <td>
                                <input type="text" class="regular-text" name="yourpwr_options_section_headline" id="yourpwr_options_section_headline" value="<?php echo esc_attr($optionsContent['headline']); ?>" placeholder="<?php echo esc_attr(self::OPTIONS_SECTION_DEFAULT_HEADLINE); ?>">
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="yourpwr_options_section_body">Message</label></th>
                            <td>
                                <textarea class="large-text" rows="4" name="yourpwr_options_section_body" id="yourpwr_options_section_body" placeholder="<?php echo esc_attr(self::options_section_default_body()); ?>"><?php echo esc_textarea($optionsContent['body']); ?></textarea>
                                <p class="description">Leave the headline or message blank to use the wording shown in grey.</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>


                <?php $kit::panel_close(); ?>

                <?php // ================= EMAILS & FOLLOW-UP ================= ?>
                <?php $kit::panel_open('emails', 'Emails & follow-up'); ?>


                <?php $kit::card_open('Prospect follow-up', 'bell', 'What happens after someone has seen their report.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">Request a call</th>
                            <td>
                                <label for="yourpwr_request_call_enabled" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_request_call_enabled" name="yourpwr_request_call_enabled" value="1" <?php checked($requestCallEnabled); ?>>
                                    <span>Show a &ldquo;Request a call&rdquo; form in the report</span>
                                </label>
                                <p class="description">On by default. Each <?php echo esc_html(YourPWR_Advisor_Title::get()); ?> can also switch these follow-up options off for themselves on their profile.</p>
                                <?php YourPWR_Output::html($kit::more('<p>Alerts are sent to the advisor\'s own email address, and the prospect list in their Advisor Hub is always available.</p>')); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>


                <?php $kit::panel_close(); ?>

                <?php // ================= PDF & BRANDING ================= ?>
                <?php $kit::panel_open('pdf', 'PDF & branding'); ?>


                <?php $kit::card_open('Credit link', 'link', 'An optional line at the bottom of your public pages.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">Powered by YourPWR</th>
                            <td>
                                <label for="yourpwr_show_powered_by" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_show_powered_by" name="yourpwr_show_powered_by" value="1" <?php checked(YourPWR_Lite_Support::show_powered_by()); ?>>
                                    <span>Show a small &ldquo;Powered by YourPWR&rdquo; link at the bottom of public pages</span>
                                </label>
                                <p class="description">Off by default. If you tick this, a one-line credit that links to yourpwr.co.uk is added to your report, guide and business card pages. It is entirely optional.</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>

                <?php $kit::panel_close(); ?>

                <?php // ================= PRIVACY & ADVANCED ================= ?>
                <?php $kit::panel_open('advanced', 'Privacy & advanced'); ?>

                <?php $kit::card_open('Privacy', 'shield', 'Saving unfinished quizzes, the privacy and consent wording, letting people delete their own details, and the automatic clean-up have their own page.'); ?>
                <p><?php YourPWR_Output::html($kit::button('Open Privacy settings', admin_url('admin.php?page=' . YourPWR_Privacy_Settings::PAGE_SLUG))); ?></p>
                <?php $kit::card_close(); ?>

                <?php $kit::card_open('Debug logging', 'bug', 'For tracking down a problem. Leave it off day to day.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">Trace file</th>
                            <td>
                                <label for="yourpwr_enable_logging" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_enable_logging" name="yourpwr_enable_logging" value="1" <?php checked($enableLogging); ?>>
                                    <span>Log report generation and follow-up emails to a trace file</span>
                                </label>
                                <p class="description">Off by default. Switch it on while you investigate one problem, then off again. The log includes prospect and advisor names and email addresses.</p>
                                <?php if ($enableLogging): ?>
                                    <p class="description">Logging is on. <a href="<?php echo esc_url(admin_url('admin.php?page=yourpwr-debug-log')); ?>">Open the Debug Log</a>.</p>
                                <?php endif; ?>
                                <?php YourPWR_Output::html($kit::more(('<p>When on, every report generated and every follow-up email attempted (to the prospect and, where relevant, their ' . YourPWR_Advisor_Title::get() . ') is written to a log, including which PDF was attached and any error along the way. The Debug Log screen appears under YourPWR while logging is on.</p>'))); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>



                <?php $kit::card_open('Removing the plugin', 'trash', 'What happens to your data if you delete YourPWR from the Plugins screen.'); ?>
                <table class="form-table ypwr-fields" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">Data on removal</th>
                            <td>
                                <label for="yourpwr_delete_data_on_uninstall" class="ypwr-check">
                                    <input type="checkbox" id="yourpwr_delete_data_on_uninstall" name="yourpwr_delete_data_on_uninstall" value="1" <?php checked($deleteOnUninstall); ?>>
                                    <span>Delete all YourPWR data when the plugin is deleted</span>
                                </label>
                                <p class="description">Off by default, so deleting the plugin by mistake never loses anyone's reports or your contacts. Switching the plugin off (deactivating it) never removes anything.</p>
                                <?php YourPWR_Output::html($kit::more(('<p>If you tick this and then delete the plugin, its database tables (reports, contacts, consent records, quiz progress and the rest), its settings, the details it keeps on user accounts, the Advisor Hub page it made and any files it stored are all removed for good. Your ' . YourPWR_Advisor_Title::plural() . ' keep their accounts, which become ordinary Subscribers. Nothing that belongs to WordPress, your theme or other plugins is touched. Export anything you want to keep first (Tools &gt; Export Personal Data covers individual people). Untick this before moving to another edition of YourPWR if you want to keep your data.</p>'))); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <?php $kit::card_close(); ?>


                <?php $kit::panel_close(); ?>

                <div class="ypwr-savebar">
                    <p data-ypwr-clean>Changes apply to the whole site as soon as you save.</p>
                    <p class="ypwr-dirty" data-ypwr-dirty hidden>You have changes that are not saved yet.</p>
                    <?php submit_button('Save Settings', 'primary ypwr-btn', 'submit', false); ?>
                </div>
            </form>

        <?php
        $kit::close_page();
    }
}
