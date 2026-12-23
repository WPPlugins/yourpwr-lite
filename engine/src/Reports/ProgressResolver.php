<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Compares two snapshots of a person's body-system scores — the current
 * report being generated against an earlier one they opted to track via a
 * "retake and compare" code (Simon's call, 23 Sep 2026: no accounts, so a
 * short random code carried through the quiz URL is the only thing linking
 * two otherwise-anonymous submissions — see YourPWR_Progress_Repository in the
 * WordPress plugin, which stores/retrieves the snapshots this class
 * compares).
 *
 * Deliberately compares body-system scores only, not individual mechanism
 * scores — see the class docblock on YourPWR_Progress_Repository for why:
 * mechanism-level detail is more sensitive to the taxonomy changing between
 * two takes (a new mechanism added, a weighting tweak) than to anything the
 * person actually did differently, and a "this got worse" reading driven by
 * a content update rather than their own answers would undermine trust in
 * the whole feature. The 10 body-system scores are the stable, meaningful
 * comparison surface.
 *
 * A pure, read-only comparison — this never writes anything and has no
 * WordPress dependency, so it works the same way in the standalone engine
 * build and is trivial to test in isolation (see the reproduction harness
 * used throughout this project for exactly that).
 */
final class ProgressResolver
{
    /**
     * @param list<array{id: ?string, name: string, score: int}> $currentRadarSystems
     *        ReportDataBuilder::buildDashboard()'s 'radarSystems' for the
     *        report being generated right now.
     * @param list<array{id: ?string, name: string, score: int}> $previousRadarSystems
     *        The same shape, decoded from the earlier snapshot's stored
     *        scores JSON.
     * @param string $previousDate ISO 8601 (or MySQL datetime) timestamp of
     *        when the earlier snapshot was taken — display-formatted by the
     *        caller, not here (this class has no WordPress date helpers).
     *
     * @return array{
     *     previousDate: string,
     *     systems: list<array{id: ?string, name: string, then: int, now: int, delta: int}>,
     *     biggest: ?array{id: ?string, name: string, then: int, now: int, delta: int}
     * }
     */
    public static function compare(array $currentRadarSystems, array $previousRadarSystems, string $previousDate): array
    {
        // Both lists only ever contain systems that scored > 0 (see
        // buildDashboard()) — a system missing from one side genuinely
        // means "no longer/not yet a flagged priority", i.e. a real 0, not
        // a gap in the data. Keyed by id (falling back to name for the rare
        // case an id is missing) so a system that drops off the list
        // entirely between takes still shows up as a full recovery to 0,
        // which is worth celebrating rather than silently discarding.
        $then = [];
        $names = [];

        foreach ($previousRadarSystems as $system) {
            $key = $system['id'] ?? $system['name'];
            $then[$key] = (int) ($system['score'] ?? 0);
            $names[$key] = $system['name'] ?? $key;
        }

        $now = [];

        foreach ($currentRadarSystems as $system) {
            $key = $system['id'] ?? $system['name'];
            $now[$key] = (int) ($system['score'] ?? 0);
            $names[$key] = $system['name'] ?? $key;
        }

        $allKeys = array_unique(array_merge(array_keys($then), array_keys($now)));

        $systems = [];

        foreach ($allKeys as $key) {
            $thenScore = $then[$key] ?? 0;
            $nowScore = $now[$key] ?? 0;

            $systems[] = [
                'id'    => is_string($key) && str_starts_with($key, 'BS') ? $key : null,
                'name'  => $names[$key],
                'then'  => $thenScore,
                'now'   => $nowScore,
                'delta' => $nowScore - $thenScore,
            ];
        }

        // Most improved (most negative delta) first, matching the "system
        // by system" list order agreed in the mockup — the good news leads.
        usort($systems, fn($a, $b) => $a['delta'] <=> $b['delta']);

        // The single biggest mover in EITHER direction, for the headline
        // callout — an improvement is the expected, hoped-for story, but a
        // system that got meaningfully worse is exactly as newsworthy and
        // shouldn't be hidden just because a bigger improvement exists
        // elsewhere in the same report.
        $biggest = null;

        foreach ($systems as $system) {
            if ($biggest === null || abs($system['delta']) > abs($biggest['delta'])) {
                $biggest = $system;
            }
        }

        return [
            'previousDate' => $previousDate,
            'systems'      => $systems,
            'biggest'      => $biggest,
        ];
    }
}
