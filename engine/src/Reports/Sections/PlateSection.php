<?php

declare(strict_types=1);

namespace YourPWR\Reports\Sections;

use YourPWR\Reports\AdvisorTitle;
use YourPWR\Reports\Components\AdvisorContact;
use YourPWR\Reports\FoodAvatars;
use YourPWR\Reports\PlateWorkOn;
use YourPWR\Scoring\PlanModel;
use YourPWR\Scoring\PlateMap;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Your Plate" (Nov 2026): the person's foods drawn as a plate, with a running
 * 5-a-day count, ideas for reaching it, their week, and an image of the plate to
 * download or print. It sits straight after "Your ten foods" and replaces the
 * Action Plan's "This week" list as the place the week is planned.
 *
 * The page carries each food the report's plan model knows about, with where it
 * sits on the plate and how it counts towards 5 a day (PlateMap), and
 * assets/js/pwr-plate.js draws and redraws everything in the browser. What the
 * person has put on the plate is saved with the report by the plan-state
 * endpoint, next to the ticks on the ten-food plan.
 *
 * Plans: every plan gets the plate, the 5-a-day count with ideas, the week and the
 * image, and the Eatwell Guide layout with a comparison with it. The layout and the
 * comparison follow $reportData['planSave']['swaps'], the same flag the swaps use,
 * which the report renderer sets on for every plan.
 *
 * The advisor's "book time" step and note are drawn on the page itself, so they
 * are on a printed copy. Escaping is htmlspecialchars, not esc_*, because this
 * class also runs in the standalone engine build with no WordPress functions.
 */
class PlateSection
{
    private const SERVICE_NOTE = 'A guide to food choice, not a diagnosis or medical advice. Portions follow the NHS 5 A DAY rules; the layout reference is the Eatwell Guide (GOV.UK).';

