<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The small, fixed set of answers that are worth a plain nudge towards a GP.
 * Used by the full report (ReportDataBuilder) and by the short taster result,
 * so both say the same thing about the same answer.
 *
 * A flag never blocks or changes a recommendation. Each one fires on the
 * single worst answer on its question (stored value "1"), except the MIND
 * cluster, where one "Very often" is common and only a pattern across several
 * questions is flagged.
 *
 * Night-time urination (SLP002) was added on 23 Oct 2026 (Simon's call, plan
 * item 1). Bowel changes (DIG004) were added on 23 Oct 2026 for the Digestive
 * taster, daytime sleepiness or tiredness on three or more days a week
 * (SLP003) for the Energy taster, and joint pain or stiffness (PHY007) and
 * muscle aches or weakness (PHY006) on three or more days a week for the
 * Joints & Muscles taster (all Simon's calls). Threshold and wording for all
 * of them are for the professional review (item 36).
 */
final class SafetyFlags
{
    /**
     * @param array<string, mixed> $answers
     * @return list<string>
     */
    public static function forAnswers(array $answers): array
    {
        $flags = [];

        if ((string) ($answers['PHY005'] ?? '') === '1') {
            $flags[] = "You mentioned feeling breathless very often during everyday activities, such as climbing stairs or walking briskly. This is worth mentioning to your GP, especially if it's new or getting worse.";
        }

        if ((string) ($answers['URI001'] ?? '') === '1') {
            $flags[] = "You mentioned needing to urinate more often than usual. This is worth checking with your GP, who can look into common and treatable causes.";
        }

        if ((string) ($answers['SLP002'] ?? '') === '1') {
            $flags[] = "You mentioned waking during the night to urinate very often. This is worth checking with your GP, who can look into common and treatable causes.";
        }

        // SLP003's stored value is 1.0, which can arrive as "1" or "1.0".
        if (is_numeric($answers['SLP003'] ?? null) && (float) $answers['SLP003'] >= 1.0) {
            $flags[] = "You mentioned feeling very sleepy or tired during the day on three or more days a week. Tiredness that carries on is worth checking with your GP, who can look for common and treatable causes.";
        }

        // PHY006 and PHY007 store 1.0 for "3 or more days a week", which can arrive as "1" or "1.0".
        if (is_numeric($answers['PHY007'] ?? null) && (float) $answers['PHY007'] >= 1.0) {
            $flags[] = "You mentioned joint pain, stiffness or weakness that affects your normal activities on three or more days a week. Pain or stiffness that carries on is worth checking with your GP, who can look into common and treatable causes.";
        }

        if (is_numeric($answers['PHY006'] ?? null) && (float) $answers['PHY006'] >= 1.0) {
            $flags[] = "You mentioned muscle aches, stiffness or weakness that affects your normal activities on three or more days a week. Aches that carry on are worth checking with your GP, who can look into common and treatable causes.";
        }

        if ((string) ($answers['DIG004'] ?? '') === '1') {
            $flags[] = "You mentioned frequent changes in your bowel habits, such as constipation or diarrhoea. A change that carries on is worth checking with your GP, who can look into common and treatable causes.";
        }

        if ((string) ($answers['EXP004'] ?? '') === '1') {
            $flags[] = "You mentioned frequent breathing symptoms such as wheezing, congestion or excess mucus. It's worth having this looked at by your GP.";
        }

        $mindSevereCount = 0;

        foreach (['MND001', 'MND002', 'MND003', 'MND005', 'MND006', 'MND007'] as $questionId) {
            if ((string) ($answers[$questionId] ?? '') === '1') {
                $mindSevereCount++;
            }
        }

        if ($mindSevereCount >= 3) {
            $flags[] = "Your answers suggest things have felt quite difficult lately — low mood, low motivation or feeling overwhelmed more often than not. Please consider talking to your GP; support is available, and reaching out is a good step.";
        }

        return $flags;
    }
}
