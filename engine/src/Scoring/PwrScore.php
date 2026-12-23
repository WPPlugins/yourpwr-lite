<?php

declare(strict_types=1);

namespace YourPWR\Scoring;

use YourPWR\Loader\JsonLoader;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The PWR Score: an absolute, comparable number, where the older "report
 * score" (0-100) was relative to each person's own best food and so showed
 * 100 for everybody.
 *
 * Two levels, one scale (0 to 1000 "PWR points"):
 *
 *  1. FOOD POINTS. One food's raw clinical score (FoodResolver, before the
 *     relative 0-100 normalisation) divided by POINTS_CEILING. The ceiling is
 *     the raw score of the best food under a profile where every body system
 *     is at priority 100, so it is the highest value the pipeline can
 *     produce. A person whose priorities are narrow or low will honestly see
 *     lower numbers than someone whose priorities are broad and high.
 *
 *  2. PLAN SCORE. How well a person's plan (ten foods) covers
 *     their priorities. Since scale version 2 the ten are chosen to work
 *     together: the first is the food that covers most on its own, and each
 *     next one is the food that adds most on top of those already chosen
 *     (greedy, on the plan score itself). Before that the plan was simply the
 *     ten individually strongest foods, which often repeated each other (five
 *     pulses doing the same job) and left several of the ten adding nothing. For every body system: coverage is the weighted share
 *     of that system's pathways the plan reaches, each pathway counted at the
 *     strength of the best food in the plan that reaches it (strength 1-5, so
 *     a second food doing the same job adds nothing, which is the whole
 *     point). The plan score is the priority-weighted mean coverage x 1000.
 *
 * BOOSTS are the same plan score recomputed with one more food. They are
 * chosen greedily (best next food, then best food after that, and so on), so
 * each one shows what that single addition changes, the body systems it
 * lifts, and the new pathways it brings, with the evidence level and source
 * of each pathway taken from mechanisms.json.
 *
 * VERSIONING. FOOD points depend on POINTS_CEILING, which depends on the
 * catalogue: adding a food or a link can raise the highest raw score. When
 * that happens, re-derive the ceiling with engine/src/Build/derive-pwr-ceiling.php, bump
 * SCALE_VERSION, and note it in the changelog so stored/printed numbers are
 * understood as belonging to a scale version. Reports carry the version they
 * were scored with.
 *
 * Pure: no WordPress calls, so it runs in the standalone engine too.
 */
final class PwrScore
{
    /** Bump when POINTS_CEILING or the band cut-offs change. */
    public const SCALE_VERSION = 2;

    /**
     * Raw clinical score of the best food under an all-100 priority profile
     * (687-food catalogue, 4 Oct 2026 after the pathway/food additions, lentils; it was 192.51 before them. Both predate the first release). Re-derive after catalogue
     * changes: score every food with all ten body-system priorities set to
     * 100 and take the highest FoodResolver clinicalScore.
     */
    public const POINTS_CEILING = 192.33;

    public const CEILING_NOTE = 'Highest raw FoodResolver clinicalScore with every body-system priority at 100.';

    /** Foods in "the plan" for the plan score. */
    public const PLAN_SIZE = 10;

    /**
     * The plan, the boosts and the swap choices are drawn from a person's best
     * matching foods only: this many, by individual strength. Keeps the data
     * sent to the report's interactive plan small, and loses nothing real
     * (a food outside a person's best 300 matches cannot add much).
     */
    public const POOL_SIZE = 300;

    /** How many boosts are worked out. */
    public const BOOST_COUNT = 3;

    /** A boost smaller than this many points is not worth showing. */
    public const MIN_BOOST_GAIN = 5;

    /**
     * Food bands, calibrated on 4 Oct 2026 against 18 test profiles x 677
     * foods: 600+ is roughly the top 2% of all food scores, 450 the top 10%,
     * 340 the top 25%, 250 the top 50%.
     *
     * @var array<int, array{min:int,key:string,label:string}>
     */
    private const FOOD_BANDS = [
        ['min' => 600, 'key' => 'outstanding', 'label' => 'Outstanding'],
        ['min' => 450, 'key' => 'excellent',   'label' => 'Excellent'],
        ['min' => 340, 'key' => 'strong',      'label' => 'Strong'],
        ['min' => 250, 'key' => 'good',        'label' => 'Good'],
        ['min' => 0,   'key' => 'supportive',  'label' => 'Supportive'],
    ];

