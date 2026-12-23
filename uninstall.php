<?php
/**
 * Runs when the plugin is deleted from the Plugins screen (not when it is
 * only deactivated).
 *
 * By default NOTHING is removed. The reports, contacts and consent records are
 * people's health-related answers and the site owner's own business records,
 * and deleting a plugin by mistake must never destroy them. Data is removed
 * only if the site owner ticked "Delete all YourPWR data when the plugin is
 * deleted" under YourPWR > Settings > Privacy & advanced before deleting it.
 *
 * What goes when that box is ticked: the plugin's database tables, its saved
 * settings and cached data, the details it keeps on user accounts, the
 * Advisor Hub page it created, any files it stored, and its scheduled jobs. The
 * Wellness Advisor accounts themselves are kept (they become ordinary
 * Subscribers). Nothing belonging to WordPress, the theme or other plugins is
 * touched.
 *
 * @package YourPWR
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!function_exists('yourpwr_uninstall_site')) {

    /** The setting that switches data removal on. Off unless it is exactly '1'. */
    function yourpwr_uninstall_wanted(): bool
    {
        return get_option('yourpwr_delete_data_on_uninstall', '0') === '1';
    }

    /**
     * True when another edition of YourPWR (the full plugin beside Lite, or the
     * other way round) is still active here. Both editions share one set of
     * tables and settings, so removing them would break the one that stays.
     */
    function yourpwr_uninstall_other_edition_active(): bool
    {
        $mine = defined('WP_UNINSTALL_PLUGIN') ? dirname((string) WP_UNINSTALL_PLUGIN) : '';
        $active = (array) get_option('active_plugins', []);

        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }

        foreach ($active as $plugin) {
            $folder = dirname((string) $plugin);

            if ($folder !== '.' && $folder !== $mine && (strpos($folder, 'your-pwr') === 0 || strpos($folder, 'yourpwr') === 0)) {
                return true;
            }
        }

        return false;
    }

    function yourpwr_uninstall_site(): void
    {
        global $wpdb;

        if (!yourpwr_uninstall_wanted() || yourpwr_uninstall_other_edition_active()) {
            return;
        }

        // Read what is needed before the settings are deleted.
        $hubPageId = (int) get_option('yourpwr_hub_page_id', 0);
        $filesKey  = (string) get_option('yourpwr_files_dir_key', '');

        // 1. Scheduled jobs.
        $hooks = [
            'yourpwr_nudge_dispatch',
            'yourpwr_retention_cleanup',
            'yourpwr_tasks_digest',
            'yourpwr_contacts_tidy',
            'yourpwr_files_notify_send',
            'yourpwr_webhook_deliver',
            'yourpwr_webhook_send_now',
            'yourpwr_weekly_highlight_dispatch',
        ];

        foreach ($hooks as $hook) {
            wp_unschedule_hook($hook); // every run of the job, whatever its arguments
        }

        // 2. The Advisor Hub page, only if this plugin created it.
        if ($hubPageId > 0 && get_post_meta($hubPageId, '_yourpwr_hub_page', true) === '1') {
            wp_delete_post($hubPageId, true);
        }

        // 3. Database tables (every table named <prefix>yourpwr_...).
        $like   = $wpdb->esc_like($wpdb->prefix . 'yourpwr_') . '%';
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        foreach ((array) $tables as $table) {
            $table = (string) $table;

            if (preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
            }
        }

        // 4. Settings and cached data.
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->esc_like('yourpwr_') . '%',
                $wpdb->esc_like('_transient_yourpwr_') . '%',
                $wpdb->esc_like('_transient_timeout_yourpwr_') . '%'
            )
        );

        // 5. Wellness Advisor role: accounts stay, as Subscribers (the role
        //    only ever held "read", the same as a Subscriber).
        $role = 'yourpwr_wellness_advisor';

        if (get_role($role) !== null) {
            foreach (get_users(['role' => $role, 'fields' => 'ID']) as $userId) {
                $user = new WP_User((int) $userId);
                $user->set_role('subscriber');
            }

            remove_role($role);
        }

        // 6. Details kept on user accounts and on pages. The profile fields
        //    that other parts of a site may share (phone, social links and the
        //    like) are left alone on purpose.
        // Through the user functions (not SQL), a page of accounts at a time.
        $page = 1;

        do {
            $userIds = get_users(['fields' => 'ID', 'number' => 200, 'paged' => $page]);

            foreach ($userIds as $userId) {
                foreach (array_keys((array) get_user_meta((int) $userId)) as $metaKey) {
                    if (strpos((string) $metaKey, 'yourpwr_') === 0 || strpos((string) $metaKey, '_yourpwr_') === 0) {
                        delete_user_meta((int) $userId, (string) $metaKey);
                    }
                }
            }

            $page++;
        } while (count($userIds) === 200);

        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->esc_like('_yourpwr_') . '%'
            )
        );

        // 7. Stored files and logs.
        yourpwr_uninstall_remove_folders($filesKey);

        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    /** Removes the folders the plugin created (and only those). */
    function yourpwr_uninstall_remove_folders(string $filesKey): void
    {
        $folders = [];
        $upload  = wp_upload_dir(null, false);

        if (empty($upload['error']) && !empty($upload['basedir'])) {
            $base      = rtrim(str_replace('\\', '/', (string) $upload['basedir']), '/');
            $folders[] = $base . '/pwr-files';
            $folders[] = $base . '/pwb-logs';
        }


        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        global $wp_filesystem;

        if (!WP_Filesystem() || !is_object($wp_filesystem)) {
            return;
        }

        foreach ($folders as $folder) {
            if ($wp_filesystem->exists($folder)) {
                $wp_filesystem->delete($folder, true);
            }
        }
    }
}

if (function_exists('is_multisite') && is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $yourpwr_blog_id) {
        switch_to_blog((int) $yourpwr_blog_id);
        yourpwr_uninstall_site();
        restore_current_blog();
    }
} else {
    yourpwr_uninstall_site();
}
