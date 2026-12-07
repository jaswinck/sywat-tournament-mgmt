<?php
/**
 * Sub-Module: Central Roles & Permissions Management
 * Path: includes/core/class-sywat-permissions.php
 * Description: Registers clean TFAA & Shop roles automatically and provides a database-backed, static-cached central capability, menu visibility, WordPress nav menu filtering, and post-login redirect engine (sywat_role_permissions) with 100% backward-compatible sywat_can_*() wrappers (including granular create_import_tournaments gating) and permanent administrator lockout protection.
 * Compliance: Pure core permissions layer — zero output at include time, zero inline styles, O(1) static-cached lookups, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 4.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Register clean, essential organizational roles safely in WordPress.
 * Grants read and private page access without elevating roles to WP site administrators.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_register_custom_roles' ) ) {
    function sywat_register_custom_roles() {
        $roles_definition = array(
            // Multi-Shop Roles
            'sywat_shop_manager'         => 'Shop Manager',
            'sywat_shop_user'            => 'Shop User',

            // Executive Board Roles
            'tfaa_president'             => 'President',
            'tfaa_vice_president'        => 'Vice-President',
            'tfaa_treasurer'             => 'Treasurer',
            'tfaa_secretary'             => 'Secretary',
            'tfaa_tournament_director'   => 'Tournament Director',
            'tfaa_social_media_director' => 'Social Media Director',
            'tfaa_webmaster'             => 'Webmaster',
            'tfaa_field_governor'        => 'Field Governor',

            // General Membership
            'tfaa_member'                => 'Member',
        );

        global $wp_roles;
        if ( ! isset( $wp_roles ) ) {
            $wp_roles = new WP_Roles();
        }

        $needs_db_update = false;

        foreach ( $roles_definition as $slug => $display_name ) {
            $caps = array(
                'read'               => true,
                'read_private_pages' => true,
            );

            if ( null === get_role( $slug ) ) {
                add_role( $slug, $display_name, $caps );
            } else {
                if ( isset( $wp_roles->roles[ $slug ] ) ) {
                    if ( $wp_roles->roles[ $slug ]['name'] !== $display_name ) {
                        $wp_roles->roles[ $slug ]['name'] = $display_name;
                        $wp_roles->role_names[ $slug ]     = $display_name;
                        $needs_db_update = true;
                    }
                    if ( empty( $wp_roles->roles[ $slug ]['capabilities']['read_private_pages'] ) ) {
                        $wp_roles->roles[ $slug ]['capabilities']['read_private_pages'] = true;
                        $needs_db_update = true;
                    }
                }
            }
        }

        if ( $needs_db_update ) {
            update_option( $wp_roles->role_key, $wp_roles->roles );
        }
    }
}
add_action( 'init', 'sywat_register_custom_roles' );

/**
 * Utility: Returns array of official organizational role slugs.
 *
 * @return array List of custom organizational role slugs.
 */
if ( ! function_exists( 'sywat_get_custom_roles_slugs' ) ) {
    function sywat_get_custom_roles_slugs() {
        return array(
            'tfaa_member',
            'tfaa_president',
            'tfaa_vice_president',
            'tfaa_treasurer',
            'tfaa_secretary',
            'tfaa_tournament_director',
            'tfaa_social_media_director',
            'tfaa_webmaster',
            'tfaa_field_governor',
            'sywat_shop_manager',
            'sywat_shop_user',
        );
    }
}

/**
 * Utility: Master list of official TFAA Board Positions (for checkboxes / dropdowns).
 *
 * @return array Associative array of board position slug => display label.
 */
if ( ! function_exists( 'sywat_get_tfaa_board_positions_list' ) ) {
    function sywat_get_tfaa_board_positions_list() {
        return array(
            'president'             => 'President',
            'vice_president'        => 'Vice-President',
            'treasurer'             => 'Treasurer',
            'secretary'             => 'Secretary',
            'tournament_director'   => 'Tournament Director',
            'social_media_director' => 'Social Media Director',
            'governor_d1'           => 'Field Governor - District 1',
            'governor_d2'           => 'Field Governor - District 2',
            'governor_d3'           => 'Field Governor - District 3',
            'governor_d4'           => 'Field Governor - District 4',
            'governor_d5'           => 'Field Governor - District 5',
            'governor_d6'           => 'Field Governor - District 6',
            'governor_d7'           => 'Field Governor - District 7',
            'webmaster'             => 'Webmaster',
        );
    }
}

