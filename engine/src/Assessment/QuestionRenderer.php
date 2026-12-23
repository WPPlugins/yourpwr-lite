<?php

namespace YourPWR\Assessment;

use YourPWR\Recommendation\HiddenDietTags;
use YourPWR\Reports\Components\ExplainerPopover;

if (!defined('ABSPATH')) {
    exit;
}

class QuestionRenderer
{

/**
 * Return the raw inline-SVG path/shape markup for a named icon.
 * Shared by renderSectionIcon() (report page) and renderIcon()
 * (welcome page / section headers) so both draw the same artwork.
 */
private function iconPaths(string $icon): string
{
    return match ($icon) {

       'user-round' => '
<circle cx="24" cy="16" r="6"/>
<path d="M12 36c2-7 22-7 24 0"/>',

        'zap' => '
        <path d="M26 10L15 26h8l-1 12 11-16h-8z"/>',

        'leaf' => '
        <path d="M16 30c4-8 12-12 16-10-2 8-8 14-16 10z"/>
        <path d="M20 28c2 0 6-4 8-8" stroke="white" stroke-width="1.5" fill="none"/>',

        'trees' => '
        <circle cx="24" cy="16" r="5"/>
        <circle cx="17" cy="23" r="4"/>
        <circle cx="31" cy="23" r="4"/>
        <circle cx="21" cy="30" r="4"/>
        <circle cx="28" cy="30" r="4"/>
        <rect x="23" y="14" width="2" height="18"/>',

        'mountain' => '
        <path d="M12 32L24 14l12 18z"/>',

        'moon' => '
        <path d="M29 12a11 11 0 1 0 7 20A13 13 0 1 1 29 12z"/>',

        'tree' => '
        <circle cx="24" cy="14" r="5"/>
        <circle cx="17" cy="20" r="5"/>
        <circle cx="31" cy="20" r="5"/>
        <circle cx="20" cy="28" r="5"/>
        <circle cx="28" cy="28" r="5"/>
        <rect x="23" y="18" width="2" height="16"/>',

        'heart-pulse' => '
        <path d="M24 34s-9-5-9-12a5 5 0 0 1 9-3 5 5 0 0 1 9 3c0 7-9 12-9 12z"/>
        <path d="M20 22h8M24 18v8" stroke="white" stroke-width="1.5" fill="none"/>',

        'flag-check' => '
        <rect x="14" y="10" width="2" height="28"/>
        <path d="M16 12c6-4 10 2 16-2v14c-6 4-10-2-16 2z"/>
        <path d="M20 20l2.5 2.5L27 18" stroke="white" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"/>',

        default => '
        <circle cx="24" cy="24" r="8"/>'
    };
}

/**
 * Bare inline-SVG markup for a named icon, sized for the welcome
 * page icon and section-header icon containers (.section-icon-svg).
 */
public function renderIcon(string $icon): string
{
    $paths = $this->iconPaths($icon);

    return "<svg viewBox='0 0 48 48' class='section-icon-svg'><g fill='currentColor'>{$paths}</g></svg>";
}

public function render(array $page, array $answers = [], array $errors = [],array $reviewData = []): string
{
    $pageId   = $this->e($page['id'] ?? '');
    $title    = $this->e($page['title'] ?? '');
    $subtitle = $this->e($page['subtitle'] ?? '');
    $icon     = $this->e($page['icon'] ?? 'circle');
    $section = $page['section'] ?? '';
    $total   = $page['total_sections'] ?? 7;

    $html = "<section class='pwb-page' id='{$pageId}'>";

    switch ($page['type'] ?? '') {

case 'profile':

    $html .= "<div class='section-header'>";
    $html .= $this->renderJourneyNav($page, $reviewData, $answers);

    $html .= "
        <div class='section-meta'>

            <div class='section-meta-left'>
                <span class='section-badge'>Section {$section} of {$total}</span>
            </div>

            <div class='theme-picker'>
                <span class='theme-label'>Theme</span>

                <div class='theme-options'>
<button class='theme-dot green' data-theme='green' type='button'></button>
<button class='theme-dot ocean' data-theme='ocean' type='button'></button>
<button class='theme-dot lavender' data-theme='lavender' type='button'></button>
<button class='theme-dot amber' data-theme='amber' type='button'></button>
                </div>
            </div>

        </div>

        <div class='section-intro'>

            <div class='section-icon'>
                {$this->renderIcon($icon)}
            </div>

            <div class='section-text'>
                <h1>{$title}</h1>
                <p class='section-subtitle'>{$subtitle}</p>
            </div>

        </div>

    </div>";
    break;

case 'questions':

    $html .= "<div class='section-header'>";
    $html .= $this->renderJourneyNav($page, $reviewData, $answers);

    $html .= "
        <div class='section-meta'>
            <span class='section-badge'>Section {$section} of {$total}</span>
        </div>

        <div class='section-intro'>

            <div class='section-icon'>
                {$this->renderIcon($icon)}
            </div>

            <div class='section-text'>
                <h1>{$title}</h1>
                <p class='section-subtitle'>{$subtitle}</p>
            </div>

        </div>

    </div>";
    break;
case 'welcome':

    $html .= "
    <div class='welcome-card'>
    ";

    if ($title !== '') {
        $html .= "<h1>{$title}</h1>";
    }

    if ($subtitle !== '') {
        $html .= "<p class='subtitle'>{$subtitle}</p>";
    }
    $html .= "</div>";

    break;

case 'finish':

            $html .= "<div class='section-header'>";
            $html .= $this->renderJourneyNav($page, $reviewData, $answers);

            if ($title !== '') {
                $html .= "<h1>{$title}</h1>";
            }

            if ($subtitle !== '') {
                $html .= "<p class='subtitle'>{$subtitle}</p>";
            }

            $html .= "</div>";
            break;
    }

 // Short fields marked "width": "half" sit two to a row (first name and
 // last name, and so on); below about 520px they stack again. A run of
 // half-width fields is wrapped in one row.
 $halfRow = '';

 foreach ($page['components'] ?? [] as $component) {
    $isHalf = ($component['type'] ?? '') === 'profile'
        && (($component['field']['width'] ?? '') === 'half');

    $rendered = $this->renderComponent(
        $component,
        $answers,
        $errors,
        $reviewData
    );

    if ($isHalf) {
        $halfRow .= $rendered;
        continue;
    }

    if ($halfRow !== '') {
        $html .= "<div class='field-row'>{$halfRow}</div>";
        $halfRow = '';
    }

    $html .= $rendered;
}

 if ($halfRow !== '') {
    $html .= "<div class='field-row'>{$halfRow}</div>";
 }

    $html .= "</section>";

    return $html;
}

