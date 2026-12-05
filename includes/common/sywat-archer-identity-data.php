<?php
/**
 * Shared Common Data Layer: Unified Archer Identity Cache Reader
 * Path: includes/common/sywat-archer-identity-data.php
 * Description: Pure read-only data access layer supplying cached TFAA Standings (sywat_tfaa_cache) and Shop Registration History (sywat_history_profiles_cache) datasets to includes/common/sywat-archer-identity-helpers.php so the identity helper layer remains 100% free of direct option and transient lookups.
 * Compliance: Pure data layer — zero HTML echo, zero POST mutations, zero direct SQL queries, zero output at include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Retrieve the cached TFAA Standings shooter dataset from wp_options.
 *
 * @return array Cached TFAA standings payload, or empty array when unavailable.
 */
if ( ! function_exists( 'sywat_identity_get_tfaa_standings_cache' ) ) {
    function sywat_identity_get_tfaa_standings_cache() {
        $cache = get_option( 'sywat_tfaa_cache', array() );
        return is_array( $cache ) ? $cache : array();
    }
}

/**
 * Retrieve the 15-minute transient cache of active Shop Registration History profiles.
 *
 * @return array Cached shop registration history payload, or empty array when expired/unavailable.
 */
if ( ! function_exists( 'sywat_identity_get_shop_history_cache' ) ) {
    function sywat_identity_get_shop_history_cache() {
        $cache = get_transient( 'sywat_history_profiles_cache' );
        return is_array( $cache ) ? $cache : array();
    }
}