/**
 * Utility: Fetch current or target WP_User object safely.
 *
 * @param int $user_id Optional target user ID (0 defaults to current user).
 * @return WP_User|false
 */
if ( ! function_exists( 'sywat_get_user_object' ) ) {
    function sywat_get_user_object( $user_id = 0 ) {
        if ( $user_id > 0 ) {
            return get_userdata( $user_id );
        }
        return wp_get_current_user();
    }
}

/**
 * Utility: Normalize role and board position slugs for uniform comparison.
 * Strips 'tfaa_' and 'sywat_' prefixes and maps district governor variants to 'field_governor'.
 *
 * @param string $slug Raw role or board position slug.
 * @return string      Normalized role token.
 */
if ( ! function_exists( 'sywat_normalize_role_slug' ) ) {
    function sywat_normalize_role_slug( $slug ) {
        $s = strtolower( trim( (string) $slug ) );
        $s = str_replace( array( 'tfaa_', 'sywat_' ), '', $s );
        if ( strpos( $s, 'governor' ) === 0 ) {
            return 'field_governor';
        }
        return $s;
    }
}

/**
 * Utility: Map a board position meta slug to its canonical WordPress role slug.
 *
 * @param string $pos_slug Raw board position slug.
 * @return string          Canonical role slug or empty string.
 */
if ( ! function_exists( 'sywat_map_board_position_to_role_slug' ) ) {
    function sywat_map_board_position_to_role_slug( $pos_slug ) {
        $norm = sywat_normalize_role_slug( $pos_slug );
        $map  = array(
            'president'             => 'tfaa_president',
            'vice_president'        => 'tfaa_vice_president',
            'treasurer'             => 'tfaa_treasurer',
            'secretary'             => 'tfaa_secretary',
            'tournament_director'   => 'tfaa_tournament_director',
            'social_media_director' => 'tfaa_social_media_director',
            'webmaster'             => 'tfaa_webmaster',
            'field_governor'        => 'tfaa_field_governor',
        );
        return isset( $map[ $norm ] ) ? $map[ $norm ] : '';
    }
}

/**
 * Default permission, menu visibility, and post-login redirect matrix.
 * Mirrors the exact legacy hardcoded rules so existing access is 100% preserved on first load.
 *
 * @return array{capabilities: array, menus: array, wp_nav_menus: array, login_redirects: array}
 */
