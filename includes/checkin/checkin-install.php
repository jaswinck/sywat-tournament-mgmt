<?php
/**
 * Sub-Module: Check-In Desk Install & Legacy Migrations
 * Path: includes/checkin/checkin-install.php
 * Description: Isolates one-time legacy wp_options registration key migrations (sywat_desk_run_migrations) out of the pure Check-In Desk data layer. Gated behind an autoloaded completion flag (sywat_desk_migrations_v1_done) so wp_options is never scanned on routine desk page loads.
 * Compliance: Pure install/migration layer — zero HTML echo, zero POST mutations, autoload = false on migrated registration records, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Runs one-time legacy database migrations for registration option keys.
 * Gated behind an autoloaded completion flag so wp_options is not scanned on every page load.
 *
 * @return void
 */
if ( ! function_exists( 'sywat_desk_run_migrations' ) ) {
    function sywat_desk_run_migrations() {
        if ( get_option( 'sywat_desk_migrations_v1_done' ) === '1' ) {
            return;
        }

        global $wpdb;

        $legacy_data = get_option( 'sywat_registrations' );
        if ( is_array( $legacy_data ) && ! empty( $legacy_data ) ) {
            foreach ( $legacy_data as $reg ) {
                if ( isset( $reg['id'] ) && isset( $reg['tournament'] ) ) {
                    $t_slug = sanitize_title( $reg['tournament'] );
                    update_option( 'sywat_t_' . $t_slug . '_' . $reg['id'], $reg, false );
                }
            }
            delete_option( 'sywat_registrations' );
            delete_option( 'sywat_reg_index' );
        }

        $old_regs = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'sywat_reg_%'" );
        if ( ! empty( $old_regs ) ) {
            foreach ( $old_regs as $row ) {
                $reg_data = maybe_unserialize( $row->option_value );
                if ( is_array( $reg_data ) && isset( $reg_data['tournament'] ) && isset( $reg_data['id'] ) ) {
                    $t_slug = sanitize_title( $reg_data['tournament'] );
                    update_option( 'sywat_t_' . $t_slug . '_' . $reg_data['id'], $reg_data, false );
                }
                delete_option( $row->option_name );
            }
        }

        update_option( 'sywat_desk_migrations_v1_done', '1', true );
    }
}
