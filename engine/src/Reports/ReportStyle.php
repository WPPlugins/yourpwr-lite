<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The report style: the voice and emphasis of a report, chosen once per site (Nov 2026).
 *
 * A style is a choice of words, order and emphasis, and never of facts. Two people with the
 * same answers get the same foods, scores, exclusions, care box and research-strength labels
 * in every style. What a style changes is the chapter titles and the line under each one, the
 * call-to-action wording, and how much technical detail is shown up front.
 *
 * Styles:
 *   advisor       the default, and how the report has always read: goals first, plain English,
 *                 the science one tap away.
 *   practitioner  evidence first: formal pathway names, the research strength and a link to
 *                 the evidence on each pathway.
 *   creator       short and punchy for creators, communities and brands: your snapshot, your top
 *                 three, your score, your ten foods, what to do next. One call-to-action button
 *                 in the site's own words, pointing at the site's own link.
 *
 * Each style is a small pack of wording keyed by name. A section asks for its words with
 * ReportStyle::text('journey.title') instead of carrying them inline, and a key a style does
 * not set falls back to the default style, so a pack only lists what it changes. The default
 * pack holds exactly the wording that used to be inline, so a site on the default style sees
 * no change at all.
 *
 * The engine also runs outside WordPress (tests and previews). With no site setting the default
 * style is used unless a test calls override().
 *
 * Wording is HTML-safe already (entities, no raw ampersands); {first} and {score} are filled in
 * by the caller through the $vars argument and escaped there.
 */
final class ReportStyle
{
    public const ADVISOR = 'advisor';
    public const PRACTITIONER = 'practitioner';
    public const CREATOR = 'creator';

    /** The wording of the Creator button when a site has not set its own. */
    public const CREATOR_CTA_DEFAULT = 'Take the next step';

    /** @var array{text:string,url:string}|null|false Test override; false means use the site setting. */
    private static $ctaOverride = false;

    /** @var string|null Test and preview override; null means use the site setting. */
    private static ?string $override = null;

    /** @var array<string,array<string,string>>|null */
    private static ?array $packs = null;

    /**
     * The wording of each style.
     *
     * @return array<string,array<string,string>>
     */
    private static function packs(): array
    {
        if (self::$packs !== null) {
            return self::$packs;
        }

        $packs = [
            self::ADVISOR => [
                'masthead.cta'       => 'Talk it through with {first}',
                'dashboard.title'    => 'Where you are',
                'dashboard.simple'   => 'The quickest possible read of where you stand.',
                'journey.title'      => 'Your map: where to focus',
                'journey.intro'      => 'Your three biggest priorities. Each picture runs from the body system, through the pathways behind it, to the foods that supply them, and a line joins a food to a pathway it supplies. These are the best foods for each priority taken one at a time; your ten best foods for overall coverage, which work together, come next.',
                'journey.words'      => 'What is going on, in words',
                'journey.science'    => 'See the science',
                'heading.title'      => 'Where you&rsquo;re heading',
                'heading.intro'      => 'Your PWR Score starts at zero and builds as the foods you eat cover more of what matters to you. Tick the foods you already eat to see where you are today, or preview your ten foods to see where you could get to.',
                'ten.title'          => 'Your fuel: the ten best foods for overall coverage',
                'ten.intro'          => 'Your map above shows the foods that are best for each priority on its own. These ten are different: they are the foods that, together, cover as much of everything that matters to you as possible. Eat them regularly and your projected PWR Score is {score}. Where a food is on both lists, it is marked.',
                'call.kicker'        => 'Talk it through',
                'pdf.priorities'     => 'Your Top Wellness Priorities',
                'pdf.pathways'       => 'Key nutritional pathways',
                'pdf.call.title'     => 'Talk it through with your {title}',
                'pdf.call.named'     => 'Book a follow-up with {name} to talk through your results and how they fit around your own routine.',
                'pdf.call.generic'   => 'Book a follow-up with your {title} to talk through your results and how they fit around your own routine.',
                'email.online'       => ' — with every scored priority, food match, and the reasoning behind each recommendation — is always available online at the link below:',
                'email.nopdf'        => 'It is ready to explore: fully interactive, with every scored priority, food match, and the reasoning behind each recommendation. It stays online at the link below, so bookmark it and come back whenever you like:',
                'email.advisor'      => 'put this together for you and is on hand if you have any questions',
                'email.followup'     => 'Now\'s a good time to follow up while it\'s fresh.',
            ],
        ];


        return self::$packs = $packs;
    }

    /** The style in use: the test override, else the site setting, else the default. */
    public static function get(): string
    {
        $packs = self::packs();

        if (self::$override !== null) {
            return isset($packs[self::$override]) ? self::$override : self::ADVISOR;
        }


        return self::ADVISOR;
    }

    public static function isPractitioner(): bool
    {
        return self::get() === self::PRACTITIONER;
    }

    public static function isCreator(): bool
    {
        return self::get() === self::CREATOR;
    }

    /**
     * The Creator style's one button: the site's own wording and link, or null when the style
     * is not Creator or the site has not set a link (a button that goes nowhere is never shown).
     *
     * @return array{text:string,url:string}|null
     */
    public static function cta(): ?array
    {
        if (!self::isCreator()) {
            return null;
        }

        $cta = null;
        if (self::$ctaOverride !== false) {
            $cta = self::$ctaOverride;
        }

        if (!is_array($cta) || trim((string) ($cta['url'] ?? '')) === '' || preg_match('#^https?://#i', (string) $cta['url']) !== 1) {
            return null;
        }
        $text = trim((string) ($cta['text'] ?? ''));

        return ['text' => $text !== '' ? $text : self::CREATOR_CTA_DEFAULT, 'url' => (string) $cta['url']];
    }

    /**
     * One piece of wording for the style in use. {name} placeholders are filled from $vars;
     * the caller escapes the values it passes.
     *
     * @param array<string,string> $vars
     */
    public static function text(string $key, array $vars = []): string
    {
        $packs = self::packs();
        $text = $packs[self::get()][$key] ?? $packs[self::ADVISOR][$key] ?? '';

        foreach ($vars as $name => $value) {
            $text = str_replace('{' . $name . '}', $value, $text);
        }

        return $text;
    }

    /**
     * Every key of every style, for the tests that scan the wording and check the packs
     * stay in step.
     *
     * @return array<string,array<string,string>>
     */
    public static function allPacks(): array
    {
        return self::packs();
    }

    /** For tests and previews only. Pass null to go back to the site setting. */
    public static function override(?string $style): void
    {
        self::$override = $style;
    }

    /**
     * For tests and previews only: the Creator button as ['text' => ..., 'url' => ...], null for
     * "no button set", or false to go back to the site setting.
     *
     * @param array{text:string,url:string}|null|false $cta
     */
    public static function overrideCta($cta): void
    {
        self::$ctaOverride = $cta;
    }

    /**
     * The small "opens in a new tab" mark for a link that leaves the report: an icon, and the same
     * thing in words for screen readers. Escaping-free markup, safe to place inside a link.
     */
    public static function newTabMark(): string
    {
        return '<svg class="pwr-ext" viewBox="0 0 16 16" width="12" height="12" aria-hidden="true" focusable="false"><path d="M9 2h5v5M14 2 7.5 8.5M12 9.5V13a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h3.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="sr-only"> (opens in a new tab)</span>';
    }
}
