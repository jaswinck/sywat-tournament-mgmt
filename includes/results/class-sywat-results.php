<?php
/**
 * Sub-Module: Results & Standings Loader Shell
 * Path: includes/results/class-sywat-results.php
 * Description: Main loader binding public shortcode [sywat_results] with Tournament Results as the primary/default tab and Season Standings as the secondary tab, carrying selected season state across tabs, conditionally enqueueing assets/js/sywat-results.js, and loading separated helper, data, action, and view sub-modules.
 * Compliance: Output-buffered shortcode handler, conditional footer JS enqueue (sywat-results, zero jQuery), zero HTML emitted at include time, zero inline styles, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 3.10.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Include Sub-Module Files (Helpers -> Data -> Actions -> Views)
require_once plugin_dir_path( __FILE__ ) . 'results-helpers.php';
require_once plugin_dir_path( __FILE__ ) . 'results-data.php';
require_once plugin_dir_path( __FILE__ ) . 'results-actions.php';
require_once plugin_dir_path( __FILE__ ) . 'results-standings.php';
require_once plugin_dir_path( __FILE__ ) . 'results-tournaments.php';

// Shortcode Registration
if ( shortcode_exists( 'sywat_results' ) ) {
    remove_shortcode( 'sywat_results' );
}

add_shortcode( 'sywat_results', 'render_sywat_public_results_portal' );

/**
 * Renders the public [sywat_results] portal with Tournament Results and Season Standings tabs,
 * preserving the active/selected season parameter across tab transitions.
 *
 * @return string Buffered HTML output.
 */
function render_sywat_public_results_portal() {
    wp_enqueue_script(
        'sywat-results',
        SYWAT_PLUGIN_URL . 'assets/js/sywat-results.js',
        array(),
        defined( 'SYWAT_PLUGIN_VERSION' ) ? SYWAT_PLUGIN_VERSION : '3.10.0',
        true
    );

    ob_start();

    $raw_view        = isset( $_REQUEST['view'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['view'] ) ) : 'tournaments';
    $view            = ( $raw_view === 'standings' ) ? 'standings' : 'tournaments';
    $selected_season = isset( $_REQUEST['season'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['season'] ) ) : '';
    $selected_tourn  = isset( $_REQUEST['tournament'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['tournament'] ) ) : '';

    $tournaments_tab_args = array( 'view' => 'tournaments' );
    $standings_tab_args   = array( 'view' => 'standings' );
    if ( $selected_season !== '' ) {
        $tournaments_tab_args['season'] = $selected_season;
        $standings_tab_args['season']   = $selected_season;
    }

    $base_clean_url      = remove_query_arg( array( 'tournament', 'season' ) );
    $tournaments_tab_url = add_query_arg( $tournaments_tab_args, $base_clean_url );
    $standings_tab_url   = add_query_arg( $standings_tab_args, $base_clean_url );
    ?>
    <div class="sywat-wrap">
        <!-- Sub-Module Navigation Tabs (Card-Docked) -->
        <div class="sywat-nav-tabs no-print">
            <a href="<?php echo esc_url( $tournaments_tab_url ); ?>" class="sywat-tab-item sywat-tab-icon-results <?php echo ( $view === 'tournaments' ) ? 'active' : ''; ?>">Tournament Results</a>
            <a href="<?php echo esc_url( $standings_tab_url ); ?>" class="sywat-tab-item sywat-tab-icon-standings <?php echo ( $view === 'standings' ) ? 'active' : ''; ?>">Season Standings</a>
        </div>

        <?php
        if ( $view === 'standings' ) {
            if ( function_exists( 'sywat_render_public_season_standings' ) ) {
                sywat_render_public_season_standings( $selected_season );
            }
        } elseif ( ! empty( $selected_tourn ) ) {
            if ( function_exists( 'sywat_render_public_tournament_results' ) ) {
                sywat_render_public_tournament_results( $selected_tourn, $selected_season );
            }
        } else {
            if ( function_exists( 'sywat_render_public_tournament_directory' ) ) {
                sywat_render_public_tournament_directory( $selected_season );
            }
        }
        ?>
    </div>
    <?php

    return ob_get_clean();
}
