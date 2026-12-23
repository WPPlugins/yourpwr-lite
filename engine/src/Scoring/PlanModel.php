<?php

declare(strict_types=1);

namespace YourPWR\Scoring;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The PWR plan maths run on a stored plan model (PwrScore::exportModel()),
 * with no catalogue access. It is the PHP twin of assets/js/pwr-plan.js: the
 * browser and the server must give the same numbers for the same plan, and
 * tests/plan-parity (see engine/tests) checks that they do.
 *
 * Used where a plan has been changed after the report was generated: the
 * visitor's swaps and ticks, applied again for the PDF, and to check what the
 * browser sends back before it is saved.
 */
final class PlanModel
{
    /** @var array<string, mixed> */
    private array $model;

    /** @var array<string, int> food id => index in $model['foods'] */
    private array $index = [];

    /** @var array<int, array<int, float>> food index => dense strengths by pathway index */
    private array $strengths = [];

    private int $mechCount;

    /** @var float[] */
    private array $sysTotal = [];

    private float $prioSum = 0.0;

    /** @param array<string, mixed> $model */
    public function __construct(array $model)
    {
        $this->model = $model;
        $this->mechCount = count($model['mech'] ?? []);

        foreach ($model['foods'] ?? [] as $i => $food) {
            $this->index[(string) $food['id']] = $i;
            $dense = array_fill(0, $this->mechCount, 0.0);
            foreach ($food['s'] as [$m, $strength]) {
                $dense[$m] = (float) $strength;
            }
            $this->strengths[$i] = $dense;
        }

        foreach ($model['sys'] as $i => $sys) {
            $total = 0.0;
            foreach ($sys['w'] as $pair) {
                $total += $pair[1];
            }
            $this->sysTotal[$i] = $total;
            $this->prioSum += $sys['p'];
        }
    }

    public function hasFood(string $id): bool
    {
        return isset($this->index[$id]);
    }

    /** @return array<string, mixed> */
    public function food(string $id): array
    {
        return $this->model['foods'][$this->index[$id]];
    }

    /**
     * @param string[] $ids
     * @return float[] best strength per pathway
     */
    private function best(array $ids): array
    {
        $best = array_fill(0, $this->mechCount, 0.0);

        foreach ($ids as $id) {
            foreach ($this->strengths[$this->index[$id]] as $m => $v) {
                if ($v > $best[$m]) {
                    $best[$m] = $v;
                }
            }
        }

        return $best;
    }

    /**
     * @param float[] $best
     * @return float[] coverage 0-1 per body system, in the model's system order
     */
    private function coverageFromBest(array $best): array
    {
        $out = [];

        foreach ($this->model['sys'] as $i => $sys) {
            $total = $this->sysTotal[$i];

            if ($total <= 0) {
                $out[] = 0.0;
                continue;
            }

            $got = 0.0;
            foreach ($sys['w'] as [$m, $weight]) {
                $got += $weight * $best[$m] / 5;
            }
            $out[] = $got / $total;
        }

        return $out;
    }

    /** @param float[] $coverage */
    private function scoreFromCoverage(array $coverage): float
    {
        if ($this->prioSum <= 0) {
            return 0.0;
        }

        $weighted = 0.0;
        foreach ($this->model['sys'] as $i => $sys) {
            $weighted += $sys['p'] * $coverage[$i];
        }

        return $weighted / $this->prioSum * 1000;
    }

    /** @param string[] $ids */
    public function score(array $ids): int
    {
        return (int) round($this->scoreFromCoverage($this->coverageFromBest($this->best($ids))));
    }

    public function band(int $points): array
    {
        foreach ($this->model['bands'] as [$min, $label, $key]) {
            if ($points >= $min) {
                return ['key' => $key, 'label' => $label];
            }
        }

        return ['key' => 'supportive', 'label' => 'Supportive'];
    }

