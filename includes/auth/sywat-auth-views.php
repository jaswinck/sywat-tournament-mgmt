<?php
/**
 * Sub-Module: TFAA Authentication Views & Shortcode Renderer
 * Path: includes/auth/sywat-auth-views.php
 * Description: Renders master navigation header for logged-in and public users with responsive mobile hamburger drawer & accessible dropdown toggles driven by the Roles & Permissions menu visibility matrix (including Tournaments, Administration with Roles & Permissions, Shops & Clubs, and Head of Household user profile dropdown), custom front-end login screens, lost password forms, and sign-in shortcodes.
 * Compliance: Zero output at include time, zero inline style attributes, zero inline event handlers, omitted closing PHP tag. Layout styling driven strictly by centralized CSS utility classes.
 * Author: SYWAT / TFAA Archery
 * Version: 6.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Render Master App Navigation Bar for Logged-In & Public Users.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_render_auth_header' ) ) {
    function sywat_render_auth_header() {
        if ( is_admin() ) {
            return;
        }

        $is_logged_in = is_user_logged_in();
        $current_user = $is_logged_in ? wp_get_current_user() : null;
        $user_id      = $is_logged_in ? $current_user->ID : 0;

        $has_menu_engine = function_exists( 'sywat_user_can_see_menu' );
        $is_admin        = $is_logged_in && current_user_can( 'administrator' );
        $user_shop_id    = $is_logged_in && function_exists( 'sywat_get_current_user_shop_id' ) ? sywat_get_current_user_shop_id() : '';

        // Legacy capability fallbacks if permissions engine is unavailable
        $can_manage_tournaments = $is_logged_in && function_exists( 'sywat_can_manage_tournaments' ) && sywat_can_manage_tournaments( $user_id );
        $can_access_desk        = $is_logged_in && function_exists( 'sywat_can_access_desk' ) && sywat_can_access_desk( $user_id );
        $can_edit_scores        = $is_logged_in && function_exists( 'sywat_can_edit_scores' ) && sywat_can_edit_scores( $user_id );
        $can_manage_seasons     = $is_logged_in && function_exists( 'sywat_can_manage_seasons' ) && sywat_can_manage_seasons( $user_id );
        $can_manage_shops       = $is_logged_in && function_exists( 'sywat_can_manage_shops' ) && sywat_can_manage_shops( $user_id );
        $can_manage_roles       = $is_logged_in && function_exists( 'sywat_can_manage_roles' ) && sywat_can_manage_roles( $user_id );

        // 1. Tournaments Dropdown Visibility
        $show_tourn_schedule = ! $is_logged_in || ( $has_menu_engine ? sywat_user_can_see_menu( 'tourn_schedule', $user_id ) : true );
        $show_tourn_results  = ! $is_logged_in || ( $has_menu_engine ? sywat_user_can_see_menu( 'tourn_results', $user_id ) : true );
        $show_tourn_portal   = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'tourn_portal', $user_id ) : $can_manage_tournaments );
        $show_tourn_desk     = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'tourn_desk', $user_id ) : ( ! $can_manage_tournaments && $can_access_desk ) );
        $show_tourn_scores   = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'tourn_scores', $user_id ) : ( ! $can_manage_tournaments && ! $can_access_desk && $can_edit_scores ) );
        $show_tourn_dropdown = ( $show_tourn_schedule || $show_tourn_results || $show_tourn_portal || $show_tourn_desk || $show_tourn_scores );

        // 2. Administration Dropdown Visibility
        $show_admin_members = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'admin_members', $user_id ) : $can_manage_seasons );
        $show_admin_styles  = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'admin_shooting_styles', $user_id ) : $can_manage_seasons );
        $show_admin_pricing = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'admin_pricing', $user_id ) : $can_manage_seasons );
        $show_admin_history = $is_logged_in
            && defined( 'SYWAT_ENABLE_HISTORY_IMPORTER' ) && SYWAT_ENABLE_HISTORY_IMPORTER
            && ( $has_menu_engine ? sywat_user_can_see_menu( 'admin_history_import', $user_id ) : $can_manage_seasons );
        $show_admin_roles   = $is_logged_in && ( $has_menu_engine ? sywat_user_can_see_menu( 'admin_roles', $user_id ) : $can_manage_roles );
        $show_admin_dropdown = ( $show_admin_members || $show_admin_styles || $show_admin_pricing || $show_admin_history || $show_admin_roles );

        // 3. Shops & Clubs Navigation Visibility
        $show_shops_my_profile = $is_logged_in && ! $is_admin && ! empty( $user_shop_id )
            && ( $has_menu_engine ? sywat_user_can_see_menu( 'shops_my_profile', $user_id ) : $can_manage_shops );
        $show_shops_manage_all = $is_logged_in
            && ( $has_menu_engine ? sywat_user_can_see_menu( 'shops_manage_all', $user_id ) : $can_manage_seasons );
        $show_shops_public     = ! $is_logged_in || ( $has_menu_engine ? sywat_user_can_see_menu( 'shops_public_directory', $user_id ) : true );
        $show_shops_dropdown   = ( $show_shops_my_profile || $show_shops_manage_all );

        $logo_url = defined( 'SYWAT_PLUGIN_URL' ) ? SYWAT_PLUGIN_URL . 'assets/images/logo.png' : '';
        ?>
        <div class="sywat-auth-bar">
            <div class="sywat-auth-bar-inner">

                <!-- Left: Brand Logo & Title -->
                <div class="sywat-auth-brand-wrapper">
                    <?php if ( ! empty( $logo_url ) ) : ?>
                        <img src="<?php echo esc_url( $logo_url ); ?>" alt="TFAA Logo" class="sywat-auth-logo sywat-auth-logo-sm">
                    <?php endif; ?>

                    <span class="sywat-auth-brand-title">
                        TFAA Archery
                    </span>
                </div>

                <!-- Mobile Drawer Toggle Button (Visible <= 768px) -->
                <button type="button" class="sywat-auth-menu-toggle" data-sywat-action="toggle-auth-drawer" aria-expanded="false" aria-controls="sywat_auth_drawer" aria-label="Toggle navigation menu">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="3" y1="6" x2="21" y2="6"></line>
                        <line x1="3" y1="12" x2="21" y2="12"></line>
                        <line x1="3" y1="18" x2="21" y2="18"></line>
                    </svg>
                </button>

                <!-- Collapsible Navigation & Account Drawer -->
                <div class="sywat-auth-drawer" id="sywat_auth_drawer">

                    <!-- Center: Primary App Navigation Links -->
                    <nav class="sywat-auth-nav-track" aria-label="Primary Navigation">

                        <!-- 1. Tournaments & Schedule Dropdown (Public & Staff) -->
                        <?php if ( $show_tourn_dropdown ) : ?>
                            <div class="sywat-auth-dropdown">
                                <button type="button" class="sywat-auth-nav-link sywat-auth-dropdown-toggle" data-sywat-action="toggle-auth-dropdown" aria-expanded="false">
                                    🎯 Tournaments <span class="sywat-dropdown-caret" aria-hidden="true">▼</span>
                                </button>
                                <div class="sywat-auth-dropdown-menu">
                                    <?php if ( $show_tourn_schedule ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'schedule' ) ); ?>">
                                            📅 Season Schedule
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_tourn_results ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'results' ) ); ?>">
                                            🏆 Results &amp; Standings
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_tourn_portal ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'manage_tournaments' ) ); ?>">
                                            🎯 Tournament Portal
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_tourn_desk ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'desk' ) ); ?>">
                                            📋 Check-In &amp; Scores
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_tourn_scores ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'enter_scores' ) ); ?>">
                                            ✏️ Enter Scores
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- 2. Administrative Dropdown (Auto-hides if role has zero visible admin items) -->
                        <?php if ( $show_admin_dropdown ) : ?>
                            <div class="sywat-auth-dropdown">
                                <button type="button" class="sywat-auth-nav-link sywat-auth-dropdown-toggle" data-sywat-action="toggle-auth-dropdown" aria-expanded="false">
                                    ⚙️ Administration <span class="sywat-dropdown-caret" aria-hidden="true">▼</span>
                                </button>
                                <div class="sywat-auth-dropdown-menu">
                                    <?php if ( $show_admin_members ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'member_directory' ) ); ?>">
                                            👥 Member Directory
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_admin_styles ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'shooting_styles' ) ); ?>">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <circle cx="12" cy="12" r="10"></circle>
                                                <circle cx="12" cy="12" r="6"></circle>
                                                <circle cx="12" cy="12" r="2"></circle>
                                            </svg>
                                            Shooting Styles &amp; Rules
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_admin_pricing ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'pricing' ) ); ?>">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <line x1="12" y1="1" x2="12" y2="23"></line>
                                                <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
                                            </svg>
                                            Pricing &amp; Round Formats
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_admin_history ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'history_import' ) ); ?>">
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                                <polyline points="7 10 12 15 17 10"></polyline>
                                                <line x1="12" y1="15" x2="12" y2="3"></line>
                                            </svg>
                                            Import TFAA History
                                        </a>
                                    <?php endif; ?>
                                    <?php if ( $show_admin_roles ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'manage_roles' ) ); ?>">
                                            🛡️ Roles &amp; Permissions
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- 3. Shops & Clubs Navigation Item -->
                        <?php if ( $show_shops_dropdown ) : ?>
                            <div class="sywat-auth-dropdown">
                                <button type="button" class="sywat-auth-nav-link sywat-auth-dropdown-toggle" data-sywat-action="toggle-auth-dropdown" aria-expanded="false">
                                    🎯 Shops &amp; Clubs <span class="sywat-dropdown-caret" aria-hidden="true">▼</span>
                                </button>
                                <div class="sywat-auth-dropdown-menu">
                                    <?php if ( $show_shops_my_profile ) : ?>
                                        <a href="<?php echo esc_url( add_query_arg( 'edit_shop', rawurlencode( $user_shop_id ), sywat_page_url( 'manage_shops' ) ) ); ?>">
                                            🎯 My Shop / Club Profile
                                        </a>
                                    <?php endif; ?>

                                    <?php if ( $show_shops_manage_all ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'manage_shops' ) ); ?>">
                                            ⚙️ Shops &amp; Clubs Management
                                        </a>
                                    <?php endif; ?>

                                    <?php if ( $show_shops_public ) : ?>
                                        <a href="<?php echo esc_url( sywat_page_url( 'shops_public' ) ); ?>">
                                            🌐 View Public Directory
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php elseif ( $show_shops_public ) : ?>
                            <a href="<?php echo esc_url( sywat_page_url( 'shops_public' ) ); ?>" class="sywat-auth-nav-link">
                                🎯 Shops &amp; Clubs
                            </a>
                        <?php endif; ?>
                    </nav>

                    <!-- Right: Account Profile Dropdown or Sign In Link -->
                    <div class="sywat-auth-user-controls">
                        <?php if ( $is_logged_in ) : ?>
                            <div class="sywat-auth-dropdown">
                                <button type="button" class="sywat-auth-nav-link sywat-auth-dropdown-toggle" data-sywat-action="toggle-auth-dropdown" aria-expanded="false">
                                    👤 <strong><?php echo esc_html( $current_user->display_name ); ?></strong> <span class="sywat-dropdown-caret" aria-hidden="true">▼</span>
                                </button>
                                <div class="sywat-auth-dropdown-menu">
                                    <a href="<?php echo esc_url( add_query_arg( array( 'tab' => 'members', 'subtab' => 'profile' ), sywat_page_url( 'member_directory' ) ) ); ?>">
                                        👤 My Profile &amp; Household
                                    </a>
                                </div>
                            </div>

                            <a href="<?php echo esc_url( wp_logout_url( sywat_page_url( 'login' ) ) ); ?>" class="sywat-btn sywat-btn-danger">
                                🚪 Log Out
                            </a>
                        <?php else : ?>
                            <a href="<?php echo esc_url( sywat_page_url( 'login' ) ); ?>" class="sywat-btn sywat-btn-primary">
                                🔑 Login
                            </a>
                        <?php endif; ?>
                    </div>

                </div><!-- .sywat-auth-drawer -->

            </div><!-- .sywat-auth-bar-inner -->
        </div><!-- .sywat-auth-bar -->
        <?php
    }
}
add_action( 'wp_body_open', 'sywat_render_auth_header', 5 );

/**
 * Render Custom TFAA Front-End Auth Screen (Sign In, Lost Password, & Set New Password).
 *
 * @return void
 */
