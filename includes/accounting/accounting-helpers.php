<?php
/**
 * Sub-Module: Financial Accounting & Invoice Pure Helpers
 * Path: includes/accounting/accounting-helpers.php
 * Description: Pure, stateless financial calculation utilities for Host vs. TFAA 50/50 fee split math, dynamic pricing/round profile fee classes with division-first rate tier resolution and qualified Pro/Custom rate labels, household family cap calculations (honoring paid families even when not all family members check in), and First-Time/Lapsed Shooter promoter tracking.
 * Compliance: Pure helper layer — zero $wpdb queries, zero get_option()/update_option(), zero get_user_meta()/get_userdata(), zero HTML output, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Helper: Resolve an individual archer's standard rate tier, individual entry fee,
 * and pricing profile metadata using the central Pricing & Promoter engine.
 * Evaluates the archer's active age division first so division changes do not leave
 * stale Youth/Adult rate_type flags bucketing archers under the wrong invoice row.
 *
 * @param array  $reg                 Registration record.
 * @param string $selected_tournament Tournament name.
 * @param array  $t_profiles          Tournament pricing profiles map.
 * @param array  $default_prof        Default pricing profile record.
 * @return array                      Normalized rate metadata ('tier', 'fee', 'profile', 'round_slug', 'round_label').
 */
if ( ! function_exists( 'sywat_accounting_resolve_archer_rate_info' ) ) {
    function sywat_accounting_resolve_archer_rate_info( $reg, $selected_tournament = '', $t_profiles = array(), $default_prof = array() ) {
        $youth_divs = array( 'Cub (8 - 11)', 'Youth (12 - 14)', 'Young Adult (15 - 17)' );
        $div        = isset( $reg['division'] ) ? trim( (string) $reg['division'] ) : '';
        $style      = isset( $reg['style'] ) ? trim( (string) $reg['style'] ) : '';
        $paid_cat   = isset( $reg['paid'] ) ? trim( (string) $reg['paid'] ) : '';
        $dist       = isset( $reg['distance'] ) ? trim( (string) $reg['distance'] ) : '';

        if ( $div !== '' && strcasecmp( $div, 'No Show' ) !== 0 && function_exists( 'sywat_shooting_styles_get_division_distance' ) ) {
            $dist = sywat_shooting_styles_get_division_distance( $div );
        } elseif ( $dist === '' ) {
            $dist = ( stripos( $div, 'Cub' ) !== false ) ? 'Cub' : '20yd';
        }

        $default_slug = is_array( $default_prof ) && ! empty( $default_prof['slug'] ) ? $default_prof['slug'] : 'indoor';
        $round_slug   = ! empty( $reg['pricing_profile'] ) ? sanitize_title( (string) $reg['pricing_profile'] ) : $default_slug;

        $prof = isset( $t_profiles[ $round_slug ] ) ? $t_profiles[ $round_slug ] : null;
        if ( ! is_array( $prof ) && function_exists( 'sywat_find_pricing_profile' ) ) {
            $prof = sywat_find_pricing_profile( $round_slug );
        }
        if ( ! is_array( $prof ) ) {
            $prof       = $default_prof;
            $round_slug = $default_slug;
        }

        if ( $div !== '' && strcasecmp( $div, 'No Show' ) !== 0 ) {
            if ( function_exists( 'sywat_shooting_styles_get_division_rate_tier' ) ) {
                $tier = sywat_shooting_styles_get_division_rate_tier( $div );
            } else {
                $tier = in_array( $div, $youth_divs, true ) ? 'Youth' : 'Adult';
            }
        } elseif ( $dist === 'Cub' || strcasecmp( $paid_cat, 'Youth' ) === 0 || ( isset( $reg['rate_type'] ) && strcasecmp( (string) $reg['rate_type'], 'youth' ) === 0 ) ) {
            $tier = 'Youth';
        } else {
            $tier = 'Adult';
        }

        if ( function_exists( 'sywat_get_archer_individual_fee' ) ) {
            $fee = sywat_get_archer_individual_fee( $selected_tournament, $div, $dist, $style, $round_slug, '' );
        } else {
            $y_rate = is_array( $prof ) && isset( $prof['youth_rate'] ) ? floatval( $prof['youth_rate'] ) : 25.00;
            $a_rate = is_array( $prof ) && isset( $prof['adult_rate'] ) ? floatval( $prof['adult_rate'] ) : 30.00;
            $fee    = ( $tier === 'Youth' ) ? $y_rate : $a_rate;
        }

        return array(
            'tier'        => $tier,
            'fee'         => floatval( $fee ),
            'profile'     => is_array( $prof ) ? $prof : array(),
            'round_slug'  => $round_slug,
            'round_label' => is_array( $prof ) && ! empty( $prof['label'] ) ? $prof['label'] : '',
        );
    }
}

