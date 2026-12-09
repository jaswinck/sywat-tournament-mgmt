<?php
/**
 * Sub-Module: Scores Engine Action Handlers
 * Path: includes/scores/scores-actions.php
 * Description: Isolated per-archer JSON AJAX autosave endpoints (admin-ajax.php primary + template_redirect fallback) routed through the {$wpdb->prefix}sywat_registrations InnoDB store with shared per-tournament locking, version-based optimistic locking (HTTP 409 stale-write rejection), and zero sywat_scores_{slug} or sywat_registrations_{slug} blob re-serialization. Also handles Roles Manager capability-gated line lock toggles (sywat_can_lock_lines) with atomic option updates and zero cross-shop global state writes, plus inline validation feedback when CSV export (sywat_can_export_scores) is requested with no locked lines.
 * Compliance: Pure action layer — zero output at include time, zero raw $wpdb queries, zero full-blob re-serialization, zero cross-shop global option writes, autoload = false on all option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 12.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Handles real-time single-score (and incomplete round "INC") AJAX auto-save request from client.
 * Acquires the shared per-tournament lock (sywat_reg_store_acquire_lock), verifies line lock status,
 * persists atomically via sywat_reg_store_upsert_record() with optional expected_version stale-write
 * protection, and returns pure JSON including updated version and UTC updated_at tokens.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_scores_handle_ajax_autosave' ) ) {
    function sywat_scores_handle_ajax_autosave() {
        $req_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '';
        $post_act   = isset( $_POST['sywat_action'] ) ? sanitize_text_field( wp_unslash( $_POST['sywat_action'] ) ) : '';
        $ajax_act   = isset( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : '';

        if ( 'POST' !== $req_method || ( 'autosave_single_score' !== $post_act && 'sywat_autosave_single_score' !== $ajax_act ) ) {
            return;
        }

        if ( ! isset( $_POST['sywat_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ), 'sywat_scores_action' ) ) {
            wp_send_json_error( array( 'message' => 'Security token expired' ), 403 );
        }

        if ( ! function_exists( 'sywat_can_edit_scores' ) || ! sywat_can_edit_scores() ) {
            wp_send_json_error( array( 'message' => 'Access denied' ), 403 );
        }

        $clean_id         = isset( $_POST['reg_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reg_id'] ) ) : '';
        $score_str        = isset( $_POST['score'] ) ? trim( wp_unslash( $_POST['score'] ) ) : '';
        $x_str            = isset( $_POST['x_count'] ) ? trim( wp_unslash( $_POST['x_count'] ) ) : '';
        $tourn_name       = isset( $_POST['selected_tournament'] ) ? sanitize_text_field( wp_unslash( $_POST['selected_tournament'] ) ) : '';
        $expected_version = ( isset( $_POST['expected_version'] ) && $_POST['expected_version'] !== '' )
            ? intval( $_POST['expected_version'] )
            : null;

        if ( '' === $clean_id || '' === $tourn_name ) {
            wp_send_json_error( array( 'message' => 'Missing archer or tournament identifier' ), 400 );
        }

        if ( '' !== $score_str && ( intval( $score_str ) < 0 || intval( $score_str ) > 300 ) ) {
            wp_send_json_error( array( 'message' => 'Score out of range (0-300)' ), 400 );
        }

        if ( '' !== $x_str && ( intval( $x_str ) < 0 || intval( $x_str ) > 60 ) ) {
            wp_send_json_error( array( 'message' => 'X count out of range (0-60)' ), 400 );
        }

        $active_t_slug = sanitize_title( $tourn_name );
        $opt_key       = 'sywat_t_' . $active_t_slug . '_' . $clean_id;
        $locks_key     = 'sywat_locks_' . $active_t_slug;
        $lock_acquired = false;

        if ( function_exists( 'sywat_reg_store_acquire_lock' ) ) {
            $lock_acquired = sywat_reg_store_acquire_lock( $active_t_slug, 5 );
            if ( ! $lock_acquired ) {
                wp_send_json_error(
                    array(
                        'code'    => 'lock_timeout',
                        'message' => 'Another staff member is saving right now — please retry.',
                    ),
                    409
                );
            }
        }

        try {
            wp_cache_delete( $locks_key, 'options' );
            $locked_lines = get_option( $locks_key, array() );
            if ( ! is_array( $locked_lines ) ) {
                $locked_lines = array();
            }

            $reg = function_exists( 'sywat_reg_store_get_record' )
                ? sywat_reg_store_get_record( $tourn_name, $clean_id )
                : null;

            if ( ! is_array( $reg ) ) {
                wp_cache_delete( $opt_key, 'options' );
                $reg = get_option( $opt_key );
            }

            if ( ! $reg || ! is_array( $reg ) ) {
                wp_send_json_error( array( 'message' => 'Archer record not found' ), 404 );
            }

            $line_idx = isset( $reg['line_index'] ) ? (string) $reg['line_index'] : '';
            if ( ! empty( $locked_lines[ $line_idx ] ) ) {
                wp_send_json_error( array( 'message' => 'Line is locked' ), 423 );
            }

            $reg['score']   = ( '' !== $score_str ) ? intval( $score_str ) : 0;
            $reg['x_count'] = ( '' !== $x_str ) ? intval( $x_str ) : 0;

            if ( isset( $_POST['is_inc'] ) ) {
                $raw_inc       = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['is_inc'] ) ) ) );
                $reg['is_inc'] = ( '1' === $raw_inc || 'true' === $raw_inc ) ? 1 : 0;
            } else {
                $reg['is_inc'] = ! empty( $reg['is_inc'] ) ? 1 : 0;
            }

            if ( empty( $reg['tournament'] ) ) {
                $reg['tournament'] = $tourn_name;
            }

            $saved_version = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
            $updated_at    = gmdate( 'Y-m-d H:i:s' );

            if ( function_exists( 'sywat_reg_store_upsert_record' ) ) {
                $upsert_args = array();
                if ( null !== $expected_version && $expected_version > 0 ) {
                    $upsert_args['expected_version'] = $expected_version;
                }

                $save_res = sywat_reg_store_upsert_record( $reg, $upsert_args );
                if ( empty( $save_res['success'] ) ) {
                    $err_code = isset( $save_res['code'] ) ? (string) $save_res['code'] : 'save_failed';
                    $is_stale = ( 'stale_write' === $err_code );
                    $err_data = array(
                        'code'    => $err_code,
                        'message' => ! empty( $save_res['message'] ) ? (string) $save_res['message'] : 'Unable to save score.',
                    );
                    if ( isset( $save_res['current_version'] ) ) {
                        $err_data['current_version'] = intval( $save_res['current_version'] );
                    }
                    wp_send_json_error( $err_data, $is_stale ? 409 : 500 );
                }

                $saved_version = isset( $save_res['version'] ) ? intval( $save_res['version'] ) : $saved_version;
                $updated_at    = ! empty( $save_res['updated_at'] ) ? (string) $save_res['updated_at'] : $updated_at;
            } else {
                // Safe fallback only if reg-store sub-module is unavailable (autoload = false)
                update_option( $opt_key, $reg, false );
                wp_cache_delete( $opt_key, 'options' );
            }

            $response_payload = array(
                'reg_id'     => $clean_id,
                'score'      => $reg['score'],
                'x_count'    => $reg['x_count'],
                'is_inc'     => $reg['is_inc'],
                'version'    => $saved_version,
                'updated_at' => $updated_at,
                'message'    => 'Saved',
            );
        } finally {
            if ( $lock_acquired && function_exists( 'sywat_reg_store_release_lock' ) ) {
                sywat_reg_store_release_lock( $active_t_slug );
            }
        }

        wp_send_json_success( $response_payload );
    }
}

/**
 * Processes shooting line lock toggles from the Line Score Tracker and returns an inline
 * error banner when CSV export is requested with no locked shooting lines.
 *
 * @param string $selected_tournament Active tournament name.
 * @param string $selected_line_idx   Active shooting line index or 'all'.
 * @param bool   $is_admin            Legacy fallback flag for score administrative privileges.
 * @param array  $locked_lines        Map of locked line indices (passed by reference).
 * @param bool   $current_view_locked Whether active single-line view is locked (passed by reference).
 * @return string                     Formatted alert banner HTML or empty string.
 */
