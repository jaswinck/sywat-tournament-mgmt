<?php
/**
 * Module: Check-In Desk Portal Controller
 * Path: includes/checkin/class-sywat-checkin.php
 * Description: Main entry point and shortcode definition for the Check-In Desk portal ([sywat_desk]), enforcing login, Roles Manager checkin_archers capability (sywat_can_access_desk()), and no-cache headers, lazy-loading checkin-install.php strictly when sywat_desk_migrations_v1_done is not yet set, orchestrating raw data retrieval (checkin-data.php), pure presentation/payload formatting (checkin-helpers.php), synchronous POST handlers (checkin-actions.php), authenticated admin-ajax.php JSON endpoints (checkin-ajax.php), skipping redundant state reloads on non-mutating modal open/cancel POSTs, and enqueueing the modular Check-In JS stack (sywat-checkin-matcher-js -> sywat-checkin-rules-js -> sywat-checkin-js -> sywat-checkin-ajax-js) with namespaced window.SYWAT.checkinConfig alongside legacy localized datasets.
 * Compliance: Pure controller shell — zero HTML echo at include time, strict flag-gated install lazy-loading, SYWAT_PLUGIN_URL & filemtime() / SYWAT_PLUGIN_VERSION asset versioning, footer-loaded vanilla JS without jQuery, no-cache enforcement, omitted closing PHP tag.
 * Shortcode: [sywat_desk]
 * Author: SYWAT Archery
 * Version: 7.7.1
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load Check-In Desk Runtime Sub-Modules (checkin-install.php is lazy-loaded strictly when migration flag is pending)
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-data.php';
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-helpers.php';
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-actions.php';
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-ajax.php';
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-views.php';
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-modals.php';

if ( ! shortcode_exists( 'sywat_desk' ) ) {
    add_shortcode( 'sywat_desk', 'render_sywat_desk_app' );
}

/**
 * Shortcode handler rendering the Check-In Desk Portal.
 *
 * @return string Rendered HTML markup output.
 */
if ( ! function_exists( 'render_sywat_desk_app' ) ) {
    function render_sywat_desk_app() {
        // Central Login & Permissions Check
        if ( ! is_user_logged_in() || ( function_exists( 'sywat_can_access_desk' ) && ! sywat_can_access_desk() ) ) {
            return '<div class="sywat-wrap sywat-card-sm"><div class="sywat-alert sywat-alert-danger">Access denied. Management or staff access required.</div></div>';
        }

        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();

        ob_start();

        // 1. Lazy-load and execute one-time legacy migrations ONLY when schema flag indicates migration is pending
        $posted_action = isset( $_POST['sywat_action'] ) ? sanitize_text_field( wp_unslash( $_POST['sywat_action'] ) ) : '';
        if ( $posted_action === '' && get_option( 'sywat_desk_migrations_v1_done', '' ) !== '1' ) {
            $install_file = SYWAT_PLUGIN_DIR . 'includes/checkin/checkin-install.php';
            if ( ! function_exists( 'sywat_desk_run_migrations' ) && file_exists( $install_file ) ) {
                require_once $install_file;
            }
            if ( function_exists( 'sywat_desk_run_migrations' ) ) {
                sywat_desk_run_migrations();
            }
        }

        // 2. Fetch Raw Data State & Prepare Presentation Payloads
        $data = sywat_desk_get_data();
        if ( function_exists( 'sywat_desk_prepare_presentation_data' ) ) {
            sywat_desk_prepare_presentation_data( $data );
        }

        // 3. Process Form Actions
        $action_notice = sywat_desk_handle_actions( $data );

        // Re-fetch dataset only when a mutating action was submitted (skip modal open & cancel POSTs)
        if ( $posted_action !== '' && $posted_action !== 'cancel' ) {
            $data = sywat_desk_get_data();
            if ( function_exists( 'sywat_desk_prepare_presentation_data' ) ) {
                sywat_desk_prepare_presentation_data( $data );
            }
        }

        // 4. Enqueue External JS & Localize Data State
        sywat_desk_enqueue_scripts( $data );

        // 5. Render Interface
        echo '<div class="sywat-wrap">';
        echo $action_notice;
        sywat_desk_render_family_banner( $data['added_family_prompt'] );
        sywat_desk_render_filter_bar( $data );
        sywat_desk_render_capacity_tracker( $data );
        sywat_desk_render_archers_table( $data );
        echo '</div>';

        // 6. Render Modals
        sywat_desk_render_modals( $data );

        return ob_get_clean();
    }
}

