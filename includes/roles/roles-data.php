<?php
/**
 * Sub-Module: Roles & Permissions Manager — Data Layer
 * Path: includes/roles/roles-data.php
 * Description: Pure data access and registry layer for the [sywat_manage_roles] portal. Defines plain-English everyday capability groups using the canonical capability keys consumed by includes/core/class-sywat-permissions.php (including granular create_import_tournaments separation from manage_tournaments), isolates rare admin settings and temporary cutover/migration tools (including Export Scores CSV) into the collapsible advanced_migration group, exposes WordPress filter hooks (sywat_roles_capability_registry, sywat_roles_menu_registry, sywat_roles_redirect_options) so future modules can self-register permissions and navigation items, provides automatic capability-to-top-bar-menu derivation (sywat_roles_derive_menus_from_caps) aligned with includes/auth/sywat-auth-views.php, resolves live WordPress roles with user counts and built-in protection flags, seeds factory defaults, and reads/writes the canonical sywat_role_permissions option (autoload = false) with automatic cache invalidation.
 * Compliance: Pure data layer — zero HTML echo, zero POST mutations, zero hardcoded page paths, autoload = false on all option writes, zero output at include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_roles_get_capability_registry' ) ) {
    /**
     * Master registry of SYWAT feature capabilities grouped in plain English.
     * Keys match includes/core/class-sywat-permissions.php 1:1 so saved changes take effect immediately.
     * The 'advanced_migration' group is rendered inside a collapsed drawer in the UI.
     * Future modules can self-register via the 'sywat_roles_capability_registry' filter.
     *
     * @return array
     */
    function sywat_roles_get_capability_registry() {
        $registry = array(
            'shop_scope'                => array(
                'label' => 'Which Shops They Can See',
                'caps'  => array(
                    'view_all_shops' => array(
                        'label'       => 'View All Shops Statewide',
                        'description' => 'See tournaments, rosters, and check-in desks for all host shops. Leave unchecked to limit this role to their assigned shop.',
                    ),
                ),
            ),
            'tournament_day'            => array(
                'label' => 'Tournament Day Operations',
                'caps'  => array(
                    'view_volunteer_hub' => array(
                        'label'       => 'View Volunteer Hub',
                        'description' => 'Open the live Volunteer Hub line-status monitor.',
                    ),
                    'register_shooters'  => array(
                        'label'       => 'Register Shooters',
                        'description' => 'Register archers over the phone or in person, and upload registration spreadsheets.',
                    ),
                    'checkin_archers'    => array(
                        'label'       => 'Check In Archers',
                        'description' => 'Run the Check-In Desk, clear balances, and process walk-in archers.',
                    ),
                    'manage_waitlists'   => array(
                        'label'       => 'Manage Waitlists',
                        'description' => 'Promote, move, or remove waitlisted archers and adjust family caps.',
                    ),
                ),
            ),
            'scoring_results'           => array(
                'label' => 'Scoring & Results',
                'caps'  => array(
                    'enter_scores'       => array(
                        'label'       => 'Enter & Edit Scores',
                        'description' => 'Open the Enter Scores screen and record archer scores.',
                    ),
                    'lock_unlock_lines'  => array(
                        'label'       => 'Lock / Unlock Shooting Lines',
                        'description' => 'Lock completed shooting lines to freeze scores, or unlock them for edits.',
                    ),
                    'quick_edit_results' => array(
                        'label'       => 'Quick-Edit Public Results',
                        'description' => 'Use staff quick-edit shortcuts on the public Tournament Results page.',
                    ),
                ),
            ),
            'tournaments_seasons_shops' => array(
                'label' => 'Tournaments, Seasons & Shops',
                'caps'  => array(
                    'manage_tournaments'        => array(
                        'label'       => 'Manage Tournaments & Rosters',
                        'description' => 'Edit existing tournaments, set up shooting lines, manage rosters, print rosters, and generate invoices.',
                    ),
                    'create_import_tournaments' => array(
                        'label'       => 'Create, Import & Delete Tournaments',
                        'description' => 'Add new tournaments, bulk import season schedules, and delete tournaments.',
                    ),
                    'manage_seasons'            => array(
                        'label'       => 'Manage Seasons',
                        'description' => 'Create, edit, and archive competitive seasons and Best-N standings rules.',
                    ),
                    'push_standings'            => array(
                        'label'       => 'Publish Weekend Standings',
                        'description' => 'Push recorded tournament scores to the public Season Standings leaderboard.',
                    ),
                    'manage_own_shop'           => array(
                        'label'       => 'Manage Assigned Shop Profile',
                        'description' => 'Update contact info, line templates, and staff for their assigned shop.',
                    ),
                    'manage_all_shops'          => array(
                        'label'       => 'Manage All Shops & Clubs',
                        'description' => 'Add, edit, or remove any archery shop or club statewide.',
                    ),
                ),
            ),
            'members_board'             => array(
                'label' => 'Members & Board',
                'caps'  => array(
                    'view_members'        => array(
                        'label'       => 'View Own Profile & Household',
                        'description' => 'Access their personal Household Profile page.',
                    ),
                    'create_edit_members' => array(
                        'label'       => 'Manage Member Directory',
                        'description' => 'View the Member Directory, add accounts, and edit member profiles.',
                    ),
                    'manage_board'        => array(
                        'label'       => 'Manage Board of Directors',
                        'description' => 'Assign, edit, or remove TFAA Board Officer and Field Governor listings.',
                    ),
                ),
            ),
            'advanced_migration'        => array(
                'label'    => 'Advanced Settings & Temporary Cutover Tools',
                'advanced' => true,
                'caps'     => array(
                    'manage_shooting_styles' => array(
                        'label'       => 'Manage Shooting Styles & Rules',
                        'description' => 'Edit NFAA/TFAA divisions, shooting styles, and eligibility rules.',
                    ),
                    'manage_pricing'         => array(
                        'label'       => 'Manage Pricing & Round Formats',
                        'description' => 'Set entry fees, family caps, promoter discounts, and round formats.',
                    ),
                    'assign_member_roles'    => array(
                        'label'       => 'Assign Member Roles & Shops',
                        'description' => 'Change user access roles, transfer households, and assign host shops.',
                    ),
                    'manage_roles'           => array(
                        'label'       => 'Manage Roles & Permissions',
                        'description' => 'Access this Roles & Permissions screen to edit roles and permissions.',
                    ),
                    'export_scores_csv'      => array(
                        'label'       => 'Export Scores CSV (Temporary)',
                        'description' => 'Download locked tournament scorecards as a CSV spreadsheet during cutover.',
                    ),
                    'sync_tfaa_scores'       => array(
                        'label'       => 'Sync TFAA Links & Scores (Temporary)',
                        'description' => 'Pull tournament links and scores from the legacy TFAA site during cutover.',
                    ),
                    'import_tfaa_history'    => array(
                        'label'       => 'Import TFAA History (Temporary)',
                        'description' => 'Run the Historical TFAA Importer tool during cutover.',
                    ),
                    'import_reset_members'   => array(
                        'label'       => 'Import / Reset Members (Temporary)',
                        'description' => 'Run bulk member imports, profile updates, and test-data resets during cutover.',
                    ),
                ),
            ),
        );

        return apply_filters( 'sywat_roles_capability_registry', $registry );
    }
}

