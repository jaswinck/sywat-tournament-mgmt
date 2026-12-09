<?php
/**
 * Sub-Module: Historical TFAA Results Data Access & Atomic Batch Persistence
 * Path: includes/history/history-data.php
 * Description: Pure data access and remote HTTP fetching layer for historical TFAA season/tournament migration. Validates TFAA HTTPS hosts via wp_parse_url(), supports single and concurrent multi-URL fetching via WpOrg\Requests\Requests::request_multiple(), persists permanent discovered season manifests (sywat_history_discovered_seasons) sorted strictly by start_date descending and per-season tournament manifests (sywat_history_discovered_events) in wp_options (autoload = false) hydrated via set-based SQL GROUP BY scorecard counts on {$wpdb->prefix}sywat_registrations (zero N+1 per-tournament queries), seeds sywat_seasons_list via sywat_get_seasons() so active/default seasons are never overwritten, and executes atomic batch score persistence and purges inside explicit transactions with all non-SQL option/cache side-effects flushed strictly after COMMIT.
 * Compliance: Pure data layer — zero HTML echo, zero presentation formatting, zero dbDelta() routines, set-based indexed InnoDB store reads/writes, zero N+1 loops, zero non-SQL option/cache side-effects before COMMIT, explicit autoload = false on all option writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Fetch remote HTML from texasfieldarchery.org safely via wp_remote_get().
 *
 * @param string $url Target TFAA results URL.
 * @return array      Associative array with 'success' (bool), 'html' (string), and 'error' (string).
 */
if ( ! function_exists( 'sywat_history_fetch_remote_html' ) ) {
    function sywat_history_fetch_remote_html( $url ) {
        $clean_url = esc_url_raw( trim( (string) $url ) );
        $parsed    = wp_parse_url( $clean_url );
        $scheme    = isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
        $host      = isset( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';

        if ( $clean_url === '' || $scheme !== 'https' || $host !== 'texasfieldarchery.org' ) {
            return array(
                'success' => false,
                'html'    => '',
                'error'   => 'Invalid TFAA source URL.',
            );
        }

        $response = wp_remote_get(
            $clean_url,
            array(
                'timeout'   => 25,
                'sslverify' => false,
                'headers'   => array(
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                    'Accept'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                ),
            )
        );

        if ( is_wp_error( $response ) ) {
            return array(
                'success' => false,
                'html'    => '',
                'error'   => 'HTTP request failed: ' . $response->get_error_message(),
            );
        }

        $status_code = intval( wp_remote_retrieve_response_code( $response ) );
        if ( $status_code < 200 || $status_code >= 300 ) {
            return array(
                'success' => false,
                'html'    => '',
                'error'   => 'TFAA server returned HTTP ' . $status_code . '.',
            );
        }

        $body = (string) wp_remote_retrieve_body( $response );
        if ( trim( $body ) === '' ) {
            return array(
                'success' => false,
                'html'    => '',
                'error'   => 'Empty HTML body returned from TFAA.',
            );
        }

        return array(
            'success' => true,
            'html'    => $body,
            'error'   => '',
        );
    }
}

/**
 * Fetch multiple remote HTML pages from texasfieldarchery.org concurrently in a single batch
 * via WordPress core's Requests::request_multiple() (curl_multi), validating every host via wp_parse_url().
 *
 * @param array $urls_by_key Associative map of item_key => TFAA HTTPS URL.
 * @return array             Associative map of item_key => array( 'success' => bool, 'html' => string, 'error' => string ).
 */
if ( ! function_exists( 'sywat_history_fetch_remote_html_batch' ) ) {
    function sywat_history_fetch_remote_html_batch( $urls_by_key ) {
        $results          = array();
        $requests_payload = array();

        if ( ! is_array( $urls_by_key ) || empty( $urls_by_key ) ) {
            return $results;
        }

        $headers = array(
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'Accept'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        );

        foreach ( $urls_by_key as $key => $raw_url ) {
            $clean_url = esc_url_raw( trim( (string) $raw_url ) );
            $parsed    = wp_parse_url( $clean_url );
            $scheme    = isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
            $host      = isset( $parsed['host'] ) ? strtolower( (string) $parsed['host'] ) : '';

            if ( $clean_url === '' || $scheme !== 'https' || $host !== 'texasfieldarchery.org' ) {
                $results[ $key ] = array(
                    'success' => false,
                    'html'    => '',
                    'error'   => 'Invalid TFAA source URL.',
                );
                continue;
            }

            $requests_payload[ $key ] = array(
                'url'     => $clean_url,
                'headers' => $headers,
                'type'    => 'GET',
            );
        }

        if ( empty( $requests_payload ) ) {
            return $results;
        }

        $options = array(
            'timeout'          => 25,
            'connect_timeout'  => 15,
            'verify'           => false,
            'follow_redirects' => true,
            'redirects'        => 5,
        );

        $responses = null;
        if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
            $responses = \WpOrg\Requests\Requests::request_multiple( $requests_payload, $options );
        } elseif ( class_exists( '\Requests' ) ) {
            $responses = \Requests::request_multiple( $requests_payload, $options );
        }

        if ( ! is_array( $responses ) ) {
            foreach ( $requests_payload as $key => $req ) {
                $results[ $key ] = sywat_history_fetch_remote_html( $req['url'] );
            }
            return $results;
        }

        foreach ( $requests_payload as $key => $req ) {
            $resp = isset( $responses[ $key ] ) ? $responses[ $key ] : null;
            if ( null === $resp ) {
                $results[ $key ] = array(
                    'success' => false,
                    'html'    => '',
                    'error'   => 'No response received from TFAA.',
                );
                continue;
            }

            if ( $resp instanceof \Exception || is_wp_error( $resp ) ) {
                $err_msg         = is_wp_error( $resp ) ? $resp->get_error_message() : $resp->getMessage();
                $results[ $key ] = array(
                    'success' => false,
                    'html'    => '',
                    'error'   => 'HTTP request failed: ' . $err_msg,
                );
                continue;
            }

            $status_code = isset( $resp->status_code ) ? intval( $resp->status_code ) : 0;
            if ( $status_code < 200 || $status_code >= 300 ) {
                $results[ $key ] = array(
                    'success' => false,
                    'html'    => '',
                    'error'   => 'TFAA server returned HTTP ' . $status_code . '.',
                );
                continue;
            }

            $body = isset( $resp->body ) ? (string) $resp->body : '';
            if ( trim( $body ) === '' ) {
                $results[ $key ] = array(
                    'success' => false,
                    'html'    => '',
                    'error'   => 'Empty HTML body returned from TFAA.',
                );
                continue;
            }

            $results[ $key ] = array(
                'success' => true,
                'html'    => $body,
                'error'   => '',
            );
        }

        return $results;
    }
}