if ( ! function_exists( 'sywat_scores_handle_batch_actions' ) ) {
    function sywat_scores_handle_batch_actions( $selected_tournament, $selected_line_idx, $is_admin, &$locked_lines, &$current_view_locked ) {
        $notice         = '';
        $is_valid_nonce = ( isset( $_POST['sywat_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ), 'sywat_scores_action' ) );
        $action         = isset( $_POST['sywat_action'] ) ? sanitize_text_field( wp_unslash( $_POST['sywat_action'] ) ) : '';

        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $action && ! $is_valid_nonce && 'autosave_single_score' !== $action ) {
            return '<div class="sywat-alert sywat-alert-danger">Security token expired. Please refresh and try again.</div>';
        }

        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $is_valid_nonce ) {
            $active_t_slug = sanitize_title( $selected_tournament );

            // Action: Export CSV requested with no locked lines (early exporter returned without streaming)
            if ( 'export_csv' === $action ) {
                $can_export = function_exists( 'sywat_can_export_scores' )
                    ? sywat_can_export_scores()
                    : $is_admin;

                if ( ! $can_export ) {
                    $notice = '<div class="sywat-alert sywat-alert-danger">Access denied. Score CSV export permission is required.</div>';
                } elseif ( empty( $locked_lines ) ) {
                    $notice = '<div class="sywat-alert sywat-alert-danger">At least one shooting line must be locked before exporting CSV.</div>';
                }
            }

            // Action: Toggle Line Lock (from Line Score Tracker cards)
            if ( 'toggle_lock' === $action ) {
                $can_lock = function_exists( 'sywat_can_lock_lines' )
                    ? sywat_can_lock_lines()
                    : $is_admin;

                if ( ! $can_lock ) {
                    $notice = '<div class="sywat-alert sywat-alert-danger">Access denied. Line lock/unlock permission is required.</div>';
                } elseif ( 'all' === $selected_line_idx || '' === $selected_line_idx ) {
                    $notice = '<div class="sywat-alert sywat-alert-danger">Please select a specific shooting line to lock or unlock.</div>';
                } else {
                    if ( ! empty( $locked_lines[ $selected_line_idx ] ) ) {
                        unset( $locked_lines[ $selected_line_idx ] );
                        $notice = '<div class="sywat-alert sywat-alert-success">Line unlocked. Scores can now be edited.</div>';
                    } else {
                        $locked_lines[ $selected_line_idx ] = 1;
                        $notice = '<div class="sywat-alert sywat-alert-success">Line locked. Scores on this line are frozen and cannot be edited until unlocked.</div>';
                    }

                    $locks_key = 'sywat_locks_' . $active_t_slug;
                    update_option( $locks_key, $locked_lines, false );
                    wp_cache_delete( $locks_key, 'options' );
                    $current_view_locked = ! empty( $locked_lines[ $selected_line_idx ] );
                }
            }
        }

        return $notice;
    }
}

// Primary WordPress AJAX endpoint for isolated per-archer score saves
add_action( 'wp_ajax_sywat_autosave_single_score', 'sywat_scores_handle_ajax_autosave' );

// Front-end template_redirect fallback endpoint for backward compatibility
add_action(
    'template_redirect',
    function () {
        if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || ! isset( $_POST['sywat_action'] ) || 'autosave_single_score' !== $_POST['sywat_action'] ) {
            return;
        }
        sywat_scores_handle_ajax_autosave();
    },
    0
);
