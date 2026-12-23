<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bringing people in from a spreadsheet (CSV) or a phone's address book (.vcf)
 * (plan item 18).
 *
 * The advisor uploads a file, checks how its columns are matched, sees a dry run
 * (how many will be added, updated, skipped or turned away, and why), and only
 * then confirms. The import runs in small batches so a shared host does not time
 * out, and the whole import can be undone afterwards: that removes only the
 * contacts it added.
 *
 * The first half of this class is pure (text in, rows out) so it can be checked
 * without WordPress. The second half keeps an import's state in
 * yourpwr_contact_imports.
 *
 * What people typed into a file is never trusted:
 *  - text is cleaned of control characters, and a leading = + - or @ is removed
 *    so no value can start a spreadsheet formula (the CSV download protects its
 *    cells too);
 *  - web addresses must be http(s);
 *  - nothing is stored that was not mapped to a field, unless the advisor chose
 *    "keep in notes" for that column.
 *
 * Imported people have not agreed to anything through this website, so they are
 * stored with no consent recorded (unless the advisor ticks that everyone in the file agreed to emails, which records it for the people added), and
 * do not trigger the new-contact webhook unless the advisor switches that on.
 */
final class YourPWR_Contact_Import
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 3145728;
    public const BATCH = 250;
    public const KEEP_DAYS = 7;
    public const CELL_MAX = 2000;

    public const DUPLICATES = [
        'skip'  => 'Leave them out',
        'blank' => 'Fill in only what is empty on the person I already have',
        'add'   => 'Add them again anyway',
    ];

    /** What a column can be matched to. */
    public const FIELDS = [
        'name'       => 'Full name',
        'first_name' => 'First name',
        'last_name'  => 'Last name',
        'email'      => 'Email',
        'phone'      => 'Phone',
        'mobile'     => 'Mobile',
        'company'    => 'Company',
        'job_title'  => 'Job title',
        'address'    => 'Address (street)',
        'address_2'  => 'Address (line 2)',
        'town'       => 'Town or city',
        'postcode'   => 'Postcode',
        'website'    => 'Website',
        'linkedin'   => 'LinkedIn',
        'facebook'   => 'Facebook',
        'instagram'  => 'Instagram',
        'tags'       => 'Tags',
        'notes'      => 'Notes',
    ];

    /** The choice that keeps a column's words in the contact's note. */
    public const KEEP = '_note';

    private const ALIASES = [
        'name'       => ['name', 'fullname', 'contactname', 'displayname', 'contact', 'person'],
        'first_name' => ['firstname', 'first', 'givenname', 'forename', 'fname'],
        'last_name'  => ['lastname', 'last', 'surname', 'familyname', 'lname'],
        'email'      => ['email', 'emailaddress', 'email1', 'email1value', 'email1address', 'mail', 'workemail', 'personalemail', 'primaryemail', 'emailaddress1'],
        'phone'      => ['phone', 'telephone', 'tel', 'phonenumber', 'homephone', 'workphone', 'businessphone', 'phone1value', 'primaryphone'],
        'mobile'     => ['mobile', 'mobilephone', 'mobilenumber', 'cell', 'cellphone', 'mob', 'mobiletel'],
        'company'    => ['company', 'organisation', 'organization', 'org', 'business', 'businessname', 'employer', 'companyname', 'organizationname', 'organisationname'],
        'job_title'  => ['jobtitle', 'position', 'role', 'occupation', 'organizationtitle', 'organisationtitle', 'jobrole'],
        'address'    => ['address', 'streetaddress', 'address1', 'addressline1', 'street', 'homeaddress', 'businessstreet', 'homestreet', 'address1formatted', 'address1street'],
        'address_2'  => ['address2', 'addressline2', 'street2', 'businessstreet2'],
        'town'       => ['town', 'city', 'towncity', 'businesscity', 'homecity', 'address1city'],
        'postcode'   => ['postcode', 'postalcode', 'zip', 'zipcode', 'postcodezip', 'businesspostalcode', 'homepostalcode', 'address1postalcode'],
        'website'    => ['website', 'web', 'url', 'site', 'homepage', 'webpage', 'website1value'],
        'linkedin'   => ['linkedin', 'linkedinurl', 'linkedinprofile'],
        'facebook'   => ['facebook', 'facebookurl', 'facebookprofile'],
        'instagram'  => ['instagram', 'instagramurl', 'instagramhandle', 'instagramprofile'],
        'tags'       => ['tags', 'labels', 'groups', 'categories', 'category', 'grouptags', 'grouplabels'],
        'notes'      => ['notes', 'note', 'comments', 'comment', 'memo', 'description', 'remarks'],
    ];

    /** The fixed columns a .vcf file is turned into. @var list<string> */
    public const VCF_HEADERS = ['Name', 'Email', 'Phone', 'Mobile', 'Company', 'Job title', 'Street', 'Town', 'Postcode', 'Website', 'LinkedIn', 'Facebook', 'Instagram', 'Notes', 'Tags'];

    private const VCF_MAPPING = ['name', 'email', 'phone', 'mobile', 'company', 'job_title', 'address', 'town', 'postcode', 'website', 'linkedin', 'facebook', 'instagram', 'notes', 'tags'];

    // ==================================================================
    // Reading a file
    // ==================================================================

    /**
     * Reads an uploaded file.
     *
     * @return array{kind: string, headers: list<string>, rows: list<list<string>>, mapping: list<string>}|array{error: string}
     */
    public static function parse(string $bytes, string $fileName = ''): array
    {
        if ($bytes === '' || trim($bytes) === '') {
            return ['error' => 'That file is empty.'];
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            return ['error' => 'That file is too big. Please keep it under ' . (int) (self::MAX_BYTES / 1048576) . ' MB, or split it into smaller files.'];
        }

        // A real Excel workbook (.xlsx and .xls) is a zip or an old binary file, not text. Say what to do rather than showing junk.
        if (preg_match('/\.xlsx?$/i', $fileName) === 1 || str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            return ['error' => 'That is an Excel file, which we cannot read directly. Please save it as a CSV first: in Excel choose File, Save As, then CSV UTF-8 (Comma delimited), and upload that file instead.'];
        }

        $text = self::utf8($bytes);
        $isVcf = preg_match('/\.vcf$/i', $fileName) === 1 || preg_match('/^\s*BEGIN:VCARD/i', $text) === 1;

        $parsed = $isVcf ? self::parse_vcf($text) : self::parse_csv($text);

        if (isset($parsed['error'])) {
            return $parsed;
        }

        if ($parsed['rows'] === []) {
            return ['error' => $isVcf ? 'No contacts were found in that file.' : 'That file has a header row but no people in it.'];
        }

        if (count($parsed['rows']) > self::MAX_ROWS) {
            return ['error' => 'That file has more than ' . number_format(self::MAX_ROWS) . ' people. Please split it into files of ' . number_format(self::MAX_ROWS) . ' or fewer and import them one at a time.'];
        }

        return ['kind' => $isVcf ? 'vcf' : 'csv'] + $parsed;
    }

    /** The columns of the blank spreadsheet people can download, and what each one is for. @var list<array{0: string, 1: string}> */
    public const TEMPLATE_COLUMNS = [
        ['Name', 'Their full name, for example Sam Smith. You can use First name and Last name columns instead.'],
        ['Email', 'One email address, for example sam@example.com.'],
        ['Phone', 'Any phone number, with or without spaces. A Mobile column works too.'],
        ['Company', 'Where they work, if you want to keep it.'],
        ['Notes', 'Anything you want to remember about them. It goes into their notes.'],
        ['Tags', 'Words to group people by, separated by commas, for example friend, newsletter.'],
    ];

    /** A blank spreadsheet (CSV) with the headings this importer reads at once, and two made-up example rows to copy from. */
    public static function template_csv(): string
    {
        $line = static fn (array $cells): string => implode(',', array_map([YourPWR_Card_Hub::class, 'csv_cell'], array_map('strval', $cells))) . "\r\n";

        return "\xEF\xBB\xBF"
            . $line(array_column(self::TEMPLATE_COLUMNS, 0))
            . $line(['Sam Example', 'sam@example.com', '07700 900123', 'Example Ltd', 'Met at the market. Delete this example row.', 'friend, newsletter'])
            . $line(['Jo Example', 'jo@example.com', '', '', 'Delete this example row too.', '']);
    }

    /** The text as UTF-8: a byte-order mark is dropped, and a Windows (Excel "CSV") file is converted. */
    public static function utf8(string $bytes): string
    {
        if (strncmp($bytes, "\xEF\xBB\xBF", 3) === 0) {
            $bytes = substr($bytes, 3);
        }

        if (strncmp($bytes, "\xFF\xFE", 2) === 0 && function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        }

        if (strncmp($bytes, "\xFE\xFF", 2) === 0 && function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }

        if (function_exists('mb_check_encoding') && !mb_check_encoding($bytes, 'UTF-8')) {
            return (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        return $bytes;
    }

    /**
     * @return array{headers: list<string>, rows: list<list<string>>, mapping: list<string>}|array{error: string}
     */
    public static function parse_csv(string $text): array
    {
        $delimiter = self::delimiter($text);
        $handle = new SplTempFileObject();
        $handle->fwrite($text);
        $handle->rewind();

        $all = [];

        while (!$handle->eof()) {
            $cells = $handle->fgetcsv($delimiter, '"', '');

            if (!is_array($cells) || $cells === [null] || $cells === []) {
                continue;
            }

            $row = array_map(static fn ($c): string => self::cell((string) $c), $cells);

            if (implode('', $row) === '') {
                continue;
            }

            $all[] = $row;

            if (count($all) > self::MAX_ROWS + 5) {
                break;
            }
        }

        if ($all === []) {
            return ['error' => 'That file is empty.'];
        }

        $first = $all[0];
        $headerless = false;

        foreach ($first as $value) {
            if (strpos($value, '@') !== false && filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $headerless = true;
            }
        }

        $width = max(array_map('count', $all));
        $headers = [];

        if ($headerless) {
            for ($i = 1; $i <= $width; $i++) {
                $headers[] = 'Column ' . $i;
            }

            $rows = $all;
        } else {
            for ($i = 0; $i < $width; $i++) {
                $h = trim((string) ($first[$i] ?? ''));
                $headers[] = $h !== '' ? $h : 'Column ' . ($i + 1);
            }

            $rows = array_slice($all, 1);
        }

        $out = [];

        foreach ($rows as $row) {
            $row = array_slice(array_pad($row, count($headers), ''), 0, count($headers));
            $out[] = $row;
        }

        return ['headers' => $headers, 'rows' => $out, 'mapping' => self::automap($headers)];
    }

    /** Comma, semicolon or tab: whichever the first line uses most outside quotes (UK Excel often saves with semicolons). */
    public static function delimiter(string $text): string
    {
        $line = '';
        $quoted = false;
        $length = strlen($text);

        for ($i = 0; $i < $length && $i < 4000; $i++) {
            $ch = $text[$i];

            if ($ch === '"') {
                $quoted = !$quoted;
            }

            if (!$quoted && ($ch === "\n" || $ch === "\r")) {
                if (trim($line) !== '') {
                    break;
                }

                $line = '';
                continue;
            }

            if (!$quoted) {
                $line .= $ch;
            }
        }

        $best = ',';
        $most = 0;

        foreach ([',', ';', "\t"] as $candidate) {
            $n = substr_count($line, $candidate);

            if ($n > $most) {
                $most = $n;
                $best = $candidate;
            }
        }

        return $best;
    }

    /** One cell: control characters removed, and not longer than CELL_MAX. */
    private static function cell(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
        $value = trim($value);

        return function_exists('mb_substr') ? mb_substr($value, 0, self::CELL_MAX) : substr($value, 0, self::CELL_MAX);
    }

    // ------------------------------------------------------------------
    // Phone-book files (.vcf)
    // ------------------------------------------------------------------

    /**
     * Reads a file of one or many contact cards (vCard 2.1, 3.0 or 4.0), the kind
     * iPhone, Android, Google Contacts and Outlook all export.
     *
     * @return array{headers: list<string>, rows: list<list<string>>, mapping: list<string>}|array{error: string}
     */
    public static function parse_vcf(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Soft line breaks in quoted-printable values (version 2.1), then the ordinary folded lines.
        $text = preg_replace('/=\n(?=[ \t]?[^\n]*)/', '=' . "\x01", $text) ?? $text;
        $text = preg_replace('/\n[ \t]/', '', $text) ?? $text;
        $text = str_replace('=' . "\x01", '', $text);

        $rows = [];
        $card = null;

        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line);

            if (strcasecmp($line, 'BEGIN:VCARD') === 0) {
                $card = [];
                continue;
            }

            if (strcasecmp($line, 'END:VCARD') === 0) {
                if ($card !== null) {
                    $row = self::vcard_row($card);

                    if (array_filter($row, static fn (string $c): bool => $c !== '') !== []) {
                        $rows[] = $row;
                    }
                }

                $card = null;
                continue;
            }

            if ($card === null || $line === '' || strpos($line, ':') === false) {
                continue;
            }

            [$left, $value] = explode(':', $line, 2);
            $parts = explode(';', $left);
            $name = strtoupper((string) array_shift($parts));

            if (strpos($name, '.') !== false) {
                $name = substr($name, (int) strrpos($name, '.') + 1);
            }

            $params = [];

            foreach ($parts as $part) {
                if (strpos($part, '=') !== false) {
                    [$k, $v] = explode('=', $part, 2);
                    $params[strtoupper($k)][] = strtoupper(trim($v, '"'));
                } elseif ($part !== '') {
                    $params['TYPE'][] = strtoupper($part);
                }
            }

            $value = self::vcf_decode($value, $params);
            $card[] = ['name' => $name, 'params' => $params, 'value' => $value];

            if (count($rows) > self::MAX_ROWS + 5) {
                break;
            }
        }

        if ($rows === []) {
            return ['error' => 'No contacts were found in that file.'];
        }

        return ['headers' => self::VCF_HEADERS, 'rows' => $rows, 'mapping' => self::VCF_MAPPING];
    }

    /** @param array<string, list<string>> $params */
    private static function vcf_decode(string $value, array $params): string
    {
        $encoding = implode(',', $params['ENCODING'] ?? []);

        if (strpos($encoding, 'QUOTED-PRINTABLE') !== false || strpos($encoding, 'QP') !== false) {
            $value = quoted_printable_decode($value);
        }

        $charset = strtoupper((string) (($params['CHARSET'] ?? [''])[0]));

        if ($charset !== '' && $charset !== 'UTF-8' && $charset !== 'UTF8' && function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($value, 'UTF-8', $charset);
            $value = is_string($converted) ? $converted : $value;
        } elseif (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
            $value = (string) mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }

        return $value;
    }

    /** Takes the escapes (\, \; \\ \n) out of one vCard text part. */
    private static function vcf_text(string $value, bool $keepBreaks = false): string
    {
        $value = preg_replace('/\\\\[nN]/', $keepBreaks ? "\n" : ' ', $value) ?? $value;

        return self::cell(str_replace(['\\,', '\\;', '\\\\'], [',', ';', '\\'], $value));
    }

    /** Splits a structured value (N, ADR, ORG) at its unescaped semicolons. @return list<string> */
    private static function vcf_parts(string $value): array
    {
        $parts = preg_split('/(?<!\\\\);/', $value) ?: [];

        return array_map(static fn (string $p): string => self::vcf_text($p), $parts);
    }

    /** @param list<array{name: string, params: array<string, list<string>>, value: string}> $card @return list<string> */
    private static function vcard_row(array $card): array
    {
        $name = '';
        $given = '';
        $email = '';
        $mobile = '';
        $phone = '';
        $company = '';
        $title = '';
        $street = '';
        $town = '';
        $postcode = '';
        $website = '';
        $links = ['linkedin' => '', 'facebook' => '', 'instagram' => ''];
        $notes = '';
        $tags = '';

        foreach ($card as $prop) {
            $v = $prop['value'];
            $types = $prop['params']['TYPE'] ?? [];

            switch ($prop['name']) {
                case 'FN':
                    $name = $name !== '' ? $name : self::vcf_text($v);
                    break;
                case 'N':
                    $p = self::vcf_parts($v);
                    $given = trim(implode(' ', array_filter([(string) ($p[3] ?? ''), (string) ($p[1] ?? ''), (string) ($p[2] ?? ''), (string) ($p[0] ?? '')])));
                    break;
                case 'EMAIL':
                    $email = $email !== '' && !in_array('PREF', $types, true) ? $email : self::vcf_text($v);
                    break;
                case 'TEL':
                    $number = self::vcf_text(preg_replace('/^tel:/i', '', $v) ?? $v);

                    if (in_array('CELL', $types, true) || in_array('MOBILE', $types, true) || in_array('IPHONE', $types, true)) {
                        $mobile = $mobile !== '' ? $mobile : $number;
                    } else {
                        $phone = $phone !== '' ? $phone : $number;
                    }
                    break;
                case 'ORG':
                    $company = $company !== '' ? $company : (self::vcf_parts($v)[0] ?? '');
                    break;
                case 'TITLE':
                    $title = $title !== '' ? $title : self::vcf_text($v);
                    break;
                case 'ADR':
                    $p = self::vcf_parts($v);
                    $street = $street !== '' ? $street : trim(implode(', ', array_filter([(string) ($p[1] ?? ''), (string) ($p[2] ?? '')])));
                    $town = $town !== '' ? $town : (string) ($p[3] ?? '');
                    $postcode = $postcode !== '' ? $postcode : (string) ($p[5] ?? '');
                    break;
                case 'URL':
                    $url = self::vcf_text($v);
                    $matched = false;

                    foreach (array_keys($links) as $network) {
                        if (stripos($url, $network) !== false) {
                            $links[$network] = $links[$network] !== '' ? $links[$network] : $url;
                            $matched = true;
                        }
                    }

                    if (!$matched) {
                        $website = $website !== '' ? $website : $url;
                    }
                    break;
                case 'X-SOCIALPROFILE':
                    foreach (array_keys($links) as $network) {
                        if (in_array(strtoupper($network), $types, true) || stripos($v, $network) !== false) {
                            $links[$network] = $links[$network] !== '' ? $links[$network] : self::vcf_text($v);
                        }
                    }
                    break;
                case 'NOTE':
                    $notes = $notes !== '' ? $notes : self::vcf_text($v, true);
                    break;
                case 'CATEGORIES':
                    $tags = $tags !== '' ? $tags : self::vcf_text($v);
                    break;
            }
        }

        return [$name !== '' ? $name : $given, $email, $phone, $mobile, $company, $title, $street, $town, $postcode, $website, $links['linkedin'], $links['facebook'], $links['instagram'], $notes, $tags];
    }

    // ==================================================================
    // Matching columns
    // ==================================================================

    /**
     * Guesses which field each column holds from its heading.
     *
     * @param list<string> $headers
     * @return list<string> a field key (see FIELDS) for each column, or '' for none
     */
    public static function automap(array $headers): array
    {
        $lookup = [];

        foreach (self::ALIASES as $field => $aliases) {
            foreach ($aliases as $alias) {
                $lookup[$alias] = $field;
            }
        }

        $mapping = [];
        $used = [];

        foreach ($headers as $header) {
            $key = preg_replace('/[^a-z0-9]+/', '', strtolower($header)) ?? '';
            $field = $lookup[$key] ?? '';

            // Two columns for one field (two emails, say): the first one wins; the rest are left for the advisor to decide.
            if ($field !== '' && isset($used[$field])) {
                $field = '';
            }

            if ($field !== '') {
                $used[$field] = true;
            }

            $mapping[] = $field;
        }

        // A lone "Name" column and also first/last: keep first and last.
        if (isset($used['first_name']) && isset($used['last_name'])) {
            foreach ($mapping as $i => $field) {
                if ($field === 'name') {
                    $mapping[$i] = '';
                }
            }
        }

        return $mapping;
    }

    /**
     * Checks a mapping the advisor sent: one known choice per column. A choice may also be "cf_<id>", one of
     * the advisor's own fields (Pro), when that id is in $custom.
     *
     * @param list<string> $headers
     * @param array<int|string, mixed> $posted
     * @param array<int, array<string, mixed>> $custom the fields an import can fill, by id (see custom_fields_for())
     * @return list<string>
     */
    public static function clean_mapping(array $headers, array $posted, array $custom = []): array
    {
        $out = [];

        foreach (array_keys($headers) as $i) {
            $choice = (string) ($posted[$i] ?? '');
            $isCustom = preg_match('/^cf_(\d{1,12})$/', $choice, $m) === 1 && isset($custom[(int) $m[1]]);
            $out[] = isset(self::FIELDS[$choice]) || $choice === self::KEEP || $isCustom ? $choice : '';
        }

        return $out;
    }

    /**
     * The advisor's own fields on people that an import can fill (Pro; none otherwise), by id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function custom_fields_for(int $advisorId): array
    {
        $out = [];

        return $out;
    }

    /**
     * Matches columns the standard guess left alone to the advisor's own fields by heading, so a file that
     * came out of the CSV download goes back in the same way.
     *
     * @param list<string> $headers
     * @param list<string> $mapping
     * @param array<int, array<string, mixed>> $custom
     * @return list<string>
     */
    public static function automap_custom(array $headers, array $mapping, array $custom): array
    {

        return $mapping;
    }

    // ==================================================================
    // Cleaning one row
    // ==================================================================

    /**
     * Turns one row into a contact, or says why it cannot be one.
     *
     * @param list<string> $row
     * @param list<string> $headers
     * @param list<string> $mapping
     * @param string $importTag the tag every person in this import gets
     * @param array<int, array<string, mixed>> $fields the advisor's own fields a column may be matched to (see custom_fields_for())
     * @return array{contact: array<string, mixed>|null, reject: string, warnings: list<string>}
     */
    public static function build(array $row, array $headers, array $mapping, string $importTag = '', array $fields = []): array
    {
        $v = [];
        $keep = [];
        $warnings = [];

        foreach ($mapping as $i => $field) {
            $value = (string) ($row[$i] ?? '');

            if ($value === '') {
                continue;
            }

            if ($field === self::KEEP) {
                $keep[] = (string) ($headers[$i] ?? 'Column ' . ($i + 1)) . ': ' . $value;
            } elseif ($field !== '' && !isset($v[$field])) {
                $v[$field] = $value;
            }
        }

        $reject = static fn (string $why): array => ['contact' => null, 'reject' => $why, 'warnings' => $warnings];

        $name = self::line($v['name'] ?? '');

        if ($name === '') {
            $name = trim(self::line($v['first_name'] ?? '') . ' ' . self::line($v['last_name'] ?? ''));
        }

        $emailRaw = strtolower(trim((string) preg_replace('/^mailto:/i', '', trim((string) ($v['email'] ?? '')))));

        if ($emailRaw !== '' && (strlen($emailRaw) > 190 || !self::valid_email($emailRaw))) {
            return $reject('The email address is not valid.');
        }

        if ($name === '' && $emailRaw !== '') {
            $local = (string) strtok($emailRaw, '@');
            $name = ucwords(trim((string) preg_replace('/[._\-]+/', ' ', $local)));
        }

        if ($name === '' && $emailRaw === '') {
            return $reject('There is no name or email address.');
        }

        if (self::length($name) > 190) {
            return $reject('The name is longer than 190 characters.');
        }

        $company = self::line($v['company'] ?? '');
        $title = self::line($v['job_title'] ?? '');

        if (self::length($company) > 190 || self::length($title) > 190) {
            return $reject('The company or job title is longer than 190 characters.');
        }

        $phoneRaw = $v['phone'] ?? '';
        $mobileRaw = $v['mobile'] ?? '';
        $phone = self::tidy_phone($mobileRaw !== '' ? $mobileRaw : $phoneRaw);
        $other = self::tidy_phone($mobileRaw !== '' ? $phoneRaw : '');

        if (($mobileRaw !== '' || $phoneRaw !== '') && $phone === '') {
            $warnings[] = 'A phone number was not usable and was left out.';
        }

        if ($other !== '' && $other !== $phone) {
            $keep[] = 'Other phone: ' . $other;
        }

        $address = trim(implode(', ', array_filter([self::line($v['address'] ?? ''), self::line($v['address_2'] ?? ''), self::line($v['town'] ?? ''), self::line($v['postcode'] ?? '')], static fn (string $p): bool => $p !== '')));

        if (self::length($address) > 300) {
            return $reject('The address is longer than 300 characters.');
        }

        $notes = self::note_text(trim(implode("\n", array_filter([(string) ($v['notes'] ?? ''), implode("\n", $keep)], static fn (string $p): bool => trim($p) !== ''))));

        if (self::length($notes) > 2000) {
            return $reject('The notes are longer than 2,000 characters.');
        }

        $links = [];

        foreach (['website', 'linkedin', 'facebook', 'instagram'] as $key) {
            $url = YourPWR_Contact_Repository::clean_url((string) ($v[$key] ?? ''));

            if ($url === '' && ($v[$key] ?? '') !== '' && preg_match('#^(www\.|[a-z0-9-]+\.[a-z]{2,})#i', (string) $v[$key])) {
                $url = YourPWR_Contact_Repository::clean_url('https://' . preg_replace('#^//#', '', (string) $v[$key]));
            }

            if ($url !== '') {
                $links[$key] = $url;
            }
        }

        $tags = YourPWR_Contact_Repository::normalise_tags(array_merge(
            $importTag !== '' ? [$importTag] : [],
            preg_split('/[,;|\n]+/', (string) ($v['tags'] ?? '')) ?: []
        ));

        $custom = [];

        return [
            'contact'  => [
                'name'     => $name,
                'email'    => $emailRaw,
                'phone'    => $phone,
                'company'  => $company,
                'job_title' => $title,
                'address'  => $address,
                'socials'  => $links,
                'notes'    => $notes,
                'tags'     => $tags,
                'custom'   => $custom,
            ],
            'reject'   => '',
            'warnings' => $warnings,
        ];
    }

    /** One line of text, with any leading = + - or @ taken off so it can never start a spreadsheet formula. */
    public static function line(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return trim((string) preg_replace('/^[=+\-@\s]+/u', '', $value));
    }

    /** Text with line breaks kept, and every line cleaned of a leading = + - or @. */
    public static function note_text(string $value): string
    {
        $lines = preg_split('/\R/', $value) ?: [];

        return trim(implode("\n", array_map(static fn (string $l): string => trim((string) preg_replace('/^[=+\-@\s]+/u', '', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $l) ?? '')), $lines)));
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    private static function valid_email(string $email): bool
    {
        return function_exists('is_email') ? (bool) is_email($email) : (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    /**
     * A phone number tidied up, with UK numbers read as UK: "+44 (0)7700 900123",
     * "0044 7700 900123" and "7700900123" (the leading 0 that Excel drops) all
     * become a UK mobile; other numbers keep their digits. Returns '' when it
     * is not a usable number (fewer than 7 or more than 15 digits).
     */
    public static function tidy_phone(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        $plus = strncmp($raw, '+', 1) === 0;
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (strncmp($digits, '0044', 4) === 0) {
            $digits = '44' . substr($digits, 4);
            $plus = true;
        }

        if ($plus && strncmp($digits, '440', 3) === 0) {
            $digits = '44' . substr($digits, 3);
        }

        if (!$plus && strlen($digits) === 12 && strncmp($digits, '44', 2) === 0) {
            $plus = true;
        }

        if (!$plus && strlen($digits) === 10 && $digits[0] === '7') {
            $digits = '0' . $digits;
        }

        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return '';
        }

        if ($plus && strncmp($digits, '447', 3) === 0 && strlen($digits) === 12) {
            return '+44 ' . substr($digits, 2, 4) . ' ' . substr($digits, 6);
        }

        if (!$plus && strncmp($digits, '07', 2) === 0 && strlen($digits) === 11) {
            return substr($digits, 0, 5) . ' ' . substr($digits, 5);
        }

        return ($plus ? '+' : '') . $digits;
    }

    // ==================================================================
    // Deciding what to do with each row
    // ==================================================================

    /**
     * Works out what an import would do, without changing anything: how many
     * people would be added, updated, skipped or turned away.
     *
     * @param list<list<string>> $rows
     * @param list<string> $headers
     * @param list<string> $mapping
     * @param array{email: array<string, int>, namephone: array<string, int>} $index what the advisor already holds
     * @param array<int, array<string, mixed>> $fields the advisor's own fields a column may be matched to
     * @return array{add: int, update: int, skip: int, reject: int, warnings: int, rejected: list<array{row: int, reason: string}>, sample: list<array<string, mixed>>}
     */
    public static function plan(array $rows, array $headers, array $mapping, string $duplicates, array $index, string $importTag = '', array $fields = []): array
    {
        $out = ['add' => 0, 'update' => 0, 'skip' => 0, 'reject' => 0, 'warnings' => 0, 'rejected' => [], 'sample' => []];
        $pseudo = -1;

        foreach ($rows as $n => $row) {
            $built = self::build($row, $headers, $mapping, $importTag, $fields);
            $result = self::decide($built, $duplicates, $index, $pseudo);

            $out[$result['action']]++;
            $out['warnings'] += count($built['warnings']);

            if ($result['action'] === 'reject') {
                $out['rejected'][] = ['row' => $n + 2, 'reason' => $built['reject']];
            }

            if (count($out['sample']) < 8) {
                $out['sample'][] = ['row' => $n + 2, 'action' => $result['action'], 'reason' => $result['reason'] !== '' ? $result['reason'] : $built['reject'], 'contact' => $built['contact']];
            }
        }

        return $out;
    }

    /**
     * What to do with one built row: add, update (fill blanks), skip or reject.
     * Updates $index (and $pseudo, a counter of stand-in ids for people added
     * during a dry run).
     *
     * @param array{contact: array<string, mixed>|null, reject: string, warnings: list<string>} $built
     * @param array{email: array<string, int>, namephone: array<string, int>} $index
     * @return array{action: string, existing: ?int, reason: string}
     */
    public static function decide(array $built, string $duplicates, array &$index, int &$pseudo, ?int $newId = null): array
    {
        if ($built['contact'] === null) {
            return ['action' => 'reject', 'existing' => null, 'reason' => $built['reject']];
        }

        $c = $built['contact'];
        $existing = null;

        if ($c['email'] !== '' && isset($index['email'][$c['email']])) {
            $existing = $index['email'][$c['email']];
        } else {
            $key = YourPWR_Contact_Repository::namephone_key((string) $c['name'], (string) $c['phone']);

            if ($key !== '' && isset($index['namephone'][$key])) {
                $existing = $index['namephone'][$key];
            }
        }

        if ($existing !== null && $duplicates !== 'add') {
            if ($duplicates === 'blank' && $existing > 0) {
                return ['action' => 'update', 'existing' => $existing, 'reason' => 'Already in your contacts'];
            }

            return ['action' => 'skip', 'existing' => $existing, 'reason' => $existing > 0 ? 'Already in your contacts' : 'Repeated in this file'];
        }

        // A new person: remember them, so a repeat later in the same file is seen as one.
        $id = $newId ?? $pseudo--;
        YourPWR_Contact_Repository::index_row($index, $id, (string) $c['name'], (string) $c['email'], (string) $c['phone']);

        return ['action' => 'add', 'existing' => null, 'reason' => ''];
    }

    // ==================================================================
    // An import's life: upload, match, dry run, run in batches, undo
    // ==================================================================

    /**
     * Keeps an uploaded file as a new import (the advisor's earlier unfinished
     * imports are dropped). Returns the import, or an error to show.
     *
     * @return array<string, mixed>|array{error: string}
     */
    public static function start(int $advisorId, string $bytes, string $fileName): array
    {
        global $wpdb;

        $parsed = self::parse($bytes, $fileName);

        if (isset($parsed['error'])) {
            return $parsed;
        }

        if ($parsed['kind'] === 'csv') {
            $parsed['mapping'] = self::automap_custom($parsed['headers'], $parsed['mapping'], self::custom_fields_for($advisorId));
        }

        self::purge_old();
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE advisor_id = %d AND status IN ('uploaded', 'planned', 'running')", YourPWR_Contact_Repository::imports_table(), $advisorId));

        $now = gmdate('Y-m-d H:i:s');
        $name = preg_replace('/[^\p{L}\p{N} ._\-()]+/u', '', basename($fileName)) ?? '';
        $ok = $wpdb->insert(YourPWR_Contact_Repository::imports_table(), [
            'advisor_id' => $advisorId,
            'batch'      => bin2hex(random_bytes(8)),
            'file_name'  => function_exists('mb_substr') ? mb_substr((string) $name, 0, 190) : substr((string) $name, 0, 190),
            'kind'       => $parsed['kind'],
            'status'     => 'uploaded',
            'headers'    => (string) wp_json_encode($parsed['headers']),
            'data'       => (string) wp_json_encode($parsed['rows']),
            'mapping'    => (string) wp_json_encode($parsed['mapping']),
            'options'    => (string) wp_json_encode(['duplicates' => 'skip', 'tag' => 'Imported ' . gmdate('M Y'), 'webhook' => false]),
            'result'     => '',
            'total'      => count($parsed['rows']),
            'progress'   => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (!$ok) {
            return ['error' => 'The file could not be kept. Please try again.'];
        }

        return self::find((int) $wpdb->insert_id, $advisorId) ?? ['error' => 'The file could not be kept. Please try again.'];
    }

    /** @return array<string, mixed>|null one of this advisor's imports, with its lists decoded */
    public static function find(int $id, int $advisorId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d AND advisor_id = %d', YourPWR_Contact_Repository::imports_table(), $id, $advisorId), ARRAY_A);

        if (!is_array($row)) {
            return null;
        }

        foreach (['headers', 'mapping', 'options', 'result'] as $key) {
            $decoded = json_decode((string) ($row[$key] ?? ''), true);
            $row[$key] = is_array($decoded) ? $decoded : [];
        }

        $row['rows_loaded'] = false;

        return $row;
    }

    /** @return array<string, mixed>|null the advisor's most recent import that is not finished or undone */
    public static function open_for(int $advisorId): ?array
    {
        global $wpdb;

        $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE advisor_id = %d AND status IN ('uploaded', 'planned', 'running') ORDER BY id DESC LIMIT 1", YourPWR_Contact_Repository::imports_table(), $advisorId));

        return $id > 0 ? self::find($id, $advisorId) : null;
    }

    /** @return list<array<string, mixed>> the advisor's finished imports, newest first (they can be undone for KEEP_DAYS days) */
    public static function history(int $advisorId, int $limit = 10): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare("SELECT id FROM %i WHERE advisor_id = %d AND status IN ('done', 'undone') ORDER BY id DESC LIMIT %d", YourPWR_Contact_Repository::imports_table(), $advisorId, max(1, $limit)), ARRAY_A);
        $out = [];

        foreach (is_array($rows) ? $rows : [] as $r) {
            $import = self::find((int) $r['id'], $advisorId);

            if ($import !== null) {
                $out[] = $import;
            }
        }

        return $out;
    }

    /** @return list<list<string>> */
    private static function rows_of(int $id, int $advisorId): array
    {
        global $wpdb;

        $json = (string) $wpdb->get_var($wpdb->prepare('SELECT data FROM %i WHERE id = %d AND advisor_id = %d', YourPWR_Contact_Repository::imports_table(), $id, $advisorId));
        $rows = json_decode($json, true);

        return is_array($rows) ? $rows : [];
    }

    /** @return list<list<string>> the first few rows of an upload, for the matching screen */
    public static function sample_rows(int $advisorId, int $id, int $count = 3): array
    {
        return array_slice(self::rows_of($id, $advisorId), 0, max(1, $count));
    }

    /**
     * Saves how the columns are matched and what to do with duplicates, then
     * works out the dry run. Nothing is added yet.
     *
     * @param array<int|string, mixed> $post mapping[] (a field for each column), duplicates, tag, webhook
     * @return array<string, mixed>|null the import with its plan, or null if it is not found or already running
     */
    public static function plan_import(int $advisorId, int $id, array $post): ?array
    {
        global $wpdb;

        $import = self::find($id, $advisorId);

        if ($import === null || !in_array($import['status'], ['uploaded', 'planned'], true)) {
            return null;
        }

        $mapping = $import['kind'] === 'vcf' ? self::VCF_MAPPING : self::clean_mapping($import['headers'], is_array($post['mapping'] ?? null) ? $post['mapping'] : [], self::custom_fields_for($advisorId));
        $duplicates = isset(self::DUPLICATES[(string) ($post['duplicates'] ?? '')]) ? (string) $post['duplicates'] : 'skip';
        $tag = YourPWR_Contact_Repository::tag_text((string) ($post['tag'] ?? ''));
        $options = ['duplicates' => $duplicates, 'tag' => $tag, 'webhook' => !empty($post['webhook']), 'consent' => !empty($post['consent'])];

        $plan = self::plan(self::rows_of($id, $advisorId), $import['headers'], $mapping, $duplicates, YourPWR_Contact_Repository::duplicate_index($advisorId), $tag, self::custom_fields_for($advisorId));

        $wpdb->update(YourPWR_Contact_Repository::imports_table(), [
            'status'     => 'planned',
            'mapping'    => (string) wp_json_encode($mapping),
            'options'    => (string) wp_json_encode($options),
            'result'     => (string) wp_json_encode(['plan' => $plan]),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id, 'advisor_id' => $advisorId]);

        return self::find($id, $advisorId);
    }

    /**
     * Does the next batch (BATCH rows) of a planned import. Call again until
     * 'done' is true. Contacts are added with no consent recorded, source
     * "import" and the import's batch id, so the whole import can be undone.
     *
     * @return array{done: bool, progress: int, total: int, error: string}
     */
    public static function run_batch(int $advisorId, int $id): array
    {
        global $wpdb;

        $import = self::find($id, $advisorId);
        $fail = static fn (string $why): array => ['done' => false, 'progress' => 0, 'total' => 0, 'error' => $why];

        if ($import === null || !in_array($import['status'], ['planned', 'running'], true)) {
            return $fail('That import is not ready to run.');
        }

        $rows = self::rows_of($id, $advisorId);
        $total = count($rows);
        $start = (int) $import['progress'];
        $slice = array_slice($rows, $start, self::BATCH, true);
        $options = $import['options'] + ['duplicates' => 'skip', 'tag' => '', 'webhook' => false];
        $result = $import['result'];
        $tally = is_array($result['tally'] ?? null) ? $result['tally'] : ['add' => 0, 'update' => 0, 'skip' => 0, 'reject' => 0, 'warnings' => 0];
        $rejected = is_array($result['rejected'] ?? null) ? $result['rejected'] : [];
        $index = YourPWR_Contact_Repository::duplicate_index($advisorId);
        $pseudo = -1;
        $fields = self::custom_fields_for($advisorId);

        foreach ($slice as $n => $row) {
            $built = self::build($row, $import['headers'], $import['mapping'], (string) $options['tag'], $fields);
            $choice = self::decide($built, (string) $options['duplicates'], $index, $pseudo, 0);
            $tally['warnings'] += count($built['warnings']);

            if ($choice['action'] === 'add') {
                $contact = $built['contact'];
                $newId = YourPWR_Contact_Repository::create([
                    'advisor_id' => $advisorId,
                    'name'       => $contact['name'],
                    'email'      => $contact['email'],
                    'phone'      => $contact['phone'],
                    'company'    => $contact['company'],
                    'job_title'  => $contact['job_title'],
                    'address'    => $contact['address'],
                    'socials'    => $contact['socials'] !== [] ? $contact['socials'] : null,
                    'notes'      => $contact['notes'],
                    'tags'       => $contact['tags'],
                    'source'     => 'import',
                    'source_ref' => (string) $import['batch'],
                    'status'     => 'new',
                ]);

                if ($newId === null) {
                    $tally['reject']++;
                    $rejected[] = ['row' => $n + 2, 'reason' => 'It could not be saved.', 'cells' => $row];
                    continue;
                }

                // decide() already noted this person in $index, so a repeat later in the file is skipped (as the dry run said).
                $tally['add']++;


            } elseif ($choice['action'] === 'update') {
                self::fill_blanks((int) $choice['existing'], $advisorId, (array) $built['contact']);
                $tally['update']++;

            } elseif ($choice['action'] === 'skip') {
                $tally['skip']++;
            } else {
                $tally['reject']++;
                $rejected[] = ['row' => $n + 2, 'reason' => (string) $built['reject'], 'cells' => $row];
            }
        }

        $progress = min($total, $start + count($slice));
        $done = $progress >= $total;
        $result['tally'] = $tally;
        $result['rejected'] = $rejected;

        $fields = ['status' => $done ? 'done' : 'running', 'progress' => $progress, 'result' => (string) wp_json_encode($result), 'updated_at' => gmdate('Y-m-d H:i:s')];

        if ($done) {
            // The people are in the contact list now; the uploaded copy is not kept.
            $fields['data'] = '';
        }

        $wpdb->update(YourPWR_Contact_Repository::imports_table(), $fields, ['id' => $id, 'advisor_id' => $advisorId]);

        return ['done' => $done, 'progress' => $progress, 'total' => $total, 'error' => ''];
    }

    /**
     * "Fill in only what is empty": adds to a person already held what they were
     * missing, and never changes what is there.
     *
     * @param array<string, mixed> $c a built contact
     */
    private static function fill_blanks(int $contactId, int $advisorId, array $c): void
    {
        $row = YourPWR_Contact_Repository::find($contactId, $advisorId);

        if ($row === null) {
            return;
        }

        $d = [];

        foreach (['phone' => 'person_phone', 'company' => 'company', 'job_title' => 'job_title', 'address' => 'address'] as $key => $column) {
            if (trim((string) $row[$column]) === '' && (string) $c[$key] !== '') {
                $d[$key] = $c[$key];
            }
        }

        if (trim((string) $row['person_email']) === '' && (string) $c['email'] !== '') {
            $d['email'] = $c['email'];
        }

        $links = YourPWR_Contact_Repository::links_of($row);

        foreach ((array) $c['socials'] as $key => $url) {
            if (!isset($links[$key])) {
                $d[$key] = $url;
            }
        }

        if ($d !== []) {
            YourPWR_Contact_Repository::save_details($contactId, $advisorId, $d);
        }

        if (trim((string) $row['notes']) === '' && trim((string) $c['notes']) !== '') {
            YourPWR_Contact_Repository::set_notes($contactId, $advisorId, (string) $c['notes']);
        }

        if ((string) $c['tags'] !== '') {
            YourPWR_Contact_Repository::add_tags($contactId, $advisorId, (string) $c['tags']);
        }
    }

    /** Reverses a finished import: removes the people it added (and their notes). Returns how many, or null if it cannot be undone. */
    public static function undo(int $advisorId, int $id): ?int
    {
        global $wpdb;

        $import = self::find($id, $advisorId);

        if ($import === null || $import['status'] !== 'done') {
            return null;
        }

        $removed = YourPWR_Contact_Repository::delete_import_batch($advisorId, (string) $import['batch']);
        $result = $import['result'];
        $result['undone'] = $removed;

        $wpdb->update(YourPWR_Contact_Repository::imports_table(), ['status' => 'undone', 'result' => (string) wp_json_encode($result), 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id, 'advisor_id' => $advisorId]);

        return $removed;
    }

    /** Throws an import away without adding anyone (only before it has run). */
    public static function cancel(int $advisorId, int $id): bool
    {
        global $wpdb;

        $import = self::find($id, $advisorId);

        if ($import === null || !in_array($import['status'], ['uploaded', 'planned'], true)) {
            return false;
        }

        return (int) $wpdb->delete(YourPWR_Contact_Repository::imports_table(), ['id' => $id, 'advisor_id' => $advisorId]) > 0;
    }

    /**
     * The rows that were turned away, as a CSV the advisor can fix and bring back:
     * the row number, the reason, then the original columns.
     */
    public static function rejected_csv(int $advisorId, int $id): ?string
    {
        $import = self::find($id, $advisorId);

        if ($import === null) {
            return null;
        }

        $rejected = is_array($import['result']['rejected'] ?? null) ? $import['result']['rejected'] : [];

        if ($rejected === [] && in_array($import['status'], ['planned', 'running'], true)) {
            $rows = self::rows_of($id, $advisorId);
            $tag = (string) ($import['options']['tag'] ?? '');

            foreach ($rows as $n => $row) {
                $built = self::build($row, $import['headers'], $import['mapping'], $tag);

                if ($built['contact'] === null) {
                    $rejected[] = ['row' => $n + 2, 'reason' => $built['reject'], 'cells' => $row];
                }
            }
        }

        $line = static fn (array $cells): string => implode(',', array_map([YourPWR_Card_Hub::class, 'csv_cell'], array_map('strval', $cells))) . "\r\n";
        $out = "\xEF\xBB\xBF" . $line(array_merge(['Row', 'Why it was left out'], $import['headers']));

        foreach ($rejected as $r) {
            $out .= $line(array_merge([(string) $r['row'], (string) $r['reason']], (array) ($r['cells'] ?? [])));
        }

        return $out;
    }

    /** Deletes imports (and their kept rows and results) older than KEEP_DAYS days. Returns how many. */
    public static function purge_old(): int
    {
        global $wpdb;

        return (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE updated_at < %s', YourPWR_Contact_Repository::imports_table(), gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)));
    }
}
