<?php
/**
 * Sub-Module: Registration Engine Data Layer
 * Path: includes/registration/registration-data.php
 * Description: Pure runtime data-access layer for the staff Registration Desk ([sywat_register]). Handles shops, tournaments, seasons, per-user sticky tournament selection, closed-line flags, and InnoDB/legacy registration record reads without emitting HTML or touching global cross-shop state.
 * Compliance: Pure data layer — zero HTML output, zero pure view/dropdown/stat helpers, zero dbDelta() install routines, zero cross-shop global sywat_current_tournament reads/writes, shop-scoped InnoDB queries, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_registration_get_raw_desk_context' ) ) {
    /**
     * Fetch raw shops, tournaments, seasons, and per-user sticky tournament metadata
     * for the staff Registration Desk.
     *
     * @param int $user_id Optional WordPress user ID (defaults to current user).
     * @return array{
     *     all_shops: array,
     *     user_shop_id: string,
     *     tournaments: array,
     *     seasons: array,
     *     saved_user_tourn: string
     * }
     */
    function sywat_registration_get_raw_desk_context( $user_id = 0 ) {
        $uid = intval( $user_id );
        if ( $uid <= 0 ) {
            $uid = get_current_user_id();
        }

        $all_shops = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
        if ( ! is_array( $all_shops ) ) {
            $all_shops = array();
        }

        $user_shop_id = function_exists( 'sywat_get_current_user_shop_id' )
            ? (string) sywat_get_current_user_shop_id()
            : '';
        if ( $user_shop_id !== '' && function_exists( 'sywat_resolve_canonical_shop_id' ) ) {
            $user_shop_id = (string) sywat_resolve_canonical_shop_id( $user_shop_id, $all_shops );
        }

        $tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $tournaments ) ) {
            $tournaments = array();
        }

        $seasons = function_exists( 'sywat_get_seasons' )
            ? sywat_get_seasons()
            : get_option( 'sywat_seasons_list', array() );
        if ( ! is_array( $seasons ) ) {
            $seasons = array();
        }

        $saved_user_tourn = ( $uid > 0 )
            ? trim( (string) get_user_meta( $uid, 'sywat_desk_selected_tournament', true ) )
            : '';

        return array(
            'all_shops'        => $all_shops,
            'user_shop_id'     => $user_shop_id,
            'tournaments'      => $tournaments,
            'seasons'          => $seasons,
            'saved_user_tourn' => $saved_user_tourn,
        );
    }
}

if ( ! function_exists( 'sywat_registration_persist_selected_tournament' ) ) {
    /**
     * Persist the user's selected tournament to per-user meta only when changed,
     * preserving multi-shop isolation (never mutating global site options).
     *
     * @param int         $user_id            WordPress user ID.
     * @param string      $selected_tournament Selected tournament name.
     * @param string|null $prev_saved_tourn   Optional previously read meta value to skip redundant writes.
     * @return void
     */
    function sywat_registration_persist_selected_tournament( $user_id, $selected_tournament, $prev_saved_tourn = null ) {
        $uid   = intval( $user_id );
        $tourn = trim( (string) $selected_tournament );
        if ( $uid <= 0 || $tourn === '' ) {
            return;
        }

        $previous = ( null === $prev_saved_tourn )
            ? trim( (string) get_user_meta( $uid, 'sywat_desk_selected_tournament', true ) )
            : trim( (string) $prev_saved_tourn );

        if ( $previous !== $tourn ) {
            update_user_meta( $uid, 'sywat_desk_selected_tournament', $tourn );
        }
    }
}

if ( ! function_exists( 'sywat_registration_get_tournament_records_raw' ) ) {
    /**
     * Fetch active (non-historical) registration records for a single tournament
     * from the indexed InnoDB store, with legacy wp_options fallback only when unavailable.
     *
     * @param string $tournament_name Verified scoped tournament name.
     * @return array<int, array>
     */
    function sywat_registration_get_tournament_records_raw( $tournament_name ) {
        $t_name = trim( (string) $tournament_name );
        if ( $t_name === '' ) {
            return array();
        }

        if ( function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
            $records = sywat_reg_store_get_tournament_records(
                $t_name,
                array(
                    'exclude_historical' => true,
                )
            );
            return is_array( $records ) ? $records : array();
        }

        $t_slug = sanitize_title( $t_name );
        if ( $t_slug === '' ) {
            return array();
        }

        global $wpdb;
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( 'sywat_t_' . $t_slug . '_' ) . '%'
            )
        );

        $registrations = array();
        if ( ! empty( $rows ) ) {
            foreach ( $rows as $raw_val ) {
                $reg_data = maybe_unserialize( $raw_val );
                if ( is_array( $reg_data ) && isset( $reg_data['id'] ) ) {
                    $registrations[] = $reg_data;
                }
            }
        }

        return $registrations;
    }
}

if ( ! function_exists( 'sywat_registration_get_closed_lines_raw' ) ) {
    /**
     * Fetch raw closed-line identifiers for a tournament slug.
     *
     * @param string $tournament_slug Sanitized tournament slug.
     * @return array<int|string, mixed>
     */
    function sywat_registration_get_closed_lines_raw( $tournament_slug ) {
        $slug = sanitize_title( (string) $tournament_slug );
        if ( $slug === '' ) {
            return array();
        }

        $closed = get_option( 'sywat_closed_lines_' . $slug, array() );
        return is_array( $closed ) ? $closed : array();
    }
}
