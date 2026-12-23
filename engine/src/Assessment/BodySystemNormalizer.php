<?php

declare(strict_types=1);

namespace YourPWR\Assessment;

use YourPWR\Loader\JsonLoader;

if (!defined('ABSPATH')) {
    exit;
}

final class BodySystemNormalizer
{
    // Confidence shrinkage constant (in "number of answered questions"):
    // a body system backed by roughly this many questions has its raw
    // score mostly trusted as-is; well below it, the score leans
    // increasingly on the person's own average across all systems. This
    // stops a system with a very small question pool (e.g. Urinary or
    // Respiratory, ~4-6 questions vs 20+ for Digestive/Glandular) from
    // being swung to "top priority" by a single flagged answer that
    // would only nudge a bigger system a couple of points. Tune here
    // once this has been checked against more real assessments.
    private const CONFIDENCE_K = 6.0;

    public function __construct(
        private JsonLoader $loader,
        private string $knowledgePath
    ) {}

    /**
     * @param array $rawScores Accumulated raw points per body system (see
     *                         HealthProfileBuilder).
     * @param array $questionCounts How many answered questions actually
     *                              feed each body system — the evidence
     *                              size used for confidence shrinkage.
     *                              Optional so existing callers/tests that
     *                              don't track it still get a plain
     *                              normalize with no shrinkage applied.
     */
    public function normalize(array $rawScores, array $questionCounts = []): array
    {
        $questions = $this->loader->load(
            $this->knowledgePath . '/assessment/questions.json'
        );

        $matrix = $this->loader->load(
            $this->knowledgePath . '/assessment/question-body-system-matrix.json'
        );

        $maximums = $this->calculateMaximums($questions, $matrix);

        $normalized = [];

        foreach ($maximums as $bs => $max) {

            if ($max <= 0) {
                $normalized[$bs] = 0.0;
                continue;
            }

            $value = (($rawScores[$bs] ?? 0) / $max) * 100;

            $normalized[$bs] = round($value, 1);
        }

        if (empty($questionCounts)) {
            return $normalized;
        }

        return $this->applyConfidenceShrinkage($normalized, $questionCounts, $maximums);
    }

    /**
     * Blends each system's raw normalised score with this person's own
     * average score (across systems that actually have questions),
     * weighted by how many answered questions back that system:
     * n / (n + k) trust in the raw score, the rest pulled toward the
     * person's average. A well-supported system (n >> k) is barely
     * touched; a thinly-supported one leans toward "about average for
     * this person" unless its own signal is unusually strong.
     */
    private function applyConfidenceShrinkage(array $normalized, array $questionCounts, array $maximums): array
    {
        $supported = array_filter(
            $normalized,
            fn ($bs) => ($maximums[$bs] ?? 0) > 0,
            ARRAY_FILTER_USE_KEY
        );

        if (empty($supported)) {
            return $normalized;
        }

        $personAverage = array_sum($supported) / count($supported);

        $shrunk = [];

        foreach ($normalized as $bs => $value) {

            if (($maximums[$bs] ?? 0) <= 0) {
                $shrunk[$bs] = $value;
                continue;
            }

            $n = (float) ($questionCounts[$bs] ?? 0);
            $trust = $n / ($n + self::CONFIDENCE_K);

            $shrunk[$bs] = round(($value * $trust) + ($personAverage * (1 - $trust)), 1);
        }

        return $shrunk;
    }

    private function calculateMaximums(array $questions, array $matrix): array
    {
        $questionIndex = [];

        foreach ($questions as $question) {

        $scores = $question['score_values']
    ?? $question['stored_values']
    ?? [];

if (!is_array($scores) || empty($scores)) {
    $questionIndex[$question['id']] = 0.0;
    continue;
}

$questionIndex[$question['id']] = (float) max($scores);        

        }

        $maximums = [
            'BS001' => 0.0,
            'BS002' => 0.0,
            'BS003' => 0.0,
            'BS004' => 0.0,
            'BS005' => 0.0,
            'BS006' => 0.0,
            'BS007' => 0.0,
            'BS008' => 0.0,
            'BS009' => 0.0,
            'BS010' => 0.0,
        ];

        foreach ($matrix as $row) {

            $maxQuestionScore = $questionIndex[$row['question_id']] ?? 0;

            foreach ($row['body_system_scores'] as $bs => $flag) {

                if (strtoupper((string)$flag) === 'Y') {
                    $maximums[$bs] += $maxQuestionScore;
                }
            }
        }

        return $maximums;
    }
}