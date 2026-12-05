<?php
/**
 * Shared Module: TFAA Event Score Scraper & Verbatim Sync Engine
 * Path: includes/common/sywat-tfaa-sync.php
 * Description: Standalone TFAA remote HTTP scraper, HTML parser, and verbatim sync engine integrated with database-configured shooting styles and age divisions. Resolves parenthetical TFAA style codes (e.g., "(MBH)", "(BHFS)", "(FSLR)") prior to full-text lookup to prevent substring collisions, persists incomplete-round flags ("is_inc") on "[INC]" entries (and preserves manual staff "INC" flags across re-syncs) so Season Standings can exclude partial rounds while preserving individual tournament scorecards, treats texasfieldarchery.org as the authoritative system of record by purging prior TFAA-synced rows on re-import (with canonical tournament-first batch deletion and SQL safety sweep), deduplicates parsed entries before matching so re-syncs never create duplicate [Guest] rows, updates matching local pre-registrations unconditionally, imports all TFAA entries verbatim inside an atomic nested-safe InnoDB transaction batch routed through {$wpdb->prefix}sywat_registrations (with legacy wp_options fallback), acquires per-tournament MySQL advisory locks (sywat_reg_store_acquire_lock), and executes an Unlock -> Populate -> Lock cycle on all shooting lines strictly post-commit so imported scores are protected from accidental online edits.
 * Compliance: Pure backend sync layer — zero HTML echo, DRY reuse of shared identity & style helpers, hoisted match metadata, per-tournament locking, set-based InnoDB batch persistence (with legacy wp_options fallback), post-commit option/cache writes with autoload = false, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 8.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Auto-expands physical line capacity if imported TFAA batch exceeds current limits.
 *
 * @param array  $t_data   Tournament configuration array (passed by reference).
 * @param string $line_idx Target line index key.
 * @param int    $req_20yd Required 20-yard capacity.
 * @param int    $req_cub  Required Cub capacity.
 * @param string $t_name   Tournament title.
 * @return void
 */
if ( ! function_exists( 'sywat_auto_expand_line_capacity' ) ) {
    function sywat_auto_expand_line_capacity( &$t_data, $line_idx, $req_20yd, $req_cub, $t_name ) {
        if ( ! isset( $t_data['lines'][ $line_idx ] ) ) {
            return;
        }

        $updated      = false;
        $current_20yd = isset( $t_data['lines'][ $line_idx ]['cap_20yd'] ) ? intval( $t_data['lines'][ $line_idx ]['cap_20yd'] ) : 20;
        $current_cub  = isset( $t_data['lines'][ $line_idx ]['cap_cub'] )  ? intval( $t_data['lines'][ $line_idx ]['cap_cub'] )  : 5;

        if ( $req_20yd > $current_20yd ) {
            $t_data['lines'][ $line_idx ]['cap_20yd'] = $req_20yd;
            $updated = true;
        }

        if ( $req_cub > $current_cub ) {
            $t_data['lines'][ $line_idx ]['cap_cub'] = $req_cub;
            $updated = true;
        }

        if ( $updated ) {
            $all_tournaments = get_option( 'sywat_tournaments_list', array() );
            if ( is_array( $all_tournaments ) ) {
                $all_tournaments[ $t_name ] = $t_data;
                update_option( 'sywat_tournaments_list', $all_tournaments, false );
            }
        }
    }
}

/**
 * TFAA Parser Helper: Database-Driven Division & Gender Resolution
 *
 * @param string $text Candidate heading text from TFAA results HTML.
 * @return array       Associative array with 'division' and 'gender' strings.
 */
if ( ! function_exists( 'sywat_parse_tfaa_div_gen' ) ) {
    function sywat_parse_tfaa_div_gen( $text ) {
        if ( strlen( $text ) > 80 ) {
            return array( 'division' => '', 'gender' => '' );
        }

        $has_female = preg_match( '/\bfemale\b/i', $text );
        $has_male   = preg_match( '/\bmale\b/i', $text );

        if ( ( ! $has_female && ! $has_male ) || ( $has_female && $has_male ) ) {
            return array( 'division' => '', 'gender' => '' );
        }

        $gen = $has_female ? 'Female' : 'Male';
        $div = '';

        // Strip gender and Pro prefix tokens to isolate the age division candidate
        $div_candidate = preg_replace( '/\b(?:fe)?male\b/i', '', $text );
        $div_candidate = preg_replace( '/\bpro\b/i', '', $div_candidate );
        $div_candidate = trim( preg_replace( '/\s+/', ' ', $div_candidate ) );

        if ( $div_candidate !== '' && function_exists( 'sywat_find_division' ) ) {
            $div_rec = sywat_find_division( $div_candidate );
            if ( is_array( $div_rec ) && ! empty( $div_rec['label'] ) ) {
                $div = $div_rec['label'];
            }
        }

        // Legacy fallback if division record wasn't matched directly
        if ( empty( $div ) ) {
            if ( stripos( $text, 'Master Senior' ) !== false || stripos( $text, 'Master' ) !== false ) {
                $div = 'Master Senior (70+)';
            } elseif ( stripos( $text, 'Silver Senior' ) !== false ) {
                $div = 'Silver Senior (60 - 69)';
            } elseif ( stripos( $text, 'Senior' ) !== false ) {
                $div = 'Senior (50 - 59)';
            } elseif ( stripos( $text, 'Young Adult' ) !== false ) {
                $div = 'Young Adult (15 - 17)';
            } elseif ( stripos( $text, 'Youth' ) !== false ) {
                $div = 'Youth (12 - 14)';
            } elseif ( stripos( $text, 'Cub' ) !== false ) {
                $div = 'Cub (8 - 11)';
            } elseif ( stripos( $text, 'Adult' ) !== false ) {
                $div = 'Adult (18 - 49)';
            }
        }

        if ( empty( $div ) ) {
            return array( 'division' => '', 'gender' => '' );
        }

        return array(
            'division' => $div,
            'gender'   => $gen,
        );
    }
}