/**
 * Enqueues the modular Check-In Desk JS stack (matcher -> rules -> coordinator -> ajax)
 * and injects localized JSON datasets using Member Directory records, 18-month historical TFAA results,
 * database-configured shooting styles & age divisions, active tournament pricing/promoter rules,
 * and AJAX endpoint configuration.
 *
 * @param array $data Aggregated state dataset.
 * @return void
 */
if ( ! function_exists( 'sywat_desk_enqueue_scripts' ) ) {
    function sywat_desk_enqueue_scripts( $data ) {
        // Ensure shared Shooting Styles & Division Rule controller is enqueued first
        if ( function_exists( 'sywat_enqueue_shooting_styles_scripts' ) ) {
            sywat_enqueue_shooting_styles_scripts();
        }

        // Fetch 18-month rolling window historical shooters
        $js_tfaa_desk_data = function_exists( 'sywat_get_historical_shooters' )
            ? sywat_get_historical_shooters()
            : array();

        // Fetch bulk scalar Member Directory records (cached transient, zero WP_User hydration)
        $bulk_members        = function_exists( 'sywat_get_bulk_member_directory_records' )
            ? sywat_get_bulk_member_directory_records()
            : array();
        $js_member_desk_data = array();

        if ( is_array( $bulk_members ) && ! empty( $bulk_members ) ) {
            $event_date   = ( isset( $data['selected_tournament_data'] ) && is_array( $data['selected_tournament_data'] ) && ! empty( $data['selected_tournament_data']['start_date'] ) )
                ? trim( (string) $data['selected_tournament_data']['start_date'] )
                : '';
            $comp_date    = $event_date !== '' ? $event_date : null;
            $has_dob_div  = function_exists( 'sywat_get_eligible_age_division' );
            $has_norm_div = function_exists( 'sywat_shooting_styles_normalize_division' );

            foreach ( $bulk_members as $m ) {
                if ( ! is_array( $m ) || empty( $m['display_name'] ) ) {
                    continue;
                }
                $m_name = trim( preg_replace( '/[[:space:]]+/', ' ', (string) $m['display_name'] ) );
                if ( $m_name === '' ) {
                    continue;
                }

                $m_gender = '';
                if ( ! empty( $m['gender'] ) && strtolower( (string) $m['gender'] ) !== 'unassigned' ) {
                    $g_raw    = strtolower( trim( (string) $m['gender'] ) );
                    $m_gender = ( strpos( $g_raw, 'f' ) === 0 ) ? 'Female' : ( ( strpos( $g_raw, 'm' ) === 0 ) ? 'Male' : '' );
                }

                $m_div = '';
                if ( ! empty( $m['dob'] ) && $has_dob_div ) {
                    $raw_div = sywat_get_eligible_age_division( $m['dob'], $comp_date );
                    $m_div   = $has_norm_div ? sywat_shooting_styles_normalize_division( $raw_div ) : $raw_div;
                }

                $js_member_desk_data[] = array(
                    'name'      => $m_name,
                    'full_name' => $m_name,
                    'division'  => $m_div,
                    'gender'    => $m_gender,
                    'style'     => '',
                    'phone'     => isset( $m['phone'] ) ? trim( (string) $m['phone'] ) : '',
                    'source'    => 'member_db',
                );
            }
        }

        $fallback_ver = defined( 'SYWAT_PLUGIN_VERSION' ) ? SYWAT_PLUGIN_VERSION : '1.0.0';
        $base_deps    = ( wp_script_is( 'sywat-shooting-styles-js', 'registered' ) || wp_script_is( 'sywat-shooting-styles-js', 'enqueued' ) )
            ? array( 'sywat-shooting-styles-js' )
            : array();

        // 1. Enqueue Check-In Matcher Sub-Module
        $matcher_handle = 'sywat-checkin-matcher-js';
        $matcher_file   = SYWAT_PLUGIN_DIR . 'assets/js/sywat-checkin-matcher.js';
        $matcher_ver    = file_exists( $matcher_file ) ? (string) filemtime( $matcher_file ) : $fallback_ver;

        wp_enqueue_script( $matcher_handle, SYWAT_PLUGIN_URL . 'assets/js/sywat-checkin-matcher.js', $base_deps, $matcher_ver, true );

        $divisions_meta   = isset( $data['divisions_meta'] ) && is_array( $data['divisions_meta'] ) ? $data['divisions_meta'] : array();
        $history_profiles = isset( $data['history_profiles'] ) && is_array( $data['history_profiles'] ) ? $data['history_profiles'] : array();
        $families_by_line = isset( $data['existing_families_by_line'] ) && is_array( $data['existing_families_by_line'] ) ? $data['existing_families_by_line'] : array();
        $tfaa_list        = array_values( $js_tfaa_desk_data );
        $pricing_bundle   = array(
            'tournamentName' => isset( $data['selected_tournament'] ) ? $data['selected_tournament'] : '',
            'defaultProfile' => isset( $data['default_pricing_profile'] ) ? $data['default_pricing_profile'] : 'indoor',
            'isMultiRound'   => ! empty( $data['is_multi_round'] ),
            'profiles'       => isset( $data['pricing_profiles'] ) && is_array( $data['pricing_profiles'] ) ? $data['pricing_profiles'] : array(),
            'promoRules'     => isset( $data['promo_rules'] ) && is_array( $data['promo_rules'] ) ? $data['promo_rules'] : array(),
        );

        $checkin_config = array(
            'history'                => $history_profiles,
            'members'                => $js_member_desk_data,
            'tfaaShooters'           => $tfaa_list,
            'existingFamiliesByLine' => $families_by_line,
            'divisions'              => $divisions_meta,
            'pricing'                => $pricing_bundle,
        );

        $inline_js = 'window.SYWAT = window.SYWAT || {}; ' .
                     'window.SYWAT.checkinConfig = ' . wp_json_encode( $checkin_config ) . '; ' .
                     'window.sywatHistory = window.SYWAT.checkinConfig.history; ' .
                     'window.sywatDeskMembers = window.SYWAT.checkinConfig.members; ' .
                     'window.sywatDeskTfaaShooters = window.SYWAT.checkinConfig.tfaaShooters; ' .
                     'window.existingFamiliesByLine = window.SYWAT.checkinConfig.existingFamiliesByLine; ' .
                     'window.sywatDeskDivisions = window.SYWAT.checkinConfig.divisions; ' .
                     'window.sywatDeskPricing = window.SYWAT.checkinConfig.pricing;';

        wp_add_inline_script( $matcher_handle, $inline_js, 'before' );

        // 2. Enqueue Check-In Pricing, Balance & Style Rules Sub-Module
        $rules_handle = 'sywat-checkin-rules-js';
        $rules_file   = SYWAT_PLUGIN_DIR . 'assets/js/sywat-checkin-rules.js';
        $rules_ver    = file_exists( $rules_file ) ? (string) filemtime( $rules_file ) : $fallback_ver;
        $rules_deps   = array_merge( $base_deps, array( $matcher_handle ) );

        wp_enqueue_script( $rules_handle, SYWAT_PLUGIN_URL . 'assets/js/sywat-checkin-rules.js', $rules_deps, $rules_ver, true );

        // 3. Enqueue Check-In Desk Modal, Filter & Event Coordinator
        $coord_handle = 'sywat-checkin-js';
        $coord_file   = SYWAT_PLUGIN_DIR . 'assets/js/sywat-checkin.js';
        $coord_ver    = file_exists( $coord_file ) ? (string) filemtime( $coord_file ) : $fallback_ver;
        $coord_deps   = array_merge( $base_deps, array( $matcher_handle, $rules_handle ) );

        wp_enqueue_script( $coord_handle, SYWAT_PLUGIN_URL . 'assets/js/sywat-checkin.js', $coord_deps, $coord_ver, true );

        // 4. Enqueue Zero-Reload AJAX Check-In & Undo Check-In Client Controller
        $ajax_handle  = 'sywat-checkin-ajax-js';
        $ajax_js_file = SYWAT_PLUGIN_DIR . 'assets/js/sywat-checkin-ajax.js';
        $ajax_version = file_exists( $ajax_js_file ) ? (string) filemtime( $ajax_js_file ) : $fallback_ver;

        wp_enqueue_script( $ajax_handle, SYWAT_PLUGIN_URL . 'assets/js/sywat-checkin-ajax.js', array( $coord_handle ), $ajax_version, true );

        $ajax_config = array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'sywat_desk_action' ),
        );

        $ajax_inline = 'window.SYWAT = window.SYWAT || {}; ' .
                       'window.SYWAT.checkinAjaxConfig = ' . wp_json_encode( $ajax_config ) . '; ' .
                       'window.sywatDeskAjax = window.SYWAT.checkinAjaxConfig;';

        wp_add_inline_script( $ajax_handle, $ajax_inline, 'before' );
    }
}
