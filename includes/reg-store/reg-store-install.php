<?php
/**
 * Sub-Module: Atomic Registration Store — On-Demand Install & Backfill Layer
 * Path: includes/reg-store/reg-store-install.php
 * Description: On-demand dbDelta() table installer (including the idx_reg_id composite index for O(1) single-argument reg_id lookups and batch soft-deletes) and set-based transactional backfill engine for {$wpdb->prefix}sywat_registrations. Lazy-loaded only when schema installation or legacy tournament seeding is pending so zero DDL or migration code is parsed during live weekend requests.
 * Compliance: Pure install/migration layer — set-based multi-row SQL inserts inside explicit transactions, zero DB/option calls inside loops, post-commit option updates with autoload = false on dynamic maps, zero HTML/CSS/JS output, zero output at file-include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_reg_store_install_schema' ) ) {
    /**
     * Create or upgrade the {$wpdb->prefix}sywat_registrations InnoDB table and composite indexes via dbDelta().
     *
     * @return bool True if the table exists after execution, false otherwise.
     */
    function sywat_reg_store_install_schema() {
        global $wpdb;

        $table = function_exists( 'sywat_reg_store_table_name' )
            ? sywat_reg_store_table_name()
            : ( $wpdb->prefix . 'sywat_registrations' );

        $schema_ver      = defined( 'SYWAT_REG_STORE_SCHEMA_VERSION' ) ? SYWAT_REG_STORE_SCHEMA_VERSION : '1.1.0';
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
            KEY idx_reg_id (reg_id,is_deleted),
            KEY idx_tourn_line_status (tournament_slug,is_deleted,line_index,status,distance),
            KEY idx_shop_tourn (shop_id,tournament_slug,is_deleted),
            KEY idx_tourn_delta (tournament_slug,updated_at),
            KEY idx_active_non_hist (is_historical,is_deleted,tournament_slug)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $found === $table ) {
            update_option( 'sywat_reg_store_schema_ver', $schema_ver, true );
            return true;
        }

        return false;
    }
}

