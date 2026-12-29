<?php
/**
 * Module: Shop Management & Multi-Tenant Permissions Controller Shell
 * Path: includes/shops/class-sywat-shops.php
 * Description: Main controller shell loading shops-data.php, shops-helpers.php, shops-actions.php, shops-views.php, and shops-public-views.php in strict dependency order, conditionally enqueueing sywat-shops-js strictly via SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION, and binding WP Admin User Profile (Users > Edit User) shop-assignment hooks gated by Roles Manager capabilities.
 * Compliance: Pure controller layer — zero HTML echo at file-include time, conditional front-end script enqueueing via sywat_should_load_module_assets(), strict SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION asset registration, Roles Manager capability delegation, omitted closing PHP tag.
 * Author: SYWAT Archery / TFAA
 * Version: 3.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load sub-module layers in strict dependency order (Data -> Helpers -> Actions -> Views)
require_once plugin_dir_path( __FILE__ ) . 'shops-data.php';
require_once plugin_dir_path( __FILE__ ) . 'shops-helpers.php';
require_once plugin_dir_path( __FILE__ ) . 'shops-actions.php';
require_once plugin_dir_path( __FILE__ ) . 'shops-views.php';
require_once plugin_dir_path( __FILE__ ) . 'shops-public-views.php';

if ( ! function_exists( 'sywat_enqueue_shops_scripts' ) ) {
    /**
     * Conditionally enqueue the Shops & Clubs JavaScript controller on SYWAT plugin pages.
     * Strictly uses SYWAT_PLUGIN_URL and filemtime()/SYWAT_PLUGIN_VERSION and loads in the footer
     * with zero jQuery dependency.
     *
     * @return void
     */
    function sywat_enqueue_shops_scripts() {
        if ( ! function_exists( 'sywat_should_load_module_assets' ) || ! sywat_should_load_module_assets() ) {
            return;
        }

        if ( ! defined( 'SYWAT_PLUGIN_URL' ) || ! defined( 'SYWAT_PLUGIN_DIR' ) || ! defined( 'SYWAT_PLUGIN_VERSION' ) ) {
            return;
        }

        $js_rel  = 'assets/js/sywat-shops.js';
        $js_path = SYWAT_PLUGIN_DIR . $js_rel;
        $js_url  = SYWAT_PLUGIN_URL . $js_rel;
        $js_ver  = file_exists( $js_path ) ? filemtime( $js_path ) : SYWAT_PLUGIN_VERSION;

        wp_enqueue_script( 'sywat-shops-js', $js_url, array(), $js_ver, true );
    }
}
add_action( 'wp_enqueue_scripts', 'sywat_enqueue_shops_scripts' );

if ( ! function_exists( 'sywat_render_user_profile_shop_field' ) ) {
    /**
     * Render the SYWAT Shop / Club Assignment field on WP Admin User Profile screens (Users > Edit User).
     * Strictly runs in wp-admin on native WordPress profile hooks, gated by Roles Manager capabilities.
     *
     * @param WP_User $user Target user object being edited.
     * @return void
     */
    function sywat_render_user_profile_shop_field( $user ) {
        $can_assign = ( function_exists( 'sywat_can_manage_all_shops' ) && sywat_can_manage_all_shops() )
                   || ( function_exists( 'sywat_can_assign_member_roles' ) && sywat_can_assign_member_roles() )
                   || current_user_can( 'edit_users' );

        if ( ! $can_assign || ! ( $user instanceof WP_User ) ) {
            return;
        }

        $shops        = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
        $current_shop = function_exists( 'sywat_get_user_shop_id' ) ? sywat_get_user_shop_id( $user->ID, $shops ) : '';
        ?>
        <h3>SYWAT Tournament Shop / Club Assignment</h3>
        <table class="form-table" role="presentation">
            <tr>
                <th><label for="sywat_shop_id">Assigned Location</label></th>
                <td>
                    <select name="sywat_shop_id" id="sywat_shop_id">
                        <option value="" <?php selected( empty( $current_shop ), true ); ?>>-- Unassigned (No Shop/Club Linked) --</option>
                        <?php foreach ( $shops as $s_id => $shop ) : ?>
                            <option value="<?php echo esc_attr( $s_id ); ?>" <?php selected( $current_shop, $s_id ); ?>>
                                <?php echo esc_html( isset( $shop['name'] ) ? $shop['name'] : $s_id ); ?> (ID: <?php echo esc_html( $s_id ); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description">Select the shop or club this user account belongs to for tournament management and scoping.</p>
                </td>
            </tr>
        </table>
        <?php
    }
}
add_action( 'show_user_profile', 'sywat_render_user_profile_shop_field' );
add_action( 'edit_user_profile', 'sywat_render_user_profile_shop_field' );

if ( ! function_exists( 'sywat_save_user_profile_shop_field' ) ) {
    /**
     * Persist the canonical SYWAT Shop / Club Assignment when saving a WP Admin User Profile.
     *
     * @param int $user_id Target WordPress user ID being updated.
     * @return void
     */
    function sywat_save_user_profile_shop_field( $user_id ) {
        $can_assign = ( function_exists( 'sywat_can_manage_all_shops' ) && sywat_can_manage_all_shops() )
                   || ( function_exists( 'sywat_can_assign_member_roles' ) && sywat_can_assign_member_roles() )
                   || current_user_can( 'edit_users' );

        if ( ! $can_assign || ! current_user_can( 'edit_user', $user_id ) ) {
            return;
        }

        if ( isset( $_POST['sywat_shop_id'] ) ) {
            $raw_val = trim( sanitize_text_field( wp_unslash( $_POST['sywat_shop_id'] ) ) );
            if ( $raw_val === '' ) {
                delete_user_meta( $user_id, 'sywat_shop_id' );
            } else {
                $shops     = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
                $canonical = function_exists( 'sywat_resolve_canonical_shop_id' )
                    ? sywat_resolve_canonical_shop_id( $raw_val, $shops )
                    : $raw_val;
                update_user_meta( $user_id, 'sywat_shop_id', $canonical );
            }
        }
    }
}
add_action( 'personal_options_update', 'sywat_save_user_profile_shop_field' );
add_action( 'edit_user_profile_update', 'sywat_save_user_profile_shop_field' );
