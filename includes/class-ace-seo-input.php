<?php
/**
 * Request input, sanitised as it is read.
 *
 * Form handlers name the fields they accept and the type of each, so nothing else in the request
 * reaches them and every value is cleaned before any other code sees it. Callers check the
 * security token and the user's capability first.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class AceCrawlInput {
    /** The only fields allowed to arrive as a list when their type is written for a single value. */
    const LIST_FIELDS = array( 'post_types', 'types', 'lifetimes' );

    /** The only fields kept from a pasted Google service account key. */
    const JSON_FIELDS = array( 'client_email', 'private_key', 'token_uri' );

    /**
     * Read the named fields from $_POST. Fields that were not sent are left out, so callers keep
     * their own defaults for them.
     *
     * @param array $fields Field name => type (see clean()).
     * @return array
     */
    public static function post( array $fields ) {
        $out = array();
        foreach ( $fields as $key => $type ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller verifies its security token before reading.
            if ( ! isset( $_POST[ $key ] ) ) {
                continue;
            }
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- every caller verifies its security token before reading.
            if ( is_array( $_POST[ $key ] ) ) {
                $value = map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' );
                if ( in_array( $key, self::LIST_FIELDS, true ) && in_array( $type, array( 'key', 'text' ), true ) ) {
                    $type .= 's';
                }
            } elseif ( 'url' === $type ) {
                $value = sanitize_option( 'acecrawl_url', wp_unslash( $_POST[ $key ] ) );
            } elseif ( 'target' === $type ) {
                $value = self::pick_target( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ), sanitize_option( 'acecrawl_url', wp_unslash( $_POST[ $key ] ) ) );
            } elseif ( 'json' === $type || 'textarea' === $type ) {
                $value = sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
            } else {
                $value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
            }
            $out[ $key ] = self::clean( $value, $type );
            // phpcs:enable WordPress.Security.NonceVerification.Missing
        }
        return $out;
    }

    /**
     * Sanitise one value for its type. A single-value type given an array comes back empty (0 for
     * int and bool); only the list types accept arrays, and those drop anything nested deeper.
     *
     * Single: text, textarea, key, int, bool, url (http or https), target (a post ID, a URL or path,
     * or a word such as "gone"), json (a Google service account key).
     * List: ids, keys, texts. The caller still validates each entry against what the form offered.
     *
     * @param mixed  $value Unslashed input.
     * @param string $type  Field type.
     * @return mixed
     */
    public static function clean( $value, $type ) {
        switch ( $type ) {
            case 'ids':
                // Nested entries are dropped first: older WordPress reads a nested list as the ID 1.
                return is_array( $value ) ? wp_parse_id_list( array_filter( $value, 'is_scalar' ) ) : ( is_scalar( $value ) ? wp_parse_id_list( $value ) : array() );
            case 'keys':
                return self::items( $value, 'sanitize_key' );
            case 'texts':
                return self::items( $value, 'sanitize_text_field' );
        }
        if ( ! is_scalar( $value ) ) {
            return in_array( $type, array( 'int', 'bool' ), true ) ? 0 : '';
        }
        switch ( $type ) {
            case 'int':
                return (int) $value;
            case 'bool':
                return empty( $value ) ? 0 : 1;
            case 'key':
                return sanitize_key( $value );
            case 'url':
                return self::url( $value );
            case 'target':
                return self::target( (string) $value );
            case 'json':
                return self::json( (string) $value );
            case 'textarea':
                return sanitize_textarea_field( $value );
            case 'text':
            default:
                return sanitize_text_field( $value );
        }
    }

    /** One flat list: single values cleaned with $sanitise, text keys cleaned with sanitize_key(). */
    private static function items( $value, $sanitise ) {
        $out = array();
        foreach ( is_array( $value ) ? $value : array( $value ) as $key => $item ) {
            if ( is_scalar( $item ) ) {
                $out[ is_int( $key ) ? $key : sanitize_key( $key ) ] = call_user_func( $sanitise, $item );
            }
        }
        return $out;
    }

    /**
     * A redirect destination read two ways by the caller, as plain text and as a URL: digits and
     * words such as "gone" use the text reading, a path or http(s) address uses the URL reading so
     * its percent-encoding survives.
     *
     * @param string $text Result of sanitize_text_field().
     * @param string $url  Result of esc_url_raw().
     * @return string
     */
    public static function pick_target( $text, $url ) {
        $text = trim( (string) $text );
        return preg_match( '#^(/|https?://)#i', $text ) ? (string) $url : $text;
    }

    /**
     * The names in the current query string, exactly as sent. Only for comparing against a list
     * of known names (WordPress query variables are case-sensitive); never stored or printed.
     *
     * @return string[]
     */
    public static function query_names() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, names the page being shown.
        return array_map( 'strval', array_keys( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) ) );
    }

    /**
     * The current query string as a sanitised copy: keys through sanitize_key() (query loop names
     * such as query-3-page survive), values through sanitize_text_field(), one level of nesting.
     * Read only, used to rebuild the address being viewed; nothing here is stored.
     *
     * @param bool $exact Leave out any name that sanitising would change.
     * @return array
     */
    public static function query( $exact = false ) {
        $out = array();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, names the page being shown.
        foreach ( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) as $key => $value ) {
            // With $exact, a name that sanitising would change is left out, so ?QUERY-3-PAGE=2 is not read as query-3-page.
            if ( '' === sanitize_key( $key ) || ( $exact && sanitize_key( $key ) !== (string) $key ) ) {
                continue;
            }
            $key = sanitize_key( $key );
            if ( is_array( $value ) ) {
                $list = array();
                foreach ( $value as $item_key => $item ) {
                    if ( is_scalar( $item ) ) {
                        $list[ is_int( $item_key ) ? $item_key : sanitize_key( $item_key ) ] = $item;
                    }
                }
                $value = $list;
            }
            $out[ $key ] = $value;
        }
        return $out;
    }

    /**
     * Title and description templates carry markers such as %%category%% and %%date%%. The core
     * text sanitisers delete a percent sign followed by two hex digits, which cut those two to
     * "%tegory%%" and "%te%%". Wrap the value with keep_markers() before the core sanitiser and
     * restore_markers() after it: the marker name travels through as plain text and comes back.
     *
     * @param mixed $value Unslashed input.
     * @return string Empty for anything that is not a single value.
     */
    public static function keep_markers( $value ) {
        return is_scalar( $value ) ? (string) preg_replace( '/%%([a-z_]{1,40})%%/', '[[' . self::marker_token() . ':$1]]', (string) $value ) : '';
    }

    /**
     * A template field: cleaned by the core text sanitiser with its markers kept. Pass true for a
     * field that keeps its line breaks. Anything that is not a single value comes back empty.
     *
     * @param mixed $value     Unslashed input.
     * @param bool  $multiline Use sanitize_textarea_field().
     * @return string
     */
    public static function template( $value, $multiline = false ) {
        $kept = self::keep_markers( $value );
        return self::restore_markers( $multiline ? sanitize_textarea_field( $kept ) : sanitize_text_field( $kept ) );
    }

    /**
     * Sanitisers behind sanitize_option() for values read straight from a request. The core
     * function is called on the line that reads the field, and it hands the value to these:
     *
     * acecrawl_url            an http or https address, percent-encoding kept, surrounding space removed
     * acecrawl_template       one line of text with its %%markers%% kept
     * acecrawl_template_lines the same, keeping line breaks
     */
    public static function register_sanitisers() {
        add_filter( 'sanitize_option_acecrawl_url', array( __CLASS__, 'url' ) );
        add_filter( 'sanitize_option_acecrawl_template', array( __CLASS__, 'template' ) );
        add_filter( 'sanitize_option_acecrawl_template_lines', array( __CLASS__, 'template_lines' ) );
    }

    /** A template field that keeps its line breaks. */
    public static function template_lines( $value ) {
        return self::template( $value, true );
    }

    /** The other half of keep_markers(). */
    public static function restore_markers( $value ) {
        return (string) preg_replace( '/\[\[' . self::marker_token() . ':([a-z_]{1,40})\]\]/', '%%$1%%', (string) $value );
    }

    /** A placeholder name made fresh for each request, so text typed into a field can never match it. */
    private static function marker_token() {
        static $token = '';
        if ( '' === $token ) {
            $token = 'acecrawlm' . bin2hex( random_bytes( 8 ) );
        }
        return $token;
    }

    /** @internal A web address; any scheme other than http or https comes back empty. */
    public static function url( $value ) {
        return is_string( $value ) ? esc_url_raw( trim( $value ), array( 'http', 'https' ) ) : '';
    }

    /** A redirect destination: digits stay an ID, URLs and paths keep their encoding, anything else is text. */
    private static function target( $value ) {
        $value = trim( $value );
        if ( '' === $value || ctype_digit( $value ) ) {
            return $value;
        }
        if ( '/' === $value[0] || preg_match( '#^https?://#i', $value ) ) {
            return esc_url_raw( $value, array( 'http', 'https' ) );
        }
        return sanitize_text_field( $value );
    }

    /**
     * A pasted service account key: decoded, reduced to JSON_FIELDS with each one cleaned, and
     * re-encoded. Anything that is not JSON comes back empty.
     */
    private static function json( $value ) {
        $decoded = json_decode( trim( $value ), true );
        if ( ! is_array( $decoded ) ) {
            return '';
        }
        $clean = array();
        foreach ( self::JSON_FIELDS as $field ) {
            if ( ! isset( $decoded[ $field ] ) || ! is_string( $decoded[ $field ] ) ) {
                continue;
            }
            if ( 'token_uri' === $field ) {
                $clean[ $field ] = self::url( $decoded[ $field ] );
            } else {
                $clean[ $field ] = 'private_key' === $field ? self::json_string( $decoded[ $field ] ) : sanitize_text_field( $decoded[ $field ] );
            }
        }
        return (string) wp_json_encode( $clean );
    }

    /**
     * @internal A private key loses null bytes and invalid UTF-8 but keeps every other character, as it
     * must stay byte for byte (line breaks included) or signing fails.
     */
    public static function json_string( $value ) {
        return is_string( $value ) ? wp_check_invalid_utf8( wp_kses_no_null( $value ) ) : $value;
    }

    /**
     * One CSV cell that a spreadsheet will show as text: a value that starts with =, +, -, @, a tab or a
     * carriage return gets a leading apostrophe so it is never run as a formula. Plain numbers pass as they are.
     */
    public static function csv_cell( $value ) {
        if ( null === $value || is_bool( $value ) ) {
            return $value ? '1' : '';
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            return $value;
        }
        $value = (string) $value;
        return preg_match( '/^[=+\-@\t\r]/', $value ) && ! is_numeric( $value ) ? "'" . $value : $value;
    }
}

if ( function_exists( 'add_filter' ) ) {
    AceCrawlInput::register_sanitisers();
}
