<?php
/**
 * Sub-Module: Results & Standings Data Access & Aggregation Engine
 * Path: includes/results/results-data.php
 * Description: Pure database retrieval and batch aggregation layer for 18-month rolling-window historical shooter lookups (filtered strictly by actual tournament competition dates in sywat_tournaments_list via set-based indexed InnoDB queries rather than WordPress import timestamps, excluding Guest, No-Show, and retired shooting styles, and applying a per-archer >= 2 established-style qualification threshold with automatic fallback for newer archers), single-tournament score queries via the indexed InnoDB store with legacy wp_options fallback (excluding Cancelled, Waitlist, No-Show, and un-checked-in zero-score pre-registrations so only participating/scored archers appear on tournament leaderboards, while supporting 1-day, 2-day, and 3-day round breakdowns, Inside-Out "I/Os" tie-breaker counts, and legacy TFAA class-code stripping), and multi-tournament Season Standings (indexed InnoDB tournament score reads with legacy batch fallback, incomplete "[INC]" round and Guest-entry exclusion, single-pass O(1) canonical identity resolution via sywat_normalize_archer_match_keys() and sywat_get_given_name_alias_map(), sequential Score 1 -> Score 2 -> Score 3 -> State X-count tie-breaking, and surname tie-breaker sorting).
 * Compliance: Pure data layer — zero HTML echo, zero presentation formatting, zero duplicated alias maps, set-based indexed InnoDB store reads, single-pass O(1) computational hoisting, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fetch distinct historical archer profiles across Indoor and Outdoor cycles (18-Month Rolling Window).
 * Evaluates the 18-month cutoff strictly against each tournament's actual competition date
 * (end_date / start_date in sywat_tournaments_list) rather than database row import timestamps,
 * executes a single set-based indexed query against {$wpdb->prefix}sywat_registrations for
 * participating/scored entries in eligible tournaments (including recent <18-month TFAA historical
 * imports while excluding multi-year-old archives), normalizes archer names into canonical
 * "First Last" format, excludes No-Show, Guest, and retired/inactive shooting styles, and
 * suppresses one-off experimental/typo styles (count < 2) whenever an archer has at least one
 * established style (count >= 2) in the 18-month window.
 *
 * @return array List of shooter objects for JS localization.
 */
