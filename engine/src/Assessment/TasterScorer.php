<?php

declare(strict_types=1);

namespace YourPWR\Assessment;

use YourPWR\Loader\JsonLoader;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Scores a short "taster" quiz (plan item 1) from its own question list.
 *
 * The full quiz is not touched by this class. It follows the same method as the
 * full engine (HealthProfileBuilder and BodySystemNormalizer), with three
 * differences a taster needs:
 *
 *  1. Own maximum. A body system's score is the points earned divided by the
 *     most the taster's OWN questions could give for that system. The full
 *     engine divides by the full quiz's maximum, which would show a short quiz
 *     as a score of about 2 instead of about 20.
 *  2. Weights. Each scored question has a weight (1 by default, 2 for a core
 *     question). The same weight is applied to the points and to the maximum.
 *  3. Mapping overrides. A taster can say a question counts toward different
 *     body systems than it does in the full quiz (the Sleep taster counts
 *     night-time urination toward its sleep result).
 *
 * The result is a number from 0 to 100, the average of the taster's primary
 * body systems, plus a band for it. The number is for banding only. It is not
 * shown to the person and must never be set beside a full-quiz score.
 *
 * Definition ("taster" block of a quiz file, see YourPWR_Quiz_Registry):
 *   scored    list of question ids that are scored
 *   systems   the body systems the result is about, for example ["BS004", "BS008"]
 *   weights   optional, question id => weight
 *   mapping   optional, question id => list of body systems it counts toward here
 *   bands     list of {min, key, label, ...}, lowest first; first has min 0
 */
final class TasterScorer
{
    /** @var array<string, array<string, mixed>> questions.json by id */
    private array $questions = [];

    /** @var array<string, array<string, mixed>> question-body-system-scoring.json by production_id */
    private array $scoring = [];

    public function __construct(JsonLoader $loader, string $knowledgePath)
    {
        foreach ($loader->load($knowledgePath . '/assessment/questions.json') as $question) {
            if (isset($question['id'])) {
                $this->questions[(string) $question['id']] = $question;
            }
        }

        foreach ($loader->load($knowledgePath . '/assessment/question-body-system-scoring.json') as $row) {
            if (isset($row['production_id'])) {
                $this->scoring[(string) $row['production_id']] = $row;
            }
        }
    }

    /**
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $taster the "taster" block
     * @return array{score: float, systems: array<string, float>, answered: int, scored: int, band: array<string, mixed>|null}
     */
    public function score(array $answers, array $taster): array
    {
        $scored = array_values(array_map('strval', (array) ($taster['scored'] ?? [])));
        $weights = (array) ($taster['weights'] ?? []);
        $mapping = (array) ($taster['mapping'] ?? []);
        $primary = array_values(array_map('strval', (array) ($taster['systems'] ?? [])));

        $raw = [];
        $max = [];
        $answered = 0;

        foreach ($scored as $id) {
            $weight = (float) ($weights[$id] ?? 1.0);
            $systems = $this->systemsFor($id, $mapping);
            $questionMax = $this->maximum($id);

            foreach ($systems as $system) {
                $max[$system] = ($max[$system] ?? 0.0) + $weight * $questionMax;
            }

            if (!array_key_exists($id, $answers) || $answers[$id] === '' || $answers[$id] === [] || $answers[$id] === null) {
                continue;
            }

            $answered++;
            $points = $this->points($id, $answers[$id]);

            foreach ($systems as $system) {
                $raw[$system] = ($raw[$system] ?? 0.0) + $weight * ($points[$system] ?? $points['*'] ?? 0.0);
            }
        }

        $normalised = [];

        foreach ($max as $system => $systemMax) {
            $normalised[$system] = $systemMax > 0 ? round((($raw[$system] ?? 0.0) / $systemMax) * 100, 1) : 0.0;
        }

        $values = [];

        foreach ($primary as $system) {
            $values[] = $normalised[$system] ?? 0.0;
        }

        $score = $values === [] ? 0.0 : round(array_sum($values) / count($values), 1);

        return [
            'score'    => $score,
            'systems'  => $normalised,
            'answered' => $answered,
            'scored'   => count($scored),
            'band'     => self::band($score, (array) ($taster['bands'] ?? [])),
        ];
    }

    /**
     * The band a score falls in: the highest band whose "min" the score reaches.
     *
     * @param list<array<string, mixed>> $bands
     * @return array<string, mixed>|null
     */
    public static function band(float $score, array $bands): ?array
    {
        $found = null;

        foreach ($bands as $band) {
            if ($score >= (float) ($band['min'] ?? 0)) {
                if ($found === null || (float) $band['min'] >= (float) $found['min']) {
                    $found = $band;
                }
            }
        }

        return $found;
    }

    /**
     * Body systems a question counts toward in this taster.
     *
     * @param array<string, mixed> $mapping
     * @return list<string>
     */
    private function systemsFor(string $id, array $mapping): array
    {
        if (isset($mapping[$id]) && is_array($mapping[$id])) {
            return array_values(array_map('strval', $mapping[$id]));
        }

        $systems = [];

        foreach ((array) ($this->scoring[$id]['body_system_scores'] ?? []) as $system => $flag) {
            if (strtoupper((string) $flag) === 'Y') {
                $systems[] = (string) $system;
            }
        }

        return $systems;
    }

    /** Most one answer can earn, as the full engine works it out (largest score value). */
    private function maximum(string $id): float
    {
        $values = $this->questions[$id]['score_values'] ?? $this->questions[$id]['stored_values'] ?? [];

        if (!is_array($values)) {
            return 0.0;
        }

        $values = array_filter($values, static fn ($v): bool => $v !== null);

        return $values === [] ? 0.0 : (float) max($values);
    }

    /**
     * Points one answer earns. The key is a body system when the question has
     * per-option mapping, else "*" for every system the question counts toward.
     *
     * @return array<string, float>
     */
    private function points(string $id, mixed $answer): array
    {
        $row = $this->scoring[$id] ?? [];
        $stored = $row['stored_values'] ?? [];
        $stored = is_array($stored) ? $stored : [$stored];
        $scores = $row['score_values'] ?? $stored;
        $scores = is_array($scores) ? $scores : [$scores];
        $storedStrings = array_map('strval', $stored);

        if (is_array($answer)) {
            foreach ($answer as $selected) {
                $index = array_search((string) $selected, $storedStrings, true);

                if ($index !== false && (($scores[$index] ?? 0) > 0)) {
                    return ['*' => 1.0];
                }
            }

            return ['*' => 0.0];
        }

        $index = array_search((string) $answer, $storedStrings, true);

        return ['*' => ($index !== false && isset($scores[$index])) ? (float) $scores[$index] : 0.0];
    }
}
