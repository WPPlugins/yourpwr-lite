<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Front-end "My profile" form for Wellness Advisors: [yourpwr_advisor_profile].
 *
 * Replaces the separate form plugin a site would otherwise need on its
 * brand-ambassador-profile page. A logged-in Wellness Advisor edits their
 * own details here; everything is saved to the same user meta the plugin's
 * wp-admin Edit User screen and the reports/emails already read, so the two
 * places always agree.
 *
 * Existing field names are kept so nothing else on a site that reads them
 * breaks: tm_name (first name), full_name, email (the WordPress account
 * email), tm_phone, fb_social, ig_social, li_social and tm_photo.
 *
 * tm_photo: a PNG, GIF or JPG upload is added to the media library and its
 * URL is saved in tm_photo. (Older values that are a media library
 * attachment id are still read — see YourPWR_Wellness_Advisor::photo_url().)
 *
 * The prospect code, shop settings, pinned product and anything else an
 * admin controls are deliberately NOT on this form.
 */
final class YourPWR_Advisor_Profile_Form
{
    private const ACTION = 'yourpwr_advisor_profile_save';
    private const NONCE_ACTION = 'yourpwr_advisor_profile';
    private const NONCE_FIELD = 'yourpwr_advisor_profile_nonce';
    private const PHOTO_MAX_BYTES = 8388608; // 8 MB
    private const PHOTO_MIMES = [
        'jpg|jpeg|jpe' => 'image/jpeg',
        'png'          => 'image/png',
        'gif'          => 'image/gif',
    ];

    private const NAME_MAX = 80;
    private const PHONE_MAX = 40;
    private const SUBJECT_MAX = 100;
    private const PARAGRAPH_MAX = 600;
    private const PLAN_NOTE_MAX = 400;
    private const PASSWORD_MIN = 10;

    public static function register(): void
    {
        add_shortcode('yourpwr_advisor_profile', [self::class, 'render']);
        // Logged-in users only: there is deliberately no admin_post_nopriv_ hook.
        add_action('admin_post_' . self::ACTION, [self::class, 'handle_save']);
        // The form posts back to its own page and is handled here, early. Posting to
        // wp-admin/admin-post.php is unreliable: many "keep members out of wp-admin"
        // plugins and snippets redirect non-admins from there to the home page.
        add_action('init', [self::class, 'maybe_handle_post'], 20);
    }

