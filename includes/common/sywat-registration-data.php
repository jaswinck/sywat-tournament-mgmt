<?php
/**
 * Sub-Module: Atomic Tournament Registration & Live-Ops Data Store
 * Path: includes/common/sywat-registration-data.php
 * Description: Pure InnoDB data access and concurrency engine for tournament registrations, check-ins, waitlists, rosters, and live scores ({$wpdb->prefix}sywat_registrations). Provides tournament-scoped re-entrant MySQL locking, nested-safe transaction helpers (SAVEPOINT-backed), SELECT ... FOR UPDATE row isolation, version-based optimistic locking (stale-write protection), shop-scoped SQL queries, atomic shooting-line seat counting, set-based batch upserts and soft-deletes, sub-10ms delta sync queries (updated_at UTC), automatic one-time + lazy tournament backfill, and backward-compatible wp_options dual-sync (autoload = false).
 * Compliance: Pure data layer — zero HTML echo, zero presentation formatting strings, zero output at file-include time, autoload = false on all option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'SYWAT_REG_STORE_SCHEMA_VERSION' ) ) {
    define( 'SYWAT_REG_STORE_SCHEMA_VERSION', '1.0.0' );
}

if ( ! function_exists( 'sywat_reg_store_table_name' ) ) {
    /**
     * Return the full prefixed MySQL table name for the atomic registration store.
     *
     * @return string
     */
    function sywat_reg_store_table_name() {
        global $wpdb;
        return $wpdb->prefix . 'sywat_registrations';
    }
}

if ( ! function_exists( 'sywat_reg_store_normalize_distance' ) ) {
    /**
     * Normalize raw archer distance value to canonical capacity bucket ('Cub' or '20yd').
     *
     * @param string $dist_str Raw distance value.
     * @return string
     */
    function sywat_reg_store_normalize_distance( $dist_str ) {
        $clean = strtolower( trim( (string) $dist_str ) );
        if ( $clean === 'cub' || strpos( $clean, '10' ) !== false || strpos( $clean, 'cub' ) !== false ) {
            return 'Cub';
        }
        return '20yd';
    }
}

if ( ! function_exists( 'sywat_reg_store_is_historical_record' ) ) {
    /**
     * Determine whether a registration ID or tournament configuration represents an archived historical scorecard.
     *
     * @param string     $reg_id   Registration identifier.
     * @param array      $reg      Registration payload array.
     * @param array|null $t_config Optional tournament configuration array.
     * @return int                 1 if historical, 0 if active operational record.
     */
    function sywat_reg_store_is_historical_record( $reg_id, $reg = array(), $t_config = null ) {
        if ( strpos( (string) $reg_id, 'hist_' ) === 0 || strpos( (string) $reg_id, '_hist_' ) !== false ) {
            return 1;
        }
        if ( is_array( $reg ) && ! empty( $reg['historical_import'] ) ) {
            return 1;
        }
        if ( is_array( $t_config ) && ! empty( $t_config['historical_import'] ) ) {
            return 1;
        }
        return 0;
    }
}

if ( ! function_exists( 'sywat_reg_store_resolve_shop_id' ) ) {
    /**
     * Resolve the canonical host shop_id for a registration record using cached tournament definitions.
     *
     * @param string     $tourn_name      Tournament display name.
     * @param array      $reg             Optional registration array.
     * @param array|null $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @return string
     */
    function sywat_reg_store_resolve_shop_id( $tourn_name, $reg = array(), $tournaments_map = null ) {
        if ( is_array( $reg ) && ! empty( $reg['shop_id'] ) ) {
            return sanitize_key( (string) $reg['shop_id'] );
        }

        static $cached_tournaments = null;

        if ( is_array( $tournaments_map ) ) {
            $map = $tournaments_map;
        } else {
            if ( null === $cached_tournaments ) {
                $raw                = get_option( 'sywat_tournaments_list', array() );
                $cached_tournaments = is_array( $raw ) ? $raw : array();
            }
            $map = $cached_tournaments;
        }

        $clean_name = trim( (string) $tourn_name );
        if ( $clean_name === '' || empty( $map ) ) {
            return '';
        }

        if ( isset( $map[ $clean_name ] ) && is_array( $map[ $clean_name ] ) && ! empty( $map[ $clean_name ]['shop_id'] ) ) {
            return sanitize_key( (string) $map[ $clean_name ]['shop_id'] );
        }

        $target_slug = sanitize_title( $clean_name );
        foreach ( $map as $k_name => $t_data ) {
            if ( ! is_array( $t_data ) || empty( $t_data['shop_id'] ) ) {
                continue;
            }
            if ( strcasecmp( trim( (string) $k_name ), $clean_name ) === 0 || sanitize_title( (string) $k_name ) === $target_slug ) {
                return sanitize_key( (string) $t_data['shop_id'] );
            }
        }

        return '';
    }
}

if ( ! function_exists( 'sywat_reg_store_install_schema' ) ) {
    /**
     * Create or upgrade the {$wpdb->prefix}sywat_registrations InnoDB table via dbDelta().
     *
     * @return bool
     */
    function sywat_reg_store_install_schema() {
        global $wpdb;

        $table           = sywat_reg_store_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            tournament_slug varchar(191) NOT NULL DEFAULT '',
            reg_id varchar(128) NOT NULL DEFAULT '',
            tournament_name varchar(255) NOT NULL DEFAULT '',
            shop_id varchar(100) NOT NULL DEFAULT '',
            line_index varchar(64) NOT NULL DEFAULT '0',
            family_id varchar(191) NOT NULL DEFAULT '',
            archer_name varchar(191) NOT NULL DEFAULT '',
            distance varchar(32) NOT NULL DEFAULT '20yd',
            status varchar(32) NOT NULL DEFAULT 'Pre-Reg',
            score smallint(6) NOT NULL DEFAULT 0,
            x_count smallint(6) NOT NULL DEFAULT 0,
            is_inc tinyint(1) unsigned NOT NULL DEFAULT 0,
            is_historical tinyint(1) unsigned NOT NULL DEFAULT 0,
            is_deleted tinyint(1) unsigned NOT NULL DEFAULT 0,
            version int(10) unsigned NOT NULL DEFAULT 1,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            updated_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            record_json longtext NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_tourn_reg (tournament_slug,reg_id),
            KEY idx_tourn_line_status (tournament_slug,is_deleted,line_index,status,distance),
            KEY idx_shop_tourn (shop_id,tournament_slug,is_deleted),
            KEY idx_tourn_delta (tournament_slug,updated_at),
            KEY idx_active_non_hist (is_historical,is_deleted,tournament_slug)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $found === $table ) {
            update_option( 'sywat_reg_store_schema_ver', SYWAT_REG_STORE_SCHEMA_VERSION, false );
            return true;
        }

        return false;
    }
}

