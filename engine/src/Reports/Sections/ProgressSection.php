<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Your Progress" — the retake/compare feature (Simon's call, 23 Sep 2026):
 * no accounts, so a short code carried through the quiz URL is the only
 * thing linking two anonymous submissions. Every report gets a code and a
 * "Retake & Compare" link; a report generated FROM a valid code additionally
 * gets the full before/after comparison built by ProgressResolver.
 *
 * Two states, both handled here:
 *  - $reportData['progress'] absent  -> a compact "save your code" callout
 *    (first-time report, or a retake whose code didn't match anything —
 *    see YourPWR_Quiz_Controller::handle_generate()).
 *  - $reportData['progress'] present -> the full comparison: a two-series
 *    version of DashboardSection's own radar (same geometry, same CSS
 *    classes for the "now" series, so the two charts read as one visual
 *    family), a system-by-system delta list, and a callout naming the
 *    single biggest mover.
 *
 * Reads $reportData directly (rather than a narrower slice, the way most
 * other sections do) purely because it needs three independent top-level
 * keys ProgressCode/retakeUrl/progress that don't share a natural parent —
 * see ReportBuilder::build() for how they get there.
 */
class ProgressSection
{
    public function render(array $reportData): string
    {
        $code = $reportData['progressCode'] ?? null;
        $retakeUrl = $reportData['retakeUrl'] ?? null;
        $progress = $reportData['progress'] ?? null;

        if (empty($code)) {
            // No code at all means this report was generated outside the
            // normal quiz flow (e.g. a very old report refreshed in place,
            // or the standalone engine build, which has no WordPress layer
            // to generate/store a code) — nothing to show either state.
            return '';
        }

        if (!empty($progress)) {
            return $this->renderComparison($progress, $code, $retakeUrl);
        }

        return $this->renderCallout($code, $retakeUrl);
    }

