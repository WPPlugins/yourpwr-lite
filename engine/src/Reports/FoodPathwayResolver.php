<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Resolves, for any food in the catalogue, the full set of wellness
 * pathways (mechanisms + the body systems they support) that food can
 * reach — via its bioactives (the same bridge FoodMechanismsBuilder
 * already pre-computes into food-mechanisms.json) AND via its vitamins/
 * minerals (food-nutrients.json x nutrient-mechanisms.json), which
 * food-mechanisms.json does NOT cover — see this class's own docblock
 * note below.
 *
 * Built for two DISPLAY surfaces — the food-info popup (FoodInfoModal,
 * extended to show a food's linked pathways) and the Food Reference page
 * (YourPWR_Food_Reference) — not for scoring or recommendation. It never
 * feeds into which foods get recommended to a person; that remains
 * FoodResolver's job, unchanged, via food-mechanisms.json alone.
 *
 * IMPORTANT, flagged for Simon rather than silently worked around: the
 * live recommendation engine (FoodResolver, via food-mechanisms.json)
 * only follows the bioactive path. A food's vitamin/mineral content
 * currently has NO route into which foods get recommended for a
 * mechanism — only into the separate "Key Nutrients" dashboard widget.
 * Several of today's mechanism-coverage additions (hair/nail keratin,
 * skin photoprotection, airway reactivity/barrier, muscle protein
 * synthesis) lean heavily on nutrients (Iron, Zinc, Biotin, Vitamin D,
 * Magnesium, Vitamin A), so as things stand those mechanisms can score
 * highly for a person without a single food actually being recommended
 * for them via the nutrient route — this resolver's nutrient-path
 * computation is what lets the Food Reference page and popup show that
 * connection to a curious visitor even though the recommendation engine
 * itself doesn't act on it yet. Extending FoodResolver to do the same
 * would be a real, separate engineering decision (it would change which
 * foods get recommended, site-wide) — deliberately not done here.
 */
final class FoodPathwayResolver
{
    private const CONFIDENCE_SCALE = [
        'High'     => 0.95,
        'Moderate' => 0.87,
        'Emerging' => 0.75,
        'Low'      => 0.7,
    ];

    /** Cache of the built lookup, keyed by knowledgePath, so repeat calls
     * within one request (report + popup, or many tiles on the reference
     * page) only pay the JSON-parsing cost once. */
    private static array $cache = [];

