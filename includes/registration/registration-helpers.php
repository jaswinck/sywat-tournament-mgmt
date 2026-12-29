<?php
/**
 * Sub-Module: Registration Engine Pure Helpers
 * Path: includes/registration/registration-helpers.php
 * Description: Pure, stateless helper utilities for the staff Registration Desk ([sywat_register]). Handles canonical shop scoping of tournaments, active-season dropdown filtering and ordering (pinning the selected tournament at the top and sorting remaining events A–Z), and single-pass O(R) per-line capacity and waitlist aggregation.
 * Compliance: Pure helper layer — zero $wpdb queries, zero get_option()/update_option(), zero get_user_meta()/get_userdata(), zero I/O side-effects, zero HTML output at include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_registration_scope_tournaments' ) ) {
    /**
     * Filter the master tournaments array to the current user's canonical assigned shop
     * (or all shops when view_all_shops is granted), excluding archived historical_import
     * records unless explicitly requested.
     *
     * @param array  $tournaments        Master tournaments associative array (name => config).
     * @param array  $all_shops          Pre-fetched shops directory map.
     * @param string $user_shop_id       Current user's canonical assigned shop ID.
     * @param string $requested_tourn    Unslashed requested tournament name from GET/POST.
     * @param bool   $can_view_all_shops Whether the user holds cross-shop visibility.
     * @return array<string, array>      Shop-scoped tournaments map.
     */
    function sywat_registration_scope_tournaments( $tournaments, $all_shops, $user_shop_id, $requested_tourn, $can_view_all_shops ) {
        if ( empty( $tournaments ) || ! is_array( $tournaments ) ) {
            return array();
        }

        if ( ! is_array( $all_shops ) ) {
            $all_shops = array();
        }

        $clean_user_shop = trim( (string) $user_shop_id );
        $clean_requested = trim( (string) $requested_tourn );
        $has_shop_fn     = function_exists( 'sywat_get_tournament_shop_id' );
        $scoped          = array();

        foreach ( $tournaments as $t_name => $t_data ) {
            $is_explicitly_requested = ( $clean_requested !== '' && strcasecmp( $t_name, $clean_requested ) === 0 );
            if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) && ! $is_explicitly_requested ) {
                continue;
            }

            $t_shop = $has_shop_fn
                ? (string) sywat_get_tournament_shop_id( $t_data, $t_name, $all_shops )
                : ( is_array( $t_data ) && ! empty( $t_data['shop_id'] ) ? trim( (string) $t_data['shop_id'] ) : '' );

            if ( $can_view_all_shops || ( $clean_user_shop !== '' && $t_shop === $clean_user_shop ) ) {
                $scoped[ $t_name ] = $t_data;
            }
        }

        return $scoped;
    }
}

