<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds the contact file (vCard 3.0) behind a business card's "Save contact"
 * button (plan item 52).
 *
 * Pure: it takes plain values and returns text, so it can be checked without
 * WordPress. It decides nothing about WHAT is in the file. The caller passes
 * only the details the advisor chose to show on their card, and a field that
 * is empty or missing is simply left out.
 *
 * vCard 3.0 is used because every phone's contacts app reads it (iPhone,
 * Android, Outlook, Gmail). The rules that matter, and are checked by
 * tests/phase8/card.php:
 *  - lines end in CRLF and the file has no byte-order mark;
 *  - text values escape backslash, semicolon, comma and line breaks, so
 *    nothing an advisor types can start a new field;
 *  - a line longer than 75 bytes is folded (continued on the next line after
 *    one space), counting bytes not characters and never cutting a multi-byte
 *    character in two;
 *  - web addresses must be http(s) and are written as plain URL lines;
 *  - the photo, if there is one, is a small inline JPEG.
 */
final class YourPWR_Card_Vcard
{
    public const MAX_LINE_OCTETS = 75;

    /**
     * @param array{
     *   name: string,
     *   role?: string,
     *   org?: string,
     *   bio?: string,
     *   accreditations?: list<string>,
     *   email?: string,
     *   phone?: string,
     *   whatsapp?: string,
     *   address?: string,
     *   urls?: list<string>,
     *   card_url?: string,
     *   photo?: string,
     *   uid?: string,
     *   rev?: string
     * } $card photo is raw JPEG bytes (or empty); whatsapp is international digits
     */
    public static function build(array $card): string
    {
        $name = self::clean((string) ($card['name'] ?? ''));
        $name = $name !== '' ? $name : 'Contact';

        [$given, $family] = self::split_name($name);

        $lines = [
            'BEGIN:VCARD',
            'VERSION:3.0',
            'PRODID:-//YourPWR//Business card//EN',
            'FN:' . self::escape($name),
            'N:' . self::escape($family) . ';' . self::escape($given) . ';;;',
        ];

        $org = self::clean((string) ($card['org'] ?? ''));
        $role = self::clean((string) ($card['role'] ?? ''));

        if ($org !== '') {
            $lines[] = 'ORG:' . self::escape($org);
        }

        if ($role !== '') {
            $lines[] = 'TITLE:' . self::escape($role);
        }

        $email = self::clean((string) ($card['email'] ?? ''));

        if ($email !== '' && preg_match('/^[^\s@;,<>"\\\\]+@[^\s@;,<>"\\\\]+\.[^\s@;,<>"\\\\]+$/', $email)) {
            $lines[] = 'EMAIL;TYPE=INTERNET,WORK:' . self::escape($email);
        }

        $phone = self::phone((string) ($card['phone'] ?? ''));

        if ($phone !== '') {
            $lines[] = 'TEL;TYPE=CELL,VOICE:' . $phone;
        }

        $whatsapp = preg_replace('/\D+/', '', (string) ($card['whatsapp'] ?? '')) ?? '';

        if ($whatsapp !== '' && ($phone === '' || preg_replace('/\D+/', '', $phone) !== $whatsapp)) {
            $lines[] = 'TEL;TYPE=CELL:+' . $whatsapp;
        }

        $address = self::clean((string) ($card['address'] ?? ''));

        if ($address !== '') {
            // One free-text line: it all goes in the street part of the address.
            $lines[] = 'ADR;TYPE=WORK:;;' . self::escape($address) . ';;;;';
        }

        foreach ((array) ($card['urls'] ?? []) as $url) {
            $safe = self::url((string) $url);

            if ($safe !== '') {
                $lines[] = 'URL:' . $safe;
            }
        }

        $cardUrl = self::url((string) ($card['card_url'] ?? ''));

        if ($cardUrl !== '') {
            $lines[] = 'URL;TYPE=CARD:' . $cardUrl;
        }

        $bio = self::clean((string) ($card['bio'] ?? ''), true);
        $accreditations = [];

        foreach ((array) ($card['accreditations'] ?? []) as $line) {
            $line = self::clean((string) $line);

            if ($line !== '') {
                $accreditations[] = $line;
            }
        }

        $note = trim($bio . ($bio !== '' && $accreditations !== [] ? "\n" : '') . implode('; ', $accreditations));

        if ($note !== '') {
            $lines[] = 'NOTE:' . self::escape(self::shorten($note, 500));
        }

        $photo = (string) ($card['photo'] ?? '');

        if ($photo !== '' && substr($photo, 0, 3) === "\xFF\xD8\xFF") {
            $lines[] = 'PHOTO;ENCODING=b;TYPE=JPEG:' . base64_encode($photo);
        }

        $uid = preg_replace('/[^A-Za-z0-9:._-]/', '', (string) ($card['uid'] ?? '')) ?? '';

        if ($uid !== '') {
            $lines[] = 'UID:' . $uid;
        }

        $rev = (string) ($card['rev'] ?? gmdate('Ymd\THis\Z'));
        $lines[] = 'REV:' . (preg_match('/^\d{8}T\d{6}Z$/', $rev) ? $rev : gmdate('Ymd\THis\Z'));
        $lines[] = 'END:VCARD';

        $out = '';

        foreach ($lines as $line) {
            $out .= self::fold($line) . "\r\n";
        }

        return $out;
    }

