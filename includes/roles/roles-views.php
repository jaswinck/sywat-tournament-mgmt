<?php
/**
 * Sub-Module: Roles & Permissions Manager — Portal Views
 * Path: includes/roles/roles-views.php
 * Description: Pure view renderer for the [sywat_manage_roles] portal with two streamlined card-docked tabs: (1) Create / Manage Roles (default tab with high-contrast SVG '+' icon, custom role creation with permission cloning, quick Edit Permissions jump links, and protected role deletion), and (2) Role Permissions (single-role Pick-a-Role editor with Post-Login Landing Page, plain-English 2-column everyday feature permissions, a collapsed drawer for Advanced Settings & Temporary Cutover Tools, and a right-aligned Cancel + Save action bar; SYWAT top-bar menu links are automatically derived from checked permissions on save).
 * Compliance: Pure view layer — zero output at include time, zero direct DB/option queries, zero inline style attributes, zero inline JS event handlers (all client actions delegated via data-sywat-action to sywat-roles.js), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.3.1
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
        $redirect_options = isset( $data['redirect_options'] ) && is_array( $data['redirect_options'] ) ? $data['redirect_options'] : array();
        $matrix           = isset( $data['matrix'] ) && is_array( $data['matrix'] ) ? $data['matrix'] : array();
        $page_url         = ! empty( $data['page_url'] ) ? $data['page_url'] : '';

        $caps_matrix      = isset( $matrix['capabilities'] ) && is_array( $matrix['capabilities'] ) ? $matrix['capabilities'] : array();
        $redirects_matrix = isset( $matrix['login_redirects'] ) && is_array( $matrix['login_redirects'] ) ? $matrix['login_redirects'] : array();

        // Tab routing: default to 'roles' (Create / Manage Roles)
        $active_tab = isset( $_REQUEST['roles_tab'] ) ? sanitize_key( wp_unslash( $_REQUEST['roles_tab'] ) ) : 'roles';
        if ( in_array( $active_tab, array( 'capabilities', 'menus', 'redirects', 'settings' ), true ) ) {
            $active_tab = 'permissions';
        }
        if ( ! in_array( $active_tab, array( 'roles', 'permissions' ), true ) ) {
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

        // Split capability groups into everyday (visible) vs. advanced/temporary (collapsed drawer)
        $everyday_groups = array();
        $advanced_groups = array();
        foreach ( $cap_registry as $group_key => $group_data ) {
            if ( ! empty( $group_data['advanced'] ) ) {
                $advanced_groups[ $group_key ] = $group_data;
            } else {
                $everyday_groups[ $group_key ] = $group_data;
            }
        }

        ob_start();
        ?>
        <div class="sywat-wrap" id="sywat_roles_manager_app" data-permissions-base-url="<?php echo esc_url( $tab_url_permissions ); ?>">
            <div class="no-print"><?php echo $notice; ?></div>

            <!-- Card-Docked Navigation Tabs (2 Clean Tabs) -->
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

                        <div class="sywat-table-header-bar sywat-mt-3">
                            <div></div>
                            <div class="sywat-table-header-controls">
                                <div class="sywat-table-header-actions">
                                    <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-add">Create Custom Role</button>
                                </div>
                            </div>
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

            <?php else : ?>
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
                            <div class="sywat-subtitle">Pick a role below to choose what they can do and where they land after signing in. Top-bar menu links update automatically to match.</div>
                        </div>

                        <div class="sywat-table-header-controls">
                            <div class="sywat-table-header-actions">
                                <form method="post" action="<?php echo esc_url( $save_url ); ?>" data-sywat-confirm="Reset all role permissions and login landing pages back to factory defaults?">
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
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="single-role-check-all" data-target-scope="sywat_single_role_caps_section">Select All</button>
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm" data-sywat-action="single-role-uncheck-all" data-target-scope="sywat_single_role_caps_section">Clear All</button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ( $is_admin_role ) : ?>
                        <div class="sywat-alert sywat-alert-info sywat-mt-3">
                            🔒 <strong>Administrator Lockout Protection:</strong> All permissions remain permanently enabled for Administrators. You can still choose their post-login landing page below.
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
                                    <div class="sywat-label-subtext">Where users with the <strong><?php echo esc_html( $cur_role_name ); ?></strong> role land right after signing in.</div>
                                </div>
                            </div>
                        </div>

                        <hr class="sywat-hr-divider">

                        <!-- Section 2: Everyday Feature Permissions -->
                        <div id="sywat_single_role_caps_section" class="sywat-mt-3">
                            <?php foreach ( $everyday_groups as $group_key => $group_data ) : ?>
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

                            <?php if ( ! empty( $advanced_groups ) ) : ?>
                                <hr class="sywat-hr-divider sywat-mt-4">

                                <!-- Collapsed Drawer: Advanced Settings & Temporary Cutover Tools -->
                                <details class="sywat-mt-3 sywat-mb-3">
                                    <summary><strong>⚙️ Advanced Settings &amp; Temporary Cutover Tools</strong> <span class="sywat-label-subtext">(Click to expand — rare admin settings and temporary migration tools)</span></summary>
                                    <div class="sywat-mt-3">
                                        <?php foreach ( $advanced_groups as $group_key => $group_data ) : ?>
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
                                        <?php endforeach; ?>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </div>

                        <hr class="sywat-hr-divider sywat-mt-4">

                        <!-- Right-Aligned Footer Action Bar -->
                        <div class="sywat-table-header-bar sywat-mt-3">
                            <div></div>
                            <div class="sywat-table-header-controls">
                                <div class="sywat-table-header-actions">
                                    <a href="<?php echo esc_url( $tab_url_roles ); ?>" class="sywat-btn sywat-btn-secondary">Cancel</a>
                                    <button type="submit" class="sywat-btn sywat-btn-success sywat-btn-icon-save">
                                        Save <?php echo esc_html( $cur_role_name ); ?> Settings
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
