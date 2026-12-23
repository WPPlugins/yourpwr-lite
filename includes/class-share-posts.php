<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Advisor Hub's "Social posts" tab (plan item 61).
 *
 * An advisor chooses a post (their ten foods, the suggested weekly foods list, their plate, how the plan
 * builds, or one food in detail), a size (4:5 feed, square or 9:16 story), a colourway,
 * and types their own name, handle, link and opening line. The picture is drawn in the
 * browser from the advisor's OWN report, then downloaded as a PNG, with a caption ready
 * to copy. Nothing is sent anywhere or stored: the page only reads data this class puts
 * on it.
 *
 * Whose report: only the one made with the advisor's own login email. A client's report is
 * never offered, because a client's results do not belong on someone's social feed. With
 * no report of their own yet, the advisor gets a sample plan, clearly labelled as one.
 *
 * Wording rules: the headline and the opening line are checked in the page against the
 * same list of health and grade claims used across the plugin; a blocked word stops the
 * download and the copy. "General food guidance, not medical advice" is always added.
 */
final class YourPWR_Share_Posts
{
    private const SAMPLE_FILE = 'knowledgebase/share-sample.json';

    /**
     * The plan as it stands now (a visitor's swaps and ticks applied), in the plain shape
     * the page draws from. Null when the report has no ten-foods plan.
     *
     * @param array<string, mixed> $reportData
     * @return array<string, mixed>|null
     */
    public static function snapshot(array $reportData): ?array
    {
        $model = $reportData['pwr']['model'] ?? null;

        if (!is_array($model) || empty($model['plan'])) {
            return null;
        }

        $pm = new \YourPWR\Scoring\PlanModel($model);
        $state = is_array($reportData['planState'] ?? null) ? $reportData['planState'] : null;
        $plan = self::resolve($pm, $model, $state);
        $active = $plan['active'];
        $eaten = $plan['eaten'];
        $score = $plan['score'];
        $start = (int) ($reportData['pwr']['planScore'] ?? $score);

        $foods = [];
        $shop = [];

        foreach ($active as $id) {
            $f = $pm->food($id);
            $rest = array_values(array_filter($active, static fn ($x) => $x !== $id));
            $sv = is_array($f['sv'] ?? null) ? $f['sv'] : null;
            $row = [
                'n'     => (string) $f['n'],
                'g'     => (string) $f['g'],
                'serve' => $sv !== null ? (string) $sv[0] . ' (' . (int) $sv[1] . ' ' . (string) $sv[2] . ')' : '',
                'freq'  => $sv !== null ? self::frequency((int) $sv[3]) : '',
                'adds'  => max(0, $score - $pm->score($rest)),
                'star'  => !empty($f['st']),
                'lifts' => array_slice($pm->liftedBy($id, $rest, 2), 0, 2),
            ];
            $foods[] = $row;

            if ($sv !== null) {
                $shop[] = [
                    'n'    => $row['n'],
                    'amt'  => self::amount((float) $sv[1] * (int) $sv[3], (string) $sv[2]) . ' a week',
                    'have' => isset($eaten[$id]),
                ];
            }
        }

        // The climb: the score as each food is added in turn, one to ten.
        $climb = [];

        for ($k = 1; $k <= count($active); $k++) {
            $climb[] = $pm->score(array_slice($active, 0, $k));
        }

        $toBuy = array_values(array_filter($shop, static fn ($s) => !$s['have']));

        $out = [
            'score' => $score,
            'start' => $start,
            'foods' => $foods,
            'climb' => $climb,
            'shop'  => $toBuy !== [] ? $toBuy : $shop,
        ];

        // The plate (what the report's plate page shows), for the plate posts.
        $boostIds = array_map(static fn ($b) => (string) ($b['foodId'] ?? ''), (array) ($reportData['pwr']['boosts'] ?? []));
        $plate = \YourPWR\Reports\PlatePosts::build($model, $active, is_array($state['plate'] ?? null) ? $state['plate'] : null, $boostIds);

        if ($plate !== null) {
            $out['plate'] = $plate;
        }


        return $out;
    }

    /**
     * The advisor's own plan: the latest report made with their login email. Null when
     * there is none (or it has no plan).
     *
     * @return array<string, mixed>|null
     */
    public static function own_snapshot(): ?array
    {
        $user = wp_get_current_user();
        $email = $user instanceof WP_User ? trim((string) $user->user_email) : '';

        if ($email === '') {
            return null;
        }

        $guids = YourPWR_Report_Repository::guids_for_email($email, 200);

        // Newest first, so a later retake wins over an earlier one.
        foreach (array_reverse($guids) as $guid) {
            $found = YourPWR_Report_Repository::find_by_guid_readonly($guid);

            if ($found === null) {
                continue;
            }

            $reportData = $found['reportData'];
            $state = YourPWR_Report_Repository::get_plan_state($guid);

            if (is_array($state)) {
                $reportData['planState'] = $state;
            }

            $snap = self::snapshot($reportData);

            if ($snap !== null) {
                return $snap;
            }
        }

        return null;
    }