    /**
     * @return array<string, array{pathways: array, noObservedBenefit: bool}>
     *         Keyed by food id.
     */
    public static function buildAll(string $knowledgePath): array
    {
        if (isset(self::$cache[$knowledgePath])) {
            return self::$cache[$knowledgePath];
        }

        $taxonomyPath = rtrim($knowledgePath, '/') . '/taxonomy';

        $foodBioactives = self::readJson($taxonomyPath . '/food-bioactives.json')['relationships'] ?? [];
        $bioactiveMechanisms = self::readJson($taxonomyPath . '/bioactive-mechanisms.json')['relationships'] ?? [];
        $foodNutrients = self::readJson($taxonomyPath . '/food-nutrients.json')['relationships'] ?? [];
        $nutrientMechanisms = self::readJson($taxonomyPath . '/nutrient-mechanisms.json')['relationships'] ?? [];
        $mechanisms = self::readJson($taxonomyPath . '/mechanisms.json')['mechanisms'] ?? [];
        $bodySystems = self::readJson($taxonomyPath . '/body-systems.json')['bodySystems'] ?? [];
        $bioactivesCat = self::readJson($taxonomyPath . '/bioactives.json')['bioactives'] ?? [];
        $vitamins = self::readJson($taxonomyPath . '/vitamins.json')['vitamins'] ?? [];
        $minerals = self::readJson($taxonomyPath . '/minerals.json')['minerals'] ?? [];

        // ---- lookups ----

        $bodySystemNames = [];
        foreach ($bodySystems as $bs) {
            $bodySystemNames[$bs['id']] = $bs['name'];
        }

        $mechanismInfo = [];
        foreach ($mechanisms as $m) {
            $mechanismInfo[$m['id']] = [
                'name'        => $m['name'],
                'plainEnglish' => $m['plainEnglish'] ?? '',
                'evidence'    => $m['evidence'] ?? '',
                'evidenceSource' => $m['evidenceSource'] ?? '',
                'bodySystems' => array_map(
                    static fn ($bsId) => $bodySystemNames[$bsId] ?? $bsId,
                    $m['primaryBodySystems'] ?? []
                ),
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

        $mechanismsByBioactive = [];
        foreach ($bioactiveMechanisms as $bm) {
            $mechanismsByBioactive[$bm['bioactive']][] = $bm;
        }

        $mechanismsByNutrient = [];
        foreach ($nutrientMechanisms as $nm) {
            $mechanismsByNutrient[$nm['nutrientId']][] = [
                'mechanism'  => $nm['mechanismId'],
                'strength'   => $nm['strength'],
                'confidence' => $nm['confidence'],
            ];
        }

        // ---- per-food contributor accumulation ----

        /** @var array<string, array<string, array>> $contributorsByFoodMechanism */
        $contributorsByFoodMechanism = [];

        foreach ($foodBioactives as $fb) {
            $links = $mechanismsByBioactive[$fb['bioactive']] ?? [];
            foreach ($links as $bm) {
                $combinedStrength = min($fb['strength'], $bm['strength']);
                $combinedConfidence = round(
                    self::confidenceFloat($fb['confidence']) * self::confidenceFloat($bm['confidence']),
                    2
                );
                $contributorsByFoodMechanism[$fb['food']][$bm['mechanism']][] = [
                    'compound'  => $compoundNames[$fb['bioactive']] ?? $fb['bioactive'],
                    'strength'  => $combinedStrength,
                    'confidence' => $combinedConfidence,
                ];
            }
        }

        foreach ($foodNutrients as $entry) {
            $foodId = $entry['foodId'];
            foreach ($entry['nutrients'] ?? [] as $n) {
                $links = $mechanismsByNutrient[$n['id']] ?? [];
                foreach ($links as $nm) {
                    $combinedStrength = min($n['strength'], $nm['strength']);
                    $combinedConfidence = round(
                        self::confidenceFloat($n['confidence']) * self::confidenceFloat($nm['confidence']),
                        2
                    );
                    $contributorsByFoodMechanism[$foodId][$nm['mechanism']][] = [
                        'compound'  => $compoundNames[$n['id']] ?? $n['id'],
                        'strength'  => $combinedStrength,
                        'confidence' => $combinedConfidence,
                    ];
                }
            }
        }

        // ---- assemble per-food pathway lists ----

        $result = [];

        foreach ($contributorsByFoodMechanism as $foodId => $byMechanism) {

            $pathways = [];

            foreach ($byMechanism as $mechanismId => $contributors) {

                if (!isset($mechanismInfo[$mechanismId])) {
                    continue; // deprecated/unknown mechanism id — skip rather than show a blank card
                }

                usort($contributors, static function ($a, $b) {
                    return [$b['strength'], $b['confidence']] <=> [$a['strength'], $a['confidence']];
                });

                $best = $contributors[0];

                $pathways[] = [
                    'mechanismId'  => $mechanismId,
                    'name'         => $mechanismInfo[$mechanismId]['name'],
                    'plainEnglish' => $mechanismInfo[$mechanismId]['plainEnglish'],
                    'evidence'     => $mechanismInfo[$mechanismId]['evidence'],
                    'evidenceSource' => $mechanismInfo[$mechanismId]['evidenceSource'],
                    'bodySystems'  => $mechanismInfo[$mechanismId]['bodySystems'],
                    'strength'     => $best['strength'],
                    'compounds'    => array_values(array_unique(array_column($contributors, 'compound'))),
                ];
            }

            usort($pathways, static fn ($a, $b) => $b['strength'] <=> $a['strength']);

            $result[$foodId] = [
                'pathways'          => $pathways,
                'noObservedBenefit' => empty($pathways),
            ];
        }

        self::$cache[$knowledgePath] = $result;

        return $result;
    }

    /**
     * Convenience for a single food (e.g. the existing per-report popup,
     * which only ever needs one food at a time) — still builds the full
     * lookup once per request via the cache above, just returns one
     * food's slice of it.
     */
    public static function forFood(string $knowledgePath, string $foodId): array
    {
        $all = self::buildAll($knowledgePath);

        return $all[$foodId] ?? ['pathways' => [], 'noObservedBenefit' => true];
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
