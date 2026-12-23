<?php

declare(strict_types=1);

namespace YourPWR\Scoring;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Where each food sits on "Your Plate", and how it counts towards 5 a day.
 *
 * The map is knowledgebase/taxonomy/plate-map.json, one entry per food id:
 *
 *   a  plate area: veg, fruit, starch, protein, dairy, cook (herbs, spices, oils),
 *      drink, or none (kept off the plate: supplements, powders, specialist foods)
 *   f  portions of fruit and veg (or pulse) in one serving, at 80 g a portion
 *      (30 g for dried fruit), as the NHS 5 A DAY rules count them
 *   k  how it counts: f = fruit and veg, p = pulse (once a day at most), null = no
 *   e  1 for an everyday food (listed first when someone adds foods)
 *   d  1 for dried fruit
 *
 * The browser (assets/js/pwr-plate.js) does the same sums from the same map, and
 * clean() checks what it sends back before it is saved, the way
 * YourPWR_Plan_State_Endpoint does for the ten-food plan.
 */
final class PlateMap
{
    public const AREAS = ['veg', 'fruit', 'starch', 'protein', 'dairy', 'cook', 'drink'];

    private const MAX_LIST = 80;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $map = null;

    /** @return array<string, array<string, mixed>> food id => entry */
    public static function load(): array
    {
        if (self::$map === null) {
            $path = __DIR__ . '/../../../knowledgebase/taxonomy/plate-map.json';
            $json = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
            self::$map = is_array($json) ? $json : [];
        }

        return self::$map;
    }

    /** The plate entry for a food, or null when it is not on the map or is kept off the plate. */
    public static function entry(string $foodId): ?array
    {
        $e = self::load()[$foodId] ?? null;

        return (is_array($e) && in_array($e['a'] ?? '', self::AREAS, true)) ? $e : null;
    }

    /**
     * Portions of fruit, veg and pulses one serving of a food gives, 0 for a food that does not count.
     */
    public static function portions(string $foodId): float
    {
        $e = self::entry($foodId);

        return $e === null || empty($e['k']) ? 0.0 : (float) ($e['f'] ?? 0);
    }

    /**
     * Portions a day from the foods on the plate: each food's portions on each of its
     * days, with pulses counted once on any one day however many are eaten, averaged
     * over the week.
     *
     * @param array<int, array{id: string, days: int[]}> $foods
     */
    public static function fiveADay(array $foods): float
    {
        $fv = array_fill(0, 7, 0.0);
        $pulse = array_fill(0, 7, 0);

        foreach ($foods as $food) {
            $e = self::entry((string) $food['id']);
            if ($e === null || empty($e['k'])) {
                continue;
            }
            foreach ($food['days'] as $day) {
                if ($e['k'] === 'p') {
                    $pulse[$day] = 1;
                } else {
                    $fv[$day] += (float) $e['f'];
                }
            }
        }

        $total = 0.0;
        for ($d = 0; $d < 7; $d++) {
            $total += $fv[$d] + $pulse[$d];
        }

        return $total / 7;
    }

