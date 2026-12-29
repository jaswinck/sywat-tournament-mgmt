<?php
/**
 * Sub-Module: Member & Board Helper Functions
 * Path: includes/members/members-helpers.php
 * Description: Pure formatting utilities, archer name normalization fallback, gender options dictionary, US state resolution, accommodations map, board position to WordPress role mapping dictionary (including complete Field Governor district mappings), DOB age division calculator, household dependent lookup wrapper, and backward-compatible delegation to the shared Archer Identity Engine (includes/common/sywat-archer-identity-helpers.php).
 * Compliance: Pure helper layer — zero $wpdb queries, zero get_option()/update_option(), zero get_user_meta()/get_userdata()/get_users(), zero HTML output, omitted closing PHP tag. All database and user-meta persistence lives in includes/members/members-data.php.
 * Author: SYWAT Archery
 * Version: 6.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Ensure the shared Archer Identity Engine is loaded prior to defining fallback wrappers
if ( ! function_exists( 'sywat_resolve_archer_intake_profile' ) && defined( 'SYWAT_PLUGIN_DIR' ) ) {
    $sywat_identity_helper = SYWAT_PLUGIN_DIR . 'includes/common/sywat-archer-identity-helpers.php';
    if ( file_exists( $sywat_identity_helper ) ) {
        require_once $sywat_identity_helper;
    }
}

/**
 * Fallback wrapper for sywat_normalize_archer_match_keys() when loaded outside the main plugin bootstrap.
 * Primary implementation resides in includes/common/sywat-archer-identity-helpers.php.
 *
 * @param string $raw_name Raw archer name input.
 * @return array           Associative array with 'exact', 'fl', 'first', 'last', 'suffix', 'token_count', and 'last_len'.
 */
if ( ! function_exists( 'sywat_normalize_archer_match_keys' ) ) {
    function sywat_normalize_archer_match_keys( $raw_name ) {
        $cleaned = preg_replace( '/\[.*?\]|\(.*?\)/', '', (string) $raw_name );
        $cleaned = str_replace( array( '.', ',', '"', "\xC2\xA0" ), ' ', $cleaned );
        $cleaned = preg_replace( '/[^a-zA-Z0-9\s\'-]/', ' ', $cleaned );
        $cleaned = strtolower( trim( preg_replace( '/[[:space:]]+/', ' ', $cleaned ) ) );

        if ( $cleaned === '' ) {
            return array(
                'exact'       => '',
                'fl'          => '',
                'first'       => '',
                'last'        => '',
                'suffix'      => '',
                'token_count' => 0,
                'last_len'    => 0,
            );
        }

        $tokens   = explode( ' ', $cleaned );
        $suffixes = array( 'jr', 'sr', 'ii', 'iii', 'iv', 'v', '2nd', '3rd', '4th' );
        $suffix   = '';

        if ( count( $tokens ) > 2 && in_array( end( $tokens ), $suffixes, true ) ) {
            $suffix = array_pop( $tokens );
        }

        $core_exact = implode( ' ', $tokens );
        $exact_key  = $suffix !== '' ? ( $core_exact . ' ' . $suffix ) : $core_exact;
        $first_tok  = isset( $tokens[0] ) ? $tokens[0] : '';
        $last_tok   = count( $tokens ) > 1 ? end( $tokens ) : $first_tok;
        $fl_key     = ( count( $tokens ) >= 2 ) ? ( $first_tok . '___' . $last_tok ) : $core_exact;

        if ( $suffix !== '' && $fl_key !== '' ) {
            $fl_key .= '___' . $suffix;
        }

        return array(
            'exact'       => $exact_key,
            'fl'          => $fl_key,
            'first'       => $first_tok,
            'last'        => $last_tok,
            'suffix'      => $suffix,
            'token_count' => count( $tokens ),
            'last_len'    => strlen( $last_tok ),
        );
    }
}

/**
 * Retrieve standardized Gender options map.
 *
 * @return array Associative array of gender keys to formatted titles.
 */
if ( ! function_exists( 'sywat_get_gender_options' ) ) {
    function sywat_get_gender_options() {
        return array(
            'unassigned' => '-- Select Gender --',
            'male'       => 'Male',
            'female'     => 'Female',
        );
    }
}