/**
 * Calculates the exact balance and family cap status for a group of archers sharing a family_id.
 *
 * @param string $family_id           Household family identifier.
 * @param string $line_idx            Shooting line index or 'all'.
 * @param array  $all_registrations   Registrations list.
 * @param string $selected_tournament Optional tournament name override.
 * @return array                      Family group balance summary.
 */
if ( ! function_exists( 'sywat_calculate_family_group_balance' ) ) {
    function sywat_calculate_family_group_balance( $family_id, $line_idx, $all_registrations, $selected_tournament = '' ) {
        if ( empty( $family_id ) || ! is_array( $all_registrations ) ) {
            return array(
                'is_family_capped' => false,
                'total_fee'        => 0.00,
                'member_count'     => 0,
                'raw_sum'          => 0.00,
                'members'          => array(),
            );
        }

        if ( $selected_tournament === '' ) {
            foreach ( $all_registrations as $r ) {
                if ( is_array( $r ) && ! empty( $r['tournament'] ) ) {
                    $selected_tournament = trim( (string) $r['tournament'] );
                    break;
                }
            }
        }

        $t_profiles   = ( $selected_tournament !== '' && function_exists( 'sywat_get_tournament_pricing_profiles' ) )
            ? sywat_get_tournament_pricing_profiles( $selected_tournament )
            : array();
        $default_prof = ! empty( $t_profiles )
            ? reset( $t_profiles )
            : ( function_exists( 'sywat_get_default_pricing_profile' ) ? sywat_get_default_pricing_profile() : array() );

        $use_tourn_wide_cap = false;
        foreach ( $t_profiles as $tp ) {
            if ( ! empty( $tp['family_cap_enabled'] ) && isset( $tp['family_cap_scope'] ) && $tp['family_cap_scope'] === 'tournament' ) {
                $use_tourn_wide_cap = true;
                break;
            }
        }

        $family_members = array();
        $raw_sum        = 0.00;
        $cap_enabled    = false;
        $cap_amount     = 0.00;
        $cap_min        = 99;

        foreach ( $all_registrations as $reg ) {
            if ( ! is_array( $reg ) ) {
                continue;
            }

            $status = isset( $reg['status'] ) ? trim( (string) $reg['status'] ) : '';
            if ( strcasecmp( $status, 'Waitlist' ) === 0 || strcasecmp( $status, 'Cancelled' ) === 0 ) {
                continue;
            }

            $reg_fam_id = ! empty( $reg['family_id'] ) ? $reg['family_id'] : ( ! empty( $reg['booking_id'] ) ? $reg['booking_id'] : '' );

            if ( empty( $reg_fam_id ) && isset( $reg['paid'] ) && $reg['paid'] === 'Family' ) {
                $name_parts = array_values( array_filter( explode( ' ', trim( (string) ( $reg['name'] ?? '' ) ) ) ) );
                $last_name  = ! empty( $name_parts ) ? strtolower( end( $name_parts ) ) : 'fam';
                $reg_l_idx  = isset( $reg['line_index'] ) ? (string) $reg['line_index'] : '0';
                $reg_fam_id = 'line_' . $reg_l_idx . '_last_' . $last_name;
            }

            if ( $reg_fam_id !== $family_id ) {
                continue;
            }

            if ( ! $use_tourn_wide_cap && $line_idx !== 'all' && isset( $reg['line_index'] ) && (string) $reg['line_index'] !== (string) $line_idx ) {
                continue;
            }

            $paid_cat = isset( $reg['paid'] ) ? trim( (string) $reg['paid'] ) : '';
            $is_free  = ( strcasecmp( $paid_cat, 'Field Governor' ) === 0 )
                     || ! empty( $reg['is_promo_free'] )
                     || ( strcasecmp( $paid_cat, 'Promo (Free)' ) === 0 )
                     || ( stripos( $paid_cat, 'Promo' ) === 0 );

            if ( $is_free ) {
                continue;
            }

            $rate_info  = sywat_accounting_resolve_archer_rate_info( $reg, $selected_tournament, $t_profiles, $default_prof );
            $indiv_rate = $rate_info['fee'];
            $is_youth   = ( $rate_info['tier'] === 'Youth' );
            $prof       = $rate_info['profile'];

            if ( is_array( $prof ) && ! empty( $prof['family_cap_enabled'] ) ) {
                $cap_enabled = true;
                $p_cap       = isset( $prof['family_cap_amount'] ) ? floatval( $prof['family_cap_amount'] ) : 75.00;
                $p_min       = isset( $prof['family_min_archers'] ) ? max( 2, intval( $prof['family_min_archers'] ) ) : 3;
                if ( $p_cap > $cap_amount ) {
                    $cap_amount = $p_cap;
                }
                if ( $p_min < $cap_min ) {
                    $cap_min = $p_min;
                }
            }

            $raw_sum += $indiv_rate;
            $family_members[] = array(
                'reg'        => $reg,
                'indiv_rate' => $indiv_rate,
                'is_youth'   => $is_youth,
            );
        }

        if ( $cap_min === 99 ) {
            $cap_min = 3;
        }
        if ( $cap_amount <= 0 && ! $cap_enabled && is_array( $default_prof ) && ! empty( $default_prof['family_cap_enabled'] ) ) {
            $cap_enabled = true;
            $cap_amount  = isset( $default_prof['family_cap_amount'] ) ? floatval( $default_prof['family_cap_amount'] ) : 75.00;
            $cap_min     = isset( $default_prof['family_min_archers'] ) ? max( 2, intval( $default_prof['family_min_archers'] ) ) : 3;
        }

        $count            = count( $family_members );
        $is_family_capped = (
            $cap_enabled &&
            $count >= $cap_min &&
            ( $raw_sum > $cap_amount || abs( $raw_sum - $cap_amount ) < 0.01 )
        );
        $final_total      = $is_family_capped ? $cap_amount : $raw_sum;

        return array(
            'is_family_capped' => $is_family_capped,
            'total_fee'        => $final_total,
            'member_count'     => $count,
            'raw_sum'          => $raw_sum,
            'cap_amount'       => $cap_amount,
            'members'          => $family_members,
        );
    }
}

