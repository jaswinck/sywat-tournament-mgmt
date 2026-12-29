<?php
/**
 * Sub-Module: Member Management Loader Shell
 * Path: includes/members/class-sywat-members.php
 * Description: Main controller shell binding the [sywat_members] shortcode, requiring sub-module data engines, helper utilities, action processors, views, and modals in strict dependency order, and conditionally enqueueing and localizing sub-module JavaScript assets on SYWAT plugin pages with Roles Manager capability checks.
 * Compliance: Pure controller shell — zero output at include time, strict SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION asset registration, localized admin-ajax.php endpoint and nonce, conditional front-end loading via sywat_should_load_module_assets(), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 4.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Require Sub-Module Files in Strict Dependency Order (Data -> Helpers -> Actions -> Views -> Modals)
require_once plugin_dir_path( __FILE__ ) . 'members-data.php';
require_once plugin_dir_path( __FILE__ ) . 'members-helpers.php';
require_once plugin_dir_path( __FILE__ ) . 'members-actions.php';
require_once plugin_dir_path( __FILE__ ) . 'import/archers-importer.php';
require_once plugin_dir_path( __FILE__ ) . 'members-views.php';
require_once plugin_dir_path( __FILE__ ) . 'members-modals.php';

// Temporary Sub-Module: TFAA Member Division, Gender & Pro Status Matcher (Remove Post-Cutover)
if ( file_exists( plugin_dir_path( __FILE__ ) . 'reconcile/tfaa-reconcile-engine.php' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'reconcile/tfaa-reconcile-engine.php';
}
if ( file_exists( plugin_dir_path( __FILE__ ) . 'reconcile/modal-tfaa-reconcile.php' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'reconcile/modal-tfaa-reconcile.php';
}

if ( ! function_exists( 'sywat_enqueue_members_assets' ) ) {
    /**
     * Conditionally enqueue and localize JavaScript assets for the Member Management sub-module.
     * Enqueues in the footer only on SYWAT shortcode pages via sywat_should_load_module_assets(),
     * using SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION with zero jQuery dependency.
     *
     * @return void
     */
    function sywat_enqueue_members_assets() {
        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }

        if ( ! defined( 'SYWAT_PLUGIN_URL' ) || ! defined( 'SYWAT_PLUGIN_DIR' ) || ! defined( 'SYWAT_PLUGIN_VERSION' ) ) {
            return;
        }

        $js_rel   = 'assets/js/sywat-members.js';
        $js_path  = SYWAT_PLUGIN_DIR . $js_rel;
        $js_url   = SYWAT_PLUGIN_URL . $js_rel;
        $js_ver   = file_exists( $js_path ) ? filemtime( $js_path ) : SYWAT_PLUGIN_VERSION;

        wp_enqueue_script(
            'sywat-members-js',
            $js_url,
            array(),
            $js_ver,
            true
        );

        wp_localize_script(
            'sywat-members-js',
            'sywatMembersData',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'sywat_desk_action' ),
            )
        );

        // Capability-gated TFAA Member Matching controller (ready for zero-reload modal opens)
        $can_match_members = function_exists( 'sywat_can_import_reset_members' )
            ? sywat_can_import_reset_members()
            : current_user_can( 'administrator' );

        if ( $can_match_members ) {
            $rec_rel  = 'assets/js/sywat-tfaa-reconcile.js';
            $rec_path = SYWAT_PLUGIN_DIR . $rec_rel;
            if ( file_exists( $rec_path ) ) {
                wp_enqueue_script(
                    'sywat-tfaa-reconcile-js',
                    SYWAT_PLUGIN_URL . $rec_rel,
                    array(),
                    filemtime( $rec_path ),
                    true
                );
            }
        }
    }
}
add_action( 'wp_enqueue_scripts', 'sywat_enqueue_members_assets' );

// Shortcode Registration
if ( shortcode_exists( 'sywat_members' ) ) {
    remove_shortcode( 'sywat_members' );
}
add_shortcode( 'sywat_members', 'sywat_render_members_portal' );
