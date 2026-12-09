<?php
/**
 * Sub-Module: Shop & Club Runtime Data Access & User-Shop Scoping Engine
 * Path: includes/shops/shops-data.php
 * Description: Pure runtime data layer managing the sywat_shops_list directory option (with static per-request caching, object-cache invalidation, and explicit autoload = false writes), resolving canonical user-to-shop assignments without cross-shop 'shop_ccr' leakage for Shop Managers or Shop Users, bulk-fetching staff-to-shop assignments in a single set-based usermeta query (zero N+1 loops), and retrieving shop import preview transients.
 * Compliance: Pure data layer — zero HTML echo, zero pure formatting helpers, zero dbDelta() install routines, zero DB/meta calls inside rendering loops, explicit autoload = false on option writes, omitted closing PHP tag.
 * Author: SYWAT Archery / TFAA
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Ensure default seed shop exists upon initialization when sywat_shops_list is empty.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_ensure_default_shop_exists' ) ) {
    function sywat_ensure_default_shop_exists() {
        $shops = get_option( 'sywat_shops_list', array() );
        if ( empty( $shops ) || ! is_array( $shops ) ) {
            $default_lines = array(
                array( 'day' => 'Saturday', 'time' => '10AM', 'name' => 'Saturday 10AM', 'cap_20yd' => 20, 'cap_cub' => 5 ),
                array( 'day' => 'Saturday', 'time' => '2PM',  'name' => 'Saturday 2PM',  'cap_20yd' => 20, 'cap_cub' => 5 ),
                array( 'day' => 'Sunday',   'time' => '10AM', 'name' => 'Sunday 10AM',   'cap_20yd' => 20, 'cap_cub' => 5 ),
                array( 'day' => 'Sunday',   'time' => '2PM',  'name' => 'Sunday 2PM',    'cap_20yd' => 20, 'cap_cub' => 5 ),
            );
            $shops = array(
                'shop_ccr' => array(
                    'id'            => 'shop_ccr',
                    'name'          => 'Cinnamon Creek Ranch',
                    'district'      => 'District 5',
                    'facilities'    => array( 'pro_shop', 'indoor_range', '3d_range' ),
                    'contact'       => 'Hannah Lange / Beau Brennan',
                    'email'         => 'events@cinnamoncreekranch.com / beau@cinnamoncreekranch.com',
                    'phone'         => '817-439-8998',
                    'address_1'     => '13795 Old Denton Rd',
                    'address_2'     => '',
                    'city'          => 'Roanoke',
                    'state'         => 'TX - Texas',
                    'zip'           => '76262',
                    'default_lines' => $default_lines,
                    'created_at'    => current_time( 'mysql' ),
                ),
            );
            update_option( 'sywat_shops_list', $shops, false );
            wp_cache_delete( 'sywat_shops_list', 'options' );
            sywat_get_shops( true );
        }
    }
}
add_action( 'init', 'sywat_ensure_default_shop_exists' );

/**
 * Retrieve all configured Archery Shops & Clubs sorted alphabetically by location name.
 * Cached statically per request for O(1) repeated access across modules.
 *
 * @param bool $force_refresh Force reload from wp_options after a mutation.
 * @return array              Associative array of shop_id => shop configuration array.
 */
if ( ! function_exists( 'sywat_get_shops' ) ) {
    function sywat_get_shops( $force_refresh = false ) {
        static $cached_shops = null;

        if ( ! $force_refresh && null !== $cached_shops ) {
            return $cached_shops;
        }

        $shops = get_option( 'sywat_shops_list', array() );
        if ( ! is_array( $shops ) ) {
            $shops = array();
        }

        if ( count( $shops ) > 1 ) {
            uasort( $shops, function( $a, $b ) {
                $name_a = isset( $a['name'] ) ? (string) $a['name'] : '';
                $name_b = isset( $b['name'] ) ? (string) $b['name'] : '';
                return strcasecmp( $name_a, $name_b );
            } );
        }

        $cached_shops = $shops;
        return $cached_shops;
    }
}

/**
 * Alias wrapper for callers invoking sywat_get_all_shops() across tournament & helper layers.
 *
 * @param bool $force_refresh Force reload from wp_options.
 * @return array              Associative array of shop_id => shop configuration array.
 */
if ( ! function_exists( 'sywat_get_all_shops' ) ) {
    function sywat_get_all_shops( $force_refresh = false ) {
        return sywat_get_shops( $force_refresh );
    }
}

/**
 * Persist the master shops directory sorted alphabetically with explicit autoload = false,
 * invalidate option object caches, and refresh the per-request static cache.
 *
 * @param array $shops Associative array of shop records keyed by shop_id.
 * @return bool        True if option value changed and was updated, false otherwise.
 */
