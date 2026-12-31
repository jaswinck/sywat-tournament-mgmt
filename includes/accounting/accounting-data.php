<?php
/**
 * Sub-Module: Financial Accounting & Invoice Data Layer
 * Path: includes/accounting/accounting-data.php
 * Description: Pure runtime data-access layer for the Financial Accounting & Invoice Engine. Resolves the embedded Base64 Zelle QR code asset (from plugin assets, WordPress media attachment, or configured URL), fetches tournament invoice metadata (dates, tournament list, shop contact info), and fetches closed-line flags for printable roster views.
 * Compliance: Pure data layer — zero HTML output, zero financial calculation helpers, zero dbDelta() install routines, zero inline styles, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_get_zelle_qr_base64' ) ) {
    /**
     * Embed Zelle QR Code from plugin assets/images/zelle-qr-code.png (or configured
     * WordPress option/attachment) as a Base64 data URI for print/PDF reliability.
     *
     * @return string Base64 data URI or empty string if unavailable.
     */
    function sywat_get_zelle_qr_base64() {
        $plugin_root     = defined( 'SYWAT_PLUGIN_DIR' )
            ? trailingslashit( SYWAT_PLUGIN_DIR )
            : trailingslashit( dirname( dirname( __DIR__ ) ) );
        $plugin_img_path = $plugin_root . 'assets/images/zelle-qr-code.png';

        if ( file_exists( $plugin_img_path ) ) {
            $type = pathinfo( $plugin_img_path, PATHINFO_EXTENSION );
            $data = file_get_contents( $plugin_img_path );
            if ( $data !== false ) {
                return 'data:image/' . $type . ';base64,' . base64_encode( $data );
            }
        }

        $raw_qr = get_option( 'sywat_zelle_qr_url', '' );

        if ( is_numeric( $raw_qr ) ) {
            $file_path = get_attached_file( intval( $raw_qr ) );
            if ( $file_path && file_exists( $file_path ) ) {
                $type = pathinfo( $file_path, PATHINFO_EXTENSION );
                $data = file_get_contents( $file_path );
                if ( $data !== false ) {
                    return 'data:image/' . $type . ';base64,' . base64_encode( $data );
                }
            }
            $raw_qr = wp_get_attachment_url( intval( $raw_qr ) );
        }

        if ( filter_var( $raw_qr, FILTER_VALIDATE_URL ) ) {
            $response = wp_remote_get( $raw_qr, array( 'timeout' => 5 ) );
            if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
                $image_data   = wp_remote_retrieve_body( $response );
                $content_type = wp_remote_retrieve_header( $response, 'content-type' );
                if ( empty( $content_type ) ) {
                    $content_type = 'image/png';
                }
                return 'data:' . $content_type . ';base64,' . base64_encode( $image_data );
            }
        }

        return '';
    }
}

if ( ! function_exists( 'sywat_accounting_get_invoice_context' ) ) {
    /**
     * Fetch pre-hydrated tournament dates, tournament configuration, and host shop
     * contact metadata for the Invoice Modal.
     *
     * @param string $selected_tournament Tournament name.
     * @return array{
     *     tourn_dates_str: string,
     *     shop_id: string,
     *     shop_info: array,
     *     shop_name: string,
     *     shop_cont: string,
     *     shop_email: string,
     *     shop_phone: string
     * }
     */
    function sywat_accounting_get_invoice_context( $selected_tournament ) {
        $t_name          = trim( (string) $selected_tournament );
        $t_slug          = sanitize_title( $t_name );
        $t_dates         = ( $t_slug !== '' ) ? get_option( 'sywat_dates_' . $t_slug, '' ) : '';
        $tourn_dates_str = ! empty( $t_dates ) ? (string) $t_dates : $t_name;

        $tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $tournaments ) ) {
            $tournaments = array();
        }

        $all_shops = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
        if ( ! is_array( $all_shops ) ) {
            $all_shops = array();
        }

        $shop_id = 'shop_ccr';
        if ( isset( $tournaments[ $t_name ] ) ) {
            $t_data  = $tournaments[ $t_name ];
            $shop_id = function_exists( 'sywat_get_tournament_shop_id' )
                ? sywat_get_tournament_shop_id( $t_data, $t_name, $all_shops )
                : 'shop_ccr';
        }

        $shop_info  = isset( $all_shops[ $shop_id ] ) && is_array( $all_shops[ $shop_id ] ) ? $all_shops[ $shop_id ] : array();
        $shop_name  = ! empty( $shop_info['name'] ) ? (string) $shop_info['name'] : $t_name;
        $shop_cont  = ! empty( $shop_info['contact'] )
            ? (string) $shop_info['contact']
            : ( ! empty( $shop_info['contact_name'] ) ? (string) $shop_info['contact_name'] : '—' );
        $shop_email = ! empty( $shop_info['email'] )
            ? (string) $shop_info['email']
            : ( ! empty( $shop_info['contact_email'] ) ? (string) $shop_info['contact_email'] : '—' );
        $shop_phone = ! empty( $shop_info['phone'] )
            ? (string) $shop_info['phone']
            : ( ! empty( $shop_info['contact_phone'] ) ? (string) $shop_info['contact_phone'] : '—' );

        return array(
            'tourn_dates_str' => $tourn_dates_str,
            'shop_id'         => (string) $shop_id,
            'shop_info'       => $shop_info,
            'shop_name'       => $shop_name,
            'shop_cont'       => $shop_cont,
            'shop_email'      => $shop_email,
            'shop_phone'      => $shop_phone,
        );
    }
}

if ( ! function_exists( 'sywat_accounting_get_closed_lines' ) ) {
    /**
     * Fetch normalized closed-line identifiers for a tournament slug.
     *
     * @param string $tournament_name Tournament name.
     * @return array<int, string>
     */
    function sywat_accounting_get_closed_lines( $tournament_name ) {
        $active_t_slug = sanitize_title( (string) $tournament_name );
        if ( $active_t_slug === '' ) {
            return array();
        }

        $raw_closed = get_option( 'sywat_closed_lines_' . $active_t_slug, array() );
        return is_array( $raw_closed ) ? array_map( 'trim', array_map( 'strval', $raw_closed ) ) : array();
    }
}
