<?php

declare(strict_types=1);

use YourPWR\Scoring\PlanModel;
use YourPWR\Scoring\PlateMap;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Saves what a visitor has ticked and swapped on their report's ten-food plan.
 *
 *   POST /yourpwr/v1/plan-state   { guid, state: { eaten, slots, declined } }
 *
 * Public, like the other report endpoints (the visitor is not logged in), and
 * protected the same way: the 32-character report guid is the capability, the
 * report's own stored plan model decides which food ids are valid, sizes are
 * capped, and the route is rate-limited. The state is kept in its own column
 * (see YourPWR_Report_Repository::set_plan_state()), never in the frozen report.
 *
 * The plate (see PlateSection) is saved the same way, under 'plate' in the same
 * state: {guid, state: {plate: {list, on, w, days, layout}}}. Each script sends only
 * its own part and the other part is kept.
 *
 * Swaps and the plate's Eatwell Guide layout are on for every plan, Lite included,
 * so the saved plan and plate are kept as the browser sends them (after the checks
 * below). $swapsAllowed in clean() stays, so a caller can still turn swaps off.
 */
class YourPWR_Plan_State_Endpoint
{
    private const MAX_EATEN = 40;
    private const MAX_DECLINED = 30;
    private const MAX_REJECTED_PER_SLOT = 8;

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function register_routes(): void
    {
        register_rest_route('yourpwr/v1', '/plan-state', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle'],
            'permission_callback' => '__return_true',
            'args'                => [
                'guid'  => ['required' => true, 'type' => 'string'],
                'state' => ['required' => true],
            ],
        ]);
    }

    public static function handle(WP_REST_Request $request)
    {
        $guid = (string) $request->get_param('guid');

        if (!preg_match('/^[a-f0-9]{32}$/', $guid)) {
            return new WP_REST_Response(['saved' => false], 400);
        }

        if (!self::allow('plan_' . $guid, 90, HOUR_IN_SECONDS) || !self::allow_ip('plan_state', 600, HOUR_IN_SECONDS)) {
            return new WP_REST_Response(['saved' => false, 'reason' => 'slow_down'], 429);
        }

        $found = YourPWR_Report_Repository::find_by_guid_readonly($guid);
        $model = $found['reportData']['pwr']['model'] ?? null;

        if (!is_array($model)) {
            return new WP_REST_Response(['saved' => false], 404);
        }

        $raw = $request->get_param('state');
        $sendsPlan = is_array($raw) && (array_key_exists('eaten', $raw) || array_key_exists('slots', $raw) || array_key_exists('declined', $raw));
        $sendsPlate = is_array($raw) && array_key_exists('plate', $raw);

        if (!$sendsPlan && !$sendsPlate) {
            return new WP_REST_Response(['saved' => false], 400);
        }

        // The ten-food plan and the plate are saved by different scripts, each sending
        // only its own part, so each part is kept when the other is saved.
        $clean = YourPWR_Report_Repository::get_plan_state($guid) ?? [];

        if ($sendsPlan || !isset($clean['slots'])) {
            $plan = self::clean($sendsPlan ? $raw : [], new PlanModel($model), $model, true);

            if ($plan === null) {
                return new WP_REST_Response(['saved' => false], 400);
            }

            $clean = array_merge($clean, $plan);
        }

        if ($sendsPlate) {
            $plate = PlateMap::clean($raw['plate'], $model);

            if ($plate === null) {
                return new WP_REST_Response(['saved' => false], 400);
            }

            $clean['plate'] = $plate;
        }

        YourPWR_Report_Repository::set_plan_state($guid, $clean);

        return new WP_REST_Response(['saved' => true], 200);
    }

    /**
     * Keeps only what is valid for this report's model. Returns null for a
     * payload that is not a plan state at all.
     *
     * @param mixed                $raw
     * @param array<string, mixed> $model
     * @return array<string, mixed>|null
     */
    public static function clean($raw, PlanModel $plan, array $model, bool $swapsAllowed): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $ids = static function ($list, int $max) use ($plan): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $id) {
                if (is_string($id) && $plan->hasFood($id) && !in_array($id, $out, true)) {
                    $out[] = $id;
                }
                if (count($out) >= $max) {
                    break;
                }
            }

            return $out;
        };

        $original = array_map('strval', $model['plan'] ?? []);
        $slots = [];

        if ($swapsAllowed && isset($raw['slots']) && is_array($raw['slots']) && count($raw['slots']) === count($original)) {
            $used = [];
            foreach ($raw['slots'] as $slot) {
                $id = is_array($slot) ? ($slot['id'] ?? null) : null;

                if (!is_string($id) || !$plan->hasFood($id) || isset($used[$id])) {
                    $slots = [];
                    break;
                }

                $used[$id] = true;
                $slots[] = [
                    'id'  => $id,
                    'rej' => $ids($slot['rej'] ?? [], self::MAX_REJECTED_PER_SLOT),
                    'out' => !empty($slot['out']) ? 1 : 0,
                ];
            }
        }

        if ($slots === []) {
            foreach ($original as $id) {
                $slots[] = ['id' => $id, 'rej' => [], 'out' => 0];
            }
        }

        return [
            'v'        => 1,
            'eaten'    => $ids($raw['eaten'] ?? [], self::MAX_EATEN),
            'slots'    => $slots,
            'declined' => $swapsAllowed ? $ids($raw['declined'] ?? [], self::MAX_DECLINED) : [],
        ];
    }

    private static function allow(string $key, int $max, int $window): bool
    {
        $key = 'yourpwr_rl_' . md5($key);
        $count = (int) get_transient($key);

        if ($count >= $max) {
            return false;
        }

        set_transient($key, $count + 1, $window);

        return true;
    }

    private static function allow_ip(string $bucket, int $max, int $window): bool
    {
        $ip = (string) (sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')));

        return self::allow($bucket . '_' . md5($ip . wp_salt()), $max, $window);
    }
}