    /**
     * A plan from a real run of the engine, kept in a file, for an advisor with no report of
     * their own yet.
     *
     * @return array<string, mixed>
     */
    public static function sample(): array
    {
        $file = YOURPWR_PLUGIN_DIR . self::SAMPLE_FILE;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        $plan = is_array($data) && isset($data['foods']) ? $data : ['score' => 0, 'start' => 0, 'foods' => [], 'climb' => [], 'shop' => []];


        return $plan;
    }

    /**
     * The tab's content.
     *
     * @param array<string, mixed> $consultant
     */
    public static function view(array $consultant): string
    {
        $own = self::own_snapshot();
        $plan = $own ?? self::sample();
        $code = YourPWR_Portal_Controller::prospect_code($consultant);
        $links = [['id' => 'full', 'label' => 'Take the full quiz', 'url' => YourPWR_Portal_Controller::prospect_url($code)]];

        foreach (YourPWR_Mini_Quizzes_Admin::catalogue() as $quiz) {
            $links[] = ['id' => (string) $quiz['id'], 'label' => (string) $quiz['title'], 'url' => YourPWR_Mini_Quizzes_Admin::link_for((string) $quiz['id'], $code)];
        }

        $data = [
            'own'    => $own !== null,
            'name'   => trim((string) ($consultant['name'] ?? '')),
            'image'  => trim((string) ($consultant['image'] ?? '')),
            'links'  => $links,
            'plan'   => $plan,
        ];

        $notice = $own !== null
            ? '<p class="pwr-hub-sub">These posts use your own report, so the foods are the ones the quiz picked for you.</p>'
            : '<div class="pwr-pp-note"><strong>These posts use a sample plan.</strong> Take the quiz yourself with the same email address you log in with, and they will use your own ten foods. <a href="' . esc_url($links[0]['url']) . '" target="_blank" rel="noopener">Open my quiz link</a></div>';

        $proJs = '';


        $json = wp_json_encode($data);
        $html = '<div class="pwr-hub-card" id="pwr-posts"><div class="pwr-hub-card-head"><h3>Posts for your socials</h3><span class="pwr-hub-sub">Made in your browser: nothing is stored or sent</span></div>'
            . '<p class="pwr-hub-sub">Pick a post, type your own details and download the picture, with a caption ready to paste. The picture is drawn from your report.</p>'
            . $notice
            . self::form()
            . '</div>'
            . YourPWR_Assets::json(is_string($json) ? $json : '{}', 'pwr-posts-data')
            . YourPWR_Assets::css_file('share-posts')
            . ($proJs !== '' ? YourPWR_Assets::script($proJs, ['id' => 'pwr-posts-pro-js']) : '')
            . YourPWR_Assets::script(self::js(), ['id' => 'pwr-posts-js']);

        return $html;
    }

