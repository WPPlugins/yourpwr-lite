<?php

declare(strict_types=1);

use YourPWR\Assessment\Assessment;
use YourPWR\Assessment\AssessmentLoader;
use YourPWR\Assessment\HealthProfileBuilder;
use YourPWR\Assessment\TasterScorer;
use YourPWR\Loader\JsonLoader;
use YourPWR\Recommendation\FoodResolver;
use YourPWR\Recommendation\MechanismResolver;
use YourPWR\Recommendation\RecommendationConfiguration;
use YourPWR\Recommendation\Scorers\PriorityScorer;
use YourPWR\Reports\Components\FoodJourneyDiagram;
use YourPWR\Reports\FoodPathwayResolver;
use YourPWR\Reports\SafetyFlags;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Taster quizzes (plan item 1): a short quiz on one area (Sleep, Energy,
 * Digestive) that ends on its own result page instead of a report.
 *
 * A taster is a quiz definition (knowledgebase/quizzes/{id}.json, see
 * YourPWR_Quiz_Registry) with a "taster" block. Opening /yourpwr/quiz/{id}/ runs it
 * through the same quiz controller as the full assessment:
 *
 *  - shape(): the quiz flow is cut down to the taster's questions, pages and
 *    a short About You (done by YourPWR_Quiz_Registry::apply);
 *  - no check-in (YourPWR_Screening is off for a taster), no saved quiz, and no
 *    report, lead or emails are made. Answers live in the visit's session;
 *  - the last page leads to the result page: an indicative band for the
 *    taster's own area (TasterScorer), any GP signposts, three food ideas from
 *    the same engine the full report uses (allergies and ways of eating are
 *    respected), and a button that carries the answers into the full quiz.
 *
 * The taster's number is used to pick a band only. It is never shown, and it
 * is not comparable with a full-report score.
 *
 * The check-in is skipped, so the food ideas carry a plain note saying this is
 * a short taster and the full assessment asks the wider set of questions,
 * including the UK-recognised SCOFF questions. Wording is for the professional
 * review (plan item 36).
 */
final class YourPWR_Taster
{
    public const CONTINUE_PARAM = 'yourpwr_taster';
    public const NOTICE = 'taster';

    /** True when the quiz this visit is running is a taster. */
    public static function active(): bool
    {
        return self::block() !== null;
    }

    /** The "taster" block of the current quiz, or null. */
    public static function block(): ?array
    {
        return YourPWR_Quiz_Registry::taster(YourPWR_Quiz_Registry::current_id());
    }

    // ------------------------------------------------------------------
    // The quiz flow
    // ------------------------------------------------------------------

    /**
     * Cuts the loaded assessment down to the taster. Called by
     * YourPWR_Quiz_Registry::apply after the question list has been applied.
     *
     * @param array<string, mixed> $taster
     * @param list<string> $questions
     */
    public static function shape(AssessmentLoader $loader, array $taster, array $questions): void
    {
        if (!empty($taster['page_order']) && is_array($taster['page_order'])) {
            $loader->withPageOrder(array_map('strval', $taster['page_order']));
        }

        if (!empty($taster['profile_fields']) && is_array($taster['profile_fields'])) {
            $loader->withOnlyProfileFields(array_map('strval', $taster['profile_fields']));
        }

        if (!empty($taster['profile_pages']) && is_array($taster['profile_pages'])) {
            $loader->withProfileFieldPages($taster['profile_pages']);
        }

        $changes = is_array($taster['page_changes'] ?? null) ? $taster['page_changes'] : [];

        $sections = 0;

        foreach ($loader->quizFlow()['pages'] ?? [] as $page) {
            if (in_array($page['type'] ?? '', ['profile', 'questions'], true)) {
                $sections++;
            }
        }

        $minutes = (int) ($changes['WELCOME']['estimated_minutes'] ?? 3);
        $changes['WELCOME'] = array_merge($changes['WELCOME'] ?? [], [
            'stats' => [
                ['value' => (string) count($questions), 'label' => 'Questions'],
                ['value' => (string) $sections, 'label' => 'Sections'],
                ['value' => $minutes . "\u{00A0}min", 'label' => 'Check'],
            ],
        ]);

        $loader->withPageChanges($changes);
    }

    /**
     * /yourpwr/quiz/{id}/: starts a fresh visit on that quiz. Returns false when
     * there is no such quiz.
     */
    public static function start(string $id): bool
    {
        if (!YourPWR_Quiz_Registry::exists($id)) {
            return false;
        }

        YourPWR_Session::set('answers', []);
        YourPWR_Session::set('current_step', 'WELCOME');
        YourPWR_Session::forget('yourpwr_compare_code', 'yourpwr_pending_prefill_answers', 'yourpwr_started_logged', 'yourpwr_taster_done');

        if ($id === YourPWR_Quiz_Registry::DEFAULT_ID) {
            YourPWR_Session::forget('yourpwr_quiz_id');
        } else {
            YourPWR_Session::set('yourpwr_quiz_id', $id);
        }

        return true;
    }