    /**
     * Plan bands (scale version 2). With the ten foods chosen to work together,
     * a plan scores about 750-890 across test profiles (median about 800, 30
     * profiles with different priority breadth and allergy/diet exclusions), so
     * the bands sit across that range, with the lower bands used for "Today"
     * (what a person already eats, which starts at 0 and climbs towards the
     * plan). The first 5 Oct 2026 bands (700/550/400/250) were for ten foods
     * picked one by one, whose scores ran 500-710.
     *
     * @var array<int, array{min:int,key:string,label:string}>
     */
    private const PLAN_BANDS = [
        ['min' => 850, 'key' => 'outstanding', 'label' => 'Outstanding'],
        ['min' => 780, 'key' => 'excellent',   'label' => 'Excellent'],
        ['min' => 650, 'key' => 'strong',      'label' => 'Strong'],
        ['min' => 450, 'key' => 'good',        'label' => 'Good'],
        ['min' => 0,   'key' => 'supportive',  'label' => 'Supportive'],
    ];

    /**
     * Where Outstanding starts on the scale a stored report was scored on. Reports
     * made before scale version 2 (ten foods picked one by one) keep their own 700;
     * everything newer uses the current bands.
     *
     * @param array<string, mixed> $pwr a report's stored 'pwr' block
     */
    public static function outstandingMinFor(array $pwr): int
    {
        if ((int) ($pwr['scaleVersion'] ?? 1) < 2) {
            return 700;
        }

        foreach (self::PLAN_BANDS as $b) {
            if ($b['key'] === 'outstanding') {
                return $b['min'];
            }
        }

        return 850;
    }

    /** Food band cut-offs, for the methodology page. */
    public static function foodBands(): array
    {
        return self::FOOD_BANDS;
    }

    /** Band cut-offs for the report's interactive plan, so the browser uses the same ones. */
    public static function planBands(): array
    {
        return self::PLAN_BANDS;
    }

    /**
     * Food groups never offered as a boost: concentrated powders, adaptogens
     * and medicinal mushrooms are not "add this to your week" foods. Single
     * foods can also opt out with "boostable": false in foods.json (rare
     * spices, supplement-style oils, and similar). Both only affect which
     * foods a boost may suggest, never any food's own points.
     */
    private const BOOST_EXCLUDED_GROUPS = ['Algae & Botanicals', 'Sea Vegetables'];

    /** @var array<string, bool> food id => true when it may be suggested as a boost */
    private array $boostable = [];

    /** @var array<string, array<string, float>>|null system id => mechanism id => weight */
    private ?array $systemWeights = null;

    /** @var array<string, string> */
    private array $systemNames = [];

    /** @var array<string, array<string, mixed>> */
    private array $mechanisms = [];

    /** @var array<string, array{name:string,group:string,serving:?array}> food id => display facts */
    private array $foodMeta = [];

    public function __construct(
        private JsonLoader $loader,
        private string $knowledgePath
    ) {}

    // ------------------------------------------------------------------
    // Food level
    // ------------------------------------------------------------------

    public static function foodPoints(float $rawClinicalScore): int
    {
        if ($rawClinicalScore <= 0) {
            return 0;
        }

        return (int) min(1000, round($rawClinicalScore / self::POINTS_CEILING * 1000));
    }

    /** @return array{key:string,label:string} */
    public static function foodBand(int $points): array
    {
        return self::band(self::FOOD_BANDS, $points);
    }

    /** @return array{key:string,label:string} */
    public static function planBand(int $points): array
    {
        return self::band(self::PLAN_BANDS, $points);
    }

    /**
     * @param array<int, array{min:int,key:string,label:string}> $bands
     * @return array{key:string,label:string}
     */
    private static function band(array $bands, int $points): array
    {
        foreach ($bands as $band) {
            if ($points >= $band['min']) {
                return ['key' => $band['key'], 'label' => $band['label']];
            }
        }

        return ['key' => 'supportive', 'label' => 'Supportive'];
    }

    // ------------------------------------------------------------------
    // Plan level
    // ------------------------------------------------------------------

