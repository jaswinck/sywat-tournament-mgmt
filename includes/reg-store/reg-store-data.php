<?php
/**
 * Sub-Module: Atomic Registration Store — Pure Runtime Data Layer
 * Path: includes/reg-store/reg-store-data.php
 * Description: Pure InnoDB query, lock, and transaction engine for {$wpdb->prefix}sywat_registrations. Coordinates Check-In, Registration, Waitlist, Roster, Score Entry, Historical Migration, and Tournament Lifecycle via re-entrant per-tournament MySQL locks, nested-safe SAVEPOINT transactions with deferred post-commit option flushing, SELECT ... FOR UPDATE row isolation, version-based optimistic locking (stale-write rejection), shop-scoped SQL queries, single- and two-argument record lookup/deletion overloads, set-based batch upserts and soft-deletes, atomic tournament rename/purge handlers, atomic SQL seat counting, and 2-second-lookback UTC delta sync queries.
 * Compliance: Pure data layer — zero HTML/CSS/JS output, zero dbDelta() DDL definitions, zero pure helper definitions, zero single-row SQL/option calls inside batch loops, zero non-SQL side-effects before outermost COMMIT, zero full-blob re-serialization, zero wp_cache_flush(), autoload = false on all dynamic options, zero output at file-include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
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

if ( ! function_exists( 'sywat_reg_store_get_tournament_index_cached' ) ) {
    /**
     * Retrieve an O(1) tournament lookup index (memoized per PHP request when using stored options).
     *
     * @param array|null $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @return array                      Indexed map with 'by_name' and 'by_slug'.
     */
    function sywat_reg_store_get_tournament_index_cached( $tournaments_map = null ) {
        static $cached_default_index = null;

        if ( ! function_exists( 'sywat_reg_store_build_tournament_index' ) ) {
            return array(
                'by_name' => array(),
                'by_slug' => array(),
            );
        }

        if ( is_array( $tournaments_map ) ) {
            return sywat_reg_store_build_tournament_index( $tournaments_map );
        }

        if ( null === $cached_default_index ) {
            $stored               = get_option( 'sywat_tournaments_list', array() );
            $cached_default_index = sywat_reg_store_build_tournament_index( is_array( $stored ) ? $stored : array() );
        }

        return $cached_default_index;
    }
}

