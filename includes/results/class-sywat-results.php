<?php
/**
 * Sub-Module: Results & Standings Loader Shell
 * Path: includes/results/class-sywat-results.php
 * Description: Main loader binding public shortcode [sywat_results] with Tournament Results as the primary/default tab and Season Standings as the secondary tab, carrying selected season state across tabs, conditionally enqueueing assets/js/sywat-results.js via SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION, localizing window.SYWAT.resultsConfig for zero-reload AJAX Quick Edit saves, and loading separated helper, data, action, and view sub-modules.
 * Compliance: Pure controller shell — zero HTML emitted at include time, strict SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION asset registration, conditional front-end loading via sywat_should_load_module_assets(), zero bare window.* globals, zero jQuery dependency, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 3.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Include Sub-Module Files (Helpers -> Data -> Actions -> Views)
require_once __DIR__ . '/results-helpers.php';
require_once __DIR__ . '/results-data.php';
require_once __DIR__ . '/results-actions.php';
require_once __DIR__ . '/results-standings.php';
require_once __DIR__ . '/results-tournaments.php';

/**
 * Enqueue the Results & Standings client controller strictly via SYWAT_PLUGIN_URL
 * with filemtime()/SYWAT_PLUGIN_VERSION cache-busting, and inject namespaced
 * window.SYWAT.resultsConfig for authorized Quick Edit staff.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_enqueue_results_assets' ) ) {
    function sywat_enqueue_results_assets() {
        if ( wp_script_is( 'sywat-results', 'enqueued' ) ) {
            return;
        }

        if ( ! defined( 'SYWAT_PLUGIN_URL' ) || ! defined( 'SYWAT_PLUGIN_DIR' ) || ! defined( 'SYWAT_PLUGIN_VERSION' ) ) {
            return;
        }

        $js_rel  = 'assets/js/sywat-results.js';
        $js_path = SYWAT_PLUGIN_DIR . $js_rel;
        $js_url  = SYWAT_PLUGIN_URL . $js_rel;
        $js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : SYWAT_PLUGIN_VERSION;

        $deps = array();
        if ( function_exists( 'sywat_enqueue_shooting_styles_scripts' ) ) {
            sywat_enqueue_shooting_styles_scripts();
            if ( wp_script_is( 'sywat-shooting-styles-js', 'registered' ) || wp_script_is( 'sywat-shooting-styles-js', 'enqueued' ) ) {
                $deps[] = 'sywat-shooting-styles-js';
            }
        }

        wp_enqueue_script(
            'sywat-results',
            $js_url,
            $deps,
            $js_ver,
            true
        );

        $can_quick_edit = is_user_logged_in()
            && function_exists( 'sywat_can_quick_edit_results' )
            && sywat_can_quick_edit_results();

        if ( $can_quick_edit ) {
            $cfg = array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'sywat_results_edit_action' ),
            );
            wp_add_inline_script(
                'sywat-results',
                'window.SYWAT = window.SYWAT || {}; window.SYWAT.resultsConfig = ' . wp_json_encode( $cfg ) . ';',
                'before'
            );
        }
    }
}

/**
 * Conditionally enqueue Results & Standings assets on SYWAT front-end shortcode pages.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_maybe_enqueue_results_assets' ) ) {
    function sywat_maybe_enqueue_results_assets() {
        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }
        sywat_enqueue_results_assets();
    }
}
add_action( 'wp_enqueue_scripts', 'sywat_maybe_enqueue_results_assets' );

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
    sywat_enqueue_results_assets();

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
