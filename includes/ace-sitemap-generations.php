<?php
/**
 * Sitemap generations: durable last-good sitemap lists, rebuilt in the background.
 *
 * Every sitemap list (the index and each provider/subtype/page) is kept as a small JSON
 * artifact on disk. Content changes only mark the affected scopes dirty; readers keep being
 * served the last good artifact while one background worker rebuilds the dirty ones in
 * bounded batches. Redis is not required and a Redis flush loses nothing.
 *
 * - Dirty tracking: a sequence number per scope (`posts:<type>`, `taxonomies:<tax>`,
 *   `users`, `all`) in one small record in the store. An artifact records the sequence it
 *   was built at and is stale when a scope it depends on has moved past it.
 * - Writes are same-directory temp file + rename, so readers never see half-written JSON.
 *   A newer artifact is never replaced by an older build (fencing on the sequence).
 * - Locks are flock()s on files in the store: owned by the process holding them and freed by
 *   the kernel if that process dies, so there is no expiry to tune and no foreign unlock.
 * - Urgent removals (unpublish, trash, delete, noindex) are withheld from served lists at
 *   once, whatever the age of the artifact.
 * - Keyed dirtiness: a provider whose pages have stable membership (a post always lives on
 *   the same page) can track a scope per page through `acecrawl_sitemap_generation_keyed_scopes`
 *   and `acecrawl_sitemap_generation_post_key`, so one edit rebuilds one page rather than every
 *   page of the type. Without that, a site that publishes all day keeps every page stale
 *   and the worker never catches up.
 * - Fairness and a safety net: the worker rebuilds the oldest artifacts first, so no page
 *   starves, and anything older than `acecrawl_sitemap_generation_max_age` counts as stale, which
 *   catches changes that fire no hook (exclusion filters fed by a site's own rules).
 *
 * Nothing here knows about any particular site. Providers declare what they depend on with
 * the `acecrawl_sitemap_generation_provider_scopes` filter; unknown providers rebuild on any change.
 *
 * @package AceCrawlEnhancer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/acecrawl-noindex-safety.php';

require_once __DIR__ . '/ace-json.php';

const ACECRAWL_SITEMAP_GEN_HOOK        = 'acecrawl_sitemap_regenerate';
const ACECRAWL_SITEMAP_GEN_SEQ_OPTION  = 'seq';
const ACECRAWL_SITEMAP_GEN_STATE       = 'state';
const ACECRAWL_SITEMAP_GEN_WITHHELD    = 'withheld';
const ACECRAWL_SITEMAP_GEN_OVERFLOW    = '__acecrawl_visibility_overflow__';
const ACECRAWL_SITEMAP_GEN_FORMAT      = 3;

/* ------------------------------------------------------------------ Store */

/**
 * Write bytes with operation-local PHP 8.6 diagnostics and an older-runtime fallback.
 * Never consume or clear global stream errors, or record paths and native messages.
 * The caller still decides whether complete bytes can be published atomically.
 */
function acecrawl_sitemap_gen_write_bytes( $file, $bytes, $flags = 0 ) {
    $codes   = array();
    $context = null;
    if ( PHP_VERSION_ID >= 80600 && class_exists( 'StreamError' ) ) {
        $context = stream_context_create( array( 'stream' => array(
            'error_mode'    => \StreamErrorMode::Error,
            'error_store'   => \StreamErrorStore::None,
            'error_handler' => static function ( array $errors ) use ( &$codes ) {
                foreach ( $errors as $error ) {
                    if ( $error instanceof \StreamError && count( $codes ) < 8 ) {
                        $codes[ $error->code->name ] = true;
                    }
                }
            },
        ) ) );
    }
    $written = @file_put_contents( $file, $bytes, $flags, $context );
    if ( false === $written || strlen( $bytes ) !== $written ) {
        acecrawl_sitemap_gen_storage_error( 'write_failed', array( 'stream_error_codes' => array_keys( $codes ) ) );
    }
    return $written;
}

/** Save complete bytes in the target directory, retaining the last good file on failure. */
function acecrawl_sitemap_gen_save_bytes( $file, $bytes ) {
    if ( ! is_string( $bytes ) ) {
        return false;
    }
    $dir = dirname( $file );
    $tmp = @tempnam( $dir, '.ace-sitemap-' );
    if ( ! is_string( $tmp ) ) {
        return false;
    }
    try {
        if ( realpath( dirname( $tmp ) ) !== realpath( $dir ) ) {
            return false;
        }
        $mode = is_file( $file ) ? @fileperms( $file ) : ( 0666 & ~umask() );
        if ( false === $mode || strlen( $bytes ) !== acecrawl_sitemap_gen_write_bytes( $tmp, $bytes ) ) {
            return false;
        }
        if ( ! @chmod( $tmp, $mode & 0777 ) || ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.rename_rename -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
            return false;
        }
        return true;
    } finally {
        if ( is_file( $tmp ) ) {
            wp_delete_file( $tmp );
        }
    }
}

/** Report a bounded reason only, never file paths, raw metadata or URLs. */
function acecrawl_sitemap_gen_storage_error( $reason, array $diagnostic = array() ) {
    static $reported = array();
    if ( ! isset( $reported[ $reason ] ) ) {
        $reported[ $reason ] = true;
        $detail = '';
        foreach ( array( 'json_error_code', 'line', 'column' ) as $key ) {
            if ( isset( $diagnostic[ $key ] ) && is_int( $diagnostic[ $key ] ) && $diagnostic[ $key ] >= 0 ) {
                $detail .= ' ' . $key . '=' . $diagnostic[ $key ];
            }
        }
        if ( ! empty( $diagnostic['stream_error_codes'] ) && is_array( $diagnostic['stream_error_codes'] ) ) {
            $codes = array();
            foreach ( array_slice( $diagnostic['stream_error_codes'], 0, 8 ) as $code ) {
                if ( is_string( $code ) && preg_match( '/\\A[A-Za-z]{1,40}\\z/', $code ) ) {
                    $codes[] = $code;
                }
            }
            if ( $codes ) {
                $detail .= ' stream_errors=' . implode( ',', $codes );
            }
        }
        error_log( 'Ace-Crawl-Enhancer sitemap storage failure: ' . $reason . $detail );
    }
}

/**
 * Directory holding this site's artifacts, or '' when no usable store exists.
 *
 * Defaults to a folder named after the plugin inside uploads, which normally survives deploys.
 * The artifacts and coordination records can name URLs that have since been withheld from the
 * sitemap, so the store sits in a directory named with a keyed hash of the site's secret salts:
 * unguessable from outside, yet the same for web requests and a WP-CLI worker. Direct access is
 * denied as well. On multi-webhead hosting local disk is not shared: point
 * `acecrawl_sitemap_generation_dir` at shared storage or return '' to fall back to the previous
 * object-cache behaviour.
 */