    /** The controls, canvas and caption. All fixed markup: nothing from a report goes in here. */
    private static function form(): string
    {
        return '<p class="pwr-pp-lab" id="pp-lab-post">Post</p>
<div class="pwr-pp-row" id="pp-posts" role="group" aria-labelledby="pp-lab-post"></div>
<div class="pwr-pp-grid">
  <div class="pwr-pp-panel">
    <h4>Your details</h4>
    <label for="pp-name">Display name</label><input type="text" id="pp-name" maxlength="28" autocomplete="off">
    <label for="pp-hand">Handle</label><input type="text" id="pp-hand" maxlength="28" placeholder="@yourhandle" autocomplete="off">
    <label for="pp-link-pick">Link to</label><select id="pp-link-pick"></select>
    <label for="pp-link">Link shown in the caption</label><input type="text" id="pp-link" maxlength="200" autocomplete="off">
    <div id="pp-food-wrap" hidden><label for="pp-food">Food to feature</label><select id="pp-food"></select></div>
    <div id="pp-ctl-wrap" hidden><label for="pp-ctl" id="pp-ctl-lab">Choose</label><select id="pp-ctl"></select></div>
    <label for="pp-head">Headline on the image</label><input type="text" id="pp-head" maxlength="70" autocomplete="off">
    <label for="pp-open">Opening line of the caption (your voice)</label><textarea id="pp-open" maxlength="260"></textarea>
    <label for="pp-tags">Hashtags</label><input type="text" id="pp-tags" autocomplete="off">
    <div class="pwr-pp-chk"><input type="checkbox" id="pp-comm"><label for="pp-comm">I earn a commission if someone signs up</label></div>
    <div class="pwr-pp-status is-ok" id="pp-status" role="status"></div>
  </div>
  <div class="pwr-pp-mid">
    <p class="pwr-pp-lab" id="pp-lab-size">Size</p>
    <div class="pwr-pp-row" id="pp-sizes" role="group" aria-labelledby="pp-lab-size"></div>
    <p class="pwr-pp-lab" id="pp-lab-cw">Colourway</p>
    <div class="pwr-pp-row" id="pp-cws" role="group" aria-labelledby="pp-lab-cw"></div>
    <div class="pwr-pp-stage"><canvas id="pp-canvas" width="1080" height="1350" role="img" aria-label="Preview of your post"></canvas></div>
    <p class="pwr-hub-sub" id="pp-sizehint"></p>
    <p>
      <button type="button" class="pwr-hub-btn" id="pp-download">Download picture</button>
      <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" id="pp-share" hidden>Share&hellip;</button>
    </p>
  </div>
  <div class="pwr-pp-panel">
    <h4>Your caption, ready to paste</h4>
    <div class="pwr-pp-capbox" id="pp-caption" aria-live="polite"></div>
    <p>
      <button type="button" class="pwr-hub-btn" id="pp-copy">Copy caption</button>
      <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" id="pp-copytags">Copy hashtags only</button>
    </p>
    <p class="pwr-hub-sub" id="pp-copied" role="status"></p>
    <p class="pwr-hub-sub">The food-guidance line is added every time and cannot be removed.</p>
  </div>
</div>';
    }

        private static function js(): string
    {
        $file = YOURPWR_PLUGIN_DIR . 'includes/share-posts.js';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    // ------------------------------------------------------------------
    // The plan, as the report's own maths read it
    // ------------------------------------------------------------------

    /**
     * The ten foods in use now: the report's plan with the visitor's swaps and ticks applied.
     *
     * @param array<string, mixed> $model
     * @param array<string, mixed>|null $state
     * @return array{active: list<string>, eaten: array<string, bool>, score: int}
     */
    private static function resolve(\YourPWR\Scoring\PlanModel $pm, array $model, ?array $state): array
    {
        $start = array_map('strval', $model['plan']);
        $slots = array_map(static fn ($id) => ['id' => $id, 'rej' => [], 'out' => 0], $start);
        $declined = [];
        $eaten = [];

        if (is_array($state)) {
            $ok = static fn ($id) => is_string($id) && $pm->hasFood($id);

            foreach ((array) ($state['eaten'] ?? []) as $id) {
                if ($ok($id)) {
                    $eaten[$id] = true;
                }
            }

            $saved = $state['slots'] ?? null;

            if (is_array($saved) && count($saved) === count($start)) {
                $good = true;

                foreach ($saved as $sl) {
                    if (!is_array($sl) || !$ok($sl['id'] ?? null)) {
                        $good = false;
                        break;
                    }
                }

                if ($good) {
                    $slots = [];

                    foreach ($saved as $sl) {
                        $slots[] = ['id' => $sl['id'], 'rej' => array_values(array_filter((array) ($sl['rej'] ?? []), $ok)), 'out' => !empty($sl['out']) ? 1 : 0];
                    }

                    $declined = array_values(array_filter((array) ($state['declined'] ?? []), $ok));
                }
            }
        }

        $active = [];
        $excluded = $declined;

        foreach ($slots as $sl) {
            foreach ($sl['rej'] as $r) {
                $excluded[] = $r;
            }

            if ($sl['out']) {
                $excluded[] = $sl['id'];
            } else {
                $active[] = $sl['id'];
            }
        }

        foreach (array_keys($eaten) as $id) {
            if (in_array($id, $excluded, true)) {
                unset($eaten[$id]);
            }
        }

        $ev = $pm->evaluate($active, $excluded);

        return ['active' => $active, 'eaten' => $eaten, 'score' => (int) $ev['planScore']];
    }

    private static function frequency(int $perWeek): string
    {
        return $perWeek >= 7 ? 'every day' : ($perWeek === 1 ? 'once a week' : ($perWeek === 2 ? 'twice a week' : $perWeek . ' times a week'));
    }

    private static function amount(float $g, string $unit): string
    {
        if ($g >= 1000) {
            $big = round($g / 100) / 10;

            return 'about ' . ($unit === 'ml' ? $big . ' litres' : $big . ' k' . $unit);
        }

        return 'about ' . (int) round($g) . ' ' . $unit;
    }
}
