<?php

declare(strict_types=1);

namespace YourPWR\Recommendation;

use YourPWR\Loader\JsonLoader;

if (!defined('ABSPATH')) {
    exit;
}

final class FoodResolver
{
    // Each successive matched pathway (ranked strongest-first) counts for
    // this fraction of the previous one's weight, so a food's score is
    // driven by how well it matches its BEST few mechanisms rather than
    // how many it matches in total. Starting value — worth tuning once
    // you've compared it against more personas/assessments.
    private const PATHWAY_DECAY = 0.6;

    public function __construct(
        private JsonLoader $loader,
        private string $knowledgePath
    ) {}

    /**
     * @param string[] $excludedTags Slugs to exclude foods against, checked
     *                                against each food's combined "allergens"
     *                                + "dietaryExclusions" tags in
     *                                taxonomy/foods.json. The caller merges
     *                                two different sources into this one
     *                                list before calling: declared allergies
     *                                (SAF006 — e.g. "peanuts", "gluten") and
     *                                stated dietary preferences (PF020 —
     *                                e.g. "vegetarian", "low_fodmap"). Both
     *                                are treated as a hard exclusion here;
     *                                there's no "soft" version — a food
     *                                either matches a tag or it doesn't.
     */
    public function resolve(array $resolvedMechanisms, array $excludedTags = []): array
    {
        $foods = $this->loader->load(
            $this->knowledgePath . '/taxonomy/foods.json'
        );

        $foodMechanisms = $this->loader->load(
            $this->knowledgePath . '/taxonomy/food-mechanisms.json'
        );
        
        $mechanisms = $this->loader->load(
    	$this->knowledgePath . '/taxonomy/mechanisms.json'
	);
	
	$bodySystemMap = $this->loader->load(
        $this->knowledgePath . '/taxonomy/body-systems-mechanisms.json'
	);

        // -------------------------------------------------
        // Food catalogue lookup
        // -------------------------------------------------

        $foodLookup = [];

        foreach ($foods['foods'] as $food) {
            $foodLookup[$food['id']] = $food;
        }
        
        // -------------------------------------------------
	// Mechanism catalogue lookup
	// -------------------------------------------------

	$mechanismNameLookup = [];

	foreach ($mechanisms['mechanisms'] as $mechanism) {
	    $mechanismNameLookup[$mechanism['id']] = $mechanism['name'];
	}
	
        // -------------------------------------------------
	// Mechanism system lookup
	// -------------------------------------------------

$mechanismSystemLookup = [];

foreach ($bodySystemMap['bodySystems'] as $bodySystem) {

    $system = $bodySystem['id'];

    foreach ($bodySystem['mechanisms'] as $mechanism) {

        $mechanismId = $mechanism['id'];

        $mechanismSystemLookup[$mechanismId][] = $system;
    }
}

        // -------------------------------------------------
	// Body system lookup
	// -------------------------------------------------


$bodySystemNames = [];

foreach ($bodySystemMap['bodySystems'] as $bodySystem) {
    $bodySystemNames[$bodySystem['id']] = $bodySystem['name'];
}

        // -------------------------------------------------
        // Convert mechanism results into lookup
        // -------------------------------------------------

        $mechanismScores = [];

        foreach ($resolvedMechanisms as $mechanism) {
            $mechanismScores[$mechanism['mechanismId']] = $mechanism['clinicalScore'];
        }

        // -------------------------------------------------
        // Score foods
        // -------------------------------------------------

        $results = [];

        // The bioactive route (food-mechanisms.json) and the vitamin/mineral
        // route (food-nutrients.json x nutrient-mechanisms.json) are merged
        // here so a food earns credit for every mechanism it reaches by
        // either route. Before 4 Oct 2026 only the bioactive route counted,
        // which left whole body systems (Structural, Skin/Hair/Nails, parts
        // of Brain) with almost no foods able to score for them even though
        // the vitamin/mineral links for those systems already existed.
        $mergedRelationships = $this->mergeNutrientRoute($foodMechanisms['relationships'] ?? []);

        foreach ($mergedRelationships as $foodRelationship) {

            $foodId = $foodRelationship['foodId'];

            // Hard exclusion, not a scoring penalty — a declared allergy or
            // stated dietary preference means this food must never be
            // recommended, regardless of how well it otherwise matches the
            // person's mechanisms.
            $foodTags = array_merge(
                $foodLookup[$foodId]['allergens'] ?? [],
                $foodLookup[$foodId]['dietaryExclusions'] ?? []
            );

            if ($excludedTags && array_intersect($foodTags, $excludedTags)) {
                continue;
            }

$total = 0;
$matched = [];
$breakdown = [];
$pathwayCount = 0;
$strengthTotal = 0;
$systemsCovered = [];

foreach ($foodRelationship['mechanisms'] as $mech) {

    $id = $mech['id'];

    if (!isset($mechanismScores[$id])) {
        continue;
    }

    $mechanismScore   = $mechanismScores[$id];
    $strengthWeight   = $mech['strength'] / 5;
    $confidenceWeight = $mech['confidence'];

    $contribution = round(
        $mechanismScore * $strengthWeight * $confidenceWeight,
        2
    );
    
if ($contribution < 0.5) {
    continue;
}
    
    if (isset($mechanismSystemLookup[$id])) {
    foreach ($mechanismSystemLookup[$id] as $system) {
        $systemsCovered[$system] = $bodySystemNames[$system] ?? $system;
    }
}
    
    
    $total += $contribution;
    
    $pathwayCount++;

    $strengthTotal += ($strengthWeight * $confidenceWeight);

    $matched[] = [
        'id'           => $id,
        'name'         => $mechanismNameLookup[$id] ?? $id,
        'strength'     => $mech['strength'],
        'confidence'   => $mech['confidence'],
        'contribution' => $contribution,
    ];

    $breakdown[] = [
        'mechanismId'      => $id,
        'mechanismName'    => $mechanismNameLookup[$id] ?? $id,
        'mechanismScore'   => $mechanismScore,
        'strengthWeight'   => $strengthWeight,
        'confidenceWeight' => $confidenceWeight,
        'contribution'     => $contribution,
    ];
}

            if ($total <= 0) {
                continue;
            }

            $averageStrength = $pathwayCount > 0
    ? $strengthTotal / $pathwayCount
    : 0;

$systemCount = count($systemsCovered);

// Rank this food's own matched pathways strongest-first, and apply a
// diminishing weight per rank (self::PATHWAY_DECAY per step down) rather
// than adding every matched contribution up in full. A flat sum
// (the previous approach) let a food that matched many mechanisms
// decently always out-total a food that matched a handful very
// strongly and specifically — e.g. a generalist high-fibre food would
// beat beetroot for a respiratory profile purely by volume, even
// though beetroot's few matches (oxidative stress, nitric oxide,
// endothelial function) are a much sharper fit. Ranking by decayed
// contribution keeps a food's strongest, most relevant pathways
// dominant and lets weaker/incidental matches contribute only a
// little, without discarding them outright the way a hard top-N cap
// would.
usort($matched, fn($a, $b) => $b['contribution'] <=> $a['contribution']);
usort($breakdown, fn($a, $b) => $b['contribution'] <=> $a['contribution']);

$decayedTotal = 0;

foreach ($matched as $rank => $m) {
    $decayedTotal += $m['contribution'] * (self::PATHWAY_DECAY ** $rank);
}

$clinicalScore =
    ($decayedTotal * 0.80) +
    ($decayedTotal * $averageStrength * 0.20);

$results[] = [
    'foodId' => $foodId,
    'name' => $foodLookup[$foodId]['name'] ?? $foodId,
    // taxonomy/foods.json (not the monograph, which only names a food
    // group for ~11 of 86 files) is the complete source for this — every
    // food in the catalogue has a foodGroup id/name, used for the
    // food-group icon shown in the report.
    'foodGroupId'   => $foodLookup[$foodId]['foodGroup'] ?? null,
    'foodGroupName' => $foodLookup[$foodId]['foodGroupName'] ?? null,
    // This food's own evidence rating/source (taxonomy/foods.json), for
    // the food-info modal — separate from a mechanism's own evidence,
    // which is scored per-pathway rather than per-food.
    'evidence'       => $foodLookup[$foodId]['evidence'] ?? '',
    'evidenceSource' => $foodLookup[$foodId]['evidenceSource'] ?? '',
    'clinicalScore' => round($clinicalScore, 2),
    'matchedMechanisms' => $matched,

    'scoreBreakdown' => [
        'total' => round($decayedTotal, 2),
        'mechanisms' => $breakdown,
        'summary' => [
            'relevance' => round($decayedTotal * 0.80, 2),
            'strength'  => round($decayedTotal * $averageStrength * 0.20, 2),
            'systemsCovered'   => array_values($systemsCovered),
            'systemsCoveredIds' => array_keys($systemsCovered),
            'systemCount'      => $systemCount,
        ],
    ],
];
}

        usort(
            $results,
            fn($a, $b) => $b['clinicalScore'] <=> $a['clinicalScore']
        );
        
        $maxScore = $results[0]['clinicalScore'] ?? 1;

foreach ($results as $i => &$food) {
    $food['rank'] = $i + 1;

    $food['reportScore'] = (int) round(
        ($food['clinicalScore'] / $maxScore) * 100
    );
}
unset($food);


        foreach ($results as $i => &$food) {
            $food['rank'] = $i + 1;
        }
        return $results;
    }

