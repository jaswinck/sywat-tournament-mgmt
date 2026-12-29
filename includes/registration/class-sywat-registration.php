<?php
/**
 * Module: Archer Registration & Intake Engine
 * Path: includes/registration/class-sywat-registration.php
 * Description: Modular controller shell orchestrating the staff Registration Desk ([sywat_register]) and the public Member Online Registration portal ([sywat_member_register]). Loads Registration sub-module layers in strict dependency order, enforces Roles Manager capability checks, dispatches nonce-verified POST actions, delegates data/helper computation to registration-data.php and registration-helpers.php, enqueues client scripts, and renders buffered pure views.
 * Compliance: Pure controller shell — zero HTML output at include time, buffered shortcode rendering, strict Data -> Helpers -> Actions -> Scripts -> Views orchestration, zero cross-shop global option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 6.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load Registration Sub-Modules in Strict Dependency Order (Data -> Helpers -> Actions -> Views -> Modals -> Scripts)
require_once __DIR__ . '/registration-data.php';
require_once __DIR__ . '/registration-helpers.php';
require_once __DIR__ . '/registration-actions.php';
require_once __DIR__ . '/registration-import.php';
require_once __DIR__ . '/registration-views.php';
require_once __DIR__ . '/registration-modals.php';
require_once __DIR__ . '/registration-scripts.php';
require_once __DIR__ . '/member-registration-data.php';
require_once __DIR__ . '/member-registration-helpers.php';
require_once __DIR__ . '/member-registration-actions.php';

if ( ! function_exists( 'sywat_render_registration_desk' ) ) {
    /**
     * Shortcode Handler: [sywat_register]
     * Orchestrates the staff Registration Desk portal by verifying capabilities,
     * fetching raw context via registration-data.php, scoping/ordering tournaments
     * via registration-helpers.php, dispatching nonce-verified POST actions,
     * computing post-action O(R) line capacity stats, enqueueing scripts, and
     * rendering buffered HTML via registration-views.php.
     *
     * @return string Buffered HTML output.
     */
    function sywat_render_registration_desk() {
        $can_register = function_exists( 'sywat_can_register_shooters' )
            ? sywat_can_register_shooters()
            : ( function_exists( 'sywat_can_access_desk' ) && sywat_can_access_desk() );

        if ( ! $can_register ) {
            return '<div class="sywat-alert sywat-alert-danger">Access denied. Registration intake access required.</div>';
        }

        $uid                    = get_current_user_id();
        $can_manage_tournaments = function_exists( 'sywat_can_manage_tournaments' ) && sywat_can_manage_tournaments();
        $can_manage_seasons     = function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons();
        $can_view_all_shops     = function_exists( 'sywat_can_view_all_shops' ) ? sywat_can_view_all_shops() : $can_manage_seasons;
        $can_access_desk        = function_exists( 'sywat_can_access_desk' ) && sywat_can_access_desk();
        $can_edit_scores        = function_exists( 'sywat_can_edit_scores' ) && sywat_can_edit_scores();

        // 1. Fetch Raw Context from Data Layer
        $raw_context = function_exists( 'sywat_registration_get_raw_desk_context' )
            ? sywat_registration_get_raw_desk_context( $uid )
            : array();

        $all_shops        = isset( $raw_context['all_shops'] ) && is_array( $raw_context['all_shops'] ) ? $raw_context['all_shops'] : array();
        $user_shop_id     = isset( $raw_context['user_shop_id'] ) ? (string) $raw_context['user_shop_id'] : '';
        $tournaments      = isset( $raw_context['tournaments'] ) && is_array( $raw_context['tournaments'] ) ? $raw_context['tournaments'] : array();
        $seasons          = isset( $raw_context['seasons'] ) && is_array( $raw_context['seasons'] ) ? $raw_context['seasons'] : array();
        $saved_user_tourn = isset( $raw_context['saved_user_tourn'] ) ? (string) $raw_context['saved_user_tourn'] : '';

        // Unslash GET/POST tournament names so apostrophes (e.g., "Buck & Doe's - 1") match exact keys
        $requested_tourn = '';
        if ( isset( $_REQUEST['selected_tournament'] ) ) {
            $requested_tourn = sanitize_text_field( wp_unslash( $_REQUEST['selected_tournament'] ) );
        } elseif ( isset( $_REQUEST['waitlist_tournament'] ) ) {
            $requested_tourn = sanitize_text_field( wp_unslash( $_REQUEST['waitlist_tournament'] ) );
        } elseif ( isset( $_GET['view_tournament'] ) ) {
            $requested_tourn = sanitize_text_field( wp_unslash( $_GET['view_tournament'] ) );
        }

        // 2. Scope & Order Tournaments via Pure Helper Layer
        $scoped_tournaments = function_exists( 'sywat_registration_scope_tournaments' )
            ? sywat_registration_scope_tournaments( $tournaments, $all_shops, $user_shop_id, $requested_tourn, $can_view_all_shops )
            : array();

        $dropdown_data = function_exists( 'sywat_registration_build_tournament_dropdown' )
            ? sywat_registration_build_tournament_dropdown(
                $scoped_tournaments,
                $requested_tourn,
                $user_shop_id,
                $all_shops,
                $seasons,
                $saved_user_tourn
            )
            : array(
                'ordered'  => array(),
                'selected' => '',
            );

        $ordered_tournaments = isset( $dropdown_data['ordered'] ) && is_array( $dropdown_data['ordered'] ) ? $dropdown_data['ordered'] : array();
        $selected_tournament = isset( $dropdown_data['selected'] ) ? (string) $dropdown_data['selected'] : '';

        // Persist per-user sticky tournament preference only when changed
        if ( $uid > 0 && $selected_tournament !== '' && function_exists( 'sywat_registration_persist_selected_tournament' ) ) {
            sywat_registration_persist_selected_tournament( $uid, $selected_tournament, $saved_user_tourn );
        }

        $available_lines = ( $selected_tournament !== '' && isset( $tournaments[ $selected_tournament ] ) && function_exists( 'sywat_get_tournament_lines' ) )
            ? sywat_get_tournament_lines( $tournaments[ $selected_tournament ] )
            : array();

        $active_t_slug = sanitize_title( $selected_tournament );

        // 3. Fetch Active Tournament Registrations Strictly for Verified Scoped Tournament
        $registrations = array();
        if ( $active_t_slug !== '' && isset( $scoped_tournaments[ $selected_tournament ] ) && function_exists( 'sywat_registration_get_tournament_records_raw' ) ) {
            $registrations = sywat_registration_get_tournament_records_raw( $selected_tournament );
        }

        // 4. Process Nonce-Verified POST Actions
        $notice                 = '';
        $import_modal_auto_open = false;

        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['sywat_action'] ) ) {
            $nonce_val      = isset( $_POST['sywat_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ) : '';
            $is_valid_nonce = ! empty( $nonce_val ) && wp_verify_nonce( $nonce_val, 'sywat_desk_action' );
            if ( $is_valid_nonce ) {
                $action = sanitize_text_field( wp_unslash( $_POST['sywat_action'] ) );
                if ( function_exists( 'sywat_waitlist_is_supported_action' ) && sywat_waitlist_is_supported_action( $action ) && function_exists( 'sywat_waitlist_dispatch_post_action' ) ) {
                    $notice = sywat_waitlist_dispatch_post_action( $tournaments, $registrations );
                } elseif ( $action === 'register_shooter' && function_exists( 'sywat_handle_register_shooter' ) ) {
                    $notice = sywat_handle_register_shooter( $tournaments, $registrations );
                } elseif ( $action === 'import_shooters' && function_exists( 'sywat_handle_import_shooters' ) ) {
                    $import_tourn    = isset( $_POST['selected_tournament'] ) ? sanitize_text_field( wp_unslash( $_POST['selected_tournament'] ) ) : $selected_tournament;
                    $target_line_idx = isset( $_POST['target_line_idx'] ) ? sanitize_text_field( wp_unslash( $_POST['target_line_idx'] ) ) : '0';
                    $notice          = sywat_handle_import_shooters( $import_tourn, $target_line_idx, $tournaments, $registrations );
                    if ( strpos( $notice, 'sywat-alert-danger' ) !== false ) {
                        $import_modal_auto_open = true;
                    }
                } elseif ( $action === 'purge_line' ) {
                    if ( ! function_exists( 'sywat_handle_purge_line' ) && defined( 'SYWAT_PLUGIN_DIR' ) && file_exists( SYWAT_PLUGIN_DIR . 'includes/roster/class-sywat-roster.php' ) ) {
                        require_once SYWAT_PLUGIN_DIR . 'includes/roster/class-sywat-roster.php';
                    }
                    if ( function_exists( 'sywat_handle_purge_line' ) ) {
                        $notice = sywat_handle_purge_line( $tournaments, $registrations );
                    }
                }
            } else {
                $notice = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Security token expired. Please refresh and try again.</div>';
            }
        }

        // 5. Compute Post-Action O(R) Line Capacity & Waitlist Metrics via Pure Helper Layer
        $closed_lines_raw = ( $active_t_slug !== '' && function_exists( 'sywat_registration_get_closed_lines_raw' ) )
            ? sywat_registration_get_closed_lines_raw( $active_t_slug )
            : array();

        $line_stats = function_exists( 'sywat_registration_compute_line_stats' )
            ? sywat_registration_compute_line_stats( $available_lines, $registrations, $selected_tournament, $closed_lines_raw )
            : array();

        // 6. Enqueue Client Scripts & Localize Data
        if ( function_exists( 'sywat_render_registration_scripts' ) ) {
            sywat_render_registration_scripts( $selected_tournament );
        }

        $tab_query_args     = ( $selected_tournament !== '' ) ? array( 'selected_tournament' => rawurlencode( $selected_tournament ) ) : array();
        $has_active_tourn   = ( $selected_tournament !== '' && isset( $tournaments[ $selected_tournament ] ) );
        $register_clean_url = function_exists( 'sywat_page_url' )
            ? add_query_arg( $tab_query_args, sywat_page_url( 'register' ) )
            : '';

        // 7. Render Pure View Payload
        ob_start();
        if ( function_exists( 'sywat_render_registration_desk_view' ) ) {
            sywat_render_registration_desk_view(
                array(
                    'notice'                 => $notice,
                    'can_manage_tournaments' => $can_manage_tournaments,
                    'can_manage_seasons'     => $can_manage_seasons,
                    'can_access_desk'        => $can_access_desk,
                    'can_edit_scores'        => $can_edit_scores,
                    'ordered_tournaments'    => $ordered_tournaments,
                    'selected_tournament'    => $selected_tournament,
                    'tournaments'            => $tournaments,
                    'available_lines'        => $available_lines,
                    'registrations'          => $registrations,
                    'line_stats'             => $line_stats,
                    'import_modal_auto_open' => $import_modal_auto_open,
                    'has_active_tourn'       => $has_active_tourn,
                    'tab_query_args'         => $tab_query_args,
                    'register_clean_url'     => $register_clean_url,
                )
            );
        }
        return ob_get_clean();
    }
}

