<?php
/**
 * Sub-Module: Check-In Desk Data Layer
 * Path: includes/checkin/checkin-data.php
 * Description: Pure data access and raw aggregation layer for the Check-In Desk portal. Excludes historical_import archives and "_hist_" rows from tournament dropdowns, scopes shop history fallback caching (sywat_history_profiles_v2_cache) strictly to actual <18-month tournament competition dates while excluding Guest, No-Show, Cancelled, Waitlist, and retired shooting styles, scopes multi-shop tournament visibility via sywat_can_view_all_shops() and canonical 4-tier sywat_get_tournament_shop_id( $t_data, $t_name, $all_shops ) resolution (preventing unassigned cross-shop leakage), queries active-tournament registrations via indexed InnoDB queries (sywat_reg_store_get_tournament_records) strictly for the verified scoped tournament, resolves database-configured NFAA shooting styles, age divisions, and tournament pricing/round profiles, defaults the active Shooting Line selection to the first open (non-closed) shooting line when no explicit line filter is requested, and exposes raw family membership, tournament registration datasets, and UTC server_timestamp for live delta sync and formatting by includes/checkin/checkin-helpers.php.
 * Compliance: Pure data layer — zero HTML echo, zero presentation formatting strings, zero POST mutations, zero one-time install migrations (isolated in checkin-install.php), shop-scoped indexed InnoDB queries, zero DB/option calls inside loops, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Resolves the array line index for a registration entry.
 *
 * @param array $reg   Archer registration dataset.
 * @param array $lines Shooting line configuration array.
 * @return string      Resolved array line key index.
 */
if ( ! function_exists( 'sywat_desk_resolve_line_idx' ) ) {
    function sywat_desk_resolve_line_idx( $reg, $lines ) {
        if ( isset( $reg['line_index'] ) && $reg['line_index'] !== '' ) {
            $idx = (string) $reg['line_index'];
            if ( isset( $lines[ $idx ] ) ) {
                return $idx;
            }
            foreach ( $lines as $l_key => $l_data ) {
                if ( isset( $l_data['name'] ) && strcasecmp( trim( $l_data['name'] ), trim( $idx ) ) === 0 ) {
                    return (string) $l_key;
                }
            }
        }
        if ( isset( $reg['line_name'] ) && ! empty( $reg['line_name'] ) ) {
            foreach ( $lines as $l_key => $l_data ) {
                if ( isset( $l_data['name'] ) && strcasecmp( trim( $l_data['name'] ), trim( $reg['line_name'] ) ) === 0 ) {
                    return (string) $l_key;
                }
            }
        }
        return isset( $reg['line_index'] ) ? (string) $reg['line_index'] : '0';
    }
}

/**
 * Build an O(1) client-side Promoter eligibility lookup map per offered round profile
 * for the active Check-In Desk tournament so walk-in intake surfaces $0.00 promotional
 * eligibility live without scanning archived historical scorecards.
 *
 * @param string     $selected_tournament Active tournament name.
 * @param array|null $t_data              Full tournament config array (or null).
 * @param array      $t_profiles          Ordered map of pricing profiles offered by the tournament.
 * @param array      $seasons             Seasons master list.
 * @param array      $current_tourn_regs  Current tournament registrations.
 * @param array      $all_tournaments     Optional master tournaments map for indexed prefix queries.
 * @return array                          Map keyed by profile slug ('active', 'label', 'ineligible').
 */