    /**
     * @param array<int, array<string, mixed>> $foodResults FoodResolver::resolve() output (strongest first)
     * @param array<string, int|float>         $priorities  body-system id => priority 0-100
     * @return array<string, mixed>|null null when there is nothing to score
     */
    public function evaluate(array $foodResults, array $priorities): ?array
    {
        $this->loadTaxonomy();

        $priorities = array_filter($priorities, fn($p) => $p > 0);

        if ($foodResults === [] || $priorities === []) {
            return null;
        }

        // food id => [mechanism id => strength]
        $strengths = [];
        $names = [];

        foreach ($foodResults as $food) {
            $id = (string) $food['foodId'];
            $names[$id] = (string) ($food['name'] ?? $id);

            foreach ($food['matchedMechanisms'] ?? [] as $m) {
                $strengths[$id][(string) $m['id']] = (float) $m['strength'];
            }
        }

        $order = array_map(fn($f) => (string) $f['foodId'], $foodResults);

        $pool = $this->candidatePool($order);

        // ---- The plan: ten foods chosen to work together ----
        $plan = $this->chooseTogether($pool, $strengths, $priorities);
        $pool = array_values(array_filter($pool, fn($id) => !in_array($id, $plan, true)));

        $coverage = $this->coverage($plan, $strengths);
        $score = $this->score($coverage, $priorities);

        // ---- Greedy boosts ----
        $boosts = [];
        $current = $plan;
        $currentScore = $score;
        $currentCoverage = $coverage;

        for ($step = 0; $step < self::BOOST_COUNT; $step++) {
            $best = null;
            $bestScore = -1.0;

            foreach ($pool as $candidate) {
                if (in_array($candidate, $current, true)) {
                    continue;
                }

                $c = $this->coverage(array_merge($current, [$candidate]), $strengths);
                $s = $this->score($c, $priorities);

                if ($s > $bestScore) {
                    $bestScore = $s;
                    $best = [$candidate, $c];
                }
            }

            if ($best === null || round($bestScore) - round($currentScore) < self::MIN_BOOST_GAIN) {
                break;
            }

            [$candidateId, $newCoverage] = $best;

            $before = (int) round($currentScore);
            $after = (int) round($bestScore);

            $boosts[] = [
                'foodId'      => $candidateId,
                'name'        => $names[$candidateId],
                'gain'        => $after - $before,
                'scoreBefore' => $before,
                'scoreAfter'  => $after,
                'bandBefore'  => self::planBand($before)['label'],
                'bandAfter'   => self::planBand($after)['label'],
                'unlocksBand' => self::planBand($after)['key'] !== self::planBand($before)['key']
                    ? self::planBand($after)['label']
                    : null,
                'lifts'       => $this->lifts($currentCoverage, $newCoverage, $priorities),
                'pathways'    => $this->newPathways($current, $candidateId, $strengths, $priorities),
            ];

            $current[] = $candidateId;
            $currentScore = $bestScore;
            $currentCoverage = $newCoverage;
        }

        // ---- Per-system view, highest priority first ----
        $systems = [];
        foreach ($priorities as $systemId => $priority) {
            $systems[] = [
                'id'       => $systemId,
                'name'     => $this->systemNames[$systemId] ?? $systemId,
                'priority' => (int) round($priority),
                'coverage' => (int) round(($coverage[$systemId] ?? 0) * 100),
            ];
        }
        usort($systems, fn($a, $b) => [$b['priority'], $a['coverage']] <=> [$a['priority'], $b['coverage']]);

        // The best place to improve: priority-weighted gap, so a big priority
        // with poor coverage beats a small priority with none.
        $opportunity = null;
        $bestGap = 0.0;
        foreach ($systems as $s) {
            $gap = $s['priority'] * (100 - $s['coverage']);
            if ($gap > $bestGap) {
                $bestGap = $gap;
                $opportunity = $s;
            }
        }

        $planPoints = (int) round($score);

        return [
            'scaleVersion'  => self::SCALE_VERSION,
            'method'        => 'together',
            'planFoodIds'   => $plan,
            'planFoodNames' => array_map(fn($id) => $names[$id], $plan),
            'planScore'     => $planPoints,
            'planBand'      => self::planBand($planPoints),
            'systems'       => $systems,
            'opportunity'   => $opportunity,
            'boosts'        => $boosts,
            'maxAfterBoosts' => (int) round($currentScore),
        ];
    }

