<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Send me a copy of my data" and "delete my data" requests, handled by the
 * site owner through WordPress's own tools:
 *
 *   Tools > Export Personal Data   one file with everything held on an email address
 *   Tools > Erase Personal Data    deletes everything held on an email address
 *
 * WordPress asks every plugin that holds personal data to take part, finds a
 * person by email address, keeps the request on record (with the date, who
 * made it and when it was done) and, for an export, emails the person a link
 * to their file. This class is YourPWR's part in that.
 *
 * What is held on an email address:
 *
 *   reports            name, email, when made, the advisor, the report address
 *   the prospect record  mobile, top priority, opens, call request, reminder choices
 *   the answers        every answer given, with the question it answers
 *   saved quizzes      answers saved to finish later
 *   weekly sign-ups    one row per advisor
 *   consent records    what was agreed to, and when
 *   progress snapshots the scores kept to compare a retake with
 *   form answers       answers to an advisor's own forms, with the consent record (Pro)
 *
 * Erasing uses the same code as the daily clean-up and the person's own
 * delete link (YourPWR_Retention::delete_report and the repositories), so there
 * is one way of deleting and nothing is left behind. It cannot reach copies
 * outside this website, such as the email an advisor was sent, and says so.
 *
 * The owner, not the advisors, is responsible for these requests, so they
 * are handled in wp-admin and are not in the Advisor Hub.
 */
final class YourPWR_Privacy_Tools
{
    /** Reports handled per page of a request, so a large site stays inside PHP limits. */
    public const PER_PAGE = 20;

    public static function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [self::class, 'add_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [self::class, 'add_eraser']);
    }

    /**
     * @param array<string, mixed> $exporters
     * @return array<string, mixed>
     */
    public static function add_exporter(array $exporters): array
    {
        $exporters['yourpwr'] = [
            'exporter_friendly_name' => 'YourPWR reports, saved quizzes, sign-ups and card contacts',
            'callback' => [self::class, 'export'],
        ];

        return $exporters;
    }

