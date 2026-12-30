<?php
/**
 * Sub-Module: Member & Board Data Retrieval & Calculation Engines
 * Path: includes/members/members-data.php
 * Description: Centralized data layer for the Member Management sub-module. Handles WP_User queries, bulk scalar SQL pre-fetching with transient caching for 10,000+ record scalability, O(1) in-memory hashtable index generation, unified flat archer dataset generation (combining primary WP_User accounts, household dependent sub-profiles, and unassigned pool archers) with hoisted "LastName, FirstName" surname sort keys while preserving canonical "FirstName LastName" display_name values, O(1) member record lookup by exact and First+Last name/contact, hierarchy-sorted board member retrieval (merging position meta and officer role accounts), and pure statistical calculation engines for TFAA membership counts.
 * Compliance: Zero HTML layout output. Pure data arrays and scalar return values. Adheres to Dual Data & Helper File Separation Mandate. Omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 6.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_get_all_tfaa_members' ) ) {
    /**
     * Retrieve registered TFAA primary members matching custom system roles, shop managers, and administrators.
     *
     * @return array List of WP_User objects.
     */
    function sywat_get_all_tfaa_members() {
        $allowed_roles = array(
            'tfaa_member', 'tfaa_president', 'tfaa_vice_president', 'tfaa_treasurer', 
            'tfaa_secretary', 'tfaa_tournament_director', 'tfaa_social_media_director', 
            'tfaa_webmaster', 'tfaa_field_governor', 'sywat_shop_manager', 
            'sywat_shop_user', 'administrator'
        );

        return get_users( array(
            'role__in' => $allowed_roles,
            'orderby'  => 'display_name',
            'order'    => 'ASC',
        ) );
    }
}

if ( ! function_exists( 'sywat_get_bulk_member_directory_records' ) ) {
    /**
     * Bulk scalar SQL retrieval of all Member Directory archers (Primary Heads of Household,
     * Household Dependents, and Unassigned Pool Archers) cached in a 15-minute transient.
     * Executes only 2 scalar SQL queries with zero WP_User ORM hydration for 10,000+ record scale.
     *
     * @return array List of lightweight scalar archer associative arrays.
     */
    function sywat_get_bulk_member_directory_records() {
        $cached = get_transient( 'sywat_member_directory_index_cache' );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        global $wpdb;

        $allowed_roles = array(
            'tfaa_member', 'tfaa_president', 'tfaa_vice_president', 'tfaa_treasurer',
            'tfaa_secretary', 'tfaa_tournament_director', 'tfaa_social_media_director',
            'tfaa_webmaster', 'tfaa_field_governor', 'sywat_shop_manager',
            'sywat_shop_user', 'administrator',
        );

        $user_rows = $wpdb->get_results( "SELECT ID, display_name, user_email FROM {$wpdb->users}" );
        $users_map = array();
        if ( ! empty( $user_rows ) ) {
            foreach ( $user_rows as $u_row ) {
                $uid = intval( $u_row->ID );
                if ( $uid > 0 ) {
                    $users_map[ $uid ] = array(
                        'display_name' => trim( (string) $u_row->display_name ),
                        'email'        => trim( (string) $u_row->user_email ),
                    );
                }
            }
        }

        $cap_key   = $wpdb->prefix . 'capabilities';
        $meta_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN (%s, 'sywat_phone', 'sywat_gender', 'sywat_dob', 'sywat_is_pro', 'sywat_household_dependents')",
                $cap_key
            )
        );

        $meta_by_user = array();
        $dep_blobs    = array();
        if ( ! empty( $meta_rows ) ) {
            foreach ( $meta_rows as $m_row ) {
                $uid  = intval( $m_row->user_id );
                $mkey = (string) $m_row->meta_key;
                if ( $mkey === 'sywat_household_dependents' ) {
                    if ( $m_row->meta_value !== '' && $m_row->meta_value !== 'a:0:{}' ) {
                        $dep_blobs[ $uid ] = $m_row->meta_value;
                    }
                } else {
                    $meta_by_user[ $uid ][ $mkey ] = $m_row->meta_value;
                }
            }
        }

        $records = array();

        foreach ( $users_map as $uid => $u_info ) {
            $raw_caps = isset( $meta_by_user[ $uid ][ $cap_key ] ) ? maybe_unserialize( $meta_by_user[ $uid ][ $cap_key ] ) : array();
            if ( ! is_array( $raw_caps ) || empty( $raw_caps ) ) {
                continue;
            }
            if ( empty( array_intersect( $allowed_roles, array_keys( array_filter( $raw_caps ) ) ) ) || $u_info['display_name'] === '' ) {
                continue;
            }

            $records[] = array(
                'account_type' => 'head',
                'user_id'      => $uid,
                'head_user_id' => $uid,
                'display_name' => $u_info['display_name'],
                'email'        => $u_info['email'],
                'phone'        => isset( $meta_by_user[ $uid ]['sywat_phone'] ) ? trim( (string) $meta_by_user[ $uid ]['sywat_phone'] ) : '',
                'gender'       => isset( $meta_by_user[ $uid ]['sywat_gender'] ) ? trim( (string) $meta_by_user[ $uid ]['sywat_gender'] ) : '',
                'dob'          => isset( $meta_by_user[ $uid ]['sywat_dob'] ) ? trim( (string) $meta_by_user[ $uid ]['sywat_dob'] ) : '',
                'is_pro'       => isset( $meta_by_user[ $uid ]['sywat_is_pro'] ) ? trim( (string) $meta_by_user[ $uid ]['sywat_is_pro'] ) : 'no',
            );
        }

        foreach ( $dep_blobs as $head_id => $blob ) {
            $deps = maybe_unserialize( $blob );
            if ( ! is_array( $deps ) || empty( $deps ) ) {
                continue;
            }
            $head_email = isset( $users_map[ $head_id ]['email'] ) ? $users_map[ $head_id ]['email'] : '';
            $head_phone = isset( $meta_by_user[ $head_id ]['sywat_phone'] ) ? trim( (string) $meta_by_user[ $head_id ]['sywat_phone'] ) : '';

            foreach ( $deps as $d ) {
                if ( ! is_array( $d ) ) {
                    continue;
                }
                $fn   = isset( $d['first_name'] ) ? trim( (string) $d['first_name'] ) : '';
                $ln   = isset( $d['last_name'] ) ? trim( (string) $d['last_name'] ) : '';
                $name = ! empty( $d['display_name'] ) ? trim( (string) $d['display_name'] ) : trim( $fn . ' ' . $ln );
                if ( $name === '' ) {
                    continue;
                }

                $records[] = array(
                    'account_type' => 'dependent',
                    'user_id'      => 0,
                    'head_user_id' => $head_id,
                    'display_name' => $name,
                    'email'        => ! empty( $d['email'] ) ? trim( (string) $d['email'] ) : $head_email,
                    'phone'        => ! empty( $d['phone'] ) ? trim( (string) $d['phone'] ) : $head_phone,
                    'gender'       => isset( $d['gender'] ) ? trim( (string) $d['gender'] ) : '',
                    'dob'          => isset( $d['dob'] ) ? trim( (string) $d['dob'] ) : '',
                    'is_pro'       => isset( $d['is_pro'] ) ? trim( (string) $d['is_pro'] ) : 'no',
                );
            }
        }

        $unassigned_pool = get_option( 'sywat_unassigned_archers', array() );
        if ( is_array( $unassigned_pool ) && ! empty( $unassigned_pool ) ) {
            foreach ( $unassigned_pool as $u_item ) {
                if ( ! is_array( $u_item ) ) {
                    continue;
                }
                $fn   = isset( $u_item['first_name'] ) ? trim( (string) $u_item['first_name'] ) : '';
                $ln   = isset( $u_item['last_name'] ) ? trim( (string) $u_item['last_name'] ) : '';
                $name = ! empty( $u_item['display_name'] ) ? trim( (string) $u_item['display_name'] ) : trim( $fn . ' ' . $ln );
                if ( $name === '' ) {
                    continue;
                }

                $records[] = array(
                    'account_type' => 'unassigned',
                    'user_id'      => 0,
                    'head_user_id' => 0,
                    'display_name' => $name,
                    'email'        => isset( $u_item['email'] ) ? trim( (string) $u_item['email'] ) : '',
                    'phone'        => isset( $u_item['phone'] ) ? trim( (string) $u_item['phone'] ) : '',
                    'gender'       => isset( $u_item['gender'] ) ? trim( (string) $u_item['gender'] ) : '',
                    'dob'          => isset( $u_item['dob'] ) ? trim( (string) $u_item['dob'] ) : '',
                    'is_pro'       => isset( $u_item['is_pro'] ) ? trim( (string) $u_item['is_pro'] ) : 'no',
                );
            }
        }

        set_transient( 'sywat_member_directory_index_cache', $records, 15 * MINUTE_IN_SECONDS );
        return $records;
    }
}