/**
 * Retrieve O(1) lookup statistics of already-imported historical seasons and tournament counts.
 *
 * @return array Associative map keyed by season slug => array( 'exists' => bool, 'status' => string, 'event_count' => int ).
 */
if ( ! function_exists( 'sywat_history_get_existing_season_stats' ) ) {
    function sywat_history_get_existing_season_stats() {
        $seasons     = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : get_option( 'sywat_seasons_list', array() );
        $tournaments = get_option( 'sywat_tournaments_list', array() );
        $stats       = array();

        if ( is_array( $seasons ) ) {
            foreach ( $seasons as $s_slug => $s_data ) {
                $stats[ $s_slug ] = array(
                    'exists'      => true,
                    'status'      => ( is_array( $s_data ) && ! empty( $s_data['status'] ) ) ? (string) $s_data['status'] : 'archived',
                    'event_count' => 0,
                );
            }
        }

        if ( is_array( $tournaments ) ) {
            foreach ( $tournaments as $t_name => $t_data ) {
                if ( ! is_array( $t_data ) ) {
                    continue;
                }
                $s_slug = ! empty( $t_data['season_slug'] )
                    ? (string) $t_data['season_slug']
                    : ( ! empty( $t_data['season'] ) ? (string) $t_data['season'] : '' );

                if ( $s_slug === '' ) {
                    continue;
                }

                if ( ! isset( $stats[ $s_slug ] ) ) {
                    $stats[ $s_slug ] = array(
                        'exists'      => false,
                        'status'      => 'archived',
                        'event_count' => 0,
                    );
                }

                $stats[ $s_slug ]['event_count']++;
            }
        }

        return $stats;
    }
}

/**
 * Persist discovered TFAA seasons permanently in wp_options (autoload = false),
 * merging with any previously saved seasons so historical manifests are never lost.
 *
 * @param array $parsed_seasons List of canonical season payloads from sywat_history_parse_season_dropdown().
 * @return array                Hydrated list of discovered seasons ready for UI rendering.
 */
if ( ! function_exists( 'sywat_history_save_discovered_seasons' ) ) {
    function sywat_history_save_discovered_seasons( $parsed_seasons ) {
        $stored = get_option( 'sywat_history_discovered_seasons', array() );
        if ( ! is_array( $stored ) ) {
            $stored = array();
        }

        if ( is_array( $parsed_seasons ) ) {
            foreach ( $parsed_seasons as $season ) {
                if ( ! is_array( $season ) || empty( $season['slug'] ) ) {
                    continue;
                }

                $sid  = isset( $season['season_id'] ) ? intval( $season['season_id'] ) : 0;
                $slug = sanitize_title( (string) $season['slug'] );
                $key  = $sid > 0 ? 'id_' . $sid : 'slug_' . $slug;

                // Remove any prior slug-only fallback key if numeric season_id is now known
                if ( $sid > 0 && isset( $stored[ 'slug_' . $slug ] ) ) {
                    unset( $stored[ 'slug_' . $slug ] );
                }

                $stored[ $key ] = array(
                    'season_id'    => $sid,
                    'slug'         => $slug,
                    'name'         => ! empty( $season['name'] ) ? sanitize_text_field( (string) $season['name'] ) : $slug,
                    'type'         => ! empty( $season['type'] ) ? sanitize_text_field( (string) $season['type'] ) : 'Indoor',
                    'start_date'   => ! empty( $season['start_date'] ) ? sanitize_text_field( (string) $season['start_date'] ) : '',
                    'end_date'     => ! empty( $season['end_date'] ) ? sanitize_text_field( (string) $season['end_date'] ) : '',
                    'year_label'   => ! empty( $season['year_label'] ) ? sanitize_text_field( (string) $season['year_label'] ) : '',
                    'season_url'   => ! empty( $season['season_url'] ) ? esc_url_raw( (string) $season['season_url'] ) : '',
                    'best_n_count' => ! empty( $season['best_n_count'] ) ? intval( $season['best_n_count'] ) : 3,
                );
            }
        }

        update_option( 'sywat_history_discovered_seasons', $stored, false );
        wp_cache_delete( 'sywat_history_discovered_seasons', 'options' );

        return sywat_history_get_discovered_seasons();
    }
}

/**
 * Retrieve all permanently stored discovered TFAA seasons, hydrated in real time with
 * live imported tournament counts, discovered tournament counts, and local season status,
 * sorted chronologically descending by start_date.
 *
 * @return array Ordered list of hydrated season descriptors.
 */
