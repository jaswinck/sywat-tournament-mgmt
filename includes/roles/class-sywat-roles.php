<?php
/**
 * Sub-Module: Roles & Permissions Manager Loader Shell
 * Path: includes/roles/class-sywat-roles.php
 * Description: Main loader binding the [sywat_manage_roles] shortcode, requiring the roles data, action, and view sub-modules, and conditionally enqueuing assets/js/sywat-roles.js with filemtime() cache-busting.
 * Compliance: Pure loader shell — zero output at include time, conditional asset loading via sywat_should_load_module_assets(), jQuery-free script enqueue, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Require Sub-Module Files
require_once plugin_dir_path( __FILE__ ) . 'roles-data.php';
require_once plugin_dir_path( __FILE__ ) . 'roles-actions.php';
require_once plugin_dir_path( __FILE__ ) . 'roles-views.php';

/**
 * Enqueue JavaScript assets for the Roles & Permissions Manager sub-module.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_enqueue_roles_assets' ) ) {
    function sywat_enqueue_roles_assets() {
        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }

        $plugin_root_url  = defined( 'SYWAT_PLUGIN_URL' ) ? SYWAT_PLUGIN_URL : plugin_dir_url( dirname( dirname( __FILE__ ) ) );
        $plugin_root_path = defined( 'SYWAT_PLUGIN_DIR' ) ? SYWAT_PLUGIN_DIR : plugin_dir_path( dirname( dirname( __FILE__ ) ) );

        $js_url  = $plugin_root_url . 'assets/js/sywat-roles.js';
        $js_path = $plugin_root_path . 'assets/js/sywat-roles.js';
        $version = file_exists( $js_path ) ? filemtime( $js_path ) : ( defined( 'SYWAT_PLUGIN_VERSION' ) ? SYWAT_PLUGIN_VERSION : '1.0.0' );

        wp_enqueue_script(
            'sywat-roles-js',
            $js_url,
            array(),
            $version,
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