function acecrawl_sitemap_gen_dir() {
    static $directories = array();
    $blog_id = get_current_blog_id();
    if ( ! array_key_exists( $blog_id, $directories ) ) {
        $directories[ $blog_id ] = null;
    }
    $dir =& $directories[ $blog_id ];
    if ( null !== $dir ) {
        return $dir;
    }

    if ( ! acecrawl_sitemap_is_enabled( 'enable_sitemap_cache' ) ) {
        $dir = '';
        return $dir;
    }

    // wp_hash() is pluggable and arrives after plugins load; ask again later rather than settle early.
    if ( ! function_exists( 'wp_hash' ) ) {
        return '';
    }

    $dir     = '';
    $uploads = wp_upload_dir( null, false );
    $base    = empty( $uploads['error'] ) && ! empty( $uploads['basedir'] )
        ? trailingslashit( $uploads['basedir'] ) . 'ace-crawl-enhancer'
        : '';
    $default = '' === $base
        ? ''
        : $base . '/sitemaps-' . substr( wp_hash( 'acecrawl-sitemap-store|' . $blog_id, 'auth' ), 0, 32 );
    $path    = untrailingslashit( (string) apply_filters( 'acecrawl_sitemap_generation_dir', $default ) );

    if ( '' === $path ) {
        return $dir;
    }

    if ( ! is_dir( $path ) ) {
        if ( '' !== $base && ! wp_mkdir_p( $base ) ) {
            return $dir;
        }

        // Stores made before 1.0.107 had a predictable name. Move the artifacts across once
        // rather than rebuild every sitemap, then clear the old folder away.
        $legacy = '' === $base ? '' : trailingslashit( $uploads['basedir'] ) . 'ace-sitemaps';
        if ( $path === $default && is_dir( $legacy . '/' . $blog_id ) ) {
            @rename( $legacy . '/' . $blog_id, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- one-off move of the plugin's own cache directory inside uploads.
            if ( ! glob( $legacy . '/*', GLOB_ONLYDIR ) ) {
                wp_delete_file( $legacy . '/index.php' );
                wp_delete_file( $legacy . '/.htaccess' );
                @rmdir( $legacy ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- empty legacy cache directory inside uploads.
            }
        }

        if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
            return $dir;
        }
    }

    if ( ! is_writable( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
        return $dir;
    }

    // Deny direct access to the plugin's uploads folder and to the store itself. Servers that
    // ignore .htaccess are covered by the unguessable directory name.
    foreach ( array_unique( array_filter( array( $path === $default ? $base : '', $path ) ) ) as $protect ) {
        foreach ( array( 'index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Require all denied\nDeny from all\n" ) as $name => $bytes ) {
            if ( ! file_exists( $protect . '/' . $name ) && ! acecrawl_sitemap_gen_save_bytes( $protect . '/' . $name, $bytes ) ) {
                acecrawl_sitemap_gen_storage_error( 'protective-file-save' );
                return $dir;
            }
        }
    }

    // Hosts that deploy by release folder reach uploads through a link inside the release
    // (releases/<name>/uploads -> shared/uploads). A long WP-CLI job keeps the folder it started
    // on, and a later deploy can delete it mid-run. Hold the store by its real location so the
    // job goes on finding it.
    $real = realpath( $path );
    if ( is_string( $real ) && $real !== $path && is_dir( $real ) && is_writable( $real ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- same private plugin directory as above, by its real path.
        $path = $real;
    }

    $dir = $path;
    return $dir;
}

function acecrawl_sitemap_gen_enabled() {
    return '' !== acecrawl_sitemap_gen_dir();
}

/** Artifacts are keyed by home URL too, so a site answering on several hosts never mixes them. */
function acecrawl_sitemap_gen_file( $key, $home = null ) {
    $home = null === $home ? home_url( '/' ) : $home;
    return acecrawl_sitemap_gen_dir() . '/' . sha1( $home . '|' . $key ) . '.json';
}

function acecrawl_sitemap_gen_read_file( $file ) {
    if ( ! is_readable( $file ) ) {
        return null;
    }

    $raw = @file_get_contents( $file );
    if ( false === $raw || '' === $raw ) {
        return null;
    }

    $artifact = json_decode( $raw, true );
    if ( ! is_array( $artifact ) || ( $artifact['format'] ?? 0 ) !== ACECRAWL_SITEMAP_GEN_FORMAT || ! isset( $artifact['data'] ) || ! is_array( $artifact['data'] ) ) {
        return null;
    }

    return $artifact;
}

/**
 * Just the small fields of an artifact, without decoding its list. `data` is always written
 * last, so everything before it is a complete JSON object once closed.
 */
function acecrawl_sitemap_gen_read_header( $file ) {
    $fh = @fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    if ( ! $fh ) {
        return null;
    }
    $head = (string) fread( $fh, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.

    $cut = strpos( $head, ',"data":' );
    if ( false === $cut ) {
        return null;
    }

    $header = json_decode( substr( $head, 0, $cut ) . '}', true );
    if ( ! is_array( $header ) || ( $header['format'] ?? 0 ) !== ACECRAWL_SITEMAP_GEN_FORMAT || ! isset( $header['key'], $header['meta'], $header['home'] ) ) {
        return null;
    }
    return $header;
}

function acecrawl_sitemap_gen_read( $key ) {
    return acecrawl_sitemap_gen_read_file( acecrawl_sitemap_gen_file( $key ) );
}

function acecrawl_sitemap_gen_policy_signature( $provider ) {
    return function_exists( 'acecrawl_news_window_signature' ) ? acecrawl_news_window_signature( $provider ) : '';
}

function acecrawl_sitemap_gen_read_for_policy( $key, $signature ) {
    $artifact = acecrawl_sitemap_gen_read( $key );
    return $artifact && ( $artifact['policy'] ?? '' ) === $signature ? $artifact : null;
}

/**
 * Publish an artifact atomically. Refuses to replace an artifact built at a later sequence,
 * so a slow or resumed builder can never overwrite newer output.
 *
 * Callers must hold the key lock.
 */
function acecrawl_sitemap_gen_write( array $artifact ) {
    $file     = acecrawl_sitemap_gen_file( $artifact['key'], $artifact['home'] );
    $existing = acecrawl_sitemap_gen_read_file( $file );
    if ( $existing && (int) $existing['seq'] > (int) $artifact['seq'] ) {
        return false;
    }

    $json = wp_json_encode( $artifact, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( false === $json ) {
        return false;
    }

    $tmp = dirname( $file ) . '/.' . basename( $file ) . '.' . wp_generate_password( 32, false ) . '.tmp';
    if ( strlen( $json ) !== acecrawl_sitemap_gen_write_bytes( $tmp, $json, LOCK_EX ) ) {
        wp_delete_file( $tmp );
        return false;
    }

    if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
        wp_delete_file( $tmp );
        return false;
    }

    do_action( 'acecrawl_sitemap_generation_published', $artifact['key'], $artifact['meta'] );
    return true;
}

/**
 * Take a non-blocking exclusive lock. Returns the handle (keep it to hold the lock) or false.
 * The kernel releases it if the process dies, so a crashed builder never wedges the key.
 */
function acecrawl_sitemap_gen_lock( $name, $path = null ) {
    $path = $path ? $path : acecrawl_sitemap_gen_dir() . '/.lock-' . sanitize_key( $name );
    // flock() works on a read-only handle too, so a lock file created by another system user
    // (web server vs WP-CLI) can still be locked.
    $fh = @fopen( $path, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    if ( ! $fh ) {
        $fh = @fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    }
    if ( ! $fh ) {
        return false;
    }

    if ( ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
        return false;
    }

    return $fh;
}

function acecrawl_sitemap_gen_unlock( $fh ) {
    if ( $fh ) {
        flock( $fh, LOCK_UN );
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    }
}

/**
 * Small coordination records (sequence, withheld URLs, worker state) live in the store as
 * well, not in wp_options: web requests and a WP-CLI/system-cron worker may use different
 * object caches (or none), and a cached option in one process would never see the other's
 * write. Files in the shared store are coherent for both.
 */
function acecrawl_sitemap_gen_meta_get( $name ) {
    $dir = acecrawl_sitemap_gen_dir();
    if ( '' === $dir ) {
        return array();
    }
    $raw   = @file_get_contents( $dir . '/' . $name . '.meta' );
    $value = $raw ? json_decode( $raw, true ) : null;
    return is_array( $value ) ? $value : array();
}

/**
 * Read-modify-write under a blocking lock. Return only the last committed record.
 *
 * @param bool|null $committed Optional explicit persistence result for callers that need it.
 * @return array Last successfully saved value, or an empty record when none is available.
 */
function acecrawl_sitemap_gen_meta_update( $name, callable $mutate, &$committed = null ) {
    $committed = false;
    $dir = acecrawl_sitemap_gen_dir();
    if ( '' === $dir ) {
        return array();
    }
    $before = acecrawl_sitemap_gen_meta_get( $name );
    $fh = @fopen( $dir . '/.lock-meta', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    if ( ! $fh ) {
        $fh = @fopen( $dir . '/.lock-meta', 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    }
    if ( ! $fh ) {
        acecrawl_sitemap_gen_storage_error( 'metadata-lock-open' );
        return $before;
    }
    $locked = false;
    try {
        $locked = flock( $fh, LOCK_EX );
        if ( ! $locked ) {
            acecrawl_sitemap_gen_storage_error( 'metadata-lock-acquire' );
            return $before;
        }
        // Read again while locked: the snapshot taken before waiting may be stale.
        $file = $dir . '/' . $name . '.meta';
        if ( is_file( $file ) ) {
            $raw = @file_get_contents( $file );
            $before = is_string( $raw ) ? json_decode( $raw, true ) : null;
            if ( ! is_array( $before ) ) {
                $json = acecrawl_json_array_result( $raw );
                acecrawl_sitemap_gen_storage_error( 'metadata-invalid-existing-record', $json['error'] ?: array() );
                return array();
            }
        } else {
            $before = array();
        }
        $value = (array) $mutate( $before );
        $json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
        if ( ! acecrawl_sitemap_gen_save_bytes( $file, $json ) ) {
            acecrawl_sitemap_gen_storage_error( 'metadata-save' );
            return $before;
        }
        $committed = true;
        return $value;
    } finally {
        if ( $locked ) {
            flock( $fh, LOCK_UN );
        }
        fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- locked, atomic write inside a private plugin directory; WP_Filesystem cannot flock or rename atomically.
    }
}

/* ------------------------------------------------------------ Dirty tracking */

function acecrawl_sitemap_gen_seqs() {
    $seqs = acecrawl_sitemap_gen_meta_get( ACECRAWL_SITEMAP_GEN_SEQ_OPTION );
    $seqs['seq']    = (int) ( $seqs['seq'] ?? 0 );
    $seqs['scopes'] = isset( $seqs['scopes'] ) && is_array( $seqs['scopes'] ) ? $seqs['scopes'] : array();
    // Scope-wide marks only (a mark that named a key is partial), and per-key marks.
    $seqs['full']      = isset( $seqs['full'] ) && is_array( $seqs['full'] ) ? $seqs['full'] : array();
    $seqs['keys']      = isset( $seqs['keys'] ) && is_array( $seqs['keys'] ) ? $seqs['keys'] : array();
    $seqs['key_floor'] = (int) ( $seqs['key_floor'] ?? 0 );
    return $seqs;
}

/**
 * Mark scopes dirty. Collected per request and written once at shutdown, so an import that
 * saves a thousand posts costs one option write and one scheduled job.
 *
 * With $key, the mark is partial: the scope still moves (anything depending on the whole
 * scope goes stale), but a provider that tracks the scope per key only rebuilds that key.
 *
 * @param string|null $scope     Scope name, or null to flush only.
 * @param bool        $flush_now Write now instead of at shutdown.
 * @param string|null $key       Artifact key the change is confined to.
 */
function acecrawl_sitemap_gen_mark_dirty( $scope = 'all', $flush_now = false, $key = null ) {
    static $blogs = array();
    $blog_id = get_current_blog_id();
    if ( ! isset( $blogs[ $blog_id ] ) ) {
        $blogs[ $blog_id ] = array( 'pending' => array(), 'keys' => array(), 'hooked' => false );
    }
    $pending =& $blogs[ $blog_id ]['pending']; // scope => true for a scope-wide mark, false for partial.
    $keys    =& $blogs[ $blog_id ]['keys'];
    $hooked  =& $blogs[ $blog_id ]['hooked'];

    if ( ! acecrawl_sitemap_gen_enabled() ) {
        return;
    }

    if ( null !== $scope ) {
        $scope = (string) $scope;
        if ( null === $key || '' === (string) $key ) {
            $pending[ $scope ] = true;
        } else {
            $pending[ $scope ]       = ! empty( $pending[ $scope ] );
            $keys[ (string) $key ] = true;
        }
    }

    if ( ! $flush_now ) {
        if ( ! $hooked ) {
            $hooked = true;
            add_action( 'shutdown', function () use ( $blog_id ) {
                $switched = get_current_blog_id() !== $blog_id;
                if ( $switched ) {
                    switch_to_blog( $blog_id );
                }
                try {
                    acecrawl_sitemap_gen_mark_dirty( null, true );
                } finally {
                    if ( $switched ) {
                        restore_current_blog();
                    }
                }
            }, 1 );
        }
        return;
    }

    if ( empty( $pending ) ) {
        return;
    }

    $names     = $pending;
    $key_names = array_keys( $keys );
    $pending   = array();
    $keys      = array();

    acecrawl_sitemap_gen_meta_update( ACECRAWL_SITEMAP_GEN_SEQ_OPTION, function () use ( $names, $key_names ) {
        $seqs = acecrawl_sitemap_gen_seqs();
        // Millisecond clock as a floor keeps the sequence moving forward even if this record
        // is lost while older artifacts survive, so they can never look current by accident.
        $seqs['seq'] = max( $seqs['seq'] + 1, (int) floor( microtime( true ) * 1000 ) );
        foreach ( $names as $name => $full ) {
            $seqs['scopes'][ $name ] = $seqs['seq'];
            if ( $full ) {
                $seqs['full'][ $name ] = $seqs['seq'];
            }
        }
        foreach ( $key_names as $name ) {
            $seqs['keys'][ $name ] = $seqs['seq'];
        }
        // Scopes accumulate slowly (one per post type/taxonomy); keep the record small.
        if ( count( $seqs['scopes'] ) > 200 ) {
            arsort( $seqs['scopes'] );
            $seqs['scopes'] = array_slice( $seqs['scopes'], 0, 200, true );
            $seqs['full']   = array_intersect_key( $seqs['full'], $seqs['scopes'] );
        }
        // Keys are bounded by the number of pages, but cap them anyway. Dropping a key mark
        // must never let its artifact look current, so the newest dropped mark becomes a
        // floor every keyed artifact has to reach.
        $max_keys = (int) apply_filters( 'acecrawl_sitemap_generation_max_keys', 5000 );
        if ( count( $seqs['keys'] ) > $max_keys ) {
            arsort( $seqs['keys'] );
            $dropped           = array_slice( $seqs['keys'], $max_keys, null, true );
            $seqs['keys']      = array_slice( $seqs['keys'], 0, $max_keys, true );
            $seqs['key_floor'] = max( $seqs['key_floor'], (int) max( $dropped ) );
        }
        return $seqs;
    } );
    acecrawl_sitemap_gen_schedule();
}

/**
 * The scopes a provider's lists depend on. Core providers are mapped exactly; anything else
 * is assumed to depend on everything unless its owner says otherwise through the filter.
 */
function acecrawl_sitemap_gen_scopes_for( $provider, $subtype ) {
    if ( 'index' === $provider ) {
        $scopes = array( '*' );
    } elseif ( 'posts' === $provider ) {
        $scopes = array( 'posts:' . ( $subtype ? $subtype : 'post' ) );
    } elseif ( 'news' === $provider ) {
        $scopes = array( 'posts:post', 'news' );
    } elseif ( 'taxonomies' === $provider ) {
        $scopes = array( 'taxonomies:' . $subtype );
    } elseif ( 'users' === $provider || 'authors' === $provider ) {
        $scopes = array( 'users' );
    } else {
        $scopes = array( '*' );
    }

    $scopes   = (array) apply_filters( 'acecrawl_sitemap_generation_provider_scopes', $scopes, $provider, $subtype );
    $scopes[] = 'all';
    return array_values( array_unique( $scopes ) );
}

/**
 * Scopes this provider tracks per key rather than as a whole. A provider opts in when each
 * of its items always lands on the same key (stable page membership), and then reports the
 * key an item lives on through `acecrawl_sitemap_generation_post_key`.
 */
function acecrawl_sitemap_gen_keyed_scopes( $provider, $subtype ) {
    return array_values( (array) apply_filters( 'acecrawl_sitemap_generation_keyed_scopes', array(), (string) $provider, (string) $subtype ) );
}

/**
 * The sequence an artifact must have reached to be current.
 *
 * @param array      $scopes Scopes the artifact depends on.
 * @param array|null $seqs   Sequence record (read when omitted).
 * @param string     $key    The artifact's own key, for keyed scopes.
 * @param array      $keyed  Scopes tracked per key: only scope-wide marks and this key's
 *                           own marks count for them.
 */
function acecrawl_sitemap_gen_required_seq( array $scopes, ?array $seqs = null, $key = '', array $keyed = array() ) {
    $seqs = $seqs ? $seqs : acecrawl_sitemap_gen_seqs();
    if ( in_array( '*', $scopes, true ) ) {
        return $seqs['seq'];
    }

    $required = 0;
    foreach ( $scopes as $scope ) {
        if ( in_array( $scope, $keyed, true ) ) {
            $required = max( $required, (int) ( $seqs['full'][ $scope ] ?? 0 ), (int) ( $seqs['keys'][ $key ] ?? 0 ), (int) ( $seqs['key_floor'] ?? 0 ) );
            continue;
        }
        $required = max( $required, (int) ( $seqs['scopes'][ $scope ] ?? 0 ) );
    }
    return $required;
}

/** The sequence a stored artifact must have reached, from its key and meta. */
function acecrawl_sitemap_gen_artifact_required_seq( $key, array $meta, ?array $seqs = null ) {
    return acecrawl_sitemap_gen_required_seq(
        acecrawl_sitemap_gen_scopes_for( $meta['provider'], $meta['subtype'] ),
        $seqs,
        (string) $key,
        acecrawl_sitemap_gen_keyed_scopes( $meta['provider'], $meta['subtype'] )
    );
}

/**
 * Is this artifact due a rebuild? Behind its scopes, or simply older than the maximum age.
 * The age rule catches changes that fire no hook at all, such as a site's own exclusion
 * filter starting to drop an item, and the worker's oldest-first order spreads it out.
 */
function acecrawl_sitemap_gen_is_stale( array $artifact, ?array $seqs = null ) {
    if ( (int) $artifact['seq'] < acecrawl_sitemap_gen_artifact_required_seq( $artifact['key'], $artifact['meta'], $seqs ) ) {
        return true;
    }
    $max_age = (int) apply_filters( 'acecrawl_sitemap_generation_max_age', DAY_IN_SECONDS, $artifact['meta']['provider'], $artifact['meta']['subtype'] );
    return $max_age > 0 && (int) ( $artifact['built'] ?? 0 ) < time() - $max_age;
}

/** True while a generation build runs, so lower cache layers can step aside. */
function acecrawl_sitemap_gen_is_building() {
    return ! empty( $GLOBALS['acecrawl_sitemap_gen_building'] );
}

/**
 * Mark a post's sitemap dirty: just the page it lives on when its provider tracks pages,
 * otherwise the whole post type.
 */
function acecrawl_sitemap_gen_mark_post_dirty( $post ) {
    if ( ! ( $post instanceof WP_Post ) ) {
        return;
    }
    $key = apply_filters( 'acecrawl_sitemap_generation_post_key', null, $post );
    acecrawl_sitemap_gen_mark_dirty( 'posts:' . $post->post_type, false, is_string( $key ) && '' !== $key ? $key : null );
}

/* --------------------------------------------------------- Urgent removals */

/** Block stale lists until a full rebuild when the affected URLs are unknown. */
function acecrawl_sitemap_gen_hold_all() {
    if ( ! acecrawl_sitemap_gen_enabled() ) { return; }
    acecrawl_sitemap_gen_meta_update( ACECRAWL_SITEMAP_GEN_WITHHELD, function ( $withheld ) {
        $seq = acecrawl_sitemap_gen_seqs()['seq'] + 1;
        $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ] = max( (int) ( $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ] ?? 0 ), $seq );
        return $withheld;
    } );
    acecrawl_sitemap_gen_mark_dirty( 'all' );
}

/** Remove a URL from every served list straight away, stale or not. */
function acecrawl_sitemap_gen_withhold( $url ) {
    $url = acecrawl_sitemap_gen_normalise_loc( $url );
    if ( '' === $url || ! acecrawl_sitemap_gen_enabled() ) {
        return;
    }

    $withheld = acecrawl_sitemap_gen_meta_update( ACECRAWL_SITEMAP_GEN_WITHHELD, function ( $withheld ) use ( $url ) {
        $seq = acecrawl_sitemap_gen_seqs()['seq'] + 1;
        if ( isset( $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ] ) ) {
            // Once individual URLs cannot all be retained, no stale list is safe to serve.
            $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ] = max( (int) $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ], $seq );
            return $withheld;
        }
        $withheld[ $url ] = $seq;
        if ( count( $withheld ) > 2000 ) {
            return array( ACECRAWL_SITEMAP_GEN_OVERFLOW => $seq );
        }
        return $withheld;
    } );
    if ( isset( $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ] ) ) {
        // Every stored list must be rebuilt before the global safety hold can clear.
        acecrawl_sitemap_gen_mark_dirty( 'all' );
    }
}

function acecrawl_sitemap_gen_release( $url ) {
    $url = acecrawl_sitemap_gen_normalise_loc( $url );
    if ( '' !== $url && acecrawl_sitemap_gen_enabled() && isset( acecrawl_sitemap_gen_meta_get( ACECRAWL_SITEMAP_GEN_WITHHELD )[ $url ] ) ) {
        acecrawl_sitemap_gen_meta_update( ACECRAWL_SITEMAP_GEN_WITHHELD, function ( $withheld ) use ( $url ) {
            unset( $withheld[ $url ] );
            return $withheld;
        } );
    }
}

function acecrawl_sitemap_gen_normalise_loc( $url ) {
    $url = trim( (string) $url );
    return '' === $url ? '' : untrailingslashit( strtolower( preg_replace( '~^https?://~i', '', $url ) ) );
}

function acecrawl_sitemap_gen_filter_withheld( array $list ) {
    $withheld = acecrawl_sitemap_gen_meta_get( ACECRAWL_SITEMAP_GEN_WITHHELD );
    if ( empty( $withheld ) ) {
        return $list;
    }
    // Returning null makes the caller send 503 instead of exposing an untracked URL.
    if ( isset( $withheld[ ACECRAWL_SITEMAP_GEN_OVERFLOW ] ) ) {
        return null;
    }

    return array_values( array_filter( $list, function ( $entry ) use ( $withheld ) {
        return ! isset( $entry['loc'], $withheld[ acecrawl_sitemap_gen_normalise_loc( $entry['loc'] ) ] );
    } ) );
}

/** A post's public URL as it was while published (works after the status has changed). */
function acecrawl_sitemap_gen_published_permalink( $post ) {
    $copy              = clone $post;
    $copy->post_status = 'publish';
    $copy->post_name   = preg_replace( '/__trashed(-\d+)?$/', '', (string) $copy->post_name );
    return get_permalink( $copy );
}

function acecrawl_sitemap_gen_on_transition( $new_status, $old_status, $post ) {
    if ( ! ( $post instanceof WP_Post ) || $new_status === $old_status || ! acecrawl_sitemap_is_public_sitemap_post( $post ) ) {
        return;
    }

    if ( 'publish' === $old_status ) {
        acecrawl_sitemap_gen_withhold( acecrawl_sitemap_gen_published_permalink( $post ) );
    } elseif ( 'publish' === $new_status ) {
        acecrawl_sitemap_gen_release( get_permalink( $post ) );
    }
}
add_action( 'transition_post_status', 'acecrawl_sitemap_gen_on_transition', 5, 3 );

function acecrawl_sitemap_gen_on_before_delete( $post_id ) {
    $post = get_post( $post_id );
    if ( $post && 'publish' === $post->post_status && acecrawl_sitemap_is_public_sitemap_post( $post ) ) {
        acecrawl_sitemap_gen_withhold( get_permalink( $post ) );
        acecrawl_sitemap_gen_mark_post_dirty( $post );
    }
}
add_action( 'before_delete_post', 'acecrawl_sitemap_gen_on_before_delete', 5 );
add_action( 'wp_trash_post', 'acecrawl_sitemap_gen_on_before_delete', 5 );

function acecrawl_sitemap_gen_on_noindex_meta( $meta_id, $post_id, $meta_key, $meta_value ) {
    if ( ! in_array( $meta_key, array_merge( acecrawl_noindex_post_keys(), acecrawl_noindex_post_advanced_keys() ), true ) ) {
        return;
    }

    $post = get_post( $post_id );
    if ( ! $post || 'publish' !== $post->post_status ) {
        return;
    }

    // Re-read all keys: deleting one flag must not release another active flag.
    $noindex = acecrawl_has_protective_noindex( $post_id, 'post' );
    if ( $noindex ) {
        acecrawl_sitemap_gen_withhold( get_permalink( $post ) );
    } else {
        acecrawl_sitemap_gen_release( get_permalink( $post ) );
    }
    acecrawl_sitemap_gen_mark_post_dirty( $post );
}
add_action( 'added_post_meta', 'acecrawl_sitemap_gen_on_noindex_meta', 10, 4 );
add_action( 'updated_post_meta', 'acecrawl_sitemap_gen_on_noindex_meta', 10, 4 );
add_action( 'deleted_post_meta', 'acecrawl_sitemap_gen_on_noindex_meta', 10, 4 );

/** Keep taxonomy artifacts in sync when either Crawl noindex key changes. */
function acecrawl_sitemap_gen_on_term_noindex_meta( $meta_id, $term_id, $meta_key, $meta_value ) {
    if ( ! in_array( $meta_key, acecrawl_noindex_term_keys(), true ) ) { return; }
    $term = (int) $term_id > 0 ? get_term( $term_id ) : null;
    if ( ! ( $term instanceof WP_Term ) ) { acecrawl_sitemap_gen_hold_all(); return; }
    $link = get_term_link( $term );
    if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) { acecrawl_sitemap_gen_hold_all(); return; }
    if ( acecrawl_has_protective_noindex( $term->term_id, 'term', $term->taxonomy ) ) {
        acecrawl_sitemap_gen_withhold( $link );
    } else {
        acecrawl_sitemap_gen_release( $link );
    }
    acecrawl_sitemap_gen_mark_dirty( 'taxonomies:' . $term->taxonomy );
}
add_action( 'added_term_meta', 'acecrawl_sitemap_gen_on_term_noindex_meta', 10, 4 );
add_action( 'updated_term_meta', 'acecrawl_sitemap_gen_on_term_noindex_meta', 10, 4 );
add_action( 'deleted_term_meta', 'acecrawl_sitemap_gen_on_term_noindex_meta', 10, 4 );

function acecrawl_sitemap_gen_on_pre_delete_term( $term_id, $taxonomy ) {
    $link = get_term_link( (int) $term_id, $taxonomy );
    if ( ! is_wp_error( $link ) ) {
        acecrawl_sitemap_gen_withhold( $link );
    }
    acecrawl_sitemap_gen_mark_dirty( 'taxonomies:' . $taxonomy );
}
add_action( 'pre_delete_term', 'acecrawl_sitemap_gen_on_pre_delete_term', 5, 2 );

function acecrawl_sitemap_gen_on_term_change( $term_id, $tt_id, $taxonomy ) {
    acecrawl_sitemap_gen_mark_dirty( 'taxonomies:' . $taxonomy );
}
add_action( 'created_term', 'acecrawl_sitemap_gen_on_term_change', 20, 3 );
add_action( 'edited_term', 'acecrawl_sitemap_gen_on_term_change', 20, 3 );

function acecrawl_sitemap_gen_on_post_change( $post_id, $post = null ) {
    $post = $post instanceof WP_Post ? $post : get_post( $post_id );
    if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) || ! acecrawl_sitemap_is_public_sitemap_post( $post ) ) {
        return;
    }
    acecrawl_sitemap_gen_mark_post_dirty( $post );
}