    /**
     * @param array<string, mixed> $erasers
     * @return array<string, mixed>
     */
    public static function add_eraser(array $erasers): array
    {
        $erasers['yourpwr'] = [
            'eraser_friendly_name' => 'YourPWR reports, saved quizzes, sign-ups and card contacts',
            'callback' => [self::class, 'erase'],
        ];

        return $erasers;
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    /**
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public static function export(string $email, int $page = 1): array
    {
        $email = strtolower(trim($email));
        $page = max(1, $page);
        $items = [];

        if ($email === '' || !is_email($email)) {
            return ['data' => [], 'done' => true];
        }

        $reports = YourPWR_Report_Repository::rows_for_email($email, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        foreach ($reports as $row) {
            foreach (self::report_items($row) as $item) {
                $items[] = $item;
            }
        }

        // Saved quizzes and weekly sign-ups are few and are not paged: they go in with the first page.
        if ($page === 1) {
            foreach (YourPWR_Draft_Repository::rows_for_email($email) as $draft) {
                foreach (self::draft_items($draft) as $item) {
                    $items[] = $item;
                }
            }

        }

        // People who shared their details through an advisor's business card.
        if ($page === 1) {
            foreach (YourPWR_Contact_Repository::rows_for_email($email) as $contact) {
                $notesLog = [];

                foreach (YourPWR_Contact_Repository::notes_for((int) $contact['id'], (int) $contact['advisor_id']) as $n) {
                    $notesLog[] = self::when($n['created_at'] ?? null) . ': ' . (string) $n['body'];
                }

                $items[] = self::item('yourpwr_card_contacts', 'Details an advisor holds about you', 'Details an advisor holds about you in their contacts: shared by you on their digital business card, or added or imported by the advisor.', 'pwr-contact-' . (int) $contact['id'], [
                    'How the advisor got your details' => YourPWR_Contact_Repository::SOURCES[(string) ($contact['source'] ?? '')] ?? (string) ($contact['source'] ?? ''),
                    'Advisor' => self::advisor_name(isset($contact['advisor_id']) ? (int) $contact['advisor_id'] : null),
                    'Name' => (string) ($contact['person_name'] ?? ''),
                    'Email address' => (string) $contact['person_email'],
                    'Phone' => (string) ($contact['person_phone'] ?? ''),
                    'Company' => (string) ($contact['company'] ?? ''),
                    'Job title' => (string) ($contact['job_title'] ?? ''),
                    'Address' => (string) ($contact['address'] ?? ''),
                    'Website and social links' => implode(', ', YourPWR_Contact_Repository::links_of($contact)),
                    'Tags the advisor gave you' => implode(', ', YourPWR_Contact_Repository::tags_of($contact)),
                    'What you said you were interested in' => (string) ($contact['interest'] ?? ''),
                    'Message you wrote' => (string) ($contact['message'] ?? ''),
                    'Agreed to share your details with the advisor' => !empty($contact['consent_share']) ? 'Yes' : 'No',
                    'Agreed to emails from the advisor' => !empty($contact['consent_email']) ? 'Yes' : 'No',
                    'Added to their contacts' => self::when($contact['created_at'] ?? null),
                    'The advisor\'s follow-up status' => (string) ($contact['status'] ?? ''),
                    'The advisor\'s private notes about you' => (string) ($contact['notes'] ?? ''),
                    'The advisor\'s dated notes about you' => implode("\n", $notesLog),
                ]);
            }
        }

        // Answers to an advisor's own forms (Pro).

        // Guide requests from a taster (a quiz guide sent by email).
        if ($page === 1) {
            foreach (YourPWR_Taster_Lead_Repository::find_by_email($email) as $lead) {
                $items[] = self::item('yourpwr_guides', 'Guide requests', 'Guides you asked to have emailed to you.', 'pwr-guide-' . (int) $lead['id'], [
                    'Advisor' => self::advisor_name(isset($lead['consultant_id']) ? (int) $lead['consultant_id'] : null),
                    'Guide' => (string) $lead['quiz_id'],
                    'Name' => (string) ($lead['person_name'] ?? ''),
                    'Email address' => (string) $lead['person_email'],
                    'Result' => (string) ($lead['band_key'] ?? ''),
                    'Agreed to hear from us by email' => !empty($lead['marketing_optin']) ? 'Yes' : 'No',
                    'Requested' => self::when($lead['created_at'] ?? null),
                    'Guide emailed' => self::when($lead['guide_sent_at'] ?? null),
                ]);
            }
        }

        return ['data' => $items, 'done' => count($reports) < self::PER_PAGE];
    }

    /**
     * @param array<string, mixed> $row a wp_yourpwr_reports row
     * @return list<array<string, mixed>>
     */
    private static function report_items(array $row): array
    {
        $guid = (string) $row['guid'];
        $consultantId = isset($row['consultant_id']) && $row['consultant_id'] !== null ? (int) $row['consultant_id'] : null;
        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $lead = YourPWR_Lead_Repository::find($guid);

        $details = [
            'Report address' => home_url('/yourpwr/r/' . $guid . '/'),
            'Made' => self::when($row['created_at'] ?? null),
            'Last opened' => self::when($row['last_viewed_at'] ?? null),
            'Name' => (string) ($row['person_name'] ?? ''),
            'Email address' => (string) ($row['person_email'] ?? ''),
            'Advisor the report came through' => self::advisor_name($consultantId),
            'Food plan ticks and swaps saved' => !empty($row['plan_state']) ? 'Yes' : 'No',
        ];

        if ($lead !== null) {
            $details += [
                'Mobile number' => (string) ($lead['person_mobile'] ?? ''),
                'Top priority shown to your advisor' => (string) ($lead['top_priority'] ?? ''),
                'Advisor\'s follow-up status' => (string) ($lead['status'] ?? ''),
                'Times the report was opened' => (string) (int) ($lead['open_count'] ?? 0),
                'Last button tapped' => (string) ($lead['last_action'] ?? ''),
                'Call requested' => self::when($lead['request_at'] ?? null),
                'Phone number given for the call' => (string) ($lead['request_phone'] ?? ''),
                'Time of day given for the call' => (string) ($lead['request_time'] ?? ''),
                'Note given with the call request' => (string) ($lead['request_note'] ?? ''),
                'Agreed to reminder emails' => !empty($lead['reminder_consent']) ? 'Yes' : 'No',
                'Reminder emails stopped' => self::when($lead['reminder_stopped_at'] ?? null),
                'Booking reminder sent' => self::when($lead['nudge_sent_at'] ?? null),
                'Retake reminder sent' => self::when($lead['retake_sent_at'] ?? null),
            ];
        }

        foreach (YourPWR_Progress_Repository::rows_for_report($guid) as $snap) {
            $details['Progress code for a retake'] = (string) $snap['code'];
            $details['Progress snapshot made'] = self::when($snap['created_at'] ?? null);
        }

        $items = [self::item('yourpwr_reports', 'Wellness reports', 'The reports made for this email address.', 'pwr-report-' . $guid, $details)];

        $answers = $payload['rawAnswers'] ?? [];

        if (is_array($answers) && $answers !== []) {
            $items[] = self::item('yourpwr_answers', 'Answers given', 'The answers given in the assessment, with the question each one answers.', 'pwr-answers-report-' . $guid, self::labelled_answers($answers));
        }

        foreach (YourPWR_Consent_Repository::rows_for_report($guid) as $consent) {
            $items[] = self::consent_item($consent);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $draft a hydrated saved quiz
     * @return list<array<string, mixed>>
     */
    private static function draft_items(array $draft): array
    {
        $items = [self::item('yourpwr_saved', 'Saved quizzes', 'Answers saved so the quiz could be finished later.', 'pwr-saved-' . (int) $draft['id'], [
            'Quiz' => (string) $draft['quizId'],
            'Started' => self::when($draft['createdAt'] ?? null),
            'Last saved' => self::when($draft['updatedAt'] ?? null),
            'Will be deleted on' => self::when($draft['expiresAt'] ?? null),
            'Page reached' => (string) $draft['currentStep'],
            'Email address' => (string) ($draft['email'] ?? ''),
            'Agreed to a reminder email' => !empty($draft['reminderConsent']) ? 'Yes' : 'No',
            'Reminder email sent' => self::when($draft['reminderSentAt'] ?? null),
            'Reminder emails stopped' => self::when($draft['reminderStoppedAt'] ?? null),
        ])];

        if (!empty($draft['answers']) && is_array($draft['answers'])) {
            $items[] = self::item('yourpwr_answers', 'Answers given', 'The answers given in the assessment, with the question each one answers.', 'pwr-answers-saved-' . (int) $draft['id'], self::labelled_answers($draft['answers']));
        }

        foreach (YourPWR_Consent_Repository::rows_for_draft((int) $draft['id']) as $consent) {
            $items[] = self::consent_item($consent);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $c a wp_yourpwr_consent_log row
     * @return array<string, mixed>
     */
    private static function consent_item(array $c): array
    {
        return self::item('yourpwr_consent', 'What was agreed to', 'The record of the boxes ticked on the About You page.', 'pwr-consent-' . (int) $c['id'], [
            'Time' => self::when($c['consented_at'] ?? null),
            'Business named as responsible' => (string) ($c['controller_name'] ?? ''),
            'Privacy policy address shown' => (string) ($c['privacy_url'] ?? ''),
            'Terms address shown' => (string) ($c['terms_url'] ?? ''),
            'Wording version' => substr((string) ($c['wording_hash'] ?? ''), 0, 8),
            'Agreed to the privacy and health information wording' => !empty($c['ticked_privacy']) ? 'Yes' : 'No',
            'Agreed to the terms' => !empty($c['ticked_terms']) ? 'Yes' : 'No',
            'Confirmed 18 or over' => !empty($c['ticked_age']) ? 'Yes' : 'No',
            'Agreed to reminder emails' => !empty($c['ticked_reminder']) ? 'Yes' : 'No',
        ]);
    }

    // ------------------------------------------------------------------
    // Erase
    // ------------------------------------------------------------------

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public static function erase(string $email, int $page = 1): array
    {
        $result = ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        $email = strtolower(trim($email));

        if ($email === '' || !is_email($email)) {
            return $result;
        }

        $removed = 0;
        $failed = 0;
        $guids = YourPWR_Report_Repository::guids_for_email($email, self::PER_PAGE);

        foreach ($guids as $guid) {
            // The same call the daily clean-up and the person's own link use: the
            // report, its prospect record, progress snapshot and consent record.
            if (YourPWR_Retention::delete_report($guid)) {
                $removed++;
            } else {
                $failed++;
            }
        }

        if ($failed > 0) {
            // Stop here rather than ask WordPress to come back for rows that will not go.
            $result['items_retained'] = true;
            $result['messages'][] = sprintf('%d report(s) on this address could not be deleted. Delete them from YourPWR > Reports, or try again.', $failed);
        } elseif (count($guids) >= self::PER_PAGE) {
            $result['done'] = false;
        }

        if ($result['done']) {
            $removed += YourPWR_Draft_Repository::delete_for_email($email);
            $removed += YourPWR_Taster_Lead_Repository::delete_by_email($email);
            $removed += YourPWR_Contact_Repository::delete_by_email($email);
        }

        if ($removed > 0) {
            $result['items_removed'] = true;
            YourPWR_Event_Repository::log('data_deleted', null, ['kind' => 'owner_request']);
        }

        if ($result['done'] && ($removed > 0 || $result['items_retained'])) {
            $result['messages'][] = 'Anything copied outside this website has not been removed, such as the emails already sent to the person\'s advisor and anything the advisor saved. They would need to delete those themselves.';
        }

        return $result;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * One WordPress export item. Empty values are left out, so the file
     * shows only what is actually held.
     *
     * @param array<string, string> $fields label => value
     * @return array<string, mixed>
     */
    private static function item(string $groupId, string $groupLabel, string $groupDescription, string $itemId, array $fields): array
    {
        $data = [];

        foreach ($fields as $name => $value) {
            $value = trim((string) $value);

            if ($value !== '') {
                $data[] = ['name' => (string) $name, 'value' => $value];
            }
        }

        return [
            'group_id' => $groupId,
            'group_label' => $groupLabel,
            'group_description' => $groupDescription,
            'item_id' => $itemId,
            'data' => $data,
        ];
    }

    private static function when($value): string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' || str_starts_with($value, '0000') ? '' : $value . ' (UTC)';
    }

    private static function advisor_name(?int $id): string
    {
        if ($id === null || $id <= 0) {
            return '';
        }

        $advisor = YourPWR_Wellness_Advisor::find_by_id($id);

        return $advisor !== null ? trim((string) ($advisor['name'] ?? '')) : '';
    }

    /**
     * Answers keyed by their question id, as {question text => answer}. Where
     * a stored value stands for a choice (1 for "Yes", say) the choice is
     * shown. Anything the plugin no longer has a question for keeps its id.
     *
     * @param array<string, mixed> $answers
     * @return array<string, string>
     */
    private static function labelled_answers(array $answers): array
    {
        $labels = self::question_labels();
        $out = [];

        foreach ($answers as $id => $value) {
            $id = (string) $id;
            $info = $labels[$id] ?? null;
            $text = self::answer_text($value, $info['map'] ?? []);

            if ($text === '') {
                continue;
            }

            $name = $info !== null ? $info['label'] : $id;

            // Two questions can read alike; the id keeps them apart.
            $out[isset($out[$name]) ? $name . ' (' . $id . ')' : $name] = $text;
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @param array<string, string> $map stored value => choice
     */
    private static function answer_text($value, array $map): string
    {
        if (is_array($value)) {
            $parts = [];

            foreach ($value as $v) {
                $part = self::answer_text($v, $map);

                if ($part !== '') {
                    $parts[] = $part;
                }
            }

            return implode(', ', $parts);
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        $text = trim((string) $value);

        return $map[$text] ?? $text;
    }

    /**
     * Question and profile-field texts from the knowledgebase, read once.
     *
     * @return array<string, array{label: string, map: array<string, string>}>
     */
    private static function question_labels(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        $dir = YOURPWR_PLUGIN_DIR . 'knowledgebase/assessment/';

        $questions = json_decode((string) @file_get_contents($dir . 'questions.json'), true);

        foreach (is_array($questions) ? $questions : [] as $q) {
            if (!is_array($q) || empty($q['id'])) {
                continue;
            }

            $map = [];
            $options = $q['answer_options'] ?? [];
            $stored = $q['stored_values'] ?? [];

            if (is_array($options) && is_array($stored) && count($options) === count($stored)) {
                foreach (array_values($options) as $i => $label) {
                    $map[(string) array_values($stored)[$i]] = (string) $label;
                }
            }

            $cache[(string) $q['id']] = ['label' => trim((string) ($q['question'] ?? $q['id'])), 'map' => $map];
        }

        $fields = json_decode((string) @file_get_contents($dir . 'profile-fields.json'), true);

        foreach (is_array($fields['fields'] ?? null) ? $fields['fields'] : [] as $f) {
            if (!is_array($f) || empty($f['id'])) {
                continue;
            }

            $map = [];

            foreach (is_array($f['options'] ?? null) ? $f['options'] : [] as $o) {
                if (is_array($o) && isset($o['value'])) {
                    $map[(string) $o['value']] = (string) ($o['label'] ?? $o['value']);
                }
            }

            $label = trim(wp_strip_all_tags((string) ($f['label'] ?? $f['id'])));

            // A tick-box's label is the whole sentence agreed to; its answer is just "ticked".
            if (($f['type'] ?? '') === 'checkbox') {
                $map = ['1' => 'Ticked'];
                $label = mb_strlen($label) > 90 ? rtrim(mb_substr($label, 0, 90)) . '...' : $label;
            }

            $cache[(string) $f['id']] = ['label' => $label !== '' ? $label : (string) $f['id'], 'map' => $map];
        }

        return $cache;
    }
}
