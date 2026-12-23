<?php

declare(strict_types=1);

use YourPWR\Assessment\AssessmentLoader;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The list of quizzes this plugin can run, read from
 * knowledgebase/quizzes/{id}.json.
 *
 * "full" is the 68-question assessment and is the default everywhere. Other
 * entries (the Sleep, Energy and Digestive tasters, the example quizzes on
 * yourpwr.co.uk) are the same questions with a shorter list. A definition
 * lists the question ids it keeps, or has "questions": null to keep them all.
 *
 * Definition file shape:
 *   id        must match the file name (lower case letters, digits, dashes)
 *   title     shown to the person
 *   version   changes whenever the question list changes; saved with a draft
 *             so a changed quiz can be spotted when someone returns
 *   questions null (all) or a list of question ids
 *   taster    optional. Makes the quiz a taster: a short quiz that ends on its
 *             own result page instead of a report. See YourPWR_Taster for what the
 *             block holds (scored questions, result bands, page order, the
 *             short About You, the food-ideas wording).
 *
 * The quiz in use for a visit is held in the session as yourpwr_quiz_id. It is set
 * by the quiz's own address (/yourpwr/quiz/{id}/); every other visit runs "full".
 */
final class YourPWR_Quiz_Registry
{
    public const DEFAULT_ID = 'full';

    /** Words that already mean something in a /yourpwr/quiz/... address. */
    private const RESERVED = ['generate', 'resume', 'welcome'];

    private static ?string $baseDirOverride = null;

    /** @var array<string, ?array> */
    private static array $cache = [];

    /** For tests: read definitions from another folder. Pass null to reset. */
    public static function set_base_dir(?string $dir): void
    {
        self::$baseDirOverride = $dir === null ? null : rtrim($dir, '/\\') . '/';
        self::$cache = [];
    }

    private static function base_dir(): string
    {
        return self::$baseDirOverride ?? (YOURPWR_PLUGIN_DIR . 'knowledgebase/quizzes/');
    }

    public static function is_valid_id(string $id): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $id) === 1
            && !in_array($id, self::RESERVED, true);
    }

    /**
     * The definition for a quiz id, or null if the id is not valid, the file
     * is missing, or the file is not a usable definition.
     *
     * @return array{id: string, title: string, version: string, questions: ?list<string>, taster: ?array}|null
     */
    public static function definition(string $id): ?array
    {
        if (array_key_exists($id, self::$cache)) {
            return self::$cache[$id];
        }

        return self::$cache[$id] = self::read($id);
    }

    private static function read(string $id): ?array
    {
        if (!self::is_valid_id($id)) {
            return null;
        }

        $file = self::base_dir() . $id . '.json';

        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (!is_array($data) || ($data['id'] ?? null) !== $id) {
            return null;
        }

        $questions = $data['questions'] ?? null;

        if ($questions !== null) {
            if (!is_array($questions) || $questions === []) {
                return null;
            }

            foreach ($questions as $questionId) {
                if (!is_string($questionId) || $questionId === '') {
                    return null;
                }
            }

            $questions = array_values(array_unique($questions));
        }

        $taster = $data['taster'] ?? null;

        if ($taster !== null) {
            // A taster needs its own question list and something to score and band.
            if (!is_array($taster) || $questions === null
                || empty($taster['scored']) || !is_array($taster['scored'])
                || empty($taster['systems']) || !is_array($taster['systems'])
                || empty($taster['bands']) || !is_array($taster['bands'])) {
                return null;
            }
        }

        return [
            'id'        => $id,
            'title'     => (string) ($data['title'] ?? $id),
            'version'   => (string) ($data['version'] ?? '1'),
            'questions' => $questions,
            'taster'    => $taster,
        ];
    }

    /** The "taster" block of a quiz, or null when it is not a taster (or does not exist). */
    public static function taster(string $id): ?array
    {
        return self::definition($id)['taster'] ?? null;
    }

    public static function exists(string $id): bool
    {
        return self::definition($id) !== null;
    }

    /**
     * Ids of every usable definition, "full" first.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        $ids = [];

        foreach (glob(self::base_dir() . '*.json') ?: [] as $file) {
            $id = basename($file, '.json');

            if (self::exists($id)) {
                $ids[] = $id;
            }
        }

        sort($ids);

        return in_array(self::DEFAULT_ID, $ids, true)
            ? array_merge([self::DEFAULT_ID], array_values(array_diff($ids, [self::DEFAULT_ID])))
            : $ids;
    }

    /** The quiz this visit is running; "full" unless the session says otherwise and that quiz exists. */
    public static function current_id(): string
    {
        $id = YourPWR_Session::has('yourpwr_quiz_id') && is_string(YourPWR_Session::get('yourpwr_quiz_id'))
            ? YourPWR_Session::get('yourpwr_quiz_id')
            : self::DEFAULT_ID;

        return self::exists($id) ? $id : self::DEFAULT_ID;
    }

    /**
     * Narrows a loaded assessment to the quiz's question list. Call after
     * $loader->load() and before the engine QuizController is built.
     * "full" and any unknown id leave the loader unchanged.
     */
    public static function apply(string $id, AssessmentLoader $loader): void
    {
        $definition = self::definition($id);

        if ($definition === null || $definition['questions'] === null) {
            return;
        }

        $loader->withOnlyQuestions($definition['questions']);

        if ($definition['taster'] !== null && class_exists('YourPWR_Taster')) {
            YourPWR_Taster::shape($loader, $definition['taster'], $definition['questions']);
        }
    }
}
