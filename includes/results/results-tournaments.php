<?php
/**
 * Sub-Module: Public Tournament Results View
 * Path: includes/results/results-tournaments.php
 * Description: Pure presentation and quick-edit controller for the season-scoped public tournament directory and single-tournament category leaderboards. Includes an inline Season selector in the directory header bar (defaulting to the active season while preserving season selection across directory, detail, and standings views), delegates host/location resolution to results-helpers.php (zero hardcoded shop names), URL-encodes tournament query parameters (preserving "&" in tournament titles), renders 1-day scoreboards as well as multi-day (Day 1 / Day 2 / Day 3 + Total) State Championship scoreboards and conditional Inside-Out ("I/Os") tie-breaker columns, formats and tie-sorts archers as "LastName, FirstName" with dual-format live search indexing, preserves incomplete "[INC]" rounds in their primary division/style with "[INC]" displayed next to the archer's name (while stripping tags in the Quick Edit modal), routes explicit Guest entries, gates in-page Quick Edit via sywat_can_quick_edit_results() with atomic InnoDB registration store persistence and accurate stale_write optimistic concurrency checking (expected_version) for operational tournaments, and wires the staff Quick Edit modal strictly to database-configured Age Divisions and Shooting Styles.
 * Compliance: Pure View layer — zero hardcoded shop/division/style lists, zero inline style attributes, zero element.style.* mutations, opt-out shielded script blocks, class-based visibility toggling, accurate array-based optimistic concurrency enforcement on operational Quick Edit writes, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.3.6
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Action Handler: In-Page Quick Edit Archer Record
 *
 * @return void
 */
if ( ! function_exists( 'sywat_handle_results_quick_edit' ) ) {
    function sywat_handle_results_quick_edit() {
        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset( $_POST['sywat_action'] ) && $_POST['sywat_action'] === 'results_quick_edit_archer' ) {
            if ( ! isset( $_POST['sywat_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sywat_nonce'] ) ), 'sywat_results_edit_action' ) ) {
                return;
            }

            if ( ! is_user_logged_in() || ! function_exists( 'sywat_can_quick_edit_results' ) || ! sywat_can_quick_edit_results() ) {
                return;
            }

            $tourn_name       = isset( $_POST['tournament_name'] ) ? trim( html_entity_decode( sanitize_text_field( wp_unslash( $_POST['tournament_name'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
            $reg_id           = isset( $_POST['reg_id'] ) ? sanitize_text_field( wp_unslash( $_POST['reg_id'] ) ) : '';
            $expected_version = isset( $_POST['expected_version'] ) ? max( 0, intval( wp_unslash( $_POST['expected_version'] ) ) ) : 0;
            $active_slug      = sanitize_title( $tourn_name );
            $opt_key          = 'sywat_t_' . $active_slug . '_' . $reg_id;

            $reg = function_exists( 'sywat_reg_store_get_record' )
                ? sywat_reg_store_get_record( $tourn_name, $reg_id )
                : get_option( $opt_key );

            if ( ! is_array( $reg ) ) {
                $reg = get_option( $opt_key );
            }

            if ( $reg && is_array( $reg ) ) {
                if ( isset( $_POST['archer_name'] ) ) {
                    $clean_name = trim( sanitize_text_field( wp_unslash( $_POST['archer_name'] ) ) );
                    if ( $clean_name !== '' ) {
                        $reg['name'] = $clean_name;
                    }
                }

                $raw_div   = isset( $_POST['division'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['division'] ) ) ) : ( isset( $reg['division'] ) ? $reg['division'] : '' );
                $raw_style = isset( $_POST['style'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['style'] ) ) ) : ( isset( $reg['style'] ) ? $reg['style'] : '' );

                $division = ( $raw_div !== '' && strcasecmp( $raw_div, 'No Show' ) !== 0 && function_exists( 'sywat_shooting_styles_normalize_division' ) )
                    ? sywat_shooting_styles_normalize_division( $raw_div )
                    : $raw_div;

                $style = ( $raw_style !== '' && strcasecmp( $raw_style, 'No Show' ) !== 0 && strcasecmp( $raw_style, 'Guest' ) !== 0 && function_exists( 'sywat_shooting_styles_normalize_style' ) )
                    ? sywat_shooting_styles_normalize_style( $raw_style )
                    : $raw_style;

                if ( strcasecmp( $division, 'No Show' ) !== 0 && strcasecmp( $style, 'No Show' ) !== 0 && strcasecmp( $style, 'Guest' ) !== 0 && function_exists( 'sywat_resolve_style_and_division' ) ) {
                    $resolved = sywat_resolve_style_and_division( $style, $division );
                    if ( is_array( $resolved ) ) {
                        if ( ! empty( $resolved['style'] ) ) {
                            $style = $resolved['style'];
                        }
                        if ( ! empty( $resolved['division'] ) ) {
                            $division = $resolved['division'];
                        }
                    }
                }

                if ( $division !== '' ) {
                    $reg['division'] = $division;
                    if ( function_exists( 'sywat_shooting_styles_get_division_distance' ) ) {
                        $reg['distance'] = sywat_shooting_styles_get_division_distance( $division );
                    } else {
                        $reg['distance'] = ( stripos( $division, 'Cub' ) !== false ) ? 'Cub' : '20yd';
                    }

                    // Keep Individual Youth/Adult paid tier in sync if not Family, Field Governor, or Waitlist
                    if ( isset( $reg['paid'] ) && in_array( $reg['paid'], array( 'Youth', 'Adult' ), true ) && function_exists( 'sywat_shooting_styles_get_division_rate_tier' ) ) {
                        $reg['paid'] = sywat_shooting_styles_get_division_rate_tier( $division );
                    }
                }

                if ( isset( $_POST['gender'] ) ) {
                    $reg['gender'] = sanitize_text_field( wp_unslash( $_POST['gender'] ) );
                }

                if ( $style !== '' ) {
                    $reg['style'] = $style;
                }

                if ( isset( $_POST['score'] ) ) {
                    $reg['score'] = max( 0, min( 900, intval( wp_unslash( $_POST['score'] ) ) ) );
                }
                if ( isset( $_POST['x_count'] ) ) {
                    $reg['x_count'] = max( 0, min( 180, intval( wp_unslash( $_POST['x_count'] ) ) ) );
                }
                if ( isset( $_POST['io_count'] ) ) {
                    $io_val          = max( 0, min( 180, intval( wp_unslash( $_POST['io_count'] ) ) ) );
                    $reg['io_count'] = $io_val;
                    if ( $io_val > 0 ) {
                        $reg['has_io'] = 1;
                    }
                }

                if ( empty( $reg['tournament'] ) ) {
                    $reg['tournament'] = $tourn_name;
                }
                if ( empty( $reg['id'] ) ) {
                    $reg['id'] = $reg_id;
                }

                $is_operational = class_exists( 'SYWAT_Reg_Store' )
                    && method_exists( 'SYWAT_Reg_Store', 'is_operational_tournament_slug' )
                    && SYWAT_Reg_Store::is_operational_tournament_slug( $active_slug );

                if ( $is_operational && function_exists( 'sywat_reg_store_upsert_record' ) ) {
                    $upsert_opts = array();
                    if ( $expected_version > 0 ) {
                        $upsert_opts['expected_version'] = $expected_version;
                    }
                    $upsert_res = sywat_reg_store_upsert_record( $reg, $upsert_opts );
                    if ( is_wp_error( $upsert_res ) ) {
                        $err_code = $upsert_res->get_error_code();
                        $err_msg  = ( $err_code === 'sywat_version_conflict' || $err_code === 'stale_write' )
                            ? 'Updated by another staff member — refresh row. The latest score has been loaded below; please review and save again if needed.'
                            : $upsert_res->get_error_message();
                        $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">' . esc_html( $err_msg ) . '</div>';
                    } elseif ( ! is_array( $upsert_res ) || empty( $upsert_res['success'] ) ) {
                        $res_code = is_array( $upsert_res ) && isset( $upsert_res['code'] ) ? (string) $upsert_res['code'] : 'save_failed';
                        $err_msg  = ( $res_code === 'stale_write' || $res_code === 'sywat_version_conflict' )
                            ? 'Updated by another staff member — refresh row. The latest score has been loaded below; please review and save again if needed.'
                            : ( is_array( $upsert_res ) && ! empty( $upsert_res['message'] ) ? (string) $upsert_res['message'] : 'Unable to save Quick Edit changes.' );
                        $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">' . esc_html( $err_msg ) . '</div>';
                    } else {
                        $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Successfully updated <strong>' . esc_html( $reg['name'] ) . '</strong>.</div>';
                    }
                } else {
                    update_option( $opt_key, $reg, false );
                    wp_cache_delete( $opt_key, 'options' );

                    // Keep historical tournament master scores & registrations caches synchronized
                    $scores_map = get_option( 'sywat_scores_' . $active_slug, array() );
                    if ( is_array( $scores_map ) && isset( $scores_map[ $reg_id ] ) ) {
                        $scores_map[ $reg_id ]['score'] = isset( $reg['score'] ) ? intval( $reg['score'] ) : 0;
                        $scores_map[ $reg_id ]['xs']    = isset( $reg['x_count'] ) ? intval( $reg['x_count'] ) : 0;
                        if ( isset( $reg['io_count'] ) ) {
                            $scores_map[ $reg_id ]['io_count'] = intval( $reg['io_count'] );
                        }
                        if ( ! empty( $reg['has_io'] ) ) {
                            $scores_map[ $reg_id ]['has_io'] = 1;
                        }
                        $scores_map[ $reg_id ]['saved_at'] = current_time( 'mysql' );
                        update_option( 'sywat_scores_' . $active_slug, $scores_map, false );
                    }

                    $master_regs = get_option( 'sywat_registrations_' . $active_slug, array() );
                    if ( is_array( $master_regs ) && isset( $master_regs[ $reg_id ] ) ) {
                        $master_regs[ $reg_id ] = $reg;
                        update_option( 'sywat_registrations_' . $active_slug, $master_regs, false );
                    }

                    $GLOBALS['sywat_results_quick_edit_notice'] = '<div id="sywat-notice" class="sywat-alert sywat-alert-success">Successfully updated <strong>' . esc_html( $reg['name'] ) . '</strong>.</div>';
                }
            }
        }
    }
    add_action( 'init', 'sywat_handle_results_quick_edit' );
}