if ( ! function_exists( 'sywat_history_get_discovered_seasons' ) ) {
    function sywat_history_get_discovered_seasons() {
        $stored = get_option( 'sywat_history_discovered_seasons', array() );
        if ( ! is_array( $stored ) ) {
            $stored = array();
        }

        $existing_stats   = sywat_history_get_existing_season_stats();
        $saved_events_map = get_option( 'sywat_history_discovered_events', array() );
        if ( ! is_array( $saved_events_map ) ) {
            $saved_events_map = array();
        }

        // Seed any already-imported historical season if discovered manifest is still empty
        if ( empty( $stored ) ) {
            $seasons_cfg = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : array();
            foreach ( $existing_stats as $s_slug => $st ) {
                if ( ! empty( $st['event_count'] ) && isset( $seasons_cfg[ $s_slug ] ) && ( $st['status'] === 'archived' ) ) {
                    $s_rec                       = $seasons_cfg[ $s_slug ];
                    $stored[ 'slug_' . $s_slug ] = array(
                        'season_id'    => 0,
                        'slug'         => $s_slug,
                        'name'         => ! empty( $s_rec['name'] ) ? (string) $s_rec['name'] : $s_slug,
                        'type'         => ! empty( $s_rec['type'] ) ? (string) $s_rec['type'] : 'Indoor',
                        'start_date'   => ! empty( $s_rec['start_date'] ) ? (string) $s_rec['start_date'] : '',
                        'end_date'     => ! empty( $s_rec['end_date'] ) ? (string) $s_rec['end_date'] : '',
                        'year_label'   => ! empty( $s_rec['year_label'] ) ? (string) $s_rec['year_label'] : '',
                        'season_url'   => '',
                        'best_n_count' => ! empty( $s_rec['best_n_count'] ) ? intval( $s_rec['best_n_count'] ) : 3,
                    );
                }
            }
            if ( ! empty( $stored ) ) {
                update_option( 'sywat_history_discovered_seasons', $stored, false );
                wp_cache_delete( 'sywat_history_discovered_seasons', 'options' );
            }
        }

        if ( empty( $stored ) ) {
            return array();
        }

        $hydrated = array();
        foreach ( $stored as $season ) {
            if ( ! is_array( $season ) || empty( $season['slug'] ) ) {
                continue;
            }

            $slug          = sanitize_title( (string) $season['slug'] );
            $stat          = isset( $existing_stats[ $slug ] ) ? $existing_stats[ $slug ] : array();
            $events_bucket = ( isset( $saved_events_map[ $slug ] ) && is_array( $saved_events_map[ $slug ] ) )
                ? $saved_events_map[ $slug ]
                : array();

            $season['imported']          = ! empty( $stat['event_count'] );
            $season['existing_events']   = isset( $stat['event_count'] ) ? intval( $stat['event_count'] ) : 0;
            $season['discovered_events'] = count( $events_bucket );
            $season['local_status']      = isset( $stat['status'] ) ? (string) $stat['status'] : 'new';

            $hydrated[] = $season;
        }

        usort( $hydrated, function( $a, $b ) {
            $date_a = isset( $a['start_date'] ) ? (string) $a['start_date'] : '';
            $date_b = isset( $b['start_date'] ) ? (string) $b['start_date'] : '';
            if ( $date_a !== $date_b ) {
                return strcmp( $date_b, $date_a );
            }
            $id_a = isset( $a['season_id'] ) ? intval( $a['season_id'] ) : 0;
            $id_b = isset( $b['season_id'] ) ? intval( $b['season_id'] ) : 0;
            if ( $id_a !== $id_b ) {
                return $id_b <=> $id_a;
            }
            return strcasecmp( isset( $b['name'] ) ? $b['name'] : '', isset( $a['name'] ) ? $a['name'] : '' );
        } );

        return $hydrated;
    }
}

/**
 * Persist a season's discovered tournament manifest permanently in wp_options (autoload = false),
 * keyed by season slug and event_id so individual tournaments and their import status survive page reloads.
 *
 * @param string $season_slug  Canonical season slug.
 * @param array  $events_list  Array of parsed event manifest items from sywat_history_parse_season_events_html().
 * @param bool   $skip_hydrate Optional flag to skip full-season option scan during high-speed batch commits.
 * @return array               Hydrated list of events for the target season (or empty array when $skip_hydrate is true).
 */
if ( ! function_exists( 'sywat_history_save_discovered_events' ) ) {
    function sywat_history_save_discovered_events( $season_slug, $events_list, $skip_hydrate = false ) {
        $clean_slug = sanitize_title( (string) $season_slug );
        if ( $clean_slug === '' ) {
            return array();
        }

        $all_saved = get_option( 'sywat_history_discovered_events', array() );
        if ( ! is_array( $all_saved ) ) {
            $all_saved = array();
        }

        $bucket = ( isset( $all_saved[ $clean_slug ] ) && is_array( $all_saved[ $clean_slug ] ) )
            ? $all_saved[ $clean_slug ]
            : array();

        if ( is_array( $events_list ) ) {
            foreach ( $events_list as $ev ) {
                if ( ! is_array( $ev ) ) {
                    continue;
                }
                $eid   = isset( $ev['event_id'] ) ? intval( $ev['event_id'] ) : 0;
                $title = isset( $ev['title'] ) ? sanitize_text_field( (string) $ev['title'] ) : '';
                if ( $eid <= 0 && $title === '' ) {
                    continue;
                }

                $ev_key = $eid > 0 ? 'ev_' . $eid : 'slug_' . sanitize_title( $title );

                $bucket[ $ev_key ] = array(
                    'event_id'    => $eid,
                    'event_url'   => ! empty( $ev['event_url'] ) ? esc_url_raw( (string) $ev['event_url'] ) : ( $eid > 0 ? 'https://texasfieldarchery.org/results/' . $eid : '' ),
                    'raw_title'   => ! empty( $ev['raw_title'] ) ? sanitize_text_field( (string) $ev['raw_title'] ) : $title,
                    'title'       => $title,
                    'season_id'   => isset( $ev['season_id'] ) ? intval( $ev['season_id'] ) : 0,
                    'season_slug' => $clean_slug,
                    'season_name' => ! empty( $ev['season_name'] ) ? sanitize_text_field( (string) $ev['season_name'] ) : $clean_slug,
                    'start_date'  => ! empty( $ev['start_date'] ) ? sanitize_text_field( (string) $ev['start_date'] ) : '',
                    'end_date'    => ! empty( $ev['end_date'] ) ? sanitize_text_field( (string) $ev['end_date'] ) : '',
                    'event_type'  => ! empty( $ev['event_type'] ) ? sanitize_text_field( (string) $ev['event_type'] ) : 'SYWAT',
                );
            }
        }

        $all_saved[ $clean_slug ] = $bucket;
        update_option( 'sywat_history_discovered_events', $all_saved, false );
        wp_cache_delete( 'sywat_history_discovered_events', 'options' );

        if ( $skip_hydrate ) {
            return array();
        }

        return sywat_history_get_discovered_events( $clean_slug );
    }
}