if ( ! function_exists( 'sywat_reg_store_ensure_ready' ) ) {
    /**
     * Guarantee that the registration table exists and one-time active tournament backfill has run.
     * Memoized per PHP request so zero extra SQL runs on subsequent calls.
     *
     * @return bool
     */
    function sywat_reg_store_ensure_ready() {
        static $is_ready = null;

        if ( null !== $is_ready ) {
            return $is_ready;
        }

        $installed_ver = get_option( 'sywat_reg_store_schema_ver', '' );
        if ( $installed_ver !== SYWAT_REG_STORE_SCHEMA_VERSION ) {
            if ( ! sywat_reg_store_install_schema() ) {
                $is_ready = false;
                return false;
            }
        }

        $is_ready = true;

        if ( get_option( 'sywat_reg_store_backfill_v1_done', '' ) !== '1' ) {
            sywat_reg_store_backfill_active_tournaments();
        }

        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_tx_state' ) ) {
    /**
     * Internal static transaction depth tracker for nested-safe InnoDB transactions.
     *
     * @param string $op Operation ('get', 'inc', 'dec').
     * @return int       Current transaction nesting depth.
     */
    function sywat_reg_store_tx_state( $op ) {
        static $depth = 0;

        if ( $op === 'inc' ) {
            $depth++;
        } elseif ( $op === 'dec' ) {
            $depth = max( 0, $depth - 1 );
        }

        return $depth;
    }
}

if ( ! function_exists( 'sywat_reg_store_begin_transaction' ) ) {
    /**
     * Begin a nested-safe InnoDB transaction (uses SAVEPOINT when already inside an outer transaction).
     *
     * @return bool True when a transaction or savepoint was started.
     */
    function sywat_reg_store_begin_transaction() {
        global $wpdb;

        $depth = sywat_reg_store_tx_state( 'get' );
        if ( $depth === 0 ) {
            $wpdb->query( 'START TRANSACTION' );
        } else {
            $wpdb->query( 'SAVEPOINT sywat_sp_' . intval( $depth ) );
        }
        sywat_reg_store_tx_state( 'inc' );

        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_commit_transaction' ) ) {
    /**
     * Commit the active nested-safe InnoDB transaction or release the inner savepoint.
     *
     * @return bool
     */
    function sywat_reg_store_commit_transaction() {
        global $wpdb;

        $depth = sywat_reg_store_tx_state( 'get' );
        if ( $depth <= 0 ) {
            return false;
        }

        $remaining = sywat_reg_store_tx_state( 'dec' );
        if ( $remaining === 0 ) {
            $wpdb->query( 'COMMIT' );
        } else {
            $wpdb->query( 'RELEASE SAVEPOINT sywat_sp_' . intval( $remaining ) );
        }

        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_rollback_transaction' ) ) {
    /**
     * Roll back the active nested-safe InnoDB transaction or rewind to the inner savepoint.
     *
     * @return bool
     */
    function sywat_reg_store_rollback_transaction() {
        global $wpdb;

        $depth = sywat_reg_store_tx_state( 'get' );
        if ( $depth <= 0 ) {
            return false;
        }

        $remaining = sywat_reg_store_tx_state( 'dec' );
        if ( $remaining === 0 ) {
            $wpdb->query( 'ROLLBACK' );
        } else {
            $wpdb->query( 'ROLLBACK TO SAVEPOINT sywat_sp_' . intval( $remaining ) );
        }

        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_lock_state' ) ) {
    /**
     * Internal static registry for re-entrant per-tournament MySQL named locks held by this PHP process.
     *
     * @param string $op     Operation ('get', 'inc', 'dec').
     * @param string $t_slug Sanitized tournament slug.
     * @return int           Current re-entrant depth for $t_slug.
     */
    function sywat_reg_store_lock_state( $op, $t_slug ) {
        static $locks = array();

        if ( $t_slug === '' ) {
            return 0;
        }

        $cur = isset( $locks[ $t_slug ] ) ? intval( $locks[ $t_slug ] ) : 0;

        if ( $op === 'inc' ) {
            $locks[ $t_slug ] = $cur + 1;
            return $locks[ $t_slug ];
        }

        if ( $op === 'dec' ) {
            if ( $cur <= 1 ) {
                unset( $locks[ $t_slug ] );
                return 0;
            }
            $locks[ $t_slug ] = $cur - 1;
            return $locks[ $t_slug ];
        }

        return $cur;
    }
}

if ( ! function_exists( 'sywat_reg_store_acquire_lock' ) ) {
    /**
     * Acquire a tournament-scoped MySQL named mutex so Check-In, Registration, Waitlist, Roster,
     * and Scores coordinate atomically without blocking staff at other shops.
     * Supports re-entrant calls within the same PHP request.
     *
     * @param string $tourn_name_or_slug Tournament name or sanitized slug.
     * @param int    $timeout_sec        Seconds to wait before returning false.
     * @return bool
     */
    function sywat_reg_store_acquire_lock( $tourn_name_or_slug, $timeout_sec = 5 ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name_or_slug );
        if ( $t_slug === '' ) {
            return false;
        }

        $depth = sywat_reg_store_lock_state( 'get', $t_slug );
        if ( $depth > 0 ) {
            sywat_reg_store_lock_state( 'inc', $t_slug );
            return true;
        }

        $lock_key = 'sywat_tlock_' . substr( md5( $t_slug ), 0, 24 );
        $wait     = max( 1, intval( $timeout_sec ) );
        $acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock_key, $wait ) );

        if ( '1' === (string) $acquired ) {
            sywat_reg_store_lock_state( 'inc', $t_slug );
            return true;
        }

        return false;
    }
}

if ( ! function_exists( 'sywat_reg_store_release_lock' ) ) {
    /**
     * Release a tournament-scoped MySQL named mutex acquired via sywat_reg_store_acquire_lock().
     *
     * @param string $tourn_name_or_slug Tournament name or sanitized slug.
     * @return void
     */
    function sywat_reg_store_release_lock( $tourn_name_or_slug ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name_or_slug );
        if ( $t_slug === '' ) {
            return;
        }

        $depth = sywat_reg_store_lock_state( 'get', $t_slug );
        if ( $depth <= 0 ) {
            return;
        }

        $remaining = sywat_reg_store_lock_state( 'dec', $t_slug );
        if ( $remaining === 0 ) {
            $lock_key = 'sywat_tlock_' . substr( md5( $t_slug ), 0, 24 );
            $wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock_key ) );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_prepare_row_tuple' ) ) {
    /**
     * Normalize a registration array into indexed SQL columns + serialized JSON payload.
     *
     * @param array      $reg             Registration record array.
     * @param array|null $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @param int        $version         Record version integer.
     * @param string     $now_utc         UTC MySQL timestamp ('Y-m-d H:i:s').
     * @return array|null
     */
    function sywat_reg_store_prepare_row_tuple( $reg, $tournaments_map = null, $version = 1, $now_utc = '' ) {
        if ( ! is_array( $reg ) || empty( $reg['id'] ) || empty( $reg['tournament'] ) ) {
            return null;
        }

        $reg_id     = substr( trim( (string) $reg['id'] ), 0, 128 );
        $tourn_name = trim( (string) $reg['tournament'] );
        $t_slug     = sanitize_title( $tourn_name );

        if ( $reg_id === '' || $t_slug === '' ) {
            return null;
        }

        if ( $now_utc === '' ) {
            $now_utc = gmdate( 'Y-m-d H:i:s' );
        }

        $t_cfg         = ( is_array( $tournaments_map ) && isset( $tournaments_map[ $tourn_name ] ) ) ? $tournaments_map[ $tourn_name ] : null;
        $shop_id       = sywat_reg_store_resolve_shop_id( $tourn_name, $reg, $tournaments_map );
        $line_index    = isset( $reg['line_index'] ) && $reg['line_index'] !== '' ? substr( trim( (string) $reg['line_index'] ), 0, 64 ) : '0';
        $family_id     = ! empty( $reg['family_id'] ) ? substr( trim( (string) $reg['family_id'] ), 0, 191 ) : '';
        $archer_name   = ! empty( $reg['name'] ) ? substr( trim( (string) $reg['name'] ), 0, 191 ) : '';
        $distance      = sywat_reg_store_normalize_distance( isset( $reg['distance'] ) ? $reg['distance'] : '20yd' );
        $status        = ! empty( $reg['status'] ) ? substr( trim( (string) $reg['status'] ), 0, 32 ) : 'Pre-Reg';
        $score         = isset( $reg['score'] ) ? intval( $reg['score'] ) : 0;
        $x_count       = isset( $reg['x_count'] ) ? intval( $reg['x_count'] ) : 0;
        $is_inc        = ! empty( $reg['is_inc'] ) ? 1 : 0;
        $is_historical = sywat_reg_store_is_historical_record( $reg_id, $reg, $t_cfg );
        $ver_int       = max( 1, intval( $version ) );

        $created_raw = ! empty( $reg['created_at'] ) ? trim( (string) $reg['created_at'] ) : '';
        $created_at  = preg_match( '/^\d{4}-\d{2}-\d{2}/', $created_raw )
            ? ( strlen( $created_raw ) === 10 ? $created_raw . ' 00:00:00' : substr( $created_raw, 0, 19 ) )
            : $now_utc;

        $reg['shop_id']    = $shop_id;
        $reg['version']    = $ver_int;
        $reg['updated_at'] = $now_utc;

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
            'updated_at'      => $now_utc,
            'record_json'     => $encoded,
            'record'          => $reg,
        );
    }
}

