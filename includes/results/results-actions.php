<?php
/**
 * Sub-Module: Public Results Action & AJAX Handler
 * Path: includes/results/results-actions.php
 * Description: Nonce-verified, capability-gated synchronous POST fallback and zero-reload wp_ajax_sywat_results_quick_edit JSON endpoint for in-page staff Quick Edit of archer tournament results on [sywat_results]. Normalizes Age Division and Shooting Style against database-configured Shooting Styles & Divisions rules, enforces shop-ownership isolation for non-statewide staff, persists operational tournament edits atomically via the InnoDB registration store with optimistic concurrency (expected_version / HTTP 409 stale_write protection), and keeps legacy historical tournament caches synchronized with autoload = false.
 * Compliance: Pure Action/AJAX layer — zero HTML page templates, zero inline styles, zero output at file-include time, strict Roles Manager capability gating (sywat_can_quick_edit_results), shop-scoped ownership verification, atomic operational InnoDB upserts (zero full-blob re-serialization on operational tournaments), autoload = false on legacy archive option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Shared DRY Processor: Validate, normalize, and persist a Quick Edit Archer submission.
 *
 * @param array $post_data Raw $_POST array.
 * @return array{
 *     success: bool,
 *     code?: string,
 *     http_status?: int,
 *     message: string,
 *     reg_id?: string,
 *     name?: string,
 *     display_name?: string,
 *     division?: string,
 *     gender?: string,
 *     style?: string,
 *     score?: int,
 *     x_count?: int,
 *     io_count?: int,
 *     has_io?: int,
 *     row_version?: int,
 *     category_changed?: bool
 * }
 */
