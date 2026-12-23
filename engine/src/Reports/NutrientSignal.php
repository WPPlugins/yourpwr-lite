<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "what about low intake?" lines shown for a vitamin or mineral (Nov 2026).
 *
 * The data used to hold one line called the deficiency signal, a list of symptoms that
 * was shown as "Signs of low intake". Symptoms like tiredness, cramps or hair thinning
 * have many causes, and presenting them as signs of a shortfall reads as a diagnosis,
 * so each record now carries a calmer set of lines:
 *
 *   deficiencySignal   what to know (how common a shortfall is, who it affects)
 *   testedBy           how a clinician would check, or that there is no reliable test
 *   whenToSeeGP        when to ask a GP rather than change the diet
 *   signalReliability  how well symptoms point to low intake (specific, non-specific,
 *                      none recognised): shown in the Practitioner style only
 *
 * Every place that shows a nutrient (the report cards, the info popup, the evidence
 * pages, the PDF) takes its lines from here so they cannot drift apart.
 *
 * Escaping is htmlspecialchars, not esc_*, because this class also runs in the
 * standalone engine build with no WordPress functions.
 */
final class NutrientSignal
{
    /**
     * Ordered label and text pairs, empty ones left out.
     *
     * @param array<string, mixed> $nutrient
     * @return list<array{0: string, 1: string}>
     */
    public static function lines(array $nutrient): array
    {
        $out = [];

        $map = [
            ['Worth knowing', 'deficiencySignal'],
            ['How it is checked', 'testedBy'],
            ['When to ask your GP', 'whenToSeeGP'],
        ];

        foreach ($map as [$label, $key]) {
            $text = trim((string) ($nutrient[$key] ?? ''));
            if ($text !== '') {
                $out[] = [$label, $text];
            }
        }

        $reliability = trim((string) ($nutrient['signalReliability'] ?? ''));
        if ($reliability !== '' && ReportStyle::isPractitioner()) {
            $out[] = ['Symptoms as a sign of low intake', ucfirst($reliability)];
        }

        return $out;
    }

    /**
     * The same lines as paragraphs, each with its label in bold.
     *
     * @param array<string, mixed> $nutrient
     */
    public static function html(array $nutrient, string $class = 'pwb-evidence-lib-guardrail'): string
    {
        $html = '';

        foreach (self::lines($nutrient) as [$label, $text]) {
            $html .= '<p class="' . htmlspecialchars($class, ENT_QUOTES) . '"><strong>' . htmlspecialchars($label, ENT_QUOTES) . ':</strong> ' . htmlspecialchars($text, ENT_QUOTES) . '</p>';
        }

        return $html;
    }
}
