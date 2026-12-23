<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\FoodAvatars;
use YourPWR\Reports\Components\AdvisorContact;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Your Action Plan", the centrepiece of the report (redesigned 6 Oct 2026,
 * Simon's call: visually stunning, more prominent).
 *
 * The plan is the promise on the home page (quiz, score, plan), so it now
 * sits right under the PWR Score and Boosts, above Top Priority Foods, in
 * every reading mode:
 *
 *   Super Simple   (.pwb-super-simple-only)   the steps of every phase, nothing else
 *
 * Reads $reportData['actionPlanData'] (see ReportDataBuilder::buildActionPlanData());
 * falls back to the plain-text $reportData['actionPlan'] when that is missing.
 *
 * Steps can be ticked off. That is remembered in the visitor's own browser only
 * (localStorage, keyed by report), never sent anywhere, so it fits the "your data
 * stays with you" promise. Escaping is htmlspecialchars, not esc_*, because this
 * class also runs in the standalone engine build with no WordPress functions.
 */
class ActionPlanSection
{
    public const SMALL_PRINT = 'Steps are general food guidance, based on published nutrition research. They are not medical advice.';

    public function render(array $reportData): string
    {
        $data = $reportData['actionPlanData'] ?? null;

        if (!is_array($data) || empty($data['phases'])) {
            return $this->renderPlainFallback($reportData['actionPlan'] ?? []);
        }

        $data = self::withAdvisorStep($data, $reportData);

        $key = htmlspecialchars((string) ($reportData['guid'] ?? 'report'), ENT_QUOTES);
        $weekSteps = $this->phaseSteps($data, 'week');
        $weekCount = count($weekSteps);

        $html = '
        <section class="report-section action-plan-section" id="action-plan" data-ap-key="' . $key . '">

            <div class="ap-heading">
                <div class="ap-kicker">Your plan, in three steps</div>
                <h2>Your Action Plan</h2>
                <p class="section-intro">Built from your own results: what to do this week, over the next month and further on. Tick steps off as you go.</p>
            </div>'
            . $this->renderAdvisorNote($reportData) . '
';


        // The simple reading: steps with their tick-boxes, no explanations.
        $simplePhases = $data['phases'];

        $html .= '
            <div class="pwb-super-simple-only ap-mode-simple">'
                . $this->renderProgress($weekCount);
        $html .= $this->renderPhases($simplePhases, 'simple');
        $html .= '
            </div>

            <p class="pwr-small-print">' . htmlspecialchars(self::SMALL_PRINT) . '</p>
            ' . $this->renderScript() . '

        </section>';

        return $html;
    }

    /**
     * Adds the "book time with your Wellness Advisor" step to the end of
     * "This week" when the report has an advisor (see Components\AdvisorContact).
     * Static and public so the PDF builds the very same plan.
     *
     * @param array<string, mixed> $data the actionPlanData structure
     * @return array<string, mixed>
     */
    public static function withAdvisorStep(array $data, array $reportData): array
    {
        $step = AdvisorContact::planStep($reportData);

        if ($step === null) {
            return $data;
        }

        foreach ($data['phases'] ?? [] as $i => $phase) {
            if (($phase['key'] ?? '') === 'week') {
                $data['phases'][$i]['steps'][] = $step;
                break;
            }
        }

        return $data;
    }

    /** @return array<int, array<string, mixed>> */
    private function phaseSteps(array $data, string $phaseKey): array
    {
        foreach ($data['phases'] as $phase) {
            if (($phase['key'] ?? '') === $phaseKey) {
                return $phase['steps'] ?? [];
            }
        }

        return [];
    }

    /**
     * An optional personal note from the advisor, shown above the plan when the
     * report carries one ($reportData['advisorPlanNote'], set by the WordPress
     * plugin from the advisor's own settings; absent in the standalone engine).
     */
    private function renderAdvisorNote(array $reportData): string
    {
        $note = trim((string) ($reportData['advisorPlanNote'] ?? ''));

        if ($note === '') {
            return '';
        }

        $name = trim((string) ($reportData['consultant']['name'] ?? ''));

        return '
            <div class="ap-advisor-note">
                <div class="ap-advisor-note-label">' . ($name !== '' ? 'A note from ' . htmlspecialchars($name) : ('A note from your ' . \YourPWR\Reports\AdvisorTitle::get())) . '</div>
                <p>' . nl2br(htmlspecialchars($note)) . '</p>
            </div>';
    }