function acecrawl_sitemap_gen_on_post_transition( $new_status, $old_status, $post ) {
    if ( $new_status !== $old_status && ( 'publish' === $new_status || 'publish' === $old_status ) ) {
        acecrawl_sitemap_gen_on_post_change( $post->ID, $post );
    }
}
add_action( 'transition_post_status', 'acecrawl_sitemap_gen_on_post_transition', 20, 3 );

function acecrawl_sitemap_gen_on_post_save( $post_id, $post, $update ) {
    if ( $update && $post instanceof WP_Post && 'publish' === $post->post_status ) {
        acecrawl_sitemap_gen_on_post_change( $post_id, $post );
    }
}
add_action( 'save_post', 'acecrawl_sitemap_gen_on_post_save', 20, 3 );

function acecrawl_sitemap_gen_on_user_change() {
    acecrawl_sitemap_gen_mark_dirty( 'users' );
}
add_action( 'user_register', 'acecrawl_sitemap_gen_on_user_change', 20, 0 );
add_action( 'profile_update', 'acecrawl_sitemap_gen_on_user_change', 20, 0 );
add_action( 'deleted_user', 'acecrawl_sitemap_gen_on_user_change', 20, 0 );

// Settings or permalink changes alter every URL.
add_action( 'update_option_permalink_structure', function () { acecrawl_sitemap_gen_mark_dirty( 'all' ); } );
add_action( 'update_option_acecrawl_sitemap_options', function ( $old, $new ) {
    $policy = array( 'news_months' => true, 'news_terms' => true );
    $news_only = is_array( $old ) && is_array( $new )
        && array_diff_key( $old, $policy ) == array_diff_key( $new, $policy );
    acecrawl_sitemap_gen_mark_dirty( $news_only ? 'news' : 'all' );
}, 10, 2 );

