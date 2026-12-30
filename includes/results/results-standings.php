<?php
/**
 * Sub-Module: Public Season Standings View
 * Path: includes/results/results-standings.php
 * Description: Renders the public multi-tournament Season Standings leaderboards with archer names formatted as "LastName, FirstName", dual-format live search indexing ("Last, First" and "First Last"), database-ordered division & style filters, class-based visibility toggling, and encoding-safe HTML/JS entities.
 * Compliance: Pure View layer — zero inline style attributes, zero element.style.* mutations, zero embedded <script> blocks (delegated to assets/js/sywat-results.js via data-sywat-action), zero inline JS handlers, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Format an individual score and X-count cell for Season Standings tables.
 *
 * @param array|null $score_item Score record array containing 'score' and 'x_count', or null.
 * @return string                Safe HTML markup for the score cell.
 */
if ( ! function_exists( 'sywat_format_score_cell' ) ) {
    function sywat_format_score_cell( $score_item ) {
        if ( ! is_array( $score_item ) || ! isset( $score_item['score'] ) ) {
            return '<span class="sywat-score-null">&mdash;</span>';
        }
        return '<strong>' . intval( $score_item['score'] ) . ' / ' . intval( $score_item['x_count'] ) . 'X</strong>';
    }
}

/**
 * Render the public multi-tournament Season Standings view with Division, Gender, Style,
 * and live archer search filters.
 *
 * @param string $selected_season_slug Requested season slug (defaults to active season).
 * @return void
 */
