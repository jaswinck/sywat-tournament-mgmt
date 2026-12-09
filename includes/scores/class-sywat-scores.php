<?php
/**
 * Module: SYWAT Score Management & Entry App
 * Path: includes/scores/class-sywat-scores.php
 * Description: Modular controller shell binding the Scores data engine, presentation/payload helpers, CSV export processor, batch/AJAX action handlers, pure view renderer for the [sywat_scores] front-end scoring application, and conditional footer-loaded client script enqueueing (sywat-scores-js) with localized window.SYWAT.scoresConfig.
 * Compliance: Pure controller shell — zero HTML output at include time, zero $wpdb/option/meta queries, conditional SYWAT_PLUGIN_URL & filemtime() / SYWAT_PLUGIN_VERSION asset enqueueing with zero jQuery dependency, omitted closing PHP tag.
 * Shortcode: [sywat_scores]
 * Author: SYWAT Archery
 * Version: 6.7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load Scores Sub-Modules
require_once __DIR__ . '/scores-data.php';
require_once __DIR__ . '/scores-helpers.php';
require_once __DIR__ . '/scores-export.php';
require_once __DIR__ . '/scores-actions.php';
require_once __DIR__ . '/scores-views.php';

/**
 * Conditionally enqueue and localize the Scores client controller (assets/js/sywat-scores.js)
 * on front-end SYWAT portal pages with filemtime() / SYWAT_PLUGIN_VERSION cache busting.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_scores_enqueue_scripts' ) ) {
    function sywat_scores_enqueue_scripts() {
        if ( is_admin() ) {
            return;
        }

        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }

        if ( wp_script_is( 'sywat-scores-js', 'enqueued' ) ) {
            return;
        }

        if ( ! defined( 'SYWAT_PLUGIN_URL' ) || ! defined( 'SYWAT_PLUGIN_DIR' ) ) {
            return;
        }

        $rel_path = 'assets/js/sywat-scores.js';
        $js_url   = SYWAT_PLUGIN_URL . $rel_path;
        $js_file  = SYWAT_PLUGIN_DIR . $rel_path;
        $version  = file_exists( $js_file )
            ? (string) filemtime( $js_file )
            : ( defined( 'SYWAT_PLUGIN_VERSION' ) ? SYWAT_PLUGIN_VERSION : false );

        wp_enqueue_script( 'sywat-scores-js', $js_url, array(), $version, true );

        $scores_config = array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
        );

        $inline_js = 'window.SYWAT = window.SYWAT || {}; ' .
                     'window.SYWAT.scoresConfig = ' . wp_json_encode( $scores_config ) . ';';

        wp_add_inline_script( 'sywat-scores-js', $inline_js, 'before' );
    }
}
add_action( 'wp_enqueue_scripts', 'sywat_scores_enqueue_scripts' );

// Shortcode Binding
if ( shortcode_exists( 'sywat_scores' ) ) {
    remove_shortcode( 'sywat_scores' );
}
add_shortcode( 'sywat_scores', 'render_sywat_scores_app' );
