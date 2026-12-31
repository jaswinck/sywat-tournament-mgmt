<?php
/**
 * Plugin Name: SYWAT Archery Manager
 * Plugin URI:  https://ccrstaffshooters.com
 * Description: Unified portal for tournament management, check-in desk, score entry, season tracking, and historical results lookup.
 * Version:     7.9.4
 * Author:      SYWAT Archery
 * Text Domain: sywat-archery
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

// Define Plugin Constants
define( 'SYWAT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SYWAT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SYWAT_PLUGIN_VERSION', '7.9.4' );

// Toggleable Historical TFAA Importer Module (set to false once historical migration is complete)
if ( ! defined( 'SYWAT_ENABLE_HISTORY_IMPORTER' ) ) {
    define( 'SYWAT_ENABLE_HISTORY_IMPORTER', true );
}

// Load Central Roles & Permissions Management Sub-Module First
require_once SYWAT_PLUGIN_DIR . 'includes/core/class-sywat-permissions.php';

// Trigger automatic role registration and InnoDB registration store provisioning upon plugin activation
register_activation_hook( __FILE__, 'sywat_archery_activate' );
/**
 * Provision custom roles and the InnoDB registration store on plugin activation.
 *
 * @return void
 */
function sywat_archery_activate() {
    if ( function_exists( 'sywat_register_custom_roles' ) ) {
        sywat_register_custom_roles();
    }
    if ( function_exists( 'sywat_reg_store_activate' ) ) {
        sywat_reg_store_activate();
    }
}

// Front-end integration layer: page detection, conditional asset loading,
// cache exclusion, optimizer opt-outs, builder placeholders, display settings.
// Assets now load only on pages that contain a SYWAT shortcode (never in wp-admin
// or page-builder editors). jQuery is not required by any plugin script.
require_once SYWAT_PLUGIN_DIR . 'includes/core/class-sywat-frontend.php';

// Load Atomic InnoDB Registration & Live-Ops Store Sub-Module
if ( file_exists( SYWAT_PLUGIN_DIR . 'includes/reg-store/class-sywat-reg-store.php' ) ) {
    require_once SYWAT_PLUGIN_DIR . 'includes/reg-store/class-sywat-reg-store.php';
}

// Load Roles & Permissions Manager UI Sub-Module ([sywat_manage_roles])
if ( file_exists( SYWAT_PLUGIN_DIR . 'includes/roles/class-sywat-roles.php' ) ) {
    require_once SYWAT_PLUGIN_DIR . 'includes/roles/class-sywat-roles.php';
}

// Load Shared Core Engines & Utilities
require_once SYWAT_PLUGIN_DIR . 'includes/shooting-styles/class-sywat-shooting-styles.php'; // Shooting Styles & Divisions Configuration Engine ([sywat_shooting_styles])
if ( file_exists( SYWAT_PLUGIN_DIR . 'includes/pricing/class-sywat-pricing.php' ) ) {
    require_once SYWAT_PLUGIN_DIR . 'includes/pricing/class-sywat-pricing.php';               // Dynamic Pricing, Round Formats & Promoter Engine ([sywat_pricing])
}
require_once SYWAT_PLUGIN_DIR . 'includes/common/sywat-archer-identity-data.php';           // Unified Archer Identity Cache Reader
require_once SYWAT_PLUGIN_DIR . 'includes/common/sywat-archer-identity-helpers.php';        // Unified Archer Identity & Historical Profile Resolution Engine
require_once SYWAT_PLUGIN_DIR . 'includes/common/sywat-spreadsheet-helpers.php';            // Native .xlsx Template Builder & Spreadsheet Parser Helpers
require_once SYWAT_PLUGIN_DIR . 'includes/common/sywat-tfaa-sync.php';

// Load TFAA Authentication Engine Sub-Modules
require_once SYWAT_PLUGIN_DIR . 'includes/auth/sywat-auth-actions.php';
require_once SYWAT_PLUGIN_DIR . 'includes/auth/sywat-auth-views.php';

// Load Core Tournament, Member & Multi-Shop Modules
require_once SYWAT_PLUGIN_DIR . 'includes/tournaments/class-sywat-tournament-config.php'; // Tournament Config, Seasons & Volunteer Hub
require_once SYWAT_PLUGIN_DIR . 'includes/members/class-sywat-members.php';               // Member Management Sub-System ([sywat_members])
require_once SYWAT_PLUGIN_DIR . 'includes/registration/class-sywat-registration.php';      // Intake & Phone Registration Engine
require_once SYWAT_PLUGIN_DIR . 'includes/roster/class-sywat-roster.php';                  // Roster Administration & Line Purging Engine
require_once SYWAT_PLUGIN_DIR . 'includes/waitlist/class-sywat-waitlist.php';              // Waitlist Queue Management & Family Cap Reconciliation Engine
require_once SYWAT_PLUGIN_DIR . 'includes/accounting/class-sywat-accounting.php';          // Financial Split Calculations & Invoicing
require_once SYWAT_PLUGIN_DIR . 'includes/shops/class-sywat-shops.php';                     // Multi-Tenant Shop Management Engine

// Load Front-End Operations Apps
require_once SYWAT_PLUGIN_DIR . 'includes/checkin/class-sywat-checkin.php';      // Check-In Desk App ([sywat_desk])
require_once SYWAT_PLUGIN_DIR . 'includes/scores/class-sywat-scores.php';         // Batch Score Entry App ([sywat_scores])
require_once SYWAT_PLUGIN_DIR . 'includes/schedule/class-sywat-schedule.php';    // Public Season Schedule ([sywat_schedule])
require_once SYWAT_PLUGIN_DIR . 'includes/results/class-sywat-results.php';      // Public Standings & Results ([sywat_results])

// Load Toggleable Historical TFAA Importer Sub-Module ([sywat_history_import])
if ( defined( 'SYWAT_ENABLE_HISTORY_IMPORTER' ) && SYWAT_ENABLE_HISTORY_IMPORTER ) {
    if ( file_exists( SYWAT_PLUGIN_DIR . 'includes/history/class-sywat-history-importer.php' ) ) {
        require_once SYWAT_PLUGIN_DIR . 'includes/history/class-sywat-history-importer.php';
    }
}
