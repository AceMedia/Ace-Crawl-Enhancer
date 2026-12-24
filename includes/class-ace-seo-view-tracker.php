<?php
/**
 * Own view tracking for old posts: a small beacon, one table row per post per day.
 *
 * For sites without Google Analytics connected through Site Kit, and for what Analytics cannot
 * cheaply say per post ("when was this last read"). Off by default; switched on from the Retention
 * screen's report settings.
 *
 * Only posts older than the retention cutoff are counted, so the table stays small and the writes
 * stay off the posts that are busiest. The beacon is sent from the page itself, so it counts views
 * served from a page cache too, and it changes nothing a visitor can see.
 *
 * Storage is two tables of its own, created only when tracking is switched on:
 *   {prefix}acecrawl_post_hits       post, day, people, bots
 *   {prefix}acecrawl_post_referrers  post, day, source (search, social, site, internal, direct), host
 *
 * People are counted by the beacon. Bots mostly do not run scripts, so they are counted on the
 * server when WordPress renders the post; a page served straight from a page cache never reaches
 * PHP, so on a cached site the bot figures are a lower bound. A bot that runs the beacon anyway is
 * recognised by its user agent and not counted twice.
 *
 * A daily rollup copies per-post figures into post meta for the post list (last viewed, people and
 * the bot share over the last 30 days) and prunes rows older than the retention period.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AceCrawlViewTracker {

    const TABLE        = ACECRAWL_TABLE_PREFIX . 'post_hits';
    const REF_TABLE    = ACECRAWL_TABLE_PREFIX . 'post_referrers';
    const DB_VERSION   = 2;
    const META_HUMANS  = ACECRAWL_META_PREFIX . 'humans';
    const META_BOT_PCT = ACECRAWL_META_PREFIX . 'bot_pct';
    const WINDOW_DAYS  = 30;
    const DB_OPTION    = 'acecrawl_hits_db_version';
    const ROLLUP_HOOK  = 'acecrawl_hits_rollup';
    const META_LAST    = ACECRAWL_META_PREFIX . 'last_viewed';
    const KEEP_DAYS    = 400;
    private static $tables_ready_cache = array();

    public static function init() {
        add_action( self::ROLLUP_HOOK, array( __CLASS__, 'rollup' ) );
        add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );

        if ( ! self::enabled() ) {
            if ( wp_next_scheduled( self::ROLLUP_HOOK ) ) {
                wp_clear_scheduled_hook( self::ROLLUP_HOOK );
            }
            return;
        }

        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'print_beacon' ) );
        add_action( 'template_redirect', array( __CLASS__, 'count_bot' ), 5 );
        if ( ! wp_next_scheduled( self::ROLLUP_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::ROLLUP_HOOK );
        }
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function ref_table() {
        global $wpdb;
        return $wpdb->prefix . self::REF_TABLE;
    }

    /** Switched on, and the table exists. */
    public static function enabled() {
        if ( ! class_exists( 'AceCrawlRetentionActions' ) ) {
            return false;
        }
        $o = AceCrawlRetentionActions::options();
        return ! empty( $o['track_views'] ) && (int) get_option( self::DB_OPTION, 0 ) >= self::DB_VERSION && self::tables_ready();
    }

    /** The old version marker can exist even when neither renamed table does. */
    private static function tables_ready() {
        global $wpdb;
        $site_key = $wpdb->prefix;
        if ( array_key_exists( $site_key, self::$tables_ready_cache ) ) { return self::$tables_ready_cache[ $site_key ]; }
        foreach ( array( self::table(), self::ref_table() ) as $table ) {
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
            if ( $wpdb->last_error || $found !== $table ) { self::$tables_ready_cache[ $site_key ] = false; return false; }
        }
        self::$tables_ready_cache[ $site_key ] = true;
        return true;
    }

    /** Create or upgrade the table, only when tracking is switched on. */
    public static function maybe_install() {
        if ( ! class_exists( 'AceCrawlRetentionActions' ) || empty( AceCrawlRetentionActions::options()['track_views'] ) ) {
            return;
        }
        global $wpdb;
        // Older installations can carry the same version marker while their tables
        // still have legacy names. A marker alone does not establish current tables.
        $table = self::table(); $refs = self::ref_table();
        $table_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $wpdb->last_error ) { return; }
        $refs_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $refs ) ) );
        if ( $wpdb->last_error ) { return; }
        if ( (int) get_option( self::DB_OPTION, 0 ) >= self::DB_VERSION && $table_found === $table && $refs_found === $refs ) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $table   = self::table();
        dbDelta( "CREATE TABLE {$table} (
  post_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  humans int(10) unsigned NOT NULL DEFAULT 0,
  bots int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id,day),
  KEY day (day)
) {$charset};" );
        $refs = self::ref_table();
        dbDelta( "CREATE TABLE {$refs} (
  post_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  source varchar(20) NOT NULL DEFAULT '',
  host varchar(191) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id,day,host),
  KEY day (day)
) {$charset};" );
        if ( $wpdb->last_error ) { return; }
        $table_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $wpdb->last_error ) { return; }
        $refs_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $refs ) ) );
        if ( ! $wpdb->last_error && $table_found === $table && $refs_found === $refs ) {
            update_option( self::DB_OPTION, self::DB_VERSION, false );
            unset( self::$tables_ready_cache[ $wpdb->prefix ] );
        }
    }

    /** Is this post one we count? Published, a report post type, older than the cutoff. */
    public static function trackable( $post ) {
        $post = get_post( $post );
        if ( ! $post || 'publish' !== $post->post_status ) {
            return false;
        }
        $settings = AceCrawlRetentionReport::settings();
        // A password-protected post or a post type with no public page is never counted.
        $ok       = '' === (string) $post->post_password
            && is_post_type_viewable( $post->post_type )
            && in_array( $post->post_type, (array) $settings['post_types'], true )
            && get_post_time( 'U', true, $post ) < strtotime( '-' . (int) $settings['older_than_years'] . ' years' );

        /**
         * Filter whether a post's views are counted by the plugin's own tracking.
         *
         * @param bool    $ok
         * @param WP_Post $post
         */
        return (bool) apply_filters( 'acecrawl_track_post', $ok, $post );
    }

    public static function print_beacon() {
        if ( ! is_singular() || is_preview() || is_user_logged_in() || is_feed() ) {
            return;
        }
        $id = (int) get_queried_object_id();
        if ( ! $id || ! self::trackable( $id ) ) {
            return;
        }
        $url = rest_url( ACECRAWL_REST_NAMESPACE . '/hit' );
        // When the REST API lives on the site's own host, the beacon goes to whichever domain served
        // the page, so a site reached on another of its domains still reports same-origin.
        if ( self::bare_host( $url ) === self::bare_host( home_url() ) ) {
            $url = wp_make_link_relative( $url );
        }
        AceCrawlAssets::inline_script( 'acecrawl-hit', sprintf(
            '(function(){try{var d=new FormData();d.append("p","%d");d.append("r",document.referrer||"");if(navigator.sendBeacon){navigator.sendBeacon(%s,d);}}catch(e){}})();',
            absint( $id ),
            wp_json_encode( esc_url_raw( $url ) )
        ), array() );
    }

    public static function register_routes() {
        register_rest_route( ACECRAWL_REST_NAMESPACE, '/hit', array(
            'methods'             => 'POST',
            // Visitors are signed out, so there is no user to check. The request must come from a page on this site.
            'permission_callback' => array( __CLASS__, 'hit_allowed' ),
            'callback'            => array( __CLASS__, 'rest_hit' ),
            'args'                => array(
                // WordPress checks each value against its type first; the sanitisers run after that.
                'p' => array(
                    'type'              => 'integer',
                    'required'          => true,
                    'minimum'           => 1,
                    'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => 'rest_sanitize_request_arg',
                ),
                'r' => array(
                    'type'              => 'string',
                    'required'          => false,
                    'validate_callback' => 'rest_validate_request_arg',
                    'sanitize_callback' => array( __CLASS__, 'clean_referrer' ),
                ),
            ),
        ) );
    }

    /** A referrer as sent by the beacon: a web or Android app address of sensible length, or nothing. */
    public static function clean_referrer( $ref ) {
        $ref = is_string( $ref ) ? trim( $ref ) : '';
        if ( '' === $ref || strlen( $ref ) > 2048 ) {
            return '';
        }
        // Browsers report an Android app as android-app://package; anything else that is not a web address counts as direct.
        return esc_url_raw( $ref, array( 'http', 'https', 'android-app' ) );
    }

    /** A host name without its www. prefix, or an empty string. */
    private static function bare_host( $url ) {
        $host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
        return (string) preg_replace( '/^www\./', '', $host );
    }

    /**
     * Is this hit sent by a page on this site?
     *
     * Browsers mark the beacon with Sec-Fetch-Site, which page scripts cannot set, and with an
     * Origin header. Under a no-referrer policy the origin is "null" and there is no Referer.
     * A request from another site is refused.
     */
    public static function hit_allowed() {
        $origin  = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
        $fetch   = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
        $referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

        /**
         * Filter the hosts whose pages may report a view (without the www. prefix).
         *
         * @param string[] $hosts
         */
        $hosts = (array) apply_filters( 'acecrawl_hit_hosts', array_filter( array( self::bare_host( home_url() ), self::bare_host( site_url() ) ) ) );

        // The browser's own statement that the page and this route share an origin. It covers a
        // site reached on another of its domains, which the host list below would not know.
        if ( 'same-origin' === $fetch ) {
            return true;
        }
        if ( '' !== $origin && 'null' !== strtolower( $origin ) ) {
            return in_array( self::bare_host( esc_url_raw( $origin ) ), $hosts, true );
        }
        if ( 'same-site' === $fetch ) {
            return true;
        }

        return in_array( self::bare_host( $referer ), $hosts, true );
    }

    public static function rest_hit( WP_REST_Request $request ) {
        $id = absint( $request->get_param( 'p' ) );
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        // A bot running the beacon was already counted on the server when the page rendered.
        if ( $id && ! self::is_bot( $ua ) && self::trackable( $id ) ) {
            $ref = self::clean_referrer( $request->get_param( 'r' ) );
            self::record( $id, false );
            self::record_referrer( $id, $ref );
            do_action( 'acecrawl_tracked_hit', $id, $ref, $ua );
        }
        $response = new WP_REST_Response( null, 204 );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    /** Bots, counted where WordPress renders the post (GET only; a cached copy never gets here). */
    public static function count_bot() {
        if ( ! is_singular() || is_preview() || 'GET' !== strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
            return;
        }
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( ! self::is_bot( $ua ) ) {
            return;
        }
        $id = (int) get_queried_object_id();
        if ( $id && self::trackable( $id ) ) {
            self::record( $id, true );
        }
    }

    /**
     * Where a visit came from: search, social, another site, this site, or nowhere (direct).
     *
     * @return array( source, host )
     */
    public static function classify_referrer( $ref ) {
        $host = strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( trim( (string) $ref ), PHP_URL_HOST ) ) );
        // Only a well-formed host name is stored; anything else is filed as direct.
        if ( strlen( $host ) > 191 || ! preg_match( '/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host ) ) {
            $host = '';
        }
        if ( '' === $host ) {
            $source = 'direct';
        } elseif ( strtolower( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) === $host ) {
            $source = 'internal';
        } elseif ( preg_match( '/(^|\.)(google\.[a-z.]+|bing\.com|duckduckgo\.com|yahoo\.[a-z.]+|ecosia\.org|baidu\.com|yandex\.[a-z.]+|search\.brave\.com|startpage\.com|qwant\.com|naver\.com)$/', $host ) ) {
            $source = 'search';
        } elseif ( preg_match( '/(^|\.)(facebook\.com|fb\.com|fb\.me|t\.co|twitter\.com|x\.com|instagram\.com|linkedin\.com|lnkd\.in|reddit\.com|pinterest\.[a-z.]+|tiktok\.com|youtube\.com|threads\.net|bsky\.app|whatsapp\.com|wa\.me|t\.me|telegram\.org|snapchat\.com|flipboard\.com|mastodon\.social)$/', $host ) ) {
            $source = 'social';
        } else {
            $source = 'site';
        }

        /**
         * Filter the source a referrer is filed under.
         *
         * @param string $source search, social, site, internal or direct.
         * @param string $host
         */
        return array( (string) apply_filters( 'acecrawl_referrer_source', $source, $host ), $host );
    }

    public static function record_referrer( $post_id, $ref ) {
        global $wpdb;
        $ref_table = self::ref_table();
        list( $source, $host ) = self::classify_referrer( $ref );
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$ref_table} (post_id, day, source, host, hits) VALUES (%d, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1",
            (int) $post_id,
            current_time( 'Y-m-d', true ),
            $source,
            $host
        ) );
    }

    /**
     * People and bots per day for one post, oldest first, every day present (zeros filled).
     *
     * @return array[] array( day, humans, bots )
     */
    public static function series( $post_id, $days = 30 ) {
        global $wpdb;
        $table = self::table();
        $days  = max( 1, min( 400, (int) $days ) );
        $start = gmdate( 'Y-m-d', strtotime( '-' . ( $days - 1 ) . ' days' ) );
        $rows  = self::enabled() ? $wpdb->get_results( $wpdb->prepare(
            "SELECT day, humans, bots FROM {$table} WHERE post_id = %d AND day >= %s",
            (int) $post_id,
            $start
        ), OBJECT_K ) : array();
        $out = array();
        for ( $i = $days - 1; $i >= 0; $i-- ) {
            $day   = gmdate( 'Y-m-d', strtotime( '-' . $i . ' days' ) );
            $out[] = array(
                'day'    => $day,
                'humans' => isset( $rows[ $day ] ) ? (int) $rows[ $day ]->humans : 0,
                'bots'   => isset( $rows[ $day ] ) ? (int) $rows[ $day ]->bots : 0,
            );
        }
        return $out;
    }

    /**
     * Referrers for one post over the window, busiest first.
     *
     * @return array[] array( source, host, hits, last )
     */
    public static function referrers( $post_id, $days = 30, $limit = 50 ) {
        global $wpdb;
        $ref_table = self::ref_table();
        if ( ! self::enabled() ) {
            return array();
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT source, host, SUM(hits) AS hits, MAX(day) AS last FROM {$ref_table} WHERE post_id = %d AND day >= %s GROUP BY source, host ORDER BY hits DESC LIMIT %d",
            (int) $post_id,
            gmdate( 'Y-m-d', strtotime( '-' . max( 1, (int) $days ) . ' days' ) ),
            max( 1, (int) $limit )
        ), ARRAY_A );
        return array_map( function ( $r ) {
            $r['hits'] = (int) $r['hits'];
            return $r;
        }, (array) $rows );
    }

    /** One upsert per hit. */
    public static function record( $post_id, $is_bot ) {
        global $wpdb;
        $table = self::table();
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (post_id, day, humans, bots) VALUES (%d, %s, %d, %d) ON DUPLICATE KEY UPDATE humans = humans + VALUES(humans), bots = bots + VALUES(bots)",
            (int) $post_id,
            current_time( 'Y-m-d', true ),
            $is_bot ? 0 : 1,
            $is_bot ? 1 : 0
        ) );
    }

    /**
     * A user agent that says it is automated: crawlers, link previewers, monitors, HTTP libraries,
     * headless browsers. Anything that hides it is counted as a person; there is no better signal
     * from inside the page.
     */
    public static function is_bot( $ua ) {
        $ua = strtolower( (string) $ua );
        if ( '' === $ua ) {
            return true;
        }
        $bot = (bool) preg_match( '/bot|crawl|spider|slurp|scrape|fetch|preview|facebookexternalhit|embedly|headless|phantomjs|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl|wget|python|java\/|go-http|okhttp|axios|node-fetch|httpclient|libwww|feedparser|mediapartners|adsbot|google-inspectiontool|chrome-lighthouse|bingpreview|yandex|baidu|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|ccbot|perplexity|amazonbot|applebot/', $ua );
        return (bool) apply_filters( 'acecrawl_is_bot_user_agent', $bot, $ua );
    }

    /**
     * Human views per post over the last $days days.
     *
     * @return array post_id => views
     */
    public static function views_for( array $ids, $days ) {
        global $wpdb;
        $table = self::table();
        $ids = array_filter( array_map( 'intval', $ids ) );
        if ( ! $ids || ! self::enabled() ) {
            return array();
        }
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $since        = gmdate( 'Y-m-d', strtotime( '-' . max( 1, (int) $days ) . ' days' ) );
        $rows         = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, SUM(humans) AS n FROM {$table} WHERE post_id IN ({$placeholders}) AND day >= %s GROUP BY post_id",
            array_merge( array_values( $ids ), array( $since ) )
        ) );
        $out = array();
        foreach ( $rows as $row ) {
            $out[ (int) $row->post_id ] = (int) $row->n;
        }
        return $out;
    }

    /**
     * Human views per post between two dates (inclusive), every post with a row. Only meaningful
     * with coverage_start(): a post with no row is a measured zero only for days tracking recorded.
     *
     * @return array post_id => views
     */
    public static function views_between( $start, $end ) {
        global $wpdb;
        $table = self::table();
        if ( ! self::enabled() ) {
            return array();
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, SUM(humans) AS n FROM {$table} WHERE day >= %s AND day <= %s GROUP BY post_id",
            $start,
            $end
        ) );
        $out = array();
        foreach ( (array) $rows as $row ) {
            $out[ (int) $row->post_id ] = (int) $row->n;
        }
        return $out;
    }

    /** The first day tracking has rows for ('' when none): coverage cannot start earlier. */
    public static function coverage_start() {
        global $wpdb;
        $table = self::table();
        if ( ! self::enabled() ) {
            return '';
        }
        $day = $wpdb->get_var( "SELECT MIN(day) FROM {$table}" );
        return is_string( $day ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ? $day : '';
    }

    /** Daily: last viewed day into post meta for posts read since the last run; prune old rows. */
    public static function rollup() {
        global $wpdb;
        $table = self::table();
        $ref_table = self::ref_table();
        if ( ! self::enabled() ) {
            return;
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, MAX(day) AS last FROM {$table} WHERE day >= %s AND humans > 0 GROUP BY post_id",
            gmdate( 'Y-m-d', strtotime( '-2 days' ) )
        ) );
        // A failed read is not an empty set; leave the saved rollup and history intact.
        if ( $wpdb->last_error || ! is_array( $rows ) ) {
            return;
        }
        foreach ( $rows as $row ) {
            if ( (string) get_post_meta( (int) $row->post_id, self::META_LAST, true ) !== $row->last ) {
                update_post_meta( (int) $row->post_id, self::META_LAST, $row->last );
            }
        }

        // People and the bot share over the window, for the post list's sortable columns. Posts
        // with nothing in the window lose theirs, so a sort never ranks on a stale figure.
        $window = gmdate( 'Y-m-d', strtotime( '-' . self::WINDOW_DAYS . ' days' ) );
        $totals = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, SUM(humans) AS humans, SUM(bots) AS bots FROM {$table} WHERE day >= %s GROUP BY post_id",
            $window
        ), OBJECT_K );
        // Never treat a database failure as zero views: that would delete every saved total.
        if ( $wpdb->last_error || ! is_array( $totals ) ) {
            return;
        }
        foreach ( $totals as $post_id => $t ) {
            $all = (int) $t->humans + (int) $t->bots;
            update_post_meta( (int) $post_id, self::META_HUMANS, (int) $t->humans );
            update_post_meta( (int) $post_id, self::META_BOT_PCT, $all > 0 ? (int) round( 100 * (int) $t->bots / $all ) : 0 );
        }
        $stale = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META_HUMANS ) );
        if ( $wpdb->last_error || ! is_array( $stale ) ) {
            return;
        }
        foreach ( $stale as $post_id ) {
            if ( ! isset( $totals[ $post_id ] ) ) {
                delete_post_meta( (int) $post_id, self::META_HUMANS );
                delete_post_meta( (int) $post_id, self::META_BOT_PCT );
            }
        }

        $keep = gmdate( 'Y-m-d', strtotime( '-' . (int) apply_filters( 'acecrawl_track_keep_days', self::KEEP_DAYS ) . ' days' ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", $keep ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$ref_table} WHERE day < %s", $keep ) );
        do_action( 'acecrawl_hits_rolled_up' );
    }
}
