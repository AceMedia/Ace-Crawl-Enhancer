<?php
/**
 * Stored data from before it took the acecrawl prefix: metadata keys, tables, indexes, the retention
 * plan post type and the breadcrumbs block name.
 *
 * Source repository only, like compat/legacy-names.php. A site keeps reading its old names (see
 * includes/acecrawl-names.php) until `wp acecrawl convert-data` has moved the data. Either side of
 * that, a theme or plugin that asks for a metadata key under the other prefix is answered from the
 * one in use, so the site's code and its data need not change in the same deploy.
 */
defined( 'ABSPATH' ) || exit;

final class AceCrawlLegacyData {
	const OLD_META = '_ace_seo_';
	const NEW_META = '_acecrawl_';
	const DONE     = 'acecrawl_data_converted';
	const RUNNING  = 'acecrawl_data_converting';

	/** Old table => new table, without the site's table prefix. */
	const TABLES = array(
		'ace_seo_analytics'      => 'acecrawl_analytics',
		'ace_seo_redirects'      => 'acecrawl_redirects',
		'ace_seo_crawl_errors'   => 'acecrawl_crawl_errors',
		'ace_seo_post_hits'      => 'acecrawl_post_hits',
		'ace_seo_post_referrers' => 'acecrawl_post_referrers',
		'ace_seo_daily_views'    => 'acecrawl_daily_views',
		'ace_retention_jobs'     => 'acecrawl_retention_jobs',
		'ace_retention_events'   => 'acecrawl_retention_events',
	);

	/** Indexes the database optimiser adds to core tables: core table => old index => new index. */
	const INDEXES = array(
		'postmeta' => array(
			'ace_seo_meta_key_value' => 'acecrawl_meta_key_value',
			'ace_seo_post_meta_key'  => 'acecrawl_post_meta_key',
		),
		'posts'    => array(
			'ace_seo_post_status_type_modified' => 'acecrawl_post_status_type_modified',
			'ace_seo_post_type_status'          => 'acecrawl_post_type_status',
		),
	);

	/** Old user metadata key => new one. */
	const USER_META = array(
		'ace_seo_retention_dismissed'        => 'acecrawl_retention_dismissed',
		'ace_seo_robots_file_info_dismissed' => 'acecrawl_robots_file_info_dismissed',
	);

	const OLD_TYPE  = 'ace_retention_plan';
	const NEW_TYPE  = 'acecrawl_plan';
	const OLD_BLOCK = 'wp:ace-seo/breadcrumbs';
	const NEW_BLOCK = 'wp:acecrawl/breadcrumbs';

	private static $busy = false;

	/** True while convert() runs: its own statements name both sets on purpose. */
	private static $converting = false;

	/** Answer metadata calls made under the prefix that is not in use from the one that is. */
	public static function bridge() {
		foreach ( array( 'post', 'term', 'user', 'comment' ) as $type ) {
			add_filter( "get_{$type}_metadata", array( __CLASS__, 'read' ), 10, 5 );
			add_filter( "update_{$type}_metadata", array( __CLASS__, 'update' ), 10, 5 );
			add_filter( "add_{$type}_metadata", array( __CLASS__, 'add' ), 10, 5 );
			add_filter( "delete_{$type}_metadata", array( __CLASS__, 'delete' ), 10, 5 );
		}
		// Queries that name the other prefix or the other table names outright (a meta_query, or SQL of a
		// theme's own) are outside the metadata API, so the read itself is pointed at the names in use.
		add_filter( 'query', array( __CLASS__, 'sql' ) );
		add_action( 'init', array( __CLASS__, 'old_admin_page' ) );
	}

