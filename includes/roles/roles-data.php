<?php
/**
 * Sub-Module: Roles & Permissions Manager — Data Access & Registry Layer
 * Path: includes/roles/roles-data.php
 * Description: Pure read-only data layer supplying the Roles Manager UI with the grouped 24-capability registry, SYWAT top-bar menu registry, live WordPress roles with O(1) user counts, active WordPress navigation menus and items, post-login redirect destinations, and the complete portal data bundle.
 * Compliance: Pure data layer — zero HTML output at include time, zero database writes, O(1) user count indexing via count_users(), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Grouped registry of all 24 SYWAT granular capabilities.
 * Keys match sywat_get_default_role_permissions() in class-sywat-permissions.php.
 *
 * @return array Associative array of group_key => array( 'label' => string, 'caps' => array ).
 */
if ( ! function_exists( 'sywat_roles_get_capability_registry' ) ) {
    function sywat_roles_get_capability_registry() {
        return array(
            'scope' => array(
                'label' => 'Data Scope & Multi-Shop Visibility',
                'caps'  => array(
                    'view_all_shops' => array(
                        'label'       => 'View All Shops Statewide',
                        'description' => 'Access tournaments, rosters, and check-in desks across all host shops. Unchecked = restricted to assigned host shop.',
                    ),
                ),
            ),
            'operations' => array(
                'label' => 'Desk & Tournament Operations',
                'caps'  => array(
                    'view_volunteer_hub' => array(
                        'label'       => 'View Volunteer Hub',
                        'description' => 'Access the live Volunteer Hub line-status monitor.',
                    ),
                    'register_shooters' => array(
                        'label'       => 'Register Shooters (Phone / Bulk)',
                        'description' => 'Access the staff Register Shooters intake portal and bulk spreadsheet import.',
                    ),
                    'checkin_archers' => array(
                        'label'       => 'Check In Archers (Desk)',
                        'description' => 'Access the live Check-In Desk, clear balances, and process walk-ins.',
                    ),
                    'manage_waitlists' => array(
                        'label'       => 'Manage Waitlists',
                        'description' => 'Promote, move, or remove waitlisted archers and reconcile family caps.',
                    ),
                ),
            ),
            'scoring' => array(
                'label' => 'Scoring & Results',
                'caps'  => array(
                    'enter_scores' => array(
                        'label'       => 'Enter & Edit Scores',
                        'description' => 'Access the Score Entry portal and record archer scores.',
                    ),
                    'lock_unlock_lines' => array(
                        'label'       => 'Lock / Unlock Shooting Lines',
                        'description' => 'Finalize and lock (or reopen) shooting line scorecards.',
                    ),
                    'export_scores_csv' => array(
                        'label'       => 'Export Scores CSV',
                        'description' => 'Download locked tournament scorecards as CSV reports.',
                    ),
                    'quick_edit_results' => array(
                        'label'       => 'Quick-Edit Public Results',
                        'description' => 'Use inline staff edit shortcuts on the public Tournament Results page.',
                    ),
                ),
            ),
            'tournaments' => array(
                'label' => 'Tournaments & Seasons',
                'caps'  => array(
                    'manage_tournaments' => array(
                        'label'       => 'Manage Tournaments & Rosters',
                        'description' => 'Create/edit tournaments, manage shooting lines, print rosters, and generate invoices.',
                    ),
                    'sync_tfaa_scores' => array(
                        'label'       => 'Sync TFAA Links & Scores',
                        'description' => 'Run TFAA season URL scraping and automated remote score synchronization.',
                    ),
                    'manage_seasons' => array(
                        'label'       => 'Manage Seasons',
                        'description' => 'Create, edit, and archive competitive seasons and Best-N rules.',
                    ),
                    'push_standings' => array(
                        'label'       => 'Push Weekend Standings',
                        'description' => 'Publish recorded tournament scores to the public Season Standings leaderboard.',
                    ),
                ),
            ),
            'shops_rules' => array(
                'label' => 'Shops, Rules & Configuration',
                'caps'  => array(
                    'manage_own_shop' => array(
                        'label'       => 'Manage Assigned Shop Profile',
                        'description' => 'Edit profile, contacts, line templates, and staff for the user\'s assigned shop.',
                    ),
                    'manage_all_shops' => array(
                        'label'       => 'Manage All Shops & Clubs',
                        'description' => 'Add, edit, import, and delete any archery shop or club statewide.',
                    ),
                    'manage_shooting_styles' => array(
                        'label'       => 'Manage Shooting Styles & Rules',
                        'description' => 'Configure NFAA/TFAA divisions, shooting styles, and eligibility rules.',
                    ),
                    'manage_pricing' => array(
                        'label'       => 'Manage Pricing & Round Formats',
                        'description' => 'Configure entry fees, family caps, promoter discounts, and round profiles.',
                    ),
                    'import_tfaa_history' => array(
                        'label'       => 'Import TFAA History',
                        'description' => 'Access the Historical TFAA Importer tool.',
                    ),
                ),
            ),
            'members_admin' => array(
                'label' => 'Members, Board & Role Administration',
                'caps'  => array(
                    'view_members' => array(
                        'label'       => 'View Own Profile & Household',
                        'description' => 'Access the self-service Household Profile view.',
                    ),
                    'create_edit_members' => array(
                        'label'       => 'Manage Member Directory',
                        'description' => 'View the full Member Directory, create accounts, and edit member profiles.',
                    ),
                    'assign_member_roles' => array(
                        'label'       => 'Assign Member Roles & Shops',
                        'description' => 'Change system access roles, transfer households, and assign host shops in Member Management.',
                    ),
                    'import_reset_members' => array(
                        'label'       => 'Import / Reset Members & Reconcile',
                        'description' => 'Run bulk member spreadsheet imports, TFAA reconciliation, and test-data resets.',
                    ),
                    'manage_board' => array(
                        'label'       => 'Manage Board of Directors',
                        'description' => 'Assign, edit, and remove TFAA Board Officer and Field Governor positions.',
                    ),
                    'manage_roles' => array(
                        'label'       => 'Manage Roles & Permissions',
                        'description' => 'Access this Roles Manager to edit role capabilities, menus, and custom roles.',
                    ),
                ),
            ),
        );
    }
}