    /**
     * Confidence labels to the same 0-1 scale FoodMechanismsBuilder uses for
     * the bioactive route, so the two routes are directly comparable.
     */
    /**
     * How much a vitamin/mineral link counts compared with an equivalent
     * bioactive link (1.0 = the same). Vitamins and minerals are listed for
     * far more foods than bioactives and carry many high-strength links
     * (vitamin C alone reaches collagen, immune, skin and more), so at full
     * weight they swamp the plant-compound signal and push concentrated
     * vitamin sources such as baobab or camu camu to the top of everyone's
     * list. Tuned on 4 Oct 2026 against 17 test profiles.
     */
    private const NUTRIENT_ROUTE_WEIGHT = 0.7;

    private const CONFIDENCE_SCALE = [
        'High'     => 0.95,
        'Moderate' => 0.87,
        'Emerging' => 0.75,
        'Low'      => 0.60,
    ];

    /**
     * Adds the vitamin/mineral route to each food's mechanism list.
     *
     * For a mechanism reached by both routes the single stronger
     * (strength, then confidence) link is kept rather than adding the two,
     * which mirrors how a food that reaches a mechanism through several
     * bioactives is already treated (best path, not a sum).
     *
     * @param array<int, array<string, mixed>> $bioactiveRelationships food-mechanisms.json 'relationships'
     * @return array<int, array<string, mixed>> same shape, extended
     */
    private function mergeNutrientRoute(array $bioactiveRelationships): array
    {
        $foodNutrients = $this->loader->load($this->knowledgePath . '/taxonomy/food-nutrients.json')['relationships'] ?? [];
        $nutrientMechanisms = $this->loader->load($this->knowledgePath . '/taxonomy/nutrient-mechanisms.json')['relationships'] ?? [];

        $linksByNutrient = [];
        foreach ($nutrientMechanisms as $link) {
            $linksByNutrient[$link['nutrientId']][] = $link;
        }

        $byFood = [];
        foreach ($bioactiveRelationships as $relationship) {
            $mechanisms = [];
            foreach ($relationship['mechanisms'] ?? [] as $mech) {
                $mechanisms[$mech['id']] = ['id' => $mech['id'], 'strength' => $mech['strength'], 'confidence' => $mech['confidence']];
            }
            $byFood[$relationship['foodId']] = $mechanisms;
        }

        foreach ($foodNutrients as $row) {
            $foodId = $row['foodId'];
            $byFood[$foodId] = $byFood[$foodId] ?? [];

            foreach ($row['nutrients'] ?? [] as $nutrient) {
                foreach ($linksByNutrient[$nutrient['id']] ?? [] as $link) {
                    $strength = min((int) $nutrient['strength'], (int) $link['strength']);
                    $confidence = round(
                        (self::CONFIDENCE_SCALE[$nutrient['confidence'] ?? 'Moderate'] ?? 0.87)
                        * (self::CONFIDENCE_SCALE[$link['confidence']] ?? 0.87)
                        * self::NUTRIENT_ROUTE_WEIGHT,
                        2
                    );

                    $existing = $byFood[$foodId][$link['mechanismId']] ?? null;
                    if ($existing === null
                        || $strength > $existing['strength']
                        || ($strength === $existing['strength'] && $confidence > $existing['confidence'])
                    ) {
                        $byFood[$foodId][$link['mechanismId']] = [
                            'id'         => $link['mechanismId'],
                            'strength'   => $strength,
                            'confidence' => $confidence,
                        ];
                    }
                }
            }
        }

        $merged = [];
        foreach ($byFood as $foodId => $mechanisms) {
            $merged[] = ['foodId' => $foodId, 'mechanisms' => array_values($mechanisms)];
        }

        return $merged;
    }
}
