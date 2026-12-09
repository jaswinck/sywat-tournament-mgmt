<?php
/**
 * Sub-Module: Atomic Registration Store — Pure Helper Layer
 * Path: includes/reg-store/reg-store-helpers.php
 * Description: Pure, stateless in-memory normalizers, O(1) tournament metadata indexers, SQL tuple builders, and JSON row hydrators for the {$wpdb->prefix}sywat_registrations engine.
 * Compliance: Pure helper layer — zero $wpdb queries, zero get_option()/update_option() calls, zero user/post meta fetches, zero HTML/CSS/JS output, zero output at file-include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_reg_store_normalize_distance' ) ) {
    /**
     * Normalize a raw distance string to its canonical shooting-line capacity bucket ('Cub' or '20yd').
     *
     * @param string $dist_str Raw distance value.
     * @return string          'Cub' or '20yd'.
     */
    function sywat_reg_store_normalize_distance( $dist_str ) {
        $clean = strtolower( trim( (string) $dist_str ) );
        if ( $clean === 'cub' || strpos( $clean, '10' ) !== false || strpos( $clean, 'cub' ) !== false ) {
            return 'Cub';
        }
        return '20yd';
    }
}

if ( ! function_exists( 'sywat_reg_store_normalize_timestamp' ) ) {
    /**
     * Normalize a date or datetime string into 'Y-m-d H:i:s' format using fast character/digit checks
     * (zero regex compilation inside batch loops).
     *
     * @param string $raw_datetime Raw date ('YYYY-MM-DD') or datetime ('YYYY-MM-DD HH:MM:SS').
     * @param string $fallback_utc Optional pre-computed UTC 'Y-m-d H:i:s' fallback string.
     * @return string              Normalized 'Y-m-d H:i:s' timestamp.
     */
    function sywat_reg_store_normalize_timestamp( $raw_datetime, $fallback_utc = '' ) {
        $fallback = ( is_string( $fallback_utc ) && strlen( $fallback_utc ) === 19 )
            ? $fallback_utc
            : gmdate( 'Y-m-d H:i:s' );

        $clean = trim( (string) $raw_datetime );
        $len   = strlen( $clean );
        if ( $len < 10 ) {
            return $fallback;
        }

        if (
            $clean[4] !== '-' ||
            $clean[7] !== '-' ||
            ! ctype_digit( substr( $clean, 0, 4 ) ) ||
            ! ctype_digit( substr( $clean, 5, 2 ) ) ||
            ! ctype_digit( substr( $clean, 8, 2 ) )
        ) {
            return $fallback;
        }

        $date_part = substr( $clean, 0, 10 );
        if ( $len === 10 ) {
            return $date_part . ' 00:00:00';
        }

        if (
            $len >= 19 &&
            ( $clean[10] === ' ' || $clean[10] === 'T' ) &&
            $clean[13] === ':' &&
            $clean[16] === ':' &&
            ctype_digit( substr( $clean, 11, 2 ) ) &&
            ctype_digit( substr( $clean, 14, 2 ) ) &&
            ctype_digit( substr( $clean, 17, 2 ) )
        ) {
            return $date_part . ' ' . substr( $clean, 11, 8 );
        }

        return $date_part . ' 00:00:00';
    }
}

if ( ! function_exists( 'sywat_reg_store_build_tournament_index' ) ) {
    /**
     * Build an O(1) associative lookup index ('by_name' and 'by_slug') from a raw sywat_tournaments_list map.
     * Hoist once outside batch loops so per-archer shop_id and historical status lookups run in O(1) constant time.
     *
     * @param array $tournaments_map Raw sywat_tournaments_list array (or an already-built index).
     * @return array                 Associative map with 'by_name' and 'by_slug' keys.
     */
    function sywat_reg_store_build_tournament_index( $tournaments_map ) {
        if ( ! is_array( $tournaments_map ) || empty( $tournaments_map ) ) {
            return array(
                'by_name' => array(),
                'by_slug' => array(),
            );
        }

        if ( isset( $tournaments_map['by_name'], $tournaments_map['by_slug'] ) && is_array( $tournaments_map['by_name'] ) ) {
            return $tournaments_map;
        }

        $by_name = array();
        $by_slug = array();

        foreach ( $tournaments_map as $t_name => $t_data ) {
            $clean_name = trim( (string) $t_name );
            if ( $clean_name === '' || ! is_array( $t_data ) ) {
                continue;
            }

            $meta = array(
                'shop_id'       => ! empty( $t_data['shop_id'] ) ? sanitize_key( (string) $t_data['shop_id'] ) : '',
                'is_historical' => ! empty( $t_data['historical_import'] ) ? 1 : 0,
            );

            $norm_name             = strtolower( $clean_name );
            $by_name[ $norm_name ] = $meta;

            $t_slug = sanitize_title( $clean_name );
            if ( $t_slug !== '' ) {
                $by_slug[ $t_slug ] = $meta;
            }
        }

        return array(
            'by_name' => $by_name,
            'by_slug' => $by_slug,
        );
    }
}

