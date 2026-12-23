<?php

declare(strict_types=1);

namespace YourPWR\Reports;
use YourPWR\Reports\Components\ConsultantCard;
use YourPWR\Reports\Components\ScopeBanner;
use YourPWR\Reports\Sections\MastheadSection;
use YourPWR\Reports\Sections\DashboardSection;
use YourPWR\Reports\Sections\ProgressSection;
use YourPWR\Reports\Sections\PwrPlanSection;
use YourPWR\Reports\Sections\PlanFoodsSection;
use YourPWR\Reports\Sections\PlateSection;
use YourPWR\Reports\Sections\JourneyMapSection;
use YourPWR\Reports\Sections\ActionPlanSection;
use YourPWR\Reports\Sections\ProductSection;
use YourPWR\Reports\FoodInfoModal;

if (!defined('ABSPATH')) {
    exit;
}

class ReportBuilder
{
    public function build(array $reportData): string
    {
        $theme = $reportData['theme'] ?? 'theme-green';
        $assetsUrl = yourpwr_assets_base_url();
        $assetsVersion = yourpwr_assets_version();

        $bodyModeClass = ' report-mode-supersimple';

        // Picks the wheel hub's gender crop (see pwb.css's
        // .pwb-gender-female/-male rules) — 29 Sep 2026, Simon's call.
        // ReportDataBuilder already folds anything but 'male' to 'female',
        // so this is just the CSS hook, not a second place that decision
        // gets made.
        $genderClass = ($reportData['biologicalSex'] ?? 'female') === 'male' ? ' pwb-gender-male' : ' pwb-gender-female';

        $html = "<!DOCTYPE html>
<html lang=\"en\">

<head>
    <meta charset=\"UTF-8\">
    <title>Personal Wellness Report</title>";

        $html .= "\n    " . \YourPWR_Assets::stylesheet('yourpwr-report', "{$assetsUrl}/css/pwb.css", (string) $assetsVersion) . "\n";

        $html .= "</head>

<body class=\"$theme$bodyModeClass$genderClass\">
<div class=\"report-container\">

    <div class=\"report-theme-picker-row\">
        <div class=\"theme-picker\">
            <span class=\"theme-label\">Theme</span>
            <div class=\"theme-options\">
                <button class=\"theme-dot green\" data-theme=\"green\" type=\"button\" aria-label=\"Green theme\"></button>
                <button class=\"theme-dot ocean\" data-theme=\"ocean\" type=\"button\" aria-label=\"Ocean theme\"></button>
                <button class=\"theme-dot lavender\" data-theme=\"lavender\" type=\"button\" aria-label=\"Lavender theme\"></button>
                <button class=\"theme-dot amber\" data-theme=\"amber\" type=\"button\" aria-label=\"Amber theme\"></button>
            </div>
        </div>
    </div>
";

$mastheadSection = new MastheadSection();
$dashboardSection = new DashboardSection();
$progressSection = new ProgressSection();
$pwrPlanSection = new PwrPlanSection();
$planFoodsSection = new PlanFoodsSection();
$plateSection = new PlateSection();
$journeyMapSection = new JourneyMapSection();
// ProductSection (and its resolvers/catalogue) are Synergy-edition only —
// the generic edition's build doesn't ship them, so this is only
// constructed when there is a product to show.
$productSection = (!empty($reportData['products']) && class_exists(ProductSection::class)) ? new ProductSection() : null;
$actionPlanSection = new ActionPlanSection();

// ScopeBanner ("The Depth Behind Your Results") is now rendered inline
// inside MastheadSection, alongside the greeting rather than as its own
// full-width block — see that class's docblock for why.
// Section order (Simon's call, revised 21 Sep 2026): Wellness Priorities
// leads the detail sections — it's the "why" behind everything that
// follows — then Top Priority Foods, which now comes BEFORE Recommended
// Products (foods are the evidence/reasoning; products are the "here's
// what to buy" that follows from them). Priority Bioactives stays at
// the very end: interesting, but a deeper-research layer most people
// won't need, rather than something that should compete with foods/
// products for attention up top.
$html .= $mastheadSection->render($reportData);

// Non-diagnostic safety net — see ReportDataBuilder::computeSafetyFlags().
// Deliberately placed right after the greeting, ahead of any
// recommendations, and styled distinctly from them: this never replaces
// or blocks the report below, it just makes sure a handful of red-flag
// answers get a plain nudge towards a GP rather than disappearing into
// a wellness score.
// One box, two tiers, in order of what to do first (care review, Nov 2026):
//   1. "Before you change what you eat": medicines, pregnancy or breastfeeding
//      (CareNote). Check the plan with the right professional first.
//   2. "Worth mentioning to your GP": the red-flag answers (computeSafetyFlags()).
// They used to be two boxes with two footnotes that could read as contradicting
// each other ("check this first" against "this doesn't change the recommendations").
// Now there is one box and one footnote, and the tiers never change the foods or
// the scores. The GP list shows the first two, with the rest behind "more".
$careParagraphs = !empty($reportData['careNote']['paragraphs']) ? $reportData['careNote']['paragraphs'] : [];
$gpFlags = !empty($reportData['safetyFlags']) ? array_values($reportData['safetyFlags']) : [];

if ($careParagraphs !== [] || $gpFlags !== []) {
    $esc = static fn($t): string => htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8');
    $html .= '<div class="report-safety-callout' . ($careParagraphs !== [] ? ' report-care-note' : '') . '" role="note">';

    if ($careParagraphs !== []) {
        $html .= '<p class="report-safety-callout-lead">' . $esc($reportData['careNote']['lead'] ?? '') . '</p>';
        foreach ($careParagraphs as $careParagraph) {
            $html .= '<p>' . $esc($careParagraph) . '</p>';
        }
    }

    if ($gpFlags !== []) {
        $html .= '<p class="report-safety-callout-lead' . ($careParagraphs !== [] ? ' report-safety-callout-lead--second' : '') . '">Worth mentioning to your GP</p>';
        $html .= '<ul class="report-safety-list">';
        foreach (array_slice($gpFlags, 0, 2) as $flagMessage) {
            $html .= '<li>' . $esc($flagMessage) . '</li>';
        }
        $html .= '</ul>';
        if (count($gpFlags) > 2) {
            $more = count($gpFlags) - 2;
            $html .= '<details class="report-safety-more"><summary>' . $more . ' more to mention</summary><ul class="report-safety-list">';
            foreach (array_slice($gpFlags, 2) as $flagMessage) {
                $html .= '<li>' . $esc($flagMessage) . '</li>';
            }
            $html .= '</ul></details>';
        }
    }

    $html .= '<p class="report-safety-callout-note">None of this changes the foods or scores in your report. It is here so you can check them with someone who knows your situation.</p>';
    $html .= '</div>';
}

// The wellness ladder now renders INSIDE DashboardSection itself, directly
// under its "quick read" intro — see LadderSection's own docblock.
$knowledgePath = defined('YOURPWR_PLUGIN_DIR') ? YOURPWR_PLUGIN_DIR . 'knowledgebase' : null;
$html .= $dashboardSection->render($reportData['dashboard'] ?? [], $knowledgePath, $reportData);

// The journey (Simon, Oct 2026): where you are (above) -> your map -> where you're
// heading -> your fuel -> next steps, in the same order in both reading modes.
// "Your map" is the person's priorities with the pathways behind them and the
// foods that do most for each one. Super Simple gets the three biggest as short
// cards; Full Details gets all of them as the fuller Wellness Priorities cards,
// moved up here from the deep-dive run so the story reads in order.
$html .= $journeyMapSection->render($reportData);


// "Your PWR Score" + "PWR Boosts" (4 Oct 2026) — the plan-level score, how it
// covers each priority, and the foods that would lift it most. Unconditional
// in every reading mode and free on Lite: see PwrPlanSection's docblock.
$html .= $pwrPlanSection->render($reportData);

// "Your ten foods" (Oct 2026): the plan's ten foods with servings, ticks, swaps,
// the finishing-touch boosts and a weekly shopping list, all redrawn live in the
// browser. Unconditional in every reading mode, like the score above it. Renders
// nothing for a report generated before the interactive plan existed.
// "Your Plate" (Nov 2026): the same foods drawn as a plate, with the 5-a-day count, ideas,
// the week and an image to download or print. Unconditional in every reading mode and on
// every plan, Lite included (the Eatwell Guide layout is inside it too). Renders nothing for a report
// generated before the plan model existed. It sits inside the ten-foods section, just above
// "The base" (Simon, Nov 2026: the picture reads better above all the food text), so it is
// drawn here and handed to PlanFoodsSection to place.
$html .= $planFoodsSection->render($reportData, $plateSection->render($reportData));

// With the interactive plan the old "Your Top Priority Foods" tile strip is
// redundant (the ten foods ARE the priority foods), so it is dropped, and the
// food detail cards move up to sit straight after the ten foods as "The evidence
// behind your ten foods", Full Details only. A report generated before the
// plan existed has no model and keeps both of the old sections where they were.
$hasPlanModel = is_array($reportData['pwr']['model'] ?? null) && !empty($reportData['pwr']['model']['plan']);


// "Your Progress" (retake & compare) / "Track your progress" callout —
// Simon's call, 23 Sep 2026: no accounts, so a short code carried through
// the quiz URL is the only thing linking two anonymous submissions. Shown
// unconditionally in both Highlights and Full detail, right under the
// snapshot dashboard — see ProgressSection's own docblock for the two
// states it renders.
$html .= $progressSection->render($reportData);

// "Your Action Plan" (6 Oct 2026, Simon's call): the plan is what the
// product promises (quiz, score, plan), so it sits right under the PWR Score
// and Boosts, above Top Priority Foods, in every reading mode. ActionPlanSection
// renders a full, a Highlights and a Super Simple layout of the same plan and
// lets the reading-mode body class choose, so nothing is wrapped here.
$html .= $actionPlanSection->render($reportData);

// "Your Top Priority Foods" (HighlightFoodsSection) — moved up here, right
// under Track your progress (Simon's report, 30 Sep 2026: in Full Detail
// mode this rendered after the entire BodySystems/Movement/Vitamins &
// Minerals/Pathways/Food deep-dive run below, so it landed "right at the
// bottom" of a long scroll instead of near the top where Highlights mode
// always showed it). Rendering it here, BEFORE the .pwb-detail-only block
// opens, keeps it unconditional in both modes (nothing about moving it
// changes when it shows) while fixing where it lands in Full Detail — right
// after the snapshot dashboard and progress callout, same position it's
// always had in Highlights mode.

// "Making sense of your options" (7 Oct 2026): a generic, optional card right
// under Top Priority Foods, in every reading mode. Renders nothing unless the
// plugin has set $reportData['optionsSection'] (site switch on, advisor not
// opted out). See Components\OptionsCard.
$html .= \YourPWR\Reports\Components\OptionsCard::render($reportData);

// YOURPWR_PLUGIN_DIR only exists when running inside the WordPress plugin (not
// the standalone engine's own test-generation scripts) — guarded so this
// optional pathway enrichment never breaks a non-WP caller with no
// knowledgebase/ directory alongside it. Computed here (rather than lower
// down, where it used to live purely for FoodInfoModal's sake) because
// PathwaysSection now needs it too, for its own "See the nutritional
// journey" diagrams (see PathwayJourneyDiagram) — reused as-is by
// FoodInfoModal::renderDataScript() further down.
$knowledgePath = defined('YOURPWR_PLUGIN_DIR') ? YOURPWR_PLUGIN_DIR . 'knowledgebase' : null;


// "Explore" / "Evidence" / "Nutrients" cards (Simon's call, 22 Sep 2026;
// redesigned as side-by-side cards 26 Sep 2026; third card added 30 Sep
// 2026 for the new Vitamin & Mineral Reference) — links out to three
// separate, standalone pages: [yourpwr_food_reference], [yourpwr_evidence_library]
// and [yourpwr_vitamin_mineral_reference] (see YourPWR_Food_Reference /
// YourPWR_Evidence_Library / YourPWR_Vitamin_Mineral_Reference in the WordPress
// plugin), not embedded inline here: each catalogue is identical for every
// visitor regardless of their own answers, so each lives on its own page
// rather than duplicating hundreds of foods'/sources'/nutrients' worth of
// data inside every single generated report. Each card is only shown once
// a site admin has actually set up that page and told the site where it
// lives (YourPWR_Settings::food_reference_url() / ::evidence_library_url() /
// ::vitamin_mineral_reference_url()) — all three absent in the standalone
// engine build, which has no YourPWR_Settings class at all — so it's entirely
// possible for zero, one, two or all three cards to render; the grid (see
// .pwb-explore-cards-grid in pwb.css) copes with any of those counts.
$exploreCardsHtml = '';

if (class_exists('YourPWR_Settings') && method_exists('YourPWR_Settings', 'food_reference_url')) {
    $foodReferenceUrl = \YourPWR_Settings::food_reference_url();
    if ($foodReferenceUrl !== '') {
        // htmlspecialchars, not esc_url — this class also runs in the
        // standalone engine build with no WordPress functions available
        // (same reasoning as FoodInfoModal's own escaping just below).
        $exploreCardsHtml .= '<div class="pwb-explore-card pwb-explore-card--food">'
            . '<div class="pwb-explore-card-icon">' . IconLibrary::render('FOOD_REFERENCE', 'pwb-explore-card-icon-svg') . '</div>'
            . '<div class="pwb-explore-card-title">Explore</div>'
            . '<p class="pwb-explore-card-body">The full Food Reference is a searchable catalogue of every food in our database, each profiled against the body systems it supports and the bioactives and nutrients behind it — the same evidence base used to build this report.</p>'
            . '<a class="pwb-explore-card-link" href="' . htmlspecialchars($foodReferenceUrl, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">Explore the full Food Reference ' . ReportStyle::newTabMark() . '</a>'
            . '</div>';
    }
}

if (class_exists('YourPWR_Settings') && method_exists('YourPWR_Settings', 'evidence_library_url')) {
    $evidenceLibraryUrl = \YourPWR_Settings::evidence_library_url();
    if ($evidenceLibraryUrl !== '') {
        $exploreCardsHtml .= '<div class="pwb-explore-card pwb-explore-card--evidence">'
            . '<div class="pwb-explore-card-icon">' . IconLibrary::render('EVIDENCE_LIBRARY', 'pwb-explore-card-icon-svg') . '</div>'
            . '<div class="pwb-explore-card-title">Evidence</div>'
            . '<p class="pwb-explore-card-body">Every evidence badge in this report is backed by a named, recognised source. The Evidence Library lets you browse every mechanism behind them in one place, each showing its evidence grade and the reference body it draws on — NHS, EFSA, USDA and more.</p>'
            . '<a class="pwb-explore-card-link" href="' . htmlspecialchars($evidenceLibraryUrl, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">Explore the Evidence Library ' . ReportStyle::newTabMark() . '</a>'
            . '</div>';
    }
}

if (class_exists('YourPWR_Settings') && method_exists('YourPWR_Settings', 'vitamin_mineral_reference_url')) {
    $vitaminMineralReferenceUrl = \YourPWR_Settings::vitamin_mineral_reference_url();
    if ($vitaminMineralReferenceUrl !== '') {
        $exploreCardsHtml .= '<div class="pwb-explore-card pwb-explore-card--vitamins">'
            . '<div class="pwb-explore-card-icon">' . IconLibrary::render('VITAMIN_MINERAL_REFERENCE', 'pwb-explore-card-icon-svg') . '</div>'
            . '<div class="pwb-explore-card-title">Nutrients</div>'
            . '<p class="pwb-explore-card-body">The Vitamin &amp; Mineral Reference is a searchable catalogue of every vitamin and mineral in our database, each showing what it does, the signs of running low, and the real foods that deliver it — browsable by name or by body system.</p>'
            . '<a class="pwb-explore-card-link" href="' . htmlspecialchars($vitaminMineralReferenceUrl, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">Explore the Vitamin &amp; Mineral Reference ' . ReportStyle::newTabMark() . '</a>'
            . '</div>';
    }
}

if ($exploreCardsHtml !== '') {
    $html .= '<div class="pwb-explore-cards-grid">' . $exploreCardsHtml . '</div>';
}

// Embedded data for the food-info popup (see FoodInfoModal) — covers
// every food in $reportData['foods'], not just the Top Priority Foods
// tiles: the body-system "Foods to emphasise" pills and the bioactive
// "Best food sources" chips are also clickable triggers now (see
// BodySystemsSection/BioactiveSection), and every food they can possibly
// reference is guaranteed to be a member of this same $foods array (both
// sections build their food lists from it), so embedding the whole list
// once here, rather than per-section, is what keeps every trigger on the
// page actually populated.
// $knowledgePath computed earlier, above the Pathways section — see that
// assignment's own comment. Reused as-is here.
//
// $reportData['fallbackFoods'] (added 30 Sep 2026, alongside the body-map
// explorer below) is appended AFTER $reportData['foods'] rather than
// merged the other way round: FoodInfoModal::buildData() keys its output
// by food id as it iterates, so a later entry for the same id overwrites
// an earlier one — putting the personalised list second guarantees it
// always wins, and the fallback list only ever fills in an id the
// personalised list never touched. See ReportDataBuilder's own comment
// on $fallbackFoods for exactly which foods end up needing it (foods
// this person is excluded from by an allergy/dietary preference).
//
// Page weight (plan item 6, 26 Oct 2026): embedding the whole list put about
// 5.9 MB of script in every report (all 690 foods at about 8 KB each) for
// the 60 or so foods a report actually shows. Inside WordPress the report now
// embeds only the foods its page can open straight away (see
// $lazyFoodData below and the replacement just before this method returns),
// and every other food is fetched the first time it is tapped, from the same
// route the Food Guide uses. Outside WordPress (the standalone engine build
// has no REST route to fetch from) it embeds everything, as before.
$lazyFoodData = function_exists('rest_url')
    && class_exists('YourPWR_Food_Reference')
    && class_exists('YourPWR_Food_Guide');

if ($lazyFoodData) {
    // Replaced at the very end, once every food the page can open is known.
    $html .= '<!--YOURPWR_FOOD_DATA-->';
} else {
    $html .= FoodInfoModal::renderDataScript(
        array_merge($reportData['fallbackFoods'] ?? [], $reportData['foods'] ?? []),
        $knowledgePath
    );
}

// Backs the "Explore by body system" map VitaminMineralSection now embeds
// (30 Sep 2026, Simon's ask) — same YOURPWR_PLUGIN_DIR guard as $knowledgePath
// itself just above, since this reads from the knowledgebase directly too
// and the standalone engine build (no WordPress, no knowledgebase/
// directory alongside it) has nothing to build this from. Inside WordPress
// the data is no longer embedded (about 330 KB): each body system is fetched
// when its overlay is first opened, from the address the placeholder above
// is replaced with.

// The single top-pick product card (+ optional pack card) — used to
// render inline inside the Wellness Snapshot at the very top of the
// report, ahead of Top Priority Foods, in both Highlights and Full
// detail. Moved here (22 Sep 2026, Simon's call) so foods consistently
// lead products in both views — see DashboardSection::renderTopPick()'s
// own docblock. Deliberately NOT wrapped in pwb-detail-only, matching
// its old visibility: it stays visible in Highlights mode too, same as
// it always has.
// SYNERGY EDITION ONLY — unreachable in the generic edition: renders nothing when the dashboard has no top product or pack.
$html .= $dashboardSection->renderTopPick($reportData['dashboard'] ?? []);

if ($productSection !== null) {
    $html .= '<div class="pwb-detail-only">';
    $html .= $productSection->render($reportData);
    $html .= '</div>';
}

// The consultant who sent this person their quiz link (WordPress plugin
// build only — the standalone engine has no concept of a consultant, so
// $reportData['consultant'] is simply absent there and this renders
// nothing). Placed after the recommendations, ahead of the compliance
// footer, as a natural "here's who to talk to about this" close. They're
// also introduced right at the top, embedded in the masthead (see
// MastheadSection) — this closing card stays too, so a prospect who
// skims straight to the end for next steps still finds the same
// contact details.
if (!empty($reportData['consultant'])) {
    // "Would you like <advisor> to call you?" — only with the plugin's
    // $reportData['requestCall'] (see Components\RequestCallCard).
    //
    // The advisor is already named in the masthead and offered, with their
    // contact buttons, as a step in the plan, so when the call form is there
    // it is the closing prompt on its own. A second card of the same buttons
    // straight under it read as pushy (Simon's call, 28 Oct 2026). With the
    // form switched off, the full card stays as the closing contact.
    if (ReportStyle::isCreator()) {
        // The Creator style has one button, in the site's own words (Components\CreatorCtaCard).
        $html .= \YourPWR\Reports\Components\CreatorCtaCard::render();
    } elseif (\YourPWR\Reports\Components\RequestCallCard::enabled($reportData)) {
        $html .= \YourPWR\Reports\Components\RequestCallCard::render($reportData);
    } else {
        $html .= ConsultantCard::renderFull($reportData['consultant'], (string) ($reportData['reportUrl'] ?? ''));
    }
}

// "Know someone who'd like their own?" — passes the quiz on (the advisor's own
// quiz link when the report has an advisor). Renders nothing without the
// plugin's $reportData['shareQuizUrl'].
$html .= \YourPWR\Reports\Components\ShareQuizCard::render($reportData);



// "The Depth Behind Your Results" (ScopeBanner) — moved here, full width,
// from its old spot inline in the masthead (29 Sep 2026, Simon's call —
// see MastheadSection's own docblock for the reasoning). Rendered full
// width with the component's own default styling now, not the compact
// side-column override that used to live in pwb.css: this is the exact
// same markup the questionnaire welcome page already uses full-width, so
// nothing new needed there beyond a wider grid on desktop (see
// .scope-banner-grid's own min-width:900px rule). Placed as a closing
// reinforcement, right before the disclaimer, rather than the first thing
// competing with the greeting above the fold.
$html .= ScopeBanner::render($reportData['scope'] ?? []);

// "Where the figures come from": the national tables and research behind the food figures,
// straight after the scope banner (Simon, 5 Nov 2026). Renders nothing without source counts.
$html .= \YourPWR\Reports\Components\SourcesBand::render($reportData['scope'] ?? []);

// Closing "how we validate this" note used to sit here, directly above
// the compliance disclaimer — removed (29 Sep 2026, Simon's call): it
// linked to the same Food Reference/Evidence Library pages as the two
// "Explore"/"Evidence" cards added higher up, right after Top Priority
// Foods (see $exploreCardsHtml above), so it was just repeating what
// those two cards already say and link to.

// Standard compliance disclaimer — shown once, at the very end of the
// report. Covers the report's own educational (not diagnostic) nature. The
// extra supplement wording ("food supplements are not a substitute for a
// varied diet") is only added when this report actually shows a product, which
// no edition does now, so it normally reads as one plain sentence about diet
// and lifestyle.
$showsProducts = $productSection !== null;
$disclaimer = 'This report is generated for educational and informational purposes only, based on the answers you provided. '
    . 'It is not a substitute for professional medical advice, diagnosis, or treatment, and should not be used to diagnose, treat, cure, or prevent any disease. '
    . 'Always consult your GP or another qualified healthcare professional before making changes to your diet'
    . ($showsProducts ? ', lifestyle, or supplement routine' : ' or lifestyle')
    . ' — particularly if you are pregnant, breastfeeding, taking medication, or managing a medical condition.'
    . ($showsProducts ? ' Food supplements should not be used as a substitute for a varied and balanced diet and a healthy lifestyle.' : '');

$html .= '
<p class="report-footer-disclaimer">
    ' . htmlspecialchars($disclaimer, ENT_QUOTES, 'UTF-8') . '
</p>';

// "Delete this report and my details" (see YourPWR_Data_Deletion). Only when the
// site has it switched on and the viewer is the person, not their advisor.
if (!empty($reportData['deleteUrl'])) {
    $html .= '<p class="report-delete-link" style="text-align:center;margin:20px 0 8px;font-size:13px;"><a href="' . htmlspecialchars((string) $reportData['deleteUrl'], ENT_QUOTES) . '" rel="nofollow" style="color:inherit;text-decoration:underline;">Delete this report and my details</a></p>';
}

if (!empty($reportData['poweredBy'])) {
    $html .= '<p class="report-powered-by" style="text-align:center;margin:20px 0 8px;font-size:12px;color:#6b7a75;">Powered by <a href="https://yourpwr.co.uk" target="_blank" rel="noopener" style="color:#0b6b57;font-weight:700;text-decoration:none;">YourPWR</a></p>';
}

// Client-side only — this is a static generated report with no PHP
// backend to post a theme choice to (unlike the live questionnaire's
// theme-picker, which calls questionnaire.php to persist it server-side).
// Swaps the body class straight away, same visual effect, no round-trip.
$js = 'document.querySelectorAll(\'.report-theme-picker-row .theme-dot\').forEach(function (dot) {
    dot.addEventListener(\'click\', function () {
        var theme = \'theme-\' + dot.dataset.theme;
        document.body.className = document.body.className.replace(/theme-\\w+/g, \'\').trim();
        document.body.classList.add(theme);
        try {
            localStorage.setItem(\'pwbReportTheme\', theme);
        } catch (e) {
            // Private browsing / blocked storage — the switch still works
            // for this viewing, it just won\'t be remembered next time.
        }
    });
});

(function () {
    try {
        var saved = localStorage.getItem(\'pwbReportTheme\');
        if (saved) {
            document.body.className = document.body.className.replace(/theme-\\w+/g, \'\').trim();
            document.body.classList.add(saved);
        }
    } catch (e) {
        // Same as above — no saved preference to restore, no harm done.
    }
})();
';

$html .= "\n" . \YourPWR_Assets::script($js) . "\n";

// The shared food-info modal shell + its open/close/populate behaviour
// (see FoodInfoModal) — rendered once per report, after the main content
// so it's the last thing on the page before the closing tags, same as
// any other modal-style overlay would sit in the DOM.
$html .= FoodInfoModal::renderModalMarkup();
$html .= FoodInfoModal::renderScript();

// The body-system journey overlay's own shell + behaviour, same
// once-per-report treatment as FoodInfoModal just above — only printed
// when there's actually a knowledgebase to have built its data from (see
// the renderDataScript() call above).

$html .= "
</div>
</body>

</html>";

        if ($lazyFoodData) {
            // The foods this page can open without asking the server: every
            // food chip it contains, the ten foods of the starting plan (drawn
            // by script from the plan model, so not in the markup), and any
            // foods the visitor has already swapped in. Anything else (a swap
            // made on this visit, a food in the body-system map) is fetched
            // when tapped.
            $wanted = [];
            if (preg_match_all('/data-pwb-food-info="(FD\d+)"/', $html, $found)) {
                foreach ($found[1] as $foodId) {
                    $wanted[$foodId] = true;
                }
            }
            foreach ((array) ($reportData['pwr']['model']['plan'] ?? []) as $foodId) {
                if (is_string($foodId)) {
                    $wanted[$foodId] = true;
                }
            }
            $savedPlan = json_encode($reportData['planState'] ?? []);
            if (is_string($savedPlan) && preg_match_all('/FD\d{1,5}/', $savedPlan, $found)) {
                foreach ($found[0] as $foodId) {
                    $wanted[$foodId] = true;
                }
            }

            $embedFoods = [];
            foreach (array_merge($reportData['fallbackFoods'] ?? [], $reportData['foods'] ?? []) as $food) {
                if (isset($wanted[$food['id'] ?? ''])) {
                    $embedFoods[] = $food;
                }
            }

            $dataHtml = FoodInfoModal::renderDataScript($embedFoods, $knowledgePath)
                . \YourPWR_Food_Reference::food_endpoint_script();

            $position = strpos($html, '<!--YOURPWR_FOOD_DATA-->');
            if ($position !== false) {
                $html = substr_replace($html, $dataHtml, $position, strlen('<!--YOURPWR_FOOD_DATA-->'));
            }
        }

        return $html;
    }

}