if ( ! function_exists( 'sywat_save_shops_list' ) ) {
    function sywat_save_shops_list( $shops ) {
        if ( ! is_array( $shops ) ) {
            return false;
        }

        if ( count( $shops ) > 1 ) {
            uasort( $shops, function( $a, $b ) {
                $name_a = isset( $a['name'] ) ? (string) $a['name'] : '';
                $name_b = isset( $b['name'] ) ? (string) $b['name'] : '';
                return strcasecmp( $name_a, $name_b );
            } );
        }

        $updated = update_option( 'sywat_shops_list', $shops, false );
        wp_cache_delete( 'sywat_shops_list', 'options' );
        sywat_get_shops( true );
        return $updated;
    }
}

/**
 * Resolve a target or current user's canonical assigned shop_id.
 * Reads sywat_shop_id user meta (plus legacy meta aliases), normalizes it against $all_shops via
 * sywat_resolve_canonical_shop_id(), and provides a safe email-match recovery fallback for Shop Managers
 * or Shop Users whose sywat_shop_id meta was cleared during a profile edit while their email matches
 * an official primary or additional contact on a shop record.
 *
 * @param int   $user_id   Optional target user ID (0 defaults to current logged-in user).
 * @param array $all_shops Optional pre-fetched shops directory map.
 * @return string          Canonical shop_id key from $all_shops, or empty string when unassigned.
 */
if ( ! function_exists( 'sywat_get_user_shop_id' ) ) {
    function sywat_get_user_shop_id( $user_id = 0, $all_shops = array() ) {
        $user = ( intval( $user_id ) > 0 ) ? get_userdata( intval( $user_id ) ) : wp_get_current_user();
        if ( ! $user || empty( $user->ID ) ) {
            return '';
        }

        $uid   = intval( $user->ID );
        $shops = ( ! empty( $all_shops ) && is_array( $all_shops ) ) ? $all_shops : sywat_get_shops();

        $raw_shop = '';
        foreach ( array( 'sywat_shop_id', 'sywat_member_shop_id', 'assigned_shop_id', 'shop_id' ) as $meta_key ) {
            $meta_val = get_user_meta( $uid, $meta_key, true );
            if ( is_scalar( $meta_val ) && trim( (string) $meta_val ) !== '' ) {
                $raw_shop = trim( (string) $meta_val );
                break;
            }
        }

        if ( $raw_shop !== '' ) {
            return function_exists( 'sywat_resolve_canonical_shop_id' )
                ? sywat_resolve_canonical_shop_id( $raw_shop, $shops )
                : $raw_shop;
        }

        // Safe contact-email recovery strictly for shop-role accounts with missing sywat_shop_id meta
        $u_roles      = array_map( 'strtolower', (array) $user->roles );
        $is_shop_role = in_array( 'sywat_shop_manager', $u_roles, true ) || in_array( 'sywat_shop_user', $u_roles, true );
        $user_email   = ! empty( $user->user_email ) ? strtolower( trim( (string) $user->user_email ) ) : '';

        if ( $is_shop_role && $user_email !== '' && ! empty( $shops ) ) {
            foreach ( $shops as $s_id => $s_data ) {
                if ( ! is_array( $s_data ) ) {
                    continue;
                }
                if ( ! empty( $s_data['email'] ) ) {
                    $emails = preg_split( '/[\s,\/;]+/', strtolower( (string) $s_data['email'] ) );
                    if ( is_array( $emails ) && in_array( $user_email, $emails, true ) ) {
                        return (string) $s_id;
                    }
                }
                if ( ! empty( $s_data['additional_contacts'] ) && is_array( $s_data['additional_contacts'] ) ) {
                    foreach ( $s_data['additional_contacts'] as $ac ) {
                        if ( is_array( $ac ) && ! empty( $ac['email'] ) && strtolower( trim( (string) $ac['email'] ) ) === $user_email ) {
                            return (string) $s_id;
                        }
                    }
                }
            }
        }

        return '';
    }
}

/**
 * Resolve the effective shop_id for the current logged-in user across portals and desks.
 * - Statewide roles (sywat_can_view_all_shops() === true) may switch shop context via sywat_shop_filter
 *   and fall back to their assigned shop (or 'shop_ccr' default view when unassigned).
 * - Scoped shop roles (sywat_can_view_all_shops() === false, e.g., Shop Manager / Shop User) resolve
 *   strictly to their canonical assigned shop_id and NEVER leak 'shop_ccr' when unassigned.
 *
 * @return string Canonical shop_id, or empty string for an unassigned scoped user.
 */
