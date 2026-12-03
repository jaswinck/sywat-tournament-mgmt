<?php
/**
 * Sub-Module: Roles & Permissions Manager — POST Action Handlers
 * Path: includes/roles/roles-actions.php
 * Description: Nonce-verified and capability-guarded POST action router for saving role capability matrices, SYWAT top-bar and WordPress navigation menu visibility rules, per-role post-login redirects, custom role creation/deletion, and factory default resets.
 * Compliance: Pure action layer — zero output at include time, permanent administrator lockout protection, static cache flushing after mutations, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_roles_handle_post_actions' ) ) {
    /**
     * Master POST action handler for the Roles & Permissions Manager ([sywat_manage_roles]).
     *
     * @return string HTML alert notice markup (or empty string if no POST action executed).
     */
    function sywat_roles_handle_post_actions() {
        if ( $_SERVER['REQUEST_METHOD'] !== 'POST' || empty( $_POST['sywat_roles_action'] ) ) {
            return '';
        }

        if ( ! isset( $_POST['sywat_roles_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_roles_nonce'] ) ), 'sywat_roles_action' ) ) {
            return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Security token expired. Please refresh the page and try again.</div>';
        }

        if ( ! function_exists( 'sywat_can_manage_roles' ) || ! sywat_can_manage_roles() ) {
            return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Access denied. Roles &amp; Permissions management access is required.</div>';
        }

        $action = sanitize_key( wp_unslash( $_POST['sywat_roles_action'] ) );
        $matrix = function_exists( 'sywat_get_role_permissions_matrix' )
            ? sywat_get_role_permissions_matrix( true )
            : array(
                'capabilities'    => array(),
                'menus'           => array(),
                'wp_nav_menus'    => array(),
                'login_redirects' => array(),
            );

        $managed_roles = function_exists( 'sywat_roles_get_managed_roles' ) ? sywat_roles_get_managed_roles() : array();

        // 1. SAVE FEATURE CAPABILITIES MATRIX
        if ( $action === 'save_role_capabilities' ) {
            $cap_registry = function_exists( 'sywat_roles_get_capability_registry' ) ? sywat_roles_get_capability_registry() : array();
            $submitted    = isset( $_POST['role_caps'] ) && is_array( $_POST['role_caps'] ) ? wp_unslash( $_POST['role_caps'] ) : array();

            $new_caps = isset( $matrix['capabilities'] ) && is_array( $matrix['capabilities'] ) ? $matrix['capabilities'] : array();

            foreach ( $managed_roles as $role_slug => $role_info ) {
                $role_submitted = isset( $submitted[ $role_slug ] ) && is_array( $submitted[ $role_slug ] ) ? $submitted[ $role_slug ] : array();
                $new_caps[ $role_slug ] = array();

                foreach ( $cap_registry as $group ) {
                    if ( empty( $group['caps'] ) || ! is_array( $group['caps'] ) ) {
                        continue;
                    }
                    foreach ( array_keys( $group['caps'] ) as $cap_key ) {
                        if ( $role_slug === 'administrator' ) {
                            $new_caps[ $role_slug ][ $cap_key ] = true;
                        } else {
                            $new_caps[ $role_slug ][ $cap_key ] = ! empty( $role_submitted[ $cap_key ] );
                        }
                    }
                }
            }

            // Enforce permanent administrator lockout protection
            $new_caps['administrator']['manage_roles']        = true;
            $new_caps['administrator']['assign_member_roles'] = true;

            $matrix['capabilities'] = $new_caps;
            update_option( 'sywat_role_permissions', $matrix );

            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">✅ <strong>Feature Permissions Saved!</strong> Updated role capabilities across all managed roles.</div>';
        }

        // 2. SAVE SYWAT TOP-BAR & WORDPRESS NAV MENU VISIBILITY RULES
        if ( $action === 'save_role_menus' ) {
            $menu_registry = function_exists( 'sywat_roles_get_menu_registry' ) ? sywat_roles_get_menu_registry() : array();
            $submitted_top = isset( $_POST['role_menus'] ) && is_array( $_POST['role_menus'] ) ? wp_unslash( $_POST['role_menus'] ) : array();

            $new_menus = isset( $matrix['menus'] ) && is_array( $matrix['menus'] ) ? $matrix['menus'] : array();

            foreach ( $managed_roles as $role_slug => $role_info ) {
                $role_submitted = isset( $submitted_top[ $role_slug ] ) && is_array( $submitted_top[ $role_slug ] ) ? $submitted_top[ $role_slug ] : array();
                $new_menus[ $role_slug ] = array();

                foreach ( $menu_registry as $group ) {
                    if ( empty( $group['items'] ) || ! is_array( $group['items'] ) ) {
                        continue;
                    }
                    foreach ( array_keys( $group['items'] ) as $menu_key ) {
                        if ( $role_slug === 'administrator' ) {
                            $new_menus[ $role_slug ][ $menu_key ] = true;
                        } else {
                            $new_menus[ $role_slug ][ $menu_key ] = ! empty( $role_submitted[ $menu_key ] );
                        }
                    }
                }
            }

            // Enforce permanent administrator access to Roles & Permissions menu item
            $new_menus['administrator']['admin_roles'] = true;

            // Process WordPress Navigation Menu item rules (optional Theme Mode / Divi header menus)
            $wp_nav_menus     = function_exists( 'sywat_roles_get_wp_nav_menus_data' ) ? sywat_roles_get_wp_nav_menus_data() : array();
            $submitted_wp_nav = isset( $_POST['wp_nav_rules'] ) && is_array( $_POST['wp_nav_rules'] ) ? wp_unslash( $_POST['wp_nav_rules'] ) : array();
            $submitted_active = isset( $_POST['wp_nav_restricted'] ) && is_array( $_POST['wp_nav_restricted'] ) ? wp_unslash( $_POST['wp_nav_restricted'] ) : array();
            $valid_nav_roles  = array_merge( array( 'guest' ), array_keys( $managed_roles ) );

            $new_wp_nav = array();
            foreach ( $wp_nav_menus as $nav_menu ) {
                if ( empty( $nav_menu['items'] ) || ! is_array( $nav_menu['items'] ) ) {
                    continue;
                }
                foreach ( $nav_menu['items'] as $item ) {
                    $item_id = (string) $item['id'];
                    // Only store restriction rule if the admin checked "Restrict" for this WP nav item
                    if ( empty( $submitted_active[ $item_id ] ) ) {
                        continue;
                    }
                    $allowed_for_item = array( 'administrator' );
                    if ( isset( $submitted_wp_nav[ $item_id ] ) && is_array( $submitted_wp_nav[ $item_id ] ) ) {
                        foreach ( array_keys( $submitted_wp_nav[ $item_id ] ) as $r_slug ) {
                            $clean_r = sanitize_key( $r_slug );
                            if ( in_array( $clean_r, $valid_nav_roles, true ) && ! in_array( $clean_r, $allowed_for_item, true ) ) {
                                $allowed_for_item[] = $clean_r;
                            }
                        }
                    }
                    $new_wp_nav[ $item_id ] = $allowed_for_item;
                }
            }

            $matrix['menus']        = $new_menus;
            $matrix['wp_nav_menus'] = $new_wp_nav;
            update_option( 'sywat_role_permissions', $matrix );

            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">✅ <strong>Menu &amp; Navigation Visibility Saved!</strong> Updated SYWAT top-bar and WordPress menu rules.</div>';
        }

        // 3. SAVE PER-ROLE POST-LOGIN REDIRECT DESTINATIONS
        if ( $action === 'save_login_redirects' ) {
            $redirect_options = function_exists( 'sywat_roles_get_login_redirect_options' ) ? sywat_roles_get_login_redirect_options() : array();
            $submitted        = isset( $_POST['role_redirects'] ) && is_array( $_POST['role_redirects'] ) ? wp_unslash( $_POST['role_redirects'] ) : array();

            $new_redirects = isset( $matrix['login_redirects'] ) && is_array( $matrix['login_redirects'] ) ? $matrix['login_redirects'] : array();

            foreach ( array_keys( $managed_roles ) as $role_slug ) {
                if ( isset( $submitted[ $role_slug ] ) ) {
                    $dest = sanitize_key( $submitted[ $role_slug ] );
                    if ( isset( $redirect_options[ $dest ] ) ) {
                        $new_redirects[ $role_slug ] = $dest;
                    }
                }
            }

            $matrix['login_redirects'] = $new_redirects;
            update_option( 'sywat_role_permissions', $matrix );

            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">✅ <strong>Login Landing Pages Saved!</strong> Updated post-login redirect destinations for all roles.</div>';
        }

        // 4. CREATE CUSTOM WORDPRESS ROLE
        if ( $action === 'create_custom_role' ) {
            $role_name  = isset( $_POST['custom_role_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['custom_role_name'] ) ) ) : '';
            $raw_slug   = isset( $_POST['custom_role_slug'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['custom_role_slug'] ) ) ) : '';
            $clone_from = isset( $_POST['clone_from_role'] ) ? sanitize_key( wp_unslash( $_POST['clone_from_role'] ) ) : '';

            if ( $role_name === '' ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ Please enter a display name for the new role.</div>';
            }

            $slug_base = ( $raw_slug !== '' ) ? $raw_slug : $role_name;
            $role_slug = sanitize_key( str_replace( array( ' ', '-' ), '_', strtolower( $slug_base ) ) );

            if ( $role_slug === '' ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ Could not generate a valid role slug. Please use letters and numbers.</div>';
            }

            if ( strpos( $role_slug, 'sywat_' ) !== 0 && strpos( $role_slug, 'tfaa_' ) !== 0 ) {
                $role_slug = 'sywat_' . $role_slug;
            }

            if ( null !== get_role( $role_slug ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ A role with slug <code>' . esc_html( $role_slug ) . '</code> already exists.</div>';
            }

            $created = add_role(
                $role_slug,
                $role_name,
                array(
                    'read'               => true,
                    'read_private_pages' => true,
                )
            );

            if ( null === $created ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ Failed to register custom role in WordPress.</div>';
            }

            // Initialize permissions & menus (either cloned from selected role or minimal defaults)
            if ( $clone_from !== '' && isset( $matrix['capabilities'][ $clone_from ] ) && is_array( $matrix['capabilities'][ $clone_from ] ) ) {
                $matrix['capabilities'][ $role_slug ] = $matrix['capabilities'][ $clone_from ];
                // Never auto-clone administrator-only manage_roles unless explicitly toggled later
                $matrix['capabilities'][ $role_slug ]['manage_roles'] = false;
            } else {
                $matrix['capabilities'][ $role_slug ] = array( 'view_members' => true );
            }

            if ( $clone_from !== '' && isset( $matrix['menus'][ $clone_from ] ) && is_array( $matrix['menus'][ $clone_from ] ) ) {
                $matrix['menus'][ $role_slug ] = $matrix['menus'][ $clone_from ];
                $matrix['menus'][ $role_slug ]['admin_roles'] = false;
            } else {
                $matrix['menus'][ $role_slug ] = array(
                    'tourn_schedule'         => true,
                    'tourn_results'          => true,
                    'shops_public_directory' => true,
                );
            }

            $matrix['login_redirects'][ $role_slug ] = ( $clone_from !== '' && ! empty( $matrix['login_redirects'][ $clone_from ] ) )
                ? $matrix['login_redirects'][ $clone_from ]
                : 'home';

            update_option( 'sywat_role_permissions', $matrix );

            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">✅ <strong>Custom Role Created!</strong> Added <strong>' . esc_html( $role_name ) . '</strong> (<code>' . esc_html( $role_slug ) . '</code>). Configure its permissions in the matrix tabs.</div>';
        }

        // 5. DELETE CUSTOM WORDPRESS ROLE
        if ( $action === 'delete_custom_role' ) {
            $target_slug = isset( $_POST['target_role_slug'] ) ? sanitize_key( wp_unslash( $_POST['target_role_slug'] ) ) : '';
            $protected   = function_exists( 'sywat_roles_get_protected_slugs' ) ? sywat_roles_get_protected_slugs() : array( 'administrator' );

            if ( $target_slug === '' || in_array( $target_slug, $protected, true ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ Built-in organizational roles cannot be deleted.</div>';
            }

            if ( null === get_role( $target_slug ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ The specified role does not exist.</div>';
            }

            $assigned_users = get_users( array(
                'role'   => $target_slug,
                'fields' => 'ID',
                'number' => 1,
            ) );

            if ( ! empty( $assigned_users ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">⚠️ Cannot delete role <code>' . esc_html( $target_slug ) . '</code> because one or more members are still assigned to it. Reassign those members in Member Directory first.</div>';
            }

            remove_role( $target_slug );

            unset( $matrix['capabilities'][ $target_slug ] );
            unset( $matrix['menus'][ $target_slug ] );
            unset( $matrix['login_redirects'][ $target_slug ] );

            if ( ! empty( $matrix['wp_nav_menus'] ) && is_array( $matrix['wp_nav_menus'] ) ) {
                foreach ( $matrix['wp_nav_menus'] as $item_id => $allowed_arr ) {
                    if ( is_array( $allowed_arr ) ) {
                        $matrix['wp_nav_menus'][ $item_id ] = array_values( array_diff( $allowed_arr, array( $target_slug ) ) );
                    }
                }
            }

            update_option( 'sywat_role_permissions', $matrix );

            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">🗑️ <strong>Custom Role Deleted!</strong> Removed <code>' . esc_html( $target_slug ) . '</code> from WordPress and cleaned up permission rules.</div>';
        }

        // 6. RESET MATRIX TO FACTORY DEFAULTS
        if ( $action === 'reset_role_defaults' ) {
            $defaults = function_exists( 'sywat_get_default_role_permissions' ) ? sywat_get_default_role_permissions() : array();
            update_option( 'sywat_role_permissions', $defaults );

            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">🔄 <strong>Defaults Restored!</strong> All role permissions, menu visibility rules, and login redirects have been reset to factory defaults.</div>';
        }

        return '';
    }
}