if ( ! function_exists( 'sywat_render_login_screen' ) ) {
    function sywat_render_login_screen() {
        $auth_error   = ! empty( $GLOBALS['sywat_auth_error'] ) ? $GLOBALS['sywat_auth_error'] : '';
        $auth_message = ! empty( $GLOBALS['sywat_auth_message'] ) ? $GLOBALS['sywat_auth_message'] : '';

        $action      = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : 'login';
        $rp_key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
        $rp_login    = isset( $_GET['login'] ) ? sanitize_text_field( wp_unslash( $_GET['login'] ) ) : '';

        // Leave empty unless explicitly supplied so sywat_get_post_login_redirect_url() applies role-based routing
        $redirect_to = ! empty( $_REQUEST['redirect_to'] )
            ? wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ), '' )
            : '';

        if ( ! empty( $rp_key ) && ! empty( $rp_login ) ) {
            $action = 'rp';
        }

        $current_url   = remove_query_arg( array( 'action', 'key', 'login' ) );
        $lost_pass_url = add_query_arg( 'action', 'lost_password', $current_url );
        $logo_url      = defined( 'SYWAT_PLUGIN_URL' ) ? SYWAT_PLUGIN_URL . 'assets/images/logo.png' : '';
        ?>
        <div class="sywat-login-card">

            <!-- Card Header -->
            <div class="sywat-login-card-header">
                <?php if ( ! empty( $logo_url ) ) : ?>
                    <img src="<?php echo esc_url( $logo_url ); ?>" alt="TFAA Logo" class="sywat-login-logo">
                <?php endif; ?>
                <h3 class="sywat-login-title">Texas Field Archery Association</h3>
            </div>

            <!-- Card Body -->
            <div class="sywat-login-card-body">

                <?php if ( ! empty( $auth_error ) ) : ?>
                    <div class="sywat-alert sywat-alert-danger">
                        ⚠️ <?php echo esc_html( $auth_error ); ?>
                    </div>
                <?php endif; ?>

                <?php if ( ! empty( $auth_message ) ) : ?>
                    <div class="sywat-alert sywat-alert-success">
                        ✅ <?php echo esc_html( $auth_message ); ?>
                    </div>
                <?php endif; ?>

                <?php if ( $action === 'lost_password' ) : ?>
                    <!-- STATE 2: REQUEST PASSWORD RESET -->
                    <p class="sywat-login-instructions">
                        Enter your username or email address below. You will receive an email with instructions to reset your password.
                    </p>

                    <form method="post" id="sywat_lost_password_form">
                        <?php wp_nonce_field( 'sywat_auth_action', 'sywat_auth_nonce' ); ?>
                        <input type="hidden" name="sywat_auth_action" value="lost_password">

                        <div class="sywat-field-group sywat-auth-field-group">
                            <label>Username or Email Address</label>
                            <input type="text" name="sywat_user_login" required class="sywat-w-100">
                        </div>

                        <button type="submit" class="sywat-btn sywat-btn-primary sywat-w-100">
                            Send Reset Link
                        </button>
                    </form>

                    <div class="sywat-login-footer">
                        <a href="<?php echo esc_url( $current_url ); ?>" class="sywat-login-footer-link">
                            ← Back to Sign In
                        </a>
                    </div>

                <?php elseif ( $action === 'rp' ) : ?>
                    <!-- STATE 3: SET NEW PASSWORD -->
                    <p class="sywat-login-instructions">
                        Please enter your new password below.
                    </p>

                    <form method="post" id="sywat_reset_password_form">
                        <?php wp_nonce_field( 'sywat_auth_action', 'sywat_auth_nonce' ); ?>
                        <input type="hidden" name="sywat_auth_action" value="reset_password">
                        <input type="hidden" name="rp_key" value="<?php echo esc_attr( $rp_key ); ?>">
                        <input type="hidden" name="rp_login" value="<?php echo esc_attr( $rp_login ); ?>">

                        <div class="sywat-field-group sywat-auth-field-group">
                            <label>New Password</label>
                            <input type="password" name="pass1" required autocomplete="new-password" class="sywat-w-100">
                        </div>

                        <div class="sywat-field-group sywat-auth-field-group">
                            <label>Confirm New Password</label>
                            <input type="password" name="pass2" required autocomplete="new-password" class="sywat-w-100">
                        </div>

                        <button type="submit" class="sywat-btn sywat-btn-primary sywat-w-100">
                            Save New Password
                        </button>
                    </form>

                    <div class="sywat-login-footer">
                        <a href="<?php echo esc_url( $current_url ); ?>" class="sywat-login-footer-link">
                            ← Back to Sign In
                        </a>
                    </div>

                <?php else : ?>
                    <!-- STATE 1: STANDARD SIGN IN -->
                    <form method="post" id="sywat_plugin_login_form">
                        <?php wp_nonce_field( 'sywat_auth_action', 'sywat_auth_nonce' ); ?>
                        <input type="hidden" name="sywat_auth_action" value="login">
                        <?php if ( $redirect_to !== '' ) : ?>
                            <input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect_to ); ?>">
                        <?php endif; ?>

                        <div class="sywat-field-group sywat-auth-field-group">
                            <label>Username or Email Address</label>
                            <input type="text" name="sywat_user_login" required autocomplete="username" class="sywat-w-100">
                        </div>

                        <div class="sywat-field-group sywat-auth-field-group">
                            <label>Password</label>
                            <input type="password" name="sywat_user_pass" required autocomplete="current-password" class="sywat-w-100">
                        </div>

                        <div class="sywat-login-remember-row">
                            <label class="sywat-checkbox-label">
                                <input type="checkbox" name="sywat_rememberme" value="1" checked class="sywat-m-0"> Remember Me
                            </label>
                        </div>

                        <button type="submit" class="sywat-btn sywat-btn-primary sywat-w-100">
                            Sign In
                        </button>
                    </form>

                    <div class="sywat-login-footer">
                        <a href="<?php echo esc_url( $lost_pass_url ); ?>" class="sywat-login-footer-link">
                            Forgot Password?
                        </a>
                    </div>
                <?php endif; ?>

            </div>
        </div>
        <?php
    }
}

/**
 * Shortcode Handler: [sywat_login]
 *
 * @return string Rendered HTML buffer output.
 */
if ( ! function_exists( 'sywat_render_login_shortcode' ) ) {
    function sywat_render_login_shortcode() {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();

        ob_start();
        echo '<div class="sywat-app">';

        if ( is_user_logged_in() ) {
            $user = wp_get_current_user();
            ?>
            <div class="sywat-card sywat-card-welcome-box">
                <div class="sywat-icon-welcome">🎯</div>
                <h3 class="sywat-welcome-title">Welcome, <?php echo esc_html( $user->display_name ); ?>!</h3>
                <p class="sywat-welcome-text">You are currently signed in to the Texas Field Archery Association portal.</p>
            </div>
            <?php
        } else {
            sywat_render_login_screen();
        }

        echo '</div>';
        return ob_get_clean();
    }
    add_shortcode( 'sywat_login', 'sywat_render_login_shortcode' );
}