/**
 * Retrieve permanently stored discovered tournaments (either for a single season slug or all seasons),
 * hydrated in real time with already_imported status and imported archer scorecard counts
 * using a single set-based SQL GROUP BY count query on {$wpdb->prefix}sywat_registrations
 * (with a chunked set-based legacy wp_options fallback — zero N+1 per-tournament queries).
 *
 * @param string $season_slug Optional season slug. When empty, returns map of season_slug => events[].
 * @return array              Hydrated event list (if $season_slug supplied) or map of all seasons' events.
 */
if ( ! function_exists( 'sywat_history_get_discovered_events' ) ) {
    function sywat_history_get_discovered_events( $season_slug = '' ) {
        global $wpdb;

        $all_saved = get_option( 'sywat_history_discovered_events', array() );
        if ( ! is_array( $all_saved ) ) {
            $all_saved = array();
        }

        $existing_tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $existing_tournaments ) ) {
            $existing_tournaments = array();
        }

        $clean_slug        = sanitize_title( (string) $season_slug );
        $candidate_events  = array();
        $candidate_t_slugs = array();

        foreach ( $existing_tournaments as $t_name => $t_data ) {
            if ( ! is_array( $t_data ) ) {
                continue;
            }

            if ( $clean_slug !== '' ) {
                $t_season = ! empty( $t_data['season_slug'] )
                    ? sanitize_title( (string) $t_data['season_slug'] )
                    : ( ! empty( $t_data['season'] ) ? sanitize_title( (string) $t_data['season'] ) : '' );
                if ( $t_season !== $clean_slug ) {
                    continue;
                }
            }

            $t_slug = sanitize_title( $t_name );
            if ( $t_slug === '' ) {
                continue;
            }

            $candidate_events[ $t_name ] = array(
                'slug'     => $t_slug,
                'event_id' => isset( $t_data['tfaa_event_id'] ) ? intval( $t_data['tfaa_event_id'] ) : 0,
            );
            $candidate_t_slugs[ $t_slug ] = $t_slug;
        }

        // Set-based O(1) lookup map of tournament_slug => archer_count (zero N+1 queries)
        $counts_by_t_slug = array();
        if ( ! empty( $candidate_t_slugs ) ) {
            $slug_list   = array_values( $candidate_t_slugs );
            $store_ready = function_exists( 'sywat_reg_store_ensure_ready' )
                && function_exists( 'sywat_reg_store_table_name' )
                && sywat_reg_store_ensure_ready();

            if ( $store_ready ) {
                $reg_table = sywat_reg_store_table_name();
                foreach ( array_chunk( $slug_list, 250 ) as $slug_chunk ) {
                    $in_sql = implode( ', ', array_fill( 0, count( $slug_chunk ), '%s' ) );
                    $rows   = $wpdb->get_results(
                        $wpdb->prepare(
                            "SELECT tournament_slug, COUNT(*) AS cnt FROM {$reg_table} WHERE is_deleted = 0 AND tournament_slug IN ({$in_sql}) GROUP BY tournament_slug",
                            $slug_chunk
                        )
                    );
                    if ( is_array( $rows ) ) {
                        foreach ( $rows as $row ) {
                            if ( ! empty( $row->tournament_slug ) ) {
                                $counts_by_t_slug[ (string) $row->tournament_slug ] = intval( $row->cnt );
                            }
                        }
                    }
                }
            }

            // Bulk legacy fallback ONLY for any candidate slugs not present in InnoDB
            $missing_opt_names = array();
            $opt_to_slug_map   = array();
            foreach ( $slug_list as $cand_slug ) {
                if ( ! isset( $counts_by_t_slug[ $cand_slug ] ) ) {
                    $opt_key                     = 'sywat_scores_' . $cand_slug;
                    $missing_opt_names[]         = $opt_key;
                    $opt_to_slug_map[ $opt_key ] = $cand_slug;
                }
            }

            if ( ! empty( $missing_opt_names ) ) {
                foreach ( array_chunk( $missing_opt_names, 200 ) as $opt_chunk ) {
                    $in_sql   = implode( ', ', array_fill( 0, count( $opt_chunk ), '%s' ) );
                    $opt_rows = $wpdb->get_results(
                        $wpdb->prepare(
                            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$in_sql})",
                            $opt_chunk
                        )
                    );
                    if ( is_array( $opt_rows ) ) {
                        foreach ( $opt_rows as $opt_row ) {
                            $o_name = isset( $opt_row->option_name ) ? (string) $opt_row->option_name : '';
                            if ( $o_name !== '' && isset( $opt_to_slug_map[ $o_name ] ) ) {
                                $decoded = maybe_unserialize( $opt_row->option_value );
                                $counts_by_t_slug[ $opt_to_slug_map[ $o_name ] ] = is_array( $decoded ) ? count( $decoded ) : 0;
                            }
                        }
                    }
                }
            }
        }

        $imported_by_title    = array();
        $imported_by_event_id = array();

        foreach ( $candidate_events as $t_name => $meta ) {
            $t_slug  = $meta['slug'];
            $t_ev_id = $meta['event_id'];
            $a_count = isset( $counts_by_t_slug[ $t_slug ] ) ? $counts_by_t_slug[ $t_slug ] : 0;

            $info = array(
                'title'        => $t_name,
                'archer_count' => $a_count,
            );

            $imported_by_title[ strtolower( trim( $t_name ) ) ] = $info;
            if ( $t_ev_id > 0 ) {
                $imported_by_event_id[ $t_ev_id ] = $info;
            }
        }

        $hydrate_bucket = function( $bucket ) use ( $imported_by_title, $imported_by_event_id ) {
            $list = array();
            if ( ! is_array( $bucket ) ) {
                return $list;
            }
            foreach ( $bucket as $ev ) {
                if ( ! is_array( $ev ) ) {
                    continue;
                }
                $eid       = isset( $ev['event_id'] ) ? intval( $ev['event_id'] ) : 0;
                $title_key = isset( $ev['title'] ) ? strtolower( trim( (string) $ev['title'] ) ) : '';

                $match = null;
                if ( $eid > 0 && isset( $imported_by_event_id[ $eid ] ) ) {
                    $match = $imported_by_event_id[ $eid ];
                } elseif ( $title_key !== '' && isset( $imported_by_title[ $title_key ] ) ) {
                    $match = $imported_by_title[ $title_key ];
                }

                $ev['already_imported'] = ( null !== $match );
                $ev['archer_count']     = ( null !== $match ) ? intval( $match['archer_count'] ) : 0;
                $list[]                 = $ev;
            }

            usort( $list, function( $a, $b ) {
                $da = isset( $a['start_date'] ) ? (string) $a['start_date'] : '';
                $db = isset( $b['start_date'] ) ? (string) $b['start_date'] : '';
                if ( $da !== $db ) {
                    return strcmp( $da, $db );
                }
                return strcasecmp( isset( $a['title'] ) ? $a['title'] : '', isset( $b['title'] ) ? $b['title'] : '' );
            } );

            return $list;
        };

        if ( $clean_slug !== '' ) {
            return isset( $all_saved[ $clean_slug ] ) ? $hydrate_bucket( $all_saved[ $clean_slug ] ) : array();
        }

        $all_hydrated = array();
        foreach ( $all_saved as $s_slug => $bucket ) {
            $all_hydrated[ $s_slug ] = $hydrate_bucket( $bucket );
        }

        return $all_hydrated;
    }
}