if ( ! function_exists( 'sywat_reg_store_ensure_ready' ) ) {
    /**
     * Verify in memory (zero SQL queries on normal weekend requests) that the InnoDB table schema
     * and active-tournament backfill are initialized. Lazy-loads reg-store-install.php strictly
     * when installation or one-time backfill is pending.
     *
     * @return bool True when the InnoDB table is ready for queries, false otherwise.
     */
    function sywat_reg_store_ensure_ready() {
        static $is_ready = null;

        if ( null !== $is_ready ) {
            return $is_ready;
        }

        $target_ver    = defined( 'SYWAT_REG_STORE_SCHEMA_VERSION' ) ? SYWAT_REG_STORE_SCHEMA_VERSION : '1.0.0';
        $installed_ver = get_option( 'sywat_reg_store_schema_ver', '' );
        $backfill_done = get_option( 'sywat_reg_store_backfill_v1_done', '' );

        if ( $installed_ver !== $target_ver || $backfill_done !== '1' ) {
            $install_file = __DIR__ . '/reg-store-install.php';
            if ( file_exists( $install_file ) ) {
                require_once $install_file;
            }

            if ( $installed_ver !== $target_ver ) {
                if ( ! function_exists( 'sywat_reg_store_install_schema' ) || ! sywat_reg_store_install_schema() ) {
                    $is_ready = false;
                    return false;
                }
            }

            if ( $backfill_done !== '1' && function_exists( 'sywat_reg_store_backfill_active_tournaments' ) ) {
                sywat_reg_store_backfill_active_tournaments();
            }
        }

        $is_ready = true;
        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_lock_state' ) ) {
    /**
     * Track per-request re-entrant lock depth for tournament-scoped MySQL named locks.
     *
     * @param string $op     Operation ('get', 'inc', 'dec').
     * @param string $t_slug Sanitized tournament slug.
     * @return int           Current lock depth for $t_slug.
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
     * Acquire a re-entrant tournament-scoped MySQL mutex so concurrent staff at the same shop
     * serialize cleanly while other shops proceed in parallel without contention.
     *
     * @param string $tourn_name_or_slug Tournament name or sanitized slug.
     * @param int    $timeout_sec        Maximum wait time in seconds.
     * @return bool                      True if lock acquired, false on timeout.
     */
    function sywat_reg_store_acquire_lock( $tourn_name_or_slug, $timeout_sec = 5 ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name_or_slug );
        if ( $t_slug === '' ) {
            return false;
        }

        if ( sywat_reg_store_lock_state( 'get', $t_slug ) > 0 ) {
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
     * Decrement re-entrant depth and release the tournament-scoped MySQL mutex when depth hits zero.
     *
     * @param string $tourn_name_or_slug Tournament name or sanitized slug.
     * @return void
     */
    function sywat_reg_store_release_lock( $tourn_name_or_slug ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name_or_slug );
        if ( $t_slug === '' || sywat_reg_store_lock_state( 'get', $t_slug ) <= 0 ) {
            return;
        }

        if ( sywat_reg_store_lock_state( 'dec', $t_slug ) === 0 ) {
            $lock_key = 'sywat_tlock_' . substr( md5( $t_slug ), 0, 24 );
            $wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock_key ) );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_begin_transaction' ) ) {
    /**
     * Start an outer InnoDB transaction (depth 0 -> 1) or create a nested SAVEPOINT (depth > 1)
     * so nested persistence calls never trigger an implicit early MySQL COMMIT.
     *
     * @return int Active transaction nesting depth.
     */
    function sywat_reg_store_begin_transaction() {
        global $wpdb;

        if ( ! isset( $GLOBALS['sywat_reg_store_tx'] ) || ! is_array( $GLOBALS['sywat_reg_store_tx'] ) ) {
            $GLOBALS['sywat_reg_store_tx'] = array(
                'depth' => 0,
                'queue' => array(),
            );
        }

        $depth = intval( $GLOBALS['sywat_reg_store_tx']['depth'] );

        if ( $depth <= 0 ) {
            $GLOBALS['sywat_reg_store_tx']['depth'] = 1;
            $GLOBALS['sywat_reg_store_tx']['queue'] = array();
            $wpdb->query( 'START TRANSACTION' );
            return 1;
        }

        $next_depth                             = $depth + 1;
        $GLOBALS['sywat_reg_store_tx']['depth'] = $next_depth;
        $wpdb->query( 'SAVEPOINT sywat_sp_' . $next_depth );

        return $next_depth;
    }
}

if ( ! function_exists( 'sywat_reg_store_commit_transaction' ) ) {
    /**
     * Release a nested SAVEPOINT (depth > 1) or commit the outermost InnoDB transaction (depth 1 -> 0)
     * and flush all queued legacy option/cache side-effects strictly AFTER COMMIT succeeds.
     *
     * @return bool True on successful commit/release, false on SQL COMMIT failure.
     */
    function sywat_reg_store_commit_transaction() {
        global $wpdb;

        if ( empty( $GLOBALS['sywat_reg_store_tx']['depth'] ) ) {
            return true;
        }

        $depth = intval( $GLOBALS['sywat_reg_store_tx']['depth'] );

        if ( $depth > 1 ) {
            $GLOBALS['sywat_reg_store_tx']['depth'] = $depth - 1;
            $wpdb->query( 'RELEASE SAVEPOINT sywat_sp_' . $depth );
            return true;
        }

        $committed = $wpdb->query( 'COMMIT' );
        $queued    = isset( $GLOBALS['sywat_reg_store_tx']['queue'] ) && is_array( $GLOBALS['sywat_reg_store_tx']['queue'] )
            ? $GLOBALS['sywat_reg_store_tx']['queue']
            : array();

        $GLOBALS['sywat_reg_store_tx']['depth'] = 0;
        $GLOBALS['sywat_reg_store_tx']['queue'] = array();

        if ( false === $committed ) {
            return false;
        }

        if ( ! empty( $queued ) ) {
            $consolidated = array();
            foreach ( $queued as $entry ) {
                $slug = isset( $entry['t_slug'] ) ? (string) $entry['t_slug'] : '';
                if ( $slug === '' ) {
                    continue;
                }
                if ( ! isset( $consolidated[ $slug ] ) ) {
                    $consolidated[ $slug ] = array(
                        'saved'   => array(),
                        'deleted' => array(),
                    );
                }
                if ( ! empty( $entry['saved'] ) && is_array( $entry['saved'] ) ) {
                    foreach ( $entry['saved'] as $rid => $rec ) {
                        $rid_str                                    = (string) $rid;
                        $consolidated[ $slug ]['saved'][ $rid_str ] = $rec;
                        unset( $consolidated[ $slug ]['deleted'][ $rid_str ] );
                    }
                }
                if ( ! empty( $entry['deleted'] ) && is_array( $entry['deleted'] ) ) {
                    foreach ( $entry['deleted'] as $did ) {
                        $did_str                                      = (string) $did;
                        $consolidated[ $slug ]['deleted'][ $did_str ] = $did_str;
                        unset( $consolidated[ $slug ]['saved'][ $did_str ] );
                    }
                }
            }

            foreach ( $consolidated as $slug => $bucket ) {
                sywat_reg_store_flush_legacy_options_post_commit(
                    $slug,
                    $bucket['saved'],
                    array_values( $bucket['deleted'] )
                );
            }
        }

        return true;
    }
}

if ( ! function_exists( 'sywat_reg_store_rollback_transaction' ) ) {
    /**
     * Roll back to a nested SAVEPOINT (depth > 1) or roll back the entire outer InnoDB transaction
     * (depth 1 -> 0), discarding queued post-commit side-effects for the aborted scope.
     *
     * @return void
     */
    function sywat_reg_store_rollback_transaction() {
        global $wpdb;

        if ( empty( $GLOBALS['sywat_reg_store_tx']['depth'] ) ) {
            return;
        }

        $depth = intval( $GLOBALS['sywat_reg_store_tx']['depth'] );

        if ( $depth > 1 ) {
            $wpdb->query( 'ROLLBACK TO SAVEPOINT sywat_sp_' . $depth );
            $GLOBALS['sywat_reg_store_tx']['depth'] = $depth - 1;

            if ( ! empty( $GLOBALS['sywat_reg_store_tx']['queue'] ) && is_array( $GLOBALS['sywat_reg_store_tx']['queue'] ) ) {
                $kept = array();
                foreach ( $GLOBALS['sywat_reg_store_tx']['queue'] as $entry ) {
                    $lvl = isset( $entry['tx_level'] ) ? intval( $entry['tx_level'] ) : 1;
                    if ( $lvl < $depth ) {
                        $kept[] = $entry;
                    }
                }
                $GLOBALS['sywat_reg_store_tx']['queue'] = $kept;
            }
            return;
        }

        $wpdb->query( 'ROLLBACK' );
        $GLOBALS['sywat_reg_store_tx']['depth'] = 0;
        $GLOBALS['sywat_reg_store_tx']['queue'] = array();
    }
}

if ( ! function_exists( 'sywat_reg_store_flush_legacy_options_post_commit' ) ) {
    /**
     * Strictly post-commit synchronization of legacy per-archer options (sywat_t_{slug}_{id})
     * with autoload = false, 'notoptions' object-cache pruning, and targeted cache invalidation.
     * Never calls wp_cache_flush() and never re-serializes sywat_registrations_{slug} or sywat_scores_{slug}.
     *
     * @param string $t_slug        Sanitized tournament slug.
     * @param array  $saved_records Associative map of reg_id => registration record array.
     * @param array  $deleted_ids   List of deleted reg_id strings.
     * @return void
     */
    function sywat_reg_store_flush_legacy_options_post_commit( $t_slug, $saved_records, $deleted_ids = array() ) {
        global $wpdb;

        if ( $t_slug === '' ) {
            return;
        }

        $has_saved   = is_array( $saved_records ) && ! empty( $saved_records );
        $has_deleted = is_array( $deleted_ids ) && ! empty( $deleted_ids );

        if ( ! $has_saved && ! $has_deleted ) {
            return;
        }

        if ( $has_saved ) {
            if ( count( $saved_records ) === 1 ) {
                $single_id  = (string) key( $saved_records );
                $single_rec = current( $saved_records );
                $opt_key    = 'sywat_t_' . $t_slug . '_' . $single_id;

                update_option( $opt_key, $single_rec, false );
                wp_cache_delete( $opt_key, 'options' );
            } else {
                $chunks       = array_chunk( $saved_records, 250, true );
                $touched_keys = array();

                foreach ( $chunks as $chunk ) {
                    $placeholders = array();
                    $values       = array();

                    foreach ( $chunk as $reg_id => $rec ) {
                        $opt_key        = 'sywat_t_' . $t_slug . '_' . (string) $reg_id;
                        $touched_keys[] = $opt_key;
                        $placeholders[] = "(%s, %s, 'no')";
                        $values[]       = $opt_key;
                        $values[]       = maybe_serialize( $rec );
                    }

                    $sql = "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES "
                         . implode( ', ', $placeholders )
                         . " ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'";

                    $wpdb->query( $wpdb->prepare( $sql, $values ) );
                }

                // Prune newly inserted keys from WordPress 'notoptions' cache (Redis/Memcached safe)
                $notoptions = wp_cache_get( 'notoptions', 'options' );
                if ( is_array( $notoptions ) ) {
                    $notoptions_dirty = false;
                    foreach ( $touched_keys as $tk ) {
                        if ( isset( $notoptions[ $tk ] ) ) {
                            unset( $notoptions[ $tk ] );
                            $notoptions_dirty = true;
                        }
                    }
                    if ( $notoptions_dirty ) {
                        wp_cache_set( 'notoptions', $notoptions, 'options' );
                    }
                }

                if ( function_exists( 'wp_cache_delete_multiple' ) ) {
                    wp_cache_delete_multiple( $touched_keys, 'options' );
                } else {
                    foreach ( $touched_keys as $tk ) {
                        wp_cache_delete( $tk, 'options' );
                    }
                }
            }
        }

        if ( $has_deleted ) {
            if ( count( $deleted_ids ) === 1 ) {
                $del_key = 'sywat_t_' . $t_slug . '_' . (string) reset( $deleted_ids );
                delete_option( $del_key );
                wp_cache_delete( $del_key, 'options' );
            } else {
                $del_keys = array();
                foreach ( $deleted_ids as $did ) {
                    $del_keys[] = 'sywat_t_' . $t_slug . '_' . (string) $did;
                }

                $del_chunks = array_chunk( $del_keys, 250 );
                foreach ( $del_chunks as $d_chunk ) {
                    $in_sql = implode( ', ', array_fill( 0, count( $d_chunk ), '%s' ) );
                    $wpdb->query(
                        $wpdb->prepare(
                            "DELETE FROM {$wpdb->options} WHERE option_name IN ({$in_sql})",
                            $d_chunk
                        )
                    );
                }

                if ( function_exists( 'wp_cache_delete_multiple' ) ) {
                    wp_cache_delete_multiple( $del_keys, 'options' );
                } else {
                    foreach ( $del_keys as $dk ) {
                        wp_cache_delete( $dk, 'options' );
                    }
                }
            }
        }

        wp_cache_delete( 'sywat_registrations_' . $t_slug, 'options' );
        wp_cache_delete( 'sywat_scores_' . $t_slug, 'options' );
    }
}

if ( ! function_exists( 'sywat_reg_store_get_record' ) ) {
    /**
     * Fetch a single active (non-deleted) registration record in O(1).
     * Supports both two-argument ( $tourn_name, $reg_id ) and single-argument ( $reg_id ) signatures.
     *
     * @param string $tourn_name_or_id Tournament display name/slug (or registration ID when $reg_id is empty).
     * @param string $reg_id           Optional registration identifier.
     * @return array|null              Hydrated registration array or null if not found.
     */
    function sywat_reg_store_get_record( $tourn_name_or_id, $reg_id = '' ) {
        global $wpdb;

        if ( ! function_exists( 'sywat_reg_store_hydrate_db_row' ) || ! sywat_reg_store_ensure_ready() ) {
            return null;
        }

        $table = sywat_reg_store_table_name();

        if ( trim( (string) $reg_id ) === '' ) {
            $clean_id = substr( trim( (string) $tourn_name_or_id ), 0, 128 );
            if ( $clean_id === '' ) {
                return null;
            }
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT record_json, version, updated_at, shop_id FROM {$table} WHERE reg_id = %s AND is_deleted = 0 LIMIT 1",
                    $clean_id
                )
            );
            return $row ? sywat_reg_store_hydrate_db_row( $row ) : null;
        }

        $clean_id = substr( trim( (string) $reg_id ), 0, 128 );
        $t_slug   = sanitize_title( (string) $tourn_name_or_id );
        if ( $clean_id === '' || $t_slug === '' ) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT record_json, version, updated_at, shop_id FROM {$table} WHERE tournament_slug = %s AND reg_id = %s AND is_deleted = 0 LIMIT 1",
                $t_slug,
                $clean_id
            )
        );

        return $row ? sywat_reg_store_hydrate_db_row( $row ) : null;
    }
}