/* ------------------------------------------------------------------ Reading */

/**
 * The list for a key, served from the last good artifact.
 *
 * Stale artifacts are served as they are and the worker is scheduled; only a key that has
 * never been built is built in the foreground, by one request at a time. Returns null when
 * nothing can be served yet (the caller answers 503), which is never confused with an
 * empty sitemap.
 *
 * @param string   $key     Artifact key.
 * @param array    $meta    provider, subtype, page.
 * @param callable $builder Builds the list.
 * @return array|null
 */
function acecrawl_sitemap_gen_get( $key, array $meta, callable $builder ) {
    $signature = acecrawl_sitemap_gen_policy_signature( $meta['provider'] );
    $artifact = acecrawl_sitemap_gen_read_for_policy( $key, $signature );

    if ( $artifact ) {
        $grace = (int) apply_filters( 'acecrawl_sitemap_generation_gone_grace', HOUR_IN_SECONDS );
        if ( ! empty( $artifact['gone'] ) && time() - (int) $artifact['gone'] > $grace ) {
            acecrawl_sitemap_gen_note( 'gone' );
            return array();
        }

        if ( acecrawl_sitemap_gen_is_stale( $artifact ) ) {
            acecrawl_sitemap_gen_note( 'stale' );
            $worker_home = acecrawl_sitemap_gen_state()['worker_home'] ?? home_url( '/' );
            if ( $worker_home === home_url( '/' ) ) {
                acecrawl_sitemap_gen_schedule();
            } else {
                // This host's lists are not the worker's to rebuild (it runs under the main
                // home URL), so one request refreshes it; the rest keep getting the stale copy.
                $lock = acecrawl_sitemap_gen_lock( 'key-' . md5( $key ) );
                if ( $lock ) {
                    try {
                        $artifact = acecrawl_sitemap_gen_build( $key, $meta, $builder ) ?: $artifact;
                    } finally {
                        acecrawl_sitemap_gen_unlock( $lock );
                    }
                }
            }
        } else {
            acecrawl_sitemap_gen_note( 'fresh' );
        }

        return acecrawl_sitemap_gen_filter_withheld( $artifact['data'] );
    }

    // Never built: one foreground builder, everyone else waits briefly for its result.
    $lock = acecrawl_sitemap_gen_lock( 'key-' . md5( $key ) );
    if ( ! $lock ) {
        for ( $i = 0; $i < 12; $i++ ) {
            usleep( 250000 );
            clearstatcache();
            $artifact = acecrawl_sitemap_gen_read_for_policy( $key, $signature );
            if ( $artifact ) {
                acecrawl_sitemap_gen_note( 'waited' );
                return acecrawl_sitemap_gen_filter_withheld( $artifact['data'] );
            }
        }
        acecrawl_sitemap_gen_note( 'unavailable' );
        return null;
    }

    try {
        clearstatcache();
        $artifact = acecrawl_sitemap_gen_read_for_policy( $key, $signature );
        if ( ! $artifact ) {
            $artifact = acecrawl_sitemap_gen_build( $key, $meta, $builder );
        }
    } finally {
        acecrawl_sitemap_gen_unlock( $lock );
    }

    acecrawl_sitemap_gen_note( 'cold' );
    return $artifact ? acecrawl_sitemap_gen_filter_withheld( $artifact['data'] ) : null;
}

