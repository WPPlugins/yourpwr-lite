<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The two Advisor Hub tabs for the business card (plan item 52):
 *
 *   My card    switch the card on, choose what it shows, the card address,
 *              the QR code, the link, alerts.
 *   Contacts   the card's counts (opened by QR, opened by link, contact saved,
 *              details shared), and everyone who shared their details: status,
 *              private notes, delete, CSV download.
 *
 * Every read and change is for the logged-in advisor only: the advisor is found
 * from the login (never from a value in the request), and a contact is looked up
 * by its id AND that advisor's id, so one advisor can never reach another's.
 * Changes are forms posted to admin-post.php with a nonce, answered with a
 * redirect back to the tab.
 */
final class YourPWR_Card_Hub
{
    private const ACTION_SAVE = 'yourpwr_card_save';
    private const ACTION_CONTACT = 'yourpwr_contact_update';
    private const ACTION_DELETE = 'yourpwr_contact_delete';
    private const ACTION_CSV = 'yourpwr_contacts_csv';

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [self::class, 'handle_save']);
        add_action('admin_post_' . self::ACTION_CONTACT, [self::class, 'handle_contact']);
        add_action('admin_post_' . self::ACTION_DELETE, [self::class, 'handle_delete']);
        add_action('admin_post_' . self::ACTION_CSV, [self::class, 'handle_csv']);
    }

    // ------------------------------------------------------------------
    // Changes
    // ------------------------------------------------------------------

    /** The logged-in advisor's id, or null (and the request is refused). */
    private static function advisor_id(): ?int
    {
        $resolved = YourPWR_Portal_Controller::resolve_current_consultant();

        return $resolved['status'] === 'ok' ? (int) $resolved['consultant']['id'] : null;
    }

    private static function guard(string $action): int
    {
        $id = self::advisor_id();

        if ($id === null) {
            wp_die(esc_html('Please log in as ' . YourPWR_Advisor_Title::a() . ' to do that.'), 'Not allowed', ['response' => 403]);
        }

        check_admin_referer($action);

        return $id;
    }

    private static function back(string $tab, array $args = []): void
    {
        wp_safe_redirect(YourPWR_Advisor_Hub::url($tab, $args));
        exit;
    }

    public static function handle_save(): void
    {
        check_admin_referer(self::ACTION_SAVE);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();

        $message = self::apply_save($id, $post, ['logo' => YourPWR_Request::file('logo')]);

        if ($message !== '') {
            self::flash($id, $message);
        }

        self::back('card', ['yourpwr_note' => $message === '' ? 'saved' : 'problem']);
    }

    /**
     * Saves the My card form. Returns '' on success, or the problems found in
     * plain words (the rest is saved either way).
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files the uploaded files ($_FILES): 'logo' is the only one used
     */
    public static function apply_save(int $advisorId, array $post, array $files = []): string
    {
        $problems = YourPWR_Business_Card::save_settings($advisorId, $post);

        $wanted = trim((string) ($post['slug'] ?? ''));

        if ($wanted !== '') {
            $error = YourPWR_Business_Card::set_slug($advisorId, $wanted);

            if ($error !== null) {
                $problems[] = $error;
            }
        }

        return implode(' ', $problems);
    }

    public static function handle_contact(): void
    {
        check_admin_referer(self::ACTION_CONTACT);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();

        self::apply_contact($id, absint($post['contact_id'] ?? 0), $post);

        self::back('contacts', ['yourpwr_note' => 'updated']);
    }

    /** @param array<string, mixed> $post */
    public static function apply_contact(int $advisorId, int $contactId, array $post): bool
    {
        if ($contactId <= 0 || YourPWR_Contact_Repository::find($contactId, $advisorId) === null) {
            return false;
        }

        $status = (string) ($post['status'] ?? '');

        if ($status !== '' && YourPWR_Pipeline::has($advisorId, $status)) {
            YourPWR_Contact_Repository::set_status($contactId, $advisorId, $status);
        }

        if (array_key_exists('notes', $post)) {
            YourPWR_Contact_Repository::set_notes($contactId, $advisorId, sanitize_textarea_field((string) $post['notes']));
        }

        return true;
    }

    public static function handle_delete(): void
    {
        check_admin_referer(self::ACTION_DELETE);
        $id = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();

        YourPWR_Contact_Repository::delete(absint($post['contact_id'] ?? 0), $id);

        self::back('contacts', ['yourpwr_note' => 'deleted']);
    }

    public static function handle_csv(): void
    {
        $id = self::guard(self::ACTION_CSV);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="my-contacts-' . gmdate('Y-m-d') . '.csv"');
        header('X-Content-Type-Options: nosniff');

        YourPWR_Output::stream(self::csv($id));
        exit;
    }

    /**
     * The advisor's contacts as CSV text. A byte-order mark at the front lets Excel read accents correctly.
     * The columns Name, Email, Phone, Company, Job title, Address, Website, LinkedIn, Facebook, Instagram,
     * Tags and Notes are the ones the importer matches by name, so the file can be brought back in.
     */
    public static function csv(int $advisorId): string
    {
        $head = ['Name', 'Email', 'Phone', 'Company', 'Job title', 'Address', 'Website', 'LinkedIn', 'Facebook', 'Instagram', 'Tags', 'Notes', 'Interested in', 'Message', 'Status', 'Where they came from', 'Agreed to emails', 'How they found the card', 'Added on (UTC)', 'Dated notes'];
        $custom = [];
        $answers = [];

        $out = "\xEF\xBB\xBF" . self::csv_line($head);

        $notes = YourPWR_Contact_Repository::notes_by_contact($advisorId);

        foreach (YourPWR_Contact_Repository::all_for_advisor($advisorId, 1000000) as $row) {
            $links = YourPWR_Contact_Repository::links_of($row);
            $log = [];

            foreach ($notes[(int) $row['id']] ?? [] as $note) {
                $log[] = substr((string) $note['created_at'], 0, 10) . ': ' . (string) $note['body'];
            }

            $cells = [
                (string) $row['person_name'],
                (string) $row['person_email'],
                (string) $row['person_phone'],
                (string) $row['company'],
                (string) $row['job_title'],
                (string) ($row['address'] ?? ''),
                $links['website'] ?? '',
                $links['linkedin'] ?? '',
                $links['facebook'] ?? '',
                $links['instagram'] ?? '',
                implode(', ', YourPWR_Contact_Repository::tags_of($row)),
                (string) ($row['notes'] ?? ''),
                (string) ($row['interest'] ?? ''),
                (string) ($row['message'] ?? ''),
                YourPWR_Pipeline::label((int) $row['advisor_id'], (string) $row['status']),
                YourPWR_Contact_Repository::SOURCES[(string) ($row['source'] ?? '')] ?? (string) ($row['source'] ?? ''),
                !empty($row['consent_email']) ? 'Yes' : 'No',
                (string) $row['source'] === 'card' ? (string) ($row['source_ref'] ?? '') : '',
                (string) $row['created_at'],
                implode("\n", $log),
            ];


            $out .= self::csv_line($cells);
        }

        return $out;
    }

    /** @param list<string> $cells */
    private static function csv_line(array $cells): string
    {
        return implode(',', array_map([self::class, 'csv_cell'], $cells)) . "\r\n";
    }

    /**
     * One cell. A value that a spreadsheet could read as a formula (starting
     * with = or @, a tab or return, or a + or - that is not just a number or phone
     * number) gets a leading apostrophe, so a hostile contact cannot run anything
     * when the advisor opens the file.
     */
    public static function csv_cell(string $value): string
    {
        $value = str_replace("\r\n", "\n", $value);

        if (preg_match('/^[=@\t\r]/', $value) || (preg_match('/^[+-]/', $value) && !preg_match('/^[+-]?[\d\s().-]+$/', $value))) {
            $value = "'" . $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    // ------------------------------------------------------------------
    // Flash message (one line shown once after a save)
    // ------------------------------------------------------------------

    private static function flash(int $advisorId, string $message): void
    {
        set_transient('yourpwr_card_flash_' . $advisorId, $message, 120);
    }

    private static function take_flash(int $advisorId): string
    {
        $message = get_transient('yourpwr_card_flash_' . $advisorId);

        if ($message !== false) {
            delete_transient('yourpwr_card_flash_' . $advisorId);
        }

        return is_string($message) ? $message : '';
    }

    // ------------------------------------------------------------------
    // My card
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $consultant */
    public static function card_view(array $consultant): string
    {
        $id = (int) $consultant['id'];
        $slug = YourPWR_Business_Card::ensure_slug($id);
        $enabled = YourPWR_Business_Card::is_enabled($id);
        $visible = array_flip(YourPWR_Business_Card::visible_fields($id));
        $s = YourPWR_Business_Card::settings($id);
        $note = sanitize_key(YourPWR_Request::get_text('yourpwr_note'));
        $flash = self::take_flash($id);
        $cardUrl = YourPWR_Business_Card::url($id);
        $qrSvg = $enabled ? YourPWR_Qr_Code::dataUri(YourPWR_Business_Card::qr_target($id), 8, 4) : '';

        ob_start();
        ?>
        <?php if ($note === 'saved'): ?>
            <p class="pwr-ok" role="status" style="padding:10px 14px;">Saved.</p>
        <?php elseif ($flash !== ''): ?>
            <p class="pwr-hub-alert" role="alert"><?php echo esc_html($flash); ?> Everything else on this page was saved.</p>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>" enctype="multipart/form-data">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_SAVE); ?>">
            <?php wp_nonce_field(self::ACTION_SAVE); ?>

            <div class="pwr-hub-card">
                <div class="pwr-hub-card-head"><h3>Your digital business card</h3></div>
                <p class="pwr-hub-sub">A one-page card for your phone. People scan your QR code or open your link, save you to their contacts in one tap, and can take your wellness quiz. It uses no cookies and loads fast.</p>
                <fieldset style="border:0;padding:0;margin:0;">
                    <label><input type="checkbox" name="enabled" value="1" <?php checked($enabled); ?>><span><strong>Switch my card on</strong>. While it is off, the address shows a &ldquo;not found&rdquo; page.</span></label>
                </fieldset>

                <?php if ($enabled): ?>
                    <div class="pwr-hub-copy">
                        <input type="text" readonly value="<?php echo esc_attr($cardUrl); ?>" aria-label="Your card address" onfocus="this.select()">
                        <button type="button" class="pwr-hub-btn pwr-hub-btn-ghost" data-pwr-copy="<?php echo esc_attr($cardUrl); ?>">Copy link</button>
                        <a class="pwr-hub-btn" href="<?php echo esc_url(YourPWR_Business_Card::url($id, '', ['me' => '1'])); ?>" target="_blank" rel="noopener">Open my card</a>
                    </div>
                    <p class="pwr-hub-sub">Open your card on your phone with the button above, then add it to your home screen (the card explains how). It then opens in a second, even with no signal, ready to show or scan.</p>
                <?php endif; ?>
            </div>

            <?php if ($enabled): ?>
                <div class="pwr-hub-card pwr-hub-share-grid">
                    <div>
                        <h3>Your card QR code</h3>
                        <p class="pwr-hub-sub">Put it on a business card, flyer, banner or your phone screen. Anyone who scans it lands on your card.</p>
                        <img class="pwr-hub-qr" src="<?php echo esc_attr($qrSvg); ?>" width="180" height="180" alt="QR code for your business card">
                        <p>
                            <?php if (function_exists('imagecreate')): ?>
                                <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Business_Card::url($id, 'qr.png')); ?>" download="my-card-qr.png">Download PNG</a>
                            <?php endif; ?>
                            <a class="pwr-hub-btn pwr-hub-btn-ghost" href="<?php echo esc_url(YourPWR_Business_Card::url($id, 'qr.svg')); ?>" download="my-card-qr.svg">Download SVG</a>
                        </p>
                    </div>
                    <div>
                        <h3>How your card has been used</h3>
                        <p class="pwr-hub-sub">Last 30 days. These are totals only: no names, no cookies.</p>
                        <?php YourPWR_Output::html(self::stats_list($id)); ?>
                        <p><a href="<?php echo esc_url(YourPWR_Advisor_Hub::url('contacts')); ?>">See the people who shared their details</a></p>
                    </div>
                </div>
            <?php endif; ?>

            <div class="pwr-hub-card">
                <h3>What your card shows</h3>
                <p class="pwr-hub-sub">Your name is always shown. Tick only what you are happy for anyone holding your QR code to see. The same choices decide what goes into the contact people save.</p>
                <fieldset style="border:0;padding:0;margin:0;">
                    <?php foreach (YourPWR_Business_Card::FIELDS as $key => $field): ?>
                        <label>
                            <input type="checkbox" name="fields[]" value="<?php echo esc_attr($key); ?>" <?php checked(isset($visible[$key])); ?>>
                            <span><?php echo esc_html($field['label']); ?><?php if ($field['hint'] !== ''): ?> <span class="pwr-hub-sub">&mdash; <?php echo esc_html($field['hint']); ?></span><?php endif; ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            </div>

            <div class="pwr-hub-card">
                <h3>Your words</h3>
                <p class="pwr-hub-sub">Your email, phone, WhatsApp, website and booking link come from My profile.</p>
                <p><label for="pwr-card-role"><strong>Role</strong></label>
                    <input type="text" id="pwr-card-role" name="role" maxlength="<?php echo (int) YourPWR_Business_Card::ROLE_MAX; ?>" value="<?php echo esc_attr($s['role']); ?>" placeholder="Independent <?php echo esc_html(YourPWR_Advisor_Title::get()); ?>"></p>
                <p><label for="pwr-card-bio"><strong>Short introduction</strong></label>
                    <textarea id="pwr-card-bio" name="bio" rows="4" maxlength="<?php echo (int) YourPWR_Business_Card::BIO_MAX; ?>" placeholder="A sentence or two about how you help."><?php echo esc_textarea($s['bio']); ?></textarea></p>
                <p><label for="pwr-card-acc"><strong>Accreditations and registrations</strong> <span class="pwr-hub-sub">(one per line, up to <?php echo (int) YourPWR_Business_Card::ACCRED_LINES; ?>; shown if ticked above)</span></label>
                    <textarea id="pwr-card-acc" name="accreditations" rows="3" placeholder="Registered Nutritionist (AfN)&#10;Member, BANT"><?php echo esc_textarea($s['accreditations']); ?></textarea></p>
                <p><label for="pwr-card-btnl"><strong>Your own button</strong> <span class="pwr-hub-sub">(for example &ldquo;Book a free taster&rdquo;; shown if ticked above)</span></label>
                    <input type="text" id="pwr-card-btnl" name="button_label" maxlength="<?php echo (int) YourPWR_Business_Card::BUTTON_LABEL_MAX; ?>" value="<?php echo esc_attr($s['buttonLabel']); ?>" placeholder="Button words">
                    <input type="url" id="pwr-card-btnu" name="button_url" maxlength="<?php echo (int) YourPWR_Business_Card::URL_MAX; ?>" value="<?php echo esc_attr($s['buttonUrl']); ?>" placeholder="https://" aria-label="Your own button web address"></p>
                <p><label for="pwr-card-video"><strong>Introduction video link</strong> <span class="pwr-hub-sub">(YouTube or Vimeo; shown if ticked above)</span></label>
                    <input type="url" id="pwr-card-video" name="video_url" maxlength="<?php echo (int) YourPWR_Business_Card::URL_MAX; ?>" value="<?php echo esc_attr($s['videoUrl']); ?>" placeholder="https://www.youtube.com/watch?v=..."></p>
                <p><label for="pwr-card-address"><strong>Address</strong> <span class="pwr-hub-sub">(one line, shown only if ticked above)</span></label>
                    <input type="text" id="pwr-card-address" name="address" maxlength="<?php echo (int) YourPWR_Business_Card::ADDRESS_MAX; ?>" value="<?php echo esc_attr($s['address']); ?>"></p>
            </div>

            <div class="pwr-hub-card">
                <h3>When someone shares their details</h3>
                <p class="pwr-hub-sub">Everyone must give their name and tick the box agreeing to share their details with you. Choose what else you need.</p>
                <p><label for="pwr-card-require"><strong>We must be given</strong></label>
                    <select id="pwr-card-require" name="require">
                        <?php foreach (YourPWR_Business_Card::REQUIRE_CHOICES as $key => $label): ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($s['require'], $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></p>
                <p><label for="pwr-card-imode"><strong>Ask what they are interested in</strong></label>
                    <select id="pwr-card-imode" name="interest_mode">
                        <?php foreach (YourPWR_Business_Card::INTEREST_MODES as $key => $label): ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($s['interestMode'], $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="pwr-hub-sub">&ldquo;The mini-quiz topics&rdquo; offers <?php echo esc_html(implode(', ', YourPWR_Business_Card::mini_quiz_topics())); ?>. After they share, they are offered the matching mini-quiz.</span></p>
                <p><label for="pwr-card-ilabel"><strong>The question</strong> <span class="pwr-hub-sub">(leave empty for &ldquo;What are you interested in?&rdquo;)</span></label>
                    <input type="text" id="pwr-card-ilabel" name="interest_label" maxlength="<?php echo (int) YourPWR_Business_Card::INTEREST_LABEL_MAX; ?>" value="<?php echo esc_attr($s['interestLabel']); ?>"></p>
                <p><label for="pwr-card-iopts"><strong>My own list</strong> <span class="pwr-hub-sub">(one choice per line, up to <?php echo (int) YourPWR_Business_Card::INTEREST_OPTIONS_MAX; ?>; used when &ldquo;My own list&rdquo; is chosen. To link a choice to a mini-quiz, add a bar and its name, for example <em>Better sleep | sleep</em>.)</span></label>
                    <textarea id="pwr-card-iopts" name="interest_options" rows="4" placeholder="Weight and energy&#10;Better sleep | sleep&#10;Gut health | digestive"><?php echo esc_textarea($s['interestOptions']); ?></textarea></p>
                <p><label for="pwr-card-event"><strong>Event tag</strong> <span class="pwr-hub-sub">(optional. Everyone who shares their details gets this tag, for example <em>Leeds Expo 2026</em>. Change it for the next event.)</span></label>
                    <input type="text" id="pwr-card-event" name="event_tag" maxlength="<?php echo (int) YourPWR_Contact_Repository::TAG_MAX; ?>" value="<?php echo esc_attr($s['eventTag']); ?>"></p>
            </div>

            <div class="pwr-hub-card">
                <h3>Card address</h3>
                <p class="pwr-hub-sub">This stays the same even if you change your quiz code. If you change it, your last two old addresses keep working and forward to the new one, so a printed QR code never breaks.</p>
                <p><label for="pwr-card-slug"><span class="pwr-hub-sub"><?php echo esc_html(home_url('/yourpwr/vc/')); ?></span></label>
                    <input type="text" id="pwr-card-slug" name="slug" maxlength="<?php echo (int) YourPWR_Business_Card::SLUG_MAX; ?>" value="<?php echo esc_attr($slug); ?>"></p>
            </div>

            <div class="pwr-hub-card">
                <h3>Options</h3>
                <fieldset style="border:0;padding:0;margin:0;">
                    <label><input type="checkbox" name="alerts_off" value="1" <?php checked($s['alertsOff']); ?>><span>Do not email me when someone shares their details. They still appear in Contacts.</span></label>
                    <label><input type="checkbox" name="index" value="1" <?php checked($s['index']); ?>><span>Let search engines find my card. By default they are asked not to list it.</span></label>
                </fieldset>
            </div>


            <p><button type="submit" class="pwr-hub-btn">Save my card</button></p>
        </form>
        <?php

        return (string) ob_get_clean();
    }

    /** @return string a small list of the 30-day counts */
    private static function stats_list(int $advisorId): string
    {
        $stats = YourPWR_Contact_Repository::stats_for_advisor($advisorId, 30);

        return '<ul class="pwr-hub-sub" style="margin:0 0 12px;padding-left:18px;">'
            . '<li><strong>' . $stats['views_qr'] . '</strong> opened from your QR code</li>'
            . '<li><strong>' . $stats['views_link'] . '</strong> opened from a link</li>'
            . '<li><strong>' . $stats['saves'] . '</strong> saved your contact</li>'
            . '<li><strong>' . $stats['shares'] . '</strong> shared their details with you</li>'
            . '</ul>';
    }

    // ------------------------------------------------------------------
    // Contacts
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $consultant */
    public static function contacts_view(array $consultant): string
    {
        return YourPWR_Contacts_Hub::view($consultant);
    }
}