if ( ! function_exists( 'sywat_get_default_role_permissions' ) ) {
    function sywat_get_default_role_permissions() {
        $all_board = array(
            'tfaa_president',
            'tfaa_vice_president',
            'tfaa_treasurer',
            'tfaa_secretary',
            'tfaa_tournament_director',
            'tfaa_social_media_director',
            'tfaa_webmaster',
            'tfaa_field_governor',
        );

        $global_admins = array(
            'administrator',
            'tfaa_president',
            'tfaa_vice_president',
            'tfaa_webmaster',
            'tfaa_tournament_director',
        );

        $all_caps = array(
            'view_all_shops',
            'view_volunteer_hub',
            'register_shooters',
            'checkin_archers',
            'manage_waitlists',
            'enter_scores',
            'lock_unlock_lines',
            'export_scores_csv',
            'quick_edit_results',
            'manage_tournaments',
            'create_import_tournaments',
            'sync_tfaa_scores',
            'manage_seasons',
            'push_standings',
            'manage_own_shop',
            'manage_all_shops',
            'manage_shooting_styles',
            'manage_pricing',
            'import_tfaa_history',
            'view_members',
            'create_edit_members',
            'assign_member_roles',
            'import_reset_members',
            'manage_board',
            'manage_roles',
        );

        $all_menus = array(
            'tourn_schedule',
            'tourn_results',
            'tourn_portal',
            'tourn_desk',
            'tourn_scores',
            'admin_members',
            'admin_shooting_styles',
            'admin_pricing',
            'admin_history_import',
            'admin_roles',
            'shops_my_profile',
            'shops_manage_all',
            'shops_public_directory',
        );

        $cap_grants = array(
            'view_all_shops'            => array_merge( $global_admins, array( 'tfaa_field_governor' ) ),
            'view_volunteer_hub'        => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user' ) ),
            'register_shooters'         => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager' ) ),
            'checkin_archers'           => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user' ) ),
            'manage_waitlists'          => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager' ) ),
            'enter_scores'              => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user' ) ),
            'lock_unlock_lines'         => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager' ) ),
            'export_scores_csv'         => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager' ) ),
            'quick_edit_results'        => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user' ) ),
            'manage_tournaments'        => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager' ) ),
            'create_import_tournaments' => $global_admins,
            'sync_tfaa_scores'          => $global_admins,
            'manage_seasons'            => $global_admins,
            'push_standings'            => $global_admins,
            'manage_own_shop'           => array_merge( $global_admins, array( 'tfaa_field_governor', 'sywat_shop_manager' ) ),
            'manage_all_shops'          => $global_admins,
            'manage_shooting_styles'    => $global_admins,
            'manage_pricing'            => $global_admins,
            'import_tfaa_history'       => $global_admins,
            'view_members'              => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user', 'tfaa_member' ) ),
            'create_edit_members'       => array_merge( $global_admins, array( 'tfaa_secretary' ) ),
            'assign_member_roles'       => array( 'administrator', 'tfaa_webmaster' ),
            'import_reset_members'      => array( 'administrator' ),
            'manage_board'              => array( 'administrator', 'tfaa_president', 'tfaa_vice_president', 'tfaa_webmaster' ),
            'manage_roles'              => array( 'administrator' ),
        );

        $menu_grants = array(
            'tourn_schedule'         => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user', 'tfaa_member' ) ),
            'tourn_results'          => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user', 'tfaa_member' ) ),
            'tourn_portal'           => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager' ) ),
            'tourn_desk'             => array( 'sywat_shop_user' ),
            'tourn_scores'           => array(),
            'admin_members'          => array_merge( $global_admins, array( 'tfaa_secretary' ) ),
            'admin_shooting_styles'  => $global_admins,
            'admin_pricing'          => $global_admins,
            'admin_history_import'   => $global_admins,
            'admin_roles'            => array( 'administrator' ),
            'shops_my_profile'       => array( 'sywat_shop_manager', 'tfaa_field_governor' ),
            'shops_manage_all'       => $global_admins,
            'shops_public_directory' => array_merge( array( 'administrator' ), $all_board, array( 'sywat_shop_manager', 'sywat_shop_user', 'tfaa_member' ) ),
        );

        $default_roles = array_merge( array( 'administrator' ), sywat_get_custom_roles_slugs() );

        $capabilities    = array();
        $menus           = array();
        $login_redirects = array();

        foreach ( $default_roles as $role_slug ) {
            $capabilities[ $role_slug ] = array();
            foreach ( $all_caps as $cap_key ) {
                $capabilities[ $role_slug ][ $cap_key ] = ( $role_slug === 'administrator' )
                    ? true
                    : in_array( $role_slug, $cap_grants[ $cap_key ], true );
            }

            $menus[ $role_slug ] = array();
            foreach ( $all_menus as $menu_key ) {
                $menus[ $role_slug ][ $menu_key ] = ( $role_slug === 'administrator' )
                    ? true
                    : in_array( $role_slug, $menu_grants[ $menu_key ], true );
            }

            if ( $role_slug === 'sywat_shop_user' ) {
                $login_redirects[ $role_slug ] = 'after_login_shop';
            } elseif ( $role_slug === 'tfaa_member' ) {
                $login_redirects[ $role_slug ] = 'home';
            } else {
                $login_redirects[ $role_slug ] = 'after_login_manager';
            }
        }

        return array(
            'capabilities'    => $capabilities,
            'menus'           => $menus,
            'wp_nav_menus'    => array(),
            'login_redirects' => $login_redirects,
        );
    }
}