if ( ! shortcode_exists( 'sywat_register' ) ) {
    add_shortcode( 'sywat_register', 'sywat_render_registration_desk' );
}

if ( ! function_exists( 'sywat_render_member_registration_portal' ) ) {
    /**
     * Shortcode Handler: [sywat_member_register]
     * Orchestrates the public Member Online Registration portal by delegating POST handling
     * to member-registration-actions.php, data fetching to member-registration-data.php,
     * payload assembly to member-registration-helpers.php, and markup to view-member-registration.php.
     *
     * @return string Buffered HTML output.
     */
    function sywat_render_member_registration_portal() {
        $is_logged_in = is_user_logged_in();
        $user_id      = $is_logged_in ? get_current_user_id() : 0;

        $member_reg_url = function_exists( 'sywat_page_url' ) ? sywat_page_url( 'member_register' ) : '';
        $schedule_url   = function_exists( 'sywat_page_url' ) ? sywat_page_url( 'schedule' ) : '';
        $profile_url    = function_exists( 'sywat_page_url' )
            ? add_query_arg( array( 'tab' => 'members', 'subtab' => 'profile' ), sywat_page_url( 'member_directory' ) )
            : '';

        $requested_tourn = '';
        if ( isset( $_POST['tournament_name'] ) && $_POST['tournament_name'] !== '' ) {
            $requested_tourn = sanitize_text_field( wp_unslash( $_POST['tournament_name'] ) );
        } elseif ( isset( $_GET['tournament'] ) && $_GET['tournament'] !== '' ) {
            $requested_tourn = sanitize_text_field( wp_unslash( $_GET['tournament'] ) );
        }

        $return_target = ( $requested_tourn !== '' && $member_reg_url !== '' )
            ? add_query_arg( 'tournament', rawurlencode( $requested_tourn ), $member_reg_url )
            : $member_reg_url;

        $login_url = function_exists( 'sywat_page_url' )
            ? add_query_arg( 'redirect_to', rawurlencode( $return_target ), sywat_page_url( 'login' ) )
            : wp_login_url( $return_target );

        // Process POST submission prior to fetching updated line occupancy & household statuses
        $submission_result = null;
        if ( $is_logged_in && $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['sywat_member_reg_submit'] ) ) {
            if ( function_exists( 'sywat_member_reg_handle_submission' ) ) {
                $submission_result = sywat_member_reg_handle_submission( $user_id );
            }
        }

        // Fetch raw datasets from Data Layer
        $raw_open_tournaments = function_exists( 'sywat_member_reg_get_open_tournaments_data' )
            ? sywat_member_reg_get_open_tournaments_data()
            : array();

        $formatted_open      = function_exists( 'sywat_member_reg_format_open_tournaments' )
            ? sywat_member_reg_format_open_tournaments( $raw_open_tournaments )
            : $raw_open_tournaments;
        $selected_tournament = function_exists( 'sywat_member_reg_resolve_selected_tournament' )
            ? sywat_member_reg_resolve_selected_tournament( $formatted_open, $requested_tourn )
            : '';

        $registrations = ( $is_logged_in && $selected_tournament !== '' && function_exists( 'sywat_member_reg_get_tournament_registrations' ) )
            ? sywat_member_reg_get_tournament_registrations( $selected_tournament )
            : array();

        $raw_household = ( $is_logged_in && function_exists( 'sywat_member_reg_get_household_raw_data' ) )
            ? sywat_member_reg_get_household_raw_data( $user_id )
            : array();

        $raw_divisions = function_exists( 'sywat_member_reg_get_division_records_raw' )
            ? sywat_member_reg_get_division_records_raw()
            : array();

        // Assemble presentation view payload via Helper Layer
        $view_data = function_exists( 'sywat_member_reg_build_view_data' )
            ? sywat_member_reg_build_view_data( array(
                'is_logged_in'         => $is_logged_in,
                'user_id'              => $user_id,
                'login_url'            => $login_url,
                'schedule_url'         => $schedule_url,
                'profile_url'          => $profile_url,
                'member_reg_url'       => $member_reg_url,
                'requested_tourn'      => $requested_tourn,
                'raw_open_tournaments' => $raw_open_tournaments,
                'registrations'        => $registrations,
                'raw_household'        => $raw_household,
                'raw_divisions'        => $raw_divisions,
                'submission_result'    => $submission_result,
            ) )
            : array();

        ob_start();
        $view_path = __DIR__ . '/views/view-member-registration.php';
        if ( file_exists( $view_path ) ) {
            include $view_path;
        }
        return ob_get_clean();
    }
}

if ( ! shortcode_exists( 'sywat_member_register' ) ) {
    add_shortcode( 'sywat_member_register', 'sywat_render_member_registration_portal' );
}
