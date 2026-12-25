<?php
/**
 * Crawl's save bar on the shared Ace AI connection page.
 *
 * The shared AI library stays plugin-neutral: it only adds save bar attributes to its connection
 * settings form when a host opts in through `acemedia_ai_connection_savebar`. Crawl opts in, loads
 * its save bar script there, and answers the save bar's JSON post before WordPress prints the
 * admin header. Every other post on that page is left to the library's own render().
 */
defined( 'ABSPATH' ) || exit;

final class AceCrawlAiConnectionSavebar {
	const PAGE = 'acemedia-ai-connection';

	public static function register() {
		add_filter( 'acemedia_ai_connection_savebar', '__return_true' );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'save' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		$settings_scripts = require ACECRAWL_PATH . 'build/settings-scripts.asset.php';
		if ( file_exists( ACECRAWL_PATH . $settings_scripts['savebar'] ) && ! wp_script_is( 'acecrawl-savebar', 'registered' ) ) {
			wp_register_script( 'acecrawl-savebar', ACECRAWL_URL . $settings_scripts['savebar'], array( 'jquery' ), ACECRAWL_VERSION, true );
		}
		wp_enqueue_script( 'acecrawl-savebar' );
	}

	/** The save bar posts the connection settings form back to the page; reply with JSON before any output. */
	public static function save() {
		if ( 'post' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || empty( $_POST['acecrawl_json'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing check only; the security token is verified below.
			return;
		}
		if ( self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing check only.
			return;
		}
		if ( ! function_exists( 'acemedia_ai_connection_service' ) || ! class_exists( '\AceMedia\SharedAI\V1\Service' ) ) {
			return;
		}
		$network = is_network_admin();
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
		check_admin_referer( 'acemedia-ai-connection-' . ( $network ? 'network' : 'site' ) );
		// Only the settings form carries the save bar flag; sign-in, import and model forms stay plain posts.
		$intent = isset( $_POST['intent'] ) && is_string( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : 'settings';
		if ( 'settings' !== $intent ) {
			return;
		}
		$mode     = isset( $_POST['connection_mode'] ) && is_string( $_POST['connection_mode'] ) ? sanitize_key( wp_unslash( $_POST['connection_mode'] ) ) : '';
		$key      = isset( $_POST['api_key'] ) && is_string( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$features = isset( $_POST['features'] ) && is_array( $_POST['features'] ) ? array_values( array_intersect( array( 'text', 'images', 'audio' ), array_filter( map_deep( wp_unslash( $_POST['features'] ), 'sanitize_key' ), 'is_string' ) ) ) : array();
		$service  = $network ? new \AceMedia\SharedAI\V1\Service( true ) : acemedia_ai_connection_service();
		if ( ! $service ) {
			wp_send_json_error( array( 'message' => 'The AI connection is not available.' ) );
		}
		$result = $service->save( $mode, $key, $features, $network );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$message = is_string( $result ) ? $result : 'Connection settings saved. No inference request was made.';
		if ( $service->subscription_key_missing( $network ) ) {
			$message = 'Saved. Images and voice are ticked but need an OpenAI API key alongside the ChatGPT sign-in: add one above and save again.';
		}
		wp_send_json_success( array( 'message' => $message, 'reload' => true ) );
	}
}
