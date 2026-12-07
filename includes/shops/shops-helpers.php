<?php
/**
 * Sub-Module: Shop & Club Pure Formatting & Canonical ID Helpers
 * Path: includes/shops/shops-helpers.php
 * Description: Stateless scalar and array normalizers for phone numbers, TFAA districts, US state dropdown values, repeatable external registration links, and pure O(1) canonical shop-ID resolution against a supplied $all_shops directory map.
 * Compliance: Pure helper layer — zero $wpdb queries, zero get_option()/update_option() calls, zero get_user_meta()/get_userdata() calls, zero HTML output, zero file-include side-effects, omitted closing PHP tag.
 * Author: SYWAT Archery / TFAA
 * Version: 3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Standardize Phone Number Formatting (XXX-XXX-XXXX).
 *
 * @param string $phone Raw phone number input.
 * @return string       Formatted 10-digit phone number or sanitized string.
 */
if ( ! function_exists( 'sywat_format_phone_number' ) ) {
    function sywat_format_phone_number( $phone ) {
        $digits = preg_replace( '/\D/', '', (string) $phone );
        if ( strlen( $digits ) === 10 ) {
            return substr( $digits, 0, 3 ) . '-' . substr( $digits, 3, 3 ) . '-' . substr( $digits, 6, 4 );
        }
        return sanitize_text_field( (string) $phone );
    }
}

/**
 * Normalize District Input (e.g. "1", "6", "Dist 6", "District #7") to Standard Key ("District 1" - "District 7").
 *
 * @param string|int $input Raw district value.
 * @return string           Canonical district label or sanitized string.
 */
if ( ! function_exists( 'sywat_normalize_district' ) ) {
    function sywat_normalize_district( $input ) {
        if ( empty( $input ) ) {
            return '';
        }
        $num = preg_replace( '/[^0-9]/', '', (string) $input );
        if ( $num !== '' && intval( $num ) >= 1 && intval( $num ) <= 7 ) {
            return 'District ' . intval( $num );
        }
        return sanitize_text_field( (string) $input );
    }
}

/**
 * Normalize State Input to Match Form Dropdown Values.
 *
 * @param string $input Raw state code or full name.
 * @return string       Canonical state dropdown option label.
 */
if ( ! function_exists( 'sywat_normalize_state_code' ) ) {
    function sywat_normalize_state_code( $input ) {
        $clean = strtolower( trim( (string) $input ) );
        if ( $clean === '' ) {
            return 'TX - Texas';
        }

        $state_map = array(
            'tx'         => 'TX - Texas',
            'texas'      => 'TX - Texas',
            'la'         => 'LA - Louisiana',
            'louisiana'  => 'LA - Louisiana',
            'ok'         => 'OK - Oklahoma',
            'oklahoma'   => 'OK - Oklahoma',
            'nm'         => 'NM - New Mexico',
            'new mexico' => 'NM - New Mexico',
            'ar'         => 'AR - Arkansas',
            'arkansas'   => 'AR - Arkansas',
        );

        foreach ( $state_map as $full_val ) {
            if ( strcasecmp( $clean, strtolower( $full_val ) ) === 0 ) {
                return $full_val;
            }
        }

        return isset( $state_map[ $clean ] ) ? $state_map[ $clean ] : 'TX - Texas';
    }
}

/**
 * Sanitize and normalize repeatable external online registration links.
 * Accepts either parallel ($labels, $urls) POST arrays or an array of associative ['label' => ..., 'url' => ...] items.
 *
 * @param array      $labels_or_items Parallel labels array when $urls is passed, or array of link items.
 * @param array|null $urls            Optional parallel URLs array from form submission.
 * @return array<int, array{label: string, url: string}> Normalized list of valid registration links.
 */
if ( ! function_exists( 'sywat_sanitize_registration_links' ) ) {
    function sywat_sanitize_registration_links( $labels_or_items, $urls = null ) {
        $sanitized = array();
        $seen_urls = array();

        if ( is_array( $urls ) ) {
            $labels = is_array( $labels_or_items ) ? $labels_or_items : array();
            foreach ( $urls as $idx => $raw_url ) {
                $clean_url = esc_url_raw( trim( (string) $raw_url ), array( 'http', 'https' ) );
                if ( $clean_url === '' ) {
                    continue;
                }

                $dedup_key = strtolower( $clean_url );
                if ( isset( $seen_urls[ $dedup_key ] ) ) {
                    continue;
                }
                $seen_urls[ $dedup_key ] = true;

                $raw_label   = isset( $labels[ $idx ] ) ? (string) $labels[ $idx ] : '';
                $clean_label = trim( sanitize_text_field( $raw_label ) );

                $sanitized[] = array(
                    'label' => $clean_label,
                    'url'   => $clean_url,
                );
            }
            return $sanitized;
        }

        if ( is_array( $labels_or_items ) ) {
            foreach ( $labels_or_items as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }

                $raw_url   = isset( $item['url'] ) ? (string) $item['url'] : '';
                $clean_url = esc_url_raw( trim( $raw_url ), array( 'http', 'https' ) );
                if ( $clean_url === '' ) {
                    continue;
                }

                $dedup_key = strtolower( $clean_url );
                if ( isset( $seen_urls[ $dedup_key ] ) ) {
                    continue;
                }
                $seen_urls[ $dedup_key ] = true;

                $raw_label   = isset( $item['label'] ) ? (string) $item['label'] : '';
                $clean_label = trim( sanitize_text_field( $raw_label ) );

                $sanitized[] = array(
                    'label' => $clean_label,
                    'url'   => $clean_url,
                );
            }
        }

        return $sanitized;
    }
}