if ( ! function_exists( 'sywat_reg_store_bulk_insert_tuples' ) ) {
    /**
     * Batch-insert normalized registration tuples in chunks of 250 inside a nested-safe transaction.
     *
     * @param array $tuples List of prepared row tuples from sywat_reg_store_prepare_row_tuple().
     * @return bool
     */
    function sywat_reg_store_bulk_insert_tuples( $tuples ) {
        global $wpdb;

        if ( empty( $tuples ) || ! is_array( $tuples ) ) {
            return true;
        }

        $table  = sywat_reg_store_table_name();
        $chunks = array_chunk( $tuples, 250 );

        sywat_reg_store_begin_transaction();

        foreach ( $chunks as $chunk ) {
            $placeholders = array();
            $values       = array();

            foreach ( $chunk as $row ) {
                $placeholders[] = '(%s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %d, %d, %d, %d, %d, %s, %s, %s)';
                $values[]       = $row['tournament_slug'];
                $values[]       = $row['reg_id'];
                $values[]       = $row['tournament_name'];
                $values[]       = $row['shop_id'];
                $values[]       = $row['line_index'];
                $values[]       = $row['family_id'];
                $values[]       = $row['archer_name'];
                $values[]       = $row['distance'];
                $values[]       = $row['status'];
                $values[]       = $row['score'];
                $values[]       = $row['x_count'];
                $values[]       = $row['is_inc'];
                $values[]       = $row['is_historical'];
                $values[]       = $row['is_deleted'];
                $values[]       = $row['version'];
                $values[]       = $row['created_at'];
                $values[]       = $row['updated_at'];
                $values[]       = $row['record_json'];
            }

            $sql = "INSERT INTO {$table} (
                tournament_slug, reg_id, tournament_name, shop_id, line_index, family_id,
                archer_name, distance, status, score, x_count, is_inc, is_historical,
                is_deleted, version, created_at, updated_at, record_json
            ) VALUES " . implode( ', ', $placeholders ) . "
            ON DUPLICATE KEY UPDATE
                tournament_name = VALUES(tournament_name),
                shop_id = VALUES(shop_id),
                line_index = VALUES(line_index),
                family_id = VALUES(family_id),
                archer_name = VALUES(archer_name),
                distance = VALUES(distance),
                status = VALUES(status),
                score = VALUES(score),
                x_count = VALUES(x_count),
                is_inc = VALUES(is_inc),
                is_historical = VALUES(is_historical),
                is_deleted = 0,
                record_json = VALUES(record_json)";

            $res = $wpdb->query( $wpdb->prepare( $sql, $values ) );
            if ( false === $res ) {
                sywat_reg_store_rollback_transaction();
                return false;
            }
        }

        sywat_reg_store_commit_transaction();
        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_backfill_active_tournaments' ) ) {
    /**
     * One-time batched backfill of all active (non-historical) tournament registrations from wp_options
     * into {$wpdb->prefix}sywat_registrations.
     *
     * @return void
     */
    function sywat_reg_store_backfill_active_tournaments() {
        global $wpdb;

        $tournaments = get_option( 'sywat_tournaments_list', array() );
        $tournaments = is_array( $tournaments ) ? $tournaments : array();

        $like_clauses = array();
        $like_params  = array();
        $seeded_map   = get_option( 'sywat_reg_store_seeded_slugs', array() );
        $seeded_map   = is_array( $seeded_map ) ? $seeded_map : array();

        foreach ( $tournaments as $t_name => $t_data ) {
            if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) ) {
                continue;
            }
            $t_slug = sanitize_title( (string) $t_name );
            if ( $t_slug === '' ) {
                continue;
            }
            $like_clauses[]        = 'option_name LIKE %s';
            $like_params[]         = $wpdb->esc_like( 'sywat_t_' . $t_slug . '_' ) . '%';
            $seeded_map[ $t_slug ] = 1;
        }

        $tuples  = array();
        $seen    = array();
        $now_utc = gmdate( 'Y-m-d H:i:s' );

        if ( ! empty( $like_clauses ) ) {
            $sql  = "SELECT option_value FROM {$wpdb->options} WHERE (" . implode( ' OR ', $like_clauses ) . ") AND option_name NOT LIKE '%\\_hist\\_%'";
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, $like_params ) );

            if ( is_array( $rows ) ) {
                foreach ( $rows as $row ) {
                    $reg = maybe_unserialize( $row->option_value );
                    if ( ! is_array( $reg ) || empty( $reg['id'] ) || empty( $reg['tournament'] ) ) {
                        continue;
                    }
                    $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                    $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournaments, $ver, $now_utc );
                    if ( $tuple ) {
                        $dedup_key          = $tuple['tournament_slug'] . '|' . $tuple['reg_id'];
                        $seen[ $dedup_key ] = true;
                        $tuples[]           = $tuple;
                    }
                }
            }
        }

        // Fallback sweep for any active master-map records missing per-record sywat_t_* options
        foreach ( $tournaments as $t_name => $t_data ) {
            if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) ) {
                continue;
            }
            $t_slug      = sanitize_title( (string) $t_name );
            $master_regs = ( $t_slug !== '' ) ? get_option( 'sywat_registrations_' . $t_slug, array() ) : array();
            if ( ! is_array( $master_regs ) || empty( $master_regs ) ) {
                continue;
            }
            foreach ( $master_regs as $reg ) {
                if ( ! is_array( $reg ) || empty( $reg['id'] ) ) {
                    continue;
                }
                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = (string) $t_name;
                }
                $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournaments, $ver, $now_utc );
                if ( $tuple ) {
                    $dedup_key = $tuple['tournament_slug'] . '|' . $tuple['reg_id'];
                    if ( ! isset( $seen[ $dedup_key ] ) ) {
                        $seen[ $dedup_key ] = true;
                        $tuples[]           = $tuple;
                    }
                }
            }
        }

        if ( sywat_reg_store_bulk_insert_tuples( $tuples ) ) {
            update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );
            update_option( 'sywat_reg_store_backfill_v1_done', '1', false );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_ensure_tournament_seeded' ) ) {
    /**
     * Lazily seed a specific tournament from wp_options into {$wpdb->prefix}sywat_registrations
     * if it was created or synced via legacy option writers.
     *
     * @param string     $tourn_name      Tournament display name.
     * @param array|null $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @return void
     */
    function sywat_reg_store_ensure_tournament_seeded( $tourn_name, $tournaments_map = null ) {
        global $wpdb;

        if ( ! sywat_reg_store_ensure_ready() ) {
            return;
        }

        static $checked_slugs = array();

        $clean_name = trim( (string) $tourn_name );
        $t_slug     = sanitize_title( $clean_name );
        if ( $t_slug === '' || isset( $checked_slugs[ $t_slug ] ) ) {
            return;
        }
        $checked_slugs[ $t_slug ] = true;

        $table     = sywat_reg_store_table_name();
        $has_entry = $wpdb->get_var(
            $wpdb->prepare( "SELECT id FROM {$table} WHERE tournament_slug = %s LIMIT 1", $t_slug )
        );
        if ( ! empty( $has_entry ) ) {
            return;
        }

        $seeded_map = get_option( 'sywat_reg_store_seeded_slugs', array() );
        $seeded_map = is_array( $seeded_map ) ? $seeded_map : array();
        if ( ! empty( $seeded_map[ $t_slug ] ) ) {
            return;
        }

        $prefix  = 'sywat_t_' . $t_slug . '_';
        $rows    = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( $prefix ) . '%'
            )
        );
        $tuples  = array();
        $seen    = array();
        $now_utc = gmdate( 'Y-m-d H:i:s' );

        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $reg = maybe_unserialize( $row->option_value );
                if ( ! is_array( $reg ) || empty( $reg['id'] ) ) {
                    continue;
                }
                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = $clean_name;
                }
                $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournaments_map, $ver, $now_utc );
                if ( $tuple ) {
                    $seen[ $tuple['reg_id'] ] = true;
                    $tuples[]                 = $tuple;
                }
            }
        }

        $master_regs = get_option( 'sywat_registrations_' . $t_slug, array() );
        if ( is_array( $master_regs ) && ! empty( $master_regs ) ) {
            foreach ( $master_regs as $reg ) {
                if ( ! is_array( $reg ) || empty( $reg['id'] ) || isset( $seen[ (string) $reg['id'] ] ) ) {
                    continue;
                }
                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = $clean_name;
                }
                $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournaments_map, $ver, $now_utc );
                if ( $tuple ) {
                    $seen[ $tuple['reg_id'] ] = true;
                    $tuples[]                 = $tuple;
                }
            }
        }

        if ( sywat_reg_store_bulk_insert_tuples( $tuples ) ) {
            $seeded_map[ $t_slug ] = 1;
            update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_hydrate_db_row' ) ) {
    /**
     * Decode a database row into a canonical registration array stamped with version, updated_at, and shop_id.
     *
     * @param object $row Raw database row object.
     * @return array|null
     */
    function sywat_reg_store_hydrate_db_row( $row ) {
        if ( ! is_object( $row ) || empty( $row->record_json ) ) {
            return null;
        }

        $decoded = json_decode( $row->record_json, true );
        if ( ! is_array( $decoded ) || empty( $decoded['id'] ) ) {
            return null;
        }

        $decoded['version']    = isset( $row->version ) ? max( 1, intval( $row->version ) ) : 1;
        $decoded['updated_at'] = isset( $row->updated_at ) ? (string) $row->updated_at : '';
        if ( ! empty( $row->shop_id ) && empty( $decoded['shop_id'] ) ) {
            $decoded['shop_id'] = (string) $row->shop_id;
        }

        return $decoded;
    }
}