/**
 * Insert or update an archived season configuration in sywat_seasons_list.
 * Seeds from sywat_get_seasons() first so active and default seasons are never lost,
 * and preserves existing active or upcoming season statuses if the season already exists locally.
 *
 * @param array $season_payload Canonical season descriptor from sywat_history_build_season_payload().
 * @return array                Saved canonical season record.
 */
if ( ! function_exists( 'sywat_history_upsert_season' ) ) {
    function sywat_history_upsert_season( $season_payload ) {
        if ( ! is_array( $season_payload ) || empty( $season_payload['slug'] ) ) {
            return array();
        }

        $slug    = sanitize_title( (string) $season_payload['slug'] );
        $seasons = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : get_option( 'sywat_seasons_list', array() );
        if ( ! is_array( $seasons ) ) {
            $seasons = array();
        }

        $existing = isset( $seasons[ $slug ] ) && is_array( $seasons[ $slug ] ) ? $seasons[ $slug ] : array();
        $status   = ( ! empty( $existing['status'] ) && in_array( $existing['status'], array( 'active', 'upcoming' ), true ) )
            ? $existing['status']
            : 'archived';

        $record = array(
            'slug'         => $slug,
            'name'         => ! empty( $season_payload['name'] ) ? sanitize_text_field( (string) $season_payload['name'] ) : $slug,
            'type'         => ! empty( $season_payload['type'] ) ? sanitize_text_field( (string) $season_payload['type'] ) : 'Indoor',
            'start_date'   => ! empty( $season_payload['start_date'] ) ? sanitize_text_field( (string) $season_payload['start_date'] ) : '2010-10-01',
            'end_date'     => ! empty( $season_payload['end_date'] ) ? sanitize_text_field( (string) $season_payload['end_date'] ) : '2011-03-31',
            'year_label'   => ! empty( $season_payload['year_label'] ) ? sanitize_text_field( (string) $season_payload['year_label'] ) : '',
            'status'       => $status,
            'best_n_count' => ! empty( $season_payload['best_n_count'] ) ? intval( $season_payload['best_n_count'] ) : 3,
        );

        if ( ! empty( $existing['pricing_profiles'] ) ) {
            $record['pricing_profiles'] = $existing['pricing_profiles'];
        }
        if ( isset( $existing['promo_enabled'] ) ) {
            $record['promo_enabled'] = $existing['promo_enabled'];
        }

        $seasons[ $slug ] = $record;
        update_option( 'sywat_seasons_list', $seasons, false );
        wp_cache_delete( 'sywat_seasons_list', 'options' );

        return $record;
    }
}

/**
 * Atomically persist a historical tournament and all parsed score rows into the indexed
 * {$wpdb->prefix}sywat_registrations InnoDB store inside a nested-safe transaction (with
 * legacy wp_options fallback when the store helper is unavailable, autoload = false),
 * flushing sywat_tournaments_list, sywat_locks_{slug}, and discovered manifests strictly post-COMMIT.
 *
 * @param array $event_item    Normalized tournament manifest item.
 * @param array $season_record Canonical season record.
 * @param array $parsed_card   Output from sywat_history_parse_event_scorecard_html().
 * @return array               Result summary array with 'success', 'archer_count', 'title', and 'error'.
 */