/**
 * Extract normalized default online registration links from a shop or tournament record array.
 *
 * @param array $record Shop or tournament configuration array.
 * @return array<int, array{label: string, url: string}> Normalized list of registration links.
 */
if ( ! function_exists( 'sywat_get_shop_registration_links' ) ) {
    function sywat_get_shop_registration_links( $record ) {
        if ( ! is_array( $record ) || empty( $record['registration_links'] ) || ! is_array( $record['registration_links'] ) ) {
            return array();
        }
        return sywat_sanitize_registration_links( $record['registration_links'] );
    }
}

/**
 * Pure Canonical Shop ID Resolver.
 * Maps any raw shop identifier — canonical key ("shop_legacy-archery"), suffixed key ("shop_legacy-archery_a1b2"),
 * unprefixed slug ("legacy-archery"), underscore variant ("shop_legacy_archery"), or display name ("Legacy Archery") —
 * to its exact canonical key in the explicitly supplied $all_shops array.
 *
 * @param string $raw_value Raw shop ID, slug, or display name.
 * @param array  $all_shops Master shops directory map keyed by canonical shop_id (passed from Data/Controller layer).
 * @return string           Canonical shop_id key from $all_shops, or trimmed raw string when unmatched.
 */
if ( ! function_exists( 'sywat_resolve_canonical_shop_id' ) ) {
    function sywat_resolve_canonical_shop_id( $raw_value, $all_shops = array() ) {
        $trimmed = trim( (string) $raw_value );
        if ( $trimmed === '' || empty( $all_shops ) || ! is_array( $all_shops ) ) {
            return $trimmed;
        }

        if ( isset( $all_shops[ $trimmed ] ) ) {
            return $trimmed;
        }

        $lookup = array();
        foreach ( $all_shops as $s_id => $s_data ) {
            $s_id_str   = (string) $s_id;
            $s_id_lower = strtolower( trim( $s_id_str ) );
            if ( $s_id_lower !== '' ) {
                $lookup[ $s_id_lower ] = $s_id_str;

                $base_key = preg_replace( '/_[0-9a-f]{4}$/i', '', $s_id_lower );
                if ( $base_key !== '' && ! isset( $lookup[ $base_key ] ) ) {
                    $lookup[ $base_key ] = $s_id_str;
                }

                if ( strpos( $base_key, 'shop_' ) === 0 ) {
                    $unprefixed = substr( $base_key, 5 );
                    if ( $unprefixed !== '' ) {
                        if ( ! isset( $lookup[ $unprefixed ] ) ) {
                            $lookup[ $unprefixed ] = $s_id_str;
                        }
                        $slug_unpref = sanitize_title( str_replace( '_', '-', $unprefixed ) );
                        if ( $slug_unpref !== '' ) {
                            if ( ! isset( $lookup[ $slug_unpref ] ) ) {
                                $lookup[ $slug_unpref ] = $s_id_str;
                            }
                            if ( ! isset( $lookup[ 'shop_' . $slug_unpref ] ) ) {
                                $lookup[ 'shop_' . $slug_unpref ] = $s_id_str;
                            }
                        }
                    }
                }
            }

            if ( is_array( $s_data ) ) {
                $title = ! empty( $s_data['name'] )
                    ? (string) $s_data['name']
                    : ( ! empty( $s_data['shop_name'] )
                        ? (string) $s_data['shop_name']
                        : ( ! empty( $s_data['title'] ) ? (string) $s_data['title'] : '' ) );
                $norm_title = strtolower( trim( $title ) );
                if ( $norm_title !== '' ) {
                    $lookup[ $norm_title ] = $s_id_str;
                    $slug_title            = sanitize_title( $title );
                    if ( $slug_title !== '' ) {
                        $under_title                            = str_replace( '-', '_', $slug_title );
                        $lookup[ $slug_title ]                  = $s_id_str;
                        $lookup[ 'shop_' . $slug_title ]        = $s_id_str;
                        $lookup[ $under_title ]                 = $s_id_str;
                        $lookup[ 'shop_' . $under_title ]       = $s_id_str;
                    }
                }
            }
        }

        $cand_lower = strtolower( $trimmed );
        if ( isset( $lookup[ $cand_lower ] ) ) {
            return $lookup[ $cand_lower ];
        }

        $unpref_cand = ( strpos( $cand_lower, 'shop_' ) === 0 ) ? substr( $cand_lower, 5 ) : $cand_lower;
        $cand_slug   = sanitize_title( str_replace( '_', '-', $unpref_cand ) );
        if ( $cand_slug !== '' ) {
            if ( isset( $lookup[ 'shop_' . $cand_slug ] ) ) {
                return $lookup[ 'shop_' . $cand_slug ];
            }
            if ( isset( $lookup[ $cand_slug ] ) ) {
                return $lookup[ $cand_slug ];
            }
        }

        return $trimmed;
    }
}