    /**
     * Which days each food on the plate falls on, worked out the way the page does it
     * (assets/js/pwr-plate.js weekGrid): foods are spread evenly over the week, or sit on
     * the days the person picked, and pulses, which count once a day, are kept on separate
     * days where they can be. The PDF uses this so its week matches the screen.
     *
     * @param string[]                               $order plate foods in the page's order (model order, foods on the map only)
     * @param array<string, array{w: int, days?: ?int[]}> $on    the foods on the plate: id => servings a week, and picked days if any
     * @return array<string, int[]> food id => days 0 (Monday) to 6
     */
    public static function weekPlan(array $order, array $on): array
    {
        $index = array_flip($order);
        $spread = static function (string $id, int $w) use ($index): array {
            $step = 7 / $w;
            $shift = fmod(($index[$id] ?? 0) * 0.618034, 1.0) * $step;
            $ds = [];
            for ($i = 0; $i < $w; $i++) {
                $ds[] = min(6, (int) floor($i * $step + $shift));
            }

            return $ds;
        };

        $selected = [];
        foreach ($order as $id) {
            if (isset($on[$id])) {
                $selected[] = $id;
            }
        }

        $plan = [];
        $used = [];
        $pulses = array_values(array_filter($selected, static fn($id) => (self::entry($id)['k'] ?? null) === 'p'));

        foreach ($pulses as $id) {
            if (!empty($on[$id]['days'])) {
                $plan[$id] = array_values($on[$id]['days']);
                foreach ($plan[$id] as $d) {
                    $used[$d] = true;
                }
            }
        }

        $free = array_values(array_filter($pulses, static fn($id) => empty($on[$id]['days'])));
        usort($free, static fn($a, $b) => $on[$b]['w'] <=> $on[$a]['w']);

        foreach ($free as $id) {
            $chosen = [];
            $list = [];
            foreach ($spread($id, (int) $on[$id]['w']) as $d) {
                $pick = $d;
                if (isset($used[$pick]) || isset($chosen[$pick])) {
                    for ($o = 1; $o < 7; $o++) {
                        foreach ([$d + $o, $d - $o] as $c) {
                            if ($c >= 0 && $c < 7 && !isset($used[$c]) && !isset($chosen[$c])) {
                                $pick = $c;
                                break 2;
                            }
                        }
                    }
                }
                while (isset($chosen[$pick])) {
                    $pick = ($pick + 1) % 7;
                }
                $chosen[$pick] = true;
                $used[$pick] = true;
                $list[] = $pick;
            }
            $plan[$id] = $list;
        }

        foreach ($selected as $id) {
            if (!isset($plan[$id])) {
                $plan[$id] = !empty($on[$id]['days']) ? array_values($on[$id]['days']) : $spread($id, (int) $on[$id]['w']);
            }
        }

        return $plan;
    }

    /**
     * Portions of fruit, veg and pulses on each day, from weekPlan().
     *
     * @param array<string, int[]> $plan
     * @return float[] seven values, Monday first
     */
    public static function portionsByDay(array $plan): array
    {
        $fv = array_fill(0, 7, 0.0);
        $pulse = array_fill(0, 7, 0);

        foreach ($plan as $id => $days) {
            $e = self::entry((string) $id);
            if ($e === null || empty($e['k'])) {
                continue;
            }
            foreach ($days as $d) {
                if ($e['k'] === 'p') {
                    $pulse[$d] = 1;
                } else {
                    $fv[$d] += (float) $e['f'];
                }
            }
        }

        $out = [];
        for ($d = 0; $d < 7; $d++) {
            $out[] = $fv[$d] + $pulse[$d];
        }

        return $out;
    }

    /**
     * Keeps only what is valid for this report's model. Returns null for a payload that
     * is not a plate state at all.
     *
     * @param mixed                $raw
     * @param array<string, mixed> $model the report's stored plan model
     * @return array<string, mixed>|null
     */
    public static function clean($raw, array $model): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $known = [];
        foreach ($model['foods'] ?? [] as $f) {
            $known[(string) $f['id']] = true;
        }

        $ids = static function ($list, int $max) use ($known): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $id) {
                if (is_string($id) && isset($known[$id]) && self::entry($id) !== null && !in_array($id, $out, true)) {
                    $out[] = $id;
                }
                if (count($out) >= $max) {
                    break;
                }
            }

            return $out;
        };

        $list = $ids($raw['list'] ?? [], self::MAX_LIST);
        $on = array_values(array_intersect($ids($raw['on'] ?? [], self::MAX_LIST), $list));
        $weeks = [];
        $days = [];

        foreach ($list as $id) {
            $w = $raw['w'][$id] ?? null;
            if (is_numeric($w) && (int) $w >= 1 && (int) $w <= 7) {
                $weeks[$id] = (int) $w;
            }

            $d = $raw['days'][$id] ?? null;
            if (is_array($d)) {
                $set = [];
                foreach ($d as $day) {
                    if (is_numeric($day) && (int) $day >= 0 && (int) $day <= 6) {
                        $set[(int) $day] = true;
                    }
                }
                if ($set !== []) {
                    $days[$id] = array_keys($set);
                    sort($days[$id]);
                    $weeks[$id] = count($days[$id]);
                }
            }
        }

        $layout = ($raw['layout'] ?? '') === 'eat' ? 'eat' : 'opt';

        return ['v' => 1, 'list' => $list, 'on' => $on, 'w' => $weeks, 'days' => $days, 'layout' => $layout];
    }
}
