<?php
/**
 * Sub-Module: Member & Board Management Portal Views
 * Path: includes/members/members-views.php
 * Description: High-density visual renderers for Member Directory, Board Management, Single-Dashboard Household Roster, and Self-Service Member Household Profile Portal formatted as "LastName, FirstName" with dual-format live search indexing ("Last, First" and "First Last") while preserving canonical "FirstName LastName" storage and modal inputs. Includes Roles Manager capability-gated batch import, reconciliation, household transfer/linking, and reset triggers, custom role directory inclusion, active/expired/unassigned status filters and statistics counters, Head of Household swapping, flat multi-account type archer directory table loop (Heads, Dependents, and Unassigned Archers), role sub-text and active board position label rendering under archer names, robust multi-key user resolution (WP User ID, NFAA ID, System ID), clean View Household navigation routing to the master household dashboard, aligned Board Management table view, hierarchy-sorted board table rendering, and 2-column CSS grid aligned household summary footer.
 * Compliance: Zero inline style attributes. Zero embedded form clutter. Styling driven by centralized SYWAT CSS classes. Delegates statistical metrics calculation engines to members-data.php and status evaluations/sorting to members-helpers.php. Omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 8.4.1
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'sywat_render_members_portal' ) ) {
    /**
     * Master render function for the Member Management Sub-Module.
     *
     * @return string Buffered HTML output for the member portal view.
     */
    function sywat_render_members_portal() {
        $subtab = isset( $_REQUEST['subtab'] ) ? sanitize_text_field( $_REQUEST['subtab'] ) : 'directory';
        $view   = isset( $_REQUEST['view'] ) ? sanitize_text_field( $_REQUEST['view'] ) : 'directory';

        // SELF-SERVICE USER PROFILE OVERRIDE: Non-admin users & logged-in users visiting subtab=profile
        if ( $subtab === 'profile' || ! ( function_exists( 'sywat_can_create_members' ) && sywat_can_create_members() ) ) {
            if ( ! is_user_logged_in() ) {
                return '<div class="sywat-wrap sywat-wrap-sm sywat-mt-4"><div class="sywat-alert sywat-alert-danger">Please sign in to access your household profile.</div></div>';
            }
            $view           = 'edit_member';
            $edit_target_id = get_current_user_id();
        } else {
            $edit_target_id = isset( $_REQUEST['edit_member_id'] ) ? sanitize_text_field( $_REQUEST['edit_member_id'] ) : 0;
        }

        $notice = '';

        // Nonce Verification & Central POST Processing
        $is_valid_nonce = ( isset( $_POST['sywat_nonce'] ) && wp_verify_nonce( $_POST['sywat_nonce'], 'sywat_desk_action' ) );
        $action         = isset( $_POST['sywat_action'] ) ? sanitize_text_field( $_POST['sywat_action'] ) : '';

        if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $action && ! $is_valid_nonce ) {
            $notice = '<div id="sywat-notice" class="sywat-alert sywat-alert-danger">Security token expired. Please refresh the page and try again.</div>';
        } elseif ( $_SERVER['REQUEST_METHOD'] === 'POST' && $is_valid_nonce ) {
            if ( function_exists( 'sywat_handle_member_post_actions' ) ) {
                $notice = sywat_handle_member_post_actions();
            }
        }

        $raw_members     = function_exists( 'sywat_get_all_tfaa_members' ) ? sywat_get_all_tfaa_members() : array();
        $tfaa_role_slugs = function_exists( 'sywat_get_custom_roles_slugs' ) ? sywat_get_custom_roles_slugs() : array();
        $managed_roles   = function_exists( 'sywat_roles_get_managed_roles' ) ? array_keys( sywat_roles_get_managed_roles() ) : array();

        // Filter registered directory accounts matching TFAA officer/member roles, shop managers, Administrator, or custom Roles Manager roles
        $allowed_directory_roles = array_unique( array_merge( (array) $tfaa_role_slugs, (array) $managed_roles, array( 'administrator', 'sywat_shop_manager', 'sywat_shop_user' ) ) );
        $all_members = array();
        if ( is_array( $raw_members ) ) {
            foreach ( $raw_members as $m_user ) {
                if ( ! $m_user instanceof WP_User ) continue;
                $u_roles = (array) $m_user->roles;
                if ( ! empty( array_intersect( $allowed_directory_roles, $u_roles ) ) ) {
                    $all_members[] = $m_user;
                }
            }
        }

        // Fetch Board Members and Apply Hierarchy Sorting Engine
        $board_members = function_exists( 'sywat_get_all_board_members' ) ? sywat_get_all_board_members() : array();
        if ( function_exists( 'sywat_sort_board_members_by_hierarchy' ) && ! empty( $board_members ) ) {
            $board_members = sywat_sort_board_members_by_hierarchy( $board_members );
        }

        $all_board_positions = function_exists( 'sywat_get_tfaa_board_positions_list' ) ? sywat_get_tfaa_board_positions_list() : array();

        $edit_system_id = isset( $_REQUEST['edit_system_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['edit_system_id'] ) ) : '';
        $edit_board_id  = isset( $_REQUEST['edit_board_id'] ) ? intval( $_REQUEST['edit_board_id'] ) : 0;

        // Hydrate edit targets, HoH profile meta, and bulk board phones from Data Layer (zero DB/meta calls in View)
        $portal_ctx = function_exists( 'sywat_get_members_portal_view_context' )
            ? sywat_get_members_portal_view_context( $edit_target_id, $edit_system_id, $edit_board_id, $board_members )
            : array(
                'edit_user_obj'       => null,
                'edit_dep_subprofile' => null,
                'edit_board_user_obj' => null,
                'hoh_meta'            => array(),
                'board_phones'        => array(),
            );

        $edit_user_obj       = isset( $portal_ctx['edit_user_obj'] ) ? $portal_ctx['edit_user_obj'] : null;
        $edit_dep_subprofile = isset( $portal_ctx['edit_dep_subprofile'] ) ? $portal_ctx['edit_dep_subprofile'] : null;
        $edit_board_user_obj = isset( $portal_ctx['edit_board_user_obj'] ) ? $portal_ctx['edit_board_user_obj'] : null;
        $hoh_meta            = isset( $portal_ctx['hoh_meta'] ) && is_array( $portal_ctx['hoh_meta'] ) ? $portal_ctx['hoh_meta'] : array();
        $board_phones        = isset( $portal_ctx['board_phones'] ) && is_array( $portal_ctx['board_phones'] ) ? $portal_ctx['board_phones'] : array();

        global $wp_roles;
        $wp_role_names  = $wp_roles ? $wp_roles->get_names() : array();
        $excluded_roles = array(
            'editor', 'author', 'contributor', 'subscriber',
            'management', 'staff_shooter', 'staff-shooter', 'non-shooting-member', 'non_shooting_member',
        );

        $accom_labels     = function_exists( 'sywat_get_accommodations_list' ) ? sywat_get_accommodations_list() : array();
        $gender_labels    = function_exists( 'sywat_get_gender_options' ) ? sywat_get_gender_options() : array( 'unassigned' => '-- Select Gender --', 'male' => 'Male', 'female' => 'Female' );
        $has_lf_formatter = function_exists( 'sywat_format_name_last_first' );

        // Fetch Flat Unified Archer Directory Dataset from members-data.php
        $all_archers = function_exists( 'sywat_get_all_flat_archers' ) ? sywat_get_all_flat_archers() : array();

        // Roles Manager capability checks (with administrator fallback)
        $can_assign_roles = function_exists( 'sywat_can_assign_member_roles' )
            ? sywat_can_assign_member_roles()
            : current_user_can( 'administrator' );
        $can_import_reset = function_exists( 'sywat_can_import_reset_members' )
            ? sywat_can_import_reset_members()
            : current_user_can( 'administrator' );

        ob_start();
        ?>
        <div class="sywat-wrap">
            <div class="no-print"><?php echo $notice; ?></div>

            <?php if ( $view === 'edit_member' && $edit_user_obj ): ?>
                <!-- VIEW 1: SINGLE-DASHBOARD HOUSEHOLD MEMBER PROFILE VIEW -->
                <?php 
                    $hoh_disp_name = $has_lf_formatter ? sywat_format_name_last_first( $edit_user_obj->display_name ) : $edit_user_obj->display_name;
                    $e_nfaa_id     = function_exists( 'sywat_get_user_nfaa_id' ) ? sywat_get_user_nfaa_id( $edit_user_obj->ID ) : 'Unassigned';
                    $e_phone       = isset( $hoh_meta['phone'] ) ? $hoh_meta['phone'] : '';
                    $e_gender      = isset( $hoh_meta['gender'] ) ? $hoh_meta['gender'] : '';
                    $e_is_pro      = isset( $hoh_meta['is_pro'] ) ? $hoh_meta['is_pro'] : '';
                    $e_dob         = isset( $hoh_meta['dob'] ) ? $hoh_meta['dob'] : '';
                    $e_accom       = isset( $hoh_meta['accommodations'] ) ? $hoh_meta['accommodations'] : '';
                    $e_address_1   = isset( $hoh_meta['address_1'] ) ? $hoh_meta['address_1'] : '';
                    $e_address_2   = isset( $hoh_meta['address_2'] ) ? $hoh_meta['address_2'] : '';
                    $e_city        = isset( $hoh_meta['city'] ) ? $hoh_meta['city'] : '';
                    $e_state       = isset( $hoh_meta['state'] ) ? $hoh_meta['state'] : '';
                    $e_zip         = isset( $hoh_meta['zip'] ) ? $hoh_meta['zip'] : '';

                    $nfaa_info = function_exists( 'sywat_get_member_nfaa_status' ) 
                        ? sywat_get_member_nfaa_status( $edit_user_obj->ID ) 
                        : array( 'status' => 'Expired', 'expiration' => '—', 'badge_class' => 'sywat-badge-muted', 'system_account_label' => '', 'is_active' => false, 'has_membership_role' => false );

                    $is_hoh_member = isset( $nfaa_info['has_membership_role'] ) && ( $nfaa_info['has_membership_role'] === true );

                    $age_div = ! empty( $e_dob ) && function_exists( 'sywat_get_eligible_age_division' ) 
                        ? sywat_get_eligible_age_division( $e_dob ) 
                        : 'Adult';

                    $e_gender_clean = ! empty( $e_gender ) && isset( $gender_labels[strtolower( $e_gender )] ) 
                        ? $gender_labels[strtolower( $e_gender )] 
                        : '⚠️ Unassigned';

                    $linked_dependents = function_exists( 'sywat_get_linked_household_members' ) 
                        ? sywat_get_linked_household_members( $edit_user_obj->ID ) 
                        : array();

                    $full_address = implode( ', ', array_filter( array(
                        $e_address_1 . ( ! empty( $e_address_2 ) ? ' ' . $e_address_2 : '' ),
                        $e_city,
                        ( ! empty( $e_state ) ? strtoupper( $e_state ) : '' ) . ( ! empty( $e_zip ) ? ' ' . $e_zip : '' ),
                    ) ) );
                ?>

                <!-- UNIFIED HOUSEHOLD DASHBOARD CARD -->
                <div class="sywat-card">
                    <div class="sywat-card-header-bar">
                        <div>
                            <h2>🏠 Household Dashboard: <?php echo esc_html( $hoh_disp_name ); ?></h2>
                            <div class="sywat-subtitle">Managing family roster &amp; archer profiles stored under this household.</div>
                        </div>
                        <div class="sywat-header-inline-controls no-print">
                            <?php if ( function_exists( 'sywat_can_create_members' ) && sywat_can_create_members() && $subtab !== 'profile' ): ?>
                                <a href="?tab=members&subtab=directory" class="sywat-btn sywat-btn-secondary">← Back to Directory</a>
                            <?php endif; ?>
                            <button type="button" class="sywat-btn sywat-btn-success sywat-btn-icon-add" data-sywat-action="members-open-add-dependent">Add Family Member</button>
                        </div>
                    </div>

                    <!-- UNIFIED HOUSEHOLD ROSTER TABLE -->
                    <div class="sywat-table-responsive sywat-mt-2">
                        <table class="sywat-table">
                            <thead>
                                <tr>
                                    <th class="sywat-col-w-28">Archer Name &amp; ID</th>
                                    <th class="sywat-col-center sywat-col-w-18">Household Role</th>
                                    <th class="sywat-col-center sywat-col-w-20">Gender / DOB / Division</th>
                                    <th class="sywat-col-center sywat-col-w-18">Member Status</th>
                                    <th class="sywat-col-center sywat-col-w-16">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- ROW 1: HEAD OF HOUSEHOLD (PRIMARY ACCOUNT HOLDER) -->
                                <tr>
                                    <td>
                                        <strong><?php echo esc_html( $hoh_disp_name ); ?></strong>
                                        <?php if ( $e_is_pro === 'yes' ): ?>
                                            <span class="sywat-badge sywat-badge-pro sywat-ml-1">⭐ Pro</span>
                                        <?php endif; ?>
                                        <div class="sywat-meta-subtext">🆔 NFAA ID: <strong><?php echo esc_html( $e_nfaa_id ); ?></strong></div>
                                        <div class="sywat-meta-subtext">👤 Login: <code><?php echo esc_html( $edit_user_obj->user_login ); ?></code></div>
                                        <?php 
                                            $e_board_pos = function_exists( 'sywat_get_user_board_position_labels' ) ? sywat_get_user_board_position_labels( $edit_user_obj->ID ) : array();
                                            if ( ! empty( $e_board_pos ) ): 
                                        ?>
                                            <div class="sywat-meta-subtext">🏛️ Board: <strong><?php echo esc_html( implode( ', ', $e_board_pos ) ); ?></strong></div>
                                        <?php endif; ?>
                                        <?php if ( ! empty( $e_accom ) && $e_accom !== 'none' ): ?>
                                            <div class="sywat-mt-1">
                                                <span class="sywat-badge sywat-badge-prereg">♿ <?php echo esc_html( isset( $accom_labels[$e_accom] ) ? $accom_labels[$e_accom] : $e_accom ); ?></span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="sywat-col-center">
                                        <span class="sywat-badge sywat-badge-open">👑 Head of Household</span>
                                    </td>
                                    <td class="sywat-col-center">
                                        <div><strong><?php echo esc_html( $e_gender_clean ); ?></strong></div>
                                        <?php echo ! empty( $e_dob ) ? esc_html( date( 'M j, Y', strtotime( $e_dob ) ) ) : '—'; ?>
                                        <div class="sywat-meta-subtext">(<?php echo esc_html( $age_div ); ?>)</div>
                                    </td>
                                    <td class="sywat-col-center">
                                        <div class="sywat-badge-group-vertical">
                                            <?php if ( ! empty( $nfaa_info['system_account_label'] ) ): ?>
                                                <span class="sywat-badge sywat-badge-checkedin">🏢 <?php echo esc_html( $nfaa_info['system_account_label'] ); ?></span>
                                            <?php endif; ?>

                                            <?php if ( $is_hoh_member ): ?>
                                                <span class="sywat-badge <?php echo esc_attr( isset( $nfaa_info['badge_class'] ) ? $nfaa_info['badge_class'] : 'sywat-badge-muted' ); ?>">
                                                    <?php echo ( ! empty( $nfaa_info['is_active'] ) ) ? '🟢 Active' : '⚪ Expired'; ?>
                                                </span>
                                            <?php elseif ( empty( $nfaa_info['system_account_label'] ) ): ?>
                                                <span class="sywat-badge sywat-badge-muted">Non-Member</span>
                                            <?php endif; ?>
                                        </div>

                                        <?php if ( $is_hoh_member && ! empty( $nfaa_info['expiration'] ) && $nfaa_info['expiration'] !== '—' && $nfaa_info['expiration'] !== 'System Account' ): ?>
                                            <div class="sywat-meta-subtext">Exp: <?php echo esc_html( $nfaa_info['expiration'] ); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="sywat-col-center">
                                        <button type="button" class="sywat-btn sywat-btn-primary sywat-btn-icon-edit" data-sywat-action="members-open-edit-primary">Edit Profile</button>
                                    </td>
                                </tr>

                                <!-- ROWS 2+: HOUSEHOLD DEPENDENTS & LINKED ARCHERS -->
                                <?php if ( is_array( $linked_dependents ) ): ?>
                                    <?php foreach ( $linked_dependents as $dep_key => $dep ): ?>
                                        <?php 
                                            $dep_fname     = isset( $dep['first_name'] ) ? $dep['first_name'] : '';
                                            $dep_lname     = isset( $dep['last_name'] ) ? $dep['last_name'] : '';
                                            $dep_dob       = isset( $dep['dob'] ) ? $dep['dob'] : '';
                                            $dep_exp       = isset( $dep['nfaa_expiration'] ) ? $dep['nfaa_expiration'] : '';
                                            $dep_accom     = isset( $dep['accommodations'] ) ? $dep['accommodations'] : 'none';
                                            $dep_gender    = isset( $dep['gender'] ) && isset( $gender_labels[strtolower( $dep['gender'] )] ) ? $gender_labels[strtolower( $dep['gender'] )] : '⚠️ Unassigned';
                                            $dep_is_pro    = isset( $dep['is_pro'] ) && $dep['is_pro'] === 'yes';
                                            $dep_nfaa      = function_exists( 'sywat_get_member_nfaa_status' ) ? sywat_get_member_nfaa_status( $dep_exp ) : array( 'status' => 'Expired', 'badge_class' => 'sywat-badge-muted', 'system_account_label' => '', 'is_active' => false, 'has_membership_role' => true );
                                            $dep_div       = ! empty( $dep_dob ) && function_exists( 'sywat_get_eligible_age_division' ) ? sywat_get_eligible_age_division( $dep_dob ) : 'Adult';
                                            $dep_sys_id    = ! empty( $dep['system_id'] ) ? $dep['system_id'] : $dep_key;
                                            $dep_n_id      = ! empty( $dep['nfaa_number'] ) ? $dep['nfaa_number'] : 'Unassigned';
                                            $dep_name      = isset( $dep['display_name'] ) ? $dep['display_name'] : ( ! empty( $dep_fname ) ? trim( $dep_fname . ' ' . $dep_lname ) : 'Unnamed' );
                                            $dep_disp_name = $has_lf_formatter ? sywat_format_name_last_first( $dep_name ) : $dep_name;
                                            $dep_first     = ! empty( $dep_fname ) ? $dep_fname : $dep_name;
                                        ?>
                                        <tr>
                                            <td>
                                                <strong><?php echo esc_html( $dep_disp_name ); ?></strong>
                                                <?php if ( $dep_is_pro ): ?>
                                                    <span class="sywat-badge sywat-badge-pro sywat-ml-1">⭐ Pro</span>
                                                <?php endif; ?>
                                                <div class="sywat-meta-subtext">🆔 NFAA ID: <strong><?php echo esc_html( $dep_n_id ); ?></strong></div>
                                                <?php if ( ! empty( $dep_accom ) && $dep_accom !== 'none' ): ?>
                                                    <div class="sywat-mt-1">
                                                        <span class="sywat-badge sywat-badge-prereg">♿ <?php echo esc_html( isset( $accom_labels[$dep_accom] ) ? $accom_labels[$dep_accom] : $dep_accom ); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="sywat-col-center">
                                                <span class="sywat-badge sywat-badge-muted">🏠 Dependent</span>
                                            </td>
                                            <td class="sywat-col-center">
                                                <div><strong><?php echo esc_html( $dep_gender ); ?></strong></div>
                                                <?php echo ! empty( $dep_dob ) ? esc_html( date( 'M j, Y', strtotime( $dep_dob ) ) ) : '—'; ?>
                                                <div class="sywat-meta-subtext">(<?php echo esc_html( $dep_div ); ?>)</div>
                                            </td>
                                            <td class="sywat-col-center">
                                                <div class="sywat-badge-group-vertical">
                                                    <span class="sywat-badge <?php echo esc_attr( isset( $dep_nfaa['badge_class'] ) ? $dep_nfaa['badge_class'] : 'sywat-badge-muted' ); ?>">
                                                        <?php echo ( isset( $dep_nfaa['is_active'] ) && $dep_nfaa['is_active'] ) ? '🟢 Active' : '⚪ Expired'; ?>
                                                    </span>
                                                </div>
                                                <?php if ( ! empty( $dep_nfaa['expiration'] ) && $dep_nfaa['expiration'] !== '—' ): ?>
                                                    <div class="sywat-meta-subtext">Exp: <?php echo esc_html( $dep_nfaa['expiration'] ); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="sywat-col-center">
                                                <div class="sywat-table-actions-vertical">
                                                    <a href="?tab=members&view=edit_member&edit_member_id=<?php echo $edit_user_obj->ID; ?>&edit_system_id=<?php echo esc_attr( $dep_sys_id ); ?>" class="sywat-btn sywat-btn-primary sywat-btn-icon-edit">Edit Sub-Profile</a>
                                                    
                                                    <?php if ( $can_assign_roles ): ?>
                                                        <form method="post" action="?tab=members&view=edit_member&edit_member_id=<?php echo $edit_user_obj->ID; ?>" class="sywat-table-action-form" data-sywat-action="members-confirm-submit" data-confirm-message="<?php echo esc_attr( 'Promote "' . $dep_name . '" to Head of Household?' ); ?>">
                                                            <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                                                            <input type="hidden" name="sywat_action" value="swap_head_of_household">
                                                            <input type="hidden" name="primary_user_id" value="<?php echo $edit_user_obj->ID; ?>">
                                                            <input type="hidden" name="target_system_id" value="<?php echo esc_attr( $dep_sys_id ); ?>">
                                                            <button type="submit" class="sywat-btn sywat-btn-secondary sywat-btn-sm sywat-mt-1">👑 Make Head</button>
                                                        </form>

                                                        <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm sywat-mt-1" data-sywat-action="members-open-transfer" data-user-id="0" data-member-name="<?php echo esc_attr( $dep_name ); ?>" data-system-id="<?php echo esc_attr( $dep_sys_id ); ?>">
                                                            🔄 Change Household
                                                        </button>

                                                        <form method="post" action="?tab=members&view=edit_member&edit_member_id=<?php echo $edit_user_obj->ID; ?>" class="sywat-table-action-form" data-sywat-action="members-confirm-submit" data-confirm-message="<?php echo esc_attr( 'Are you sure you want to PERMANENTLY DELETE ' . $dep_name . '? This action cannot be undone.' ); ?>">
                                                            <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                                                            <input type="hidden" name="sywat_action" value="delete_member">
                                                            <input type="hidden" name="primary_user_id" value="<?php echo $edit_user_obj->ID; ?>">
                                                            <input type="hidden" name="target_system_id" value="<?php echo esc_attr( $dep_sys_id ); ?>">
                                                            <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-sm sywat-mt-1">🗑️ Delete <?php echo esc_html( $dep_first ); ?></button>
                                                        </form>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- MASTER HOUSEHOLD ADDRESS & CONTACT SUMMARY FOOTER -->
                    <hr class="sywat-hr-divider sywat-mt-4 sywat-mb-3">
                    <div class="sywat-form-grid-2">
                        <div class="sywat-summary-grid">
                            <span class="sywat-summary-icon">📍</span>
                            <div class="sywat-summary-title">Master Household Address:</div>
                            <div class="sywat-summary-value">
                                <?php echo esc_html( ! empty( $full_address ) ? $full_address : 'Unassigned / Not on File' ); ?>
                            </div>
                        </div>
                        <div class="sywat-summary-grid">
                            <span class="sywat-summary-icon">📞</span>
                            <div class="sywat-summary-title">Master Phone / Email Contact:</div>
                            <div class="sywat-summary-value">
                                <?php echo esc_html( ! empty( $e_phone ) ? $e_phone : '—' ); ?> / <?php echo esc_html( $edit_user_obj->user_email ); ?>
                            </div>
                        </div>
                    </div>
                </div>

            <?php else: ?>
                <!-- VIEW 2: MEMBER DIRECTORY LIST & BOARD MANAGEMENT VIEWS -->
                <div class="sywat-nav-tabs no-print">
                    <a href="?tab=members&subtab=directory" class="sywat-tab-item sywat-tab-icon-member <?php echo $subtab === 'directory' ? 'active' : ''; ?>">Member Directory</a>
                    <a href="?tab=members&subtab=board" class="sywat-tab-item sywat-tab-icon-board <?php echo $subtab === 'board' ? 'active' : ''; ?>">Board Management</a>
                </div>

                <?php if ( $subtab === 'board' ): ?>
                    <!-- SUB-TAB 2: BOARD MANAGEMENT TABLE -->
                    <div class="sywat-card no-print">
                        <div class="sywat-card-header-bar">
                            <div>
                                <h2>🏛️ TFAA Board of Directors</h2>
                                <div class="sywat-subtitle">Overview of official TFAA Board Officers, regional Field Governors, and position assignments.</div>
                            </div>
                            <div class="sywat-header-inline-controls">
                                <?php if ( function_exists( 'sywat_can_manage_board' ) && sywat_can_manage_board() ): ?>
                                    <button type="button" class="sywat-btn sywat-btn-success sywat-btn-icon-add" data-sywat-action="members-open-add-board">Add Board Member</button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="sywat-table-header-bar">
                            <div class="sywat-table-header-controls sywat-ml-0">
                                <div class="sywat-search-input-group">
                                    <input type="text" id="sywat_board_search_input" data-sywat-action="members-filter-board" placeholder="Search board members..." autocomplete="off">
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" data-sywat-action="members-reset-board-search">Clear</button>
                                </div>
                            </div>
                        </div>

                        <?php if ( empty( $board_members ) || ! is_array( $board_members ) ): ?>
                            <p class="sywat-empty-state-notice">No board members currently assigned. Click <strong>"+ Add Board Member"</strong> to assign positions.</p>
                        <?php else: ?>
                            <div class="sywat-table-responsive">
                                <table class="sywat-table">
                                    <thead>
                                        <tr>
                                            <th class="sywat-col-w-24">Board Member Name</th>
                                            <th class="sywat-col-w-30">Assigned Position(s)</th>
                                            <th class="sywat-col-w-22">Email Address</th>
                                            <th class="sywat-col-center sywat-col-w-12">Phone</th>
                                            <th class="sywat-col-center sywat-col-w-12">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ( $board_members as $bm ): ?>
                                            <?php 
                                                if ( ! $bm instanceof WP_User ) continue;
                                                $bm_disp_name = $has_lf_formatter ? sywat_format_name_last_first( $bm->display_name ) : $bm->display_name;
                                                $bm_phone     = isset( $board_phones[ intval( $bm->ID ) ] ) ? $board_phones[ intval( $bm->ID ) ] : '';
                                                $pos_labels   = function_exists( 'sywat_get_user_board_position_labels' ) ? sywat_get_user_board_position_labels( $bm->ID ) : array();
                                                $pos_search   = implode( ' ', $pos_labels );

                                                // Format system roles sub-text for board members
                                                $bm_roles_list = array();
                                                if ( ! empty( $bm->roles ) ) {
                                                    foreach ( (array) $bm->roles as $r_slug ) {
                                                        $bm_roles_list[] = isset( $wp_role_names[ $r_slug ] ) ? $wp_role_names[ $r_slug ] : ucfirst( str_replace( '_', ' ', $r_slug ) );
                                                    }
                                                }
                                                $bm_roles_blob = implode( ', ', $bm_roles_list );
                                            ?>
                                            <tr class="sywat-board-row" data-search="<?php echo esc_attr( strtolower( $bm_disp_name . ' ' . $bm->display_name . ' ' . $bm->user_login . ' ' . $bm->user_email . ' ' . $pos_search . ' ' . $bm_phone . ' ' . $bm_roles_blob ) ); ?>">
                                                <td>
                                                    <strong><?php echo esc_html( $bm_disp_name ); ?></strong>
                                                    <div class="sywat-meta-subtext">👤 Login: <code><?php echo esc_html( $bm->user_login ); ?></code></div>
                                                    <?php if ( ! empty( $bm_roles_blob ) ): ?>
                                                        <div class="sywat-meta-subtext">👤 Roles: <strong><?php echo esc_html( $bm_roles_blob ); ?></strong></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="sywat-badge-group">
                                                        <?php foreach ( $pos_labels as $p_key => $p_name ): ?>
                                                            <span class="sywat-badge sywat-badge-open">
                                                                🏛️ <?php echo esc_html( $p_name ); ?>
                                                            </span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </td>
                                                <td><a href="mailto:<?php echo esc_attr( $bm->user_email ); ?>" class="sywat-table-link"><?php echo esc_html( $bm->user_email ); ?></a></td>
                                                <td class="sywat-col-center"><?php echo esc_html( ! empty( $bm_phone ) ? $bm_phone : '—' ); ?></td>
                                                <td class="sywat-col-center">
                                                    <div class="sywat-table-actions-vertical">
                                                        <a href="?tab=members&view=edit_member&edit_member_id=<?php echo intval( $bm->ID ); ?>" class="sywat-btn sywat-btn-primary sywat-btn-icon-edit">Edit Profile</a>
                                                        
                                                        <?php if ( function_exists( 'sywat_can_manage_board' ) && sywat_can_manage_board() ): ?>
                                                            <a href="?tab=members&subtab=board&edit_board_id=<?php echo intval( $bm->ID ); ?>" class="sywat-btn sywat-btn-secondary sywat-btn-sm sywat-mt-1">🏛️ Edit Positions</a>
                                                            
                                                            <form method="post" action="?tab=members&subtab=board" class="sywat-table-action-form" data-sywat-action="members-confirm-submit" data-confirm-message="<?php echo esc_attr( 'Are you sure you want to remove "' . $bm->display_name . '" from the Board of Directors?' ); ?>">
                                                                <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                                                                <input type="hidden" name="sywat_action" value="remove_board_member">
                                                                <input type="hidden" name="target_user_id" value="<?php echo intval( $bm->ID ); ?>">
                                                                <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-icon-delete sywat-mt-1">Remove</button>
                                                            </form>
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

                <?php else: ?>
                    <!-- SUB-TAB 1: UNIFIED FLAT MEMBER DIRECTORY TABLE -->
                    <div class="sywat-card no-print">
                        <div class="sywat-card-header-bar">
                            <div>
                                <h2>👥 Member Directory</h2>
                                <div class="sywat-subtitle">Overview of registered TFAA members, contact details, household links, and member status.</div>
                            </div>
                            <div class="sywat-header-inline-controls">
                                <?php if ( $can_import_reset ): ?>
                                    <?php if ( function_exists( 'sywat_render_tfaa_reconcile_modal' ) ): ?>
                                        <a href="?tab=members&subtab=directory&reconcile_tfaa=1" class="sywat-btn sywat-btn-secondary">Match TFAA Member Info</a>
                                    <?php endif; ?>
                                    <button type="button" class="sywat-btn sywat-btn-secondary" data-sywat-action="members-open-import">📥 Import Members</button>
                                    <button type="button" class="sywat-btn sywat-btn-danger" data-sywat-action="members-open-purge">🗑️ Reset Members</button>
                                <?php endif; ?>
                                <button type="button" class="sywat-btn sywat-btn-success sywat-btn-icon-add" data-sywat-action="members-open-add-member">Add Member</button>
                            </div>
                        </div>

                        <?php
                            // Fetch pre-calculated directory statistics engine payload from members-data.php
                            $member_stats = function_exists( 'sywat_get_tfaa_member_statistics' ) 
                                ? sywat_get_tfaa_member_statistics( $all_members ) 
                                : array( 'total' => 0, 'active' => 0, 'expired' => 0, 'primary_count' => 0, 'unassigned_count' => 0 );

                            $stat_total      = isset( $member_stats['total'] ) ? $member_stats['total'] : 0;
                            $stat_active     = isset( $member_stats['active'] ) ? $member_stats['active'] : 0;
                            $stat_expired    = isset( $member_stats['expired'] ) ? $member_stats['expired'] : 0;
                            $stat_primary    = isset( $member_stats['primary_count'] ) ? $member_stats['primary_count'] : 0;
                            $stat_unassigned = isset( $member_stats['unassigned_count'] ) ? $member_stats['unassigned_count'] : 0;
                        ?>

                        <!-- UNIFIED BASELINE CONTROL & STATS TOOLBAR -->
                        <div class="sywat-table-header-bar">
                            <div class="sywat-table-header-left">
                                <div class="sywat-filter-field">
                                    <label for="sywat_member_status_filter">FILTER</label>
                                    <select id="sywat_member_status_filter" data-sywat-action="members-filter-directory" class="sywat-select-filter">
                                        <option value="">-- All Statuses &amp; Types --</option>
                                        <option value="active">🟢 Active Only</option>
                                        <option value="expired">⚪ Expired Only</option>
                                        <option value="head">👑 Heads of Household</option>
                                        <option value="dependent">🏠 Household Dependents</option>
                                        <option value="unassigned">📁 Unassigned Pool</option>
                                    </select>
                                </div>
                                <div class="sywat-stats-inline-pills">
                                    <span class="sywat-inline-pill" title="Total Archers">
                                        👤 <strong><?php echo number_format( $stat_total ); ?></strong> Total Archers
                                    </span>
                                    <span class="sywat-inline-pill sywat-inline-pill-active" title="Active Membership">
                                        🟢 <strong><?php echo number_format( $stat_active ); ?></strong> Active
                                    </span>
                                    <span class="sywat-inline-pill sywat-inline-pill-expired" title="Expired Memberships">
                                        ⚪ <strong><?php echo number_format( $stat_expired ); ?></strong> Expired
                                    </span>
                                    <?php if ( $stat_unassigned > 0 ): ?>
                                        <span class="sywat-inline-pill sywat-inline-pill-expired" title="Unassigned Pool">
                                            📁 <strong><?php echo number_format( $stat_unassigned ); ?></strong> Unassigned
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="sywat-table-header-controls">
                                <div class="sywat-search-input-group">
                                    <input type="text" id="sywat_member_search_input" data-sywat-action="members-filter-directory" placeholder="Search archers..." autocomplete="off">
                                    <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-icon-clear" data-sywat-action="members-reset-member-search">Clear</button>
                                </div>
                            </div>
                        </div>

                        <?php if ( empty( $all_archers ) || ! is_array( $all_archers ) ): ?>
                            <p class="sywat-empty-state-notice">No TFAA archers found in system database.</p>
                        <?php else: ?>
                            <div class="sywat-table-responsive">
                                <table class="sywat-table">
                                    <thead>
                                        <tr>
                                            <th class="sywat-col-w-24">Archer Name &amp; ID</th>
                                            <th class="sywat-col-w-24">Account / Household Type</th>
                                            <th class="sywat-col-w-22">Email Address</th>
                                            <th class="sywat-col-center sywat-col-w-12">Phone</th>
                                            <th class="sywat-col-center sywat-col-w-10">Status</th>
                                            <th class="sywat-col-center sywat-col-w-10">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ( $all_archers as $arch ): ?>
                                            <?php 
                                                $a_type      = isset( $arch['account_type'] ) ? $arch['account_type'] : 'head';
                                                
                                                // Safely fallback if user_id is missing/0 to use system_id or nfaa_number instead
                                                $a_uid       = ! empty( $arch['user_id'] ) && intval( $arch['user_id'] ) > 0 
                                                                ? intval( $arch['user_id'] ) 
                                                                : ( ! empty( $arch['system_id'] ) ? $arch['system_id'] : ( ! empty( $arch['nfaa_number'] ) ? $arch['nfaa_number'] : 0 ) );
                                                                
                                                $a_sys_id    = isset( $arch['system_id'] ) ? $arch['system_id'] : '';
                                                $a_fname     = isset( $arch['first_name'] ) ? $arch['first_name'] : '';
                                                $a_lname     = isset( $arch['last_name'] ) ? $arch['last_name'] : '';
                                                $a_name      = isset( $arch['display_name'] ) ? $arch['display_name'] : trim( $a_fname . ' ' . $a_lname );
                                                $a_disp_name = ! empty( $arch['sort_name'] ) ? $arch['sort_name'] : ( $has_lf_formatter ? sywat_format_name_last_first( $a_name ) : $a_name );
                                                $a_email     = isset( $arch['email'] ) ? $arch['email'] : '';
                                                $a_phone     = isset( $arch['phone'] ) ? $arch['phone'] : '';
                                                $a_nfaa_n    = ! empty( $arch['nfaa_number'] ) ? $arch['nfaa_number'] : 'Unassigned';
                                                $a_nfaa_e    = isset( $arch['nfaa_expiration'] ) ? $arch['nfaa_expiration'] : '';
                                                $a_is_pro    = isset( $arch['is_pro'] ) && $arch['is_pro'] === 'yes';
                                                
                                                // Safely fallback head_user_id
                                                $a_head_id   = ! empty( $arch['head_user_id'] ) && intval( $arch['head_user_id'] ) > 0 
                                                                ? intval( $arch['head_user_id'] ) 
                                                                : $a_uid;
                                                                
                                                $a_head_name = isset( $arch['head_name'] ) ? $arch['head_name'] : '';
                                                $a_head_disp = ( $a_head_name !== '' && $a_head_name !== 'Unassigned Pool' && $has_lf_formatter )
                                                    ? sywat_format_name_last_first( $a_head_name )
                                                    : $a_head_name;

                                                // Status evaluation
                                                $nfaa_info = function_exists( 'sywat_get_member_nfaa_status' ) 
                                                    ? sywat_get_member_nfaa_status( $a_nfaa_e ) 
                                                    : array( 'status' => 'Expired', 'expiration' => '—', 'badge_class' => 'sywat-badge-muted', 'is_active' => false );

                                                $status_key = ( isset( $nfaa_info['is_active'] ) && $nfaa_info['is_active'] ) ? 'active' : 'expired';

                                                // Fetch user role names and board position labels for primary accounts
                                                $role_names_blob = '';
                                                $role_names_list = array();
                                                if ( ! empty( $arch['user_id'] ) && intval( $arch['user_id'] ) > 0 ) {
                                                    $u_obj = ( isset( $arch['wp_user_obj'] ) && $arch['wp_user_obj'] instanceof WP_User ) ? $arch['wp_user_obj'] : null;
                                                    if ( $u_obj && ! empty( $u_obj->roles ) ) {
                                                        foreach ( (array) $u_obj->roles as $r_slug ) {
                                                            $role_names_list[] = isset( $wp_role_names[ $r_slug ] ) ? $wp_role_names[ $r_slug ] : ucfirst( str_replace( '_', ' ', $r_slug ) );
                                                        }
                                                        $role_names_blob = implode( ', ', $role_names_list );
                                                    }

                                                    $a_board_pos = function_exists( 'sywat_get_user_board_position_labels' ) ? sywat_get_user_board_position_labels( intval( $arch['user_id'] ) ) : array();
                                                    if ( ! empty( $a_board_pos ) ) {
                                                        $board_pos_str = '🏛️ ' . implode( ', ', $a_board_pos );
                                                        $role_names_blob = ! empty( $role_names_blob ) ? $role_names_blob . ' | ' . $board_pos_str : $board_pos_str;
                                                    }
                                                }
                                            ?>
                                            <tr class="sywat-member-row" data-status="<?php echo esc_attr( $status_key . ' ' . $a_type ); ?>" data-search="<?php echo esc_attr( strtolower( $a_disp_name . ' ' . $a_name . ' ' . $a_email . ' ' . $a_nfaa_n . ' ' . $a_phone . ' ' . $a_head_disp . ' ' . $a_head_name . ' ' . $role_names_blob ) ); ?>">
                                                <td>
                                                    <strong><?php echo esc_html( $a_disp_name ); ?></strong>
                                                    <?php if ( $a_is_pro ): ?>
                                                        <span class="sywat-badge sywat-badge-pro sywat-ml-1">⭐ Pro</span>
                                                    <?php endif; ?>
                                                    <div class="sywat-meta-subtext">🆔 NFAA ID: <strong><?php echo esc_html( $a_nfaa_n ); ?></strong></div>
                                                    <?php if ( ! empty( $role_names_blob ) ): ?>
                                                        <div class="sywat-meta-subtext">👤 Roles: <strong><?php echo esc_html( $role_names_blob ); ?></strong></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ( $a_type === 'head' ): ?>
                                                        <span class="sywat-badge sywat-badge-open">👑 Head of Household</span>
                                                    <?php elseif ( $a_type === 'dependent' ): ?>
                                                        <span class="sywat-badge sywat-badge-muted">🏠 Household Dependent</span>
                                                        <div class="sywat-meta-subtext">Head: <strong><?php echo esc_html( $a_head_disp ); ?></strong></div>
                                                    <?php else: ?>
                                                        <span class="sywat-badge sywat-badge-unassigned">📁 Unassigned Pool</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ( ! empty( $a_email ) ): ?>
                                                        <a href="mailto:<?php echo esc_attr( $a_email ); ?>" class="sywat-table-link"><?php echo esc_html( $a_email ); ?></a>
                                                    <?php else: ?>
                                                        <span class="sywat-no-data-tag">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="sywat-col-center"><?php echo esc_html( ! empty( $a_phone ) ? $a_phone : '—' ); ?></td>
                                                <td class="sywat-col-center">
                                                    <span class="sywat-badge <?php echo esc_attr( isset( $nfaa_info['badge_class'] ) ? $nfaa_info['badge_class'] : 'sywat-badge-muted' ); ?>">
                                                        <?php echo ( isset( $nfaa_info['is_active'] ) && $nfaa_info['is_active'] ) ? '🟢 Active' : '⚪ Expired'; ?>
                                                    </span>
                                                    <?php if ( ! empty( $nfaa_info['expiration'] ) && $nfaa_info['expiration'] !== '—' ): ?>
                                                        <div class="sywat-meta-subtext">Exp: <?php echo esc_html( $nfaa_info['expiration'] ); ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="sywat-col-center">
                                                    <div class="sywat-table-actions-vertical">
                                                        <?php if ( $a_type === 'head' ): ?>
                                                            <a href="?tab=members&view=edit_member&edit_member_id=<?php echo esc_attr( $a_uid ); ?>" class="sywat-btn sywat-btn-primary sywat-btn-icon-edit">View Household</a>
                                                            <?php if ( $can_assign_roles && (string) get_current_user_id() !== (string) $a_uid ): ?>
                                                                <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm sywat-mt-1" data-sywat-action="members-open-transfer" data-user-id="<?php echo is_numeric( $a_uid ) ? intval( $a_uid ) : 0; ?>" data-member-name="<?php echo esc_attr( $a_name ); ?>">🔄 Change Household</button>
                                                            <?php endif; ?>
                                                        <?php elseif ( $a_type === 'dependent' ): ?>
                                                            <a href="?tab=members&view=edit_member&edit_member_id=<?php echo esc_attr( $a_head_id ); ?>" class="sywat-btn sywat-btn-primary sywat-btn-icon-edit">View Household</a>
                                                            <?php if ( $can_assign_roles ): ?>
                                                                <button type="button" class="sywat-btn sywat-btn-secondary sywat-btn-sm sywat-mt-1" data-sywat-action="members-open-transfer" data-user-id="0" data-member-name="<?php echo esc_attr( $a_name ); ?>" data-system-id="<?php echo esc_attr( $a_sys_id ); ?>">🔄 Change Household</button>
                                                            <?php endif; ?>
                                                        <?php else: ?>
                                                            <?php if ( $can_assign_roles ): ?>
                                                                <button type="button" class="sywat-btn sywat-btn-primary sywat-btn-sm sywat-mt-1" data-sywat-action="members-open-transfer" data-user-id="0" data-member-name="<?php echo esc_attr( $a_name ); ?>" data-system-id="<?php echo esc_attr( $a_sys_id ); ?>">🔗 Link Household</button>
                                                            <?php endif; ?>
                                                        <?php endif; ?>

                                                        <?php if ( $a_type === 'head' && (string) get_current_user_id() !== (string) $a_uid ): ?>
                                                            <form method="post" action="?tab=members&subtab=directory" class="sywat-table-action-form" data-sywat-action="members-confirm-submit" data-confirm-message="<?php echo esc_attr( 'Are you sure you want to permanently delete member "' . $a_name . '"? This action cannot be undone.' ); ?>">
                                                                <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                                                                <input type="hidden" name="sywat_action" value="delete_member">
                                                                <input type="hidden" name="target_user_id" value="<?php echo esc_attr( $a_uid ); ?>">
                                                                <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-icon-delete">Delete</button>
                                                            </form>
                                                        <?php elseif ( $a_type === 'dependent' ): ?>
                                                            <form method="post" action="?tab=members&subtab=directory" class="sywat-table-action-form" data-sywat-action="members-confirm-submit" data-confirm-message="<?php echo esc_attr( 'Are you sure you want to permanently delete dependent "' . $a_name . '"? This action cannot be undone.' ); ?>">
                                                                <?php wp_nonce_field( 'sywat_desk_action', 'sywat_nonce' ); ?>
                                                                <input type="hidden" name="sywat_action" value="delete_member">
                                                                <input type="hidden" name="primary_user_id" value="<?php echo esc_attr( $a_head_id ); ?>">
                                                                <input type="hidden" name="target_system_id" value="<?php echo esc_attr( $a_sys_id ); ?>">
                                                                <button type="submit" class="sywat-btn sywat-btn-danger sywat-btn-icon-delete">Delete</button>
                                                            </form>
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
                <?php endif; ?>
            <?php endif; ?>

            <?php 
            // Render Modals & Client JavaScript Overlays
            if ( function_exists( 'sywat_members_render_modals' ) ) {
                sywat_members_render_modals( array(
                    'all_members'         => $all_members,
                    'all_archers'         => $all_archers,
                    'all_board_positions' => $all_board_positions,
                    'edit_user_obj'       => $edit_user_obj,
                    'edit_dep_subprofile' => $edit_dep_subprofile,
                    'edit_board_user_obj' => $edit_board_user_obj,
                    'excluded_roles'      => $excluded_roles,
                ) );
            }
            ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