if ( ! function_exists( 'sywat_get_current_user_shop_id' ) ) {
    function sywat_get_current_user_shop_id() {
        if ( ! is_user_logged_in() ) {
            return '';
        }

        $user = wp_get_current_user();
        if ( ! $user || empty( $user->ID ) ) {
            return '';
        }

        $shops        = sywat_get_shops();
        $can_view_all = function_exists( 'sywat_can_view_all_shops' )
            ? sywat_can_view_all_shops( $user->ID )
            : ( function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons( $user->ID ) );

        if ( $can_view_all && ! empty( $_REQUEST['sywat_shop_filter'] ) ) {
            $req_shop = trim( sanitize_text_field( wp_unslash( $_REQUEST['sywat_shop_filter'] ) ) );
            if ( $req_shop !== '' ) {
                return function_exists( 'sywat_resolve_canonical_shop_id' )
                    ? sywat_resolve_canonical_shop_id( $req_shop, $shops )
                    : $req_shop;
            }
        }

        $assigned_shop = sywat_get_user_shop_id( $user->ID, $shops );
        if ( $assigned_shop !== '' ) {
            return $assigned_shop;
        }

        if ( $can_view_all ) {
            if ( isset( $shops['shop_ccr'] ) ) {
                return 'shop_ccr';
            }
            if ( ! empty( $shops ) ) {
                reset( $shops );
                return (string) key( $shops );
            }
        }

        return '';
    }
}

/**
 * Bulk-fetch all eligible shop staff users (sywat_shop_manager, sywat_shop_user) and their canonical
 * sywat_shop_id assignments in a single set-based SQL usermeta query (zero N+1 get_user_meta loops).
 *
 * @param array $all_shops Optional pre-fetched shops directory map for canonical shop_id resolution.
 * @return array{
 *     users: WP_User[],
 *     user_shop_map: array<int, string>,
 *     counts_by_shop: array<string, int>
 * }
 */
if ( ! function_exists( 'sywat_shops_get_staff_directory_data' ) ) {
    function sywat_shops_get_staff_directory_data( $all_shops = array() ) {
        global $wpdb;

        $shops = ( ! empty( $all_shops ) && is_array( $all_shops ) ) ? $all_shops : sywat_get_shops();
        $users = get_users(
            array(
                'role__in' => array( 'sywat_shop_manager', 'sywat_shop_user' ),
                'orderby'  => 'display_name',
            )
        );

        $user_shop_map  = array();
        $counts_by_shop = array();

        if ( empty( $users ) || ! is_array( $users ) ) {
            return array(
                'users'          => array(),
                'user_shop_map'  => $user_shop_map,
                'counts_by_shop' => $counts_by_shop,
            );
        }

        $user_ids = array();
        foreach ( $users as $u ) {
            if ( isset( $u->ID ) && intval( $u->ID ) > 0 ) {
                $uid                   = intval( $u->ID );
                $user_ids[]            = $uid;
                $user_shop_map[ $uid ] = '';
            }
        }

        if ( ! empty( $user_ids ) ) {
            $has_resolver = function_exists( 'sywat_resolve_canonical_shop_id' );

            foreach ( array_chunk( $user_ids, 250 ) as $id_chunk ) {
                $placeholders = implode( ', ', array_fill( 0, count( $id_chunk ), '%d' ) );
                $params       = array_merge( array( 'sywat_shop_id' ), $id_chunk );
                $rows         = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND user_id IN ({$placeholders})",
                        $params
                    )
                );

                if ( is_array( $rows ) ) {
                    foreach ( $rows as $row ) {
                        $uid     = isset( $row->user_id ) ? intval( $row->user_id ) : 0;
                        $raw_val = isset( $row->meta_value ) ? trim( (string) $row->meta_value ) : '';
                        if ( $uid <= 0 || $raw_val === '' ) {
                            continue;
                        }

                        $canonical_shop        = $has_resolver
                            ? sywat_resolve_canonical_shop_id( $raw_val, $shops )
                            : $raw_val;
                        $user_shop_map[ $uid ] = $canonical_shop;

                        if ( $canonical_shop !== '' ) {
                            if ( ! isset( $counts_by_shop[ $canonical_shop ] ) ) {
                                $counts_by_shop[ $canonical_shop ] = 0;
                            }
                            $counts_by_shop[ $canonical_shop ]++;
                        }
                    }
                }
            }
        }

        return array(
            'users'          => $users,
            'user_shop_map'  => $user_shop_map,
            'counts_by_shop' => $counts_by_shop,
        );
    }
}

/**
 * Retrieve the active 2-step shop import preview transient for a user.
 *
 * @param int $user_id Optional WordPress user ID (0 defaults to current logged-in user).
 * @return array|false Cached import preview payload, or false when none is active.
 */
if ( ! function_exists( 'sywat_shops_get_import_preview' ) ) {
    function sywat_shops_get_import_preview( $user_id = 0 ) {
        $uid = ( intval( $user_id ) > 0 ) ? intval( $user_id ) : get_current_user_id();
        if ( $uid <= 0 ) {
            return false;
        }
        return get_transient( 'sywat_shop_import_preview_' . $uid );
    }
}
