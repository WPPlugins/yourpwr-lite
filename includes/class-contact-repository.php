<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Storage for an advisor's contacts and for their business card's counts
 * (plan item 52).
 *
 * yourpwr_contacts     one row per person who shared their details through an
 *                  advisor's business card (later, the same table holds contacts
 *                  the advisor adds by hand or imports). A row belongs to ONE
 *                  advisor, and every read or change here is scoped to that
 *                  advisor, so one advisor can never reach another's contacts.
 *                  It holds only what the person typed in, the two consent
 *                  ticks with the wording version they saw, and the advisor's
 *                  own status. Quiz answers are never copied in.
 * yourpwr_card_stats   one row per advisor per day: how many times the card was
 *                  opened (from a QR code, or from a link), how many times the
 *                  contact file was saved, and how many people shared their
 *                  details. Totals only: no cookie, no address, no device.
 *
 * Contacts are NOT removed by the report retention job: the advisor is
 * responsible for the people they collect, and deletes them from the Hub (or the
 * site owner does, with WordPress's own export and erase tools).
 *
 * The SQL is kept plain so the same code runs on the SQLite stand-in the tests
 * use: no ON DUPLICATE KEY, no NOW().
 */
class YourPWR_Contact_Repository
{
    private const DB_VERSION = '1.10.0';
    private const DB_VERSION_OPTION = 'yourpwr_contacts_db_version';

    /** What an advisor can mark a contact as. */
    /** The stages every advisor starts with. Each advisor can rename them and add their own (see YourPWR_Pipeline). */
    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'booked' => 'Booked', 'client' => 'Client', 'not_now' => 'Not now'];

    /** Where a contact came from. */
    public const SOURCES = ['card' => 'Business card', 'manual' => 'Added by me', 'import' => 'Imported', 'prospect' => 'Prospect', 'guide' => 'Guide sign-up', 'form' => 'Form'];

    public const PER_PAGE = 20;
    public const TAG_MAX = 40;
    public const TAGS_MAX = 10;
    public const NOTE_MAX = 2000;

    public static function db_version(): string
    {
        return self::DB_VERSION;
    }

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_contacts';
    }

    public static function stats_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_card_stats';
    }

    public static function notes_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_contact_notes';
    }

    public static function imports_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_contact_imports';
    }

    public static function tasks_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_contact_tasks';
    }

    public static function voice_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_contact_voice';
    }

    public static function events_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'yourpwr_contact_events';
    }

    public static function install(): void
    {
        global $wpdb;

        $table = self::table_name();
        $tasks = self::tasks_table();
        $voice = self::voice_table();
        $events = self::events_table();
        $stats = self::stats_table();
        $notes = self::notes_table();
        $imports = self::imports_table();
        $charsetCollate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            advisor_id BIGINT UNSIGNED NOT NULL,
            person_name VARCHAR(190) NOT NULL DEFAULT '',
            person_email VARCHAR(190) NOT NULL DEFAULT '',
            person_phone VARCHAR(60) NOT NULL DEFAULT '',
            company VARCHAR(190) NOT NULL DEFAULT '',
            job_title VARCHAR(190) NOT NULL DEFAULT '',
            address VARCHAR(300) NOT NULL DEFAULT '',
            socials TEXT NULL,
            message TEXT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'card',
            source_ref VARCHAR(190) NOT NULL DEFAULT '',
            interest VARCHAR(190) NOT NULL DEFAULT '',
            consent_share TINYINT(1) NOT NULL DEFAULT 0,
            consent_email TINYINT(1) NOT NULL DEFAULT 0,
            consent_wording_hash CHAR(64) NULL,
            consent_at DATETIME NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            client_since DATETIME NULL,
            last_contacted_at DATETIME NULL,
            tag VARCHAR(100) NOT NULL DEFAULT '',
            notes TEXT NULL,
            tags VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY advisor_id (advisor_id),
            KEY person_email (person_email),
            KEY created_at (created_at)
        ) {$charsetCollate};

        CREATE TABLE {$notes} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            contact_id BIGINT UNSIGNED NOT NULL,
            advisor_id BIGINT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY contact_id (contact_id),
            KEY advisor_id (advisor_id)
        ) {$charsetCollate};

        CREATE TABLE {$imports} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            advisor_id BIGINT UNSIGNED NOT NULL,
            batch VARCHAR(40) NOT NULL DEFAULT '',
            file_name VARCHAR(190) NOT NULL DEFAULT '',
            kind VARCHAR(10) NOT NULL DEFAULT 'csv',
            status VARCHAR(20) NOT NULL DEFAULT 'uploaded',
            headers TEXT NULL,
            data LONGTEXT NULL,
            mapping TEXT NULL,
            options TEXT NULL,
            result LONGTEXT NULL,
            total INT UNSIGNED NOT NULL DEFAULT 0,
            progress INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY advisor_id (advisor_id)
        ) {$charsetCollate};

        CREATE TABLE {$tasks} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            advisor_id BIGINT UNSIGNED NOT NULL,
            contact_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            title VARCHAR(190) NOT NULL DEFAULT '',
            due_date DATE NULL,
            due_time CHAR(5) NULL,
            done_at DATETIME NULL,
            plan VARCHAR(40) NOT NULL DEFAULT '',
            repeat_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY advisor_id (advisor_id),
            KEY contact_id (contact_id),
            KEY due_date (due_date)
        ) {$charsetCollate};

        CREATE TABLE {$voice} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            contact_id BIGINT UNSIGNED NOT NULL,
            advisor_id BIGINT UNSIGNED NOT NULL,
            stored_name CHAR(32) NOT NULL,
            mime VARCHAR(60) NOT NULL DEFAULT '',
            ext VARCHAR(10) NOT NULL DEFAULT '',
            size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
            seconds INT UNSIGNED NOT NULL DEFAULT 0,
            label VARCHAR(60) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY contact_id (contact_id),
            KEY advisor_id (advisor_id)
        ) {$charsetCollate};

        CREATE TABLE {$events} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            contact_id BIGINT UNSIGNED NOT NULL,
            advisor_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(20) NOT NULL DEFAULT '',
            detail VARCHAR(190) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY contact_id (contact_id),
            KEY advisor_id (advisor_id)
        ) {$charsetCollate};

        CREATE TABLE {$stats} (
            advisor_id BIGINT UNSIGNED NOT NULL,
            day DATE NOT NULL,
            views_link INT UNSIGNED NOT NULL DEFAULT 0,
            views_qr INT UNSIGNED NOT NULL DEFAULT 0,
            saves INT UNSIGNED NOT NULL DEFAULT 0,
            shares INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (advisor_id, day)
        ) {$charsetCollate};";


        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    // ------------------------------------------------------------------
    // Contacts
    // ------------------------------------------------------------------

    /**
     * Creates a contact and returns its id (null if saving failed).
     *
     * @param array<string, mixed> $data
     */
    public static function create(array $data): ?int
    {
        global $wpdb;

        $now = gmdate('Y-m-d H:i:s');
        $status = YourPWR_Pipeline::has((int) $data['advisor_id'], (string) ($data['status'] ?? 'new')) ? (string) ($data['status'] ?? 'new') : 'new';

        $ok = $wpdb->insert(self::table_name(), [
            'advisor_id'           => (int) $data['advisor_id'],
            'person_name'          => self::cut((string) ($data['name'] ?? ''), 190),
            'person_email'         => strtolower(self::cut((string) ($data['email'] ?? ''), 190)),
            'person_phone'         => self::cut((string) ($data['phone'] ?? ''), 60),
            'company'              => self::cut((string) ($data['company'] ?? ''), 190),
            'job_title'            => self::cut((string) ($data['job_title'] ?? ''), 190),
            'address'              => self::cut((string) ($data['address'] ?? ''), 300),
            'socials'              => isset($data['socials']) && is_array($data['socials']) ? (string) wp_json_encode($data['socials']) : null,
            'message'              => self::cut((string) ($data['message'] ?? ''), 500),
            'source'               => self::cut((string) ($data['source'] ?? 'card'), 20),
            'source_ref'           => self::cut((string) ($data['source_ref'] ?? ''), 190),
            'interest'             => self::cut((string) ($data['interest'] ?? ''), 190),
            'consent_share'        => !empty($data['consent_share']) ? 1 : 0,
            'consent_email'        => !empty($data['consent_email']) ? 1 : 0,
            'consent_wording_hash' => isset($data['consent_wording_hash']) ? (string) $data['consent_wording_hash'] : null,
            'consent_at'           => isset($data['consent_at']) ? (string) $data['consent_at'] : null,
            'status'               => $status,
            'client_since'         => $status === 'client' ? $now : null,
            'last_contacted_at'    => null,
            'tag'                  => self::cut((string) ($data['tag'] ?? ''), 100),
            'notes'                => isset($data['notes']) && trim((string) $data['notes']) !== '' ? self::cut((string) $data['notes'], 2000) : null,
            'tags'                 => self::normalise_tags($data['tags'] ?? ''),
            'created_at'           => $now,
            'updated_at'           => $now,
        ]);

        return $ok ? (int) $wpdb->insert_id : null;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id, int $advisorId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d AND advisor_id = %d', self::table_name(), $id, $advisorId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public static function find_by_email(int $advisorId, string $email): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE advisor_id = %d AND person_email = %s ORDER BY id ASC LIMIT 1', self::table_name(), $advisorId, strtolower(trim($email))
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * The advisor's contact with exactly this phone number as saved (used when a
     * card asks for a phone number instead of an email address), or null.
     */
    public static function find_by_phone(int $advisorId, string $phone): ?array
    {
        global $wpdb;

        $phone = trim($phone);

        if ($phone === '') {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE advisor_id = %d AND person_phone = %s ORDER BY id ASC LIMIT 1', self::table_name(), $advisorId, $phone
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Updates the fields of a contact that belongs to this advisor.
     *
     * @param array<string, mixed> $fields column => value (only the known columns are used)
     */
    public static function update(int $id, int $advisorId, array $fields): bool
    {
        global $wpdb;

        $allowed = ['person_name', 'person_phone', 'message', 'interest', 'consent_share', 'consent_email', 'consent_wording_hash', 'consent_at', 'person_email', 'company', 'job_title', 'address', 'socials', 'tags', 'notes'];
        $clean = array_intersect_key($fields, array_flip($allowed));

        if ($clean === []) {
            return false;
        }

        $clean['updated_at'] = gmdate('Y-m-d H:i:s');

        return $wpdb->update(self::table_name(), $clean, ['id' => $id, 'advisor_id' => $advisorId]) !== false;
    }

    /** Marks a person as just looked after (the tidy-up counts time from here). */
    public static function touch(int $id, int $advisorId): bool
    {
        global $wpdb;

        return self::find($id, $advisorId) !== null
            && $wpdb->update(self::table_name(), ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id, 'advisor_id' => $advisorId]) !== false;
    }

    /**
     * One page of an advisor's contacts, newest first (the simple form of search()).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function list_for_advisor(int $advisorId, int $page = 1, int $perPage = self::PER_PAGE, ?string $status = null): array
    {
        return self::search($advisorId, $status !== null ? ['status' => $status] : [], $page, $perPage);
    }

    /**
     * One page of an advisor's contacts, filtered. Every filter is optional:
     *   q       words that must each appear in the name, email, phone, company, job title,
     *           address, tags, the advisor's note or any dated note
     *   status  one of the advisor's stages (see YourPWR_Pipeline)
     *   tag     a tag the contact carries
     *   source  card, manual, import, prospect or guide
     *   batch   the import a contact came from
     *   sort    new (default), old, name or updated (Pro: also cf_<id> or cf_<id>_desc, one of the advisor's own fields)
     *   field   Pro: the id of one of the advisor's own fields, with fval the value to find in it
     *
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public static function search(int $advisorId, array $filters = [], int $page = 1, int $perPage = self::PER_PAGE): array
    {
        global $wpdb;

        $table = self::table_name();
        $clause = $wpdb->prepare('advisor_id = %d', $advisorId);
        $status = (string) ($filters['status'] ?? '');

        if ($status !== '' && YourPWR_Pipeline::has($advisorId, $status)) {
            $clause .= $wpdb->prepare(' AND status = %s', $status);
        }

        $source = (string) ($filters['source'] ?? '');

        if ($source !== '' && isset(self::SOURCES[$source])) {
            $clause .= $wpdb->prepare(' AND source = %s', $source);
        }

        $batch = (string) ($filters['batch'] ?? '');

        if ($batch !== '' && preg_match('/^[a-z0-9]{6,40}$/', $batch)) {
            $clause .= $wpdb->prepare(' AND source = %s AND source_ref = %s', 'import', $batch);
        }


        $tag = self::tag_text((string) ($filters['tag'] ?? ''));

        if ($tag !== '') {
            $clause .= $wpdb->prepare(" AND tags LIKE %s ESCAPE '!'", '%,' . self::like($tag) . ',%');
        }

        $words = preg_split('/\s+/', trim((string) ($filters['q'] ?? ''))) ?: [];
        $notes = self::notes_table();

        foreach (array_slice(array_filter($words, static fn (string $w): bool => $w !== ''), 0, 5) as $word) {
            $like = '%' . self::like($word) . '%';
            // One bracketed group per word: each piece is prepared with its own values as it is added.
            $match = $wpdb->prepare(" AND (%i LIKE %s ESCAPE '!'", 'person_name', $like);

            foreach (['person_email', 'person_phone', 'company', 'job_title', 'address', 'tags', 'notes'] as $column) {
                $match .= $wpdb->prepare(" OR %i LIKE %s ESCAPE '!'", $column, $like);
            }

            // Phone numbers are saved as typed, so also match the digits with spaces taken out.
            $digits = preg_replace('/[\s().-]+/', '', $word) ?? '';

            if (strlen($digits) >= 4 && preg_match('/^\+?\d+$/', $digits)) {
                $match .= $wpdb->prepare(" OR REPLACE(REPLACE(REPLACE(person_phone, ' ', ''), '-', ''), '(', '') LIKE %s ESCAPE '!'", '%' . self::like($digits) . '%');
            }


            $match .= $wpdb->prepare(" OR id IN (SELECT contact_id FROM %i WHERE advisor_id = %d AND body LIKE %s ESCAPE '!'))", $notes, $advisorId, $like);
            $clause .= $match;
        }

        // Each sort is its own prepared piece, so nothing from a request is put into the query as text.
        $sort = (string) ($filters['sort'] ?? 'new');

        if ($sort === 'old') {
            $order = $wpdb->prepare(' ORDER BY %i ASC', 'id');
        } elseif ($sort === 'name') {
            $order = $wpdb->prepare(' ORDER BY %i ASC, %i DESC', 'person_name', 'id');
        } elseif ($sort === 'updated') {
            $order = $wpdb->prepare(' ORDER BY %i DESC, %i DESC', 'updated_at', 'id');
        } else {
            $order = $wpdb->prepare(' ORDER BY %i DESC', 'id');
        }
        $offset = max(0, ($page - 1) * $perPage);

        // $clause and $order were built from fixed pieces that were each prepared with their own values,
        // so nothing from a request reaches the query unprepared.
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE ', $table) . $clause);
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE ', $table) . $clause . $order . $wpdb->prepare(' LIMIT %d OFFSET %d', (int) $perPage, (int) $offset), ARRAY_A);

        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    /** Escapes the characters that mean something in a LIKE search (with !, see ESCAPE above), so a word is searched for as typed. */
    private static function like(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * The tags this advisor uses, with how many contacts carry each, most used first.
     *
     * @return array<string, int>
     */
    public static function tags_for_advisor(int $advisorId): array
    {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare("SELECT tags FROM %i WHERE advisor_id = %d AND tags <> ''", self::table_name(), $advisorId));
        $count = [];
        $shown = [];

        foreach (is_array($rows) ? $rows : [] as $stored) {
            foreach (self::tags_from_stored((string) $stored) as $tag) {
                $key = function_exists('mb_strtolower') ? mb_strtolower($tag) : strtolower($tag);
                $shown[$key] = $shown[$key] ?? $tag;
                $count[$key] = ($count[$key] ?? 0) + 1;
            }
        }

        arsort($count);
        $out = [];

        foreach ($count as $key => $n) {
            $out[$shown[$key]] = $n;
        }

        return $out;
    }

    /** @return array<string, int> source => how many contacts */
    public static function sources_for_advisor(int $advisorId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT source, COUNT(*) AS n FROM %i WHERE advisor_id = %d GROUP BY source', self::table_name(), $advisorId), ARRAY_A);
        $out = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(string) $row['source']] = (int) $row['n'];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Tags
    // ------------------------------------------------------------------

    /** One tag as it will be kept: letters, numbers, spaces and a few marks, at most TAG_MAX long. */
    public static function tag_text(string $tag): string
    {
        $tag = preg_replace('/[^\p{L}\p{N} \-&.\']+/u', ' ', $tag) ?? '';
        $tag = trim(preg_replace('/\s+/', ' ', $tag) ?? '');

        return function_exists('mb_substr') ? mb_substr($tag, 0, self::TAG_MAX) : substr($tag, 0, self::TAG_MAX);
    }

    /**
     * Tags as kept in the database: ",a,b," (so one can be found with LIKE), at
     * most TAGS_MAX, each once whatever its capital letters.
     *
     * @param string|list<string> $tags a list, or text separated by commas, semicolons or line breaks
     */
    public static function normalise_tags($tags): string
    {
        $list = is_array($tags) ? $tags : (preg_split('/[,;\n\r]+/', (string) $tags) ?: []);
        $out = [];
        $seen = [];

        foreach ($list as $tag) {
            $tag = self::tag_text((string) $tag);
            $key = function_exists('mb_strtolower') ? mb_strtolower($tag) : strtolower($tag);

            if ($tag === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = $tag;

            if (count($out) >= self::TAGS_MAX) {
                break;
            }
        }

        return $out === [] ? '' : ',' . implode(',', $out) . ',';
    }

    /** @return list<string> */
    public static function tags_from_stored(string $stored): array
    {
        return array_values(array_filter(explode(',', $stored), static fn (string $t): bool => $t !== ''));
    }

    /** The tags to show for a contact row. @param array<string, mixed> $row @return list<string> */
    public static function tags_of(array $row): array
    {
        return self::tags_from_stored((string) ($row['tags'] ?? ''));
    }

    /** Adds tags to a contact, keeping the ones it has. */
    public static function add_tags(int $id, int $advisorId, string $tags): bool
    {
        $row = self::find($id, $advisorId);

        if ($row === null) {
            return false;
        }

        return self::update($id, $advisorId, ['tags' => self::normalise_tags(array_merge(self::tags_of($row), self::tags_from_stored(self::normalise_tags($tags))))]);
    }

    // ------------------------------------------------------------------
    // Details
    // ------------------------------------------------------------------

    /** Social and web links, as kept: website, linkedin, facebook and instagram. */
    public const LINK_KEYS = ['website' => 'Website', 'linkedin' => 'LinkedIn', 'facebook' => 'Facebook', 'instagram' => 'Instagram'];

    /** An http(s) address with nothing in it that could break a link, or ''. */
    public static function clean_url(string $url): string
    {
        $url = trim($url);

        if (strlen($url) > 300 || !preg_match('#^https?://[^\s\x00-\x1F\x7F<>"\\\\]+$#i', $url)) {
            return '';
        }

        return strpos($url, '@') === false ? $url : '';
    }

    /** @return array<string, string> the contact's links by key (only those that are set) */
    public static function links_of(array $row): array
    {
        $decoded = json_decode((string) ($row['socials'] ?? ''), true);
        $out = [];

        foreach (self::LINK_KEYS as $key => $label) {
            $url = is_array($decoded) ? self::clean_url((string) ($decoded[$key] ?? '')) : '';

            if ($url !== '') {
                $out[$key] = $url;
            }
        }

        return $out;
    }

    /**
     * Saves the details of a contact (everything the advisor can edit by hand).
     * Fields left out are not touched.
     *
     * @param array<string, mixed> $d name, email, phone, company, job_title, address, website, linkedin, facebook, instagram, tags
     */
    public static function save_details(int $id, int $advisorId, array $d): bool
    {
        $row = self::find($id, $advisorId);

        if ($row === null) {
            return false;
        }

        $f = [];
        $map = ['name' => ['person_name', 190], 'phone' => ['person_phone', 60], 'company' => ['company', 190], 'job_title' => ['job_title', 190], 'address' => ['address', 300]];

        foreach ($map as $key => [$column, $max]) {
            if (array_key_exists($key, $d)) {
                $f[$column] = self::cut((string) $d[$key], $max);
            }
        }

        if (array_key_exists('email', $d)) {
            $f['person_email'] = strtolower(self::cut((string) $d['email'], 190));
        }

        if (array_key_exists('tags', $d)) {
            $f['tags'] = self::normalise_tags($d['tags']);
        }

        $links = self::links_of($row);
        $touched = false;

        foreach (array_keys(self::LINK_KEYS) as $key) {
            if (array_key_exists($key, $d)) {
                $touched = true;
                $url = self::clean_url((string) $d[$key]);

                if ($url !== '') {
                    $links[$key] = $url;
                } else {
                    unset($links[$key]);
                }
            }
        }

        if ($touched) {
            $f['socials'] = $links === [] ? null : (string) wp_json_encode($links);
        }

        if ($f === []) {
            return true;
        }

        $ok = self::update($id, $advisorId, $f);

        return $ok;
    }

    // ------------------------------------------------------------------
    // Dated notes
    // ------------------------------------------------------------------

    /** Adds a dated note (a meeting, a call, a thought) to a contact. Returns its id, or null. */
    public static function add_note(int $contactId, int $advisorId, string $body): ?int
    {
        global $wpdb;

        $body = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $body) ?? '');
        $body = function_exists('mb_substr') ? mb_substr($body, 0, self::NOTE_MAX) : substr($body, 0, self::NOTE_MAX);

        if ($body === '' || self::find($contactId, $advisorId) === null) {
            return null;
        }

        $ok = $wpdb->insert(self::notes_table(), ['contact_id' => $contactId, 'advisor_id' => $advisorId, 'body' => $body, 'created_at' => gmdate('Y-m-d H:i:s')]);

        if (!$ok) {
            return null;
        }

        $id = (int) $wpdb->insert_id;
        $wpdb->update(self::table_name(), ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $contactId, 'advisor_id' => $advisorId]);

        return $id;
    }

    /** @return list<array<string, mixed>> the contact's dated notes, newest first */
    public static function notes_for(int $contactId, int $advisorId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE contact_id = %d AND advisor_id = %d ORDER BY id DESC', self::notes_table(), $contactId, $advisorId),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @return array<int, list<array<string, mixed>>> every dated note the advisor has written, by contact id, oldest first (for the CSV download and the export) */
    public static function notes_by_contact(int $advisorId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE advisor_id = %d ORDER BY id ASC', self::notes_table(), $advisorId), ARRAY_A);
        $out = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row['contact_id']][] = $row;
        }

        return $out;
    }

    public static function delete_note(int $noteId, int $advisorId): bool
    {
        global $wpdb;

        return (int) $wpdb->delete(self::notes_table(), ['id' => $noteId, 'advisor_id' => $advisorId]) > 0;
    }

    /** @param list<int|string> $contactIds */
    private static function delete_notes_of(array $contactIds): void
    {
        global $wpdb;

        $ids = array_values(array_filter(array_map('intval', $contactIds), static fn (int $i): bool => $i > 0));

        if ($ids !== []) {
            // One %d placeholder for each id, so the list can be any length and every value is prepared.
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE contact_id IN ($placeholders)", array_merge([self::notes_table()], $ids))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are built from the count of ids
        }
    }

    // ------------------------------------------------------------------
    // Finding people already held (for duplicates)
    // ------------------------------------------------------------------

    /**
     * What this advisor already holds, to spot duplicates: by email, and by
     * name together with phone number.
     *
     * @return array{email: array<string, int>, namephone: array<string, int>}
     */
    public static function duplicate_index(int $advisorId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, person_name, person_email, person_phone FROM %i WHERE advisor_id = %d ORDER BY id ASC', self::table_name(), $advisorId), ARRAY_A);
        $index = ['email' => [], 'namephone' => []];

        foreach (is_array($rows) ? $rows : [] as $row) {
            self::index_row($index, (int) $row['id'], (string) $row['person_name'], (string) $row['person_email'], (string) $row['person_phone']);
        }

        return $index;
    }

    /** Adds one person to a duplicate index (the earliest contact wins). @param array{email: array<string, int>, namephone: array<string, int>} $index */
    public static function index_row(array &$index, int $id, string $name, string $email, string $phone): void
    {
        $email = strtolower(trim($email));

        if ($email !== '' && !isset($index['email'][$email])) {
            $index['email'][$email] = $id;
        }

        $key = self::namephone_key($name, $phone);

        if ($key !== '' && !isset($index['namephone'][$key])) {
            $index['namephone'][$key] = $id;
        }
    }

    public static function namephone_key(string $name, string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $name = function_exists('mb_strtolower') ? mb_strtolower(trim($name)) : strtolower(trim($name));

        return $name !== '' && strlen($digits) >= 6 ? preg_replace('/\s+/', ' ', $name) . '|' . substr($digits, -9) : '';
    }

    /** Removes every contact an import added (and their notes). Returns how many. */
    public static function delete_import_batch(int $advisorId, string $batch): int
    {
        global $wpdb;

        if (!preg_match('/^[a-z0-9]{6,40}$/', $batch)) {
            return 0;
        }

        $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE advisor_id = %d AND source = %s AND source_ref = %s', self::table_name(), $advisorId, 'import', $batch));
        self::delete_notes_of(is_array($ids) ? $ids : []);

        return (int) $wpdb->delete(self::table_name(), ['advisor_id' => $advisorId, 'source' => 'import', 'source_ref' => $batch]);
    }

    /** @return array{total: int, new: int} */
    public static function counts_for_advisor(int $advisorId): array
    {
        global $wpdb;

        $table = self::table_name();

        return [
            'total' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE advisor_id = %d', $table, $advisorId)),
            'new'   => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE advisor_id = %d AND status = %s', $table, $advisorId, 'new')),
        ];
    }

    /** Contacts created for this advisor in the last $seconds (used to group the alert emails). */
    public static function recent_count(int $advisorId, int $seconds): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE advisor_id = %d AND created_at >= %s', self::table_name(), $advisorId, gmdate('Y-m-d H:i:s', time() - $seconds)
        ));
    }

    public static function set_status(int $id, int $advisorId, string $status): bool
    {
        global $wpdb;

        $before = YourPWR_Pipeline::has($advisorId, $status) ? self::find($id, $advisorId) : null;

        if ($before === null) {
            return false;
        }

        $now = gmdate('Y-m-d H:i:s');
        $fields = ['status' => $status, 'updated_at' => $now];

        if ($status !== 'new') {
            $fields['last_contacted_at'] = $now;
        }

        // The day they first became a client (kept if they are moved away and back).
        if ($status === 'client' && empty($before['client_since'])) {
            $fields['client_since'] = $now;
        }

        $ok = $wpdb->update(self::table_name(), $fields, ['id' => $id, 'advisor_id' => $advisorId]) !== false;

        // A contact that came from a prospect makes that prospect a client too.
        if ($ok && $status === 'client' && (string) $before['status'] !== 'client' && class_exists('YourPWR_Clients')) {
            YourPWR_Clients::contact_became_client($before, $advisorId);
        }

        return $ok;
    }

    /** The advisor's own private note on a contact. Never sent to a webhook. */
    public static function set_notes(int $id, int $advisorId, string $notes): bool
    {
        global $wpdb;

        return $wpdb->update(
            self::table_name(),
            ['notes' => function_exists('mb_substr') ? mb_substr(trim($notes), 0, 2000) : substr(trim($notes), 0, 2000), 'updated_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $id, 'advisor_id' => $advisorId]
        ) !== false;
    }

    /**
     * Every contact for one advisor, oldest first, for the CSV download.
     *
     * @return list<array<string, mixed>>
     */
    public static function all_for_advisor(int $advisorId, int $limit = 5000): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE advisor_id = %d ORDER BY id ASC LIMIT %d', self::table_name(), $advisorId, max(1, $limit)),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    public static function delete(int $id, int $advisorId): bool
    {
        global $wpdb;

        $deleted = (int) $wpdb->delete(self::table_name(), ['id' => $id, 'advisor_id' => $advisorId]) > 0;

        if ($deleted) {
            self::delete_notes_of([$id]);
        }

        return $deleted;
    }

    /** @return list<array<string, mixed>> every contact held on an email address, for WordPress's export tool */
    public static function rows_for_email(string $email): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM %i WHERE person_email = %s ORDER BY id ASC', self::table_name(), strtolower(trim($email))),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** Deletes every contact held on an email address (WordPress's erase tool). Returns how many. */
    public static function delete_by_email(string $email): int
    {
        global $wpdb;

        $email = strtolower(trim($email));
        $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE person_email = %s', self::table_name(), $email));
        self::delete_notes_of(is_array($ids) ? $ids : []);

        return (int) $wpdb->delete(self::table_name(), ['person_email' => $email]);
    }

    /**
     * Hands one person, with everything that belongs to them, from one advisor to another.
     * False when the person is not the first advisor's. A stage the new advisor does not have
     * (one of the old advisor's own) becomes "New".
     */
    public static function reassign_contact(int $id, int $from, int $to): bool
    {
        global $wpdb;

        $row = self::find($id, $from);

        if ($row === null || $to < 1 || $to === $from) {
            return false;
        }


        foreach ([self::notes_table(), self::tasks_table(), self::voice_table(), self::events_table()] as $table) {
            $wpdb->update($table, ['advisor_id' => $to], ['contact_id' => $id, 'advisor_id' => $from]);
        }

        $status = YourPWR_Pipeline::has($to, (string) $row['status']) ? (string) $row['status'] : 'new';

        return $wpdb->update(self::table_name(), ['advisor_id' => $to, 'status' => $status, 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id, 'advisor_id' => $from]) !== false;
    }

    /**
     * When an advisor is removed: hands their contacts to another user, or
     * deletes them. Returns how many contacts were affected.
     */
    public static function release_advisor(int $advisorId, ?int $reassignTo): int
    {
        global $wpdb;

        $table = self::table_name();

        if ($reassignTo !== null && $reassignTo > 0 && $reassignTo !== $advisorId) {
            $affected = $wpdb->update($table, ['advisor_id' => $reassignTo], ['advisor_id' => $advisorId]);
            $wpdb->update(self::notes_table(), ['advisor_id' => $reassignTo], ['advisor_id' => $advisorId]);
            $wpdb->update(self::tasks_table(), ['advisor_id' => $reassignTo], ['advisor_id' => $advisorId]);
            $wpdb->update(self::voice_table(), ['advisor_id' => $reassignTo], ['advisor_id' => $advisorId]);
            $wpdb->update(self::events_table(), ['advisor_id' => $reassignTo], ['advisor_id' => $advisorId]);

        } else {
            $ids = $wpdb->get_col($wpdb->prepare('SELECT id FROM %i WHERE advisor_id = %d', $table, $advisorId));
            self::delete_notes_of(is_array($ids) ? $ids : []);
            $affected = $wpdb->delete($table, ['advisor_id' => $advisorId]);
            $wpdb->delete(self::imports_table(), ['advisor_id' => $advisorId]);

        }

        $wpdb->delete(self::stats_table(), ['advisor_id' => $advisorId]);

        return (int) $affected;
    }

    // ------------------------------------------------------------------
    // Card counts
    // ------------------------------------------------------------------

    /** Adds one to a day's count. $field is views_link, views_qr, saves or shares. */
    public static function bump(int $advisorId, string $field): void
    {
        global $wpdb;

        if (!in_array($field, ['views_link', 'views_qr', 'saves', 'shares'], true)) {
            return;
        }

        $table = self::stats_table();
        $day = gmdate('Y-m-d');

        $changed = $wpdb->query($wpdb->prepare('UPDATE %i SET %i = %i + 1 WHERE advisor_id = %d AND day = %s', $table, $field, $field, $advisorId, $day));

        if ((int) $changed > 0) {
            return;
        }

        $wpdb->suppress_errors(true);
        $ok = $wpdb->insert($table, ['advisor_id' => $advisorId, 'day' => $day, $field => 1]);
        $wpdb->suppress_errors(false);

        if (!$ok) {
            // Two visitors arrived together and the other one made the row first.
            $wpdb->query($wpdb->prepare('UPDATE %i SET %i = %i + 1 WHERE advisor_id = %d AND day = %s', $table, $field, $field, $advisorId, $day));
        }
    }

    /**
     * Totals over the last $days days.
     *
     * @return array{views_link: int, views_qr: int, saves: int, shares: int}
     */
    public static function stats_for_advisor(int $advisorId, int $days = 30): array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT SUM(views_link) AS views_link, SUM(views_qr) AS views_qr, SUM(saves) AS saves, SUM(shares) AS shares FROM %i WHERE advisor_id = %d AND day >= %s', self::stats_table(), $advisorId, gmdate('Y-m-d', time() - max(1, $days) * 86400)
            ),
            ARRAY_A
        );

        return [
            'views_link' => (int) ($row['views_link'] ?? 0),
            'views_qr'   => (int) ($row['views_qr'] ?? 0),
            'saves'      => (int) ($row['saves'] ?? 0),
            'shares'     => (int) ($row['shares'] ?? 0),
        ];
    }

    private static function cut(string $value, int $max): string
    {
        $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '');

        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
}