if ( ! function_exists( 'sywat_roles_get_menu_registry' ) ) {
    /**
     * Registry of SYWAT top navigation bar items mapped to their governing capabilities.
     * Keys match includes/auth/sywat-auth-views.php and includes/core/class-sywat-permissions.php 1:1.
     * Future modules can self-register via the 'sywat_roles_menu_registry' filter.
     *
     * @return array
     */
    function sywat_roles_get_menu_registry() {
        $registry = array(
            'tournaments' => array(
                'label' => 'Tournaments Dropdown',
                'items' => array(
                    'tourn_schedule' => array(
                        'label'       => 'Season Schedule',
                        'description' => 'Public Season Schedule link.',
                        'always_show' => true,
                        'caps'        => array(),
                    ),
                    'tourn_results'  => array(
                        'label'       => 'Results & Standings',
                        'description' => 'Public Results & Standings link.',
                        'always_show' => true,
                        'caps'        => array(),
                    ),
                    'tourn_portal'   => array(
                        'label'       => 'Tournament Portal',
                        'description' => 'Link to Manage Tournaments portal.',
                        'caps'        => array( 'manage_tournaments' ),
                    ),
                    'tourn_desk'     => array(
                        'label'       => 'Check-In & Scores',
                        'description' => 'Direct link to Check-In Desk for non-manager desk staff.',
                        'caps'        => array( 'checkin_archers' ),
                        'hide_if'     => array( 'manage_tournaments' ),
                    ),
                    'tourn_scores'   => array(
                        'label'       => 'Enter Scores',
                        'description' => 'Direct link to Enter Scores for score-only staff.',
                        'caps'        => array( 'enter_scores' ),
                        'hide_if'     => array( 'manage_tournaments', 'checkin_archers' ),
                    ),
                ),
            ),
            'admin'       => array(
                'label' => 'Administration Dropdown',
                'items' => array(
                    'admin_members'         => array(
                        'label'       => 'Member Directory',
                        'description' => 'Link to Member Directory & Board Management.',
                        'caps'        => array( 'create_edit_members', 'manage_board' ),
                    ),
                    'admin_shooting_styles' => array(
                        'label'       => 'Shooting Styles & Rules',
                        'description' => 'Link to Shooting Styles & Rules configuration.',
                        'caps'        => array( 'manage_shooting_styles' ),
                    ),
                    'admin_pricing'         => array(
                        'label'       => 'Pricing & Round Formats',
                        'description' => 'Link to Pricing & Round Formats configuration.',
                        'caps'        => array( 'manage_pricing' ),
                    ),
                    'admin_history_import'  => array(
                        'label'       => 'Import TFAA History',
                        'description' => 'Link to Historical TFAA Importer.',
                        'caps'        => array( 'import_tfaa_history' ),
                    ),
                    'admin_roles'           => array(
                        'label'       => 'Roles & Permissions',
                        'description' => 'Link to this Roles & Permissions Manager.',
                        'caps'        => array( 'manage_roles' ),
                    ),
                ),
            ),
            'shops'       => array(
                'label' => 'Shops & Clubs Dropdown',
                'items' => array(
                    'shops_my_profile'       => array(
                        'label'       => 'My Shop / Club Profile',
                        'description' => 'Direct link to assigned shop profile for shop managers.',
                        'caps'        => array( 'manage_own_shop' ),
                        'hide_if'     => array( 'manage_all_shops' ),
                    ),
                    'shops_manage_all'       => array(
                        'label'       => 'Shops & Clubs Management',
                        'description' => 'Link to statewide Shops & Clubs management.',
                        'caps'        => array( 'manage_all_shops' ),
                    ),
                    'shops_public_directory' => array(
                        'label'       => 'Public Directory',
                        'description' => 'Public Shops & Clubs directory link.',
                        'always_show' => true,
                        'caps'        => array(),
                    ),
                ),
            ),
        );

        return apply_filters( 'sywat_roles_menu_registry', $registry );
    }
}

