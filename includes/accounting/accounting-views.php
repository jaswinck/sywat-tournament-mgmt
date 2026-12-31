<?php
/**
 * Sub-Module: Financial Accounting & Invoice Views
 * Path: includes/accounting/accounting-views.php
 * Description: Pure presentation renderers for the Host vs. TFAA Tournament Invoice modal (with embedded Base64 Zelle QR code and dynamic shop header metadata) and the Printable Roster & Financial Summary modal (with surname-sorted "LastName, FirstName" roster formatting and closed-line indicators). Delegates all option/asset reads to accounting-data.php and all split math to accounting-helpers.php.
 * Compliance: Pure View layer — zero direct $wpdb queries, zero get_option()/update_option(), zero get_user_meta()/get_userdata(), zero inline style attributes (scoped via sywat-tables.css), zero inline JS event handlers (delegated via sywat-modal-manager.js), omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Printable Invoice Modal UI Renderer
if ( ! function_exists( 'sywat_render_invoice_modal' ) ) {
    /**
     * Render the printable Host vs. TFAA Tournament Invoice inside #sywat_print_area.
     *
     * @param string $selected_tournament Active tournament name.
     * @param array  $registrations       Tournament registration records.
     * @return void
     */
    function sywat_render_invoice_modal( $selected_tournament, $registrations ) {
        $all_tournament_regs = array_filter( $registrations, function( $r ) use ( $selected_tournament ) {
            return isset( $r['tournament'] ) && strcasecmp( $r['tournament'], $selected_tournament ) === 0;
        } );

        $acct = sywat_calculate_accounting_totals( $all_tournament_regs, $selected_tournament );

        $inv_ctx = function_exists( 'sywat_accounting_get_invoice_context' )
            ? sywat_accounting_get_invoice_context( $selected_tournament )
            : array();

        $tourn_dates_str = ! empty( $inv_ctx['tourn_dates_str'] ) ? $inv_ctx['tourn_dates_str'] : $selected_tournament;
        $shop_name       = ! empty( $inv_ctx['shop_name'] ) ? $inv_ctx['shop_name'] : $selected_tournament;
        $shop_cont       = ! empty( $inv_ctx['shop_cont'] ) ? $inv_ctx['shop_cont'] : '—';
        $shop_email      = ! empty( $inv_ctx['shop_email'] ) ? $inv_ctx['shop_email'] : '—';
        $shop_phone      = ! empty( $inv_ctx['shop_phone'] ) ? $inv_ctx['shop_phone'] : '—';

        $zelle_qr_src = sywat_get_zelle_qr_base64();
        $fee_rows     = isset( $acct['fee_rows'] ) && is_array( $acct['fee_rows'] ) ? $acct['fee_rows'] : array();
        ?>

        <div class="no-print sywat-print-toolbar-end">
            <button type="button" class="sywat-btn sywat-btn-primary sywat-btn-icon-print" data-sywat-action="print-window">Print / Save Invoice PDF</button>
        </div>

        <div id="sywat_print_area">
            <div class="invoice-box sywat-invoice-box">
                <div class="invoice-title sywat-invoice-title">TFAA TOURNAMENT INVOICE</div>
                <div class="invoice-subtitle sywat-invoice-subtitle">(Fill in all the Blue Shade Boxes)</div>

                <div class="sywat-table-responsive sywat-invoice-table-wrap">
                    <table class="invoice-header-table sywat-invoice-header-table">
                        <tr><td class="invoice-header-label sywat-invoice-header-label">SYWAT Tournament Date:</td><td class="invoice-header-val sywat-invoice-header-val"><?php echo esc_html( $tourn_dates_str ); ?></td></tr>
                        <tr><td class="invoice-header-label sywat-invoice-header-label">Archery Shop/Club Name:</td><td class="invoice-header-val sywat-invoice-header-val"><?php echo esc_html( $shop_name ); ?></td></tr>
                        <tr><td class="invoice-header-label sywat-invoice-header-label">Contact Name:</td><td class="invoice-header-val sywat-invoice-header-val"><?php echo esc_html( $shop_cont ); ?></td></tr>
                        <tr><td class="invoice-header-label sywat-invoice-header-label">Email Address:</td><td class="invoice-header-val sywat-invoice-header-val"><?php echo esc_html( $shop_email ); ?></td></tr>
                        <tr><td class="invoice-header-label sywat-invoice-header-label">Phone:</td><td class="invoice-header-val sywat-invoice-header-val"><?php echo esc_html( $shop_phone ); ?></td></tr>
                    </table>
                </div>

                <div class="sywat-invoice-section-label">Registration Tournament Fees:</div>

                <div class="sywat-table-responsive sywat-invoice-table-wrap">
                    <table class="invoice-fee-table sywat-invoice-fee-table">
                        <thead>
                            <tr>
                                <th class="sywat-invoice-col-class">Fee Class</th>
                                <th class="sywat-invoice-col-count">#</th>
                                <th class="sywat-invoice-col-rate">$</th>
                                <th class="sywat-invoice-col-total">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $fee_rows as $f_row ) : ?>
                                <?php
                                    $u_rate      = floatval( $f_row['unit_rate'] );
                                    $u_rate_disp = ( abs( $u_rate - round( $u_rate ) ) < 0.01 )
                                        ? '$' . number_format( $u_rate, 0 )
                                        : '$' . number_format( $u_rate, 2 );
                                ?>
                                <tr>
                                    <td><?php echo esc_html( $f_row['label'] ); ?></td>
                                    <td class="blue-shade sywat-blue-shade sywat-blue-shade-center"><?php echo intval( $f_row['count'] ); ?></td>
                                    <td class="sywat-invoice-cell-right"><?php echo esc_html( $u_rate_disp ); ?></td>
                                    <td class="blue-shade sywat-blue-shade">$<?php echo number_format( floatval( $f_row['total'] ), 2 ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ( ! empty( $acct['group_promo'] ) ) : ?>
                                <tr>
                                    <td>First-Time / Lapsed Shooter Promo <span class="sywat-invoice-note-inline">(Promotional Free Entry)</span></td>
                                    <td class="blue-shade sywat-blue-shade sywat-blue-shade-center"><?php echo intval( $acct['group_promo'] ); ?></td>
                                    <td class="sywat-invoice-cell-right">$0</td>
                                    <td class="blue-shade sywat-blue-shade">$0.00</td>
                                </tr>
                            <?php endif; ?>
                            <tr>
                                <td>Field Governor <span class="sywat-invoice-note-inline">(1 free per weekend)</span></td>
                                <td class="blue-shade sywat-blue-shade sywat-blue-shade-center"><?php echo intval( $acct['group4_fg'] ); ?></td>
                                <td class="sywat-invoice-cell-right">$0</td>
                                <td class="blue-shade sywat-blue-shade">$0.00</td>
                            </tr>
                            <tr>
                                <td colspan="3" class="sywat-invoice-total-label">TOTAL SYWAT FEES</td>
                                <td class="blue-shade sywat-blue-shade">$<?php echo number_format( $acct['total_sywat_fees'], 2 ); ?></td>
                            </tr>
                            <tr>
                                <td colspan="3" class="sywat-invoice-total-label">Host Retains 50%</td>
                                <td class="blue-shade sywat-blue-shade">$<?php echo number_format( $acct['host_retains'], 2 ); ?></td>
                            </tr>
                            <tr>
                                <td colspan="3" class="sywat-invoice-total-label">TFAA to be Paid 50%</td>
                                <td class="blue-shade sywat-blue-shade">$<?php echo number_format( $acct['tfaa_to_pay'], 2 ); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="invoice-footer sywat-invoice-footer">
                    <p>Please remit TFAA Payment via Check or Zelle and a copy of this Invoice within 7 days to:</p>
                    <p class="invoice-footer-bold sywat-invoice-footer-bold">Texas Field Archery Association<br>C/O Anna Hanson<br>722 Cannon Ball Dr.<br>Spring TX 77380<br>Email: anna.hanson@resolute-tx.com</p>
                    <p class="sywat-invoice-zelle-line">Send Money with Zelle&reg;, Tag: <strong class="sywat-invoice-zelle-tag">tfaachecking</strong></p>

                    <div class="sywat-invoice-qr-wrap">
                        <?php if ( ! empty( $zelle_qr_src ) ) : ?>
                            <img src="<?php echo esc_attr( $zelle_qr_src ); ?>" alt="Zelle QR Code" class="sywat-invoice-qr-img">
                        <?php endif; ?>
                    </div>

                    <p class="sywat-invoice-thanks">Thank You for Hosting!</p>
                </div>
            </div>
        </div>
        <?php
    }
}

