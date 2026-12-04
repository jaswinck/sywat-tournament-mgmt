<?php
/**
 * Sub-Module: Scores Engine CSV Export Processor
 * Path: includes/scores/scores-export.php
 * Description: Generates and streams standard CSV score reports for locked lines, gated by sywat_can_export_scores() via the Roles Manager, querying active tournament registrations directly from the indexed {$wpdb->prefix}sywat_registrations InnoDB store (sywat_reg_store_get_tournament_records), formatting archer names as "LastName, FirstName" via the shared identity formatter (preserving generational suffixes), resolving scores, X counts, incomplete round flags ("is_inc" -> "Incomplete (Y)"), and TFAA division/style export codes from database configuration, tagging guest/duplicate scores, and returning cleanly when no lines are locked so the page renders an inline error notice.
 * Compliance: Pure export processor — zero output at include time, indexed InnoDB reads, zero DB/option calls inside loops, template_redirect hook before theme headers, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_process_csv_export' ) ) {
    add_action( 'template_redirect', 'sywat_process_csv_export' );

    /**
     * Intercepts POST requests for CSV export, formats score data, and streams downloadable CSV file.
     * Returns early without terminating when no shooting lines are locked so the view renderer
     * displays an inline alert banner on the Enter Scores page.
     *
     * @return void
     */
    function sywat_process_csv_export() {
        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['sywat_action'] ) && $_POST['sywat_action'] === 'export_csv' ) {
            if ( ! isset( $_POST['sywat_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ), 'sywat_scores_action' ) ) {
                wp_die( 'Security token expired. Please refresh and try again.' );
            }

            $can_export = function_exists( 'sywat_can_export_scores' )
                ? sywat_can_export_scores()
                : ( function_exists( 'sywat_can_manage_tournaments' ) ? sywat_can_manage_tournaments() : current_user_can( 'administrator' ) );

            if ( ! is_user_logged_in() || ! $can_export ) {
                wp_die( 'Access Denied: Score CSV export permission is required.' );
            }

            global $wpdb;

            $selected_tournament = isset( $_POST['selected_tournament'] ) ? sanitize_text_field( wp_unslash( $_POST['selected_tournament'] ) ) : '';
            if ( empty( $selected_tournament ) ) {
                $tournaments = get_option( 'sywat_tournaments_list', array() );
                if ( ! empty( $tournaments ) && is_array( $tournaments ) ) {
                    reset( $tournaments );
                    $selected_tournament = key( $tournaments );
                } else {
                    $selected_tournament = get_option( 'sywat_current_tournament', 'CCR SYWAT Qualifier' );
                }
            }

            $active_t_slug = sanitize_title( $selected_tournament );

            wp_cache_delete( 'sywat_locks_' . $active_t_slug, 'options' );
            $locked_lines = get_option( 'sywat_locks_' . $active_t_slug, array() );
            if ( ! is_array( $locked_lines ) || empty( $locked_lines ) ) {
                return;
            }

            // Fetch active tournament registrations from indexed InnoDB store (with legacy fallback)
            $all_tourn_regs = array();
            $scores_map     = array();

            if ( function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
                $all_tourn_regs = sywat_reg_store_get_tournament_records(
                    $selected_tournament,
                    array(
                        'exclude_historical' => true,
                    )
                );
            } else {
                wp_cache_delete( 'sywat_scores_' . $active_t_slug, 'options' );
                $legacy_scores = get_option( 'sywat_scores_' . $active_t_slug, array() );
                if ( is_array( $legacy_scores ) ) {
                    $scores_map = $legacy_scores;
                }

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
                            $all_tourn_regs[] = $reg_data;
                        }
                    }
                }
            }

            $export_regs = array();
            foreach ( $all_tourn_regs as $reg_data ) {
                if ( is_array( $reg_data ) && isset( $reg_data['id'] ) ) {
                    $match_tourn   = isset( $reg_data['tournament'] ) && strcasecmp( trim( (string) $reg_data['tournament'] ), trim( (string) $selected_tournament ) ) === 0;
                    $is_checked_in = ! empty( $reg_data['checked_in'] );
                    $line_idx      = isset( $reg_data['line_index'] ) ? (string) $reg_data['line_index'] : '';
                    $is_locked     = ! empty( $locked_lines[ $line_idx ] );

                    if ( $match_tourn && $is_checked_in && $is_locked ) {
                        $export_regs[] = $reg_data;
                    }
                }
            }

            $has_div_lookup   = function_exists( 'sywat_find_division' );
            $has_style_lookup = function_exists( 'sywat_find_shooting_style' );
            $has_lf_formatter = function_exists( 'sywat_format_name_last_first' );

            $processed_items = array();
            foreach ( $export_regs as $reg ) {
                $reg_id = isset( $reg['id'] ) ? (string) $reg['id'] : '';

                // 1. Archer Name (Lastname, Firstname — preserving generational suffixes via shared formatter)
                $full_name = trim( isset( $reg['name'] ) ? (string) $reg['name'] : '' );
                if ( $has_lf_formatter ) {
                    $formatted_name = sywat_format_name_last_first( $full_name );
                } else {
                    $name_parts = preg_split( '/\s+/', $full_name );
                    if ( count( $name_parts ) > 1 ) {
                        $last_name      = array_pop( $name_parts );
                        $first_name     = implode( ' ', $name_parts );
                        $formatted_name = $last_name . ', ' . $first_name;
                    } else {
                        $formatted_name = $full_name;
                    }
                }

                // 2. Score, 3. Xs & Incomplete Flag (Prefer hydrated InnoDB row or legacy scores map)
                $score_val   = isset( $scores_map[ $reg_id ]['score'] ) ? intval( $scores_map[ $reg_id ]['score'] ) : ( isset( $reg['score'] ) ? intval( $reg['score'] ) : 0 );
                $x_count_val = isset( $scores_map[ $reg_id ]['xs'] ) ? intval( $scores_map[ $reg_id ]['xs'] ) : ( isset( $reg['x_count'] ) ? intval( $reg['x_count'] ) : 0 );
                $is_inc_flag = isset( $scores_map[ $reg_id ]['is_inc'] ) ? ! empty( $scores_map[ $reg_id ]['is_inc'] ) : ! empty( $reg['is_inc'] );

                // 4. Database-Driven Division & Shooting Style Export Code Mapping
                $div_raw    = isset( $reg['division'] ) ? trim( (string) $reg['division'] ) : '';
                $style_raw  = isset( $reg['style'] ) ? trim( (string) $reg['style'] ) : '';
                $gender_raw = isset( $reg['gender'] ) ? trim( (string) $reg['gender'] ) : '';

                $div_code = '';
                if ( $has_div_lookup && $div_raw !== '' ) {
                    $div_rec = sywat_find_division( $div_raw );
                    if ( is_array( $div_rec ) && ! empty( $div_rec['code'] ) ) {
                        $div_code = strtoupper( trim( (string) $div_rec['code'] ) );
                    }
                }
                if ( $div_code === '' ) {
                    if ( stripos( $div_raw, 'Cub' ) !== false ) {
                        $div_code = 'C';
                    } elseif ( stripos( $div_raw, 'Young Adult' ) !== false ) {
                        $div_code = 'YA';
                    } elseif ( stripos( $div_raw, 'Youth' ) !== false ) {
                        $div_code = 'Y';
                    } elseif ( stripos( $div_raw, 'Master Senior' ) !== false ) {
                        $div_code = 'MS';
                    } elseif ( stripos( $div_raw, 'Silver Senior' ) !== false ) {
                        $div_code = 'SS';
                    } elseif ( stripos( $div_raw, 'Senior' ) !== false ) {
                        $div_code = 'S';
                    } elseif ( stripos( $div_raw, 'Adult' ) !== false ) {
                        $div_code = 'A';
                    }
                }

                $gender_code = ( strcasecmp( $gender_raw, 'Female' ) === 0 ) ? 'F' : 'M';
                $is_pro      = ( stripos( $style_raw, 'Pro' ) !== false );
                $style_code  = '';

                if ( $has_style_lookup && $style_raw !== '' ) {
                    $style_rec = sywat_find_shooting_style( $style_raw );
                    if ( is_array( $style_rec ) ) {
                        if ( ! empty( $style_rec['is_pro'] ) ) {
                            $is_pro = true;
                        }
                        if ( ! empty( $style_rec['code'] ) ) {
                            $style_code = strtoupper( trim( (string) $style_rec['code'] ) );
                        }
                    }
                }
                if ( $style_code === '' ) {
                    if ( stripos( $style_raw, 'Genesis' ) !== false ) {
                        $style_code = 'GEN';
                    } elseif ( stripos( $style_raw, 'FSL-R' ) !== false || stripos( $style_raw, 'FSLR' ) !== false || stripos( $style_raw, 'Olympic Recurve' ) !== false ) {
                        $style_code = 'FSLR';
                    } elseif ( stripos( $style_raw, 'FSL' ) !== false ) {
                        $style_code = 'FSL';
                    } elseif ( stripos( $style_raw, 'BHFS' ) !== false ) {
                        $style_code = 'BHFS';
                    } elseif ( stripos( $style_raw, 'MBH' ) !== false ) {
                        $style_code = 'MBH';
                    } elseif ( stripos( $style_raw, 'BBC' ) !== false ) {
                        $style_code = 'BBC';
                    } elseif ( stripos( $style_raw, 'BBR' ) !== false ) {
                        $style_code = 'BBR';
                    } elseif ( stripos( $style_raw, 'BB' ) !== false || stripos( $style_raw, 'Barebow' ) !== false ) {
                        $style_code = 'BB';
                    } elseif ( stripos( $style_raw, 'TRAD' ) !== false || stripos( $style_raw, 'Traditional' ) !== false ) {
                        $style_code = 'TRAD';
                    } elseif ( stripos( $style_raw, 'LB' ) !== false || stripos( $style_raw, 'Longbow' ) !== false ) {
                        $style_code = 'LB';
                    } elseif ( stripos( $style_raw, 'FS' ) !== false || stripos( $style_raw, 'Freestyle' ) !== false ) {
                        $style_code = 'FS';
                    }
                }

                // Strip trailing "PRO" from style code when Pro prefix ('P') is prepended (e.g., "FS Pro" -> "FS" -> "PAMFS")
                if ( $is_pro ) {
                    $style_code = trim( preg_replace( '/\s*\bpro\b$/i', '', $style_code ) );
                    if ( $style_code === '' ) {
                        $style_code = 'FS';
                    }
                }

                $div_style_str = $div_code . $gender_code . $style_code;
                if ( $is_pro ) {
                    $div_style_str = 'P' . $div_style_str;
                }

                $processed_items[] = array(
                    'formatted_name' => $formatted_name,
                    'score'          => $score_val,
                    'x_count'        => $x_count_val,
                    'div_style'      => $div_style_str,
                    'guest'          => '',
                    'incomplete'     => ( $is_inc_flag || ( $score_val === 0 && $x_count_val === 0 ) ) ? 'Y' : '',
                    'base_prefix'    => ( $is_pro ? 'P' : '' ) . $div_code . $gender_code,
                );
            }

            // Group by exact Archer Name and Division/Style to flag duplicate "Guest" scores
            $groups = array();
            foreach ( $processed_items as $idx => $item ) {
                $key              = strtolower( $item['formatted_name'] ) . '|||' . strtolower( $item['div_style'] );
                $groups[ $key ][] = $idx;
            }

            foreach ( $groups as $key => $indices ) {
                if ( count( $indices ) > 1 ) {
                    usort( $indices, function( $i1, $i2 ) use ( $processed_items ) {
                        if ( $processed_items[ $i1 ]['score'] !== $processed_items[ $i2 ]['score'] ) {
                            return $processed_items[ $i2 ]['score'] <=> $processed_items[ $i1 ]['score'];
                        }
                        return $processed_items[ $i2 ]['x_count'] <=> $processed_items[ $i1 ]['x_count'];
                    } );

                    for ( $k = 1; $k < count( $indices ); $k++ ) {
                        $target_idx = $indices[ $k ];
                        if ( $processed_items[ $target_idx ]['score'] > 0 || $processed_items[ $target_idx ]['x_count'] > 0 ) {
                            $processed_items[ $target_idx ]['guest']     = 'Y';
                            $processed_items[ $target_idx ]['div_style'] = $processed_items[ $target_idx ]['base_prefix'] . 'GUEST';
                        }
                    }
                }
            }

            usort( $processed_items, function( $a, $b ) {
                $cmp_name = strcasecmp( $a['formatted_name'], $b['formatted_name'] );
                if ( $cmp_name !== 0 ) {
                    return $cmp_name;
                }
                $cmp_div = strcasecmp( $a['div_style'], $b['div_style'] );
                if ( $cmp_div !== 0 ) {
                    return $cmp_div;
                }
                if ( $a['score'] !== $b['score'] ) {
                    return $b['score'] <=> $a['score'];
                }
                return $b['x_count'] <=> $a['x_count'];
            } );

            while ( ob_get_level() ) {
                ob_end_clean();
            }

            $filename = 'SYWAT_Scores_' . sanitize_file_name( $selected_tournament ) . '_' . date( 'Y-m-d' ) . '.csv';
            header( 'Content-Type: text/csv; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
            header( 'Pragma: no-cache' );
            header( 'Expires: 0' );

            $output = fopen( 'php://output', 'w' );
            fputcsv( $output, array( 'Archer', 'Score1', 'Xs', 'Division/Style', 'Guest (Y)', 'Incomplete (Y)' ) );

            foreach ( $processed_items as $item ) {
                fputcsv( $output, array(
                    $item['formatted_name'],
                    $item['score'],
                    $item['x_count'],
                    $item['div_style'],
                    $item['guest'],
                    $item['incomplete'],
                ) );
            }

            fclose( $output );
            exit;
        }
    }
}
