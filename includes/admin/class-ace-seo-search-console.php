<?php
/**
 * Google Search Console sitemap management and page-performance signals.
 *
 * Everything here is Site Kit-gated and additive: it borrows the site's
 * connected Site Kit OAuth token via AceCrawlSiteKit, and degrades silently
 * (returns a WP_Error or a "not connected" shape) whenever Site Kit is
 * absent, disconnected, or has no Search Console property. No Google call
 * happens on a front-end render path - reads are lazy (REST/AJAX/CLI only)
 * and cached in transients.
 *
 * @package AceCrawlEnhancer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawlSearchConsole {

    /** Transient TTLs. */
    const TTL_SITEMAPS = 600;        // 10 minutes.
    const TTL_INSPECT  = 3600;       // 1 hour.
    const TTL_METRICS  = 21600;      // 6 hours.
    const TTL_QUOTA    = 600;        // Leave Google alone for 10 minutes once it reports the quota is spent.

    /**
     * Register REST routes.
     */
    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    /* ---------------------------------------------------------------------
     * Readiness helpers
     * ------------------------------------------------------------------- */

    /**
     * True when Site Kit is active and a Search Console property is known.
     */
    public static function is_ready() {
        if ( ! class_exists( 'AceCrawlSiteKit' ) || ! AceCrawlSiteKit::is_active() ) {
            return false;
        }
        return self::get_property() !== '';
    }

    /**
     * Resolve the Search Console property (site URL or sc-domain:... token).
     */
    public static function get_property() {
        if ( ! class_exists( 'AceCrawlSiteKit' ) ) {
            return '';
        }
        return (string) AceCrawlSiteKit::get_search_console_property_id();
    }

    /**
     * Permission callback shared by all routes.
     */
    public function can_manage_options() {
        return current_user_can( 'manage_options' );
    }

    /* ---------------------------------------------------------------------
     * Shared HTTP helper
     * ------------------------------------------------------------------- */

    /**
     * Perform an authorised Google API request and decode the JSON body.
     *
     * @param string      $method      HTTP method (GET, POST, PUT).
     * @param string      $url         Fully-qualified endpoint URL.
     * @param array       $scopes      Required OAuth scopes.
     * @param array|null  $body        Request body to JSON-encode, or null for none.
     * @return array|WP_Error Decoded response (empty array on 2xx with no body) or WP_Error.
     */
    private static function google_request( $method, $url, $scopes, $body = null ) {
        if ( ! class_exists( 'AceCrawlSiteKit' ) || ! AceCrawlSiteKit::is_active() ) {
            return new WP_Error( 'sitekit_inactive', 'Google Site Kit is not installed or active.' );
        }

        $token = AceCrawlSiteKit::get_access_token( $scopes );
        if ( is_wp_error( $token ) ) {
            return $token;
        }
        if ( empty( $token ) ) {
            return new WP_Error( 'sitekit_no_token', 'No valid Site Kit OAuth token is available.' );
        }

        $headers = array(
            'Authorization' => 'Bearer ' . $token,
        );

        $args = array(
            'method'  => $method,
            'timeout' => 15,
            'headers' => $headers,
        );

        if ( null !== $body ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = wp_json_encode( $body );
        } elseif ( 'PUT' === $method || 'POST' === $method ) {
            // Google's sitemap submit (PUT) rejects an empty body with HTTP 411
            // unless Content-Length: 0 is sent explicitly. WordPress' HTTP API
            // will not add it for an empty body, so set it by hand.
            $args['headers']['Content-Length'] = '0';
            $args['body']                      = '';
        }

        $response = wp_remote_request( $url, $args );
        return self::decode_response( $response, 'gsc_request_error' );
    }

    /**
     * Decode a Google API response into an array or WP_Error.
     */
    private static function decode_response( $response, $error_code ) {
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $http_code = wp_remote_retrieve_response_code( $response );
        $raw       = wp_remote_retrieve_body( $response );
        $body      = json_decode( $raw, true );

        if ( $http_code < 200 || $http_code >= 300 ) {
            $message = $body['error']['message'] ?? ( 'Google API request failed with HTTP ' . $http_code . '.' );
            $reason  = self::failure_reason( $http_code, is_array( $body ) ? ( $body['error'] ?? array() ) : array() );
            $advice  = self::reason_advice( $reason );
            return new WP_Error(
                $error_code,
                '' === $advice ? $message : $advice,
                array(
                    'status' => $http_code,
                    'reason' => $reason,
                    'google' => $message,
                )
            );
        }

        return is_array( $body ) ? $body : array();
    }

    /**
     * Name why Google refused a request, so the screens can say something useful.
     *
     * Google's structured fields are read first (error.status and error.errors[].reason);
     * the message text is only a fallback, because its wording is not a contract.
     *
     * @param int   $http_code HTTP status.
     * @param array $error     The decoded "error" object from Google, if any.
     * @return string quota|scope_missing|url_not_in_property|forbidden|api_error
     */
    public static function failure_reason( $http_code, $error = array() ) {
        $http_code = (int) $http_code;
        $error     = is_array( $error ) ? $error : array();
        $codes     = array( strtolower( (string) ( $error['status'] ?? '' ) ) );
        foreach ( (array) ( $error['errors'] ?? array() ) as $detail ) {
            $codes[] = strtolower( (string) ( is_array( $detail ) ? ( $detail['reason'] ?? '' ) : '' ) );
        }
        $message = strtolower( (string) ( $error['message'] ?? '' ) );

        if ( 429 === $http_code || array_intersect( $codes, array( 'resource_exhausted', 'ratelimitexceeded', 'userratelimitexceeded', 'quotaexceeded', 'dailylimitexceeded' ) ) || false !== strpos( $message, 'quota' ) ) {
            return 'quota';
        }
        if ( 401 === $http_code || in_array( 'unauthenticated', $codes, true ) || in_array( 'insufficientpermissions', $codes, true ) || false !== strpos( $message, 'insufficient authentication scopes' ) ) {
            return 'scope_missing';
        }
        if ( 403 === $http_code ) {
            return ( false !== strpos( $message, 'not part of' ) || false !== strpos( $message, 'do not own' ) ) ? 'url_not_in_property' : 'forbidden';
        }
        return 'api_error';
    }

    /**
     * What to tell an administrator for a reason. Empty keeps Google's own message.
     */
    public static function reason_advice( $reason ) {
        $advice = array(
            'scope_missing'       => 'Google did not accept the Site Kit sign-in for this request. Reconnect Search Console in Site Kit and approve the access it asks for.',
            'forbidden'           => 'Google refused this request. The Google account connected in Site Kit may not have access to this Search Console property.',
            'url_not_in_property' => 'This address is outside the Search Console property connected in Site Kit.',
            'quota'               => 'Google has paused Search Console requests for this site because the quota is spent. Try again later.',
        );
        return $advice[ $reason ] ?? '';
    }

    /**
     * The reason carried by an error from this class: one of the failure_reason() values,
     * or not_connected when Site Kit is missing, signed out or has no property.
     */
    public static function error_reason( $error ) {
        if ( ! is_wp_error( $error ) ) {
            return 'api_error';
        }
        $data = $error->get_error_data();
        if ( is_array( $data ) && ! empty( $data['reason'] ) ) {
            return (string) $data['reason'];
        }
        return 0 === strpos( (string) $error->get_error_code(), 'sitekit_' ) || 'gsc_no_property' === $error->get_error_code() ? 'not_connected' : 'api_error';
    }

    /**
     * Whether an address belongs to a property: a URL-prefix property or an sc-domain: one.
     */
    public static function url_in_property( $url, $property ) {
        $address = wp_parse_url( (string) $url );
        $host    = strtolower( (string) ( $address['host'] ?? '' ) );
        if ( '' === $host ) {
            return false;
        }
        if ( 0 === strpos( (string) $property, 'sc-domain:' ) ) {
            $domain = strtolower( trim( substr( $property, 10 ) ) );
            return '' !== $domain && ( $host === $domain || '.' . $domain === substr( $host, -1 - strlen( $domain ) ) );
        }
        $prefix = wp_parse_url( (string) $property );
        if ( strtolower( (string) ( $prefix['host'] ?? '' ) ) !== $host
            || strtolower( (string) ( $prefix['scheme'] ?? '' ) ) !== strtolower( (string) ( $address['scheme'] ?? '' ) )
            || (int) ( $prefix['port'] ?? 0 ) !== (int) ( $address['port'] ?? 0 ) ) {
            return false;
        }
        return 0 === strpos( (string) ( $address['path'] ?? '/' ), (string) ( $prefix['path'] ?? '/' ) );
    }

    /* ---------------------------------------------------------------------
     * (a) Sitemaps: list
     * ------------------------------------------------------------------- */

    /**
     * List the sitemaps Google Search Console knows about for this property.
     *
     * @param bool $force Skip the cache.
     * @return array|WP_Error Normalised rows or WP_Error.
     */
    public static function list_sitemaps( $force = false ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }

        $cache_key = 'acecrawl_gsc_sitemaps_' . md5( $property );
        if ( ! $force ) {
            $cached = get_transient( $cache_key );
            if ( false !== $cached ) {
                return $cached;
            }
        }

        $url  = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $property ) . '/sitemaps';
        $body = self::google_request( 'GET', $url, array( AceCrawlSiteKit::SCOPE_SEARCH_CONSOLE ) );
        if ( is_wp_error( $body ) ) {
            return $body;
        }

        $rows = array();
        foreach ( (array) ( $body['sitemap'] ?? array() ) as $item ) {
            $contents = array();
            foreach ( (array) ( $item['contents'] ?? array() ) as $content ) {
                $contents[] = array(
                    'type'      => (string) ( $content['type'] ?? '' ),
                    'submitted' => (int) ( $content['submitted'] ?? 0 ),
                    'indexed'   => (int) ( $content['indexed'] ?? 0 ),
                );
            }

            $rows[] = array(
                'path'            => (string) ( $item['path'] ?? '' ),
                'isSitemapsIndex' => (bool) ( $item['isSitemapsIndex'] ?? false ),
                'lastSubmitted'   => (string) ( $item['lastSubmitted'] ?? '' ),
                'lastDownloaded'  => (string) ( $item['lastDownloaded'] ?? '' ),
                'isPending'       => (bool) ( $item['isPending'] ?? false ),
                'warnings'        => (int) ( $item['warnings'] ?? 0 ),
                'errors'          => (int) ( $item['errors'] ?? 0 ),
                'contents'        => $contents,
            );
        }

        set_transient( $cache_key, $rows, self::TTL_SITEMAPS );
        return $rows;
    }

    /**
     * Clear the cached sitemaps list.
     */
    public static function clear_sitemaps_cache() {
        $property = self::get_property();
        if ( '' !== $property ) {
            delete_transient( 'acecrawl_gsc_sitemaps_' . md5( $property ) );
        }
    }

    /* ---------------------------------------------------------------------
     * (b) Sitemaps: submit
     * ------------------------------------------------------------------- */

    /**
     * Submit (or resubmit) a single sitemap feed URL to Search Console.
     *
     * @param string $feed Fully-qualified sitemap URL.
     * @return true|WP_Error
     */
    public static function submit_sitemap( $feed ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }

        $feed = esc_url_raw( trim( (string) $feed ) );
        if ( '' === $feed ) {
            return new WP_Error( 'gsc_bad_feed', 'A sitemap URL is required.' );
        }

        $url    = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $property )
            . '/sitemaps/' . rawurlencode( $feed );
        $result = self::google_request( 'PUT', $url, array( AceCrawlSiteKit::SCOPE_SEARCH_CONSOLE_WRITE ) );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        self::clear_sitemaps_cache();
        return true;
    }

    /* ---------------------------------------------------------------------
     * (c) Sitemaps: resubmit all declared feeds
     * ------------------------------------------------------------------- */

    /**
     * Discover the site's declared sitemaps and submit each one.
     *
     * Discovery is generic: parse Sitemap: lines from the live robots.txt,
     * then add the WordPress core (/wp-sitemap.xml) and conventional
     * (/sitemap.xml) indexes when they respond.
     *
     * @return array|WP_Error List of { feed, ok, error } rows, or WP_Error when nothing was found.
     */
    public static function resubmit_all() {
        if ( ! self::is_ready() ) {
            return new WP_Error( 'gsc_not_ready', 'Search Console is not connected in Site Kit.' );
        }

        $feeds = self::discover_sitemaps();
        if ( empty( $feeds ) ) {
            return new WP_Error( 'gsc_no_feeds', 'No sitemaps were discovered for this site.' );
        }

        $results = array();
        foreach ( $feeds as $feed ) {
            $result    = self::submit_sitemap( $feed );
            $results[] = array(
                'feed'  => $feed,
                'ok'    => ( true === $result ),
                'error' => is_wp_error( $result ) ? $result->get_error_message() : '',
            );
        }

        return $results;
    }

    /**
     * Discover declared sitemap URLs for this site (generic, no hardcoding).
     *
     * @return string[] De-duplicated list of absolute sitemap URLs.
     */
    public static function discover_sitemaps() {
        $feeds = array();

        // 1) Sitemap: lines in the live robots.txt.
        $robots = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 10 ) );
        if ( ! is_wp_error( $robots ) && 200 === (int) wp_remote_retrieve_response_code( $robots ) ) {
            $body = wp_remote_retrieve_body( $robots );
            if ( preg_match_all( '/^\s*Sitemap:\s*(\S+)\s*$/mi', $body, $matches ) ) {
                foreach ( $matches[1] as $line ) {
                    $line = esc_url_raw( trim( $line ) );
                    if ( '' !== $line ) {
                        $feeds[] = $line;
                    }
                }
            }
        }

        // 2) Conventional indexes, added only when they actually respond.
        foreach ( array( acecrawl_core_sitemap_index_url(), home_url( '/sitemap.xml' ) ) as $candidate ) {
            if ( in_array( $candidate, $feeds, true ) ) {
                continue;
            }
            $head = wp_remote_head( $candidate, array( 'timeout' => 10, 'redirection' => 2 ) );
            if ( ! is_wp_error( $head ) && 200 === (int) wp_remote_retrieve_response_code( $head ) ) {
                $feeds[] = $candidate;
            }
        }

        return array_values( array_unique( $feeds ) );
    }

    /* ---------------------------------------------------------------------
     * (d) URL inspection
     * ------------------------------------------------------------------- */

    /**
     * Inspect a URL's index status via the URL Inspection API.
     *
     * @param string $url Absolute URL on this property.
     * @return array|WP_Error Normalised verdict or WP_Error.
     */
    public static function inspect_url( $url ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }

        $url = esc_url_raw( trim( (string) $url ) );
        if ( '' === $url ) {
            return new WP_Error( 'gsc_bad_url', 'A URL to inspect is required.' );
        }

        // Google would only refuse it, and the refusal still counts against the daily quota.
        if ( ! self::url_in_property( $url, $property ) ) {
            return new WP_Error( 'gsc_url_outside_property', self::reason_advice( 'url_not_in_property' ), array( 'reason' => 'url_not_in_property' ) );
        }

        $cache_key = 'acecrawl_gsc_inspect_' . md5( $property . '|' . $url );
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        $quota_key = 'acecrawl_gsc_quota_' . md5( $property );
        if ( false !== get_transient( $quota_key ) ) {
            return new WP_Error( 'gsc_quota', self::reason_advice( 'quota' ), array( 'reason' => 'quota' ) );
        }

        $body   = array(
            'inspectionUrl' => $url,
            'siteUrl'       => $property,
        );
        $result = self::google_request(
            'POST',
            'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
            array( AceCrawlSiteKit::SCOPE_SEARCH_CONSOLE ),
            $body
        );
        if ( is_wp_error( $result ) ) {
            if ( 'quota' === self::error_reason( $result ) ) {
                set_transient( $quota_key, 1, self::TTL_QUOTA );
            }
            return $result;
        }

        $index = $result['inspectionResult']['indexStatusResult'] ?? array();
        $out   = array(
            'url'           => $url,
            'verdict'       => (string) ( $index['verdict'] ?? '' ),
            'coverageState' => (string) ( $index['coverageState'] ?? '' ),
            'lastCrawlTime' => (string) ( $index['lastCrawlTime'] ?? '' ),
            'robotsTxtState' => (string) ( $index['robotsTxtState'] ?? '' ),
            'indexingState' => (string) ( $index['indexingState'] ?? '' ),
        );

        set_transient( $cache_key, $out, self::TTL_INSPECT );
        return $out;
    }

    /* ---------------------------------------------------------------------
     * (Part 3a) Search-performance signals
     * ------------------------------------------------------------------- */

    /**
     * Per-page search performance over the trailing window.
     *
     * @param string $url  Absolute page URL.
     * @param int    $days Trailing window in days.
     * @return array|WP_Error { clicks, impressions, ctr, position, top_queries[] } or WP_Error.
     */
    public static function page_metrics( $url, $days = 28 ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }

        $url = esc_url_raw( trim( (string) $url ) );
        if ( '' === $url ) {
            return new WP_Error( 'gsc_bad_url', 'A page URL is required.' );
        }

        $days      = max( 1, min( 90, (int) $days ) );
        $cache_key = 'acecrawl_gsc_page_' . md5( $property . '|' . $url . '|' . $days );
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        $request = array(
            'startDate'             => gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) ),
            'endDate'               => gmdate( 'Y-m-d', strtotime( '-1 day' ) ),
            'dimensions'            => array( 'query' ),
            'rowLimit'              => 10,
            'dimensionFilterGroups' => array(
                array(
                    'filters' => array(
                        array(
                            'dimension'  => 'page',
                            'operator'   => 'equals',
                            'expression' => $url,
                        ),
                    ),
                ),
            ),
        );

        $report = self::search_analytics( $property, $request );
        if ( is_wp_error( $report ) ) {
            return $report;
        }

        $clicks      = 0;
        $impressions = 0;
        $position_w  = 0.0; // Impression-weighted position accumulator.
        $top         = array();

        foreach ( (array) ( $report['rows'] ?? array() ) as $row ) {
            $row_clicks      = (int) ( $row['clicks'] ?? 0 );
            $row_impressions = (int) ( $row['impressions'] ?? 0 );
            $clicks         += $row_clicks;
            $impressions    += $row_impressions;
            $position_w     += ( (float) ( $row['position'] ?? 0 ) ) * $row_impressions;

            $top[] = array(
                'query'       => (string) ( $row['keys'][0] ?? '' ),
                'clicks'      => $row_clicks,
                'impressions' => $row_impressions,
                'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
            );
        }

        $position = $impressions > 0 ? round( $position_w / $impressions, 1 ) : 0.0;
        $ctr      = $impressions > 0 ? round( ( $clicks / $impressions ) * 100, 1 ) : 0.0;

        $out = array(
            'connected'   => true,
            'days'        => $days,
            'clicks'      => $clicks,
            'impressions' => $impressions,
            'ctr'         => $ctr,
            'position'    => $position,
            'top_queries' => $top,
            'hint'        => self::performance_hint( $clicks, $impressions, $position, $top ),
        );

        set_transient( $cache_key, $out, self::TTL_METRICS );
        return $out;
    }

    /**
     * Site-wide search totals over the trailing window (no dimension).
     *
     * @param int $days Trailing window in days.
     * @return array|WP_Error { clicks, impressions, ctr, position } or WP_Error.
     */
    public static function site_totals( $days = 28 ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }

        $days      = max( 1, min( 90, (int) $days ) );
        $cache_key = 'acecrawl_gsc_totals_' . md5( $property . '|' . $days );
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        $request = array(
            'startDate' => gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) ),
            'endDate'   => gmdate( 'Y-m-d', strtotime( '-1 day' ) ),
            'rowLimit'  => 1,
        );

        $report = self::search_analytics( $property, $request );
        if ( is_wp_error( $report ) ) {
            return $report;
        }

        $row = $report['rows'][0] ?? array();
        $out = array(
            'connected'   => true,
            'days'        => $days,
            'clicks'      => (int) ( $row['clicks'] ?? 0 ),
            'impressions' => (int) ( $row['impressions'] ?? 0 ),
            'ctr'         => round( (float) ( $row['ctr'] ?? 0 ) * 100, 1 ),
            'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
        );

        set_transient( $cache_key, $out, self::TTL_METRICS );
        return $out;
    }

    /**
     * Public entry point for other plugins: run an arbitrary Search Analytics
     * request against the configured property and return the raw decoded report
     * (rows carry keys[], clicks, impressions, ctr, position). Not cached; callers
     * that poll nightly should cache their own aggregates.
     *
     * @param array $request Search Analytics request body (startDate, endDate, dimensions, rowLimit ...).
     * @return array|WP_Error
     */
    public static function report( array $request ) {
        if ( ! self::is_ready() ) {
            return new WP_Error( 'gsc_not_ready', 'Search Console is not connected in Site Kit (no active plugin or no property).' );
        }
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }
        return self::search_analytics( $property, $request );
    }

    /**
     * Top rows for one dimension (query or page) over a date range, sorted by
     * impressions. Optionally filtered to one exact page URL.
     *
     * @param string $dimension 'query' or 'page'.
     * @param string $start     Y-m-d (inclusive).
     * @param string $end       Y-m-d (inclusive).
     * @param int    $rows      Row limit (1-1000).
     * @param string $url       Optional exact page URL filter.
     * @return array|WP_Error List of { key, clicks, impressions, ctr, position }.
     */
    public static function top_rows( $dimension, $start, $end, $rows = 50, $url = '' ) {
        $dimension = 'page' === $dimension ? 'page' : 'query';
        $request   = array(
            'startDate'  => $start,
            'endDate'    => $end,
            'dimensions' => array( $dimension ),
            'rowLimit'   => max( 1, min( 1000, (int) $rows ) ),
        );
        $url = esc_url_raw( trim( (string) $url ) );
        if ( '' !== $url ) {
            $request['dimensionFilterGroups'] = array(
                array(
                    'filters' => array(
                        array(
                            'dimension'  => 'page',
                            'operator'   => 'equals',
                            'expression' => $url,
                        ),
                    ),
                ),
            );
        }

        $report = self::report( $request );
        if ( is_wp_error( $report ) ) {
            return $report;
        }

        $out = array();
        foreach ( (array) ( $report['rows'] ?? array() ) as $row ) {
            $out[] = array(
                'key'         => (string) ( $row['keys'][0] ?? '' ),
                'clicks'      => (int) ( $row['clicks'] ?? 0 ),
                'impressions' => (int) ( $row['impressions'] ?? 0 ),
                'ctr'         => round( (float) ( $row['ctr'] ?? 0 ) * 100, 1 ),
                'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
            );
        }
        usort(
            $out,
            function ( $a, $b ) {
                return $b['impressions'] <=> $a['impressions'] ?: $b['clicks'] <=> $a['clicks'];
            }
        );
        return $out;
    }

    /**
     * Run a Search Analytics query against a property.
     *
     * @return array|WP_Error Raw decoded report or WP_Error.
     */
    /**
     * Clicks, impressions and position for every page with an impression in the window, keyed by
     * URL. One request per 25,000 rows (the API's page size), cached for a day: this is the bulk
     * feed the retention report reads rather than a call per post.
     */
    /**
     * The same bulk feed for exact dates (inclusive). Returns array( 'rows' => url => {clicks,
     * impressions, position}, 'capped' => bool ); capped means the row ceiling was hit and pages are
     * missing, so an absent URL is not a measured zero. Cached for a day.
     */
    public static function pages_between( $start, $end ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }
        $cache_key = 'acecrawl_gsc_pages_' . md5( $property . '|' . $start . '|' . $end );
        $cached    = get_transient( $cache_key );
        if ( is_array( $cached ) && isset( $cached['rows'] ) ) {
            return $cached;
        }
        $pages = array();
        $from  = 0;
        do {
            $response = self::search_analytics( $property, array(
                'startDate'  => $start,
                'endDate'    => $end,
                'dimensions' => array( 'page' ),
                'rowLimit'   => 25000,
                'startRow'   => $from,
            ) );
            if ( is_wp_error( $response ) ) {
                return $response;
            }
            $rows = isset( $response['rows'] ) && is_array( $response['rows'] ) ? $response['rows'] : array();
            foreach ( $rows as $row ) {
                $url = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
                if ( '' !== $url ) {
                    $pages[ $url ] = array(
                        'clicks'      => (int) ( $row['clicks'] ?? 0 ),
                        'impressions' => (int) ( $row['impressions'] ?? 0 ),
                        'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
                    );
                }
            }
            $from += 25000;
        } while ( count( $rows ) === 25000 && $from < 250000 );
        $report = array( 'rows' => $pages, 'capped' => count( $rows ) === 25000 && $from >= 250000 );
        set_transient( $cache_key, $report, DAY_IN_SECONDS );
        return $report;
    }

    public static function pages_report( $days = 90 ) {
        $property = self::get_property();
        if ( '' === $property ) {
            return new WP_Error( 'gsc_no_property', 'No Search Console property is configured in Site Kit.' );
        }

        $days      = max( 1, min( 480, (int) $days ) );
        $cache_key = 'acecrawl_gsc_pages_' . md5( $property . '|' . $days );
        $cached    = get_transient( $cache_key );
        if ( false !== $cached ) {
            return $cached;
        }

        $pages = array();
        $start = 0;
        do {
            $response = self::search_analytics( $property, array(
                'startDate'  => gmdate( 'Y-m-d', strtotime( '-' . $days . ' days' ) ),
                'endDate'    => gmdate( 'Y-m-d', strtotime( '-1 day' ) ),
                'dimensions' => array( 'page' ),
                'rowLimit'   => 25000,
                'startRow'   => $start,
            ) );
            if ( is_wp_error( $response ) ) {
                return $response;
            }
            $rows = isset( $response['rows'] ) && is_array( $response['rows'] ) ? $response['rows'] : array();
            foreach ( $rows as $row ) {
                $url = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
                if ( '' === $url ) {
                    continue;
                }
                $pages[ $url ] = array(
                    'clicks'      => (int) ( $row['clicks'] ?? 0 ),
                    'impressions' => (int) ( $row['impressions'] ?? 0 ),
                    'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
                );
            }
            $start += 25000;
        } while ( count( $rows ) === 25000 && $start < 250000 );

        set_transient( $cache_key, $pages, DAY_IN_SECONDS );
        return $pages;
    }

    private static function search_analytics( $property, $request ) {
        $url = 'https://searchconsole.googleapis.com/webmasters/v3/sites/'
            . rawurlencode( $property ) . '/searchAnalytics/query';
        return self::google_request( 'POST', $url, array( AceCrawlSiteKit::SCOPE_SEARCH_CONSOLE ), $request );
    }

    /**
     * Derive a generic, one-line optimisation hint from a page's metrics.
     */
    private static function performance_hint( $clicks, $impressions, $position, $top ) {
        if ( $impressions <= 0 ) {
            return 'No search impressions recorded yet for this page in the selected window.';
        }

        $top_query = isset( $top[0]['query'] ) && '' !== $top[0]['query'] ? $top[0]['query'] : '';
        $for_query = $top_query !== '' ? ' for "' . $top_query . '"' : '';

        if ( $position >= 11 && $position <= 20 ) {
            return 'On page 2' . $for_query . '; strengthen the title and intro to push onto page 1.';
        }

        if ( $position > 20 ) {
            return 'Ranking beyond page 2' . $for_query . '; the page needs stronger, more focused content to compete.';
        }

        // On page 1 but earning few clicks relative to impressions.
        $ctr = $impressions > 0 ? ( $clicks / $impressions ) : 0;
        if ( $impressions >= 20 && $ctr < 0.01 ) {
            return 'Seen but rarely clicked' . $for_query . '; sharpen the title and meta description to earn the click.';
        }

        if ( $position > 0 && $position <= 3 ) {
            return 'Ranking in the top 3' . $for_query . '; keep it fresh to hold the position.';
        }

        return 'On page 1' . $for_query . '; small title and content tweaks can lift clicks further.';
    }

    /* ---------------------------------------------------------------------
     * (e) REST routes
     * ------------------------------------------------------------------- */

    /**
     * Register Search Console REST routes on the shared namespace.
     */
    public function register_routes() {
        register_rest_route(
            ACECRAWL_REST_NAMESPACE,
            '/google/search-console/sitemaps',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'rest_list_sitemaps' ),
                'permission_callback' => array( $this, 'can_manage_options' ),
            )
        );

        register_rest_route(
            ACECRAWL_REST_NAMESPACE,
            '/google/search-console/sitemaps/submit',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'rest_submit_sitemap' ),
                'permission_callback' => array( $this, 'can_manage_options' ),
                'args'                => array(
                    'feed' => array(
                        'required'          => true,
                        'type'              => 'string',
                        'validate_callback' => 'rest_validate_request_arg',
                        'sanitize_callback' => 'esc_url_raw',
                    ),
                ),
            )
        );

        register_rest_route(
            ACECRAWL_REST_NAMESPACE,
            '/google/search-console/sitemaps/resubmit-all',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'rest_resubmit_all' ),
                'permission_callback' => array( $this, 'can_manage_options' ),
            )
        );

        register_rest_route(
            ACECRAWL_REST_NAMESPACE,
            '/google/search-console/inspect',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'rest_inspect' ),
                'permission_callback' => array( $this, 'can_manage_options' ),
                'args'                => array(
                    'url' => array(
                        'required'          => true,
                        'type'              => 'string',
                        'validate_callback' => 'rest_validate_request_arg',
                        'sanitize_callback' => 'esc_url_raw',
                    ),
                ),
            )
        );

        register_rest_route(
            ACECRAWL_REST_NAMESPACE,
            '/google/search-console/page-metrics',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'rest_page_metrics' ),
                'permission_callback' => array( $this, 'can_manage_options' ),
                'args'                => array(
                    'url'  => array(
                        'required'          => true,
                        'type'              => 'string',
                        'validate_callback' => 'rest_validate_request_arg',
                        'sanitize_callback' => 'esc_url_raw',
                    ),
                    'days' => array(
                        'default'           => 28,
                        'sanitize_callback' => function ( $value ) {
                            return max( 7, min( 90, absint( $value ) ) );
                        },
                    ),
                ),
            )
        );

        register_rest_route(
            ACECRAWL_REST_NAMESPACE,
            '/google/search-console/totals',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this, 'rest_totals' ),
                'permission_callback' => array( $this, 'can_manage_options' ),
                'args'                => array(
                    'days' => array(
                        'default'           => 28,
                        'sanitize_callback' => function ( $value ) {
                            return max( 7, min( 90, absint( $value ) ) );
                        },
                    ),
                ),
            )
        );
    }

    /**
     * Wrap a possible WP_Error into a consistent "not connected" REST shape.
     */
    private function error_response( $error, $extra = array() ) {
        return rest_ensure_response(
            array_merge(
                array(
                    'connected' => false,
                    'message'   => $error->get_error_message(),
                    'reason'    => self::error_reason( $error ),
                ),
                $extra
            )
        );
    }

    public function rest_list_sitemaps( $request ) {
        if ( ! self::is_ready() ) {
            return rest_ensure_response(
                array(
                    'connected' => false,
                    'message'   => 'Search Console is not connected in Site Kit.',
                    'sitemaps'  => array(),
                )
            );
        }

        $force = rest_sanitize_boolean( $request->get_param( 'refresh' ) );
        $rows  = self::list_sitemaps( $force );
        if ( is_wp_error( $rows ) ) {
            return $this->error_response( $rows, array( 'sitemaps' => array() ) );
        }

        return rest_ensure_response(
            array(
                'connected' => true,
                'property'  => self::get_property(),
                'sitemaps'  => $rows,
            )
        );
    }

    public function rest_submit_sitemap( $request ) {
        $feed   = esc_url_raw( (string) $request->get_param( 'feed' ), array( 'http', 'https' ) );
        $result = self::submit_sitemap( $feed );
        if ( is_wp_error( $result ) ) {
            return $this->error_response( $result, array( 'feed' => $feed ) );
        }

        return rest_ensure_response(
            array(
                'connected' => true,
                'ok'        => true,
                'feed'      => $feed,
            )
        );
    }

    public function rest_resubmit_all() {
        $results = self::resubmit_all();
        if ( is_wp_error( $results ) ) {
            return $this->error_response( $results, array( 'results' => array() ) );
        }

        return rest_ensure_response(
            array(
                'connected' => true,
                'results'   => $results,
            )
        );
    }

    public function rest_inspect( $request ) {
        $result = self::inspect_url( esc_url_raw( (string) $request->get_param( 'url' ), array( 'http', 'https' ) ) );
        if ( is_wp_error( $result ) ) {
            return $this->error_response( $result );
        }

        return rest_ensure_response( array_merge( array( 'connected' => true ), $result ) );
    }

    public function rest_page_metrics( $request ) {
        $result = self::page_metrics( esc_url_raw( (string) $request->get_param( 'url' ), array( 'http', 'https' ) ), absint( $request->get_param( 'days' ) ) );
        if ( is_wp_error( $result ) ) {
            return $this->error_response( $result, array( 'top_queries' => array() ) );
        }

        return rest_ensure_response( $result );
    }

    public function rest_totals( $request ) {
        $result = self::site_totals( absint( $request->get_param( 'days' ) ) );
        if ( is_wp_error( $result ) ) {
            return $this->error_response( $result );
        }

        return rest_ensure_response( $result );
    }
}