/**
 * Grouped registry of SYWAT Top-Bar Navigation Menu items (sywat-auth-views.php).
 *
 * @return array Associative array of group_key => array( 'label' => string, 'items' => array ).
 */
if ( ! function_exists( 'sywat_roles_get_menu_registry' ) ) {
    function sywat_roles_get_menu_registry() {
        return array(
            'tournaments_menu' => array(
                'label' => 'Tournaments Dropdown',
                'items' => array(
                    'tourn_schedule' => array(
                        'label'       => 'Season Schedule',
                        'description' => 'Public chronological season schedule and calendar view.',
                    ),
                    'tourn_results' => array(
                        'label'       => 'Results & Standings',
                        'description' => 'Public tournament results and season standings leaderboards.',
                    ),
                    'tourn_portal' => array(
                        'label'       => 'Tournament Portal',
                        'description' => 'Direct link to Manage Tournaments & Seasons.',
                    ),
                    'tourn_desk' => array(
                        'label'       => 'Check-In & Scores',
                        'description' => 'Direct link to the Check-In Desk (used for shop operators without full portal access).',
                    ),
                    'tourn_scores' => array(
                        'label'       => 'Enter Scores',
                        'description' => 'Direct link to the Score Entry screen.',
                    ),
                ),
            ),
            'admin_menu' => array(
                'label' => 'Administration Dropdown',
                'items' => array(
                    'admin_members' => array(
                        'label'       => 'Member Directory',
                        'description' => 'Manage members, households, and the TFAA Board of Directors.',
                    ),
                    'admin_shooting_styles' => array(
                        'label'       => 'Shooting Styles & Rules',
                        'description' => 'Configure divisions, styles, and rules.',
                    ),
                    'admin_pricing' => array(
                        'label'       => 'Pricing & Round Formats',
                        'description' => 'Configure tournament pricing profiles and promos.',
                    ),
                    'admin_history_import' => array(
                        'label'       => 'Import TFAA History',
                        'description' => 'Historical TFAA results importer (when enabled).',
                    ),
                    'admin_roles' => array(
                        'label'       => 'Roles & Permissions',
                        'description' => 'Access this Roles & Menu Manager.',
                    ),
                ),
            ),
            'shops_menu' => array(
                'label' => 'Shops & Clubs Dropdown',
                'items' => array(
                    'shops_my_profile' => array(
                        'label'       => 'My Shop / Club Profile',
                        'description' => 'Direct link for a shop manager to edit their assigned location.',
                    ),
                    'shops_manage_all' => array(
                        'label'       => 'Shops & Clubs Management',
                        'description' => 'Full statewide shops and clubs administration directory.',
                    ),
                    'shops_public_directory' => array(
                        'label'       => 'View Public Directory',
                        'description' => 'Public-facing Shops & Clubs directory.',
                    ),
                ),
            ),
        );
    }
}