if ( ! function_exists( 'sywat_get_all_flat_archers' ) ) {
    /**
     * Build unified flat array of ALL archers (Heads of Household, Dependents, and Unassigned Pool Archers),
     * sorted alphabetically by Surname ("LastName, FirstName") while preserving canonical 'display_name' ("FirstName LastName").
     *
     * @return array Standardized list of archer associative arrays.
     */
    function sywat_get_all_flat_archers() {
        global $wpdb;
        $all_archers      = array();
        $head_name_map    = array();
        $has_lf_formatter = function_exists( 'sywat_format_name_last_first' );

        // 1. Primary WP_User Accounts (Heads of Household)
        $primary_users = sywat_get_all_tfaa_members();
        if ( ! empty( $primary_users ) && is_array( $primary_users ) ) {
            foreach ( $primary_users as $pu ) {
                if ( ! $pu instanceof WP_User ) continue;
                $uid = intval( $pu->ID );
                
                // Populate O(1) lookup map for dependent loop
                $head_name_map[ $uid ] = $pu->display_name;

                $all_archers[] = array(
                    'account_type'    => 'head',
                    'user_id'         => $uid,
                    'system_id'       => function_exists( 'sywat_get_user_system_id' ) ? sywat_get_user_system_id( $uid ) : 'WP-' . $uid,
                    'first_name'      => get_user_meta( $uid, 'first_name', true ) ? get_user_meta( $uid, 'first_name', true ) : $pu->first_name,
                    'last_name'       => get_user_meta( $uid, 'last_name', true ) ? get_user_meta( $uid, 'last_name', true ) : $pu->last_name,
                    'display_name'    => $pu->display_name,
                    'sort_name'       => $has_lf_formatter ? sywat_format_name_last_first( $pu->display_name ) : $pu->display_name,
                    'email'           => $pu->user_email,
                    'phone'           => get_user_meta( $uid, 'sywat_phone', true ),
                    'gender'          => get_user_meta( $uid, 'sywat_gender', true ),
                    'is_pro'          => get_user_meta( $uid, 'sywat_is_pro', true ),
                    'dob'             => get_user_meta( $uid, 'sywat_dob', true ),
                    'accommodations'  => get_user_meta( $uid, 'sywat_accommodations', true ),
                    'nfaa_number'     => get_user_meta( $uid, 'sywat_nfaa_number', true ),
                    'nfaa_expiration' => get_user_meta( $uid, 'sywat_nfaa_expiration', true ),
                    'head_user_id'    => $uid,
                    'head_name'       => $pu->display_name,
                    'wp_user_obj'     => $pu,
                );
            }
        }

        // 2. Household Dependents (Stored in User Meta)
        $dep_meta_rows = $wpdb->get_results(
            "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'sywat_household_dependents' AND meta_value != '' AND meta_value != 'a:0:{}'"
        );

        if ( ! empty( $dep_meta_rows ) ) {
            foreach ( $dep_meta_rows as $row ) {
                $head_id = intval( $row->user_id );
                
                // O(1) Hashtable lookup to prevent N+1 query loop
                if ( isset( $head_name_map[ $head_id ] ) ) {
                    $head_name = $head_name_map[ $head_id ];
                } else {
                    // Fallback only if Head was stripped of their role but retained dependents
                    $head_user = get_userdata( $head_id );
                    $head_name = $head_user ? $head_user->display_name : 'Primary Account';
                }
                
                $deps = maybe_unserialize( $row->meta_value );

                if ( is_array( $deps ) && ! empty( $deps ) ) {
                    foreach ( $deps as $d ) {
                        $fn   = isset( $d['first_name'] ) ? $d['first_name'] : '';
                        $ln   = isset( $d['last_name'] ) ? $d['last_name'] : '';
                        $name = isset( $d['display_name'] ) ? $d['display_name'] : trim( $fn . ' ' . $ln );

                        if ( empty( $fn ) && empty( $ln ) ) continue;

                        $all_archers[] = array(
                            'account_type'    => 'dependent',
                            'user_id'         => 0,
                            'system_id'       => isset( $d['system_id'] ) ? $d['system_id'] : '',
                            'first_name'      => $fn,
                            'last_name'       => $ln,
                            'display_name'    => $name,
                            'sort_name'       => $has_lf_formatter ? sywat_format_name_last_first( $name ) : $name,
                            'email'           => isset( $d['email'] ) ? $d['email'] : '',
                            'phone'           => isset( $d['phone'] ) ? $d['phone'] : '',
                            'gender'          => isset( $d['gender'] ) ? $d['gender'] : 'unassigned',
                            'is_pro'          => isset( $d['is_pro'] ) ? $d['is_pro'] : 'no',
                            'dob'             => isset( $d['dob'] ) ? $d['dob'] : '',
                            'accommodations'  => isset( $d['accommodations'] ) ? $d['accommodations'] : 'none',
                            'nfaa_number'     => isset( $d['nfaa_number'] ) ? $d['nfaa_number'] : '',
                            'nfaa_expiration' => isset( $d['nfaa_expiration'] ) ? $d['nfaa_expiration'] : '',
                            'head_user_id'    => $head_id,
                            'head_name'       => $head_name,
                            'wp_user_obj'     => null,
                        );
                    }
                }
            }
        }

        // 3. Unassigned Pool Archers (Stored in Option Array)
        $unassigned_pool = get_option( 'sywat_unassigned_archers', array() );
        if ( is_array( $unassigned_pool ) && ! empty( $unassigned_pool ) ) {
            foreach ( $unassigned_pool as $sys_id => $u_item ) {
                $fn   = isset( $u_item['first_name'] ) ? $u_item['first_name'] : '';
                $ln   = isset( $u_item['last_name'] ) ? $u_item['last_name'] : '';
                $name = isset( $u_item['display_name'] ) ? $u_item['display_name'] : trim( $fn . ' ' . $ln );

                if ( empty( $fn ) && empty( $ln ) ) continue;

                $all_archers[] = array(
                    'account_type'    => 'unassigned',
                    'user_id'         => 0,
                    'system_id'       => $sys_id,
                    'first_name'      => $fn,
                    'last_name'       => $ln,
                    'display_name'    => $name,
                    'sort_name'       => $has_lf_formatter ? sywat_format_name_last_first( $name ) : $name,
                    'email'           => isset( $u_item['email'] ) ? $u_item['email'] : '',
                    'phone'           => isset( $u_item['phone'] ) ? $u_item['phone'] : '',
                    'gender'          => isset( $u_item['gender'] ) ? $u_item['gender'] : 'unassigned',
                    'is_pro'          => isset( $u_item['is_pro'] ) ? $u_item['is_pro'] : 'no',
                    'dob'             => isset( $u_item['dob'] ) ? $u_item['dob'] : '',
                    'accommodations'  => isset( $u_item['accommodations'] ) ? $u_item['accommodations'] : 'none',
                    'nfaa_number'     => isset( $u_item['nfaa_number'] ) ? $u_item['nfaa_number'] : '',
                    'nfaa_expiration' => isset( $u_item['nfaa_expiration'] ) ? $u_item['nfaa_expiration'] : '',
                    'head_user_id'    => 0,
                    'head_name'       => 'Unassigned Pool',
                    'wp_user_obj'     => null,
                );
            }
        }

        // Sort alphabetically by Surname ("LastName, FirstName")
        usort( $all_archers, function( $a, $b ) {
            $sort_a = isset( $a['sort_name'] ) ? $a['sort_name'] : $a['display_name'];
            $sort_b = isset( $b['sort_name'] ) ? $b['sort_name'] : $b['display_name'];
            return strcasecmp( $sort_a, $sort_b );
        } );

        return $all_archers;
    }
}