if ( ! function_exists( 'sywat_reg_store_get_record' ) ) {
    /**
     * Fetch a single active (non-deleted) registration record in O(1).
     * Supports both ( $tourn_name, $reg_id ) and single-argument ( $reg_id ) signatures.
     *
     * @param string $tourn_name_or_id Tournament name/slug (or registration ID when $reg_id is empty).
     * @param string $reg_id           Optional registration ID.
     * @return array|null
     */
    function sywat_reg_store_get_record( $tourn_name_or_id, $reg_id = '' ) {
        global $wpdb;

        if ( ! sywat_reg_store_ensure_ready() ) {
            return null;
        }

        $table = sywat_reg_store_table_name();

        if ( trim( (string) $reg_id ) === '' ) {
            $clean_id = trim( (string) $tourn_name_or_id );
            if ( $clean_id === '' ) {
                return null;
            }
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT record_json, version, updated_at, shop_id FROM {$table} WHERE reg_id = %s AND is_deleted = 0 LIMIT 1",
                    $clean_id
                )
            );
            return sywat_reg_store_hydrate_db_row( $row );
        }

        $clean_id = trim( (string) $reg_id );
        $t_slug   = sanitize_title( (string) $tourn_name_or_id );
        if ( $clean_id === '' || $t_slug === '' ) {
            return null;
        }

        sywat_reg_store_ensure_tournament_seeded( $tourn_name_or_id );

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT record_json, version, updated_at, shop_id FROM {$table} WHERE tournament_slug = %s AND reg_id = %s AND is_deleted = 0 LIMIT 1",
                $t_slug,
                $clean_id
            )
        );

        return sywat_reg_store_hydrate_db_row( $row );
    }
}

if ( ! function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
    /**
     * Retrieve all non-deleted registration records for a tournament using indexed SQL filters.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @param array  $args       Optional filters: 'shop_id' (string), 'line_index' (string), 'status' (string), 'exclude_historical' (bool, default true), 'keyed_by_id' (bool, default false).
     * @return array
     */
    function sywat_reg_store_get_tournament_records( $tourn_name, $args = array() ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' ) {
            return array();
        }

        sywat_reg_store_ensure_tournament_seeded( $tourn_name );

        $exclude_hist = ! isset( $args['exclude_historical'] ) || ! empty( $args['exclude_historical'] );
        $keyed_by_id  = ! empty( $args['keyed_by_id'] );
        $shop_id      = ! empty( $args['shop_id'] ) ? sanitize_key( (string) $args['shop_id'] ) : '';
        $line_index   = isset( $args['line_index'] ) && $args['line_index'] !== '' && $args['line_index'] !== 'all'
            ? trim( (string) $args['line_index'] )
            : '';
        $status       = ! empty( $args['status'] ) ? trim( (string) $args['status'] ) : '';

        $table   = sywat_reg_store_table_name();
        $clauses = array( 'tournament_slug = %s', 'is_deleted = 0' );
        $params  = array( $t_slug );

        if ( $exclude_hist ) {
            $clauses[] = 'is_historical = 0';
        }
        if ( $shop_id !== '' ) {
            $clauses[] = 'shop_id = %s';
            $params[]  = $shop_id;
        }
        if ( $line_index !== '' ) {
            $clauses[] = 'line_index = %s';
            $params[]  = $line_index;
        }
        if ( $status !== '' ) {
            $clauses[] = 'status = %s';
            $params[]  = $status;
        }

        $sql  = "SELECT record_json, version, updated_at, shop_id FROM {$table} WHERE " . implode( ' AND ', $clauses ) . ' ORDER BY id ASC';
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

        $records = array();
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $reg = sywat_reg_store_hydrate_db_row( $row );
                if ( ! $reg ) {
                    continue;
                }
                if ( $keyed_by_id ) {
                    $records[ (string) $reg['id'] ] = $reg;
                } else {
                    $records[] = $reg;
                }
            }
        }

        return $records;
    }
}