/**
 * Build and publish one artifact. Callers hold the key lock. Returns the artifact now in
 * place (which may be the previous one when the build failed) or null.
 */
function acecrawl_sitemap_gen_build( $key, array $meta, callable $builder ) {
    $seqs     = acecrawl_sitemap_gen_seqs();
    $signature = acecrawl_sitemap_gen_policy_signature( $meta['provider'] );
    $previous = acecrawl_sitemap_gen_read_for_policy( $key, $signature );
    $started  = microtime( true );
    $queries  = function_exists( 'get_num_queries' ) ? get_num_queries() : 0;

    // Lower cache layers (the powertools object cache) must not hand a rebuild the list it
    // is replacing: that stored a stale list under a current sequence.
    $was_building                       = acecrawl_sitemap_gen_is_building();
    $GLOBALS['acecrawl_sitemap_gen_building'] = true;
    try {
        $data = call_user_func( $builder );
    } catch ( Throwable $e ) {
        acecrawl_sitemap_gen_record_failure( $key, 'exception', get_class( $e ) );
        return $previous;
    } finally {
        $GLOBALS['acecrawl_sitemap_gen_building'] = $was_building;
    }

    if ( ! acecrawl_sitemap_gen_is_valid_list( $data, $meta ) ) {
        acecrawl_sitemap_gen_record_failure( $key, 'invalid' );
        return $previous;
    }

    // Nothing to keep for a page that never had content (a mistyped or out-of-range page
    // number): answer empty without storing it, so requests cannot fill the disk.
    if ( empty( $data ) && ! $previous ) {
        return array( 'seq' => $seqs['seq'], 'gone' => 0, 'data' => array() );
    }

    $artifact = array(
        'policy' => $signature,
        'format' => ACECRAWL_SITEMAP_GEN_FORMAT,
        'seq'    => $seqs['seq'],
        'key'    => $key,
        'home'   => home_url( '/' ),
        'meta'   => $meta,
        'built'  => time(),
        'ms'     => (int) round( ( microtime( true ) - $started ) * 1000 ),
        'q'      => ( function_exists( 'get_num_queries' ) ? get_num_queries() : 0 ) - $queries,
        'gone'   => 0,
        'data'   => array_values( $data ),
    );

    // A list that has emptied keeps its last contents for a grace period, so an index a
    // crawler fetched a moment ago never points at a page that has already vanished.
    if ( empty( $data ) && $previous && ! empty( $previous['data'] ) ) {
        $artifact['gone'] = ! empty( $previous['gone'] ) ? (int) $previous['gone'] : time();
        $artifact['data'] = $previous['data'];
    }

    if ( ! acecrawl_sitemap_gen_write( $artifact ) ) {
        acecrawl_sitemap_gen_record_failure( $key, 'write' );
        clearstatcache();
        return acecrawl_sitemap_gen_read_for_policy( $key, $signature );
    }

    acecrawl_sitemap_gen_clear_failure( $key );

    // Page caches in front of the site keep the XML they served from the old list until
    // told otherwise. Only a change in what is served needs them dropped.
    if ( ! $previous || ( $previous['data'] ?? null ) !== $artifact['data'] ) {
        acecrawl_sitemap_gen_purge_downstream( $key, $meta );
    }

    return $artifact;
}

function acecrawl_sitemap_gen_is_valid_list( $data, array $meta ) {
    if ( ! is_array( $data ) ) {
        return false;
    }

    foreach ( $data as $entry ) {
        if ( ! is_array( $entry ) || empty( $entry['loc'] ) || ! is_string( $entry['loc'] ) ) {
            return false;
        }
    }

    // The index is never legitimately empty while sitemaps are enabled.
    return ! ( 'index' === $meta['provider'] && empty( $data ) );
}

