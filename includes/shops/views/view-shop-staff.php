<?php
/**
 * View Template: Admin Manage Shop Staff
 * Path: includes/shops/views/view-shop-staff.php
 * Description: Pure view template partial rendering linked and available shop staff accounts formatted and sorted by surname ("LastName, FirstName") using pre-indexed O(1) $staff_user_shop_map lookups supplied by shops-views.php (zero N+1 get_user_meta loops), themeable CSS classes (zero inline styles or hard-coded hex colors), and delegated data-sywat-confirm confirmation attributes.
 * Compliance: Pure view template — zero direct $wpdb/option/user-meta/userdata calls, zero inline style attributes, zero inline JS event handlers, zero embedded script blocks, accessible label-for bindings.
 * Author: SYWAT Archery
 * Version: 5.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$has_lf_formatter    = function_exists( 'sywat_format_name_last_first' );
$staff_user_shop_map = isset( $staff_user_shop_map ) && is_array( $staff_user_shop_map ) ? $staff_user_shop_map : array();
$eligible_users      = isset( $eligible_users ) && is_array( $eligible_users ) ? $eligible_users : array();
$all_shops           = isset( $all_shops ) && is_array( $all_shops ) ? $all_shops : array();
$target_shop_id      = isset( $managing_shop['id'] ) ? (string) $managing_shop['id'] : '';
$target_shop_name    = isset( $managing_shop['name'] ) ? (string) $managing_shop['name'] : '';

$linked_staff   = array();
$unlinked_staff = array();

foreach ( $eligible_users as $u ) {
    $uid       = isset( $u->ID ) ? intval( $u->ID ) : 0;
    $u_shop    = ( $uid > 0 && isset( $staff_user_shop_map[ $uid ] ) ) ? (string) $staff_user_shop_map[ $uid ] : '';
    $disp_name = $has_lf_formatter ? sywat_format_name_last_first( $u->display_name ) : $u->display_name;
    $entry     = array(
        'user'      => $u,
        'disp_name' => $disp_name,
        'shop_id'   => $u_shop,
    );

    if ( $u_shop !== '' && $u_shop === $target_shop_id ) {
        $linked_staff[] = $entry;
    } else {
        $unlinked_staff[] = $entry;
    }
}

$sort_by_surname = function( $a, $b ) {
    return strcasecmp( $a['disp_name'], $b['disp_name'] );
};

usort( $linked_staff, $sort_by_surname );
usort( $unlinked_staff, $sort_by_surname );

$staff_action_url = add_query_arg(
    array(
        'manage_staff' => $target_shop_id,
        'type'         => $type_filter,
    ),
    $page_url
);
?>

<div class="sywat-card no-print">
    <!-- UNIFIED TOP CARD HEADER BAR: TITLE (LEFT) & BACK BUTTON (RIGHT) -->
    <div class="sywat-card-header-bar">
        <div>
            <h2>🎯 Linked Staff: <?php echo esc_html( $target_shop_name ); ?></h2>
        </div>
        <div>
            <a href="<?php echo esc_url( add_query_arg( 'type', $type_filter, $page_url ) ); ?>" class="sywat-btn sywat-btn-secondary sywat-btn-icon-back">Back to List</a>
        </div>
    </div>

    <!-- LINK ADDITIONAL STAFF USER TOOLBAR -->
    <div class="sywat-table-header-bar sywat-mb-4">
        <h2>Link Additional Staff User to This Location</h2>
        <?php if ( empty( $unlinked_staff ) ) : ?>
            <p class="sywat-empty-state-notice">All registered Shop Managers and Shop Users are currently linked to this location.</p>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url( $staff_action_url ); ?>" class="sywat-header-inline-controls">
                <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                <input type="hidden" name="sywat_shop_action" value="assign_staff_to_shop">
                <input type="hidden" name="target_shop_id" value="<?php echo esc_attr( $target_shop_id ); ?>">

                <div class="sywat-field-group">
                    <label for="sywat_staff_user_select">Select Available Staff User</label>
                    <select id="sywat_staff_user_select" name="staff_user_id" required>
                        <?php foreach ( $unlinked_staff as $un_item ) : ?>
                            <?php
                                $un_user     = $un_item['user'];
                                $curr_s_id   = isset( $un_item['shop_id'] ) ? (string) $un_item['shop_id'] : '';
                                $curr_s_name = ( $curr_s_id !== '' && isset( $all_shops[ $curr_s_id ]['name'] ) ) ? $all_shops[ $curr_s_id ]['name'] : 'Unassigned';
                            ?>
                            <option value="<?php echo esc_attr( $un_user->ID ); ?>">
                                <?php echo esc_html( $un_item['disp_name'] ); ?> (Currently: <?php echo esc_html( $curr_s_name ); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-add">Link User to <?php echo esc_html( $target_shop_name ); ?></button>
            </form>
        <?php endif; ?>
    </div>

    <!-- CURRENTLY LINKED ACCOUNTS TABLE -->
    <div class="sywat-table-header-bar sywat-mt-3">
        <h2>Currently Linked Staff Accounts (<?php echo intval( count( $linked_staff ) ); ?>)</h2>
    </div>

    <?php if ( empty( $linked_staff ) ) : ?>
        <p class="sywat-empty-state-notice">No Shop Manager or Shop User accounts are currently linked to this location.</p>
    <?php else : ?>
        <div class="sywat-table-responsive">
            <table class="sywat-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th class="sywat-col-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $linked_staff as $ls_item ) : ?>
                        <?php $ls_user = $ls_item['user']; ?>
                        <tr>
                            <td><strong><?php echo esc_html( $ls_item['disp_name'] ); ?></strong></td>
                            <td><?php echo esc_html( $ls_user->user_login ); ?></td>
                            <td><?php echo esc_html( $ls_user->user_email ); ?></td>
                            <td class="sywat-col-right">
                                <form method="post" action="<?php echo esc_url( $staff_action_url ); ?>" class="sywat-table-action-form" data-sywat-confirm="Remove <?php echo esc_attr( $ls_user->display_name ); ?> from this location?">
                                    <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                                    <input type="hidden" name="sywat_shop_action" value="remove_staff_from_shop">
                                    <input type="hidden" name="staff_user_id" value="<?php echo esc_attr( $ls_user->ID ); ?>">
                                    <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-icon-delete">Unlink Staff</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
