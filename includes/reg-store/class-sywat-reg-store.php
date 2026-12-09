<?php
/**
 * Sub-Module: Atomic Registration Store — Controller Shell & Entry Point
 * Path: includes/reg-store/class-sywat-reg-store.php
 * Description: Controller shell for the {$wpdb->prefix}sywat_registrations InnoDB sub-module. Defines SYWAT_REG_STORE_SCHEMA_VERSION (1.1.0), loads the pure helper and runtime data layers, lazy-loads reg-store-install.php strictly on activation or pending schema/backfill setup (provisioning idx_reg_id on existing installs seamlessly), and registers a zero-overhead pre_option read bridge so legacy readers of sywat_registrations_{slug} and sywat_scores_{slug} receive live InnoDB records for operational tournaments without full-blob re-serialization while historical archives fall through untouched.
 * Compliance: Pure controller shell — zero HTML/CSS/JS output, zero raw $wpdb queries, zero update_option() calls, zero loops, zero output at file-include time, omitted closing PHP tag.
 * Author: SYWAT Archery
 * Version: 1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'SYWAT_REG_STORE_SCHEMA_VERSION' ) ) {
    define( 'SYWAT_REG_STORE_SCHEMA_VERSION', '1.1.0' );
}

require_once __DIR__ . '/reg-store-helpers.php';
require_once __DIR__ . '/reg-store-data.php';

if ( ! class_exists( 'SYWAT_Reg_Store' ) ) {
    /**
     * Controller for the Atomic Registration Store sub-module.
     */
    class SYWAT_Reg_Store {

        /**
         * Register lifecycle and backward-compatible option read-bridge hooks.
         *
         * @return void
         */
        public static function init() {
            add_action( 'init', array( __CLASS__, 'maybe_boot' ), 5 );
            add_filter( 'pre_option', array( __CLASS__, 'filter_pre_option_tournament_maps' ), 10, 2 );
        }

        /**
         * Plugin activation entry point: lazy-load the install layer, provision the InnoDB table,
         * and run the one-time active-tournament backfill when not yet completed.
         *
         * @return bool True on successful schema provisioning, false otherwise.
         */
        public static function activate() {
            $install_file = __DIR__ . '/reg-store-install.php';
            if ( file_exists( $install_file ) ) {
                require_once $install_file;
            }

            if ( ! function_exists( 'sywat_reg_store_install_schema' ) || ! sywat_reg_store_install_schema() ) {
                return false;
            }

            if ( get_option( 'sywat_reg_store_backfill_v1_done', '' ) !== '1' && function_exists( 'sywat_reg_store_backfill_active_tournaments' ) ) {
                sywat_reg_store_backfill_active_tournaments();
            }

            return true;
        }

        /**
         * Lightweight init hook ensuring first-run or schema-version upgrade initialization completes cleanly
         * while incurring zero SQL queries on normal weekend requests once flags are set.
         *
         * @return void
         */
        public static function maybe_boot() {
            if ( function_exists( 'sywat_reg_store_ensure_ready' ) ) {
                sywat_reg_store_ensure_ready();
            }
        }

        /**
         * Determine in O(1) time whether a tournament slug belongs to an active (non-historical)
         * operational tournament managed by the InnoDB registration store.
         *
         * @param string $t_slug Sanitized tournament slug.
         * @return bool          True if operational tournament, false if historical archive or unknown.
         */
        public static function is_operational_tournament_slug( $t_slug ) {
            if ( $t_slug === '' || ! function_exists( 'sywat_reg_store_get_tournament_index_cached' ) ) {
                return false;
            }

            $index = sywat_reg_store_get_tournament_index_cached();
            if ( empty( $index['by_slug'] ) || ! isset( $index['by_slug'][ $t_slug ] ) ) {
                return false;
            }

            return empty( $index['by_slug'][ $t_slug ]['is_historical'] );
        }

        /**
         * Backward-compatible pre_option read bridge for sywat_registrations_{slug} and sywat_scores_{slug}.
         * Exits in one strpos() check for all unrelated WordPress options, serves live InnoDB records
         * for operational tournaments, and falls through to wp_options for historical archives.
         *
         * @param mixed  $pre    Short-circuit return value (default false).
         * @param string $option Option name being requested via get_option().
         * @return mixed         Live InnoDB map for operational tournaments, or $pre to fall through.
         */
        public static function filter_pre_option_tournament_maps( $pre, $option ) {
            static $in_bridge = false;

            if ( $in_bridge || false !== $pre || ! is_string( $option ) ) {
                return $pre;
            }

            $is_regs   = ( strpos( $option, 'sywat_registrations_' ) === 0 );
            $is_scores = ( ! $is_regs && strpos( $option, 'sywat_scores_' ) === 0 );

            if ( ! $is_regs && ! $is_scores ) {
                return $pre;
            }

            $t_slug = $is_regs
                ? substr( $option, strlen( 'sywat_registrations_' ) )
                : substr( $option, strlen( 'sywat_scores_' ) );

            if ( $t_slug === '' ) {
                return $pre;
            }

            $in_bridge = true;
            try {
                if ( ! self::is_operational_tournament_slug( $t_slug ) ) {
                    return $pre;
                }

                if ( $is_regs && function_exists( 'sywat_reg_store_get_tournament_records' ) ) {
                    return sywat_reg_store_get_tournament_records(
                        $t_slug,
                        array(
                            'exclude_historical' => false,
                            'keyed_by_id'        => true,
                        )
                    );
                }

                if ( $is_scores && function_exists( 'sywat_reg_store_get_tournament_scores_map' ) ) {
                    return sywat_reg_store_get_tournament_scores_map( $t_slug );
                }
            } finally {
                $in_bridge = false;
            }

            return $pre;
        }
    }
}

if ( ! function_exists( 'sywat_reg_store_activate' ) ) {
    /**
     * Procedural activation wrapper for sywat_archery_activate() in sywat-archery-manager.php.
     *
     * @return bool
     */
    function sywat_reg_store_activate() {
        return SYWAT_Reg_Store::activate();
    }
}

SYWAT_Reg_Store::init();