if ( ! function_exists( 'sywat_reg_store_bulk_insert_tuples' ) ) {
    /**
     * Batch-insert normalized registration tuples in 250-row multi-value SQL statements
     * inside a single explicit MySQL transaction (zero non-SQL side-effects inside transaction).
     *
     * @param array $tuples Prepared row tuples from sywat_reg_store_prepare_row_tuple().
     * @return bool         True on COMMIT, false on ROLLBACK.
     */
    function sywat_reg_store_bulk_insert_tuples( $tuples ) {
        global $wpdb;

        if ( empty( $tuples ) || ! is_array( $tuples ) ) {
            return true;
        }

        $table  = function_exists( 'sywat_reg_store_table_name' )
            ? sywat_reg_store_table_name()
            : ( $wpdb->prefix . 'sywat_registrations' );
        $chunks = array_chunk( $tuples, 250 );

        $wpdb->query( 'START TRANSACTION' );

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
                version = VALUES(version),
                updated_at = VALUES(updated_at),
                record_json = VALUES(record_json)";

            $inserted = $wpdb->query( $wpdb->prepare( $sql, $values ) );
            if ( false === $inserted ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
        }

        $wpdb->query( 'COMMIT' );
        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_backfill_active_tournaments' ) ) {
    /**
     * Perform one-time bulk backfill of all active (non-historical) tournament registrations
     * from wp_options into {$wpdb->prefix}sywat_registrations using bulk SQL reads, O(1) tuple
     * preparation, set-based transactional writes, and strictly post-commit option updates.
     *
     * @return bool True on completion, false on database error.
     */
    function sywat_reg_store_backfill_active_tournaments() {
        global $wpdb;

        if ( ! function_exists( 'sywat_reg_store_build_tournament_index' ) || ! function_exists( 'sywat_reg_store_prepare_row_tuple' ) ) {
            return false;
        }

        $tournaments = get_option( 'sywat_tournaments_list', array() );
        $tournaments = is_array( $tournaments ) ? $tournaments : array();
        $seeded_map  = get_option( 'sywat_reg_store_seeded_slugs', array() );
        $seeded_map  = is_array( $seeded_map ) ? $seeded_map : array();

        $tournament_index = sywat_reg_store_build_tournament_index( $tournaments );
        $now_utc          = gmdate( 'Y-m-d H:i:s' );

        $like_clauses     = array();
        $like_params      = array();
        $slug_to_name     = array();
        $master_opt_names = array();

        foreach ( $tournaments as $t_name => $t_data ) {
            if ( is_array( $t_data ) && ! empty( $t_data['historical_import'] ) ) {
                continue;
            }
            $clean_name = trim( (string) $t_name );
            $t_slug     = sanitize_title( $clean_name );
            if ( $t_slug === '' || isset( $slug_to_name[ $t_slug ] ) ) {
                continue;
            }
            $slug_to_name[ $t_slug ]                              = $clean_name;
            $like_clauses[]                                       = 'option_name LIKE %s';
            $like_params[]                                        = $wpdb->esc_like( 'sywat_t_' . $t_slug . '_' ) . '%';
            $master_opt_names[ 'sywat_registrations_' . $t_slug ] = $t_slug;
            $seeded_map[ $t_slug ]                                = 1;
        }

        $tuples = array();
        $seen   = array();

        // Bulk Read 1: Per-record sywat_t_{slug}_% options across all active tournaments
        if ( ! empty( $like_clauses ) ) {
            $query_params   = $like_params;
            $query_params[] = '%\\_hist\\_%';

            $sql  = "SELECT option_value FROM {$wpdb->options} WHERE (" . implode( ' OR ', $like_clauses ) . ') AND option_name NOT LIKE %s';
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ) );

            if ( is_array( $rows ) ) {
                foreach ( $rows as $row ) {
                    $reg = maybe_unserialize( $row->option_value );
                    if ( ! is_array( $reg ) || empty( $reg['id'] ) || empty( $reg['tournament'] ) ) {
                        continue;
                    }
                    $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                    $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournament_index, $ver, $now_utc );
                    if ( $tuple ) {
                        $dedup_key = $tuple['tournament_slug'] . '|' . $tuple['reg_id'];
                        if ( ! isset( $seen[ $dedup_key ] ) ) {
                            $seen[ $dedup_key ] = true;
                            $tuples[]           = $tuple;
                        }
                    }
                }
            }
        }

        // Bulk Read 2: Single IN (...) query for fallback sywat_registrations_{slug} master maps (zero get_option in loops)
        if ( ! empty( $master_opt_names ) ) {
            $opt_keys        = array_keys( $master_opt_names );
            $in_placeholders = implode( ', ', array_fill( 0, count( $opt_keys ), '%s' ) );
            $master_sql      = "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$in_placeholders})";
            $master_rows     = $wpdb->get_results( $wpdb->prepare( $master_sql, $opt_keys ) );

            if ( is_array( $master_rows ) ) {
                foreach ( $master_rows as $m_row ) {
                    $opt_name   = isset( $m_row->option_name ) ? (string) $m_row->option_name : '';
                    $t_slug     = isset( $master_opt_names[ $opt_name ] ) ? $master_opt_names[ $opt_name ] : '';
                    $tourn_name = ( $t_slug !== '' && isset( $slug_to_name[ $t_slug ] ) ) ? $slug_to_name[ $t_slug ] : '';
                    if ( $t_slug === '' || $tourn_name === '' ) {
                        continue;
                    }

                    $master_regs = maybe_unserialize( $m_row->option_value );
                    if ( ! is_array( $master_regs ) || empty( $master_regs ) ) {
                        continue;
                    }

                    foreach ( $master_regs as $reg ) {
                        if ( ! is_array( $reg ) || empty( $reg['id'] ) ) {
                            continue;
                        }
                        $rid       = substr( trim( (string) $reg['id'] ), 0, 128 );
                        $dedup_key = $t_slug . '|' . $rid;
                        if ( $rid === '' || isset( $seen[ $dedup_key ] ) ) {
                            continue;
                        }
                        if ( empty( $reg['tournament'] ) ) {
                            $reg['tournament'] = $tourn_name;
                        }
                        $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                        $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournament_index, $ver, $now_utc );
                        if ( $tuple ) {
                            $seen[ $dedup_key ] = true;
                            $tuples[]           = $tuple;
                        }
                    }
                }
            }
        }

        if ( ! sywat_reg_store_bulk_insert_tuples( $tuples ) ) {
            return false;
        }

        // Strictly post-commit option updates
        update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );
        update_option( 'sywat_reg_store_backfill_v1_done', '1', true );

        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_seed_single_tournament' ) ) {
    /**
     * Seed a single legacy or newly imported tournament from wp_options into {$wpdb->prefix}sywat_registrations
     * using bulk reads, set-based transactional insert, and post-commit seeded-slug tracking.
     *
     * @param string     $tourn_name      Tournament display name.
     * @param array|null $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @return bool                       True on success, false on invalid input or DB error.
     */
    function sywat_reg_store_seed_single_tournament( $tourn_name, $tournaments_map = null ) {
        global $wpdb;

        if ( ! function_exists( 'sywat_reg_store_build_tournament_index' ) || ! function_exists( 'sywat_reg_store_prepare_row_tuple' ) ) {
            return false;
        }

        $clean_name = trim( (string) $tourn_name );
        $t_slug     = sanitize_title( $clean_name );
        if ( $t_slug === '' ) {
            return false;
        }

        $seeded_map = get_option( 'sywat_reg_store_seeded_slugs', array() );
        $seeded_map = is_array( $seeded_map ) ? $seeded_map : array();
        if ( ! empty( $seeded_map[ $t_slug ] ) ) {
            return true;
        }

        $map = is_array( $tournaments_map ) ? $tournaments_map : get_option( 'sywat_tournaments_list', array() );
        $map = is_array( $map ) ? $map : array();

        $tournament_index = sywat_reg_store_build_tournament_index( $map );
        $now_utc          = gmdate( 'Y-m-d H:i:s' );
        $prefix           = 'sywat_t_' . $t_slug . '_';

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( $prefix ) . '%'
            )
        );

        $tuples = array();
        $seen   = array();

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
                $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournament_index, $ver, $now_utc );
                if ( $tuple && ! isset( $seen[ $tuple['reg_id'] ] ) ) {
                    $seen[ $tuple['reg_id'] ] = true;
                    $tuples[]                 = $tuple;
                }
            }
        }

        $master_regs = get_option( 'sywat_registrations_' . $t_slug, array() );
        if ( is_array( $master_regs ) && ! empty( $master_regs ) ) {
            foreach ( $master_regs as $reg ) {
                if ( ! is_array( $reg ) || empty( $reg['id'] ) ) {
                    continue;
                }
                $rid = substr( trim( (string) $reg['id'] ), 0, 128 );
                if ( $rid === '' || isset( $seen[ $rid ] ) ) {
                    continue;
                }
                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = $clean_name;
                }
                $ver   = isset( $reg['version'] ) ? max( 1, intval( $reg['version'] ) ) : 1;
                $tuple = sywat_reg_store_prepare_row_tuple( $reg, $tournament_index, $ver, $now_utc );
                if ( $tuple ) {
                    $seen[ $rid ] = true;
                    $tuples[]     = $tuple;
                }
            }
        }

        if ( ! sywat_reg_store_bulk_insert_tuples( $tuples ) ) {
            return false;
        }

        // Strictly post-commit option update (autoload = false)
        $seeded_map[ $t_slug ] = 1;
        update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );

        return true;
    }
}
