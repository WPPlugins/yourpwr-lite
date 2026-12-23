<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Contacts tab of the Advisor Hub (plan item 18): a light contact book.
 *
 *   list      search, filter by status / tag / where they came from, sort, page
 *   contact   details, tags, private notes, dated notes, how they came to be here
 *   add       a person typed in by hand
 *   import    a CSV or phone-book (.vcf) file: upload, match columns, dry run,
 *             run in batches, results, undo
 *
 * People come from five places and look the same once they are here: the business
 * card, a guide sign-up or a prospect (added by the advisor, one click, never with
 * their quiz answers), typed in by hand, or an import.
 *
 * Every read and change is for the logged-in advisor only. The advisor is found
 * from the login, never from a value in the request, and a contact or import is
 * always looked up by its id AND that advisor's id. Changes are forms posted to
 * admin-post.php with a nonce and answered with a redirect.
 *
 * The apply_*() methods do the work and return a result, so they can be tested
 * without a browser; the handle_*() methods only check the request and redirect.
 */
final class YourPWR_Contacts_Hub
{
    private const A_ADD = 'yourpwr_ct_add';
    private const A_SAVE = 'yourpwr_ct_save';
    private const A_NOTE = 'yourpwr_ct_note';
    private const A_NOTE_DEL = 'yourpwr_ct_note_del';
    private const A_UPLOAD = 'yourpwr_ct_import_upload';
    private const A_PLAN = 'yourpwr_ct_import_plan';
    private const A_RUN = 'yourpwr_ct_import_run';
    private const A_CANCEL = 'yourpwr_ct_import_cancel';
    private const A_UNDO = 'yourpwr_ct_import_undo';
    private const A_REJECTED = 'yourpwr_ct_import_rejected';
    private const A_TEMPLATE = 'yourpwr_ct_import_template';
    private const A_FROM_LEAD = 'yourpwr_ct_from_lead';
    private const A_FROM_GUIDE = 'yourpwr_ct_from_guide';

    public static function register(): void
    {
        foreach ([
            self::A_ADD        => 'handle_add',
            self::A_SAVE       => 'handle_save',
            self::A_NOTE       => 'handle_note',
            self::A_NOTE_DEL   => 'handle_note_delete',
            self::A_UPLOAD     => 'handle_upload',
            self::A_PLAN       => 'handle_plan',
            self::A_RUN        => 'handle_run',
            self::A_CANCEL     => 'handle_cancel',
            self::A_UNDO       => 'handle_undo',
            self::A_REJECTED   => 'handle_rejected',
            self::A_TEMPLATE   => 'handle_template',
            self::A_FROM_LEAD  => 'handle_from_lead',
            self::A_FROM_GUIDE => 'handle_from_guide',
        ] as $action => $method) {
            add_action('admin_post_' . $action, [self::class, $method]);
        }

        YourPWR_Board_Hub::register();
    }

    // ==================================================================
    // Plumbing
    // ==================================================================

    public static function advisor_id(): ?int
    {
        $resolved = YourPWR_Portal_Controller::resolve_current_consultant();

        return $resolved['status'] === 'ok' ? (int) $resolved['consultant']['id'] : null;
    }

    /** The logged-in advisor's id; anyone else is refused. Handlers call this after check_admin_referer(). */
    public static function advisor_or_die(): int
    {
        $id = self::advisor_id();

        if ($id === null) {
            wp_die(esc_html('Please log in as ' . YourPWR_Advisor_Title::a() . ' to do that.'), 'Not allowed', ['response' => 403]);
        }

        return $id;
    }

    public static function guard(string $action): int
    {
        check_admin_referer($action);

        return self::advisor_or_die();
    }

    /** @param array<string, string> $args */
    private static function back(array $args = []): void
    {
        wp_safe_redirect(YourPWR_Advisor_Hub::url('contacts', $args));
        exit;
    }

    /** One line shown once on the next screen: ['ok'|'bad', text]. */
    public static function flash(int $advisorId, string $kind, string $message): void
    {
        set_transient('yourpwr_ct_flash_' . $advisorId, [$kind, $message], 300);
    }

    /** @return array{0: string, 1: string}|null */
    public static function take_flash(int $advisorId): ?array
    {
        $flash = get_transient('yourpwr_ct_flash_' . $advisorId);

        if ($flash === false) {
            return null;
        }

        delete_transient('yourpwr_ct_flash_' . $advisorId);

        return is_array($flash) && count($flash) === 2 ? [(string) $flash[0], (string) $flash[1]] : null;
    }

    /** @param array<string, mixed> $post */
    private static function text(array $post, string $key, int $max = 190): string
    {
        $value = sanitize_text_field((string) ($post[$key] ?? ''));

        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }

    // ==================================================================
    // Adding and editing one person
    // ==================================================================

    /**
     * Adds a person typed in by the advisor. No consent is recorded (the advisor
     * is the one who holds their details), and the person is not emailed.
     *
     * @param array<string, mixed> $post
     * @return array{id: ?int, error: string, existing: bool}
     */
    public static function apply_add(int $advisorId, array $post): array
    {
        $name = self::text($post, 'name');
        $email = strtolower(self::text($post, 'email'));
        $phone = self::text($post, 'phone', 60);

        if ($email !== '' && !is_email($email)) {
            return ['id' => null, 'error' => 'That email address does not look right.', 'existing' => false];
        }

        if ($name === '' && $email === '') {
            return ['id' => null, 'error' => 'Please give a name or an email address.', 'existing' => false];
        }

        if ($name === '') {
            $name = ucwords(trim((string) preg_replace('/[._\-]+/', ' ', (string) strtok($email, '@'))));
        }

        $found = $email !== '' ? YourPWR_Contact_Repository::find_by_email($advisorId, $email) : null;

        if ($found !== null) {
            return ['id' => (int) $found['id'], 'error' => '', 'existing' => true];
        }


        $id = YourPWR_Contact_Repository::create([
            'advisor_id' => $advisorId,
            'name'       => $name,
            'email'      => $email,
            'phone'      => $phone,
            'company'    => self::text($post, 'company'),
            'job_title'  => self::text($post, 'job_title'),
            'address'    => self::text($post, 'address', 300),
            'notes'      => sanitize_textarea_field((string) ($post['notes'] ?? '')),
            'tags'       => (string) ($post['tags'] ?? ''),
            'source'     => 'manual',
            'status'     => 'new',
        ]);

        if ($id === null) {
            return ['id' => null, 'error' => 'That could not be saved. Please try again.', 'existing' => false];
        }

        $links = [];

        foreach (array_keys(YourPWR_Contact_Repository::LINK_KEYS) as $key) {
            if (self::text($post, $key, 300) !== '') {
                $links[$key] = self::text($post, $key, 300);
            }
        }

        if ($links !== []) {
            YourPWR_Contact_Repository::save_details($id, $advisorId, $links);
        }

        $created = YourPWR_Contact_Repository::find($id, $advisorId);


        return ['id' => $id, 'error' => '', 'existing' => false];
    }

    /**
     * Saves the whole contact page: details, tags, status and background notes.
     *
     * @param array<string, mixed> $post
     */
    public static function apply_save(int $advisorId, int $contactId, array $post): bool
    {
        $row = $contactId > 0 ? YourPWR_Contact_Repository::find($contactId, $advisorId) : null;

        if ($row === null) {
            return false;
        }

        $email = strtolower(self::text($post, 'email'));

        if ($email !== '' && !is_email($email)) {
            $email = (string) $row['person_email'];
        }

        $name = self::text($post, 'name');
        $d = [
            'name'      => $name !== '' ? $name : (string) $row['person_name'],
            'email'     => $email,
            'phone'     => self::text($post, 'phone', 60),
            'company'   => self::text($post, 'company'),
            'job_title' => self::text($post, 'job_title'),
            'address'   => self::text($post, 'address', 300),
            'tags'      => (string) ($post['tags'] ?? ''),
        ];

        foreach (array_keys(YourPWR_Contact_Repository::LINK_KEYS) as $key) {
            $d[$key] = self::text($post, $key, 300);
        }

        YourPWR_Contact_Repository::save_details($contactId, $advisorId, $d);


        return YourPWR_Card_Hub::apply_contact($advisorId, $contactId, array_intersect_key($post, ['status' => 1, 'notes' => 1]));
    }