    /**
     * Foods the plan, boosts and swaps may use: the best POOL_SIZE matches,
     * minus anything not an everyday food (concentrated powders, adaptogens,
     * medicinal mushrooms, rare spices: see BOOST_EXCLUDED_GROUPS).
     *
     * @param string[] $order every resolved food id, strongest first
     * @return string[]
     */
    private function candidatePool(array $order): array
    {
        return array_values(array_filter(
            array_slice($order, 0, self::POOL_SIZE),
            fn($id) => $this->boostable[$id] ?? true
        ));
    }

    /**
     * Everything the report's interactive plan needs to redo this maths in the
     * browser (assets/js/pwr-plan.js), in a compact form: this person's
     * priorities and the pathways behind each body system, and for every food
     * in the candidate pool its points, serving guidance and strength on each
     * pathway. Foods are in strength order, which is also the order ties are
     * broken in, so the browser reaches the same plan, boosts and swaps as
     * evaluate() does.
     *
     * Stored with the report when it is generated, so an old report keeps
     * working however the catalogue changes later.
     *
     * @param array<int, array<string, mixed>> $foodResults FoodResolver::resolve() output
     * @param array<string, int|float>         $priorities  body-system id => priority 0-100
     * @param string[]                         $plan        the plan evaluate() chose
     * @return array<string, mixed>|null
     */
    public function exportModel(array $foodResults, array $priorities, array $plan, bool $withStars = true): ?array
    {
        $this->loadTaxonomy();

        $priorities = array_filter($priorities, fn($p) => $p > 0);

        if ($foodResults === [] || $priorities === []) {
            return null;
        }

        // Pathway index: only pathways that belong to a body system this person has a priority for.
        $mechIndex = [];
        $mechList = [];
        $sys = [];
        foreach ($priorities as $systemId => $priority) {
            $w = [];
            foreach ($this->systemWeights[$systemId] ?? [] as $mechanismId => $weight) {
                if (!isset($mechIndex[$mechanismId])) {
                    $mechIndex[$mechanismId] = count($mechList);
                    $m = $this->mechanisms[$mechanismId] ?? [];
                    $mechList[] = [
                        'id' => (string) $mechanismId,
                        'n'  => (string) ($m['name'] ?? $mechanismId),
                        't'  => (string) ($m['plainEnglish'] ?? ''),
                        'e'  => (string) ($m['evidence'] ?? ''),
                    ];
                }
                $w[] = [$mechIndex[$mechanismId], $weight];
            }
            $sys[] = ['id' => (string) $systemId, 'n' => $this->systemNames[$systemId] ?? (string) $systemId, 'p' => (int) round($priority), 'w' => $w];
        }

        $byId = [];
        foreach ($foodResults as $f) {
            $byId[(string) $f['foodId']] = $f;
        }
        $order = array_keys($byId);
        $nutrition = $this->nutritionPer100();
        $stars = $withStars ? $this->starData() : ['min' => 0, 'total' => 0, 'foods' => []];

        $foods = [];
        foreach ($this->candidatePool($order) as $id) {
            $f = $byId[$id];
            $s = [];
            foreach ($f['matchedMechanisms'] ?? [] as $m) {
                if (isset($mechIndex[(string) $m['id']])) {
                    $s[] = [$mechIndex[(string) $m['id']], (float) $m['strength']];
                }
            }
            $meta = $this->foodMeta[$id] ?? ['name' => (string) ($f['name'] ?? $id), 'group' => (string) ($f['foodGroupName'] ?? ''), 'serving' => null];
            $sv = $meta['serving'];
            $star = $stars['foods'][$id] ?? null;
            $foods[] = [
                'id' => $id,
                'n'  => (string) ($f['name'] ?? $meta['name']),
                'g'  => (string) ($f['foodGroupName'] ?? $meta['group']),
                'pt' => self::foodPoints((float) ($f['clinicalScore'] ?? 0)),
                's'  => $s,
                'sv' => is_array($sv) ? [(string) $sv['label'], $sv['amount'] + 0, (string) $sv['unit'], (int) $sv['perWeek']] : null,
                'nu' => $nutrition[$id] ?? null,
            ] + (is_array($star) ? ['st' => [(int) $star['score'], (int) $star['pathways'], $star['systems']]] : []);
        }

        return [
            'v'     => self::SCALE_VERSION,
            'bands' => array_map(fn($b) => [$b['min'], $b['label'], $b['key']], self::PLAN_BANDS),
            'size'  => self::PLAN_SIZE,
            'boosts' => self::BOOST_COUNT,
            'minGain' => self::MIN_BOOST_GAIN,
            'sys'   => $sys,
            'mech'  => $mechList,
            'foods' => $foods,
            'plan'  => array_values($plan),
            'stars' => ['min' => (int) $stars['min'], 'total' => (int) $stars['total']],
        ];
    }