    private function renderComponent(
    array $component,
    array $answers,
    array $errors,
    array $reviewData = []
): string
    {
        return match ($component['type']) {

            'heading' =>
                "<h2>" . $this->e($component['text']) . "</h2>",

            'paragraph' =>
                "<p>" . $this->e($component['text']) . "</p>",

            'profile' =>
                $this->renderProfileField(
                    $component['field'],
                    $answers[$component['field']['id']] ?? null,
                    $errors[$component['field']['id']] ?? null
                ),

		'question' =>
    $this->renderQuestion(
        $component['question'],
        $answers,
        $errors
    ),
'review' => $this->renderReview(
    $reviewData['profile'] ?? [],
    $reviewData['answers'] ?? [],
    $reviewData
),
            default => ''
        };
    }

    private function renderProfileField(?array $field, mixed $value = null, ?array $error = null): string
    {
        if (!$field) {
            return '';
        }

        $id          = $field['id'];
        $label       = $this->e($field['label']);
        $required    = !empty($field['required']) ? 'required' : '';
        $star        = !empty($field['required']) ? ' *' : '';
        $placeholder = $this->e($field['placeholder'] ?? '');

        $invalid = $error ? ' invalid' : '';

        // A field with an error says so to screen readers: the input is marked
        // invalid and points at the message, which is announced when it appears.
        $aria = $error ? " aria-invalid='true' aria-describedby='{$id}-error'" : '';

        $html = "<div class='field'>";
        // A single tick-box carries its own text, so a separate heading
        // above it would just repeat the same sentence twice.
        if ($field['type'] !== 'checkbox') {
            $html .= "<label for='{$id}'>{$label}{$star}</label>";
        }

        switch ($field['type']) {

            case 'text':
            case 'email':
            case 'tel':

                $val = $this->e((string)($value ?? ''));

                $html .= "<input class='{$invalid}' type='{$field['type']}' id='{$id}' name='{$id}' value='{$val}' placeholder='{$placeholder}' {$required}{$aria}>";

                break;

            case 'year':

                $val = $this->e((string)($value ?? ''));

                $min = $field['min'] ?? 1900;
                $max = $field['max'] ?? gmdate('Y');

                $html .= "<input class='{$invalid}' type='number' id='{$id}' name='{$id}' value='{$val}' min='{$min}' max='{$max}' {$required}{$aria}>";

                break;

            case 'single_select':

                // Falls back to the field's own 'default' (see
                // profile-fields.json — added 29 Sep 2026 for PF021's new
                // "Keep it super simple" option, Simon's call: pre-select
                // it so a visitor has to actively choose something else)
                // only when nothing has been answered yet. Once a value
                // has actually been submitted for this field — even if
                // it's the same as the default — $value carries that real
                // answer and wins, so this only pre-selects a first look
                // at the question, never overrides a genuine choice.
                $effectiveValue = $value ?? ($field['default'] ?? null);

                foreach ($field['options'] ?? [] as $option) {

                    if ($this->isHiddenDietOption($field, $option)) {
                        continue;
                    }

                    $checked = ($effectiveValue === $option['value']) ? 'checked' : '';

                    $html .= "
                    <label class='radio'>
                        <input type='radio'
                               name='{$id}'
                               value='{$this->e($option['value'])}'
                               {$checked}
                               {$required}>
                        {$this->e($option['label'])}
                    </label>";
                }

                break;

            case 'multi_select':

                $selected = is_array($value) ? $value : [];

                foreach ($field['options'] ?? [] as $option) {

                    if ($this->isHiddenDietOption($field, $option)) {
                        continue;
                    }

                    $checked = in_array($option['value'], $selected, true)
                        ? 'checked'
                        : '';

$html .= "
<label class='checkbox'>
    <input
        type='checkbox'
        name='{$id}[]'
        value='{$this->e($option['value'])}'
        {$checked}>
    {$this->e($option['label'])}
</label>";
                }

                if (!empty($field['helper'])) {
                    $html .= "<p class='helper'>" . $this->e($field['helper']) . "</p>";
                }

                // A field can opt into a shared "What does this mean?"
                // explainer by name (see ExplainerPopover) — currently
                // only PF020 (dietary preferences) uses this, to explain
                // how a selection here actually removes foods later on.
                if (($field['explainer'] ?? null) === 'food-exclusions') {
                    $html .= ExplainerPopover::foodExclusions('profile-' . $id);
                }

                break;

            case 'checkbox':

                $checked = ((string)$value === '1') ? 'checked' : '';

                // A tick-box may carry markup built by the plugin (a link to
                // the privacy policy); it is never taken from visitor input.
                if (isset($field['label_html']) && is_string($field['label_html']) && $field['label_html'] !== '') {
                    $label = $field['label_html'];
                }

                $html .= "
                <label class='checkbox'>
                    <input type='checkbox'
                           id='{$id}'
                           name='{$id}'
                           value='1'
                           {$checked}
                           {$required}{$aria}>
                    <span>{$label}{$star}</span>
                </label>";

                break;
        }

        if ($error) {
            $html .= "<div class='field-error' id='{$id}-error' role='alert'>{$this->e($error['message'])}</div>";
        }

        $html .= "</div>";

        return $html;
    }

/**
 * Render an assessment question.
 */
private function renderQuestion(
    ?array $question,
    array $answers = [],
    array $errors = []
): string
{
    if (!$question) {
        return '';
    }

$id     = $question['id'];
$title  = $this->e($question['question']);
$answer = $answers[$id] ?? null;

$visibleIf = $question['visible_if'] ?? null;

$html = '';

if ($visibleIf) {

    $depends  = $visibleIf['question'];
    $operator = $visibleIf['operator'] ?? 'equals';
    $value    = htmlspecialchars((string)$visibleIf['value'], ENT_QUOTES);

$html .= "
<div class='conditional'
     data-question='{$depends}'
     data-operator='{$operator}'
     data-value='{$this->e($visibleIf['value'])}'>";
}

$exclusive = !empty($question['exclusive_none'])
    ? " data-exclusive-none='true'"
    : '';

$questionHasError = isset($errors[$id]) && ($question['answer_type'] ?? '') !== 'frequency_3'
    && ($question['answer_type'] ?? '') !== 'frequency_4'
    && ($question['answer_type'] ?? '') !== 'frequency_5'
    && ($question['answer_type'] ?? '') !== 'quality_5';

$questionClass = 'question' . ($questionHasError ? ' has-error' : '');
$questionRequired = !empty($question['required']) ? " data-required='1' data-question-type='{$this->e($question['answer_type'] ?? '')}'" : '';

$html .= "<div class='{$questionClass}'{$exclusive}{$questionRequired}>";

$html .= "<div class='question-title-row'>";
$html .= "<h3>{$title}</h3>";

// Small "why are we asking this" info icon — Simon's idea (21 Sep 2026),
// only added to questions that were actually likely to prompt that
// reaction (something that doesn't obviously read as a nutrition/
// wellness question, or feels a little personal to be asked outright).
// Deliberately hand-picked per question via questions.json's optional
// 'why_we_ask' field rather than shown on every question — see
// ExplainerPopover for the same "content lives with the thing it
// explains, shown behind a click rather than forced onto everyone"
// approach already used for dietary-preference exclusions.
if (!empty($question['why_we_ask'])) {
    $html .= "
        <details class='why-we-ask'>
            <summary class='why-we-ask-icon' aria-label='Why are we asking this?'>ⓘ</summary>
            <div class='why-we-ask-body'>" . $this->e($question['why_we_ask']) . "</div>
        </details>";
}

$html .= "</div>";

    $labels = $question['answer_options'] ?? [];
    $values = $question['stored_values'] ?? [];

switch ($question['answer_type']) {

    case 'radio':
    case 'single_select':

        foreach ($labels as $index => $label) {

            $value = (string)($values[$index] ?? $label);
            $checked = ((string)$answer === $value) ? 'checked' : '';

            $html .= "
                <label class='radio'>
                    <input
                        type='radio'
                        name='{$id}'
                        value='{$this->e($value)}'
                        {$checked}>
                    {$this->e($label)}
                </label>";
        }

        break;

    case 'multi_select':

        $selected = is_array($answer)
            ? array_map('strval', $answer)
            : [];

        foreach ($labels as $index => $label) {

            $value = (string)($values[$index] ?? $label);
            $isNone = ($value === "none") ? " data-none-option" : "";
            $checked = in_array($value, $selected, true)
                ? 'checked'
                : '';

            $html .= "
                <label class='checkbox'>
                    <input
                        type='checkbox'
                        name='{$id}[]'
                        value='{$this->e($value)}'
                        {$checked}
                        {$isNone}>
                    {$this->e($label)}
                </label>";
        }

        break;
        
case 'frequency_3':
case 'frequency_4':
case 'frequency_5':
case 'quality_5':

    // Find selected position from stored value
$isUnset = ($answer === null || $answer === '');

$selectedIndex = 0;

if (!$isUnset) {
    foreach ($values as $i => $stored) {
        if ((string)$stored === (string)$answer) {
            $selectedIndex = $i;
            break;
        }
    }
}

    $jsonValues = htmlspecialchars(
        json_encode($values),
        ENT_QUOTES,
        'UTF-8'
    );

    $jsonLabels = htmlspecialchars(
    json_encode($labels),
    ENT_QUOTES,
    'UTF-8'
	);

$isRequired = !empty($question['required']);
$hasError   = isset($errors[$id]);
$sliderQuestionClass = 'slider-question' . ($hasError ? ' has-error' : '');

$html .= "<div class='{$sliderQuestionClass}' data-question-id='{$id}' data-required='" . ($isRequired ? '1' : '0') . "' data-values='{$jsonValues}' data-option-labels='{$jsonLabels}'>";

$html .= "<div class='slider-current" . ($isUnset ? " is-unset" : "") . "'>"
    . ($isUnset ? "Tap or drag to answer" : $this->e($labels[$selectedIndex]))
    . "</div>";

$html .= "
    <input
        class='likert-slider ".($isUnset ? "is-unset" : "")."'
        type='range'
        min='0'
        max='" . (count($labels) - 1) . "'
        step='1'
        value='{$selectedIndex}'>

    <input
        type='hidden'
        name='{$id}'
        value='" . ($isUnset ? "" : $values[$selectedIndex]) . "'>

    <div class='slider-ends'>
        <span>{$this->e($labels[0])}</span>
        <span>{$this->e(end($labels))}</span>
    </div>";

if ($hasError) {
    $html .= "<div class='field-error'>" . $this->e($errors[$id]['message']) . "</div>";
}

$html .= "</div>";


        break;
}

if ($questionHasError) {
    $html .= "<div class='field-error'>" . $this->e($errors[$id]['message']) . "</div>";
}

if (!empty($question['follow_up'])) {

    $fu = $question['follow_up'];

    $operator = $fu['show_if']['operator'];
    $value    = htmlspecialchars((string)$fu['show_if']['value'], ENT_QUOTES);

    $required = !empty($fu['required']) ? 'required' : '';

    $html .= "
        <div class='follow-up'
             data-parent='{$id}'
             data-operator='{$operator}'
             data-value='{$value}'>

            <label for='{$fu['id']}'>{$fu['label']}</label>";

    if (!empty($fu['helper'])) {
        $html .= "<p class='helper'>" . $this->e($fu['helper']) . "</p>";
    }

    $html .= "
<textarea
    id='{$fu['id']}'
    name='{$fu['id']}'
    rows='3'
    {$required}>"
    . htmlspecialchars((string)($answers[$fu['id']] ?? ''), ENT_QUOTES)
. "</textarea>";

if (isset($errors[$fu['id']])) {
    $html .= "<div class='field-error'>"
        . $this->e($errors[$fu['id']]['message'])
        . "</div>";
}

$html .= "</div>";
}

$html .= "</div>"; // closes .question

if ($visibleIf) {
    $html .= "</div>"; // closes .conditional
}

    return $html;
}

/**
 * Canonical ordered list of the quiz's real sections (excludes the
 * welcome and finish/review pages), shared by the review page and
 * the in-progress journey nav so both stay in sync.
 */
private function sectionDefinitions(): array
{
    return [
    ['id'=>'profile',   'page'=>'PROFILE',   'title'=>'About You',            'icon'=>'user-round',  'colour'=>'green'],
    ['id'=>'energy',    'page'=>'ENERGY',    'title'=>'Energy & Foundations', 'icon'=>'zap',         'colour'=>'lime'],
    ['id'=>'nutrition', 'page'=>'NUTRITION', 'title'=>'Nutrition',            'icon'=>'leaf',        'colour'=>'gold'],
    ['id'=>'mind',      'page'=>'MIND',      'title'=>'Mind',                 'icon'=>'trees',       'colour'=>'teal'],
    ['id'=>'body',      'page'=>'BODY',      'title'=>'Body',                 'icon'=>'mountain',    'colour'=>'indigo'],
    ['id'=>'sleep',     'page'=>'SLEEP',     'title'=>'Sleep',                'icon'=>'moon',        'colour'=>'violet'],
    ['id'=>'lifestyle', 'page'=>'LIFESTYLE', 'title'=>'Lifestyle',            'icon'=>'tree',        'colour'=>'brown'],
    ['id'=>'medical',   'page'=>'MEDICAL',   'title'=>'Medical',              'icon'=>'heart-pulse', 'colour'=>'rose'],
    ];
}

/**
 * The sections the quiz actually has, in the quiz's own page order: the
 * canonical list above filtered to the pages present, with a page's own
 * "nav_title" and icon where it sets one. With no pages given (or all eight
 * present in the usual order) this is the canonical list.
 *
 * @param list<array<string, mixed>> $pages
 * @return list<array<string, string>>
 */
private function sectionsPresent(array $pages): array
{
    $byPage = [];

    foreach ($this->sectionDefinitions() as $section) {
        $byPage[$section['page']] = $section;
    }

    if ($pages === []) {
        return array_values($byPage);
    }

    $found = [];

    foreach ($pages as $page) {
        $id = (string) ($page['id'] ?? '');

        if (!isset($byPage[$id])) {
            continue;
        }

        $section = $byPage[$id];

        if (!empty($page['nav_title'])) {
            $section['title'] = (string) $page['nav_title'];
        }

        if (!empty($page['icon'])) {
            $section['icon'] = (string) $page['icon'];
        }

        $found[] = $section;
    }

    return $found === [] ? array_values($byPage) : $found;
}

/**
 * Horizontal step nav shown at the top of every profile/question
 * page: one clickable icon node per section, showing completion
 * state and how many required questions remain on that page.
 */
private function renderJourneyNav(array $currentPage, array $reviewData, array $answers): string
{
    $pages    = $reviewData['pages'] ?? [];
    $profile  = $reviewData['profile'] ?? [];

    // A shorter quiz (a taster) has only some of the sections: show the ones
    // it has, in its own order, under its own names. The full quiz has all
    // eight, so it reads exactly as before.
    $sections = $this->sectionsPresent($pages);
    $finishTitle = 'Review & Finish';

    foreach ($pages as $page) {
        if (($page['id'] ?? '') === 'FINISH' && !empty($page['nav_title'])) {
            $finishTitle = (string) $page['nav_title'];
        }
    }

    $finishLabel = $this->e($finishTitle);

    $currentPageId = $currentPage['id'] ?? '';

    // The review/finish step is always reachable as a final node,
    // even though it isn't one of the scored sections.
    $totalStops = count($sections) + 1;
    $lastIndex  = max(1, $totalStops - 1);

    $currentIndex = $lastIndex; // defaults to the finish node's position

    foreach ($sections as $i => $section) {
        if ($section['page'] === $currentPageId) {
            $currentIndex = $i;
            break;
        }
    }

    $fillPercent = ($currentIndex / $lastIndex) * 100;

    $html = "<div class='journey-nav'>";
    $html .= "<div class='journey-track'></div>";
    $html .= "<div class='journey-track-fill' style='width:{$fillPercent}%'></div>";
    $html .= "<div class='journey-nodes'>";

    foreach ($sections as $i => $section) {

        $summary = $this->calculateSectionProgress(
            $section['page'],
            $pages,
            $answers,
            $profile
        );

        $remaining = max(0, $summary['total'] - $summary['answered']);
        $isCurrent = $section['page'] === $currentPageId;
        $isComplete = $summary['total'] > 0 && $remaining === 0;

        $stateClass = $isCurrent ? 'current' : ($isComplete ? 'complete' : 'upcoming');

        $badge = '';

        if ($isComplete) {
            $badge = "<span class='journey-badge journey-badge-complete'>&#10003;</span>";
        } elseif ($remaining > 0) {
            $badge = "<span class='journey-badge journey-badge-remaining'>{$remaining}</span>";
        }

        $label = $this->e($section['title']);

        $html .= "
            <a class='journey-node {$stateClass}' href='?yourpwr_step={$section['page']}' title='{$label}'>
                <span class='journey-icon-circle'>
                    {$this->renderIcon($section['icon'])}
                    {$badge}
                </span>
                <span class='journey-node-label'>{$label}</span>
            </a>";
    }

    // Final "Review & Finish" node — always clickable, badged with
    // the total questions still remaining across the whole assessment.
    $grand = $this->calculateGrandProgress($sections, $pages, $answers, $profile);
    $grandTotal = $grand['total'];
    $grandRemaining = max(0, $grand['total'] - $grand['answered']);
    $isFinishCurrent = $currentPageId === 'FINISH';
    $isFinishComplete = $grandTotal > 0 && $grandRemaining === 0;

    $finishClass = $isFinishCurrent ? 'current' : ($isFinishComplete ? 'complete' : 'upcoming');

    $finishBadge = '';

    if ($isFinishComplete) {
        $finishBadge = "<span class='journey-badge journey-badge-complete'>&#10003;</span>";
    } elseif ($grandRemaining > 0) {
        $finishBadge = "<span class='journey-badge journey-badge-remaining'>{$grandRemaining}</span>";
    }

    $html .= "
        <a class='journey-node journey-node-finish {$finishClass}' href='?yourpwr_step=FINISH' title='{$finishLabel}'>
            <span class='journey-icon-circle'>
                {$this->renderIcon('flag-check')}
                {$finishBadge}
            </span>
            <span class='journey-node-label'>{$finishLabel}</span>
        </a>";

    $html .= "</div></div>";

    return $html;
}

private function renderReview(
    array $profile,
    array $answers,
    array $reviewData
): string

{

$sections = $this->sectionDefinitions();

$grand = $this->calculateGrandProgress($sections, $reviewData['pages'], $answers, $reviewData['profile']);
$grandRemaining = max(0, $grand['total'] - $grand['answered']);

if ($grandRemaining > 0) {

    $plural = $grandRemaining === 1 ? 'question' : 'questions';

    $headerIcon = "!";
    $headerTitle = "Assessment In Progress";
    $headerSubtitle = "{$grandRemaining} required {$plural} still need answering before your Personal Wellness Report can be generated.";

} else {

    $headerIcon = "&#10003;";
    $headerTitle = "Assessment Complete";
    $headerSubtitle = "Review your answers before generating your Personal Wellness Report.";
}

    $html = "
    <div class='review-header'>
        <div class='review-success" . ($grandRemaining > 0 ? " review-success-incomplete" : "") . "'>
            {$headerIcon}
        </div>

        <div>
            <h2>{$headerTitle}</h2>
            <p>{$headerSubtitle}</p>

            <div class='review-tip'>
                Expand a section to review or edit your answers.
            </div>
        </div>
    </div>

    <div class='review-list'>";

    foreach ($sections as $i => $section) {

    $editPage = match ($section['id']) {
    'profile'   => 'PROFILE',
    'energy'    => 'ENERGY',
    'nutrition' => 'NUTRITION',
    'mind'      => 'MIND',
    'body'      => 'BODY',
    'sleep'     => 'SLEEP',
    'lifestyle' => 'LIFESTYLE',
    'medical'   => 'MEDICAL',
    default     => 'PROFILE',
};

        $open = "";

$summary = $this->calculateSectionProgress(
    $section['page'],
    $reviewData['pages'],
    $answers,
    $reviewData['profile']
);

$countText = "{$summary['answered']} / {$summary['total']}";
$countClass = $summary['status'];
        
        $reviewContent = '';

if ($section['id'] === 'profile') {
    foreach ($reviewData['pages'] as $page) {
        if (($page['id'] ?? '') === 'PROFILE') {
            $reviewContent = $this->renderPageAnswers($page, $answers);
            break;
        }
    }
}

$pageId = $page['id'];

$missing = max(0, $summary['total'] - $summary['answered']);

$statusBadge = $missing === 0
    ? "<span class='review-status review-status-complete'>Complete</span>"
    : "<span class='review-status review-status-missing'>{$missing} missing</span>";

$html .= "
<div class='review-section{$open}' data-review='{$section['id']}'>

    <button type='button' class='review-summary'>

        <div class='review-left'>

            {$this->renderSectionIcon($section['icon'], $section['colour'])}

            <div>
                <h3>{$section['title']}</h3>

                <div class='review-tip'>
                    <i class='icon-chevrons-down'></i>
                    <span>Expand a section to review or edit your answers.</span>
                </div>
            </div>

        </div>

<div class='review-right'>
    ".$statusBadge."
    <span class='review-count {$countClass}'>{$countText}</span>
<span class='review-chevron'>▾</span>
</div>

    </button>

    <div class='review-content'>
        {$reviewContent}
        <a class='review-edit' href='?yourpwr_step={$editPage}'>Edit this section</a>
    </div>

</div>";

    }

    if ($grandRemaining > 0) {

        $questionWord = $grandRemaining === 1 ? 'question' : 'questions';

        $html .= "
        </div>

        <button type='button' class='next disabled' disabled title='Complete every section before generating your report'>
        Generate My Wellness Report</button>

        <p class='review-generate-note'>
            {$grandRemaining} required {$questionWord} still need answering above.
        </p>";

    } else {

        $html .= "
        </div>

        <a class='next' href='generate/' target='_blank'>
        Generate My Wellness Report</a>";
    }

    return $html;
}