if ( ! function_exists( 'sywat_get_all_board_members' ) ) {
    /**
     * Retrieve all assigned TFAA Board Members pre-sorted by official organizational hierarchy rank.
     * Combines users holding sywat_board_positions meta and users assigned official officer/governor roles.
     *
     * @return array List of WP_User objects with board assignments sorted by rank.
     */
    function sywat_get_all_board_members() {
        $board_roles = array(
            'tfaa_president', 'tfaa_vice_president', 'tfaa_treasurer', 
            'tfaa_secretary', 'tfaa_tournament_director', 'tfaa_social_media_director', 
            'tfaa_webmaster', 'tfaa_field_governor'
        );

        $users_meta  = get_users( array( 'meta_key' => 'sywat_board_positions', 'meta_compare' => 'EXISTS' ) );
        $users_roles = get_users( array( 'role__in' => $board_roles ) );

        $combined_map = array();
        foreach ( array_merge( (array) $users_meta, (array) $users_roles ) as $u ) {
            if ( $u instanceof WP_User ) {
                $combined_map[ $u->ID ] = $u;
            }
        }

        $board_members = array_values( $combined_map );

        if ( function_exists( 'sywat_sort_board_members_by_hierarchy' ) && ! empty( $board_members ) ) {
            return sywat_sort_board_members_by_hierarchy( $board_members );
        }

        return $board_members;
    }
}

if ( ! function_exists( 'sywat_get_tfaa_member_statistics' ) ) {
    /**
     * Statistical calculation engine for Member Directory metrics.
     * Evaluates total, active, expired tallies, primary accounts, and unassigned count across all flat archer records.
     *
     * @param array|null $all_members Optional pre-fetched list of WP_User objects or flat archer arrays.
     * @return array Associative array containing 'total', 'active', 'expired', 'primary_count', and 'unassigned_count'.
     */
    function sywat_get_tfaa_member_statistics( $all_members = null ) {
        $flat_archers = sywat_get_all_flat_archers();

        $stat_total      = count( $flat_archers );
        $stat_active     = 0;
        $stat_expired    = 0;
        $primary_count   = 0;
        $unassigned_cnt  = 0;
        $today           = date( 'Y-m-d' );

        foreach ( $flat_archers as $arch ) {
            if ( $arch['account_type'] === 'head' ) {
                $primary_count++;
            } elseif ( $arch['account_type'] === 'unassigned' ) {
                $unassigned_cnt++;
            }

            $exp_date  = isset( $arch['nfaa_expiration'] ) ? trim( $arch['nfaa_expiration'] ) : '';
            $is_active = false;

            if ( ! empty( $exp_date ) && $exp_date !== '0000-00-00' ) {
                if ( $exp_date === '2099-12-31' || strtotime( $exp_date ) >= strtotime( $today ) ) {
                    $is_active = true;
                }
            }

            if ( $is_active ) {
                $stat_active++;
            } else {
                $stat_expired++;
            }
        }

        return array(
            'total'            => $stat_total,
            'active'           => $stat_active,
            'expired'          => $stat_expired,
            'primary_count'    => $primary_count,
            'unassigned_count' => $unassigned_cnt,
        );
    }
}

if ( ! function_exists( 'sywat_get_import_preview_db_maps' ) ) {
    /**
     * Bulk in-memory database lookup map generator for historical import audit previews.
     * Pre-fetches registered NFAA numbers and email addresses into O(1) hashtable sets.
     *
     * @return array Associative array with 'existing_nfaa_set' and 'existing_email_set'.
     */
    function sywat_get_import_preview_db_maps() {
        global $wpdb;

        $existing_nfaa_set = array();
        $nfaa_db_rows      = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'sywat_nfaa_number' AND meta_value != ''" );
        if ( ! empty( $nfaa_db_rows ) ) {
            $existing_nfaa_set = array_flip( array_map( 'trim', $nfaa_db_rows ) );
        }

        $existing_email_set = array();
        $email_db_rows      = $wpdb->get_col( "SELECT user_email FROM {$wpdb->users} WHERE user_email != ''" );
        if ( ! empty( $email_db_rows ) ) {
            $existing_email_set = array_flip( array_map( 'strtolower', array_map( 'trim', $email_db_rows ) ) );
        }

        return array(
            'existing_nfaa_set'  => $existing_nfaa_set,
            'existing_email_set' => $existing_email_set,
        );
    }
}

