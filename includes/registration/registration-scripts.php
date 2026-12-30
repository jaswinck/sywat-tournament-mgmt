<?php
/**
 * Sub-Module: Registration Engine Client Scripts Enqueuer
 * Path: includes/registration/registration-scripts.php
 * Description: Enqueues registration portal client scripts with filemtime() / SYWAT_PLUGIN_VERSION cache-busting and localizes the unified Member Directory + 18-Month TFAA shooter index (cached in a 10-minute date-keyed transient to eliminate per-load rebuild overhead), canonical given-name/nickname alias map, cached phone numbers, database-configured age divisions, active tournament pricing/round profiles, and O(R) pre-indexed First-Time/Lapsed Shooter promoter eligibility maps (skipping cross-tournament registration queries when promos are inactive).
 * Compliance: Pure script enqueuer — zero HTML echo, zero direct SQL queries, zero cross-shop global sywat_current_tournament reads, O(R) pre-indexed promo eligibility (zero O(U x R) quadratic loops), date-keyed transient caching for unified shooter index, zero jQuery dependency, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Resolve the currently selected tournament name for script localization
 * when not explicitly passed by the caller.
 *
 * @param string $explicit_tournament Optional explicit tournament name.
 * @return string                     Resolved tournament name.
 */
if ( ! function_exists( 'sywat_registration_resolve_script_tournament' ) ) {
    function sywat_registration_resolve_script_tournament( $explicit_tournament = '' ) {
        if ( ! empty( $explicit_tournament ) ) {
            return trim( (string) $explicit_tournament );
        }

        if ( isset( $_REQUEST['selected_tournament'] ) && $_REQUEST['selected_tournament'] !== '' ) {
            return trim( sanitize_text_field( wp_unslash( $_REQUEST['selected_tournament'] ) ) );
        }
        if ( isset( $_REQUEST['waitlist_tournament'] ) && $_REQUEST['waitlist_tournament'] !== '' ) {
            return trim( sanitize_text_field( wp_unslash( $_REQUEST['waitlist_tournament'] ) ) );
        }
        if ( isset( $_GET['view_tournament'] ) && $_GET['view_tournament'] !== '' ) {
            return trim( sanitize_text_field( wp_unslash( $_GET['view_tournament'] ) ) );
        }

        $uid = get_current_user_id();
        if ( $uid && function_exists( 'sywat_registration_get_raw_desk_context' ) && function_exists( 'sywat_registration_prepare_dropdown_tournaments' ) ) {
            $raw_ctx = sywat_registration_get_raw_desk_context( $uid );
            $dd      = sywat_registration_prepare_dropdown_tournaments(
                isset( $raw_ctx['tournaments'] ) ? $raw_ctx['tournaments'] : array(),
                isset( $raw_ctx['seasons'] ) ? $raw_ctx['seasons'] : array(),
                isset( $raw_ctx['all_shops'] ) ? $raw_ctx['all_shops'] : array(),
                isset( $raw_ctx['user_shop_id'] ) ? (string) $raw_ctx['user_shop_id'] : '',
                '',
                isset( $raw_ctx['saved_user_tourn'] ) ? (string) $raw_ctx['saved_user_tourn'] : ''
            );
            if ( ! empty( $dd['selected'] ) ) {
                return trim( (string) $dd['selected'] );
            }
        } elseif ( $uid ) {
            $saved_t = trim( (string) get_user_meta( $uid, 'sywat_desk_selected_tournament', true ) );
            if ( $saved_t !== '' ) {
                return $saved_t;
            }
        }

        return '';
    }
}

/**
 * Build an O(1) client-side Promoter eligibility lookup map per offered round profile
 * for the active tournament so intake rows reflect $0.00 First-Time/Lapsed Shooter promos live.
 * Pre-indexes active registrations in a single O(R) pass by normalized archer name (eliminating
 * O(U x R) rescans) and skips cross-tournament registration queries entirely when promos are inactive.
 *
 * @param string $tournament_name Active tournament name.
 * @param array  $t_profiles      Ordered map of pricing profiles offered by the tournament.
 * @return array                  Map keyed by profile slug ('active', 'label', 'ineligible').
 */