/**
 * Retrieve standardized 50 US States array formatted as 'ST' => 'ST - State Name'.
 *
 * @return array Associative array of 2-letter state codes to formatted labels.
 */
if ( ! function_exists( 'sywat_get_us_states_list' ) ) {
    function sywat_get_us_states_list() {
        return array(
            'AL' => 'AL - Alabama',
            'AK' => 'AK - Alaska',
            'AZ' => 'AZ - Arizona',
            'AR' => 'AR - Arkansas',
            'CA' => 'CA - California',
            'CO' => 'CO - Colorado',
            'CT' => 'CT - Connecticut',
            'DE' => 'DE - Delaware',
            'FL' => 'FL - Florida',
            'GA' => 'GA - Georgia',
            'HI' => 'HI - Hawaii',
            'ID' => 'ID - Idaho',
            'IL' => 'IL - Illinois',
            'IN' => 'IN - Indiana',
            'IA' => 'IA - Iowa',
            'KS' => 'KS - Kansas',
            'KY' => 'KY - Kentucky',
            'LA' => 'LA - Louisiana',
            'ME' => 'ME - Maine',
            'MD' => 'MD - Maryland',
            'MA' => 'MA - Massachusetts',
            'MI' => 'MI - Michigan',
            'MN' => 'MN - Minnesota',
            'MS' => 'MS - Mississippi',
            'MO' => 'MO - Missouri',
            'MT' => 'MT - Montana',
            'NE' => 'NE - Nebraska',
            'NV' => 'NV - Nevada',
            'NH' => 'NH - New Hampshire',
            'NJ' => 'NJ - New Jersey',
            'NM' => 'NM - New Mexico',
            'NY' => 'NY - New York',
            'NC' => 'NC - North Carolina',
            'ND' => 'ND - North Dakota',
            'OH' => 'OH - Ohio',
            'OK' => 'OK - Oklahoma',
            'OR' => 'OR - Oregon',
            'PA' => 'PA - Pennsylvania',
            'RI' => 'RI - Rhode Island',
            'SC' => 'SC - South Carolina',
            'SD' => 'SD - South Dakota',
            'TN' => 'TN - Tennessee',
            'TX' => 'TX - Texas',
            'UT' => 'UT - Utah',
            'VT' => 'VT - Vermont',
            'VA' => 'VA - Virginia',
            'WA' => 'WA - Washington',
            'WV' => 'WV - West Virginia',
            'WI' => 'WI - Wisconsin',
            'WY' => 'WY - Wyoming',
        );
    }
}

/**
 * Retrieve standardized Archer Accommodation options map.
 *
 * @return array Associative array of accommodation keys to human-readable titles.
 */
if ( ! function_exists( 'sywat_get_accommodations_list' ) ) {
    function sywat_get_accommodations_list() {
        return array(
            'none'           => 'None',
            'wheelchair'     => 'Wheelchair',
            'chair_needed'   => 'Chair Needed',
            'sight_impaired' => 'Sight Impaired',
            'other'          => 'Other',
        );
    }
}

/**
 * Single-Source-of-Truth dictionary mapping board position keys to WordPress User Role slugs.
 *
 * @return array Associative array of board position keys to WP Role slugs.
 */
if ( ! function_exists( 'sywat_get_board_position_role_map' ) ) {
    function sywat_get_board_position_role_map() {
        return array(
            'tfaa_president'             => 'tfaa_president',
            'president'                  => 'tfaa_president',
            'tfaa_vice_president'        => 'tfaa_vice_president',
            'vice_president'             => 'tfaa_vice_president',
            'tfaa_secretary'             => 'tfaa_secretary',
            'secretary'                  => 'tfaa_secretary',
            'tfaa_treasurer'             => 'tfaa_treasurer',
            'treasurer'                  => 'tfaa_treasurer',
            'tfaa_social_media_director' => 'tfaa_social_media_director',
            'tfaa_social_media'          => 'tfaa_social_media_director',
            'social_media'               => 'tfaa_social_media_director',
            'tfaa_webmaster'             => 'tfaa_webmaster',
            'webmaster'                  => 'tfaa_webmaster',
            'tfaa_tournament_director'   => 'tfaa_tournament_director',
            'tournament_director'        => 'tfaa_tournament_director',
            'tfaa_field_governor'        => 'tfaa_field_governor',
            'field_governor'             => 'tfaa_field_governor',
            'field_governor_1'           => 'tfaa_field_governor',
            'field_governor_2'           => 'tfaa_field_governor',
            'field_governor_3'           => 'tfaa_field_governor',
            'field_governor_4'           => 'tfaa_field_governor',
            'field_governor_5'           => 'tfaa_field_governor',
            'field_governor_6'           => 'tfaa_field_governor',
            'field_governor_7'           => 'tfaa_field_governor',
        );
    }
}

