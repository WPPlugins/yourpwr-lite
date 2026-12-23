<?php

declare(strict_types=1);

use YourPWR\Reports\ReportBuilder;

if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- the report is a complete page built by the report engine, which escapes every piece of text as it builds it; it is printed once.

/**
 * Serves a previously generated, stored report at its permanent
 * /yourpwr/r/{guid}/ URL — for the prospect revisiting their own results, or
 * the consultant checking back on what a prospect received.
 */
class YourPWR_Report_Renderer
{
    public static function render(string $guid): void
    {
        $found = YourPWR_Report_Repository::find_by_guid($guid);

        if ($found === null) {
            status_header(404);
            echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Report not found</title></head><body style="font-family:sans-serif;max-width:640px;margin:80px auto;text-align:center;">'
                . '<h1>We couldn\'t find that report</h1>'
                . '<p>This link may be incomplete, or the report may no longer exist.</p>'
                . '</body></html>';
            return;
        }

        $reportData = $found['reportData'];

        // Needed by Components\WeeklyOptInCard (see ReportBuilder) to know
        // which report a weekly-email opt-in submission belongs to — never
        // stored as part of the frozen payload itself (find_by_guid()
        // reads it off the row, not the JSON blob), just attached here at
        // render time like consultant/live-pricing data already are below.
        $reportData['guid'] = $guid;

        // This report's own permanent link: used by the "go through this with
        // me" email the report offers (so the advisor can open the exact
        // report), and by the share card (see Components\ShareQuizCard).
        $reportData['reportUrl'] = home_url('/yourpwr/r/' . $guid . '/');

        $consultant = $found['consultantId'] !== null
            ? YourPWR_Wellness_Advisor::find_by_id($found['consultantId'])
            : null;

        if ($consultant !== null) {
            // The photo and name link to the advisor's digital card, but only
            // when that advisor has one switched on. Read live, like the rest
            // of the advisor, so switching the card off removes the link from
            // every report at once.
            if (class_exists('YourPWR_Business_Card') && YourPWR_Business_Card::is_enabled((int) $consultant['id'])) {
                $consultant['cardUrl'] = YourPWR_Business_Card::url((int) $consultant['id']);
            }

            $reportData['consultant'] = $consultant;
        }

        // The quiz link the share card hands out: this advisor's own link when
        // the report has one, otherwise the site's general quiz page.
        $reportData['shareQuizUrl'] = ($consultant !== null && !empty($consultant['quizUrl']))
            ? (string) $consultant['quizUrl']
            : home_url('/yourpwr/quiz/');


        // "Making sense of your options": generic text under Top Priority Foods.
        // On when the site switch is on and this advisor hasn't opted out. The
        // advisor's own paragraph and link are Pro (same gate as the plan note).
        $optionsSection = YourPWR_Settings::options_section_for($consultant);
        if ($optionsSection !== null) {
            $reportData['optionsSection'] = $optionsSection;
        }

        // Prospect follow-up (see YourPWR_Lead_Features): the "Request a call" form,
        // and the small script that reports re-opens and contact taps so the
        // advisor can be alerted. Each is read live, so switching one off on
        // the advisor's profile or in Settings changes every report at once.
        if ($consultant !== null) {
            if (YourPWR_Lead_Features::request_call_active($consultant)) {
                $reportData['requestCall'] = [
                    'url'   => rest_url('yourpwr/v1/call-request'),
                    'guid'  => $guid,
                    'phone' => YourPWR_Lead_Repository::mobile_from_report($reportData),
                ];
            }

        }

        // Everything about WHO was recommended what, and why, is frozen
        // exactly as generated. What this refreshes is only the
        // commercial facts attached to those recommendations — price,
        // shop link, factsheet link, image — against the catalogue as it
        // stands right now, every time this report is opened. See
        // YourPWR_Report_Live_Data's own docblock for the full rationale.
        $reportData = YourPWR_Report_Live_Data::refresh($reportData, $consultant);

        // See YourPWR_Settings::apply_product_visibility()'s own docblock —
        // this is a live, view-time decision (like price/shop-link above),
        // not something baked into the frozen snapshot, so toggling the
        // setting changes every report immediately, old and new alike.
        $reportData = YourPWR_Settings::apply_product_visibility($reportData);

        // Which state the report opens in ("Highlights only" vs "Full
        // detail"). Since 26 Sep 2026 this is the visitor's OWN choice,
        // frozen onto the report at generation time as 'reportStyle' (see
        // ReportDataBuilder::build()) — a consultant's override or the
        // site default only ever step in for a report with no such choice
        // recorded (one generated before this feature existed). See
        // YourPWR_Settings::effective_detail_level()'s own docblock.
        $reportData['detailLevelDefault'] = YourPWR_Settings::effective_detail_level($reportData);

        // Which view of the Super Simple results map opens first: the wheel (default) or the graph.
        $reportData['mapViewDefault'] = YourPWR_Settings::map_view_default();

        // The interactive ten-food plan (see PlanFoodsSection): what the visitor
        // has already ticked and swapped, and where the browser saves changes.
        // 'swaps' says whether foods can be swapped and the plate's Eatwell layout used: on for every plan. A logged-in viewer is the advisor (or an
        // admin) looking at the report, so their changes are not saved over the
        // client's own.
        if (is_array($reportData['pwr']['model'] ?? null)) {
            $reportData['planState'] = YourPWR_Report_Repository::get_plan_state($guid);
            $reportData['planSave'] = [
                'url'     => rest_url('yourpwr/v1/plan-state'),
                'guid'    => $guid,
                'swaps'   => true,
                'enabled' => !is_user_logged_in(),
            ];

        }

        // "Delete this report and my details": for the person, not for an advisor
        // or admin who is logged in and checking the report.
        if (!is_user_logged_in() && YourPWR_Data_Deletion::enabled()) {
            $reportData['deleteUrl'] = YourPWR_Data_Deletion::report_url($guid);
        }

        // Lite reports carry a small "Powered by YourPWR" footer; Pro does not.
        $reportData['poweredBy'] = YourPWR_Lite_Support::show_powered_by();

        YourPWR_Output::stream((new ReportBuilder())->build($reportData));
    }
}