if ( ! function_exists( 'sywat_get_historical_shooters' ) ) {
    function sywat_get_historical_shooters() {
        global $wpdb;

        $shooters        = array();
        $archer_profiles = array();
        $style_counts    = array();
        $has_div_res     = function_exists( 'sywat_results_resolve_division_record' );
        $has_style_res   = function_exists( 'sywat_results_resolve_style_record' );
        $has_clean_name  = function_exists( 'sywat_results_clean_archer_name' );
        $has_norm_fl     = function_exists( 'sywat_normalize_name_first_last' );
        $has_match_keys  = function_exists( 'sywat_normalize_archer_match_keys' );
        $now_ts          = function_exists( 'current_time' ) ? current_time( 'timestamp' ) : time();
        $cutoff_ts       = strtotime( '-18 months', $now_ts );
        $cutoff_ymd      = ( false !== $cutoff_ts ) ? gmdate( 'Y-m-d', $cutoff_ts ) : gmdate( 'Y-m-d', $now_ts - ( 548 * DAY_IN_SECONDS ) );

        // Build O(1) active shooting style whitelist so retired styles never surface as Check-In suggestions
        $inactive_styles = array();
        if ( function_exists( 'sywat_get_shooting_styles' ) ) {
            $all_styles = sywat_get_shooting_styles( true );
            if ( is_array( $all_styles ) ) {
                foreach ( $all_styles as $st_rec ) {
                    if ( is_array( $st_rec ) && isset( $st_rec['status'] ) && $st_rec['status'] !== 'active' && ! empty( $st_rec['label'] ) ) {
                        $inactive_styles[ strtolower( trim( (string) $st_rec['label'] ) ) ] = true;
                    }
                }
            }
        }

        // 1. Build O(1) map of tournaments whose actual competition date falls within the 18-month rolling window
        $all_tournaments    = get_option( 'sywat_tournaments_list', array() );
        $seasons_map        = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : get_option( 'sywat_seasons_list', array() );
        $eligible_slug_date = array();
        $excluded_slugs     = array();

        if ( is_array( $all_tournaments ) ) {
            foreach ( $all_tournaments as $t_name => $t_data ) {
                $t_slug = sanitize_title( (string) $t_name );
                if ( $t_slug === '' ) {
                    continue;
                }

                $comp_ymd = '';
                if ( is_array( $t_data ) ) {
                    $raw_end   = ! empty( $t_data['end_date'] ) ? trim( (string) $t_data['end_date'] ) : '';
                    $raw_start = ! empty( $t_data['start_date'] ) ? trim( (string) $t_data['start_date'] ) : '';
                    $candidate = ( $raw_end !== '' && strpos( $raw_end, '0000' ) !== 0 ) ? $raw_end : $raw_start;

                    if ( $candidate !== '' && strpos( $candidate, '0000' ) !== 0 ) {
                        $parsed_ts = strtotime( $candidate );
                        if ( false !== $parsed_ts ) {
                            $comp_ymd = gmdate( 'Y-m-d', $parsed_ts );
                        }
                    }

                    // Fallback to season end_date / start_date if individual event date was omitted
                    if ( $comp_ymd === '' && is_array( $seasons_map ) ) {
                        $s_key = ! empty( $t_data['season_slug'] ) ? (string) $t_data['season_slug'] : ( ! empty( $t_data['season'] ) ? (string) $t_data['season'] : '' );
                        if ( $s_key !== '' && isset( $seasons_map[ $s_key ] ) && is_array( $seasons_map[ $s_key ] ) ) {
                            $s_cand = ! empty( $seasons_map[ $s_key ]['end_date'] )
                                ? (string) $seasons_map[ $s_key ]['end_date']
                                : ( ! empty( $seasons_map[ $s_key ]['start_date'] ) ? (string) $seasons_map[ $s_key ]['start_date'] : '' );
                            if ( $s_cand !== '' ) {
                                $s_ts = strtotime( $s_cand );
                                if ( false !== $s_ts ) {
                                    $comp_ymd = gmdate( 'Y-m-d', $s_ts );
                                }
                            }
                        }
                    }
                }

                if ( $comp_ymd !== '' ) {
                    if ( $comp_ymd >= $cutoff_ymd ) {
                        $eligible_slug_date[ $t_slug ] = $comp_ymd;
                    } else {
                        $excluded_slugs[ $t_slug ] = true;
                    }
                } elseif ( ! is_array( $t_data ) || empty( $t_data['historical_import'] ) ) {
                    // Active non-historical tournament without an explicit date remains eligible if row timestamp is within 18 months
                    $eligible_slug_date[ $t_slug ] = '';
                } else {
                    $excluded_slugs[ $t_slug ] = true;
                }
            }
        }

        // Helper closure: normalize, validate, count style frequency, and retain newest profile per category in memory
        $ingest_candidate = function( $raw_name, $raw_div, $raw_gen, $raw_sty, $raw_type, $raw_phone, $comp_ymd ) use (
            &$archer_profiles,
            &$style_counts,
            $has_div_res,
            $has_style_res,
            $has_clean_name,
            $has_norm_fl,
            $has_match_keys,
            $inactive_styles
        ) {
            $name_str  = trim( (string) $raw_name );
            $div_str   = trim( (string) $raw_div );
            $gen_str   = trim( (string) $raw_gen );
            $style_str = trim( (string) $raw_sty );
            $type_str  = trim( (string) $raw_type );

            if ( $name_str === '' || $div_str === '' || $style_str === '' ) {
                return;
            }

            if (
                strcasecmp( $div_str, 'No Show' ) === 0 ||
                strcasecmp( $style_str, 'No Show' ) === 0 ||
                strcasecmp( $type_str, 'No Show' ) === 0 ||
                strcasecmp( $style_str, 'Guest' ) === 0 ||
                strcasecmp( $type_str, 'Guest' ) === 0 ||
                stripos( $name_str, '[guest]' ) !== false
            ) {
                return;
            }

            if ( $has_clean_name ) {
                $name_str = sywat_results_clean_archer_name( $name_str );
            }
            if ( $has_norm_fl ) {
                $name_str = sywat_normalize_name_first_last( $name_str );
            }
            $name_str = trim( preg_replace( '/\[.*?\]/', '', $name_str ) );
            if ( $name_str === '' ) {
                return;
            }

            $div_rec   = $has_div_res ? sywat_results_resolve_division_record( $div_str ) : null;
            $style_rec = $has_style_res ? sywat_results_resolve_style_record( $style_str ) : null;

            // Skip shooting styles that have been retired/deactivated in Shooting Styles Manager
            if ( is_array( $style_rec ) && isset( $style_rec['status'] ) && $style_rec['status'] !== 'active' ) {
                return;
            }

            $norm_div = ( is_array( $div_rec ) && ! empty( $div_rec['label'] ) ) ? trim( (string) $div_rec['label'] ) : $div_str;
            $norm_sty = ( is_array( $style_rec ) && ! empty( $style_rec['label'] ) ) ? trim( (string) $style_rec['label'] ) : $style_str;

            if ( strcasecmp( $norm_sty, 'Guest' ) === 0 || isset( $inactive_styles[ strtolower( $norm_sty ) ] ) ) {
                return;
            }

            $norm_gen = '';
            if ( $gen_str !== '' && strcasecmp( $gen_str, 'No Show' ) !== 0 ) {
                $g_low    = strtolower( $gen_str );
                $norm_gen = ( strpos( $g_low, 'f' ) === 0 ) ? 'Female' : ( ( strpos( $g_low, 'm' ) === 0 ) ? 'Male' : $gen_str );
            }

            $id_key = $has_match_keys
                ? sywat_normalize_archer_match_keys( $name_str )['exact']
                : strtolower( preg_replace( '/[[:space:]]+/', ' ', $name_str ) );
            if ( $id_key === '' ) {
                return;
            }

            $style_key = strtolower( $norm_sty );
            if ( ! isset( $style_counts[ $id_key ] ) ) {
                $style_counts[ $id_key ] = array();
            }
            if ( ! isset( $style_counts[ $id_key ][ $style_key ] ) ) {
                $style_counts[ $id_key ][ $style_key ] = 0;
            }
            $style_counts[ $id_key ][ $style_key ]++;

            $dedup_key = strtolower( $id_key . '___' . $norm_div . '___' . $norm_gen . '___' . $norm_sty );
            if ( ! isset( $archer_profiles[ $id_key ][ $dedup_key ] ) ) {
                $archer_profiles[ $id_key ][ $dedup_key ] = array(
                    'style_key' => $style_key,
                    'profile'   => array(
                        'name'      => $name_str,
                        'full_name' => $name_str,
                        'division'  => $norm_div,
                        'gender'    => $norm_gen,
                        'style'     => $norm_sty,
                        'phone'     => trim( (string) $raw_phone ),
                        'last_shot' => $comp_ymd,
                    ),
                );
            }
        };

        // Helper closure: finalize output applying >= 2 established-style qualification with fallback
        $finalize_shooters = function() use ( &$archer_profiles, &$style_counts ) {
            $result = array();
            foreach ( $archer_profiles as $id_key => $profiles_map ) {
                $counts                = isset( $style_counts[ $id_key ] ) ? $style_counts[ $id_key ] : array();
                $has_established_style = false;
                foreach ( $counts as $cnt ) {
                    if ( $cnt >= 2 ) {
                        $has_established_style = true;
                        break;
                    }
                }

                foreach ( $profiles_map as $entry ) {
                    $s_key = $entry['style_key'];
                    if ( $has_established_style && ( ! isset( $counts[ $s_key ] ) || $counts[ $s_key ] < 2 ) ) {
                        continue;
                    }
                    $result[] = $entry['profile'];
                }
            }
            return $result;
        };

        // 2. Primary Source: Set-based indexed InnoDB query scoped strictly to <18-month tournament slugs
        $use_innodb = function_exists( 'sywat_reg_store_ensure_ready' ) && function_exists( 'sywat_reg_store_table_name' ) && sywat_reg_store_ensure_ready();

        if ( $use_innodb ) {
            if ( empty( $eligible_slug_date ) ) {
                return $shooters;
            }

            // Sort eligible tournament slugs newest competition date first so most recent profiles win deduplication order
            arsort( $eligible_slug_date );
            $slug_list    = array_keys( $eligible_slug_date );
            $placeholders = implode( ', ', array_fill( 0, count( $slug_list ), '%s' ) );
            $reg_table    = sywat_reg_store_table_name();

            $sql = "
                SELECT tournament_slug, archer_name, updated_at, record_json
                FROM {$reg_table}
                WHERE tournament_slug IN ({$placeholders})
                  AND is_deleted = 0
                  AND archer_name != ''
                ORDER BY updated_at DESC, id DESC
            ";

            $rows = $wpdb->get_results( $wpdb->prepare( $sql, $slug_list ) );
            if ( is_array( $rows ) ) {
                // Sort fetched rows by their tournament's actual competition date descending
                usort( $rows, function( $a, $b ) use ( $eligible_slug_date ) {
                    $da = isset( $eligible_slug_date[ $a->tournament_slug ] ) ? $eligible_slug_date[ $a->tournament_slug ] : '';
                    $db = isset( $eligible_slug_date[ $b->tournament_slug ] ) ? $eligible_slug_date[ $b->tournament_slug ] : '';
                    if ( $da !== $db ) {
                        return strcmp( $db, $da );
                    }
                    return strcmp( (string) $b->updated_at, (string) $a->updated_at );
                } );

                foreach ( $rows as $row ) {
                    $decoded    = ! empty( $row->record_json ) ? json_decode( (string) $row->record_json, true ) : null;
                    $status_str = ( is_array( $decoded ) && isset( $decoded['status'] ) ) ? trim( (string) $decoded['status'] ) : '';
                    if ( strcasecmp( $status_str, 'Cancelled' ) === 0 || strcasecmp( $status_str, 'Waitlist' ) === 0 ) {
                        continue;
                    }

                    $t_slug   = (string) $row->tournament_slug;
                    $comp_ymd = isset( $eligible_slug_date[ $t_slug ] ) ? $eligible_slug_date[ $t_slug ] : '';

                    // If tournament had no explicit start/end date, enforce 18-month check on row updated_at
                    if ( $comp_ymd === '' ) {
                        $row_ts = ! empty( $row->updated_at ) ? strtotime( (string) $row->updated_at ) : false;
                        if ( false === $row_ts || $row_ts < $cutoff_ts ) {
                            continue;
                        }
                        $comp_ymd = gmdate( 'Y-m-d', $row_ts );
                    }

                    $raw_type = ( is_array( $decoded ) && isset( $decoded['type'] ) ) ? (string) $decoded['type'] : '';
                    $phone    = ( is_array( $decoded ) && isset( $decoded['phone'] ) ) ? (string) $decoded['phone'] : '';
                    $r_name   = ( is_array( $decoded ) && ! empty( $decoded['name'] ) ) ? (string) $decoded['name'] : (string) $row->archer_name;
                    $r_div    = ( is_array( $decoded ) && ! empty( $decoded['division'] ) ) ? (string) $decoded['division'] : '';
                    $r_gen    = ( is_array( $decoded ) && ! empty( $decoded['gender'] ) ) ? (string) $decoded['gender'] : '';
                    $r_sty    = ( is_array( $decoded ) && ! empty( $decoded['style'] ) ) ? (string) $decoded['style'] : '';

                    $ingest_candidate( $r_name, $r_div, $r_gen, $r_sty, $raw_type, $phone, $comp_ymd );
                }
            }

            return $finalize_shooters();
        }

        // 3. Legacy Fallback (Only when InnoDB registrations store is unavailable): scoped wp_options read
        if ( ! empty( $eligible_slug_date ) ) {
            arsort( $eligible_slug_date );
            $like_clauses = array();
            $like_params  = array();
            $prefix_dates = array();

            foreach ( $eligible_slug_date as $t_slug => $c_ymd ) {
                $pfx                  = 'sywat_t_' . $t_slug . '_';
                $prefix_dates[ $pfx ] = $c_ymd;
                $like_clauses[]       = 'option_name LIKE %s';
                $like_params[]        = $wpdb->esc_like( $pfx ) . '%';
            }

            uksort( $prefix_dates, function( $a, $b ) {
                return strlen( $b ) <=> strlen( $a );
            } );

            $opt_sql     = "SELECT option_name, option_value FROM {$wpdb->options} WHERE " . implode( ' OR ', $like_clauses );
            $opt_results = $wpdb->get_results( $wpdb->prepare( $opt_sql, $like_params ) );

            if ( is_array( $opt_results ) ) {
                foreach ( $opt_results as $opt_row ) {
                    $reg = maybe_unserialize( $opt_row->option_value );
                    if ( ! is_array( $reg ) || empty( $reg['name'] ) ) {
                        continue;
                    }

                    $status_val = isset( $reg['status'] ) ? trim( (string) $reg['status'] ) : '';
                    if ( strcasecmp( $status_val, 'Cancelled' ) === 0 || strcasecmp( $status_val, 'Waitlist' ) === 0 ) {
                        continue;
                    }

                    $comp_ymd = '';
                    $opt_name = (string) $opt_row->option_name;
                    foreach ( $prefix_dates as $pfx => $c_ymd ) {
                        if ( strpos( $opt_name, $pfx ) === 0 ) {
                            $comp_ymd = $c_ymd;
                            break;
                        }
                    }

                    if ( $comp_ymd === '' ) {
                        $raw_dt = ! empty( $reg['created_at'] ) ? (string) $reg['created_at'] : ( ! empty( $reg['updated_at'] ) ? (string) $reg['updated_at'] : '' );
                        $dt_ts  = $raw_dt !== '' ? strtotime( $raw_dt ) : false;
                        if ( false === $dt_ts || $dt_ts < $cutoff_ts ) {
                            continue;
                        }
                        $comp_ymd = gmdate( 'Y-m-d', $dt_ts );
                    }

                    $ingest_candidate(
                        $reg['name'],
                        isset( $reg['division'] ) ? $reg['division'] : '',
                        isset( $reg['gender'] ) ? $reg['gender'] : '',
                        isset( $reg['style'] ) ? $reg['style'] : '',
                        isset( $reg['type'] ) ? $reg['type'] : '',
                        isset( $reg['phone'] ) ? $reg['phone'] : '',
                        $comp_ymd
                    );
                }
            }
        }

        return $finalize_shooters();
    }
}