if ( ! function_exists( 'sywat_results_process_quick_edit_submission' ) ) {
    function sywat_results_process_quick_edit_submission( $post_data ) {
        $tourn_name       = isset( $post_data['tournament_name'] ) ? trim( html_entity_decode( sanitize_text_field( wp_unslash( $post_data['tournament_name'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
        $reg_id           = isset( $post_data['reg_id'] ) ? trim( sanitize_text_field( wp_unslash( $post_data['reg_id'] ) ) ) : '';
        $expected_version = isset( $post_data['expected_version'] ) ? max( 0, intval( wp_unslash( $post_data['expected_version'] ) ) ) : 0;

        if ( $tourn_name === '' || $reg_id === '' ) {
            return array(
                'success'     => false,
                'code'        => 'missing_fields',
                'http_status' => 400,
                'message'     => 'Missing tournament or archer registration ID.',
            );
        }

        // Enforce shop-ownership isolation when the logged-in staff user is not statewide
        $can_view_all_shops = function_exists( 'sywat_can_view_all_shops' )
            ? sywat_can_view_all_shops()
            : ( function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons() );

        if ( ! $can_view_all_shops ) {
            $all_tournaments = function_exists( 'sywat_results_get_tournaments_list' )
                ? sywat_results_get_tournaments_list()
                : get_option( 'sywat_tournaments_list', array() );
            $all_shops       = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
            if ( ! is_array( $all_shops ) ) {
                $all_shops = array();
            }

            $user_shop_id = function_exists( 'sywat_get_current_user_shop_id' ) ? (string) sywat_get_current_user_shop_id() : '';
            if ( $user_shop_id !== '' && function_exists( 'sywat_resolve_canonical_shop_id' ) ) {
                $user_shop_id = (string) sywat_resolve_canonical_shop_id( $user_shop_id, $all_shops );
            }

            $t_data = isset( $all_tournaments[ $tourn_name ] ) ? $all_tournaments[ $tourn_name ] : null;
            if ( null === $t_data && is_array( $all_tournaments ) ) {
                foreach ( $all_tournaments as $t_key => $t_val ) {
                    if ( strcasecmp( (string) $t_key, $tourn_name ) === 0 ) {
                        $t_data     = $t_val;
                        $tourn_name = (string) $t_key;
                        break;
                    }
                }
            }

            $t_shop_id = ( null !== $t_data && function_exists( 'sywat_get_tournament_shop_id' ) )
                ? (string) sywat_get_tournament_shop_id( $t_data, $tourn_name, $all_shops )
                : ( is_array( $t_data ) && ! empty( $t_data['shop_id'] ) ? trim( (string) $t_data['shop_id'] ) : '' );

            if ( $user_shop_id === '' || $t_shop_id !== $user_shop_id ) {
                return array(
                    'success'     => false,
                    'code'        => 'shop_forbidden',
                    'http_status' => 403,
                    'message'     => 'You can only edit results for tournaments hosted by your assigned shop.',
                );
            }
        }

        $active_slug = sanitize_title( $tourn_name );
        $opt_key     = 'sywat_t_' . $active_slug . '_' . $reg_id;

        $reg = function_exists( 'sywat_reg_store_get_record' )
            ? sywat_reg_store_get_record( $tourn_name, $reg_id )
            : get_option( $opt_key );

        if ( ! is_array( $reg ) ) {
            $reg = get_option( $opt_key );
        }

        if ( ! $reg || ! is_array( $reg ) ) {
            return array(
                'success'     => false,
                'code'        => 'not_found',
                'http_status' => 404,
                'message'     => 'Archer record could not be found. Please refresh the page and try again.',
            );
        }

        $orig_div    = isset( $reg['division'] ) ? trim( (string) $reg['division'] ) : '';
        $orig_gender = isset( $reg['gender'] ) ? trim( (string) $reg['gender'] ) : '';
        $orig_style  = isset( $reg['style'] ) ? trim( (string) $reg['style'] ) : '';

        if ( isset( $post_data['archer_name'] ) ) {
            $clean_name = trim( sanitize_text_field( wp_unslash( $post_data['archer_name'] ) ) );
            if ( $clean_name !== '' ) {
                $reg['name'] = $clean_name;
            }
        }

        $raw_div   = isset( $post_data['division'] ) ? trim( sanitize_text_field( wp_unslash( $post_data['division'] ) ) ) : $orig_div;
        $raw_style = isset( $post_data['style'] ) ? trim( sanitize_text_field( wp_unslash( $post_data['style'] ) ) ) : $orig_style;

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

        if ( isset( $post_data['gender'] ) ) {
            $raw_gen       = trim( sanitize_text_field( wp_unslash( $post_data['gender'] ) ) );
            $reg['gender'] = ( stripos( $raw_gen, 'female' ) !== false ) ? 'Female' : 'Male';
        }

        if ( $style !== '' ) {
            $reg['style'] = $style;
        }

        if ( isset( $post_data['score'] ) ) {
            $reg['score'] = max( 0, min( 900, intval( wp_unslash( $post_data['score'] ) ) ) );
        }
        if ( isset( $post_data['x_count'] ) ) {
            $reg['x_count'] = max( 0, min( 180, intval( wp_unslash( $post_data['x_count'] ) ) ) );
        }
        if ( isset( $post_data['io_count'] ) ) {
            $io_val          = max( 0, min( 180, intval( wp_unslash( $post_data['io_count'] ) ) ) );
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

        $new_version = isset( $reg['row_version'] )
            ? intval( $reg['row_version'] )
            : ( isset( $reg['version'] ) ? intval( $reg['version'] ) : max( 1, $expected_version ) );

        if ( $is_operational && function_exists( 'sywat_reg_store_upsert_record' ) ) {
            $upsert_opts = array();
            if ( $expected_version > 0 ) {
                $upsert_opts['expected_version'] = $expected_version;
            }
            $upsert_res = sywat_reg_store_upsert_record( $reg, $upsert_opts );
            if ( is_wp_error( $upsert_res ) ) {
                $err_code = $upsert_res->get_error_code();
                $is_stale = ( $err_code === 'sywat_version_conflict' || $err_code === 'stale_write' );
                $err_msg  = $is_stale
                    ? 'Updated by another staff member — refresh row. Please close, reload the latest row, and save again if needed.'
                    : $upsert_res->get_error_message();
                return array(
                    'success'     => false,
                    'code'        => $is_stale ? 'stale_write' : (string) $err_code,
                    'http_status' => $is_stale ? 409 : 400,
                    'message'     => $err_msg,
                );
            }
            if ( ! is_array( $upsert_res ) || empty( $upsert_res['success'] ) ) {
                $res_code = is_array( $upsert_res ) && isset( $upsert_res['code'] ) ? (string) $upsert_res['code'] : 'save_failed';
                $is_stale = ( $res_code === 'stale_write' || $res_code === 'sywat_version_conflict' );
                $err_msg  = $is_stale
                    ? 'Updated by another staff member — refresh row. Please close, reload the latest row, and save again if needed.'
                    : ( is_array( $upsert_res ) && ! empty( $upsert_res['message'] ) ? (string) $upsert_res['message'] : 'Unable to save Quick Edit changes.' );
                return array(
                    'success'     => false,
                    'code'        => $is_stale ? 'stale_write' : $res_code,
                    'http_status' => $is_stale ? 409 : 400,
                    'message'     => $err_msg,
                );
            }

            if ( isset( $upsert_res['version'] ) ) {
                $new_version = intval( $upsert_res['version'] );
            } elseif ( isset( $upsert_res['row_version'] ) ) {
                $new_version = intval( $upsert_res['row_version'] );
            } else {
                $new_version = $expected_version + 1;
            }
        } else {
            update_option( $opt_key, $reg, false );
            wp_cache_delete( $opt_key, 'options' );

            // Keep archived historical tournament master scores & registrations caches synchronized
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
        }

        $final_name = isset( $reg['name'] ) ? (string) $reg['name'] : '';
        $disp_name  = function_exists( 'sywat_format_name_last_first' )
            ? sywat_format_name_last_first( $final_name )
            : $final_name;
        if ( ! empty( $reg['is_inc'] ) && stripos( $disp_name, '[inc]' ) === false ) {
            $disp_name .= ' [INC]';
        }

        $final_div    = isset( $reg['division'] ) ? (string) $reg['division'] : '';
        $final_gender = isset( $reg['gender'] ) ? (string) $reg['gender'] : 'Male';
        $final_style  = isset( $reg['style'] ) ? (string) $reg['style'] : '';

        $category_changed = (
            strcasecmp( $orig_div, $final_div ) !== 0 ||
            strcasecmp( $orig_gender, $final_gender ) !== 0 ||
            strcasecmp( $orig_style, $final_style ) !== 0
        );

        return array(
            'success'          => true,
            'message'          => 'Updated ' . $final_name . '.',
            'reg_id'           => $reg_id,
            'name'             => trim( preg_replace( '/\s*\[(?:Guest|INC)\]\s*/i', ' ', $final_name ) ),
            'display_name'     => $disp_name,
            'division'         => $final_div,
            'gender'           => $final_gender,
            'style'            => $final_style,
            'score'            => isset( $reg['score'] ) ? intval( $reg['score'] ) : 0,
            'x_count'          => isset( $reg['x_count'] ) ? intval( $reg['x_count'] ) : 0,
            'io_count'         => isset( $reg['io_count'] ) ? max( 0, intval( $reg['io_count'] ) ) : 0,
            'has_io'           => ! empty( $reg['has_io'] ) ? 1 : 0,
            'row_version'      => $new_version,
            'category_changed' => $category_changed,
        );
    }
}

/**
 * Synchronous POST Fallback Action Handler: In-Page Quick Edit Archer Record.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_handle_results_quick_edit' ) ) {
    function sywat_handle_results_quick_edit() {
        if ( $_SERVER['REQUEST_METHOD'] !== 'POST' || ! isset( $_POST['sywat_action'] ) || $_POST['sywat_action'] !== 'results_quick_edit_archer' ) {
            return;
        }

        if ( ! isset( $_POST['sywat_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ), 'sywat_results_edit_action' ) ) {
            $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Your session expired. Please refresh the page and try again.</div>';
            return;
        }

        if ( ! is_user_logged_in() || ! function_exists( 'sywat_can_quick_edit_results' ) || ! sywat_can_quick_edit_results() ) {
            return;
        }

        $res = sywat_results_process_quick_edit_submission( $_POST );
        if ( ! empty( $res['success'] ) ) {
            $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Successfully updated <strong>' . esc_html( isset( $res['name'] ) ? $res['name'] : 'archer' ) . '</strong>.</div>';
        } else {
            $err_msg = ! empty( $res['message'] ) ? (string) $res['message'] : 'Unable to save Quick Edit changes.';
            $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">' . esc_html( $err_msg ) . '</div>';
        }
    }
    add_action( 'init', 'sywat_handle_results_quick_edit' );
}

/**
 * AJAX Handler: Zero-Reload Staff Quick Edit on [sywat_results] (wp_ajax_sywat_results_quick_edit).
 *
 * @return void Sends pure JSON response and terminates.
 */
if ( ! function_exists( 'sywat_ajax_results_quick_edit' ) ) {
    function sywat_ajax_results_quick_edit() {
        if ( ! is_user_logged_in() || ! function_exists( 'sywat_can_quick_edit_results' ) || ! sywat_can_quick_edit_results() ) {
            wp_send_json_error(
                array( 'message' => 'Access denied. Results Quick Edit permission is required.' ),
                403
            );
        }

        $nonce = isset( $_POST['sywat_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ) : '';
        if ( $nonce === '' || ! wp_verify_nonce( $nonce, 'sywat_results_edit_action' ) ) {
            wp_send_json_error(
                array( 'message' => 'Your session expired. Please refresh the page and try again.' ),
                403
            );
        }

        try {
            $res = sywat_results_process_quick_edit_submission( $_POST );
            if ( empty( $res['success'] ) ) {
                $status = isset( $res['http_status'] ) ? intval( $res['http_status'] ) : 400;
                wp_send_json_error(
                    array(
                        'code'    => isset( $res['code'] ) ? (string) $res['code'] : 'save_failed',
                        'message' => ! empty( $res['message'] ) ? (string) $res['message'] : 'Unable to save Quick Edit changes.',
                    ),
                    $status
                );
            }

            wp_send_json_success( $res );
        } catch ( \Throwable $e ) {
            wp_send_json_error(
                array( 'message' => 'Something went wrong while saving changes. Please try again.' ),
                500
            );
        }
    }
}
add_action( 'wp_ajax_sywat_results_quick_edit', 'sywat_ajax_results_quick_edit' );
