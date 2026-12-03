<?php
/**
 * Sub-Module: Roles & Permissions Manager — Portal Views
 * Path: includes/roles/roles-views.php
 * Description: Pure view renderer for the [sywat_manage_roles] portal with four card-docked tabs: Feature Permissions Matrix (24 capabilities x live roles with column quick-toggles and search), Menu Visibility (SYWAT top-bar menu matrix + WordPress Navigation Menu per-item role restrictions), Login Redirects (per-role post-login landing pages), and Create / Manage Roles (custom role creation with permission cloning and custom role deletion).
 * Compliance: Pure view layer — zero output at include time, zero direct DB/option queries, zero inline style attributes, zero inline JS event handlers (all client actions delegated via data-sywat-action to sywat-roles.js), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_render_roles_portal' ) ) {
    /**
     * Render the Roles & Permissions Manager portal ([sywat_manage_roles]).
     *
     * @return string Buffered HTML output.
     */
    function sywat_render_roles_portal() {
        if ( ! is_user_logged_in() || ! function_exists( 'sywat_can_manage_roles' ) || ! sywat_can_manage_roles() ) {
            return '<div class="sywat-wrap"><div class="sywat-alert sywat-alert-danger">Access denied. Roles &amp; Permissions management access is required.</div></div>';
        }

        // Execute POST mutations first so the read-only data bundle below reflects updated state
        $notice = function_exists( 'sywat_roles_handle_post_actions' ) ? sywat_roles_handle_post_actions() : '';

        // Fetch pure read-only data bundle
        $data = function_exists( 'sywat_roles_get_portal_data' ) ? sywat_roles_get_portal_data() : array();

        $roles            = isset( $data['roles'] ) && is_array( $data['roles'] ) ? $data['roles'] : array();
        $cap_registry     = isset( $data['cap_registry'] ) && is_array( $data['cap_registry'] ) ? $data['cap_registry'] : array();
        $menu_registry    = isset( $data['menu_registry'] ) && is_array( $data['menu_registry'] ) ? $data['menu_registry'] : array();
        $wp_nav_menus     = isset( $data['wp_nav_menus'] ) && is_array( $data['wp_nav_menus'] ) ? $data['wp_nav_menus'] : array();
        $redirect_options = isset( $data['redirect_options'] ) && is_array( $data['redirect_options'] ) ? $data['redirect_options'] : array();
        $matrix           = isset( $data['matrix'] ) && is_array( $data['matrix'] ) ? $data['matrix'] : array();
        $page_url         = ! empty( $data['page_url'] ) ? $data['page_url'] : '';

        $caps_matrix      = isset( $matrix['capabilities'] ) && is_array( $matrix['capabilities'] ) ? $matrix['capabilities'] : array();
        $menus_matrix     = isset( $matrix['menus'] ) && is_array( $matrix['menus'] ) ? $matrix['menus'] : array();
        $wp_nav_rules     = isset( $matrix['wp_nav_menus'] ) && is_array( $matrix['wp_nav_menus'] ) ? $matrix['wp_nav_menus'] : array();
        $redirects_matrix = isset( $matrix['login_redirects'] ) && is_array( $matrix['login_redirects'] ) ? $matrix['login_redirects'] : array();

        $active_tab = isset( $_REQUEST['roles_tab'] ) ? sanitize_key( wp_unslash( $_REQUEST['roles_tab'] ) ) : 'capabilities';
        if ( $active_tab === 'settings' ) {
            $active_tab = 'redirects';
        }
        if ( ! in_array( $active_tab, array( 'capabilities', 'menus', 'redirects', 'roles' ), true ) ) {
            $active_tab = 'capabilities';
        }

        $tab_url_caps      = add_query_arg( 'roles_tab', 'capabilities', $page_url );
        $tab_url_menus     = add_query_arg( 'roles_tab', 'menus', $page_url );
        $tab_url_redirects = add_query_arg( 'roles_tab', 'redirects', $page_url );
        $tab_url_roles     = add_query_arg( 'roles_tab', 'roles', $page_url );

        ob_start();
        ?>
        <div class="sywat-wrap" id="sywat_roles_manager_app">
            <div class="no-print"><?php echo $notice; ?></div>

            <!-- Card-Docked Navigation Tabs -->
            <div class="sywat-nav-tabs no-print">
                <a href="<?php echo esc_url( $tab_url_caps ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'capabilities' ) ? 'active' : ''; ?>">
                    🛡️ Feature Permissions
                </a>
                <a href="<?php echo esc_url( $tab_url_menus ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'menus' ) ? 'active' : ''; ?>">
                    🧭 Menu Visibility
                </a>
                <a href="<?php echo esc_url( $tab_url_redirects ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'redirects' ) ? 'active' : ''; ?>">
                    🚪 Login Redirects
                </a>
                <a href="<?php echo esc_url( $tab_url_roles ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'roles' ) ? 'active' : ''; ?>">
                    ➕ Create / Manage Roles
                </a>
            </div>

            <?php if ( $active_tab === 'capabilities' ) : ?>
                <!-- TAB 1: FEATURE PERMISSIONS MATRIX -->
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>🛡️ Roles &amp; Feature Permissions</h2>
                            <div class="sywat-subtitle">Control what each role can view, edit, and administer across the SYWAT plugin. Administrator retains permanent lockout protection.</div>
                        </div>

                        <div class="sywat-table-header-controls">
                            <div class="sywat-table-header-actions">
                                <form method="post" action="<?php echo esc_url( $tab_url_caps ); ?>" data-sywat-confirm="Reset all role permissions, menu visibility rules, and login redirects back to factory defaults?">
                                    <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                                    <input type="hidden" name="sywat_roles_action" value="reset_role_defaults">
                                    <button type="submit" class="sywat-btn sywat-btn-secondary sywat-btn-icon-reset">Reset to Defaults</button>
                                </form>
                            </div>
                        </div>
                    </div>

                    <div class="sywat-table-header-bar">
                        <h2>Permission Matrix (<?php echo count( $roles ); ?> Roles)</h2>
                        <div class="sywat-table-header-controls">
                            <div class="sywat-table-header-filters">
                                <input type="text" id="sywat_roles_cap_search" data-sywat-action="filter-roles-matrix" data-target-table="sywat_caps_matrix_table" placeholder="Filter permissions..." autocomplete="off">
                                <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" data-sywat-action="clear-roles-search" data-target-input="sywat_roles_cap_search" data-target-table="sywat_caps_matrix_table">Clear</button>
                            </div>
                        </div>
                    </div>

                    <form method="post" action="<?php echo esc_url( $tab_url_caps ); ?>" id="sywat_role_capabilities_form">
                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                        <input type="hidden" name="sywat_roles_action" value="save_role_capabilities">

                        <div class="sywat-table-responsive">
                            <table class="sywat-table" id="sywat_caps_matrix_table">
                                <thead>
                                    <tr>
                                        <th class="sywat-col-w-28">Capability / Feature</th>
                                        <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                            <th class="sywat-col-center">
                                                <div><strong><?php echo esc_html( $role_info['name'] ); ?></strong></div>
                                                <div class="sywat-label-subtext"><?php echo intval( $role_info['user_count'] ); ?> <?php echo ( intval( $role_info['user_count'] ) === 1 ) ? 'user' : 'users'; ?></div>
                                                <?php if ( empty( $role_info['is_admin'] ) ) : ?>
                                                    <div class="sywat-mt-1">
                                                        <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="toggle-role-column" data-role-slug="<?php echo esc_attr( $role_slug ); ?>" data-target-table="sywat_caps_matrix_table" title="Toggle all checkboxes for <?php echo esc_attr( $role_info['name'] ); ?>">All / None</button>
                                                    </div>
                                                <?php else : ?>
                                                    <div class="sywat-label-subtext">Locked</div>
                                                <?php endif; ?>
                                            </th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ( $cap_registry as $group_key => $group_data ) : ?>
                                        <tr class="sywat-roles-group-row" data-group="<?php echo esc_attr( $group_key ); ?>">
                                            <td colspan="<?php echo intval( count( $roles ) + 1 ); ?>">
                                                <strong><?php echo esc_html( $group_data['label'] ); ?></strong>
                                            </td>
                                        </tr>
                                        <?php foreach ( $group_data['caps'] as $cap_key => $cap_meta ) : ?>
                                            <tr class="sywat-roles-matrix-row" data-search="<?php echo esc_attr( strtolower( $group_data['label'] . ' ' . $cap_meta['label'] . ' ' . $cap_meta['description'] . ' ' . $cap_key ) ); ?>">
                                                <td>
                                                    <strong><?php echo esc_html( $cap_meta['label'] ); ?></strong>
                                                    <div class="sywat-label-subtext"><?php echo esc_html( $cap_meta['description'] ); ?></div>
                                                </td>
                                                <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                                    <?php
                                                    $is_admin_col = ! empty( $role_info['is_admin'] );
                                                    $is_checked   = $is_admin_col || ! empty( $caps_matrix[ $role_slug ][ $cap_key ] );
                                                    ?>
                                                    <td class="sywat-col-center">
                                                        <input
                                                            type="checkbox"
                                                            name="role_caps[<?php echo esc_attr( $role_slug ); ?>][<?php echo esc_attr( $cap_key ); ?>]"
                                                            value="1"
                                                            data-role-col="<?php echo esc_attr( $role_slug ); ?>"
                                                            <?php checked( $is_checked, true ); ?>
                                                            <?php disabled( $is_admin_col, true ); ?>
                                                            aria-label="<?php echo esc_attr( $cap_meta['label'] . ' for ' . $role_info['name'] ); ?>"
                                                        >
                                                    </td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="sywat-table-header-actions sywat-mt-3">
                            <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-save">Save Feature Permissions</button>
                        </div>
                    </form>
                </div>

            <?php elseif ( $active_tab === 'menus' ) : ?>
                <!-- TAB 2: MENU & NAVIGATION VISIBILITY -->
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>🧭 Menu &amp; Navigation Visibility</h2>
                            <div class="sywat-subtitle">Control which SYWAT top-bar links and WordPress header menu items each role can see. Parent dropdowns auto-hide when no child links are visible.</div>
                        </div>
                    </div>

                    <form method="post" action="<?php echo esc_url( $tab_url_menus ); ?>" id="sywat_role_menus_form">
                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                        <input type="hidden" name="sywat_roles_action" value="save_role_menus">

                        <div class="sywat-table-header-bar">
                            <h2>SYWAT Top Navigation Bar</h2>
                            <div class="sywat-table-header-controls">
                                <div class="sywat-table-header-filters">
                                    <input type="text" id="sywat_roles_menu_search" data-sywat-action="filter-roles-matrix" data-target-table="sywat_menus_matrix_table" placeholder="Filter menu items..." autocomplete="off">
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" data-sywat-action="clear-roles-search" data-target-input="sywat_roles_menu_search" data-target-table="sywat_menus_matrix_table">Clear</button>
                                </div>
                            </div>
                        </div>

                        <div class="sywat-table-responsive">
                            <table class="sywat-table" id="sywat_menus_matrix_table">
                                <thead>
                                    <tr>
                                        <th class="sywat-col-w-28">Menu Item</th>
                                        <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                            <th class="sywat-col-center">
                                                <div><strong><?php echo esc_html( $role_info['name'] ); ?></strong></div>
                                                <?php if ( empty( $role_info['is_admin'] ) ) : ?>
                                                    <div class="sywat-mt-1">
                                                        <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="toggle-role-column" data-role-slug="<?php echo esc_attr( $role_slug ); ?>" data-target-table="sywat_menus_matrix_table">All / None</button>
                                                    </div>
                                                <?php else : ?>
                                                    <div class="sywat-label-subtext">Locked</div>
                                                <?php endif; ?>
                                            </th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ( $menu_registry as $group_key => $group_data ) : ?>
                                        <tr class="sywat-roles-group-row" data-group="<?php echo esc_attr( $group_key ); ?>">
                                            <td colspan="<?php echo intval( count( $roles ) + 1 ); ?>">
                                                <strong><?php echo esc_html( $group_data['label'] ); ?></strong>
                                            </td>
                                        </tr>
                                        <?php foreach ( $group_data['items'] as $menu_key => $menu_meta ) : ?>
                                            <tr class="sywat-roles-matrix-row" data-search="<?php echo esc_attr( strtolower( $group_data['label'] . ' ' . $menu_meta['label'] . ' ' . $menu_meta['description'] . ' ' . $menu_key ) ); ?>">
                                                <td>
                                                    <strong><?php echo esc_html( $menu_meta['label'] ); ?></strong>
                                                    <div class="sywat-label-subtext"><?php echo esc_html( $menu_meta['description'] ); ?></div>
                                                </td>
                                                <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                                    <?php
                                                    $is_admin_col = ! empty( $role_info['is_admin'] );
                                                    $is_checked   = $is_admin_col || ! empty( $menus_matrix[ $role_slug ][ $menu_key ] );
                                                    ?>
                                                    <td class="sywat-col-center">
                                                        <input
                                                            type="checkbox"
                                                            name="role_menus[<?php echo esc_attr( $role_slug ); ?>][<?php echo esc_attr( $menu_key ); ?>]"
                                                            value="1"
                                                            data-role-col="<?php echo esc_attr( $role_slug ); ?>"
                                                            <?php checked( $is_checked, true ); ?>
                                                            <?php disabled( $is_admin_col, true ); ?>
                                                            aria-label="<?php echo esc_attr( $menu_meta['label'] . ' for ' . $role_info['name'] ); ?>"
                                                        >
                                                    </td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Optional WordPress Navigation Menus (Theme Mode / Divi Header Menus) -->
                        <div class="sywat-table-header-bar sywat-mt-4">
                            <div>
                                <h2>WordPress Site Navigation Menus</h2>
                                <div class="sywat-label-subtext">Check <strong>Restrict</strong> on any WordPress menu item to limit it to selected roles. Unchecked items remain visible to everyone.</div>
                            </div>
                        </div>

                        <?php if ( empty( $wp_nav_menus ) ) : ?>
                            <p class="sywat-score-null">No WordPress navigation menus found under <strong>Appearance &rarr; Menus</strong>.</p>
                        <?php else : ?>
                            <?php foreach ( $wp_nav_menus as $nav_menu ) : ?>
                                <div class="sywat-mt-3">
                                    <h3><?php echo esc_html( $nav_menu['name'] ); ?></h3>
                                    <div class="sywat-table-responsive">
                                        <table class="sywat-table">
                                            <thead>
                                                <tr>
                                                    <th class="sywat-col-w-22">WP Menu Item</th>
                                                    <th class="sywat-col-center">Restrict</th>
                                                    <th class="sywat-col-center">Guest</th>
                                                    <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                                        <th class="sywat-col-center"><?php echo esc_html( $role_info['name'] ); ?></th>
                                                    <?php endforeach; ?>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ( $nav_menu['items'] as $item ) : ?>
                                                    <?php
                                                    $item_id       = (string) $item['id'];
                                                    $is_restricted = isset( $wp_nav_rules[ $item_id ] ) && is_array( $wp_nav_rules[ $item_id ] );
                                                    $allowed_list  = $is_restricted ? $wp_nav_rules[ $item_id ] : array();
                                                    $is_child      = ( ! empty( $item['parent_id'] ) && $item['parent_id'] !== '0' );
                                                    ?>
                                                    <tr data-wp-nav-row="<?php echo esc_attr( $item_id ); ?>">
                                                        <td>
                                                            <strong><?php echo $is_child ? '↳ ' : ''; ?><?php echo esc_html( $item['title'] ); ?></strong>
                                                            <div class="sywat-label-subtext"><?php echo esc_html( $item['url'] ); ?></div>
                                                        </td>
                                                        <td class="sywat-col-center">
                                                            <input
                                                                type="checkbox"
                                                                name="wp_nav_restricted[<?php echo esc_attr( $item_id ); ?>]"
                                                                value="1"
                                                                data-sywat-action="toggle-wp-nav-restrict"
                                                                data-item-id="<?php echo esc_attr( $item_id ); ?>"
                                                                <?php checked( $is_restricted, true ); ?>
                                                                aria-label="Restrict <?php echo esc_attr( $item['title'] ); ?>"
                                                            >
                                                        </td>
                                                        <td class="sywat-col-center">
                                                            <input
                                                                type="checkbox"
                                                                name="wp_nav_rules[<?php echo esc_attr( $item_id ); ?>][guest]"
                                                                value="1"
                                                                data-wp-nav-role="<?php echo esc_attr( $item_id ); ?>"
                                                                <?php checked( ! $is_restricted || in_array( 'guest', $allowed_list, true ), true ); ?>
                                                                <?php disabled( ! $is_restricted, true ); ?>
                                                                aria-label="Guest visibility for <?php echo esc_attr( $item['title'] ); ?>"
                                                            >
                                                        </td>
                                                        <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                                            <?php
                                                            $is_admin_col = ! empty( $role_info['is_admin'] );
                                                            $role_checked = $is_admin_col || ! $is_restricted || in_array( $role_slug, $allowed_list, true );
                                                            ?>
                                                            <td class="sywat-col-center">
                                                                <input
                                                                    type="checkbox"
                                                                    name="wp_nav_rules[<?php echo esc_attr( $item_id ); ?>][<?php echo esc_attr( $role_slug ); ?>]"
                                                                    value="1"
                                                                    data-wp-nav-role="<?php echo esc_attr( $item_id ); ?>"
                                                                    data-wp-nav-admin="<?php echo $is_admin_col ? '1' : '0'; ?>"
                                                                    <?php checked( $role_checked, true ); ?>
                                                                    <?php disabled( $is_admin_col || ! $is_restricted, true ); ?>
                                                                    aria-label="<?php echo esc_attr( $role_info['name'] . ' visibility for ' . $item['title'] ); ?>"
                                                                >
                                                            </td>
                                                        <?php endforeach; ?>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <div class="sywat-table-header-actions sywat-mt-3">
                            <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-save">Save Menu Visibility</button>
                        </div>
                    </form>
                </div>

            <?php elseif ( $active_tab === 'redirects' ) : ?>
                <!-- TAB 3: POST-LOGIN LANDING PAGES -->
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>🚪 Post-Login Landing Pages</h2>
                            <div class="sywat-subtitle">Choose where each role lands immediately after signing in via the TFAA Login screen (when no direct page link was requested).</div>
                        </div>
                    </div>

                    <form method="post" action="<?php echo esc_url( $tab_url_redirects ); ?>" id="sywat_role_redirects_form">
                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                        <input type="hidden" name="sywat_roles_action" value="save_login_redirects">

                        <div class="sywat-table-responsive">
                            <table class="sywat-table">
                                <thead>
                                    <tr>
                                        <th class="sywat-col-w-30">Role</th>
                                        <th class="sywat-col-center sywat-col-w-16">Assigned Users</th>
                                        <th>Post-Login Destination</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                        <?php $current_dest = isset( $redirects_matrix[ $role_slug ] ) ? $redirects_matrix[ $role_slug ] : 'home'; ?>
                                        <tr>
                                            <td>
                                                <strong><?php echo esc_html( $role_info['name'] ); ?></strong>
                                                <div class="sywat-label-subtext"><code><?php echo esc_html( $role_slug ); ?></code></div>
                                            </td>
                                            <td class="sywat-col-center">
                                                <span class="sywat-badge sywat-badge-muted"><?php echo intval( $role_info['user_count'] ); ?></span>
                                            </td>
                                            <td>
                                                <select name="role_redirects[<?php echo esc_attr( $role_slug ); ?>]" aria-label="Post-login destination for <?php echo esc_attr( $role_info['name'] ); ?>">
                                                    <?php foreach ( $redirect_options as $dest_key => $dest_label ) : ?>
                                                        <option value="<?php echo esc_attr( $dest_key ); ?>" <?php selected( $current_dest, $dest_key ); ?>>
                                                            <?php echo esc_html( $dest_label ); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="sywat-table-header-actions sywat-mt-3">
                            <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-save">Save Login Redirects</button>
                        </div>
                    </form>
                </div>

            <?php else : ?>
                <!-- TAB 4: CREATE & MANAGE CUSTOM ROLES -->
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>➕ Create &amp; Manage Custom Roles</h2>
                            <div class="sywat-subtitle">Add new organizational roles (e.g., Volunteer Desk, Regional Coordinator) and optionally clone permissions from an existing role.</div>
                        </div>
                    </div>

                    <form method="post" action="<?php echo esc_url( $tab_url_roles ); ?>" id="sywat_create_custom_role_form" class="sywat-mb-4">
                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                        <input type="hidden" name="sywat_roles_action" value="create_custom_role">

                        <div class="sywat-form-grid-3">
                            <div class="sywat-field-group">
                                <label for="sywat_custom_role_name">Role Display Name *</label>
                                <input type="text" id="sywat_custom_role_name" name="custom_role_name" placeholder="e.g. Volunteer Desk" required>
                            </div>
                            <div class="sywat-field-group">
                                <label for="sywat_custom_role_slug">Role Slug (optional)</label>
                                <input type="text" id="sywat_custom_role_slug" name="custom_role_slug" placeholder="e.g. sywat_volunteer_desk">
                            </div>
                            <div class="sywat-field-group">
                                <label for="sywat_clone_from_role">Clone Initial Permissions From</label>
                                <select id="sywat_clone_from_role" name="clone_from_role">
                                    <option value="">-- Minimal Member Defaults --</option>
                                    <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                        <option value="<?php echo esc_attr( $role_slug ); ?>"><?php echo esc_html( $role_info['name'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="sywat-table-header-actions sywat-mt-3">
                            <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-add">Create Custom Role</button>
                        </div>
                    </form>

                    <div class="sywat-table-responsive">
                        <table class="sywat-table">
                            <thead>
                                <tr>
                                    <th class="sywat-col-w-30">Role Name &amp; Slug</th>
                                    <th class="sywat-col-center sywat-col-w-16">Type</th>
                                    <th class="sywat-col-center sywat-col-w-16">Assigned Users</th>
                                    <th class="sywat-col-center sywat-col-w-20">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html( $role_info['name'] ); ?></strong>
                                            <div class="sywat-label-subtext"><code><?php echo esc_html( $role_slug ); ?></code></div>
                                        </td>
                                        <td class="sywat-col-center">
                                            <?php if ( ! empty( $role_info['is_protected'] ) ) : ?>
                                                <span class="sywat-badge sywat-badge-open">Built-In</span>
                                            <?php else : ?>
                                                <span class="sywat-badge sywat-badge-muted">Custom</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="sywat-col-center"><?php echo intval( $role_info['user_count'] ); ?></td>
                                        <td class="sywat-col-center">
                                            <?php if ( ! empty( $role_info['is_protected'] ) ) : ?>
                                                <span class="sywat-label-subtext">Protected</span>
                                            <?php elseif ( intval( $role_info['user_count'] ) > 0 ) : ?>
                                                <span class="sywat-label-subtext">Reassign users first</span>
                                            <?php else : ?>
                                                <form method="post" action="<?php echo esc_url( $tab_url_roles ); ?>" data-sywat-confirm="Permanently delete custom role '<?php echo esc_attr( $role_info['name'] ); ?>'?">
                                                    <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                                                    <input type="hidden" name="sywat_roles_action" value="delete_custom_role">
                                                    <input type="hidden" name="target_role_slug" value="<?php echo esc_attr( $role_slug ); ?>">
                                                    <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-sm sywat-btn-icon-delete">Delete Role</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