/**
 * Retrieve the active role permissions matrix from wp_options with static per-request caching.
 * Auto-seeds from defaults on first load and enforces permanent administrator lockout protection.
 *
 * @param bool $force_refresh Force reload from wp_options (e.g. immediately after save).
 * @return array
 */
if ( ! function_exists( 'sywat_get_role_permissions_matrix' ) ) {
    function sywat_get_role_permissions_matrix( $force_refresh = false ) {
        static $cached = null;

        if ( ! $force_refresh && null !== $cached ) {
            return $cached;
        }

        $defaults = sywat_get_default_role_permissions();
        $saved    = get_option( 'sywat_role_permissions', null );

        if ( ! is_array( $saved ) || empty( $saved['capabilities'] ) ) {
            $cached = $defaults;
            return $cached;
        }

        $matrix = array(
            'capabilities'    => isset( $saved['capabilities'] ) && is_array( $saved['capabilities'] ) ? $saved['capabilities'] : $defaults['capabilities'],
            'menus'           => isset( $saved['menus'] ) && is_array( $saved['menus'] ) ? $saved['menus'] : $defaults['menus'],
            'wp_nav_menus'    => isset( $saved['wp_nav_menus'] ) && is_array( $saved['wp_nav_menus'] ) ? $saved['wp_nav_menus'] : array(),
            'login_redirects' => isset( $saved['login_redirects'] ) && is_array( $saved['login_redirects'] ) ? $saved['login_redirects'] : $defaults['login_redirects'],
        );

        // Permanent administrator lockout guard
        if ( ! isset( $matrix['capabilities']['administrator'] ) || ! is_array( $matrix['capabilities']['administrator'] ) ) {
            $matrix['capabilities']['administrator'] = array();
        }
        $matrix['capabilities']['administrator']['manage_roles']        = true;
        $matrix['capabilities']['administrator']['assign_member_roles'] = true;

        if ( ! isset( $matrix['menus']['administrator'] ) || ! is_array( $matrix['menus']['administrator'] ) ) {
            $matrix['menus']['administrator'] = array();
        }
        $matrix['menus']['administrator']['admin_roles'] = true;

        $cached = $matrix;
        return $cached;
    }
}

/**
 * Flush static permission caches after saving or resetting the Roles Manager matrix.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_flush_role_permissions_cache' ) ) {
    function sywat_flush_role_permissions_cache() {
        sywat_get_role_permissions_matrix( true );
    }
}

/**
 * Resolve all effective WordPress role slugs for a user (WP roles + board position meta).
 * Cached statically per user ID for O(1) repeated lookups within a request.
 *
 * @param int $user_id Optional target user ID (0 defaults to current user).
 * @return array       Array of unique role slugs.
 */
if ( ! function_exists( 'sywat_get_user_effective_roles' ) ) {
    function sywat_get_user_effective_roles( $user_id = 0 ) {
        static $user_roles_cache = array();

        $user = sywat_get_user_object( $user_id );
        if ( ! $user || ! $user->exists() ) {
            return array();
        }

        $uid = (int) $user->ID;
        if ( isset( $user_roles_cache[ $uid ] ) ) {
            return $user_roles_cache[ $uid ];
        }

        $roles = array_map( 'strtolower', (array) $user->roles );

        // Include legacy single-value board meta
        $board_pos = get_user_meta( $uid, 'sywat_board_position', true );
        if ( ! empty( $board_pos ) ) {
            $mapped = sywat_map_board_position_to_role_slug( $board_pos );
            if ( $mapped !== '' ) {
                $roles[] = $mapped;
            }
        }

        $tfaa_role = get_user_meta( $uid, 'sywat_tfaa_role', true );
        if ( ! empty( $tfaa_role ) ) {
            $mapped = sywat_map_board_position_to_role_slug( $tfaa_role );
            $roles[] = ( $mapped !== '' ) ? $mapped : strtolower( trim( (string) $tfaa_role ) );
        }

        // Include multi-value board positions meta array
        $board_positions = get_user_meta( $uid, 'sywat_board_positions', true );
        if ( is_array( $board_positions ) ) {
            foreach ( $board_positions as $pos_key ) {
                $mapped = sywat_map_board_position_to_role_slug( $pos_key );
                if ( $mapped !== '' ) {
                    $roles[] = $mapped;
                }
            }
        }

        $user_roles_cache[ $uid ] = array_values( array_unique( array_filter( $roles ) ) );
        return $user_roles_cache[ $uid ];
    }
}