    /** Adds a person from a prospect's report. Only the name and email come across, never quiz answers. @return array{id: ?int, error: string, existing: bool} */
    public static function add_from_lead(int $advisorId, string $guid): array
    {
        $lead = YourPWR_Lead_Repository::find($guid);

        if ($lead === null || (int) ($lead['consultant_id'] ?? 0) !== $advisorId) {
            return ['id' => null, 'error' => 'That person could not be found.', 'existing' => false];
        }

        return self::add_known($advisorId, 'prospect', substr($guid, 0, 12), (string) ($lead['person_name'] ?? ''), (string) ($lead['person_email'] ?? ''), (string) ($lead['person_mobile'] ?? ''), false);
    }

    /**
     * Adds a person from a guide sign-up. They are only copied across as "OK to
     * email" if they ticked the box for it and have not since stopped.
     *
     * @return array{id: ?int, error: string, existing: bool}
     */
    public static function add_from_guide(int $advisorId, int $signupId): array
    {
        $row = YourPWR_Taster_Lead_Repository::find_for_consultant($signupId, $advisorId);

        if ($row === null) {
            return ['id' => null, 'error' => 'That person could not be found.', 'existing' => false];
        }

        $mayEmail = !empty($row['marketing_optin']) && empty($row['marketing_stopped_at']);

        return self::add_known($advisorId, 'guide', (string) $signupId, (string) ($row['person_name'] ?? ''), (string) ($row['person_email'] ?? ''), '', $mayEmail);
    }

    /** @return array{id: ?int, error: string, existing: bool} */
    private static function add_known(int $advisorId, string $source, string $ref, string $name, string $email, string $phone, bool $mayEmail): array
    {
        $email = strtolower(trim($email));
        $found = $email !== '' ? YourPWR_Contact_Repository::find_by_email($advisorId, $email) : null;

        if ($found !== null) {
            return ['id' => (int) $found['id'], 'error' => '', 'existing' => true];
        }

        $data = [
            'advisor_id' => $advisorId,
            'name'       => trim($name) !== '' ? trim($name) : ucwords(trim((string) preg_replace('/[._\-]+/', ' ', (string) strtok($email, '@')))),
            'email'      => $email,
            'phone'      => $phone,
            'source'     => $source,
            'source_ref' => $ref,
            'status'     => 'new',
        ];

        if ($mayEmail) {
            $data['consent_email'] = 1;
            $data['consent_at'] = gmdate('Y-m-d H:i:s');
        }

        $id = YourPWR_Contact_Repository::create($data);

        return $id === null
            ? ['id' => null, 'error' => 'That could not be saved. Please try again.', 'existing' => false]
            : ['id' => $id, 'error' => '', 'existing' => false];
    }

    // ==================================================================
    // Importing
    // ==================================================================

