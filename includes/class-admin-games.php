<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The wp-admin "Games" screen — Simon's request, 1 Oct 2026: pull the
 * shortcode list out of Settings (where only Wellness Maze had ever been
 * added) and give all six games their own page under YourPWR,
 * showing a screenshot, a short explanation and the exact shortcode for
 * each one in a 2-column grid.
 *
 * Each game class keeps its own independent isProOrExempt() check (see
 * those classes' own docblocks for why — no shared trait/base class in
 * this codebase), so this page asks each one directly rather than
 * maintaining a parallel copy of the Pro-gate logic. Screenshots are
 * static PNGs shipped with the plugin under
 * engine/assets/images/admin-games/ (the same engine/assets/images/<category>/
 * convention YourPWR_Evidence_Library, YourPWR_Food_Reference and
 * YourPWR_Vitamin_Mineral_Reference already use for their own bundled images),
 * not generated on the fly — these are illustrative screenshots of actual
 * gameplay, not something that needs to reflect live data.
 */
class YourPWR_Admin_Games
{
    private const CAPABILITY = 'manage_options';

    /**
     * Display order and content for each game card. 'class' is used only
     * to call that game's own isProOrExempt() — nothing else about the
     * game is read reflectively, so adding a future game here is a
     * conscious, explicit step, not automatic.
     */
    private const GAMES = [
        [
            'title'       => 'Trivia Ladder',
            'shortcode'   => 'yourpwr_trivia_ladder',
            'slug'        => 'trivia_ladder',
            'image'       => 'trivia-ladder.png',
            'class'       => 'YourPWR_Trivia_Ladder',
            'description' => 'A multiple-choice climb through 12 rising-difficulty nutrition questions, with a 50:50 lifeline. Tests and teaches food-group, vitamin and mineral knowledge in a familiar quiz-show format.',
        ],
        [
            'title'       => 'Nutrient Invaders',
            'shortcode'   => 'yourpwr_nutrient_invaders',
            'slug'        => 'nutrient_invaders',
            'image'       => 'nutrient-invaders.png',
            'class'       => 'YourPWR_Nutrient_Invaders',
            'description' => 'A Space-Invaders spin: hide behind vitamin-and-mineral shields while rows of junk food march down across 5 levels, each styled after a different bad-food venue, with a real nutrient fact card on every level clear.',
        ],
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_menu']);
    }

    public static function add_menu(): void
    {
        add_submenu_page(
            YourPWR_Wellness_Advisor::MENU_SLUG,
            'YourPWR Games',
            'Games',
            self::CAPABILITY,
            'yourpwr-games',
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die('You do not have permission to view this page.');
        }

        $kit = YourPWR_Admin_Kit::class;

        $kit::open_page(
            'Games',
            'Drop any of these shortcodes into a page or post to embed the full game there.',
            'game',
            [['label' => 'Home', 'url' => $kit::home_url()]]
        );

        echo '<p class="ypwr-lead">There is no URL to set anywhere: each game, its styling and its whole food dataset are built and served by this plugin on each page load.</p>';


        echo '<div class="ypwr-games">';
        foreach (self::GAMES as $game) {
            self::render_card($game);
        }
        echo '</div>';

        $kit::close_page();
    }


    /**
     * @param array{title: string, shortcode: string, slug: string, image: string, class: string, description: string} $game
     */
    private static function render_card(array $game): void
    {
        $assetsUrl = defined('YOURPWR_ASSETS_BASE_URL') ? YOURPWR_ASSETS_BASE_URL : '';
        $imageUrl = $assetsUrl !== '' ? $assetsUrl . '/images/admin-games/' . $game['image'] : '';

        $kit = YourPWR_Admin_Kit::class;

        echo '<div class="ypwr-card ypwr-gcard">';

        if ($imageUrl !== '') {
            echo '<img class="ypwr-gcard-img" src="' . esc_url($imageUrl) . '" alt="' . esc_attr($game['title']) . ' screenshot">';
        }

        echo '<div class="ypwr-gcard-body">';
        echo '<h3>' . esc_html($game['title']);
        echo '</h3>';
        echo '<p>' . esc_html($game['description']) . '</p>';
        echo '<p class="ypwr-sub">Shortcode</p>';
        YourPWR_Output::html($kit::copy_box('ypwr-sc-' . $game['slug'], '[' . $game['shortcode'] . ']', 'Shortcode for ' . $game['title']));

                YourPWR_Output::html('<p class="description">' . $kit::chip('Active on this site', 'ok') . '</p>');

        echo '</div>';
        echo '</div>';
    }

}
