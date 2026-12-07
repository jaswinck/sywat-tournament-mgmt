<?php
/**
 * Module: Tournament Configuration & Master Portal Loader Shell
 * Path: includes/tournaments/class-sywat-tournament-config.php
 * Description: Main loader binding tournament data layer, helpers, season CRUD, action handlers, modals, and master portal views (with the retired Volunteer Hub shortcode and sub-module removed).
 * Compliance: Pure loader shell — zero DB queries, zero HTML output at include time, filemtime() cache-busted external JS asset, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 2.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Shortcode Bindings
if ( shortcode_exists( 'sywat_admin' ) ) {
    remove_shortcode( 'sywat_admin' );
}
if ( shortcode_exists( 'sywat_manage' ) ) {
    remove_shortcode( 'sywat_manage' );
}
if ( shortcode_exists( 'sywat_manage_tournaments' ) ) {
    remove_shortcode( 'sywat_manage_tournaments' );
}

add_shortcode( 'sywat_admin', 'render_sywat_master_portal' );
add_shortcode( 'sywat_manage', 'render_sywat_master_portal' );
add_shortcode( 'sywat_manage_tournaments', 'render_sywat_master_portal' );

// Enqueue Module Scripts & Assets
if ( ! function_exists( 'sywat_enqueue_tournament_scripts' ) ) {
    /**
     * Enqueue tournament portal JavaScript and localize AJAX endpoint and security nonce.
     *
     * @return void
     */
    function sywat_enqueue_tournament_scripts() {
        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }

        $js_rel  = 'assets/js/sywat-tournaments.js';
        $js_path = defined( 'SYWAT_PLUGIN_DIR' ) ? SYWAT_PLUGIN_DIR . $js_rel : '';
        $js_ver  = ( $js_path !== '' && file_exists( $js_path ) ) ? (string) filemtime( $js_path ) : ( defined( 'SYWAT_PLUGIN_VERSION' ) ? SYWAT_PLUGIN_VERSION : '1.0.1' );

        wp_enqueue_script( 'sywat-tournaments-js', SYWAT_PLUGIN_URL . $js_rel, array(), $js_ver, true );

        // Localize Script to pass AJAX URL and Security Nonce to client-side JS
        wp_localize_script( 'sywat-tournaments-js', 'sywat_ajax', array(
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'sywat_desk_action' ),
        ) );
    }
}
add_action( 'wp_enqueue_scripts', 'sywat_enqueue_tournament_scripts' );

// Include Sub-Module Files
require_once plugin_dir_path( __FILE__ ) . 'tournament-data.php';
require_once plugin_dir_path( __FILE__ ) . 'tournament-helpers.php';
require_once plugin_dir_path( __FILE__ ) . 'tournament-seasons.php';
require_once plugin_dir_path( __FILE__ ) . 'tournament-actions.php';
require_once plugin_dir_path( __FILE__ ) . 'tournament-modals.php';
require_once plugin_dir_path( __FILE__ ) . 'tournament-views.php';