if ( ! function_exists( 'sywat_find_member_record_by_name' ) ) {
    /**
     * Retrieve a single Member Directory archer record by full name (with First+Last middle-initial folding
     * and optional email/phone tie-breaker) using O(1) static hashtable indexes built once per request
     * from sywat_get_bulk_member_directory_records().
     *
     * @param string $full_name Archer full name.
     * @param string $email     Optional email hint for duplicate-name disambiguation.
     * @param string $phone     Optional phone hint for duplicate-name disambiguation.
     * @return array|null       Standardized archer record array or null.
     */
    function sywat_find_member_record_by_name( $full_name, $email = '', $phone = '' ) {
        static $exact_index = null;
        static $fl_index    = null;

        $clean_name = trim( preg_replace( '/[[:space:]]+/', ' ', (string) $full_name ) );
        if ( $clean_name === '' ) {
            return null;
        }

        $build_keys = function( $raw ) {
            if ( function_exists( 'sywat_normalize_archer_match_keys' ) ) {
                return sywat_normalize_archer_match_keys( $raw );
            }
            $norm  = strtolower( trim( preg_replace( '/[[:space:]]+/', ' ', str_replace( '.', ' ', (string) $raw ) ) ) );
            $parts = $norm !== '' ? explode( ' ', $norm ) : array();
            return array(
                'exact' => $norm,
                'fl'    => ( count( $parts ) >= 2 ) ? ( reset( $parts ) . '___' . end( $parts ) ) : $norm,
            );
        };

        if ( $exact_index === null ) {
            $exact_index = array();
            $fl_index    = array();
            $records     = sywat_get_bulk_member_directory_records();

            foreach ( $records as $arch ) {
                if ( ! is_array( $arch ) || empty( $arch['display_name'] ) ) {
                    continue;
                }
                $keys = $build_keys( $arch['display_name'] );
                if ( $keys['exact'] !== '' ) {
                    $exact_index[ $keys['exact'] ][] = $arch;
                }
                if ( $keys['fl'] !== '' ) {
                    $fl_index[ $keys['fl'] ][] = $arch;
                }
            }
        }

        $query_keys = $build_keys( $clean_name );
        if ( $query_keys['exact'] === '' ) {
            return null;
        }

        $hint_email = strtolower( trim( (string) $email ) );
        $hint_phone = preg_replace( '/\D+/', '', (string) $phone );

        $disambiguate = function( $candidates ) use ( $hint_email, $hint_phone ) {
            if ( empty( $candidates ) ) {
                return null;
            }
            if ( count( $candidates ) === 1 ) {
                return $candidates[0];
            }
            if ( $hint_email !== '' || strlen( $hint_phone ) >= 7 ) {
                foreach ( $candidates as $cand ) {
                    $c_mail = isset( $cand['email'] ) ? trim( (string) $cand['email'] ) : '';
                    $c_tel  = isset( $cand['phone'] ) ? trim( (string) $cand['phone'] ) : '';
                    if ( ( $hint_email !== '' && strtolower( $c_mail ) === $hint_email )
                      || ( strlen( $hint_phone ) >= 7 && preg_replace( '/\D+/', '', $c_tel ) === $hint_phone ) ) {
                        return $cand;
                    }
                }
            }
            return null;
        };

        if ( ! empty( $exact_index[ $query_keys['exact'] ] ) ) {
            $matched = $disambiguate( $exact_index[ $query_keys['exact'] ] );
            return $matched ? $matched : $exact_index[ $query_keys['exact'] ][0];
        }

        if ( $query_keys['fl'] !== '' && ! empty( $fl_index[ $query_keys['fl'] ] ) ) {
            return $disambiguate( $fl_index[ $query_keys['fl'] ] );
        }

        return null;
    }
}

// ==========================================================================
// MEMBER IDENTITY, HOUSEHOLD CRUD & BOARD PERSISTENCE LAYER (MOVED FROM HELPERS)
// ==========================================================================

if ( ! function_exists( 'sywat_generate_unique_system_id' ) ) {
    /**
     * Generate a cryptographically random, globally unique internal System ID (SYW-XXXXXX)
     * verified against wp_usermeta via a lightweight scalar SQL lookup (zero WP_User hydration).
     *
     * @return string Unique System ID.
     */
    function sywat_generate_unique_system_id() {
        global $wpdb;
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $rand = '';
            for ( $i = 0; $i < 6; $i++ ) {
                $rand .= $chars[ wp_rand( 0, strlen( $chars ) - 1 ) ];
            }
            $sys_id = 'SYW-' . $rand;
            $exists = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'sywat_system_id' AND meta_value = %s LIMIT 1",
                    $sys_id
                )
            );
        } while ( ! empty( $exists ) );

        return $sys_id;
    }
}

if ( ! function_exists( 'sywat_get_user_system_id' ) ) {
    function sywat_get_user_system_id( $user_id ) {
        $user_id   = intval( $user_id );
        $system_id = get_user_meta( $user_id, 'sywat_system_id', true );

        if ( empty( $system_id ) && $user_id > 0 ) {
            $legacy_id = get_user_meta( $user_id, 'sywat_tfaa_number', true );
            $system_id = ! empty( $legacy_id ) ? $legacy_id : sywat_generate_unique_system_id();
            update_user_meta( $user_id, 'sywat_system_id', $system_id );
        }

        return $system_id;
    }
}

/**
 * Retrieve an archer's official NFAA ID number for display on rosters and tables.
 *
 * @param int $user_id WordPress User ID.
 * @return string NFAA ID number or 'Unassigned' if not set.
 */

if ( ! function_exists( 'sywat_get_user_nfaa_id' ) ) {
    function sywat_get_user_nfaa_id( $user_id ) {
        $user_id = intval( $user_id );
        $nfaa_id = get_user_meta( $user_id, 'sywat_nfaa_number', true );

        if ( empty( $nfaa_id ) ) {
            $nfaa_id = get_user_meta( $user_id, 'sywat_tfaa_number', true );
        }

        return ! empty( $nfaa_id ) ? $nfaa_id : 'Unassigned';
    }
}

/**
 * Format user board positions into readable labels.
 *
 * @param int $user_id WordPress User ID.
 * @return array Associative array of position keys to human-readable titles.
 */

if ( ! function_exists( 'sywat_get_user_board_position_labels' ) ) {
    function sywat_get_user_board_position_labels( $user_id ) {
        $positions = get_user_meta( $user_id, 'sywat_board_positions', true );
        if ( ! is_array( $positions ) || empty( $positions ) ) {
            return array();
        }

        $all_positions = function_exists( 'sywat_get_tfaa_board_positions_list' ) ? sywat_get_tfaa_board_positions_list() : array();
        $labels        = array();

        foreach ( $positions as $pos_key ) {
            if ( isset( $all_positions[ $pos_key ] ) ) {
                $labels[ $pos_key ] = $all_positions[ $pos_key ];
            }
        }

        return $labels;
    }
}

/**
 * Single-Source-of-Truth dictionary mapping board position keys to WordPress User Role slugs.
 *
 * @return array Associative array of board position keys to WP Role slugs.
 */

if ( ! function_exists( 'sywat_sort_board_members_by_hierarchy' ) ) {
    function sywat_sort_board_members_by_hierarchy( array $board_members ) {
        if ( empty( $board_members ) ) {
            return array();
        }

        // Executive Officer canonical rank weights
        $base_weights = array(
            'tfaa_president'             => 1,  'president'           => 1,
            'tfaa_vice_president'        => 2,  'vice_president'      => 2,
            'tfaa_secretary'             => 3,  'secretary'           => 3,
            'tfaa_treasurer'             => 4,  'treasurer'           => 4,
            'tfaa_social_media_director' => 5,  'tfaa_social_media'   => 5, 'social_media' => 5,
            'tfaa_webmaster'             => 6,  'webmaster'           => 6,
            'tfaa_tournament_director'   => 7,  'tournament_director' => 7,
        );

        // HOISTING: Map and pre-calculate weights in O(N) time to prevent O(N log N) database queries
        $mapped_members = array();
        foreach ( $board_members as $item ) {
            $id  = is_object( $item ) ? ( isset( $item->ID ) ? $item->ID : 0 ) : ( isset( $item['ID'] ) ? $item['ID'] : 0 );
            $pos = is_object( $item ) && isset( $item->positions )
                ? (array) $item->positions
                : ( is_array( $item ) && isset( $item['positions'] ) ? (array) $item['positions'] : array() );

            // Single pass database query resolution
            if ( $id > 0 ) {
                $meta_pos = get_user_meta( $id, 'sywat_board_positions', true );
                if ( ! empty( $meta_pos ) && is_array( $meta_pos ) ) {
                    $pos = array_merge( $pos, $meta_pos );
                }
                $u_obj = get_userdata( $id );
                if ( $u_obj && ! empty( $u_obj->roles ) ) {
                    $pos = array_merge( $pos, (array) $u_obj->roles );
                }
                if ( function_exists( 'sywat_get_user_board_position_labels' ) ) {
                    $formatted_labels = sywat_get_user_board_position_labels( $id );
                    if ( ! empty( $formatted_labels ) ) {
                        $pos = array_merge( $pos, array_keys( $formatted_labels ), array_values( $formatted_labels ) );
                    }
                }
            }

            $min_weight = 999;
            foreach ( $pos as $p ) {
                $p_clean = strtolower( trim( (string) $p ) );

                // Evaluate Executive Officers (Weights 1 - 7)
                if ( isset( $base_weights[ $p_clean ] ) && $base_weights[ $p_clean ] < $min_weight ) {
                    $min_weight = $base_weights[ $p_clean ];
                    continue;
                }

                // Evaluate Field Governor Districts 1 - 7 (Weights 8 - 14)
                if ( preg_match( '/(?:field[_\-\s]*governor|district)[_\-\s]*([1-7])/i', $p_clean, $matches ) ) {
                    $district_num = intval( $matches[1] );
                    $dist_weight  = 7 + $district_num; // District 1 = 8 ... District 7 = 14
                    if ( $dist_weight < $min_weight ) {
                        $min_weight = $dist_weight;
                    }
                } elseif ( strpos( $p_clean, 'field_governor' ) !== false || strpos( $p_clean, 'governor' ) !== false ) {
                    // Generic Field Governor Fallback (Weight 15)
                    if ( 15 < $min_weight ) {
                        $min_weight = 15;
                    }
                }
            }

            $name = is_object( $item )
                ? ( isset( $item->display_name ) ? $item->display_name : '' )
                : ( isset( $item['display_name'] ) ? $item['display_name'] : '' );

            $mapped_members[] = array(
                'original' => $item,
                'weight'   => $min_weight,
                'name'     => $name,
            );
        }

        // O(1) Memory Sort using pre-calculated weights (No Database Hits)
        usort( $mapped_members, function( $a, $b ) {
            if ( $a['weight'] !== $b['weight'] ) {
                return ( $a['weight'] < $b['weight'] ) ? -1 : 1;
            }
            return strcasecmp( $a['name'], $b['name'] );
        } );

        return array_column( $mapped_members, 'original' );
    }
}

