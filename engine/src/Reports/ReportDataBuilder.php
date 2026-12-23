<?php

declare(strict_types=1);

namespace YourPWR\Reports;

use YourPWR\Loader\JsonLoader;
use YourPWR\Model\Repository;
use YourPWR\Scanner\RepositoryScanner;
use YourPWR\Utils\FileLocator;
use YourPWR\Assessment\HealthProfileBuilder;
use YourPWR\Recommendation\Scorers\PriorityScorer;
use YourPWR\Recommendation\MechanismResolver;
use YourPWR\Recommendation\BioactiveResolver;
use YourPWR\Recommendation\FoodResolver;
use YourPWR\Recommendation\ProductResolver;
use YourPWR\Recommendation\PackResolver;
use YourPWR\Recommendation\NutrientResolver;
use YourPWR\Assessment\Assessment;
use YourPWR\Recommendation\RecommendationConfiguration;
use YourPWR\Loader\MonographParser;
use YourPWR\Scoring\PwrScore;

if (!defined('ABSPATH')) {
    exit;
}

class ReportDataBuilder
{
    private Repository $repository;
    private JsonLoader $loader;
    private FileLocator $locator;

    private array $tags = [];
    private array $foodGroups = [];
    private array $bodySystems = [];
    private array $bodySystemSummaries = [];
    private array $mechanismLookup = [];
    private array $bioactiveLookup = [];
    private array $foodLookup = [];
    private array $monographLookup = [];
    private array $outcomeLookup = [];
    private array $dietaryPreferenceLabels = [];
    private array $allergyLabels = [];
    private array $foodBioactiveLookup = [];
    private array $nutritionLookup = [];
    private array $nutrientContentLookup = [];
    private array $foodNutrientLookup = [];

    public function __construct()
    {
        $this->locator = new FileLocator();

        $scanner = new RepositoryScanner($this->locator);

        $this->repository = $scanner->scan();

        $this->loader = new JsonLoader();


        $this->tags = $this->loadLookup(
            'tags.json',
            'tags'
        );

        $this->foodGroups = $this->loadLookup(
            'food-groups.json',
            'foodGroups'
        );
        
        $this->bodySystems = $this->loadLookup(
  	  	'body-systems.json',
    		'bodySystems');

        // Each body system's own bespoke, non-diagnostic explainer text
        // (body-systems.json's reportSummary) - shown under its heading in
        // Wellness Priorities in place of the single generic sentence every
        // system used to share.
        $bodySystemsFile = $this->locator->getTaxonomyDirectory() . DIRECTORY_SEPARATOR . 'body-systems.json';

        if (file_exists($bodySystemsFile)) {

            $bodySystemsRaw = $this->loader->load($bodySystemsFile);

            foreach ($bodySystemsRaw['bodySystems'] ?? [] as $system) {
                if (!empty($system['reportSummary'])) {
                    $this->bodySystemSummaries[$system['id']] = $system['reportSummary'];
                }
            }
        }

        // Full outcome records (not just id => name) so the dashboard can
        // work out which stated wellness goal (PF014) lines up with which
        // body system, the same way PriorityScorer's goal bonus does.
        $outcomesFile = $this->locator->getTaxonomyDirectory() . DIRECTORY_SEPARATOR . 'outcomes.json';

        if (file_exists($outcomesFile)) {

            $outcomesData = $this->loader->load($outcomesFile);

            foreach ($outcomesData['outcomes'] ?? [] as $outcome) {
                $this->outcomeLookup[$outcome['id']] = $outcome;
            }
        }

        // Full food detail records now live as monograph markdown files
        // (knowledgebase/monographs/FDxxx-*.md) rather than the archived
        // per-food JSON files knowledgebase/foods/*.json used to hold —
        // FoodResolver still scores/matches foods via taxonomy/foods.json
        // and taxonomy/food-mechanisms.json, but the descriptive detail
        // (description, active compounds, tags, food group, etc.) for the
        // report comes from parsing the monograph.
        $parser = new MonographParser();

        foreach ($this->repository->getMonographs() as $monographFile) {

            $food = $parser->parse($monographFile);

            if ($food !== null) {
                $this->monographLookup[$food['id']] = $food;
            }
        }

        // Stored-value → display-label lookups for the masthead, so it can
        // show "Vegetarian" / "Peanuts" rather than raw slugs like
        // "vegetarian" / "peanuts". Both PF020 (dietary preferences) and
        // SAF006 (allergies) are functional exclusions in FoodResolver.
        $profileFieldsFile = $this->locator->getKnowledgebaseDirectory() . '/assessment/profile-fields.json';

        if (file_exists($profileFieldsFile)) {

            $profileFields = $this->loader->load($profileFieldsFile);

            foreach ($profileFields['fields'] ?? [] as $field) {

                if (($field['key'] ?? '') === 'dietary_preferences') {

                    foreach ($field['options'] ?? [] as $option) {
                        $this->dietaryPreferenceLabels[$option['value']] = $option['label'];
                    }
                }
            }
        }

        // Bioactive -> food reverse lookup for "Best food sources", sourced
        // from the complete taxonomy relationship file rather than the
        // monograph's own "Contains" tagging, which — like food group and
        // food description before it — is only sparsely populated there.
        $foodBioactivesFile = $this->locator->getTaxonomyDirectory() . '/food-bioactives.json';

        if (file_exists($foodBioactivesFile)) {

            $foodBioactivesData = $this->loader->load($foodBioactivesFile);

            foreach ($foodBioactivesData['relationships'] ?? [] as $relationship) {
                $this->foodBioactiveLookup[$relationship['bioactive']][] = $relationship['food'];
            }
        }

        // Typical per-100g quantitative nutrition figures (calories, macros,
        // standout micronutrients) — used only by the food-info popup (see
        // FoodInfoModal), not by any scoring/matching logic. Already keyed
        // by food id, so no per-item loop is needed the way loadLookup()
        // needs for name-only lookups.
        $foodNutritionFile = $this->locator->getTaxonomyDirectory() . '/food-nutrition-facts.json';

        if (file_exists($foodNutritionFile)) {

            $foodNutritionData = $this->loader->load($foodNutritionFile);

            $this->nutritionLookup = $foodNutritionData['facts'] ?? [];
        }

        // Full vitamin/mineral content (plainEnglish, description,
        // foodSources, deficiencySignal, citations, etc.) — NutrientResolver
        // itself only carries id/name/type/score for scoring purposes, not
        // this descriptive content, so it's loaded separately here for the
        // Key Vitamin/Key Mineral cards and their info popover (30 Sep 2026).
        $vitaminsFile = $this->locator->getTaxonomyDirectory() . '/vitamins.json';

        if (file_exists($vitaminsFile)) {

            $vitaminsData = $this->loader->load($vitaminsFile);

            foreach ($vitaminsData['vitamins'] ?? [] as $vitamin) {
                $this->nutrientContentLookup[$vitamin['id']] = $vitamin;
            }
        }

        $mineralsFile = $this->locator->getTaxonomyDirectory() . '/minerals.json';

        if (file_exists($mineralsFile)) {

            $mineralsData = $this->loader->load($mineralsFile);

            foreach ($mineralsData['minerals'] ?? [] as $mineral) {
                $this->nutrientContentLookup[$mineral['id']] = $mineral;
            }
        }

        // Nutrient -> food reverse lookup for "Best food sources" on the new
        // Vitamins & Minerals section (30 Sep 2026) — the vitamin/mineral
        // equivalent of $foodBioactiveLookup above. food-nutrients.json's
        // shape differs from food-bioactives.json's flat one-row-per-pair
        // rows: it's one row PER FOOD with a nested "nutrients" array (each
        // carrying that nutrient's own id/strength/confidence) — see
        // ScopeStats::countFoodNutrientPairs() for the same shape read
        // the same way. Rows with an empty nutrients array (a food
        // deliberately reviewed and found to have no taggable content —
        // see that file's own excludedReason convention) simply contribute
        // nothing here, which is correct.
        $foodNutrientsFile = $this->locator->getTaxonomyDirectory() . '/food-nutrients.json';

        if (file_exists($foodNutrientsFile)) {

            $foodNutrientsData = $this->loader->load($foodNutrientsFile);

            foreach ($foodNutrientsData['relationships'] ?? [] as $relationship) {
                foreach ($relationship['nutrients'] ?? [] as $nutrient) {
                    if (empty($nutrient['id'])) {
                        continue;
                    }
                    $this->foodNutrientLookup[$nutrient['id']][] = $relationship['foodId'];
                }
            }
        }

        $questionsFile = $this->locator->getKnowledgebaseDirectory() . '/assessment/questions.json';

        if (file_exists($questionsFile)) {

            $questionsData = $this->loader->load($questionsFile);
            $questionList  = $questionsData['questions'] ?? $questionsData;

            foreach ($questionList as $question) {

                if (($question['id'] ?? '') === 'SAF006') {

                    $labels = $question['answer_options'] ?? [];
                    $values = $question['stored_values'] ?? [];

                    foreach ($values as $index => $value) {
                        $this->allergyLabels[(string) $value] = $labels[$index] ?? (string) $value;
                    }
                }
            }
        }
    }

