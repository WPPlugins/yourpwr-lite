<?php

declare(strict_types=1);

namespace YourPWR\Reports;

use YourPWR\Scoring\PlateMap;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The facts the Advisor Hub's plate posts (Social posts tab) are drawn from: the plate as the
 * advisor's own report has it, as a small plain array. The pictures are drawn in the browser by
 * includes/share-posts.js, so this only works out what to draw: servings by area, the 5-a-day
 * count, which foods count towards it, and the week.
 *
 * It follows the same rules as the plate page and the Food Plan PDF: what the person put on the
 * plate (their saved plate) when there is one, otherwise the plan's foods at their usual servings
 * a week; days from PlateMap::weekPlan(); 5 a day from PlateMap::portionsByDay().
 */
final class PlatePosts
{
    private const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /** The names of the foods shown on each area of the plate, per area, at most. */
    private const NAMES_PER_AREA = 6;

    /**
     * @param array<string, mixed>      $model    the report's stored plan model
     * @param list<string>              $active   the ten foods in use now (swaps applied)
     * @param array<string, mixed>|null $saved    the saved plate (planState['plate']), if any
     * @param list<string>              $boostIds the report's suggested boosts, first first
     * @return array<string, mixed>|null null when there is nothing on the plate to draw
     */
    public static function build(array $model, array $active, ?array $saved, array $boostIds = []): ?array
    {
        if (PlateMap::load() === []) {
            return null;
        }

        $order = [];
        $foods = [];
        foreach ($model['foods'] ?? [] as $f) {
            $id = (string) $f['id'];
            if (PlateMap::entry($id) !== null) {
                $order[] = $id;
                $foods[$id] = $f;
            }
        }

        $weekly = static fn(array $f): int => is_array($f['sv'] ?? null) ? max(1, min(7, (int) $f['sv'][3])) : 3;
        $on = [];
        $own = false;

        if (is_array($saved) && !empty($saved['list'])) {
            foreach ((array) ($saved['on'] ?? []) as $id) {
                if (!is_string($id) || !isset($foods[$id])) {
                    continue;
                }
                $days = $saved['days'][$id] ?? null;
                $days = (is_array($days) && $days) ? array_values(array_map('intval', $days)) : null;
                $w = isset($saved['w'][$id]) ? max(1, min(7, (int) $saved['w'][$id])) : $weekly($foods[$id]);
                $on[$id] = ['w' => $days !== null ? count($days) : $w, 'days' => $days];
            }
            $own = $on !== [];
        }

        if ($on === []) {
            foreach ($active as $id) {
                if (isset($foods[$id])) {
                    $on[$id] = ['w' => $weekly($foods[$id]), 'days' => null];
                }
            }
        }

        if ($on === []) {
            return null;
        }

        $plan = PlateMap::weekPlan($order, $on);
        $byDay = PlateMap::portionsByDay($plan);

        $servings = ['veg' => 0, 'fruit' => 0, 'starch' => 0, 'protein' => 0, 'dairy' => 0];
        $by = [];
        $counts = [];
        $week = array_fill(0, 7, []);

        foreach ($order as $id) {
            if (!isset($on[$id])) {
                continue;
            }
            $e = PlateMap::entry($id);
            $name = (string) $foods[$id]['n'];
            $area = (string) $e['a'];

            if (isset($servings[$area])) {
                $servings[$area] += $on[$id]['w'];
            }
            if (isset($servings[$area]) && count($by[$area] ?? []) < self::NAMES_PER_AREA) {
                $by[$area][] = $name;
            }
            if (!empty($e['k'])) {
                $counts[] = [$name, (float) $e['f'], (string) $e['k']];
            }
            foreach ($plan[$id] ?? [] as $d) {
                $week[(int) $d][] = $name;
            }
        }

        $ideas = [];
        foreach ($order as $id) {
            $e = PlateMap::entry($id);
            if (!isset($on[$id]) && !empty($e['k']) && !empty($e['e'])) {
                $ideas[] = $id;
            }
        }
        usort($ideas, static function ($a, $b) use ($boostIds, $foods) {
            return (int) in_array($b, $boostIds, true) <=> (int) in_array($a, $boostIds, true) ?: strcmp((string) $foods[$a]['n'], (string) $foods[$b]['n']);
        });

        return [
            'foods'    => count($on),
            'own'      => $own,
            'perDay'   => round(array_sum($byDay) / 7, 1),
            'days'     => array_map(static fn(float $v): float => round($v, 1), $byDay),
            'dayNames' => self::DAYS,
            'servings' => $servings,
            'by'       => $by,
            'counts'   => $counts,
            'week'     => $week,
            'ideas'    => array_map(static fn(string $id): string => (string) $foods[$id]['n'], array_slice($ideas, 0, 3)),
        ];
    }
}