    /**
     * Greedy boosts for a plan, drawn from the pool (every model food not in
     * the plan and not excluded), strongest first.
     *
     * @param string[] $plan
     * @param string[] $exclude
     * @return array{boosts: array<int, array<string, mixed>>, maxAfter: int}
     */
    public function boosts(array $plan, array $exclude = []): array
    {
        $skip = array_flip(array_merge($plan, $exclude));
        $pool = [];
        foreach ($this->model['foods'] as $f) {
            if (!isset($skip[$f['id']])) {
                $pool[] = (string) $f['id'];
            }
        }

        $current = $plan;
        $curBest = $this->best($current);
        $curCov = $this->coverageFromBest($curBest);
        $curScore = $this->scoreFromCoverage($curCov);
        $out = [];

        for ($step = 0; $step < (int) $this->model['boosts']; $step++) {
            $bestId = null;
            $bestScore = -1.0;
            $bestCov = null;
            $bestVec = null;

            foreach ($pool as $id) {
                if (in_array($id, $current, true)) {
                    continue;
                }

                $v = $this->strengths[$this->index[$id]];
                $nb = $curBest;
                foreach ($v as $m => $x) {
                    if ($x > $nb[$m]) {
                        $nb[$m] = $x;
                    }
                }
                $c = $this->coverageFromBest($nb);
                $s = $this->scoreFromCoverage($c);

                if ($s > $bestScore) {
                    $bestScore = $s;
                    $bestId = $id;
                    $bestCov = $c;
                    $bestVec = $nb;
                }
            }

            if ($bestId === null || (int) round($bestScore) - (int) round($curScore) < (int) $this->model['minGain']) {
                break;
            }

            $before = (int) round($curScore);
            $after = (int) round($bestScore);
            $out[] = [
                'foodId'      => $bestId,
                'name'        => $this->food($bestId)['n'],
                'gain'        => $after - $before,
                'scoreBefore' => $before,
                'scoreAfter'  => $after,
                'unlocksBand' => $this->band($after)['key'] !== $this->band($before)['key'] ? $this->band($after)['label'] : null,
                'lifts'       => array_values(array_filter($this->moves($curCov, $bestCov, 3), fn($r) => $r['to'] > $r['from'])),
            ];

            $current[] = $bestId;
            $curBest = $bestVec;
            $curCov = $bestCov;
            $curScore = $bestScore;
        }

        return ['boosts' => $out, 'maxAfter' => (int) round($curScore)];
    }

    /**
     * The body systems a change moves most, priority-weighted, signed.
     *
     * @param float[] $before
     * @param float[] $after
     * @return array<int, array{id:string,name:string,from:int,to:int}>
     */
    public function moves(array $before, array $after, int $n = 3): array
    {
        $rows = [];

        foreach ($this->model['sys'] as $i => $sys) {
            $d = $after[$i] - $before[$i];
            if (abs($d) > 0.005) {
                $rows[] = [
                    'w' => $sys['p'] * abs($d),
                    'id' => $sys['id'],
                    'name' => $sys['n'],
                    'from' => (int) round($before[$i] * 100),
                    'to' => (int) round($after[$i] * 100),
                ];
            }
        }

        usort($rows, fn($a, $b) => $b['w'] <=> $a['w']);

        return array_map(
            fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'from' => $r['from'], 'to' => $r['to']],
            array_slice($rows, 0, $n)
        );
    }

    /**
     * Coverage 0-1 per body system, in the model's system order, for a set of foods.
     *
     * @param string[] $ids
     * @return float[]
     */
    public function coverage(array $ids): array
    {
        return $this->coverageFromBest($this->best($ids));
    }

    /**
     * What a food adds to the rest of a plan: the body systems it lifts most
     * (priority-weighted), by name.
     *
     * @param string[] $rest the plan without the food
     * @return string[]
     */
    public function liftedBy(string $id, array $rest, int $n = 2): array
    {
        $before = $this->coverage($rest);
        $after = $this->coverage(array_merge($rest, [$id]));

        return array_values(array_map(
            static fn($r) => (string) $r['name'],
            array_filter($this->moves($before, $after, $n), static fn($r) => $r['to'] > $r['from'])
        ));
    }

    /**
     * How well two foods work as a pair: the points they score together beyond
     * the stronger of the two alone, and the body systems where together they
     * cover more than either does by itself (priority-weighted, by name).
     *
     * @return array{gain: int, systems: string[]}
     */
    public function pairing(string $a, string $b, int $n = 2): array
    {
        $ca = $this->coverage([$a]);
        $cb = $this->coverage([$b]);
        $cp = $this->coverage([$a, $b]);
        $rows = [];

        foreach ($this->model['sys'] as $i => $sys) {
            $d = $cp[$i] - max($ca[$i], $cb[$i]);
            if ($d > 0.005) {
                $rows[] = ['w' => $sys['p'] * $d, 'name' => (string) $sys['n']];
            }
        }
        usort($rows, static fn($x, $y) => $y['w'] <=> $x['w']);

        $gain = (int) round($this->scoreFromCoverage($cp)) - max((int) round($this->scoreFromCoverage($ca)), (int) round($this->scoreFromCoverage($cb)));

        return ['gain' => $gain, 'systems' => array_map(static fn($r) => $r['name'], array_slice($rows, 0, $n))];
    }

    /**
     * Everything a page needs about a plan: its score, per-system coverage and boosts.
     *
     * @param string[] $plan
     * @param string[] $exclude
     * @return array<string, mixed>
     */
    public function evaluate(array $plan, array $exclude = []): array
    {
        $cov = $this->coverageFromBest($this->best($plan));
        $points = (int) round($this->scoreFromCoverage($cov));
        $bo = $this->boosts($plan, $exclude);

        $systems = [];
        foreach ($this->model['sys'] as $i => $sys) {
            $systems[] = ['id' => $sys['id'], 'name' => $sys['n'], 'priority' => (int) round($sys['p']), 'coverage' => (int) round($cov[$i] * 100)];
        }

        return [
            'planScore' => $points,
            'band'      => $this->band($points),
            'systems'   => $systems,
            'boosts'    => $bo['boosts'],
            'maxAfter'  => $bo['maxAfter'],
        ];
    }
}
