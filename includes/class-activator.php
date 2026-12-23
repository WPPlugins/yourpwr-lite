<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class YourPWR_Activator
{
    /**
     * The WP role that IS a Wellness Advisor — a plain, minimal role with
     * no wp-admin capabilities beyond WordPress's own baseline ("read", so
     * the account isn't locked out of the admin area entirely — see
     * YourPWR_Wellness_Advisor's own docblock for the extra profile fields
     * that hang off that baseline access), kept distinct from the built-in
     * "Subscriber" role purely so a Wellness Advisor's account is
     * instantly recognisable as one in the Users admin list. Everything a
     * Wellness Advisor actually uses day to day lives behind the
     * password-protected front-end portal (see YourPWR_Portal_Controller),
     * never wp-admin.
     */
    public const WELLNESS_ADVISOR_ROLE = 'yourpwr_wellness_advisor';

    public static function activate(): void
    {
        YourPWR_Report_Repository::install();
        YourPWR_Progress_Repository::install();
        YourPWR_Event_Repository::install();
        YourPWR_Taster_Lead_Repository::install();
        YourPWR_Lead_Repository::install();
        YourPWR_Draft_Repository::install();
        YourPWR_Consent_Repository::install();
        YourPWR_Contact_Repository::install();
        self::register_wellness_advisor_role();

        // The Advisor Hub page: found if the site already has one, made if not.
        YourPWR_Advisor_Hub::set_up_page();

        // Rewrite rules are registered on 'init' on every request (see the
        // main plugin file), but they only take effect once WordPress's
        // rewrite cache is flushed — which activation is the correct,
        // one-off place to do, rather than flushing on every request.
        YourPWR_Rewrite::register();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        flush_rewrite_rules();
        YourPWR_Retention::deregister_cron();
    }

    /**
     * Safe to call on every activation — add_role() silently no-ops if the
     * role already exists, so this never resets a site where the role's
     * capabilities were hand-tweaked afterwards.
     */
    private static function register_wellness_advisor_role(): void
    {
        if (get_role(self::WELLNESS_ADVISOR_ROLE) !== null) {
            return;
        }

        add_role(self::WELLNESS_ADVISOR_ROLE, (YourPWR_Advisor_Title::get()), [
            'read' => true,
        ]);
    }

    /**
     * Keeps the role's display name in step with the Advisor title the site
     * chose (Settings), so the Users screen and the role picker say
     * "Nutritionist" rather than "Wellness Advisor". Only the label changes:
     * the role's slug and capabilities are left alone.
     */
    public static function sync_role_name(): void
    {
        $roles = wp_roles();
        $slug = self::WELLNESS_ADVISOR_ROLE;
        $title = YourPWR_Advisor_Title::get();

        if (!isset($roles->roles[$slug]) || ($roles->roles[$slug]['name'] ?? '') === $title) {
            return;
        }

        $roles->roles[$slug]['name'] = $title;
        $roles->role_names[$slug] = $title;
        update_option($roles->role_key, $roles->roles);
    }
}