/**
 * Calculate NFAA Age Division based on exact Date of Birth and Tournament Date.
 *
 * @param string      $dob_string      Date of birth in YYYY-MM-DD format.
 * @param string|null $tournament_date Optional comparison date (defaults to today).
 * @return string Eligible NFAA Age Division name.
 */

if ( ! function_exists( 'sywat_get_member_nfaa_status' ) ) {
    function sywat_get_member_nfaa_status( $user_id_or_date ) {
        $expiration           = '';
        $is_active            = false;
        $system_account_label = '';
        $has_membership_role  = true;

        if ( is_numeric( $user_id_or_date ) && intval( $user_id_or_date ) > 0 ) {
            $user_id    = intval( $user_id_or_date );
            $user_obj   = get_userdata( $user_id );
            $user_roles = $user_obj ? (array) $user_obj->roles : array();

            // STRICT EXPLICIT SHOOTING ROLES ONLY - DO NOT CALL sywat_get_custom_roles_slugs()
            $qualifying_roles = array(
                'tfaa_member',
                'tfaa_president',
                'tfaa_vice_president',
                'tfaa_treasurer',
                'tfaa_secretary',
                'tfaa_tournament_director',
                'tfaa_social_media_director',
                'tfaa_webmaster',
                'tfaa_field_governor',
            );

            // Step 1: Evaluate roles FIRST
            $has_membership_role = false;
            foreach ( $user_roles as $r ) {
                $r_clean = strtolower( $r );
                if ( in_array( $r_clean, $qualifying_roles, true ) ) {
                    $has_membership_role = true;
                }
                if ( strpos( $r_clean, 'shop' ) !== false || strpos( $r_clean, 'club' ) !== false ) {
                    $system_account_label = 'Shop / Club';
                }
            }

            // Step 2: GUARANTEED SHORT-CIRCUIT FOR NON-SHOOTING ROLES
            if ( ! $has_membership_role ) {
                if ( ! empty( $system_account_label ) ) {
                    return array(
                        'status'               => $system_account_label,
                        'expiration'           => 'System Account',
                        'raw_date'             => '',
                        'badge_class'          => 'sywat-badge-checkedin',
                        'is_active'            => false,
                        'system_account_label' => $system_account_label,
                        'has_membership_role'  => false,
                    );
                }

                return array(
                    'status'               => 'Non-Member',
                    'expiration'           => '—',
                    'raw_date'             => '',
                    'badge_class'          => 'sywat-badge-muted',
                    'is_active'            => false,
                    'system_account_label' => '',
                    'has_membership_role'  => false,
                );
            }

            // Step 3: Only fetch database meta IF user explicitly has a shooting member role
            $expiration = get_user_meta( $user_id, 'sywat_nfaa_expiration', true );
            $nfaa_id    = get_user_meta( $user_id, 'sywat_nfaa_number', true );

            if ( empty( $expiration ) && empty( $nfaa_id ) ) {
                $legacy_flag = get_user_meta( $user_id, 'sywat_is_nfaa_member', true );
                $is_active   = ( $legacy_flag === 'yes' );

                return array(
                    'status'               => $is_active ? 'Active' : 'Expired',
                    'expiration'           => '—',
                    'raw_date'             => '',
                    'badge_class'          => $is_active ? 'sywat-badge-open' : 'sywat-badge-muted',
                    'is_active'            => $is_active,
                    'system_account_label' => $system_account_label,
                    'has_membership_role'  => true,
                );
            }
        } elseif ( is_string( $user_id_or_date ) ) {
            $expiration = sanitize_text_field( $user_id_or_date );
        }

        if ( empty( $expiration ) ) {
            return array(
                'status'               => 'Expired',
                'expiration'           => '—',
                'raw_date'             => '',
                'badge_class'          => 'sywat-badge-muted',
                'is_active'            => false,
                'system_account_label' => $system_account_label,
                'has_membership_role'  => $has_membership_role,
            );
        }

        $exp_timestamp   = strtotime( $expiration );
        $today_timestamp = strtotime( date( 'Y-m-d' ) );
        $is_active       = ( $exp_timestamp >= $today_timestamp );

        return array(
            'status'               => $is_active ? 'Active' : 'Expired',
            'expiration'           => ( $exp_timestamp > 0 ) ? date( 'M j, Y', $exp_timestamp ) : '—',
            'raw_date'             => $expiration,
            'badge_class'          => $is_active ? 'sywat-badge-open' : 'sywat-badge-muted',
            'is_active'            => $is_active,
            'system_account_label' => $system_account_label,
            'has_membership_role'  => $has_membership_role,
        );
    }
}

/**
 * Retrieve all linked household dependent sub-profiles under a Primary Account Holder.
 *
 * @param int $primary_user_id WordPress User ID of Primary Account Holder.
 * @return array Sorted array of associative arrays representing dependent sub-profiles.
 */