if ( ! function_exists( 'sywat_reg_store_get_all_active_records' ) ) {
    /**
     * Retrieve all active (non-historical, non-deleted) registrations across tournaments,
     * optionally restricted to a specific shop_id at the SQL WHERE level.
     *
     * @param array  $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @param string $shop_id         Optional shop_id to filter at SQL level.
     * @return array
     */
    function sywat_reg_store_get_all_active_records( $tournaments_map = array(), $shop_id = '' ) {
        global $wpdb;

        if ( ! sywat_reg_store_ensure_ready() ) {
            return array();
        }

        $table      = sywat_reg_store_table_name();
        $clauses    = array( 'is_historical = 0', 'is_deleted = 0' );
        $params     = array();
        $clean_shop = sanitize_key( (string) $shop_id );

        if ( $clean_shop !== '' ) {
            $clauses[] = 'shop_id = %s';
            $params[]  = $clean_shop;
        }

        if ( is_array( $tournaments_map ) && ! empty( $tournaments_map ) ) {
            $slugs = array();
            foreach ( $tournaments_map as $t_name => $t_data ) {
                if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) ) {
                    continue;
                }
                if ( $clean_shop !== '' && is_array( $t_data ) && ! empty( $t_data['shop_id'] ) && sanitize_key( (string) $t_data['shop_id'] ) !== $clean_shop ) {
                    continue;
                }
                $s = sanitize_title( (string) $t_name );
                if ( $s !== '' ) {
                    $slugs[ $s ] = $s;
                }
            }

            if ( empty( $slugs ) ) {
                return array();
            }

            $in_placeholders = implode( ', ', array_fill( 0, count( $slugs ), '%s' ) );
            $clauses[]       = "tournament_slug IN ({$in_placeholders})";
            foreach ( $slugs as $s_val ) {
                $params[] = $s_val;
            }
        }

        $sql  = "SELECT record_json, version, updated_at, shop_id FROM {$table} WHERE " . implode( ' AND ', $clauses ) . ' ORDER BY id ASC';
        $rows = ! empty( $params ) ? $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_results( $sql );

        $records = array();
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $reg = sywat_reg_store_hydrate_db_row( $row );
                if ( $reg ) {
                    $records[] = $reg;
                }
            }
        }

        return $records;
    }
}

if ( ! function_exists( 'sywat_reg_store_get_line_booked_counts' ) ) {
    /**
     * Atomically compute booked and waitlisted seat counts per shooting line directly in SQL.
     * Call inside sywat_reg_store_acquire_lock() prior to inserting/promoting archers to prevent overselling.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @param array  $t_lines    Optional tournament shooting lines config array to initialize zero-count lines.
     * @return array             Map keyed by string line_index.
     */
    function sywat_reg_store_get_line_booked_counts( $tourn_name, $t_lines = array() ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' ) {
            return array();
        }

        sywat_reg_store_ensure_tournament_seeded( $tourn_name );

        $counts = array();
        if ( is_array( $t_lines ) ) {
            foreach ( array_keys( $t_lines ) as $idx ) {
                $idx_str            = (string) $idx;
                $counts[ $idx_str ] = array(
                    'booked_20yd'    => 0,
                    'booked_cub'     => 0,
                    'waitlist_20yd'  => 0,
                    'waitlist_cub'   => 0,
                    'total_booked'   => 0,
                    'total_waitlist' => 0,
                );
            }
        }

        $table = sywat_reg_store_table_name();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT line_index, distance, status, COUNT(*) AS cnt
                 FROM {$table}
                 WHERE tournament_slug = %s AND is_deleted = 0 AND is_historical = 0
                 GROUP BY line_index, distance, status",
                $t_slug
            )
        );

        if ( is_array( $rows ) ) {
            foreach ( $rows as $r ) {
                $status_clean = trim( (string) $r->status );
                if ( strcasecmp( $status_clean, 'Cancelled' ) === 0 ) {
                    continue;
                }

                $l_idx = (string) $r->line_index;
                if ( ! isset( $counts[ $l_idx ] ) ) {
                    $counts[ $l_idx ] = array(
                        'booked_20yd'    => 0,
                        'booked_cub'     => 0,
                        'waitlist_20yd'  => 0,
                        'waitlist_cub'   => 0,
                        'total_booked'   => 0,
                        'total_waitlist' => 0,
                    );
                }

                $cnt  = intval( $r->cnt );
                $dist = sywat_reg_store_normalize_distance( $r->distance );

                if ( strcasecmp( $status_clean, 'Waitlist' ) === 0 ) {
                    if ( $dist === 'Cub' ) {
                        $counts[ $l_idx ]['waitlist_cub'] += $cnt;
                    } else {
                        $counts[ $l_idx ]['waitlist_20yd'] += $cnt;
                    }
                    $counts[ $l_idx ]['total_waitlist'] += $cnt;
                } else {
                    if ( $dist === 'Cub' ) {
                        $counts[ $l_idx ]['booked_cub'] += $cnt;
                    } else {
                        $counts[ $l_idx ]['booked_20yd'] += $cnt;
                    }
                    $counts[ $l_idx ]['total_booked'] += $cnt;
                }
            }
        }

        return $counts;
    }
}

if ( ! function_exists( 'sywat_reg_store_sync_legacy_master_option' ) ) {
    /**
     * Synchronize the backward-compatible sywat_registrations_{slug} option (autoload = false)
     * from authoritative non-deleted rows in {$wpdb->prefix}sywat_registrations.
     * Must be called while holding the tournament lock.
     *
     * @param string $tourn_name Tournament name or slug.
     * @return void
     */
    function sywat_reg_store_sync_legacy_master_option( $tourn_name ) {
        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' ) {
            return;
        }

        $master_map = sywat_reg_store_get_tournament_records(
            $tourn_name,
            array(
                'exclude_historical' => false,
                'keyed_by_id'        => true,
            )
        );

        $master_key = 'sywat_registrations_' . $t_slug;
        update_option( $master_key, $master_map, false );
        wp_cache_delete( $master_key, 'options' );
    }
}

