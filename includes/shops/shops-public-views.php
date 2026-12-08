<?php
/**
 * Sub-Module: Public Archery Shops & Clubs Directory Controller
 * Path: includes/shops/shops-public-views.php
 * Description: Orchestrates the [sywat_public_shops] shortcode, resolves shop directory data, district options, and role-aware management CTA routing (Manage Locations for statewide admins/board; Edit My Shop for assigned shop managers), enforces no-cache headers, and delegates pure HTML rendering to views/view-shop-public.php.
 * Compliance: Pure controller/orchestrator layer — zero HTML echo at file-include time, zero duplicate script enqueues (handled by class-sywat-shops.php), internal URLs via sywat_page_url(), omitted closing PHP tag.
 * Author: SYWAT Archery / TFAA
 * Version: 1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Render Public Read-Only Directory Layout with role-aware management CTA.
 *
 * @return string Rendered directory HTML.
 */
if ( ! function_exists( 'sywat_render_public_shops_directory' ) ) {
    function sywat_render_public_shops_directory() {
        $page_url = function_exists( 'sywat_page_url' )
            ? sywat_page_url( 'shops_public' )
            : strtok( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', '?' );

        $all_shops   = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
        $type_filter = isset( $_GET['type'] ) ? sanitize_text_field( wp_unslash( $_GET['type'] ) ) : 'all';
        if ( ! in_array( $type_filter, array( 'all', 'pro_shop', 'club' ), true ) ) {
            $type_filter = 'all';
        }

        $districts = array(
            'District 1' => 'District 1 (West TX / Panhandle)',
            'District 2' => 'District 2 (Vacant)',
            'District 3' => 'District 3 (Southeast TX)',
            'District 4' => 'District 4 (South TX)',
            'District 5' => 'District 5 (DFW Area)',
            'District 6' => 'District 6 (Central TX)',
            'District 7' => 'District 7 (East TX / LA)',
        );

        // Resolve role-aware management CTA for logged-in shop owners and statewide admins
        $manage_cta_url   = '';
        $manage_cta_label = '';
        $manage_cta_class = '';

        if ( is_user_logged_in() && function_exists( 'sywat_page_url' ) ) {
            $can_manage_seasons = function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons();
            $can_manage_shops   = function_exists( 'sywat_can_manage_shops' ) && sywat_can_manage_shops();
            $is_admin           = current_user_can( 'administrator' );
            $user_shop_id       = function_exists( 'sywat_get_current_user_shop_id' ) ? sywat_get_current_user_shop_id() : '';
            $manage_shops_url   = sywat_page_url( 'manage_shops' );

            if ( ! empty( $manage_shops_url ) ) {
                if ( $can_manage_seasons || $is_admin ) {
                    $manage_cta_url   = add_query_arg( 'type', $type_filter, $manage_shops_url );
                    $manage_cta_label = 'Manage Locations';
                    $manage_cta_class = 'sywat-btn sywat-btn-primary sywat-btn-icon-edit';
                } elseif ( $can_manage_shops && $user_shop_id !== '' && isset( $all_shops[ $user_shop_id ] ) ) {
                    $manage_cta_url   = add_query_arg(
                        array(
                            'edit_shop' => $user_shop_id,
                            'type'      => $type_filter,
                        ),
                        $manage_shops_url
                    );
                    $manage_cta_label = 'Edit My Shop';
                    $manage_cta_class = 'sywat-btn sywat-btn-success sywat-btn-icon-edit';
                }
            }
        }

        ob_start();
        include __DIR__ . '/views/view-shop-public.php';
        return ob_get_clean();
    }
}

/**
 * Shortcode Handler: [sywat_public_shops]
 *
 * @return string Rendered public shops directory HTML.
 */
if ( ! function_exists( 'sywat_public_shops_shortcode' ) ) {
    function sywat_public_shops_shortcode() {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();
        return sywat_render_public_shops_directory();
    }
    add_shortcode( 'sywat_public_shops', 'sywat_public_shops_shortcode' );
}
