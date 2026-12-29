<?php
/**
 * Sub-Module: Roles & Permissions Manager Loader Shell
 * Path: includes/roles/class-sywat-roles.php
 * Description: Main controller shell binding the [sywat_manage_roles] shortcode, requiring the roles data, action, and view sub-modules in strict dependency order, and conditionally enqueueing assets/js/sywat-roles.js with filemtime()/SYWAT_PLUGIN_VERSION cache-busting.
 * Compliance: Pure controller shell — zero output at include time, strict SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION asset registration, conditional front-end loading via sywat_should_load_module_assets(), jQuery-free script enqueue, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Require Sub-Module Files in Strict Dependency Order (Data -> Actions -> Views)
require_once plugin_dir_path( __FILE__ ) . 'roles-data.php';
require_once plugin_dir_path( __FILE__ ) . 'roles-actions.php';
require_once plugin_dir_path( __FILE__ ) . 'roles-views.php';

if ( ! function_exists( 'sywat_enqueue_roles_assets' ) ) {
    /**
     * Conditionally enqueue JavaScript assets for the Roles & Permissions Manager sub-module.
     * Enqueues in the footer only on SYWAT shortcode pages via sywat_should_load_module_assets(),
     * strictly using SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION with zero jQuery dependency.
     *
     * @return void
     */
    function sywat_enqueue_roles_assets() {
        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }

        if ( ! defined( 'SYWAT_PLUGIN_URL' ) || ! defined( 'SYWAT_PLUGIN_DIR' ) || ! defined( 'SYWAT_PLUGIN_VERSION' ) ) {
            return;
        }

        $js_rel  = 'assets/js/sywat-roles.js';
        $js_path = SYWAT_PLUGIN_DIR . $js_rel;
        $js_url  = SYWAT_PLUGIN_URL . $js_rel;
        $js_ver  = file_exists( $js_path ) ? filemtime( $js_path ) : SYWAT_PLUGIN_VERSION;

        wp_enqueue_script(
            'sywat-roles-js',
            $js_url,
            array(),
            $js_ver,
            true
        );
    }
}
add_action( 'wp_enqueue_scripts', 'sywat_enqueue_roles_assets' );

// Shortcode Registration
if ( shortcode_exists( 'sywat_manage_roles' ) ) {
    remove_shortcode( 'sywat_manage_roles' );
}
add_shortcode( 'sywat_manage_roles', 'sywat_render_roles_portal' );