/**
 * Utility: Internal role & board position match checker.
 * Checks WP Primary Roles AND User Meta board designations (sywat_board_position / sywat_board_positions / sywat_tfaa_role).
 *
 * @param array $allowed_roles Array of permitted role slugs.
 * @param int   $user_id       Optional target user ID (0 defaults to current user).
 * @return bool
 */
if ( ! function_exists( 'sywat_user_has_any_role' ) ) {
    function sywat_user_has_any_role( $allowed_roles, $user_id = 0 ) {
        $effective_roles = sywat_get_user_effective_roles( $user_id );
        if ( empty( $effective_roles ) ) {
            return false;
        }

        $user_normalized = array_map( 'sywat_normalize_role_slug', $effective_roles );

        // WordPress Site Administrators always pass permission checks
        if ( in_array( 'administrator', $user_normalized, true ) || in_array( 'admin', $user_normalized, true ) ) {
            return true;
        }

        $allowed_normalized = array_map( 'sywat_normalize_role_slug', (array) $allowed_roles );

        return (bool) array_intersect( $allowed_normalized, $user_normalized );
    }
}

/**
 * Central Gatekeeper: Check if a user holds a specific SYWAT capability via the Roles Manager matrix.
 *
 * @param string $capability Capability key (e.g. 'manage_tournaments', 'view_all_shops').
 * @param int    $user_id    Optional target user ID (0 defaults to current user).
 * @return bool
 */