if ( ! function_exists( 'sywat_reg_store_resolve_shop_id' ) ) {
    /**
     * Resolve the canonical host shop_id for a registration record in O(1) time without loops or DB calls.
     *
     * @param string $tourn_name       Tournament display name.
     * @param array  $reg              Registration record array.
     * @param array  $tournament_index Pre-built index from sywat_reg_store_build_tournament_index() (or raw map).
     * @return string                  Sanitized shop_id or empty string.
     */
    function sywat_reg_store_resolve_shop_id( $tourn_name, $reg = array(), $tournament_index = array() ) {
        if ( is_array( $reg ) && ! empty( $reg['shop_id'] ) ) {
            return sanitize_key( (string) $reg['shop_id'] );
        }

        $clean_name = trim( (string) $tourn_name );
        if ( $clean_name === '' || ! is_array( $tournament_index ) || empty( $tournament_index ) ) {
            return '';
        }

        if ( isset( $tournament_index['by_name'], $tournament_index['by_slug'] ) ) {
            $norm_name = strtolower( $clean_name );
            if ( isset( $tournament_index['by_name'][ $norm_name ]['shop_id'] ) ) {
                return (string) $tournament_index['by_name'][ $norm_name ]['shop_id'];
            }
            $t_slug = sanitize_title( $clean_name );
            if ( $t_slug !== '' && isset( $tournament_index['by_slug'][ $t_slug ]['shop_id'] ) ) {
                return (string) $tournament_index['by_slug'][ $t_slug ]['shop_id'];
            }
            return '';
        }

        if ( isset( $tournament_index[ $clean_name ] ) && is_array( $tournament_index[ $clean_name ] ) && ! empty( $tournament_index[ $clean_name ]['shop_id'] ) ) {
            return sanitize_key( (string) $tournament_index[ $clean_name ]['shop_id'] );
        }

        return '';
    }
}

if ( ! function_exists( 'sywat_reg_store_is_historical_record' ) ) {
    /**
     * Determine in O(1) time whether a registration record belongs to an archived historical scorecard.
     *
     * @param string $reg_id           Registration identifier.
     * @param array  $reg              Registration record array.
     * @param string $tourn_name       Tournament display name.
     * @param array  $tournament_index Pre-built index from sywat_reg_store_build_tournament_index() (or raw map).
     * @return int                     1 if historical archive record, 0 if active operational record.
     */
    function sywat_reg_store_is_historical_record( $reg_id, $reg = array(), $tourn_name = '', $tournament_index = array() ) {
        $clean_id = (string) $reg_id;
        if ( strpos( $clean_id, 'hist_' ) === 0 || strpos( $clean_id, '_hist_' ) !== false ) {
            return 1;
        }

        if ( is_array( $reg ) && ! empty( $reg['historical_import'] ) ) {
            return 1;
        }

        $clean_name = trim( (string) $tourn_name );
        if ( $clean_name === '' || ! is_array( $tournament_index ) || empty( $tournament_index ) ) {
            return 0;
        }

        if ( isset( $tournament_index['by_name'], $tournament_index['by_slug'] ) ) {
            $norm_name = strtolower( $clean_name );
            if ( ! empty( $tournament_index['by_name'][ $norm_name ]['is_historical'] ) ) {
                return 1;
            }
            $t_slug = sanitize_title( $clean_name );
            if ( $t_slug !== '' && ! empty( $tournament_index['by_slug'][ $t_slug ]['is_historical'] ) ) {
                return 1;
            }
            return 0;
        }

        if ( isset( $tournament_index[ $clean_name ] ) && is_array( $tournament_index[ $clean_name ] ) && ! empty( $tournament_index[ $clean_name ]['historical_import'] ) ) {
            return 1;
        }

        return 0;
    }
}