function acecrawl_sitemap_gen_index_key() {
    return 'index';
}

function acecrawl_sitemap_gen_url_key( $provider, $subtype, $page ) {
    return sprintf( 'url|%s|%s|%d', sanitize_key( (string) $provider ), sanitize_key( (string) $subtype ), (int) $page );
}

/** Build a list for stored meta. Used by the worker, which has no request context. */
function acecrawl_sitemap_gen_builder_for( array $meta ) {
    $server = wp_sitemaps_get_server();
    if ( 'index' === $meta['provider'] ) {
        return function () use ( $server ) {
            return $server->index->get_sitemap_list();
        };
    }

    $provider = $server->registry->get_provider( $meta['provider'] );
    if ( ! $provider ) {
        return null;
    }

    return function () use ( $provider, $meta ) {
        return $provider->get_url_list( (int) $meta['page'], (string) $meta['subtype'] );
    };
}

/* --------------------------------------------------------- Downstream caches */

/**
 * Every public URL that serves an artifact. Page caches key on the URL, so the legacy core
 * name and the clean Powertools route are separate copies and both have to go.
 */
function acecrawl_sitemap_gen_public_urls( $key, array $meta ) {
    $urls = array();

    if ( 'index' === $meta['provider'] ) {
        $urls[] = acecrawl_core_sitemap_index_url();
        $urls[] = home_url( '/sitemap.xml' );
    } elseif ( function_exists( 'wp_sitemaps_get_server' ) ) {
        $provider = wp_sitemaps_get_server()->registry->get_provider( $meta['provider'] );
        if ( $provider ) {
            $page   = max( 1, (int) $meta['page'] );
            $core   = $provider->get_sitemap_url( (string) $meta['subtype'], $page );
            $urls[] = $core;
            if ( function_exists( 'acecrawl_sitemap_custom_loc_for_entry' ) ) {
                $entry  = acecrawl_sitemap_custom_loc_for_entry( array( 'loc' => $core ), $meta['provider'], $meta['subtype'], $page );
                $urls[] = is_array( $entry ) ? ( $entry['loc'] ?? '' ) : '';
            }
        }
    }

    $urls = (array) apply_filters( 'acecrawl_sitemap_generation_public_urls', $urls, $key, $meta );

    return array_values( array_unique( array_filter( $urls, function ( $url ) {
        return is_string( $url ) && '' !== $url;
    } ) ) );
}

/**
 * Drop downstream copies of an artifact that changed. Ace Redis Cache purges its page cache
 * through its public action and mirrors that to Varnish when one sits in front of the site;
 * any other cache layer can listen for acecrawl_sitemap_generation_artifact_changed.
 */
function acecrawl_sitemap_gen_purge_downstream( $key, array $meta ) {
    $urls = acecrawl_sitemap_gen_public_urls( $key, $meta );
    foreach ( $urls as $url ) {
        acecrawl_purge_cached_url( $url );
    }
    do_action( 'acecrawl_sitemap_generation_artifact_changed', $key, $meta, $urls );
}

/* ------------------------------------------------------------------- Worker */

function acecrawl_sitemap_gen_schedule( $delay = null ) {
    if ( wp_next_scheduled( ACECRAWL_SITEMAP_GEN_HOOK ) ) {
        return;
    }

    // Coalesce a burst of edits into one pass. The first dirty mark sets the time and later
    // ones never push it back, so continuous edits cannot starve publication.
    $delay = null === $delay ? (int) apply_filters( 'acecrawl_sitemap_generation_delay', MINUTE_IN_SECONDS ) : (int) $delay;
    wp_schedule_single_event( time() + max( 1, $delay ), ACECRAWL_SITEMAP_GEN_HOOK );
}

function acecrawl_sitemap_gen_state() {
    return acecrawl_sitemap_gen_meta_get( ACECRAWL_SITEMAP_GEN_STATE );
}

/** Apply a change to the worker state under the meta lock. */
function acecrawl_sitemap_gen_update_state( callable $mutate ) {
    return acecrawl_sitemap_gen_meta_update( ACECRAWL_SITEMAP_GEN_STATE, $mutate );
}

