<?php
/**
 * Purge Cloudways Varnish and manage the Redis object cache drop-in.
 */

defined( 'ABSPATH' ) || exit;

class CWC_CLI {

	/**
	 * Purge Varnish: the whole domain, or one URL.
	 *
	 * ## OPTIONS
	 *
	 * [<url>]
	 * : Purge only this URL (full URL or path, exact match incl. query string).
	 * (Not --url: that is WP-CLI's own global flag.)
	 *
	 * [--object-cache]
	 * : Also flush the Redis object cache.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cloudways-cache purge
	 *     wp cloudways-cache purge /shop/
	 *     wp cloudways-cache purge --object-cache
	 */
	public function purge( $args, $assoc ) {
		if ( ! empty( $args[0] ) ) {
			$parts = wp_parse_url( $args[0] );
			$path  = ( isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			$this->report( 'URLPURGE ' . $path, CWC_Purge::request( 'URLPURGE', $path, true ) );
		} else {
			$this->report( 'PURGE (whole domain)', CWC_Purge::request( 'PURGE', '/', true ) );
		}
		if ( ! empty( $assoc['object-cache'] ) ) {
			wp_cache_flush() ? WP_CLI::success( 'Object cache flushed.' ) : WP_CLI::warning( 'Object cache flush failed.' );
		}
	}

	/**
	 * Show Varnish and Redis status.
	 */
	public function status() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		WP_CLI::line( 'Varnish purge:  ' . ( CWC_Purge::enabled() ? 'on' : 'off (CWC_VARNISH false)' ) );
		WP_CLI::line( sprintf( 'Varnish target: http://%s:%d  Host: %s', defined( 'CWC_VARNISH_HOST' ) ? CWC_VARNISH_HOST : '127.0.0.1', defined( 'CWC_VARNISH_PORT' ) ? CWC_VARNISH_PORT : 8080, $host ) );

		$slot = CWC_Object_Cache::slot();
		WP_CLI::line( 'Drop-in:        ' . array( 'none' => 'none', 'ours' => 'Cloudways Cache', 'other' => 'another plugin\'s' )[ $slot ] );
		if ( 'ours' === $slot ) {
			global $wp_object_cache;
			$info = method_exists( $wp_object_cache, 'info' ) ? $wp_object_cache->info() : array( 'connected' => false );
			WP_CLI::line( 'Redis:          ' . ( $info['connected'] ? 'connected' . ( isset( $info['redis_version'] ) ? ' (Redis ' . $info['redis_version'] . ')' : '' ) . ', prefix ' . $info['prefix'] : 'NOT connected, running without object cache' ) );
		}
		$blocker = CWC_Object_Cache::blocker();
		if ( $blocker ) {
			WP_CLI::line( "Redis config:   {$blocker}" );
		}
		WP_CLI::line( 'Breeze:         ' . ( defined( 'BREEZE_VERSION' ) ? 'still active' : 'not active' ) );
	}

	/**
	 * Manage the Redis object cache drop-in.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : enable, disable or flush.
	 * ---
	 * options:
	 *   - enable
	 *   - disable
	 *   - flush
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cloudways-cache redis enable
	 */
	public function redis( $args ) {
		switch ( $args[0] ) {
			case 'enable':
				$result = CWC_Object_Cache::enable();
				is_wp_error( $result ) ? WP_CLI::error( $result->get_error_message() ) : WP_CLI::success( 'Drop-in installed; the next request flushes old keys.' );
				break;
			case 'disable':
				$result = CWC_Object_Cache::disable();
				is_wp_error( $result ) ? WP_CLI::error( $result->get_error_message() ) : WP_CLI::success( 'Drop-in removed.' );
				break;
			case 'flush':
				wp_cache_flush() ? WP_CLI::success( 'Object cache flushed.' ) : WP_CLI::error( 'Flush failed.' );
				break;
		}
	}

	private function report( $label, $response ) {
		if ( null === $response ) {
			WP_CLI::warning( "{$label}: skipped, purging is off (CWC_VARNISH false)." );
		} elseif ( is_wp_error( $response ) ) {
			WP_CLI::error( "{$label}: " . $response->get_error_message() );
		} else {
			$code = wp_remote_retrieve_response_code( $response );
			200 === (int) $code ? WP_CLI::success( "{$label}: {$code} " . wp_remote_retrieve_response_message( $response ) ) : WP_CLI::warning( "{$label}: {$code} " . wp_remote_retrieve_response_message( $response ) );
		}
	}
}
