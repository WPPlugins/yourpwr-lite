<?php
// The "What's new" cards on the YourPWR Home page. They are read from the changelog.json file
// that ships inside the plugin; nothing is fetched from outside the site.
//
// Everything read from the file is type-checked and length-capped here, and escaped again where
// it is printed.
//
// @package YourPWR Lite

if (! defined('ABSPATH')) {
    exit;
}

class YourPWR_Plugin_Changelog
{
    private const MAX_ENTRIES = 60;

    /**
     * The latest changes marked "main", newest first, with where they came from.
     *
     * @return array{entries: list<array<string,mixed>>, source: string}
     */
    public static function main_changes(int $limit = 3): array
    {
        $feed = self::feed();

        $main = array_values(array_filter($feed['entries'], static fn(array $e): bool => $e['main']));

        return [
            'entries' => array_slice($main, 0, $limit),
            'source'  => $feed['source'],
        ];
    }

    /**
     * @return array{entries: list<array<string,mixed>>, source: string} source is 'live' or 'bundled'
     */
    private static function feed(): array
    {
        return self::bundled();
    }

    /** @return array{entries: list<array<string,mixed>>, source: string} */
    private static function bundled(): array
    {
        $path = YOURPWR_PLUGIN_DIR . 'changelog.json';
        $decoded = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

        return [
            'entries' => self::clean($decoded['entries'] ?? []),
            'source'  => 'bundled',
        ];
    }


    /**
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    private static function clean($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];

        foreach (array_slice($raw, 0, self::MAX_ENTRIES) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $title = self::text($entry['title'] ?? '', 120);
            $version = self::text($entry['version'] ?? '', 20);

            if ($title === '' || $version === '') {
                continue;
            }

            $date = self::text($entry['date'] ?? '', 10);

            $out[] = [
                'version' => $version,
                'date'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : '',
                'tag'     => self::text($entry['tag'] ?? '', 20),
                'tier'    => ($entry['tier'] ?? 'all') === 'pro' ? 'pro' : 'all',
                'main'    => ! empty($entry['main']),
                'title'   => $title,
                'summary' => self::text($entry['summary'] ?? '', 400),
            ];
        }

        return $out;
    }

    /** @param mixed $value */
    private static function text($value, int $max): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim(mb_substr(wp_strip_all_tags($value), 0, $max));
    }
}