/**
 * Available post-login landing page options for the Login Redirects tab.
 *
 * @return array Associative array of redirect_key => display_label.
 */
if ( ! function_exists( 'sywat_roles_get_login_redirect_options' ) ) {
    function sywat_roles_get_login_redirect_options() {
        return array(
            'after_login_manager' => 'Tournament Portal (Manage Tournaments)',
            'after_login_shop'    => 'Check-In Desk',
            'volunteer_hub'       => 'Volunteer Hub',
            'enter_scores'        => 'Enter Scores',
            'member_directory'    => 'Member Directory',
            'schedule'            => 'Season Schedule',
            'results'             => 'Results & Standings',
            'home'                => 'Site Homepage',
        );
    }
}

/**
 * Return built-in / protected role slugs that cannot be deleted from the UI.
 *
 * @return array
 */
if ( ! function_exists( 'sywat_roles_get_protected_slugs' ) ) {
    function sywat_roles_get_protected_slugs() {
        $custom = function_exists( 'sywat_get_custom_roles_slugs' ) ? sywat_get_custom_roles_slugs() : array();
        return array_values( array_unique( array_merge( array( 'administrator' ), $custom ) ) );
    }
}

/**
 * Return all managed WordPress roles with display names, user counts, and custom/protected flags.
 * Filters out unused default WordPress blog roles while keeping Administrator, all SYWAT/TFAA roles,
 * and any custom roles created via WordPress or the Roles Manager.
 *
 * @return array Associative array of role_slug => array( 'slug', 'name', 'user_count', 'is_protected', 'is_admin' ).
 */
