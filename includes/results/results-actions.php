<?php
/**
 * Sub-Module: Public Results Action Handler
 * Path: includes/results/results-actions.php
 * Description: Nonce-verified, capability-gated POST action handler for in-page staff Quick Edit of archer tournament results on [sywat_results]. Normalizes Age Division and Shooting Style against database-configured Shooting Styles & Divisions rules, persists operational tournament edits atomically via the InnoDB registration store with optimistic concurrency (expected_version / stale_write protection), and keeps legacy historical tournament caches synchronized with autoload = false.
 * Compliance: Pure Action layer — zero HTML page rendering, zero inline styles, zero output at file-include time, strict Roles Manager capability gating (sywat_can_quick_edit_results), atomic operational InnoDB upserts, autoload = false on legacy option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Action Handler: In-Page Quick Edit Archer Record
 *
 * @return void
 */
if ( ! function_exists( 'sywat_handle_results_quick_edit' ) ) {
    function sywat_handle_results_quick_edit() {
        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['sywat_action'] ) && $_POST['sywat_action'] === 'results_quick_edit_archer' ) {
            if ( ! isset( $_POST['sywat_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ), 'sywat_results_edit_action' ) ) {
                return;
            }

            if ( ! is_user_logged_in() || ! function_exists( 'sywat_can_quick_edit_results' ) || ! sywat_can_quick_edit_results() ) {
                return;
            }

            $tourn_name       = isset( $_POST['tournament_name'] ) ? trim( html_entity_decode( sanitize_text_field( wp_unslash( $_POST['tournament_name'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
            $reg_id           = isset( $_POST['reg_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reg_id'] ) ) : '';
            $expected_version = isset( $_POST['expected_version'] ) ? max( 0, intval( wp_unslash( $_POST['expected_version'] ) ) ) : 0;
            $active_slug      = sanitize_title( $tourn_name );
            $opt_key          = 'sywat_t_' . $active_slug . '_' . $reg_id;

            $reg = function_exists( 'sywat_reg_store_get_record' )
                ? sywat_reg_store_get_record( $tourn_name, $reg_id )
                : get_option( $opt_key );

            if ( ! is_array( $reg ) ) {
                $reg = get_option( $opt_key );
            }

            if ( $reg && is_array( $reg ) ) {
                if ( isset( $_POST['archer_name'] ) ) {
                    $clean_name = trim( sanitize_text_field( wp_unslash( $_POST['archer_name'] ) ) );
                    if ( $clean_name !== '' ) {
                        $reg['name'] = $clean_name;
                    }
                }

                $raw_div   = isset( $_POST['division'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['division'] ) ) ) : ( isset( $reg['division'] ) ? $reg['division'] : '' );
                $raw_style = isset( $_POST['style'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['style'] ) ) ) : ( isset( $reg['style'] ) ? $reg['style'] : '' );

                $division = ( $raw_div !== '' && strcasecmp( $raw_div, 'No Show' ) !== 0 && function_exists( 'sywat_shooting_styles_normalize_division' ) )
                    ? sywat_shooting_styles_normalize_division( $raw_div )
                    : $raw_div;

                $style = ( $raw_style !== '' && strcasecmp( $raw_style, 'No Show' ) !== 0 && strcasecmp( $raw_style, 'Guest' ) !== 0 && function_exists( 'sywat_shooting_styles_normalize_style' ) )
                    ? sywat_shooting_styles_normalize_style( $raw_style )
                    : $raw_style;

                if ( strcasecmp( $division, 'No Show' ) !== 0 && strcasecmp( $style, 'No Show' ) !== 0 && strcasecmp( $style, 'Guest' ) !== 0 && function_exists( 'sywat_resolve_style_and_division' ) ) {
                    $resolved = sywat_resolve_style_and_division( $style, $division );
                    if ( is_array( $resolved ) ) {
                        if ( ! empty( $resolved['style'] ) ) {
                            $style = $resolved['style'];
                        }
                        if ( ! empty( $resolved['division'] ) ) {
                            $division = $resolved['division'];
                        }
                    }
                }

                if ( $division !== '' ) {
                    $reg['division'] = $division;
                    if ( function_exists( 'sywat_shooting_styles_get_division_distance' ) ) {
                        $reg['distance'] = sywat_shooting_styles_get_division_distance( $division );
                    } else {
                        $reg['distance'] = ( stripos( $division, 'Cub' ) !== false ) ? 'Cub' : '20yd';
                    }

                    // Keep Individual Youth/Adult paid tier in sync if not Family, Field Governor, or Waitlist
                    if ( isset( $reg['paid'] ) && in_array( $reg['paid'], array( 'Youth', 'Adult' ), true ) && function_exists( 'sywat_shooting_styles_get_division_rate_tier' ) ) {
                        $reg['paid'] = sywat_shooting_styles_get_division_rate_tier( $division );
                    }
                }

                if ( isset( $_POST['gender'] ) ) {
                    $reg['gender'] = sanitize_text_field( wp_unslash( $_POST['gender'] ) );
                }

                if ( $style !== '' ) {
                    $reg['style'] = $style;
                }

                if ( isset( $_POST['score'] ) ) {
                    $reg['score'] = max( 0, min( 900, intval( wp_unslash( $_POST['score'] ) ) ) );
                }
                if ( isset( $_POST['x_count'] ) ) {
                    $reg['x_count'] = max( 0, min( 180, intval( wp_unslash( $_POST['x_count'] ) ) ) );
                }
                if ( isset( $_POST['io_count'] ) ) {
                    $io_val          = max( 0, min( 180, intval( wp_unslash( $_POST['io_count'] ) ) ) );
                    $reg['io_count'] = $io_val;
                    if ( $io_val > 0 ) {
                        $reg['has_io'] = 1;
                    }
                }

                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = $tourn_name;
                }
                if ( empty( $reg['id'] ) ) {
                    $reg['id'] = $reg_id;
                }

                $is_operational = class_exists( 'SYWAT_Reg_Store' )
                    && method_exists( 'SYWAT_Reg_Store', 'is_operational_tournament_slug' )
                    && SYWAT_Reg_Store::is_operational_tournament_slug( $active_slug );

                if ( $is_operational && function_exists( 'sywat_reg_store_upsert_record' ) ) {
                    $upsert_opts = array();
                    if ( $expected_version > 0 ) {
                        $upsert_opts['expected_version'] = $expected_version;
                    }
                    $upsert_res = sywat_reg_store_upsert_record( $reg, $upsert_opts );
                    if ( is_wp_error( $upsert_res ) ) {
                        $err_code = $upsert_res->get_error_code();
                        $err_msg  = ( $err_code === 'sywat_version_conflict' || $err_code === 'stale_write' )
                            ? 'Updated by another staff member — refresh row. The latest score has been loaded below; please review and save again if needed.'
                            : $upsert_res->get_error_message();
                        $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">' . esc_html( $err_msg ) . '</div>';
                    } elseif ( ! is_array( $upsert_res ) || empty( $upsert_res['success'] ) ) {
                        $res_code = is_array( $upsert_res ) && isset( $upsert_res['code'] ) ? (string) $upsert_res['code'] : 'save_failed';
                        $err_msg  = ( $res_code === 'stale_write' || $res_code === 'sywat_version_conflict' )
                            ? 'Updated by another staff member — refresh row. The latest score has been loaded below; please review and save again if needed.'
                            : ( is_array( $upsert_res ) && ! empty( $upsert_res['message'] ) ? (string) $upsert_res['message'] : 'Unable to save Quick Edit changes.' );
                        $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">' . esc_html( $err_msg ) . '</div>';
                    } else {
                        $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Successfully updated <strong>' . esc_html( $reg['name'] ) . '</strong>.</div>';
                    }
                } else {
                    update_option( $opt_key, $reg, false );
                    wp_cache_delete( $opt_key, 'options' );

                    // Keep historical tournament master scores & registrations caches synchronized
                    $scores_map = get_option( 'sywat_scores_' . $active_slug, array() );
                    if ( is_array( $scores_map ) && isset( $scores_map[ $reg_id ] ) ) {
                        $scores_map[ $reg_id ]['score'] = isset( $reg['score'] ) ? intval( $reg['score'] ) : 0;
                        $scores_map[ $reg_id ]['xs']    = isset( $reg['x_count'] ) ? intval( $reg['x_count'] ) : 0;
                        if ( isset( $reg['io_count'] ) ) {
                            $scores_map[ $reg_id ]['io_count'] = intval( $reg['io_count'] );
                        }
                        if ( ! empty( $reg['has_io'] ) ) {
                            $scores_map[ $reg_id ]['has_io'] = 1;
                        }
                        $scores_map[ $reg_id ]['saved_at'] = current_time( 'mysql' );
                        update_option( 'sywat_scores_' . $active_slug, $scores_map, false );
                    }

                    $master_regs = get_option( 'sywat_registrations_' . $active_slug, array() );
                    if ( is_array( $master_regs ) && isset( $master_regs[ $reg_id ] ) ) {
                        $master_regs[ $reg_id ] = $reg;
                        update_option( 'sywat_registrations_' . $active_slug, $master_regs, false );
                    }

                    $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Successfully updated <strong>' . esc_html( $reg['name'] ) . '</strong>.</div>';
                }
            }
        }
    }
    add_action( 'init', 'sywat_handle_results_quick_edit' );
}