/**
 * Fetch participating/scored records for a given tournament from the indexed InnoDB store
 * (with legacy wp_options fallback), excluding Cancelled, Waitlist, No-Show, and un-checked-in
 * zero-score pre-registrations, normalizing division and style labels via O(1) lookup maps,
 * stripping legacy TFAA class codes from imported names, and preserving registration 'type'
 * (e.g., 'Guest'), 'is_inc', Inside-Out ('io_count' / 'has_io'), and multi-day round score
 * breakdowns (r1/r2/r3).
 *
 * @param string $t_name Tournament title.
 * @return array         Normalized list of score entries for the tournament.
 */
if ( ! function_exists( 'sywat_get_tournament_scores' ) ) {
    function sywat_get_tournament_scores( $t_name ) {
        $scores         = array();
        $has_div_res    = function_exists( 'sywat_results_resolve_division_record' );
        $has_style_res  = function_exists( 'sywat_results_resolve_style_record' );
        $has_clean_name = function_exists( 'sywat_results_clean_archer_name' );

        $records = array();
        if ( function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
            $records = sywat_reg_store_get_tournament_records(
                $t_name,
                array( 'exclude_historical' => false )
            );
        } else {
            global $wpdb;
            $t_slug  = sanitize_title( $t_name );
            $results = $wpdb->get_results( $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( 'sywat_t_' . $t_slug . '_' ) . '%'
            ) );

            if ( is_array( $results ) ) {
                foreach ( $results as $row ) {
                    $reg = maybe_unserialize( $row->option_value );
                    if ( is_array( $reg ) ) {
                        $records[] = $reg;
                    }
                }
            }
        }

        if ( ! is_array( $records ) ) {
            return $scores;
        }

        foreach ( $records as $reg ) {
            if ( ! is_array( $reg ) ) {
                continue;
            }

            $status_val = isset( $reg['status'] ) ? trim( (string) $reg['status'] ) : '';
            if ( strcasecmp( $status_val, 'Cancelled' ) === 0 || strcasecmp( $status_val, 'Waitlist' ) === 0 ) {
                continue;
            }

            $raw_div_check   = isset( $reg['division'] ) ? trim( (string) $reg['division'] ) : '';
            $raw_style_check = isset( $reg['style'] ) ? trim( (string) $reg['style'] ) : '';
            $raw_type_check  = isset( $reg['type'] ) ? trim( (string) $reg['type'] ) : '';

            if ( strcasecmp( $raw_div_check, 'No Show' ) === 0 || strcasecmp( $raw_style_check, 'No Show' ) === 0 || strcasecmp( $raw_type_check, 'No Show' ) === 0 ) {
                continue;
            }

            $score_val = ( isset( $reg['score'] ) && $reg['score'] !== '' && $reg['score'] !== null ) ? intval( $reg['score'] ) : 0;
            $x_val     = ( isset( $reg['x_count'] ) && $reg['x_count'] !== '' && $reg['x_count'] !== null ) ? intval( $reg['x_count'] ) : 0;
            $is_inc    = ! empty( $reg['is_inc'] ) ? 1 : 0;

            // Exclude un-checked-in pre-registrations with zero recorded score (No-Shows)
            if ( empty( $reg['checked_in'] ) && $score_val <= 0 && $x_val <= 0 && ! $is_inc ) {
                continue;
            }

            $io_val     = ( isset( $reg['io_count'] ) && $reg['io_count'] !== '' && $reg['io_count'] !== null ) ? max( 0, intval( $reg['io_count'] ) ) : 0;
            $has_io     = ( ! empty( $reg['has_io'] ) || $io_val > 0 ) ? 1 : 0;
            $round_days = isset( $reg['round_days'] ) ? max( 1, intval( $reg['round_days'] ) ) : 1;
            $r1_score   = isset( $reg['r1_score'] ) ? intval( $reg['r1_score'] ) : $score_val;
            $r1_xs      = isset( $reg['r1_xs'] ) ? intval( $reg['r1_xs'] ) : $x_val;
            $r2_score   = isset( $reg['r2_score'] ) ? intval( $reg['r2_score'] ) : 0;
            $r2_xs      = isset( $reg['r2_xs'] ) ? intval( $reg['r2_xs'] ) : 0;
            $r3_score   = isset( $reg['r3_score'] ) ? intval( $reg['r3_score'] ) : 0;
            $r3_xs      = isset( $reg['r3_xs'] ) ? intval( $reg['r3_xs'] ) : 0;

            $raw_div  = $raw_div_check !== '' ? $raw_div_check : 'Adult (18 - 49)';
            $div_rec  = $has_div_res ? sywat_results_resolve_division_record( $raw_div ) : null;
            $norm_div = ( $div_rec && ! empty( $div_rec['label'] ) ) ? $div_rec['label'] : $raw_div;

            $raw_style  = $raw_style_check !== '' ? $raw_style_check : 'FS – Freestyle';
            $style_rec  = $has_style_res ? sywat_results_resolve_style_record( $raw_style ) : null;
            $norm_style = ( $style_rec && ! empty( $style_rec['label'] ) ) ? $style_rec['label'] : $raw_style;

            $raw_name = isset( $reg['name'] ) ? trim( (string) $reg['name'] ) : 'Archer';
            if ( $has_clean_name && $raw_name !== '' ) {
                $raw_name = sywat_results_clean_archer_name( $raw_name );
            }

            $scores[] = array(
                'id'          => isset( $reg['id'] ) ? $reg['id'] : '',
                'row_version' => isset( $reg['version'] ) ? max( 0, intval( $reg['version'] ) ) : 0,
                'name'        => $raw_name,
                'tfaa_id'     => isset( $reg['tfaa_id'] ) ? trim( (string) $reg['tfaa_id'] ) : '',
                'type'        => $raw_type_check,
                'division'    => $norm_div,
                'gender'      => isset( $reg['gender'] ) ? $reg['gender'] : 'Male',
                'style'       => $norm_style,
                'round_days'  => $round_days,
                'r1_score'    => $r1_score,
                'r1_xs'       => $r1_xs,
                'r2_score'    => $r2_score,
                'r2_xs'       => $r2_xs,
                'r3_score'    => $r3_score,
                'r3_xs'       => $r3_xs,
                'score'       => $score_val,
                'x_count'     => $x_val,
                'io_count'    => $io_val,
                'has_io'      => $has_io,
                'is_inc'      => $is_inc,
                'tournament'  => $t_name,
            );
        }

        return $scores;
    }
}