if ( ! function_exists( 'sywat_get_linked_household_members' ) ) {
    function sywat_get_linked_household_members( $primary_user_id ) {
        $primary_user_id = intval( $primary_user_id );
        if ( $primary_user_id <= 0 ) {
            return array();
        }

        $dependents = get_user_meta( $primary_user_id, 'sywat_household_dependents', true );
        if ( ! is_array( $dependents ) ) {
            $dependents = array();
        }

        // Backwards Compatibility: Include legacy WP_User linked accounts if any exist
        $legacy_users = get_users( array(
            'meta_key'   => 'sywat_primary_user_id',
            'meta_value' => $primary_user_id,
            'orderby'    => 'display_name',
            'order'      => 'ASC',
        ) );

        if ( ! empty( $legacy_users ) ) {
            $existing_system_ids = array_column( $dependents, 'system_id' );
            foreach ( $legacy_users as $lu ) {
                $lu_system_id = sywat_get_user_system_id( $lu->ID );
                if ( ! in_array( $lu_system_id, $existing_system_ids, true ) ) {
                    $legacy_gender = get_user_meta( $lu->ID, 'sywat_gender', true );
                    $legacy_pro    = get_user_meta( $lu->ID, 'sywat_is_pro', true );

                    $dependents[] = array(
                        'system_id'       => $lu_system_id,
                        'wp_user_id'      => $lu->ID,
                        'first_name'      => $lu->first_name,
                        'last_name'       => $lu->last_name,
                        'display_name'    => $lu->display_name,
                        'email'           => $lu->user_email,
                        'phone'           => get_user_meta( $lu->ID, 'sywat_phone', true ),
                        'gender'          => ! empty( $legacy_gender ) ? strtolower( $legacy_gender ) : 'unassigned',
                        'is_pro'          => ( $legacy_pro === 'yes' ) ? 'yes' : 'no',
                        'dob'             => get_user_meta( $lu->ID, 'sywat_dob', true ),
                        'accommodations'  => get_user_meta( $lu->ID, 'sywat_accommodations', true ),
                        'nfaa_number'     => get_user_meta( $lu->ID, 'sywat_nfaa_number', true ),
                        'nfaa_expiration' => get_user_meta( $lu->ID, 'sywat_nfaa_expiration', true ),
                        'address_1'       => get_user_meta( $lu->ID, 'sywat_address_1', true ),
                        'address_2'       => get_user_meta( $lu->ID, 'sywat_address_2', true ),
                        'city'            => get_user_meta( $lu->ID, 'sywat_city', true ),
                        'state'           => get_user_meta( $lu->ID, 'sywat_state', true ),
                        'zip'             => get_user_meta( $lu->ID, 'sywat_zip', true ),
                        'is_legacy'       => true,
                    );
                }
            }
        }

        // Standardize fallback defaults for dependent records
        foreach ( $dependents as $idx => $d ) {
            if ( empty( $d['system_id'] ) ) {
                $dependents[ $idx ]['system_id'] = strval( $idx );
            }
            if ( ! isset( $d['gender'] ) || empty( $d['gender'] ) ) {
                $dependents[ $idx ]['gender'] = 'unassigned';
            }
            if ( ! isset( $d['is_pro'] ) || empty( $d['is_pro'] ) ) {
                $dependents[ $idx ]['is_pro'] = 'no';
            }
        }

        // Sort Dependents chronologically by Date of Birth (oldest archers first)
        uasort( $dependents, function( $a, $b ) {
            $dob_a = isset( $a['dob'] ) && ! empty( $a['dob'] ) ? strtotime( $a['dob'] ) : 0;
            $dob_b = isset( $b['dob'] ) && ! empty( $b['dob'] ) ? strtotime( $b['dob'] ) : 0;
            if ( $dob_a === $dob_b ) {
                return 0;
            }
            return ( $dob_a < $dob_b ) ? -1 : 1;
        } );

        return $dependents;
    }
}

/**
 * Retrieve a specific household dependent sub-profile by Primary User ID and System ID.
 *
 * @param int    $primary_user_id WordPress User ID of Primary Account Holder.
 * @param string $system_id       Unique internal System ID of the dependent.
 * @return array|null Associative array of sub-profile data or null if not found.
 */

if ( ! function_exists( 'sywat_add_household_dependent' ) ) {
    function sywat_add_household_dependent( $primary_user_id, $dep_data ) {
        $primary_user_id = intval( $primary_user_id );
        $primary_user    = get_userdata( $primary_user_id );
        if ( ! $primary_user ) {
            return new WP_Error( 'invalid_primary', 'Primary Account Holder not found.' );
        }

        $first_name = ucfirst( strtolower( sanitize_text_field( isset( $dep_data['first_name'] ) ? $dep_data['first_name'] : '' ) ) );
        $last_name  = ucfirst( strtolower( sanitize_text_field( isset( $dep_data['last_name'] ) ? $dep_data['last_name'] : $primary_user->last_name ) ) );
        $dob        = sanitize_text_field( isset( $dep_data['dob'] ) ? $dep_data['dob'] : '' );

        if ( empty( $first_name ) || empty( $last_name ) || empty( $dob ) ) {
            return new WP_Error( 'missing_fields', 'First Name, Last Name, and Date of Birth are required.' );
        }

        $gender = sanitize_text_field( isset( $dep_data['gender'] ) ? strtolower( $dep_data['gender'] ) : 'unassigned' );
        $is_pro = isset( $dep_data['is_pro'] ) && $dep_data['is_pro'] === 'yes' ? 'yes' : 'no';

        $system_id  = sywat_generate_unique_system_id();
        $dependents = get_user_meta( $primary_user_id, 'sywat_household_dependents', true );
        if ( ! is_array( $dependents ) ) {
            $dependents = array();
        }

        $p_address = sywat_get_user_address( $primary_user_id );

        $new_dependent = array(
            'system_id'       => $system_id,
            'wp_user_id'      => 0,
            'first_name'      => $first_name,
            'last_name'       => $last_name,
            'display_name'    => $first_name . ' ' . $last_name,
            'email'           => sanitize_email( isset( $dep_data['email'] ) ? $dep_data['email'] : $primary_user->user_email ),
            'phone'           => sanitize_text_field( isset( $dep_data['phone'] ) ? $dep_data['phone'] : get_user_meta( $primary_user_id, 'sywat_phone', true ) ),
            'gender'          => in_array( $gender, array( 'male', 'female', 'unassigned' ), true ) ? $gender : 'unassigned',
            'is_pro'          => $is_pro,
            'dob'             => $dob,
            'accommodations'  => sanitize_text_field( isset( $dep_data['accommodations'] ) ? $dep_data['accommodations'] : 'none' ),
            'nfaa_number'     => sanitize_text_field( isset( $dep_data['nfaa_number'] ) ? $dep_data['nfaa_number'] : '' ),
            'nfaa_expiration' => sanitize_text_field( isset( $dep_data['nfaa_expiration'] ) ? $dep_data['nfaa_expiration'] : '' ),
            'address_1'       => sanitize_text_field( isset( $dep_data['address_1'] ) ? $dep_data['address_1'] : $p_address['address_1'] ),
            'address_2'       => sanitize_text_field( isset( $dep_data['address_2'] ) ? $dep_data['address_2'] : $p_address['address_2'] ),
            'city'            => sanitize_text_field( isset( $dep_data['city'] ) ? $dep_data['city'] : $p_address['city'] ),
            'state'           => sanitize_text_field( isset( $dep_data['state'] ) ? $dep_data['state'] : $p_address['state'] ),
            'zip'             => sanitize_text_field( isset( $dep_data['zip'] ) ? $dep_data['zip'] : $p_address['zip'] ),
            'is_legacy'       => false,
        );

        $dependents[] = $new_dependent;
        update_user_meta( $primary_user_id, 'sywat_household_dependents', $dependents );

        return $system_id;
    }
}

/**
 * Update an existing household dependent sub-profile.
 *
 * @param int    $primary_user_id WordPress User ID of Primary Account Holder.
 * @param string $system_id       Unique internal System ID of the dependent.
 * @param array  $dep_data        Updated field array.
 * @return bool|WP_Error True on success, or WP_Error on failure.
 */