    public static function maybe_handle_post(): void
    {
        if ((sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))) !== 'POST') {
            return;
        }
        if (!isset($_POST['action']) || sanitize_key(wp_unslash((string) $_POST['action'])) !== self::ACTION) { // phpcs:ignore WordPress.Security.NonceVerification -- only decides whether this form was submitted; handle_save() checks the nonce before it reads anything else.
            return;
        }
        if (function_exists('is_admin') && is_admin()) {
            return; // the admin-post.php route handles itself
        }

        self::handle_save();
    }

    // ---------------------------------------------------------------- render

    public static function render($atts = []): string
    {
        if (!is_user_logged_in()) {
            return '<p class="pwr-profile-note">Please <a href="' . esc_url(wp_login_url(self::current_url())) . '">log in</a> to edit your profile.</p>';
        }

        $user = wp_get_current_user();

        if (!YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            return '<p class="pwr-profile-note">This page is for ' . esc_html(YourPWR_Advisor_Title::plural()) . '.</p>';
        }

        $hub = is_array($atts) && !empty($atts['hub']);
        $userId = (int) $user->ID;
        $meta = static fn (string $key): string => (string) (get_user_meta($userId, $key, true) ?: '');

        $feedback = self::take_feedback($userId);
        $saved = YourPWR_Request::get_text('yourpwr_profile') === 'saved';


        $photoUrl = $meta('tm_photo');
        if ($photoUrl !== '' && !preg_match('#^https?://#i', $photoUrl)) {
            $photoUrl = (string) (wp_get_attachment_image_url((int) $photoUrl, 'thumbnail') ?: '');
        }

        $storedMethods = (string) $meta('yourpwr_contact_methods');
        $contactMethods = $storedMethods === '' ? array_keys(YourPWR_Wellness_Advisor::CONTACT_METHODS)
            : ($storedMethods === 'none' ? [] : explode(',', $storedMethods));

        $code = YourPWR_Wellness_Advisor::code_for_user($userId);
        $prospectUrl = $code !== '' ? YourPWR_Portal_Controller::prospect_url($code) : '';


        ob_start();
        ?>
        <!-- pwr-profile-form build 2026-10-04-d: posts to own page (not admin-post.php), readback-checks, expired-page message -->
        <div class="pwr-profile-form" data-pwr-build="2026-10-07-a"<?php echo $hub ? ' data-pwr-tabs="1"' : ''; ?>>
        <?php YourPWR_Assets::print_css_file('profile-form'); ?>

        <?php if ($saved && !$feedback['errors']): ?>
            <div class="pwr-ok">Your profile has been saved.</div>
        <?php endif; ?>
        <?php foreach ($feedback['errors'] as $message): ?>
            <div class="pwr-err"><?php echo esc_html($message); ?></div>
        <?php endforeach; ?>

        <form method="post" enctype="multipart/form-data"<?php echo $hub ? ' novalidate' : ''; ?> action="<?php echo esc_url(self::current_url()); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="yourpwr_return" value="<?php echo esc_url(self::current_url()); ?>">
            <?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD); ?>

            <fieldset data-pwr-section="about" data-pwr-title="About you">
                <legend>About you</legend>
                <div class="pwr-row">
                    <label class="pwr-label" for="tm_name">Your first name</label>
                    <input type="text" id="tm_name" name="tm_name" maxlength="<?php echo (int) self::NAME_MAX; ?>" value="<?php echo esc_attr($meta('tm_name') ?: $user->first_name); ?>" placeholder="Your First Name">
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="full_name">Full name</label>
                    <input type="text" id="full_name" name="full_name" maxlength="<?php echo (int) self::NAME_MAX; ?>" value="<?php echo esc_attr($meta('full_name') ?: $user->display_name); ?>" placeholder="Full Name">
                    <p class="pwr-help">This is the name shown to your prospects in their reports and emails.</p>
                </div>
                <div class="pwr-row">
                    <span class="pwr-label">Email</span>
                    <p><?php echo esc_html($user->user_email); ?></p>
                    <p class="pwr-help">This is your account email, and where "a prospect just completed their report" notifications are sent. To change it, use <a href="<?php echo esc_url(get_edit_profile_url($userId)); ?>">your WordPress profile</a>.</p>
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="tm_phone">Phone</label>
                    <input type="text" id="tm_phone" name="tm_phone" maxlength="<?php echo (int) self::PHONE_MAX; ?>" value="<?php echo esc_attr($meta('tm_phone')); ?>" placeholder="Phone">
                </div>
                <div class="pwr-row pwr-photo">
                    <label class="pwr-label" for="tm_photo">Photo</label>
                    <?php if ($photoUrl !== ''): ?><img src="<?php echo esc_url($photoUrl); ?>" alt=""><?php endif; ?>
                    <input type="file" id="tm_photo" name="tm_photo" accept="image/png,image/gif,image/jpeg">
                    <p class="pwr-help">PNG, GIF or JPG, up to <?php echo (int) (self::PHOTO_MAX_BYTES / 1048576); ?> MB. It goes live as soon as you save.</p>
                </div>
            </fieldset>

            <fieldset data-pwr-section="contact" data-pwr-title="Links and contact">
                <legend>Links and contact</legend>
                <div class="pwr-row">
                    <label class="pwr-label" for="fb_social">Facebook link</label>
                    <input type="url" id="fb_social" name="fb_social" value="<?php echo esc_attr($meta('fb_social')); ?>" placeholder="Facebook link">
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="ig_social">Instagram link</label>
                    <input type="url" id="ig_social" name="ig_social" value="<?php echo esc_attr($meta('ig_social')); ?>" placeholder="Instagram link">
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="li_social">LinkedIn link</label>
                    <input type="url" id="li_social" name="li_social" value="<?php echo esc_attr($meta('li_social')); ?>" placeholder="LinkedIn link">
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="yourpwr_link_url">Your own link</label>
                    <input type="text" id="yourpwr_link_label" name="yourpwr_link_label" maxlength="<?php echo (int) YourPWR_Wellness_Advisor::LINK_LABEL_MAX_LENGTH; ?>" value="<?php echo esc_attr($meta('yourpwr_link_label')); ?>" placeholder="Button text, e.g. <?php echo esc_attr(YourPWR_Wellness_Advisor::LINK_LABEL_DEFAULT); ?>" style="margin-bottom:6px;">
                    <input type="url" id="yourpwr_link_url" name="yourpwr_link_url" value="<?php echo esc_attr($meta('yourpwr_link_url')); ?>" placeholder="https://">
                    <p class="pwr-help">Shown as a button in your prospects' reports and emails (for example your own website or shop).</p>
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="yourpwr_booking_url">Your booking link</label>
                    <input type="url" id="yourpwr_booking_url" name="yourpwr_booking_url" maxlength="<?php echo (int) YourPWR_Wellness_Advisor::BOOKING_URL_MAX_LENGTH; ?>" value="<?php echo esc_attr($meta('yourpwr_booking_url')); ?>" placeholder="https://">
                    <p class="pwr-help">Your diary or booking page (Calendly, Cal.com and so on). Every report's Action Plan suggests booking time with you to go through the results, and the button goes here. Leave blank and it opens a pre-filled email to you instead.</p>
                </div>
                <div class="pwr-row">
                    <label class="pwr-label" for="yourpwr_whatsapp">Your WhatsApp number</label>
                    <input type="text" id="yourpwr_whatsapp" name="yourpwr_whatsapp" value="<?php echo esc_attr($meta('yourpwr_whatsapp')); ?>" placeholder="+44 7700 900123">
                    <p class="pwr-help">Optional. UK numbers work as you normally write them (07700 900123). For a number outside the UK, start with + and the country code. Leave blank to offer no WhatsApp button.</p>
                </div>
                <div class="pwr-row">
                    <span class="pwr-label">How prospects can contact you</span>
                    <input type="hidden" name="yourpwr_contact_methods_present" value="1">
                    <div class="pwr-groups">
                        <?php foreach (YourPWR_Wellness_Advisor::CONTACT_METHODS as $methodKey => $methodLabel): ?>
                            <label><input type="checkbox" name="yourpwr_contact_methods[]" value="<?php echo esc_attr($methodKey); ?>" <?php checked(in_array($methodKey, $contactMethods, true)); ?>> <?php echo esc_html($methodLabel); ?></label>
                        <?php endforeach; ?>
                    </div>
                    <p class="pwr-help">Tick the ways you want prospects to see in their report: the contact strip at the top, the closing card and the Action Plan buttons. A method only appears if you have filled in its details above.</p>
                </div>
            </fieldset>


            <fieldset data-pwr-section="followup" data-pwr-title="Prospect follow-up">
                <legend>Prospect follow-up</legend>
                <div class="pwr-row">
                    <input type="hidden" name="yourpwr_followup_present" value="1">
                    <label><input type="checkbox" name="yourpwr_followup_request_call" value="1" <?php checked($meta('yourpwr_request_call_off') !== '1'); ?>> Show a "Request a call" form in my prospects' reports</label>
                    <p class="pwr-help">Your prospect list and call-back requests are in your Advisor Hub.</p>
                </div>
            </fieldset>



            <?php if (!YourPWR_Edition::code_is_login()): ?>
            <fieldset data-pwr-section="code" data-pwr-title="Your link code">
                <legend>Your link code</legend>
                <div class="pwr-row">
                    <label class="pwr-label" for="yourpwr_code">Link code</label>
                    <input type="text" id="yourpwr_code" name="yourpwr_code" maxlength="40" value="<?php echo esc_attr($code); ?>" autocomplete="off" spellcheck="false">
                    <?php if ($prospectUrl !== ''): ?><p class="pwr-help">Your link is <strong><?php echo esc_html($prospectUrl); ?></strong></p><?php endif; ?>
                    <p class="pwr-help">Letters, numbers and hyphens, 3 to 40 characters. Your link and your prospect QR code update here straight away.</p>
                </div>
                <div class="pwr-row">
                    <label><input type="checkbox" name="yourpwr_code_confirm" value="1"> I understand that if I change my code, links and QR codes I have already sent out, printed or posted will stop working and will need replacing.</label>
                    <p class="pwr-help">Your digital business card keeps its own address, so it is not affected.</p>
                </div>
            </fieldset>
            <?php endif; ?>

            <fieldset data-pwr-section="password" data-pwr-title="Password">
                <legend>Your password</legend>
                <div class="pwr-row">
                    <p class="pwr-help">To change your password, use <a href="<?php echo esc_url(get_edit_profile_url($userId)); ?>">your WordPress profile</a>, or &ldquo;Lost your password?&rdquo; on the login page.</p>
                </div>
            </fieldset>

            <?php if ($prospectUrl !== '' && !$hub): ?>
            <div class="pwr-row">
                <span class="pwr-label">Your prospect link</span>
                <input type="text" readonly value="<?php echo esc_attr($prospectUrl); ?>" onclick="this.select();">
                <?php YourPWR_Output::html(YourPWR_Wellness_Advisor::qr_block($prospectUrl)); ?>
            </div>
            <?php endif; ?>

            <p class="pwr-savebar"><button type="submit">Save my profile</button></p>
        </form>

        </div>
        <?php

        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------ save

    public static function handle_save(): void
    {
        $return = self::return_url(false); // the form's own return address is only read once the nonce has passed

        if (!is_user_logged_in()) {
            wp_safe_redirect($return);
            exit;
        }

        $user = wp_get_current_user();

        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
        ) {
            // Typically a cached copy of the page carrying an out-of-date security token.
            // Say so, rather than redirecting silently as though nothing happened.
            set_transient('yourpwr_profile_feedback_' . (int) $user->ID, ['Nothing was saved because the page had expired (this can happen if the page was cached). Please reload the page and try again.'], 120);
            wp_safe_redirect($return);
            exit;
        }

        $post = YourPWR_Request::post();
        $return = self::return_url(true, $post);

        if (!YourPWR_Wellness_Advisor::is_wellness_advisor($user)) {
            set_transient('yourpwr_profile_feedback_' . (int) $user->ID, [('Nothing was saved because your account does not have the ' . YourPWR_Advisor_Title::get() . ' role.')], 120);
            wp_safe_redirect($return);
            exit;
        }

        $userId = (int) $user->ID;
        $errors = [];
        $text = static fn (string $key, int $max): string => mb_substr(sanitize_text_field((string) ($post[$key] ?? '')), 0, $max);
        $area = static fn (string $key, int $max): string => mb_substr(sanitize_textarea_field((string) ($post[$key] ?? '')), 0, $max);

        // ---- About you
        $firstName = $text('tm_name', self::NAME_MAX);
        $fullName = $text('full_name', self::NAME_MAX);
        update_user_meta($userId, 'tm_name', $firstName);
        update_user_meta($userId, 'full_name', $fullName);
        update_user_meta($userId, 'tm_phone', $text('tm_phone', self::PHONE_MAX));


        $submittedPhone = $text('tm_phone', self::PHONE_MAX);
        if ((string) get_user_meta($userId, 'tm_phone', true) !== $submittedPhone) {
            $errors[] = 'Your phone number was submitted but did not stick: something else on this site changed it back. Please tell the site administrator.';
        }


        // ---- Link code (only when it was changed and the confirmation was ticked)
        if (isset($post['yourpwr_code'])) {
            $codeResult = YourPWR_Wellness_Advisor::change_own_code($userId, (string) $post['yourpwr_code'], !empty($post['yourpwr_code_confirm']));
            if ($codeResult['message'] !== '') {
                $errors[] = $codeResult['message'];
            }
        }

        // ---- Photo (PNG, GIF or JPG → media library → URL in tm_photo)
        $photoFile = YourPWR_Request::file('tm_photo');
        if ($photoFile !== [] && $photoFile['name'] !== '' && $photoFile['error'] !== UPLOAD_ERR_NO_FILE) {
            $photo = self::store_photo($userId, $photoFile);
            if (is_wp_error($photo)) {
                $errors[] = $photo->get_error_message();
            } else {
                update_user_meta($userId, 'tm_photo', $photo);
            }
        }

        // ---- Links
        foreach (['fb_social' => 'Facebook', 'ig_social' => 'Instagram', 'li_social' => 'LinkedIn'] as $key => $label) {
            $raw = trim((string) ($post[$key] ?? ''));
            $clean = $raw !== '' ? esc_url_raw($raw, ['http', 'https']) : '';
            if ($raw !== '' && $clean === '') {
                $errors[] = "The $label link isn't a valid web address (it must start with http:// or https://), so it wasn't saved.";
                continue;
            }
            update_user_meta($userId, $key, $clean);
        }

        $rawLink = trim((string) ($post['yourpwr_link_url'] ?? ''));
        $cleanLink = $rawLink !== '' ? esc_url_raw($rawLink, ['http', 'https']) : '';
        if ($rawLink !== '' && $cleanLink === '') {
            $errors[] = "Your own link isn't a valid web address (it must start with http:// or https://), so it wasn't saved.";
        } else {
            update_user_meta($userId, 'yourpwr_link_url', $cleanLink);
        }
        update_user_meta($userId, 'yourpwr_link_label', $text('yourpwr_link_label', YourPWR_Wellness_Advisor::LINK_LABEL_MAX_LENGTH));

        $rawBooking = trim((string) ($post['yourpwr_booking_url'] ?? ''));
        $cleanBooking = $rawBooking !== '' ? esc_url_raw($rawBooking, ['http', 'https']) : '';
        if ($rawBooking !== '' && $cleanBooking === '') {
            $errors[] = "Your booking link isn't a valid web address (it must start with http:// or https://), so it wasn't saved.";
        } else {
            update_user_meta($userId, 'yourpwr_booking_url', mb_substr($cleanBooking, 0, YourPWR_Wellness_Advisor::BOOKING_URL_MAX_LENGTH));
        }

        $rawWhatsapp = $text('yourpwr_whatsapp', 40);
        $normWhatsapp = YourPWR_Wellness_Advisor::normalise_whatsapp($rawWhatsapp);
        if ($rawWhatsapp !== '' && $normWhatsapp === '') {
            $errors[] = 'Your WhatsApp number wasn\'t saved: it doesn\'t look like a valid number. UK numbers work as normal (07700 900123); for other countries start with + and the country code.';
        } else {
            update_user_meta($userId, 'yourpwr_whatsapp', $normWhatsapp !== '' ? '+' . $normWhatsapp : '');
        }

        if (isset($post['yourpwr_contact_methods_present'])) {
            $chosen = isset($post['yourpwr_contact_methods']) ? array_map('sanitize_key', (array) $post['yourpwr_contact_methods']) : [];
            $chosen = array_values(array_intersect($chosen, array_keys(YourPWR_Wellness_Advisor::CONTACT_METHODS)));
            update_user_meta($userId, 'yourpwr_contact_methods', empty($chosen) ? 'none' : implode(',', $chosen));
        }

        // ---- Reports and results email


        if (isset($post['yourpwr_followup_present'])) {
            update_user_meta($userId, 'yourpwr_request_call_off', isset($post['yourpwr_followup_request_call']) ? '' : '1');
        }



        if ($errors) {
            set_transient('yourpwr_profile_feedback_' . $userId, $errors, 120);
        }

        wp_safe_redirect(add_query_arg('yourpwr_profile', 'saved', $return));
        exit;
    }

    /**
     * Validates and adds a PNG/GIF/JPG to the media library; returns its URL.
     *
     * @param array<string, mixed> $file One $_FILES entry
     * @return string|WP_Error
     */
    public static function store_photo(int $userId, array $file)
    {
        if ((int) ($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
            return new WP_Error('yourpwr_photo', 'Your photo could not be uploaded (the file may be too large). Your other changes were saved.');
        }

        if ((int) ($file['size'] ?? 0) > self::PHOTO_MAX_BYTES) {
            return new WP_Error('yourpwr_photo', 'Your photo is larger than ' . (int) (self::PHOTO_MAX_BYTES / 1048576) . ' MB, so it was not uploaded. Your other changes were saved.');
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $moved = wp_handle_upload($file, [
            'test_form' => false,
            'mimes'     => self::PHOTO_MIMES,
        ]);

        if (!is_array($moved) || !empty($moved['error']) || empty($moved['file']) || empty($moved['url'])) {
            return new WP_Error('yourpwr_photo', 'Your photo must be a PNG, GIF or JPG image, so it was not uploaded. Your other changes were saved.');
        }

        $attachmentId = wp_insert_attachment([
            'post_mime_type' => (string) $moved['type'],
            'post_title'     => sanitize_text_field(pathinfo((string) $moved['file'], PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'inherit',
            'post_author'    => $userId,
        ], (string) $moved['file']);

        if (is_wp_error($attachmentId) || !$attachmentId) {
            return new WP_Error('yourpwr_photo', 'Your photo was uploaded but could not be added to the media library. Your other changes were saved.');
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        $metadata = wp_generate_attachment_metadata($attachmentId, (string) $moved['file']);
        wp_update_attachment_metadata($attachmentId, $metadata);

        return (string) (wp_get_attachment_url($attachmentId) ?: $moved['url']);
    }

    // --------------------------------------------------------------- helpers

    /** @return array{errors: list<string>} */
    private static function take_feedback(int $userId): array
    {
        $key = 'yourpwr_profile_feedback_' . $userId;
        $errors = get_transient($key);
        if ($errors) {
            delete_transient($key);
        }

        return ['errors' => is_array($errors) ? array_values(array_map('strval', $errors)) : []];
    }

    private static function current_url(): string
    {
        // The address the visitor is actually on. get_permalink() can be empty or wrong when the
        // shortcode sits in a theme template, header/footer or page-builder block, which sent
        // people to the home page after saving.
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_HOST'])) : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '';
        if ($host !== '' && $uri !== '' && function_exists('remove_query_arg')) {
            $uri = remove_query_arg(['yourpwr_profile'], $uri);

            return (is_ssl() ? 'https://' : 'http://') . $host . $uri;
        }

        $permalink = function_exists('get_permalink') ? get_permalink() : false;

        return $permalink ? (string) $permalink : home_url('/');
    }

    /**
     * Where to send the person afterwards. The form's own return address is only used
     * when $trusted is true, which is after the nonce has been verified.
     *
     * @param array<string, mixed> $post the cleaned form (YourPWR_Request::post())
     */
    private static function return_url(bool $trusted = false, array $post = []): string
    {
        $raw = $trusted && isset($post['yourpwr_return']) ? esc_url_raw((string) $post['yourpwr_return']) : '';

        $referer = function_exists('wp_get_referer') ? wp_get_referer() : false;

        return wp_validate_redirect($raw, $referer ? (string) $referer : home_url('/'));
    }
}
