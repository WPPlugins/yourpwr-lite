<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- this class prints whole pages and page sections that it builds itself, with every piece of text escaped (esc_html, esc_attr, esc_url) at the point it is added; the pieces are joined and printed once.

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The Advisor Hub reads only read-only navigation values (tab, filter, report id); every change is made through a form that carries its own nonce, and every page checks the advisor's login first.

/**
 * The password-protected front-end "portal" a Wellness Advisor logs into
 * with their own ordinary WP user account (see YourPWR_Wellness_Advisor) —
 * their own prospect code and QR code, and a list of only their own
 * prospects' reports, each re-downloadable as a PDF. Nothing here is
 * available in wp-admin: a Wellness Advisor's login carries no wp-admin
 * capabilities at all (see YourPWR_Activator::WELLNESS_ADVISOR_ROLE).
 *
 * Every page and action here starts from is_user_logged_in() plus "is
 * *this* WP user a Wellness Advisor" — never a guid or advisor id taken
 * from the request — so one Wellness Advisor can never see or download
 * another's prospects' reports.
 */
class YourPWR_Portal_Controller
{
    public const PER_PAGE = 20;

    public static function render(): void
    {
        // The Advisor Hub page replaces this stand-alone portal: send anyone
        // with an old bookmark there, keeping a status filter or page number.
        $hub = YourPWR_Advisor_Hub::page_url();

        if ($hub !== null) {
            $args = ['yourpwr_tab' => 'prospects'];

            if (YourPWR_Request::has('yourpwr_status')) {
                $args['yourpwr_status'] = sanitize_key(YourPWR_Request::get_text('yourpwr_status'));
            }

            if (YourPWR_Request::has('paged')) {
                $args['paged'] = (string) max(1, YourPWR_Request::get_int('paged'));
            }

            wp_safe_redirect(add_query_arg($args, $hub));
            exit;
        }

        $resolved = self::resolve_current_consultant();

        if ($resolved['status'] === 'not_logged_in') {
            wp_safe_redirect(wp_login_url(home_url('/yourpwr/portal/')));
            exit;
        }

        if ($resolved['status'] === 'not_linked') {
            self::render_shell(
                (YourPWR_Advisor_Title::get() . ' Portal'),
                ('<p>Your account isn\'t linked to ' . esc_html(YourPWR_Advisor_Title::a()) . ' profile yet. Please contact the site admin to get this set up.</p>')
            );
            return;
        }

        $consultant = $resolved['consultant'];
        $paged = max(1, YourPWR_Request::get_int('paged'));

        $body = self::render_link_card($consultant)
            . self::render_reports_card($consultant, $paged, self::PER_PAGE)
            . self::render_guide_signups_card($consultant, 1, self::PER_PAGE);

        self::render_shell((YourPWR_Advisor_Title::get() . ' Portal — ') . $consultant['name'], $body);
    }

    /**
     * Resolves which Wellness Advisor (if any) the CURRENTLY logged-in WP
     * user is — the one place this decision gets made, so the full
     * /yourpwr/portal/ page above and the front-end shortcodes (see
     * YourPWR_Portal_Shortcodes) always agree on "whose data", strictly from
     * the logged-in session, never from a shortcode attribute or request
     * value.
     *
     * Since a Wellness Advisor is now a native WP user rather than a
     * separate post linked to a shadow account (see YourPWR_Wellness_Advisor's
     * own docblock), the logged-in user's own ID IS the advisor ID — no
     * separate "find the post linked to this user" lookup needed any more.
     *
     * @return array{status:string,consultant:?array} status is one of
     *         'not_logged_in', 'not_linked', 'ok'.
     */
    public static function resolve_current_consultant(): array
    {
        if (!is_user_logged_in()) {
            return ['status' => 'not_logged_in', 'consultant' => null];
        }

        $consultant = YourPWR_Wellness_Advisor::find_by_id(get_current_user_id());

        if ($consultant === null || !YourPWR_Wellness_Advisor::is_active_advisor((int) $consultant['id'])) {
            return ['status' => 'not_linked', 'consultant' => null];
        }

        return ['status' => 'ok', 'consultant' => $consultant];
    }

