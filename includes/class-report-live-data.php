<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Refreshes the commercial facts of a stored report — price, shop link,
 * factsheet link, image — against the CURRENT taxonomy data every time the
 * report is viewed, while leaving the frozen analysis (clinical scores,
 * matched mechanisms, description, claims, category, format, servings,
 * allergens, etc.) exactly as it was the day the report was generated.
 *
 * This is Simon's answer to "some of the fields — prices etc, consultant
 * contact details — may change, can we have some of the fields generate
 * when the report is viewed?": consultant details were already resolved
 * fresh (see YourPWR_Report_Renderer), and this does the same for the
 * commercial side of each recommended product/pack, joined back to the
 * live catalogue by the stable productId/packId ProductResolver and
 * PackResolver already store. Only price, shop link, factsheet link and
 * image go live — Simon explicitly chose to keep description/claims text
 * frozen as originally written, since that's part of *why* something was
 * recommended, not a fact about today's shop.
 *
 * A product/pack whose id can no longer be found in the current
 * catalogue (or whose status is no longer "Active" — discontinued) is
 * never quietly left showing its last-known frozen price, which would be
 * actively misleading. It's flagged 'liveUnavailable' => true instead, and
 * every report section that renders a price/shop-link block checks that
 * flag and shows a "no longer available" note in its place — Simon's
 * explicit choice over falling back to the stale figures.
 */
class YourPWR_Report_Live_Data
{
    // Mirrors ProductResolver::SUBSCRIPTION_DISCOUNT / PackResolver's own
    // copy of the same figure — a fixed site-wide policy, not per-product
    // data, so it's applied here identically rather than trusting a value
    // stored on the (now stale) frozen product/pack.
    private const SUBSCRIPTION_DISCOUNT = 0.10;

    public static function refresh(array $reportData, ?array $consultant): array
    {
        // The generic edition has no products, packs, prices or shop links
        // to re-resolve (and its build doesn't ship the shop classes or the
        // catalogue files this method reads). Older stored reports that
        // still carry product data are stripped at view time by
        // YourPWR_Settings::apply_product_visibility().
        if (!YourPWR_Edition::has_products()) {
            return $reportData;
        }

        $taxonomyPath = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy';

        $productLookup = self::loadLookup($taxonomyPath . '/products.json', 'products');
        $packLookup = self::loadLookup($taxonomyPath . '/packs.json', 'packs');

        // Everything price-related is live, including which currency it's
        // shown in — a consultant's shop region can only change by editing
        // their consultant record, at which point every one of their
        // reports should immediately start showing prices in the right
        // currency, not just newly-generated ones. Read by every section
        // that renders a price (DashboardSection, ProductSection, the PDF)
        // rather than assumed to be £ everywhere.
        $shopRegion = $consultant['shopRegion'] ?? YourPWR_Shop_Regions::DEFAULT_REGION;
        $reportData['currencySymbol'] = YourPWR_Shop_Regions::currency_symbol($shopRegion);
        if (isset($reportData['dashboard']) && is_array($reportData['dashboard'])) {
            $reportData['dashboard']['currencySymbol'] = $reportData['currencySymbol'];
        }

        if (!empty($reportData['products']) && is_array($reportData['products'])) {
            foreach ($reportData['products'] as &$product) {
                $product = self::refreshProduct($product, $productLookup, $consultant);
            }
            unset($product);
        }

        // 'topProduct' (top level) and 'dashboard'.'topProduct' are each
        // their own copy of the same product ReportDataBuilder placed at
        // $reportData['products'][0] — refreshed independently so all
        // three stay consistent with each other and with the live
        // catalogue, whichever one a given section actually reads from.
        if (!empty($reportData['topProduct'])) {
            $reportData['topProduct'] = self::refreshProduct($reportData['topProduct'], $productLookup, $consultant);
        }

        if (!empty($reportData['dashboard']['topProduct'])) {
            $reportData['dashboard']['topProduct'] = self::refreshProduct($reportData['dashboard']['topProduct'], $productLookup, $consultant);
        }

        if (!empty($reportData['recommendedPack'])) {
            $reportData['recommendedPack'] = self::refreshPack($reportData['recommendedPack'], $packLookup, $productLookup, $consultant);
        }

        if (!empty($reportData['dashboard']['recommendedPack'])) {
            $reportData['dashboard']['recommendedPack'] = self::refreshPack($reportData['dashboard']['recommendedPack'], $packLookup, $productLookup, $consultant);
        }

        return $reportData;
    }

