<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stages an advisor moves people through (New, Contacted, Booked ...), and the board that shows them.
 *
 * Every advisor has their own list. It starts as the five below and can be renamed, put in a different
 * order, and added to. Four stages are built in and cannot be removed, because other parts of the plugin
 * lean on them: "New" is where everyone starts, "Contacted" is where a person lands if their own stage is
 * taken away, and "Booked" and "Not now" stop a follow-up plan. "Client" is built in too, so every list
 * has somewhere to put the people who stay.
 *
 * The list is kept in the advisor's own user settings. A stage is stored on a contact by its short key, so
 * renaming a stage renames it for every person in it at once.
 */
final class YourPWR_Pipeline
{
    public const META = 'yourpwr_pipeline_stages';

    /** Most stages of their own an advisor can add (on top of the built-in ones). */
    public const CUSTOM_MAX = 6;

    public const LABEL_MAX = 24;

    /** How many people each column of the board shows before it points to the list. */
    public const COLUMN_LIMIT = 30;

    /** Keys that stay. Order here is the default order on the board. */
    public const BUILT_IN = ['new', 'contacted', 'booked', 'client', 'not_now'];

    /**
     * The stages for this advisor, in order.
     *
     * @return array<string, string> key => label
     */
    public static function stages(int $advisorId): array
    {
        $defaults = YourPWR_Contact_Repository::STATUSES;
        // The built-in stage is called whatever the site calls its clients ("Patient", "Member" ...) until the advisor renames it.
        $defaults['client'] = YourPWR_Client_Word::get();
        $stored = get_user_meta($advisorId, self::META, true);
        $out = [];

        if (is_array($stored)) {
            foreach ($stored as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $key = self::clean_key((string) ($row['key'] ?? ''));
                $label = self::clean_label((string) ($row['label'] ?? ''));

                if ($key === '' || isset($out[$key]) || (!isset($defaults[$key]) && $label === '')) {
                    continue;
                }

                $out[$key] = $label !== '' ? $label : $defaults[$key];
            }
        }

        // A built-in stage that has gone missing from the stored list comes back at its default place.
        foreach (self::BUILT_IN as $key) {
            if (!isset($out[$key])) {
                $out = self::insert_default($out, $key, $defaults[$key]);
            }
        }

        return $out;
    }

    public static function has(int $advisorId, string $key): bool
    {
        return $key !== '' && isset(self::stages($advisorId)[$key]);
    }

    public static function label(int $advisorId, string $key): string
    {
        return self::stages($advisorId)[$key] ?? (YourPWR_Contact_Repository::STATUSES[$key] ?? $key);
    }

    public static function is_built_in(string $key): bool
    {
        return in_array($key, self::BUILT_IN, true);
    }