function acecrawl_sitemap_gen_record_failure( $key, $category, $detail = '' ) {
    $wait = 0;
    acecrawl_sitemap_gen_update_state( function ( $state ) use ( $key, $category, $detail, &$wait ) {
        $failures = isset( $state['failures'] ) && is_array( $state['failures'] ) ? $state['failures'] : array();
        $count    = (int) ( $failures[ $key ]['n'] ?? 0 ) + 1;
        // Exponential backoff with jitter, capped at an hour.
        $wait     = min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( $count - 1, 6 ) ) ) + wp_rand( 0, 30 );

        $failures[ $key ] = array( 'n' => $count, 'next' => time() + $wait, 'cat' => $category );
        if ( count( $failures ) > 200 ) {
            $failures = array_slice( $failures, -200, null, true );
        }

        $state['failures']     = $failures;
        $state['last_failure'] = array( 'at' => time(), 'cat' => $category, 'detail' => substr( (string) $detail, 0, 80 ) );
        return $state;
    } );

    static $logged = 0;
    if ( $logged++ < 3 ) {
        error_log( sprintf( 'Ace-Crawl-Enhancer sitemap build failed: %s (%s%s), retry in %ds', $category, strtok( $key, '|' ), $detail ? ' ' . $detail : '', $wait ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log for a background failure the site owner needs to see.
    }
}

function acecrawl_sitemap_gen_clear_failure( $key ) {
    if ( isset( acecrawl_sitemap_gen_state()['failures'][ $key ] ) ) {
        acecrawl_sitemap_gen_update_state( function ( $state ) use ( $key ) {
            unset( $state['failures'][ $key ] );
            return $state;
        } );
    }
}

/**
 * Scan the store for stale artifacts belonging to this home URL.
 *
 * @return array{dirty: array, total: int, min_seq: int}
 */
function acecrawl_sitemap_gen_scan() {
    $seqs     = acecrawl_sitemap_gen_seqs();
    $state    = acecrawl_sitemap_gen_state();
    $home     = home_url( '/' );
    $dirty    = array();
    $total    = 0;
    $min_seq  = PHP_INT_MAX;
    $grace    = (int) apply_filters( 'acecrawl_sitemap_generation_gone_grace', HOUR_IN_SECONDS );

    foreach ( (array) glob( acecrawl_sitemap_gen_dir() . '/*.json' ) as $file ) {
        $artifact = acecrawl_sitemap_gen_read_header( $file );
        if ( ! $artifact ) {
            continue;
        }

        if ( $artifact['home'] !== $home ) {
            continue; // Another host's artifacts; rebuilt by its own requests.
        }

        if ( ! empty( $artifact['gone'] ) && time() - (int) $artifact['gone'] > $grace * 2 ) {
            wp_delete_file( $file );
            continue;
        }

        $total++;
        $min_seq  = min( $min_seq, (int) $artifact['seq'] );
        $meta     = $artifact['meta'];
        if ( ! acecrawl_sitemap_gen_is_stale( $artifact, $seqs ) ) {
            continue;
        }

        // The index depends on every change, and on some sites it is the costliest list to
        // build, so it is refreshed at most every few minutes however busy the site is. Other
        // expensive providers can ask for the same through acecrawl_sitemap_generation_min_age.
        $min_age = 'index' === $meta['provider']
            ? (int) apply_filters( 'acecrawl_sitemap_generation_index_min_age', 5 * MINUTE_IN_SECONDS )
            : 0;
        $min_age    = (int) apply_filters( 'acecrawl_sitemap_generation_min_age', $min_age, $meta['provider'], $meta['subtype'] );
        $not_before = $min_age > 0 ? (int) $artifact['built'] + $min_age : 0;

        $failure = $state['failures'][ $artifact['key'] ] ?? null;
        if ( $failure ) {
            $not_before = max( $not_before, (int) $failure['next'] );
        }

        $dirty[] = array(
            'key'        => $artifact['key'],
            'meta'       => $meta,
            'waiting'    => $not_before > time(),
            'not_before' => $not_before,
            'order'      => 'index' === $meta['provider'] ? 1 : 0,
            'seq'        => (int) $artifact['seq'],
        );
    }

    // Pages first, the index last, so a new index only ever points at rebuilt pages. Within
    // that, oldest first: sorting by key rebuilt the same alphabetically early pages on every
    // pass of a busy site while the rest never came round.
    usort( $dirty, function ( $a, $b ) {
        return $a['order'] <=> $b['order'] ?: ( $a['seq'] <=> $b['seq'] ?: strcmp( $a['key'], $b['key'] ) );
    } );

    return array( 'dirty' => $dirty, 'total' => $total, 'min_seq' => PHP_INT_MAX === $min_seq ? 0 : $min_seq );
}

/**
 * One bounded pass of the worker: rebuild stale artifacts until the time, memory or count
 * budget runs out, then yield and reschedule. One worker per site; an optional host-wide
 * lock serialises several sites on one machine.
 *
 * @return array Summary of the pass.
 */
function acecrawl_sitemap_gen_run( $args = array() ) {
    $summary = array( 'built' => 0, 'failed' => 0, 'remaining' => 0, 'skipped' => '' );

    if ( ! acecrawl_sitemap_gen_enabled() ) {
        $summary['skipped'] = 'disabled';
        return $summary;
    }

    $state = acecrawl_sitemap_gen_state();
    if ( ! empty( $state['paused'] ) && empty( $args['force'] ) ) {
        $summary['skipped'] = 'paused';
        return $summary;
    }

    $worker = acecrawl_sitemap_gen_lock( 'worker' );
    if ( ! $worker ) {
        $summary['skipped'] = 'busy';
        return $summary;
    }

    // Optional host-wide budget: an operator points every site at one shared lock file.
    $shared      = null;
    $shared_path = (string) apply_filters( 'acecrawl_sitemap_generation_shared_lock', defined( 'ACECRAWL_SITEMAP_SHARED_LOCK' ) ? ACECRAWL_SITEMAP_SHARED_LOCK : '' );
    if ( '' !== $shared_path ) {
        $shared = acecrawl_sitemap_gen_lock( 'shared', $shared_path );
        if ( ! $shared ) {
            acecrawl_sitemap_gen_unlock( $worker );
            acecrawl_sitemap_gen_schedule( wp_rand( 30, 90 ) );
            $summary['skipped'] = 'host-busy';
            return $summary;
        }
    }

    $next_due     = 0;
    $time_budget  = (float) apply_filters( 'acecrawl_sitemap_generation_time_budget', 20 );
    $max_builds   = (int) apply_filters( 'acecrawl_sitemap_generation_batch_size', 50 );
    $memory_limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
    $started      = microtime( true );

    try {
        // Providers keep their own bookkeeping current first (stable page maps split or
        // rebalance here), so the scan sees the marks that produces.
        do_action( 'acecrawl_sitemap_generation_before_pass' );
        acecrawl_sitemap_gen_mark_dirty( null, true );

        $scan = acecrawl_sitemap_gen_scan();
        foreach ( $scan['dirty'] as $item ) {
            if ( $item['waiting'] && empty( $args['force'] ) ) {
                $next_due = $next_due ? min( $next_due, $item['not_before'] ) : $item['not_before'];
                $summary['deferred'] = ( $summary['deferred'] ?? 0 ) + 1;
                continue;
            }

            if ( $summary['built'] + $summary['failed'] >= $max_builds
                || microtime( true ) - $started > $time_budget
                || ( $memory_limit > 0 && memory_get_usage( true ) > 0.8 * $memory_limit ) ) {
                $summary['remaining']++;
                continue;
            }

            $builder = acecrawl_sitemap_gen_builder_for( $item['meta'] );
            if ( ! $builder ) {
                wp_delete_file( acecrawl_sitemap_gen_file( $item['key'] ) ); // Provider gone or disabled.
                continue;
            }

            $lock = acecrawl_sitemap_gen_lock( 'key-' . md5( $item['key'] ) );
            if ( ! $lock ) {
                $summary['remaining']++;
                continue;
            }

            try {
                $before = acecrawl_sitemap_gen_read( $item['key'] );
                $after  = acecrawl_sitemap_gen_build( $item['key'], $item['meta'], $builder );
                // A max-age rebuild with no new marks keeps its sequence, so a newer build time counts too.
                if ( $after && ( ! $before || (int) $after['seq'] > (int) $before['seq'] || (int) ( $after['built'] ?? 0 ) > (int) ( $before['built'] ?? 0 ) ) ) {
                    $summary['built']++;
                } else {
                    $summary['failed']++;
                }
            } finally {
                acecrawl_sitemap_gen_unlock( $lock );
            }
        }

        // Withheld URLs can go once every artifact was rebuilt after they were withheld.
        if ( acecrawl_sitemap_gen_meta_get( ACECRAWL_SITEMAP_GEN_WITHHELD ) && 0 === $summary['remaining'] && 0 === $summary['failed'] && empty( $summary['deferred'] ) ) {
            $min_seq = acecrawl_sitemap_gen_scan()['min_seq'];
            acecrawl_sitemap_gen_meta_update( ACECRAWL_SITEMAP_GEN_WITHHELD, function ( $withheld ) use ( $min_seq ) {
                return array_filter( $withheld, function ( $seq, $key ) use ( $min_seq ) {
                    // A full rebuild at the overflow sequence is sufficient to lift the hold.
                    return ACECRAWL_SITEMAP_GEN_OVERFLOW === $key ? (int) $seq > $min_seq : (int) $seq >= $min_seq;
                }, ARRAY_FILTER_USE_BOTH );
            } );
        }

        // Tidy temp files left by a process that died mid-write.
        foreach ( array_merge( (array) glob( acecrawl_sitemap_gen_dir() . '/.*.tmp' ), (array) glob( acecrawl_sitemap_gen_dir() . '/.ace-sitemap-*' ) ) as $tmp ) {
            if ( @filemtime( $tmp ) < time() - HOUR_IN_SECONDS ) {
                wp_delete_file( $tmp );
            }
        }
    } finally {
        acecrawl_sitemap_gen_update_state( function ( $state ) use ( $summary, $started ) {
            $state['worker_home'] = home_url( '/' );
            $state['last_run'] = array(
                'at'        => time(),
                'ms'        => (int) round( ( microtime( true ) - $started ) * 1000 ),
                'built'     => $summary['built'],
                'failed'    => $summary['failed'],
                'remaining' => $summary['remaining'],
                'peak_mb'   => round( memory_get_peak_usage( true ) / 1048576, 1 ),
            );
            if ( $summary['built'] && ! $summary['failed'] ) {
                $state['last_success'] = time();
            }
            return $state;
        } );

        acecrawl_sitemap_gen_unlock( $shared );
        acecrawl_sitemap_gen_unlock( $worker );
    }

    if ( $summary['remaining'] > 0 ) {
        acecrawl_sitemap_gen_schedule( (int) apply_filters( 'acecrawl_sitemap_generation_yield', 30 ) );
    } elseif ( $next_due ) {
        // Only held-back work (index minimum age, retry backoff): come back when it is due.
        acecrawl_sitemap_gen_schedule( max( 1, $next_due - time() ) );
    }

    if ( $summary['built'] > 0 || $summary['failed'] > 0 ) {
        error_log( sprintf( 'Ace-Crawl-Enhancer sitemap pass: built %d, failed %d, remaining %d, %dms', $summary['built'], $summary['failed'], $summary['remaining'], (int) round( ( microtime( true ) - $started ) * 1000 ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log for a background failure the site owner needs to see.
    }

    return $summary;
}
add_action( ACECRAWL_SITEMAP_GEN_HOOK, 'acecrawl_sitemap_gen_run' );

/* ------------------------------------------------------------- Diagnostics */

/** Per-request serve outcome, as a response header and an object-cache counter. */
function acecrawl_sitemap_gen_note( $outcome ) {
    if ( ! headers_sent() ) {
        header( 'X-Ace-Sitemap: ' . $outcome, false );
    }
    if ( wp_using_ext_object_cache() ) {
        // get + set: some object-cache drop-ins cannot incr their wrapped values. Approximate
        // under concurrency, which is fine for a diagnostic count.
        wp_cache_set( 'serve_' . $outcome, (int) wp_cache_get( 'serve_' . $outcome, 'acecrawl_sitemap_stats' ) + 1, 'acecrawl_sitemap_stats', DAY_IN_SECONDS );
    }
}

function acecrawl_sitemap_gen_status() {
    $state = acecrawl_sitemap_gen_state();
    $scan  = acecrawl_sitemap_gen_enabled() ? acecrawl_sitemap_gen_scan() : array( 'dirty' => array(), 'total' => 0 );
    $seqs  = acecrawl_sitemap_gen_seqs();

    $counts = array();
    foreach ( array( 'fresh', 'stale', 'cold', 'waited', 'unavailable', 'gone' ) as $outcome ) {
        $counts[ $outcome ] = wp_using_ext_object_cache() ? (int) wp_cache_get( 'serve_' . $outcome, 'acecrawl_sitemap_stats' ) : null;
    }

    $worker_busy = false;
    if ( acecrawl_sitemap_gen_enabled() ) {
        $probe = acecrawl_sitemap_gen_lock( 'worker' );
        $worker_busy = ! $probe;
        acecrawl_sitemap_gen_unlock( $probe );
    }

    return array(
        'enabled'      => acecrawl_sitemap_gen_enabled(),
        'store'        => acecrawl_sitemap_gen_enabled() ? 'uploads/' . basename( dirname( acecrawl_sitemap_gen_dir() ) ) . '/' . preg_replace( '/^(sitemaps-).+$/', '$1(private)', basename( acecrawl_sitemap_gen_dir() ) ) : 'unavailable (object cache fallback)',
        'paused'       => ! empty( $state['paused'] ),
        'sequence'     => $seqs['seq'],
        'artifacts'    => $scan['total'],
        'stale'        => count( $scan['dirty'] ),
        'backing_off'  => count( array_filter( $scan['dirty'], function ( $d ) { return $d['waiting']; } ) ),
        'withheld'     => count( acecrawl_sitemap_gen_meta_get( ACECRAWL_SITEMAP_GEN_WITHHELD ) ),
        'worker_busy'  => $worker_busy,
        'next_run'     => wp_next_scheduled( ACECRAWL_SITEMAP_GEN_HOOK ),
        'last_run'     => $state['last_run'] ?? null,
        'last_success' => $state['last_success'] ?? null,
        'last_failure' => $state['last_failure'] ?? null,
        'host_lock'    => (string) apply_filters( 'acecrawl_sitemap_generation_shared_lock', defined( 'ACECRAWL_SITEMAP_SHARED_LOCK' ) ? ACECRAWL_SITEMAP_SHARED_LOCK : '' ) !== '' ? 'configured' : 'off (per-site only)',
        'served'       => $counts,
    );
}

function acecrawl_sitemap_gen_set_paused( $paused ) {
    acecrawl_sitemap_gen_update_state( function ( $state ) use ( $paused ) {
        $state['paused'] = (bool) $paused;
        return $state;
    } );
    if ( ! $paused ) {
        acecrawl_sitemap_gen_schedule( 1 );
    }
}

function acecrawl_sitemap_gen_retry_failures() {
    acecrawl_sitemap_gen_update_state( function ( $state ) {
        $state['failures'] = array();
        return $state;
    } );
    acecrawl_sitemap_gen_schedule( 1 );
}

function acecrawl_sitemap_gen_render_status_panel() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    $s    = acecrawl_sitemap_gen_status();
    $when = function ( $ts ) {
        return $ts ? esc_html( human_time_diff( (int) $ts ) . ( $ts > time() ? ' from now' : ' ago' ) ) : '&ndash;';
    };

    echo '<h2>Background regeneration</h2>';
    if ( ! $s['enabled'] ) {
        echo '<p>No writable sitemap store, so sitemaps use the object cache only. Check that uploads is writable or set <code>acecrawl_sitemap_generation_dir</code>.</p>';
        return;
    }

    $rows = array(
        'Status'          => $s['paused'] ? 'Paused' : ( $s['worker_busy'] ? 'Rebuilding now' : 'Idle' ),
        'Lists stored'    => (int) $s['artifacts'],
        'Waiting rebuild' => (int) $s['stale'] . ( $s['backing_off'] ? ' (' . (int) $s['backing_off'] . ' retrying later)' : '' ),
        'Withheld URLs'   => (int) $s['withheld'],
        'Next pass'       => $s['next_run'] && $s['next_run'] <= time() ? 'Due now (runs on the next WP-Cron tick)' : $when( $s['next_run'] ),
        'Last pass'       => $s['last_run'] ? $when( $s['last_run']['at'] ) . sprintf( ' &middot; built %d, failed %d, %d ms, %s MB peak', $s['last_run']['built'], $s['last_run']['failed'], $s['last_run']['ms'], esc_html( $s['last_run']['peak_mb'] ) ) : '&ndash;',
        'Last success'    => $when( $s['last_success'] ),
        'Last failure'    => $s['last_failure'] ? $when( $s['last_failure']['at'] ) . ' &middot; ' . esc_html( $s['last_failure']['cat'] ) : '&ndash;',
        'Host-wide limit' => esc_html( $s['host_lock'] ),
    );

    echo '<table class="widefat striped" style="max-width:720px"><tbody>';
    foreach ( $rows as $label => $value ) {
        echo '<tr><th scope="row" style="width:180px">' . esc_html( $label ) . '</th><td>' . wp_kses_post( $value ) . '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<form method="post" style="margin-top:12px">';
    wp_nonce_field( 'acecrawl_sitemap_gen_action', 'acecrawl_sitemap_gen_nonce' );
    submit_button( $s['paused'] ? 'Resume' : 'Pause', 'secondary', 'acecrawl_sitemap_gen_do[' . ( $s['paused'] ? 'resume' : 'pause' ) . ']', false );
    echo ' ';
    submit_button( 'Queue a full rebuild', 'secondary', 'acecrawl_sitemap_gen_do[rebuild]', false );
    echo ' ';
    submit_button( 'Retry failures now', 'secondary', 'acecrawl_sitemap_gen_do[retry]', false );
    echo '<p class="description">Rebuilds run in the background, a few lists at a time. The current sitemaps stay online throughout.</p>';
    echo '</form>';
}

function acecrawl_sitemap_gen_handle_admin_action() {
    if ( empty( $_POST['acecrawl_sitemap_gen_do'] ) || ! current_user_can( 'manage_options' ) ) {
        return;
    }
    check_admin_referer( 'acecrawl_sitemap_gen_action', 'acecrawl_sitemap_gen_nonce' );

    // The pressed button is named acecrawl_sitemap_gen_do[action]: only the key matters, and only the four below act.
    $pressed = is_array( $_POST['acecrawl_sitemap_gen_do'] ) ? map_deep( wp_unslash( $_POST['acecrawl_sitemap_gen_do'] ), 'sanitize_key' ) : array();
    $action  = $pressed ? sanitize_key( (string) key( $pressed ) ) : '';
    if ( 'pause' === $action ) {
        acecrawl_sitemap_gen_set_paused( true );
    } elseif ( 'resume' === $action ) {
        acecrawl_sitemap_gen_set_paused( false );
    } elseif ( 'rebuild' === $action ) {
        acecrawl_sitemap_gen_mark_dirty( 'all', true );
    } elseif ( 'retry' === $action ) {
        acecrawl_sitemap_gen_retry_failures();
    }

    wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
    exit;
}
add_action( 'admin_init', 'acecrawl_sitemap_gen_handle_admin_action' );

/* -------------------------------------------------- Redis Cache integration */

/**
 * Ace Redis Cache warms sitemap URLs after saves by requesting them over HTTP. With the
 * store active that request would only duplicate the queued rebuild, so sitemap URLs are
 * taken out of its queue through its public filter. Other warm-up URLs are untouched.
 */
function acecrawl_sitemap_gen_filter_redis_prime_urls( $urls ) {
    if ( ! acecrawl_sitemap_gen_enabled() ) {
        return $urls;
    }

    return array_values( array_filter( (array) $urls, function ( $url ) {
        $path = trim( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/' );
        if ( '' === $path ) {
            return true;
        }
        if ( 'sitemap.xml' === $path || 0 === strpos( $path, 'wp-sitemap' ) ) {
            return false;
        }
        foreach ( array_keys( acecrawl_sitemap_custom_routes() ) as $slug ) {
            if ( preg_match( '~^' . preg_quote( $slug, '~' ) . '(-\d+)?(\.xml)?$~', $path ) ) {
                return false;
            }
        }
        return true;
    } ) );
}
add_filter( 'aceredis_sitemap_prime_urls', 'acecrawl_sitemap_gen_filter_redis_prime_urls', 20 );

/* ---------------------------------------------------------------- WP-CLI */

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    /**
     * Inspect and drive background sitemap regeneration.
     *
     * ## EXAMPLES
     *
     *     wp ace-crawl sitemaps status
     *     wp ace-crawl sitemaps run            # one bounded pass, e.g. from system cron
     *     wp ace-crawl sitemaps mark-dirty --scope=all
     *     wp ace-crawl sitemaps pause | resume | retry
     */
    WP_CLI::add_command( 'ace-crawl sitemaps', function ( $args, $assoc ) {
        $sub = $args[0] ?? 'status';
        switch ( $sub ) {
            case 'run':
                WP_CLI::log( wp_json_encode( acecrawl_sitemap_gen_run( array( 'force' => ! empty( $assoc['force'] ) ) ) ) );
                break;
            case 'mark-dirty':
                acecrawl_sitemap_gen_mark_dirty( $assoc['scope'] ?? 'all', true );
                WP_CLI::success( 'Marked dirty; a background pass is scheduled.' );
                break;
            case 'pause':
            case 'resume':
                acecrawl_sitemap_gen_set_paused( 'pause' === $sub );
                WP_CLI::success( ucfirst( $sub ) . 'd.' );
                break;
            case 'retry':
                acecrawl_sitemap_gen_retry_failures();
                WP_CLI::success( 'Failures cleared; a pass is scheduled.' );
                break;
            default:
                WP_CLI::log( wp_json_encode( acecrawl_sitemap_gen_status(), JSON_PRETTY_PRINT ) );
        }
    } );
}