if ( ! function_exists( 'sywat_roles_derive_menus_from_caps' ) ) {
    /**
     * Automatically derive SYWAT top-bar menu visibility from a role's checked capabilities.
     *
     * @param array $role_caps Map of capability_key => 0|1 for a single role.
     * @return array           Map of canonical menu_key => 0|1.
     */
    function sywat_roles_derive_menus_from_caps( $role_caps ) {
        $role_caps     = is_array( $role_caps ) ? $role_caps : array();
        $menu_registry = sywat_roles_get_menu_registry();
        $derived       = array();

        foreach ( $menu_registry as $group_data ) {
            if ( empty( $group_data['items'] ) || ! is_array( $group_data['items'] ) ) {
                continue;
            }
            foreach ( $group_data['items'] as $menu_key => $menu_meta ) {
                if ( ! empty( $menu_meta['always_show'] ) ) {
                    $derived[ $menu_key ] = 1;
                    continue;
                }

                $hidden = false;
                if ( ! empty( $menu_meta['hide_if'] ) && is_array( $menu_meta['hide_if'] ) ) {
                    foreach ( $menu_meta['hide_if'] as $sup_cap ) {
                        if ( ! empty( $role_caps[ $sup_cap ] ) ) {
                            $hidden = true;
                            break;
                        }
                    }
                }

                if ( $hidden ) {
                    $derived[ $menu_key ] = 0;
                    continue;
                }

                $allowed  = 0;
                $req_caps = ! empty( $menu_meta['caps'] ) && is_array( $menu_meta['caps'] ) ? $menu_meta['caps'] : array();
                foreach ( $req_caps as $cap_key ) {
                    if ( ! empty( $role_caps[ $cap_key ] ) ) {
                        $allowed = 1;
                        break;
                    }
                }
                $derived[ $menu_key ] = $allowed;
            }
        }

        return $derived;
    }
}

if ( ! function_exists( 'sywat_roles_get_redirect_options' ) ) {
    /**
     * Allowed post-login landing page destinations (keys align with sywat_page_url()).
     * Future modules can self-register via the 'sywat_roles_redirect_options' filter.
     *
     * @return array
     */
    function sywat_roles_get_redirect_options() {
        $options = array(
            'home'                => 'Site Home Page',
            'after_login_manager' => 'Tournament Portal (Manage Tournaments)',
            'volunteer_hub'       => 'Volunteer Hub',
            'after_login_shop'    => 'Check-In Desk',
            'register'            => 'Register Shooters',
            'enter_scores'        => 'Enter Scores',
            'member_directory'    => 'Member Directory / Household Profile',
            'manage_shops'        => 'Manage Shops & Clubs',
        );

        return apply_filters( 'sywat_roles_redirect_options', $options );
    }
}

