<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The mirror image of FoodPathwayResolver: instead of "what pathways does
 * this FOOD support", this answers "what foods reach this BODY SYSTEM, and
 * through which mechanisms and compounds" — Simon's request, 23 Sep 2026:
 * "being able to show a 'journey of nutrition'... clicking on a stylized
 * map of the body... so if people say to themselves 'I have digestive
 * issues', they can map which foods are beneficial." A deliberately
 * separate class rather than a shared refactor of FoodPathwayResolver: the
 * two resolvers read the same taxonomy files but aggregate in opposite
 * directions (per-food vs per-body-system), and keeping them independent
 * means neither one's behaviour can be disturbed by a change made for the
 * other's sake — this is a read-only, display-only view (same as
 * FoodPathwayResolver), never a scoring/recommendation input.
 *
 * Body-systems-mechanisms.json already curates, and orders by clinical
 * weight, which mechanisms belong to each body system — that curation is
 * used as-is here rather than re-derived. For each of those mechanisms,
 * the bioactive and nutrient paths (bioactive-mechanisms.json /
 * nutrient-mechanisms.json, then food-bioactives.json / food-nutrients.json)
 * are combined exactly the way FoodPathwayResolver combines them for a
 * single food, just walked in reverse to reach a ranked list of foods.
 */
final class BodySystemJourneyResolver
{
    private const CONFIDENCE_SCALE = [
        'High'     => 0.95,
        'Moderate' => 0.87,
        'Emerging' => 0.75,
        'Low'      => 0.7,
    ];

    /** Foods shown per mechanism — enough to be useful without turning one
     *  mechanism row into most of the catalogue. */
    private const MAX_FOODS_PER_MECHANISM = 10;

    private static array $cache = [];
    private static array $simplifiedCache = [];

    /** Nutrients shown per body system in the simplified journey — same
     *  reasoning as MAX_FOODS_PER_MECHANISM, just one column over. */
    private const MAX_NUTRIENTS_PER_SYSTEM = 8;