    private function renderCallout(string $code, ?string $retakeUrl): string
    {
        return '
        <section class="report-section progress-section progress-section-cta">
            ' . $this->codeCard(
                $code,
                $retakeUrl,
                'Track your progress',
                'Save this code. Retake the assessment in a few months and we\'ll show you exactly what changed, body system by body system.',
                'Retake &amp; compare later &rarr;'
            ) . '
        </section>';
    }

    /**
     * The "save this code" card: one look for the first report and for a
     * retake's comparison, so the code reads the same both times.
     */
    private function codeCard(string $code, ?string $retakeUrl, string $label, string $caption, string $buttonText): string
    {
        $codeHtml = htmlspecialchars($code);

        $button = $retakeUrl !== null
            ? '<a class="progress-cta-button" href="' . htmlspecialchars($retakeUrl) . '">' . $buttonText . '</a>'
            : '';

        return '<div class="dashboard-card progress-cta-card">
                <div class="progress-cta-text">
                    <div class="dashboard-card-label">' . $label . '</div>
                    <p class="dashboard-card-caption" style="margin-bottom:10px;">' . $caption . '</p>
                    <div class="progress-code">' . $codeHtml . '</div>
                </div>
                ' . $button . '
            </div>';
    }

    /**
     * @param array{
     *     previousDate: string,
     *     systems: list<array{id: ?string, name: string, then: int, now: int, delta: int}>,
     *     biggest: ?array{id: ?string, name: string, then: int, now: int, delta: int}
     * } $progress
     */
    private function renderComparison(array $progress, string $code, ?string $retakeUrl): string
    {
        $systems = $progress['systems'];
        $biggest = $progress['biggest'];
        $previousDateLabel = htmlspecialchars($this->formatDate($progress['previousDate']));

        $callout = '';

        if ($biggest !== null && $biggest['delta'] !== 0) {
            $name = htmlspecialchars($biggest['name']);
            $direction = $biggest['delta'] < 0 ? 'down' : 'up';
            $magnitude = abs($biggest['delta']);
            $tone = $biggest['delta'] < 0
                ? 'That\'s a genuine improvement — well done.'
                : 'Worth keeping an eye on, but one system moving isn\'t a diagnosis — see what changed in your answers below.';

            $callout = '
            <div class="dashboard-card dashboard-summary">
                <p><strong>Your biggest shift: ' . $name . ', ' . $direction . ' ' . $magnitude . ' point' . ($magnitude === 1 ? '' : 's') . '.</strong> ' . $tone . '</p>
            </div>';
        } elseif ($biggest !== null) {
            $callout = '
            <div class="dashboard-card dashboard-summary">
                <p><strong>Nothing has changed much since ' . $previousDateLabel . '.</strong> Your results are holding steady across the board.</p>
            </div>';
        }

        $svg = count($systems) >= 3
            ? $this->renderComparisonRadar($systems)
            : '<p class="dashboard-card-caption">Not enough flagged systems either time to plot a shape — see the list alongside for the numbers.</p>';

        $rows = '';

        foreach ($systems as $system) {
            $improved = $system['delta'] < 0;
            $flat = $system['delta'] === 0;
            $badgeClass = $improved ? 'progress-badge-good' : ($flat ? 'progress-badge-flat' : 'progress-badge-watch');
            $arrow = $improved ? '&#9660;' : ($flat ? '&#8213;' : '&#9650;');
            $label = $improved ? 'improved' : ($flat ? 'no change' : 'worth watching');
            $magnitude = abs($system['delta']);

            $rows .= '
                <div class="progress-row">
                    <div class="progress-row-name">' . htmlspecialchars($system['name']) . '</div>
                    <div class="progress-row-scores">' . $system['then'] . ' &rarr; ' . $system['now'] . '</div>
                    <div class="progress-badge ' . $badgeClass . '">' . $arrow . ' ' . $magnitude . ' &middot; ' . $label . '</div>
                </div>';
        }

        $codeCard = $this->codeCard(
            $code,
            $retakeUrl,
            'Your code for next time',
            'Save this new code. Retake the assessment again in a few months and we\'ll show you what changed since today.',
            'Retake again in a few months &rarr;'
        );

        return '
        <section class="report-section dashboard-section progress-section">

            <h2>Your Progress</h2>

            <p class="section-intro">
                Comparing today\'s results to your check-in on ' . $previousDateLabel . '. Lower scores mean less of a priority, so a drop here is a genuine improvement.
            </p>

            <div class="dashboard-grid">
                ' . $callout . '

                <div class="dashboard-card dashboard-radar" style="grid-column:1 / span 1;">
                    <div class="dashboard-card-label">Then vs. Now</div>
                    <p class="dashboard-card-caption">Every flagged body system, then and now, on the same chart.</p>
                    ' . $svg . '
                    <div class="progress-legend">
                        <span class="progress-legend-item"><span class="legend-swatch legend-swatch-then"></span>' . $previousDateLabel . '</span>
                        <span class="progress-legend-item"><span class="legend-swatch legend-swatch-now"></span>Today</span>
                    </div>
                </div>

                <div class="dashboard-card progress-list" style="grid-column:2 / span 2;">
                    <div class="dashboard-card-label">System by system</div>
                    ' . $rows . '
                </div>
            </div>

            <div class="progress-recode-card">' . $codeCard . '</div>

        </section>';
    }

    /**
     * Same angle geometry as DashboardSection::renderRadar() (deliberately
     * duplicated rather than shared — see that class's own note on the
     * wheel/radar relationship: keeping chart-geometry methods independent
     * means a change made for one chart's sake can't disturb another's),
     * with a second overlaid polygon for the earlier snapshot. The "now"
     * series reuses the radar's existing CSS classes unchanged so it reads
     * as literally the same chart already shown elsewhere in the report;
     * only the earlier series' classes (radar-shape-then / radar-point-then)
     * are new.
     *
     * @param list<array{id: ?string, name: string, then: int, now: int, delta: int}> $systems
     */
    private function renderComparisonRadar(array $systems): string
    {
        $count = count($systems);
        $size = 300;
        $center = $size / 2;
        $maxRadius = $center - 55;
        $angleStep = (2 * M_PI) / $count;
        $startAngle = -M_PI / 2;

        $ringsSvg = '';

        foreach ([0.25, 0.5, 0.75, 1.0] as $ringFraction) {
            $points = [];
            for ($i = 0; $i < $count; $i++) {
                $angle = $startAngle + $i * $angleStep;
                $r = $maxRadius * $ringFraction;
                $points[] = round($center + $r * cos($angle), 1) . ',' . round($center + $r * sin($angle), 1);
            }
            $ringsSvg .= '<polygon class="radar-grid" points="' . implode(' ', $points) . '"/>';
        }

        $spokesSvg = '';
        $labelsSvg = '';
        $thenPoints = [];
        $nowPoints = [];
        $thenDots = '';
        $nowDots = '';

        foreach ($systems as $i => $system) {
            $angle = $startAngle + $i * $angleStep;

            $ex = $center + $maxRadius * cos($angle);
            $ey = $center + $maxRadius * sin($angle);
            $spokesSvg .= '<line class="radar-spoke" x1="' . $center . '" y1="' . $center . '" x2="' . round($ex, 1) . '" y2="' . round($ey, 1) . '"/>';

            $thenFraction = max(0, min(100, $system['then'])) / 100;
            $tx = $center + ($maxRadius * $thenFraction) * cos($angle);
            $ty = $center + ($maxRadius * $thenFraction) * sin($angle);
            $thenPoints[] = round($tx, 1) . ',' . round($ty, 1);
            $thenDots .= '<circle class="radar-point-then" cx="' . round($tx, 1) . '" cy="' . round($ty, 1) . '" r="2.5"/>';

            $nowFraction = max(0, min(100, $system['now'])) / 100;
            $nx = $center + ($maxRadius * $nowFraction) * cos($angle);
            $ny = $center + ($maxRadius * $nowFraction) * sin($angle);
            $nowPoints[] = round($nx, 1) . ',' . round($ny, 1);
            $nowDots .= '<circle class="radar-point" cx="' . round($nx, 1) . '" cy="' . round($ny, 1) . '" r="2.5"/>';

            $lx = $center + ($maxRadius + 14) * cos($angle);
            $ly = $center + ($maxRadius + 14) * sin($angle) + 3;
            $anchor = 'middle';
            if (cos($angle) > 0.3) {
                $anchor = 'start';
            } elseif (cos($angle) < -0.3) {
                $anchor = 'end';
            }
            $shortName = str_replace(' System', '', $system['name']);
            $labelsSvg .= '<text class="radar-label" x="' . round($lx, 1) . '" y="' . round($ly, 1) . '" text-anchor="' . $anchor . '">' . htmlspecialchars($shortName) . '</text>';
        }

        $thenShapeSvg = '<polygon class="radar-shape-then" points="' . implode(' ', $thenPoints) . '"/>';
        $nowShapeSvg = '<polygon class="radar-shape" points="' . implode(' ', $nowPoints) . '"/>';

        // "Then" drawn first so "Now" (the primary story) sits visually on
        // top — same ordering as the approved mockup.
        return '<svg class="radar-svg" viewBox="0 0 ' . $size . ' ' . $size . '" xmlns="http://www.w3.org/2000/svg">'
            . $ringsSvg . $spokesSvg . $thenShapeSvg . $nowShapeSvg . $thenDots . $nowDots . $labelsSvg
            . '</svg>';
    }

    /**
     * Formats a MySQL "Y-m-d H:i:s" (as stored by YourPWR_Progress_Repository,
     * which uses current_time('mysql', true) the same way
     * YourPWR_Report_Repository does) into "23 Jun 2026" — no WordPress date
     * helpers here (this class runs in the standalone engine build too),
     * just plain PHP.
     */
    private function formatDate(string $mysqlDateTime): string
    {
        $timestamp = strtotime($mysqlDateTime);

        if ($timestamp === false) {
            return $mysqlDateTime;
        }

        return gmdate('j M Y', $timestamp);
    }
}