    /**
     * The "Your prospect link" card — the copyable quiz URL, the raw code,
     * and its QR code. Shared by the full portal page and, in split form
     * (see YourPWR_Portal_Shortcodes::render_url()/render_qr()), the two
     * standalone shortcodes that let either piece be dropped into any page
     * on its own.
     */
    public static function render_link_card(array $consultant, bool $showUrl = true, bool $showQr = true, bool $showCode = true): string
    {
        $code = self::prospect_code($consultant);
        $quizUrl = self::prospect_url($code);

        ob_start();
        ?>
        <div class="pwb-portal-card">
            <?php if ($showUrl): ?>
                <h2>Your prospect link</h2>
                <p>Send this link to a prospect — their finished report will list your contact details.</p>
                <p><code class="pwb-portal-code"><?php echo esc_html($quizUrl); ?></code></p>
                <?php if ($showCode): ?>
                    <p>Your code: <strong><?php echo esc_html($code); ?></strong></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($showQr): ?>
                <?php if (!$showUrl): ?>
                    <h2>Your prospect QR code</h2>
                <?php endif; ?>
                <img class="pwb-portal-qr" src="<?php echo esc_attr(YourPWR_Qr_Code::dataUri($quizUrl, 5, 3)); ?>" width="150" height="150" alt="QR code linking to your prospect quiz">
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * The "Your prospects" card (was "Your reports", 7 Oct 2026): a paginated
     * list of only this advisor's own prospects, with where each one is (the
     * advisor's own status for them, and what they have done since), and the
     * quickest ways to get in touch. Pagination and filter links target the
     * current URL (no hardcoded /yourpwr/portal/ base) so this same markup works
     * both on the fixed portal page and wherever [yourpwr_prospect_reports] is
     * dropped.
     *
     * Activity (re-opened, tapped a contact button) is a Pro signal and shows
     * only when it has been recorded; a request for a call shows on every
     * site.
     */
    public static function render_reports_card(array $consultant, int $paged, int $perPage): string
    {
        $consultantId = (int) $consultant['id'];

        // Older reports (made before the prospect list existed) are filled in
        // a page at a time as the advisor opens their list.
        YourPWR_Lead_Repository::backfill_for_consultant($consultantId);

        $filter = sanitize_key(YourPWR_Request::get_text('yourpwr_status'));
        $filter = isset(YourPWR_Lead_Repository::STATUSES[$filter]) ? $filter : '';
        $flash = YourPWR_Contacts_Hub::take_flash($consultantId);

        $counts = YourPWR_Lead_Repository::counts_for_consultant($consultantId);
        $result = YourPWR_Lead_Repository::list_for_consultant($consultantId, $filter, $paged, $perPage);
        $totalPages = (int) ceil($result['total'] / $perPage);
        $allCount = array_sum($counts);
        $restUrl = rest_url('yourpwr/v1/lead-status');
        $nonce = wp_create_nonce('wp_rest');
        $now = time();

        $leadsJs = '            (function(){
                document.querySelectorAll(".pwb-leads").forEach(function(box){
                if(box.getAttribute("data-bound")){return;}box.setAttribute("data-bound","1");
                box.querySelectorAll(".pwb-leads-status").forEach(function(sel){
                    sel.addEventListener("change",function(){
                        sel.setAttribute("data-status",sel.value);
                        var prev=sel.getAttribute("data-prev")||sel.querySelector("[selected]")&&sel.querySelector("[selected]").value;
                        sel.disabled=true;
                        fetch(box.getAttribute("data-rest"),{method:"POST",credentials:"same-origin",
                            headers:{"Content-Type":"application/json","X-WP-Nonce":box.getAttribute("data-nonce")},
                            body:JSON.stringify({guid:sel.getAttribute("data-guid"),status:sel.value})})
                        .then(function(r){if(!r.ok){throw new Error();}sel.setAttribute("data-prev",sel.value);sel.classList.add("is-saved");setTimeout(function(){sel.classList.remove("is-saved");},1200);})
                        .catch(function(){if(prev){sel.value=prev;sel.setAttribute("data-status",prev);}alert("Sorry, that status did not save. Please try again.");})
                        .then(function(){sel.disabled=false;});
                    });
                });
                });
            })();';