    public function render(array $reportData): string
    {
        $pwr = $reportData['pwr'] ?? null;
        $model = is_array($pwr) ? ($pwr['model'] ?? null) : null;

        if (!is_array($model) || empty($model['plan']) || PlateMap::load() === []) {
            return '';
        }

        $data = $this->data($reportData, $pwr, $model);

        if ($data['foods'] === []) {
            return '';
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        $base = __DIR__ . '/../../../assets/';
        $js = is_readable($base . 'js/pwr-plate.js') ? \YourPWR_Assets::script((string) file_get_contents($base . 'js/pwr-plate.js')) : '';

        return '
        <section class="report-section pwr-plate" id="pwr-plate" aria-labelledby="pwr-plate-h">
            ' . \YourPWR_Assets::stylesheet('yourpwr-plate', (defined('YOURPWR_ASSETS_BASE_URL') ? YOURPWR_ASSETS_BASE_URL : '') . '/css/pwr-plate.css') . '

            <div class="pl-eyebrow">Your week on a plate</div>
            <h2 id="pwr-plate-h">Your plate</h2>
            <p class="section-intro">Tick the foods you will eat and choose how many days a week. The plate redraws as you go, and the 5-a-day count shows how close you are.</p>

            <div class="pl-layout" id="plRoot">
                <noscript><div class="pl-card">' . $this->plainList($data) . '</div></noscript>
            </div>

            ' . $this->advisorBlock($reportData) . '

            <section class="pl-band" aria-label="Guidance behind this page">
                <div class="pl-cols">
                    <div><h3>Portion sizes</h3><p>One portion of fruit or veg is 80&nbsp;g. Beans and pulses count once a day however much you eat, dried fruit counts at 30&nbsp;g, juice and smoothies count once at 150&nbsp;ml, and potatoes do not count.</p></div>
                    <div><h3>The plate</h3><p>Slices show how many servings each group gets in your plan, so it adds to your usual meals. Foods marked 5 count towards 5 a day. Herbs, spices, oils and drinks sit beside the plate.</p></div>
                    <div><h3>The Eatwell Guide</h3><p>The guide pictures a day&rsquo;s food as 40% fruit and veg, 38% starchy foods, 12% protein, 8% dairy and alternatives and 1% oils and spreads. It is a reference, not a target your plan has to match.</p></div>
                </div>
                <div class="pl-src">Sources:
                    <a href="https://www.nhs.uk/live-well/eat-well/5-a-day/portion-sizes/" target="_blank" rel="noopener">NHS, 5 A DAY portion sizes</a> &middot;
                    <a href="https://www.nhs.uk/live-well/eat-well/the-eatwell-guide/" target="_blank" rel="noopener">NHS, The Eatwell Guide</a> &middot;
                    <a href="https://www.gov.uk/government/publications/the-eatwell-guide/the-eatwell-guide-how-to-use-in-promotional-material" target="_blank" rel="noopener">GOV.UK, Eatwell Guide segment proportions</a>
                </div>
            </section>

            <p class="pwr-small-print">' . self::SERVICE_NOTE . '</p>
            ' . \YourPWR_Assets::json($json, 'pwr-plate-data') . '
            ' . $js . '
        </section>';
    }

    /**
     * @param array<string, mixed> $pwr
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    private function data(array $reportData, array $pwr, array $model): array
    {
        $planIds = array_map('strval', $model['plan'] ?? []);
        $pm = new PlanModel($model);
        $base = $pm->score($planIds);

        $gain = [];
        foreach ($planIds as $id) {
            $gain[$id] = $base - $pm->score(array_values(array_diff($planIds, [$id])));
        }
        $boostIds = [];
        foreach ($pwr['boosts'] ?? [] as $b) {
            $id = (string) ($b['foodId'] ?? '');
            if ($id !== '') {
                $boostIds[] = $id;
                $gain[$id] = (int) ($b['gain'] ?? 0);
            }
        }

        $state = is_array($reportData['planState'] ?? null) ? $reportData['planState'] : [];
        $eaten = array_flip(array_map('strval', $state['eaten'] ?? []));

        $foods = [];
        $shapes = [];
        foreach ($model['foods'] ?? [] as $f) {
            $id = (string) $f['id'];
            $e = PlateMap::entry($id);
            if ($e === null) {
                continue;
            }

            $sv = is_array($f['sv'] ?? null) ? $f['sv'] : null;
            $dried = !empty($e['d']);
            $label = $sv !== null ? trim((string) $sv[0]) . ' (' . $sv[1] . ' ' . $sv[2] . ')' : '1 serving';
            if ($dried) {
                $label = '30 g, dried';
            }
            $shape = FoodAvatars::shapeKeyFor($id);
            $shapes[$shape] = true;

            $row = [
                'id' => $id,
                'n'  => (string) $f['n'],
                'a'  => (string) $e['a'],
                's'  => $shape,
                'u'  => $label,
                'w'  => $sv !== null ? max(1, min(7, (int) $sv[3])) : 3,
                'e'  => (int) ($e['e'] ?? 0),
            ];
            if ($dried) {
                $row['am'] = [30, 'g'];
            }
            if (!empty($e['k'])) {
                $row['k'] = (string) $e['k'];
                $row['q'] = (float) $e['f'];
            }
            if (isset($gain[$id]) && $gain[$id] > 0) {
                $row['p'] = $gain[$id];
            }
            if (isset($eaten[$id])) {
                $row['have'] = 1;
            }
            $foods[] = $row;
        }

        $first = (string) ($reportData['client']['firstName'] ?? '');
        $pro = !empty($reportData['planSave']['swaps']);

        // Pro: which body systems each food is linked to, for "What your foods work on"
        $work = null;
        if ($pro) {
            $knowledgePath = defined('YOURPWR_PLUGIN_DIR') ? YOURPWR_PLUGIN_DIR . 'knowledgebase' : null;
            $work = PlateWorkOn::build(
                array_column($foods, 'id'),
                array_values(array_unique(array_merge($planIds, $boostIds))),
                $knowledgePath
            );
        }

        return [
            'foods'   => $foods,
            'plan'    => array_values(array_filter($planIds, static fn($id) => PlateMap::entry($id) !== null)),
            'boosts'  => array_values(array_filter($boostIds, static fn($id) => PlateMap::entry($id) !== null)),
            'shapes'  => FoodAvatars::shapeMarkup(array_keys($shapes)),
            'saved'   => is_array($state['plate'] ?? null) ? $state['plate'] : null,
            'save'    => $reportData['planSave'] ?? ['enabled' => false, 'swaps' => false],
            'pro'     => $pro,
            'work'    => $work,
            'person'  => $first === 'there' ? '' : $first,
            'note'    => self::SERVICE_NOTE,
            'poweredBy' => !empty($reportData['poweredBy']),
            'advisor' => $this->advisorLine($reportData),
        ];
    }

    /**
     * "Your Wellness Advisor: Name, phone, email" for the foot of the downloadable image,
     * so the way to reach the advisor is on a printed copy. Empty when the report has none.
     */
    private function advisorLine(array $reportData): string
    {
        $c = $reportData['consultant'] ?? null;
        if (!is_array($c) || trim((string) ($c['name'] ?? '')) === '') {
            return '';
        }

        $parts = [trim((string) $c['name'])];
        $phone = trim((string) ($c['phone'] ?? ''));
        if ($phone !== '' && AdvisorContact::allows($c, 'phone')) {
            $parts[] = $phone;
        }
        $email = trim((string) ($c['email'] ?? ''));
        if ($email !== '' && AdvisorContact::allows($c, 'email')) {
            $parts[] = $email;
        }

        return AdvisorTitle::get() . ': ' . implode('  ·  ', $parts);
    }

    /** What a visitor without JavaScript sees: the plan's foods by group. */
    private function plainList(array $data): string
    {
        $names = ['veg' => 'Vegetables', 'fruit' => 'Fruit', 'starch' => 'Starchy foods', 'protein' => 'Protein', 'dairy' => 'Dairy and alternatives', 'cook' => 'Cook with', 'drink' => 'Drink with'];
        $by = [];
        foreach ($data['foods'] as $f) {
            if (in_array($f['id'], $data['plan'], true)) {
                $by[$f['a']][] = htmlspecialchars($f['n']);
            }
        }

        $html = '<p>The plate needs JavaScript. Your plan&rsquo;s foods are:</p><ul>';
        foreach ($names as $k => $label) {
            if (!empty($by[$k])) {
                $html .= '<li><b>' . $label . ':</b> ' . implode(', ', $by[$k]) . '</li>';
            }
        }

        return $html . '</ul>';
    }

    /**
     * The advisor's step and note, as part of the page so they print with the plate.
     */
    private function advisorBlock(array $reportData): string
    {
        $step = AdvisorContact::planStep($reportData);
        $note = trim((string) ($reportData['advisorPlanNote'] ?? ''));

        if ($step === null && $note === '') {
            return '';
        }

        $name = trim((string) ($reportData['consultant']['name'] ?? ''));
        $html = '<div class="pl-adv" id="plAdvisor">';

        if ($step !== null) {
            $image = (string) ($step['image'] ?? '');
            $actions = '';
            foreach ($step['actions'] ?? [] as $a) {
                $actions .= '<a class="pl-btn' . (!empty($a['primary']) ? ' pl-btn--primary' : '') . '" href="' . htmlspecialchars((string) $a['href'], ENT_QUOTES) . '"'
                    . (!empty($a['external']) ? ' target="_blank" rel="noopener"' : '') . '>' . htmlspecialchars((string) $a['label']) . '</a>';
            }
            $html .= '
                <div class="pl-adv-head">'
                . ($image !== '' ? '<img class="pl-adv-photo" src="' . htmlspecialchars($image, ENT_QUOTES) . '" alt="" onerror="this.onerror=null;this.remove()">' : '')
                . '<div><h3>' . htmlspecialchars((string) $step['title']) . '</h3><p>' . htmlspecialchars((string) $step['why']) . '</p></div></div>
                <div class="pl-adv-actions">' . $actions . '</div>';
        }

        if ($note !== '') {
            $html .= '<div class="pl-adv-note"><b>' . ($name !== '' ? 'A note from ' . htmlspecialchars($name) : 'A note from your advisor') . '</b><p>' . nl2br(htmlspecialchars($note)) . '</p></div>';
        }

        return $html . '</div>';
    }
}
