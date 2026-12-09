<?php
/**
 * Sub-Module: Shop & Club Administration Management Views Controller
 * Path: includes/shops/shops-views.php
 * Description: Admin shortcode controller ([sywat_manage_shops]) enforcing login, Roles Manager permissions, and no-cache headers; invoking sywat_handle_shop_actions(); fetching pre-indexed shop, staff-assignment, and import-preview payloads from shops-data.php (zero N+1 queries or direct user/transient calls in views); and routing to view-shop-staff.php, view-shop-edit.php, or view-shop-directory.php.
 * Compliance: Pure view controller — zero direct $wpdb/option/user-meta/transient calls, zero view-level wp_enqueue_script() calls (enqueued by class-sywat-shops.php), zero inline styles, zero embedded scripts, omitted closing PHP tag.
 * Author: SYWAT Archery / TFAA
 * Version: 5.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_render_shops_tab' ) ) {
    /**
     * Render the Shop & Club Management interface (Directory, Edit Location, or Linked Staff view).
     *
     * @return void
     */
    function sywat_render_shops_tab() {
        $can_manage_shops   = function_exists( 'sywat_can_manage_shops' ) && sywat_can_manage_shops();
        $can_manage_seasons = function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons();
        $user_shop_id       = function_exists( 'sywat_get_current_user_shop_id' ) ? sywat_get_current_user_shop_id() : '';

        if ( ! is_user_logged_in() || ( ! $can_manage_shops && empty( $user_shop_id ) ) ) {
            echo '<div class="sywat-alert sywat-alert-danger">Management access required to manage shops and clubs.</div>';
            return;
        }

        $page_url  = function_exists( 'sywat_page_url' ) ? sywat_page_url( 'manage_shops' ) : '';
        $notice    = function_exists( 'sywat_handle_shop_actions' ) ? sywat_handle_shop_actions() : '';
        $all_shops = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();

        $edit_target_id  = isset( $_REQUEST['edit_shop'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['edit_shop'] ) ) : '';
        $manage_staff_id = isset( $_REQUEST['manage_staff'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['manage_staff'] ) ) : '';

        // Lock Shop Managers (non-board/admins) directly to their assigned shop profile or staff view
        if ( ! $can_manage_seasons && ! empty( $user_shop_id ) ) {
            if ( ! empty( $manage_staff_id ) && $manage_staff_id === $user_shop_id ) {
                // Allow managing staff for their own shop
            } else {
                $edit_target_id  = $user_shop_id;
                $manage_staff_id = '';
            }
        }

        $editing_shop  = ( ! empty( $edit_target_id ) && isset( $all_shops[ $edit_target_id ] ) ) ? $all_shops[ $edit_target_id ] : null;
        $managing_shop = ( ! empty( $manage_staff_id ) && isset( $all_shops[ $manage_staff_id ] ) ) ? $all_shops[ $manage_staff_id ] : null;

        $type_filter = isset( $_GET['type'] ) ? sanitize_text_field( wp_unslash( $_GET['type'] ) ) : 'all';
        if ( ! in_array( $type_filter, array( 'all', 'pro_shop', 'club' ), true ) ) {
            $type_filter = 'all';
        }

        // Pre-fetch bulk staff-to-shop assignments & import preview from shops-data.php (zero N+1 in view partials)
        $staff_data = function_exists( 'sywat_shops_get_staff_directory_data' )
            ? sywat_shops_get_staff_directory_data( $all_shops )
            : array(
                'users'          => array(),
                'user_shop_map'  => array(),
                'counts_by_shop' => array(),
            );

        $eligible_users       = isset( $staff_data['users'] ) && is_array( $staff_data['users'] ) ? $staff_data['users'] : array();
        $staff_user_shop_map  = isset( $staff_data['user_shop_map'] ) && is_array( $staff_data['user_shop_map'] ) ? $staff_data['user_shop_map'] : array();
        $staff_counts_by_shop = isset( $staff_data['counts_by_shop'] ) && is_array( $staff_data['counts_by_shop'] ) ? $staff_data['counts_by_shop'] : array();
        $import_preview       = function_exists( 'sywat_shops_get_import_preview' ) ? sywat_shops_get_import_preview() : false;

        $districts = array(
            'District 1' => 'District 1 (West TX / Panhandle)',
            'District 2' => 'District 2 (Vacant)',
            'District 3' => 'District 3 (Southeast TX)',
            'District 4' => 'District 4 (South TX)',
            'District 5' => 'District 5 (DFW Area)',
            'District 6' => 'District 6 (Central TX)',
            'District 7' => 'District 7 (East TX / LA)',
        );
        ?>

        <!-- Sub-Tab Navigation Bar (Only for Global Admins/Board Members) -->
        <?php if ( $can_manage_seasons ) : ?>
            <div class="sywat-nav-tabs no-print">
                <a href="<?php echo esc_url( add_query_arg( 'type', 'all', $page_url ) ); ?>" class="sywat-tab-item <?php echo ( $type_filter === 'all' ) ? 'active' : ''; ?>">
                    🌐 All Locations
                </a>
                <a href="<?php echo esc_url( add_query_arg( 'type', 'pro_shop', $page_url ) ); ?>" class="sywat-tab-item <?php echo ( $type_filter === 'pro_shop' ) ? 'active' : ''; ?>">
                    🎯 Shops
                </a>
                <a href="<?php echo esc_url( add_query_arg( 'type', 'club', $page_url ) ); ?>" class="sywat-tab-item <?php echo ( $type_filter === 'club' ) ? 'active' : ''; ?>">
                    🏹 Clubs
                </a>
            </div>
        <?php endif; ?>

        <div class="no-print"><?php echo $notice; ?></div>

        <?php
        // Route to View Template Partial
        if ( $managing_shop ) {
            include __DIR__ . '/views/view-shop-staff.php';
        } elseif ( $editing_shop ) {
            include __DIR__ . '/views/view-shop-edit.php';
        } else {
            include __DIR__ . '/views/view-shop-directory.php';
        }
    }
}

/**
 * Shortcode Handler: [sywat_manage_shops]
 *
 * @return string Rendered HTML markup output.
 */
if ( ! function_exists( 'sywat_manage_shops_shortcode' ) ) {
    function sywat_manage_shops_shortcode() {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();

        ob_start();
        echo '<div class="sywat-wrap">';
        sywat_render_shops_tab();
        echo '</div>';
        return ob_get_clean();
    }
    add_shortcode( 'sywat_manage_shops', 'sywat_manage_shops_shortcode' );
}
