<?php
/**
 * Module: Financial Accounting & Invoice Engine (Controller Loader Shell)
 * Path: includes/accounting/class-sywat-accounting.php
 * Description: Pure controller loader shell for the Financial Accounting & Invoice Engine. Loads separated accounting sub-module layers in strict dependency order (Data -> Helpers -> Views) for Host vs. TFAA 50/50 fee split math, dynamic pricing/round profile fee classes, household family cap calculations, Base64 Zelle QR rendering, and printable invoice/roster modals.
 * Compliance: Pure controller loader shell — zero HTML output at include time, zero direct $wpdb queries, zero get_option()/update_option(), zero inline styles, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 7.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Load Accounting Sub-Modules in Strict Dependency Order (Data -> Helpers -> Views)
require_once __DIR__ . '/accounting-data.php';
require_once __DIR__ . '/accounting-helpers.php';
require_once __DIR__ . '/accounting-views.php';