    private function renderProgress(int $total): string
    {
        if ($total < 1) {
            return '';
        }

        return '
                <div class="ap-progress" data-ap-total="' . $total . '">
                    <div class="ap-progress-text"><strong data-ap-done>0</strong> of ' . $total . ' steps done this week</div>
                    <div class="ap-progress-bar"><span class="ap-progress-fill" data-ap-fill></span></div>
                </div>';
    }

    /** @param array<int, array<string, mixed>> $phases */
    private function renderPhases(array $phases, string $mode): string
    {
        $html = '<div class="ap-phases ap-phases--' . $mode . '">';

        foreach ($phases as $phase) {
            $steps = '';
            foreach ($phase['steps'] as $step) {
                $steps .= $this->renderStep($step, $mode, (string) $phase['key']);
            }

            $html .= '
                <div class="ap-phase ap-phase--' . htmlspecialchars((string) $phase['key']) . '">
                    <div class="ap-phase-head">
                        <span class="ap-phase-number">' . (int) $phase['number'] . '</span>
                        <div>
                            <h3>' . htmlspecialchars((string) $phase['title']) . '</h3>'
                            . (($mode !== 'simple' || (string) $phase['key'] === 'week') ? '<p class="ap-phase-lead">' . htmlspecialchars((string) $phase['lead']) . '</p>' : '') . '
                        </div>
                    </div>
                    <div class="ap-steps">' . $steps . '
                    </div>
                </div>';
        }

        return $html . '</div>';
    }

    private function renderStep(array $step, string $mode, string $phaseKey): string
    {
        $id = htmlspecialchars((string) $step['id'] . '-' . $mode, ENT_QUOTES);
        $stepKey = htmlspecialchars((string) $step['id'], ENT_QUOTES);
        $title = htmlspecialchars((string) $step['title']);

        $avatar = '';
        if (!empty($step['foodId'])) {
            $avatar = '<span class="ap-avatar">' . FoodAvatars::render((string) $step['foodId'], 'pwb-icon ap-avatar-icon') . '</span>';
        }

        if (($step['kind'] ?? '') === 'advisor') {
            $image = trim((string) ($step['image'] ?? ''));
            // The calendar icon is always there; a photo sits over it and removes itself if it fails to load, so a dead image never leaves a broken-image mark.
            $avatar = '<span class="ap-avatar ap-avatar--advisor">'
                . '<svg class="pwb-icon ap-avatar-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.6" y="5.4" width="16.8" height="15" rx="2.4"/><path d="M3.6 10h16.8M8 3.6v3.6M16 3.6v3.6"/><path d="M8.6 14.2l2.2 2.2 4.4-4.6"/></svg>'
                . ($image !== '' && preg_match('#^https?://#i', $image)
                    ? '<img class="ap-avatar-photo" src="' . htmlspecialchars($image, ENT_QUOTES) . '" alt="" onerror="this.onerror=null;this.remove()">'
                    : '') . '</span>';
        }

        $chips = '';
        foreach ($step['chips'] ?? [] as $chip) {
            $chips .= '<span class="ap-chip ap-chip--' . htmlspecialchars((string) $chip['type']) . '">' . htmlspecialchars((string) $chip['label']) . '</span>';
        }
        $chips = $chips !== '' ? '<div class="ap-chips">' . $chips . '</div>' : '';

        $check = '
                            <label class="ap-check" for="' . $id . '">
                                <input type="checkbox" id="' . $id . '" data-ap-step="' . $stepKey . '"' . ($phaseKey === 'week' ? ' data-ap-week="1"' : '') . '>
                                <span class="ap-check-box" aria-hidden="true"></span>
                                <span class="ap-check-text">Done</span>
                            </label>';

        $actions = $this->renderActions($step['actions'] ?? []);

        $simpleStep = '
                        <div class="ap-step ap-step--simple' . ($actions !== '' ? ' ap-step--has-actions' : '') . '">
                            ' . $avatar . '
                            <div class="ap-step-main">
                                <div class="ap-step-title">' . $title . '</div>
                                ' . $chips . $actions . '
                            </div>' . $check . '
                        </div>';


        return $simpleStep;
    }