if ( ! function_exists( 'sywat_registration_build_tournament_dropdown' ) ) {
    /**
     * Filter scoped tournaments to active season(s) (excluding historical_import archives)
     * and build an ordered option map with the currently selected tournament pinned at the top
     * and all remaining tournaments sorted A–Z.
     *
     * Priority order when no explicit tournament is requested:
     * 1. User's last-selected tournament (passed in via $saved_user_tourn)
     * 2. Nearest upcoming tournament belonging to the user's assigned shop
     * 3. Nearest upcoming tournament overall
     * 4. First tournament alphabetically (A–Z)
     *
     * @param array  $scoped_tournaments Shop-scoped tournaments array (name => config).
     * @param string $requested_tourn    Unslashed requested tournament name from GET/POST.
     * @param string $user_shop_id       Current user's canonical assigned shop ID.
     * @param array  $all_shops          Pre-fetched shops directory map.
     * @param array  $seasons            Pre-fetched seasons directory map.
     * @param string $saved_user_tourn   Pre-fetched user-scoped sticky tournament preference.
     * @param string $today_ymd          Optional YYYY-MM-DD reference date for upcoming sort.
     * @return array{ordered: array<string, string>, selected: string}
     */
    function sywat_registration_build_tournament_dropdown(
        $scoped_tournaments,
        $requested_tourn,
        $user_shop_id,
        $all_shops = array(),
        $seasons = array(),
        $saved_user_tourn = '',
        $today_ymd = ''
    ) {
        if ( empty( $scoped_tournaments ) || ! is_array( $scoped_tournaments ) ) {
            return array(
                'ordered'  => array(),
                'selected' => '',
            );
        }

        if ( ! is_array( $all_shops ) ) {
            $all_shops = array();
        }
        if ( ! is_array( $seasons ) ) {
            $seasons = array();
        }

        $clean_requested = trim( (string) $requested_tourn );
        $clean_saved     = trim( (string) $saved_user_tourn );
        $clean_user_shop = trim( (string) $user_shop_id );

        // Identify active season slugs/names so archived season events do not clutter the dropdown
        $active_season_keys = array();
        foreach ( $seasons as $s_slug => $s_data ) {
            if ( is_array( $s_data ) && isset( $s_data['status'] ) && $s_data['status'] === 'active' ) {
                $active_season_keys[] = strtolower( trim( (string) $s_slug ) );
                if ( ! empty( $s_data['name'] ) ) {
                    $active_season_keys[] = strtolower( trim( (string) $s_data['name'] ) );
                }
            }
        }

        // Filter pool to active season(s), excluding historical_import archives unless explicitly requested
        $pool = array();
        foreach ( $scoped_tournaments as $t_name => $t_data ) {
            $is_explicitly_requested = ( $clean_requested !== '' && strcasecmp( $t_name, $clean_requested ) === 0 );
            if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) && ! $is_explicitly_requested ) {
                continue;
            }
            if ( $is_explicitly_requested ) {
                $pool[ $t_name ] = $t_data;
                continue;
            }
            if ( $clean_saved !== '' && strcasecmp( $t_name, $clean_saved ) === 0 ) {
                $pool[ $t_name ] = $t_data;
                continue;
            }
            if ( empty( $active_season_keys ) ) {
                $pool[ $t_name ] = $t_data;
                continue;
            }

            $t_season = '';
            if ( is_array( $t_data ) ) {
                $t_season = ! empty( $t_data['season_slug'] )
                    ? (string) $t_data['season_slug']
                    : ( ! empty( $t_data['season'] ) ? (string) $t_data['season'] : '' );
            }
            if ( $t_season === '' || in_array( strtolower( trim( $t_season ) ), $active_season_keys, true ) ) {
                $pool[ $t_name ] = $t_data;
            }
        }

        // Fallback to non-historical shop-scoped tournaments if active season has no events yet
        if ( empty( $pool ) ) {
            foreach ( $scoped_tournaments as $t_name => $t_data ) {
                $is_explicitly_requested = ( $clean_requested !== '' && strcasecmp( $t_name, $clean_requested ) === 0 );
                if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) && ! $is_explicitly_requested ) {
                    continue;
                }
                $pool[ $t_name ] = $t_data;
            }
        }

        // Sort all pool keys alphabetically (A–Z, natural case-insensitive)
        $sorted_keys = array_keys( $pool );
        usort( $sorted_keys, 'strnatcasecmp' );

        // 1. Resolve explicitly requested tournament using exact or case-insensitive key match
        $selected_tournament = '';
        if ( $clean_requested !== '' ) {
            if ( isset( $pool[ $clean_requested ] ) ) {
                $selected_tournament = $clean_requested;
            } else {
                foreach ( $sorted_keys as $k ) {
                    if ( strcasecmp( $k, $clean_requested ) === 0 ) {
                        $selected_tournament = $k;
                        break;
                    }
                }
            }
        }

        // 2. Sticky User Preference: Restore last tournament selected across Register / Check-In / Scores
        if ( $selected_tournament === '' && $clean_saved !== '' ) {
            if ( isset( $pool[ $clean_saved ] ) ) {
                $selected_tournament = $clean_saved;
            } else {
                foreach ( $sorted_keys as $k ) {
                    if ( strcasecmp( $k, $clean_saved ) === 0 ) {
                        $selected_tournament = $k;
                        break;
                    }
                }
            }
        }

        // 3. Nearest upcoming tournament (user's shop first, then overall), else first A–Z
        if ( $selected_tournament === '' ) {
            $ref_today     = ( $today_ymd !== '' )
                ? $today_ymd
                : ( function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' ) );
            $shop_upcoming = array();
            $any_upcoming  = array();
            $has_shop_fn   = function_exists( 'sywat_get_tournament_shop_id' );

            foreach ( $sorted_keys as $k ) {
                $s_date = isset( $pool[ $k ]['start_date'] ) ? (string) $pool[ $k ]['start_date'] : '';
                if ( $s_date !== '' && $s_date >= $ref_today ) {
                    $any_upcoming[ $k ] = $s_date;
                    $t_shop             = $has_shop_fn
                        ? (string) sywat_get_tournament_shop_id( $pool[ $k ], $k, $all_shops )
                        : ( isset( $pool[ $k ]['shop_id'] ) ? (string) $pool[ $k ]['shop_id'] : '' );
                    if ( $clean_user_shop !== '' && $t_shop === $clean_user_shop ) {
                        $shop_upcoming[ $k ] = $s_date;
                    }
                }
            }

            if ( ! empty( $shop_upcoming ) ) {
                asort( $shop_upcoming );
                reset( $shop_upcoming );
                $selected_tournament = (string) key( $shop_upcoming );
            } elseif ( ! empty( $any_upcoming ) ) {
                asort( $any_upcoming );
                reset( $any_upcoming );
                $selected_tournament = (string) key( $any_upcoming );
            } elseif ( ! empty( $sorted_keys ) ) {
                $selected_tournament = $sorted_keys[0];
            }
        }

        // Build ordered dropdown options: selected pinned at top, remaining sorted A–Z
        $ordered = array();
        if ( $selected_tournament !== '' && isset( $pool[ $selected_tournament ] ) ) {
            $ordered[ $selected_tournament ] = $selected_tournament;
        }
        foreach ( $sorted_keys as $t_name ) {
            if ( $t_name === $selected_tournament ) {
                continue;
            }
            $ordered[ $t_name ] = $t_name;
        }

        return array(
            'ordered'  => $ordered,
            'selected' => $selected_tournament,
        );
    }
}