if ( ! function_exists( 'sywat_desk_build_promo_rules_payload' ) ) {
    function sywat_desk_build_promo_rules_payload( $selected_tournament, $t_data, $t_profiles, $seasons, $current_tourn_regs, $all_tournaments = array() ) {
        $payload = array();

        if ( empty( $selected_tournament ) || ! is_array( $t_profiles ) || empty( $t_profiles ) ) {
            return $payload;
        }

        $season_slug = '';
        if ( is_array( $t_data ) ) {
            $season_slug = ! empty( $t_data['season_slug'] ) ? $t_data['season_slug'] : ( ! empty( $t_data['season'] ) ? $t_data['season'] : '' );
        }

        $season_rec      = ( $season_slug !== '' && is_array( $seasons ) && isset( $seasons[ $season_slug ] ) ) ? $seasons[ $season_slug ] : null;
        $season_promo_on = is_array( $season_rec ) && ! empty( $season_rec['promo_enabled'] );

        // Only load cross-tournament active registration history if promo is active on season + at least one profile
        $any_prof_promo = false;
        if ( $season_promo_on ) {
            foreach ( $t_profiles as $prof ) {
                if ( ! empty( $prof['promo_enabled'] ) ) {
                    $any_prof_promo = true;
                    break;
                }
            }
        }

        $all_regs        = array();
        $candidate_names = array();

        if ( $any_prof_promo ) {
            if ( function_exists( 'sywat_reg_store_get_all_active_records' ) ) {
                $all_regs = sywat_reg_store_get_all_active_records( $all_tournaments );
            } elseif ( function_exists( 'sywat_get_all_registrations' ) ) {
                $all_regs = sywat_get_all_registrations( $all_tournaments );
            } else {
                $all_regs = is_array( $current_tourn_regs ) ? $current_tourn_regs : array();
            }

            if ( is_array( $all_regs ) ) {
                foreach ( $all_regs as $reg ) {
                    if ( is_array( $reg ) && ! empty( $reg['name'] ) ) {
                        $norm = strtolower( trim( (string) $reg['name'] ) );
                        if ( $norm !== '' ) {
                            $candidate_names[ $norm ] = trim( (string) $reg['name'] );
                        }
                    }
                }
            }
        }

        $t_context = is_array( $t_data ) ? $t_data : $selected_tournament;

        foreach ( $t_profiles as $p_slug => $prof ) {
            $is_active      = $season_promo_on && ! empty( $prof['promo_enabled'] );
            $ineligible_map = array();

            if ( $is_active && function_exists( 'sywat_check_archer_promo_eligibility' ) ) {
                foreach ( $candidate_names as $norm_name => $orig_name ) {
                    $check = sywat_check_archer_promo_eligibility(
                        $orig_name,
                        $t_context,
                        $p_slug,
                        $all_regs
                    );
                    if ( empty( $check['eligible'] ) ) {
                        $ineligible_map[ $norm_name ] = isset( $check['reason'] ) ? $check['reason'] : 'ineligible';
                    }
                }
            }

            $payload[ $p_slug ] = array(
                'active'     => $is_active,
                'label'      => ! empty( $prof['promo_label'] ) ? $prof['promo_label'] : 'Promo (Free)',
                'ineligible' => $ineligible_map,
            );
        }

        return $payload;
    }
}

/**
 * Fetches and prepares raw Check-In Desk portal state datasets (zero presentation formatting).
 *
 * @return array Aggregated raw state array containing tournaments, lines, registrations, pricing profiles, division/style configs, and UTC server_timestamp.
 */