    /**
     * All the taxonomy loading/lookups buildAll() and
     * buildAllSimplified() both need — factored out (30 Sep 2026, when
     * the simplified Food -> Vitamin/Mineral -> Body System journey was
     * added) so the two variants share one read of the underlying JSON
     * and one set of lookups rather than duplicating both. Pure data
     * assembly, no aggregation — each caller does its own walk over
     * these same structures.
     */
    private static function loadContext(string $knowledgePath): array
    {
        $taxonomyPath = rtrim($knowledgePath, '/') . '/taxonomy';

        $bodySystemMechanisms = self::readJson($taxonomyPath . '/body-systems-mechanisms.json')['bodySystems'] ?? [];
        $bodySystems = self::readJson($taxonomyPath . '/body-systems.json')['bodySystems'] ?? [];
        $mechanisms = self::readJson($taxonomyPath . '/mechanisms.json')['mechanisms'] ?? [];
        $bioactiveMechanisms = self::readJson($taxonomyPath . '/bioactive-mechanisms.json')['relationships'] ?? [];
        $nutrientMechanisms = self::readJson($taxonomyPath . '/nutrient-mechanisms.json')['relationships'] ?? [];
        $foodBioactives = self::readJson($taxonomyPath . '/food-bioactives.json')['relationships'] ?? [];
        $foodNutrients = self::readJson($taxonomyPath . '/food-nutrients.json')['relationships'] ?? [];
        $bioactivesCat = self::readJson($taxonomyPath . '/bioactives.json')['bioactives'] ?? [];
        $vitamins = self::readJson($taxonomyPath . '/vitamins.json')['vitamins'] ?? [];
        $minerals = self::readJson($taxonomyPath . '/minerals.json')['minerals'] ?? [];
        $foods = self::readJson($taxonomyPath . '/foods.json')['foods'] ?? [];

        // ---- lookups ----

        $bodySystemNames = [];
        foreach ($bodySystems as $bs) {
            $bodySystemNames[$bs['id']] = $bs['name'];
        }

        $mechanismInfo = [];
        foreach ($mechanisms as $m) {
            $mechanismInfo[$m['id']] = [
                'name'         => $m['name'],
                'plainEnglish' => $m['plainEnglish'] ?? '',
                'evidence'     => $m['evidence'] ?? '',
                'evidenceSource' => $m['evidenceSource'] ?? '',
            ];
        }

        $compoundNames = [];
        foreach ($bioactivesCat as $b) {
            $compoundNames[$b['id']] = $b['name'];
        }
        foreach ($vitamins as $v) {
            $compoundNames[$v['id']] = $v['name'];
        }
        foreach ($minerals as $m) {
            $compoundNames[$m['id']] = $m['name'];
        }

        // Vitamin/mineral content, type-tagged — used only by
        // buildAllSimplified() below (the plain $compoundNames map above
        // has no room for "is this a vitamin or a mineral", which the
        // simplified journey's own display needs since it shows nutrients
        // as first-class nodes rather than folding them into a generic
        // "compound" the way the mechanism-based journey does).
        $nutrientInfo = [];
        foreach ($vitamins as $v) {
            $nutrientInfo[$v['id']] = [
                'name'           => $v['name'],
                'type'           => 'vitamin',
                'plainEnglish'   => $v['plainEnglish'] ?? '',
                'evidence'       => $v['evidence'] ?? '',
                'evidenceSource' => $v['evidenceSource'] ?? '',
            ];
        }
        foreach ($minerals as $m) {
            $nutrientInfo[$m['id']] = [
                'name'           => $m['name'],
                'type'           => 'mineral',
                'plainEnglish'   => $m['plainEnglish'] ?? '',
                'evidence'       => $m['evidence'] ?? '',
                'evidenceSource' => $m['evidenceSource'] ?? '',
            ];
        }

        $foodNames = [];
        foreach ($foods as $f) {
            $foodNames[$f['id']] = $f['name'];
        }

        // bioactive/nutrient -> mechanism links, grouped by mechanism (the
        // reverse of FoodPathwayResolver's "by bioactive"/"by nutrient"
        // grouping, since we're starting from the mechanism end here).
        $bioactiveLinksByMechanism = [];
        foreach ($bioactiveMechanisms as $bm) {
            $bioactiveLinksByMechanism[$bm['mechanism']][] = $bm;
        }

        $nutrientLinksByMechanism = [];
        foreach ($nutrientMechanisms as $nm) {
            $nutrientLinksByMechanism[$nm['mechanismId']][] = $nm;
        }

        // food<->bioactive and food<->nutrient links, grouped by compound
        // id so a mechanism's compounds can be looked up straight to their
        // foods without re-scanning the whole relationship file each time.
        // A food marked "showInDiagrams": false in foods.json (a niche food
        // that would only confuse the picture) is left out of every journey
        // diagram. It still counts everywhere else: scores and plans are
        // not touched.
        $hiddenFoods = [];
        foreach ($foods as $f) {
            if (($f['showInDiagrams'] ?? true) === false) {
                $hiddenFoods[$f['id']] = true;
            }
        }

        $foodsByBioactive = [];
        foreach ($foodBioactives as $fb) {
            if (isset($hiddenFoods[$fb['food']])) {
                continue;
            }
            $foodsByBioactive[$fb['bioactive']][] = $fb;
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

        return [
            'bodySystemMechanisms'      => $bodySystemMechanisms,
            'bodySystemNames'           => $bodySystemNames,
            'mechanismInfo'             => $mechanismInfo,
            'compoundNames'             => $compoundNames,
            'nutrientInfo'              => $nutrientInfo,
            'foodNames'                 => $foodNames,
            'bioactiveLinksByMechanism' => $bioactiveLinksByMechanism,
            'nutrientLinksByMechanism'  => $nutrientLinksByMechanism,
            'foodsByBioactive'          => $foodsByBioactive,
            'foodsByNutrient'           => $foodsByNutrient,
        ];
    }

    /**
     * @return array<string, array{name: string, description: string, mechanisms: array}>
     *         Keyed by body system id.
     */
    public static function buildAll(string $knowledgePath): array
    {
        if (isset(self::$cache[$knowledgePath])) {
            return self::$cache[$knowledgePath];
        }

        $ctx = self::loadContext($knowledgePath);

        $bodySystemMechanisms = $ctx['bodySystemMechanisms'];
        $bodySystemNames = $ctx['bodySystemNames'];
        $mechanismInfo = $ctx['mechanismInfo'];
        $compoundNames = $ctx['compoundNames'];
        $foodNames = $ctx['foodNames'];
        $bioactiveLinksByMechanism = $ctx['bioactiveLinksByMechanism'];
        $nutrientLinksByMechanism = $ctx['nutrientLinksByMechanism'];
        $foodsByBioactive = $ctx['foodsByBioactive'];
        $foodsByNutrient = $ctx['foodsByNutrient'];

        // ---- assemble ----

        $result = [];

        foreach ($bodySystemMechanisms as $bsEntry) {

            $bsId = $bsEntry['id'];

            $mechList = $bsEntry['mechanisms'] ?? [];
            usort($mechList, static fn ($a, $b) => ($b['weight'] ?? 0) <=> ($a['weight'] ?? 0));

            $mechanismRows = [];

            foreach ($mechList as $mechRef) {

                $mechanismId = $mechRef['id'];
                $info = $mechanismInfo[$mechanismId] ?? null;

                if ($info === null) {
                    continue; // deprecated/unknown mechanism id — skip rather than show a blank row
                }

                /** @var array<string, array{name: string, foodId: string, foodName: string, score: float}> $foodAccum */
                $foodAccum = [];
                $compoundNamesUsed = [];

                foreach ($bioactiveLinksByMechanism[$mechanismId] ?? [] as $bm) {

                    $compoundName = $compoundNames[$bm['bioactive']] ?? $bm['bioactive'];
                    $compoundNamesUsed[$compoundName] = true;

                    foreach ($foodsByBioactive[$bm['bioactive']] ?? [] as $fb) {
                        $score = min($fb['strength'], $bm['strength'])
                            * self::confidenceFloat($fb['confidence'])
                            * self::confidenceFloat($bm['confidence']);
                        self::accumulateFood($foodAccum, $fb['food'], $foodNames[$fb['food']] ?? $fb['food'], $compoundName, $score);
                    }
                }

                foreach ($nutrientLinksByMechanism[$mechanismId] ?? [] as $nm) {

                    $compoundName = $compoundNames[$nm['nutrientId']] ?? $nm['nutrientId'];
                    $compoundNamesUsed[$compoundName] = true;

                    foreach ($foodsByNutrient[$nm['nutrientId']] ?? [] as $fn) {
                        $score = min($fn['strength'], $nm['strength'])
                            * self::confidenceFloat($fn['confidence'])
                            * self::confidenceFloat($nm['confidence']);
                        self::accumulateFood($foodAccum, $fn['food'], $foodNames[$fn['food']] ?? $fn['food'], $compoundName, $score);
                    }
                }

                if (empty($foodAccum)) {
                    continue; // a curated mechanism with no realised food link yet — nothing to show
                }

                usort($foodAccum, static fn ($a, $b) => $b['score'] <=> $a['score']);

                $topFoods = array_slice($foodAccum, 0, self::MAX_FOODS_PER_MECHANISM);

                $mechanismRows[] = [
                    'mechanismId'  => $mechanismId,
                    'name'         => $info['name'],
                    'plainEnglish' => $info['plainEnglish'],
                    'evidence'     => $info['evidence'],
                    'evidenceSource' => $info['evidenceSource'],
                    // Curated clinical weight from body-systems-mechanisms.json
                    // (already used above to order mechanisms) — reused as-is
                    // for the mechanism->system link weight in the pathway
                    // journey diagram (PathwayJourneyDiagram), rather than
                    // re-deriving one from the food scores below, since this
                    // is the same "how important is this pathway for this
                    // system" judgement the ordering already relies on.
                    'weight'       => (float) ($mechRef['weight'] ?? 0),
                    'compounds'    => array_keys($compoundNamesUsed),
                    'foods'        => array_map(
                        static fn ($f) => [
                            'id'        => $f['foodId'],
                            'name'      => $f['foodName'],
                            'compounds' => array_values(array_unique($f['compounds'])),
                            // Additive fields for the pathway journey diagram
                            // (food->compound->mechanism link weights) — the
                            // existing flat 'compounds' array above is left
                            // untouched since BodySystemJourneyModal.php's JS
                            // already consumes it as-is.
                            'score'             => round($f['score'], 3),
                            'compoundStrengths' => array_map(
                                static fn ($s) => round($s, 3),
                                $f['compoundStrengths']
                            ),
                        ],
                        $topFoods
                    ),
                ];
            }

            $result[$bsId] = [
                'name'        => $bodySystemNames[$bsId] ?? ($bsEntry['name'] ?? $bsId),
                'description' => $bsEntry['description'] ?? '',
                'mechanisms'  => $mechanismRows,
            ];
        }

        self::$cache[$knowledgePath] = $result;

        return $result;
    }

    public static function forBodySystem(string $knowledgePath, string $bodySystemId): array
    {
        $all = self::buildAll($knowledgePath);

        return $all[$bodySystemId] ?? ['name' => $bodySystemId, 'description' => '', 'mechanisms' => []];
    }

    /**
     * The "simpler" Food -> Vitamin/Mineral -> Body System journey Simon
     * asked for (30 Sep 2026): "somehow linking foods->vitamins->body
     * system - simpler than the more complex Foods->active
     * compounds->mechanisms->body system". Walks the exact same curated
     * per-body-system mechanism list and nutrient-mechanism/food-nutrient
     * joins as buildAll() above, but the mechanism layer is used only as
     * internal plumbing to find and score the links — it never appears
     * as its own node here. Nutrients are the mid-column instead,
     * accumulated directly (a nutrient reached via two different
     * mechanisms in the same body system is shown once, at its best
     * score/weight), which is what actually makes this view simpler
     * rather than just a re-skin of the same 4-column diagram.
     *
     * Bioactives are deliberately left out of this view entirely (not
     * just deprioritised) — Simon's own request named vitamins
     * specifically ("foods->vitamins->body system"), and folding
     * bioactives back in here would just reproduce the existing
     * mechanism-based journey's breadth under a different label.
     *
     * @return array<string, array{name: string, description: string, nutrients: array}>
     *         Keyed by body system id.
     */
    public static function buildAllSimplified(string $knowledgePath): array
    {
        if (isset(self::$simplifiedCache[$knowledgePath])) {
            return self::$simplifiedCache[$knowledgePath];
        }

        $ctx = self::loadContext($knowledgePath);

        $bodySystemMechanisms = $ctx['bodySystemMechanisms'];
        $bodySystemNames = $ctx['bodySystemNames'];
        $nutrientInfo = $ctx['nutrientInfo'];
        $foodNames = $ctx['foodNames'];
        $nutrientLinksByMechanism = $ctx['nutrientLinksByMechanism'];
        $foodsByNutrient = $ctx['foodsByNutrient'];

        $result = [];

        foreach ($bodySystemMechanisms as $bsEntry) {

            $bsId = $bsEntry['id'];
            $mechList = $bsEntry['mechanisms'] ?? [];

            /** @var array<string, array> $nutrientAccum keyed by nutrientId */
            $nutrientAccum = [];

            foreach ($mechList as $mechRef) {

                $mechanismId = $mechRef['id'];
                $mechWeight = (float) ($mechRef['weight'] ?? 0);

                foreach ($nutrientLinksByMechanism[$mechanismId] ?? [] as $nm) {

                    $nutrientId = $nm['nutrientId'];
                    $info = $nutrientInfo[$nutrientId] ?? null;

                    if ($info === null) {
                        continue; // deprecated/unknown nutrient id — skip rather than show a blank row
                    }

                    if (!isset($nutrientAccum[$nutrientId])) {
                        $nutrientAccum[$nutrientId] = [
                            'nutrientId'     => $nutrientId,
                            'name'           => $info['name'],
                            'type'           => $info['type'],
                            'plainEnglish'   => $info['plainEnglish'],
                            'evidence'       => $info['evidence'],
                            'evidenceSource' => $info['evidenceSource'],
                            // The strongest curated mechanism weight this
                            // nutrient reaches this body system through —
                            // same "how important is this pathway for this
                            // system" judgement buildAll() uses for its own
                            // mechanism->system link, just attributed to
                            // the nutrient instead since the mechanism
                            // itself isn't shown here.
                            'weight'         => 0.0,
                            'foodAccum'      => [],
                        ];
                    }

                    $nutrientAccum[$nutrientId]['weight'] = max($nutrientAccum[$nutrientId]['weight'], $mechWeight);

                    foreach ($foodsByNutrient[$nutrientId] ?? [] as $fn) {
                        $score = min($fn['strength'], $nm['strength'])
                            * self::confidenceFloat($fn['confidence'])
                            * self::confidenceFloat($nm['confidence']);

                        self::accumulateFood(
                            $nutrientAccum[$nutrientId]['foodAccum'],
                            $fn['food'],
                            $foodNames[$fn['food']] ?? $fn['food'],
                            $info['name'],
                            $score
                        );
                    }
                }
            }

            if (empty($nutrientAccum)) {
                $result[$bsId] = [
                    'name'        => $bodySystemNames[$bsId] ?? ($bsEntry['name'] ?? $bsId),
                    'description' => $bsEntry['description'] ?? '',
                    'nutrients'   => [],
                ];
                continue;
            }

            $nutrientRows = [];

            foreach ($nutrientAccum as $nutrient) {

                if (empty($nutrient['foodAccum'])) {
                    continue; // a curated link with no realised food match yet — nothing to show
                }

                $foodAccum = $nutrient['foodAccum'];
                usort($foodAccum, static fn ($a, $b) => $b['score'] <=> $a['score']);
                $topFoods = array_slice($foodAccum, 0, self::MAX_FOODS_PER_MECHANISM);

                $nutrientRows[] = [
                    'nutrientId'     => $nutrient['nutrientId'],
                    'name'           => $nutrient['name'],
                    'type'           => $nutrient['type'],
                    'plainEnglish'   => $nutrient['plainEnglish'],
                    'evidence'       => $nutrient['evidence'],
                    'evidenceSource' => $nutrient['evidenceSource'],
                    'weight'         => $nutrient['weight'],
                    'foods'          => array_map(
                        static fn ($f) => [
                            'id'    => $f['foodId'],
                            'name'  => $f['foodName'],
                            'score' => round($f['score'], 3),
                        ],
                        $topFoods
                    ),
                ];
            }

            usort($nutrientRows, static fn ($a, $b) => $b['weight'] <=> $a['weight']);

            $result[$bsId] = [
                'name'        => $bodySystemNames[$bsId] ?? ($bsEntry['name'] ?? $bsId),
                'description' => $bsEntry['description'] ?? '',
                'nutrients'   => array_slice($nutrientRows, 0, self::MAX_NUTRIENTS_PER_SYSTEM),
            ];
        }

        self::$simplifiedCache[$knowledgePath] = $result;

        return $result;
    }

    public static function forBodySystemSimplified(string $knowledgePath, string $bodySystemId): array
    {
        $all = self::buildAllSimplified($knowledgePath);

        return $all[$bodySystemId] ?? ['name' => $bodySystemId, 'description' => '', 'nutrients' => []];
    }

    /**
     * The mirror lookup of forBodySystemSimplified() — "which body systems
     * does THIS nutrient reach, and how strongly" rather than "which
     * nutrients reach this body system" — added 30 Sep 2026 for
     * VitaminMineralSection's own "See which foods support X, and why"
     * journey diagram (Simon: "I still cannot see the nutritional pathway
     * diagram, similar to the 'Show which foods can support this
     * pathway'" — PathwaysSection's own per-mechanism diagram, now mirrored
     * here per-nutrient instead of per-body-system).
     *
     * buildAllSimplified() is grouped by body system (one row per nutrient
     * WITHIN each system) because that's what the "Explore by body system"
     * map needs; this just walks that same already-cached structure the
     * other way, collecting every system a given nutrient id shows up
     * under, with the same per-system 'weight' buildAllSimplified() already
     * computed (the strongest curated mechanism weight this nutrient
     * reaches that system through) — no new aggregation, just a different
     * read of data already built.
     *
     * @return list<array{id: string, name: string, weight: float}> ordered strongest-first
     */
    public static function forNutrient(string $knowledgePath, string $nutrientId): array
    {
        $all = self::buildAllSimplified($knowledgePath);

        $rows = [];

        foreach ($all as $bsId => $bsEntry) {
            foreach ($bsEntry['nutrients'] ?? [] as $nutrient) {
                if (($nutrient['nutrientId'] ?? null) !== $nutrientId) {
                    continue;
                }

                $rows[] = [
                    'id'     => $bsId,
                    'name'   => $bsEntry['name'] ?? $bsId,
                    'weight' => (float) ($nutrient['weight'] ?? 0),
                ];

                break; // a nutrient appears at most once per body system's own list
            }
        }

        usort($rows, static fn ($a, $b) => $b['weight'] <=> $a['weight']);

        return $rows;
    }

    private static function accumulateFood(array &$foodAccum, string $foodId, string $foodName, string $compoundName, float $score): void
    {
        if (!isset($foodAccum[$foodId])) {
            $foodAccum[$foodId] = [
                'foodId'            => $foodId,
                'foodName'          => $foodName,
                'compounds'         => [],
                'score'             => 0.0,
                'compoundStrengths' => [],
            ];
        }

        $foodAccum[$foodId]['compounds'][] = $compoundName;
        $foodAccum[$foodId]['score'] = max($foodAccum[$foodId]['score'], $score);

        // Per-compound strength (a food can reach the same mechanism via
        // more than one compound — e.g. two different bioactives — so this
        // keeps the strongest score seen for THIS compound specifically,
        // used to size the food->compound link in the journey diagram
        // independently of the food's overall best score above.
        $existing = $foodAccum[$foodId]['compoundStrengths'][$compoundName] ?? 0.0;
        $foodAccum[$foodId]['compoundStrengths'][$compoundName] = max($existing, $score);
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