    /**
     * Saves what the advisor changed on the stages screen. Returns a short message for them.
     *
     * @param array<string, mixed> $post labels[key], move (key:-1 or key:1), remove (key), new_label, reset
     */
    public static function save_from_post(int $advisorId, array $post): string
    {
        if (!empty($post['reset'])) {
            delete_user_meta($advisorId, self::META);

            return 'The stages are back to how they started.';
        }

        $current = self::stages($advisorId);
        $labels = isset($post['labels']) && is_array($post['labels']) ? $post['labels'] : [];
        $message = 'Saved.';

        // Renames.
        foreach ($current as $key => $old) {
            if (!array_key_exists($key, $labels)) {
                continue;
            }

            $label = self::clean_label((string) $labels[$key]);

            if ($label !== '') {
                $current[$key] = $label;
            }
        }

        // Taking away one of their own stages: its people go to Contacted.
        $remove = self::clean_key((string) ($post['remove'] ?? ''));

        if ($remove !== '' && isset($current[$remove]) && !self::is_built_in($remove)) {
            self::move_people($advisorId, $remove, 'contacted');
            unset($current[$remove]);
            $message = 'Stage taken away. The people in it are now in Contacted.';
        }

        // Moving one up or down.
        $move = (string) ($post['move'] ?? '');

        if ($move !== '' && preg_match('/^([a-z0-9_]+):(-1|1)$/', $move, $m) === 1 && isset($current[$m[1]])) {
            $keys = array_keys($current);
            $at = (int) array_search($m[1], $keys, true);
            $to = $at + (int) $m[2];

            if ($to >= 0 && $to < count($keys)) {
                [$keys[$at], $keys[$to]] = [$keys[$to], $keys[$at]];
                $reordered = [];

                foreach ($keys as $k) {
                    $reordered[$k] = $current[$k];
                }

                $current = $reordered;
            }
        }

        // Adding one.
        $new = self::clean_label((string) ($post['new_label'] ?? ''));

        if ($new !== '') {
            $custom = count(array_filter(array_keys($current), static fn (string $k): bool => !self::is_built_in($k)));

            if ($custom >= self::CUSTOM_MAX) {
                $message = 'You can add up to ' . self::CUSTOM_MAX . ' stages of your own. Take one away first.';
            } elseif (in_array(strtolower($new), array_map('strtolower', $current), true)) {
                $message = 'You already have a stage called ' . $new . '.';
            } else {
                $current[self::new_key($current)] = $new;
                $message = 'Stage added.';
            }
        }

        self::store($advisorId, $current);

        return $message;
    }

    /**
     * How many people are in each stage, and the newest few of each, for the board.
     *
     * @return array<string, array{label: string, count: int, rows: list<array<string, mixed>>}>
     */
    public static function board(int $advisorId): array
    {
        $out = [];

        foreach (self::stages($advisorId) as $key => $label) {
            $page = YourPWR_Contact_Repository::search($advisorId, ['status' => $key, 'sort' => 'updated'], 1, self::COLUMN_LIMIT);
            $out[$key] = ['label' => $label, 'count' => $page['total'], 'rows' => $page['rows']];
        }

        return $out;
    }

    /** Moves everyone in one stage to another (used when a stage is taken away). */
    private static function move_people(int $advisorId, string $from, string $to): void
    {
        global $wpdb;

        $wpdb->update(YourPWR_Contact_Repository::table_name(), ['status' => $to], ['advisor_id' => $advisorId, 'status' => $from]);
    }

    /** @param array<string, string> $stages */
    private static function store(int $advisorId, array $stages): void
    {
        $rows = [];

        foreach ($stages as $key => $label) {
            $rows[] = ['key' => $key, 'label' => $label];
        }

        update_user_meta($advisorId, self::META, $rows);
    }

    /**
     * @param array<string, string> $stages
     * @return array<string, string>
     */
    private static function insert_default(array $stages, string $key, string $label): array
    {
        $order = self::BUILT_IN;
        $at = (int) array_search($key, $order, true);
        $out = [];
        $placed = false;

        foreach ($stages as $k => $l) {
            $pos = array_search($k, $order, true);

            if (!$placed && $pos !== false && $pos > $at) {
                $out[$key] = $label;
                $placed = true;
            }

            $out[$k] = $l;
        }

        if (!$placed) {
            // Not Now stays last when it is the one that is missing; others go before any custom stages at the end.
            $out[$key] = $label;
        }

        return $out;
    }

    /** @param array<string, string> $existing */
    private static function new_key(array $existing): string
    {
        do {
            $key = 'stg_' . substr(bin2hex(random_bytes(4)), 0, 6);
        } while (isset($existing[$key]));

        return $key;
    }

    private static function clean_key(string $key): string
    {
        $key = strtolower($key);

        return preg_match('/^[a-z0-9_]{1,20}$/', $key) === 1 ? $key : '';
    }

    private static function clean_label(string $label): string
    {
        $label = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($label)));

        return function_exists('mb_substr') ? mb_substr($label, 0, self::LABEL_MAX) : substr($label, 0, self::LABEL_MAX);
    }
}