/**
 * Calculate tournament or filtered roster accounting totals using the database-driven
 * Pricing & Promoter engine. Evaluates household family groups across all registered
 * members so a paid family with at least one checked-in archer is always recorded on
 * the invoice even if another family member did not check in.
 *
 * @param array  $regs_list           Registrations list.
 * @param string $selected_tournament Optional tournament name.
 * @return array                      Accounting summary & dynamic invoice fee rows.
 */
if ( ! function_exists( 'sywat_calculate_accounting_totals' ) ) {
    function sywat_calculate_accounting_totals( $regs_list, $selected_tournament = '' ) {
        if ( ! is_array( $regs_list ) ) {
            $regs_list = array();
        }

        if ( $selected_tournament === '' ) {
            foreach ( $regs_list as $r ) {
                if ( is_array( $r ) && ! empty( $r['tournament'] ) ) {
                    $selected_tournament = trim( (string) $r['tournament'] );
                    break;
                }
            }
        }

        $t_profiles     = ( $selected_tournament !== '' && function_exists( 'sywat_get_tournament_pricing_profiles' ) )
            ? sywat_get_tournament_pricing_profiles( $selected_tournament )
            : array();
        $default_prof   = ! empty( $t_profiles )
            ? reset( $t_profiles )
            : ( function_exists( 'sywat_get_default_pricing_profile' ) ? sywat_get_default_pricing_profile() : array() );
        $is_multi_round = count( $t_profiles ) > 1;

        $use_tourn_wide_cap = false;
        foreach ( $t_profiles as $tp ) {
            if ( ! empty( $tp['family_cap_enabled'] ) && isset( $tp['family_cap_scope'] ) && $tp['family_cap_scope'] === 'tournament' ) {
                $use_tourn_wide_cap = true;
                break;
            }
        }

        $g1_youth        = 0;
        $tot_g1          = 0.00;
        $g2_adult        = 0;
        $tot_g2          = 0.00;
        $g4_fg           = 0;
        $group_promo     = 0;
        $g5_noshow       = 0;
        $g6_waitlist     = 0;
        $family_archers  = 0;
        $family_groups   = array();
        $dynamic_buckets = array();

        $record_bucket = function( $bucket_key, $label, $unit_rate, $amount ) use ( &$dynamic_buckets ) {
            if ( ! isset( $dynamic_buckets[ $bucket_key ] ) ) {
                $dynamic_buckets[ $bucket_key ] = array(
                    'label'     => $label,
                    'count'     => 0,
                    'unit_rate' => floatval( $unit_rate ),
                    'total'     => 0.00,
                );
            }
            $dynamic_buckets[ $bucket_key ]['count']++;
            $dynamic_buckets[ $bucket_key ]['total'] = round( $dynamic_buckets[ $bucket_key ]['total'] + floatval( $amount ), 2 );
        };

        $tally_individual_archer = function( $archer_rec ) use (
            &$g1_youth,
            &$tot_g1,
            &$g2_adult,
            &$tot_g2,
            $selected_tournament,
            $t_profiles,
            $default_prof,
            $is_multi_round,
            $record_bucket
        ) {
            $rate_info   = sywat_accounting_resolve_archer_rate_info( $archer_rec, $selected_tournament, $t_profiles, $default_prof );
            $fee         = $rate_info['fee'];
            $tier        = $rate_info['tier'];
            $prof        = $rate_info['profile'];
            $round_slug  = $rate_info['round_slug'];
            $round_label = $rate_info['round_label'];
            $round_tag   = ( $is_multi_round && $round_label !== '' ) ? ' — ' . $round_label : '';

            $std_youth  = is_array( $prof ) && isset( $prof['youth_rate'] ) ? floatval( $prof['youth_rate'] ) : 25.00;
            $std_adult  = is_array( $prof ) && isset( $prof['adult_rate'] ) ? floatval( $prof['adult_rate'] ) : 30.00;
            $style_str  = isset( $archer_rec['style'] ) ? trim( (string) $archer_rec['style'] ) : '';
            $div_str    = isset( $archer_rec['division'] ) ? trim( (string) $archer_rec['division'] ) : '';
            $is_pro_cat = ( stripos( $style_str, 'Pro' ) !== false || stripos( $div_str, 'Pro' ) !== false );

            if ( $tier === 'Youth' ) {
                $g1_youth++;
                $tot_g1    = round( $tot_g1 + $fee, 2 );
                $rate_note = '';
                if ( abs( $fee - $std_youth ) >= 0.01 ) {
                    $rate_note = $is_pro_cat ? ' (Pro)' : ' (Custom Rate)';
                }
                $b_key = 'youth_' . $round_slug . '_' . number_format( $fee, 2, '', '' );
                $record_bucket( $b_key, 'Cub/Youth/Young Adult' . $rate_note . $round_tag, $fee, $fee );
            } else {
                $g2_adult++;
                $tot_g2    = round( $tot_g2 + $fee, 2 );
                $rate_note = '';
                if ( abs( $fee - $std_adult ) >= 0.01 ) {
                    $rate_note = $is_pro_cat ? ' (Pro)' : ' (Custom Rate)';
                }
                $b_key = 'adult_' . $round_slug . '_' . number_format( $fee, 2, '', '' );
                $record_bucket( $b_key, 'Adult/Senior/Silver Senior/Master' . $rate_note . $round_tag, $fee, $fee );
            }
        };

        foreach ( $regs_list as $r ) {
            if ( ! is_array( $r ) ) {
                continue;
            }

            $status = isset( $r['status'] ) ? trim( (string) $r['status'] ) : '';
            if ( strcasecmp( $status, 'Cancelled' ) === 0 ) {
                continue;
            }

            if ( strcasecmp( $status, 'Waitlist' ) === 0 ) {
                $g6_waitlist++;
                continue;
            }

            $is_checked_in  = ! empty( $r['checked_in'] );
            $is_no_show_div = ( isset( $r['division'] ) && $r['division'] === 'No Show' );
            $is_active_show = ( $is_checked_in && ! $is_no_show_div );

            if ( ! $is_active_show ) {
                $g5_noshow++;
            }

            $paid_cat      = isset( $r['paid'] ) ? trim( (string) $r['paid'] ) : '';
            $is_promo_free = ! empty( $r['is_promo_free'] )
                || strcasecmp( $paid_cat, 'Promo (Free)' ) === 0
                || stripos( $paid_cat, 'Promo' ) === 0;

            if ( strcasecmp( $paid_cat, 'Family' ) === 0 ) {
                if ( $is_active_show ) {
                    $family_archers++;
                }

                if ( ! empty( $r['family_id'] ) ) {
                    $fam_key = trim( (string) $r['family_id'] );
                } elseif ( ! empty( $r['booking_id'] ) ) {
                    $fam_key = trim( (string) $r['booking_id'] );
                } else {
                    $name_parts = array_values( array_filter( explode( ' ', trim( (string) ( $r['name'] ?? '' ) ) ) ) );
                    $last_name  = ! empty( $name_parts ) ? strtolower( end( $name_parts ) ) : 'fam';
                    $line_idx   = isset( $r['line_index'] ) ? (string) $r['line_index'] : '0';
                    $fam_key    = 'line_' . $line_idx . '_last_' . $last_name;
                }

                if ( ! $use_tourn_wide_cap ) {
                    $line_idx = isset( $r['line_index'] ) ? (string) $r['line_index'] : '0';
                    $fam_key .= '___line_' . $line_idx;
                }

                if ( ! isset( $family_groups[ $fam_key ] ) ) {
                    $family_groups[ $fam_key ] = array();
                }
                $family_groups[ $fam_key ][] = array(
                    'reg'        => $r,
                    'checked_in' => $is_active_show,
                );
                continue;
            }

            // Non-family records must be checked-in to appear on the financial invoice
            if ( ! $is_active_show ) {
                continue;
            }

            if ( strcasecmp( $paid_cat, 'Field Governor' ) === 0 ) {
                $g4_fg++;
            } elseif ( $is_promo_free ) {
                $group_promo++;
            } else {
                $tally_individual_archer( $r );
            }
        }

        // Process Family Groups across all registered household members so paid families
        // with at least 1 checked-in archer are recorded on the invoice even if not every
        // family member checked in.
        $unique_capped_families = 0;
        $tot_g3                 = 0.00;

        foreach ( $family_groups as $fam_key => $entries ) {
            $checked_in_members = array();
            $paid_eligible_recs = array();
            $group_raw_sum      = 0.00;
            $cap_enabled        = false;
            $cap_amount         = 0.00;
            $cap_min            = 99;
            $group_round_slug   = '';
            $group_round_label  = '';

            foreach ( $entries as $entry ) {
                $m            = $entry['reg'];
                $m_checked_in = ! empty( $entry['checked_in'] );

                if ( $m_checked_in ) {
                    $checked_in_members[] = $m;
                }

                $m_paid  = isset( $m['paid'] ) ? trim( (string) $m['paid'] ) : '';
                $m_promo = ! empty( $m['is_promo_free'] )
                    || strcasecmp( $m_paid, 'Promo (Free)' ) === 0
                    || stripos( $m_paid, 'Promo' ) === 0;

                if ( strcasecmp( $m_paid, 'Field Governor' ) === 0 || $m_promo ) {
                    if ( $m_checked_in ) {
                        if ( strcasecmp( $m_paid, 'Field Governor' ) === 0 ) {
                            $g4_fg++;
                        } else {
                            $group_promo++;
                        }
                    }
                    continue;
                }

                $rate_info   = sywat_accounting_resolve_archer_rate_info( $m, $selected_tournament, $t_profiles, $default_prof );
                $prof        = $rate_info['profile'];
                $group_raw_sum += $rate_info['fee'];
                $paid_eligible_recs[] = $m;

                if ( $group_round_slug === '' ) {
                    $group_round_slug  = $rate_info['round_slug'];
                    $group_round_label = $rate_info['round_label'];
                }

                if ( is_array( $prof ) && ! empty( $prof['family_cap_enabled'] ) ) {
                    $cap_enabled = true;
                    $p_cap       = isset( $prof['family_cap_amount'] ) ? floatval( $prof['family_cap_amount'] ) : 75.00;
                    $p_min       = isset( $prof['family_min_archers'] ) ? max( 2, intval( $prof['family_min_archers'] ) ) : 3;
                    if ( $p_cap > $cap_amount ) {
                        $cap_amount = $p_cap;
                    }
                    if ( $p_min < $cap_min ) {
                        $cap_min = $p_min;
                    }
                }
            }

            // If 0 members of this family checked in, the entire household is a No-Show
            if ( empty( $checked_in_members ) ) {
                continue;
            }

            if ( $cap_min === 99 ) {
                $cap_min = 3;
            }
            if ( $cap_amount <= 0 && ! $cap_enabled && is_array( $default_prof ) && ! empty( $default_prof['family_cap_enabled'] ) ) {
                $cap_enabled = true;
                $cap_amount  = isset( $default_prof['family_cap_amount'] ) ? floatval( $default_prof['family_cap_amount'] ) : 75.00;
                $cap_min     = isset( $default_prof['family_min_archers'] ) ? max( 2, intval( $default_prof['family_min_archers'] ) ) : 3;
            }

            $qualifies_family_cap = (
                $cap_enabled &&
                count( $paid_eligible_recs ) >= $cap_min &&
                ( $group_raw_sum > $cap_amount || abs( $group_raw_sum - $cap_amount ) < 0.01 )
            );

            if ( $qualifies_family_cap ) {
                $unique_capped_families++;
                $tot_g3    = round( $tot_g3 + $cap_amount, 2 );
                $round_tag = ( $is_multi_round && $group_round_label !== '' ) ? ' — ' . $group_round_label : '';
                $b_key     = 'family_' . $group_round_slug . '_' . number_format( $cap_amount, 2, '', '' );
                $record_bucket( $b_key, 'Family' . $round_tag, $cap_amount, $cap_amount );
            } else {
                foreach ( $checked_in_members as $cm ) {
                    $cm_paid  = isset( $cm['paid'] ) ? trim( (string) $cm['paid'] ) : '';
                    $cm_promo = ! empty( $cm['is_promo_free'] )
                        || strcasecmp( $cm_paid, 'Promo (Free)' ) === 0
                        || stripos( $cm_paid, 'Promo' ) === 0;
                    if ( strcasecmp( $cm_paid, 'Field Governor' ) === 0 || $cm_promo ) {
                        continue;
                    }
                    $tally_individual_archer( $cm );
                }
            }
        }

        // Build ordered invoice fee rows (seed zero-count template rows from active profile if empty)
        $fee_rows = array();
        if ( ! empty( $dynamic_buckets ) ) {
            foreach ( $dynamic_buckets as $b ) {
                $fee_rows[] = $b;
            }
        } else {
            $seed_profiles = ! empty( $t_profiles ) ? $t_profiles : ( ! empty( $default_prof ) ? array( $default_prof ) : array() );
            foreach ( $seed_profiles as $sp ) {
                $sp_tag   = ( count( $seed_profiles ) > 1 && ! empty( $sp['label'] ) ) ? ' — ' . $sp['label'] : '';
                $sp_youth = isset( $sp['youth_rate'] ) ? floatval( $sp['youth_rate'] ) : 25.00;
                $sp_adult = isset( $sp['adult_rate'] ) ? floatval( $sp['adult_rate'] ) : 30.00;
                $sp_cap   = isset( $sp['family_cap_amount'] ) ? floatval( $sp['family_cap_amount'] ) : 75.00;

                $fee_rows[] = array(
                    'label'     => 'Cub/Youth/Young Adult' . $sp_tag,
                    'count'     => 0,
                    'unit_rate' => $sp_youth,
                    'total'     => 0.00,
                );
                $fee_rows[] = array(
                    'label'     => 'Adult/Senior/Silver Senior/Master' . $sp_tag,
                    'count'     => 0,
                    'unit_rate' => $sp_adult,
                    'total'     => 0.00,
                );
                if ( ! empty( $sp['family_cap_enabled'] ) ) {
                    $fee_rows[] = array(
                        'label'     => 'Family' . $sp_tag,
                        'count'     => 0,
                        'unit_rate' => $sp_cap,
                        'total'     => 0.00,
                    );
                }
            }
        }

        $unique_families    = $unique_capped_families;
        $total_transactions = $g1_youth + $g2_adult + $unique_families + $g4_fg + $group_promo;
        $total_archers      = count( $regs_list );
        $total_checked_in   = max( 0, $total_archers - $g5_noshow - $g6_waitlist );

        $tot_fg           = 0.00;
        $tot_promo        = 0.00;
        $total_sywat_fees = round( $tot_g1 + $tot_g2 + $tot_g3 + $tot_fg + $tot_promo, 2 );
        $host_retains     = round( $total_sywat_fees * 0.50, 2 );
        $tfaa_to_pay      = round( $total_sywat_fees * 0.50, 2 );

        return array(
            'group1_youth'       => $g1_youth,
            'tot_g1'             => $tot_g1,
            'group2_adult'       => $g2_adult,
            'tot_g2'             => $tot_g2,
            'group3_families'    => $unique_families,
            'tot_g3'             => $tot_g3,
            'family_archers'     => $family_archers,
            'group4_fg'          => $g4_fg,
            'tot_fg'             => $tot_fg,
            'group_promo'        => $group_promo,
            'tot_promo'          => $tot_promo,
            'group5_noshow'      => $g5_noshow,
            'group6_waitlist'    => $g6_waitlist,
            'total_transactions' => $total_transactions,
            'total_archers'      => $total_archers,
            'total_checked_in'   => $total_checked_in,
            'total_sywat_fees'   => $total_sywat_fees,
            'host_retains'       => $host_retains,
            'tfaa_to_pay'        => $tfaa_to_pay,
            'fee_rows'           => $fee_rows,
        );
    }
}