/**
 * TFAA Parser Helper: Database-Driven Shooting Style Resolution
 * Prioritizes explicit parenthetical TFAA style codes (e.g., "(MBH)", "(BHFS)", "(FSLR)")
 * before full-heading substring lookups so "Modern Bowhunter Freestyle (MBH)" resolves to
 * "MBH – Modern Bowhunter" rather than matching "Bowhunter Freestyle" (BHFS).
 *
 * @param string $text Candidate style heading text from TFAA results HTML.
 * @return string      Normalized style label or 'Guest'.
 */
if ( ! function_exists( 'sywat_parse_tfaa_style' ) ) {
    function sywat_parse_tfaa_style( $text ) {
        if ( strlen( $text ) > 80 ) {
            return '';
        }

        $clean_text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
        if ( $clean_text === '' ) {
            return '';
        }

        if ( stripos( $clean_text, 'Guest' ) !== false ) {
            return 'Guest';
        }

        $style  = '';
        $is_pro = (bool) preg_match( '/\bpro\b/i', $clean_text );

        $lookup_candidates = array();
        if ( preg_match( '/\(([A-Za-z0-9\-]+)\)\s*$/', $clean_text, $code_match ) ) {
            $paren_code = strtoupper( trim( $code_match[1] ) );
            if ( $paren_code === 'FSLR' || $paren_code === 'FSL-R' ) {
                $lookup_candidates[] = 'FSLR';
                $lookup_candidates[] = 'FSL-R';
            } else {
                $lookup_candidates[] = $paren_code;
            }
        }

        if ( stripos( $clean_text, 'Modern Bowhunter' ) !== false && ! in_array( 'MBH', $lookup_candidates, true ) ) {
            $lookup_candidates[] = 'MBH';
        }

        $lookup_candidates[] = $clean_text;

        if ( function_exists( 'sywat_find_shooting_style' ) ) {
            foreach ( $lookup_candidates as $cand ) {
                $style_rec = sywat_find_shooting_style( $cand );
                if ( is_array( $style_rec ) && ! empty( $style_rec['label'] ) ) {
                    // If heading specifies "Pro" alongside standard Freestyle, prefer configured Pro style if available
                    if ( $is_pro && empty( $style_rec['is_pro'] ) && ( stripos( $style_rec['label'], 'FS –' ) === 0 || strcasecmp( isset( $style_rec['code'] ) ? $style_rec['code'] : '', 'FS' ) === 0 ) ) {
                        $pro_rec = sywat_find_shooting_style( 'FS Pro' );
                        $style   = ( is_array( $pro_rec ) && ! empty( $pro_rec['label'] ) ) ? $pro_rec['label'] : 'FS Pro – Freestyle Pro';
                    } else {
                        $style = $style_rec['label'];
                    }
                    break;
                }
            }
        }

        // Legacy fallback if shooting style record wasn't matched directly
        if ( empty( $style ) ) {
            if ( stripos( $clean_text, 'Freestyle Limited Recurve' ) !== false || stripos( $clean_text, 'FSLR' ) !== false || stripos( $clean_text, 'FSL-R' ) !== false ) {
                $style = 'FSLR – Freestyle Limited Recurve (or Olympic Recurve)';
            } elseif ( stripos( $clean_text, 'Freestyle Limited' ) !== false || stripos( $clean_text, 'FSL' ) !== false ) {
                $style = 'FSL – Freestyle Limited';
            } elseif ( stripos( $clean_text, 'Modern Bowhunter' ) !== false || stripos( $clean_text, 'MBH' ) !== false ) {
                $style = 'MBH – Modern Bowhunter';
            } elseif ( stripos( $clean_text, 'Bowhunter Freestyle' ) !== false || stripos( $clean_text, 'BHFS' ) !== false ) {
                $style = 'BHFS – Bowhunter Freestyle';
            } elseif ( stripos( $clean_text, 'Barebow Compound' ) !== false || stripos( $clean_text, 'BBC' ) !== false ) {
                $style = 'BBC – Barebow Compound';
            } elseif ( stripos( $clean_text, 'Barebow Recurve' ) !== false || stripos( $clean_text, 'BBR' ) !== false ) {
                $style = 'BBR – Barebow Recurve';
            } elseif ( preg_match( '/\bBB\b/i', $clean_text ) || stripos( $clean_text, 'Barebow' ) !== false ) {
                $style = 'BB – Barebow';
            } elseif ( stripos( $clean_text, 'Traditional' ) !== false || stripos( $clean_text, 'TRAD' ) !== false ) {
                $style = 'TRAD – Traditional';
            } elseif ( stripos( $clean_text, 'Longbow' ) !== false || stripos( $clean_text, 'LB' ) !== false ) {
                $style = 'LB – Longbow';
            } elseif ( stripos( $clean_text, 'Genesis' ) !== false || stripos( $clean_text, 'GEN' ) !== false ) {
                $style = 'Genesis';
            } elseif ( stripos( $clean_text, 'Freestyle' ) !== false || stripos( $clean_text, 'FS' ) !== false ) {
                $style = $is_pro ? 'FS Pro – Freestyle Pro' : 'FS – Freestyle';
            }
        }

        return $style;
    }
}

