<?php

namespace YourPWR\Assessment;

use YourPWR\Loader\JsonLoader;

if (!defined('ABSPATH')) {
    exit;
}

final class AssessmentLoader
{
    private array $questions = [];
    private array $matrix = [];
    private array $profileFields = [];
    private array $quizFlow = [];
    private array $scoring = [];

    public function __construct(
        private JsonLoader $loader,
        private string $knowledgePath
    ) {}

    public function load(): Assessment
    {
        $this->questions = $this->loader->load(
            $this->knowledgePath . '/assessment/questions.json'
        );

        $this->matrix = $this->loader->load(
            $this->knowledgePath . '/assessment/question-body-system-matrix.json'
        );
        
        $this->profileFields = $this->loader->load(
    		$this->knowledgePath . '/assessment/profile-fields.json'
	);

	$this->quizFlow = $this->loader->load(
    		$this->knowledgePath . '/assessment/quiz-flow.json'
	);

	$this->scoring = $this->loader->load(
		$this->knowledgePath . '/assessment/question-body-system-scoring.json'
	);

        return new Assessment(
            assessment: [
                'version'    => '1.0.0',
                'loaded_at'  => gmdate(DATE_ATOM),
                'questions'  => count($this->questions),
            ],
            answers: [],
            bodySystems: []
        );
    }

    public function questions(): array
    {
        return $this->questions;
    }