if ( ! function_exists( 'sywat_roles_get_managed_roles' ) ) {
    function sywat_roles_get_managed_roles() {
        global $wp_roles;
        if ( ! isset( $wp_roles ) ) {
            $wp_roles = new WP_Roles();
        }

        $all_wp_names = $wp_roles->get_names();
        $excluded     = array( 'editor', 'author', 'contributor', 'subscriber' );
        $protected    = sywat_roles_get_protected_slugs();

        // Single O(1) aggregated user count query across all roles
        $user_counts   = function_exists( 'count_users' ) ? count_users() : array();
        $avail_roles   = isset( $user_counts['avail_roles'] ) && is_array( $user_counts['avail_roles'] ) ? $user_counts['avail_roles'] : array();

        // Preferred display order: Administrator -> Executive Board -> Shop Roles -> Member -> Custom Roles
        $preferred_order = array(
            'administrator',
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
            'tfaa_member',
        );

        $ordered_slugs = array();
        foreach ( $preferred_order as $slug ) {
            if ( isset( $all_wp_names[ $slug ] ) ) {
                $ordered_slugs[] = $slug;
            }
        }
        foreach ( array_keys( $all_wp_names ) as $slug ) {
            if ( in_array( $slug, $excluded, true ) || in_array( $slug, $ordered_slugs, true ) ) {
                continue;
            }
            $ordered_slugs[] = $slug;
        }

        $roles = array();
        foreach ( $ordered_slugs as $slug ) {
            $roles[ $slug ] = array(
                'slug'         => $slug,
                'name'         => translate_user_role( $all_wp_names[ $slug ] ),
                'user_count'   => isset( $avail_roles[ $slug ] ) ? intval( $avail_roles[ $slug ] ) : 0,
                'is_protected' => in_array( $slug, $protected, true ),
                'is_admin'     => ( $slug === 'administrator' ),
            );
        }

        return $roles;
    }
}

/**
 * Retrieve all registered WordPress Navigation Menus and their menu items
 * for the Theme / WordPress Nav Menu visibility section.
 *
 * @return array List of menus with their items.
 */
if ( ! function_exists( 'sywat_roles_get_wp_nav_menus_data' ) ) {
    function sywat_roles_get_wp_nav_menus_data() {
        $menus_out = array();
        $nav_menus = wp_get_nav_menus();

        if ( empty( $nav_menus ) || is_wp_error( $nav_menus ) ) {
            return $menus_out;
        }

        // Temporarily bypass our own front-end filter so all items are visible in the manager
        $had_filter = has_filter( 'wp_get_nav_menu_items', 'sywat_filter_wp_nav_menu_items' );
        if ( $had_filter ) {
            remove_filter( 'wp_get_nav_menu_items', 'sywat_filter_wp_nav_menu_items', 20 );
        }

        foreach ( $nav_menus as $menu_obj ) {
            $raw_items = wp_get_nav_menu_items( $menu_obj->term_id );
            if ( empty( $raw_items ) || is_wp_error( $raw_items ) ) {
                continue;
            }

            $items = array();
            foreach ( $raw_items as $item ) {
                $items[] = array(
                    'id'        => (string) $item->ID,
                    'title'     => (string) $item->title,
                    'url'       => (string) $item->url,
                    'parent_id' => (string) $item->menu_item_parent,
                );
            }

            $menus_out[] = array(
                'term_id' => (int) $menu_obj->term_id,
                'name'    => (string) $menu_obj->name,
                'items'   => $items,
            );
        }

        if ( $had_filter ) {
            add_filter( 'wp_get_nav_menu_items', 'sywat_filter_wp_nav_menu_items', 20, 3 );
        }

        return $menus_out;
    }
}

/**
 * Master read-only data bundle for the Roles & Permissions Manager portal ([sywat_manage_roles]).
 *
 * @return array
 */
if ( ! function_exists( 'sywat_roles_get_portal_data' ) ) {
    function sywat_roles_get_portal_data() {
        return array(
            'roles'            => sywat_roles_get_managed_roles(),
            'cap_registry'     => sywat_roles_get_capability_registry(),
            'menu_registry'    => sywat_roles_get_menu_registry(),
            'wp_nav_menus'     => sywat_roles_get_wp_nav_menus_data(),
            'redirect_options' => sywat_roles_get_login_redirect_options(),
            'matrix'           => function_exists( 'sywat_get_role_permissions_matrix' )
                ? sywat_get_role_permissions_matrix()
                : array(
                    'capabilities'    => array(),
                    'menus'           => array(),
                    'wp_nav_menus'    => array(),
                    'login_redirects' => array(),
                ),
            'page_url'         => function_exists( 'sywat_page_url' ) ? sywat_page_url( 'manage_roles' ) : '',
        );
    }
}