    /**
     * The Star PWR foods (see Build/derive-stars.php): a fixed list that does not depend
     * on the client. Empty when the file is missing, so a report simply has no Stars.
     *
     * @return array{min:int,total:int,foods:array<string,array<string,mixed>>}
     */
    private function starData(): array
    {
        $path = $this->knowledgePath . '/taxonomy/food-stars.json';
        if (!is_file($path)) {
            return ['min' => 0, 'total' => 0, 'foods' => []];
        }

        $d = $this->loader->load($path);

        return ['min' => (int) ($d['min'] ?? 0), 'total' => (int) ($d['total'] ?? 0), 'foods' => is_array($d['foods'] ?? null) ? $d['foods'] : []];
    }

    /** @return array<string, array{0:float|int|null,1:float|int|null,2:float|int|null}> food id => kcal, protein, fibre per 100 g */
    private function nutritionPer100(): array
    {
        $facts = $this->loader->load($this->knowledgePath . '/taxonomy/food-nutrition-facts.json')['facts'] ?? [];
        $out = [];

        // The facts file is an object keyed by food id (FD001 => {kcal, protein, ...}).
        foreach ($facts as $id => $entry) {
            if (is_array($entry)) {
                $out[(string) $id] = [$entry['kcal'] ?? null, $entry['protein'] ?? null, $entry['fibre'] ?? null];
            }
        }

        return $out;
    }

    /**
     * Picks PLAN_SIZE foods that work together: each step takes the food that
     * raises the plan score most given the foods already chosen. Ties go to the
     * food that is individually stronger (the pool is in strength order and a
     * later food must beat the best so far strictly).
     *
     * @param string[] $pool candidate food ids, strongest first
     * @param array<string, array<string, float>> $strengths
     * @param array<string, int|float> $priorities
     * @return string[] food ids in the order they were chosen
     */
    public function chooseTogether(array $pool, array $strengths, array $priorities): array
    {
        $plan = [];

        for ($step = 0; $step < self::PLAN_SIZE; $step++) {
            $best = null;
            $bestScore = -1.0;

            foreach ($pool as $candidate) {
                if (in_array($candidate, $plan, true)) {
                    continue;
                }

                $s = $this->score($this->coverage(array_merge($plan, [$candidate]), $strengths), $priorities);

                if ($s > $bestScore) {
                    $bestScore = $s;
                    $best = $candidate;
                }
            }

            if ($best === null) {
                break;
            }

            $plan[] = $best;
        }

        return $plan;
    }

    /**
     * Coverage per body system, 0-1, for a set of foods.
     *
     * @param string[] $foodIds
     * @param array<string, array<string, float>> $strengths
     * @return array<string, float>
     */
    private function coverage(array $foodIds, array $strengths): array
    {
        $out = [];

        foreach ($this->systemWeights as $systemId => $weights) {
            $total = array_sum($weights);
            if ($total <= 0) {
                $out[$systemId] = 0.0;
                continue;
            }

            $got = 0.0;
            foreach ($weights as $mechanismId => $weight) {
                $best = 0.0;
                foreach ($foodIds as $foodId) {
                    $s = $strengths[$foodId][$mechanismId] ?? 0.0;
                    if ($s > $best) {
                        $best = $s;
                    }
                }
                $got += $weight * $best / 5;
            }

            $out[$systemId] = $got / $total;
        }

        return $out;
    }

    /**
     * @param array<string, float> $coverage
     * @param array<string, int|float> $priorities
     */
    private function score(array $coverage, array $priorities): float
    {
        $sum = array_sum($priorities);
        if ($sum <= 0) {
            return 0.0;
        }

        $weighted = 0.0;
        foreach ($priorities as $systemId => $priority) {
            $weighted += $priority * ($coverage[$systemId] ?? 0.0);
        }

        return $weighted / $sum * 1000;
    }