if ( ! function_exists( 'sywat_roles_get_managed_roles' ) ) {
    /**
     * Resolve all WordPress roles managed by SYWAT, sorted cleanly with user counts and protection flags.
     *
     * @return array
     */
    function sywat_roles_get_managed_roles() {
        global $wp_roles;

        if ( ! isset( $wp_roles ) ) {
            $wp_roles = wp_roles();
        }

        $all_wp_roles    = is_object( $wp_roles ) && is_array( $wp_roles->roles ) ? $wp_roles->roles : array();
        $user_counts     = function_exists( 'count_users' ) ? count_users() : array();
        $avail_roles     = isset( $user_counts['avail_roles'] ) && is_array( $user_counts['avail_roles'] ) ? $user_counts['avail_roles'] : array();
        $custom_registry = get_option( 'sywat_custom_roles_registry', array() );
        $custom_registry = is_array( $custom_registry ) ? $custom_registry : array();

        $built_in_order = array(
            'administrator',
            'tfaa_president',
            'tfaa_vice_president',
            'tfaa_treasurer',
            'tfaa_secretary',
            'tfaa_tournament_director',
            'tfaa_social_media_director',
            'tfaa_webmaster',
            'tfaa_field_governor',
            'tfaa_admin',
            'management',
            'sywat_shop_manager',
            'sywat_shop_user',
            'tfaa_member',
        );

        $excluded_wp_defaults = array( 'editor', 'author', 'contributor', 'subscriber' );
        $ordered_slugs        = array();

        foreach ( $built_in_order as $slug ) {
            if ( isset( $all_wp_roles[ $slug ] ) ) {
                $ordered_slugs[] = $slug;
            }
        }

        foreach ( array_keys( $all_wp_roles ) as $slug ) {
            if ( in_array( $slug, $ordered_slugs, true ) || in_array( $slug, $excluded_wp_defaults, true ) ) {
                continue;
            }
            $ordered_slugs[] = $slug;
        }

        $roles = array();
        foreach ( $ordered_slugs as $slug ) {
            $is_custom    = isset( $custom_registry[ $slug ] );
            $is_protected = ( ! $is_custom ) || in_array( $slug, $built_in_order, true );
            $display_name = ! empty( $all_wp_roles[ $slug ]['name'] ) ? translate_user_role( $all_wp_roles[ $slug ]['name'] ) : $slug;

            $roles[ $slug ] = array(
                'slug'         => $slug,
                'name'         => $display_name,
                'user_count'   => isset( $avail_roles[ $slug ] ) ? intval( $avail_roles[ $slug ] ) : 0,
                'is_admin'     => ( $slug === 'administrator' ),
                'is_protected' => $is_protected,
                'is_custom'    => $is_custom,
            );
        }

        return $roles;
    }
}