    /**
     * @param string|null $shopRegion The consultant's shop region ("GB",
     *                                 "IE", "DE", ...) — "GB" or null (no
     *                                 consultant, or a consultant with no
     *                                 region set) filters nothing, since
     *                                 every product/pack is implicitly a GB
     *                                 one via its base price. Passed
     *                                 straight through to ProductResolver
     *                                 and PackResolver, which is the only
     *                                 place it's used — see their own
     *                                 docblocks for why this has to be a
     *                                 generation-time decision (which
     *                                 products get chosen) rather than a
     *                                 view-time one (their price/currency,
     *                                 which stays live-refreshed as before).
     * @param string|null $pinnedProductId See ProductResolver::resolve()'s
     *                                      own docblock — a consultant's
     *                                      "always recommend this product"
     *                                      override, passed straight
     *                                      through.
     * @param string|null $pinnedPackId See PackResolver::resolve()'s own
     *                                   docblock — a consultant's "always
     *                                   recommend this program" override,
     *                                   passed straight through.
     * @param bool $includeProducts False for the generic edition of the
     *                              plugin (see YourPWR_Edition): no product or
     *                              pack is resolved at all, so the report
     *                              carries no recommendation, no
     *                              supplementation intro and never touches
     *                              products.json/packs.json. True (the
     *                              default) is the Synergy edition and every
     *                              existing caller's behaviour, unchanged.
     */
    public function build(
        Assessment $assessment,
        ?string $shopRegion = null,
        ?string $pinnedProductId = null,
        ?string $pinnedPackId = null,
        bool $includeProducts = true
    ): array
    {

$builder = new HealthProfileBuilder(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

$profile = $builder->build($assessment);

$priorityScorer = new PriorityScorer(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);
$config = new RecommendationConfiguration();

$priorities = $priorityScorer->score($profile, $config);

$mechanismResolver = new MechanismResolver(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

$mechanisms = $mechanismResolver->resolve($priorities);
foreach ($mechanisms as $m) {
    $this->mechanismLookup[$m['mechanismId']] = $m;
}

$bioactiveResolver = new BioactiveResolver(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

$foodResolver = new FoodResolver(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

$nutrientResolver = new NutrientResolver(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

$bioactives = $bioactiveResolver->resolve($mechanisms);
// Allergies (restrictions) and dietary preferences are now BOTH functional
// exclusions — foods.json tags every food against both vocabularies
// (allergens + dietaryExclusions), so FoodResolver just needs one combined
// list of slugs to check a food's tags against. products.json now carries
// the same two vocabularies, so ProductResolver reuses the identical
// excluded-tags list.
$excludedFoodTags = array_merge($assessment->restrictions ?? [], $assessment->preferences ?? []);
$foodResults = $foodResolver->resolve($mechanisms, $excludedFoodTags);

// Product/pack recommendations only exist in the Synergy edition of the
// plugin (YourPWR_Edition::has_products(), passed in as $includeProducts) —
// the generic edition never constructs either resolver, so it can ship
// without products.json/packs.json at all. Everything below down to the
// matching closing brace is the original, unchanged product logic.
$productResults = [];
$recommendedPack = null;

if ($includeProducts) {
$productResolver = new ProductResolver(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

$packResolver = new PackResolver(
    new JsonLoader(),
    $this->locator->getKnowledgebaseDirectory()
);

// ProductResolver's formulatedFor bonus needs this person's #1 ranked body
// system (priorities is already sorted strongest-first by PriorityScorer)
// and their selected wellness goals (PF014 — the same OUT-code list
// PriorityScorer's own goal bonus reads), so a product's hand-reviewed
// flagship tag can earn the same kind of bounded edge PriorityScorer
// already gives body systems.
$topBodySystemId = $priorities[0]->id ?? null;
$productResults = $productResolver->resolve(
    $mechanisms,
    $excludedFoodTags,
    $topBodySystemId,
    $assessment->goals ?? [],
    $shopRegion,
    $pinnedProductId
);

foreach ($productResults as &$product) {
    $product['whySelected'] = $this->buildProductWhySelected($product);
    $product['mechanisms'] = $this->buildProductMechanisms($product);
}
unset($product);

// The optional "program" pack shown alongside the top product — never a
// replacement for it, only offered when a pack is genuinely, explicitly
// "for" one of this person's own selected goals (see PackResolver).
$recommendedPack = $packResolver->resolve($assessment->goals ?? [], $shopRegion, $pinnedPackId);

if ($recommendedPack !== null) {
    $matchedOutcome = $this->outcomeLookup[$recommendedPack['matchedGoal']] ?? null;
    $recommendedPack['matchedGoalName'] = $matchedOutcome['name'] ?? null;
}

// Pinning a product and pinning a pack are mutually exclusive, by
// Simon's own call (23 Sep 2026): a consultant who's told the system
// "always show Purify Kit" wants ONLY Purify Kit in the recommendation
// slot, not Purify Kit plus whatever product happened to score highest
// — and the reverse, a consultant pinning a single product, wants no
// pack alongside it either. This suppresses ALL product-recommendation
// content (the dashboard's featured product AND the "Recommended
// Products" strip of algorithmically-matched alternates further down
// the report — ProductSection reads the same $productResults via
// $reportData['products']) when a pack is pinned, and the pack slot
// when a product is pinned.
//
// Keyed on whether the consultant has a pin CONFIGURED
// ($pinnedProductId/$pinnedPackId themselves), not on whether that
// pin's own resolution actually found a match — so a consultant whose
// pinned pack turns out to be invalid (discontinued, wrong region) gets
// a product-free report reflecting that misconfiguration, rather than
// the resolvers quietly falling back to a mixed result that undermines
// the whole point of pinning.
if ($pinnedPackId !== null) {
    $productResults = [];
} elseif ($pinnedProductId !== null) {
    $recommendedPack = null;
}
} // end if ($includeProducts)

$vitamins = $nutrientResolver->resolve($mechanisms, 'vitamin');
$minerals = $nutrientResolver->resolve($mechanisms, 'mineral');

$foods = [];

foreach ($foodResults as $foodResult) {

    $foodId = $foodResult['foodId'];

    $food = $this->monographLookup[$foodId] ?? null;

    if ($food !== null) {

                $food = $this->prepareFood($food);

// Preserve recommendation metadata
$food['clinicalScore'] = $foodResult['reportScore'];
$food['rawScore']      = $foodResult['clinicalScore'];
$food['scoreBreakdown']  = $foodResult['scoreBreakdown'] ?? null;

// taxonomy/foods.json's foodGroup is far more complete than the
// monograph's own (often-missing) "Food group:" line, so it's the
// source used for the food-group icon shown in the report.
$food['foodGroupId'] = $foodResult['foodGroupId'] ?? null;

// Typical per-100g nutrition facts, for the food-info popup only (see
// FoodInfoModal) — null when a food genuinely has no entry, which the
// popup's script handles by showing a plain "no data" message rather
// than an empty table.
$food['nutrition'] = $this->nutritionLookup[$foodId] ?? null;

// This food's own evidence rating/source (taxonomy/foods.json, via
// FoodResolver) — overwrites the monograph-parsed 'evidenceLevel' (kept
// only for backward compatibility with older monograph text) with the
// canonical value shown in the food-info modal (Simon's call, 23 Sep
// 2026: source the food's own evidence badge from foods.json, the same
// place its evidenceSource is derived from).
$food['evidence'] = $foodResult['evidence'] ?? $food['evidenceLevel'] ?? '';
$food['evidenceSource'] = $foodResult['evidenceSource'] ?? '';

if (!empty($foodResult['foodGroupName'])) {
    $food['classification']['foodGroup'] = $foodResult['foodGroupName'];
}

$food['sources'] = array_map(
    function ($m) {

        $resolved = $this->mechanismLookup[$m['id']] ?? [];

        return [
            'id'   => $m['id'],
            'mechanismName' => $resolved['mechanismName'] ?? $m['name'],
            'plainEnglish'  => $resolved['plainEnglish'] ?? '',
            'whyItMatters'  => $resolved['whyItMatters'] ?? '',
            'tooltip'       => $resolved['tooltip'] ?? '',
            'contribution'  => $m['contribution'],
        ];
    },
    $foodResult['matchedMechanisms'] ?? []
);

$foods[] = $food;
    }
}

// Normalise food scores (0–100)
//
// $foods can legitimately be empty (e.g. a low-scoring assessment
// where no food/mechanism pairing clears FoodResolver's contribution
// threshold), and every rawScore can legitimately be 0 — max() throws
// on an empty array in PHP 8, and dividing by a zero $maxScore would
// throw a DivisionByZeroError, so both are guarded here.

$maxScore = !empty($foods) ? max(array_column($foods, 'rawScore')) : 0;

foreach ($foods as &$food) {

    $normalised = $maxScore > 0 ? $food['rawScore'] / $maxScore : 0;

    // Create a wider spread (40–100)
    $food['score'] = (int) round(
        40 + (pow($normalised, 2.8) * 60)
    );

    // Recommendation text
    if ($food['score'] >= 92) {
        $food['recommendation'] = 'Highly Recommended';
    } elseif ($food['score'] >= 82) {
        $food['recommendation'] = 'Recommended';
    } elseif ($food['score'] >= 70) {
        $food['recommendation'] = 'Good Choice';
    } else {
        $food['recommendation'] = 'Useful Option';
    }
}
unset($food);

// PWR points (absolute 0-1000, unlike the relative 0-100 'score' above) —
// see PwrScore's docblock. Per food here, then the person-level plan score
// and boosts below. Added 4 Oct 2026.
$pwrScorer = new PwrScore(new JsonLoader(), $this->locator->getKnowledgebaseDirectory());

foreach ($foods as &$food) {
    $points = PwrScore::foodPoints((float) $food['rawScore']);
    $band = PwrScore::foodBand($points);
    $food['pwrPoints'] = $points;
    $food['pwrBand'] = $band['label'];
    $food['pwrBandKey'] = $band['key'];
}
unset($food);

$pwrPriorities = [];
foreach ($priorities as $priority) {
    if (str_starts_with((string) $priority->id, 'BS')) {
        $pwrPriorities[$priority->id] = (int) round(min(100, max(0, $priority->finalScore)));
    }
}
$pwr = $pwrScorer->evaluate($foodResults, $pwrPriorities);

if (is_array($pwr)) {

    // Everything the report's interactive ten-food plan needs to redo the
    // plan maths in the browser (see PwrScore::exportModel). Stored with the
    // report, so an old report keeps working however the catalogue changes.
    $pwr['model'] = $pwrScorer->exportModel($foodResults, $pwrPriorities, $pwr['planFoodIds']);

    // The ten plan foods lead every "top foods" list in the report, in the
    // order the plan chose them (each adds most on top of the ones before),
    // so the report names one set of ten foods everywhere. The rest follow in
    // their own strength order.
    $planPosition = array_flip($pwr['planFoodIds']);
    $inPlan = [];
    $others = [];
    foreach ($foods as $food) {
        if (isset($planPosition[$food['id']])) {
            $inPlan[$planPosition[$food['id']]] = $food;
        } else {
            $others[] = $food;
        }
    }
    ksort($inPlan);
    $foods = array_merge(array_values($inPlan), $others);
}

// A fallback food-info dataset for FoodInfoModal, covering every food
// this report's OWN chips (BodySystemsSection/BioactiveSection/
// HighlightFoodsSection, all built from $foods above) can never
// reference, but a report-wide explorer that isn't filtered to this
// person's own results (BodySystemJourneyModal's "Explore by body
// system" map, added into VitaminMineralSection 30 Sep 2026) can.
// $foods only ever holds foods FoodResolver actually returned for this
// person — never one excluded by a declared allergy/dietary preference
// (see FoodResolver::resolve()'s own $excludedTags handling) — so a food
// chip inside that map naming an excluded food had nothing in
// $reportData['foods'] for FoodInfoModal to look it up by, and silently
// failed to open. Built from $this->monographLookup, which (unlike
// $foods) already covers the WHOLE catalogue regardless of this
// person's own exclusions — parsed once, at zero extra cost, so this is
// reusing data already in memory rather than a second parse pass.
//
// Deliberately kept out of $foods itself (a separate, lower-priority
// array ReportBuilder merges in only for FoodInfoModal — see its own
// comment above the FoodInfoModal::renderDataScript() call): these
// entries carry no clinicalScore/rawScore/scoreBreakdown/sources — they
// were never matched or recommended to this person, so fabricating a
// score for them would misrepresent an excluded food as one this report
// actually recommends. FoodInfoModal::buildData() never reads those
// fields anyway, so their absence has no effect on what the fallback
// popup shows.
$fallbackFoods = [];
$knownFoodIds = array_column($foods, 'id');

foreach ($this->monographLookup as $foodId => $monograph) {

    if (in_array($foodId, $knownFoodIds, true)) {
        continue;
    }

    $fallback = $this->prepareFood($monograph);
    $fallback['nutrition'] = $this->nutritionLookup[$foodId] ?? null;
    // No FoodResolver result to read a canonical evidence/evidenceSource
    // pair from (this food was never resolved for this person at all —
    // see this block's own docblock) — the monograph's own legacy
    // 'evidenceLevel' text is the only rating available here, same
    // fallback line 432 above uses when a resolved food's own evidence
    // is blank.
    $fallback['evidence'] = $fallback['evidenceLevel'] ?? '';
    $fallback['evidenceSource'] = '';

    $fallbackFoods[] = $fallback;
}

// ---------------------------------------------
// Build lookup tables for report enrichment
// ---------------------------------------------

foreach ($bioactives as $b) {
    $this->bioactiveLookup[$b['bioactiveId']] = $b;
}

foreach ($foods as $food) {
    $this->foodLookup[$food['id']] = $food;
}

$bioactives = $this->enrichBioactives($bioactives);

// Vitamin/mineral equivalent of enrichBioactives() above (30 Sep 2026) —
// for the new Vitamins & Minerals section (VitaminMineralSection). Each
// list is enriched separately so a nutrient's reportScore stays relative
// to the strongest nutrient OF ITS OWN TYPE, not diluted by whichever
// type happens to dominate this person's results.
$vitamins = $this->enrichNutrients($vitamins);
$minerals = $this->enrichNutrients($minerals);

$bodySystemsData = $this->buildBodySystems($foods, $priorities);

$dashboard = $this->buildDashboard(
    $priorities,
    $mechanisms,
    $foods,
    $bodySystemsData,
    $assessment->goals ?? [],
    $bioactives,
    array_merge($vitamins, $minerals),
    $vitamins,
    $minerals,
    $productResults[0] ?? null,
    $recommendedPack
);

// The supplementation-framing intro only ever introduces a product, so a
// report generated without products carries no trace of it.
if (!$includeProducts) {
    $dashboard['supplementationIntro'] = '';
}

		return [
		'client' => [
        'firstName' => trim((string) ($assessment->person['first_name'] ?? '')) ?: 'there',
        'lastName'  => trim((string) ($assessment->person['last_name'] ?? '')),
        // Both of these are functional exclusions in FoodResolver now —
        // see taxonomy/foods.json's "allergens"/"dietaryExclusions" fields.
        'dietaryPreferences' => array_map(
            fn($slug) => $this->dietaryPreferenceLabels[$slug] ?? $slug,
            $assessment->preferences ?? []
        ),
        'allergies' => array_map(
            fn($slug) => $this->allergyLabels[$slug] ?? $slug,
            $assessment->restrictions ?? []
        ),
    ],
		// The visitor's own "super simple" / "highlights only" / "give me
		// everything" choice (profile field PF021 — see profile-fields.json,
		// which now defaults this to 'supersimple' — Simon's call, 29 Sep
		// 2026), captured right at quiz start and frozen onto the report at
		// generation time. Kept as its own explicit field (rather than only
		// ever computed live) so it survives untouched regardless of what a
		// consultant's own override or the site-wide default get changed to
		// later — see YourPWR_Settings::effective_detail_level(), which reads
		// this first and only falls back to those live settings when it's
		// null (a report generated before this field existed). Normalised
		// to null unless it's exactly one of the three real values, in case
		// the raw POSTed value is ever something unexpected.
		'reportStyle' => in_array($assessment->person['report_style'] ?? null, ['detailed', 'highlights', 'supersimple'], true)
			? ($assessment->person['report_style'] === 'highlights' ? 'supersimple' : $assessment->person['report_style'])
			: null,
		// Drives which gender-specific crop of the licensed body-map
		// artwork ReportBuilder puts in the wheel's centre hub (29 Sep
		// 2026, Simon's call — see pwb.css's .pwb-gender-female/-male
		// rules). Reuses PF006's own "routeAs" convention (profile-fields.json)
		// of folding "unspecified"/anything missing into 'female' rather
		// than inventing a third visual — this is a display choice, not a
		// data field, so there's no neutral third asset to fall back to.
		'biologicalSex' => ($assessment->person['biological_sex'] ?? null) === 'male' ? 'male' : 'female',
		'summary'      => [],
'priorities'   => $priorities,
'mechanisms'   => $mechanisms,
'bioactives'   => $bioactives,
'vitamins'     => $vitamins,
'minerals'     => $minerals,
'foods'        => $foods,
'fallbackFoods' => $fallbackFoods,
'bodySystems' => $bodySystemsData,
'dashboard'   => $dashboard,
// Movement & General Health (added 25 Sep 2026, Simon's request while
// away at an event — see MovementSection's own docblock for the full
// reasoning): built entirely from this person's own already-answered
// PHY004-PHY010 questions, never from the ranked/filtered body-system
// pipeline above, so it renders the same regardless of whether
// Circulatory/Respiratory/Structural happened to be a top-ranked
// priority for them.
'movement' => $this->computeMovementProfile($assessment->answers ?? []),
'products'    => $productResults,
'topProduct'  => $productResults[0] ?? null,
'recommendedPack' => $recommendedPack,
'theme' => $assessment->theme ?? 'theme-green',
'actionPlan' => $this->buildPersonalActionPlan($pwr, $foods, $vitamins, $minerals),
'actionPlanData' => $this->buildActionPlanData($pwr, $foods, $vitamins, $minerals),
'pwr' => $pwr,
// Live counts of the underlying dataset (questions, foods, body
// systems, etc.) for the report's "scope" strip — see ScopeStats for
// why these are computed rather than hand-typed.
'scope' => \YourPWR\Knowledge\ScopeStats::compute($this->locator->getKnowledgebaseDirectory()),
// Non-diagnostic safety net: a small, fixed set of answers (marked
// breathlessness, urinary change, breathing symptoms, or a strongly
// low-mood pattern) that are worth a plain nudge towards a GP,
// alongside the normal recommendations rather than instead of them.
// See ReportBuilder for where this renders. Compliance flagged this
// gap on 21 Sep 2026 — these questions were being scored into the
// wellness number with no separate signpost.
'safetyFlags' => $this->computeSafetyFlags($assessment->answers ?? []),
// Reminder to check the plan with a professional, for anyone on regular
// medicines or pregnant/breastfeeding (plan item 8). Note only: it never
// changes the foods or scores. See CareNote.
'careNote' => CareNote::forAnswers($assessment->answers ?? [], is_string($assessment->person['biological_sex'] ?? null) ? $assessment->person['biological_sex'] : null),
];
    }

    /**
     * Checks a small, fixed list of red-flag answers and returns plain-
     * language nudges towards a GP. This never blocks or changes the
     * report's own recommendations — it's an additional callout only.
     * Thresholds are deliberately the single worst answer on each
     * question's scale (stored_values === '1'), except the MIND cluster,
     * where a single "Very often" is common and not by itself unusual —
     * that one only fires on a pattern across several questions.
     */
    private function computeSafetyFlags(array $answers): array
    {
        return SafetyFlags::forAnswers($answers);
    }

    private function prepareFood(array $food): array
    {
        if (isset($food['tags'])) {

            $resolved = [];

            foreach ($food['tags'] as $id) {

                $resolved[] =
                    $this->tags[$id]
                    ?? $id;

            }

            $food['tags'] = $resolved;
        }

        if (isset($food['classification']['foodGroup'])) {

            $id = $food['classification']['foodGroup'];

            $food['classification']['foodGroup'] =
                $this->foodGroups[$id]
                ?? $id;
        }

        return $food;
    }
    
private function buildBodySystems(array $foods, array $priorities): array
{
    $priorityLookup = [];

    foreach ($priorities as $priority) {
        $priorityLookup[$priority->id] = $priority->finalScore;
    }

    $systems = [];

    foreach ($foods as $food) {

        $foodName = $food['identity']['name'] ?? 'Unknown';

        // Prefer the body systems this food actually matched for THIS
        // person (computed dynamically by FoodResolver from their
        // mechanism scores) over the food's static monograph tag, which
        // is often missing (e.g. beetroot has no "JSON Mapping" footer)
        // and, even when present, doesn't vary per person. Falling back
        // to the static tag keeps foods visible for any legacy/partial
        // scoreBreakdown data that predates this field.
        $systemIds = $food['scoreBreakdown']['summary']['systemsCoveredIds']
            ?? $food['supports']['bodySystems']
            ?? [];

        foreach ($systemIds as $systemId) {

            if (!isset($systems[$systemId])) {

                $systems[$systemId] = [
                    'id' => $systemId,
                    'name' => $this->bodySystems[$systemId] ?? $systemId,
                    'score' => $priorityLookup[$systemId] ?? 0,
                    'topFoods' => [],
                    'mechanisms' => []
                ];
            }

            // 'score' here starts at 0 and is built up below from ONLY this
            // food's mechanism contributions that legitimately belong to
            // THIS system (same per-system filter as the mechanisms loop
            // just below) — deliberately not $food['score'], which is a
            // single whole-report number (how good a match this food is
            // overall, out of every system it touches). Reusing that one
            // number here meant the same handful of high-scoring
            // "generalist" foods dominated the "Foods to emphasise" pills
            // under every system they were tagged for, crowding out a food
            // like beetroot — a comparatively modest overall score, but a
            // sharp, specific match for Circulatory/Respiratory via its
            // nitrate pathway — everywhere a narrower, more relevant food
            // should have won instead (Simon, 26 Sep 2026). 'globalScore' is
            // kept only as a tiebreaker for foods that end up exactly level
            // on this system's own relevance.
            $systems[$systemId]['topFoods'][$food['id']] = [
                'id' => $food['id'],
                'name' => $foodName,
                'score' => 0,
                'globalScore' => $food['score'] ?? 0,
                'foodGroupId' => $food['foodGroupId'] ?? null,
            ];

            foreach ($food['sources'] ?? [] as $source) {

               $id = $source['id'] ?? null;

if (!$id) {
    continue;
}

$resolved = $this->mechanismLookup[$id] ?? [];

// A food's own top mechanisms are picked without regard to body
// system, so a food that supports several systems (e.g. kidney
// beans: Digestive, Intestinal, Glandular, Circulatory) was
// stamping its ENTIRE mechanism list onto every one of them —
// "Feeds Beneficial Gut Bacteria" showing up under Circulatory
// makes no sense. MechanismResolver already records, per mechanism,
// exactly which body system(s) it legitimately belongs to (its own
// 'sources' — see that class), so only attribute this mechanism to
// THIS card's system when that mechanism is actually one of its own.
$mechanismSystemIds = array_column($resolved['sources'] ?? [], 'bodySystem');

if ($mechanismSystemIds && !in_array($systemId, $mechanismSystemIds, true)) {
    continue;
}

// This food's own relevance to THIS system specifically — see the
// comment on $systems[$systemId]['topFoods'][...] above.
$systems[$systemId]['topFoods'][$food['id']]['score'] += $source['contribution'];

if (!isset($systems[$systemId]['mechanisms'][$id])) {

    $systems[$systemId]['mechanisms'][$id] = [
        // Carried through explicitly rather than relying on this array's
        // own key: usort() below (ranking mechanisms by score) reindexes
        // with sequential integers, which would otherwise lose the
        // mechanism id entirely by the time PathwaysSection needs it to
        // look up this mechanism's food/compound breakdown for the
        // pathway journey diagram (BodySystemJourneyResolver keys its own
        // rows by this same id).
        'mechanismId'   => $id,
        'name'          => $source['mechanismName'],
        'score'         => 0,
        'evidence'      => $resolved['evidence'] ?? '',
        'evidenceSource' => $resolved['evidenceSource'] ?? '',
        'plainEnglish'  => $resolved['plainEnglish'] ?? '',
        'tooltip'       => $resolved['tooltip'] ?? '',
        'whyItMatters'  => $resolved['whyItMatters'] ?? '',
    ];
}

$systems[$systemId]['mechanisms'][$id]['score'] += $source['contribution'];

            }
        }
    }

    foreach ($systems as &$system) {

        usort(
            $system['topFoods'],
            fn($a, $b) => ($b['score'] <=> $a['score']) ?: ($b['globalScore'] <=> $a['globalScore'])
        );

        $system['topFoods'] = array_slice($system['topFoods'], 0, 5);

        usort(
            $system['mechanisms'],
            fn($a, $b) => $b['score'] <=> $a['score']
        );

        $system['topMechanisms'] = array_slice($system['mechanisms'], 0, 3);

        // Fuller list for the dedicated "Nutritional Pathways" section
        // (PathwaysSection) — that section shows fully-expanded pathway
        // cards grouped by body system, so it needs more than the 3
        // short-list entries BodySystemsSection's inline chip row uses.
        // Capped at 6 rather than left unbounded: a system with a dozen
        // contributing mechanisms would otherwise turn one card into an
        // unreadable wall, and 6 is already well past what the top-3
        // chip row shows elsewhere.
        $system['pathways'] = array_slice($system['mechanisms'], 0, 6);

        unset($system['mechanisms']);

// -------------------------------------------------
// -------------------------------------------------
// The 0–100 Wellness Support Score shown in the report
// -------------------------------------------------
//
// $system['score'] here is a Priority::finalScore, and for body systems
// that's already an absolute 0–100 figure: BodySystemNormalizer (in
// HealthProfileBuilder) divides each system's raw questionnaire score by
// that system's own theoretical maximum (given which questions map to
// it and their score ranges), so it's directly comparable across people
// — a 60 always means the same amount of flagged severity, however many
// or few systems someone's answers happened to touch.
//
// This used to be re-normalised AGAIN here, dividing by max($priorityLookup)
// — i.e. by this one person's own top-scoring system — which forces the
// #1 system to display as 100/100 for literally everyone, including a
// "best possible answers" persona whose real top score is ~17. That's
// the numbers-look-too-high issue: confirmed by running the scoring
// pipeline with every question answered at its healthiest value
// (persona-minimum) and comparing to worst-case (persona-maximum):
// raw top-system scores of ~17 vs ~62 (neutral) vs ~100+ (worst), which
// the old code flattened to 100/100/100. Clamped to 100 because a goal
// bonus (PriorityScorer::PRIMARY_GOAL_BONUS) can push a couple of points
// past it.
$wellnessScore = (int) round(min(100, max(0, $system['score'])));

$system['score'] = $wellnessScore;

// Interpretation shown in the report
if ($wellnessScore >= 85) {
    $system['interpretation'] = 'Strong opportunity for support';
} elseif ($wellnessScore >= 70) {
    $system['interpretation'] = 'Good opportunity for support';
} elseif ($wellnessScore >= 55) {
    $system['interpretation'] = 'Worth paying attention to';
} elseif ($wellnessScore >= 40) {
    $system['interpretation'] = 'Supportive habits may help';
} else {
    $system['interpretation'] = 'Lower current focus';
}

// Bespoke per-system explainer (body-systems.json's reportSummary) —
// replaces the single generic sentence every system used to share
// regardless of which one it was. Falls back to a short neutral line
// only if a system genuinely has no reportSummary yet, rather than
// silently reintroducing the old one-size-fits-all copy.
$system['summary'] = $this->bodySystemSummaries[$system['id'] ?? ''] ??
    'The pathways below explain why these foods were prioritised for you.';

    }

    unset($system);

    $systems = array_filter(
        $systems,
        fn($system) => $system['score'] > 0
    );

    usort($systems, fn($a, $b) => $b['score'] <=> $a['score']);

    return array_values($systems);
}

    /**
     * Assembles the top-of-report "at a glance" dashboard: a simple heat
     * grid of body systems, a short bar-style read-out of the strongest
     * mechanisms, the top food matches, a goal-alignment note and a
     * personalised summary paragraph, plus a handful of quick actions.
     * Everything here is derived from data already computed elsewhere in
     * this class (priorities/mechanisms/foods/bodySystems) — nothing new
     * is scored here, it's purely a presentation layer over it.
     */
    private function buildDashboard(
        array $priorities,
        array $mechanisms,
        array $foods,
        array $bodySystemsData,
        array $goalIds,
        array $bioactives,
        array $nutrients,
        array $vitamins,
        array $minerals,
        ?array $topProduct = null,
        ?array $recommendedPack = null
    ): array {

        // ---- Body system heat grid ----
        // $bodySystemsData is already sorted strongest-first and filtered
        // to score > 0 by buildBodySystems(). Cap the grid at 8 so it
        // stays scannable even for a maximal/severe persona that flags
        // most systems. Every cell keeps the same fixed dark text — only
        // the meter bar length varies with score, so there's no
        // light-text/dark-text switching to reason about.
        $heatMap = array_values(array_map(
            fn($system, $rank) => [
                'id'    => $system['id'] ?? null,
                'name'  => $system['name'],
                'score' => (int) $system['score'],
                'top'   => $rank === 0,
            ],
            array_slice($bodySystemsData, 0, 8),
            array_keys(array_slice($bodySystemsData, 0, 8))
        ));

        // ---- Body system radar (all flagged systems, not just the top 8,
        // so it reads as the fuller picture alongside the heat grid) ----
        // 'summary' added 29 Sep 2026 for the "Super Simple" wheel's
        // per-system zoom card (see DashboardSection::renderSuperSimple()).
        // $bodySystemsData's own items already carry this — buildBodySystems()
        // sets $system['summary'] on each one from the same bespoke
        // body-systems.json reportSummary text Wellness Priorities shows
        // under its own headings (with its own fallback for a system with
        // none yet) — so this just carries that existing field through
        // rather than looking it up a second time.
        $radarSystems = array_map(
            fn($system) => [
                'id'      => $system['id'] ?? null,
                'name'    => $system['name'],
                'score'   => (int) $system['score'],
                'summary' => $system['summary'] ?? '',
            ],
            $bodySystemsData
        );

        // ---- Stated wellness goals (PF014), tying the dashboard back to
        // the questionnaire's own outcome choices ----
        $goals = [];

        foreach ($goalIds as $goalId) {
            $outcome = $this->outcomeLookup[$goalId] ?? null;

            if ($outcome !== null) {
                $goals[] = [
                    'id'   => $goalId,
                    'name' => $outcome['name'],
                ];
            }
        }

        // ---- Key mechanisms (bar read-out) ----
        $topMechanismsRaw = array_slice($mechanisms, 0, 5);
        $maxMechanismScore = $topMechanismsRaw[0]['clinicalScore'] ?? 1;
        $maxMechanismScore = $maxMechanismScore > 0 ? $maxMechanismScore : 1;

        $topMechanisms = array_map(
            fn($m) => [
                'mechanismId' => $m['mechanismId'] ?? '',
                'name'    => $m['mechanismName'] ?? $m['mechanismId'],
                'score'   => $m['clinicalScore'],
                'percent' => (int) round(($m['clinicalScore'] / $maxMechanismScore) * 100),
            ],
            $topMechanismsRaw
        );

        // ---- Key bioactives (same relative bar treatment as mechanisms —
        // clinicalScore here is an open-ended decayed sum, not a
        // calibrated 0-100 figure, so it's shown relative to the person's
        // own top bioactive rather than as a misleading absolute number) ----
        $topBioactivesRaw = array_slice($bioactives, 0, 4);
        $maxBioactiveScore = $topBioactivesRaw[0]['clinicalScore'] ?? 1;
        $maxBioactiveScore = $maxBioactiveScore > 0 ? $maxBioactiveScore : 1;

        $topBioactives = array_map(
            fn($b) => [
                'name'    => $b['name'] ?? $b['bioactiveId'],
                'percent' => (int) round(($b['clinicalScore'] / $maxBioactiveScore) * 100),
            ],
            $topBioactivesRaw
        );

        // ---- Key nutrients (vitamins & minerals, same relative bar
        // treatment as mechanisms/bioactives) — combines both lists and
        // re-ranks by score so the widget shows whichever nutrients this
        // person's own answers point to most strongly, not a fixed split
        // between vitamins and minerals ----
        $nutrientsRanked = $nutrients;
        usort($nutrientsRanked, fn($a, $b) => ($b['clinicalScore'] ?? 0) <=> ($a['clinicalScore'] ?? 0));

        $topNutrientsRaw = array_slice($nutrientsRanked, 0, 4);
        $maxNutrientScore = $topNutrientsRaw[0]['clinicalScore'] ?? 1;
        $maxNutrientScore = $maxNutrientScore > 0 ? $maxNutrientScore : 1;

        // Enriched via buildTopNutrientCard() (the same content merge
        // $topVitamin/$topMineral below use) rather than the bare name/
        // type/percent this used to carry, so each row also has what
        // renderNutrientPopover() needs (plainEnglish, foodSources,
        // evidence, citations) — added 30 Sep 2026 so the Full-Detail
        // "Top Nutrients" bar list can show the same info popover as
        // every other nutrient surface, not just a static bar (task 108).
        $topNutrients = array_map(
            function ($n) use ($maxNutrientScore) {
                $card = $this->buildTopNutrientCard($n) ?? [];
                $card['percent'] = (int) round(($n['clinicalScore'] / $maxNutrientScore) * 100);

                return $card;
            },
            $topNutrientsRaw
        );

        // ---- Key vitamin / key mineral (Simon's call, 30 Sep 2026: named
        // vitamins/minerals are more recognisable to a lay reader than the
        // abstract pathways/bioactives above, so the single strongest of
        // each gets its own card on every detail level — not just the
        // merged Top Nutrients bar list above, which stays Full-Detail-
        // only). $vitamins/$minerals arrive here already resolved and
        // sorted strongest-first, separately, by NutrientResolver — before
        // $nutrientsRanked above re-merges and re-ranks them together — so
        // the strongest of each type is simply the first entry of its own
        // list, with no extra scoring needed.
        $topVitamin = $this->buildTopNutrientCard($vitamins[0] ?? null);
        $topMineral = $this->buildTopNutrientCard($minerals[0] ?? null);

        // ---- Top food matches ----
        $topFoods = array_map(
            fn($f) => [
                'id'                => $f['id'] ?? null,
                'name'              => $f['identity']['name'] ?? $f['name'] ?? 'Unknown',
                'score'             => $f['score'] ?? 0,
                'recommendation'    => $f['recommendation'] ?? '',
                'foodGroupId'       => $f['foodGroupId'] ?? null,
                // The name of this food's single strongest-contributing
                // pathway (see $foods' own 'sources', built above — already
                // sorted by contribution descending by FoodResolver) — a
                // one-line, always-available answer to "why was this food
                // picked", for the PDF's own "Top Priority Foods" list (see
                // YourPWR_Pdf_Renderer::renderFoods(), Simon's call 29 Sep
                // 2026). Not consumed by the web report, which already
                // answers that question via FoodInfoModal on click instead.
                'topMechanismName'  => $f['sources'][0]['mechanismName'] ?? null,
            ],
            array_slice($foods, 0, 5)
        );

        // ---- Quick actions ----
        $actions = array_slice($this->buildActionPlan()['This Week'], 0, 3);

        // ---- Goal alignment ----
        $topSystem = $bodySystemsData[0] ?? null;
        $goalAlignment = null;

        foreach ($goalIds as $goalId) {

            $outcome = $this->outcomeLookup[$goalId] ?? null;

            if ($outcome === null) {
                continue;
            }

            // Prefer a primary match, fall back to secondary, and pick
            // whichever of the person's own flagged systems it hits with
            // the highest score, so the note points at something that's
            // actually prominent in their results rather than merely
            // technically linked.
            $candidateIds = array_merge(
                $outcome['primaryBodySystems'] ?? [],
                $outcome['secondaryBodySystems'] ?? []
            );

            $best = null;

            foreach ($bodySystemsData as $system) {
                if (in_array($system['id'] ?? null, $candidateIds, true)) {
                    if ($best === null || $system['score'] > $best['score']) {
                        $best = $system;
                    }
                }
            }

            if ($best !== null) {
                $goalAlignment = [
                    // Kept alongside the name (29 Sep 2026) so a "Your
                    // Goal" card can look its icon up via IconLibrary the
                    // same way renderGoals()'s own chips already do,
                    // rather than only having a human-readable name to
                    // show — see DashboardSection::renderSuperSimple().
                    'goalId'     => $goalId,
                    'goalName'   => $outcome['name'],
                    'systemName' => $best['name'],
                    'score'      => $best['score'],
                ];
                break;
            }
        }

        // ---- Personalised summary paragraph ----
        $topMechanismName = $topMechanisms[0]['name'] ?? null;
        $topFoodName = $topFoods[0]['name'] ?? null;

        $paragraph = 'Your questionnaire highlights ' .
            ($topSystem['name'] ?? 'a few key areas') .
            ' as your strongest current priority';

        $paragraph .= '. ';

        if ($topMechanismName) {
            // Mechanism names are short verb phrases (e.g. "Reduces
            // Oxidative Stress"), written for use as their own clause
            // rather than lower-cased mid-sentence.
            $paragraph .= 'The pathway behind this: ' . $topMechanismName . '. ';
        }

        if ($topFoodName) {
            $paragraph .= $topFoodName . ' is your top-matching food for this profile. ';
        }

        if ($goalAlignment) {
            $paragraph .= 'This also lines up well with your stated goal of ' .
                $goalAlignment['goalName'] . ', which is closely tied to your ' .
                $goalAlignment['systemName'] . ' priority.';
        } else {
            $paragraph .= 'The sections below break down exactly why, and which foods can help.';
        }

        return [
            'paragraph'     => $paragraph,
            'heatMap'       => $heatMap,
            'radarSystems'  => $radarSystems,
            'goals'         => $goals,
            'topMechanisms' => $topMechanisms,
            'topFoods'      => $topFoods,
            'topBioactives' => $topBioactives,
            'topNutrients'  => $topNutrients,
            'topVitamin'    => $topVitamin,
            'topMineral'    => $topMineral,
            'actions'       => $actions,
            'goalAlignment' => $goalAlignment,
            'topSystem'     => $topSystem,
            // The supplementation-framing intro shown inside the product
            // strip, above the recommended product — approved copy, static
            // rather than generated, since it must never drift into
            // language that tells someone to replace food with a product.
            // Exposed here (ahead of the strip UI itself being built) so
            // the text and the data it introduces ship from the same
            // place.
            // SYNERGY EDITION ONLY — unreachable in the generic edition: this supplement-framing intro is blanked at the end of build() when !$includeProducts, and the dashboard only renders it above a product.
            'supplementationIntro' => 'Many people use nutritional supplementation to help close everyday gaps in their diet, particularly where getting enough of a specific nutrient through food alone can be difficult. Supplementation isn\'t a substitute for a varied, balanced diet — it\'s simply one more tool that research suggests can help support the areas your results have highlighted. Based on your answers, here\'s the product our engine identified as the closest match for you:',
            // The single top-scoring product (ProductResolver's own ranked
            // output for this person, already allergy/dietary excluded) —
            // handed straight through so the dashboard's product strip has
            // everything it needs (image, claims, servings, whySelected)
            // without DashboardSection reaching outside the $dashboard array.
            'topProduct' => $topProduct,
            // The single optional "program" pack for this person, if any —
            // see PackResolver. Null for most people; when present it's
            // rendered directly beside the product strip, never on its own.
            'recommendedPack' => $recommendedPack,
        ];
    }

    /**
     * Combines a single resolved vitamin/mineral's score row (id/name/type/
     * clinicalScore, from NutrientResolver::resolve()) with its descriptive
     * content (vitamins.json/minerals.json, via $this->nutrientContentLookup,
     * built once in the constructor) into the one shape the Key Vitamin/Key
     * Mineral cards and their info popover need — the resolver itself only
     * carries the scoring fields, not this content.
     *
     * Returns null when there's nothing to show (no mechanism this person
     * scored links to any vitamin, or any mineral, at all — an edge case
     * for a very sparse answer set) rather than a card with empty content.
     */
    private function buildTopNutrientCard(?array $resolved): ?array
    {
        if ($resolved === null) {
            return null;
        }

        $content = $this->nutrientContentLookup[$resolved['nutrientId']] ?? [];

        return [
            'id'               => $resolved['nutrientId'],
            'name'             => $resolved['name'],
            'type'             => $resolved['type'],
            'plainEnglish'     => $content['plainEnglish'] ?? '',
            'primaryAction'    => $content['primaryAction'] ?? '',
            'description'      => $content['description'] ?? '',
            'evidence'         => $content['evidence'] ?? '',
            'evidenceSource'   => $content['evidenceSource'] ?? '',
            'foodSources'      => $content['foodSources'] ?? '',
            'deficiencySignal' => $content['deficiencySignal'] ?? '',
            'testedBy'         => $content['testedBy'] ?? '',
            'whenToSeeGP'      => $content['whenToSeeGP'] ?? '',
            'signalReliability' => $content['signalReliability'] ?? '',
            'citations'        => $content['citations'] ?? [],
        ];
    }

    /**
     * Auto-generates the "why this was selected" explanation for a scored
     * product, built entirely from that product's own matchedMechanisms
     * (ProductResolver's real scoring output for this person) — never
     * hand-written or generic copy. Mirrors the same "explain the score"
     * approach already used for Priority Foods (FoodResolver's
     * scoreBreakdown, surfaced via $food['sources']), so a product
     * recommendation is auditable back to the person's own answers in
     * exactly the same way a food recommendation is.
     */
    private function buildProductWhySelected(array $product): string
    {
        $matched = $product['matchedMechanisms'] ?? [];

        if (empty($matched)) {
            return '';
        }

        // scoreBreakdown.summary.systemsCovered lists EVERY body system any
        // matched mechanism touches, collected in raw iteration order
        // before the strongest-first sort — it does not line up with which
        // 1-2 mechanisms are actually named below. So the systems named
        // here are derived directly from those same top mechanisms' own
        // body-system links (via mechanismLookup, populated from
        // MechanismResolver's per-mechanism "sources"), keeping the
        // sentence internally consistent.
        $topMatched = array_slice($matched, 0, 2);
        $topMechanismNames = array_map(fn($m) => $m['name'], $topMatched);

        $systemNames = [];

        foreach ($topMatched as $m) {
            foreach ($this->mechanismLookup[$m['id']]['sources'] ?? [] as $source) {
                $systemId = $source['bodySystem'] ?? null;
                if ($systemId && isset($this->bodySystems[$systemId])) {
                    $systemNames[$this->bodySystems[$systemId]] = true;
                }
            }
        }

        $systemNames = array_slice(array_keys($systemNames), 0, 2);

        $sentence = 'Recommended based on your own results';

        if (!empty($systemNames)) {
            $sentence .= ' — it targets ' . $this->joinWithAnd($systemNames) .
                ', flagged as ' . (count($systemNames) > 1 ? 'priority areas' : 'a priority area') . ' in your results';
        }

        $sentence .= '. ';

        if (!empty($topMechanismNames)) {
            $sentence .= 'Its strongest matched pathway' . (count($topMechanismNames) > 1 ? 's are ' : ' is ') .
                $this->joinWithAnd($topMechanismNames) . ', identified from your questionnaire answers.';
        }

        return trim($sentence);
    }

    private function joinWithAnd(array $items): string
    {
        $items = array_values($items);

        if (count($items) <= 1) {
            return $items[0] ?? '';
        }

        $last = array_pop($items);

        return implode(', ', $items) . ' and ' . $last;
    }

    /**
     * Resolves a product's top matched mechanisms into full records
     * (plainEnglish/whyItMatters/evidence/tooltip) via mechanismLookup, in
     * exactly the same shape enrichBioactives() builds for bioactives —
     * so ProductSection can reuse MechanismPopover unchanged for the
     * "Key Nutritional Pathways" chips on the Recommended Products cards.
     */
    private function buildProductMechanisms(array $product): array
    {
        $mechanisms = [];

        foreach (array_slice($product['matchedMechanisms'] ?? [], 0, 3) as $m) {

            $mechanismId = $m['id'] ?? null;

            if (!$mechanismId || !isset($this->mechanismLookup[$mechanismId])) {
                continue;
            }

            $resolved = $this->mechanismLookup[$mechanismId];

            $mechanisms[] = [
                'id'           => $mechanismId,
                'name'         => $resolved['mechanismName'] ?? $m['name'],
                'plainEnglish' => $resolved['plainEnglish'] ?? '',
                'whyItMatters' => $resolved['whyItMatters'] ?? '',
                'tooltip'      => $resolved['tooltip'] ?? '',
                'evidence'     => $resolved['evidence'] ?? '',
                'evidenceSource' => $resolved['evidenceSource'] ?? '',
            ];
        }

        return $mechanisms;
    }

    /**
     * The Action Plan section's content, built from this person's own results
     * (4 Oct 2026): "This Week" comes from their PWR Boosts, "Over the Next
     * Month" from their biggest coverage gap and their top vitamin/mineral,
     * "Long-Term" from retaking the assessment and the score they could reach.
     * Same shape as buildActionPlan() (heading => list of plain-text lines),
     * so the section renderer is unchanged. Falls back to the generic list
     * when there is no PWR Score to build from.
     *
     * @param array<string, mixed>|null $pwr
     * @return array<string, string[]>
     */
    private function buildPersonalActionPlan(?array $pwr, array $foods, array $vitamins, array $minerals): array
    {
        if (!is_array($pwr) || empty($pwr['planScore'])) {
            return $this->buildActionPlan();
        }

        $name = static fn(array $f): string => (string) ($f['identity']['name'] ?? $f['name'] ?? '');

        // ---- This week ----
        $week = [];
        $together = is_array($pwr['model'] ?? null) && !empty($pwr['planFoodIds']);

        if ($together) {
            // Ten foods chosen to work together: start with the first three.
            $servings = [];
            foreach ($pwr['model']['foods'] as $mf) {
                if (is_array($mf['sv'] ?? null)) {
                    $servings[(string) $mf['id']] = $mf['sv'];
                }
            }
            $byId = [];
            foreach ($foods as $f) {
                $byId[(string) ($f['id'] ?? '')] = $f;
            }
            foreach (array_slice($pwr['planFoodIds'], 0, 3) as $pid) {
                if (!isset($byId[(string) $pid])) {
                    continue;
                }
                $sv = $servings[(string) $pid] ?? null;
                $week[] = 'Make ' . $name($byId[(string) $pid]) . ' part of your week'
                    . ($sv !== null ? ': ' . $sv[0] . ', ' . self::weeklyFrequency((int) $sv[3]) : '') . '.';
            }
        }

        foreach ($together ? [] : ($pwr['boosts'] ?? []) as $i => $b) {
            $lift = $b['lifts'][0] ?? null;
            $line = ($i === 0 ? 'Add ' : 'Then add ') . $b['name'] . ' to your week: it is worth +' . (int) $b['gain'] . ' on your PWR Score';
            if ($lift !== null) {
                $line .= ' and lifts your ' . $lift['name'] . ' coverage from ' . (int) $lift['from'] . '% to ' . (int) $lift['to'] . '%';
            }
            $week[] = $line . '.';
        }

        $planNames = array_flip($pwr['planFoodIds'] ?? []);
        foreach ($together ? [] : $foods as $f) {
            if (count($week) >= 3) {
                break;
            }
            if (isset($planNames[$f['id'] ?? ''])) {
                $week[] = 'Build a meal around ' . $name($f) . ', one of your strongest food matches (' . (int) ($f['pwrPoints'] ?? 0) . ' PWR points).';
            }
        }

        // ---- Next month ----
        $month = [];
        if ($together) {
            $month[] = 'Work up to all ten foods. They are listed with a serving each, and a suggested weekly foods list, in Your ten foods.';
            foreach ($pwr['boosts'] ?? [] as $i => $b) {
                $lift = $b['lifts'][0] ?? null;
                $month[] = ($i === 0 ? 'Finishing touch: add ' : 'Then add ') . $b['name'] . ' (worth +' . (int) $b['gain'] . ' on your PWR Score'
                    . ($lift !== null ? ', and lifts your ' . $lift['name'] . ' coverage from ' . (int) $lift['from'] . '% to ' . (int) $lift['to'] . '%' : '') . ').';
            }
        }
        $opp = $pwr['opportunity'] ?? null;
        if (is_array($opp)) {
            $line = 'Focus on ' . $opp['name'] . ': it is priority ' . (int) $opp['priority'] . ' for you and your plan covers ' . (int) $opp['coverage'] . '% of it.';
            foreach ($pwr['boosts'] ?? [] as $b) {
                foreach ($b['lifts'] ?? [] as $l) {
                    if (($l['id'] ?? '') === ($opp['id'] ?? '')) {
                        $line .= ' Your best addition for it: ' . $b['name'] . '.';
                        break 2;
                    }
                }
            }
            $month[] = $line;
        }

        foreach ([[$vitamins, 'vitamin'], [$minerals, 'mineral']] as [$list, $kind]) {
            $top = $list[0] ?? null;
            if (is_array($top) && !empty($top['name'])) {
                $month[] = 'Your top ' . $kind . ' is ' . $top['name'] . '.'
                    . (!empty($top['foodSources']) ? ' Good food sources: ' . rtrim((string) $top['foodSources'], '.') . '.' : '');
            }
        }

        // ---- Long term ----
        $long = [];
        $boostCount = count($pwr['boosts'] ?? []);
        if ($boostCount > 0 && ($pwr['maxAfterBoosts'] ?? 0) > $pwr['planScore']) {
            $long[] = 'Adding ' . ($boostCount === 1 ? 'your boost' : 'all ' . $boostCount . ' boosts') . ' could take your PWR Score from ' . (int) $pwr['planScore'] . ' to ' . (int) $pwr['maxAfterBoosts'] . '.';
        }
        $long[] = 'Retake the assessment in four to eight weeks and compare your PWR Score and priorities.';
        $long[] = 'Keep your plan varied: a mix of different foods covers more pathways than more of the same food.';

        return array_filter([
            'This Week' => $week,
            'Over the Next Month' => $month,
            'Long-Term Goals' => $long,
        ]);
    }

    /**
     * "Your Action Plan" as structured steps (6 Oct 2026, Simon's call: make
     * the plan visually stunning, evidence-led and prominent). Three phases
     * (this week, over the next month, long term), each a list of steps, and
     * every step carries what it is, why, the numbers it moves (chips) and,
     * where there is a real one, the evidence behind it (level, named source,
     * the pathway and body system it works through).
     *
     * Everything comes from this person's own results: the PWR Boosts and
     * their pathways (PwrScore), their plan foods, their coverage gap, and
     * their top vitamin and mineral. Evidence is read from the same records
     * the rest of the report shows, never written here, so the plan can't
     * claim anything the evidence badges elsewhere don't. Steps with no
     * evidence of their own (retake, variety) simply carry none.
     *
     * Returns null when there is no PWR Score to build from; renderers then
     * fall back to the plain-text 'actionPlan'.
     *
     * @param array<string, mixed>|null $pwr
     * @return array<string, mixed>|null
     */
    private static function weeklyFrequency(int $perWeek): string
    {
        return match (true) {
            $perWeek >= 7 => 'every day',
            $perWeek === 1 => 'once a week',
            $perWeek === 2 => 'twice a week',
            default => $perWeek . ' times a week',
        };
    }

    private function buildActionPlanData(?array $pwr, array $foods, array $vitamins, array $minerals): ?array
    {
        if (!is_array($pwr) || empty($pwr['planScore'])) {
            return null;
        }

        $foodById = [];
        foreach ($foods as $f) {
            if (!empty($f['id'])) {
                $foodById[(string) $f['id']] = $f;
            }
        }

        $evidence = static function ($level, $source, string $pathway = '', string $system = ''): ?array {
            $level = trim((string) $level);
            if ($level === '') {
                return null;
            }
            return [
                'level'   => $level,
                'source'  => trim((string) $source),
                'pathway' => $pathway,
                'system'  => $system,
            ];
        };

        $planScore = (int) $pwr['planScore'];
        $maxScore = (int) ($pwr['maxAfterBoosts'] ?? $planScore);
        $boosts = $pwr['boosts'] ?? [];

        // Reports made with the "ten foods together" plan carry a model (see
        // PwrScore::exportModel). For those, step 1 is the first three of the
        // ten, each with its serving, and the boosts become finishing touches
        // in step 2. Older reports keep the earlier layout.
        $together = is_array($pwr['model'] ?? null) && !empty($pwr['planFoodIds']);

        // ---- Step 1, this week: the boosts, topped up with strongest plan foods ----
        $week = [];
        foreach (array_slice($boosts, 0, 3) as $i => $b) {
            $lift = $b['lifts'][0] ?? null;
            $food = $foodById[(string) ($b['foodId'] ?? '')] ?? null;

            // Prefer the pathway that works through the same body system as the
            // coverage chip, so the "why" and the evidence describe the very
            // thing the chip says moves; fall back to the strongest pathway.
            $path = $b['pathways'][0] ?? null;
            if ($lift !== null) {
                foreach ($b['pathways'] ?? [] as $candidate) {
                    if (($candidate['systemId'] ?? '') === ($lift['id'] ?? null)) {
                        $path = $candidate;
                        break;
                    }
                }
            }

            $chips = [['type' => 'score', 'label' => '+' . (int) $b['gain'] . ' PWR Score']];
            if ($lift !== null) {
                $chips[] = ['type' => 'coverage', 'label' => $lift['name'] . ' coverage ' . (int) $lift['from'] . '% to ' . (int) $lift['to'] . '%'];
            }

            $ev = null;
            if (is_array($path)) {
                $ev = $evidence($path['evidence'] ?? '', $path['evidenceSource'] ?? '', (string) ($path['name'] ?? ''), (string) ($path['systemName'] ?? ''));
            }
            if ($ev === null && is_array($food)) {
                $ev = $evidence($food['evidence'] ?? '', $food['evidenceSource'] ?? '');
            }

            $week[] = [
                'id'       => 'w' . ($i + 1),
                'kind'     => 'boost',
                'title'    => ($i === 0 ? 'Add ' : 'Then add ') . $b['name'] . ' to your week',
                'why'      => is_array($path) && trim((string) ($path['plainEnglish'] ?? '')) !== ''
                    ? trim((string) $path['plainEnglish'])
                    : 'It adds something your current plan does not yet cover.',
                'chips'    => $chips,
                'evidence' => $ev,
                'foodId'   => (string) ($b['foodId'] ?? ''),
                'foodName' => (string) $b['name'],
            ];
        }

        $planIds = array_flip($pwr['planFoodIds'] ?? []);

        if ($together) {
            // The boost steps built above move to step 2 as finishing touches.
            $finishing = $week;
            $week = [];
            $servings = [];
            foreach ($pwr['model']['foods'] as $mf) {
                if (is_array($mf['sv'] ?? null)) {
                    $servings[(string) $mf['id']] = $mf['sv'];
                }
            }
            // The same "start here" order and gains the Your fuel cards show: each food is
            // the one that lifts the score most from zero, so the numbers on the two
            // lists agree (not each food's own absolute points, a third scale).
            $buildOrder = [];
            $gainOf = [];
            try {
                $planModel = new \YourPWR\Scoring\PlanModel($pwr['model']);
                $base = [];
                $left = array_map('strval', $pwr['planFoodIds']);
                while ($left !== [] && count($buildOrder) < 3) {
                    $bestKey = 0;
                    $bestScore = -1;
                    foreach ($left as $k => $cand) {
                        $sc = $planModel->score(array_merge($base, [$cand]));
                        if ($sc > $bestScore) {
                            $bestScore = $sc;
                            $bestKey = $k;
                        }
                    }
                    $before = $planModel->score($base);
                    $pick = $left[$bestKey];
                    array_splice($left, $bestKey, 1);
                    $base[] = $pick;
                    $gainOf[$pick] = $bestScore - $before;
                    $buildOrder[] = $pick;
                }
            } catch (\Throwable $e) {
                $buildOrder = array_map('strval', array_slice($pwr['planFoodIds'], 0, 3));
            }
            foreach ($buildOrder as $pid) {
                $f = $foodById[(string) $pid] ?? null;
                if ($f === null) {
                    continue;
                }
                $fname = (string) ($f['identity']['name'] ?? $f['name'] ?? '');
                $src = $f['sources'][0] ?? [];
                $sv = $servings[(string) $pid] ?? null;
                $chips = isset($gainOf[(string) $pid])
                    ? [['type' => 'score', 'label' => '+' . (int) $gainOf[(string) $pid] . ' on your score']]
                    : [];
                if ($sv !== null) {
                    $chips[] = ['type' => 'tag', 'label' => $sv[0] . ', ' . self::weeklyFrequency((int) $sv[3])];
                }
                $week[] = [
                    'id'       => 'w' . (count($week) + 1),
                    'kind'     => 'food',
                    'title'    => 'Make ' . $fname . ' part of your week',
                    'why'      => trim((string) ($src['plainEnglish'] ?? '')) !== ''
                        ? trim((string) $src['plainEnglish'])
                        : 'One of the ten foods that work best together for you.',
                    'chips'    => $chips,
                    'evidence' => $evidence($f['evidence'] ?? '', $f['evidenceSource'] ?? '', (string) ($src['mechanismName'] ?? '')),
                    'foodId'   => (string) $pid,
                    'foodName' => $fname,
                ];
            }
        }

        foreach ($together ? [] : $foods as $f) {
            if (count($week) >= 3) {
                break;
            }
            if (!isset($planIds[$f['id'] ?? ''])) {
                continue;
            }
            $fname = (string) ($f['identity']['name'] ?? $f['name'] ?? '');
            $src = $f['sources'][0] ?? [];
            $week[] = [
                'id'       => 'w' . (count($week) + 1),
                'kind'     => 'food',
                'title'    => 'Build a meal around ' . $fname,
                'why'      => trim((string) ($src['plainEnglish'] ?? '')) !== ''
                    ? trim((string) $src['plainEnglish'])
                    : 'One of your strongest food matches.',
                'chips'    => [],
                'evidence' => $evidence($f['evidence'] ?? '', $f['evidenceSource'] ?? '', (string) ($src['mechanismName'] ?? '')),
                'foodId'   => (string) ($f['id'] ?? ''),
                'foodName' => $fname,
            ];
        }

        // ---- Step 2, over the next month ----
        $month = [];
        if ($together) {
            $month[] = [
                'id'       => 'm1',
                'kind'     => 'tenfoods',
                'title'    => 'Work up to all ten foods',
                'why'      => 'Your ten foods, with a serving for each and a suggested weekly foods list, are in Your ten foods on your online report. Tick what you already eat and the list shows only what is left to add.',
                'chips'    => [['type' => 'score', 'label' => 'Your ten foods: ' . $planScore]],
                'evidence' => null,
                'foodId'   => '',
                'foodName' => '',
            ];
        }
        $opp = $pwr['opportunity'] ?? null;
        if (is_array($opp)) {
            $why = 'It is one of your priorities (' . (int) $opp['priority'] . ' out of 100) and your plan covers ' . (int) $opp['coverage'] . '% of it so far.';
            $ev = null;
            foreach ($boosts as $b) {
                foreach ($b['lifts'] ?? [] as $l) {
                    if (($l['id'] ?? '') !== ($opp['id'] ?? '')) {
                        continue;
                    }
                    $why .= ' Your best addition for it: ' . $b['name'] . '.';
                    foreach ($b['pathways'] ?? [] as $path) {
                        if (($path['systemId'] ?? '') === ($opp['id'] ?? '')) {
                            $ev = $evidence($path['evidence'] ?? '', $path['evidenceSource'] ?? '', (string) ($path['name'] ?? ''), (string) ($path['systemName'] ?? ''));
                            break;
                        }
                    }
                    break 2;
                }
            }
            $month[] = [
                'id'       => 'm1',
                'kind'     => 'focus',
                'title'    => 'Focus on ' . $opp['name'],
                'why'      => $why,
                'chips'    => [
                    ['type' => 'priority', 'label' => 'Priority ' . (int) $opp['priority']],
                    ['type' => 'coverage', 'label' => 'Covered ' . (int) $opp['coverage'] . '%'],
                ],
                'evidence' => $ev,
                'foodId'   => '',
                'foodName' => '',
            ];
        }

        if ($together) {
            foreach ($finishing as $fi => $fs) {
                $fs['id'] = 'm' . (count($month) + 1);
                $fs['title'] = ($fi === 0 ? 'Finishing touch: add ' : 'Then add ') . $fs['foodName'];
                $month[] = $fs;
            }
        }

        foreach ([[$vitamins, 'vitamin'], [$minerals, 'mineral']] as [$list, $kind]) {
            $top = $list[0] ?? null;
            if (!is_array($top) || empty($top['name'])) {
                continue;
            }
            $sources = trim((string) ($top['foodSources'] ?? ''));
            $month[] = [
                'id'       => 'm' . (count($month) + 1),
                'kind'     => 'nutrient',
                'title'    => 'Get more ' . $top['name'],
                'why'      => ($sources !== '' ? 'Good food sources: ' . rtrim($sources, '.') . '.' : trim((string) ($top['plainEnglish'] ?? ''))),
                'chips'    => [['type' => 'tag', 'label' => 'Your top ' . $kind]],
                'evidence' => $evidence($top['evidence'] ?? '', $top['evidenceSource'] ?? ''),
                'foodId'   => '',
                'foodName' => '',
            ];
        }

        // ---- Step 3, long term ----
        $long = [];
        $boostCount = count($boosts);
        if ($boostCount > 0 && $maxScore > $planScore) {
            $long[] = [
                'id'       => 'l1',
                'kind'     => 'climb',
                'title'    => 'Take your PWR Score from ' . $planScore . ' to ' . $maxScore,
                'why'      => ($together ? 'Once your ten foods are in your week, adding ' : 'Adding ') . ($boostCount === 1 ? 'your finishing touch' : 'all ' . $boostCount . ' finishing touches') . ' takes your PWR Score from ' . $planScore . ' to ' . $maxScore . '.',
                'chips'    => [['type' => 'score', 'label' => '+' . ($maxScore - $planScore) . ' PWR Score']],
                'evidence' => null,
                'foodId'   => '',
                'foodName' => '',
            ];
        }
        $long[] = [
            'id'       => 'l' . (count($long) + 1),
            'kind'     => 'retake',
            'title'    => 'Retake the assessment in four to eight weeks',
            'why'      => 'Compare your PWR Score and your priorities to see what has moved.',
            'chips'    => [],
            'evidence' => null,
            'foodId'   => '',
            'foodName' => '',
        ];
        $long[] = [
            'id'       => 'l' . (count($long) + 1),
            'kind'     => 'variety',
            'title'    => 'Keep your plan varied',
            'why'      => 'A mix of different foods covers more pathways than more of the same food.',
            'chips'    => [],
            'evidence' => null,
            'foodId'   => '',
            'foodName' => '',
        ];

        // ---- Score climb strip: today, then each boost in order ----
        $climb = [['label' => $together ? 'With your ten foods' : 'Today', 'score' => $planScore]];
        foreach ($boosts as $b) {
            $climb[] = ['label' => $b['name'], 'score' => (int) $b['scoreAfter']];
        }

        // The boosts are chosen from OUTSIDE the person's top ten foods, on
        // purpose (they fill the gaps the top ten leave), which looks odd
        // beside the Top Priority Foods list unless it is said out loud.
        $weekHasBoost = false;
        foreach ($week as $weekStep) {
            if (($weekStep['kind'] ?? '') === 'boost') {
                $weekHasBoost = true;
                break;
            }
        }
        $weekLead = $together
            ? 'Start here. These three foods do the most for your score, and each one comes with a serving. The other seven, and what to buy, are in Your ten foods.'
            : ($weekHasBoost
                ? 'Start here. The foods below sit outside your top 10 on purpose: they cover gaps your top foods leave, so they lift your score the most.'
                : 'Start here. The small changes with the biggest effect.');

        $phases = [
            ['key' => 'week', 'number' => 1, 'title' => 'This week', 'lead' => $weekLead, 'steps' => $week],
            ['key' => 'month', 'number' => 2, 'title' => 'Over the next month', 'lead' => 'Build on it with the area that matters most to you.', 'steps' => $month],
            ['key' => 'long', 'number' => 3, 'title' => 'Long term', 'lead' => 'Keep it going and track how far you have come.', 'steps' => $long],
        ];

        return [
            'phases'   => array_values(array_filter($phases, fn($ph) => !empty($ph['steps']))),
            'climb'    => $climb,
            'score'    => $planScore,
            'maxScore' => $maxScore,
            'band'     => (string) ($pwr['planBand']['label'] ?? ''),
            'bandKey'  => (string) ($pwr['planBand']['key'] ?? ''),
        ];
    }

    /**
     * The generic (not yet personalised) action-plan content, factored
     * out so both the dashboard's "quick actions" widget and the full
     * Action Plan section can draw on the same list without drifting out
     * of sync.
     */
    private function buildActionPlan(): array
    {
        return [

            'This Week' => [

                'Add at least one serving of oats to your breakfast.',
                'Aim to eat one additional wholegrain food each day.',
                'Include at least five different plant foods this week.'

            ],

            'Over the Next Month' => [

                'Gradually increase your fibre intake.',
                'Drink plenty of water as fibre intake increases.',
                'Introduce a wider variety of minimally processed foods.'

            ],

            'Long-Term Goals' => [

                'Build meals around whole foods.',
                'Maintain a diverse range of plant-based foods.',
                'Review your progress every four weeks.'

            ]
        ];
    }

private function enrichBioactives(array $bioactives): array
{
    foreach ($bioactives as &$bioactive) {

        $id = $bioactive['bioactiveId'];

        // description/plainEnglish/primaryAction/evidence already come
        // straight from BioactiveResolver (which reads the full taxonomy
        // record) — nothing to enrich here, just guard the empty case.
        $bioactive['description'] = $bioactive['description'] ?? '';

$bioactive['mechanisms'] = [];

foreach (array_slice($bioactive['matchedMechanisms'] ?? [], 0, 3) as $m) {

    $mechanismId = $m['mechanismId'] ?? $m['id'] ?? null;

    if (!$mechanismId || !isset($this->mechanismLookup[$mechanismId])) {
        continue;
    }

    $resolved = $this->mechanismLookup[$mechanismId];

    $bioactive['mechanisms'][] = [
        'id'            => $mechanismId,
        'name'          => $resolved['mechanismName'],
        'plainEnglish'  => $resolved['plainEnglish'] ?? '',
        'whyItMatters'  => $resolved['whyItMatters'] ?? '',
        'tooltip'       => $resolved['tooltip'] ?? '',
        'evidence'      => $resolved['evidence'] ?? '',
        'evidenceSource' => $resolved['evidenceSource'] ?? '',
    ];
}
        // Best food sources — via the taxonomy reverse lookup built in the
        // constructor, cross-referenced against THIS person's own scored
        // food list (not a generic ranking), so a food only shows here if
        // it's both a real source of this bioactive AND actually relevant
        // to them.
        $foods = [];

        foreach ($this->foodBioactiveLookup[$id] ?? [] as $foodId) {

            if (!isset($this->foodLookup[$foodId])) {
                continue;
            }

            $food = $this->foodLookup[$foodId];

            $foods[] = [
                'id'          => $foodId,
                'name'        => $food['identity']['name'] ?? $foodId,
                'score'       => $food['clinicalScore'] ?? 0,
                'foodGroupId' => $food['foodGroupId'] ?? null,
            ];
        }

        usort($foods, fn($a, $b) => $b['score'] <=> $a['score']);

        $bioactive['foods'] = array_slice($foods, 0, 5);
    }

    return $bioactives;
}

/**
 * Vitamin/mineral equivalent of enrichBioactives() above — added 30 Sep
 * 2026 for the new Vitamins & Minerals section (VitaminMineralSection),
 * "what they need to think about topping up on, top foods for that"
 * (Simon's own words). NutrientResolver's own resolve() only carries
 * id/name/type/clinicalScore/sources for scoring purposes, so the
 * descriptive content (plainEnglish/description/evidence/foodSources
 * text/deficiencySignal/citations) is merged in here from
 * $this->nutrientContentLookup — the same lookup buildTopNutrientCard()
 * already uses for the Key Vitamin/Key Mineral cards — and this
 * person's own best food matches come from the $this->foodNutrientLookup
 * reverse lookup, cross-referenced against their own scored $foods
 * (via $this->foodLookup), the same "real source AND relevant to them"
 * approach enrichBioactives() takes for bioactives.
 *
 * reportScore is relative to the top score WITHIN THE LIST PASSED IN —
 * call this separately for $vitamins and $minerals (never a combined
 * list), so a vitamin's score reads relative to the strongest vitamin
 * this person has, not diluted by however many minerals outscore it.
 * The dashboard's own merged "Top Nutrients" bar list already covers
 * the cross-type ranking elsewhere (see buildDashboard()'s own
 * $nutrientsRanked).
 */
private function enrichNutrients(array $nutrients): array
{
    if (empty($nutrients)) {
        return [];
    }

    $topScore = 0;
    foreach ($nutrients as $n) {
        $topScore = max($topScore, $n['clinicalScore'] ?? 0);
    }
    $topScore = $topScore > 0 ? $topScore : 1;

    foreach ($nutrients as &$nutrient) {

        $id = $nutrient['nutrientId'];
        $content = $this->nutrientContentLookup[$id] ?? [];

        $nutrient['reportScore']      = (int) round((($nutrient['clinicalScore'] ?? 0) / $topScore) * 100);
        $nutrient['plainEnglish']     = $content['plainEnglish'] ?? '';
        $nutrient['description']      = $content['description'] ?? '';
        $nutrient['primaryAction']    = $content['primaryAction'] ?? '';
        $nutrient['evidence']         = $content['evidence'] ?? '';
        $nutrient['evidenceSource']   = $content['evidenceSource'] ?? '';
        $nutrient['foodSources']      = $content['foodSources'] ?? '';
        $nutrient['deficiencySignal'] = $content['deficiencySignal'] ?? '';
        $nutrient['testedBy']         = $content['testedBy'] ?? '';
        $nutrient['whenToSeeGP']      = $content['whenToSeeGP'] ?? '';
        $nutrient['signalReliability'] = $content['signalReliability'] ?? '';
        $nutrient['citations']        = $content['citations'] ?? [];

        $foods = [];

        foreach ($this->foodNutrientLookup[$id] ?? [] as $foodId) {

            if (!isset($this->foodLookup[$foodId])) {
                continue;
            }

            $food = $this->foodLookup[$foodId];

            $foods[] = [
                'id'          => $foodId,
                'name'        => $food['identity']['name'] ?? $foodId,
                'score'       => $food['clinicalScore'] ?? 0,
                'foodGroupId' => $food['foodGroupId'] ?? null,
            ];
        }

        usort($foods, fn($a, $b) => $b['score'] <=> $a['score']);

        $nutrient['foods'] = array_slice($foods, 0, 5);
    }
    unset($nutrient);

    return $nutrients;
}

    /**
     * The three behaviour questions Movement & General Health leads
     * with — each already scored 0 (best) to 1 (worst) in
     * question-body-system-scoring.json, uniformly across every PHY
     * question, which is what makes the generic resolveMovementAnswer()
     * below possible without per-question special-casing.
     */
    private const MOVEMENT_METRICS = [
        'aerobic' => [
            'questionId' => 'PHY008',
            'label' => 'Aerobic activity',
            'note' => 'NHS guidance suggests at least 150 minutes of moderate activity (or 75 minutes vigorous) most weeks.',
        ],
        'strength' => [
            'questionId' => 'PHY009',
            'label' => 'Muscle-strengthening activity',
            'note' => 'NHS guidance suggests activities that work the major muscles on 2 or more days a week.',
        ],
        'flexibility' => [
            'questionId' => 'PHY010',
            'label' => 'Flexibility & mobility work',
            'note' => 'Regular stretching or mobility work supports the same joints and connective tissue behind your Structural System results.',
        ],
    ];

    /**
     * Symptom-style questions, surfaced only when notably elevated (see
     * resolveMovementAnswer()'s 'watch' threshold) rather than as a bar
     * for every one of them — these read as things worth noting, not
     * habits to score.
     */
    private const MOVEMENT_FLAG_QUESTIONS = [
        'PHY004' => 'Physical stamina',
        'PHY005' => 'Breathlessness during everyday activity',
        'PHY006' => 'Muscle aches or stiffness',
        'PHY007' => 'Joint pain or stiffness',
    ];

    /**
     * Movement & General Health's data, built entirely from this
     * person's own PHY004-PHY010 answers (see MOVEMENT_METRICS/
     * MOVEMENT_FLAG_QUESTIONS above) — deliberately independent of
     * $bodySystemsData/$dashboard above, which are ranked and filtered
     * to score > 0 for the priority-driven sections. Movement is
     * meant to show up the same way for everyone who answered these
     * questions, not only when Circulatory/Respiratory/Structural
     * happen to rank as a top priority.
     *
     * Returns [] when none of these questions were answered (e.g. an
     * older stored report generated before PHY004-PHY010 existed, or a
     * standalone caller that skipped them) — MovementSection::render()
     * treats that the same as LadderSection treats an empty heatMap.
     */
    private function computeMovementProfile(array $answers): array
    {
        $scoringPath = $this->locator->getKnowledgebaseDirectory() . DIRECTORY_SEPARATOR . 'assessment' . DIRECTORY_SEPARATOR . 'question-body-system-scoring.json';

        try {
            $scoring = $this->loader->load($scoringPath);
        } catch (\Throwable $e) {
            // Same defensive stance as the rest of this class when a
            // knowledgebase file is missing — this section simply
            // doesn't render rather than taking the whole report down.
            return [];
        }

        $byId = [];
        foreach ($scoring as $question) {
            if (!empty($question['production_id'])) {
                $byId[$question['production_id']] = $question;
            }
        }

        $metrics = [];
        foreach (self::MOVEMENT_METRICS as $key => $config) {
            $resolved = $this->resolveMovementAnswer(
                $byId[$config['questionId']] ?? null,
                $answers[$config['questionId']] ?? null
            );

            if ($resolved === null) {
                continue;
            }

            $metrics[$key] = $resolved + ['label' => $config['label'], 'note' => $config['note']];
        }

        $flags = [];
        foreach (self::MOVEMENT_FLAG_QUESTIONS as $questionId => $topic) {
            $resolved = $this->resolveMovementAnswer($byId[$questionId] ?? null, $answers[$questionId] ?? null);

            if ($resolved === null || $resolved['status'] === 'good') {
                continue;
            }

            $flags[] = $topic . ': ' . lcfirst($resolved['answerLabel']);
        }

        if (empty($metrics) && empty($flags)) {
            return [];
        }

        return ['metrics' => $metrics, 'flags' => $flags];
    }

    /**
     * Every PHY004-PHY010 question shares the same shape: stored_values
     * run 0 (best/healthiest answer) to 1 (worst), uniformly — confirmed
     * by hand across all seven before writing this generically rather
     * than per-question. That uniformity is what lets one method resolve
     * any of them: no per-question direction flag to get wrong.
     *
     * @return array{answerLabel: string, percent: int, status: string}|null
     */
    private function resolveMovementAnswer(?array $question, mixed $answer): ?array
    {
        if ($question === null || $answer === null || $answer === '') {
            return null;
        }

        $stored = array_map('strval', $question['stored_values'] ?? []);
        $index = array_search((string) $answer, $stored, true);

        if ($index === false || !isset($question['answer_options'][$index])) {
            return null;
        }

        $value = (float) $question['stored_values'][$index];
        // A floor of 4% keeps the bar's fill visibly present even at the
        // worst answer, rather than a fill that reads as a rendering bug.
        $percent = max(4, (int) round((1 - $value) * 100));
        $status = $value <= 0.3 ? 'good' : 'watch';

        return [
            'answerLabel' => $question['answer_options'][$index],
            'percent' => $percent,
            'status' => $status,
        ];
    }

    private function loadLookup(
        string $filename,
        string $arrayName
    ): array {

        $lookup = [];

        $file =
            $this->locator->getTaxonomyDirectory()
            . DIRECTORY_SEPARATOR
            . $filename;

        if (!file_exists($file)) {
            return $lookup;
        }

        $json = $this->loader->load($file);

        if (
            !isset($json[$arrayName]) ||
            !is_array($json[$arrayName])
        ) {
            return $lookup;
        }

        foreach ($json[$arrayName] as $item) {

            if (
                isset($item['id']) &&
                isset($item['name'])
            ) {

                $lookup[$item['id']] = $item['name'];

            }

        }

        return $lookup;
    }
}