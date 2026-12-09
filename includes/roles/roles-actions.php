<?php
/**
 * Sub-Module: Roles & Permissions Manager — Action Handlers
 * Path: includes/roles/roles-actions.php
 * Description: Nonce-verified POST action processor for [sywat_manage_roles]. Handles unified single-role profile saves (saving feature capabilities and post-login redirect while automatically deriving matching SYWAT top-bar menu visibility via sywat_roles_derive_menus_from_caps), custom role creation with optional permission cloning and private-page read access, custom role deletion with assigned-user protection, and factory default resets—persisting exclusively to the canonical sywat_role_permissions option (autoload = false) and flushing runtime permission caches immediately.
 * Compliance: Pure action layer — zero visual HTML layout templates, zero output at include time, strict capability & nonce verification, autoload = false on all option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_roles_handle_post_actions' ) ) {
    /**
     * Process POST actions submitted from the Roles & Permissions Manager portal.
     *
     * @return string Standardized SYWAT alert notice HTML or empty string.
     */
    function sywat_roles_handle_post_actions() {
        if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
            return '';
        }

        if ( empty( $_POST['sywat_roles_action'] ) ) {
            return '';
        }

        if ( ! is_user_logged_in() || ! function_exists( 'sywat_can_manage_roles' ) || ! sywat_can_manage_roles() ) {
            return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Access denied. Roles &amp; Permissions management access is required.</div>';
        }

        if ( ! isset( $_POST['sywat_roles_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_roles_nonce'] ) ), 'sywat_roles_action' ) ) {
            return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Security token expired. Please refresh the page and try again.</div>';
        }

        $action        = sanitize_key( wp_unslash( $_POST['sywat_roles_action'] ) );
        $managed_roles = function_exists( 'sywat_roles_get_managed_roles' ) ? sywat_roles_get_managed_roles() : array();
        $cap_registry  = function_exists( 'sywat_roles_get_capability_registry' ) ? sywat_roles_get_capability_registry() : array();
        $redirect_opts = function_exists( 'sywat_roles_get_redirect_options' ) ? sywat_roles_get_redirect_options() : array();
        $matrix        = function_exists( 'sywat_roles_get_matrix' ) ? sywat_roles_get_matrix() : array();

        if ( ! is_array( $matrix ) ) {
            $matrix = array();
        }
        if ( ! isset( $matrix['capabilities'] ) || ! is_array( $matrix['capabilities'] ) ) {
            $matrix['capabilities'] = array();
        }
        if ( ! isset( $matrix['menus'] ) || ! is_array( $matrix['menus'] ) ) {
            $matrix['menus'] = array();
        }
        if ( ! isset( $matrix['login_redirects'] ) || ! is_array( $matrix['login_redirects'] ) ) {
            $matrix['login_redirects'] = array();
        }
        // Public WordPress site menus are identical for all visitors
        $matrix['wp_nav_menus'] = array();

        $persist_matrix = function( $payload ) {
            if ( function_exists( 'sywat_roles_save_matrix' ) ) {
                sywat_roles_save_matrix( $payload );
                return;
            }
            update_option( 'sywat_role_permissions', $payload, false );
            wp_cache_delete( 'sywat_role_permissions', 'options' );
            if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
                sywat_flush_role_permissions_cache();
            }
        };

        // 1. SAVE SINGLE ROLE PROFILE (Capabilities + Auto-Derived Top-Bar Menus + Login Redirect)
        if ( $action === 'save_single_role_profile' ) {
            $role_slug = isset( $_POST['target_role_slug'] ) ? sanitize_key( wp_unslash( $_POST['target_role_slug'] ) ) : '';

            if ( $role_slug === '' || ! isset( $managed_roles[ $role_slug ] ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Selected role could not be found.</div>';
            }

            $role_info = $managed_roles[ $role_slug ];

            // Save Post-Login Redirect (allowed for all roles, including Administrator)
            $posted_redirect                         = isset( $_POST['role_redirect'] ) ? sanitize_key( wp_unslash( $_POST['role_redirect'] ) ) : 'home';
            $matrix['login_redirects'][ $role_slug ] = isset( $redirect_opts[ $posted_redirect ] ) ? $posted_redirect : 'home';

            // Administrator retains permanent lockout protection on capabilities & top-bar menus
            if ( empty( $role_info['is_admin'] ) ) {
                $posted_caps = isset( $_POST['role_caps'] ) && is_array( $_POST['role_caps'] ) ? wp_unslash( $_POST['role_caps'] ) : array();
                $role_caps   = array();

                foreach ( $cap_registry as $group_data ) {
                    if ( empty( $group_data['caps'] ) || ! is_array( $group_data['caps'] ) ) {
                        continue;
                    }
                    foreach ( array_keys( $group_data['caps'] ) as $cap_key ) {
                        $role_caps[ $cap_key ] = ! empty( $posted_caps[ $cap_key ] ) ? 1 : 0;
                    }
                }

                $matrix['capabilities'][ $role_slug ] = $role_caps;
                $matrix['menus'][ $role_slug ]        = function_exists( 'sywat_roles_derive_menus_from_caps' )
                    ? sywat_roles_derive_menus_from_caps( $role_caps )
                    : array();
            }

            $persist_matrix( $matrix );

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Saved permissions and login landing page for <strong>' . esc_html( $role_info['name'] ) . '</strong>. Top-bar links were updated automatically.</div>';
        }

        // 2. CREATE CUSTOM ROLE
        if ( $action === 'create_custom_role' ) {
            $display_name = isset( $_POST['custom_role_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['custom_role_name'] ) ) ) : '';
            $raw_slug     = isset( $_POST['custom_role_slug'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['custom_role_slug'] ) ) ) : '';
            $clone_from   = isset( $_POST['clone_from_role'] ) ? sanitize_key( wp_unslash( $_POST['clone_from_role'] ) ) : '';

            if ( $display_name === '' ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Please enter a Role Display Name.</div>';
            }

            $slug = ( $raw_slug !== '' )
                ? sanitize_key( str_replace( array( ' ', '-' ), '_', strtolower( $raw_slug ) ) )
                : sanitize_key( 'sywat_' . str_replace( array( ' ', '-' ), '_', strtolower( $display_name ) ) );

            if ( $slug === '' || $slug === 'sywat_' ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Please provide a valid role name or slug using letters and numbers.</div>';
            }

            if ( get_role( $slug ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">A WordPress role with slug <code>' . esc_html( $slug ) . '</code> already exists.</div>';
            }

            add_role(
                $slug,
                $display_name,
                array(
                    'read'               => true,
                    'read_private_pages' => true,
                )
            );

            $custom_registry          = get_option( 'sywat_custom_roles_registry', array() );
            $custom_registry          = is_array( $custom_registry ) ? $custom_registry : array();
            $custom_registry[ $slug ] = $display_name;
            update_option( 'sywat_custom_roles_registry', $custom_registry, false );

            // Seed permissions from cloned role or minimal member defaults
            if ( $clone_from !== '' && isset( $matrix['capabilities'][ $clone_from ] ) ) {
                $seeded_caps = $matrix['capabilities'][ $clone_from ];
            } else {
                $seeded_caps = isset( $matrix['capabilities']['tfaa_member'] ) ? $matrix['capabilities']['tfaa_member'] : array();
            }

            $matrix['capabilities'][ $slug ] = $seeded_caps;
            $matrix['menus'][ $slug ]        = function_exists( 'sywat_roles_derive_menus_from_caps' )
                ? sywat_roles_derive_menus_from_caps( $seeded_caps )
                : array();

            if ( $clone_from !== '' && isset( $matrix['login_redirects'][ $clone_from ] ) ) {
                $matrix['login_redirects'][ $slug ] = $matrix['login_redirects'][ $clone_from ];
            } else {
                $matrix['login_redirects'][ $slug ] = 'home';
            }

            $persist_matrix( $matrix );

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Custom role <strong>' . esc_html( $display_name ) . '</strong> (<code>' . esc_html( $slug ) . '</code>) created successfully.</div>';
        }

        // 3. DELETE CUSTOM ROLE
        if ( $action === 'delete_custom_role' ) {
            $target_slug = isset( $_POST['target_role_slug'] ) ? sanitize_key( wp_unslash( $_POST['target_role_slug'] ) ) : '';

            if ( $target_slug === '' || ! isset( $managed_roles[ $target_slug ] ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Role not found.</div>';
            }

            if ( ! empty( $managed_roles[ $target_slug ]['is_protected'] ) ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Built-in roles are protected and cannot be deleted.</div>';
            }

            if ( intval( $managed_roles[ $target_slug ]['user_count'] ) > 0 ) {
                return '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Cannot delete this role while users are still assigned to it. Reassign those users first.</div>';
            }

            $role_label = $managed_roles[ $target_slug ]['name'];
            remove_role( $target_slug );

            $custom_registry = get_option( 'sywat_custom_roles_registry', array() );
            if ( is_array( $custom_registry ) && isset( $custom_registry[ $target_slug ] ) ) {
                unset( $custom_registry[ $target_slug ] );
                update_option( 'sywat_custom_roles_registry', $custom_registry, false );
            }

            unset( $matrix['capabilities'][ $target_slug ] );
            unset( $matrix['menus'][ $target_slug ] );
            unset( $matrix['login_redirects'][ $target_slug ] );

            $persist_matrix( $matrix );

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Custom role <strong>' . esc_html( $role_label ) . '</strong> deleted successfully.</div>';
        }

        // 4. RESET TO FACTORY DEFAULTS
        if ( $action === 'reset_role_defaults' ) {
            $defaults = function_exists( 'sywat_roles_get_factory_defaults' ) ? sywat_roles_get_factory_defaults() : array();

            $persist_matrix( $defaults );

            return '<div id="sywat-notice" class="sywat-alert sywat-alert-success">All role permissions and login landing pages have been reset to factory defaults.</div>';
        }

        return '';
    }
}