if ( ! function_exists( 'sywat_desk_get_data' ) ) {
    function sywat_desk_get_data() {
        global $wpdb;

        $user = wp_get_current_user();

        // Statewide multi-shop visibility controlled via Roles Manager (view_all_shops)
        $is_admin = function_exists( 'sywat_can_view_all_shops' )
            ? sywat_can_view_all_shops()
            : ( function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons() );

        $all_shops = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
        if ( ! is_array( $all_shops ) ) {
            $all_shops = array();
        }

        $user_shop_id = function_exists( 'sywat_get_current_user_shop_id' ) ? sywat_get_current_user_shop_id() : '';
        if ( $user_shop_id !== '' && function_exists( 'sywat_resolve_canonical_shop_id' ) ) {
            $user_shop_id = sywat_resolve_canonical_shop_id( $user_shop_id, $all_shops );
        }

        $all_tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( empty( $all_tournaments ) || ! is_array( $all_tournaments ) ) {
            $single_name     = get_option( 'sywat_current_tournament', 'CCR SYWAT Qualifier' );
            $all_tournaments = array( $single_name => get_option( 'sywat_line_config', array() ) );
        }

        $requested_tourn   = isset( $_REQUEST['selected_tournament'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['selected_tournament'] ) ) : '';
        $raw_req_line      = isset( $_REQUEST['selected_line_idx'] )   ? trim( sanitize_text_field( wp_unslash( $_REQUEST['selected_line_idx'] ) ) ) : '';
        $has_explicit_line = ( $raw_req_line !== '' );
        $selected_line_idx = $has_explicit_line ? $raw_req_line : 'all';
        $search_query      = isset( $_REQUEST['search_query'] )        ? sanitize_text_field( wp_unslash( $_REQUEST['search_query'] ) )        : '';
        $saved_user_t      = $user->ID ? trim( (string) get_user_meta( $user->ID, 'sywat_desk_selected_tournament', true ) ) : '';

        // Identify active season slugs/names so archived season events do not clutter the dropdown
        $seasons            = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : get_option( 'sywat_seasons_list', array() );
        $active_season_keys = array();
        if ( is_array( $seasons ) ) {
            foreach ( $seasons as $s_slug => $s_data ) {
                if ( is_array( $s_data ) && isset( $s_data['status'] ) && $s_data['status'] === 'active' ) {
                    $active_season_keys[] = strtolower( trim( (string) $s_slug ) );
                    if ( ! empty( $s_data['name'] ) ) {
                        $active_season_keys[] = strtolower( trim( (string) $s_data['name'] ) );
                    }
                }
            }
        }

        // Scope Tournaments to User's Assigned Shop & Active Season(s), excluding historical_import archives
        $scoped_raw = array();
        foreach ( $all_tournaments as $t_name => $t_data ) {
            $is_explicitly_requested = ( ! empty( $requested_tourn ) && strcasecmp( $t_name, $requested_tourn ) === 0 );

            if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) && ! $is_explicitly_requested ) {
                continue;
            }

            $t_shop = function_exists( 'sywat_get_tournament_shop_id' )
                ? sywat_get_tournament_shop_id( $t_data, $t_name, $all_shops )
                : ( is_array( $t_data ) && ! empty( $t_data['shop_id'] ) ? trim( (string) $t_data['shop_id'] ) : '' );
            if ( ! $is_admin && ( $user_shop_id === '' || $t_shop !== $user_shop_id ) ) {
                continue;
            }

            $is_saved_preference = ( $saved_user_t !== '' && strcasecmp( $t_name, $saved_user_t ) === 0 );
            if ( ! $is_explicitly_requested && ! $is_saved_preference && ! empty( $active_season_keys ) ) {
                $t_season = '';
                if ( is_array( $t_data ) ) {
                    $t_season = ! empty( $t_data['season_slug'] ) ? $t_data['season_slug'] : ( ! empty( $t_data['season'] ) ? $t_data['season'] : '' );
                }
                if ( ! empty( $t_season ) && ! in_array( strtolower( trim( (string) $t_season ) ), $active_season_keys, true ) ) {
                    continue;
                }
            }

            $scoped_raw[ $t_name ] = $t_data;
        }

        if ( empty( $scoped_raw ) ) {
            foreach ( $all_tournaments as $t_name => $t_data ) {
                if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) ) {
                    continue;
                }
                $t_shop = function_exists( 'sywat_get_tournament_shop_id' )
                    ? sywat_get_tournament_shop_id( $t_data, $t_name, $all_shops )
                    : ( is_array( $t_data ) && ! empty( $t_data['shop_id'] ) ? trim( (string) $t_data['shop_id'] ) : '' );
                if ( $is_admin || ( $user_shop_id !== '' && $t_shop === $user_shop_id ) ) {
                    $scoped_raw[ $t_name ] = $t_data;
                }
            }
        }

        // Sort scoped keys alphabetically (A–Z, natural case-insensitive)
        $sorted_keys = array_keys( $scoped_raw );
        usort( $sorted_keys, 'strnatcasecmp' );

        // 1. Resolve explicitly requested tournament with exact or case-insensitive match
        $selected_tournament = '';
        if ( ! empty( $requested_tourn ) ) {
            if ( isset( $scoped_raw[ $requested_tourn ] ) ) {
                $selected_tournament = $requested_tourn;
            } else {
                foreach ( $sorted_keys as $k ) {
                    if ( strcasecmp( $k, $requested_tourn ) === 0 ) {
                        $selected_tournament = $k;
                        break;
                    }
                }
            }
        }

        // 2. Sticky User Preference: Restore last tournament selected across Register / Check-In / Scores
        if ( empty( $selected_tournament ) && $saved_user_t !== '' ) {
            if ( isset( $scoped_raw[ $saved_user_t ] ) ) {
                $selected_tournament = $saved_user_t;
            } else {
                foreach ( $sorted_keys as $k ) {
                    if ( strcasecmp( $k, $saved_user_t ) === 0 ) {
                        $selected_tournament = $k;
                        break;
                    }
                }
            }
        }

        // 3. Global active tournament fallback
        if ( empty( $selected_tournament ) ) {
            $global_curr = trim( (string) get_option( 'sywat_current_tournament', '' ) );
            if ( $global_curr !== '' ) {
                if ( isset( $scoped_raw[ $global_curr ] ) ) {
                    $selected_tournament = $global_curr;
                } else {
                    foreach ( $sorted_keys as $k ) {
                        if ( strcasecmp( $k, $global_curr ) === 0 ) {
                            $selected_tournament = $k;
                            break;
                        }
                    }
                }
            }
        }

        // 4. Fallback to nearest upcoming event (user shop first, then overall), else first A–Z
        if ( empty( $selected_tournament ) && ! empty( $sorted_keys ) ) {
            $today_ymd     = current_time( 'Y-m-d' );
            $shop_upcoming = array();
            $any_upcoming  = array();
            foreach ( $sorted_keys as $k ) {
                $s_date = isset( $scoped_raw[ $k ]['start_date'] ) ? $scoped_raw[ $k ]['start_date'] : '';
                if ( ! empty( $s_date ) && $s_date >= $today_ymd ) {
                    $any_upcoming[ $k ] = $s_date;
                    $t_shop             = function_exists( 'sywat_get_tournament_shop_id' )
                        ? (string) sywat_get_tournament_shop_id( $scoped_raw[ $k ], $k, $all_shops )
                        : ( isset( $scoped_raw[ $k ]['shop_id'] ) ? (string) $scoped_raw[ $k ]['shop_id'] : '' );
                    if ( ! empty( $user_shop_id ) && $t_shop === (string) $user_shop_id ) {
                        $shop_upcoming[ $k ] = $s_date;
                    }
                }
            }
            if ( ! empty( $shop_upcoming ) ) {
                asort( $shop_upcoming );
                reset( $shop_upcoming );
                $selected_tournament = key( $shop_upcoming );
            } elseif ( ! empty( $any_upcoming ) ) {
                asort( $any_upcoming );
                reset( $any_upcoming );
                $selected_tournament = key( $any_upcoming );
            } else {
                $selected_tournament = $sorted_keys[0];
            }
        }

        $tournament_switched = (
            ! empty( $requested_tourn ) &&
            $saved_user_t !== '' &&
            ! empty( $selected_tournament ) &&
            strcasecmp( $selected_tournament, $saved_user_t ) !== 0 &&
            ! isset( $_POST['sywat_action'] )
        );

        if ( $user->ID && ! empty( $selected_tournament ) && $selected_tournament !== $saved_user_t ) {
            update_user_meta( $user->ID, 'sywat_desk_selected_tournament', $selected_tournament );
        }

        // Build ordered $tournaments map: selected tournament pinned at the top, remaining sorted A–Z
        $tournaments = array();
        if ( ! empty( $selected_tournament ) && isset( $scoped_raw[ $selected_tournament ] ) ) {
            $tournaments[ $selected_tournament ] = function_exists( 'sywat_get_tournament_lines' )
                ? sywat_get_tournament_lines( $scoped_raw[ $selected_tournament ] )
                : $scoped_raw[ $selected_tournament ];
        }
        foreach ( $sorted_keys as $t_name ) {
            if ( $t_name === $selected_tournament ) {
                continue;
            }
            $tournaments[ $t_name ] = function_exists( 'sywat_get_tournament_lines' )
                ? sywat_get_tournament_lines( $scoped_raw[ $t_name ] )
                : $scoped_raw[ $t_name ];
        }

        $selected_t_data = ( ! empty( $selected_tournament ) && isset( $scoped_raw[ $selected_tournament ] ) )
            ? $scoped_raw[ $selected_tournament ]
            : ( isset( $all_tournaments[ $selected_tournament ] ) ? $all_tournaments[ $selected_tournament ] : array() );

        $lines = isset( $tournaments[ $selected_tournament ] ) && is_array( $tournaments[ $selected_tournament ] ) ? $tournaments[ $selected_tournament ] : array();
        if ( ! empty( $lines ) && function_exists( 'sywat_compare_tournament_lines' ) ) {
            uasort( $lines, 'sywat_compare_tournament_lines' );
        }

        $active_t_slug = sanitize_title( $selected_tournament );

        // Resolve active Pricing & Round Profiles for the selected tournament
        $t_profiles       = ( ! empty( $selected_tournament ) && function_exists( 'sywat_get_tournament_pricing_profiles' ) )
            ? sywat_get_tournament_pricing_profiles( ! empty( $selected_t_data ) ? $selected_t_data : $selected_tournament )
            : array();
        $default_prof     = ! empty( $t_profiles ) ? reset( $t_profiles ) : ( function_exists( 'sywat_get_default_pricing_profile' ) ? sywat_get_default_pricing_profile() : array() );
        $default_prof_key = is_array( $default_prof ) && ! empty( $default_prof['slug'] ) ? $default_prof['slug'] : 'indoor';
        $init_adult_rate  = is_array( $default_prof ) && isset( $default_prof['adult_rate'] ) ? floatval( $default_prof['adult_rate'] ) : 30.00;
        $init_youth_rate  = is_array( $default_prof ) && isset( $default_prof['youth_rate'] ) ? floatval( $default_prof['youth_rate'] ) : 25.00;
        $is_multi_round   = count( $t_profiles ) > 1;

        $closed_lines_key = 'sywat_closed_lines_' . $active_t_slug;
        $raw_closed       = get_option( $closed_lines_key, array() );
        $closed_lines     = is_array( $raw_closed ) ? array_map( 'trim', array_map( 'strval', $raw_closed ) ) : array();

        // Default Shooting Line dropdown to the first open (non-closed) line unless explicitly specified
        $is_valid_explicit_line = (
            $has_explicit_line &&
            ! $tournament_switched &&
            ( $selected_line_idx === 'all' || isset( $lines[ $selected_line_idx ] ) )
        );
        if ( ! $is_valid_explicit_line ) {
            $first_open_line_idx = 'all';
            foreach ( $lines as $raw_idx => $line_cfg ) {
                $idx_str       = (string) $raw_idx;
                $l_name        = is_array( $line_cfg ) && isset( $line_cfg['name'] ) ? trim( (string) $line_cfg['name'] ) : '';
                $is_closed_opt = in_array( $idx_str, $closed_lines, true ) || ( $l_name !== '' && in_array( $l_name, $closed_lines, true ) );
                $is_cfg_closed = is_array( $line_cfg ) && (
                    ! empty( $line_cfg['closed'] ) ||
                    ( isset( $line_cfg['status'] ) && strcasecmp( trim( (string) $line_cfg['status'] ), 'closed' ) === 0 )
                );
                if ( ! $is_closed_opt && ! $is_cfg_closed ) {
                    $first_open_line_idx = $idx_str;
                    break;
                }
            }
            $selected_line_idx = $first_open_line_idx;
        }

        // Load active tournament registrations strictly for the verified scoped tournament via indexed InnoDB store
        $registrations = array();
        if ( $active_t_slug !== '' && isset( $scoped_raw[ $selected_tournament ] ) ) {
            if ( function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
                $registrations = sywat_reg_store_get_tournament_records(
                    $selected_tournament,
                    array(
                        'exclude_historical' => true,
                    )
                );
            } else {
                $results = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                        $wpdb->esc_like( 'sywat_t_' . $active_t_slug . '_' ) . '%'
                    )
                );
                if ( is_array( $results ) ) {
                    foreach ( $results as $row ) {
                        $reg_data = maybe_unserialize( $row->option_value );
                        if ( is_array( $reg_data ) && isset( $reg_data['id'] ) ) {
                            $registrations[] = $reg_data;
                        }
                    }
                }
            }
        }

        // Database-Driven Shooting Styles & Inactive Style Blacklist (hoisted once before history cache & dropdown assembly)
        $sywat_styles    = array();
        $active_styles   = array();
        $inactive_styles = array();

        if ( function_exists( 'sywat_get_shooting_styles' ) ) {
            $style_records = sywat_get_shooting_styles( true );
            if ( is_array( $style_records ) && ! empty( $style_records ) ) {
                foreach ( $style_records as $s_rec ) {
                    if ( empty( $s_rec['label'] ) ) {
                        continue;
                    }
                    $s_label        = $s_rec['label'];
                    $s_status       = isset( $s_rec['status'] ) ? $s_rec['status'] : 'active';
                    $sywat_styles[] = $s_label;
                    if ( $s_status === 'active' ) {
                        $active_styles[] = $s_label;
                    } else {
                        $inactive_styles[ strtolower( trim( (string) $s_label ) ) ] = true;
                        if ( ! empty( $s_rec['code'] ) ) {
                            $inactive_styles[ strtolower( trim( (string) $s_rec['code'] ) ) ] = true;
                        }
                    }
                }
            }
        }

        // High Concurrency Caching: 15-minute transient scoped strictly to <18-month tournament competition dates
        $history_profiles = get_transient( 'sywat_history_profiles_v2_cache' );
        if ( false === $history_profiles || ! is_array( $history_profiles ) ) {
            $history_profiles = array( 'exact' => array(), 'fl' => array() );
            $now_ts           = function_exists( 'current_time' ) ? current_time( 'timestamp' ) : time();
            $cutoff_ts        = strtotime( '-18 months', $now_ts );
            $cutoff_ymd       = ( false !== $cutoff_ts ) ? gmdate( 'Y-m-d', $cutoff_ts ) : gmdate( 'Y-m-d', $now_ts - ( 548 * DAY_IN_SECONDS ) );

            $eligible_t_dates = array();
            foreach ( $all_tournaments as $t_name => $t_cfg ) {
                if ( is_array( $t_cfg ) && ! empty( $t_cfg['historical_import'] ) ) {
                    continue;
                }
                $t_slug = sanitize_title( (string) $t_name );
                if ( $t_slug === '' ) {
                    continue;
                }

                $comp_ymd = '';
                if ( is_array( $t_cfg ) ) {
                    $raw_end  = ! empty( $t_cfg['end_date'] ) ? trim( (string) $t_cfg['end_date'] ) : '';
                    $raw_strt = ! empty( $t_cfg['start_date'] ) ? trim( (string) $t_cfg['start_date'] ) : '';
                    $cand_dt  = ( $raw_end !== '' && strpos( $raw_end, '0000' ) !== 0 ) ? $raw_end : $raw_strt;
                    if ( $cand_dt !== '' && strpos( $cand_dt, '0000' ) !== 0 ) {
                        $c_ts = strtotime( $cand_dt );
                        if ( false !== $c_ts ) {
                            $comp_ymd = gmdate( 'Y-m-d', $c_ts );
                        }
                    }
                }

                if ( $comp_ymd === '' || $comp_ymd >= $cutoff_ymd ) {
                    $eligible_t_dates[ $t_slug ] = $comp_ymd;
                }
            }

            $source_records = array();
            if ( function_exists( 'sywat_reg_store_get_all_active_records' ) ) {
                $source_records = sywat_reg_store_get_all_active_records( $all_tournaments );
            } else {
                $all_db_results = $wpdb->get_results( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE 'sywat_t_%' AND option_name NOT LIKE '%\\_hist\\_%'" );
                if ( is_array( $all_db_results ) ) {
                    foreach ( $all_db_results as $row ) {
                        $unser = maybe_unserialize( $row->option_value );
                        if ( is_array( $unser ) ) {
                            $source_records[] = $unser;
                        }
                    }
                }
            }

            $has_norm_fl    = function_exists( 'sywat_normalize_name_first_last' );
            $has_match_keys = function_exists( 'sywat_normalize_archer_match_keys' );
            $has_style_find = function_exists( 'sywat_find_shooting_style' );

            foreach ( $source_records as $r ) {
                if ( ! is_array( $r ) || empty( $r['name'] ) || ! empty( $r['historical_import'] ) ) {
                    continue;
                }

                $r_status = isset( $r['status'] ) ? trim( (string) $r['status'] ) : '';
                if ( strcasecmp( $r_status, 'Cancelled' ) === 0 || strcasecmp( $r_status, 'Waitlist' ) === 0 ) {
                    continue;
                }

                $r_t_slug = ! empty( $r['tournament'] ) ? sanitize_title( (string) $r['tournament'] ) : '';
                if ( $r_t_slug !== '' && ! array_key_exists( $r_t_slug, $eligible_t_dates ) ) {
                    continue;
                }

                // Enforce 18-month check on record timestamp when tournament had no explicit date
                if ( $r_t_slug === '' || $eligible_t_dates[ $r_t_slug ] === '' ) {
                    $r_dt = ! empty( $r['created_at'] ) ? (string) $r['created_at'] : ( ! empty( $r['updated_at'] ) ? (string) $r['updated_at'] : '' );
                    if ( $r_dt !== '' && strpos( $r_dt, '0000' ) !== 0 ) {
                        $r_ts = strtotime( $r_dt );
                        if ( false !== $r_ts && $r_ts < $cutoff_ts ) {
                            continue;
                        }
                    }
                }

                $clean_name = trim( (string) $r['name'] );
                if ( $has_norm_fl ) {
                    $clean_name = sywat_normalize_name_first_last( $clean_name );
                }
                if ( $clean_name === '' || stripos( $clean_name, '[guest]' ) !== false ) {
                    continue;
                }

                $div_val   = isset( $r['division'] ) ? trim( (string) $r['division'] ) : '';
                $gen_val   = isset( $r['gender'] ) ? trim( (string) $r['gender'] ) : '';
                $style_val = isset( $r['style'] ) ? trim( (string) $r['style'] ) : '';
                $type_val  = isset( $r['type'] ) ? trim( (string) $r['type'] ) : '';
                $paid_val  = isset( $r['paid'] ) ? trim( (string) $r['paid'] ) : '';
                $phone_val = isset( $r['phone'] ) ? trim( (string) $r['phone'] ) : '';

                if (
                    $div_val === '' ||
                    $style_val === '' ||
                    strcasecmp( $div_val, 'No Show' ) === 0 ||
                    strcasecmp( $style_val, 'No Show' ) === 0 ||
                    strcasecmp( $type_val, 'No Show' ) === 0 ||
                    strcasecmp( $style_val, 'Guest' ) === 0 ||
                    strcasecmp( $type_val, 'Guest' ) === 0
                ) {
                    continue;
                }

                $st_rec = $has_style_find ? sywat_find_shooting_style( $style_val ) : null;
                if ( is_array( $st_rec ) ) {
                    if ( isset( $st_rec['status'] ) && $st_rec['status'] !== 'active' ) {
                        continue;
                    }
                    if ( ! empty( $st_rec['label'] ) ) {
                        $style_val = trim( (string) $st_rec['label'] );
                    }
                } elseif ( isset( $inactive_styles[ strtolower( $style_val ) ] ) ) {
                    continue;
                }

                if ( $has_match_keys ) {
                    $m_keys   = sywat_normalize_archer_match_keys( $clean_name );
                    $norm_key = $m_keys['exact'];
                    $fl_key   = $m_keys['fl'];
                } else {
                    $norm_key = strtolower( preg_replace( '/[[:space:]]+/', ' ', $clean_name ) );
                    $parts    = explode( ' ', $norm_key );
                    $fl_key   = ( count( $parts ) > 1 ) ? reset( $parts ) . '___' . end( $parts ) : $norm_key;
                }

                if ( $norm_key === '' ) {
                    continue;
                }

                $profile_data = array(
                    'full_name' => $clean_name,
                    'division'  => $div_val,
                    'gender'    => $gen_val,
                    'style'     => $style_val,
                    'paid'      => $paid_val,
                    'phone'     => $phone_val,
                );

                $history_profiles['exact'][ $norm_key ] = $profile_data;
                if ( $fl_key !== '' && ! isset( $history_profiles['fl'][ $fl_key ] ) ) {
                    $history_profiles['fl'][ $fl_key ] = $profile_data;
                }
            }

            set_transient( 'sywat_history_profiles_v2_cache', $history_profiles, 15 * MINUTE_IN_SECONDS );
        }

        // Aggregate raw family membership records; human-readable group labels are formatted in checkin-helpers.php
        $family_members_by_id = array();
        foreach ( $registrations as $r ) {
            $fid = ! empty( $r['family_id'] ) ? trim( (string) $r['family_id'] ) : '';
            if ( empty( $fid ) ) {
                continue;
            }
            $is_fam = ( isset( $r['paid'] ) && strcasecmp( $r['paid'], 'Family' ) === 0 )
                || ( ! empty( $r['rate_type'] ) && stripos( $r['rate_type'], 'family' ) !== false );
            if ( ! $is_fam ) {
                continue;
            }
            $resolved_l_idx = sywat_desk_resolve_line_idx( $r, $lines );
            if ( ! isset( $family_members_by_id[ $fid ] ) ) {
                $family_members_by_id[ $fid ] = array(
                    'line_idx'    => $resolved_l_idx,
                    'family_name' => ! empty( $r['family_name'] ) ? trim( (string) $r['family_name'] ) : '',
                    'names'       => array(),
                );
            }
            if ( ! empty( $r['name'] ) ) {
                $family_members_by_id[ $fid ]['names'][] = trim( $r['name'] );
            }
        }

        // Database-Driven Age Divisions, Legacy Alias Map & Client Metadata
        $divs           = array();
        $active_divs    = array();
        $divisions_meta = array();
        $legacy_div_map = array(
            'Cub'           => 'Cub (8 - 11)',
            'Youth'         => 'Youth (12 - 14)',
            'Young Adult'   => 'Young Adult (15 - 17)',
            'Adult'         => 'Adult (18 - 49)',
            'Senior'        => 'Senior (50 - 59)',
            'Silver Senior' => 'Silver Senior (60 - 69)',
            'Master Senior' => 'Master Senior (70+)',
        );

        if ( function_exists( 'sywat_get_division_records' ) ) {
            $div_records = sywat_get_division_records( true );
            if ( is_array( $div_records ) && ! empty( $div_records ) ) {
                foreach ( $div_records as $rec ) {
                    if ( empty( $rec['label'] ) ) {
                        continue;
                    }
                    $label     = $rec['label'];
                    $status    = isset( $rec['status'] ) ? $rec['status'] : 'active';
                    $rate_tier = ( isset( $rec['rate_tier'] ) && $rec['rate_tier'] === 'Youth' ) ? 'Youth' : 'Adult';
                    $distance  = ( isset( $rec['distance'] ) && $rec['distance'] === 'Cub' ) ? 'Cub' : '20yd';

                    $div_fee = function_exists( 'sywat_get_archer_individual_fee' )
                        ? sywat_get_archer_individual_fee( ! empty( $selected_t_data ) ? $selected_t_data : $selected_tournament, $label, $distance, '', $default_prof_key, '' )
                        : ( ( $rate_tier === 'Youth' ) ? $init_youth_rate : $init_adult_rate );

                    $divs[] = $label;
                    if ( $status === 'active' ) {
                        $active_divs[] = $label;
                    }

                    $divisions_meta[] = array(
                        'slug'      => isset( $rec['slug'] ) ? $rec['slug'] : sanitize_title( $label ),
                        'code'      => isset( $rec['code'] ) ? $rec['code'] : '',
                        'label'     => $label,
                        'distance'  => $distance,
                        'rate_tier' => $rate_tier,
                        'fee'       => $div_fee,
                        'status'    => $status,
                        'aliases'   => ! empty( $rec['aliases'] ) && is_array( $rec['aliases'] ) ? array_values( $rec['aliases'] ) : array(),
                    );

                    // Populate legacy alias & base-name lookup map from configured division record
                    $base_name = trim( preg_replace( '/\s*\(.*?\)\s*/', '', $label ) );
                    if ( $base_name !== '' && $base_name !== $label ) {
                        $legacy_div_map[ $base_name ] = $label;
                    }
                    if ( ! empty( $rec['code'] ) ) {
                        $legacy_div_map[ trim( $rec['code'] ) ] = $label;
                    }
                    if ( ! empty( $rec['aliases'] ) && is_array( $rec['aliases'] ) ) {
                        foreach ( $rec['aliases'] as $alias ) {
                            if ( trim( $alias ) !== '' ) {
                                $legacy_div_map[ trim( $alias ) ] = $label;
                            }
                        }
                    }
                }
            }
        }

        if ( empty( $divs ) ) {
            $divs        = array( 'Cub (8 - 11)', 'Youth (12 - 14)', 'Young Adult (15 - 17)', 'Adult (18 - 49)', 'Senior (50 - 59)', 'Silver Senior (60 - 69)', 'Master Senior (70+)' );
            $active_divs = $divs;
        }
        $divs[] = 'No Show';

        $genders = array( 'Male', 'Female', 'No Show' );

        if ( empty( $sywat_styles ) ) {
            $sywat_styles  = array(
                'FS – Freestyle',
                'FS Pro – Freestyle Pro',
                'FSL – Freestyle Limited',
                'FSLR – Freestyle Limited Recurve (or Olympic Recurve)',
                'BHFS – Bowhunter Freestyle',
                'MBH – Modern Bowhunter',
                'BB – Barebow',
                'BBC – Barebow Compound',
                'BBR – Barebow Recurve',
                'TRAD – Traditional',
                'LB – Longbow',
                'Genesis',
            );
            $active_styles = $sywat_styles;
        }
        $sywat_styles[] = 'No Show';

        // Collect all registrations for the selected tournament; presentation sorting & formatting run in checkin-helpers.php
        $tourn_registrations = array();
        foreach ( $registrations as $reg ) {
            if ( isset( $reg['tournament'] ) && strcasecmp( trim( (string) $reg['tournament'] ), trim( (string) $selected_tournament ) ) === 0 ) {
                $tourn_registrations[] = $reg;
            }
        }

        $modal_target_id   = isset( $_POST['open_checkin_id'] ) ? sanitize_text_field( wp_unslash( $_POST['open_checkin_id'] ) ) : '';
        $modal_edit_id     = isset( $_POST['open_edit_id'] )    ? sanitize_text_field( wp_unslash( $_POST['open_edit_id'] ) )    : '';
        $modal_archer      = null;
        $modal_edit_archer = null;

        if ( $modal_target_id || $modal_edit_id ) {
            $search_id = $modal_target_id ? $modal_target_id : $modal_edit_id;
            foreach ( $tourn_registrations as $reg ) {
                if ( isset( $reg['id'] ) && $reg['id'] === $search_id ) {
                    if ( $modal_target_id ) {
                        $modal_archer = $reg;
                    }
                    if ( $modal_edit_id ) {
                        $modal_edit_archer = $reg;
                    }
                    break;
                }
            }
        }

        $promo_rules = sywat_desk_build_promo_rules_payload(
            $selected_tournament,
            $selected_t_data,
            $t_profiles,
            $seasons,
            $registrations,
            $all_tournaments
        );

        return array(
            'server_timestamp'          => gmdate( 'Y-m-d H:i:s' ),
            'is_admin'                  => $is_admin,
            'user_shop_id'              => $user_shop_id,
            'tournaments'               => $tournaments,
            'tournaments_full'          => $scoped_raw,
            'selected_tournament'       => $selected_tournament,
            'selected_tournament_data'  => $selected_t_data,
            'selected_line_idx'         => $selected_line_idx,
            'search_query'              => $search_query,
            'lines'                     => $lines,
            'active_t_slug'             => $active_t_slug,
            'closed_lines'              => $closed_lines,
            'closed_lines_key'          => $closed_lines_key,
            'pricing_profiles'          => $t_profiles,
            'modal_round_profiles'      => $t_profiles,
            'default_pricing_profile'   => $default_prof_key,
            'is_multi_round'            => $is_multi_round,
            'promo_rules'               => $promo_rules,
            'registrations'             => $registrations,
            'tourn_registrations'       => $tourn_registrations,
            'active_checkins'           => array(),
            'history_profiles'          => $history_profiles,
            'tfaa_data_bundle'          => array(),
            'family_members_by_id'      => $family_members_by_id,
            'existing_families'         => array(),
            'existing_families_by_line' => array(),
            'divs'                      => $divs,
            'active_divs'               => $active_divs,
            'divisions_meta'            => $divisions_meta,
            'genders'                   => $genders,
            'sywat_styles'              => $sywat_styles,
            'active_styles'             => $active_styles,
            'legacy_div_map'            => $legacy_div_map,
            'modal_archer'              => $modal_archer,
            'modal_edit_archer'         => $modal_edit_archer,
            'added_family_prompt'       => isset( $GLOBALS['sywat_added_family_prompt'] ) ? $GLOBALS['sywat_added_family_prompt'] : null,
        );
    }
}