if ( ! function_exists( 'sywat_registration_compute_line_stats' ) ) {
    /**
     * Single-pass O(R) Line Capacity & Waitlist Aggregation for a tournament's shooting lines.
     *
     * @param array  $available_lines     Configured shooting lines for the active tournament.
     * @param array  $registrations       Active registration rows for the tournament.
     * @param string $selected_tournament Selected tournament name.
     * @param array  $closed_lines_raw    Pre-fetched closed-line identifiers from registration-data.php.
     * @return array<int|string, array>   Indexed line statistics map.
     */
    function sywat_registration_compute_line_stats( $available_lines, $registrations, $selected_tournament, $closed_lines_raw = array() ) {
        $line_stats = array();
        if ( empty( $available_lines ) || ! is_array( $available_lines ) ) {
            return $line_stats;
        }

        $closed_map = is_array( $closed_lines_raw )
            ? array_flip( array_map( 'trim', array_map( 'strval', $closed_lines_raw ) ) )
            : array();

        $has_line_resolver = function_exists( 'sywat_resolve_tournament_line_label' );
        $has_cap_fn        = function_exists( 'sywat_get_line_max_cap' );
        $has_norm_dist     = function_exists( 'sywat_normalize_dist' );
        $line_name_to_idx  = array();
        $clean_tourn       = trim( (string) $selected_tournament );

        foreach ( $available_lines as $idx => $line ) {
            $idx_str       = (string) $idx;
            $label         = $has_line_resolver
                ? sywat_resolve_tournament_line_label( $line, $idx )
                : ( is_array( $line ) && ! empty( $line['name'] ) ? trim( (string) $line['name'] ) : 'Line ' . ( (int) $idx + 1 ) );
            $raw_line_name = ( is_array( $line ) && ! empty( $line['name'] ) ) ? trim( (string) $line['name'] ) : '';
            $m_20          = $has_cap_fn ? sywat_get_line_max_cap( $line, '20yd' ) : 20;
            $m_cub         = $has_cap_fn ? sywat_get_line_max_cap( $line, 'Cub' ) : 5;
            $is_closed     = isset( $closed_map[ $idx_str ] )
                          || ( $raw_line_name !== '' && isset( $closed_map[ $raw_line_name ] ) )
                          || isset( $closed_map[ $label ] );

            $line_stats[ $idx ] = array(
                'idx'                   => $idx_str,
                'label'                 => $label,
                'raw_name'              => $raw_line_name,
                'c_20'                  => 0,
                'm_20'                  => $m_20,
                'rem_20'                => $m_20,
                'c_cub'                 => 0,
                'm_cub'                 => $m_cub,
                'rem_cub'               => $m_cub,
                'waitlisted_20'         => 0,
                'waitlisted_cub'        => 0,
                'total_line_shooters'   => 0,
                'total_line_waitlisted' => 0,
                'is_closed'             => $is_closed,
            );

            $line_name_to_idx[ strtolower( $label ) ] = $idx;
            if ( $raw_line_name !== '' ) {
                $line_name_to_idx[ strtolower( $raw_line_name ) ] = $idx;
            }
        }

        if ( is_array( $registrations ) ) {
            foreach ( $registrations as $r ) {
                if ( ! is_array( $r ) || ! isset( $r['tournament'] ) ) {
                    continue;
                }
                if ( strcasecmp( trim( (string) $r['tournament'] ), $clean_tourn ) !== 0 ) {
                    continue;
                }

                $status = isset( $r['status'] ) ? trim( (string) $r['status'] ) : '';
                if ( strcasecmp( $status, 'Cancelled' ) === 0 ) {
                    continue;
                }

                $matched_key = null;
                if ( isset( $r['line_index'] ) ) {
                    $r_idx_str = trim( (string) $r['line_index'] );
                    if ( isset( $line_stats[ $r_idx_str ] ) ) {
                        $matched_key = $r_idx_str;
                    } elseif ( is_numeric( $r_idx_str ) && isset( $line_stats[ (int) $r_idx_str ] ) ) {
                        $matched_key = (int) $r_idx_str;
                    } elseif ( $r_idx_str !== '' && isset( $line_name_to_idx[ strtolower( $r_idx_str ) ] ) ) {
                        $matched_key = $line_name_to_idx[ strtolower( $r_idx_str ) ];
                    }
                }

                if ( $matched_key === null && ! empty( $r['line_name'] ) ) {
                    $norm_r_name = strtolower( trim( (string) $r['line_name'] ) );
                    if ( isset( $line_name_to_idx[ $norm_r_name ] ) ) {
                        $matched_key = $line_name_to_idx[ $norm_r_name ];
                    }
                }

                if ( $matched_key === null ) {
                    continue;
                }

                $raw_dist = isset( $r['distance'] ) ? (string) $r['distance'] : '20yd';
                $dist     = $has_norm_dist
                    ? sywat_normalize_dist( $raw_dist )
                    : ( ( strcasecmp( trim( $raw_dist ), 'Cub' ) === 0 || strcasecmp( trim( $raw_dist ), '10yd' ) === 0 ) ? 'Cub' : '20yd' );

                if ( strcasecmp( $status, 'Waitlist' ) === 0 ) {
                    if ( $dist === 'Cub' ) {
                        $line_stats[ $matched_key ]['waitlisted_cub']++;
                    } else {
                        $line_stats[ $matched_key ]['waitlisted_20']++;
                    }
                } else {
                    if ( $dist === 'Cub' ) {
                        $line_stats[ $matched_key ]['c_cub']++;
                    } else {
                        $line_stats[ $matched_key ]['c_20']++;
                    }
                }
            }
        }

        foreach ( $line_stats as $idx => &$st ) {
            $st['rem_20']                = $st['is_closed'] ? 0 : max( 0, $st['m_20'] - $st['c_20'] );
            $st['rem_cub']               = $st['is_closed'] ? 0 : max( 0, $st['m_cub'] - $st['c_cub'] );
            $st['total_line_shooters']   = $st['c_20'] + $st['c_cub'];
            $st['total_line_waitlisted'] = $st['waitlisted_20'] + $st['waitlisted_cub'];
        }
        unset( $st );

        return $line_stats;
    }
}