	/** An admin address saved before the page slugs were renamed goes to the page's new address. */
	public static function old_admin_page() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( is_admin() && 0 === strpos( $page, 'ace-seo' ) && ! wp_doing_ajax() ) {
			wp_safe_redirect( add_query_arg( 'page', 'acecrawl' . substr( $page, 7 ) ) );
			exit;
		}
	}

	private static function other_prefix() {
		return self::OLD_META === ACECRAWL_META_PREFIX ? self::NEW_META : self::OLD_META;
	}

	/** The key under the prefix in use, or '' when the key already has it or is not one of ours. */
	private static function mapped( $key ) {
		$other = self::other_prefix();
		return is_string( $key ) && 0 === strpos( $key, $other ) ? ACECRAWL_META_PREFIX . substr( $key, strlen( $other ) ) : '';
	}

	public static function read( $value, $id, $key, $single, $type = 'post' ) {
		if ( self::$busy || ! is_string( $key ) || '' === $key ) {
			return $value;
		}
		$other    = self::other_prefix();
		$mapped   = self::mapped( $key );
		// While the conversion is moving rows, a key in use may still be waiting under the other prefix.
		$fallback = '' === $mapped && 0 === strpos( $key, ACECRAWL_META_PREFIX ) && get_option( self::RUNNING )
			? $other . substr( $key, strlen( ACECRAWL_META_PREFIX ) )
			: '';
		if ( '' === $mapped && '' === $fallback ) {
			return $value;
		}
		self::$busy = true;
		$found      = get_metadata_raw( $type, $id, '' !== $mapped ? $mapped : $key, false );
		if ( ! $found && '' !== $fallback ) {
			$found = get_metadata_raw( $type, $id, $fallback, false );
		}
		self::$busy = false;
		if ( ! is_array( $found ) || ! $found ) {
			// Nothing under either name: a mapped key is answered as empty, a key in use takes the normal path.
			return '' !== $mapped ? ( $single ? '' : array() ) : $value;
		}
		return $single ? array( $found[0] ) : $found;
	}

	/**
	 * Point a read that names the other prefix, table names or plan post type at the ones in use.
	 *
	 * Only SELECT statements are touched, and a metadata key only where it opens a single-quoted SQL
	 * string, so a value being written (serialised settings that mention a key, say) is never altered.
	 */
	public static function sql( $query ) {
		if ( self::$converting || ! is_string( $query ) || false === strpos( $query, 'ace' ) || 0 !== stripos( ltrim( $query ), 'SELECT' ) ) {
			return $query;
		}
		// Queries that explicitly inspect both namespaces for robots safety must read
		// the actual rows rather than rewriting both keys to the active prefix.
		$noindex_pairs = array(
			array( "'_ace_seo_meta-robots-noindex'", "'_acecrawl_meta-robots-noindex'" ),
			array( "'_ace_seo_noindex'", "'_acecrawl_noindex'" ),
			array( "'_ace_seo_meta-robots-nofollow'", "'_acecrawl_meta-robots-nofollow'" ),
			array( "'_ace_seo_meta-robots-adv'", "'_acecrawl_meta-robots-adv'" ),
		);
		foreach ( $noindex_pairs as $pair ) {
			if ( false !== strpos( $query, $pair[0] ) && false !== strpos( $query, $pair[1] ) ) { return $query; }
		}
		static $rules = null;
		if ( null === $rules ) {
			$converted = self::NEW_META === ACECRAWL_META_PREFIX;
			$pick      = static function ( $old, $new ) use ( $converted ) {
				return $converted ? array( $old, $new ) : array( $new, $old );
			};
			list( $meta_from, $meta_to ) = $pick( self::OLD_META, self::NEW_META );
			list( $type_from, $type_to ) = $pick( self::OLD_TYPE, self::NEW_TYPE );
			$tables = array();
			foreach ( self::TABLES as $old => $new ) {
				list( $from, $to ) = $pick( $old, $new );
				$tables[ $from ]   = $to;
			}
			$like_from = addcslashes( $meta_from, '_' );
			$like_to   = addcslashes( $meta_to, '_' );
			$rules     = array(
				// Kept loose: an escaped LIKE pattern spells the prefix \\_ace\\_seo\\_.
				'needle' => $converted ? 'ace' : 'acecrawl',
				'find'   => array(
					// '_ace_seo_title', then its LIKE-escaped form as esc_like() writes it and as prepare() leaves it.
					"/(?<=')" . preg_quote( $meta_from, '/' ) . '/',
					"/(?<=')" . preg_quote( $like_from, '/' ) . '/',
					"/(?<=')" . preg_quote( str_replace( '\\', '\\\\', $like_from ), '/' ) . '/',
					"/(?<=')" . preg_quote( $type_from, '/' ) . "(?=')/",
				),
				'put'    => array( $meta_to, addcslashes( $like_to, '\\' ), addcslashes( str_replace( '\\', '\\\\', $like_to ), '\\' ), $type_to ),
				// A table is only renamed where a table is read: after FROM or JOIN, behind the site's table prefix.
				'tables' => '/((?:FROM|JOIN)\s+`?\w*?_)(' . implode( '|', array_map( 'preg_quote', array_keys( $tables ) ) ) . ')\b/i',
				'map'    => $tables,
			);
		}
		if ( false === strpos( $query, $rules['needle'] ) ) {
			return $query;
		}
		$changed = preg_replace( $rules['find'], $rules['put'], $query );
		if ( is_string( $changed ) ) {
			$map     = $rules['map'];
			$changed = preg_replace_callback(
				$rules['tables'],
				static function ( $m ) use ( $map ) {
					return $m[1] . $map[ $m[2] ];
				},
				$changed
			);
		}
		return is_string( $changed ) ? $changed : $query;
	}

	public static function update( $check, $id, $key, $value, $previous, $type = null ) {
		$mapped = self::mapped( $key );
		return '' === $mapped ? $check : update_metadata( self::type( current_filter() ), $id, $mapped, $value, $previous );
	}

	public static function add( $check, $id, $key, $value, $unique ) {
		$mapped = self::mapped( $key );
		return '' === $mapped ? $check : add_metadata( self::type( current_filter() ), $id, $mapped, $value, $unique );
	}

	public static function delete( $check, $id, $key, $value, $delete_all ) {
		$mapped = self::mapped( $key );
		return '' === $mapped ? $check : delete_metadata( self::type( current_filter() ), $id, $mapped, $value, $delete_all );
	}

	/** "update_post_metadata" => "post". */
	private static function type( $filter ) {
		return explode( '_', (string) $filter )[1];
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Move this site's stored data to the new names, or back with $reverse. Returns rows describing
	 * what was (or with $dry would be) done. Safe to run again: it only touches what is still under
	 * the names it is moving from.
	 */
	public static function convert( $dry = false, $reverse = false, $batch = 5000 ) {
		global $wpdb;
		$rows  = array();
		$pair  = static function ( $old, $new ) use ( $reverse ) {
			return $reverse ? array( $new, $old ) : array( $old, $new );
		};
		list( $from_meta, $to_meta ) = $pair( self::OLD_META, self::NEW_META );
		$like  = $wpdb->esc_like( $from_meta ) . '%';
		$cut   = strlen( $from_meta ) + 1;
		$batch = max( 100, (int) $batch );
		self::$converting = true;

		if ( ! $dry ) {
			update_option( self::RUNNING, time(), true );
		}

		// Tables and indexes are renamed in place, then the site switches names at once.
		foreach ( self::TABLES as $old => $new ) {
			list( $from, $to ) = $pair( $wpdb->prefix . $old, $wpdb->prefix . $new );
			if ( ! self::table_exists( $from ) ) {
				continue;
			}
			if ( self::table_exists( $to ) ) {
				$count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$to}`" ); // phpcs:ignore WordPress.DB
				$rows[] = array( 'type' => 'table', 'from' => $from, 'to' => $to, 'action' => $count ? 'BOTH EXIST, left alone: merge by hand' : 'replace empty table' );
				if ( $count || $dry ) {
					continue;
				}
				$wpdb->query( "DROP TABLE `{$to}`" ); // phpcs:ignore WordPress.DB
			} else {
				$rows[] = array( 'type' => 'table', 'from' => $from, 'to' => $to, 'action' => 'rename' );
			}
			if ( ! $dry ) {
				$wpdb->query( "RENAME TABLE `{$from}` TO `{$to}`" ); // phpcs:ignore WordPress.DB
			}
		}
		foreach ( self::INDEXES as $core => $indexes ) {
			$table    = $wpdb->$core;
			$existing = $wpdb->get_col( "SHOW INDEX FROM `{$table}`", 2 ); // phpcs:ignore WordPress.DB
			foreach ( $indexes as $old => $new ) {
				list( $from, $to ) = $pair( $old, $new );
				if ( ! in_array( $from, $existing, true ) || in_array( $to, $existing, true ) ) {
					continue;
				}
				$rows[] = array( 'type' => 'index', 'from' => "{$table}.{$from}", 'to' => $to, 'action' => 'rename' );
				if ( ! $dry ) {
					$wpdb->query( "ALTER TABLE `{$table}` RENAME INDEX `{$from}` TO `{$to}`" ); // phpcs:ignore WordPress.DB
				}
			}
		}
		if ( ! $dry ) {
			if ( $reverse ) {
				delete_option( self::DONE );
			} else {
				update_option( self::DONE, time(), true );
			}
		}

		// Metadata keys, in batches by row ID so no statement holds a large table for long. A row
		// whose new key already exists (written since the switch) is left for the clean-up below.
		foreach ( array( 'postmeta' => array( 'meta_id', 'post_id' ), 'termmeta' => array( 'meta_id', 'term_id' ), 'usermeta' => array( 'umeta_id', 'user_id' ), 'commentmeta' => array( 'meta_id', 'comment_id' ) ) as $core => $columns ) {
			list( $id, $object ) = $columns;
			$table = $wpdb->$core;
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE meta_key LIKE %s", $like ) ); // phpcs:ignore WordPress.DB
			if ( ! $found ) {
				continue;
			}
			$rows[] = array( 'type' => 'metadata', 'from' => "{$table} {$from_meta}*", 'to' => $to_meta . '*', 'action' => $found . ' row(s)' );
			if ( $dry ) {
				continue;
			}
			$last = 0;
			$max  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(`{$id}`) FROM `{$table}` WHERE meta_key LIKE %s", $like ) ); // phpcs:ignore WordPress.DB
			while ( $last < $max ) {
				// phpcs:ignore WordPress.DB
				$wpdb->query( $wpdb->prepare(
					"UPDATE `{$table}` o LEFT JOIN `{$table}` n ON n.`{$object}` = o.`{$object}` AND n.meta_key = CONCAT(%s, SUBSTRING(o.meta_key, %d))
					 SET o.meta_key = CONCAT(%s, SUBSTRING(o.meta_key, %d))
					 WHERE o.`{$id}` > %d AND o.`{$id}` <= %d AND o.meta_key LIKE %s AND n.`{$id}` IS NULL",
					$to_meta, $cut, $to_meta, $cut, $last, $last + $batch, $like
				) );
				$last += $batch;
			}
			$left = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE meta_key LIKE %s", $like ) ); // phpcs:ignore WordPress.DB
			if ( $left ) {
				$rows[] = array( 'type' => 'metadata', 'from' => "{$table} {$from_meta}*", 'to' => '', 'action' => $left . ' row(s) already had a value under the new key; old row deleted' );
			}
		}
		foreach ( self::USER_META as $old => $new ) {
			list( $from, $to ) = $pair( $old, $new );
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->usermeta}` WHERE meta_key = %s", $from ) ); // phpcs:ignore WordPress.DB
			if ( ! $found ) {
				continue;
			}
			$rows[] = array( 'type' => 'user metadata', 'from' => $from, 'to' => $to, 'action' => $found . ' row(s)' );
			if ( ! $dry ) {
				$wpdb->update( $wpdb->usermeta, array( 'meta_key' => $to ), array( 'meta_key' => $from ) ); // phpcs:ignore WordPress.DB
			}
		}

		// The AI suggestion cache in post metadata is rebuilt on demand; drop what the old name left behind.
		if ( ! $reverse ) {
			$stale = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->postmeta}` WHERE meta_key LIKE %s", $wpdb->esc_like( 'ace_ai_cache_' ) . '%' ) ); // phpcs:ignore WordPress.DB
			if ( $stale ) {
				$rows[] = array( 'type' => 'cache', 'from' => 'ace_ai_cache_*', 'to' => '', 'action' => $stale . ' cached row(s) deleted' );
				if ( ! $dry ) {
					$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->postmeta}` WHERE meta_key LIKE %s", $wpdb->esc_like( 'ace_ai_cache_' ) . '%' ) ); // phpcs:ignore WordPress.DB
				}
			}
		}

		list( $from, $to ) = $pair( self::OLD_TYPE, self::NEW_TYPE );
		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->posts}` WHERE post_type = %s", $from ) ); // phpcs:ignore WordPress.DB
		if ( $found ) {
			$rows[] = array( 'type' => 'post type', 'from' => $from, 'to' => $to, 'action' => $found . ' post(s)' );
			if ( ! $dry ) {
				$wpdb->update( $wpdb->posts, array( 'post_type' => $to ), array( 'post_type' => $from ) ); // phpcs:ignore WordPress.DB
			}
		}

		list( $from, $to ) = $pair( self::OLD_BLOCK, self::NEW_BLOCK );
		$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$wpdb->posts}` WHERE post_content LIKE %s", '%' . $wpdb->esc_like( $from ) . '%' ) ); // phpcs:ignore WordPress.DB
		if ( $found ) {
			$rows[] = array( 'type' => 'block', 'from' => $from, 'to' => $to, 'action' => $found . ' post(s), templates and revisions included' );
			if ( ! $dry ) {
				$wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->posts}` SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s", $from, $to, '%' . $wpdb->esc_like( $from ) . '%' ) ); // phpcs:ignore WordPress.DB
			}
		}

		if ( ! $dry ) {
			// The object cache holds metadata and posts under the names just moved.
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				foreach ( array( 'post_meta', 'term_meta', 'user_meta', 'comment_meta', 'posts', 'post-queries' ) as $group ) {
					wp_cache_flush_group( $group );
				}
			} else {
				wp_cache_flush();
			}
			delete_option( self::RUNNING );
		}
		self::$converting = false;
		return $rows;
	}
}