/**
 * Aggregates season standings grouped by Division + Gender -> Style across all published
 * tournaments in the season via indexed InnoDB store reads (with legacy wp_options fallback).
 * EXCLUDES all incomplete ("[INC]") rounds, Guest entries (type === 'Guest', style === 'Guest',
 * or '[Guest]' tags), score-0 cards, and secondary re-entries entirely.
 * Resolves each archer's canonical O(1) identity key in a single pass via
 * sywat_normalize_archer_match_keys() and sywat_get_given_name_alias_map() so
 * identical archers with differing/missing tfaa_ids and unambiguous given-name variants
 * ("Chris Clark" <-> "Christopher Clark") merge cleanly, enforces 'scores_published',
 * and breaks ties on Total Score + Total X-Count sequentially across Score 1 -> Score 2 ->
 * Score 3 -> State (score then X-count descending) before falling back to surname order.
 *
 * @param string $season_slug Target season slug.
 * @return array              Associative array with 'season', 'best_n', and 'groups'.
 */
if ( ! function_exists( 'sywat_aggregate_season_standings' ) ) {
    function sywat_aggregate_season_standings( $season_slug ) {
        $seasons          = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : array();
        $season           = isset( $seasons[ $season_slug ] ) ? $seasons[ $season_slug ] : null;
        $best_n           = ( $season && isset( $season['best_n_count'] ) ) ? intval( $season['best_n_count'] ) : 3;
        $has_match_keys   = function_exists( 'sywat_normalize_archer_match_keys' );
        $alias_map        = function_exists( 'sywat_get_given_name_alias_map' ) ? sywat_get_given_name_alias_map() : array();
        $has_div_res      = function_exists( 'sywat_results_resolve_division_record' );
        $has_style_res    = function_exists( 'sywat_results_resolve_style_record' );
        $has_clean_name   = function_exists( 'sywat_results_clean_archer_name' );
        $has_heading_fn   = function_exists( 'sywat_format_div_gen_heading' );
        $has_dg_weight_fn = function_exists( 'sywat_get_div_gen_sort_weight' );
        $has_st_weight_fn = function_exists( 'sywat_get_style_sort_weight' );

        $all_tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $all_tournaments ) ) {
            $all_tournaments = array();
        }

        $matching_tournaments = array();
        $tourn_lookup_lower   = array();

        foreach ( $all_tournaments as $t_name => $t_data ) {
            $t_season     = function_exists( 'sywat_get_tournament_season_slug' ) ? sywat_get_tournament_season_slug( $t_data ) : '';
            $is_published = ! empty( $t_data['scores_published'] );

            if ( $t_season === $season_slug && $is_published ) {
                $matching_tournaments[ $t_name ]                    = ( stripos( $t_name, 'state' ) !== false );
                $tourn_lookup_lower[ strtolower( trim( $t_name ) ) ] = $t_name;
            }
        }

        if ( empty( $matching_tournaments ) ) {
            return array(
                'season' => $season,
                'best_n' => $best_n,
                'groups' => array(),
            );
        }

        $records_by_tourn = array();
        if ( function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
            foreach ( array_keys( $matching_tournaments ) as $t_name ) {
                $t_recs = sywat_reg_store_get_tournament_records(
                    $t_name,
                    array( 'exclude_historical' => false )
                );
                if ( is_array( $t_recs ) && ! empty( $t_recs ) ) {
                    $records_by_tourn[ $t_name ] = $t_recs;
                }
            }
        } else {
            global $wpdb;
            $prefix_to_tourn = array();
            $like_clauses    = array();
            $like_params     = array();

            foreach ( array_keys( $matching_tournaments ) as $t_name ) {
                $t_slug                      = sanitize_title( $t_name );
                $prefix                      = 'sywat_t_' . $t_slug . '_';
                $prefix_to_tourn[ $prefix ]  = $t_name;
                $like_clauses[]              = 'option_name LIKE %s';
                $like_params[]               = $wpdb->esc_like( $prefix ) . '%';
            }

            uksort( $prefix_to_tourn, function( $a, $b ) {
                return strlen( $b ) <=> strlen( $a );
            } );

            $sql     = "SELECT option_name, option_value FROM {$wpdb->options} WHERE " . implode( ' OR ', $like_clauses );
            $results = $wpdb->get_results( $wpdb->prepare( $sql, $like_params ) );

            if ( is_array( $results ) ) {
                foreach ( $results as $row ) {
                    $reg = maybe_unserialize( $row->option_value );
                    if ( ! is_array( $reg ) ) {
                        continue;
                    }

                    $resolved_tourn = '';
                    if ( ! empty( $reg['tournament'] ) ) {
                        $t_lower = strtolower( trim( (string) $reg['tournament'] ) );
                        if ( isset( $tourn_lookup_lower[ $t_lower ] ) ) {
                            $resolved_tourn = $tourn_lookup_lower[ $t_lower ];
                        }
                    }
                    if ( $resolved_tourn === '' && isset( $row->option_name ) ) {
                        $opt_name = (string) $row->option_name;
                        foreach ( $prefix_to_tourn as $pfx => $cand_tourn ) {
                            if ( strpos( $opt_name, $pfx ) === 0 ) {
                                $resolved_tourn = $cand_tourn;
                                break;
                            }
                        }
                    }
                    if ( $resolved_tourn !== '' && isset( $matching_tournaments[ $resolved_tourn ] ) ) {
                        $records_by_tourn[ $resolved_tourn ][] = $reg;
                    }
                }
            }
        }

        $scores_by_tourn = array();
        foreach ( $records_by_tourn as $t_name => $t_regs ) {
            if ( ! isset( $matching_tournaments[ $t_name ] ) || ! is_array( $t_regs ) ) {
                continue;
            }

            foreach ( $t_regs as $reg ) {
                if ( ! is_array( $reg ) ) {
                    continue;
                }

                $score_val = ( isset( $reg['score'] ) && $reg['score'] !== '' && $reg['score'] !== null ) ? intval( $reg['score'] ) : 0;
                if ( $score_val <= 0 ) {
                    continue;
                }

                $raw_name = isset( $reg['name'] ) ? trim( (string) $reg['name'] ) : 'Archer';
                if ( $has_clean_name && $raw_name !== '' ) {
                    $raw_name = sywat_results_clean_archer_name( $raw_name );
                }
                $raw_style = isset( $reg['style'] ) && trim( (string) $reg['style'] ) !== '' ? trim( (string) $reg['style'] ) : 'FS – Freestyle';
                $raw_type  = isset( $reg['type'] ) ? trim( (string) $reg['type'] ) : '';

                // Exclude all incomplete ([INC]) rounds from Season Standings
                if ( ! empty( $reg['is_inc'] ) || stripos( $raw_name, '[inc]' ) !== false || strcasecmp( $raw_type, 'INC' ) === 0 ) {
                    continue;
                }

                // Exclude all Guest entries (including synced type === 'Guest' records)
                if ( strcasecmp( $raw_type, 'Guest' ) === 0 || strcasecmp( $raw_style, 'Guest' ) === 0 || stripos( $raw_name, '[guest]' ) !== false ) {
                    continue;
                }

                $x_val     = ( isset( $reg['x_count'] ) && $reg['x_count'] !== '' && $reg['x_count'] !== null ) ? intval( $reg['x_count'] ) : 0;
                $raw_div   = isset( $reg['division'] ) && trim( (string) $reg['division'] ) !== '' ? trim( (string) $reg['division'] ) : 'Adult (18 - 49)';
                $div_rec   = $has_div_res ? sywat_results_resolve_division_record( $raw_div ) : null;
                $norm_div  = ( $div_rec && ! empty( $div_rec['label'] ) ) ? $div_rec['label'] : $raw_div;
                $style_rec = $has_style_res ? sywat_results_resolve_style_record( $raw_style ) : null;
                $norm_sty  = ( $style_rec && ! empty( $style_rec['label'] ) ) ? $style_rec['label'] : $raw_style;

                if ( strcasecmp( $norm_sty, 'Guest' ) === 0 ) {
                    continue;
                }

                // Single-pass O(1) canonical identity key (folds middle initials, suffix periods, and unambiguous given-name aliases)
                $name_keys = $has_match_keys
                    ? sywat_normalize_archer_match_keys( $raw_name )
                    : array(
                        'exact'       => strtolower( trim( preg_replace( '/[[:space:]]+/', ' ', str_replace( '.', ' ', $raw_name ) ) ) ),
                        'fl'          => strtolower( trim( preg_replace( '/[[:space:]]+/', ' ', str_replace( '.', ' ', $raw_name ) ) ) ),
                        'first'       => '',
                        'last'        => '',
                        'suffix'      => '',
                        'token_count' => 1,
                    );

                $first_tok = isset( $name_keys['first'] ) ? $name_keys['first'] : '';
                $last_tok  = isset( $name_keys['last'] ) ? $name_keys['last'] : '';
                $sfx_tok   = isset( $name_keys['suffix'] ) ? $name_keys['suffix'] : '';

                if ( $first_tok !== '' && $last_tok !== '' && $name_keys['token_count'] >= 2 ) {
                    $canon_first = ( isset( $alias_map[ $first_tok ] ) && count( $alias_map[ $first_tok ] ) === 1 )
                        ? $alias_map[ $first_tok ][0]
                        : $first_tok;
                    $archer_key  = 'fl_' . $canon_first . '___' . $last_tok . ( $sfx_tok !== '' ? '___' . $sfx_tok : '' );
                } elseif ( ! empty( $name_keys['fl'] ) ) {
                    $archer_key = 'fl_' . $name_keys['fl'];
                } else {
                    $archer_key = 'ex_' . $name_keys['exact'];
                }

                $scores_by_tourn[ $t_name ][] = array(
                    'id'         => isset( $reg['id'] ) ? $reg['id'] : '',
                    'name'       => $raw_name,
                    'tfaa_id'    => isset( $reg['tfaa_id'] ) ? trim( (string) $reg['tfaa_id'] ) : '',
                    'archer_key' => $archer_key,
                    'name_keys'  => $name_keys,
                    'type'       => $raw_type,
                    'division'   => $norm_div,
                    'gender'     => isset( $reg['gender'] ) ? $reg['gender'] : 'Male',
                    'style'      => $norm_sty,
                    'score'      => $score_val,
                    'x_count'    => $x_val,
                    'tournament' => $t_name,
                );
            }
        }

        $groups = array();

        foreach ( $matching_tournaments as $t_name => $is_state_tourn ) {
            if ( empty( $scores_by_tourn[ $t_name ] ) ) {
                continue;
            }

            $grouped_per_tournament = array();
            foreach ( $scores_by_tourn[ $t_name ] as $s ) {
                $dgs_key = $s['division'] . '|||' . $s['gender'] . '|||' . $s['style'];
                $grouped_per_tournament[ $dgs_key ][ $s['archer_key'] ][] = $s;
            }

            $deduped_scores = array();
            foreach ( $grouped_per_tournament as $dgs_key => $archers_map ) {
                foreach ( $archers_map as $archer_key => $entries ) {
                    if ( count( $entries ) > 1 ) {
                        usort( $entries, function( $p, $q ) {
                            if ( $p['score'] === $q['score'] ) {
                                return $q['x_count'] - $p['x_count'];
                            }
                            return $q['score'] - $p['score'];
                        } );
                    }
                    $deduped_scores[] = $entries[0];
                }
            }

            foreach ( $deduped_scores as $s ) {
                $div_gen_key = $s['division'] . '|||' . $s['gender'];
                $style_key   = $s['style'];
                $archer_key  = $s['archer_key'];

                if ( ! isset( $groups[ $div_gen_key ] ) ) {
                    $groups[ $div_gen_key ] = array(
                        'division' => $s['division'],
                        'gender'   => $s['gender'],
                        'heading'  => $has_heading_fn ? sywat_format_div_gen_heading( $s['division'], $s['gender'] ) : trim( $s['division'] . ' ' . $s['gender'] ),
                        'styles'   => array(),
                    );
                }

                if ( ! isset( $groups[ $div_gen_key ]['styles'][ $style_key ] ) ) {
                    $groups[ $div_gen_key ]['styles'][ $style_key ] = array();
                }

                if ( ! isset( $groups[ $div_gen_key ]['styles'][ $style_key ][ $archer_key ] ) ) {
                    $groups[ $div_gen_key ]['styles'][ $style_key ][ $archer_key ] = array(
                        'name'             => $s['name'],
                        'tfaa_id'          => $s['tfaa_id'],
                        'name_keys'        => $s['name_keys'],
                        'division'         => $s['division'],
                        'gender'           => $s['gender'],
                        'style'            => $s['style'],
                        'qualifier_scores' => array(),
                        'state_score'      => null,
                    );
                } else {
                    // Prefer fuller given name (e.g., "Christopher Clark" over "Chris Clark") and retain non-empty tfaa_id
                    $existing_ref =& $groups[ $div_gen_key ]['styles'][ $style_key ][ $archer_key ];
                    $curr_first   = isset( $existing_ref['name_keys']['first'] ) ? $existing_ref['name_keys']['first'] : '';
                    $new_first    = isset( $s['name_keys']['first'] ) ? $s['name_keys']['first'] : '';
                    if ( strlen( $new_first ) > strlen( $curr_first ) ) {
                        $existing_ref['name']      = $s['name'];
                        $existing_ref['name_keys'] = $s['name_keys'];
                    }
                    if ( empty( $existing_ref['tfaa_id'] ) && ! empty( $s['tfaa_id'] ) ) {
                        $existing_ref['tfaa_id'] = $s['tfaa_id'];
                    }
                    unset( $existing_ref );
                }

                if ( $is_state_tourn ) {
                    $groups[ $div_gen_key ]['styles'][ $style_key ][ $archer_key ]['state_score'] = $s;
                } else {
                    $groups[ $div_gen_key ]['styles'][ $style_key ][ $archer_key ]['qualifier_scores'][] = $s;
                }
            }
        }

        uksort( $groups, function( $keyA, $keyB ) use ( $has_dg_weight_fn ) {
            list( $divA, $genA ) = explode( '|||', $keyA );
            list( $divB, $genB ) = explode( '|||', $keyB );

            $wA = $has_dg_weight_fn ? sywat_get_div_gen_sort_weight( $divA, $genA ) : 50;
            $wB = $has_dg_weight_fn ? sywat_get_div_gen_sort_weight( $divB, $genB ) : 50;

            if ( $wA !== $wB ) {
                return $wA - $wB;
            }
            return strcasecmp( $keyA, $keyB );
        } );

        foreach ( $groups as $dg_key => &$group ) {
            uksort( $group['styles'], function( $stA, $stB ) use ( $has_st_weight_fn ) {
                $wA = $has_st_weight_fn ? sywat_get_style_sort_weight( $stA ) : 50;
                $wB = $has_st_weight_fn ? sywat_get_style_sort_weight( $stB ) : 50;
                if ( $wA !== $wB ) {
                    return $wA - $wB;
                }
                return strcasecmp( $stA, $stB );
            } );

            foreach ( $group['styles'] as $st_key => &$archers ) {
                $processed = array();

                foreach ( $archers as $a_key => $a ) {
                    usort( $a['qualifier_scores'], function( $p, $q ) {
                        if ( $p['score'] === $q['score'] ) {
                            return $q['x_count'] - $p['x_count'];
                        }
                        return $q['score'] - $p['score'];
                    } );

                    $score_1 = isset( $a['qualifier_scores'][0] ) ? $a['qualifier_scores'][0] : null;
                    $score_2 = isset( $a['qualifier_scores'][1] ) ? $a['qualifier_scores'][1] : null;
                    $score_3 = isset( $a['qualifier_scores'][2] ) ? $a['qualifier_scores'][2] : null;
                    $state_s = $a['state_score'];

                    $total_score   = 0;
                    $total_x_count = 0;

                    $kept_list = array_filter( array( $score_1, $score_2, $score_3, $state_s ) );
                    foreach ( $kept_list as $ks ) {
                        $total_score   += $ks['score'];
                        $total_x_count += $ks['x_count'];
                    }

                    $nk          = $a['name_keys'];
                    $surname_key = trim(
                        ( isset( $nk['last'] ) ? $nk['last'] : '' ) . ' ' .
                        ( isset( $nk['suffix'] ) ? $nk['suffix'] : '' ) . ', ' .
                        ( isset( $nk['first'] ) ? $nk['first'] : $a['name'] )
                    );

                    $processed[] = array(
                        'name'          => $a['name'],
                        'surname_key'   => $surname_key,
                        'tfaa_id'       => $a['tfaa_id'],
                        'division'      => $a['division'],
                        'gender'        => $a['gender'],
                        'style'         => $a['style'],
                        'score_1'       => $score_1,
                        'score_2'       => $score_2,
                        'score_3'       => $score_3,
                        'state_score'   => $state_s,
                        'total_score'   => $total_score,
                        'total_x_count' => $total_x_count,
                    );
                }

                usort( $processed, function( $x, $y ) {
                    if ( $x['total_score'] !== $y['total_score'] ) {
                        return $y['total_score'] - $x['total_score'];
                    }
                    if ( $x['total_x_count'] !== $y['total_x_count'] ) {
                        return $y['total_x_count'] - $x['total_x_count'];
                    }

                    // Sequential slot tie-breaker: Score 1 -> Score 2 -> Score 3 -> State (score, then X-count descending)
                    $slots = array( 'score_1', 'score_2', 'score_3', 'state_score' );
                    foreach ( $slots as $slot ) {
                        $s_x = isset( $x[ $slot ]['score'] ) ? intval( $x[ $slot ]['score'] ) : 0;
                        $s_y = isset( $y[ $slot ]['score'] ) ? intval( $y[ $slot ]['score'] ) : 0;
                        if ( $s_x !== $s_y ) {
                            return $s_y - $s_x;
                        }

                        $x_x = isset( $x[ $slot ]['x_count'] ) ? intval( $x[ $slot ]['x_count'] ) : 0;
                        $x_y = isset( $y[ $slot ]['x_count'] ) ? intval( $y[ $slot ]['x_count'] ) : 0;
                        if ( $x_x !== $x_y ) {
                            return $x_y - $x_x;
                        }
                    }

                    return strcasecmp( $x['surname_key'], $y['surname_key'] );
                } );

                $archers = $processed;
            }
            unset( $archers );
        }
        unset( $group );

        return array(
            'season' => $season,
            'best_n' => $best_n,
            'groups' => $groups,
        );
    }
}
/**
 * Retrieve the normalized master tournaments list for Results & Standings views
 * without invoking get_option() inside view templates.
 *
 * @return array<string, mixed> Master tournaments dictionary keyed by tournament title.
 */