if ( ! function_exists( 'sywat_reg_store_prepare_row_tuple' ) ) {
    /**
     * Convert a registration array into normalized SQL column scalars, JSON payload, and stamped record array.
     * Pure O(1) transform — zero database or option I/O.
     *
     * @param array  $reg              Registration record array ('id' and 'tournament' required).
     * @param array  $tournament_index Pre-built O(1) tournament index from sywat_reg_store_build_tournament_index().
     * @param int    $version          Target optimistic-locking version integer (>= 1).
     * @param string $now_utc          Optional pre-computed UTC 'Y-m-d H:i:s' timestamp.
     * @return array|null              Normalized row tuple array or null if required keys are missing.
     */
    function sywat_reg_store_prepare_row_tuple( $reg, $tournament_index = array(), $version = 1, $now_utc = '' ) {
        if ( ! is_array( $reg ) || empty( $reg['id'] ) || empty( $reg['tournament'] ) ) {
            return null;
        }

        $reg_id     = substr( trim( (string) $reg['id'] ), 0, 128 );
        $tourn_name = trim( (string) $reg['tournament'] );
        $t_slug     = sanitize_title( $tourn_name );

        if ( $reg_id === '' || $t_slug === '' ) {
            return null;
        }

        $stamp_utc = ( is_string( $now_utc ) && strlen( $now_utc ) === 19 )
            ? $now_utc
            : sywat_reg_store_normalize_timestamp( $now_utc, gmdate( 'Y-m-d H:i:s' ) );

        $shop_id       = sywat_reg_store_resolve_shop_id( $tourn_name, $reg, $tournament_index );
        $line_index    = ( isset( $reg['line_index'] ) && $reg['line_index'] !== '' )
            ? substr( trim( (string) $reg['line_index'] ), 0, 64 )
            : '0';
        $family_id     = ! empty( $reg['family_id'] ) ? substr( trim( (string) $reg['family_id'] ), 0, 191 ) : '';
        $archer_name   = ! empty( $reg['name'] ) ? substr( trim( (string) $reg['name'] ), 0, 191 ) : '';
        $distance      = sywat_reg_store_normalize_distance( isset( $reg['distance'] ) ? $reg['distance'] : '20yd' );
        $status        = ! empty( $reg['status'] ) ? substr( trim( (string) $reg['status'] ), 0, 32 ) : 'Pre-Reg';
        $score         = isset( $reg['score'] ) ? intval( $reg['score'] ) : 0;
        $x_count       = isset( $reg['x_count'] ) ? intval( $reg['x_count'] ) : 0;
        $is_inc        = ! empty( $reg['is_inc'] ) ? 1 : 0;
        $is_historical = sywat_reg_store_is_historical_record( $reg_id, $reg, $tourn_name, $tournament_index );
        $ver_int       = max( 1, intval( $version ) );

        $created_at = ! empty( $reg['created_at'] )
            ? sywat_reg_store_normalize_timestamp( (string) $reg['created_at'], $stamp_utc )
            : $stamp_utc;

        $reg['shop_id']    = $shop_id;
        $reg['version']    = $ver_int;
        $reg['updated_at'] = $stamp_utc;

        $encoded = wp_json_encode( $reg );
        if ( false === $encoded || '' === $encoded ) {
            return null;
        }

        return array(
            'tournament_slug' => $t_slug,
            'reg_id'          => $reg_id,
            'tournament_name' => substr( $tourn_name, 0, 255 ),
            'shop_id'         => $shop_id,
            'line_index'      => $line_index,
            'family_id'       => $family_id,
            'archer_name'     => $archer_name,
            'distance'        => $distance,
            'status'          => $status,
            'score'           => $score,
            'x_count'         => $x_count,
            'is_inc'          => $is_inc,
            'is_historical'   => $is_historical,
            'is_deleted'      => 0,
            'version'         => $ver_int,
            'created_at'      => $created_at,
            'updated_at'      => $stamp_utc,
            'record_json'     => $encoded,
            'record'          => $reg,
        );
    }
}

if ( ! function_exists( 'sywat_reg_store_hydrate_db_row' ) ) {
    /**
     * Decode a database row (object or associative array) into a canonical registration array
     * stamped with authoritative version, updated_at, and shop_id metadata.
     *
     * @param object|array $row Database row containing 'record_json', 'version', 'updated_at', 'shop_id'.
     * @return array|null       Hydrated registration array or null if invalid.
     */
    function sywat_reg_store_hydrate_db_row( $row ) {
        if ( is_object( $row ) ) {
            $json       = isset( $row->record_json ) ? (string) $row->record_json : '';
            $ver        = isset( $row->version ) ? intval( $row->version ) : 1;
            $updated_at = isset( $row->updated_at ) ? (string) $row->updated_at : '';
            $shop_id    = isset( $row->shop_id ) ? (string) $row->shop_id : '';
        } elseif ( is_array( $row ) ) {
            $json       = isset( $row['record_json'] ) ? (string) $row['record_json'] : '';
            $ver        = isset( $row['version'] ) ? intval( $row['version'] ) : 1;
            $updated_at = isset( $row['updated_at'] ) ? (string) $row['updated_at'] : '';
            $shop_id    = isset( $row['shop_id'] ) ? (string) $row['shop_id'] : '';
        } else {
            return null;
        }

        if ( $json === '' ) {
            return null;
        }

        $decoded = json_decode( $json, true );
        if ( ! is_array( $decoded ) || empty( $decoded['id'] ) ) {
            return null;
        }

        $decoded['version']    = max( 1, $ver );
        $decoded['updated_at'] = $updated_at;
        if ( $shop_id !== '' && empty( $decoded['shop_id'] ) ) {
            $decoded['shop_id'] = $shop_id;
        }

        return $decoded;
    }
}