if ( ! function_exists( 'sywat_update_household_dependent' ) ) {
    function sywat_update_household_dependent( $primary_user_id, $system_id, $dep_data ) {
        $primary_user_id = intval( $primary_user_id );
        $dependents      = get_user_meta( $primary_user_id, 'sywat_household_dependents', true );
        if ( ! is_array( $dependents ) ) {
            return new WP_Error( 'not_found', 'No household dependents registered.' );
        }

        $found_index = -1;
        foreach ( $dependents as $idx => $dep ) {
            if ( isset( $dep['system_id'] ) && (string) $dep['system_id'] === (string) $system_id ) {
                $found_index = $idx;
                break;
            }
        }

        if ( $found_index === -1 ) {
            return new WP_Error( 'dependent_not_found', 'Dependent sub-profile not found.' );
        }

        $current    = $dependents[ $found_index ];
        $first_name = isset( $dep_data['first_name'] ) ? ucfirst( strtolower( sanitize_text_field( $dep_data['first_name'] ) ) ) : $current['first_name'];
        $last_name  = isset( $dep_data['last_name'] ) ? ucfirst( strtolower( sanitize_text_field( $dep_data['last_name'] ) ) ) : $current['last_name'];
        $gender     = isset( $dep_data['gender'] ) ? strtolower( sanitize_text_field( $dep_data['gender'] ) ) : ( isset( $current['gender'] ) ? $current['gender'] : 'unassigned' );
        $is_pro     = isset( $dep_data['is_pro'] ) ? ( $dep_data['is_pro'] === 'yes' ? 'yes' : 'no' ) : ( isset( $current['is_pro'] ) ? $current['is_pro'] : 'no' );

        $dependents[ $found_index ]['first_name']      = $first_name;
        $dependents[ $found_index ]['last_name']       = $last_name;
        $dependents[ $found_index ]['display_name']    = $first_name . ' ' . $last_name;
        $dependents[ $found_index ]['email']           = isset( $dep_data['email'] ) ? sanitize_email( $dep_data['email'] ) : $current['email'];
        $dependents[ $found_index ]['phone']           = isset( $dep_data['phone'] ) ? sanitize_text_field( $dep_data['phone'] ) : $current['phone'];
        $dependents[ $found_index ]['gender']          = in_array( $gender, array( 'male', 'female', 'unassigned' ), true ) ? $gender : 'unassigned';
        $dependents[ $found_index ]['is_pro']          = $is_pro;
        $dependents[ $found_index ]['dob']             = isset( $dep_data['dob'] ) ? sanitize_text_field( $dep_data['dob'] ) : $current['dob'];
        $dependents[ $found_index ]['accommodations']  = isset( $dep_data['accommodations'] ) ? sanitize_text_field( $dep_data['accommodations'] ) : ( isset( $current['accommodations'] ) ? $current['accommodations'] : 'none' );
        $dependents[ $found_index ]['nfaa_number']     = isset( $dep_data['nfaa_number'] ) ? sanitize_text_field( $dep_data['nfaa_number'] ) : $current['nfaa_number'];
        $dependents[ $found_index ]['nfaa_expiration'] = isset( $dep_data['nfaa_expiration'] ) ? sanitize_text_field( $dep_data['nfaa_expiration'] ) : $current['nfaa_expiration'];
        $dependents[ $found_index ]['address_1']       = isset( $dep_data['address_1'] ) ? sanitize_text_field( $dep_data['address_1'] ) : $current['address_1'];
        $dependents[ $found_index ]['address_2']       = isset( $dep_data['address_2'] ) ? sanitize_text_field( $dep_data['address_2'] ) : $current['address_2'];
        $dependents[ $found_index ]['city']            = isset( $dep_data['city'] ) ? sanitize_text_field( $dep_data['city'] ) : $current['city'];
        $dependents[ $found_index ]['state']           = isset( $dep_data['state'] ) ? sanitize_text_field( $dep_data['state'] ) : $current['state'];
        $dependents[ $found_index ]['zip']             = isset( $dep_data['zip'] ) ? sanitize_text_field( $dep_data['zip'] ) : $current['zip'];

        update_user_meta( $primary_user_id, 'sywat_household_dependents', $dependents );
        return true;
    }
}

/**
 * Delete a household dependent sub-profile from a Primary Account.
 *
 * @param int    $primary_user_id WordPress User ID of Primary Account Holder.
 * @param string $system_id       Unique internal System ID of the dependent.
 * @return bool|WP_Error True on success, or WP_Error on failure.
 */

if ( ! function_exists( 'sywat_delete_household_dependent' ) ) {
    function sywat_delete_household_dependent( $primary_user_id, $system_id ) {
        $primary_user_id = intval( $primary_user_id );
        $dependents      = get_user_meta( $primary_user_id, 'sywat_household_dependents', true );
        if ( ! is_array( $dependents ) ) {
            return new WP_Error( 'not_found', 'No household dependents found.' );
        }

        $filtered = array();
        $deleted  = false;

        foreach ( $dependents as $dep ) {
            if ( isset( $dep['system_id'] ) && (string) $dep['system_id'] === (string) $system_id ) {
                $deleted = true;
                if ( ! empty( $dep['wp_user_id'] ) && intval( $dep['wp_user_id'] ) > 0 ) {
                    require_once ABSPATH . 'wp-admin/includes/user.php';
                    wp_delete_user( intval( $dep['wp_user_id'] ) );
                }
            } else {
                $filtered[] = $dep;
            }
        }

        if ( ! $deleted ) {
            return new WP_Error( 'not_found', 'Dependent sub-profile not found.' );
        }

        update_user_meta( $primary_user_id, 'sywat_household_dependents', array_values( $filtered ) );
        return true;
    }
}

/**
 * Format structured address fields for a user account.
 *
 * @param int $user_id WordPress User ID.
 * @return array Sanitized address components.
 */

if ( ! function_exists( 'sywat_get_user_address' ) ) {
    function sywat_get_user_address( $user_id ) {
        return array(
            'address_1' => get_user_meta( $user_id, 'sywat_address_1', true ),
            'address_2' => get_user_meta( $user_id, 'sywat_address_2', true ),
            'city'      => get_user_meta( $user_id, 'sywat_city', true ),
            'state'     => get_user_meta( $user_id, 'sywat_state', true ),
            'zip'       => get_user_meta( $user_id, 'sywat_zip', true ),
        );
    }
}

/**
 * Promote a dependent sub-profile to a standalone Primary Account Holder at age 18.
 *
 * @param int    $primary_user_id WordPress User ID of current Primary Account Holder.
 * @param string $system_id       Unique internal System ID of the dependent to promote.
 * @param string $new_email       Unique standalone email address.
 * @param string $new_password    Initial password for standalone login.
 * @return int|WP_Error New WP User ID on success, or WP_Error on failure.
 */