/**
 * Calculate NFAA Age Division based on exact Date of Birth and Tournament Date.
 *
 * @param string      $dob_string      Date of birth in YYYY-MM-DD format.
 * @param string|null $tournament_date Optional comparison date (defaults to today).
 * @return string Eligible NFAA Age Division name.
 */
if ( ! function_exists( 'sywat_get_eligible_age_division' ) ) {
    function sywat_get_eligible_age_division( $dob_string, $tournament_date = null ) {
        if ( empty( $dob_string ) ) {
            return 'Adult';
        }
        try {
            $dob  = new DateTime( $dob_string );
            $comp = $tournament_date ? new DateTime( $tournament_date ) : new DateTime();
            $age  = $dob->diff( $comp )->y;

            if ( $age < 12 )  return 'Cub';          // 0 - 11
            if ( $age < 15 )  return 'Youth';        // 12 - 14
            if ( $age < 18 )  return 'Young Adult';  // 15 - 17
            if ( $age < 50 )  return 'Adult';        // 18 - 49
            if ( $age < 60 )  return 'Senior';       // 50 - 59
            if ( $age < 70 )  return 'Silver Senior';// 60 - 69
            return 'Master Senior';                  // 70+
        } catch ( Exception $e ) {
            return 'Adult';
        }
    }
}

/**
 * Retrieve a specific household dependent sub-profile by Primary User ID and System ID.
 * Delegates household retrieval to sywat_get_linked_household_members() in members-data.php.
 *
 * @param int    $primary_user_id WordPress User ID of Primary Account Holder.
 * @param string $system_id       Unique internal System ID of the dependent.
 * @return array|null Associative array of sub-profile data or null if not found.
 */
if ( ! function_exists( 'sywat_get_household_dependent_by_system_id' ) ) {
    function sywat_get_household_dependent_by_system_id( $primary_user_id, $system_id ) {
        if ( ! function_exists( 'sywat_get_linked_household_members' ) ) {
            return null;
        }
        $dependents = sywat_get_linked_household_members( $primary_user_id );
        foreach ( $dependents as $dep ) {
            if ( isset( $dep['system_id'] ) && (string) $dep['system_id'] === (string) $system_id ) {
                return $dep;
            }
        }
        return null;
    }
}

/**
 * Fallback wrapper for sywat_resolve_archer_intake_profile() when loaded outside the main plugin bootstrap.
 * Primary implementation resides in includes/common/sywat-archer-identity-helpers.php.
 *
 * @param string $archer_name     Archer full name.
 * @param string $tournament_date Optional YYYY-MM-DD tournament start date.
 * @param array  $contact_hints   Optional hints ('email', 'phone').
 * @return array                  Standardized resolved shooter profile array.
 */
if ( ! function_exists( 'sywat_resolve_archer_intake_profile' ) ) {
    function sywat_resolve_archer_intake_profile( $archer_name, $tournament_date = '', $contact_hints = array() ) {
        $clean_name = trim( preg_replace( '/[[:space:]]+/', ' ', (string) $archer_name ) );
        return array(
            'canonical_name' => $clean_name,
            'was_normalized' => false,
            'matched'        => false,
            'source'         => '',
            'division'       => '',
            'distance'       => '',
            'rate_tier'      => '',
            'gender'         => '',
            'style'          => '',
            'phone'          => isset( $contact_hints['phone'] ) ? trim( (string) $contact_hints['phone'] ) : '',
            'email'          => isset( $contact_hints['email'] ) ? trim( (string) $contact_hints['email'] ) : '',
            'family_id'      => '',
            'system_id'      => '',
        );
    }
}
