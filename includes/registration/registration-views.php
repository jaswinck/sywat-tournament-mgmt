<?php
/**
 * Sub-Module: Registration Engine Views Renderer
 * Path: includes/registration/registration-views.php
 * Description: Pure view renderer for the [sywat_register] Registration Desk portal. Renders role-gated operational navigation tabs, the active-season tournament switcher and Bulk Upload trigger, the Phone & Group Registration intake card, and the Import and Waitlist modals strictly from pre-hydrated $view_data passed by class-sywat-registration.php.
 * Compliance: Pure view layer — zero $wpdb queries, zero get_option()/update_option(), zero get_user_meta()/get_userdata(), zero POST dispatch, zero script enqueues, zero output at include time, zero inline styles, zero inline JS event handlers (delegated data-sywat-action attributes), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'sywat_render_registration_desk_view' ) ) {
    /**
     * Render the staff Registration Desk ([sywat_register]) markup from pre-hydrated controller data.
     *
     * @param array $view_data {
     *     Pre-computed presentation payload assembled by class-sywat-registration.php.
     *
     *     @type string $notice                 Sanitized alert HTML notice (if any).
     *     @type bool   $can_manage_tournaments Whether user can view Manage Tournaments tab.
     *     @type bool   $can_manage_seasons     Whether user can view Manage Seasons tab.
     *     @type bool   $can_access_desk        Whether user can view Check In Archers tab.
     *     @type bool   $can_edit_scores        Whether user can view Enter Scores tab.
     *     @type array  $ordered_tournaments    Ordered tournament dropdown map (name => label).
     *     @type string $selected_tournament    Currently active tournament name.
     *     @type array  $tournaments            Master tournaments config map.
     *     @type array  $available_lines        Configured shooting lines for the active tournament.
     *     @type array  $registrations          Active registration rows for the active tournament.
     *     @type array  $line_stats             Pre-computed single-pass O(R) per-line capacity & waitlist stats.
     *     @type bool   $import_modal_auto_open Whether #sywat_import_modal should open on render after an error.
     *     @type bool   $has_active_tourn       Whether a valid active tournament is selected.
     *     @type array  $tab_query_args         Query args preserving selected_tournament across desk tabs.
     *     @type string $register_clean_url     Clean URL for closing the waitlist modal back to [sywat_register].
     * }
     * @return void
     */
    function sywat_render_registration_desk_view( $view_data = array() ) {
        if ( ! is_array( $view_data ) ) {
            $view_data = array();
        }

        $notice                 = isset( $view_data['notice'] ) ? (string) $view_data['notice'] : '';
        $can_manage_tournaments = ! empty( $view_data['can_manage_tournaments'] );
        $can_manage_seasons     = ! empty( $view_data['can_manage_seasons'] );
        $can_access_desk        = ! empty( $view_data['can_access_desk'] );
        $can_edit_scores        = ! empty( $view_data['can_edit_scores'] );
        $ordered_tournaments    = isset( $view_data['ordered_tournaments'] ) && is_array( $view_data['ordered_tournaments'] ) ? $view_data['ordered_tournaments'] : array();
        $selected_tournament    = isset( $view_data['selected_tournament'] ) ? (string) $view_data['selected_tournament'] : '';
        $tournaments            = isset( $view_data['tournaments'] ) && is_array( $view_data['tournaments'] ) ? $view_data['tournaments'] : array();
        $available_lines        = isset( $view_data['available_lines'] ) && is_array( $view_data['available_lines'] ) ? $view_data['available_lines'] : array();
        $registrations          = isset( $view_data['registrations'] ) && is_array( $view_data['registrations'] ) ? $view_data['registrations'] : array();
        $line_stats             = isset( $view_data['line_stats'] ) && is_array( $view_data['line_stats'] ) ? $view_data['line_stats'] : array();
        $import_modal_auto_open = ! empty( $view_data['import_modal_auto_open'] );
        $has_active_tourn       = ! empty( $view_data['has_active_tourn'] );
        $tab_query_args         = isset( $view_data['tab_query_args'] ) && is_array( $view_data['tab_query_args'] ) ? $view_data['tab_query_args'] : array();
        $register_clean_url     = isset( $view_data['register_clean_url'] ) ? (string) $view_data['register_clean_url'] : '';
        ?>

        <div class="sywat-wrap">
            <div class="no-print"><?php echo $notice; ?></div>

            <!-- Master Operational Navigation Tabs (Card-Docked, Role-Gated) -->
            <div class="sywat-nav-tabs no-print">
                <?php if ( $can_manage_tournaments ) : ?>
                    <a href="<?php echo esc_url( sywat_page_url( 'manage_tournaments' ) ); ?>" class="sywat-tab-item sywat-tab-icon-tournament">Manage Tournaments</a>
                <?php endif; ?>
                <a href="<?php echo esc_url( add_query_arg( $tab_query_args, sywat_page_url( 'register' ) ) ); ?>" class="sywat-tab-item sywat-tab-icon-register active">Register Shooters</a>
                <?php if ( $can_access_desk ) : ?>
                    <a href="<?php echo esc_url( add_query_arg( $tab_query_args, sywat_page_url( 'desk' ) ) ); ?>" class="sywat-tab-item sywat-tab-icon-checkin">Check In Archers</a>
                <?php endif; ?>
                <?php if ( $can_edit_scores ) : ?>
                    <a href="<?php echo esc_url( add_query_arg( $tab_query_args, sywat_page_url( 'enter_scores' ) ) ); ?>" class="sywat-tab-item sywat-tab-icon-edit">Enter Scores</a>
                <?php endif; ?>
                <?php if ( $can_manage_seasons ) : ?>
                    <a href="<?php echo esc_url( add_query_arg( 'tab', 'seasons', sywat_page_url( 'manage_tournaments' ) ) ); ?>" class="sywat-tab-item sywat-tab-icon-season">Manage Seasons</a>
                <?php endif; ?>
            </div>

            <!-- Main Desk Card -->
            <div class="sywat-card no-print">
                <!-- UNIFIED TOP CARD HEADER BAR WITH MATCHING DARK BLUE TITLE -->
                <div class="sywat-card-header-bar">
                    <div>
                        <h2>📝 Register Shooters</h2>
                        <div class="sywat-subtitle">Select an active tournament to register incoming archers.</div>
                    </div>

                    <!-- Tournament Switcher & Bulk Upload Control Bar -->
                    <div class="sywat-header-inline-controls">
                        <form method="get" action="<?php echo esc_url( sywat_page_url( 'register' ) ); ?>">
                            <div class="sywat-field-group">
                                <label for="sywat_selected_tournament">Active Tournament:</label>
                                <select id="sywat_selected_tournament" name="selected_tournament" data-sywat-action="switch-tournament">
                                    <?php if ( empty( $ordered_tournaments ) ) : ?>
                                        <option value="">No Tournaments Configured</option>
                                    <?php else : ?>
                                        <?php foreach ( $ordered_tournaments as $t_name => $t_label ) : ?>
                                            <option value="<?php echo esc_attr( $t_name ); ?>" <?php selected( $selected_tournament, $t_name ); ?>>
                                                <?php echo esc_html( $t_label ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                        </form>

                        <?php if ( $has_active_tourn ) : ?>
                            <div class="sywat-field-group">
                                <button type="button" class="sywat-btn sywat-btn-secondary" data-sywat-action="open-import-modal">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                        <polyline points="17 8 12 3 7 8"></polyline>
                                        <line x1="12" y1="3" x2="12" y2="15"></line>
                                    </svg>
                                    Bulk Upload
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ( $has_active_tourn ) : ?>
                    <?php
                    if ( function_exists( 'sywat_render_registration_modal' ) ) {
                        sywat_render_registration_modal( $selected_tournament, $available_lines, $registrations, $line_stats );
                    }
                    ?>
                <?php else : ?>
                    <p class="sywat-label-subtext">Please select or create a tournament to begin registering shooters.</p>
                <?php endif; ?>
            </div>

            <?php
            // Dedicated Bulk Spreadsheet Import Modal (#sywat_import_modal)
            if ( $has_active_tourn && isset( $tournaments[ $selected_tournament ] ) && function_exists( 'sywat_render_import_modal' ) ) {
                sywat_render_import_modal(
                    $selected_tournament,
                    $available_lines,
                    $tournaments[ $selected_tournament ],
                    $import_modal_auto_open
                );
            }

            // Dedicated Waitlist Management Modal (#sywat_waitlist_modal)
            if ( function_exists( 'sywat_maybe_render_waitlist_modal' ) ) {
                if ( $register_clean_url === '' ) {
                    $register_clean_url = add_query_arg(
                        array( 'selected_tournament' => rawurlencode( $selected_tournament ) ),
                        sywat_page_url( 'register' )
                    );
                }
                sywat_maybe_render_waitlist_modal(
                    $tournaments,
                    $registrations,
                    $selected_tournament,
                    $register_clean_url,
                    'register',
                    array(
                        'close_url' => $register_clean_url,
                    )
                );
            }
            ?>
        </div>
        <?php
    }
}