if ( ! function_exists( 'sywat_user_can' ) ) {
    function sywat_user_can( $capability, $user_id = 0 ) {
        $effective_roles = sywat_get_user_effective_roles( $user_id );
        if ( empty( $effective_roles ) ) {
            return false;
        }

        // WordPress Site Administrators always pass SYWAT capability checks
        if ( in_array( 'administrator', $effective_roles, true ) ) {
            return true;
        }

        $matrix = sywat_get_role_permissions_matrix();
        $caps   = isset( $matrix['capabilities'] ) && is_array( $matrix['capabilities'] ) ? $matrix['capabilities'] : array();
        $cap    = sanitize_key( $capability );

        foreach ( $effective_roles as $role_slug ) {
            if ( ! empty( $caps[ $role_slug ][ $cap ] ) ) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Central Menu Gatekeeper: Check if a user can see a specific SYWAT top-bar menu item.
 *
 * @param string $menu_key Menu item key (e.g. 'admin_members', 'tourn_portal').
 * @param int    $user_id  Optional target user ID (0 defaults to current user).
 * @return bool
 */
if ( ! function_exists( 'sywat_user_can_see_menu' ) ) {
    function sywat_user_can_see_menu( $menu_key, $user_id = 0 ) {
        $effective_roles = sywat_get_user_effective_roles( $user_id );
        if ( empty( $effective_roles ) ) {
            return false;
        }

        if ( in_array( 'administrator', $effective_roles, true ) ) {
            return true;
        }

        $matrix = sywat_get_role_permissions_matrix();
        $menus  = isset( $matrix['menus'] ) && is_array( $matrix['menus'] ) ? $matrix['menus'] : array();
        $key    = sanitize_key( $menu_key );

        foreach ( $effective_roles as $role_slug ) {
            if ( ! empty( $menus[ $role_slug ][ $key ] ) ) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Resolve post-login redirect target key for a user based on the Roles Manager redirect matrix.
 *
 * @param int $user_id Optional target user ID (0 defaults to current user).
 * @return string      Redirect key (e.g. 'after_login_manager', 'after_login_shop', 'volunteer_hub', 'home').
 */
if ( ! function_exists( 'sywat_get_role_login_redirect' ) ) {
    function sywat_get_role_login_redirect( $user_id = 0 ) {
        $effective_roles = sywat_get_user_effective_roles( $user_id );
        if ( empty( $effective_roles ) ) {
            return 'home';
        }

        $matrix    = sywat_get_role_permissions_matrix();
        $redirects = isset( $matrix['login_redirects'] ) && is_array( $matrix['login_redirects'] ) ? $matrix['login_redirects'] : array();

        // Priority order when a user holds multiple roles (highest operational role wins over tfaa_member)
        $non_member_roles = array_values( array_diff( $effective_roles, array( 'tfaa_member' ) ) );
        $ordered_roles    = array_merge( $non_member_roles, array_intersect( $effective_roles, array( 'tfaa_member' ) ) );

        foreach ( $ordered_roles as $role_slug ) {
            if ( ! empty( $redirects[ $role_slug ] ) ) {
                return sanitize_key( $redirects[ $role_slug ] );
            }
        }

        return 'home';
    }
}

/**
 * Front-End WordPress Navigation Menu Filter.
 * Strips WP nav menu items (and their child dropdown descendants) restricted by the Roles Manager matrix.
 * Runs in O(M) single pass on the front end only; never alters wp-admin Appearance > Menus.
 *
 * @param array $items Array of nav menu item post objects.
 * @param mixed $menu  Menu object.
 * @param array $args  Query arguments.
 * @return array       Filtered menu items.
 */
if ( ! function_exists( 'sywat_filter_wp_nav_menu_items' ) ) {
    function sywat_filter_wp_nav_menu_items( $items, $menu, $args ) {
        if ( is_admin() || empty( $items ) || ! is_array( $items ) ) {
            return $items;
        }

        $matrix    = sywat_get_role_permissions_matrix();
        $nav_rules = isset( $matrix['wp_nav_menus'] ) && is_array( $matrix['wp_nav_menus'] ) ? $matrix['wp_nav_menus'] : array();

        if ( empty( $nav_rules ) ) {
            return $items;
        }

        $is_logged_in    = is_user_logged_in();
        $effective_roles = $is_logged_in ? sywat_get_user_effective_roles() : array( 'guest' );

        // Site administrators always see all WordPress nav items
        if ( $is_logged_in && in_array( 'administrator', $effective_roles, true ) ) {
            return $items;
        }

        $hidden_ids = array();
        foreach ( $items as $item ) {
            if ( ! is_object( $item ) || empty( $item->ID ) ) {
                continue;
            }
            $item_id = (string) $item->ID;
            if ( ! isset( $nav_rules[ $item_id ] ) || ! is_array( $nav_rules[ $item_id ] ) ) {
                continue;
            }

            $allowed_roles = $nav_rules[ $item_id ];
            $can_see       = (bool) array_intersect( $effective_roles, $allowed_roles );

            if ( ! $can_see ) {
                $hidden_ids[ $item_id ] = true;
            }
        }

        if ( empty( $hidden_ids ) ) {
            return $items;
        }

        // Strip hidden items and any child items whose parent was hidden
        $filtered = array();
        foreach ( $items as $item ) {
            $item_id   = isset( $item->ID ) ? (string) $item->ID : '';
            $parent_id = isset( $item->menu_item_parent ) ? (string) $item->menu_item_parent : '0';

            if ( isset( $hidden_ids[ $item_id ] ) || ( $parent_id !== '0' && isset( $hidden_ids[ $parent_id ] ) ) ) {
                $hidden_ids[ $item_id ] = true;
                continue;
            }
            $filtered[] = $item;
        }

        return $filtered;
    }
}
add_filter( 'wp_get_nav_menu_items', 'sywat_filter_wp_nav_menu_items', 20, 3 );

/* --------------------------------------------------------------------------
 * Backward-Compatible & Granular Capability Helper Wrappers
 * ----------------------------------------------------------------------- */

if ( ! function_exists( 'sywat_can_view_members' ) ) {
    function sywat_can_view_members( $user_id = 0 ) {
        return sywat_user_can( 'view_members', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_tournaments' ) ) {
    function sywat_can_manage_tournaments( $user_id = 0 ) {
        return sywat_user_can( 'manage_tournaments', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_create_import_tournaments' ) ) {
    function sywat_can_create_import_tournaments( $user_id = 0 ) {
        return sywat_user_can( 'create_import_tournaments', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_seasons' ) ) {
    function sywat_can_manage_seasons( $user_id = 0 ) {
        return sywat_user_can( 'manage_seasons', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_shops' ) ) {
    function sywat_can_manage_shops( $user_id = 0 ) {
        return sywat_user_can( 'manage_own_shop', $user_id ) || sywat_user_can( 'manage_all_shops', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_all_shops' ) ) {
    function sywat_can_manage_all_shops( $user_id = 0 ) {
        return sywat_user_can( 'manage_all_shops', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_view_all_shops' ) ) {
    function sywat_can_view_all_shops( $user_id = 0 ) {
        return sywat_user_can( 'view_all_shops', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_edit_scores' ) ) {
    function sywat_can_edit_scores( $user_id = 0 ) {
        return sywat_user_can( 'enter_scores', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_lock_lines' ) ) {
    function sywat_can_lock_lines( $user_id = 0 ) {
        return sywat_user_can( 'lock_unlock_lines', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_export_scores' ) ) {
    function sywat_can_export_scores( $user_id = 0 ) {
        return sywat_user_can( 'export_scores_csv', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_quick_edit_results' ) ) {
    function sywat_can_quick_edit_results( $user_id = 0 ) {
        return sywat_user_can( 'quick_edit_results', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_access_desk' ) ) {
    function sywat_can_access_desk( $user_id = 0 ) {
        return sywat_user_can( 'checkin_archers', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_register_shooters' ) ) {
    function sywat_can_register_shooters( $user_id = 0 ) {
        return sywat_user_can( 'register_shooters', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_view_volunteer_hub' ) ) {
    function sywat_can_view_volunteer_hub( $user_id = 0 ) {
        return sywat_user_can( 'view_volunteer_hub', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_waitlists' ) ) {
    function sywat_can_manage_waitlists( $user_id = 0 ) {
        return sywat_user_can( 'manage_waitlists', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_sync_tfaa_scores' ) ) {
    function sywat_can_sync_tfaa_scores( $user_id = 0 ) {
        return sywat_user_can( 'sync_tfaa_scores', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_push_standings' ) ) {
    function sywat_can_push_standings( $user_id = 0 ) {
        return sywat_user_can( 'push_standings', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_shooting_styles' ) ) {
    function sywat_can_manage_shooting_styles( $user_id = 0 ) {
        return sywat_user_can( 'manage_shooting_styles', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_pricing' ) ) {
    function sywat_can_manage_pricing( $user_id = 0 ) {
        return sywat_user_can( 'manage_pricing', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_import_history' ) ) {
    function sywat_can_import_history( $user_id = 0 ) {
        return sywat_user_can( 'import_tfaa_history', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_create_members' ) ) {
    function sywat_can_create_members( $user_id = 0 ) {
        return sywat_user_can( 'create_edit_members', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_assign_member_roles' ) ) {
    function sywat_can_assign_member_roles( $user_id = 0 ) {
        return sywat_user_can( 'assign_member_roles', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_import_reset_members' ) ) {
    function sywat_can_import_reset_members( $user_id = 0 ) {
        return sywat_user_can( 'import_reset_members', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_board' ) ) {
    function sywat_can_manage_board( $user_id = 0 ) {
        return sywat_user_can( 'manage_board', $user_id );
    }
}

if ( ! function_exists( 'sywat_can_manage_roles' ) ) {
    function sywat_can_manage_roles( $user_id = 0 ) {
        return sywat_user_can( 'manage_roles', $user_id );
    }
}

/**
 * Helper: Retrieve assigned District slug for Field Governor user scoping.
 *
 * @param int $user_id Optional target user ID.
 * @return string
 */
if ( ! function_exists( 'sywat_get_user_district' ) ) {
    function sywat_get_user_district( $user_id = 0 ) {
        $user = sywat_get_user_object( $user_id );
        if ( ! $user ) {
            return '';
        }
        $district = get_user_meta( $user->ID, 'sywat_district', true );
        return ! empty( $district ) ? $district : 'district_1';
    }
}
