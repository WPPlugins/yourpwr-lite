<?php

namespace YourPWR\Assessment;

use YourPWR\Assessment\VisibilityEvaluator;

if (!defined('ABSPATH')) {
    exit;
}

class QuizController
{
    private array $pages;
    private array $profileFields;
    private array $questions;

public function __construct(private AssessmentLoader $loader)
{
    $this->pages = $loader->quizFlow()['pages'] ?? [];
    $this->profileFields = $loader->profileFields()['fields'] ?? [];
    $this->questions = $loader->questions();
}
    /**
     * Return all quiz pages.
     */
    public function pages(): array
    {
        return $this->pages;
    }

    /**
     * Return the first page in the quiz flow.
     */
    public function firstPage(): ?array
    {
        return $this->pages[0] ?? null;
    }

    /**
     * Find a page by its ID.
     */
    public function page(string $pageId): ?array
    {
        foreach ($this->pages as $page) {
            if (($page['id'] ?? '') === $pageId) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Return a page with all profile/question references expanded.
     */
public function pageComponents(string $pageId, array $answers = []): array
{
    $page = $this->page($pageId);

    if (!$page) {
        return [];
    }

    $components = [];

    // Dynamic profile page
    if (($page['source'] ?? '') === 'profile-fields.json') {

        foreach ($this->profileFields as $field) {
            // A field can belong on another page ("page": "NUTRITION"), or be
            // kept as a stored answer that is filled in from another field
            // ("hidden": true). Neither is shown on About You.
            if (!empty($field['hidden']) || (isset($field['page']) && $field['page'] !== $pageId)) {
                continue;
            }

            $components[] = [
                'type'  => 'profile',
                'field' => $field
            ];
        }

        $page['components'] = $components;
        return $page;
    }

// Dynamic questions page
if (($page['source'] ?? '') === 'questions.json') {

    $page['components'] = [];

    // Ids of every question that will appear on this page, so we can
    // tell a same-page conditional (its parent question's input is
    // present in the DOM and toggled live by JS) apart from a
    // cross-page one (the parent, e.g. a profile field or a question
    // from an earlier section, isn't rendered here at all, so it
    // must be filtered out server-side using the stored answer).
    $pageQuestionIds = [];

    foreach ($this->questions as $question) {
        if (($question['page'] ?? '') === $pageId) {
            $pageQuestionIds[] = $question['id'];
        }
    }

    foreach ($this->questions as $question) {

        if (($question['page'] ?? '') !== $pageId) {
            continue;
        }

        $visibleIf = $question['visible_if'] ?? null;

        if ($visibleIf && !in_array($visibleIf['question'] ?? null, $pageQuestionIds, true)) {

            if (!VisibilityEvaluator::isVisible($question, $answers)) {
                continue;
            }

            // The visibility call above is the ONLY evaluation a
            // cross-page conditional ever gets — its parent question's
            // input isn't rendered on this page, so there's no live DOM
            // element for QuestionRenderer's client-side
            // .conditional/updateConditionalQuestions() machinery
            // (engine/assets/js/pwb.js) to find and match against. That
            // machinery is built for a same-page parent only: it looks
            // up `input[name="{parentId}"]:checked` on the CURRENT page
            // and defaults to hidden when it finds nothing, which is
            // exactly what happened here — a question the check above
            // just confirmed SHOULD show stayed permanently
            // `display:none` because QuestionRenderer::renderQuestion()
            // still saw a `visible_if` and wrapped it in that
            // JS-gated div regardless. Found 26 Sep 2026, from Simon's
            // bug report: LIF002 (the biological-sex-gated menopause
            // question, page MEDICAL, `visible_if` on PF006 from the
            // earlier PROFILE page) never appearing for a female
            // respondent, despite PF006 correctly holding "female" in
            // the session. Stripping visible_if here means the renderer
            // treats it as a plain, unconditional question — correct,
            // since nothing on this page can or should re-evaluate a
            // decision already made against an answer that was locked in
            // on an earlier page.
            unset($question['visible_if']);
        }

        $page['components'][] = [
            'type'     => 'question',
            'question' => $question
        ];
    }

    // Profile fields that belong on this page (e.g. the way-of-eating choice
    // on Nutrition & Digestion) come after its questions.
    foreach ($this->profileFields as $field) {
        if (($field['page'] ?? null) === $pageId && empty($field['hidden'])) {
            $page['components'][] = [
                'type'  => 'profile',
                'field' => $field
            ];
        }
    }

    return $page;
}

    // Static component pages (welcome, results etc.)
    foreach ($page['components'] ?? [] as $component) {

        switch ($component['type']) {

            case 'profile':

                $components[] = [
                    'type'  => 'profile',
                    'field' => $this->findProfileField($component['field'])
                ];
                break;

            case 'question':

                $components[] = [
                    'type'     => 'question',
                    'question' => $this->findQuestion($component['question'])
                ];
                break;

            default:

                $components[] = $component;
        }
    }

    $page['components'] = $components;

    return $page;
}
    /**
     * Locate a profile field by ID.
     */
    private function findProfileField(string $id): ?array
    {
        foreach ($this->profileFields as $field) {
            if (($field['id'] ?? '') === $id) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Locate a question by ID.
     */
    private function findQuestion(string $id): ?array
    {
        foreach ($this->questions as $question) {
            if (($question['id'] ?? '') === $id) {
                return $question;
            }
        }

        return null;
    }
    
/**
 * Return the next page ID in the quiz flow.
 */
public function nextPageId(string $currentPageId): ?string
{
    foreach ($this->pages as $index => $page) {

        if ($page['id'] === $currentPageId) {
            return $this->pages[$index + 1]['id'] ?? null;
        }
    }

    return null;
}

/**
 * Return the previous page ID.
 */
public function previousPageId(string $currentPageId): ?string
{
    foreach ($this->pages as $index => $page) {

        if ($page['id'] === $currentPageId) {
            return $this->pages[$index - 1]['id'] ?? null;
        }
    }

    return null;
}

/**
 * Return the complete ordered page sequence.
 */
public function pageSequence(): array
{
    return array_column($this->pages, 'id');
}

}