/**
 * Render Public Tournament Directory Listing scoped by Season with Host Location Filter & Turnout Stats.
 *
 * @param string $selected_season_slug Requested season slug (defaults to active season).
 * @return void
 */
if ( ! function_exists( 'sywat_render_public_tournament_directory' ) ) {
    function sywat_render_public_tournament_directory( $selected_season_slug = '' ) {
        $seasons = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : array();
        if ( ! is_array( $seasons ) ) {
            $seasons = array();
        }

        if ( $selected_season_slug === '' || ( ! empty( $seasons ) && ! isset( $seasons[ $selected_season_slug ] ) ) ) {
            $active_s             = function_exists( 'sywat_get_active_season' ) ? sywat_get_active_season() : array();
            $selected_season_slug = ( ! empty( $active_s['slug'] ) && isset( $seasons[ $active_s['slug'] ] ) )
                ? $active_s['slug']
                : ( ! empty( $seasons ) ? (string) key( $seasons ) : '' );
        }

        $all_tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( ! is_array( $all_tournaments ) ) {
            $all_tournaments = array();
        }

        $tournaments = array();
        if ( $selected_season_slug !== '' && ! empty( $seasons ) ) {
            foreach ( $all_tournaments as $t_name => $t_data ) {
                $t_season = function_exists( 'sywat_get_tournament_season_slug' )
                    ? sywat_get_tournament_season_slug( $t_data )
                    : ( isset( $t_data['season'] ) ? (string) $t_data['season'] : ( isset( $t_data['season_slug'] ) ? (string) $t_data['season_slug'] : '' ) );

                if ( $t_season === $selected_season_slug ) {
                    $tournaments[ $t_name ] = $t_data;
                }
            }
        } else {
            $tournaments = $all_tournaments;
        }

        $all_shops          = function_exists( 'sywat_get_shops' ) ? sywat_get_shops() : array();
        $has_loc_resolver   = function_exists( 'sywat_resolve_tournament_directory_location' );
        $filter_shops       = array();
        $resolved_locations = array();

        foreach ( $tournaments as $t_name => $t_data ) {
            $loc_label = $has_loc_resolver
                ? sywat_resolve_tournament_directory_location( $t_name, $t_data, $all_shops )
                : trim( preg_replace( '/\s*(?:-|–|—)\s*\d+\s*$/', '', (string) $t_name ) );

            $resolved_locations[ $t_name ] = $loc_label;
            if ( $loc_label !== '' ) {
                $filter_shops[ strtolower( $loc_label ) ] = $loc_label;
            }
        }
        asort( $filter_shops, SORT_NATURAL | SORT_FLAG_CASE );

        // Sort tournaments chronologically by start_date ASC (Oldest to Newest)
        uasort( $tournaments, function( $a, $b ) {
            $a_date = ( is_array( $a ) && ! empty( $a['start_date'] ) ) ? $a['start_date'] : '';
            $b_date = ( is_array( $b ) && ! empty( $b['start_date'] ) ) ? $b['start_date'] : '';
            if ( $a_date === $b_date ) {
                return 0;
            }
            return ( $a_date < $b_date ) ? -1 : 1;
        } );

        $can_edit_scores     = function_exists( 'sywat_can_edit_scores' ) && sywat_can_edit_scores();
        $script_optout_attrs = defined( 'SYWAT_SCRIPT_OPTOUT_ATTRS' ) ? SYWAT_SCRIPT_OPTOUT_ATTRS : '';
        ?>
        <div class="sywat-public-card">
            <div class="sywat-card-header-bar">
                <div>
                    <h2>🎯 Individual Tournament Directory</h2>
                    <div class="sywat-subtitle">
                        Select a completed tournament below to view official scores and category leaderboards.
                    </div>
                </div>

                <?php if ( ! empty( $seasons ) ) : ?>
                    <form method="get" id="sywat_dir_season_form" class="sywat-header-inline-select">
                        <input type="hidden" name="view" value="tournaments">
                        <label for="sywat_dir_season_select"><strong>Season:</strong></label>
                        <select name="season" id="sywat_dir_season_select" onchange="this.form.submit()">
                            <?php foreach ( $seasons as $slug => $s ) : ?>
                                <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $selected_season_slug, $slug ); ?>>
                                    <?php echo esc_html( $s['name'] ); ?> (<?php echo esc_html( ucfirst( $s['status'] ) ); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>
            </div>

            <!-- Directory Filter Bar -->
            <div class="sywat-filter-bar">
                <?php if ( count( $filter_shops ) > 1 ) : ?>
                    <div class="sywat-field-group">
                        <label for="sywat_dir_shop_filter">Host Location / Shop</label>
                        <select id="sywat_dir_shop_filter" onchange="sywatApplyDirectoryFilters()">
                            <option value="all">All Locations</option>
                            <?php foreach ( $filter_shops as $s_slug => $s_name ) : ?>
                                <option value="<?php echo esc_attr( $s_slug ); ?>"><?php echo esc_html( $s_name ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="sywat-field-group">
                    <label for="sywat_dir_search_input">Search Tournament</label>
                    <div class="sywat-search-input-wrapper">
                        <input type="text" id="sywat_dir_search_input" oninput="sywatApplyDirectoryFilters()" placeholder="Type tournament name or range...">
                        <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" onclick="sywatResetDirectoryFilters()">Clear</button>
                    </div>
                </div>
            </div>

            <?php if ( empty( $tournaments ) ) : ?>
                <p class="sywat-empty-notice">No tournaments configured for the selected season.</p>
            <?php else : ?>
                <div class="sywat-table-responsive">
                    <table class="sywat-table">
                        <thead>
                            <tr>
                                <th>Tournament Date</th>
                                <th>Tournament Name &amp; Location</th>
                                <th class="sywat-col-center">Shooters</th>
                                <th class="sywat-col-right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $tournaments as $t_name => $t_data ) : ?>
                                <?php
                                    $s_date     = ( is_array( $t_data ) && isset( $t_data['start_date'] ) ) ? $t_data['start_date'] : '';
                                    $e_date     = ( is_array( $t_data ) && isset( $t_data['end_date'] ) ) ? $t_data['end_date'] : '';
                                    $disp_dates = function_exists( 'sywat_format_tournament_dates' ) ? sywat_format_tournament_dates( $s_date, $e_date ) : '';
                                    if ( empty( $disp_dates ) ) {
                                        $disp_dates = get_option( 'sywat_dates_' . sanitize_title( $t_name ), '—' );
                                    }

                                    $t_shop_name = isset( $resolved_locations[ $t_name ] ) ? $resolved_locations[ $t_name ] : '';

                                    $raw_scores   = function_exists( 'sywat_get_tournament_scores' ) ? sywat_get_tournament_scores( $t_name ) : array();
                                    $scores_count = is_array( $raw_scores ) ? count( $raw_scores ) : 0;

                                    $view_args = array(
                                        'view'       => 'tournaments',
                                        'tournament' => rawurlencode( $t_name ),
                                    );
                                    if ( $selected_season_slug !== '' ) {
                                        $view_args['season'] = $selected_season_slug;
                                    }
                                    $view_results_url = add_query_arg( $view_args );
                                ?>
                                <tr class="sywat-dir-row" data-name="<?php echo esc_attr( strtolower( $t_name ) ); ?>" data-shop="<?php echo esc_attr( strtolower( $t_shop_name ) ); ?>">
                                    <td>
                                        <strong>📅 <?php echo esc_html( $disp_dates ); ?></strong>
                                    </td>
                                    <td>
                                        <strong><?php echo esc_html( $t_name ); ?></strong>
                                        <?php if ( $t_shop_name !== '' ) : ?>
                                            <div class="sywat-shop-location">📍 <?php echo esc_html( $t_shop_name ); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="sywat-col-center">
                                        <span class="sywat-badge <?php echo ( $scores_count > 0 ) ? 'sywat-badge-open' : 'sywat-badge-prereg'; ?>">
                                            👥 <strong><?php echo $scores_count; ?></strong> <?php echo ( $scores_count === 1 ? 'Archer' : 'Archers' ); ?>
                                        </span>
                                    </td>
                                    <td class="sywat-col-right">
                                        <div class="sywat-table-actions">
                                            <?php if ( $can_edit_scores && function_exists( 'sywat_page_url' ) ) : ?>
                                                <a href="<?php echo esc_url( add_query_arg( 'selected_tournament', rawurlencode( $t_name ), sywat_page_url( 'enter_scores' ) ) ); ?>" class="sywat-btn sywat-btn-secondary sywat-btn-icon-edit" title="Jump to Score Entry Desk">Enter Scores</a>
                                            <?php endif; ?>

                                            <?php if ( $scores_count > 0 ) : ?>
                                                <a href="<?php echo esc_url( $view_results_url ); ?>" class="sywat-btn sywat-btn-primary sywat-btn-icon-results">View Results</a>
                                            <?php else : ?>
                                                <span class="sywat-badge sywat-badge-pending" title="No scores entered yet">Pending</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <script <?php echo $script_optout_attrs; ?>>
        function sywatApplyDirectoryFilters() {
            const shopSelect   = document.getElementById('sywat_dir_shop_filter');
            const searchInput  = document.getElementById('sywat_dir_search_input');

            const shopFilter   = shopSelect ? shopSelect.value.toLowerCase().trim() : 'all';
            const searchFilter = searchInput ? searchInput.value.toLowerCase().trim() : '';

            const rows = document.querySelectorAll('.sywat-dir-row');

            rows.forEach(function(row) {
                const name = (row.getAttribute('data-name') || '').toLowerCase();
                const shop = (row.getAttribute('data-shop') || '').toLowerCase();

                const shopMatch   = (shopFilter === 'all' || shop === shopFilter);
                const searchMatch = (!searchFilter || name.includes(searchFilter) || shop.includes(searchFilter));

                row.classList.toggle('sywat-hidden', !(shopMatch && searchMatch));
            });
        }

        function sywatResetDirectoryFilters() {
            const shopSelect  = document.getElementById('sywat_dir_shop_filter');
            const searchInput = document.getElementById('sywat_dir_search_input');
            if (shopSelect) shopSelect.value = 'all';
            if (searchInput) searchInput.value = '';
            sywatApplyDirectoryFilters();
        }
        </script>
        <?php
    }
}

/**
 * Render Single Tournament Results Breakdown
 * Supports 1-day scoreboards as well as multi-day (Day 1 / Day 2 / Day 3 + Total) State
 * Championship scoreboards and conditional Inside-Out ("I/Os") tie-breaker columns. Routes
 * explicit Guest records (type === 'Guest', style === 'Guest', or '[Guest]' tags), completed-round
 * 0-score cards, and secondary re-entries into the Guest category while preserving incomplete
 * ("[INC]") rounds in their primary division/style with "[INC]" displayed next to the archer's
 * name and deduplicating official entries via normalized First+Last (+ suffix) keys.
 *
 * @param string $tournament_name      Target tournament name.
 * @param string $selected_season_slug Optional active/selected season slug for back-navigation continuity.
 * @return void
 */
if ( ! function_exists( 'sywat_render_public_tournament_results' ) ) {
    function sywat_render_public_tournament_results( $tournament_name, $selected_season_slug = '' ) {
        $tournament_name = trim( html_entity_decode( (string) $tournament_name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

        // Resolve canonical tournament title if passed with URL/entity variations
        $all_tournaments = get_option( 'sywat_tournaments_list', array() );
        if ( is_array( $all_tournaments ) && ! isset( $all_tournaments[ $tournament_name ] ) ) {
            $target_slug = sanitize_title( $tournament_name );
            foreach ( $all_tournaments as $cand_name => $cand_data ) {
                if ( sanitize_title( $cand_name ) === $target_slug ) {
                    $tournament_name = $cand_name;
                    break;
                }
            }
        }

        $back_season_slug = $selected_season_slug;
        if ( $back_season_slug === '' && is_array( $all_tournaments ) && isset( $all_tournaments[ $tournament_name ] ) ) {
            $t_cfg            = $all_tournaments[ $tournament_name ];
            $back_season_slug = function_exists( 'sywat_get_tournament_season_slug' )
                ? sywat_get_tournament_season_slug( $t_cfg )
                : ( isset( $t_cfg['season'] ) ? (string) $t_cfg['season'] : ( isset( $t_cfg['season_slug'] ) ? (string) $t_cfg['season_slug'] : '' ) );
        }

        $back_args = array( 'view' => 'tournaments' );
        if ( $back_season_slug !== '' ) {
            $back_args['season'] = $back_season_slug;
        }
        $back_directory_url = add_query_arg( $back_args, remove_query_arg( array( 'tournament', 'season' ) ) );

        $raw_scores       = function_exists( 'sywat_get_tournament_scores' ) ? sywat_get_tournament_scores( $tournament_name ) : array();
        $has_lf_formatter = function_exists( 'sywat_format_name_last_first' );
        $has_match_keys   = function_exists( 'sywat_normalize_archer_match_keys' );

        $build_archer_key = function( $score_row ) use ( $has_match_keys ) {
            if ( ! empty( $score_row['tfaa_id'] ) ) {
                return 'id_' . strtolower( trim( (string) $score_row['tfaa_id'] ) );
            }
            $raw = isset( $score_row['name'] ) ? (string) $score_row['name'] : '';
            if ( $has_match_keys ) {
                $keys = sywat_normalize_archer_match_keys( $raw );
                if ( ! empty( $keys['fl'] ) ) {
                    return 'fl_' . $keys['fl'];
                }
                if ( ! empty( $keys['exact'] ) ) {
                    return 'ex_' . $keys['exact'];
                }
            }
            $fallback = strtolower( trim( preg_replace( '/[[:space:]]+/', ' ', str_replace( '.', ' ', $raw ) ) ) );
            return 'name_' . $fallback;
        };

        $format_guest_entry = function( $entry ) use ( $has_lf_formatter ) {
            $guest_entry                   = $entry;
            $guest_entry['original_style'] = ! empty( $entry['original_style'] ) ? $entry['original_style'] : $entry['style'];
            $guest_entry['style']          = 'Guest';

            $clean_raw_name = trim( preg_replace( '/\s*\[(?:Guest|INC)\]\s*/i', ' ', (string) $entry['name'] ) );
            $base_disp      = ! empty( $entry['display_name'] )
                ? trim( preg_replace( '/\s*\[(?:Guest|INC)\]\s*/i', ' ', (string) $entry['display_name'] ) )
                : ( $has_lf_formatter ? sywat_format_name_last_first( $clean_raw_name ) : $clean_raw_name );

            $guest_entry['name']         = $clean_raw_name . ' [Guest]';
            $guest_entry['display_name'] = $base_disp . ' [Guest]';
            return $guest_entry;
        };

        $processed_scores      = array();
        $grouped_by_archer_dgs = array();

        foreach ( $raw_scores as $s ) {
            $raw_type  = isset( $s['type'] ) ? trim( (string) $s['type'] ) : '';
            $raw_style = isset( $s['style'] ) ? trim( (string) $s['style'] ) : '';
            $raw_name  = isset( $s['name'] ) ? trim( (string) $s['name'] ) : '';

            // Explicit Guest entries (including synced type === 'Guest' records) route directly to Guest
            if ( strcasecmp( $raw_type, 'Guest' ) === 0 || strcasecmp( $raw_style, 'Guest' ) === 0 || stripos( $raw_name, '[guest]' ) !== false ) {
                $processed_scores[] = $format_guest_entry( $s );
                continue;
            }

            $dgs_key    = $s['division'] . '|||' . $s['gender'] . '|||' . $s['style'];
            $archer_key = $build_archer_key( $s );
            $grouped_by_archer_dgs[ $dgs_key ][ $archer_key ][] = $s;
        }

        foreach ( $grouped_by_archer_dgs as $dgs_key => $archers_map ) {
            foreach ( $archers_map as $archer_key => $entries ) {
                if ( count( $entries ) > 1 ) {
                    usort( $entries, function( $p, $q ) {
                        if ( $p['score'] === $q['score'] ) {
                            return $q['x_count'] - $p['x_count'];
                        }
                        return $q['score'] - $p['score'];
                    } );
                }

                $primary_is_inc = ! empty( $entries[0]['is_inc'] ) || stripos( (string) $entries[0]['name'], '[inc]' ) !== false;

                if ( intval( $entries[0]['score'] ) === 0 && ! $primary_is_inc ) {
                    foreach ( $entries as $zero_entry ) {
                        $processed_scores[] = $format_guest_entry( $zero_entry );
                    }
                } else {
                    $primary_entry                   = $entries[0];
                    $primary_entry['is_inc']         = $primary_is_inc ? 1 : 0;
                    $primary_entry['original_style'] = $entries[0]['style'];

                    $clean_primary_raw = trim( preg_replace( '/\s*\[INC\]\s*/i', ' ', (string) $entries[0]['name'] ) );
                    $base_disp         = ! empty( $entries[0]['display_name'] )
                        ? trim( preg_replace( '/\s*\[INC\]\s*/i', ' ', (string) $entries[0]['display_name'] ) )
                        : ( $has_lf_formatter ? sywat_format_name_last_first( $clean_primary_raw ) : $clean_primary_raw );

                    $primary_entry['display_name'] = $primary_is_inc ? ( $base_disp . ' [INC]' ) : $base_disp;
                    $processed_scores[]            = $primary_entry;

                    for ( $i = 1; $i < count( $entries ); $i++ ) {
                        $processed_scores[] = $format_guest_entry( $entries[ $i ] );
                    }
                }
            }
        }

        $groups            = array();
        $all_divisions     = array();
        $all_styles        = array();
        $max_round_days    = 1;
        $tournament_has_io = false;

        foreach ( $processed_scores as $s ) {
            $entry_days = isset( $s['round_days'] ) ? max( 1, intval( $s['round_days'] ) ) : 1;
            if ( $entry_days > $max_round_days ) {
                $max_round_days = $entry_days;
            }
            if ( ! empty( $s['has_io'] ) || ( isset( $s['io_count'] ) && intval( $s['io_count'] ) > 0 ) ) {
                $tournament_has_io = true;
            }

            $div_gen_key = $s['division'] . '|||' . $s['gender'];
            $style_key   = $s['style'];

            $clean_d = trim( preg_replace( '/\s*\([^)]*\)/', '', $s['division'] ) );
            if ( ! empty( $clean_d ) ) {
                $all_divisions[ strtolower( $clean_d ) ] = $clean_d;
            }
            $all_styles[ strtolower( trim( $style_key ) ) ] = trim( $style_key );

            if ( ! isset( $groups[ $div_gen_key ] ) ) {
                $groups[ $div_gen_key ] = array(
                    'division' => $s['division'],
                    'gender'   => $s['gender'],
                    'heading'  => function_exists( 'sywat_format_div_gen_heading' ) ? sywat_format_div_gen_heading( $s['division'], $s['gender'] ) : $s['division'] . ' ' . $s['gender'],
                    'styles'   => array(),
                );
            }

            $groups[ $div_gen_key ]['styles'][ $style_key ][] = $s;
        }

        $total_tourn_shooters = count( $processed_scores );
        $is_multi_day         = ( $max_round_days >= 2 );

        // Sort Division filter options using database-configured NFAA age progression
        uasort( $all_divisions, function( $divA, $divB ) {
            $wA = function_exists( 'sywat_get_div_gen_sort_weight' ) ? sywat_get_div_gen_sort_weight( $divA, 'Male' ) : 50;
            $wB = function_exists( 'sywat_get_div_gen_sort_weight' ) ? sywat_get_div_gen_sort_weight( $divB, 'Male' ) : 50;
            if ( $wA !== $wB ) {
                return $wA <=> $wB;
            }
            return strcasecmp( $divA, $divB );
        } );

        // Sort Style filter options using database-configured style order
        uksort( $all_styles, function( $a, $b ) {
            $wA = function_exists( 'sywat_get_style_sort_weight' ) ? sywat_get_style_sort_weight( $a ) : 50;
            $wB = function_exists( 'sywat_get_style_sort_weight' ) ? sywat_get_style_sort_weight( $b ) : 50;
            if ( $wA !== $wB ) {
                return $wA - $wB;
            }
            return strcasecmp( $a, $b );
        } );

        uksort( $groups, function( $keyA, $keyB ) {
            list( $divA, $genA ) = explode( '|||', $keyA );
            list( $divB, $genB ) = explode( '|||', $keyB );

            $wA = function_exists( 'sywat_get_div_gen_sort_weight' ) ? sywat_get_div_gen_sort_weight( $divA, $genA ) : 50;
            $wB = function_exists( 'sywat_get_div_gen_sort_weight' ) ? sywat_get_div_gen_sort_weight( $divB, $genB ) : 50;

            if ( $wA !== $wB ) {
                return $wA - $wB;
            }
            return strcasecmp( $keyA, $keyB );
        } );

        foreach ( $groups as $dg_key => &$group ) {
            uksort( $group['styles'], function( $stA, $stB ) {
                $wA = function_exists( 'sywat_get_style_sort_weight' ) ? sywat_get_style_sort_weight( $stA ) : 50;
                $wB = function_exists( 'sywat_get_style_sort_weight' ) ? sywat_get_style_sort_weight( $stB ) : 50;
                if ( $wA !== $wB ) {
                    return $wA - $wB;
                }
                return strcasecmp( $stA, $stB );
            } );

            foreach ( $group['styles'] as $st_key => &$archers ) {
                usort( $archers, function( $a, $b ) use ( $tournament_has_io ) {
                    if ( $a['score'] === $b['score'] ) {
                        if ( $a['x_count'] === $b['x_count'] ) {
                            if ( $tournament_has_io ) {
                                $ioA = isset( $a['io_count'] ) ? intval( $a['io_count'] ) : 0;
                                $ioB = isset( $b['io_count'] ) ? intval( $b['io_count'] ) : 0;
                                if ( $ioA !== $ioB ) {
                                    return $ioB - $ioA;
                                }
                            }
                            $dispA = ! empty( $a['display_name'] ) ? $a['display_name'] : $a['name'];
                            $dispB = ! empty( $b['display_name'] ) ? $b['display_name'] : $b['name'];
                            return strcasecmp( $dispA, $dispB );
                        }
                        return $b['x_count'] - $a['x_count'];
                    }
                    return $b['score'] - $a['score'];
                } );
            }
            unset( $archers );
        }
        unset( $group );

        $can_quick_edit      = is_user_logged_in() && function_exists( 'sywat_can_quick_edit_results' ) && sywat_can_quick_edit_results();
        $script_optout_attrs = defined( 'SYWAT_SCRIPT_OPTOUT_ATTRS' ) ? SYWAT_SCRIPT_OPTOUT_ATTRS : '';
        $quick_edit_notice   = isset( $GLOBALS['sywat_results_quick_edit_notice'] ) ? (string) $GLOBALS['sywat_results_quick_edit_notice'] : '';

        // Load active database divisions & styles strictly from DB helpers for staff Quick Edit modal
        $quick_edit_divisions = array();
        $quick_edit_styles    = array();
        if ( $can_quick_edit ) {
            if ( function_exists( 'sywat_get_division_records' ) ) {
                $div_recs = sywat_get_division_records( false );
                if ( is_array( $div_recs ) ) {
                    foreach ( $div_recs as $rec ) {
                        if ( ! empty( $rec['label'] ) ) {
                            $quick_edit_divisions[] = $rec['label'];
                        }
                    }
                }
            }
            if ( empty( $quick_edit_divisions ) && ! empty( $groups ) ) {
                foreach ( $groups as $g_item ) {
                    if ( ! empty( $g_item['division'] ) && ! in_array( $g_item['division'], $quick_edit_divisions, true ) ) {
                        $quick_edit_divisions[] = $g_item['division'];
                    }
                }
            }

            if ( function_exists( 'sywat_get_shooting_styles' ) ) {
                $style_recs = sywat_get_shooting_styles( false );
                if ( is_array( $style_recs ) ) {
                    foreach ( $style_recs as $s_rec ) {
                        if ( ! empty( $s_rec['label'] ) ) {
                            $quick_edit_styles[] = $s_rec['label'];
                        }
                    }
                }
            }
            if ( empty( $quick_edit_styles ) && ! empty( $all_styles ) ) {
                $quick_edit_styles = array_values( $all_styles );
            }
        }

        $format_round_cell = function( $r_score, $r_xs ) {
            $rs = intval( $r_score );
            $rx = intval( $r_xs );
            if ( $rs <= 0 && $rx <= 0 ) {
                return '<span class="sywat-score-null">&mdash;</span>';
            }
            return '<strong>' . $rs . ' / ' . $rx . 'X</strong>';
        };
        ?>

        <div class="sywat-public-card">
            <?php if ( $quick_edit_notice !== '' ) : ?>
                <?php echo $quick_edit_notice; ?>
            <?php endif; ?>

            <div class="sywat-card-header-bar">
                <h2>🎯 Results: <?php echo esc_html( $tournament_name ); ?></h2>
                <a href="<?php echo esc_url( $back_directory_url ); ?>" class="sywat-btn sywat-btn-secondary sywat-btn-icon-back">Back to Directory</a>
            </div>

            <div class="sywat-filter-bar">
                <div class="sywat-field-group">
                    <label for="sywat_tourn_filter_div">Division</label>
                    <select id="sywat_tourn_filter_div" onchange="sywatApplyTournFilters()">
                        <option value="all">All Divisions</option>
                        <?php foreach ( $all_divisions as $d_slug => $d_label ) : ?>
                            <option value="<?php echo esc_attr( $d_slug ); ?>"><?php echo esc_html( $d_label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="sywat-field-group">
                    <label for="sywat_tourn_filter_gen">Gender</label>
                    <select id="sywat_tourn_filter_gen" onchange="sywatApplyTournFilters()">
                        <option value="all">All Genders</option>
                        <option value="male">Male</option>
                        <option value="female">Female</option>
                    </select>
                </div>

                <div class="sywat-field-group">
                    <label for="sywat_tourn_filter_style">Style</label>
                    <select id="sywat_tourn_filter_style" onchange="sywatApplyTournFilters()">
                        <option value="all">All Styles</option>
                        <?php foreach ( $all_styles as $st_slug => $st_label ) : ?>
                            <option value="<?php echo esc_attr( $st_slug ); ?>"><?php echo esc_html( $st_label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="sywat-field-group">
                    <label for="sywat_tourn_search">Search Archer</label>
                    <div class="sywat-search-input-wrapper">
                        <input type="text" id="sywat_tourn_search" oninput="sywatApplyTournFilters()" placeholder="Type archer name...">
                        <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" onclick="sywatResetTournFilters()">Reset Filters</button>
                    </div>
                </div>
            </div>

            <div id="sywat_tourn_counter" class="sywat-counter-banner">
                🎯 Total Tournament Shooters: <strong><?php echo $total_tourn_shooters; ?></strong>
            </div>

            <?php if ( empty( $groups ) ) : ?>
                <p class="sywat-empty-notice">No scores submitted yet for this tournament.</p>
            <?php else : ?>
                <?php foreach ( $groups as $dg_key => $group_data ) : ?>
                    <?php
                        $card_div_slug = strtolower( trim( preg_replace( '/\s*\([^)]*\)/', '', $group_data['division'] ) ) );
                        $card_gen_slug = strtolower( trim( preg_replace( '/\s*\([^)]*\)/', '', $group_data['gender'] ) ) );
                    ?>
                    <div class="sywat-div-gen-card" data-division="<?php echo esc_attr( $card_div_slug ); ?>" data-gender="<?php echo esc_attr( $card_gen_slug ); ?>">

                        <?php foreach ( $group_data['styles'] as $style_name => $archers ) : ?>
                            <?php
                                $style_slug     = strtolower( trim( $style_name ) );
                                $combined_title = function_exists( 'sywat_format_combined_category_header' )
                                    ? sywat_format_combined_category_header( $group_data['division'], $group_data['gender'], $style_name )
                                    : trim( $group_data['division'] . ' ' . $group_data['gender'] . ' ' . $style_name );
                            ?>
                            <div class="sywat-style-block" data-style="<?php echo esc_attr( $style_slug ); ?>">
                                <div class="sywat-single-category-header">
                                    🎯 <?php echo esc_html( $combined_title ); ?>
                                </div>

                                <div class="sywat-table-responsive">
                                    <table class="sywat-table">
                                        <thead>
                                            <tr>
                                                <th class="sywat-col-center">Place</th>
                                                <th>Archer Name</th>
                                                <?php if ( $is_multi_day ) : ?>
                                                    <th class="sywat-col-center">Day 1</th>
                                                    <th class="sywat-col-center">Day 2</th>
                                                    <?php if ( $max_round_days >= 3 ) : ?>
                                                        <th class="sywat-col-center">Day 3</th>
                                                    <?php endif; ?>
                                                    <th class="sywat-col-right">Total Score / X</th>
                                                <?php else : ?>
                                                    <th class="sywat-col-right">Score / X</th>
                                                <?php endif; ?>
                                                <?php if ( $tournament_has_io ) : ?>
                                                    <th class="sywat-col-center">I/Os</th>
                                                <?php endif; ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $current_rank = 1;
                                            $prev_score   = null;
                                            $prev_x       = null;

                                            foreach ( $archers as $idx => $a ) :
                                                $s_val  = intval( $a['score'] );
                                                $x_val  = intval( $a['x_count'] );
                                                $io_val = isset( $a['io_count'] ) ? max( 0, intval( $a['io_count'] ) ) : 0;

                                                if ( $prev_score !== null && $s_val === $prev_score && $x_val === $prev_x ) {
                                                    // Tied with previous archer - keep current rank
                                                } else {
                                                    $current_rank = $idx + 1;
                                                }
                                                $prev_score = $s_val;
                                                $prev_x     = $x_val;

                                                $reg_id           = ! empty( $a['id'] ) ? $a['id'] : '';
                                                $row_version      = isset( $a['row_version'] ) ? max( 0, intval( $a['row_version'] ) ) : 0;
                                                $gender_val       = ! empty( $a['gender'] ) ? $a['gender'] : ( ! empty( $group_data['gender'] ) ? $group_data['gender'] : 'Male' );
                                                $raw_edit_name    = trim( preg_replace( '/\s*\[(?:Guest|INC)\]\s*/i', ' ', $a['name'] ) );
                                                $edit_style       = ! empty( $a['original_style'] ) ? $a['original_style'] : $a['style'];
                                                $disp_archer_name = ! empty( $a['display_name'] )
                                                    ? $a['display_name']
                                                    : ( $has_lf_formatter ? sywat_format_name_last_first( $a['name'] ) : $a['name'] );
                                                if ( ! empty( $a['is_inc'] ) && stripos( $disp_archer_name, '[inc]' ) === false ) {
                                                    $disp_archer_name .= ' [INC]';
                                                }
                                                $search_tokens    = strtolower( trim( $disp_archer_name . ' ' . $a['name'] ) );
                                            ?>
                                                <tr class="sywat-tourn-row" data-name="<?php echo esc_attr( $search_tokens ); ?>">
                                                    <td class="sywat-col-center"><strong><?php echo $current_rank; ?></strong></td>
                                                    <td>
                                                        <div class="sywat-archer-cell-content">
                                                            <strong><?php echo esc_html( $disp_archer_name ); ?></strong>
                                                            <?php if ( $can_quick_edit && ! empty( $reg_id ) ) : ?>
                                                                <button type="button"
                                                                        class="sywat-btn sywat-btn-secondary sywat-btn-icon-edit sywat-btn-sm"
                                                                        onclick="openResultsEditModal('<?php echo esc_js( $reg_id ); ?>', '<?php echo esc_js( $raw_edit_name ); ?>', '<?php echo esc_js( $a['division'] ); ?>', '<?php echo esc_js( $gender_val ); ?>', '<?php echo esc_js( $edit_style ); ?>', <?php echo $s_val; ?>, <?php echo $x_val; ?>, <?php echo $io_val; ?>, <?php echo $row_version; ?>)">
                                                                    Edit
                                                                </button>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                    <?php if ( $is_multi_day ) : ?>
                                                        <td class="sywat-col-center"><?php echo $format_round_cell( isset( $a['r1_score'] ) ? $a['r1_score'] : $s_val, isset( $a['r1_xs'] ) ? $a['r1_xs'] : $x_val ); ?></td>
                                                        <td class="sywat-col-center"><?php echo $format_round_cell( isset( $a['r2_score'] ) ? $a['r2_score'] : 0, isset( $a['r2_xs'] ) ? $a['r2_xs'] : 0 ); ?></td>
                                                        <?php if ( $max_round_days >= 3 ) : ?>
                                                            <td class="sywat-col-center"><?php echo $format_round_cell( isset( $a['r3_score'] ) ? $a['r3_score'] : 0, isset( $a['r3_xs'] ) ? $a['r3_xs'] : 0 ); ?></td>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                    <td class="sywat-col-right sywat-score-cell">
                                                        <strong><?php echo $s_val . ' / ' . $x_val . 'X'; ?></strong>
                                                    </td>
                                                    <?php if ( $tournament_has_io ) : ?>
                                                        <td class="sywat-col-center">
                                                            <?php if ( $s_val <= 0 && $x_val <= 0 && $io_val <= 0 ) : ?>
                                                                <span class="sywat-score-null">&mdash;</span>
                                                            <?php else : ?>
                                                                <strong><?php echo $io_val; ?></strong>
                                                            <?php endif; ?>
                                                        </td>
                                                    <?php endif; ?>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endforeach; ?>

                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- In-Page Quick Edit Archer Modal Overlay -->
        <?php if ( $can_quick_edit ) : ?>
            <div id="sywat_results_edit_modal" class="sywat-modal-backdrop">
                <div class="sywat-modal-content sywat-modal-sm">
                    <div class="sywat-modal-header">
                        <h3>✏️ Quick Edit Archer Record</h3>
                        <button type="button" class="sywat-modal-close" onclick="closeResultsEditModal()">&times;</button>
                    </div>
                    <form method="post">
                        <?php wp_nonce_field( 'sywat_results_edit_action', 'sywat_nonce' ); ?>
                        <input type="hidden" name="sywat_action" value="results_quick_edit_archer">
                        <input type="hidden" name="tournament_name" value="<?php echo esc_attr( $tournament_name ); ?>">
                        <input type="hidden" name="reg_id" id="edit_modal_reg_id">
                        <input type="hidden" name="expected_version" id="edit_modal_expected_version" value="0">

                        <div class="sywat-modal-body">
                            <div class="sywat-field-group">
                                <label for="edit_modal_name">Archer Name</label>
                                <input type="text" name="archer_name" id="edit_modal_name" required>
                            </div>

                            <div class="sywat-form-grid-2">
                                <div class="sywat-field-group">
                                    <label for="edit_modal_division">Division</label>
                                    <select name="division" id="edit_modal_division" required>
                                        <?php foreach ( $quick_edit_divisions as $div_label ) : ?>
                                            <option value="<?php echo esc_attr( $div_label ); ?>"><?php echo esc_html( $div_label ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="sywat-field-group">
                                    <label for="edit_modal_gender">Gender</label>
                                    <select name="gender" id="edit_modal_gender" required>
                                        <option value="Male">Male</option>
                                        <option value="Female">Female</option>
                                    </select>
                                </div>
                            </div>

                            <div class="sywat-field-group">
                                <label for="edit_modal_style">Style</label>
                                <select name="style" id="edit_modal_style" required>
                                    <?php foreach ( $quick_edit_styles as $style_label ) : ?>
                                        <option value="<?php echo esc_attr( $style_label ); ?>"><?php echo esc_html( $style_label ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="sywat-form-grid-2">
                                <div class="sywat-field-group">
                                    <label for="edit_modal_score">Score (0–900)</label>
                                    <input type="number" name="score" id="edit_modal_score" min="0" max="900" required>
                                </div>
                                <div class="sywat-field-group">
                                    <label for="edit_modal_x_count">X Count (0–180)</label>
                                    <input type="number" name="x_count" id="edit_modal_x_count" min="0" max="180" required>
                                </div>
                            </div>

                            <div class="sywat-field-group">
                                <label for="edit_modal_io_count">I/Os (Inside-Outs, Optional)</label>
                                <input type="number" name="io_count" id="edit_modal_io_count" min="0" max="180" value="0">
                            </div>
                        </div>

                        <div class="sywat-modal-footer">
                            <button type="button" class="sywat-btn sywat-btn-secondary" onclick="closeResultsEditModal()">Cancel</button>
                            <button type="submit" class="sywat-btn sywat-btn-success">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>

            <script <?php echo $script_optout_attrs; ?>>
            function setSelectValueWithFallback(selectEl, targetVal) {
                if (!selectEl) return;
                selectEl.querySelectorAll('option[data-temp-opt="1"]').forEach(function(opt) {
                    opt.remove();
                });

                const cleanTarget = String(targetVal || '').trim();
                if (!cleanTarget) return;

                for (let i = 0; i < selectEl.options.length; i++) {
                    if (selectEl.options[i].value.trim().toLowerCase() === cleanTarget.toLowerCase()) {
                        selectEl.value = selectEl.options[i].value;
                        return;
                    }
                }

                const tempOpt = document.createElement('option');
                tempOpt.value = cleanTarget;
                tempOpt.textContent = cleanTarget;
                tempOpt.setAttribute('data-temp-opt', '1');
                selectEl.appendChild(tempOpt);
                selectEl.value = cleanTarget;
            }

            function openResultsEditModal(regId, name, division, gender, style, score, xCount, ioCount, rowVersion) {
                document.getElementById('edit_modal_reg_id').value = regId;
                document.getElementById('edit_modal_name').value   = name;
                const verInput = document.getElementById('edit_modal_expected_version');
                if (verInput) {
                    verInput.value = parseInt(rowVersion, 10) || 0;
                }

                setSelectValueWithFallback(document.getElementById('edit_modal_division'), division);

                const genderSelect = document.getElementById('edit_modal_gender');
                if (genderSelect) {
                    genderSelect.value = (gender && gender.toLowerCase().includes('female')) ? 'Female' : 'Male';
                }

                setSelectValueWithFallback(document.getElementById('edit_modal_style'), style);

                document.getElementById('edit_modal_score').value    = score;
                document.getElementById('edit_modal_x_count').value  = xCount;
                const ioInput = document.getElementById('edit_modal_io_count');
                if (ioInput) {
                    ioInput.value = ioCount || 0;
                }

                const modal = document.getElementById('sywat_results_edit_modal');
                if (modal) {
                    modal.classList.add('active');
                }
            }

            function closeResultsEditModal() {
                const modal = document.getElementById('sywat_results_edit_modal');
                if (modal) {
                    modal.classList.remove('active');
                }
            }
            </script>
        <?php endif; ?>

        <script <?php echo $script_optout_attrs; ?>>
        function sywatApplyTournFilters() {
            const divFilter    = document.getElementById('sywat_tourn_filter_div').value.toLowerCase().trim();
            const genFilter    = document.getElementById('sywat_tourn_filter_gen').value.toLowerCase().trim();
            const styleFilter  = document.getElementById('sywat_tourn_filter_style').value.toLowerCase().trim();
            const searchFilter = document.getElementById('sywat_tourn_search').value.toLowerCase().trim();

            const cards = document.querySelectorAll('.sywat-div-gen-card');

            let totalCount   = 0;
            let visibleCount = 0;

            cards.forEach(function(card) {
                const cardDiv = (card.getAttribute('data-division') || '').toLowerCase().trim();
                const cardGen = (card.getAttribute('data-gender') || '').toLowerCase().trim();

                const divMatch = (divFilter === 'all' || cardDiv === divFilter);
                const genMatch = (genFilter === 'all' || cardGen === genFilter);

                let cardHasVisibleBlock = false;
                const styleBlocks = card.querySelectorAll('.sywat-style-block');

                styleBlocks.forEach(function(block) {
                    const blockStyle = (block.getAttribute('data-style') || '').toLowerCase().trim();
                    const styleMatch = (styleFilter === 'all' || blockStyle === styleFilter);

                    let blockHasVisibleRow = false;
                    const rows = block.querySelectorAll('.sywat-tourn-row');

                    rows.forEach(function(row) {
                        const name        = (row.getAttribute('data-name') || '').toLowerCase();
                        const searchMatch = (!searchFilter || name.includes(searchFilter));

                        totalCount++;

                        if (divMatch && genMatch && styleMatch && searchMatch) {
                            row.classList.remove('sywat-hidden');
                            blockHasVisibleRow = true;
                            visibleCount++;
                        } else {
                            row.classList.add('sywat-hidden');
                        }
                    });

                    block.classList.toggle('sywat-hidden', !blockHasVisibleRow);
                    if (blockHasVisibleRow) {
                        cardHasVisibleBlock = true;
                    }
                });

                card.classList.toggle('sywat-hidden', !cardHasVisibleBlock);
            });

            const counterEl = document.getElementById('sywat_tourn_counter');
            if (counterEl) {
                const isFiltered = (divFilter !== 'all' || genFilter !== 'all' || styleFilter !== 'all' || searchFilter !== '');

                if (!isFiltered || visibleCount === totalCount) {
                    counterEl.classList.remove('is-filtered');
                    counterEl.innerHTML = '🎯 Total Tournament Shooters: <strong>' + totalCount + '</strong>';
                } else {
                    counterEl.classList.add('is-filtered');
                    counterEl.innerHTML = '🎯 Displaying <strong>' + visibleCount + '</strong> of <strong>' + totalCount + '</strong> Archers';
                }
            }
        }

        function sywatResetTournFilters() {
            document.getElementById('sywat_tourn_filter_div').value   = 'all';
            document.getElementById('sywat_tourn_filter_gen').value   = 'all';
            document.getElementById('sywat_tourn_filter_style').value = 'all';
            document.getElementById('sywat_tourn_search').value       = '';
            sywatApplyTournFilters();
        }
        </script>
        <?php
    }
}
