<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Backs the [yourpwr_evidence_library] page (see YourPWR_Evidence_Library) — a
 * standalone, browsable "here's exactly what backs every claim in your
 * report" catalogue, built from mechanisms.json's and bioactives.json's
 * own evidence/evidenceSource/citations fields directly (no per-food or
 * per-person aggregation needed for the mechanism half: unlike
 * BodySystemJourneyResolver, that reads one flat, already-complete
 * taxonomy file rather than combining several relationship files). The
 * bioactive half is the one exception — a bioactive carries no
 * primaryBodySystems of its own, so its body-system tags are derived by
 * walking bioactive-mechanisms.json to the mechanism(s) it's linked to
 * and borrowing theirs (see buildBioactiveBodySystems()).
 *
 * Simon's request, 23 Sep 2026, off the back of the evidence-badge rollout
 * ("Evidence: Moderate — Draws on: NHS" now shown throughout the report):
 * a dedicated trust-building page listing every sourced claim in one
 * place, browsable independently of taking the quiz — the same
 * "identical for every visitor" reasoning that put the Food Reference
 * page on its own URL rather than embedded in each report (see
 * YourPWR_Food_Reference's own docblock) applies here too.
 *
 * Extended 26 Sep 2026 (Simon's call) two ways: bioactives.json's ~177
 * entries are now included alongside mechanisms.json's, not just
 * mechanisms — and both may now carry a `citations` array of specific,
 * individually-verified sources (see mechanisms-schema.json/
 * bioactive-schema.json's own field docs), surfaced on each card
 * alongside the existing evidence-grade/source badge. `evidenceSource`
 * itself deliberately stays a general named body (schema's own words:
 * "not a citation to a specific paper") — `citations` is the new,
 * separate field for that.
 *
 * Read-only, display-only — same as BodySystemJourneyResolver/
 * FoodPathwayResolver, never a scoring/recommendation input.
 */
final class EvidenceLibraryResolver
{
    private static array $cache = [];

    /**
     * @return array{
     *   entries: list<array{id: string, type: string, name: string, category: string,
     *     plainEnglish: string, evidence: string, evidenceSource: string,
     *     guardrail: string, citations: list<array{title: string, publication: string,
     *     year: ?int, url: string}>, bodySystems: list<array{id: string, name: string}>}>,
     *   evidenceGrades: array<string, int>,
     *   sources: array<string, int>,
     *   bodySystems: list<array{id: string, name: string}>
     * }
     */
    public static function buildAll(string $knowledgePath): array
    {
        if (isset(self::$cache[$knowledgePath])) {
            return self::$cache[$knowledgePath];
        }

        $taxonomyPath = rtrim($knowledgePath, '/') . '/taxonomy';

        $mechanisms = self::readJson($taxonomyPath . '/mechanisms.json')['mechanisms'] ?? [];
        $bioactives = self::readJson($taxonomyPath . '/bioactives.json')['bioactives'] ?? [];
        $bodySystemRows = self::readJson($taxonomyPath . '/body-systems.json')['bodySystems'] ?? [];

        $bodySystemNames = [];
        foreach ($bodySystemRows as $bs) {
            $bodySystemNames[$bs['id']] = $bs['name'];
        }

        // Bioactive -> body system(s), borrowed from whichever mechanism(s)
        // it's linked to (a bioactive has no primaryBodySystems of its own).
        $bioactiveBodySystemIds = self::buildBioactiveBodySystems($taxonomyPath, $mechanisms);

        $entries = [];
        $evidenceGrades = [];
        $sources = [];
        $bodySystemsUsed = []; // id => true, preserving which ones actually have entries

        foreach ($mechanisms as $mechanism) {

            // Same "Active only" convention FoodPathwayResolver/
            // BodySystemJourneyResolver implicitly follow by only walking
            // realised relationships — a retired/deprecated mechanism
            // (status other than Active) shouldn't appear as if it's still
            // backing anything shown in a live report. Every row in the
            // current taxonomy happens to be Active, but this keeps the
            // page correct if that ever changes.
            if (($mechanism['status'] ?? 'Active') !== 'Active') {
                continue;
            }

            $evidence = $mechanism['evidence'] ?? '';
            $source = $mechanism['evidenceSource'] ?? '';

            if ($evidence === '' || $source === '') {
                continue; // nothing to show without both halves of the citation
            }

            $bodySystems = [];
            foreach ($mechanism['primaryBodySystems'] ?? [] as $bsId) {
                $bodySystems[] = [
                    'id'   => $bsId,
                    'name' => $bodySystemNames[$bsId] ?? $bsId,
                ];
                $bodySystemsUsed[$bsId] = true;
            }

            $entries[] = [
                'id'             => $mechanism['id'],
                'type'           => 'mechanism',
                'name'           => $mechanism['name'] ?? '',
                'category'       => $mechanism['category'] ?? '',
                'plainEnglish'   => $mechanism['plainEnglish'] ?? '',
                'evidence'       => $evidence,
                'evidenceSource' => $source,
                'guardrail'      => $mechanism['guardrail'] ?? '',
                'citations'      => $mechanism['citations'] ?? [],
                'bodySystems'    => $bodySystems,
            ];

            $evidenceGrades[$evidence] = ($evidenceGrades[$evidence] ?? 0) + 1;
            $sources[$source] = ($sources[$source] ?? 0) + 1;
        }

        foreach ($bioactives as $bioactive) {

            if (($bioactive['status'] ?? 'Active') !== 'Active') {
                continue;
            }

            $evidence = $bioactive['evidence'] ?? '';
            $source = $bioactive['evidenceSource'] ?? '';

            if ($evidence === '' || $source === '') {
                continue;
            }

            $bodySystems = [];
            foreach ($bioactiveBodySystemIds[$bioactive['id']] ?? [] as $bsId) {
                $bodySystems[] = [
                    'id'   => $bsId,
                    'name' => $bodySystemNames[$bsId] ?? $bsId,
                ];
                $bodySystemsUsed[$bsId] = true;
            }

            $entries[] = [
                'id'             => $bioactive['id'],
                'type'           => 'bioactive',
                'name'           => $bioactive['name'] ?? '',
                // Bioactives use category+subcategory (e.g. "Polyphenols" /
                // "Flavonoids") rather than a mechanism's single free-text
                // category — combine them so the card shows the same kind
                // of specific, one-line categorisation either way.
                'category'       => trim(($bioactive['category'] ?? '') . (($bioactive['subcategory'] ?? '') !== '' ? ' — ' . $bioactive['subcategory'] : '')),
                'plainEnglish'   => $bioactive['plainEnglish'] ?? '',
                'evidence'       => $evidence,
                'evidenceSource' => $source,
                'guardrail'      => '', // bioactive-schema.json has no guardrail field
                'citations'      => $bioactive['citations'] ?? [],
                'bodySystems'    => $bodySystems,
            ];

            $evidenceGrades[$evidence] = ($evidenceGrades[$evidence] ?? 0) + 1;
            $sources[$source] = ($sources[$source] ?? 0) + 1;
        }

        // Strongest evidence first, then alphabetical — a prospect skimming
        // this page for reassurance should see the best-supported claims
        // before the merely-plausible ones, same ordering principle
        // body-systems-mechanisms.json's own curated "weight" already
        // applies to the per-system pathway lists elsewhere in the report.
        $evidenceRank = ['High' => 3, 'Moderate' => 2, 'Emerging' => 1, 'Low' => 0];

        usort($entries, static function (array $a, array $b) use ($evidenceRank): int {
            $rankA = $evidenceRank[$a['evidence']] ?? -1;
            $rankB = $evidenceRank[$b['evidence']] ?? -1;

            return $rankB <=> $rankA ?: strcasecmp($a['name'], $b['name']);
        });

        arsort($evidenceGrades);
        arsort($sources);

        $bodySystemFilterList = [];
        foreach ($bodySystemRows as $bs) {
            if (isset($bodySystemsUsed[$bs['id']])) {
                $bodySystemFilterList[] = ['id' => $bs['id'], 'name' => $bs['name']];
            }
        }

        $result = [
            'entries'        => $entries,
            'evidenceGrades' => $evidenceGrades,
            'sources'        => $sources,
            'bodySystems'    => $bodySystemFilterList,
        ];

        self::$cache[$knowledgePath] = $result;

        return $result;
    }

    /**
     * The subset of buildAll()'s entries backing one particular person's
     * own report — used by YourPWR_Pdf_Renderer's "Evidence Behind Your
     * Report" appendix (23 Sep 2026, Simon's call: a personalised
     * appendix of just the mechanisms actually referenced in that
     * person's own Wellness Priorities detail, rather than reprinting the
     * full 106-entry library in every single PDF). Reuses buildAll()'s
     * cached, already-sorted (evidence grade, then name) result and just
     * filters it down, so ordering stays identical to the full page.
     *
     * @param string[] $mechanismIds
     * @return list<array{id: string, name: string, category: string,
     *   plainEnglish: string, evidence: string, evidenceSource: string,
     *   guardrail: string, bodySystems: list<array{id: string, name: string}>}>
     */
    public static function forMechanismIds(string $knowledgePath, array $mechanismIds): array
    {
        $wanted = array_flip(array_unique($mechanismIds));

        if (empty($wanted)) {
            return [];
        }

        $all = self::buildAll($knowledgePath)['entries'];

        return array_values(array_filter(
            $all,
            static fn (array $entry): bool => isset($wanted[$entry['id']])
        ));
    }

    /**
     * A bioactive carries no primaryBodySystems of its own (unlike a
     * mechanism) — so its body-system tags for this page are borrowed from
     * whichever mechanism(s) bioactive-mechanisms.json links it to. A
     * bioactive linked to several mechanisms across different systems
     * (e.g. one that both binds bile acids AND feeds gut bacteria) picks
     * up all of them; a bioactive with no recorded mechanism link at all
     * simply gets an empty list, same as a mechanism with an empty
     * primaryBodySystems would (schema forbids that case for mechanisms,
     * but bioactive-mechanisms.json coverage isn't guaranteed complete).
     *
     * @param array<int,array<string,mixed>> $mechanisms
     * @return array<string,list<string>> bioactive id => unique body system ids
     */
    private static function buildBioactiveBodySystems(string $taxonomyPath, array $mechanisms): array
    {
        $mechanismBodySystems = [];
        foreach ($mechanisms as $mechanism) {
            $mechanismBodySystems[$mechanism['id']] = $mechanism['primaryBodySystems'] ?? [];
        }

        $relationships = self::readJson($taxonomyPath . '/bioactive-mechanisms.json')['relationships'] ?? [];

        $result = [];
        foreach ($relationships as $rel) {
            $bioactiveId = $rel['bioactive'] ?? null;
            $mechanismId = $rel['mechanism'] ?? null;

            if (!$bioactiveId || !$mechanismId) {
                continue;
            }

            foreach ($mechanismBodySystems[$mechanismId] ?? [] as $bsId) {
                $result[$bioactiveId][$bsId] = true; // dedupe via key
            }
        }

        return array_map('array_keys', $result);
    }

    private static function readJson(string $path): array
    {
        if (!file_exists($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}