if ( ! function_exists( 'sywat_reg_store_upsert_record' ) ) {
    /**
     * Atomically insert or update a single registration record under a tournament-scoped lock
     * with SELECT ... FOR UPDATE row isolation and optional optimistic-locking version enforcement.
     *
     * @param array $reg  Registration array ('id' and 'tournament' required).
     * @param array $args Optional settings:
     *                    - 'expected_version' (int|null): Reject with 'stale_write' if current DB version differs.
     *                    - 'defer_master_sync' (bool): Skip rebuilding sywat_registrations_{slug} (used inside batches).
     *                    - 'manage_transaction' (bool): Default true; set false when caller manages outer transaction.
     *                    - 'sync_scores_map' (bool): Also update sywat_scores_{slug} option (autoload = false).
     *                    - 'tournaments_map' (array|null): Optional pre-fetched sywat_tournaments_list.
     * @return array      Result array ('success', 'code', 'version', 'updated_at', 'record', 'message').
     */
    function sywat_reg_store_upsert_record( $reg, $args = array() ) {
        global $wpdb;

        if ( ! is_array( $reg ) || empty( $reg['id'] ) || empty( $reg['tournament'] ) ) {
            return array(
                'success' => false,
                'code'    => 'invalid_payload',
                'message' => 'Missing archer ID or tournament name.',
            );
        }

        $tourn_name = trim( (string) $reg['tournament'] );
        $t_slug     = sanitize_title( $tourn_name );
        $reg_id     = substr( trim( (string) $reg['id'] ), 0, 128 );

        if ( $t_slug === '' || $reg_id === '' ) {
            return array(
                'success' => false,
                'code'    => 'invalid_payload',
                'message' => 'Invalid archer ID or tournament name.',
            );
        }

        sywat_reg_store_ensure_tournament_seeded(
            $tourn_name,
            isset( $args['tournaments_map'] ) ? $args['tournaments_map'] : null
        );

        if ( ! sywat_reg_store_acquire_lock( $t_slug, 5 ) ) {
            return array(
                'success' => false,
                'code'    => 'lock_timeout',
                'message' => 'Another staff member is saving right now — please try again in a moment.',
            );
        }

        $manage_tx        = ! isset( $args['manage_transaction'] ) || ! empty( $args['manage_transaction'] );
        $expected_version = isset( $args['expected_version'] ) && $args['expected_version'] !== null && $args['expected_version'] !== ''
            ? intval( $args['expected_version'] )
            : null;
        $defer_master     = ! empty( $args['defer_master_sync'] );
        $sync_scores      = ! empty( $args['sync_scores_map'] );
        $tournaments_map  = isset( $args['tournaments_map'] ) && is_array( $args['tournaments_map'] ) ? $args['tournaments_map'] : null;

        $table = sywat_reg_store_table_name();

        if ( $manage_tx ) {
            sywat_reg_store_begin_transaction();
        }

        try {
            $existing = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT id, version, is_deleted, record_json FROM {$table} WHERE tournament_slug = %s AND reg_id = %s FOR UPDATE",
                    $t_slug,
                    $reg_id
                )
            );

            if ( $existing && intval( $existing->is_deleted ) === 0 && null !== $expected_version && $expected_version > 0 ) {
                $db_ver = intval( $existing->version );
                if ( $db_ver !== $expected_version ) {
                    if ( $manage_tx ) {
                        sywat_reg_store_rollback_transaction();
                    }
                    $cur_decoded = json_decode( (string) $existing->record_json, true );
                    if ( is_array( $cur_decoded ) ) {
                        $cur_decoded['version'] = $db_ver;
                    }
                    return array(
                        'success'         => false,
                        'code'            => 'stale_write',
                        'current_version' => $db_ver,
                        'current_record'  => is_array( $cur_decoded ) ? $cur_decoded : null,
                        'message'         => 'Updated by another staff member — refresh row.',
                    );
                }
            }

            $new_ver = $existing ? ( intval( $existing->version ) + 1 ) : 1;
            $now_utc = gmdate( 'Y-m-d H:i:s' );
            $tuple   = sywat_reg_store_prepare_row_tuple( $reg, $tournaments_map, $new_ver, $now_utc );

            if ( ! $tuple ) {
                if ( $manage_tx ) {
                    sywat_reg_store_rollback_transaction();
                }
                return array(
                    'success' => false,
                    'code'    => 'encode_failed',
                    'message' => 'Unable to encode registration record.',
                );
            }

            if ( $existing ) {
                $updated = $wpdb->update(
                    $table,
                    array(
                        'tournament_name' => $tuple['tournament_name'],
                        'shop_id'         => $tuple['shop_id'],
                        'line_index'      => $tuple['line_index'],
                        'family_id'       => $tuple['family_id'],
                        'archer_name'     => $tuple['archer_name'],
                        'distance'        => $tuple['distance'],
                        'status'          => $tuple['status'],
                        'score'           => $tuple['score'],
                        'x_count'         => $tuple['x_count'],
                        'is_inc'          => $tuple['is_inc'],
                        'is_historical'   => $tuple['is_historical'],
                        'is_deleted'      => 0,
                        'version'         => $new_ver,
                        'updated_at'      => $now_utc,
                        'record_json'     => $tuple['record_json'],
                    ),
                    array( 'id' => intval( $existing->id ) ),
                    array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' ),
                    array( '%d' )
                );

                if ( false === $updated ) {
                    if ( $manage_tx ) {
                        sywat_reg_store_rollback_transaction();
                    }
                    return array(
                        'success' => false,
                        'code'    => 'db_update_error',
                        'message' => 'Database error while updating registration.',
                    );
                }
            } else {
                $inserted = $wpdb->insert(
                    $table,
                    array(
                        'tournament_slug' => $tuple['tournament_slug'],
                        'reg_id'          => $tuple['reg_id'],
                        'tournament_name' => $tuple['tournament_name'],
                        'shop_id'         => $tuple['shop_id'],
                        'line_index'      => $tuple['line_index'],
                        'family_id'       => $tuple['family_id'],
                        'archer_name'     => $tuple['archer_name'],
                        'distance'        => $tuple['distance'],
                        'status'          => $tuple['status'],
                        'score'           => $tuple['score'],
                        'x_count'         => $tuple['x_count'],
                        'is_inc'          => $tuple['is_inc'],
                        'is_historical'   => $tuple['is_historical'],
                        'is_deleted'      => 0,
                        'version'         => $new_ver,
                        'created_at'      => $tuple['created_at'],
                        'updated_at'      => $now_utc,
                        'record_json'     => $tuple['record_json'],
                    ),
                    array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
                );

                if ( false === $inserted ) {
                    if ( $manage_tx ) {
                        sywat_reg_store_rollback_transaction();
                    }
                    return array(
                        'success' => false,
                        'code'    => 'db_insert_error',
                        'message' => 'Database error while saving new registration.',
                    );
                }
            }

            if ( $manage_tx ) {
                sywat_reg_store_commit_transaction();
            }

            $saved_record = $tuple['record'];
            $opt_key      = 'sywat_t_' . $t_slug . '_' . $reg_id;
            update_option( $opt_key, $saved_record, false );
            wp_cache_delete( $opt_key, 'options' );

            if ( $sync_scores ) {
                $scores_key = 'sywat_scores_' . $t_slug;
                wp_cache_delete( $scores_key, 'options' );
                $scores_map = get_option( $scores_key, array() );
                $scores_map = is_array( $scores_map ) ? $scores_map : array();
                $scores_map[ $reg_id ] = array(
                    'score'    => $tuple['score'],
                    'xs'       => $tuple['x_count'],
                    'is_inc'   => $tuple['is_inc'],
                    'saved_at' => current_time( 'mysql' ),
                );
                update_option( $scores_key, $scores_map, false );
                wp_cache_delete( $scores_key, 'options' );
            }

            if ( ! $defer_master ) {
                sywat_reg_store_sync_legacy_master_option( $tourn_name );
            }

            return array(
                'success'    => true,
                'code'       => 'saved',
                'version'    => $new_ver,
                'updated_at' => $now_utc,
                'record'     => $saved_record,
                'message'    => 'Saved.',
            );
        } finally {
            sywat_reg_store_release_lock( $t_slug );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_upsert_batch' ) ) {
    /**
     * Atomically save multiple registration records for a tournament inside a nested-safe transaction
     * and tournament lock, performing a single consolidated master-option sync on commit.
     *
     * @param string $tourn_name Tournament display name.
     * @param array  $records    List of registration arrays.
     * @param array  $args       Optional settings ('tournaments_map', 'expected_versions' map keyed by reg_id).
     * @return array             Summary ('success', 'saved_records', 'message', 'code').
     */
    function sywat_reg_store_upsert_batch( $tourn_name, $records, $args = array() ) {
        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' || ! is_array( $records ) ) {
            return array(
                'success'       => false,
                'code'          => 'invalid_batch',
                'saved_records' => array(),
                'message'       => 'Invalid batch registration payload.',
            );
        }

        if ( empty( $records ) ) {
            return array(
                'success'       => true,
                'code'          => 'empty_batch',
                'saved_records' => array(),
                'message'       => 'No changes to save.',
            );
        }

        $tournaments_map   = isset( $args['tournaments_map'] ) && is_array( $args['tournaments_map'] ) ? $args['tournaments_map'] : null;
        $expected_versions = isset( $args['expected_versions'] ) && is_array( $args['expected_versions'] ) ? $args['expected_versions'] : array();

        sywat_reg_store_ensure_tournament_seeded( $tourn_name, $tournaments_map );

        if ( ! sywat_reg_store_acquire_lock( $t_slug, 8 ) ) {
            return array(
                'success'       => false,
                'code'          => 'lock_timeout',
                'saved_records' => array(),
                'message'       => 'Another staff member is saving right now — please try again in a moment.',
            );
        }

        $saved_records = array();
        sywat_reg_store_begin_transaction();

        try {
            foreach ( $records as $reg ) {
                if ( ! is_array( $reg ) || empty( $reg['id'] ) ) {
                    continue;
                }
                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = $tourn_name;
                }

                $rid     = (string) $reg['id'];
                $exp_ver = isset( $expected_versions[ $rid ] ) ? intval( $expected_versions[ $rid ] ) : null;

                $res = sywat_reg_store_upsert_record(
                    $reg,
                    array(
                        'expected_version'   => $exp_ver,
                        'defer_master_sync'  => true,
                        'manage_transaction' => false,
                        'tournaments_map'    => $tournaments_map,
                    )
                );

                if ( empty( $res['success'] ) ) {
                    sywat_reg_store_rollback_transaction();
                    return array(
                        'success'         => false,
                        'code'            => isset( $res['code'] ) ? $res['code'] : 'batch_failed',
                        'failed_reg_id'   => $rid,
                        'current_version' => isset( $res['current_version'] ) ? $res['current_version'] : null,
                        'saved_records'   => array(),
                        'message'         => ! empty( $res['message'] ) ? $res['message'] : 'Unable to save registration batch.',
                    );
                }

                $saved_records[ $rid ] = $res['record'];
            }

            sywat_reg_store_commit_transaction();
            sywat_reg_store_sync_legacy_master_option( $tourn_name );

            return array(
                'success'       => true,
                'code'          => 'saved',
                'saved_records' => $saved_records,
                'message'       => 'Batch saved.',
            );
        } finally {
            sywat_reg_store_release_lock( $t_slug );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_delete_record' ) ) {
    /**
     * Soft-delete a registration record (is_deleted = 1, version + 1, updated_at = UTC now)
     * inside the tournament lock so live delta polling removes the row on all other staff screens,
     * while removing the entry from backward-compatible wp_options keys.
     * Supports both ( $tourn_name, $reg_id, $args ) and single-argument ( $reg_id ) signatures.
     *
     * @param string $tourn_name_or_id Tournament name/slug (or registration ID when $reg_id is empty).
     * @param string $reg_id           Optional registration ID to delete.
     * @param array  $args             Optional ('expected_version' => int|null, 'defer_master_sync' => bool).
     * @return array                   Result ('success', 'code', 'deleted_record', 'message').
     */
    function sywat_reg_store_delete_record( $tourn_name_or_id, $reg_id = '', $args = array() ) {
        global $wpdb;

        if ( ! sywat_reg_store_ensure_ready() ) {
            return array(
                'success' => false,
                'code'    => 'store_unavailable',
                'message' => 'Registration store is unavailable.',
            );
        }

        $table = sywat_reg_store_table_name();

        if ( trim( (string) $reg_id ) === '' ) {
            $clean_id = substr( trim( (string) $tourn_name_or_id ), 0, 128 );
            if ( $clean_id === '' ) {
                return array(
                    'success' => false,
                    'code'    => 'invalid_payload',
                    'message' => 'Missing archer ID.',
                );
            }
            $lookup = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT tournament_slug, tournament_name FROM {$table} WHERE reg_id = %s LIMIT 1",
                    $clean_id
                )
            );
            $tourn_name = ( $lookup && ! empty( $lookup->tournament_name ) )
                ? (string) $lookup->tournament_name
                : ( $lookup && ! empty( $lookup->tournament_slug ) ? (string) $lookup->tournament_slug : '' );
            $t_slug     = ( $lookup && ! empty( $lookup->tournament_slug ) ) ? (string) $lookup->tournament_slug : '';

            if ( $t_slug === '' ) {
                return array(
                    'success'        => true,
                    'code'           => 'not_found',
                    'deleted_record' => null,
                    'message'        => 'Archer removed.',
                );
            }
        } else {
            $tourn_name = (string) $tourn_name_or_id;
            $t_slug     = sanitize_title( $tourn_name );
            $clean_id   = substr( trim( (string) $reg_id ), 0, 128 );

            if ( $t_slug === '' || $clean_id === '' ) {
                return array(
                    'success' => false,
                    'code'    => 'invalid_payload',
                    'message' => 'Missing tournament or archer ID.',
                );
            }

            sywat_reg_store_ensure_tournament_seeded( $tourn_name );
        }

        if ( ! sywat_reg_store_acquire_lock( $t_slug, 5 ) ) {
            return array(
                'success' => false,
                'code'    => 'lock_timeout',
                'message' => 'Another staff member is saving right now — please try again in a moment.',
            );
        }

        $expected_version = isset( $args['expected_version'] ) && $args['expected_version'] !== null && $args['expected_version'] !== ''
            ? intval( $args['expected_version'] )
            : null;
        $defer_master     = ! empty( $args['defer_master_sync'] );

        sywat_reg_store_begin_transaction();

        try {
            $existing = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT id, version, is_deleted, record_json FROM {$table} WHERE tournament_slug = %s AND reg_id = %s FOR UPDATE",
                    $t_slug,
                    $clean_id
                )
            );

            $prev_record = null;

            if ( $existing ) {
                $db_ver = intval( $existing->version );
                if ( intval( $existing->is_deleted ) === 0 && null !== $expected_version && $expected_version > 0 && $db_ver !== $expected_version ) {
                    sywat_reg_store_rollback_transaction();
                    return array(
                        'success'         => false,
                        'code'            => 'stale_write',
                        'current_version' => $db_ver,
                        'message'         => 'Updated by another staff member — refresh row.',
                    );
                }

                $decoded     = json_decode( (string) $existing->record_json, true );
                $prev_record = is_array( $decoded ) ? $decoded : null;
                $now_utc     = gmdate( 'Y-m-d H:i:s' );

                $wpdb->update(
                    $table,
                    array(
                        'is_deleted' => 1,
                        'version'    => $db_ver + 1,
                        'updated_at' => $now_utc,
                    ),
                    array( 'id' => intval( $existing->id ) ),
                    array( '%d', '%d', '%s' ),
                    array( '%d' )
                );
            }

            sywat_reg_store_commit_transaction();

            $opt_key = 'sywat_t_' . $t_slug . '_' . $clean_id;
            delete_option( $opt_key );
            wp_cache_delete( $opt_key, 'options' );

            if ( ! $defer_master ) {
                sywat_reg_store_sync_legacy_master_option( $tourn_name );
            }

            return array(
                'success'        => true,
                'code'           => 'deleted',
                'deleted_record' => $prev_record,
                'message'        => 'Archer removed.',
            );
        } finally {
            sywat_reg_store_release_lock( $t_slug );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_delete_records_batch' ) ) {
    /**
     * Soft-delete multiple registration IDs in a set-based SQL UPDATE (is_deleted = 1, version + 1,
     * updated_at = UTC now) while cleaning up legacy wp_options keys and syncing each affected
     * tournament's master option once.
     *
     * @param array  $reg_ids    List of registration ID strings to delete.
     * @param string $tourn_name Optional tournament display name/slug scope.
     * @return array             Result ('success', 'deleted', 'message').
     */
    function sywat_reg_store_delete_records_batch( $reg_ids, $tourn_name = '' ) {
        global $wpdb;

        if ( ! is_array( $reg_ids ) || empty( $reg_ids ) ) {
            return array(
                'success' => true,
                'deleted' => 0,
                'message' => 'No records to delete.',
            );
        }

        if ( ! sywat_reg_store_ensure_ready() ) {
            return array(
                'success' => false,
                'deleted' => 0,
                'message' => 'Registration store is unavailable.',
            );
        }

        $clean_ids = array();
        foreach ( $reg_ids as $rid ) {
            $trimmed = substr( trim( (string) $rid ), 0, 128 );
            if ( $trimmed !== '' ) {
                $clean_ids[ $trimmed ] = $trimmed;
            }
        }

        if ( empty( $clean_ids ) ) {
            return array(
                'success' => true,
                'deleted' => 0,
                'message' => 'No valid registration IDs provided.',
            );
        }

        $table   = sywat_reg_store_table_name();
        $id_list = array_values( $clean_ids );
        $t_slug  = sanitize_title( (string) $tourn_name );

        // Resolve affected tournaments so legacy wp_options keys and master maps stay synchronized
        $affected_tourns = array();
        $rows_by_tourn   = array();

        foreach ( array_chunk( $id_list, 250 ) as $id_chunk ) {
            $in_placeholders = implode( ', ', array_fill( 0, count( $id_chunk ), '%s' ) );
            $sql             = "SELECT tournament_slug, tournament_name, reg_id FROM {$table} WHERE reg_id IN ({$in_placeholders}) AND is_deleted = 0";
            $params          = $id_chunk;
            if ( $t_slug !== '' ) {
                $sql     .= ' AND tournament_slug = %s';
                $params[] = $t_slug;
            }
            $found_rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
            if ( is_array( $found_rows ) ) {
                foreach ( $found_rows as $fr ) {
                    $ts = (string) $fr->tournament_slug;
                    $tn = ! empty( $fr->tournament_name ) ? (string) $fr->tournament_name : $ts;
                    $affected_tourns[ $ts ] = $tn;
                    $rows_by_tourn[ $ts ][] = (string) $fr->reg_id;
                }
            }
        }

        $now_utc       = gmdate( 'Y-m-d H:i:s' );
        $deleted_total = 0;

        sywat_reg_store_begin_transaction();

        try {
            foreach ( array_chunk( $id_list, 250 ) as $id_chunk ) {
                $in_placeholders = implode( ', ', array_fill( 0, count( $id_chunk ), '%s' ) );
                $sql             = "UPDATE {$table} SET is_deleted = 1, version = version + 1, updated_at = %s WHERE reg_id IN ({$in_placeholders}) AND is_deleted = 0";
                $params          = array_merge( array( $now_utc ), $id_chunk );
                if ( $t_slug !== '' ) {
                    $sql     .= ' AND tournament_slug = %s';
                    $params[] = $t_slug;
                }
                $affected = $wpdb->query( $wpdb->prepare( $sql, $params ) );
                if ( is_numeric( $affected ) ) {
                    $deleted_total += intval( $affected );
                }
            }

            sywat_reg_store_commit_transaction();
        } catch ( \Throwable $e ) {
            sywat_reg_store_rollback_transaction();
            return array(
                'success' => false,
                'deleted' => 0,
                'message' => 'Database error during batch deletion: ' . $e->getMessage(),
            );
        }

        foreach ( $rows_by_tourn as $ts => $del_ids ) {
            foreach ( $del_ids as $did ) {
                $opt_key = 'sywat_t_' . $ts . '_' . $did;
                delete_option( $opt_key );
                wp_cache_delete( $opt_key, 'options' );
            }
            $tn = isset( $affected_tourns[ $ts ] ) ? $affected_tourns[ $ts ] : $ts;
            sywat_reg_store_sync_legacy_master_option( $tn );
        }

        return array(
            'success' => true,
            'deleted' => $deleted_total,
            'message' => 'Batch deleted.',
        );
    }
}