    /**
     * Call-to-action buttons on a step (only the advisor step has any).
     *
     * @param array<int, array{label: string, href: string, primary: bool, external: bool}> $actions
     */
    private function renderActions(array $actions): string
    {
        if (empty($actions)) {
            return '';
        }

        $html = '';
        foreach ($actions as $action) {
            $html .= '<a class="ap-btn ap-btn--' . (!empty($action['primary']) ? 'primary' : 'secondary') . '" href="'
                . htmlspecialchars((string) $action['href'], ENT_QUOTES) . '"'
                . (!empty($action['external']) ? ' target="_blank" rel="noopener"' : '') . '>'
                . htmlspecialchars((string) $action['label']) . '</a>';
        }

        return '<div class="ap-actions">' . $html . '</div>';
    }


    /**
     * The old plain lists, used only when a report carries no structured plan
     * (for example one generated before the PWR Score existed).
     *
     * @param array<string, string[]> $actionPlan
     */
    private function renderPlainFallback(array $actionPlan): string
    {
        if (empty($actionPlan)) {
            return '';
        }

        $groups = '';

        foreach ($actionPlan as $heading => $actions) {
            if (empty($actions)) {
                continue;
            }

            $items = '';
            foreach ($actions as $action) {
                $items .= '<li>' . htmlspecialchars((string) $action) . '</li>';
            }

            $groups .= '
                <div class="dashboard-card action-plan-group">
                    <h3>' . htmlspecialchars((string) $heading) . '</h3>
                    <ul class="action-plan-list">' . $items . '</ul>
                </div>';
        }

        if ($groups === '') {
            return '';
        }

        return '
        <section class="report-section action-plan-section" id="action-plan">

            <h2>Your Action Plan</h2>

            <p class="section-intro">Small, practical steps drawn from your own results. Start with this week, and come back to the rest as you go.</p>

            <div class="action-plan-grid">' . $groups . '
            </div>

        </section>';
    }

    /**
     * Remembers ticked steps in this browser only (localStorage, keyed by the
     * report), keeps the same step in step across the three reading modes, and
     * drives the "this week" progress bar. Wrapped in try/catch because
     * localStorage can be blocked (private windows, strict settings); the plan
     * simply works without remembering in that case.
     */
    private function renderScript(): string
    {
        $js = '(function () {
    var section = document.getElementById(\'action-plan\');
    if (!section) { return; }
    var storeKey = \'pwr-plan:\' + (section.getAttribute(\'data-ap-key\') || \'report\');
    var done = {};
    try { done = JSON.parse(window.localStorage.getItem(storeKey) || \'{}\') || {}; } catch (e) { done = {}; }

    function refresh() {
        var week = {};
        var boxes = section.querySelectorAll(\'input[data-ap-step]\');
        Array.prototype.forEach.call(boxes, function (box) {
            var id = box.getAttribute(\'data-ap-step\');
            box.checked = !!done[id];
            var card = box.closest(\'.ap-step\');
            if (card) { card.classList.toggle(\'ap-step--done\', box.checked); }
            if (box.getAttribute(\'data-ap-week\')) { week[id] = !!done[id]; }
        });
        var total = Object.keys(week).length;
        var count = Object.keys(week).filter(function (k) { return week[k]; }).length;
        Array.prototype.forEach.call(section.querySelectorAll(\'.ap-progress\'), function (p) {
            var d = p.querySelector(\'[data-ap-done]\');
            var f = p.querySelector(\'[data-ap-fill]\');
            if (d) { d.textContent = String(count); }
            if (f) { f.style.width = (total ? Math.round(count / total * 100) : 0) + \'%\'; }
        });
    }

    section.addEventListener(\'change\', function (e) {
        var box = e.target;
        if (!box || !box.getAttribute || !box.getAttribute(\'data-ap-step\')) { return; }
        var id = box.getAttribute(\'data-ap-step\');
        if (box.checked) { done[id] = 1; } else { delete done[id]; }
        try { window.localStorage.setItem(storeKey, JSON.stringify(done)); } catch (e2) { /* not remembered */ }
        refresh();
    });

    refresh();
})();';

        return \YourPWR_Assets::script($js);
    }
}