if ( ! function_exists( 'sywat_history_save_event_scores_atomic' ) ) {
    function sywat_history_save_event_scores_atomic( $event_item, $season_record, $parsed_card ) {
        global $wpdb;

        $t_name   = isset( $event_item['title'] ) ? trim( (string) $event_item['title'] ) : '';
        $event_id = isset( $event_item['event_id'] ) ? intval( $event_item['event_id'] ) : 0;

        if ( $t_name === '' || $event_id <= 0 ) {
            return array(
                'success'      => false,
                'archer_count' => 0,
                'title'        => $t_name,
                'error'        => 'Missing tournament title or TFAA event ID.',
            );
        }

        $t_slug     = sanitize_title( $t_name );
        $start_date = ! empty( $parsed_card['extracted_start_date'] )
            ? $parsed_card['extracted_start_date']
            : ( ! empty( $event_item['start_date'] ) ? $event_item['start_date'] : '2010-10-01' );
        $end_date   = ! empty( $parsed_card['extracted_end_date'] )
            ? $parsed_card['extracted_end_date']
            : ( ! empty( $event_item['end_date'] ) ? $event_item['end_date'] : $start_date );

        $entries = ( isset( $parsed_card['entries'] ) && is_array( $parsed_card['entries'] ) )
            ? $parsed_card['entries']
            : array();

        $created_at = $start_date . ' 12:00:00';
        $built      = sywat_history_build_score_records( $t_name, $event_id, $entries, $created_at );
        $new_regs   = $built['registrations'];
        $new_scores = $built['scores'];

        // 1. Stage tournament configuration in memory first; flush to wp_options strictly AFTER score transaction commits
        $tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $tournaments ) ) {
            $tournaments = array();
        }

        $t_record = sywat_history_build_tournament_record( $event_item, $season_record, $start_date, $end_date );
        if ( ! empty( $new_regs ) ) {
            $cnt_20  = 0;
            $cnt_cub = 0;
            foreach ( $new_regs as $r_item ) {
                if ( isset( $r_item['distance'] ) && $r_item['distance'] === 'Cub' ) {
                    $cnt_cub++;
                } else {
                    $cnt_20++;
                }
            }
            $t_record['lines'][0]['cap_20yd'] = max( 250, $cnt_20 );
            $t_record['lines'][0]['cap_cub']  = max( 50, $cnt_cub );
        }

        $tournaments[ $t_name ] = $t_record;

        // 2. Primary Persistence: Indexed {$wpdb->prefix}sywat_registrations InnoDB Store
        if ( function_exists( 'sywat_reg_store_upsert_batch' ) ) {
            $tx_started = false;
            if ( function_exists( 'sywat_reg_store_begin_transaction' ) ) {
                $tx_started = sywat_reg_store_begin_transaction();
            } else {
                $wpdb->query( 'START TRANSACTION' );
                $tx_started = true;
            }

            try {
                // Remove any prior historical rows for this tournament before batch-upserting fresh records
                if ( function_exists( 'sywat_reg_store_get_tournament_records' ) && function_exists( 'sywat_reg_store_delete_records_batch' ) ) {
                    $existing_rows  = sywat_reg_store_get_tournament_records( $t_name, array( 'exclude_historical' => false ) );
                    $stale_hist_ids = array();
                    $hist_id_prefix = 'hist_' . $event_id . '_';
                    if ( is_array( $existing_rows ) ) {
                        foreach ( $existing_rows as $ex_row ) {
                            $ex_id = isset( $ex_row['id'] ) ? (string) $ex_row['id'] : '';
                            if ( $ex_id !== '' && ( ! empty( $ex_row['historical_import'] ) || strpos( $ex_id, $hist_id_prefix ) === 0 ) ) {
                                if ( ! isset( $new_regs[ $ex_id ] ) ) {
                                    $stale_hist_ids[] = $ex_id;
                                }
                            }
                        }
                    }
                    if ( ! empty( $stale_hist_ids ) ) {
                        sywat_reg_store_delete_records_batch( $stale_hist_ids, $t_name );
                    }
                }

                if ( ! empty( $new_regs ) ) {
                    $upsert_res = sywat_reg_store_upsert_batch(
                        $t_name,
                        array_values( $new_regs ),
                        array( 'tournaments_map' => $tournaments )
                    );
                    if ( empty( $upsert_res['success'] ) ) {
                        if ( $tx_started ) {
                            if ( function_exists( 'sywat_reg_store_rollback_transaction' ) ) {
                                sywat_reg_store_rollback_transaction();
                            } else {
                                $wpdb->query( 'ROLLBACK' );
                            }
                        }
                        return array(
                            'success'      => false,
                            'archer_count' => 0,
                            'title'        => $t_name,
                            'error'        => ! empty( $upsert_res['message'] ) ? (string) $upsert_res['message'] : 'Database error while batch-inserting historical score rows.',
                        );
                    }
                }

                if ( $tx_started ) {
                    if ( function_exists( 'sywat_reg_store_commit_transaction' ) ) {
                        if ( ! sywat_reg_store_commit_transaction() ) {
                            return array(
                                'success'      => false,
                                'archer_count' => 0,
                                'title'        => $t_name,
                                'error'        => 'Database commit failed while saving historical score rows.',
                            );
                        }
                    } else {
                        $wpdb->query( 'COMMIT' );
                    }
                }
            } catch ( \Throwable $e ) {
                if ( $tx_started ) {
                    if ( function_exists( 'sywat_reg_store_rollback_transaction' ) ) {
                        sywat_reg_store_rollback_transaction();
                    } else {
                        $wpdb->query( 'ROLLBACK' );
                    }
                }
                return array(
                    'success'      => false,
                    'archer_count' => 0,
                    'title'        => $t_name,
                    'error'        => 'Database error while saving historical score rows: ' . $e->getMessage(),
                );
            }

            // Post-Commit Side-Effects: publish tournament config and lock line 0 strictly AFTER COMMIT
            update_option( 'sywat_tournaments_list', $tournaments, false );
            wp_cache_delete( 'sywat_tournaments_list', 'options' );
            update_option( 'sywat_locks_' . $t_slug, array( '0' => 1 ), false );
            wp_cache_delete( 'sywat_locks_' . $t_slug, 'options' );
        } else {
            // Legacy wp_options fallback when reg-store sub-module is unavailable
            $existing_master_regs = get_option( 'sywat_registrations_' . $t_slug, array() );
            $merged_master_regs   = array();
            if ( is_array( $existing_master_regs ) ) {
                foreach ( $existing_master_regs as $k => $v ) {
                    if ( strpos( (string) $k, 'hist_' ) !== 0 ) {
                        $merged_master_regs[ $k ] = $v;
                    }
                }
            }
            foreach ( $new_regs as $k => $v ) {
                $merged_master_regs[ $k ] = $v;
            }

            $existing_scores_map = get_option( 'sywat_scores_' . $t_slug, array() );
            $merged_scores_map   = array();
            if ( is_array( $existing_scores_map ) ) {
                foreach ( $existing_scores_map as $k => $v ) {
                    if ( strpos( (string) $k, 'hist_' ) !== 0 ) {
                        $merged_scores_map[ $k ] = $v;
                    }
                }
            }
            foreach ( $new_scores as $k => $v ) {
                $merged_scores_map[ $k ] = $v;
            }

            $hist_prefix = 'sywat_t_' . $t_slug . '_hist_';
            $wpdb->query( 'START TRANSACTION' );

            $deleted = $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like( $hist_prefix ) . '%'
                )
            );

            if ( false === $deleted ) {
                $wpdb->query( 'ROLLBACK' );
                return array(
                    'success'      => false,
                    'archer_count' => 0,
                    'title'        => $t_name,
                    'error'        => 'Database error while clearing prior historical rows.',
                );
            }

            if ( ! empty( $new_regs ) ) {
                $chunks = array_chunk( $new_regs, 250, true );
                foreach ( $chunks as $chunk ) {
                    $placeholders = array();
                    $values       = array();

                    foreach ( $chunk as $reg_id => $reg_payload ) {
                        $placeholders[] = "(%s, %s, 'no')";
                        $values[]       = 'sywat_t_' . $t_slug . '_' . $reg_id;
                        $values[]       = maybe_serialize( $reg_payload );
                    }

                    $sql = "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES "
                         . implode( ', ', $placeholders )
                         . " ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'";

                    $inserted = $wpdb->query( $wpdb->prepare( $sql, $values ) );
                    if ( false === $inserted ) {
                        $wpdb->query( 'ROLLBACK' );
                        return array(
                            'success'      => false,
                            'archer_count' => 0,
                            'title'        => $t_name,
                            'error'        => 'Database error while batch-inserting historical score rows.',
                        );
                    }
                }
            }

            $wpdb->query( 'COMMIT' );

            // Post-Commit Side-Effects: update tournament list, master maps, locks, and caches strictly AFTER COMMIT
            update_option( 'sywat_tournaments_list', $tournaments, false );
            update_option( 'sywat_registrations_' . $t_slug, $merged_master_regs, false );
            update_option( 'sywat_scores_' . $t_slug, $merged_scores_map, false );
            update_option( 'sywat_locks_' . $t_slug, array( '0' => 1 ), false );

            wp_cache_delete( 'sywat_tournaments_list', 'options' );
            wp_cache_delete( 'sywat_registrations_' . $t_slug, 'options' );
            wp_cache_delete( 'sywat_scores_' . $t_slug, 'options' );
            wp_cache_delete( 'sywat_locks_' . $t_slug, 'options' );
        }

        // Ensure discovered events manifest reflects this tournament permanently (skip O(N^2) re-hydrate)
        $season_slug_val = isset( $season_record['slug'] ) ? (string) $season_record['slug'] : '';
        if ( $season_slug_val !== '' ) {
            sywat_history_save_discovered_events(
                $season_slug_val,
                array(
                    array(
                        'event_id'    => $event_id,
                        'event_url'   => 'https://texasfieldarchery.org/results/' . $event_id,
                        'raw_title'   => isset( $event_item['raw_title'] ) ? $event_item['raw_title'] : $t_name,
                        'title'       => $t_name,
                        'season_slug' => $season_slug_val,
                        'season_name' => isset( $season_record['name'] ) ? $season_record['name'] : $season_slug_val,
                        'start_date'  => $start_date,
                        'end_date'    => $end_date,
                        'event_type'  => isset( $event_item['event_type'] ) ? $event_item['event_type'] : 'SYWAT',
                    ),
                ),
                true
            );
        }

        return array(
            'success'      => true,
            'archer_count' => count( $new_regs ),
            'title'        => $t_name,
            'error'        => '',
        );
    }
}

