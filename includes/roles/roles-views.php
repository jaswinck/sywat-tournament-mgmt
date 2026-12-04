<?php
/**
 * Sub-Module: Roles & Permissions Manager — Portal Views
 * Path: includes/roles/roles-views.php
 * Description: Pure view renderer for the [sywat_manage_roles] portal with three card-docked tabs: (1) Create / Manage Roles (default tab with high-contrast SVG '+' icon, custom role creation with permission cloning, quick Edit Permissions jump links, and protected role deletion), (2) Role Permissions (single-role Pick-a-Role editor combining Post-Login Landing Page, 2-column Feature Permissions checklist, and 2-column SYWAT Top-Bar Menu Visibility checklist into one unified save), and (3) WordPress Site Menus (per-item WordPress Navigation Menu role restrictions).
 * Compliance: Pure view layer — zero output at include time, zero direct DB/option queries, zero inline style attributes, zero inline JS event handlers (all client actions delegated via data-sywat-action to sywat-roles.js), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.2.0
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

        // Tab routing: default to 'roles' (Create / Manage Roles)
        $active_tab = isset( $_REQUEST['roles_tab'] ) ? sanitize_key( wp_unslash( $_REQUEST['roles_tab'] ) ) : 'roles';
        if ( in_array( $active_tab, array( 'capabilities', 'menus', 'redirects', 'settings' ), true ) ) {
            $active_tab = 'permissions';
        }
        if ( ! in_array( $active_tab, array( 'roles', 'permissions', 'wp_menus' ), true ) ) {
            $active_tab = 'roles';
        }

        // Resolve selected role for Tab 2 (Role Permissions)
        $selected_role = isset( $_REQUEST['edit_role'] ) ? sanitize_key( wp_unslash( $_REQUEST['edit_role'] ) ) : '';
        if ( $selected_role === '' && isset( $_POST['target_role_slug'] ) ) {
            $selected_role = sanitize_key( wp_unslash( $_POST['target_role_slug'] ) );
        }
        if ( $selected_role === '' || ! isset( $roles[ $selected_role ] ) ) {
            // Default to the first non-administrator role if available so managers see editable checkboxes immediately
            foreach ( $roles as $r_slug => $r_info ) {
                if ( empty( $r_info['is_admin'] ) ) {
                    $selected_role = $r_slug;
                    break;
                }
            }
            if ( $selected_role === '' && ! empty( $roles ) ) {
                reset( $roles );
                $selected_role = key( $roles );
            }
        }

        $tab_url_roles       = add_query_arg( 'roles_tab', 'roles', $page_url );
        $tab_url_permissions = add_query_arg( 'roles_tab', 'permissions', $page_url );
        $tab_url_wp_menus    = add_query_arg( 'roles_tab', 'wp_menus', $page_url );

        ob_start();
        ?>
        <div class="sywat-wrap" id="sywat_roles_manager_app" data-permissions-base-url="<?php echo esc_url( $tab_url_permissions ); ?>">
            <div class="no-print"><?php echo $notice; ?></div>

            <!-- Card-Docked Navigation Tabs -->
            <div class="sywat-nav-tabs no-print">
                <a href="<?php echo esc_url( $tab_url_roles ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'roles' ) ? 'active' : ''; ?>">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="12" y1="5" x2="12" y2="19"></line>
                        <line x1="5" y1="12" x2="19" y2="12"></line>
                    </svg>
                    Create / Manage Roles
                </a>
                <a href="<?php echo esc_url( $tab_url_permissions ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'permissions' ) ? 'active' : ''; ?>">
                    🛡️ Role Permissions
                </a>
                <a href="<?php echo esc_url( $tab_url_wp_menus ); ?>" class="sywat-tab-item <?php echo ( $active_tab === 'wp_menus' ) ? 'active' : ''; ?>">
                    🌐 WordPress Site Menus
                </a>
            </div>

            <?php if ( $active_tab === 'roles' ) : ?>
                <!-- TAB 1: CREATE & MANAGE ROLES (DEFAULT) -->
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>Create &amp; Manage Roles</h2>
                            <div class="sywat-subtitle">Add new organizational roles (e.g., Volunteer Desk, Regional Coordinator), clone permissions from an existing role, or jump directly into editing any role's permissions.</div>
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
                                    <th class="sywat-col-center sywat-col-w-14">Type</th>
                                    <th class="sywat-col-center sywat-col-w-14">Assigned Users</th>
                                    <th class="sywat-col-center sywat-col-w-28">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $roles as $role_slug => $role_info ) : ?>
                                    <?php $edit_role_url = add_query_arg( array( 'roles_tab' => 'permissions', 'edit_role' => $role_slug ), $page_url ); ?>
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
                                        <td class="sywat-col-center">
                                            <span class="sywat-badge sywat-badge-muted"><?php echo intval( $role_info['user_count'] ); ?></span>
                                        </td>
                                        <td class="sywat-col-center">
                                            <div class="sywat-table-header-actions">
                                                <a href="<?php echo esc_url( $edit_role_url ); ?>" class="sywat-btn sywat-btn-primary sywat-btn-sm">
                                                    🛡️ Edit Permissions
                                                </a>

                                                <?php if ( empty( $role_info['is_protected'] ) && intval( $role_info['user_count'] ) === 0 ) : ?>
                                                    <form method="post" action="<?php echo esc_url( $tab_url_roles ); ?>" data-sywat-confirm="Permanently delete custom role '<?php echo esc_attr( $role_info['name'] ); ?>'?">
                                                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                                                        <input type="hidden" name="sywat_roles_action" value="delete_custom_role">
                                                        <input type="hidden" name="target_role_slug" value="<?php echo esc_attr( $role_slug ); ?>">
                                                        <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-sm sywat-btn-icon-delete">Delete</button>
                                                    </form>
                                                <?php elseif ( empty( $role_info['is_protected'] ) ) : ?>
                                                    <span class="sywat-label-subtext">Reassign users to delete</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php elseif ( $active_tab === 'permissions' ) : ?>
                <!-- TAB 2: PICK-A-ROLE SINGLE-SCREEN PERMISSIONS EDITOR -->
                <?php
                $cur_role_info = isset( $roles[ $selected_role ] ) ? $roles[ $selected_role ] : array();
                $cur_role_name = ! empty( $cur_role_info['name'] ) ? $cur_role_info['name'] : $selected_role;
                $is_admin_role = ! empty( $cur_role_info['is_admin'] );
                $cur_redirect  = isset( $redirects_matrix[ $selected_role ] ) ? $redirects_matrix[ $selected_role ] : 'home';
                $save_url      = add_query_arg( array( 'roles_tab' => 'permissions', 'edit_role' => $selected_role ), $page_url );
                ?>
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>🛡️ Role Permissions: <?php echo esc_html( $cur_role_name ); ?></h2>
                            <div class="sywat-subtitle">Pick a role below to manage its landing page, feature permissions, and SYWAT top-bar menu links in one place.</div>
                        </div>

                        <div class="sywat-table-header-controls">
                            <div class="sywat-table-header-actions">
                                <form method="post" action="<?php echo esc_url( $save_url ); ?>" data-sywat-confirm="Reset all role permissions, menu visibility rules, and login redirects back to factory defaults?">
                                    <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                                    <input type="hidden" name="sywat_roles_action" value="reset_role_defaults">
                                    <button type="submit" class="sywat-btn sywat-btn-secondary sywat-btn-icon-reset">Reset to Defaults</button>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Role Picker Bar -->
                    <div class="sywat-table-header-bar">
                        <div class="sywat-field-group">
                            <label for="sywat_role_picker_select"><strong>Select Role to Edit</strong></label>
                            <select id="sywat_role_picker_select" data-sywat-action="switch-selected-role" aria-label="Select Role to Edit">
                                <?php foreach ( $roles as $r_slug => $r_info ) : ?>
                                    <?php $u_count = intval( $r_info['user_count'] ); ?>
                                    <option value="<?php echo esc_attr( $r_slug ); ?>" <?php selected( $selected_role, $r_slug ); ?>>
                                        <?php echo esc_html( $r_info['name'] . ' (' . $u_count . ' ' . ( $u_count === 1 ? 'user' : 'users' ) . ')' ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php if ( ! $is_admin_role ) : ?>
                            <div class="sywat-table-header-controls">
                                <div class="sywat-table-header-actions">
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="single-role-check-all" data-target-scope="sywat_single_role_caps_section">Select All Permissions</button>
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="single-role-uncheck-all" data-target-scope="sywat_single_role_caps_section">Clear All</button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ( $is_admin_role ) : ?>
                        <div class="sywat-alert sywat-alert-info sywat-mt-3">
                            🔒 <strong>Administrator Lockout Protection:</strong> All feature permissions and SYWAT top-bar links remain permanently enabled for Administrators. You can still customize the post-login landing page below.
                        </div>
                    <?php endif; ?>

                    <form method="post" action="<?php echo esc_url( $save_url ); ?>" id="sywat_single_role_profile_form">
                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                        <input type="hidden" name="sywat_roles_action" value="save_single_role_profile">
                        <input type="hidden" name="target_role_slug" value="<?php echo esc_attr( $selected_role ); ?>">

                        <!-- Section 1: Post-Login Landing Page -->
                        <div class="sywat-mt-3 sywat-mb-4">
                            <div class="sywat-form-grid-2">
                                <div class="sywat-field-group">
                                    <label for="sywat_single_role_redirect"><strong>🚪 Post-Login Landing Page</strong></label>
                                    <select id="sywat_single_role_redirect" name="role_redirect">
                                        <?php foreach ( $redirect_options as $dest_key => $dest_label ) : ?>
                                            <option value="<?php echo esc_attr( $dest_key ); ?>" <?php selected( $cur_redirect, $dest_key ); ?>>
                                                <?php echo esc_html( $dest_label ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="sywat-label-subtext">Where users with the <strong><?php echo esc_html( $cur_role_name ); ?></strong> role land immediately after signing in.</div>
                                </div>
                            </div>
                        </div>

                        <hr class="sywat-hr-divider">

                        <!-- Section 2: Feature Permissions (2-Column Grouped Checklist) -->
                        <div id="sywat_single_role_caps_section" class="sywat-mt-3">
                            <h3>🛡️ Feature Permissions</h3>
                            <?php foreach ( $cap_registry as $group_key => $group_data ) : ?>
                                <div class="sywat-mt-3 sywat-mb-3">
                                    <div class="sywat-mb-2"><strong><?php echo esc_html( $group_data['label'] ); ?></strong></div>
                                    <div class="sywat-form-grid-2">
                                        <?php foreach ( $group_data['caps'] as $cap_key => $cap_meta ) : ?>
                                            <?php $is_checked = $is_admin_role || ! empty( $caps_matrix[ $selected_role ][ $cap_key ] ); ?>
                                            <label class="sywat-checkbox-label">
                                                <input
                                                    type="checkbox"
                                                    name="role_caps[<?php echo esc_attr( $cap_key ); ?>]"
                                                    value="1"
                                                    <?php checked( $is_checked, true ); ?>
                                                    <?php disabled( $is_admin_role, true ); ?>
                                                >
                                                <span>
                                                    <strong><?php echo esc_html( $cap_meta['label'] ); ?></strong>
                                                    <div class="sywat-label-subtext"><?php echo esc_html( $cap_meta['description'] ); ?></div>
                                                </span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <hr class="sywat-hr-divider sywat-mt-4">

                        <!-- Section 3: SYWAT Top-Bar Menu Visibility (2-Column Grouped Checklist) -->
                        <div id="sywat_single_role_menus_section" class="sywat-mt-3">
                            <div class="sywat-table-header-bar">
                                <div>
                                    <h3>🧭 SYWAT Top-Bar Menu Links</h3>
                                    <div class="sywat-label-subtext">Choose which links appear in the TFAA top navigation bar for this role. Parent dropdowns auto-hide when no child links are checked.</div>
                                </div>
                                <?php if ( ! $is_admin_role ) : ?>
                                    <div class="sywat-table-header-controls">
                                        <div class="sywat-table-header-actions">
                                            <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="single-role-check-all" data-target-scope="sywat_single_role_menus_section">Select All Menus</button>
                                            <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="single-role-uncheck-all" data-target-scope="sywat_single_role_menus_section">Clear All</button>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <?php foreach ( $menu_registry as $group_key => $group_data ) : ?>
                                <div class="sywat-mt-3 sywat-mb-3">
                                    <div class="sywat-mb-2"><strong><?php echo esc_html( $group_data['label'] ); ?></strong></div>
                                    <div class="sywat-form-grid-2">
                                        <?php foreach ( $group_data['items'] as $menu_key => $menu_meta ) : ?>
                                            <?php $is_checked = $is_admin_role || ! empty( $menus_matrix[ $selected_role ][ $menu_key ] ); ?>
                                            <label class="sywat-checkbox-label">
                                                <input
                                                    type="checkbox"
                                                    name="role_menus[<?php echo esc_attr( $menu_key ); ?>]"
                                                    value="1"
                                                    <?php checked( $is_checked, true ); ?>
                                                    <?php disabled( $is_admin_role, true ); ?>
                                                >
                                                <span>
                                                    <strong><?php echo esc_html( $menu_meta['label'] ); ?></strong>
                                                    <div class="sywat-label-subtext"><?php echo esc_html( $menu_meta['description'] ); ?></div>
                                                </span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="sywat-table-header-actions sywat-mt-4">
                            <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-save">
                                Save <?php echo esc_html( $cur_role_name ); ?> Settings
                            </button>
                        </div>
                    </form>
                </div>

            <?php else : ?>
                <!-- TAB 3: WORDPRESS SITE NAVIGATION MENUS -->
                <div class="sywat-card no-print">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>🌐 WordPress Site Navigation Menus</h2>
                            <div class="sywat-subtitle">Check <strong>Restrict</strong> on any WordPress header menu item (under Appearance &rarr; Menus) to limit it to selected roles. Unchecked items remain visible to everyone.</div>
                        </div>
                    </div>

                    <form method="post" action="<?php echo esc_url( $tab_url_wp_menus ); ?>" id="sywat_wp_nav_menus_form">
                        <?php wp_nonce_field( 'sywat_roles_action', 'sywat_roles_nonce' ); ?>
                        <input type="hidden" name="sywat_roles_action" value="save_wp_nav_menus">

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
                            <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-save">Save WordPress Menu Visibility</button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
