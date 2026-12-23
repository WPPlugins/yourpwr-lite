<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Backs the [yourpwr_vitamin_mineral_reference] page (see
 * YourPWR_Vitamin_Mineral_Reference) — a standalone, browsable "every vitamin
 * and mineral in our database" catalogue, the nutrient-side counterpart to
 * YourPWR_Food_Reference's food catalogue. Simon's request, 30 Sep 2026: "so,
 * lets now talk about the vitamin/mineral knowledgebase, similar to the
 * Food Reference. I think that would be really useful for people to be
 * able to explore."
 *
 * vitamins.json/minerals.json already carry every descriptive field this
 * page needs directly (plainEnglish, primaryAction, description, evidence,
 * deficiencySignal, citations, and a free-text foodSources string) — but,
 * like a bioactive (see EvidenceLibraryResolver::buildBioactiveBodySystems()),
 * neither file carries a primaryBodySystems field of its own. Body-system
 * tags here are derived the same way that resolver derives a bioactive's:
 * walk nutrient-mechanisms.json to the mechanism(s) a nutrient links to,
 * and borrow those mechanisms' own primaryBodySystems.
 *
 * A structured, ranked "which real foods actually deliver this" list is
 * also built per nutrient, from food-nutrients.json's reverse relationships
 * — the same food<->nutrient join BodySystemJourneyResolver uses for its
 * own simplified journey, just grouped by nutrient instead of by body
 * system. Kept as an independent resolver rather than folded into either
 * of those (same reasoning BodySystemJourneyResolver's own docblock gives
 * for staying separate from FoodPathwayResolver): this reads the same
 * taxonomy files but aggregates in yet another direction (per-nutrient,
 * for a generic catalogue rather than a personalised report or a
 * body-system-first view), and keeping it independent means none of the
 * three resolvers' behaviour can be disturbed by a change made for
 * another's sake.
 *
 * Read-only, display-only — never a scoring/recommendation input.
 */
final class NutrientReferenceResolver
{
    private static array $cache = [];

    /** Foods shown per nutrient — same ceiling FoodPathwayResolver/
     *  BodySystemJourneyResolver use for their own food lists. */
    private const MAX_FOODS_PER_NUTRIENT = 12;

    private const CONFIDENCE_SCALE = [
        'High'     => 0.95,
        'Moderate' => 0.87,
        'Emerging' => 0.75,
        'Low'      => 0.7,
    ];