// Printable Roster Modal UI Renderer
if ( ! function_exists( 'sywat_render_print_modal' ) ) {
    /**
     * Render the printable Tournament Roster & Financial Summary inside #sywat_print_area.
     *
     * @param string $selected_tournament Active tournament name.
     * @param array  $available_lines     Configured shooting lines map.
     * @param array  $registrations       Tournament registration records.
     * @param string $filter_line_idx     Selected line index or 'all'.
     * @param bool   $is_specific_line    True when filtered to a single shooting line.
     * @return void
     */
    function sywat_render_print_modal( $selected_tournament, $available_lines, $registrations, $filter_line_idx, $is_specific_line ) {
        $all_tourn_regs = array_values( array_filter( $registrations, function( $reg ) use ( $selected_tournament ) {
            return isset( $reg['tournament'] ) && strcasecmp( $reg['tournament'], $selected_tournament ) === 0;
        } ) );

        $filtered_registrations = array_values( array_filter( $all_tourn_regs, function( $reg ) use ( $filter_line_idx, $available_lines ) {
            if ( $filter_line_idx !== 'all' ) {
                $match_idx  = isset( $reg['line_index'] ) && (string) $reg['line_index'] === (string) $filter_line_idx;
                $match_name = isset( $available_lines[ $filter_line_idx ]['name'] ) && isset( $reg['line_name'] ) && strcasecmp( trim( $reg['line_name'] ), trim( $available_lines[ $filter_line_idx ]['name'] ) ) === 0;
                if ( ! $match_idx && ! $match_name ) {
                    return false;
                }
            }
            return true;
        } ) );

        $has_lf_formatter = function_exists( 'sywat_format_name_last_first' );
        foreach ( $filtered_registrations as &$f_reg ) {
            $raw_f_name            = isset( $f_reg['name'] ) ? trim( (string) $f_reg['name'] ) : '';
            $f_reg['display_name'] = $has_lf_formatter ? sywat_format_name_last_first( $raw_f_name ) : $raw_f_name;
        }
        unset( $f_reg );

        usort( $filtered_registrations, function( $a, $b ) {
            $disp_a = isset( $a['display_name'] ) ? trim( (string) $a['display_name'] ) : ( isset( $a['name'] ) ? trim( (string) $a['name'] ) : '' );
            $disp_b = isset( $b['display_name'] ) ? trim( (string) $b['display_name'] ) : ( isset( $b['name'] ) ? trim( (string) $b['name'] ) : '' );
            return strcasecmp( $disp_a, $disp_b );
        } );

        $acct = sywat_calculate_accounting_totals( $filtered_registrations, $selected_tournament );

        $t_profiles     = ( $selected_tournament !== '' && function_exists( 'sywat_get_tournament_pricing_profiles' ) )
            ? sywat_get_tournament_pricing_profiles( $selected_tournament )
            : array();
        $is_multi_round = count( $t_profiles ) > 1;

        $closed_lines = function_exists( 'sywat_accounting_get_closed_lines' )
            ? sywat_accounting_get_closed_lines( $selected_tournament )
            : array();
        ?>

        <div class="no-print sywat-print-toolbar-split">
            <form method="get" action="" class="sywat-print-filter-form">
                <input type="hidden" name="tab" value="manage">
                <input type="hidden" name="view_tournament" value="<?php echo esc_attr( $selected_tournament ); ?>">
                <input type="hidden" name="modal_action" value="print">
                <div class="sywat-field-group sywat-print-filter-field">
                    <label for="filter_line_idx_print">Filter Roster by Line</label>
                    <select name="filter_line_idx" id="filter_line_idx_print" data-sywat-action="submit-parent-form">
                        <option value="all" <?php selected( $filter_line_idx, 'all' ); ?>>Entire Weekend (All Lines)</option>
                        <?php foreach ( $available_lines as $idx => $line ) : ?>
                            <option value="<?php echo esc_attr( $idx ); ?>" <?php selected( (string) $filter_line_idx, (string) $idx ); ?>><?php echo esc_html( isset( $line['name'] ) ? $line['name'] : 'Line ' . ( (int) $idx + 1 ) ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
            <button type="button" class="sywat-btn sywat-btn-primary sywat-btn-icon-print" data-sywat-action="print-window">Print / Save PDF</button>
        </div>

        <div id="sywat_print_area">
            <div class="sywat-print-roster-header">
                <h2 class="sywat-print-roster-title">TFAA SYWAT Tournament Roster</h2>
                <div class="sywat-print-roster-meta">
                    Tournament: <?php echo esc_html( $selected_tournament ); ?> | Line: <?php echo ( $is_specific_line && isset( $available_lines[ $filter_line_idx ] ) ) ? esc_html( $available_lines[ $filter_line_idx ]['name'] ) : 'Entire Weekend'; ?> | Total Roster Archers: <?php echo intval( $acct['total_archers'] ); ?>
                </div>

                <div class="sywat-print-summary-box">
                    <strong>ACCOUNTING &amp; FINANCIAL SUMMARY:</strong><br>
                    &bull; <strong>Cub / Youth / YA:</strong> <?php echo intval( $acct['group1_youth'] ); ?> Paid Transactions<br>
                    &bull; <strong>Adult / Senior / SS / MS:</strong> <?php echo intval( $acct['group2_adult'] ); ?> Paid Transactions<br>
                    &bull; <strong>Family Category:</strong> <?php echo intval( $acct['group3_families'] ); ?> Unique Paid Families (<?php echo intval( $acct['family_archers'] ); ?> Checked-In Archers)<br>
                    <?php if ( ! empty( $acct['group_promo'] ) ) : ?>
                        &bull; <strong>First-Time / Lapsed Promo:</strong> <?php echo intval( $acct['group_promo'] ); ?> Transactions (Free)<br>
                    <?php endif; ?>
                    &bull; <strong>Field Governor:</strong> <?php echo intval( $acct['group4_fg'] ); ?> Transactions (Free)<br>
                    &bull; <strong>Waitlist:</strong> <?php echo intval( $acct['group6_waitlist'] ); ?> Archers (Pending Line Slot)<br>
                    &bull; <strong>No Show:</strong> <?php echo intval( $acct['group5_noshow'] ); ?> Archers (Unchecked Pre-Reg)<br>
                    <div class="sywat-print-summary-totals">
                        Total Processed Transactions: <?php echo intval( $acct['total_transactions'] ); ?> &nbsp;|&nbsp; Checked-In Archers: <?php echo intval( $acct['total_checked_in'] ); ?> / <?php echo intval( $acct['total_archers'] ); ?> Total Roster
                    </div>
                </div>
            </div>

            <?php if ( empty( $filtered_registrations ) && ! $is_specific_line ) : ?>
                <p class="sywat-print-empty-msg">No archer records available for this filter.</p>
            <?php else : ?>
                <div class="sywat-table-responsive">
                    <table class="sywat-table sywat-print-roster-table">
                        <thead>
                            <tr>
                                <th class="sywat-print-col-num">#</th>
                                <th class="sywat-print-col-name">Name</th>
                                <th class="sywat-print-col-line">Line</th>
                                <th class="sywat-print-col-div">Division</th>
                                <th class="sywat-print-col-gen">Gender</th>
                                <th class="sywat-print-col-style">Style</th>
                                <th class="sywat-print-col-rate">Rate</th>
                                <th class="sywat-print-col-score">Score</th>
                                <th class="sywat-print-col-score">X Count</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $num = 1; foreach ( $filtered_registrations as $reg ) : ?>
                                <?php
                                    $disp_archer_name = ! empty( $reg['display_name'] )
                                        ? $reg['display_name']
                                        : ( $has_lf_formatter ? sywat_format_name_last_first( $reg['name'] ) : $reg['name'] );

                                    $is_checked_in = ! empty( $reg['checked_in'] );
                                    $is_waitlist   = isset( $reg['status'] ) && strcasecmp( trim( $reg['status'] ), 'Waitlist' ) === 0;
                                    $raw_div       = ! empty( $reg['division'] ) ? $reg['division'] : '—';

                                    $resolved_l_idx = function_exists( 'sywat_desk_resolve_line_idx' ) ? sywat_desk_resolve_line_idx( $reg, $available_lines ) : ( isset( $reg['line_index'] ) ? (string) $reg['line_index'] : '0' );
                                    $reg_line_name  = ( isset( $reg['line_name'] ) && ! empty( trim( $reg['line_name'] ) ) ) ? trim( $reg['line_name'] ) : ( isset( $available_lines[ $resolved_l_idx ]['name'] ) ? trim( $available_lines[ $resolved_l_idx ]['name'] ) : '' );
                                    $is_line_closed = in_array( (string) $resolved_l_idx, $closed_lines, true ) || ( $reg_line_name !== '' && in_array( $reg_line_name, $closed_lines, true ) );

                                    $is_no_show = ! $is_waitlist && ! $is_checked_in && ( $is_line_closed || $raw_div === 'No Show' );

                                    $round_slug  = ! empty( $reg['pricing_profile'] ) ? sanitize_title( (string) $reg['pricing_profile'] ) : '';
                                    $round_label = '';
                                    if ( $is_multi_round && $round_slug !== '' ) {
                                        if ( isset( $t_profiles[ $round_slug ] ) ) {
                                            $round_label = $t_profiles[ $round_slug ]['label'];
                                        } elseif ( function_exists( 'sywat_find_pricing_profile' ) ) {
                                            $rp = sywat_find_pricing_profile( $round_slug );
                                            if ( is_array( $rp ) && ! empty( $rp['label'] ) ) {
                                                $round_label = $rp['label'];
                                            }
                                        }
                                    }

                                    if ( $is_waitlist ) {
                                        $division_disp = 'A | S | SS | MS<br>C | Y | YA | PRO';
                                        $gender_disp   = 'M | F';
                                        $style_disp    = 'FS | FSL | BB | FLS-R | BHFS | MBH | TRAD | BBR | BBC | LB | GENESIS';
                                        $paid_cat      = '<span class="sywat-print-status-waitlist">Waitlist</span>';
                                        $print_score   = '—';
                                        $print_x       = '—';
                                    } elseif ( $is_no_show ) {
                                        $division_disp = 'No Show';
                                        $gender_disp   = 'No Show';
                                        $style_disp    = 'No Show';
                                        $paid_cat      = 'No Show';
                                        $print_score   = '—';
                                        $print_x       = '—';
                                    } elseif ( $is_checked_in ) {
                                        $division_disp = ! empty( $reg['division'] ) ? esc_html( $reg['division'] ) : '';
                                        $gender_disp   = ! empty( $reg['gender'] ) ? esc_html( $reg['gender'] ) : '';
                                        $style_disp    = ! empty( $reg['style'] ) ? esc_html( $reg['style'] ) : '';
                                        $print_score   = ( isset( $reg['score'] ) && $reg['score'] !== '' ) ? esc_html( $reg['score'] ) : '';
                                        $print_x       = ( isset( $reg['x_count'] ) && $reg['x_count'] !== '' ) ? esc_html( $reg['x_count'] ) : '';

                                        $due_amt       = isset( $reg['balance_due'] ) ? floatval( $reg['balance_due'] ) : 0;
                                        $raw_paid_val  = isset( $reg['paid'] ) ? trim( (string) $reg['paid'] ) : '';
                                        $is_promo_free = ! empty( $reg['is_promo_free'] )
                                            || strcasecmp( $raw_paid_val, 'Promo (Free)' ) === 0
                                            || stripos( $raw_paid_val, 'Promo' ) === 0;

                                        if ( $due_amt > 0 ) {
                                            $paid_cat = '<span class="sywat-print-status-due">DUE: $' . number_format( $due_amt, 2 ) . '</span>';
                                        } elseif ( $is_promo_free ) {
                                            $paid_cat = '<span class="sywat-print-status-promo">Promo ($0.00)</span>';
                                        } else {
                                            $paid_cat = ! empty( $raw_paid_val ) ? esc_html( $raw_paid_val ) : 'Youth / Adult / Fam';
                                            if ( strcasecmp( $raw_paid_val, 'Family' ) === 0 ) {
                                                $fam_id_str = ! empty( $reg['family_id'] ) ? $reg['family_id'] : ( ! empty( $reg['booking_id'] ) ? $reg['booking_id'] : '' );
                                                $fam_calc   = function_exists( 'sywat_calculate_family_group_balance' ) ? sywat_calculate_family_group_balance( $fam_id_str, 'all', $all_tourn_regs, $selected_tournament ) : null;

                                                if ( $fam_calc && empty( $fam_calc['is_family_capped'] ) ) {
                                                    $is_youth = ( stripos( $division_disp, 'Cub' ) !== false || stripos( $division_disp, 'Youth' ) !== false || stripos( $division_disp, 'Young Adult' ) !== false );
                                                    $paid_cat = $is_youth ? 'Youth' : 'Adult';
                                                } elseif ( $fam_id_str ) {
                                                    $paid_cat .= '<br><span class="sywat-print-family-id">(' . esc_html( $fam_id_str ) . ')</span>';
                                                }
                                            }
                                        }
                                    } else {
                                        $division_disp = 'A | S | SS | MS<br>C | Y | YA | PRO';
                                        $gender_disp   = 'M | F';
                                        $style_disp    = 'FS | FSL | BB | FLS-R | BHFS | MBH | TRAD | BBR | BBC | LB | GENESIS';
                                        $print_score   = '';
                                        $print_x       = '';

                                        $due_amt = isset( $reg['balance_due'] ) ? floatval( $reg['balance_due'] ) : 0;
                                        if ( $due_amt > 0 ) {
                                            $paid_cat = '<span class="sywat-print-status-due">DUE: $' . number_format( $due_amt, 2 ) . '</span>';
                                        } else {
                                            $paid_cat = ! empty( $reg['paid'] ) ? esc_html( $reg['paid'] ) : 'Youth / Adult / Fam';
                                        }
                                    }
                                ?>
                                <tr>
                                    <td><strong><?php echo $num++; ?></strong></td>
                                    <td>
                                        <strong><?php echo esc_html( $disp_archer_name ); ?></strong>
                                        <?php if ( $round_label !== '' ) : ?>
                                            <br><span class="sywat-print-round-sublabel">(<?php echo esc_html( $round_label ); ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="sywat-print-cell-sm"><?php echo esc_html( $reg_line_name ); ?></td>
                                    <td class="sywat-print-cell-tight-nowrap"><?php echo $division_disp; ?></td>
                                    <td class="sywat-print-cell-sm"><?php echo $gender_disp; ?></td>
                                    <td class="sywat-print-cell-tight"><?php echo $style_disp; ?></td>
                                    <td class="paid-col sywat-print-cell-tight"><strong><?php echo $paid_cat; ?></strong></td>
                                    <td class="sywat-print-score-line"><?php echo $print_score; ?></td>
                                    <td class="sywat-print-score-line"><?php echo $print_x; ?></td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if ( $is_specific_line && $num <= 100 ) {
                                while ( $num <= 100 ) { ?>
                                    <tr>
                                        <td><strong><?php echo $num++; ?></strong></td>
                                        <td></td>
                                        <td class="sywat-print-cell-sm"><?php echo esc_html( $available_lines[ $filter_line_idx ]['name'] ); ?></td>
                                        <td class="sywat-print-cell-xs">A | S | SS | MS<br>C | Y | YA | PRO</td>
                                        <td class="sywat-print-cell-sm">M | F</td>
                                        <td class="sywat-print-cell-xs">FS | FSL | BB | FLS-R | BHFS | MBH | TRAD | BBR | BBC | LB | GENESIS</td>
                                        <td class="paid-col sywat-print-cell-tight"><strong>YOUTH | ADULT | FAMILY</strong></td>
                                        <td class="sywat-print-score-line"></td>
                                        <td class="sywat-print-score-line"></td>
                                    </tr>
                                <?php }
                            } ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