    /**
     * "Continue to the full assessment": the visit becomes the full quiz and
     * the answers given so far stay filled in. The check-in has not been
     * passed, so it is asked next, after About You. Returns the step to open.
     */
    public static function continue_to_full(): string
    {
        $from = YourPWR_Quiz_Registry::current_id();

        YourPWR_Session::forget('yourpwr_quiz_id');
        $kept = (array) YourPWR_Session::get('answers', []);
        unset($kept[YourPWR_Screening::ANSWER_KEY]);
        YourPWR_Session::set('answers', $kept);

        YourPWR_Session::set('current_step', 'PROFILE');
        YourPWR_Session::set('yourpwr_gate_notice', self::NOTICE);

        YourPWR_Event_Repository::log('taster_continued', YourPWR_Session::get('yourpwr_consultant_id') ?? null, ['quiz' => $from]);

        return 'PROFILE';
    }

    // ------------------------------------------------------------------
    // The result
    // ------------------------------------------------------------------

    /**
     * Everything the result page shows.
     *
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $taster
     * @return array{band: ?array, answered: int, flags: list<string>, foods: list<array{name: string, group: string}>}
     */
    public static function result(array $answers, array $taster): array
    {
        $scored = (new TasterScorer(new JsonLoader(), YOURPWR_PLUGIN_DIR . 'knowledgebase'))->score($answers, $taster);

        return [
            'band'     => $scored['band'],
            'answered' => $scored['answered'],
            'flags'    => SafetyFlags::forAnswers($answers),
            'foods'    => self::foods($answers, $taster),
        ];
    }