if ( ! function_exists( 'sywat_promote_dependent_to_primary' ) ) {
    function sywat_promote_dependent_to_primary( $primary_user_id, $system_id, $new_email, $new_password ) {
        $dep = sywat_get_household_dependent_by_system_id( $primary_user_id, $system_id );
        if ( ! $dep ) {
            return new WP_Error( 'invalid_dependent', 'Dependent sub-profile not found.' );
        }

        $new_email = sanitize_email( $new_email );
        if ( empty( $new_email ) || ! is_email( $new_email ) ) {
            return new WP_Error( 'invalid_email', 'Please provide a valid email address.' );
        }

        if ( email_exists( $new_email ) ) {
            return new WP_Error( 'email_exists', 'An account with email address "' . esc_html( $new_email ) . '" already exists.' );
        }

        if ( empty( $new_password ) ) {
            $new_password = wp_generate_password( 12, true );
        }

        $first_name    = $dep['first_name'];
        $last_name     = $dep['last_name'];
        $base_username = sanitize_user( $first_name . '.' . $last_name, true );
        $username      = $base_username;
        $counter       = 1;

        while ( username_exists( $username ) ) {
            $username = $base_username . $counter;
            $counter++;
        }

        $new_user_id = wp_insert_user( array(
            'user_login'   => $username,
            'user_email'   => $new_email,
            'user_pass'    => $new_password,
            'first_name'   => $first_name,
            'last_name'    => $last_name,
            'display_name' => $first_name . ' ' . $last_name,
            'role'         => 'tfaa_member',
        ) );

        if ( is_wp_error( $new_user_id ) ) {
            return $new_user_id;
        }

        $dep_gender = isset( $dep['gender'] ) ? strtolower( $dep['gender'] ) : 'unassigned';
        $dep_pro    = isset( $dep['is_pro'] ) && $dep['is_pro'] === 'yes' ? 'yes' : 'no';

        update_user_meta( $new_user_id, 'sywat_system_id', $system_id );
        update_user_meta( $new_user_id, 'sywat_gender', $dep_gender );
        update_user_meta( $new_user_id, 'sywat_is_pro', $dep_pro );
        update_user_meta( $new_user_id, 'sywat_dob', $dep['dob'] );
        update_user_meta( $new_user_id, 'sywat_accommodations', isset( $dep['accommodations'] ) ? $dep['accommodations'] : 'none' );
        update_user_meta( $new_user_id, 'sywat_nfaa_number', $dep['nfaa_number'] );
        update_user_meta( $new_user_id, 'sywat_tfaa_number', $dep['nfaa_number'] );
        update_user_meta( $new_user_id, 'sywat_nfaa_expiration', $dep['nfaa_expiration'] );
        update_user_meta( $new_user_id, 'sywat_phone', $dep['phone'] );
        update_user_meta( $new_user_id, 'sywat_address_1', $dep['address_1'] );
        update_user_meta( $new_user_id, 'sywat_address_2', $dep['address_2'] );
        update_user_meta( $new_user_id, 'sywat_city', $dep['city'] );
        update_user_meta( $new_user_id, 'sywat_state', $dep['state'] );
        update_user_meta( $new_user_id, 'sywat_zip', $dep['zip'] );

        sywat_delete_household_dependent( $primary_user_id, $system_id );
        return $new_user_id;
    }
}

if ( ! function_exists( 'sywat_get_members_portal_view_context' ) ) {
    /**
     * Centralizes WP user, multi-key lookup, Head-of-Household profile meta, and bulk board-member
     * phone hydration for includes/members/members-views.php so the view layer performs zero direct
     * get_userdata(), get_users(), or get_user_meta() calls.
     *
     * @param mixed  $edit_target_id Requested WP User ID, NFAA ID, or System ID.
     * @param string $edit_system_id Optional dependent System ID being edited.
     * @param int    $edit_board_id  Optional board member WP User ID being edited.
     * @param array  $board_members  Optional pre-fetched list of WP_User board members for bulk phone hydration.
     * @return array                 Hydrated context array for members-views.php.
     */
    function sywat_get_members_portal_view_context( $edit_target_id, $edit_system_id = '', $edit_board_id = 0, $board_members = array() ) {
        global $wpdb;

        // 1. Multi-key user resolution (WP User ID, System ID, NFAA ID, or TFAA ID)
        $edit_user_obj = null;
        if ( ! empty( $edit_target_id ) ) {
            if ( is_numeric( $edit_target_id ) ) {
                $edit_user_obj = get_userdata( intval( $edit_target_id ) );
            }
            if ( ! $edit_user_obj ) {
                $meta_users = get_users( array(
                    'meta_query' => array(
                        'relation' => 'OR',
                        array( 'key' => 'sywat_system_id', 'value' => $edit_target_id ),
                        array( 'key' => 'sywat_nfaa_number', 'value' => $edit_target_id ),
                        array( 'key' => 'sywat_tfaa_number', 'value' => $edit_target_id ),
                    ),
                    'number' => 1,
                ) );
                if ( ! empty( $meta_users ) ) {
                    $edit_user_obj = $meta_users[0];
                }
            }
        }

        // 2. Dependent sub-profile lookup (if editing a household dependent)
        $edit_dep_subprofile = ( $edit_user_obj && ! empty( $edit_system_id ) && function_exists( 'sywat_get_household_dependent_by_system_id' ) )
            ? sywat_get_household_dependent_by_system_id( $edit_user_obj->ID, $edit_system_id )
            : null;

        // 3. Board member edit target lookup
        $edit_board_id       = intval( $edit_board_id );
        $edit_board_user_obj = ( $edit_board_id > 0 ) ? get_userdata( $edit_board_id ) : null;

        // 4. Head-of-Household profile meta hydration (when viewing edit_member)
        $hoh_meta = array(
            'phone'          => '',
            'gender'         => '',
            'is_pro'         => '',
            'dob'            => '',
            'accommodations' => '',
            'address_1'      => '',
            'address_2'      => '',
            'city'           => '',
            'state'          => '',
            'zip'            => '',
        );

        if ( $edit_user_obj instanceof WP_User ) {
            $uid = intval( $edit_user_obj->ID );
            $hoh_meta = array(
                'phone'          => (string) get_user_meta( $uid, 'sywat_phone', true ),
                'gender'         => (string) get_user_meta( $uid, 'sywat_gender', true ),
                'is_pro'         => (string) get_user_meta( $uid, 'sywat_is_pro', true ),
                'dob'            => (string) get_user_meta( $uid, 'sywat_dob', true ),
                'accommodations' => (string) get_user_meta( $uid, 'sywat_accommodations', true ),
                'address_1'      => (string) get_user_meta( $uid, 'sywat_address_1', true ),
                'address_2'      => (string) get_user_meta( $uid, 'sywat_address_2', true ),
                'city'           => (string) get_user_meta( $uid, 'sywat_city', true ),
                'state'          => (string) get_user_meta( $uid, 'sywat_state', true ),
                'zip'            => (string) get_user_meta( $uid, 'sywat_zip', true ),
            );
        }

        // 5. Bulk scalar board-member phone hydration (single query, zero N+1 inside view loop)
        $board_phones = array();
        if ( is_array( $board_members ) && ! empty( $board_members ) ) {
            $bm_ids = array();
            foreach ( $board_members as $bm ) {
                if ( $bm instanceof WP_User ) {
                    $bm_ids[] = intval( $bm->ID );
                }
            }
            $bm_ids = array_values( array_unique( array_filter( $bm_ids ) ) );
            if ( ! empty( $bm_ids ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $bm_ids ), '%d' ) );
                $phone_rows   = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'sywat_phone' AND user_id IN ($placeholders)",
                        $bm_ids
                    )
                );
                if ( is_array( $phone_rows ) ) {
                    foreach ( $phone_rows as $pr ) {
                        $board_phones[ intval( $pr->user_id ) ] = (string) $pr->meta_value;
                    }
                }
            }
        }

        return array(
            'edit_user_obj'       => $edit_user_obj,
            'edit_dep_subprofile' => $edit_dep_subprofile,
            'edit_board_user_obj' => $edit_board_user_obj,
            'hoh_meta'            => $hoh_meta,
            'board_phones'        => $board_phones,
        );
    }
}