if ( ! function_exists( 'sywat_render_public_season_standings' ) ) {
    function sywat_render_public_season_standings( $selected_season_slug ) {
        $seasons = function_exists( 'sywat_get_seasons' ) ? sywat_get_seasons() : array();
        if ( empty( $selected_season_slug ) ) {
            $active_s             = function_exists( 'sywat_get_active_season' ) ? sywat_get_active_season() : array();
            $selected_season_slug = isset( $active_s['slug'] ) ? $active_s['slug'] : key( $seasons );
        }

        $season_data = function_exists( 'sywat_aggregate_season_standings' )
            ? sywat_aggregate_season_standings( $selected_season_slug )
            : array( 'best_n' => 3, 'groups' => array() );

        $best_n           = isset( $season_data['best_n'] ) ? intval( $season_data['best_n'] ) : 3;
        $groups           = isset( $season_data['groups'] ) && is_array( $season_data['groups'] ) ? $season_data['groups'] : array();
        $has_lf_formatter = function_exists( 'sywat_format_name_last_first' );

        $all_divisions         = array();
        $all_styles            = array();
        $total_season_shooters = 0;

        foreach ( $groups as $g ) {
            $clean_d = trim( preg_replace( '/\s*\([^)]*\)/', '', $g['division'] ) );
            if ( ! empty( $clean_d ) ) {
                $all_divisions[ strtolower( $clean_d ) ] = $clean_d;
            }
            foreach ( $g['styles'] as $s_name => $archers ) {
                $all_styles[ strtolower( trim( $s_name ) ) ] = trim( $s_name );
                $total_season_shooters += count( $archers );
            }
        }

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
        ?>

        <div class="sywat-public-card">
            <!-- TOP CARD HEADER BAR: TITLE + SUBTITLE (LEFT) & CLEAN INLINE SEASON SELECTOR (RIGHT) -->
            <div class="sywat-card-header-bar">
                <div>
                    <h2>&#127942; Season Standings</h2>
                    <div class="sywat-subtitle">
                        Leaderboards aggregated across Top <strong><?php echo intval( $best_n ); ?></strong> Qualifiers + State Championship.
                    </div>
                </div>

                <form method="get" id="sywat_season_form" class="sywat-header-inline-select">
                    <input type="hidden" name="view" value="standings">
                    <label for="sywat_season_select"><strong>Season:</strong></label>
                    <select name="season" id="sywat_season_select" data-sywat-action="results-submit-form">
                        <?php foreach ( $seasons as $slug => $s ) : ?>
                            <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $selected_season_slug, $slug ); ?>>
                                <?php echo esc_html( $s['name'] ); ?> (<?php echo esc_html( ucfirst( $s['status'] ) ); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <!-- UNIFIED ALIGNED FILTER BAR (LIVE TABLE FILTERS ONLY) -->
            <div class="sywat-filter-bar">
                <!-- 1. Division Filter -->
                <div class="sywat-field-group">
                    <label for="sywat_standings_filter_div">Division</label>
                    <select id="sywat_standings_filter_div" data-sywat-action="results-standings-filter">
                        <option value="all">All Divisions</option>
                        <?php foreach ( $all_divisions as $d_slug => $d_label ) : ?>
                            <option value="<?php echo esc_attr( $d_slug ); ?>"><?php echo esc_html( $d_label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- 2. Gender Filter -->
                <div class="sywat-field-group">
                    <label for="sywat_standings_filter_gen">Gender</label>
                    <select id="sywat_standings_filter_gen" data-sywat-action="results-standings-filter">
                        <option value="all">All Genders</option>
                        <option value="male">Male</option>
                        <option value="female">Female</option>
                    </select>
                </div>

                <!-- 3. Style Filter -->
                <div class="sywat-field-group">
                    <label for="sywat_standings_filter_style">Style</label>
                    <select id="sywat_standings_filter_style" data-sywat-action="results-standings-filter">
                        <option value="all">All Styles</option>
                        <?php foreach ( $all_styles as $st_slug => $st_label ) : ?>
                            <option value="<?php echo esc_attr( $st_slug ); ?>"><?php echo esc_html( $st_label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- 4. Search Archer Field & Reset Button -->
                <div class="sywat-field-group">
                    <label for="sywat_standings_search">Search Archer</label>
                    <div class="sywat-search-input-wrapper">
                        <input type="text" id="sywat_standings_search" data-sywat-action="results-standings-filter" placeholder="Type archer name...">
                        <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" data-sywat-action="results-standings-reset">Reset Filters</button>
                    </div>
                </div>
            </div>

            <!-- DYNAMIC PARTICIPATION STAT BANNER -->
            <div id="sywat_standings_counter" class="sywat-counter-banner">
                &#127919; Total Season Shooters: <strong><?php echo intval( $total_season_shooters ); ?></strong>
            </div>

            <?php if ( empty( $groups ) ) : ?>
                <p class="sywat-empty-notice">No completed scores recorded yet for this season.</p>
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
                                    &#127919; <?php echo esc_html( $combined_title ); ?>
                                </div>

                                <div class="sywat-table-responsive">
                                    <table class="sywat-table">
                                        <thead>
                                            <tr>
                                                <th class="sywat-col-center">Place</th>
                                                <th>Archer Name</th>
                                                <th class="sywat-col-center">Score 1</th>
                                                <th class="sywat-col-center">Score 2</th>
                                                <th class="sywat-col-center">Score 3</th>
                                                <th class="sywat-col-center">State</th>
                                                <th class="sywat-col-right">Total Score</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $current_rank   = 1;
                                            $prev_tot_score = null;
                                            $prev_tot_x     = null;

                                            foreach ( $archers as $idx => $a ) :
                                                $tot_s = intval( $a['total_score'] );
                                                $tot_x = intval( $a['total_x_count'] );

                                                if ( $prev_tot_score !== null && $tot_s === $prev_tot_score && $tot_x === $prev_tot_x ) {
                                                    // Tied with previous archer - keep current rank
                                                } else {
                                                    $current_rank = $idx + 1;
                                                }
                                                $prev_tot_score = $tot_s;
                                                $prev_tot_x     = $tot_x;

                                                $disp_archer_name = ! empty( $a['display_name'] )
                                                    ? $a['display_name']
                                                    : ( $has_lf_formatter ? sywat_format_name_last_first( $a['name'] ) : $a['name'] );
                                                $search_tokens    = strtolower( trim( $disp_archer_name . ' ' . $a['name'] ) );
                                            ?>
                                                <tr class="sywat-standings-row" data-name="<?php echo esc_attr( $search_tokens ); ?>">
                                                    <td class="sywat-col-center">
                                                        <strong><?php echo $current_rank; ?></strong>
                                                    </td>
                                                    <td><strong><?php echo esc_html( $disp_archer_name ); ?></strong></td>
                                                    <td class="sywat-col-center"><?php echo sywat_format_score_cell( $a['score_1'] ); ?></td>
                                                    <td class="sywat-col-center"><?php echo sywat_format_score_cell( $a['score_2'] ); ?></td>
                                                    <td class="sywat-col-center"><?php echo sywat_format_score_cell( $a['score_3'] ); ?></td>
                                                    <td class="sywat-col-center"><?php echo sywat_format_score_cell( $a['state_score'] ); ?></td>
                                                    <td class="sywat-col-right sywat-score-cell">
                                                        <strong><?php echo $tot_s . ' / ' . $tot_x . 'X'; ?></strong>
                                                    </td>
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
        <?php
    }
}
