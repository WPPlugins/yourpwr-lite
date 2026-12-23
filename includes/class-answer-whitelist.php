<?php

declare(strict_types=1);

use YourPWR\Assessment\AssessmentLoader;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Decides which posted values the quiz keeps as answers.
 *
 * Before this, every key in $_POST was copied into the stored answers, so
 * nonces, button names and anything else a form or a visitor sent ended up in
 * the session (and, with save-and-resume, in the saved draft). Now only ids
 * the loaded quiz defines are kept, and each value must have the right shape:
 *
 *  - a profile field or question id from the loaded assessment, or a
 *    follow-up id from one of its questions;
 *  - a single-choice value must be one of the question's stored_values (or
 *    empty, which is how an unanswered slider posts);
 *  - a multi-choice value must be a list of allowed values;
 *  - text is cut to a sensible length; a list posted for a single value, or a
 *    single value posted for a list, is dropped.
 *
 * Call specs() once per request after the quiz has been narrowed, so a
 * shorter quiz does not accept answers to questions it never asked.
 */
final class YourPWR_Answer_Whitelist
{
    private const MAX_TEXT = 200;
    private const MAX_LONG_TEXT = 1000;
    private const MAX_LIST = 30;

    /**
     * @return array<string, array{kind: string, values: ?list<string>, max: int}>
     */
    public static function specs(AssessmentLoader $loader): array
    {
        $specs = [];

        foreach ($loader->profileFields()['fields'] ?? [] as $field) {
            $id = (string) ($field['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $values = [];

            foreach ($field['options'] ?? [] as $option) {
                $values[] = (string) (is_array($option) ? ($option['value'] ?? '') : $option);
            }

            $specs[$id] = match ($field['type'] ?? '') {
                'checkbox'     => ['kind' => 'checkbox', 'values' => null, 'max' => 1],
                'multi_select' => ['kind' => 'list', 'values' => $values, 'max' => self::MAX_LIST],
                'single_select' => ['kind' => 'single', 'values' => $values, 'max' => self::MAX_TEXT],
                default        => ['kind' => 'text', 'values' => null, 'max' => self::MAX_TEXT],
            };
        }

        foreach ($loader->questions() as $question) {
            $id = (string) ($question['id'] ?? '');

            if ($id === '') {
                continue;
            }

            $values = isset($question['stored_values'])
                ? array_map('strval', $question['stored_values'])
                : null;

            $specs[$id] = ($question['answer_type'] ?? '') === 'multi_select'
                ? ['kind' => 'list', 'values' => $values, 'max' => self::MAX_LIST]
                : ['kind' => 'single', 'values' => $values, 'max' => self::MAX_TEXT];

            $followUpId = (string) ($question['follow_up']['id'] ?? '');

            if ($followUpId !== '') {
                $specs[$followUpId] = ['kind' => 'text', 'values' => null, 'max' => self::MAX_LONG_TEXT];
            }
        }

        return $specs;
    }

    /**
     * @param array<string, mixed> $input    posted values, already wp_unslash()ed
     * @param array<string, array{kind: string, values: ?list<string>, max: int}> $specs
     * @param callable(string): string|null $sanitize  defaults to sanitize_text_field
     * @return array<string, string|list<string>>
     */
    public static function filter(array $input, array $specs, ?callable $sanitize = null): array
    {
        $sanitize ??= 'sanitize_text_field';
        $kept = [];

        foreach ($input as $key => $value) {
            $key = (string) $key;

            if (!isset($specs[$key])) {
                continue;
            }

            $spec = $specs[$key];

            if ($spec['kind'] === 'list') {
                if (!is_array($value)) {
                    continue;
                }

                $list = [];

                foreach ($value as $item) {
                    if (!is_string($item) && !is_int($item)) {
                        continue;
                    }

                    $item = $sanitize((string) $item);

                    if ($spec['values'] !== null && !in_array($item, $spec['values'], true)) {
                        continue;
                    }

                    $list[$item] = $item;
                }

                $kept[$key] = array_slice(array_values($list), 0, $spec['max']);
                continue;
            }

            if (!is_string($value) && !is_int($value)) {
                continue;
            }

            $clean = $sanitize((string) $value);

            if ($spec['kind'] === 'checkbox') {
                $kept[$key] = '1';
                continue;
            }

            if ($spec['kind'] === 'single' && $spec['values'] !== null && $clean !== '' && !in_array($clean, $spec['values'], true)) {
                continue;
            }

            $kept[$key] = function_exists('mb_substr') ? mb_substr($clean, 0, $spec['max']) : substr($clean, 0, $spec['max']);
        }

        return $kept;
    }
}