if ( ! function_exists( 'sywat_registration_build_promo_rules_payload' ) ) {
    function sywat_registration_build_promo_rules_payload( $tournament_name, $t_profiles ) {
        $payload = array();

        if ( empty( $tournament_name ) || ! is_array( $t_profiles ) || empty( $t_profiles ) ) {
            return $payload;
        }

        $ctx    = function_exists( 'sywat_pricing_get_context_maps' ) ? sywat_pricing_get_context_maps() : array( 'tournaments' => array(), 'seasons' => array() );
        $all_t  = isset( $ctx['tournaments'] ) ? $ctx['tournaments'] : array();
        $all_s  = isset( $ctx['seasons'] ) ? $ctx['seasons'] : array();
        $t_data = isset( $all_t[ $tournament_name ] ) ? $all_t[ $tournament_name ] : null;

        if ( ! is_array( $t_data ) ) {
            foreach ( $all_t as $k => $v ) {
                if ( strcasecmp( trim( (string) $k ), trim( (string) $tournament_name ) ) === 0 ) {
                    $t_data = $v;
                    break;
                }
            }
        }

        $season_slug = '';
        if ( is_array( $t_data ) ) {
            $season_slug = ! empty( $t_data['season_slug'] ) ? $t_data['season_slug'] : ( ! empty( $t_data['season'] ) ? $t_data['season'] : '' );
        }
        $season_rec      = ( $season_slug !== '' && isset( $all_s[ $season_slug ] ) ) ? $all_s[ $season_slug ] : null;
        $season_promo_on = is_array( $season_rec ) && ! empty( $season_rec['promo_enabled'] );

        // Only load cross-tournament active registration history when promo is active on both season and at least one offered profile
        $any_prof_promo = false;
        if ( $season_promo_on ) {
            foreach ( $t_profiles as $prof ) {
                if ( ! empty( $prof['promo_enabled'] ) ) {
                    $any_prof_promo = true;
                    break;
                }
            }
        }

        $candidate_names = array();
        $regs_by_name    = array();

        if ( $any_prof_promo && function_exists( 'sywat_get_all_registrations' ) ) {
            $registrations = sywat_get_all_registrations( $all_t );
            if ( is_array( $registrations ) ) {
                foreach ( $registrations as $reg ) {
                    if ( is_array( $reg ) && ! empty( $reg['name'] ) ) {
                        $trimmed_name = trim( (string) $reg['name'] );
                        $norm         = strtolower( $trimmed_name );
                        if ( $norm !== '' ) {
                            if ( ! isset( $candidate_names[ $norm ] ) ) {
                                $candidate_names[ $norm ] = $trimmed_name;
                            }
                            $regs_by_name[ $norm ][] = $reg;
                        }
                    }
                }
            }
        }

        $t_context = is_array( $t_data ) ? $t_data : $tournament_name;

        foreach ( $t_profiles as $p_slug => $prof ) {
            $is_active      = $season_promo_on && ! empty( $prof['promo_enabled'] );
            $ineligible_map = array();

            if ( $is_active && function_exists( 'sywat_check_archer_promo_eligibility' ) ) {
                foreach ( $candidate_names as $norm_name => $orig_name ) {
                    $archer_regs = isset( $regs_by_name[ $norm_name ] ) ? $regs_by_name[ $norm_name ] : array();
                    $check       = sywat_check_archer_promo_eligibility(
                        $orig_name,
                        $t_context,
                        $p_slug,
                        $archer_regs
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
 * Enqueues registration portal client scripts and localizes the unified Member Directory +
 * 18-month TFAA shooter index (with short-lived date-keyed transient caching), given-name alias map,
 * phone numbers, active age divisions, tournament pricing profiles, and promo eligibility maps.
 *
 * @param string $selected_tournament Optional active tournament name.
 * @return void
 */
if ( ! function_exists( 'sywat_render_registration_scripts' ) ) {
    function sywat_render_registration_scripts( $selected_tournament = '' ) {
        $tournament_name = sywat_registration_resolve_script_tournament( $selected_tournament );
        $phone_cache     = get_option( 'sywat_shooter_phones_cache', array() );

        // Fetch unified Member Directory + 18-month TFAA rolling window historical shooters (10-min date-keyed transient)
        $today_ymd     = function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
        $idx_cache_key = 'sywat_reg_js_shooter_idx_' . $today_ymd;
        $js_tfaa_data  = get_transient( $idx_cache_key );

        if ( ! is_array( $js_tfaa_data ) ) {
            $js_tfaa_data = function_exists( 'sywat_get_unified_js_shooter_index' )
                ? sywat_get_unified_js_shooter_index()
                : ( function_exists( 'sywat_get_historical_shooters' ) ? sywat_get_historical_shooters() : array() );

            if ( ! is_array( $js_tfaa_data ) ) {
                $js_tfaa_data = array();
            }

            set_transient( $idx_cache_key, $js_tfaa_data, 10 * MINUTE_IN_SECONDS );
        }

        $given_name_aliases = function_exists( 'sywat_get_given_name_alias_map' )
            ? sywat_get_given_name_alias_map()
            : array();

        // Resolve active Pricing & Round Profiles for this Tournament
        $t_profiles       = ( $tournament_name !== '' && function_exists( 'sywat_get_tournament_pricing_profiles' ) )
            ? sywat_get_tournament_pricing_profiles( $tournament_name )
            : array();
        $default_prof     = ! empty( $t_profiles )
            ? reset( $t_profiles )
            : ( function_exists( 'sywat_get_default_pricing_profile' ) ? sywat_get_default_pricing_profile() : array() );
        $default_prof_key = is_array( $default_prof ) && ! empty( $default_prof['slug'] ) ? $default_prof['slug'] : 'indoor';
        $init_adult_rate  = is_array( $default_prof ) && isset( $default_prof['adult_rate'] ) ? floatval( $default_prof['adult_rate'] ) : 30.00;
        $init_youth_rate  = is_array( $default_prof ) && isset( $default_prof['youth_rate'] ) ? floatval( $default_prof['youth_rate'] ) : 25.00;

        // Build active age division metadata payload from database configuration
        $divisions_payload = array();
        if ( function_exists( 'sywat_get_division_records' ) ) {
            $div_records = sywat_get_division_records( false );
            if ( is_array( $div_records ) ) {
                foreach ( $div_records as $rec ) {
                    if ( empty( $rec['label'] ) ) {
                        continue;
                    }
                    $div_slug  = isset( $rec['slug'] ) ? $rec['slug'] : sanitize_title( $rec['label'] );
                    $rate_tier = ( isset( $rec['rate_tier'] ) && $rec['rate_tier'] === 'Youth' ) ? 'Youth' : 'Adult';
                    $distance  = ( isset( $rec['distance'] ) && $rec['distance'] === 'Cub' ) ? 'Cub' : '20yd';

                    $div_fee = function_exists( 'sywat_get_archer_individual_fee' )
                        ? sywat_get_archer_individual_fee( $tournament_name, $rec['label'], $distance, '', $default_prof_key, '' )
                        : ( ( $rate_tier === 'Youth' ) ? $init_youth_rate : $init_adult_rate );

                    $divisions_payload[] = array(
                        'slug'      => $div_slug,
                        'code'      => isset( $rec['code'] ) ? $rec['code'] : '',
                        'label'     => $rec['label'],
                        'distance'  => $distance,
                        'rate_tier' => $rate_tier,
                        'fee'       => $div_fee,
                        'aliases'   => ! empty( $rec['aliases'] ) && is_array( $rec['aliases'] ) ? array_values( $rec['aliases'] ) : array(),
                    );
                }
            }
        }

        $promo_rules = sywat_registration_build_promo_rules_payload( $tournament_name, $t_profiles );

        // Build script URL from SYWAT_PLUGIN_URL and version with filemtime() / SYWAT_PLUGIN_VERSION cache-busting
        $rel_path = 'assets/js/sywat-registration.js';
        $js_url   = SYWAT_PLUGIN_URL . $rel_path;
        $js_file  = defined( 'SYWAT_PLUGIN_DIR' ) ? SYWAT_PLUGIN_DIR . $rel_path : '';
        $version  = ( $js_file !== '' && file_exists( $js_file ) )
            ? (string) filemtime( $js_file )
            : ( defined( 'SYWAT_PLUGIN_VERSION' ) ? SYWAT_PLUGIN_VERSION : false );

        // Enqueue external JavaScript file in footer with zero jQuery dependency
        wp_enqueue_script( 'sywat-registration-js', $js_url, array(), $version, true );

        // Localize unified shooter index, alias map, pricing profiles, promo rules, and division rules to JS safely
        wp_localize_script( 'sywat-registration-js', 'sywatRegData', array(
            'tournamentName'   => $tournament_name,
            'defaultProfile'   => $default_prof_key,
            'profiles'         => $t_profiles,
            'promoRules'       => $promo_rules,
            'tfaaShooters'     => array_values( $js_tfaa_data ),
            'givenNameAliases' => is_array( $given_name_aliases ) ? $given_name_aliases : array(),
            'phoneCache'       => is_array( $phone_cache ) ? $phone_cache : array(),
            'divisions'        => $divisions_payload,
        ) );
    }
}
