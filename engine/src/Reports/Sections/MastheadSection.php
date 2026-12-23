<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\Components\ConsultantCard;
use YourPWR\Reports\Components\ExplainerPopover;
use YourPWR\Reports\ReportStyle;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The report's opening header: replaces the old "Personal Wellness
 * Blueprint" <h1> + "Client: X" line + an always-empty "Summary" heading
 * with a single, tight, personalised masthead — a small brand kicker, a
 * greeting by first name, this person's own headline result as a lead
 * sentence, and (when present) a compact row of dietary-preference/
 * allergy tags.
 *
 * Deliberately doesn't repeat the person's wellness goals here — those
 * already have their own dedicated card in the dashboard immediately
 * below, and showing them twice would recreate the "too many competing
 * things at the top" problem this replaces.
 *
 * Both dietary preferences (PF020) and allergies (SAF006) are functional —
 * FoodResolver hard-excludes any food tagged against either (see
 * taxonomy/foods.json's "allergens" and "dietaryExclusions" fields) — but
 * allergies stay visually distinct (red) here because they're a safety
 * fact, not a lifestyle choice: getting one wrong has very different
 * consequences than getting a preference wrong.
 *
 * "The Depth Behind Your Results" (ScopeBanner) used to render here,
 * side-by-side with the greeting — moved to the very bottom of the report
 * instead (29 Sep 2026, Simon's call: it's trust-building, credibility
 * content, better placed as a closing reinforcement once someone's
 * already seen their own results than as the first, most visually heavy
 * thing competing with their name above the fold — see ReportBuilder,
 * which renders it full-width there now). Removing it turned this back
 * into a single column, so the lead sentence below (see $leadText) takes
 * its place instead of sitting in dead space.
 *
 * When the report belongs to a consultant (WordPress plugin build only),
 * a compact "Your Consultant" strip is embedded right here too, directly
 * under the brand kicker — so who this came from is visible immediately,
 * before anything else. The fuller consultant card near the end of the
 * report (see ReportBuilder) stays as well, as a closing "here's who to
 * talk to" — this is just an earlier introduction, not a replacement.
 */
class MastheadSection
{
    public function render(array $reportData): string
    {
        $firstName = htmlspecialchars($reportData['client']['firstName'] ?? 'there');
        $preferences = $reportData['client']['dietaryPreferences'] ?? [];
        $allergies   = $reportData['client']['allergies'] ?? [];

        $tags = '';

        foreach ($preferences as $preference) {
            $tags .= '<span class="masthead-tag">' . htmlspecialchars($preference) . '</span>';
        }

        foreach ($allergies as $allergy) {
            $tags .= '<span class="masthead-tag masthead-tag-allergy">' . htmlspecialchars($allergy) . ' allergy</span>';
        }

        // The "what does this mean?" link only earns its place when there's
        // actually something to explain — no tags means nothing was
        // excluded on this person's report.
        $tagsHtml = $tags !== ''
            ? '<div class="masthead-tags">' . $tags . ExplainerPopover::foodExclusions('masthead') . '</div>'
            : '';

        $consultantHtml = !empty($reportData['consultant'])
            ? ConsultantCard::renderCompact($reportData['consultant'])
            : '';

        // This person's own headline result, already computed once for
        // every report regardless of detail level (see
        // ReportDataBuilder::buildDashboard()'s $paragraph — the same text
        // Super Simple used to hide behind a "tap to see the full
        // explanation" click, and Highlights/Full detail never showed on
        // its own at all, only implied through the takeaway cards further
        // down). Falls back to the old generic line on the rare empty-
        // assessment edge case rather than leaving the greeting bare.
        $leadText = trim((string) ($reportData['dashboard']['paragraph'] ?? ''));
        $lead = $leadText !== ''
            ? htmlspecialchars($leadText)
            : 'Here\'s a personalised look at what your answers reveal, and where to focus first.';

        // A jump straight to the plan (6 Oct 2026, Simon's call: the plan is the
        // headline deliverable). The section exists in every reading mode, so a
        // plain in-page anchor works everywhere; shown only when the report has
        // a plan to jump to.
        $planLinkHtml = !empty($reportData['actionPlanData']['phases'])
            ? '<a class="masthead-plan-link" href="#action-plan">See your action plan <span aria-hidden="true">&darr;</span></a>'
            : '';

        // A call-to-action near the top (Simon, Oct 2026): the person should not have
        // to read to the bottom to find how to talk to their advisor. Only when the
        // call form below is switched on; it jumps to that form.
        $ctaHtml = '';
        if (ReportStyle::isCreator()) {
            // The Creator style's one button, in the site's own words, going to the site's own link.
            $ctaHtml = \YourPWR\Reports\Components\CreatorCtaCard::button('masthead-cta');
        } elseif (\YourPWR\Reports\Components\RequestCallCard::enabled($reportData)) {
            $first = \YourPWR\Reports\Components\AdvisorContact::firstName($reportData['consultant']);
            $ctaHtml = '<a class="masthead-cta" href="#' . \YourPWR\Reports\Components\RequestCallCard::ANCHOR . '">' . ReportStyle::text('masthead.cta', ['first' => htmlspecialchars($first, ENT_QUOTES)]) . '</a>';
        }
        $actionsHtml = ($planLinkHtml !== '' || $ctaHtml !== '') ? '<div class="masthead-actions">' . $ctaHtml . $planLinkHtml . '</div>' : '';

        return '
        <header class="report-masthead">
            <div class="masthead-kicker">Personal Wellness Report</div>' . $consultantHtml . '
            <h1 class="masthead-greeting">Hi ' . $firstName . '</h1>
            <p class="masthead-subtitle">' . $lead . '</p>' . $actionsHtml . $tagsHtml . '
        </header>';
    }
}
