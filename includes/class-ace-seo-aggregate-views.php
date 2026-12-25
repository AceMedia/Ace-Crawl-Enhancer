<?php
/** Minimal first-party statistics: one counter per site/day, never a visitor/event log. */
defined( 'ABSPATH' ) || exit;

class AceCrawlAggregateViews {
    const OPTION = 'acecrawl_aggregate_views';
    const SCHEMA = 'acecrawl_aggregate_views_schema';
    const TABLE = ACECRAWL_TABLE_PREFIX . 'daily_views';
    private static $table_ready_cache = array();

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
        add_filter( 'rest_authentication_errors', array( __CLASS__, 'public_counter_auth' ), 1000 );
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
        add_action( 'wp_footer', array( __CLASS__, 'privacy' ), 5 );
        add_action( 'admin_post_acecrawl_aggregate_views', array( __CLASS__, 'save' ) );
        add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
        add_action( 'acecrawl_tracking_check', array( __CLASS__, 'prune' ) );
    }
    public static function table() { global $wpdb; return $wpdb->prefix . self::TABLE; }

    /** The shared schema marker may refer to the older, differently named table. */
    private static function table_ready() {
        global $wpdb;
        $site_key = $wpdb->prefix;
        if ( array_key_exists( $site_key, self::$table_ready_cache ) ) { return self::$table_ready_cache[ $site_key ]; }
        $table = self::table();
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $wpdb->last_error ) { self::$table_ready_cache[ $site_key ] = null; return null; }
        self::$table_ready_cache[ $site_key ] = $found === $table;
        return self::$table_ready_cache[ $site_key ];
    }

    public static function enabled() { return (bool) get_option( self::OPTION, false ) && 1 === (int) get_option( self::SCHEMA, 0 ) && true === self::table_ready(); }

    /** Repair a missing current table only when this site had explicitly enabled counting. */
    public static function maybe_install() {
        if ( ! current_user_can( 'manage_options' ) || ! get_option( self::OPTION, false ) || 1 !== (int) get_option( self::SCHEMA, 0 ) ) { return; }
        if ( false === self::table_ready() ) { self::enable(); }
    }

    /** Explicit site-level enablement; never silently enabled on other consuming sites. */
    public static function enable() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table(); $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$table} (
 day date NOT NULL,
 views bigint(20) unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY  (day)
) {$charset};" );
        unset( self::$table_ready_cache[ $wpdb->prefix ] );
        if ( $wpdb->last_error || true !== self::table_ready() ) {
            return new WP_Error( 'aggregate_schema', 'The daily view table could not be created.' );
        }
        update_option( self::SCHEMA, 1, false );
        update_option( self::OPTION, 1, false );
        return true;
    }
    public static function routes() {
        register_rest_route( ACECRAWL_REST_NAMESPACE, '/aggregate-view', array(
            'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'permission' ),
            'callback' => array( __CLASS__, 'hit' ),
        ) );
    }
    /** Community sites can close REST globally. Only exempt this deliberately public counter. */
    public static function public_counter_auth( $result ) {
        $route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
        if ( self::enabled() && 'post' === sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) )
            && '/' . ACECRAWL_REST_NAMESPACE . '/aggregate-view' === ( is_string( $route ) ? rtrim( $route, '/' ) : '' )
            && is_wp_error( $result ) && 'rest_not_logged_in' === $result->get_error_code() ) {
            return null; // Route permission_callback still verifies origin, fetch metadata and size.
        }
        return $result;
    }
    public static function permission( $request ) {
        // A cached public beacon cannot carry a per-user security token. Require same-origin browser
        // delivery instead; this is a public counter, not an authenticated operation.
        $origin = untrailingslashit( sanitize_text_field( (string) $request->get_header( 'origin' ) ) );
        $home = wp_parse_url( home_url() );
        $expected = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
        // The beacon's no-referrer policy makes browsers following the Fetch spec, such as Safari,
        // send "Origin: null". Sec-Fetch-Site still proves the request came from our own page.
        return self::enabled() && ( $origin === $expected || 'null' === $origin || '' === $origin )
            && 'same-origin' === $request->get_header( 'sec-fetch-site' )
            && strlen( $request->get_body() ) <= 32;
    }
    /**
     * Count a plain, valid hit while this plugin is still loading, so the request never pays for
     * the rest of WordPress (later plugins, the theme, the REST server). Measured on a busy server
     * the full route cost 0.3 to 5 seconds per view for one INSERT.
     *
     * Returns true only when the hit was fully handled. Anything else (another origin such as a
     * mapped domain, an odd body, multisite, a failed write) returns false and the normal REST
     * route decides, exactly as before.
     *
     * @param array  $server Request server variables.
     * @param string $raw    Raw request body.
     */
    public static function fast_hit( array $server, $raw ) {
        if ( is_multisite() || ! self::enabled() ) { return false; }
        $get = static function ( $key ) use ( $server ) { return isset( $server[ $key ] ) && is_string( $server[ $key ] ) ? sanitize_text_field( wp_unslash( $server[ $key ] ) ) : ''; };
        $home = wp_parse_url( (string) get_option( 'home' ) );
        if ( empty( $home['scheme'] ) || empty( $home['host'] ) ) { return false; }
        $expected = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
        $origin = untrailingslashit( $get( 'HTTP_ORIGIN' ) );
        if ( ( $origin !== $expected && 'null' !== $origin && '' !== $origin ) || 'same-origin' !== $get( 'HTTP_SEC_FETCH_SITE' ) ) { return false; }
        $host = strtolower( $get( 'HTTP_HOST' ) );
        if ( $host !== strtolower( $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) ) ) { return false; }
        if ( strlen( (string) $raw ) > 32 || array( 'v' => 1 ) !== json_decode( (string) $raw, true ) ) { return false; }
        if ( '1' === $get( 'HTTP_DNT' ) || '1' === $get( 'HTTP_SEC_GPC' ) || AceCrawlViewTracker::is_bot( $get( 'HTTP_USER_AGENT' ) ) ) { return true; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed internal identifier, prepared values.
        return false !== $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table() . ' (day, views) VALUES (%s, 1) ON DUPLICATE KEY UPDATE views = views + 1', wp_date( 'Y-m-d' ) ) );
    }
    /**
     * True when the route could only refuse this request: every browser sends
     * "Sec-Fetch-Site: same-origin" with the beacon and page scripts cannot set that header, so a
     * request without it is an automated client. On one site those were nine in ten counter
     * requests, each loading the whole of WordPress to be told no.
     *
     * @param array $server Request server variables.
     */
    public static function fast_refuse( array $server ) {
        return 'same-origin' !== ( isset( $server['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $server['HTTP_SEC_FETCH_SITE'] ) ) : '' );
    }
    public static function hit( $request ) {
        $body = $request->get_json_params();
        if ( ! is_array( $body ) || array_keys( $body ) !== array( 'v' ) || 1 !== $body['v'] ) {
            return new WP_Error( 'invalid_view', 'Invalid counter request.', array( 'status' => 400 ) );
        }
        $ua = sanitize_text_field( (string) $request->get_header( 'user-agent' ) );
        if ( '1' !== $request->get_header( 'dnt' ) && '1' !== $request->get_header( 'sec-gpc' ) && ! AceCrawlViewTracker::is_bot( $ua ) ) {
            global $wpdb;
        // The identifier is the trusted WordPress site prefix plus a fixed plugin table suffix; values are prepared. WP 6.0 has no %i placeholder.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed internal identifier, prepared values.
            $ok = $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table() . ' (day, views) VALUES (%s, 1) ON DUPLICATE KEY UPDATE views = views + 1', wp_date( 'Y-m-d' ) ) );
            if ( false === $ok ) { return new WP_Error( 'counter_unavailable', 'Counter unavailable.', array( 'status' => 503 ) ); }
        }
        $response = new WP_REST_Response( null, 204 );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }
    public static function frontend() {
        $host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
        return self::enabled() && ! is_admin() && ! is_user_logged_in() && ! is_preview() && ! is_feed()
            && ! ( defined( 'WP_LOCAL_DEV' ) && WP_LOCAL_DEV )
            && ! preg_match( '/(?:\.pi|\.test|\.local)$|^localhost$/', $host );
    }
    public static function enqueue() {
        if ( ! self::frontend() ) { return; }
        wp_enqueue_script( 'acecrawl-aggregate-views', ACECRAWL_URL . 'assets/js/aggregate-views.js', array(), ACECRAWL_VERSION, true );
        wp_add_inline_script( 'acecrawl-aggregate-views', 'window.acecrawlAggregateViewsConfig=' . wp_json_encode( array( 'endpoint' => rest_url( ACECRAWL_REST_NAMESPACE . '/aggregate-view' ), 'showPrivacy' => self::show_privacy() ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
    }
    /** Optional visitor UI; counting and existing privacy signals are independent. */
    public static function show_privacy() {
        return (bool) apply_filters( 'acecrawl_aggregate_views_show_privacy', false );
    }
    public static function privacy() {
        if ( ! self::show_privacy() || ! self::frontend() ) { return; }
        echo '<details id="ace-view-privacy" style="margin:12px auto;padding:8px 16px;max-width:70rem;font:inherit;font-size:13px"><summary style="cursor:pointer">Cookie-free view counts · Privacy choices</summary><p>We count page views to improve this website, including before you choose optional analytics. This counter keeps only a daily total: no visitor IDs, page addresses or browsing histories. It uses no tracking cookies and sends no data to Google or Microsoft. Optional analytics add richer reports if you accept them.</p><p><label><input type="checkbox" id="ace-view-optout"> Stop this basic view count on this browser</label></p><p>Your choice is remembered using a preference cookie. Rejecting analytics, Do Not Track and Global Privacy Control also stop this counter. Ordinary server access logs are separate.</p></details>';
    }
    public static function series( array $dates ) {
        global $wpdb;
        if ( ! $dates || 1 !== (int) get_option( self::SCHEMA, 0 ) || true !== self::table_ready() ) { return array(); }
        // The identifier is the trusted WordPress site prefix plus a fixed plugin table suffix; values are prepared. WP 6.0 has no %i placeholder.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed internal identifier, prepared values.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, views FROM ' . self::table() . ' WHERE day >= %s AND day <= %s ORDER BY day', min( $dates ), max( $dates ) ), ARRAY_A );
        $out = array();
        foreach ( (array) $rows as $row ) { $out[ $row['day'] ] = (int) $row['views']; }
        // No row means unknown coverage, not a fabricated historical zero.
        return $out;
    }
    public static function enrich( array $report, array $dates ) {
        $views = self::series( $dates );
        if ( self::enabled() || $views ) {
            $report['definitions']['baseline_views'] = array( 'label' => 'Basic page views', 'group' => 'Traffic' );
            foreach ( $dates as $date ) { $report['days'][ $date ]['baseline_views'] = $views[ $date ] ?? null; }
        }
        return $report;
    }
    public static function prune() {
        if ( 1 !== (int) get_option( self::SCHEMA, 0 ) || true !== self::table_ready() ) { return; }
        global $wpdb;
        // The identifier is the trusted WordPress site prefix plus a fixed plugin table suffix; values are prepared. WP 6.0 has no %i placeholder.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed internal identifier, prepared values.
        $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE day < %s', wp_date( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ) ) );
    }
    public static function save() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Not allowed.' ); }
        check_admin_referer( 'acecrawl_aggregate_views' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just above.
        if ( isset( $_POST['enabled'] ) ) {
            $result = self::enable();
            if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ) ); }
        } else { update_option( self::OPTION, 0, false ); }
        if ( ! empty( $_POST['acecrawl_json'] ) ) {
            wp_send_json_success( array( 'message' => isset( $_POST['enabled'] ) ? 'Basic view counting is on.' : 'Basic view counting is off.', 'reload' => true ) );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=acecrawl-tracking' ) ); exit;
    }
    public static function settings() {
        echo '<details class="box" id="basic-view-count"><summary><strong>Basic page views: ' . ( self::enabled() ? 'on' : 'off' ) . '</strong></summary><p>A first-party daily total, independent of GA4 consented reporting. Counts visible page loads and React history navigation. No tracking cookies, persistent IDs, URLs, IP addresses or user agents are stored in this counter. Known bots, signed-in users on uncached pages and explicit opt-outs are excluded; disguised bots and blocking affect accuracy. Blank dates mean no recorded coverage.</p><p>Use only for aggregate site-improvement statistics under the rules applicable to your visitors. An optional public privacy control can explain the counter and provide an opt-out when enabled through the privacy-display filter. Purge cached pages after changing this setting.</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-ace-savebar="admin-post" data-ace-savebar-autosave="0" data-ace-savebar-reload="1"><input type="hidden" name="action" value="acecrawl_aggregate_views">';
        wp_nonce_field( 'acecrawl_aggregate_views' );
        echo '<label><input type="checkbox" name="enabled" value="1"' . checked( self::enabled(), true, false ) . '> Enable basic aggregate view counting</label> ';
        echo '<noscript><p><button class="button button-secondary">Save view counting</button></p></noscript></form></details>';
    }
}