    public function matrix(): array
    {
        return $this->matrix;
    }

public function profileFields(): array
{
    return $this->profileFields;
}

/**
 * Drops profile fields by id for this run (the plugin hides the optional
 * "remind me" tick-box when reminders don't apply). Call before building the
 * QuizController, which reads the field list when it is created.
 *
 * @param list<string> $ids
 */
public function withoutProfileFields(array $ids): void
{
    $fields = $this->profileFields['fields'] ?? [];

    $this->profileFields['fields'] = array_values(array_filter(
        $fields,
        static fn (array $field): bool => !in_array($field['id'] ?? '', $ids, true)
    ));
}

/**
 * Replaces parts of profile fields for this run, keyed by field id. Used to
 * put the site's own consent wording on the About You tick-boxes. Only keys
 * given are replaced; unknown ids are ignored. Call before building the
 * QuizController, like withoutProfileFields().
 *
 * "label_html" is trusted markup, built by the plugin from escaped parts; the
 * renderer prints it as is for a tick-box, in place of the plain label.
 *
 * @param array<string, array<string, mixed>> $overrides
 */
public function withProfileFieldOverrides(array $overrides): void
{
    $fields = $this->profileFields['fields'] ?? [];

    foreach ($fields as $i => $field) {
        $id = $field['id'] ?? '';

        if (isset($overrides[$id]) && is_array($overrides[$id])) {
            $fields[$i] = array_merge($field, $overrides[$id]);
        }
    }

    $this->profileFields['fields'] = $fields;
}

/**
 * Keeps only the listed questions for this run (a shorter quiz such as a
 * taster). Call after load() and before building the QuizController, like
 * withoutProfileFields().
 *
 * Question pages left with no questions are dropped from the flow, and the
 * "section" and "total_sections" numbers on the remaining pages are renumbered
 * so progress reads 1 of N. Profile fields, the scoring files and the
 * body-system matrix are not touched. A question whose visible_if parent was
 * not kept stays hidden, so list a question's parent with it.
 *
 * @param list<string> $ids
 */
public function withOnlyQuestions(array $ids): void
{
    $keep = array_flip(array_map('strval', $ids));

    $this->questions = array_values(array_filter(
        $this->questions,
        static fn (array $question): bool => isset($keep[(string) ($question['id'] ?? '')])
    ));

    $pagesWithQuestions = [];

    foreach ($this->questions as $question) {
        $pagesWithQuestions[(string) ($question['page'] ?? '')] = true;
    }

    $pages = array_values(array_filter(
        $this->quizFlow['pages'] ?? [],
        static fn (array $page): bool => ($page['type'] ?? '') !== 'questions'
            || isset($pagesWithQuestions[(string) ($page['id'] ?? '')])
    ));

    $this->quizFlow['pages'] = $this->renumberSections($pages);
}

/**
 * Renumber the "section" and "total_sections" of the given pages in order of
 * first appearance, so progress reads 1 of N whatever pages were dropped or
 * reordered.
 *
 * @param list<array<string, mixed>> $pages
 * @return list<array<string, mixed>>
 */
private function renumberSections(array $pages): array
{
    $newNumber = [];

    foreach ($pages as $page) {
        if (isset($page['section']) && !isset($newNumber[$page['section']])) {
            $newNumber[$page['section']] = count($newNumber) + 1;
        }
    }

    foreach ($pages as $index => $page) {
        if (isset($page['section'])) {
            $pages[$index]['section'] = $newNumber[$page['section']];
            $pages[$index]['total_sections'] = count($newNumber);
        }
    }

    return $pages;
}

/**
 * Puts the question pages in the given order (a taster asks about its own
 * subject first). The welcome page stays first, About You second, the finish
 * page last, and a page not listed keeps its place after the listed ones.
 * Sections are renumbered. Call after withOnlyQuestions().
 *
 * @param list<string> $ids page ids, in the order wanted
 */
public function withPageOrder(array $ids): void
{
    $pages = $this->quizFlow['pages'] ?? [];
    $byId = [];

    foreach ($pages as $page) {
        $byId[(string) ($page['id'] ?? '')] = $page;
    }

    $ordered = [];

    foreach (['WELCOME', 'PROFILE'] as $first) {
        if (isset($byId[$first])) {
            $ordered[$first] = $byId[$first];
        }
    }

    foreach ($ids as $id) {
        $id = (string) $id;

        if (isset($byId[$id]) && !isset($ordered[$id]) && $id !== 'FINISH') {
            $ordered[$id] = $byId[$id];
        }
    }

    foreach ($byId as $id => $page) {
        if (!isset($ordered[$id]) && $id !== 'FINISH') {
            $ordered[$id] = $page;
        }
    }

    if (isset($byId['FINISH'])) {
        $ordered['FINISH'] = $byId['FINISH'];
    }

    $this->quizFlow['pages'] = $this->renumberSections(array_values($ordered));
}

/**
 * Changes the text (or any other field) of pages for this run: page id =>
 * fields to replace. Used by a taster to say "Food ideas" on the page that
 * holds the allergy question. Unknown pages are ignored.
 *
 * @param array<string, array<string, mixed>> $changes
 */
public function withPageChanges(array $changes): void
{
    foreach ($this->quizFlow['pages'] ?? [] as $index => $page) {
        $id = (string) ($page['id'] ?? '');

        if (isset($changes[$id]) && is_array($changes[$id])) {
            $this->quizFlow['pages'][$index] = array_merge($page, $changes[$id]);
        }
    }
}

/**
 * Keeps only the listed profile fields (a taster asks a shorter About You).
 * Call before building the QuizController.
 *
 * @param list<string> $ids
 */
public function withOnlyProfileFields(array $ids): void
{
    $keep = array_flip(array_map('strval', $ids));

    $this->profileFields['fields'] = array_values(array_filter(
        $this->profileFields['fields'] ?? [],
        static fn (array $field): bool => isset($keep[(string) ($field['id'] ?? '')])
    ));
}

/**
 * Moves profile fields to another page for this run: field id => page id.
 * A taster shows the way-of-eating choice on its last page.
 *
 * @param array<string, string> $pages
 */
public function withProfileFieldPages(array $pages): void
{
    $fields = $this->profileFields['fields'] ?? [];

    foreach ($fields as $index => $field) {
        $id = (string) ($field['id'] ?? '');

        if (isset($pages[$id])) {
            $fields[$index]['page'] = (string) $pages[$id];
        }
    }

    $this->profileFields['fields'] = $fields;
}

public function quizFlow(): array
{
    return $this->quizFlow;
}

public function scoring(): array
{
    return $this->scoring;
}    

}