/**
 * Core Universal TFAA Event Score Verbatim Sync Engine.
 * Fetches the authoritative TFAA results page, acquires the per-tournament MySQL advisory lock,
 * preserves any manual staff "INC" incomplete-round overrides, purges prior TFAA-imported rows
 * for the tournament (using canonical tournament-first batch deletion + SQL safety sweep),
 * deduplicates parsed rows to prevent duplicate Guest creation on re-sync, updates any matching
 * local pre-registrations unconditionally with TFAA's current name/division/gender/style/score/is_inc,
 * persists all updated and newly imported entries atomically via the indexed
 * {$wpdb->prefix}sywat_registrations InnoDB store (with legacy wp_options fallback), and updates
 * line locks, score caches, and gender caches strictly post-commit.
 *
 * @param string $t_name Tournament Title/Key Name.
 * @return array         Result payload array containing success boolean, count, and notice message.
 */
if ( ! function_exists( 'sywat_sync_tfaa_event_scores' ) ) {
    function sywat_sync_tfaa_event_scores( $t_name ) {
        global $wpdb;

        if ( empty( $t_name ) ) {
            return array( 'success' => false, 'message' => 'No active tournament selected.' );
        }

        $all_tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $all_tournaments ) || ! isset( $all_tournaments[ $t_name ] ) ) {
            return array( 'success' => false, 'message' => 'Selected tournament configuration not found.' );
        }

        $t_data    = $all_tournaments[ $t_name ];
        $t_slug    = sanitize_title( $t_name );
        $event_url = '';

        if ( ! empty( $t_data['tfaa_event_id'] ) ) {
            $override  = trim( $t_data['tfaa_event_id'] );
            $event_url = is_numeric( $override ) ? 'https://texasfieldarchery.org/results/' . $override : $override;
        } elseif ( ! empty( $t_data['tfaa_results_url'] ) ) {
            $event_url = trim( $t_data['tfaa_results_url'] );
        }

        if ( empty( $event_url ) ) {
            return array( 'success' => false, 'message' => 'No direct TFAA results link found for \'' . esc_html( $t_name ) . '\'.' );
        }

        $http_args = array(
            'timeout'   => 25,
            'sslverify' => false,
            'headers'   => array(
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Accept'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            ),
        );

        $event_resp = wp_remote_get( $event_url, $http_args );
        if ( is_wp_error( $event_resp ) ) {
            return array( 'success' => false, 'message' => 'Failed to retrieve event results: ' . $event_resp->get_error_message() );
        }

        $body = wp_remote_retrieve_body( $event_resp );
        $body = str_replace( array( "\r", "\n" ), ' ', $body );

        if ( preg_match( '/\b0\s+Entries\b/i', $body ) ) {
            return array( 'success' => false, 'message' => 'TFAA event page has 0 published entries yet.' );
        }

        // HTML Pre-Processing
        $spaced_body = str_replace( '>', '> ', $body );
        $spaced_body = str_replace( '<', ' <', $spaced_body );
        $clean_html  = preg_replace( '/<\/?(?:tr|h[1-6]|div|p|br|li|ul|table)[^>]*>/is', "\n", $spaced_body );
        $plain_text  = wp_strip_all_tags( $clean_html );
        $raw_lines   = explode( "\n", $plain_text );

        $has_div_dist   = function_exists( 'sywat_shooting_styles_get_division_distance' );
        $has_div_tier   = function_exists( 'sywat_shooting_styles_get_division_rate_tier' );
        $has_norm_div   = function_exists( 'sywat_shooting_styles_normalize_division' );
        $has_norm_style = function_exists( 'sywat_shooting_styles_normalize_style' );
        $has_style_find = function_exists( 'sywat_find_shooting_style' );

        $parsed_entries = array();
        $curr_div       = '';
        $curr_gen       = 'Male';
        $curr_style     = '';
        $curr_is_pro    = false;

        $cnt_20yd = 0;
        $cnt_cub  = 0;

        foreach ( $raw_lines as $raw_line ) {
            $decoded = html_entity_decode( $raw_line, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $decoded = str_replace( "\xC2\xA0", ' ', $decoded );
            $line    = trim( preg_replace( '/\s+/u', ' ', $decoded ) );

            if ( empty( $line ) || stripos( $line, 'Filters:' ) !== false || stripos( $line, 'Search' ) !== false || stripos( $line, 'Entries' ) !== false ) {
                continue;
            }

            // 1. Archer Row Match
            if ( preg_match( '/^(\d+)\s+([^,]+,\s*[^0-9]+?)(?=\s+\d|$)/', $line, $matches ) ) {
                if ( empty( $curr_div ) || empty( $curr_style ) ) {
                    continue;
                }

                $raw_name = trim( $matches[2] );
                $is_guest = ( stripos( $raw_name, '[GUEST]' ) !== false || stripos( $line, '[GUEST]' ) !== false || $curr_style === 'Guest' );
                $is_inc   = ( stripos( $raw_name, '[INC]' ) !== false || stripos( $line, '[INC]' ) !== false );

                $clean_raw_name = trim( preg_replace( '/\[.*?\]/', '', $raw_name ) );

                $parts      = explode( ',', $clean_raw_name, 2 );
                $clean_name = ( count( $parts ) === 2 ) ? trim( $parts[1] ) . ' ' . trim( $parts[0] ) : trim( $clean_raw_name );

                $rest        = trim( substr( $line, strlen( $matches[0] ) ) );
                $score_parts = explode( ' ', $rest );

                $score = isset( $score_parts[0] ) ? intval( $score_parts[0] ) : 0;
                $xs    = isset( $score_parts[1] ) ? intval( $score_parts[1] ) : 0;

                $dist = $has_div_dist
                    ? sywat_shooting_styles_get_division_distance( $curr_div )
                    : ( ( stripos( $curr_div, 'Cub' ) !== false ) ? 'Cub' : '20yd' );

                if ( $dist === 'Cub' ) {
                    $cnt_cub++;
                } else {
                    $cnt_20yd++;
                }

                $parsed_entries[] = array(
                    'clean_name' => $clean_name,
                    'division'   => $curr_div,
                    'gender'     => $curr_gen,
                    'style'      => $curr_style,
                    'distance'   => $dist,
                    'score'      => $score,
                    'xs'         => $xs,
                    'is_guest'   => $is_guest,
                    'is_inc'     => $is_inc,
                );

                continue;
            }

            // 2. Division / Gender Heading Check
            $div_check = sywat_parse_tfaa_div_gen( $line );
            if ( ! empty( $div_check['division'] ) ) {
                $curr_div    = $div_check['division'];
                $curr_gen    = $div_check['gender'];
                $curr_is_pro = (bool) preg_match( '/\bpro\b/i', $line );
                continue;
            }

            // 3. Shooting Style Heading Check
            $style_check = sywat_parse_tfaa_style( $line );
            if ( ! empty( $style_check ) ) {
                $curr_style = $style_check;
                $line_pro   = $curr_is_pro || (bool) preg_match( '/\bpro\b/i', $line );

                if ( $line_pro && ( stripos( $curr_style, 'FS –' ) === 0 || strcasecmp( $curr_style, 'FS' ) === 0 ) ) {
                    if ( $has_style_find ) {
                        $pro_rec    = sywat_find_shooting_style( 'FS Pro' );
                        $curr_style = ( is_array( $pro_rec ) && ! empty( $pro_rec['label'] ) ) ? $pro_rec['label'] : 'FS Pro – Freestyle Pro';
                    } else {
                        $curr_style = 'FS Pro – Freestyle Pro';
                    }
                }
                continue;
            }
        }

        if ( empty( $parsed_entries ) ) {
            return array( 'success' => false, 'message' => 'No valid archer score rows extracted.' );
        }

        $lock_acquired = false;
        if ( function_exists( 'sywat_reg_store_acquire_lock' ) ) {
            $lock_acquired = sywat_reg_store_acquire_lock( $t_slug, 8 );
            if ( ! $lock_acquired ) {
                return array(
                    'success' => false,
                    'message' => 'Another staff member is currently updating this tournament\'s roster. Please try syncing again in a moment.',
                );
            }
        }

        $locks_key         = 'sywat_locks_' . $t_slug;
        $now_mysql         = current_time( 'mysql' );
        $stats_purged      = 0;
        $stats_updated     = 0;
        $stats_created     = 0;
        $used_line_indices = array();
        $stale_option_keys = array();
        $master_regs       = array();
        $scores            = array();
        $gender_cache      = array();
        $use_innodb_store  = false;
        $t_lines           = array();

        try {
            // Auto-Expand Line Capacity
            $t_lines    = function_exists( 'sywat_get_tournament_lines' ) ? sywat_get_tournament_lines( $t_data ) : ( isset( $t_data['lines'] ) ? $t_data['lines'] : array() );
            $line_0_idx = ! empty( $t_lines ) ? (string) key( $t_lines ) : '0';
            sywat_auto_expand_line_capacity( $t_data, $line_0_idx, $cnt_20yd, $cnt_cub, $t_name );
            $all_tournaments[ $t_name ] = $t_data;

            $use_innodb_store = function_exists( 'sywat_reg_store_get_tournament_records' )
                && function_exists( 'sywat_reg_store_upsert_batch' );

            // Load existing tournament records from indexed InnoDB store (or legacy wp_options fallback)
            $existing_records = array();
            if ( $use_innodb_store ) {
                $existing_records = sywat_reg_store_get_tournament_records(
                    $t_name,
                    array( 'exclude_historical' => false )
                );
            } else {
                $db_results = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                        $wpdb->esc_like( 'sywat_t_' . $t_slug . '_' ) . '%'
                    )
                );
                if ( is_array( $db_results ) ) {
                    foreach ( $db_results as $row ) {
                        $reg_data = maybe_unserialize( $row->option_value );
                        if ( ! is_array( $reg_data ) ) {
                            $stale_option_keys[] = (string) $row->option_name;
                            continue;
                        }
                        if ( empty( $reg_data['id'] ) ) {
                            $reg_data['id'] = str_replace( 'sywat_t_' . $t_slug . '_', '', (string) $row->option_name );
                        }
                        $existing_records[] = $reg_data;
                    }
                }
            }

            $master_regs = get_option( 'sywat_registrations_' . $t_slug, array() );
            if ( ! is_array( $master_regs ) ) {
                $master_regs = array();
            }

            $scores = get_option( 'sywat_scores_' . $t_slug, array() );
            if ( ! is_array( $scores ) ) {
                $scores = array();
            }

            $gender_cache = get_option( 'sywat_shooter_genders_cache', array() );
            if ( ! is_array( $gender_cache ) ) {
                $gender_cache = array();
            }

            // Hoist normalizers outside entry loop
            $has_match_keys = function_exists( 'sywat_normalize_archer_match_keys' );

            $normalize_str = function( $str ) {
                $n = preg_replace( '/\[.*?\]|\(.*?\)/', '', (string) $str );
                $n = preg_replace( '/[^a-zA-Z0-9\s]/', '', $n );
                $n = preg_replace( '/\s+/', ' ', $n );
                return strtolower( trim( $n ) );
            };

            $get_match_keys = function( $raw_name ) use ( $has_match_keys, $normalize_str ) {
                if ( $has_match_keys ) {
                    return sywat_normalize_archer_match_keys( $raw_name );
                }
                $norm  = $normalize_str( $raw_name );
                $parts = $norm !== '' ? explode( ' ', $norm ) : array();
                return array(
                    'exact' => $norm,
                    'fl'    => ( count( $parts ) >= 2 ) ? ( reset( $parts ) . '___' . end( $parts ) ) : $norm,
                );
            };

            $normalize_div_key = function( $div_str ) use ( $has_norm_div, $normalize_str ) {
                $raw = trim( (string) $div_str );
                if ( $raw !== '' && $raw !== '—' && strcasecmp( $raw, 'No Show' ) !== 0 && $has_norm_div ) {
                    $raw = sywat_shooting_styles_normalize_division( $raw );
                }
                return $normalize_str( $raw );
            };

            $normalize_style_key = function( $style_str ) use ( $has_norm_style, $normalize_str ) {
                $raw = trim( (string) $style_str );
                if ( $raw !== '' && $raw !== '—' && strcasecmp( $raw, 'No Show' ) !== 0 && strcasecmp( $raw, 'Guest' ) !== 0 && $has_norm_style ) {
                    $raw = sywat_shooting_styles_normalize_style( $raw );
                }
                return $normalize_str( $raw );
            };

            // Deduplicate parsed TFAA rows by (name + division + gender + style + is_guest) so repeated HTML blocks never create duplicate [Guest] rows
            $deduped_entries = array();
            $seen_parsed_map = array();
            foreach ( $parsed_entries as $cand_entry ) {
                $p_name_key  = $normalize_str( $cand_entry['clean_name'] );
                $p_div_key   = $normalize_div_key( $cand_entry['division'] );
                $p_gen_key   = strtolower( trim( (string) $cand_entry['gender'] ) );
                $p_style_key = $normalize_style_key( $cand_entry['style'] );
                $p_guest_key = ! empty( $cand_entry['is_guest'] ) ? '1' : '0';
                $dedup_sig   = $p_name_key . '|||' . $p_div_key . '|||' . $p_gen_key . '|||' . $p_style_key . '|||' . $p_guest_key;

                if ( isset( $seen_parsed_map[ $dedup_sig ] ) ) {
                    $prev_idx = $seen_parsed_map[ $dedup_sig ];
                    if ( intval( $cand_entry['score'] ) > intval( $deduped_entries[ $prev_idx ]['score'] ) ) {
                        $deduped_entries[ $prev_idx ] = $cand_entry;
                    }
                    continue;
                }

                $seen_parsed_map[ $dedup_sig ] = count( $deduped_entries );
                $deduped_entries[]             = $cand_entry;
            }
            $parsed_entries = $deduped_entries;

            $local_regs = array();

            $tx_started = false;
            if ( function_exists( 'sywat_reg_store_begin_transaction' ) ) {
                $tx_started = sywat_reg_store_begin_transaction();
            } else {
                $wpdb->query( 'START TRANSACTION' );
                $tx_started = true;
            }

            try {
                // Snapshot any manually flagged "INC" rounds before purging prior TFAA-imported rows
                $preserved_inc_by_cat  = array();
                $preserved_inc_by_name = array();
                $tfaa_ids_to_purge     = array();

                // Purge all prior TFAA-imported rows for this tournament so TFAA remains a 1:1 verbatim system of record,
                // while keeping genuine local shop/online pre-registrations intact for matching below.
                foreach ( $existing_records as $reg_data ) {
                    if ( ! is_array( $reg_data ) ) {
                        continue;
                    }

                    $r_id = ! empty( $reg_data['id'] )
                        ? (string) $reg_data['id']
                        : ( ! empty( $reg_data['reg_id'] ) ? (string) $reg_data['reg_id'] : '' );
                    if ( $r_id === '' ) {
                        continue;
                    }

                    $reg_data['id'] = $r_id;
                    $is_tfaa_origin = ( strpos( $r_id, 'reg_seq_' ) === 0 || ! empty( $reg_data['tfaa_origin'] ) );
                    $was_inc        = ! empty( $reg_data['is_inc'] ) || ( isset( $scores[ $r_id ]['is_inc'] ) && ! empty( $scores[ $r_id ]['is_inc'] ) );

                    if ( $was_inc && ! empty( $reg_data['name'] ) ) {
                        $inc_name_norm  = $normalize_str( $reg_data['name'] );
                        $inc_div_norm   = $normalize_div_key( isset( $reg_data['division'] ) ? $reg_data['division'] : '' );
                        $inc_style_norm = $normalize_style_key( isset( $reg_data['style'] ) ? $reg_data['style'] : '' );
                        if ( $inc_name_norm !== '' ) {
                            $preserved_inc_by_cat[ $inc_name_norm . '|||' . $inc_div_norm . '|||' . $inc_style_norm ] = true;
                            $preserved_inc_by_name[ $inc_name_norm ] = true;
                        }
                    }

                    if ( $is_tfaa_origin ) {
                        $tfaa_ids_to_purge[] = $r_id;
                        unset( $master_regs[ $r_id ] );
                        unset( $scores[ $r_id ] );
                        $stats_purged++;
                    } else {
                        $local_regs[ $r_id ] = $reg_data;
                    }
                }

                if ( ! empty( $tfaa_ids_to_purge ) ) {
                    if ( $use_innodb_store ) {
                        if ( function_exists( 'sywat_reg_store_delete_records_batch' ) ) {
                            // Canonical signature: ( $tourn_name, $reg_ids )
                            sywat_reg_store_delete_records_batch( $t_name, $tfaa_ids_to_purge );
                        }
                        // Safety SQL sweep inside transaction so zero prior reg_seq_* or tfaa_origin rows survive
                        $reg_table = $wpdb->prefix . 'sywat_registrations';
                        $wpdb->query(
                            $wpdb->prepare(
                                "DELETE FROM {$reg_table} WHERE tournament_slug = %s AND (reg_id LIKE %s OR raw_payload LIKE %s)",
                                $t_slug,
                                $wpdb->esc_like( 'reg_seq_' ) . '%',
                                '%' . $wpdb->esc_like( '"tfaa_origin"' ) . '%'
                            )
                        );
                    } else {
                        foreach ( $tfaa_ids_to_purge as $purge_id ) {
                            $stale_option_keys[] = 'sywat_t_' . $t_slug . '_' . $purge_id;
                        }
                    }
                }

                // Pre-compute match metadata for any remaining local shop/online pre-registrations
                $local_meta         = array();
                $occupied_by_archer = array();

                foreach ( $local_regs as $r_id => $r ) {
                    $raw_r_name = isset( $r['name'] ) ? $r['name'] : '';
                    $r_keys     = $get_match_keys( $raw_r_name );
                    $archer_sig = ! empty( $r_keys['fl'] ) ? $r_keys['fl'] : $normalize_str( $raw_r_name );
                    $l_idx_str  = isset( $r['line_index'] ) ? (string) $r['line_index'] : '';

                    if ( $archer_sig !== '' && $l_idx_str !== '' ) {
                        $occupied_by_archer[ $archer_sig ][] = $l_idx_str;
                    }

                    $local_meta[ $r_id ] = array(
                        'norm_name'  => $normalize_str( $raw_r_name ),
                        'keys'       => $r_keys,
                        'norm_div'   => $normalize_div_key( isset( $r['division'] ) ? $r['division'] : '' ),
                        'norm_style' => $normalize_style_key( isset( $r['style'] ) ? $r['style'] : '' ),
                        'is_guest'   => ( isset( $r['type'] ) && $r['type'] === 'Guest' ) || ( isset( $r['style'] ) && $r['style'] === 'Guest' ),
                    );
                }

                $claimed_local_ids  = array();
                $primary_styles     = array();
                $records_to_persist = array();

                foreach ( $parsed_entries as $entry ) {
                    $norm_name      = $normalize_str( $entry['clean_name'] );
                    $entry_keys     = $get_match_keys( $entry['clean_name'] );
                    $has_fl_pair    = ( $entry_keys['fl'] !== '' && strpos( $entry_keys['fl'], '___' ) !== false );
                    $archer_sig     = ! empty( $entry_keys['fl'] ) ? $entry_keys['fl'] : $norm_name;
                    $norm_div       = $normalize_div_key( $entry['division'] );
                    $norm_style     = $normalize_style_key( $entry['style'] );
                    $entry_is_guest = ! empty( $entry['is_guest'] ) || $entry['style'] === 'Guest';

                    $cat_inc_key   = $norm_name . '|||' . $norm_div . '|||' . $norm_style;
                    $preserved_inc = isset( $preserved_inc_by_cat[ $cat_inc_key ] ) || isset( $preserved_inc_by_name[ $norm_name ] );
                    $entry_is_inc  = ( ! empty( $entry['is_inc'] ) || $preserved_inc ) ? 1 : 0;

                    if ( ! $entry_is_guest && ! $entry_is_inc && empty( $primary_styles[ $norm_name ] ) ) {
                        $primary_styles[ $norm_name ] = $entry['style'];
                    }

                    $final_style = $entry['style'];
                    if ( $entry_is_guest && $final_style === 'Guest' ) {
                        $final_style = ! empty( $primary_styles[ $norm_name ] ) ? $primary_styles[ $norm_name ] : 'Guest';
                    }

                    // Match against any unclaimed local shop/online pre-registration
                    $matched_reg_id = null;
                    if ( ! empty( $local_meta ) ) {
                        $match_passes = array( 'exact_cat', 'exact_name', 'fl_cat', 'fl_name' );
                        foreach ( $match_passes as $pass ) {
                            foreach ( $local_meta as $r_id => $meta ) {
                                if ( isset( $claimed_local_ids[ $r_id ] ) ) {
                                    continue;
                                }
                                $is_exact = ( $meta['norm_name'] === $norm_name || ( $entry_keys['exact'] !== '' && $meta['keys']['exact'] === $entry_keys['exact'] ) );
                                $is_fl    = ( $has_fl_pair && isset( $meta['keys']['fl'] ) && $meta['keys']['fl'] === $entry_keys['fl'] );
                                $same_cat = ( $meta['norm_div'] === $norm_div && $meta['norm_style'] === $norm_style && $meta['is_guest'] === $entry_is_guest );

                                if ( ( $pass === 'exact_cat' && $is_exact && $same_cat )
                                    || ( $pass === 'exact_name' && $is_exact )
                                    || ( $pass === 'fl_cat' && $is_fl && $same_cat )
                                    || ( $pass === 'fl_name' && $is_fl )
                                ) {
                                    $matched_reg_id = $r_id;
                                    break 2;
                                }
                            }
                        }
                    }

                    if ( $matched_reg_id ) {
                        // OVERWRITE MATCHING LOCAL RECORD UNCONDITIONALLY WITH TFAA AUTHORITATIVE DATA
                        $claimed_local_ids[ $matched_reg_id ] = true;
                        $reg                                  = $local_regs[ $matched_reg_id ];
                        $matched_was_inc                      = ! empty( $reg['is_inc'] ) ? 1 : 0;
                        $resolved_is_inc                      = ( $entry_is_inc || $matched_was_inc ) ? 1 : 0;

                        $reg['tournament'] = $t_name;
                        $reg['checked_in'] = 1;
                        $reg['name']       = $entry['clean_name'];
                        $reg['division']   = $entry['division'];
                        $reg['gender']     = $entry['gender'];
                        $reg['style']      = $final_style;
                        $reg['distance']   = $entry['distance'];
                        $reg['score']      = $entry['score'];
                        $reg['x_count']    = $entry['xs'];
                        $reg['is_inc']     = $resolved_is_inc;

                        if ( $entry_is_guest ) {
                            $reg['type'] = 'Guest';
                        } elseif ( isset( $reg['type'] ) && $reg['type'] === 'Guest' ) {
                            $reg['type'] = 'Walk-In';
                        }

                        if ( isset( $reg['line_index'] ) ) {
                            $used_line_indices[ (string) $reg['line_index'] ] = true;
                        }

                        $records_to_persist[]           = $reg;
                        $master_regs[ $matched_reg_id ] = $reg;

                        $scores[ $matched_reg_id ] = array(
                            'score'    => $entry['score'],
                            'xs'       => $entry['xs'],
                            'is_inc'   => $resolved_is_inc,
                            'saved_at' => $now_mysql,
                        );

                        $stats_updated++;
                    } else {
                        // INSERT VERBATIM TFAA SCORE RECORD
                        $assigned_line_idx = $line_0_idx;
                        $occupied          = isset( $occupied_by_archer[ $archer_sig ] ) ? $occupied_by_archer[ $archer_sig ] : array();

                        if ( ! empty( $t_lines ) ) {
                            foreach ( $t_lines as $l_idx => $l_data ) {
                                if ( ! in_array( (string) $l_idx, $occupied, true ) ) {
                                    $assigned_line_idx = (string) $l_idx;
                                    break;
                                }
                            }
                        }

                        if ( $archer_sig !== '' ) {
                            $occupied_by_archer[ $archer_sig ][] = $assigned_line_idx;
                        }

                        $used_line_indices[ (string) $assigned_line_idx ] = true;

                        $line_name = isset( $t_lines[ $assigned_line_idx ]['name'] ) ? $t_lines[ $assigned_line_idx ]['name'] : 'Line ' . ( intval( $assigned_line_idx ) + 1 );
                        $target_id = uniqid( 'reg_seq_' );
                        $new_type  = $entry_is_guest ? 'Guest' : 'Walk-In';

                        $paid_tier = $has_div_tier
                            ? sywat_shooting_styles_get_division_rate_tier( $entry['division'] )
                            : ( in_array( $entry['division'], array( 'Cub (8 - 11)', 'Youth (12 - 14)', 'Young Adult (15 - 17)' ), true ) ? 'Youth' : 'Adult' );

                        $new_reg = array(
                            'id'          => $target_id,
                            'tournament'  => $t_name,
                            'line_index'  => $assigned_line_idx,
                            'line_name'   => $line_name,
                            'name'        => $entry['clean_name'],
                            'phone'       => '',
                            'distance'    => $entry['distance'],
                            'type'        => $new_type,
                            'division'    => $entry['division'],
                            'gender'      => $entry['gender'],
                            'style'       => $final_style,
                            'paid'        => $paid_tier,
                            'balance_due' => 0.00,
                            'status'      => 'Pre-Reg',
                            'checked_in'  => 1,
                            'score'       => $entry['score'],
                            'x_count'     => $entry['xs'],
                            'is_inc'      => $entry_is_inc,
                            'tfaa_origin' => 1,
                            'created_at'  => $now_mysql,
                        );

                        $records_to_persist[]      = $new_reg;
                        $master_regs[ $target_id ] = $new_reg;

                        $scores[ $target_id ] = array(
                            'score'    => $entry['score'],
                            'xs'       => $entry['xs'],
                            'is_inc'   => $entry_is_inc,
                            'saved_at' => $now_mysql,
                        );

                        $stats_created++;
                    }

                    if ( ! empty( $entry['gender'] ) ) {
                        $gender_cache[ $norm_name ] = $entry['gender'];
                    }
                }

                // Persist batch to indexed InnoDB store inside transaction
                if ( ! empty( $records_to_persist ) && $use_innodb_store ) {
                    $batch_res = sywat_reg_store_upsert_batch(
                        $t_name,
                        $records_to_persist,
                        array( 'tournaments_map' => $all_tournaments )
                    );
                    if ( empty( $batch_res['success'] ) ) {
                        throw new \RuntimeException( ! empty( $batch_res['message'] ) ? (string) $batch_res['message'] : 'Failed to persist TFAA sync batch.' );
                    }
                }

                if ( $tx_started ) {
                    if ( function_exists( 'sywat_reg_store_commit_transaction' ) ) {
                        sywat_reg_store_commit_transaction();
                    } else {
                        $wpdb->query( 'COMMIT' );
                    }
                }
            } catch ( \Throwable $e ) {
                if ( $tx_started ) {
                    if ( function_exists( 'sywat_reg_store_rollback_transaction' ) ) {
                        sywat_reg_store_rollback_transaction();
                    } else {
                        $wpdb->query( 'ROLLBACK' );
                    }
                }
                throw $e;
            }
        } finally {
            if ( $lock_acquired && function_exists( 'sywat_reg_store_release_lock' ) ) {
                sywat_reg_store_release_lock( $t_slug );
            }
        }

        // Post-commit wp_options & cache updates (strictly outside uncommitted InnoDB transaction & advisory lock)
        if ( ! empty( $stale_option_keys ) ) {
            foreach ( $stale_option_keys as $opt_name ) {
                delete_option( $opt_name );
                wp_cache_delete( $opt_name, 'options' );
            }
        }

        if ( ! $use_innodb_store ) {
            if ( ! empty( $records_to_persist ) ) {
                foreach ( $records_to_persist as $prec ) {
                    update_option( 'sywat_t_' . $t_slug . '_' . $prec['id'], $prec, false );
                }
            }
            update_option( 'sywat_registrations_' . $t_slug, $master_regs, false );
        }

        update_option( 'sywat_scores_' . $t_slug, $scores, false );
        update_option( 'sywat_shooter_genders_cache', $gender_cache, false );

        // Lock all shooting lines post-commit so imported scores cannot be edited online unless manually unlocked
        $locked_lines = array();
        if ( ! empty( $t_lines ) && is_array( $t_lines ) ) {
            foreach ( array_keys( $t_lines ) as $l_idx ) {
                $locked_lines[ (string) $l_idx ] = 1;
            }
        }
        foreach ( array_keys( $used_line_indices ) as $u_idx ) {
            $locked_lines[ (string) $u_idx ] = 1;
        }
        if ( empty( $locked_lines ) ) {
            $locked_lines['0'] = 1;
        }

        update_option( $locks_key, $locked_lines, false );
        delete_transient( 'sywat_history_profiles_cache' );
        wp_cache_delete( $locks_key, 'options' );

        $purged_note = ( $stats_purged > 0 ) ? "Replaced {$stats_purged} prior TFAA records; " : '';

        return array(
            'success' => true,
            'count'   => ( $stats_updated + $stats_created ),
            'message' => 'Successfully synced <strong>' . ( $stats_updated + $stats_created ) . "</strong> archers verbatim from TFAA and locked all shooting lines! ({$purged_note}updated {$stats_updated} local records and imported {$stats_created} TFAA records).",
        );
    }
}