if ( ! function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
    /**
     * Retrieve non-deleted registration records for a single tournament using indexed SQL WHERE filters.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @param array  $args       Optional filters: 'shop_id' (string), 'line_index' (string), 'status' (string),
     *                           'exclude_historical' (bool, default true), 'keyed_by_id' (bool, default false).
     * @return array             List or ID-keyed map of hydrated registration arrays.
     */
    function sywat_reg_store_get_tournament_records( $tourn_name, $args = array() ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' || ! function_exists( 'sywat_reg_store_hydrate_db_row' ) || ! sywat_reg_store_ensure_ready() ) {
            return array();
        }

        $exclude_hist = ! isset( $args['exclude_historical'] ) || ! empty( $args['exclude_historical'] );
        $keyed_by_id  = ! empty( $args['keyed_by_id'] );
        $shop_id      = ! empty( $args['shop_id'] ) ? sanitize_key( (string) $args['shop_id'] ) : '';
        $line_index   = ( isset( $args['line_index'] ) && $args['line_index'] !== '' && $args['line_index'] !== 'all' )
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

if ( ! function_exists( 'sywat_reg_store_get_tournament_scores_map' ) ) {
    /**
     * Build the tournament score map (reg_id => array('score', 'xs', 'is_inc', 'saved_at')) directly
     * from InnoDB columns for the controller's pre_option_sywat_scores_{slug} bridge, eliminating
     * full-tournament score blob re-serialization on single-archer score saves.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @return array             Associative map of reg_id => score metadata for recorded scores.
     */
    function sywat_reg_store_get_tournament_scores_map( $tourn_name ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' || ! sywat_reg_store_ensure_ready() ) {
            return array();
        }

        $table = sywat_reg_store_table_name();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT reg_id, score, x_count, is_inc, updated_at, record_json
                 FROM {$table}
                 WHERE tournament_slug = %s AND is_deleted = 0
                 ORDER BY id ASC",
                $t_slug
            )
        );

        $scores_map = array();
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $score_int   = intval( $row->score );
                $x_int       = intval( $row->x_count );
                $inc_int     = intval( $row->is_inc ) ? 1 : 0;
                $has_entered = ( $score_int > 0 || $x_int > 0 || $inc_int > 0 );

                if ( ! $has_entered && ! empty( $row->record_json ) ) {
                    $decoded     = json_decode( (string) $row->record_json, true );
                    $has_entered = ( is_array( $decoded ) && isset( $decoded['score'] ) && $decoded['score'] !== '' );
                }

                if ( ! $has_entered ) {
                    continue;
                }

                $scores_map[ (string) $row->reg_id ] = array(
                    'score'    => $score_int,
                    'xs'       => $x_int,
                    'is_inc'   => $inc_int,
                    'saved_at' => (string) $row->updated_at,
                );
            }
        }

        return $scores_map;
    }
}