        ob_start();
        ?>
        <div class="pwb-portal-card pwb-leads" data-rest="<?php echo esc_attr($restUrl); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
            <h2>Your prospects</h2>
            <?php if ($flash !== null): ?>
                <p class="<?php echo $flash[0] === 'ok' ? 'pwr-ok' : 'pwr-hub-alert'; ?>" role="status" style="padding:10px 14px;"><?php echo esc_html($flash[1]); ?></p>
            <?php endif; ?>

            <p class="pwb-leads-filters">
                <a class="pwb-leads-pill<?php echo $filter === '' ? ' is-active' : ''; ?>" href="<?php echo esc_url(remove_query_arg(['yourpwr_status', 'paged'])); ?>">All <span><?php echo (int) $allCount; ?></span></a>
                <?php foreach (YourPWR_Lead_Repository::statuses() as $key => $label): ?>
                    <a class="pwb-leads-pill<?php echo $filter === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('yourpwr_status', $key, remove_query_arg('paged'))); ?>"><?php echo esc_html($label); ?> <span><?php echo (int) $counts[$key]; ?></span></a>
                <?php endforeach; ?>
            </p>

            <?php if (empty($result['items'])): ?>
                <p><?php echo $filter === '' ? 'No reports have been generated from your link yet.' : 'Nobody has this status right now.'; ?></p>
            <?php else: ?>
                <div class="pwb-leads-scroll">
                <table class="pwb-portal-table pwb-leads-table">
                    <thead>
                        <tr><th>Prospect</th><th>Top priority</th><th>Activity</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($result['items'] as $row): ?>
                        <?php
                        $activity = self::activity_lines($row, $now);
                        ?>
                        <tr>
                            <td class="pwb-leads-who"><div class="pwb-leads-who-in">
                                <?php YourPWR_Output::html(self::avatar_html((string) $row['person_name'])); ?>
                                <div class="pwb-leads-who-text">
                                <strong><?php echo esc_html($row['person_name'] ?: '(not given)'); ?></strong><br>
                                <span class="pwb-leads-sub"><?php echo $row['person_email'] ? esc_html($row['person_email']) : '—'; ?></span>
                                <?php if (!empty($row['person_mobile'])): ?><br><span class="pwb-leads-sub"><?php echo esc_html($row['person_mobile']); ?></span><?php endif; ?>
                                <br><span class="pwb-leads-sub">Report <?php echo esc_html(self::format_datetime($row['created_at'])); ?></span>
                                </div></div>
                            </td>
                            <td data-label="Top priority"><?php echo $row['top_priority'] ? esc_html($row['top_priority']) : '—'; ?></td>
                            <td data-label="Activity">
                                <?php if (empty($activity)): ?>
                                    <span class="pwb-leads-sub">No activity yet</span>
                                <?php else: ?>
                                    <?php foreach ($activity as $line): ?>
                                        <span class="pwb-leads-badge<?php echo $line['hot'] ? ' is-hot' : ''; ?>"><?php echo esc_html($line['text']); ?></span>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Status">
                                <select class="pwb-leads-status" data-status="<?php echo esc_attr($row['status']); ?>" data-guid="<?php echo esc_attr($row['guid']); ?>" aria-label="Status for <?php echo esc_attr($row['person_name'] ?: 'this prospect'); ?>">
                                    <?php foreach (YourPWR_Lead_Repository::statuses() as $key => $label): ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php selected($row['status'], $key); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="pwb-leads-actions" data-label="">
                                <?php YourPWR_Output::html(self::prospect_actions($row, $consultant)); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if ($totalPages > 1): ?>
                    <p class="pwb-portal-pagination">
                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <a class="pwb-portal-btn<?php echo $i === $paged ? ' pwb-portal-btn-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('paged', $i)); ?>"><?php echo (int) $i; ?></a>
                        <?php endfor; ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
            <?php YourPWR_Assets::print_script($leadsJs); ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * The "Guide sign-ups" card: people who asked for a taster's emailed guide
     * from this advisor's link AND ticked the separate box to hear from them.
     * Everyone else who asked for a guide is a number only, with no name or
     * address. The emailed-link token is never shown. The advisor can mark each
     * person New or Contacted, and email them.
     */
    public static function render_guide_signups_card(array $consultant, int $paged, int $perPage): string
    {
        $consultantId = (int) $consultant['id'];

        $filter = sanitize_key(YourPWR_Request::get_text('yourpwr_status'));
        $filter = isset(YourPWR_Taster_Lead_Repository::STATUSES[$filter]) ? $filter : '';

        $counts = YourPWR_Taster_Lead_Repository::counts_for_consultant($consultantId);
        $result = YourPWR_Taster_Lead_Repository::list_for_consultant($consultantId, $paged, $perPage, $filter !== '' ? $filter : null);
        $others = YourPWR_Taster_Lead_Repository::others_count_for_consultant($consultantId);
        $totalPages = (int) ceil($result['total'] / $perPage);
        $restUrl = rest_url('yourpwr/v1/guide-signup-status');
        $nonce = wp_create_nonce('wp_rest');

        $guidesJs = '            (function(){
                document.querySelectorAll(".pwb-guides").forEach(function(box){
                if(box.getAttribute("data-bound")){return;}box.setAttribute("data-bound","1");
                box.querySelectorAll(".pwb-leads-status").forEach(function(sel){
                    var prev=sel.value;
                    sel.addEventListener("change",function(){
                        sel.setAttribute("data-status",sel.value);
                        sel.disabled=true;
                        fetch(box.getAttribute("data-rest"),{method:"POST",credentials:"same-origin",
                            headers:{"Content-Type":"application/json","X-WP-Nonce":box.getAttribute("data-nonce")},
                            body:JSON.stringify({id:parseInt(sel.getAttribute("data-id"),10),status:sel.value})})
                        .then(function(r){if(!r.ok){throw new Error();}prev=sel.value;sel.classList.add("is-saved");setTimeout(function(){sel.classList.remove("is-saved");},1200);})
                        .catch(function(){sel.value=prev;sel.setAttribute("data-status",prev);alert("Sorry, that status did not save. Please try again.");})
                        .then(function(){sel.disabled=false;});
                    });
                });
                });
            })();';

        ob_start();
        ?>
        <div class="pwb-portal-card pwb-guides" data-rest="<?php echo esc_attr($restUrl); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
            <h2>Guide sign-ups</h2>
            <p class="pwb-leads-sub">People who asked for a free guide after a short check on your link and said they are happy to hear from you by email.</p>

            <p class="pwb-leads-filters">
                <a class="pwb-leads-pill<?php echo $filter === '' ? ' is-active' : ''; ?>" href="<?php echo esc_url(remove_query_arg(['yourpwr_status', 'paged'])); ?>">All <span><?php echo (int) $counts['all']; ?></span></a>
                <?php foreach (YourPWR_Taster_Lead_Repository::STATUSES as $key => $label): ?>
                    <a class="pwb-leads-pill<?php echo $filter === $key ? ' is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('yourpwr_status', $key, remove_query_arg('paged'))); ?>"><?php echo esc_html($label); ?> <span><?php echo (int) ($counts[$key] ?? 0); ?></span></a>
                <?php endforeach; ?>
            </p>

            <?php if (empty($result['rows'])): ?>
                <p><?php echo $filter === '' ? 'No guide sign-ups yet. They appear here when someone asks for a guide from your link and agrees to hear from you.' : 'Nobody has this status right now.'; ?></p>
            <?php else: ?>
                <div class="pwb-leads-scroll">
                <table class="pwb-portal-table pwb-leads-table">
                    <thead>
                        <tr><th>Person</th><th>Guide</th><th>Result</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($result['rows'] as $row): ?>
                        <?php
                        $quizId = (string) $row['quiz_id'];
                        $guideTitle = self::guide_title($quizId);
                        $first = trim(explode(' ', trim((string) $row['person_name']))[0] ?? '');
                        $status = isset(YourPWR_Taster_Lead_Repository::STATUSES[(string) $row['advisor_status']]) ? (string) $row['advisor_status'] : 'new';
                        $mailto = 'mailto:' . $row['person_email'] . '?subject=' . rawurlencode($guideTitle);
                        ?>
                        <tr>
                            <td class="pwb-leads-who"><div class="pwb-leads-who-in">
                                <?php YourPWR_Output::html(self::avatar_html($first)); ?>
                                <div class="pwb-leads-who-text">
                                <strong><?php echo esc_html($first !== '' ? $first : '(not given)'); ?></strong><br>
                                <span class="pwb-leads-sub"><?php echo esc_html((string) $row['person_email']); ?></span>
                                <br><span class="pwb-leads-sub">Asked <?php echo esc_html(self::format_datetime((string) $row['created_at'])); ?></span>
                                </div></div>
                            </td>
                            <td data-label="Guide">
                                <?php echo esc_html($guideTitle); ?>
                                <?php if (!empty($row['last_opened_at'])): ?><br><span class="pwb-leads-badge">Opened it</span><?php endif; ?>
                            </td>
                            <td data-label="Result"><?php echo esc_html(self::band_label($quizId, (string) $row['band_key'])); ?></td>
                            <td data-label="Status">
                                <select class="pwb-leads-status" data-status="<?php echo esc_attr($status); ?>" data-id="<?php echo (int) $row['id']; ?>" aria-label="Status for <?php echo esc_attr($first !== '' ? $first : 'this person'); ?>">
                                    <?php foreach (YourPWR_Taster_Lead_Repository::STATUSES as $key => $label): ?>
                                        <option value="<?php echo esc_attr($key); ?>" <?php selected($status, $key); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td class="pwb-leads-actions" data-label="">
                                <a class="pwb-portal-btn is-ghost" href="<?php echo esc_url($mailto, ['mailto']); ?>"><?php YourPWR_Output::html(self::btn_icon('mail')); ?>Email</a>
                                <?php if (class_exists('YourPWR_Contacts_Hub')): ?><?php YourPWR_Output::html(YourPWR_Contacts_Hub::add_button($consultantId, 'guide', (string) $row['id'], (string) $row['person_email'])); ?><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if ($totalPages > 1): ?>
                    <p class="pwb-portal-pagination">
                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <a class="pwb-portal-btn<?php echo $i === $paged ? ' pwb-portal-btn-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('paged', $i)); ?>"><?php echo (int) $i; ?></a>
                        <?php endfor; ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($others > 0): ?>
                <p class="pwb-leads-sub"><?php echo (int) $others; ?> other <?php echo $others === 1 ? 'person' : 'people'; ?> asked for a guide from your link without agreeing to be contacted, so their details are not shown.</p>
            <?php endif; ?>

            <?php YourPWR_Assets::print_script($guidesJs); ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /** The guide's title for a quiz, or a plain fallback if the guide file is gone. */
    public static function guide_title(string $quizId): string
    {
        $guide = YourPWR_Taster_Guide::definition($quizId);

        return $guide !== null ? (string) $guide['title'] : 'Your guide';
    }

    /** The result band's wording (for example "Room to improve") for a stored band key. */
    public static function band_label(string $quizId, string $bandKey): string
    {
        if ($bandKey === '' || !preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $quizId)) {
            return '—';
        }

        static $cache = [];

        if (!array_key_exists($quizId, $cache)) {
            $path = YOURPWR_PLUGIN_DIR . 'knowledgebase/quizzes/' . $quizId . '.json';
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $cache[$quizId] = is_array($decoded) && isset($decoded['taster']['bands']) && is_array($decoded['taster']['bands']) ? $decoded['taster']['bands'] : [];
        }

        foreach ($cache[$quizId] as $band) {
            if (($band['key'] ?? '') === $bandKey && !empty($band['label'])) {
                return (string) $band['label'];
            }
        }

        return '—';
    }

    /**
     * The quick-contact buttons for one prospect row: WhatsApp, call, email,
     * view the report, and the PDF where available. Shared by the full
     * prospect list and the hub's Home "needs your attention" list.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $consultant
     */
    public static function prospect_actions(array $row, array $consultant): string
    {
        $first = trim(explode(' ', trim((string) $row['person_name']))[0] ?? '');
        $waDigits = YourPWR_Wellness_Advisor::normalise_whatsapp((string) ($row['request_phone'] ?: ($row['person_mobile'] ?? '')));
        $waText = 'Hi ' . ($first !== '' ? $first : 'there') . ', it\'s ' . \YourPWR\Reports\Components\AdvisorContact::firstName($consultant) . '. I saw you completed your wellness report and wondered if you\'d like to go through it together?';
        $out = '';

        if ($waDigits !== '') {
            $out .= '<a class="pwb-portal-btn" href="' . esc_url('https://wa.me/' . $waDigits . '?text=' . rawurlencode($waText)) . '" target="_blank" rel="noopener">' . self::btn_icon('chat') . 'WhatsApp</a>';
        }

        if (!empty($row['request_phone']) || !empty($row['person_mobile'])) {
            $out .= '<a class="pwb-portal-btn is-ghost" href="' . esc_url('tel:' . preg_replace('/[^0-9+]/', '', (string) ($row['request_phone'] ?: $row['person_mobile']))) . '">' . self::btn_icon('phone') . 'Call</a>';
        }

        if (!empty($row['person_email'])) {
            $out .= '<a class="pwb-portal-btn is-ghost" href="' . esc_url('mailto:' . $row['person_email']) . '">' . self::btn_icon('mail') . 'Email</a>';
        }

        $out .= '<a class="pwb-portal-btn is-ghost" href="' . esc_url(home_url('/yourpwr/r/' . $row['guid'] . '/')) . '" target="_blank" rel="noopener">' . self::btn_icon('eye') . 'Report</a>';

        if (class_exists('YourPWR_Contacts_Hub') && (int) ($consultant['id'] ?? 0) > 0) {
            $out .= YourPWR_Clients::button($row, (int) $consultant['id']);

            if ((string) ($row['status'] ?? '') !== 'client') {
                $out .= YourPWR_Contacts_Hub::add_button((int) $consultant['id'], 'lead', (string) $row['guid'], (string) ($row['person_email'] ?? ''));
            }
        }

        return $out;
    }

    /** A small inline icon for the prospect buttons. */
    public static function btn_icon(string $name): string
    {
        $paths = [
            'chat'  => '<path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 20.5l1.7-5.4A8.4 8.4 0 1 1 21 11.5z"/>',
            'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
            'mail'  => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>',
            'eye'   => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
            'file'  => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/>',
            'check' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        ];

        return '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
    }

    /** A round initial for a prospect, in one of a few soft colours (stable per name). */
    public static function avatar_html(string $name): string
    {
        $palette = [['#e3f1ea', '#1d6b3f'], ['#e6eefb', '#2c4f8f'], ['#fbeee0', '#8a4f12'], ['#efe6f7', '#5d3a86'], ['#e0f3f4', '#1b6a70'], ['#fbe7ea', '#8c2f46']];
        $name = trim($name);
        $initial = strtoupper(mb_substr($name !== '' ? $name : '?', 0, 1));
        $tone = $palette[abs(crc32(strtolower($name))) % count($palette)];

        return '<span class="pwb-avatar" style="background:' . $tone[0] . ';color:' . $tone[1] . ';" aria-hidden="true">' . esc_html($initial) . '</span>';
    }

    /**
     * What a prospect has done, as short badges. A requested call is "hot"
     * until the advisor moves them off "New".
     *
     * @param array<string, mixed> $row
     * @return list<array{text: string, hot: bool}>
     */
    public static function activity_lines(array $row, int $now): array
    {
        $lines = [];

        $ago = static function (?string $mysql) use ($now): string {
            $ts = $mysql ? strtotime($mysql . ' UTC') : false;

            return $ts !== false ? human_time_diff($ts, $now) . ' ago' : '';
        };

        if (!empty($row['request_at'])) {
            $lines[] = ['text' => 'Asked for a call ' . $ago($row['request_at']), 'hot' => $row['status'] === 'new'];
        }

        if (!empty($row['last_action']) && isset(YourPWR_Lead_Repository::ACTIONS[$row['last_action']])) {
            $lines[] = ['text' => 'Tapped "' . YourPWR_Lead_Repository::ACTIONS[$row['last_action']] . '" ' . $ago($row['last_action_at']), 'hot' => $row['status'] === 'new'];
        }

        if ((int) $row['open_count'] > 0) {
            $lines[] = ['text' => 'Reopened ' . (int) $row['open_count'] . ($row['open_count'] == 1 ? ' time' : ' times') . ', last ' . $ago($row['last_opened_at']), 'hot' => false];
        }

        return $lines;
    }

    /**
     * The raw prospect code stored on the advisor's user record —
     * to_array() doesn't currently surface it (only consumers that already
     * have the user id read it straight off user meta), so this is the
     * one place that does, for every caller that just has the
     * to_array()-shaped $consultant.
     */
    public static function prospect_code(array $consultant): string
    {
        return YourPWR_Wellness_Advisor::code_for_user((int) $consultant['id']);
    }

    public static function prospect_url(string $code): string
    {
        return home_url('/yourpwr/q/' . rawurlencode($code) . '/');
    }


    private static function format_datetime(?string $mysqlDatetime): string
    {
        if (!$mysqlDatetime) {
            return '—';
        }

        $timestamp = strtotime($mysqlDatetime . ' UTC');

        if ($timestamp === false) {
            return '—';
        }

        return date_i18n(get_option('date_format'), $timestamp, false);
    }

    /**
     * A minimal, self-contained page shell — deliberately not routed
     * through the site's own theme (get_header()/get_footer()), the same
     * way the public /yourpwr/r/{guid}/ report and the quiz itself render
     * their own complete HTML document, so the portal looks and works the
     * same regardless of what theme is active.
     */
    private static function render_shell(string $title, string $bodyHtml): void
    {
        $logoutUrl = wp_logout_url(home_url('/yourpwr/portal/'));
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
        <meta charset="<?php bloginfo('charset'); ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title><?php echo esc_html($title); ?></title>
        <?php YourPWR_Assets::print_css_file('portal-shell'); YourPWR_Assets::print_css_file('portal'); ?>
        </head>
        <body>
            <div class="pwb-portal-wrap">
                <div class="pwb-portal-header">
                    <h1><?php echo esc_html($title); ?></h1>
                    <a href="<?php echo esc_url($logoutUrl); ?>">Log out</a>
                </div>
                <?php YourPWR_Output::html($bodyHtml); ?>
                <?php YourPWR_Output::html(YourPWR_Lite_Support::powered_by_html()); ?>
            </div>
        </body>
        </html>
        <?php
    }
}