    /**
     * @return array{
     *   entries: list<array{id: string, type: string, name: string,
     *     subcategory: string, plainEnglish: string, primaryAction: string,
     *     description: string, evidence: string, evidenceSource: string,
     *     foodSourcesText: string, deficiencySignal: string,
     *     citations: list<array{title: string, publication: string,
     *     year: ?int, url: string}>, bodySystems: list<array{id: string,
     *     name: string}>, foods: list<array{id: string, name: string}>}>,
     *   bodySystems: list<array{id: string, name: string}>
     * }
     */
    public static function buildAll(string $knowledgePath): array
    {
        if (isset(self::$cache[$knowledgePath])) {
            return self::$cache[$knowledgePath];
        }

        $taxonomyPath = rtrim($knowledgePath, '/') . '/taxonomy';

        $vitamins = self::readJson($taxonomyPath . '/vitamins.json')['vitamins'] ?? [];
        $minerals = self::readJson($taxonomyPath . '/minerals.json')['minerals'] ?? [];
        $bodySystemRows = self::readJson($taxonomyPath . '/body-systems.json')['bodySystems'] ?? [];
        $mechanisms = self::readJson($taxonomyPath . '/mechanisms.json')['mechanisms'] ?? [];
        $nutrientMechanisms = self::readJson($taxonomyPath . '/nutrient-mechanisms.json')['relationships'] ?? [];
        $foodNutrients = self::readJson($taxonomyPath . '/food-nutrients.json')['relationships'] ?? [];
        $foods = self::readJson($taxonomyPath . '/foods.json')['foods'] ?? [];

        $bodySystemNames = [];
        foreach ($bodySystemRows as $bs) {
            $bodySystemNames[$bs['id']] = $bs['name'];
        }

        $mechanismBodySystems = [];
        foreach ($mechanisms as $m) {
            $mechanismBodySystems[$m['id']] = $m['primaryBodySystems'] ?? [];
        }

        $nutrientBodySystemIds = self::buildNutrientBodySystems($nutrientMechanisms, $mechanismBodySystems);

        $foodNames = [];
        foreach ($foods as $f) {
            $foodNames[$f['id']] = $f['name'];
        }

        // Reverse lookup: nutrient id -> every food that carries it, with
        // that food's own strength/confidence for this nutrient specifically
        // — the same shape BodySystemJourneyResolver::loadContext() builds
        // for its own foodsByNutrient, just assembled here directly since
        // this is a standalone catalogue view with no body-system grouping
        // above it.
        // Foods marked "showInDiagrams": false in foods.json are left out here
        // too (same rule as BodySystemJourneyResolver).
        $hiddenFoods = [];
        foreach ($foods as $f) {
            if (($f['showInDiagrams'] ?? true) === false) {
                $hiddenFoods[$f['id']] = true;
            }
        }

        $foodsByNutrient = [];
        foreach ($foodNutrients as $entry) {
            if (isset($hiddenFoods[$entry['foodId']])) {
                continue;
            }
            foreach ($entry['nutrients'] ?? [] as $n) {
                $foodsByNutrient[$n['id']][] = [
                    'food'       => $entry['foodId'],
                    'strength'   => $n['strength'],
                    'confidence' => $n['confidence'],
                ];
            }
        }

        $entries = [];
        $bodySystemsUsed = [];

        foreach ($vitamins as $row) {
            $entries[] = self::buildEntry($row, 'vitamin', $bodySystemNames, $nutrientBodySystemIds, $foodsByNutrient, $foodNames, $bodySystemsUsed);
        }

        foreach ($minerals as $row) {
            $entries[] = self::buildEntry($row, 'mineral', $bodySystemNames, $nutrientBodySystemIds, $foodsByNutrient, $foodNames, $bodySystemsUsed);
        }

        // Alphabetical, like YourPWR_Food_Reference's own catalogue — this is a
        // browsable reference a visitor searches/scans by name, not a
        // ranked "strongest evidence first" list the way the Evidence
        // Library page is.
        usort($entries, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        $bodySystemFilterList = [];
        foreach ($bodySystemRows as $bs) {
            if (isset($bodySystemsUsed[$bs['id']])) {
                $bodySystemFilterList[] = ['id' => $bs['id'], 'name' => $bs['name']];
            }
        }

        $result = [
            'entries'     => $entries,
            'bodySystems' => $bodySystemFilterList,
        ];

        self::$cache[$knowledgePath] = $result;

        return $result;
    }

    /**
     * @param array<string,string> $bodySystemNames
     * @param array<string,list<string>> $nutrientBodySystemIds
     * @param array<string,list<array{food:string,strength:int,confidence:string}>> $foodsByNutrient
     * @param array<string,string> $foodNames
     * @param array<string,bool> $bodySystemsUsed
     */
    private static function buildEntry(
        array $row,
        string $type,
        array $bodySystemNames,
        array $nutrientBodySystemIds,
        array $foodsByNutrient,
        array $foodNames,
        array &$bodySystemsUsed
    ): array {
        $id = $row['id'];

        $bodySystems = [];
        foreach ($nutrientBodySystemIds[$id] ?? [] as $bsId) {
            $bodySystems[] = ['id' => $bsId, 'name' => $bodySystemNames[$bsId] ?? $bsId];
            $bodySystemsUsed[$bsId] = true;
        }

        $foodRows = [];
        foreach ($foodsByNutrient[$id] ?? [] as $fn) {
            $foodRows[] = [
                'id'    => $fn['food'],
                'name'  => $foodNames[$fn['food']] ?? $fn['food'],
                'score' => $fn['strength'] * self::confidenceFloat($fn['confidence']),
            ];
        }

        usort($foodRows, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $foodRows = array_slice($foodRows, 0, self::MAX_FOODS_PER_NUTRIENT);

        // 'score' was only ever needed to rank the list above — drop it so
        // the embedded per-nutrient payload doesn't carry an internal
        // number no part of the front end ever reads.
        $foodRows = array_map(static fn ($f) => ['id' => $f['id'], 'name' => $f['name']], $foodRows);

        return [
            'id'               => $id,
            'type'             => $type,
            'name'             => $row['name'] ?? '',
            'subcategory'      => $row['subcategory'] ?? '',
            'plainEnglish'     => $row['plainEnglish'] ?? '',
            'primaryAction'    => $row['primaryAction'] ?? '',
            'description'      => $row['description'] ?? '',
            'evidence'         => $row['evidence'] ?? '',
            'evidenceSource'   => $row['evidenceSource'] ?? '',
            'foodSourcesText'  => $row['foodSources'] ?? '',
            'deficiencySignal' => $row['deficiencySignal'] ?? '',
            'testedBy'         => $row['testedBy'] ?? '',
            'whenToSeeGP'      => $row['whenToSeeGP'] ?? '',
            'signalReliability' => $row['signalReliability'] ?? '',
            'citations'        => $row['citations'] ?? [],
            'bodySystems'      => $bodySystems,
            'foods'            => $foodRows,
        ];
    }

    /**
     * A vitamin/mineral carries no primaryBodySystems of its own (same gap
     * a bioactive has) — so its body-system tags are borrowed from
     * whichever mechanism(s) nutrient-mechanisms.json links it to. See
     * EvidenceLibraryResolver::buildBioactiveBodySystems(), which this
     * mirrors field-for-field except for the relationship file's own key
     * names (nutrientId/mechanismId here vs bioactive/mechanism there).
     *
     * @param array<int,array<string,mixed>> $nutrientMechanisms
     * @param array<string,list<string>> $mechanismBodySystems
     * @return array<string,list<string>> nutrient id => unique body system ids
     */
    private static function buildNutrientBodySystems(array $nutrientMechanisms, array $mechanismBodySystems): array
    {
        $result = [];

        foreach ($nutrientMechanisms as $nm) {
            $nutrientId = $nm['nutrientId'] ?? null;
            $mechanismId = $nm['mechanismId'] ?? null;

            if (!$nutrientId || !$mechanismId) {
                continue;
            }

            foreach ($mechanismBodySystems[$mechanismId] ?? [] as $bsId) {
                $result[$nutrientId][$bsId] = true; // dedupe via key
            }
        }

        return array_map('array_keys', $result);
    }

    private static function confidenceFloat(string $label): float
    {
        return self::CONFIDENCE_SCALE[$label] ?? 0.7;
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