if ( ! function_exists( 'sywat_reg_store_purge_tournament' ) ) {
    /**
     * Permanently purge rows for a tournament (either all rows when deleting a tournament,
     * or strictly historical rows during a historical re-import/purge).
     *
     * @param string $tourn_name      Tournament display name or slug.
     * @param bool   $historical_only True to purge only is_historical = 1 rows.
     * @return bool
     */
    function sywat_reg_store_purge_tournament( $tourn_name, $historical_only = false ) {
        global $wpdb;

        if ( ! sywat_reg_store_ensure_ready() ) {
            return false;
        }

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' ) {
            return false;
        }

        if ( ! sywat_reg_store_acquire_lock( $t_slug, 8 ) ) {
            return false;
        }

        $table = sywat_reg_store_table_name();

        try {
            if ( $historical_only ) {
                $res = $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$table} WHERE tournament_slug = %s AND is_historical = 1",
                        $t_slug
                    )
                );
            } else {
                $res = $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$table} WHERE tournament_slug = %s",
                        $t_slug
                    )
                );
                $seeded_map = get_option( 'sywat_reg_store_seeded_slugs', array() );
                if ( is_array( $seeded_map ) && isset( $seeded_map[ $t_slug ] ) ) {
                    unset( $seeded_map[ $t_slug ] );
                    update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );
                }
            }

            return ( false !== $res );
        } finally {
            sywat_reg_store_release_lock( $t_slug );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_get_changes_since' ) ) {
    /**
     * Lightweight sub-10ms delta sync query for live multi-volunteer screens (Check-In Desk,
     * Score Entry, Volunteer Hub). Returns only records updated or deleted at or after $since_utc.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @param string $since_utc  UTC MySQL timestamp ('Y-m-d H:i:s') from previous sync.
     * @param string $shop_id    Optional shop_id SQL filter.
     * @return array             Payload ('server_timestamp', 'updated_records', 'deleted_ids').
     */
    function sywat_reg_store_get_changes_since( $tourn_name, $since_utc, $shop_id = '' ) {
        global $wpdb;

        $server_now = gmdate( 'Y-m-d H:i:s' );
        $t_slug     = sanitize_title( (string) $tourn_name );

        if ( $t_slug === '' || ! sywat_reg_store_ensure_ready() ) {
            return array(
                'server_timestamp' => $server_now,
                'updated_records'  => array(),
                'deleted_ids'      => array(),
            );
        }

        $clean_since = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', trim( (string) $since_utc ) )
            ? trim( (string) $since_utc )
            : $server_now;

        $table      = sywat_reg_store_table_name();
        $clauses    = array( 'tournament_slug = %s', 'is_historical = 0', 'updated_at >= %s' );
        $params     = array( $t_slug, $clean_since );
        $clean_shop = sanitize_key( (string) $shop_id );

        if ( $clean_shop !== '' ) {
            $clauses[] = 'shop_id = %s';
            $params[]  = $clean_shop;
        }

        $sql  = "SELECT reg_id, is_deleted, version, updated_at, shop_id, record_json FROM {$table} WHERE " . implode( ' AND ', $clauses ) . ' ORDER BY updated_at ASC, id ASC';
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

        $updated = array();
        $deleted = array();

        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                if ( intval( $row->is_deleted ) === 1 ) {
                    $deleted[] = (string) $row->reg_id;
                    continue;
                }
                $hydrated = sywat_reg_store_hydrate_db_row( $row );
                if ( $hydrated ) {
                    $updated[] = $hydrated;
                }
            }
        }

        return array(
            'server_timestamp' => $server_now,
            'updated_records'  => $updated,
            'deleted_ids'      => $deleted,
        );
    }
}
