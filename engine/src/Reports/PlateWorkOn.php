<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "What your foods work on" for the plate page: for each food, how strongly the
 * research links it to each of the ten body systems, so the page can show, as the person
 * changes their plate, which body systems it leans on and which it leaves out.
 *
 * It reads the same links the food popup shows (FoodPathwayResolver: bioactives and
 * vitamins and minerals, each rated 1 to 5 for how strong the link is) and keeps, for each
 * body system, a food's strongest link. Links rated below MIN are left out, so a food only
 * counts where the link is clear. Display only: it never changes which foods are suggested
 * or how the score is worked out.
 *
 * Payload (small enough to send for every food on the page):
 *   systems  the ten body system names, in a fixed order
 *   by       food id => ten digits, one per system, 0 where the food has no link of MIN or more
 *   top      food id => up to three of the food's strongest pathway names (only for the foods
 *            asked for in $detailIds, which are the plan's foods and the suggested boosts)
 */
final class PlateWorkOn
{
    /** Links rated below this out of 5 are not shown. */
    public const MIN = 4;

    private const TOP_PATHWAYS = 3;

    /**
     * @param string[] $foodIds    every food on the page
     * @param string[] $detailIds  foods that also get their top pathway names
     * @return array{systems: string[], by: array<string, string>, top: array<string, string[]>}|null
     *         null when the knowledgebase is not available
     */
    public static function build(array $foodIds, array $detailIds, ?string $knowledgePath): ?array
    {
        if ($knowledgePath === null || $knowledgePath === '') {
            return null;
        }

        $systems = self::systemNames($knowledgePath);
        if ($systems === []) {
            return null;
        }

        $index = array_flip($systems);
        $all = FoodPathwayResolver::buildAll($knowledgePath);
        $detail = array_flip($detailIds);
        $by = [];
        $top = [];

        foreach ($foodIds as $id) {
            $id = (string) $id;
            $digits = array_fill(0, count($systems), 0);
            $names = [];

            foreach ($all[$id]['pathways'] ?? [] as $p) {
                $strength = (int) round((float) ($p['strength'] ?? 0));
                if ($strength < self::MIN) {
                    continue;
                }
                foreach ($p['bodySystems'] ?? [] as $system) {
                    $i = $index[$system] ?? null;
                    if ($i !== null && $strength > $digits[$i]) {
                        $digits[$i] = min(9, $strength);
                    }
                }
                if (isset($detail[$id]) && count($names) < self::TOP_PATHWAYS) {
                    $names[] = (string) $p['name'];
                }
            }

            if (array_sum($digits) === 0) {
                continue;
            }

            $by[$id] = implode('', $digits);
            if ($names !== []) {
                $top[$id] = $names;
            }
        }

        return ['systems' => $systems, 'by' => $by, 'top' => $top];
    }

    /** @return string[] */
    private static function systemNames(string $knowledgePath): array
    {
        $path = rtrim($knowledgePath, '/') . '/taxonomy/body-systems.json';
        $json = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        $names = [];

        foreach (is_array($json) ? ($json['bodySystems'] ?? []) : [] as $bs) {
            if (isset($bs['name'])) {
                $names[] = (string) $bs['name'];
            }
        }

        return $names;
    }
}
