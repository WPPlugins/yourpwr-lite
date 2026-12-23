<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "check this with a professional first" note (plan item 8).
 *
 * Shown when someone says they regularly take prescribed medicines (SAF008) or
 * that they are pregnant, trying to conceive or breastfeeding (LIF003). It is
 * a reminder only. It never names a medicine, never says what to eat or avoid,
 * and never changes the foods, the scores or the plan. The wording is plain
 * wellness language and is waiting for professional review (plan item 36).
 */
final class CareNote
{
    public const FIELD_MEDICINES = 'SAF008';
    public const FIELD_PREGNANCY = 'LIF003';

    public const LEAD = 'Before you change what you eat';

    public const MEDICINES = 'You told us you regularly take prescribed medicines. Some medicines are affected by certain foods and supplements, and the foods in this report are general wellbeing suggestions that do not take your medicines into account.';

    public const PREGNANCY = 'You told us you are pregnant, trying to conceive or breastfeeding. Some foods are best limited at these times and nutrient needs change, and the foods in this report are general wellbeing suggestions that do not take this into account.';

    public const ADVICE_MEDICINES = 'Please check this plan with your prescriber or pharmacist before you change what you eat.';

    public const ADVICE_PREGNANCY = 'Please check this plan with your midwife, GP or a registered dietitian before you change what you eat.';

    public const ADVICE_BOTH = 'Please check this plan with your prescriber, pharmacist, midwife or GP before you change what you eat.';

    public const FOOTNOTE = 'This does not change the recommendations in this report. It is a reminder to check them with someone who knows your situation.';

    /**
     * The pregnancy question is not asked of men, so an answer to it is ignored
     * when the person said they are male (an old or forged answer cannot
     * trigger the note).
     *
     * @param array<string, mixed> $answers
     * @return array{lead: string, paragraphs: list<string>, footnote: string, medicines: bool, pregnancy: bool}|null
     */
    public static function forAnswers(array $answers, ?string $biologicalSex = null): ?array
    {
        $medicines = (string) ($answers[self::FIELD_MEDICINES] ?? '') === '1';
        $pregnancy = $biologicalSex !== 'male' && (string) ($answers[self::FIELD_PREGNANCY] ?? '') === '1';

        if (!$medicines && !$pregnancy) {
            return null;
        }

        $paragraphs = [];

        if ($medicines) {
            $paragraphs[] = self::MEDICINES;
        }

        if ($pregnancy) {
            $paragraphs[] = self::PREGNANCY;
        }

        $paragraphs[] = $medicines && $pregnancy
            ? self::ADVICE_BOTH
            : ($medicines ? self::ADVICE_MEDICINES : self::ADVICE_PREGNANCY);

        return [
            'lead'       => self::LEAD,
            'paragraphs' => $paragraphs,
            'footnote'   => self::FOOTNOTE,
            'medicines'  => $medicines,
            'pregnancy'  => $pregnancy,
        ];
    }
}