/**
 * Purge all imported historical tournaments and score rows for a specific season slug
 * from the indexed {$wpdb->prefix}sywat_registrations InnoDB store (and legacy wp_options keys)
 * inside an explicit SQL transaction, flushing object caches and master option lists strictly post-COMMIT
 * while preserving permanent discovered manifests.
 *
 * @param string $season_slug Target archived season slug.
 * @return array              Summary array with 'success', 'events_removed', 'rows_removed', and 'message'.
 */
if ( ! function_exists( 'sywat_history_purge_season_data' ) ) {
    function sywat_history_purge_season_data( $season_slug ) {
        global $wpdb;

        $clean_slug = sanitize_title( (string) $season_slug );
        if ( $clean_slug === '' ) {
            return array(
                'success'        => false,
                'events_removed' => 0,
                'rows_removed'   => 0,
                'message'        => 'Invalid season slug.',
            );
        }

        $tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $tournaments ) ) {
            $tournaments = array();
        }

        $target_slugs        = array();
        $has_non_hist_events = false;

        foreach ( $tournaments as $t_name => $t_data ) {
            if ( ! is_array( $t_data ) ) {
                continue;
            }
            $t_season = ! empty( $t_data['season_slug'] )
                ? (string) $t_data['season_slug']
                : ( ! empty( $t_data['season'] ) ? (string) $t_data['season'] : '' );

            if ( $t_season !== $clean_slug ) {
                continue;
            }

            if ( ! empty( $t_data['historical_import'] ) ) {
                $t_slug = sanitize_title( $t_name );
                if ( $t_slug !== '' ) {
                    $target_slugs[ $t_name ] = $t_slug;
                }
            } else {
                $has_non_hist_events = true;
            }
        }

        if ( empty( $target_slugs ) ) {
            return array(
                'success'        => true,
                'events_removed' => 0,
                'rows_removed'   => 0,
                'message'        => 'No imported historical events found for this season.',
            );
        }

        $rows_removed    = 0;
        $unique_t_slugs  = array_values( array_unique( array_values( $target_slugs ) ) );
        $cache_keys      = array();
        $exact_opt_names = array();

        foreach ( $unique_t_slugs as $t_slug ) {
            $opt_group = array(
                'sywat_registrations_' . $t_slug,
                'sywat_scores_' . $t_slug,
                'sywat_locks_' . $t_slug,
                'sywat_dates_' . $t_slug,
            );
            foreach ( $opt_group as $opt_name ) {
                $exact_opt_names[] = $opt_name;
                $cache_keys[]      = $opt_name;
            }
        }

        // 1. Purge historical rows from indexed {$wpdb->prefix}sywat_registrations InnoDB store using set-based SQL
        $store_ready = function_exists( 'sywat_reg_store_ensure_ready' )
            && function_exists( 'sywat_reg_store_table_name' )
            && sywat_reg_store_ensure_ready();

        $wpdb->query( 'START TRANSACTION' );

        if ( $store_ready ) {
            $reg_table = sywat_reg_store_table_name();
            foreach ( array_chunk( $unique_t_slugs, 250 ) as $slug_chunk ) {
                $in_sql      = implode( ', ', array_fill( 0, count( $slug_chunk ), '%s' ) );
                $deleted_cnt = $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$reg_table} WHERE is_historical = 1 AND tournament_slug IN ({$in_sql})",
                        $slug_chunk
                    )
                );
                if ( false === $deleted_cnt ) {
                    $wpdb->query( 'ROLLBACK' );
                    return array(
                        'success'        => false,
                        'events_removed' => 0,
                        'rows_removed'   => 0,
                        'message'        => 'Database error while purging historical InnoDB score rows.',
                    );
                }
                $rows_removed += intval( $deleted_cnt );
            }
        }

        // 2. Purge legacy wp_options historical rows and exact tournament cache options inside the SQL transaction
        foreach ( $unique_t_slugs as $t_slug ) {
            $deleted_opts = $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like( 'sywat_t_' . $t_slug . '_hist_' ) . '%'
                )
            );
            if ( false === $deleted_opts ) {
                $wpdb->query( 'ROLLBACK' );
                return array(
                    'success'        => false,
                    'events_removed' => 0,
                    'rows_removed'   => 0,
                    'message'        => 'Database error while purging legacy historical options.',
                );
            }
            if ( ! $store_ready ) {
                $rows_removed += intval( $deleted_opts );
            }
        }

        if ( ! empty( $exact_opt_names ) ) {
            foreach ( array_chunk( $exact_opt_names, 250 ) as $opt_chunk ) {
                $in_sql       = implode( ', ', array_fill( 0, count( $opt_chunk ), '%s' ) );
                $deleted_maps = $wpdb->query(
                    $wpdb->prepare(
                        "DELETE FROM {$wpdb->options} WHERE option_name IN ({$in_sql})",
                        $opt_chunk
                    )
                );
                if ( false === $deleted_maps ) {
                    $wpdb->query( 'ROLLBACK' );
                    return array(
                        'success'        => false,
                        'events_removed' => 0,
                        'rows_removed'   => 0,
                        'message'        => 'Database error while removing tournament score caches.',
                    );
                }
            }
        }

        $wpdb->query( 'COMMIT' );

        // 3. Post-Commit Side-Effects: invalidate WP object caches and update tournament/season registries strictly AFTER COMMIT
        foreach ( $cache_keys as $ck ) {
            wp_cache_delete( $ck, 'options' );
        }
        wp_cache_delete( 'alloptions', 'options' );

        foreach ( array_keys( $target_slugs ) as $t_name ) {
            unset( $tournaments[ $t_name ] );
        }

        update_option( 'sywat_tournaments_list', $tournaments, false );
        wp_cache_delete( 'sywat_tournaments_list', 'options' );

        if ( ! $has_non_hist_events ) {
            $seasons = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : get_option( 'sywat_seasons_list', array() );
            if ( is_array( $seasons ) && isset( $seasons[ $clean_slug ] ) ) {
                $s_status = isset( $seasons[ $clean_slug ]['status'] ) ? $seasons[ $clean_slug ]['status'] : 'archived';
                if ( $s_status === 'archived' ) {
                    unset( $seasons[ $clean_slug ] );
                    update_option( 'sywat_seasons_list', $seasons, false );
                    wp_cache_delete( 'sywat_seasons_list', 'options' );
                }
            }
        }

        $events_removed = count( $target_slugs );
        return array(
            'success'        => true,
            'events_removed' => $events_removed,
            'rows_removed'   => $rows_removed,
            'message'        => "Purged {$events_removed} imported event(s) and {$rows_removed} historical score row(s).",
        );
    }
}