    /**
     * A few food ideas from the full report's own engine: the answers are
     * turned into a health profile, ranked with the taster's goal counted, and
     * matched to foods with the person's allergies and ways of eating left out.
     * Returns [] if anything goes wrong, so the page still shows the result.
     *
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $taster
     * @return list<array{id: string, name: string, group: string}>
     */
    public static function foods(array $answers, array $taster): array
    {
        $count = (int) ($taster['teaser']['foods'] ?? 3);

        if ($count < 1) {
            return [];
        }

        try {
            $root = YOURPWR_PLUGIN_DIR . 'knowledgebase';

            $allergies = array_map('strval', (array) ($answers['SAF006'] ?? []));
            $preferences = array_map('strval', (array) ($answers['PF020'] ?? []));

            $assessment = new Assessment(
                assessment: [],
                person: [],
                answers: $answers,
                bodySystems: [],
                preferences: $preferences,
                restrictions: $allergies,
                goals: isset($taster['goal']) ? [(string) $taster['goal']] : []
            );

            $profile = (new HealthProfileBuilder(new JsonLoader(), $root))->build($assessment);
            $priorities = (new PriorityScorer(new JsonLoader(), $root))->score($profile, new RecommendationConfiguration());
            $mechanisms = (new MechanismResolver(new JsonLoader(), $root))->resolve($priorities);
            $foods = (new FoodResolver(new JsonLoader(), $root))->resolve($mechanisms, array_merge($allergies, $preferences));

            $picked = [];

            foreach ($foods as $food) {
                $name = trim((string) ($food['name'] ?? ''));

                if ($name === '' || isset($picked[$name])) {
                    continue;
                }

                $picked[$name] = [
                    'id'    => trim((string) ($food['foodId'] ?? '')),
                    'name'  => $name,
                    'group' => trim((string) ($food['foodGroupName'] ?? '')),
                ];

                if (count($picked) >= $count) {
                    break;
                }
            }

            return array_values($picked);
        } catch (\Throwable $e) {
            YourPWR_Logger::log('taster.foods_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * The small "flow graph" under a food on the result page: this food, the
     * top pathways it supports, and the body systems they help. It is the same
     * picture the full report shows, so a visitor gets a taste of it. Display
     * only; returns '' if the food has no pathways or anything goes wrong.
     *
     * @param array{id?: string, name?: string} $food
     */
    private static function food_graph_html(array $food): string
    {
        $id = (string) ($food['id'] ?? '');

        if ($id === '') {
            return '';
        }

        try {
            $pathways = FoodPathwayResolver::forFood(YOURPWR_PLUGIN_DIR . 'knowledgebase', $id)['pathways'] ?? [];
            $diagram = FoodJourneyDiagram::render((string) ($food['name'] ?? ''), $pathways);
        } catch (\Throwable $e) {
            YourPWR_Logger::log('taster.graph_failed', ['error' => $e->getMessage()]);

            return '';
        }

        if ($diagram === '') {
            return '';
        }

        return '<div class="taster-food-graph">'
            . '<p class="taster-food-graph-title">Why this food: the pathways it supports</p>'
            . $diagram
            . '</div>';
    }

    /** The note under the opening card of a taster, or ''. */
    public static function welcome_note_html(): string
    {
        $note = trim((string) (self::block()['welcome_note'] ?? ''));

        return $note === '' ? '' : '<p class="taster-welcome-note">' . esc_html($note) . '</p>';
    }

    /**
     * The result page.
     *
     * @param array<string, mixed> $answers
     */
    public static function render_result(array $answers): string
    {
        $taster = self::block();

        if ($taster === null) {
            return '';
        }

        $result = self::result($answers, $taster);
        $band = $result['band'];
        $name = trim((string) ($answers['PF001'] ?? ''));
        $teaser = (array) ($taster['teaser'] ?? []);
        $continue = (array) ($taster['continue'] ?? []);
        $snapshot = (string) ($taster['snapshot'] ?? 'Snapshot');
        $title = (string) (YourPWR_Quiz_Registry::definition(YourPWR_Quiz_Registry::current_id())['title'] ?? 'Result');

        $html = '<section class="pwb-page taster-result" id="FINISH"><div class="taster-card">';
        $html .= '<p class="taster-kicker">' . esc_html($title) . '</p>';
        $html .= '<h1>' . ($name !== '' ? esc_html($name) . ', here is your result' : 'Here is your result') . '</h1>';

        if ($band !== null) {
            $html .= '<div class="taster-band taster-band-' . esc_attr((string) ($band['key'] ?? '')) . '">'
                . '<span class="taster-band-label">' . esc_html($snapshot) . '</span>'
                . '<strong>' . esc_html((string) ($band['label'] ?? '')) . '</strong>'
                . '</div>';
            $html .= '<p class="taster-summary">' . esc_html((string) ($band['summary'] ?? '')) . '</p>';
        }

        $html .= '<p class="taster-fine">This is a short, general check, not a diagnosis, and it is not the same as the score in the full report.</p>';

        if ($result['flags'] !== []) {
            $html .= '<div class="report-safety-callout taster-flags"><p class="report-safety-callout-lead">Worth mentioning to your GP</p>';

            foreach ($result['flags'] as $flag) {
                $html .= '<p>' . esc_html($flag) . '</p>';
            }

            $html .= '</div>';
        }

        if ($result['foods'] !== []) {
            $html .= '<h2>' . esc_html((string) ($teaser['heading'] ?? 'Food ideas')) . '</h2>';

            if (!empty($teaser['intro'])) {
                $html .= '<p>' . esc_html((string) $teaser['intro']) . '</p>';
            }

            $html .= '<ul class="taster-foods">';

            foreach ($result['foods'] as $food) {
                $html .= '<li><strong>' . esc_html($food['name']) . '</strong>'
                    . ($food['group'] !== '' ? '<span>' . esc_html($food['group']) . '</span>' : '')
                    . self::food_graph_html($food)
                    . '</li>';
            }

            $html .= '</ul>';

            if (!empty($teaser['short_note'])) {
                $html .= '<p class="taster-short-note">' . esc_html((string) $teaser['short_note']) . '</p>';
            }
        }

        // The lead magnet: "email me the guide" (nothing is shown if this taster has no guide).
        $html .= YourPWR_Taster_Guide::render_section();

        $html .= '<div class="taster-continue"><h2>' . esc_html((string) ($continue['heading'] ?? 'Want the full picture?')) . '</h2>';
        $html .= '<p>' . esc_html((string) ($continue['text'] ?? '')) . '</p>';
        $html .= '<a class="next" href="?' . self::CONTINUE_PARAM . '=continue">' . esc_html((string) ($continue['button'] ?? 'Continue to the full assessment')) . '</a>';
        $html .= '<p class="taster-change"><a href="?yourpwr_step=' . esc_attr(self::first_question_page()) . '">Change my answers</a></p>';
        $html .= '</div>';

        $html .= '<p class="welcome-disclaimer">This check is for educational and general wellness purposes only. It does not diagnose, treat, or replace professional medical advice. If any of your answers raise a personal health concern, please speak to your GP or a qualified healthcare professional.</p>';
        $html .= '</div></section>';

        return $html;
    }

    private static function first_question_page(): string
    {
        $order = (array) (self::block()['page_order'] ?? []);

        return (string) ($order[0] ?? 'PROFILE');
    }
}