    /**
     * True for an option of the dietary-preferences question (the one that carries the food-exclusions
     * explainer) whose tag is hidden for the moment. Only the choice is hidden: labels are still looked up
     * for answers already saved (see HiddenDietTags).
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $option
     */
    private function isHiddenDietOption(array $field, array $option): bool
    {
        return ($field['explainer'] ?? null) === 'food-exclusions'
            && HiddenDietTags::isHidden((string) ($option['value'] ?? ''));
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
    

private function renderPageAnswers(array $page, array $answers): string
{
    $html = '';

    foreach ($page['components'] ?? [] as $component) {

        if (($component['type'] ?? '') !== 'profile') {
            continue;
        }

        $field = $component['field'] ?? [];
        $id    = $field['id'] ?? '';

        if ($id === '' || !isset($answers[$id])) {
            continue;
        }

        $label = $field['label'] ?? '';
        $type  = $field['type'] ?? '';
        $value = $answers[$id];

        // Checkbox
        if ($type === 'checkbox') {
            $value = ((string)$value === '1') ? 'Yes' : 'No';
        }

        // Multi-select
        elseif ($type === 'multi_select') {

            $labels = [];

            foreach ($field['options'] ?? [] as $option) {
                if (in_array($option['value'], (array)$value, true)) {
                    $labels[] = $option['label'];
                }
            }

            $value = implode(', ', $labels);
        }

        // Single select
        elseif ($type === 'single_select') {

            foreach ($field['options'] ?? [] as $option) {
                if (($option['value'] ?? '') === $value) {
                    $value = $option['label'];
                    break;
                }
            }
        }

$optionalBadge = empty($field['required'])
    ? "<span class='review-optional'>Optional</span>"
    : "";

$displayValue = trim((string)$value) !== ''
    ? $this->e((string)$value)
    : "<em>Not provided</em>";

$html .= "
<div class='review-answer'>
    <div class='review-answer-label'>
        <strong>{$this->e($label)}</strong>
        {$optionalBadge}
    </div>
    <span>{$displayValue}</span>
</div>";

    }

    return $html;
}

private function renderSectionIcon(string $icon, string $colour): string
{
    $svg = $this->iconPaths($icon);

    return "
    <div class='review-icon review-{$colour}'>
        <svg viewBox='0 0 48 48' class='review-icon-svg'>
            <g fill='currentColor'>
                {$svg}
            </g>
        </svg>
    </div>";
}

private function isQuestionVisible(array $question, array $answers): bool
{
    if (empty($question['visible_if'])) {
        return true;
    }

    $rule = $question['visible_if'];
    $answer = $answers[$rule['question']] ?? null;

    switch ($rule['operator']) {

        case 'equals':
            return (string)$answer === (string)$rule['value'];

        case 'not_equals':
            return (string)$answer !== (string)$rule['value'];

        case 'contains':
            return is_array($answer) && in_array($rule['value'], $answer);
        case 'not_contains':
            return !is_array($answer) || !in_array($rule['value'], $answer, true);

        default:
            return true;
    }
}

/**
 * Sum answered/total required questions across every real section,
 * used both by the journey nav's finish node and to decide whether
 * the "Generate My Wellness Report" button should be enabled.
 */
private function calculateGrandProgress(array $sections, array $pages, array $answers, array $profile): array
{
    $answered = 0;
    $total    = 0;

    foreach ($sections as $section) {

        $summary = $this->calculateSectionProgress(
            $section['page'],
            $pages,
            $answers,
            $profile
        );

        $answered += $summary['answered'];
        $total    += $summary['total'];
    }

    return ['answered' => $answered, 'total' => $total];
}

private function calculateSectionProgress(
    string $pageId,
    array $pages,
    array $answers,
    array $profile
): array
{

    $page = null;

    foreach ($pages as $candidate) {
        if (($candidate['id'] ?? '') === $pageId) {
            $page = $candidate;
            break;
        }
    }

    if (!$page) {
        return [
            'answered' => 0,
            'total'    => 0,
            'status'   => 'missing'
        ];
    }

    $answered = 0;
    $total = 0;

foreach ($page['components'] ?? [] as $component) {

    $type = $component['type'] ?? '';

    if (!in_array($type, ['question', 'profile'], true)) {
        continue;
    }

if ($type === 'profile') {

    $field = $component['field'] ?? [];
    $lookup = $field['key'] ?? null;
    $required = $field['required'] ?? false;

    if (!$lookup) {
        continue;
    }

    $value = $profile[$lookup] ?? '';


} else {

    $question = $component['question'] ?? [];

    $lookup   = $question['id'] ?? null;
    $required = $question['required'] ?? false;
    if (!$this->isQuestionVisible($question, $answers)) {
    continue;
}

    if (!$lookup) {
        continue;
    }

    $value = $answers[$lookup] ?? null;
}

    if (!$lookup) {
        continue;
    }

if ($required) {

    $total++;

    if (is_array($value)) {
        if (count(array_filter($value, fn($v) => $v !== '' && $v !== null)) > 0) {
            $answered++;
        }
    } elseif (is_bool($value)) {
        if ($value) {
            $answered++;
        }
    } elseif (trim((string)$value) !== '') {
        $answered++;
    }

}


}

    $ratio = $total > 0 ? ($answered / $total) : 0;

    $status = $ratio >= 1
        ? 'complete'
        : ($ratio >= 0.75 ? 'partial' : 'missing');

    return [
        'answered' => $answered,
        'total'    => $total,
        'status'   => $status
    ];
}

// PUT CLASSES etc ABOVE HERE

}