    /**
     * Keeps an uploaded file as a new import.
     *
     * @param array<string, mixed> $file one entry of $_FILES
     * @return array{id: ?int, error: string}
     */
    public static function apply_upload(int $advisorId, array $file): array
    {
        $tmp = (string) ($file['tmp_name'] ?? '');
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $name = (string) ($file['name'] ?? '');

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > YourPWR_Contact_Import::MAX_BYTES) {
            return ['id' => null, 'error' => 'That file is too big. Please keep it under 3 MB (a few thousand people) or split it.'];
        }

        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_readable($tmp)) {
            return ['id' => null, 'error' => 'Please choose a file to upload.'];
        }

        if (!preg_match('/\.(csv|vcf|txt)$/i', $name)) {
            return ['id' => null, 'error' => 'Please upload a .csv spreadsheet file or a .vcf phone-book file.'];
        }

        $bytes = (string) file_get_contents($tmp, false, null, 0, YourPWR_Contact_Import::MAX_BYTES + 1);
        $import = YourPWR_Contact_Import::start($advisorId, $bytes, $name);

        return isset($import['error']) ? ['id' => null, 'error' => (string) $import['error']] : ['id' => (int) $import['id'], 'error' => ''];
    }

    // ==================================================================
    // Handlers (check the request, call apply_*, go back to the tab)
    // ==================================================================

    public static function handle_add(): void
    {
        check_admin_referer(self::A_ADD);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $result = self::apply_add($id, $post);

        if ($result['id'] === null) {
            self::flash($id, 'bad', $result['error']);
            self::back(['yourpwr_view' => 'add']);
        }

        self::flash($id, 'ok', $result['existing'] ? 'You already have this person, so here they are.' : 'Added.');
        self::back(['yourpwr_view' => 'contact', 'cid' => (string) $result['id']]);
    }

    public static function handle_save(): void
    {
        check_admin_referer(self::A_SAVE);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $cid = absint($post['contact_id'] ?? 0);
        $ok = self::apply_save($id, $cid, $post);

        self::flash($id, $ok ? 'ok' : 'bad', $ok ? 'Saved.' : 'That person could not be found.');
        self::back($ok ? ['yourpwr_view' => 'contact', 'cid' => (string) $cid] : []);
    }

    public static function handle_note(): void
    {
        check_admin_referer(self::A_NOTE);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $cid = absint($post['contact_id'] ?? 0);
        $ok = YourPWR_Contact_Repository::add_note($cid, $id, sanitize_textarea_field((string) ($post['body'] ?? ''))) !== null;

        self::flash($id, $ok ? 'ok' : 'bad', $ok ? 'Note added.' : 'Please write something in the note.');
        self::back(['yourpwr_view' => 'contact', 'cid' => (string) $cid]);
    }

    public static function handle_note_delete(): void
    {
        check_admin_referer(self::A_NOTE_DEL);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $cid = absint($post['contact_id'] ?? 0);
        YourPWR_Contact_Repository::delete_note(absint($post['note_id'] ?? 0), $id);

        self::flash($id, 'ok', 'Note deleted.');
        self::back(['yourpwr_view' => 'contact', 'cid' => (string) $cid]);
    }

    public static function handle_upload(): void
    {
        check_admin_referer(self::A_UPLOAD);
        $id = self::advisor_or_die();
        $file = YourPWR_Request::file('yourpwr_import_file');

        if (isset($file['tmp_name']) && !is_uploaded_file((string) $file['tmp_name'])) {
            $file = [];
        }

        $result = self::apply_upload($id, $file);

        if ($result['id'] === null) {
            self::flash($id, 'bad', $result['error']);
        }

        self::back(['yourpwr_view' => 'import']);
    }

    public static function handle_plan(): void
    {
        check_admin_referer(self::A_PLAN);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $import = YourPWR_Contact_Import::plan_import($id, absint($post['import_id'] ?? 0), $post);

        if ($import === null) {
            self::flash($id, 'bad', 'That import is not available any more. Please upload the file again.');
        }

        self::back(['yourpwr_view' => 'import']);
    }

    /**
     * Runs the next batch. The first batch needs the advisor's tick; the ones that
     * follow (the progress screen posts itself again) do not.
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, error: string, done: bool}
     */
    public static function apply_run(int $advisorId, int $importId, array $post): array
    {
        $import = YourPWR_Contact_Import::find($importId, $advisorId);

        if ($import === null) {
            return ['ok' => false, 'error' => 'That import is not available any more. Please upload the file again.', 'done' => false];
        }

        if ($import['status'] === 'planned' && empty($post['confirm'])) {
            return ['ok' => false, 'error' => 'Please tick the box to confirm before importing.', 'done' => false];
        }

        $result = YourPWR_Contact_Import::run_batch($advisorId, $importId);

        return ['ok' => $result['error'] === '', 'error' => $result['error'], 'done' => $result['done']];
    }

    public static function handle_run(): void
    {
        check_admin_referer(self::A_RUN);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $importId = absint($post['import_id'] ?? 0);
        $result = self::apply_run($id, $importId, $post);

        if (!$result['ok']) {
            self::flash($id, 'bad', $result['error']);
        }

        self::back(['yourpwr_view' => 'import', 'imp' => (string) $importId]);
    }

    public static function handle_cancel(): void
    {
        check_admin_referer(self::A_CANCEL);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        YourPWR_Contact_Import::cancel($id, absint($post['import_id'] ?? 0));

        self::flash($id, 'ok', 'That import was thrown away. Nobody was added.');
        self::back(['yourpwr_view' => 'import']);
    }

    public static function handle_undo(): void
    {
        check_admin_referer(self::A_UNDO);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $importId = absint($post['import_id'] ?? 0);
        $removed = YourPWR_Contact_Import::undo($id, $importId);

        self::flash($id, $removed === null ? 'bad' : 'ok', $removed === null ? 'That import cannot be undone.' : 'Undone. ' . $removed . ($removed === 1 ? ' person was' : ' people were') . ' removed.');
        self::back(['yourpwr_view' => 'import', 'imp' => (string) $importId]);
    }

    public static function handle_rejected(): void
    {
        $id = self::advisor_id();

        if ($id === null) {
            wp_die(esc_html('Please log in as ' . YourPWR_Advisor_Title::a() . ' to do that.'), 'Not allowed', ['response' => 403]);
        }

        check_admin_referer(self::A_REJECTED);

        $csv = YourPWR_Contact_Import::rejected_csv($id, YourPWR_Request::get_int('import_id')); // nonce checked above

        if ($csv === null) {
            wp_die('That import could not be found.', 'Not found', ['response' => 404]);
        }

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rows-to-fix-' . gmdate('Y-m-d') . '.csv"');
        header('X-Content-Type-Options: nosniff');

        YourPWR_Output::stream($csv);
        exit;
    }

    /** The blank spreadsheet for people who are starting from nothing. */
    public static function handle_template(): void
    {
        check_admin_referer(self::A_TEMPLATE);
        self::advisor_or_die();

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="yourpwr-people-template.csv"');
        header('X-Content-Type-Options: nosniff');

        YourPWR_Output::stream(YourPWR_Contact_Import::template_csv());
        exit;
    }

    public static function handle_from_lead(): void
    {
        check_admin_referer(self::A_FROM_LEAD);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $result = self::add_from_lead($id, sanitize_key((string) ($post['guid'] ?? '')));
        self::finish_add($id, $result);
    }

    public static function handle_from_guide(): void
    {
        check_admin_referer(self::A_FROM_GUIDE);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $result = self::add_from_guide($id, absint($post['signup_id'] ?? 0));
        self::finish_add($id, $result);
    }

    /** @param array{id: ?int, error: string, existing: bool} $result */
    private static function finish_add(int $advisorId, array $result): void
    {
        if ($result['id'] === null) {
            self::flash($advisorId, 'bad', $result['error']);
            self::back();
        }

        self::flash($advisorId, 'ok', $result['existing'] ? 'You already had this person in your contacts.' : 'Added to your contacts.');
        self::back(['yourpwr_view' => 'contact', 'cid' => (string) $result['id']]);
    }

    /**
     * The "Add to contacts" button for a prospect or guide row (or a link to the
     * contact if they are already there).
     *
     * @param string $kind 'lead' or 'guide'
     * @param string $ref  the report id (lead) or sign-up id (guide)
     */
    public static function add_button(int $advisorId, string $kind, string $ref, string $email): string
    {
        $found = trim($email) !== '' ? YourPWR_Contact_Repository::find_by_email($advisorId, $email) : null;

        if ($found !== null) {
            return '<a class="pwb-portal-btn is-ghost" href="' . esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'contact', 'cid' => (string) $found['id']])) . '">In my contacts</a>';
        }

        $action = $kind === 'guide' ? self::A_FROM_GUIDE : self::A_FROM_LEAD;
        $field = $kind === 'guide' ? 'signup_id' : 'guid';

        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>" style="display:inline">
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <input type="hidden" name="<?php echo esc_attr($field); ?>" value="<?php echo esc_attr($ref); ?>">
            <?php wp_nonce_field($action); ?>
            <button type="submit" class="pwb-portal-btn is-ghost">Add to my contacts</button>
        </form>
        <?php

        return (string) ob_get_clean();
    }

    // ==================================================================
    // Screens
    // ==================================================================

    /** What the tab shows. @param array<string, mixed> $consultant */
    public static function view(array $consultant): string
    {
        $id = (int) $consultant['id'];
        $view = sanitize_key(YourPWR_Request::get_text('yourpwr_view'));
        $flash = self::take_flash($id);
        $out = '';

        if ($flash !== null) {
            $out .= '<p class="' . ($flash[0] === 'ok' ? 'pwr-ok' : 'pwr-hub-alert') . '" role="status" style="padding:10px 14px;">' . esc_html($flash[1]) . '</p>';
        }

        if ($view === 'contact') {
            $row = YourPWR_Contact_Repository::find(YourPWR_Request::get_int('cid'), $id);

            return $out . ($row !== null ? self::contact_view($id, $row) : self::list_view($id));
        }

        if ($view === 'board') {
            return $out . self::nav($view) . YourPWR_Board_Hub::board_view($id);
        }

        if ($view === 'stages') {
            return $out . self::nav($view) . YourPWR_Board_Hub::stages_view($id);
        }

        if ($view === 'add') {
            return $out . self::nav($view) . self::add_view();
        }

        if ($view === 'import') {
            return $out . self::nav($view) . self::import_view($id);
        }

        return $out . self::list_view($id);
    }

    private static function nav(string $active): string
    {
        $items = ['' => 'All contacts', 'board' => 'Pipeline', 'add' => 'Add a person', 'import' => 'Import a file'];
        $out = '<p class="pwr-ct-nav">';

        foreach ($items as $key => $label) {
            $url = YourPWR_Advisor_Hub::url('contacts', $key === '' ? [] : ['yourpwr_view' => $key]);
            $out .= '<a class="pwb-leads-pill' . ($active === $key ? ' is-active' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a> ';
        }

        return $out . '</p>';
    }

    public static function label(string $text, string $for): string
    {
        return '<label for="' . esc_attr($for) . '"><strong>' . esc_html($text) . '</strong></label>';
    }

    /** @param array<string, mixed> $values */
    private static function person_fields(array $values, string $prefix, bool $withTags = true): string
    {
        $field = static function (string $key, string $label, string $type = 'text', int $max = 190) use ($values, $prefix): string {
            return '<p>' . self::label($label, $prefix . $key) . '<input type="' . esc_attr($type) . '" id="' . esc_attr($prefix . $key) . '" name="' . esc_attr($key) . '" maxlength="' . $max . '" value="' . esc_attr((string) ($values[$key] ?? '')) . '"></p>';
        };

        $out = '<div class="pwr-ct-grid">'
            . $field('name', 'Name') . $field('email', 'Email', 'email') . $field('phone', 'Phone', 'text', 60)
            . $field('company', 'Company') . $field('job_title', 'Job title') . $field('address', 'Address', 'text', 300)
            . $field('website', 'Website', 'url', 300) . $field('linkedin', 'LinkedIn', 'url', 300)
            . $field('facebook', 'Facebook', 'url', 300) . $field('instagram', 'Instagram', 'url', 300)
            . '</div>';

        if ($withTags) {
            $out .= '<p>' . self::label('Tags', $prefix . 'tags') . '<input type="text" id="' . esc_attr($prefix . 'tags') . '" name="tags" maxlength="400" value="' . esc_attr((string) ($values['tags'] ?? '')) . '" placeholder="e.g. Expo 2026, Friends">'
                . '<span class="pwr-hub-sub">Separate tags with commas. Up to ' . YourPWR_Contact_Repository::TAGS_MAX . ' tags.</span></p>';
        }

        return $out;
    }

    // ---------------------------------------------------------------- list

    /** The filters in use, as query arguments. @return array<string, string> */
    private static function filters_from_request(): array
    {
        return self::clean_filters(YourPWR_Request::query(), self::advisor_id() ?? 0);
    }

    /**
     * The search and filter choices in a request (or a saved segment), checked and tidied.
     *
     * @param array<string, mixed> $src
     * @return array<string, string> only the choices that are set, under their request names (yourpwr_q, yourpwr_status ...)
     */
    public static function clean_filters(array $src, int $advisorId): array
    {
        $get = static fn (string $k): string => isset($src[$k]) && is_string($src[$k]) ? trim(sanitize_text_field(wp_unslash($src[$k]))) : '';
        $status = sanitize_key($get('yourpwr_status'));
        $source = sanitize_key($get('yourpwr_source'));
        $sort = sanitize_key($get('yourpwr_sort'));
        $batch = sanitize_key($get('yourpwr_batch'));

        $sortOk = in_array($sort, ['old', 'name', 'updated'], true);
        $fieldId = '';
        $fieldValue = '';

        return array_filter([
            'yourpwr_q'      => function_exists('mb_substr') ? mb_substr($get('yourpwr_q'), 0, 100) : substr($get('yourpwr_q'), 0, 100),
            'yourpwr_status' => YourPWR_Pipeline::has($advisorId, $status) ? $status : '',
            'yourpwr_tag'    => YourPWR_Contact_Repository::tag_text($get('yourpwr_tag')),
            'yourpwr_source' => isset(YourPWR_Contact_Repository::SOURCES[$source]) ? $source : '',
            'yourpwr_field'  => $fieldId,
            'yourpwr_fval'   => $fieldValue,
            'yourpwr_sort'   => $sortOk ? $sort : '',
            'yourpwr_batch'  => preg_match('/^[a-z0-9]{6,40}$/', $batch) === 1 ? $batch : '',
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * The same choices under the names the search uses.
     *
     * @param array<string, string> $args from clean_filters()
     * @return array<string, string>
     */
    public static function search_args(array $args): array
    {
        return [
            'q'      => $args['yourpwr_q'] ?? '',
            'status' => $args['yourpwr_status'] ?? '',
            'tag'    => $args['yourpwr_tag'] ?? '',
            'source' => $args['yourpwr_source'] ?? '',
            'field'  => $args['yourpwr_field'] ?? '',
            'fval'   => $args['yourpwr_fval'] ?? '',
            'sort'   => $args['yourpwr_sort'] ?? '',
            'batch'  => $args['yourpwr_batch'] ?? '',
        ];
    }

    private static function list_view(int $advisorId): string
    {
        $paged = max(1, YourPWR_Request::get_int('paged') ?: 1);
        $args = self::filters_from_request();
        $counts = YourPWR_Contact_Repository::counts_for_advisor($advisorId);
        $page = YourPWR_Contact_Repository::search($advisorId, self::search_args($args), $paged, YourPWR_Contact_Repository::PER_PAGE);
        $stats = YourPWR_Contact_Repository::stats_for_advisor($advisorId, 30);
        $tags = array_slice(YourPWR_Contact_Repository::tags_for_advisor($advisorId), 0, 40, true);
        $sources = YourPWR_Contact_Repository::sources_for_advisor($advisorId);
        $csvUrl = wp_nonce_url(add_query_arg('action', 'yourpwr_contacts_csv', YourPWR_Advisor_Hub::post_url()), 'yourpwr_contacts_csv');
        $filtered = $args !== [];
        $base = explode('?', YourPWR_Advisor_Hub::url('contacts'), 2);
        parse_str($base[1] ?? '', $hidden);

        ob_start();
        ?>
        <div class="pwr-hub-tiles">
            <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo (int) $stats['views_qr']; ?></span><span class="pwr-hub-tile-l">Card opened by QR code (30 days)</span></div>
            <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo (int) $stats['views_link']; ?></span><span class="pwr-hub-tile-l">Card opened by link (30 days)</span></div>
            <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo (int) $stats['saves']; ?></span><span class="pwr-hub-tile-l">Saved your contact (30 days)</span></div>
            <a class="pwr-hub-tile<?php echo $counts['new'] > 0 ? ' is-hot' : ''; ?>" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_status' => 'new'])); ?>"><span class="pwr-hub-tile-n"><?php echo (int) $counts['new']; ?></span><span class="pwr-hub-tile-l">New contacts to follow up</span></a>
        </div>

        <div class="pwr-hub-card">
            <div class="pwr-hub-card-head">
                <h3>Your contacts <span class="pwr-hub-sub">(<?php echo number_format((int) $counts['total']); ?>)</span></h3>
                <span>
                    <a class="pwr-hub-btn" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'add'])); ?>">Add a person</a>
                    <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'board'])); ?>">Pipeline</a>
                    <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'import'])); ?>">Import a file</a>
                    <?php if ($counts['total'] > 0): ?><a href="<?php echo esc_url($csvUrl); ?>">Download as CSV</a><?php endif; ?>
                </span>
            </div>

            <?php if ($counts['total'] > 0): ?>
                <form method="get" action="<?php echo esc_url($base[0]); ?>" class="pwr-ct-search">
                    <?php foreach ($hidden as $k => $v): ?><input type="hidden" name="<?php echo esc_attr((string) $k); ?>" value="<?php echo esc_attr((string) $v); ?>"><?php endforeach; ?>
                    <input type="search" name="yourpwr_q" value="<?php echo esc_attr($args['yourpwr_q'] ?? ''); ?>" placeholder="Search name, email, phone, company, tag or notes" aria-label="Search your contacts" maxlength="100">
                    <select name="yourpwr_status" aria-label="Status">
                        <option value="">Any status</option>
                        <?php foreach (YourPWR_Pipeline::stages($advisorId) as $key => $label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($args['yourpwr_status'] ?? '', $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($tags !== []): ?>
                    <select name="yourpwr_tag" aria-label="Tag">
                        <option value="">Any tag</option>
                        <?php foreach ($tags as $tag => $n): ?><option value="<?php echo esc_attr((string) $tag); ?>" <?php selected($args['yourpwr_tag'] ?? '', (string) $tag); ?>><?php echo esc_html($tag . ' (' . $n . ')'); ?></option><?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <?php if (count($sources) > 1): ?>
                    <select name="yourpwr_source" aria-label="Where they came from">
                        <option value="">From anywhere</option>
                        <?php foreach ($sources as $key => $n): ?><option value="<?php echo esc_attr((string) $key); ?>" <?php selected($args['yourpwr_source'] ?? '', (string) $key); ?>><?php echo esc_html((YourPWR_Contact_Repository::SOURCES[$key] ?? $key) . ' (' . $n . ')'); ?></option><?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <select name="yourpwr_sort" aria-label="Order">
                        <option value="">Newest first</option>
                        <option value="old" <?php selected($args['yourpwr_sort'] ?? '', 'old'); ?>>Oldest first</option>
                        <option value="name" <?php selected($args['yourpwr_sort'] ?? '', 'name'); ?>>Name A to Z</option>
                        <option value="updated" <?php selected($args['yourpwr_sort'] ?? '', 'updated'); ?>>Recently changed</option>
                    </select>
                    <button type="submit" class="pwr-hub-btn">Search</button>
                    <?php if ($filtered): ?><a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts')); ?>">Clear</a><?php endif; ?>
                </form>
                <?php if (isset($args['yourpwr_batch'])): ?><p class="pwr-hub-sub">Showing the people from one import.</p><?php endif; ?>
                <?php if ($filtered): ?><p class="pwr-hub-sub"><?php echo number_format((int) $page['total']); ?> <?php echo (int) $page['total'] === 1 ? 'person' : 'people'; ?> found.</p><?php endif; ?>
            <?php endif; ?>

            <?php if ($page['rows'] === []): ?>
                <div class="pwr-hub-empty">
                    <p><strong><?php echo $counts['total'] === 0 ? 'No contacts yet' : 'Nobody found'; ?></strong><br>
                    <span class="pwr-hub-sub"><?php echo $counts['total'] === 0
                        ? 'People appear here when they share their details on your business card, or when you add them or import a file.'
                        : 'Try fewer words, or clear the filters.'; ?></span></p>
                    <?php if ($counts['total'] === 0): ?>
                        <p><a class="pwr-hub-btn" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'add'])); ?>">Add a person</a>
                        <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'import'])); ?>">Import a file</a>
                        <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('card')); ?>">Set up my card</a></p>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php $openTasks = []; ?>
                <?php foreach ($page['rows'] as $row): ?>
                    <?php YourPWR_Output::html(self::row($row, $openTasks)); ?>
                <?php endforeach; ?>
                <?php YourPWR_Output::html(self::pager((int) $page['total'], $paged, $args)); ?>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $row */
    /** @param array<string, mixed> $row @param array<int, int> $openTasks contact id => open tasks */
    private static function row(array $row, array $openTasks = []): string
    {
        $cid = (int) $row['id'];
        $when = strtotime((string) $row['created_at'] . ' UTC');
        $email = (string) $row['person_email'];
        $phone = (string) $row['person_phone'];
        $tel = YourPWR_Card_Vcard::phone($phone);
        $detail = trim(implode(' at ', array_filter([(string) $row['job_title'], (string) $row['company']])));
        $source = (string) $row['source'];
        $isNew = (string) $row['status'] === 'new';
        $url = YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'contact', 'cid' => (string) $cid]);

        ob_start();
        ?>
        <div class="pwr-hub-lead<?php echo $isNew && in_array($source, ['card', 'guide', 'prospect'], true) ? ' is-hot' : ''; ?>">
            <?php YourPWR_Output::html(YourPWR_Portal_Controller::avatar_html((string) $row['person_name'])); ?>
            <div class="pwr-hub-lead-main">
                <strong><a href="<?php echo esc_url($url); ?>"><?php echo esc_html((string) $row['person_name'] !== '' ? (string) $row['person_name'] : 'No name'); ?></a></strong>
                <span class="pwr-hub-sub"><?php echo esc_html($detail); ?><?php echo $detail !== '' && $when ? ' &middot; ' : ''; ?><?php echo $when ? esc_html('added ' . human_time_diff($when, time()) . ' ago') : ''; ?></span>
                <span class="pwb-leads-badge<?php echo $isNew ? ' is-hot' : ''; ?>"><?php echo esc_html(YourPWR_Pipeline::label((int) $row['advisor_id'], (string) $row['status'])); ?></span>
                <span class="pwb-leads-badge"><?php echo esc_html(YourPWR_Contact_Repository::SOURCES[$source] ?? $source); ?></span>
                <?php if (!empty($row['consent_email'])): ?><span class="pwb-leads-badge">OK to email</span><?php endif; ?>
                <?php foreach (array_slice(YourPWR_Contact_Repository::tags_of($row), 0, 4) as $tag): ?><span class="pwb-leads-badge pwr-ct-tag"><?php echo esc_html($tag); ?></span><?php endforeach; ?>
            </div>
            <div class="pwr-hub-lead-actions">
                <?php if ($email !== ''): ?><a class="pwb-portal-btn is-ghost" href="<?php echo esc_url('mailto:' . $email); ?>"><?php echo esc_html($email); ?></a><?php endif; ?>
                <?php if ($tel !== ''): ?><a class="pwb-portal-btn is-ghost" href="<?php echo esc_url('tel:' . $tel); ?>"><?php echo esc_html($phone); ?></a><?php endif; ?>
                <a class="pwb-portal-btn" href="<?php echo esc_url($url); ?>">Open</a>
            </div>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** @param array<string, string> $args */
    private static function pager(int $total, int $paged, array $args): string
    {
        $pages = (int) ceil($total / YourPWR_Contact_Repository::PER_PAGE);

        if ($pages <= 1) {
            return '';
        }

        $out = '<p class="pwr-hub-sub">';

        if ($paged > 1) {
            $out .= '<a href="' . esc_url(YourPWR_Advisor_Hub::url('contacts', $args + ['paged' => (string) ($paged - 1)])) . '">&larr; Previous</a> ';
        }

        $out .= 'Page ' . $paged . ' of ' . number_format($pages);

        if ($paged < $pages) {
            $out .= ' <a href="' . esc_url(YourPWR_Advisor_Hub::url('contacts', $args + ['paged' => (string) ($paged + 1)])) . '">Next &rarr;</a>';
        }

        return $out . '</p>';
    }

    // -------------------------------------------------------------- one person

    private static function add_view(): string
    {
        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3>Add a person</h3>
            <p class="pwr-hub-sub">Only a name or an email address is needed. The rest can be added later. Adding someone here does not email them.</p>
            <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_ADD); ?>">
                <?php wp_nonce_field(self::A_ADD); ?>
                <?php YourPWR_Output::html(self::person_fields([], 'pwr-add-')); ?>
                <p><?php YourPWR_Output::html(self::label('Notes', 'pwr-add-notes')); ?><textarea id="pwr-add-notes" name="notes" rows="3" maxlength="2000"></textarea></p>
                <p><button type="submit" class="pwr-hub-btn">Add this person</button></p>
            </form>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** How this person came to be in the list, in plain words. @param array<string, mixed> $row */
    private static function origin_text(array $row): string
    {
        $when = strtotime((string) $row['created_at'] . ' UTC');
        $date = $when ? gmdate('j M Y', $when) : '';

        switch ((string) $row['source']) {
            case 'card':
                $text = 'They shared their details through your business card on ' . $date . '.' . (!empty($row['consent_share']) ? ' They ticked the box agreeing to share them with you.' : '');
                break;
            case 'guide':
                $text = 'You added them from your guide sign-ups on ' . $date . '.';
                break;
            case 'prospect':
                $text = 'You added them from a prospect\'s report on ' . $date . '. Their quiz answers were not copied.';
                break;
            case 'import':
                $text = 'Brought in from a file on ' . $date . '. They have not agreed to anything through this website.';
                break;
            default:
                $text = 'You added them on ' . $date . '.';
        }

        $text .= !empty($row['consent_email']) ? ' They agreed to receive emails.' : ' Nothing is recorded that says they agreed to emails, so only email them if you have another proper reason to.';

        return $text;
    }

    /** @param array<string, mixed> $row */
    private static function contact_view(int $advisorId, array $row): string
    {
        $cid = (int) $row['id'];
        $links = YourPWR_Contact_Repository::links_of($row);
        $values = [
            'name' => $row['person_name'], 'email' => $row['person_email'], 'phone' => $row['person_phone'], 'company' => $row['company'],
            'job_title' => $row['job_title'], 'address' => $row['address'], 'tags' => implode(', ', YourPWR_Contact_Repository::tags_of($row)),
        ] + $links;
        $notes = YourPWR_Contact_Repository::notes_for($cid, $advisorId);
        $tel = YourPWR_Card_Vcard::phone((string) $row['person_phone']);
        $post = YourPWR_Advisor_Hub::post_url();
        $batch = (string) $row['source'] === 'import' ? (string) $row['source_ref'] : '';

        ob_start();
        ?>
        <p><a href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts')); ?>">&larr; All contacts</a></p>
        <div class="pwr-hub-card">
            <div class="pwr-ct-head">
                <?php YourPWR_Output::html(YourPWR_Portal_Controller::avatar_html((string) $row['person_name'])); ?>
                <div>
                    <h3><?php echo esc_html((string) $row['person_name'] !== '' ? (string) $row['person_name'] : 'No name'); ?></h3>
                    <span class="pwb-leads-badge"><?php echo esc_html(YourPWR_Contact_Repository::SOURCES[(string) $row['source']] ?? (string) $row['source']); ?></span>
                    <?php foreach (YourPWR_Contact_Repository::tags_of($row) as $tag): ?><span class="pwb-leads-badge pwr-ct-tag"><?php echo esc_html($tag); ?></span><?php endforeach; ?>
                </div>
                <div class="pwr-hub-lead-actions">
                    <?php YourPWR_Output::html(YourPWR_Clients::contact_button($row)); ?>
                    <?php if ((string) $row['person_email'] !== ''): ?><a class="pwb-portal-btn is-ghost" href="<?php echo esc_url('mailto:' . (string) $row['person_email']); ?>">Email</a><?php endif; ?>
                    <?php if ($tel !== ''): ?><a class="pwb-portal-btn is-ghost" href="<?php echo esc_url('tel:' . $tel); ?>">Call</a><?php endif; ?>
                </div>
            </div>
            <p class="pwr-hub-sub"><?php echo esc_html(self::origin_text($row)); ?></p>
            <?php if (trim((string) ($row['message'] ?? '')) !== ''): ?><p class="pwr-hub-sub">Their message: &ldquo;<?php echo wp_kses_post(nl2br(esc_html((string) $row['message']))); ?>&rdquo;</p><?php endif; ?>
            <?php if (trim((string) ($row['interest'] ?? '')) !== ''): ?><p class="pwr-hub-sub">Interested in: <?php echo esc_html((string) $row['interest']); ?></p><?php endif; ?>
            <?php if ($batch !== ''): ?><p class="pwr-hub-sub"><a href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_batch' => $batch])); ?>">See everyone from the same import</a></p><?php endif; ?>
        </div>

        <div class="pwr-hub-card">
            <h3>Details</h3>
            <form method="post" action="<?php echo esc_url($post); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_SAVE); ?>">
                <input type="hidden" name="contact_id" value="<?php echo (int) $cid; ?>">
                <?php wp_nonce_field(self::A_SAVE); ?>
                <?php YourPWR_Output::html(self::person_fields($values, 'pwr-ct-')); ?>
                <p><?php YourPWR_Output::html(self::label('Status', 'pwr-ct-status')); ?>
                    <select id="pwr-ct-status" name="status">
                        <?php foreach (YourPWR_Pipeline::stages($advisorId) as $key => $label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected((string) $row['status'], $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                    </select></p>
                <p><?php YourPWR_Output::html(self::label('Background notes', 'pwr-ct-bg')); ?> <span class="pwr-hub-sub">(only you see these)</span>
                    <textarea id="pwr-ct-bg" name="notes" rows="3" maxlength="2000"><?php echo esc_textarea((string) ($row['notes'] ?? '')); ?></textarea></p>
                <p><button type="submit" class="pwr-hub-btn">Save</button></p>
            </form>
        </div>


        <div class="pwr-hub-card">
            <h3>Notes log</h3>
            <p class="pwr-hub-sub">A note for each meeting, call or thought, with its date. Only you see these.</p>
            <form method="post" action="<?php echo esc_url($post); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_NOTE); ?>">
                <input type="hidden" name="contact_id" value="<?php echo (int) $cid; ?>">
                <?php wp_nonce_field(self::A_NOTE); ?>
                <p><label class="screen-reader-text" for="pwr-ct-note">New note</label><textarea id="pwr-ct-note" name="body" rows="3" maxlength="<?php echo (int) YourPWR_Contact_Repository::NOTE_MAX; ?>" placeholder="What happened? What did you agree?"></textarea></p>
                <p><button type="submit" class="pwr-hub-btn">Add note</button></p>
            </form>
            <?php foreach ($notes as $note): ?>
                <?php $at = strtotime((string) $note['created_at'] . ' UTC'); ?>
                <div class="pwr-ct-note">
                    <span class="pwr-hub-sub"><?php echo $at ? esc_html(gmdate('j M Y, H:i', $at) . ' UTC') : ''; ?></span>
                    <p><?php echo wp_kses_post(nl2br(esc_html((string) $note['body']))); ?></p>
                    <form method="post" action="<?php echo esc_url($post); ?>">
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::A_NOTE_DEL); ?>">
                        <input type="hidden" name="contact_id" value="<?php echo (int) $cid; ?>">
                        <input type="hidden" name="note_id" value="<?php echo (int) $note['id']; ?>">
                        <?php wp_nonce_field(self::A_NOTE_DEL); ?>
                        <button type="submit" class="pwb-portal-btn is-ghost">Delete note</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>






        <div class="pwr-hub-card">
            <form method="post" action="<?php echo esc_url($post); ?>">
                <input type="hidden" name="action" value="yourpwr_contact_delete">
                <input type="hidden" name="contact_id" value="<?php echo (int) $cid; ?>">
                <?php wp_nonce_field('yourpwr_contact_delete'); ?>
                <p class="pwr-hub-sub">Deleting removes this person, with their notes, from your list for good.</p>
                <p><button type="submit" class="pwr-hub-btn pwr-hub-btn-ghost">Delete this person</button></p>
            </form>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------ import

    private static function import_view(int $advisorId): string
    {
        $impId = YourPWR_Request::get_int('imp');
        $import = $impId > 0 ? YourPWR_Contact_Import::find($impId, $advisorId) : null;
        $import = $import ?? YourPWR_Contact_Import::open_for($advisorId);

        if ($import === null) {
            return self::upload_view($advisorId);
        }

        switch ((string) $import['status']) {
            case 'running':
                return self::progress_view($import);
            case 'done':
            case 'undone':
                return self::result_view($import);
            default:
                return self::match_view($advisorId, $import);
        }
    }

    private static function upload_view(int $advisorId): string
    {
        $history = YourPWR_Contact_Import::history($advisorId);
        $templateUrl = wp_nonce_url(add_query_arg(['action' => self::A_TEMPLATE], YourPWR_Advisor_Hub::post_url()), self::A_TEMPLATE);

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3>Import people from a file</h3>
            <p class="pwr-hub-sub">Bring in a spreadsheet (.csv) or a phone-book file (.vcf) with as many people as you like, up to <?php echo number_format(YourPWR_Contact_Import::MAX_ROWS); ?> at a time. You will see what will happen before anything is added, and you can undo the whole import afterwards.</p>
            <h4>Getting your list ready</h4>
            <p class="pwr-hub-sub">If your list is in your phone or email, skip this part: export it (the help at the bottom shows how) and upload the file as it is. If you are starting from your own notes or a paper list, this is the easy way.</p>
            <ol class="pwr-ct-steps">
                <li><strong>Get the blank spreadsheet.</strong> <a href="<?php echo esc_url($templateUrl); ?>">Download the blank spreadsheet</a> and open it in Excel, Numbers or Google Sheets. It already has the headings in the first row.</li>
                <li><strong>One person on each row.</strong> Type under the headings, and delete the two example rows.</li>
                <li><strong>Save it as a CSV.</strong> In Excel: File, Save As, then CSV UTF-8 (Comma delimited). In Numbers: File, Export To, CSV. In Google Sheets: File, Download, Comma-separated values.</li>
                <li><strong>Upload it here.</strong> You will see what is about to happen before anything is added.</li>
            </ol>
            <div class="pwr-ct-scroll"><table class="pwr-ct-table">
                <thead><tr><th>Heading</th><th>What to put under it</th></tr></thead>
                <tbody>
                    <?php foreach (YourPWR_Contact_Import::TEMPLATE_COLUMNS as $col): ?>
                        <tr><td><strong><?php echo esc_html($col[0]); ?></strong></td><td><?php echo esc_html($col[1]); ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <p class="pwr-hub-sub"><strong>You only need a name or an email address for each person.</strong> Everything else is optional. Other headings are understood too: First name, Last name, Mobile, Job title, Address, Town, Postcode, Website, LinkedIn, Facebook and Instagram. A heading does not have to match exactly, and if one is not recognised you will be asked what the column is on the next screen.</p>
            <p class="pwr-hub-sub">A row with no name and no email, or with an email address that is not valid, is left out. You can download those rows afterwards to fix them. Excel files (.xlsx) cannot be uploaded as they are, so save them as a CSV first.</p>
            <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>" enctype="multipart/form-data">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_UPLOAD); ?>">
                <?php wp_nonce_field(self::A_UPLOAD); ?>
                <p><label for="pwr-import-file"><strong>Choose a file</strong></label>
                    <input type="file" id="pwr-import-file" name="yourpwr_import_file" accept=".csv,.vcf,.txt,text/csv,text/vcard" required></p>
                <p><button type="submit" class="pwr-hub-btn">Upload and continue</button></p>
            </form>
            <details>
                <summary>How do I get my contacts out of my phone or email?</summary>
                <p><strong>Google Contacts:</strong> choose Export, then &ldquo;Google CSV&rdquo; or &ldquo;vCard&rdquo;. <strong>iPhone:</strong> in iCloud.com Contacts, select all, then Export vCard. <strong>Outlook:</strong> File, Open &amp; Export, Export to a file, then Comma Separated Values. <strong>Excel or Numbers:</strong> save or export as CSV. The first row of a CSV should be the column headings (Name, Email, Phone and so on).</p>
            </details>
            <p class="pwr-hub-sub"><strong>Before you import:</strong> only bring in people you have a proper reason to hold details for. Imported people have not agreed to anything through this website, so they are marked as imported, and are only counted as agreeing to emails if you tick the box saying so when you check the import. They are included if you or they ask for their data to be exported or erased.</p>
        </div>
        <?php YourPWR_Output::html(self::history_card($advisorId, $history)); ?>
        <?php

        return (string) ob_get_clean();
    }

    /** @param list<array<string, mixed>> $history */
    private static function history_card(int $advisorId, array $history): string
    {
        if ($history === []) {
            return '';
        }

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3>Earlier imports</h3>
            <?php foreach ($history as $h): ?>
                <?php
                $tally = is_array($h['result']['tally'] ?? null) ? $h['result']['tally'] : [];
                $at = strtotime((string) $h['updated_at'] . ' UTC');
                ?>
                <p><a href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'import', 'imp' => (string) $h['id']])); ?>"><?php echo esc_html((string) $h['file_name'] !== '' ? (string) $h['file_name'] : 'Import'); ?></a>
                    <span class="pwr-hub-sub">&middot; <?php echo $at ? esc_html(gmdate('j M Y', $at)) : ''; ?> &middot; <?php echo (int) ($tally['add'] ?? 0); ?> added<?php echo (string) $h['status'] === 'undone' ? ' &middot; undone' : ''; ?></span></p>
            <?php endforeach; ?>
            <p class="pwr-hub-sub">Details of an import are kept for <?php echo (int) YourPWR_Contact_Import::KEEP_DAYS; ?> days, then removed. The people it added stay in your contacts.</p>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** The matching screen, and (once checked) the dry run and the button to go. @param array<string, mixed> $import */
    private static function match_view(int $advisorId, array $import): string
    {
        $id = (int) $import['id'];
        $isVcf = (string) $import['kind'] === 'vcf';
        $samples = YourPWR_Contact_Import::sample_rows($advisorId, $id, 3);
        $options = $import['options'] + ['duplicates' => 'skip', 'tag' => '', 'webhook' => false, 'consent' => false];
        $plan = is_array($import['result']['plan'] ?? null) ? $import['result']['plan'] : null;
        $planned = (string) $import['status'] === 'planned' && $plan !== null;
        $post = YourPWR_Advisor_Hub::post_url();
        $fieldNames = YourPWR_Contact_Import::FIELDS;
        $custom = YourPWR_Contact_Import::custom_fields_for($advisorId);

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3>Check how your file is read</h3>
            <p class="pwr-hub-sub"><?php echo esc_html((string) $import['file_name']); ?> &middot; <?php echo number_format((int) $import['total']); ?> <?php echo (int) $import['total'] === 1 ? 'person' : 'people'; ?></p>
            <form method="post" action="<?php echo esc_url($post); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_PLAN); ?>">
                <input type="hidden" name="import_id" value="<?php echo (int) $id; ?>">
                <?php wp_nonce_field(self::A_PLAN); ?>

                <?php if ($isVcf): ?>
                    <p class="pwr-hub-sub">This is a phone-book file, so the details (name, email, phone, company, address, notes and groups) are matched for you. The first few people:</p>
                    <div class="pwr-ct-scroll"><table class="pwr-ct-table">
                        <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Company</th></tr></thead>
                        <tbody>
                        <?php foreach ($samples as $s): ?><tr><td><?php echo esc_html((string) ($s[0] ?? '')); ?></td><td><?php echo esc_html((string) ($s[1] ?? '')); ?></td><td><?php echo esc_html((string) (($s[3] ?? '') !== '' ? $s[3] : ($s[2] ?? ''))); ?></td><td><?php echo esc_html((string) ($s[4] ?? '')); ?></td></tr><?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php else: ?>
                    <p class="pwr-hub-sub">Each column of your file is matched to a detail below. Change any that look wrong. Choose &ldquo;Keep in notes&rdquo; to keep a column&rsquo;s words in the person&rsquo;s notes, or &ldquo;Don&rsquo;t import&rdquo; to leave it out.</p>
                    <div class="pwr-ct-scroll"><table class="pwr-ct-table pwr-ct-map">
                        <thead><tr><th>Column in your file</th><th>First rows</th><th>Use it as</th></tr></thead>
                        <tbody>
                        <?php foreach ($import['headers'] as $i => $head): ?>
                            <?php $chosen = (string) ($import['mapping'][$i] ?? ''); ?>
                            <tr>
                                <td><strong><?php echo esc_html((string) $head !== '' ? (string) $head : 'Column ' . ($i + 1)); ?></strong></td>
                                <td class="pwr-hub-sub"><?php echo esc_html(implode(' | ', array_filter(array_map(static fn (array $r): string => function_exists('mb_substr') ? mb_substr((string) ($r[$i] ?? ''), 0, 40) : substr((string) ($r[$i] ?? ''), 0, 40), $samples), static fn (string $v): bool => $v !== ''))); ?></td>
                                <td>
                                    <select name="mapping[<?php echo (int) $i; ?>]" aria-label="What <?php echo esc_attr((string) $head); ?> is">
                                        <option value="">Don&rsquo;t import</option>
                                        <?php foreach ($fieldNames as $key => $label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($chosen, $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
                                        <?php if ($custom !== []): ?><optgroup label="Your own fields"><?php foreach ($custom as $fid => $def): ?><option value="cf_<?php echo (int) $fid; ?>" <?php selected($chosen, 'cf_' . (int) $fid); ?>><?php echo esc_html((string) $def['label']); ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                                        <option value="<?php echo esc_attr(YourPWR_Contact_Import::KEEP); ?>" <?php selected($chosen, YourPWR_Contact_Import::KEEP); ?>>Keep in notes</option>
                                    </select>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>

                <fieldset class="pwr-ct-fs">
                    <legend><strong>If someone is already in your contacts</strong></legend>
                    <p class="pwr-hub-sub">Matched on email address first, then on name and phone number.</p>
                    <?php foreach (YourPWR_Contact_Import::DUPLICATES as $key => $label): ?>
                        <label><input type="radio" name="duplicates" value="<?php echo esc_attr($key); ?>" <?php checked((string) $options['duplicates'], $key); ?>> <?php echo esc_html($label); ?></label>
                    <?php endforeach; ?>
                </fieldset>

                <p><?php YourPWR_Output::html(self::label('Tag for this import', 'pwr-imp-tag')); ?>
                    <input type="text" id="pwr-imp-tag" name="tag" maxlength="40" value="<?php echo esc_attr((string) $options['tag']); ?>">
                    <span class="pwr-hub-sub">Added to everyone from this file, so you can find them again.</span></p>



                <p><button type="submit" class="pwr-hub-btn"><?php echo $planned ? 'Check again' : 'Check and preview'; ?></button></p>
            </form>
        </div>

        <?php if ($planned): ?>
            <?php YourPWR_Output::html(self::plan_card($import, $plan)); ?>
        <?php endif; ?>

        <div class="pwr-hub-card">
            <form method="post" action="<?php echo esc_url($post); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_CANCEL); ?>">
                <input type="hidden" name="import_id" value="<?php echo (int) $id; ?>">
                <?php wp_nonce_field(self::A_CANCEL); ?>
                <p class="pwr-hub-sub">Nothing has been added yet. If this is the wrong file, throw it away and start again.</p>
                <p><button type="submit" class="pwr-hub-btn pwr-hub-btn-ghost">Throw this file away</button></p>
            </form>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $import @param array<string, mixed> $plan */
    private static function plan_card(array $import, array $plan): string
    {
        $id = (int) $import['id'];
        $labels = ['add' => 'Will be added', 'update' => 'Will be filled in', 'skip' => 'Left out', 'reject' => 'Turned away'];
        $willAdd = (int) ($plan['add'] ?? 0) + (int) ($plan['update'] ?? 0);
        $rejectedUrl = wp_nonce_url(add_query_arg(['action' => self::A_REJECTED, 'import_id' => (string) $id], YourPWR_Advisor_Hub::post_url()), self::A_REJECTED);

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3>This is what will happen</h3>
            <p class="pwr-hub-sub">Nothing has been changed yet.</p>
            <div class="pwr-hub-tiles">
                <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($plan['add'] ?? 0)); ?></span><span class="pwr-hub-tile-l">New people to add</span></div>
                <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($plan['update'] ?? 0)); ?></span><span class="pwr-hub-tile-l">Already there, gaps filled in</span></div>
                <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($plan['skip'] ?? 0)); ?></span><span class="pwr-hub-tile-l">Left out (already there or repeated)</span></div>
                <div class="pwr-hub-tile<?php echo (int) ($plan['reject'] ?? 0) > 0 ? ' is-hot' : ''; ?>"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($plan['reject'] ?? 0)); ?></span><span class="pwr-hub-tile-l">Turned away</span></div>
            </div>
            <?php if ((int) ($plan['warnings'] ?? 0) > 0): ?><p class="pwr-hub-sub"><?php echo number_format((int) $plan['warnings']); ?> phone numbers could not be used and will be left out.</p><?php endif; ?>
            <?php if (!empty($plan['sample'])): ?>
                <div class="pwr-ct-scroll"><table class="pwr-ct-table">
                    <thead><tr><th>Row</th><th>Person</th><th>What happens</th></tr></thead>
                    <tbody>
                    <?php foreach ($plan['sample'] as $s): ?>
                        <?php $c = is_array($s['contact'] ?? null) ? $s['contact'] : []; ?>
                        <tr><td><?php echo (int) $s['row']; ?></td>
                            <td><?php echo esc_html((string) ($c['name'] ?? '')); ?> <span class="pwr-hub-sub"><?php echo esc_html((string) ($c['email'] ?? '')); ?></span></td>
                            <td><?php echo esc_html($labels[(string) $s['action']] ?? (string) $s['action']); ?><?php echo (string) ($s['reason'] ?? '') !== '' ? ' <span class="pwr-hub-sub">(' . esc_html((string) $s['reason']) . ')</span>' : ''; ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <p class="pwr-hub-sub">Showing the first few rows only.</p>
            <?php endif; ?>
            <?php if (!empty($plan['rejected'])): ?>
                <p><strong>Rows that will be turned away:</strong></p>
                <ul class="pwr-ct-list">
                    <?php foreach (array_slice($plan['rejected'], 0, 8) as $r): ?><li>Row <?php echo (int) $r['row']; ?>: <?php echo esc_html((string) $r['reason']); ?></li><?php endforeach; ?>
                </ul>
                <?php if (count($plan['rejected']) > 8): ?><p class="pwr-hub-sub">and <?php echo number_format(count($plan['rejected']) - 8); ?> more.</p><?php endif; ?>
                <p><a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url($rejectedUrl); ?>">Download these rows to fix</a></p>
            <?php endif; ?>

            <?php if ($willAdd > 0): ?>
                <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::A_RUN); ?>">
                    <input type="hidden" name="import_id" value="<?php echo (int) $id; ?>">
                    <?php wp_nonce_field(self::A_RUN); ?>
                    <fieldset class="pwr-ct-fs">
                        <label><input type="checkbox" name="confirm" value="1" required> I have a proper reason to hold these people&rsquo;s details. I understand they have not agreed to anything through this website, so I will not email them unless I have another proper reason to.</label>
                    </fieldset>
                    <p><button type="submit" class="pwr-hub-btn">Import <?php echo number_format((int) ($plan['add'] ?? 0)); ?> <?php echo (int) ($plan['add'] ?? 0) === 1 ? 'person' : 'people'; ?></button></p>
                </form>
            <?php else: ?>
                <p><strong>There is nobody to add from this file.</strong> Change the matching above, or throw the file away.</p>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $import */
    private static function progress_view(array $import): string
    {
        $id = (int) $import['id'];
        $total = max(1, (int) $import['total']);
        $done = min($total, (int) $import['progress']);
        $goJs = "(function(){var f=document.getElementById('pwr-ct-go');if(f){setTimeout(function(){f.submit();},600);}})();";

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3>Importing&hellip;</h3>
            <p><?php echo number_format($done); ?> of <?php echo number_format($total); ?> done</p>
            <div class="pwr-hub-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo (int) $total; ?>" aria-valuenow="<?php echo (int) $done; ?>"><span style="width:<?php echo (int) round($done / $total * 100); ?>%"></span></div>
            <form method="post" id="pwr-ct-go" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::A_RUN); ?>">
                <input type="hidden" name="import_id" value="<?php echo (int) $id; ?>">
                <?php wp_nonce_field(self::A_RUN); ?>
                <p class="pwr-hub-sub">This carries on by itself. Please keep this page open. If it stops, press the button.</p>
                <p><button type="submit" class="pwr-hub-btn">Continue</button></p>
            </form>
            <?php YourPWR_Assets::print_script($goJs); ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $import */
    private static function result_view(array $import): string
    {
        $id = (int) $import['id'];
        $tally = is_array($import['result']['tally'] ?? null) ? $import['result']['tally'] : [];
        $undone = (string) $import['status'] === 'undone';
        $rejectedUrl = wp_nonce_url(add_query_arg(['action' => self::A_REJECTED, 'import_id' => (string) $id], YourPWR_Advisor_Hub::post_url()), self::A_REJECTED);

        ob_start();
        ?>
        <div class="pwr-hub-card">
            <h3><?php echo $undone ? 'This import was undone' : 'Import finished'; ?></h3>
            <p class="pwr-hub-sub"><?php echo esc_html((string) $import['file_name']); ?></p>
            <div class="pwr-hub-tiles">
                <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($tally['add'] ?? 0)); ?></span><span class="pwr-hub-tile-l"><?php echo $undone ? 'were added, then removed' : 'People added'; ?></span></div>
                <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($tally['update'] ?? 0)); ?></span><span class="pwr-hub-tile-l">Gaps filled in</span></div>
                <div class="pwr-hub-tile"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($tally['skip'] ?? 0)); ?></span><span class="pwr-hub-tile-l">Left out</span></div>
                <div class="pwr-hub-tile<?php echo (int) ($tally['reject'] ?? 0) > 0 ? ' is-hot' : ''; ?>"><span class="pwr-hub-tile-n"><?php echo number_format((int) ($tally['reject'] ?? 0)); ?></span><span class="pwr-hub-tile-l">Turned away</span></div>
            </div>
            <?php if ((int) ($tally['reject'] ?? 0) > 0): ?>
                <p><a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url($rejectedUrl); ?>">Download the rows that were turned away</a>
                <span class="pwr-hub-sub">Each has the row number and the reason. Fix them and import the file again.</span></p>
            <?php endif; ?>
            <?php if (!$undone): ?>
                <p><a class="pwr-hub-btn" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_batch' => (string) $import['batch']])); ?>">See the people from this import</a>
                <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'import', 'imp' => '0'])); ?>">Import another file</a></p>
                <details>
                    <summary>Undo this import</summary>
                    <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>">
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::A_UNDO); ?>">
                        <input type="hidden" name="import_id" value="<?php echo (int) $id; ?>">
                        <?php wp_nonce_field(self::A_UNDO); ?>
                        <p>This removes the <?php echo number_format((int) ($tally['add'] ?? 0)); ?> people this import added, and any notes you wrote on them since. People you already had are not touched.</p>
                        <p><button type="submit" class="pwr-hub-btn pwr-hub-btn-ghost">Yes, remove them</button></p>
                    </form>
                </details>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    }