    /**
     * Escapes a text value: backslash first, then semicolon, comma and line
     * breaks. Control characters are dropped, so a value can never contain a
     * bare line break that starts a new field.
     */
    public static function escape(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /**
     * Folds a line to at most 75 bytes. Later pieces start with one space, so
     * they carry 74 bytes of the value. Cuts fall between characters, never in
     * the middle of a multi-byte one.
     */
    public static function fold(string $line): string
    {
        if (strlen($line) <= self::MAX_LINE_OCTETS) {
            return $line;
        }

        $out = '';
        $limit = self::MAX_LINE_OCTETS;
        $rest = $line;

        while (strlen($rest) > $limit) {
            $cut = $limit;

            // Step back off a UTF-8 continuation byte (10xxxxxx) so a character is not split.
            while ($cut > 0 && (ord($rest[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }

            if ($cut === 0) {
                $cut = $limit;
            }

            $out .= substr($rest, 0, $cut) . "\r\n ";
            $rest = substr($rest, $cut);
            $limit = self::MAX_LINE_OCTETS - 1;
        }

        return $out . $rest;
    }

    /** An http(s) address with nothing in it that could break a line, or ''. */
    public static function url(string $url): string
    {
        $url = trim($url);

        if (!preg_match('#^https?://[^\s\x00-\x1F\x7F<>"\\\\]+$#i', $url)) {
            return '';
        }

        // Commas and semicolons are written as escapes so no parser splits the value.
        return str_replace([',', ';'], ['%2C', '%3B'], $url);
    }

    /** A phone number as digits with an optional leading plus, spaces allowed; '' if it has no digits. */
    public static function phone(string $raw): string
    {
        $raw = trim($raw);
        $plus = substr($raw, 0, 1) === '+' ? '+' : '';
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return strlen($digits) >= 5 ? $plus . $digits : '';
    }

    /** @return array{0: string, 1: string} [given names, family name] */
    private static function split_name(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        if (count($parts) < 2) {
            return [$name, ''];
        }

        $family = (string) array_pop($parts);

        return [implode(' ', $parts), $family];
    }

    private static function clean(string $value, bool $keepBreaks = false): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';

        if (!$keepBreaks) {
            $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        }

        return trim($value);
    }

    private static function shorten(string $text, int $max): string
    {
        if (function_exists('mb_strlen') && mb_strlen($text) > $max) {
            return rtrim(mb_substr($text, 0, $max - 1)) . "\u{2026}";
        }

        return $text;
    }
}
