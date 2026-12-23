<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * From prospect to client (Nov 2026).
 *
 * A prospect is someone who took the quiz. A client is someone the advisor now looks after. This
 * class is the step between them and what the advisor sees of the result:
 *
 *  - "Make a client" on a prospect (or choosing Client in the prospect's status list) adds the person to
 *    the advisor's contacts at the Client stage, or moves their existing contact there, and marks the
 *    prospect as a client. The quiz answers are not copied, as with "Add to my contacts".
 *  - Setting a contact that came from a prospect to the Client stage marks the prospect as a client too,
 *    so the two lists never disagree.
 *  - The Clients tab lists the advisor's clients, with a few numbers: how many, how many are new, how many
 *    quiz results became clients, and how many clients have a follow-up that is overdue.
 *
 * The word "client" is whatever the site chose (see YourPWR_Client_Word). Counts only: nothing here
 * sends a name or an answer anywhere.
 */
final class YourPWR_Clients
{
    public const A_MAKE = 'yourpwr_make_client';
    public const A_MAKE_CONTACT = 'yourpwr_make_client_contact';
    public const PER_PAGE = 20;

    public static function register(): void
    {
        add_action('admin_post_' . self::A_MAKE, [self::class, 'handle_make']);
        add_action('admin_post_' . self::A_MAKE_CONTACT, [self::class, 'handle_make_contact']);
    }

    // ------------------------------------------------------------------
    // Becoming a client
    // ------------------------------------------------------------------

    /**
     * A prospect has just been marked as a client: make sure the person is in the advisor's contacts at the
     * Client stage. Never throws, and does nothing for a prospect with no name or email to go on.
     */
    public static function lead_became_client(string $guid, int $advisorId): void
    {
        if (!class_exists('YourPWR_Contacts_Hub')) {
            return;
        }

        $result = YourPWR_Contacts_Hub::add_from_lead($advisorId, $guid);

        if ($result['id'] === null) {
            return;
        }

        $contact = YourPWR_Contact_Repository::find((int) $result['id'], $advisorId);

        if ($contact !== null && (string) $contact['status'] !== 'client') {
            YourPWR_Contact_Repository::set_status((int) $result['id'], $advisorId, 'client');
        }
    }

    /**
     * A contact has just been set to the Client stage. If it came from a prospect, the prospect is a client
     * too. Written straight to the table so it cannot loop back into lead_became_client().
     *
     * @param array<string, mixed> $contact the contact as it was before the change
     */
    public static function contact_became_client(array $contact, int $advisorId): void
    {
        global $wpdb;

        $ref = (string) ($contact['source_ref'] ?? '');

        if ((string) ($contact['source'] ?? '') !== 'prospect' || $ref === '') {
            return;
        }

        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = 'client', updated_at = %s WHERE consultant_id = %d AND SUBSTR(report_guid, 1, 12) = %s AND status <> 'client'",
            YourPWR_Lead_Repository::table_name(),
            current_time('mysql', true),
            $advisorId,
            substr($ref, 0, 12)
        ));
    }

    public static function handle_make(): void
    {
        check_admin_referer(self::A_MAKE);
        $me = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $guid = sanitize_key((string) ($post['guid'] ?? ''));
        $word = YourPWR_Client_Word::lower();

        if (YourPWR_Lead_Repository::set_status($guid, $me, 'client')) {
            YourPWR_Contacts_Hub::flash($me, 'ok', 'Done. They are now one of your ' . YourPWR_Client_Word::pluralLower() . '.');
        } else {
            YourPWR_Contacts_Hub::flash($me, 'bad', 'That person could not be made a ' . $word . '.');
        }

        wp_safe_redirect(YourPWR_Advisor_Hub::url('prospects'));
        exit;
    }

    /** "Make a client" on a person's own page in Contacts (the same thing the stage list does, in one tap). */
    public static function handle_make_contact(): void
    {
        check_admin_referer(self::A_MAKE_CONTACT);
        $me = YourPWR_Contacts_Hub::advisor_or_die();
        $post = YourPWR_Request::post();
        $cid = absint($post['contact_id'] ?? 0);
        $word = YourPWR_Client_Word::lower();

        if (YourPWR_Contact_Repository::find($cid, $me) !== null && YourPWR_Contact_Repository::set_status($cid, $me, 'client')) {
            YourPWR_Contacts_Hub::flash($me, 'ok', 'Done. They are now one of your ' . YourPWR_Client_Word::pluralLower() . '.');
        } else {
            YourPWR_Contacts_Hub::flash($me, 'bad', 'That person could not be made a ' . $word . '.');
        }

        wp_safe_redirect(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'contact', 'cid' => (string) $cid]));
        exit;
    }

    /** On a person's page: the "Make a client" button, or "Client since ..." once they are one. */
    public static function contact_button(array $row): string
    {
        if ((string) ($row['status'] ?? '') === 'client') {
            $since = self::date((string) (($row['client_since'] ?? '') !== '' ? $row['client_since'] : ($row['updated_at'] ?? '')));

            return '<span class="pwb-leads-badge is-client">' . esc_html(YourPWR_Client_Word::get() . ($since !== '' ? ' since ' . $since : '')) . '</span>';
        }

        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>" style="display:inline">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::A_MAKE_CONTACT); ?>">
            <input type="hidden" name="contact_id" value="<?php echo (int) ($row['id'] ?? 0); ?>">
            <?php wp_nonce_field(self::A_MAKE_CONTACT); ?>
            <button type="submit" class="pwb-portal-btn"><?php echo esc_html('Make a ' . YourPWR_Client_Word::lower()); ?></button>
        </form>
        <?php

        return (string) ob_get_clean();
    }

    /** The button on a prospect row: "Make a client", or a link to the client once they are one. */
    public static function button(array $row, int $advisorId): string
    {
        $word = YourPWR_Client_Word::lower();

        if ((string) ($row['status'] ?? '') === 'client') {
            $found = trim((string) ($row['person_email'] ?? '')) !== '' ? YourPWR_Contact_Repository::find_by_email($advisorId, (string) $row['person_email']) : null;
            $label = YourPWR_Client_Word::get();

            return $found !== null
                ? '<a class="pwb-portal-btn is-ghost" href="' . esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'contact', 'cid' => (string) $found['id']])) . '">' . esc_html($label) . ': open</a>'
                : '<span class="pwb-leads-sub">' . esc_html($label) . '</span>';
        }

        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url(YourPWR_Advisor_Hub::post_url()); ?>" style="display:inline">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::A_MAKE); ?>">
            <input type="hidden" name="guid" value="<?php echo esc_attr((string) $row['guid']); ?>">
            <?php wp_nonce_field(self::A_MAKE); ?>
            <button type="submit" class="pwb-portal-btn"><?php echo esc_html('Make a ' . $word); ?></button>
        </form>
        <?php

        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------------
    // The numbers
    // ------------------------------------------------------------------

    /** How many people are at the Client stage now. Null means every advisor. */
    public static function count(?int $advisorId = null): int
    {
        global $wpdb;

        $more = $wpdb->prepare(' AND 1 = %d', 1);

        if ($advisorId !== null) {
            $more .= $wpdb->prepare(' AND advisor_id = %d', $advisorId);
        }

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'client'", YourPWR_Contact_Repository::table_name()) . $more);
    }

    /**
     * How many people became clients on or after $sinceUtc (null = ever). A client from before the date was
     * recorded counts from the day they were last updated.
     */
    public static function became(?int $advisorId, ?string $sinceUtc): int
    {
        global $wpdb;

        $more = $wpdb->prepare(' AND 1 = %d', 1);

        if ($advisorId !== null) {
            $more .= $wpdb->prepare(' AND advisor_id = %d', $advisorId);
        }

        if ($sinceUtc !== null) {
            $more .= $wpdb->prepare(' AND COALESCE(client_since, updated_at) >= %s', $sinceUtc);
        }

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'client'", YourPWR_Contact_Repository::table_name()) . $more);
    }

    /**
     * Of the quiz results received on or after $sinceUtc, how many are now clients.
     *
     * @return array{results: int, clients: int, rate: ?int} rate is a whole percentage, or null with no results
     */
    public static function conversion(?int $advisorId, ?string $sinceUtc): array
    {
        global $wpdb;

        $more = $wpdb->prepare(' AND 1 = %d', 1);

        if ($advisorId !== null) {
            $more .= $wpdb->prepare(' AND consultant_id = %d', $advisorId);
        }

        if ($sinceUtc !== null) {
            $more .= $wpdb->prepare(' AND report_created_at >= %s', $sinceUtc);
        }

        $row = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS n, SUM(CASE WHEN status = 'client' THEN 1 ELSE 0 END) AS c FROM %i WHERE consultant_id IS NOT NULL", YourPWR_Lead_Repository::table_name()) . $more, ARRAY_A);
        $results = is_array($row) ? (int) $row['n'] : 0;
        $clients = is_array($row) ? (int) $row['c'] : 0;

        return ['results' => $results, 'clients' => $clients, 'rate' => $results > 0 ? (int) round($clients / $results * 100) : null];
    }

    /**
     * The advisor's headline numbers.
     *
     * @return array{clients: int, new: int, days: int, results: int, converted: int, rate: ?int, overdue: ?int}
     */
    public static function summary(int $advisorId, int $days = 30): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $conv = self::conversion($advisorId, null);
        $overdue = null;


        return [
            'clients'   => self::count($advisorId),
            'new'       => self::became($advisorId, $since),
            'days'      => $days,
            'results'   => $conv['results'],
            'converted' => $conv['clients'],
            'rate'      => $conv['rate'],
            'overdue'   => $overdue,
        ];
    }

    // ------------------------------------------------------------------
    // What the advisor sees
    // ------------------------------------------------------------------

        /** The four numbers, as tiles. @param array<string, mixed> $s from summary() */
    private static function tiles(array $s): string
    {
        $plural = YourPWR_Client_Word::plural();
        $out = '<div class="pwr-cl-stats">'
            . '<div class="pwr-cl-stat"><b>' . (int) $s['clients'] . '</b><span>' . esc_html($plural) . ' now</span></div>'
            . '<div class="pwr-cl-stat"><b>' . (int) $s['new'] . '</b><span>New in the last ' . (int) $s['days'] . ' days</span></div>'
            . '<div class="pwr-cl-stat"><b>' . ($s['rate'] === null ? '&ndash;' : (int) $s['rate'] . '%') . '</b><span>' . ($s['rate'] === null ? 'Quiz results that became ' . esc_html(YourPWR_Client_Word::pluralLower()) : (int) $s['converted'] . ' of ' . (int) $s['results'] . ' quiz results became ' . esc_html(YourPWR_Client_Word::pluralLower())) . '</span></div>';

        if ($s['overdue'] !== null) {
            $out .= '<div class="pwr-cl-stat' . ($s['overdue'] > 0 ? ' is-warn' : '') . '"><b>' . (int) $s['overdue'] . '</b><span>With a follow-up overdue</span></div>';
        }

        return $out . '</div>';
    }

    /** The small card on the advisor's Home. */
    public static function home_card(int $advisorId): string
    {
        $s = self::summary($advisorId);

        return '<div class="pwr-hub-card"><div class="pwr-hub-card-head"><h3>Your ' . esc_html(YourPWR_Client_Word::pluralLower()) . '</h3>'
            . '<a href="' . esc_url(YourPWR_Advisor_Hub::url('clients')) . '">See all ' . esc_html(YourPWR_Client_Word::pluralLower()) . '</a></div>'
            . self::tiles($s)
            . ($s['clients'] === 0 ? '<p class="pwr-hub-sub">When a prospect becomes a ' . esc_html(YourPWR_Client_Word::lower()) . ', press Make a ' . esc_html(YourPWR_Client_Word::lower()) . ' on their row in Prospects and they will appear here.</p>' : '')
            . '</div>';
    }

    /** The Clients tab. @param array<string, mixed> $consultant */
    public static function view(array $consultant): string
    {
        $id = (int) $consultant['id'];
        $paged = max(1, YourPWR_Request::get_int('paged'));
        $plural = YourPWR_Client_Word::plural();
        $flash = YourPWR_Contacts_Hub::take_flash($id);
        $out = $flash !== null ? '<p class="' . ($flash[0] === 'ok' ? 'pwr-ok' : 'pwr-hub-alert') . '" role="status" style="padding:10px 14px;">' . esc_html($flash[1]) . '</p>' : '';
        $result = YourPWR_Contact_Repository::search($id, ['status' => 'client', 'sort' => 'updated'], $paged, self::PER_PAGE);
        $out .= '<div class="pwr-hub-card"><div class="pwr-hub-card-head"><h3>' . esc_html($plural) . '</h3><span class="pwb-leads-pill">' . (int) $result['total'] . '</span></div>'
            . '<p class="pwr-hub-sub">The people you look after. Someone becomes a ' . esc_html(YourPWR_Client_Word::lower()) . ' when you press Make a ' . esc_html(YourPWR_Client_Word::lower()) . ' on a prospect, or move a contact to the ' . esc_html(YourPWR_Client_Word::get()) . ' stage.</p>'
            . self::tiles(self::summary($id));

        if ($result['rows'] === []) {
            return $out . '<p class="pwr-hub-sub">No ' . esc_html(YourPWR_Client_Word::pluralLower()) . ' yet. Open <a href="' . esc_url(YourPWR_Advisor_Hub::url('prospects')) . '">Prospects</a> and press Make a ' . esc_html(YourPWR_Client_Word::lower()) . ' on someone you are now looking after.</p></div>';
        }

        $out .= '<div class="pwb-leads-scroll"><table class="pwr-cl-list"><thead><tr><th>Name</th><th>Since</th><th>Last updated</th><th>Came from</th></tr></thead><tbody>';
        $sources = YourPWR_Contact_Repository::SOURCES;

        foreach ($result['rows'] as $r) {
            $since = (string) ($r['client_since'] ?? '') !== '' ? (string) $r['client_since'] : (string) $r['updated_at'];
            $out .= '<tr><td><a href="' . esc_url(YourPWR_Advisor_Hub::url('contacts', ['yourpwr_view' => 'contact', 'cid' => (string) $r['id']])) . '"><strong>' . esc_html((string) ($r['person_name'] !== '' ? $r['person_name'] : 'No name')) . '</strong></a>'
                . self::tag_badges($r) . '</td>'
                . '<td>' . esc_html(self::date($since)) . '</td><td>' . esc_html(self::date((string) $r['updated_at'])) . '</td>'
                . '<td>' . esc_html((string) ($sources[(string) $r['source']] ?? $r['source'])) . '</td></tr>';
        }

        $out .= '</tbody></table></div>';
        $pages = (int) ceil($result['total'] / self::PER_PAGE);

        if ($pages > 1) {
            $out .= '<p class="pwb-portal-pagination">';

            for ($i = 1; $i <= $pages; $i++) {
                $out .= '<a class="pwb-portal-btn' . ($i === $paged ? ' pwb-portal-btn-active' : '') . '" href="' . esc_url(YourPWR_Advisor_Hub::url('clients', $i > 1 ? ['paged' => (string) $i] : [])) . '">' . $i . '</a> ';
            }

            $out .= '</p>';
        }

        return $out . '</div>';
    }

    /** The person's tags as small badges under the name (the same look as the Contacts list), up to four. @param array<string, mixed> $row */
    private static function tag_badges(array $row): string
    {
        $tags = array_slice(YourPWR_Contact_Repository::tags_of($row), 0, 4);

        if ($tags === []) {
            return '';
        }

        $out = '<br>';

        foreach ($tags as $tag) {
            $out .= '<span class="pwb-leads-badge pwr-ct-tag">' . esc_html($tag) . '</span> ';
        }

        return $out;
    }

    private static function date(string $utc): string
    {
        $t = $utc !== '' ? strtotime($utc . ' UTC') : false;

        return $t !== false ? wp_date('j M Y', $t) : '';
    }
}