if ( ! function_exists( 'sywat_results_get_tournaments_list' ) ) {
    function sywat_results_get_tournaments_list() {
        $all_tournaments = get_option( 'sywat_tournaments_list', array() );
        return is_array( $all_tournaments ) ? $all_tournaments : array();
    }
}

/**
 * Bulk-fetch fallback tournament date strings (sywat_dates_{slug}) for an array of
 * tournament titles in a single set-based SQL query (O(1) query count, eliminating
 * N+1 get_option() calls inside directory rendering loops).
 *
 * @param array<int, string> $tournament_names List of tournament names requiring fallback date lookup.
 * @return array<string, string>               Associative map of tournament_name => date string ('—' when unset).
 */
if ( ! function_exists( 'sywat_results_get_dates_map' ) ) {
    function sywat_results_get_dates_map( $tournament_names ) {
        global $wpdb;

        $dates_map = array();
        if ( ! is_array( $tournament_names ) || empty( $tournament_names ) ) {
            return $dates_map;
        }

        $opt_to_names = array();
        foreach ( $tournament_names as $raw_name ) {
            $t_name = (string) $raw_name;
            if ( $t_name === '' ) {
                continue;
            }
            $dates_map[ $t_name ] = '—';
            $slug                 = sanitize_title( $t_name );
            if ( $slug !== '' ) {
                $opt_key                    = 'sywat_dates_' . $slug;
                $opt_to_names[ $opt_key ][] = $t_name;
            }
        }

        if ( empty( $opt_to_names ) ) {
            return $dates_map;
        }

        $opt_keys     = array_keys( $opt_to_names );
        $placeholders = implode( ', ', array_fill( 0, count( $opt_keys ), '%s' ) );
        $rows         = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$placeholders})",
                $opt_keys
            )
        );

        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $o_name = isset( $row->option_name ) ? (string) $row->option_name : '';
                $o_val  = isset( $row->option_value ) ? trim( (string) $row->option_value ) : '';
                if ( $o_val !== '' && isset( $opt_to_names[ $o_name ] ) ) {
                    foreach ( $opt_to_names[ $o_name ] as $matched_t_name ) {
                        $dates_map[ $matched_t_name ] = $o_val;
                    }
                }
            }
        }

        return $dates_map;
    }
}