    /**
     * @return array<string, array<string, mixed>> keyed by id, Active only
     */
    private static function loadLookup(string $file, string $key): array
    {
        if (!file_exists($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);
        $lookup = [];

        foreach ($data[$key] ?? [] as $item) {
            if (($item['status'] ?? 'Active') === 'Active') {
                $lookup[$item['id']] = $item;
            }
        }

        return $lookup;
    }

    /**
     * @param array<string, mixed> $product
     * @param array<string, array<string, mixed>> $productLookup
     */
    private static function refreshProduct(array $product, array $productLookup, ?array $consultant): array
    {
        $productId = $product['productId'] ?? null;
        $current = $productId !== null ? ($productLookup[$productId] ?? null) : null;

        if ($current === null) {
            $product['liveUnavailable'] = true;
            return $product;
        }

        // Regional availability, checked again here as a safety net —
        // ProductResolver already excludes a region-unavailable product
        // from ever being chosen at generation time, but this also covers
        // a report generated before this feature existed, or a consultant
        // whose shop region changed after their prospect's report was
        // already generated. Same "no matching regions entry = not sold
        // there" rule, just applied a second time at view time.
        $shopRegion = $consultant['shopRegion'] ?? YourPWR_Shop_Regions::DEFAULT_REGION;

        if ($shopRegion !== YourPWR_Shop_Regions::DEFAULT_REGION && empty($current['regions'][$shopRegion]['available'])) {
            $product['liveUnavailable'] = true;
            return $product;
        }

        unset($product['liveUnavailable']);

        $product['image'] = $current['image'] ?? null;

        $shopUrl = YourPWR_Shop_Links::rewrite_for_consultant($current['shopUrl'] ?? '', $consultant);
        $product['shopUrl'] = $shopUrl !== '' ? $shopUrl : null;

        $product['factsheetUrl'] = YourPWR_Shop_Links::rewrite_factsheet_url($current['factsheetUrl'] ?? '') ?: null;

        // The regional price (see YourPWR_Settings... no — see YourPWR_Shop_Regions
        // and products.json's own 'regions' map) when this consultant
        // isn't GB, otherwise the plain base cost — exactly the same
        // figure ProductResolver would have used at generation time, just
        // re-read fresh here on every view.
        $cost = ($shopRegion !== YourPWR_Shop_Regions::DEFAULT_REGION && isset($current['regions'][$shopRegion]['cost']))
            ? $current['regions'][$shopRegion]['cost']
            : ($current['cost'] ?? null);

        // Servings/day figures are frozen-analysis-adjacent (they drive
        // "Lasts ~X days", already shown from the frozen product) but the
        // per-day price needs the CURRENT ones so it never disagrees with
        // the current cost — falls back to the frozen figures only if the
        // live product is missing them entirely.
        $servingsPerContainer = $current['servingsPerContainer'] ?? ($product['servingsPerContainer'] ?? null);
        $servingsPerDay = $current['servingsPerDay'] ?? ($product['servingsPerDay'] ?? null);

        $product['cost'] = $cost;
        $product['priceOneOff'] = $cost;
        $product['priceSubscription'] = isset($cost)
            ? round($cost * (1 - self::SUBSCRIPTION_DISCOUNT), 2)
            : null;
        $product['pricePerDay'] = (isset($cost) && !empty($servingsPerContainer) && !empty($servingsPerDay))
            ? round($cost / (int) floor($servingsPerContainer / $servingsPerDay), 2)
            : null;

        // Multi-buy pricing (Simon's "some products are significantly
        // cheaper when you buy 2 or more" request, 21 Sep 2026) — same
        // region-then-base fallback as the single-unit cost above, read
        // fresh here rather than at generation time so a pricelist update
        // is reflected on every existing report exactly like priceOneOff
        // already is.
        $product['quantityPricing'] = self::buildQuantityPricing(
            ($shopRegion !== YourPWR_Shop_Regions::DEFAULT_REGION && isset($current['regions'][$shopRegion]['quantityPricing']))
                ? $current['regions'][$shopRegion]['quantityPricing']
                : ($current['quantityPricing'] ?? null)
        );

        return $product;
    }

    /**
     * Turns products.json's raw quantityPricing tiers (quantity + the
     * REGULAR one-off price for that many, straight off Synergy's
     * pricelist — see products-schema.json) into the figures the report
     * actually displays: per-unit price and the % saved per unit versus
     * buying one at a time, at both one-off and subscribe & save pricing.
     *
     * Returns null (not an empty array) whenever there's nothing worth a
     * "buy more, save more" block — no tiers at all, or only a single
     * quantity:1 entry — so every calling section can use one plain
     * `if (!empty($product['quantityPricing']))` check rather than also
     * having to guard against a pointless one-row table.
     *
     * @param array<int, array{quantity: int, cost: float}>|null $tiers
     * @return array<int, array<string, mixed>>|null
     */
    private static function buildQuantityPricing(?array $tiers): ?array
    {
        if (empty($tiers) || count($tiers) < 2) {
            return null;
        }

        $singleUnitCost = null;

        foreach ($tiers as $tier) {
            if ((int) ($tier['quantity'] ?? 0) === 1) {
                $singleUnitCost = (float) $tier['cost'];
                break;
            }
        }

        $built = [];

        foreach ($tiers as $tier) {
            $quantity = (int) ($tier['quantity'] ?? 0);

            if ($quantity < 1 || !isset($tier['cost'])) {
                continue;
            }

            $totalCost = (float) $tier['cost'];
            $perUnit = round($totalCost / $quantity, 2);

            // Saving is per-unit versus the quantity:1 price, not versus
            // some derived "expected" tier price — this is what actually
            // shows up as "X% cheaper per bottle" in the UI.
            $savingPercent = ($singleUnitCost !== null && $singleUnitCost > 0.0 && $quantity > 1)
                ? (int) round((1 - ($perUnit / $singleUnitCost)) * 100)
                : 0;

            $built[] = [
                'quantity'          => $quantity,
                'priceOneOff'       => round($totalCost, 2),
                'priceSubscription' => round($totalCost * (1 - self::SUBSCRIPTION_DISCOUNT), 2),
                'pricePerUnit'      => $perUnit,
                'savingPercent'     => max(0, $savingPercent),
            ];
        }

        if (count($built) < 2) {
            return null;
        }

        usort($built, static fn(array $a, array $b): int => $a['quantity'] <=> $b['quantity']);

        return $built;
    }

    /**
     * @param array<string, mixed> $pack
     * @param array<string, array<string, mixed>> $packLookup
     * @param array<string, array<string, mixed>> $productLookup
     */
    private static function refreshPack(array $pack, array $packLookup, array $productLookup, ?array $consultant): array
    {
        $packId = $pack['packId'] ?? null;
        $current = $packId !== null ? ($packLookup[$packId] ?? null) : null;

        if ($current === null) {
            $pack['liveUnavailable'] = true;
            return $pack;
        }

        // Same regional-availability safety net as refreshProduct() — see
        // its own comment for why this check exists here too, not only in
        // PackResolver at generation time.
        $shopRegion = $consultant['shopRegion'] ?? YourPWR_Shop_Regions::DEFAULT_REGION;

        if ($shopRegion !== YourPWR_Shop_Regions::DEFAULT_REGION && empty($current['regions'][$shopRegion]['available'])) {
            $pack['liveUnavailable'] = true;
            return $pack;
        }

        unset($pack['liveUnavailable']);

        $pack['image'] = $current['image'] ?? null;

        $shopUrl = YourPWR_Shop_Links::rewrite_for_consultant($current['shopUrl'] ?? '', $consultant);
        $pack['shopUrl'] = $shopUrl !== '' ? $shopUrl : null;

        $cost = ($shopRegion !== YourPWR_Shop_Regions::DEFAULT_REGION && isset($current['regions'][$shopRegion]['cost']))
            ? $current['regions'][$shopRegion]['cost']
            : ($current['cost'] ?? null);
        $pack['priceOneOff'] = $cost;
        $pack['priceSubscription'] = isset($cost)
            ? round($cost * (1 - self::SUBSCRIPTION_DISCOUNT), 2)
            : null;

        // The "bundled saving" figure is re-derived from the pack's
        // ORIGINAL constituent product list (frozen — which products make
        // up the bundle isn't something that should silently change under
        // an existing report) but CURRENT per-product cost, so it never
        // disagrees with the live prices shown alongside it.
        $individualTotal = 0.0;
        $hasFullPricing = true;

        foreach ($pack['products'] ?? [] as $item) {
            $currentProduct = $productLookup[$item['productId'] ?? ''] ?? null;

            $productCost = ($shopRegion !== YourPWR_Shop_Regions::DEFAULT_REGION && isset($currentProduct['regions'][$shopRegion]['cost']))
                ? $currentProduct['regions'][$shopRegion]['cost']
                : ($currentProduct['cost'] ?? null);

            if ($currentProduct !== null && isset($productCost)) {
                $individualTotal += $productCost * ($item['quantity'] ?? 1);
            } else {
                $hasFullPricing = false;
            }
        }

        $pack['individualTotal'] = $hasFullPricing ? round($individualTotal, 2) : null;
        $pack['saving'] = ($hasFullPricing && isset($cost) && $individualTotal > $cost)
            ? round($individualTotal - $cost, 2)
            : null;

        return $pack;
    }
}