    /**
     * The three body systems this boost lifts most, priority-weighted.
     *
     * @return array<int, array{id:string,name:string,from:int,to:int}>
     */
    private function lifts(array $before, array $after, array $priorities): array
    {
        $rows = [];

        foreach ($priorities as $systemId => $priority) {
            $delta = ($after[$systemId] ?? 0) - ($before[$systemId] ?? 0);
            if ($delta > 0.005) {
                $rows[] = [$priority * $delta, $systemId];
            }
        }

        rsort($rows);

        $lifts = array_map(
            fn($r) => [
                'id'   => $r[1],
                'name' => $this->systemNames[$r[1]] ?? $r[1],
                'from' => (int) round(($before[$r[1]] ?? 0) * 100),
                'to'   => (int) round(($after[$r[1]] ?? 0) * 100),
            ],
            array_slice($rows, 0, 3)
        );

        // A system that moves less than a whole per cent would read "84% to 84%".
        return array_values(array_filter($lifts, fn($l) => $l['to'] > $l['from']));
    }

    /**
     * Pathways this food reaches that nothing already in the plan reaches as
     * well, ranked by how much each one moves the score.
     *
     * @param string[] $plan
     * @param array<string, array<string, float>> $strengths
     * @return array<int, array<string, string>>
     */
    private function newPathways(array $plan, string $foodId, array $strengths, array $priorities): array
    {
        $rows = [];

        foreach ($this->systemWeights as $systemId => $weights) {
            $priority = $priorities[$systemId] ?? 0;
            if ($priority <= 0) {
                continue;
            }

            $total = array_sum($weights);

            foreach ($weights as $mechanismId => $weight) {
                $new = $strengths[$foodId][$mechanismId] ?? 0.0;
                if ($new <= 0) {
                    continue;
                }

                $best = 0.0;
                foreach ($plan as $inPlan) {
                    $best = max($best, $strengths[$inPlan][$mechanismId] ?? 0.0);
                }

                $gain = $new - $best;
                if ($gain <= 0) {
                    continue;
                }

                $impact = $priority * $weight * $gain / 5 / $total;

                if (!isset($rows[$mechanismId]) || $impact > $rows[$mechanismId][0]) {
                    $rows[$mechanismId] = [$impact, $systemId];
                }
            }
        }

        uasort($rows, fn($a, $b) => $b[0] <=> $a[0]);

        $out = [];
        foreach (array_slice($rows, 0, 3, true) as $mechanismId => [$impact, $systemId]) {
            $m = $this->mechanisms[$mechanismId] ?? [];
            $out[] = [
                'id'             => (string) $mechanismId,
                'name'           => (string) ($m['name'] ?? $mechanismId),
                'plainEnglish'   => (string) ($m['plainEnglish'] ?? ''),
                'systemId'       => $systemId,
                'systemName'     => $this->systemNames[$systemId] ?? $systemId,
                'evidence'       => (string) ($m['evidence'] ?? ''),
                'evidenceSource' => (string) ($m['evidenceSource'] ?? ''),
            ];
        }

        return $out;
    }

    private function loadTaxonomy(): void
    {
        if ($this->systemWeights !== null) {
            return;
        }

        $bsm = $this->loader->load($this->knowledgePath . '/taxonomy/body-systems-mechanisms.json');

        $this->systemWeights = [];

        foreach ($bsm['bodySystems'] ?? [] as $system) {
            $this->systemNames[$system['id']] = (string) ($system['name'] ?? $system['id']);

            foreach ($system['mechanisms'] ?? [] as $m) {
                $this->systemWeights[$system['id']][(string) $m['id']] = (float) ($m['weight'] ?? 0);
            }
        }

        $foods = $this->loader->load($this->knowledgePath . '/taxonomy/foods.json');

        foreach ($foods['foods'] ?? [] as $food) {
            $this->foodMeta[(string) $food['id']] = [
                'name'    => (string) ($food['name'] ?? $food['id']),
                'group'   => (string) ($food['foodGroupName'] ?? ''),
                'serving' => isset($food['serving']) && is_array($food['serving']) ? $food['serving'] : null,
            ];
            $this->boostable[(string) $food['id']] = ($food['boostable'] ?? true) !== false
                && !in_array($food['foodGroupName'] ?? '', self::BOOST_EXCLUDED_GROUPS, true);
        }

        $mechanisms = $this->loader->load($this->knowledgePath . '/taxonomy/mechanisms.json');

        foreach ($mechanisms['mechanisms'] ?? [] as $m) {
            $this->mechanisms[(string) $m['id']] = $m;
        }
    }
}