if ( ! function_exists( 'sywat_roles_get_factory_defaults' ) ) {
    /**
     * Build factory default permissions, derived top-bar menus, and login redirects for all managed roles.
     *
     * @return array
     */
    function sywat_roles_get_factory_defaults() {
        $managed_roles = sywat_roles_get_managed_roles();
        $cap_registry  = sywat_roles_get_capability_registry();

        $all_cap_keys = array();
        foreach ( $cap_registry as $group_data ) {
            if ( ! empty( $group_data['caps'] ) && is_array( $group_data['caps'] ) ) {
                foreach ( array_keys( $group_data['caps'] ) as $cap_key ) {
                    $all_cap_keys[] = $cap_key;
                }
            }
        }

        $full_admin_roles = array( 'administrator', 'tfaa_webmaster', 'tfaa_admin', 'management' );
        $exec_board_roles = array( 'tfaa_president', 'tfaa_vice_president', 'tfaa_tournament_director' );
        $officer_roles    = array( 'tfaa_treasurer', 'tfaa_secretary', 'tfaa_social_media_director', 'tfaa_field_governor' );

        $capabilities    = array();
        $menus           = array();
        $login_redirects = array();

        foreach ( array_keys( $managed_roles ) as $slug ) {
            $caps = array_fill_keys( $all_cap_keys, 0 );

            if ( in_array( $slug, $full_admin_roles, true ) ) {
                $caps                     = array_fill_keys( $all_cap_keys, 1 );
                $login_redirects[ $slug ] = 'after_login_manager';
            } elseif ( in_array( $slug, $exec_board_roles, true ) ) {
                foreach ( $all_cap_keys as $k ) {
                    if ( ! in_array( $k, array( 'manage_roles', 'assign_member_roles', 'import_reset_members' ), true ) ) {
                        $caps[ $k ] = 1;
                    }
                }
                $login_redirects[ $slug ] = 'after_login_manager';
            } elseif ( in_array( $slug, $officer_roles, true ) ) {
                $grant = array(
                    'view_volunteer_hub',
                    'register_shooters',
                    'checkin_archers',
                    'manage_waitlists',
                    'enter_scores',
                    'lock_unlock_lines',
                    'export_scores_csv',
                    'quick_edit_results',
                    'manage_tournaments',
                    'view_members',
                );
                if ( $slug === 'tfaa_secretary' ) {
                    $grant[] = 'create_edit_members';
                }
                if ( $slug === 'tfaa_field_governor' ) {
                    $grant[] = 'view_all_shops';
                    $grant[] = 'manage_own_shop';
                }
                foreach ( $grant as $k ) {
                    if ( isset( $caps[ $k ] ) ) {
                        $caps[ $k ] = 1;
                    }
                }
                $login_redirects[ $slug ] = 'after_login_manager';
            } elseif ( $slug === 'sywat_shop_manager' ) {
                $grant = array(
                    'view_volunteer_hub',
                    'register_shooters',
                    'checkin_archers',
                    'manage_waitlists',
                    'enter_scores',
                    'lock_unlock_lines',
                    'export_scores_csv',
                    'quick_edit_results',
                    'manage_tournaments',
                    'manage_own_shop',
                    'view_members',
                );
                foreach ( $grant as $k ) {
                    if ( isset( $caps[ $k ] ) ) {
                        $caps[ $k ] = 1;
                    }
                }
                $login_redirects[ $slug ] = 'after_login_manager';
            } elseif ( $slug === 'sywat_shop_user' ) {
                $grant = array(
                    'view_volunteer_hub',
                    'checkin_archers',
                    'enter_scores',
                    'quick_edit_results',
                    'view_members',
                );
                foreach ( $grant as $k ) {
                    if ( isset( $caps[ $k ] ) ) {
                        $caps[ $k ] = 1;
                    }
                }
                $login_redirects[ $slug ] = 'after_login_shop';
            } else {
                $caps['view_members']     = 1;
                $login_redirects[ $slug ] = 'home';
            }

            $capabilities[ $slug ] = $caps;
            $menus[ $slug ]        = sywat_roles_derive_menus_from_caps( $caps );
        }

        return array(
            'capabilities'    => $capabilities,
            'menus'           => $menus,
            'wp_nav_menus'    => array(),
            'login_redirects' => $login_redirects,
        );
    }
}

if ( ! function_exists( 'sywat_roles_get_matrix' ) ) {
    /**
     * Retrieve the canonical sywat_role_permissions matrix, auto-seeding from factory defaults if empty.
     *
     * @return array
     */
    function sywat_roles_get_matrix() {
        $matrix = get_option( 'sywat_role_permissions', null );
        if ( ! is_array( $matrix ) || empty( $matrix['capabilities'] ) ) {
            $matrix = sywat_roles_get_factory_defaults();
            update_option( 'sywat_role_permissions', $matrix, false );
        }
        return $matrix;
    }
}

if ( ! function_exists( 'sywat_roles_save_matrix' ) ) {
    /**
     * Persist the canonical sywat_role_permissions matrix (autoload = false) and flush runtime permission caches.
     *
     * @param array $matrix Updated matrix payload.
     * @return bool
     */
    function sywat_roles_save_matrix( $matrix ) {
        $saved = update_option( 'sywat_role_permissions', $matrix, false );
        wp_cache_delete( 'sywat_role_permissions', 'options' );
        if ( function_exists( 'sywat_flush_role_permissions_cache' ) ) {
            sywat_flush_role_permissions_cache();
        }
        return $saved;
    }
}

if ( ! function_exists( 'sywat_roles_get_portal_data' ) ) {
    /**
     * Assemble the read-only data bundle consumed by includes/roles/roles-views.php.
     *
     * @return array
     */
    function sywat_roles_get_portal_data() {
        $page_url = function_exists( 'sywat_page_url' ) ? sywat_page_url( 'manage_roles' ) : '';

        return array(
            'roles'            => sywat_roles_get_managed_roles(),
            'cap_registry'     => sywat_roles_get_capability_registry(),
            'menu_registry'    => sywat_roles_get_menu_registry(),
            'redirect_options' => sywat_roles_get_redirect_options(),
            'matrix'           => sywat_roles_get_matrix(),
            'page_url'         => $page_url,
        );
    }
}