if ( ! function_exists( 'sywat_reg_store_get_all_active_records' ) ) {
    /**
     * Retrieve active (non-historical, non-deleted) registration records across tournaments,
     * scoped in SQL WHERE by optional shop_id and active tournament slugs.
     *
     * @param array  $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @param string $shop_id         Optional shop_id to filter at the SQL WHERE level.
     * @return array                  List of hydrated registration arrays.
     */
    function sywat_reg_store_get_all_active_records( $tournaments_map = array(), $shop_id = '' ) {
        global $wpdb;

        if ( ! function_exists( 'sywat_reg_store_hydrate_db_row' ) || ! sywat_reg_store_ensure_ready() ) {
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
     * Call while holding sywat_reg_store_acquire_lock() prior to booking or promoting seats.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @param array  $t_lines    Optional tournament shooting lines config array to initialize empty lines.
     * @return array             Map keyed by string line_index.
     */
    function sywat_reg_store_get_line_booked_counts( $tourn_name, $t_lines = array() ) {
        global $wpdb;

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' || ! sywat_reg_store_ensure_ready() ) {
            return array();
        }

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
                $dist = function_exists( 'sywat_reg_store_normalize_distance' )
                    ? sywat_reg_store_normalize_distance( $r->distance )
                    : '20yd';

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

if ( ! function_exists( 'sywat_reg_store_upsert_batch' ) ) {
    /**
     * Unified set-based persistence engine for 1 to N registration records:
     * acquires per-tournament mutex, opens nested-safe transaction/SAVEPOINT, executes one bulk
     * SELECT ... WHERE reg_id IN (...) FOR UPDATE, verifies optimistic-locking versions in memory,
     * executes chunked 250-row INSERT ... ON DUPLICATE KEY UPDATE, and queues legacy option sync
     * strictly for outermost COMMIT.
     *
     * @param string $tourn_name Tournament display name.
     * @param array  $records    List of registration arrays.
     * @param array  $args       Optional ('tournaments_map', 'expected_versions' map keyed by reg_id).
     * @return array             Result ('success', 'code', 'saved_records', 'updated_at', 'message').
     */
    function sywat_reg_store_upsert_batch( $tourn_name, $records, $args = array() ) {
        global $wpdb;

        $clean_tourn = trim( (string) $tourn_name );
        $t_slug      = sanitize_title( $clean_tourn );

        if ( $t_slug === '' || ! is_array( $records ) || ! function_exists( 'sywat_reg_store_prepare_row_tuple' ) ) {
            return array(
                'success'       => false,
                'code'          => 'invalid_batch',
                'saved_records' => array(),
                'message'       => 'Invalid registration payload.',
            );
        }

        $clean_records = array();
        foreach ( $records as $reg ) {
            if ( ! is_array( $reg ) || empty( $reg['id'] ) ) {
                continue;
            }
            $rid = substr( trim( (string) $reg['id'] ), 0, 128 );
            if ( $rid === '' ) {
                continue;
            }
            $reg['id']             = $rid;
            $reg['tournament']     = $clean_tourn;
            $clean_records[ $rid ] = $reg;
        }

        if ( empty( $clean_records ) ) {
            return array(
                'success'       => true,
                'code'          => 'empty_batch',
                'saved_records' => array(),
                'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
                'message'       => 'No changes to save.',
            );
        }

        $tournaments_map   = ( isset( $args['tournaments_map'] ) && is_array( $args['tournaments_map'] ) ) ? $args['tournaments_map'] : null;
        $expected_versions = ( isset( $args['expected_versions'] ) && is_array( $args['expected_versions'] ) ) ? $args['expected_versions'] : array();
        $tournament_index  = sywat_reg_store_get_tournament_index_cached( $tournaments_map );

        if ( ! sywat_reg_store_ensure_ready() ) {
            return array(
                'success'       => false,
                'code'          => 'store_unavailable',
                'saved_records' => array(),
                'message'       => 'Registration table is temporarily unavailable.',
            );
        }

        $lock_wait = count( $clean_records ) > 1 ? 8 : 5;
        if ( ! sywat_reg_store_acquire_lock( $t_slug, $lock_wait ) ) {
            return array(
                'success'       => false,
                'code'          => 'lock_timeout',
                'saved_records' => array(),
                'message'       => 'Another staff member is saving right now — please try again in a moment.',
            );
        }

        $table    = sywat_reg_store_table_name();
        $reg_ids  = array_keys( $clean_records );
        $now_utc  = gmdate( 'Y-m-d H:i:s' );
        $tx_level = sywat_reg_store_begin_transaction();

        try {
            $existing_map = array();
            foreach ( array_chunk( $reg_ids, 250 ) as $id_chunk ) {
                $in_placeholders = implode( ', ', array_fill( 0, count( $id_chunk ), '%s' ) );
                $lock_params     = array_merge( array( $t_slug ), $id_chunk );
                $lock_sql        = "SELECT reg_id, version, is_deleted, record_json FROM {$table} WHERE tournament_slug = %s AND reg_id IN ({$in_placeholders}) FOR UPDATE";
                $existing_rows   = $wpdb->get_results( $wpdb->prepare( $lock_sql, $lock_params ) );

                if ( is_array( $existing_rows ) ) {
                    foreach ( $existing_rows as $erow ) {
                        $existing_map[ (string) $erow->reg_id ] = $erow;
                    }
                }
            }

            $tuples        = array();
            $saved_records = array();

            foreach ( $clean_records as $rid => $reg ) {
                $existing_row = isset( $existing_map[ $rid ] ) ? $existing_map[ $rid ] : null;

                if ( $existing_row && intval( $existing_row->is_deleted ) === 0 && isset( $expected_versions[ $rid ] ) ) {
                    $exp_ver = intval( $expected_versions[ $rid ] );
                    $db_ver  = intval( $existing_row->version );
                    if ( $exp_ver > 0 && $db_ver !== $exp_ver ) {
                        sywat_reg_store_rollback_transaction();
                        $cur_decoded = ! empty( $existing_row->record_json )
                            ? json_decode( (string) $existing_row->record_json, true )
                            : null;
                        if ( is_array( $cur_decoded ) ) {
                            $cur_decoded['version'] = $db_ver;
                        }
                        return array(
                            'success'         => false,
                            'code'            => 'stale_write',
                            'failed_reg_id'   => $rid,
                            'current_version' => $db_ver,
                            'current_record'  => is_array( $cur_decoded ) ? $cur_decoded : null,
                            'saved_records'   => array(),
                            'message'         => 'Updated by another staff member — refresh row.',
                        );
                    }
                }

                $new_ver = $existing_row ? ( intval( $existing_row->version ) + 1 ) : 1;
                $tuple   = sywat_reg_store_prepare_row_tuple( $reg, $tournament_index, $new_ver, $now_utc );

                if ( ! $tuple ) {
                    sywat_reg_store_rollback_transaction();
                    return array(
                        'success'       => false,
                        'code'          => 'encode_failed',
                        'failed_reg_id' => $rid,
                        'saved_records' => array(),
                        'message'       => 'Unable to prepare registration record.',
                    );
                }

                $tuples[]              = $tuple;
                $saved_records[ $rid ] = $tuple['record'];
            }

            $chunks = array_chunk( $tuples, 250 );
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

                $insert_sql = "INSERT INTO {$table} (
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

                $res = $wpdb->query( $wpdb->prepare( $insert_sql, $values ) );
                if ( false === $res ) {
                    sywat_reg_store_rollback_transaction();
                    return array(
                        'success'       => false,
                        'code'          => 'db_batch_error',
                        'saved_records' => array(),
                        'message'       => 'Database error while saving registration records.',
                    );
                }
            }

            // Queue legacy option sync for execution strictly after outermost COMMIT succeeds
            $GLOBALS['sywat_reg_store_tx']['queue'][] = array(
                'tx_level' => $tx_level,
                't_slug'   => $t_slug,
                'saved'    => $saved_records,
                'deleted'  => array(),
            );

            if ( ! sywat_reg_store_commit_transaction() ) {
                return array(
                    'success'       => false,
                    'code'          => 'commit_failed',
                    'saved_records' => array(),
                    'message'       => 'Database commit failed while saving registration records.',
                );
            }

            return array(
                'success'       => true,
                'code'          => 'saved',
                'saved_records' => $saved_records,
                'updated_at'    => $now_utc,
                'message'       => 'Saved.',
            );
        } finally {
            sywat_reg_store_release_lock( $t_slug );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_upsert_record' ) ) {
    /**
     * DRY single-record persistence wrapper delegating directly to sywat_reg_store_upsert_batch()
     * for O(1) locked row upsert, optimistic locking, and deferred post-commit option sync.
     *
     * @param array $reg  Registration array ('id' and 'tournament' required).
     * @param array $args Optional ('expected_version' => int|null, 'tournaments_map' => array|null).
     * @return array      Result ('success', 'code', 'version', 'updated_at', 'record', 'message').
     */
    function sywat_reg_store_upsert_record( $reg, $args = array() ) {
        if ( ! is_array( $reg ) || empty( $reg['id'] ) || empty( $reg['tournament'] ) ) {
            return array(
                'success' => false,
                'code'    => 'invalid_payload',
                'message' => 'Missing archer ID or tournament name.',
            );
        }

        $reg_id     = substr( trim( (string) $reg['id'] ), 0, 128 );
        $tourn_name = trim( (string) $reg['tournament'] );
        if ( $reg_id === '' || sanitize_title( $tourn_name ) === '' ) {
            return array(
                'success' => false,
                'code'    => 'invalid_payload',
                'message' => 'Invalid archer ID or tournament name.',
            );
        }

        $batch_args = array();
        if ( isset( $args['tournaments_map'] ) && is_array( $args['tournaments_map'] ) ) {
            $batch_args['tournaments_map'] = $args['tournaments_map'];
        }
        if ( isset( $args['expected_version'] ) && $args['expected_version'] !== null && $args['expected_version'] !== '' ) {
            $batch_args['expected_versions'] = array(
                $reg_id => intval( $args['expected_version'] ),
            );
        }

        $res = sywat_reg_store_upsert_batch( $tourn_name, array( $reg ), $batch_args );

        if ( empty( $res['success'] ) || empty( $res['saved_records'][ $reg_id ] ) ) {
            return array(
                'success'         => false,
                'code'            => isset( $res['code'] ) ? $res['code'] : 'save_failed',
                'current_version' => isset( $res['current_version'] ) ? $res['current_version'] : null,
                'current_record'  => isset( $res['current_record'] ) ? $res['current_record'] : null,
                'message'         => ! empty( $res['message'] ) ? $res['message'] : 'Unable to save registration.',
            );
        }

        $saved_rec = $res['saved_records'][ $reg_id ];

        return array(
            'success'    => true,
            'code'       => 'saved',
            'version'    => isset( $saved_rec['version'] ) ? intval( $saved_rec['version'] ) : 1,
            'updated_at' => isset( $res['updated_at'] ) ? $res['updated_at'] : '',
            'record'     => $saved_rec,
            'message'    => 'Saved.',
        );
    }
}

if ( ! function_exists( 'sywat_reg_store_delete_record' ) ) {
    /**
     * Atomically soft-delete a registration record (is_deleted = 1, version + 1, updated_at = UTC now)
     * so live delta polling removes the row across concurrent staff screens, queuing legacy option
     * cleanup strictly for outermost COMMIT.
     * Supports both two-argument ( $tourn_name, $reg_id, $args ) and single-argument ( $reg_id ) signatures.
     *
     * @param string $tourn_name_or_id Tournament display name/slug (or registration ID when $reg_id is empty).
     * @param string $reg_id           Optional registration identifier.
     * @param array  $args             Optional ('expected_version' => int|null).
     * @return array                   Result ('success', 'code', 'deleted_record', 'message').
     */
    function sywat_reg_store_delete_record( $tourn_name_or_id, $reg_id = '', $args = array() ) {
        global $wpdb;

        if ( ! sywat_reg_store_ensure_ready() ) {
            return array(
                'success' => false,
                'code'    => 'store_unavailable',
                'message' => 'Registration table is temporarily unavailable.',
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
                    "SELECT tournament_slug FROM {$table} WHERE reg_id = %s LIMIT 1",
                    $clean_id
                )
            );
            if ( ! $lookup || empty( $lookup->tournament_slug ) ) {
                return array(
                    'success'        => true,
                    'code'           => 'not_found',
                    'deleted_record' => null,
                    'message'        => 'Archer removed.',
                );
            }
            $t_slug = (string) $lookup->tournament_slug;
        } else {
            $t_slug   = sanitize_title( (string) $tourn_name_or_id );
            $clean_id = substr( trim( (string) $reg_id ), 0, 128 );

            if ( $t_slug === '' || $clean_id === '' ) {
                return array(
                    'success' => false,
                    'code'    => 'invalid_payload',
                    'message' => 'Missing tournament or archer ID.',
                );
            }
        }

        if ( ! sywat_reg_store_acquire_lock( $t_slug, 5 ) ) {
            return array(
                'success' => false,
                'code'    => 'lock_timeout',
                'message' => 'Another staff member is saving right now — please try again in a moment.',
            );
        }

        $expected_version = ( isset( $args['expected_version'] ) && $args['expected_version'] !== null && $args['expected_version'] !== '' )
            ? intval( $args['expected_version'] )
            : null;
        $tx_level         = sywat_reg_store_begin_transaction();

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

                $updated = $wpdb->update(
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

                if ( false === $updated ) {
                    sywat_reg_store_rollback_transaction();
                    return array(
                        'success' => false,
                        'code'    => 'db_delete_error',
                        'message' => 'Database error while removing registration.',
                    );
                }
            }

            $GLOBALS['sywat_reg_store_tx']['queue'][] = array(
                'tx_level' => $tx_level,
                't_slug'   => $t_slug,
                'saved'    => array(),
                'deleted'  => array( $clean_id ),
            );

            if ( ! sywat_reg_store_commit_transaction() ) {
                return array(
                    'success' => false,
                    'code'    => 'commit_failed',
                    'message' => 'Database commit failed while removing registration.',
                );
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
     * Atomically soft-delete multiple registration records (is_deleted = 1, version = version + 1,
     * updated_at = UTC now) using chunked set-based SQL under per-tournament lock(s) and a nested-safe
     * transaction, queuing legacy option cleanup strictly for outermost COMMIT.
     *
     * @param array  $reg_ids    List of registration ID strings to soft-delete.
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
                'message' => 'Registration table is temporarily unavailable.',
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

        $table        = sywat_reg_store_table_name();
        $id_list      = array_values( $clean_ids );
        $scope_t_slug = sanitize_title( (string) $tourn_name );

        // Group target reg_ids by tournament_slug in chunked set-based reads
        $ids_by_slug = array();
        if ( $scope_t_slug !== '' ) {
            $ids_by_slug[ $scope_t_slug ] = $id_list;
        } else {
            foreach ( array_chunk( $id_list, 250 ) as $id_chunk ) {
                $in_sql = implode( ', ', array_fill( 0, count( $id_chunk ), '%s' ) );
                $rows   = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT tournament_slug, reg_id FROM {$table} WHERE reg_id IN ({$in_sql}) AND is_deleted = 0",
                        $id_chunk
                    )
                );
                if ( is_array( $rows ) ) {
                    foreach ( $rows as $r ) {
                        $ts = (string) $r->tournament_slug;
                        if ( $ts !== '' ) {
                            $ids_by_slug[ $ts ][] = (string) $r->reg_id;
                        }
                    }
                }
            }
        }

        if ( empty( $ids_by_slug ) ) {
            return array(
                'success' => true,
                'deleted' => 0,
                'message' => 'No active records matched.',
            );
        }

        // Acquire tournament locks in deterministic lexical order to prevent deadlocks
        $sorted_slugs  = array_keys( $ids_by_slug );
        sort( $sorted_slugs, SORT_STRING );
        $acquired_list = array();

        foreach ( $sorted_slugs as $slug ) {
            if ( ! sywat_reg_store_acquire_lock( $slug, 8 ) ) {
                foreach ( array_reverse( $acquired_list ) as $rel_slug ) {
                    sywat_reg_store_release_lock( $rel_slug );
                }
                return array(
                    'success' => false,
                    'deleted' => 0,
                    'message' => 'Another staff member is saving right now — please try again in a moment.',
                );
            }
            $acquired_list[] = $slug;
        }

        $now_utc       = gmdate( 'Y-m-d H:i:s' );
        $deleted_total = 0;
        $tx_level      = sywat_reg_store_begin_transaction();

        try {
            foreach ( $sorted_slugs as $slug ) {
                $slug_ids = array_values( array_unique( $ids_by_slug[ $slug ] ) );
                foreach ( array_chunk( $slug_ids, 250 ) as $chunk ) {
                    $in_sql   = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
                    $params   = array_merge( array( $now_utc, $slug ), $chunk );
                    $affected = $wpdb->query(
                        $wpdb->prepare(
                            "UPDATE {$table} SET is_deleted = 1, version = version + 1, updated_at = %s WHERE tournament_slug = %s AND reg_id IN ({$in_sql}) AND is_deleted = 0",
                            $params
                        )
                    );
                    if ( false === $affected ) {
                        sywat_reg_store_rollback_transaction();
                        return array(
                            'success' => false,
                            'deleted' => 0,
                            'message' => 'Database error while removing registration batch.',
                        );
                    }
                    $deleted_total += intval( $affected );
                }

                $GLOBALS['sywat_reg_store_tx']['queue'][] = array(
                    'tx_level' => $tx_level,
                    't_slug'   => $slug,
                    'saved'    => array(),
                    'deleted'  => $slug_ids,
                );
            }

            if ( ! sywat_reg_store_commit_transaction() ) {
                return array(
                    'success' => false,
                    'deleted' => 0,
                    'message' => 'Database commit failed while removing registration batch.',
                );
            }

            return array(
                'success' => true,
                'deleted' => $deleted_total,
                'message' => 'Batch deleted.',
            );
        } finally {
            foreach ( array_reverse( $acquired_list ) as $rel_slug ) {
                sywat_reg_store_release_lock( $rel_slug );
            }
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_purge_tournament' ) ) {
    /**
     * Permanently purge rows for a tournament inside a nested-safe transaction under the tournament lock,
     * updating seeded-slug tracking and clearing caches strictly after COMMIT.
     *
     * @param string $tourn_name      Tournament display name or slug.
     * @param bool   $historical_only True to delete only is_historical = 1 rows.
     * @return bool                   True on success, false on error.
     */
    function sywat_reg_store_purge_tournament( $tourn_name, $historical_only = false ) {
        global $wpdb;

        $target_ver = defined( 'SYWAT_REG_STORE_SCHEMA_VERSION' ) ? SYWAT_REG_STORE_SCHEMA_VERSION : '1.0.0';
        if ( get_option( 'sywat_reg_store_schema_ver', '' ) !== $target_ver ) {
            return true;
        }

        $t_slug = sanitize_title( (string) $tourn_name );
        if ( $t_slug === '' ) {
            return false;
        }

        if ( ! sywat_reg_store_acquire_lock( $t_slug, 8 ) ) {
            return false;
        }

        $table = sywat_reg_store_table_name();
        sywat_reg_store_begin_transaction();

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
            }

            if ( false === $res ) {
                sywat_reg_store_rollback_transaction();
                return false;
            }

            if ( ! sywat_reg_store_commit_transaction() ) {
                return false;
            }

            if ( ! $historical_only && empty( $GLOBALS['sywat_reg_store_tx']['depth'] ) ) {
                $seeded_map = get_option( 'sywat_reg_store_seeded_slugs', array() );
                if ( is_array( $seeded_map ) && isset( $seeded_map[ $t_slug ] ) ) {
                    unset( $seeded_map[ $t_slug ] );
                    update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );
                }
            }

            wp_cache_delete( 'sywat_registrations_' . $t_slug, 'options' );
            wp_cache_delete( 'sywat_scores_' . $t_slug, 'options' );
            return true;
        } finally {
            sywat_reg_store_release_lock( $t_slug );
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_delete_tournament_records' ) ) {
    /**
     * Permanently delete all InnoDB registration rows belonging to a deleted tournament.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @return bool              True on success, false on error.
     */
    function sywat_reg_store_delete_tournament_records( $tourn_name ) {
        return sywat_reg_store_purge_tournament( $tourn_name, false );
    }
}

if ( ! function_exists( 'sywat_reg_store_rename_tournament' ) ) {
    /**
     * Atomically migrate all InnoDB registration rows from $old_name to $new_name when a tournament
     * is renamed, acquiring both tournament locks in deterministic lexical order, rewriting
     * tournament_slug, tournament_name, shop_id, and record_json['tournament'] in chunked set-based
     * SQL inside a nested-safe transaction, and flushing seeded-slug/cache metadata strictly post-COMMIT.
     *
     * @param string     $old_name        Previous tournament display name.
     * @param string     $new_name        Updated tournament display name.
     * @param array|null $tournaments_map Optional pre-fetched sywat_tournaments_list map.
     * @return bool                       True on success, false on lock/SQL failure.
     */
    function sywat_reg_store_rename_tournament( $old_name, $new_name, $tournaments_map = null ) {
        global $wpdb;

        $clean_old = trim( (string) $old_name );
        $clean_new = trim( (string) $new_name );
        $old_slug  = sanitize_title( $clean_old );
        $new_slug  = sanitize_title( $clean_new );

        if ( $old_slug === '' || $new_slug === '' || $clean_old === $clean_new ) {
            return true;
        }

        if ( ! sywat_reg_store_ensure_ready() || ! function_exists( 'sywat_reg_store_prepare_row_tuple' ) ) {
            return false;
        }

        $lock_slugs = ( $old_slug === $new_slug ) ? array( $old_slug ) : array( $old_slug, $new_slug );
        sort( $lock_slugs, SORT_STRING );

        $acquired_list = array();
        foreach ( $lock_slugs as $ls ) {
            if ( ! sywat_reg_store_acquire_lock( $ls, 8 ) ) {
                foreach ( array_reverse( $acquired_list ) as $rel_slug ) {
                    sywat_reg_store_release_lock( $rel_slug );
                }
                return false;
            }
            $acquired_list[] = $ls;
        }

        $table            = sywat_reg_store_table_name();
        $tournament_index = sywat_reg_store_get_tournament_index_cached( $tournaments_map );
        $now_utc          = gmdate( 'Y-m-d H:i:s' );
        $tx_level         = sywat_reg_store_begin_transaction();

        try {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT reg_id, version, is_deleted, created_at, record_json FROM {$table} WHERE tournament_slug = %s FOR UPDATE",
                    $old_slug
                )
            );

            $tuples         = array();
            $active_records = array();
            $migrated_ids   = array();

            if ( is_array( $rows ) ) {
                foreach ( $rows as $r ) {
                    $decoded = ! empty( $r->record_json ) ? json_decode( (string) $r->record_json, true ) : null;
                    if ( ! is_array( $decoded ) ) {
                        continue;
                    }
                    $rid                   = substr( trim( (string) $r->reg_id ), 0, 128 );
                    $decoded['id']         = $rid;
                    $decoded['tournament'] = $clean_new;
                    if ( empty( $decoded['created_at'] ) && ! empty( $r->created_at ) ) {
                        $decoded['created_at'] = (string) $r->created_at;
                    }

                    $next_ver = max( 1, intval( $r->version ) + 1 );
                    $tuple    = sywat_reg_store_prepare_row_tuple( $decoded, $tournament_index, $next_ver, $now_utc );
                    if ( ! $tuple ) {
                        continue;
                    }

                    $tuple['is_deleted'] = intval( $r->is_deleted ) ? 1 : 0;
                    $tuples[]            = $tuple;
                    $migrated_ids[]      = $rid;

                    if ( $tuple['is_deleted'] === 0 ) {
                        $active_records[ $rid ] = $tuple['record'];
                    }
                }
            }

            if ( ! empty( $tuples ) ) {
                foreach ( array_chunk( $tuples, 250 ) as $chunk ) {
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

                    $insert_sql = "INSERT INTO {$table} (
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
                        is_deleted = VALUES(is_deleted),
                        version = VALUES(version),
                        updated_at = VALUES(updated_at),
                        record_json = VALUES(record_json)";

                    if ( false === $wpdb->query( $wpdb->prepare( $insert_sql, $values ) ) ) {
                        sywat_reg_store_rollback_transaction();
                        return false;
                    }
                }
            }

            if ( $old_slug !== $new_slug ) {
                $del_old = $wpdb->query(
                    $wpdb->prepare( "DELETE FROM {$table} WHERE tournament_slug = %s", $old_slug )
                );
                if ( false === $del_old ) {
                    sywat_reg_store_rollback_transaction();
                    return false;
                }

                if ( ! empty( $migrated_ids ) ) {
                    $GLOBALS['sywat_reg_store_tx']['queue'][] = array(
                        'tx_level' => $tx_level,
                        't_slug'   => $old_slug,
                        'saved'    => array(),
                        'deleted'  => $migrated_ids,
                    );
                }
            }

            if ( ! empty( $active_records ) ) {
                $GLOBALS['sywat_reg_store_tx']['queue'][] = array(
                    'tx_level' => $tx_level,
                    't_slug'   => $new_slug,
                    'saved'    => $active_records,
                    'deleted'  => array(),
                );
            }

            if ( ! sywat_reg_store_commit_transaction() ) {
                return false;
            }

            if ( $old_slug !== $new_slug && empty( $GLOBALS['sywat_reg_store_tx']['depth'] ) ) {
                $seeded_map = get_option( 'sywat_reg_store_seeded_slugs', array() );
                $seeded_map = is_array( $seeded_map ) ? $seeded_map : array();
                unset( $seeded_map[ $old_slug ] );
                $seeded_map[ $new_slug ] = 1;
                update_option( 'sywat_reg_store_seeded_slugs', $seeded_map, false );
            }

            wp_cache_delete( 'sywat_registrations_' . $old_slug, 'options' );
            wp_cache_delete( 'sywat_scores_' . $old_slug, 'options' );
            wp_cache_delete( 'sywat_registrations_' . $new_slug, 'options' );
            wp_cache_delete( 'sywat_scores_' . $new_slug, 'options' );

            return true;
        } finally {
            foreach ( array_reverse( $acquired_list ) as $rel_slug ) {
                sywat_reg_store_release_lock( $rel_slug );
            }
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_get_changes_since' ) ) {
    /**
     * Sub-10ms indexed UTC delta query for live multi-volunteer screens (Check-In Desk,
     * Score Entry, Volunteer Hub) with a 2-second safety lookback window so concurrent commits
     * straddling 1-second MySQL DATETIME boundaries are never missed.
     *
     * @param string $tourn_name Tournament display name or slug.
     * @param string $since_utc  UTC MySQL timestamp ('Y-m-d H:i:s') from previous sync.
     * @param string $shop_id    Optional shop_id SQL WHERE filter.
     * @return array             Delta payload ('server_timestamp', 'updated_records', 'deleted_ids').
     */
    function sywat_reg_store_get_changes_since( $tourn_name, $since_utc, $shop_id = '' ) {
        global $wpdb;

        $server_now_ts = time();
        $server_now    = gmdate( 'Y-m-d H:i:s', $server_now_ts );
        $t_slug        = sanitize_title( (string) $tourn_name );

        if ( $t_slug === '' || ! function_exists( 'sywat_reg_store_hydrate_db_row' ) || ! sywat_reg_store_ensure_ready() ) {
            return array(
                'server_timestamp' => $server_now,
                'updated_records'  => array(),
                'deleted_ids'      => array(),
            );
        }

        $clean_since = function_exists( 'sywat_reg_store_normalize_timestamp' )
            ? sywat_reg_store_normalize_timestamp( (string) $since_utc, $server_now )
            : $server_now;

        $since_epoch  = strtotime( $clean_since . ' UTC' );
        $lookback_utc = ( false !== $since_epoch && $since_epoch > 0 )
            ? gmdate( 'Y-m-d H:i:s', max( 0, $since_epoch - 2 ) )
            : $server_now;

        $table      = sywat_reg_store_table_name();
        $clauses    = array( 'tournament_slug = %s', 'is_historical = 0', 'updated_at >= %s' );
        $params     = array( $t_slug, $lookback_utc );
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
