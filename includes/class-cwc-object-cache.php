<?php
/**
 * Installs, updates and removes the Redis drop-in (wp-content/object-cache.php).
 *
 * The drop-in is only ever written when the slot is free or already ours: another plugin's drop-in
 * (Object Cache Pro) is never overwritten. Every install touches wp-content/cwc-redis-flush, so the
 * first request with the new drop-in flushes our keys: data left from an earlier install may be stale.
 */

defined( 'ABSPATH' ) || exit;

class CWC_Object_Cache {

	const MARKER = 'Cloudways Cache (Redis drop-in)';

	public static function init() {
		// Keep the copy in wp-content in step with the plugin after an update.
		add_action( 'admin_init', array( __CLASS__, 'maybe_update' ) );
	}

	public static function target() {
		return WP_CONTENT_DIR . '/object-cache.php';
	}

	public static function source() {
		return CWC_DIR . 'dropin/object-cache.php';
	}

	/** 'none', 'ours' or 'other'. */
	public static function slot() {
		if ( ! file_exists( self::target() ) ) {
			return 'none';
		}
		$head = (string) file_get_contents( self::target(), false, null, 0, 512 ); // phpcs:ignore
		return false !== strpos( $head, self::MARKER ) ? 'ours' : 'other';
	}

	/** Why the drop-in can't run here, or '' when it can. */
	public static function blocker() {
		if ( ! class_exists( 'Redis' ) ) {
			return 'the phpredis extension is not loaded';
		}
		if ( ! defined( 'CWC_REDIS' ) && ! defined( 'WP_REDIS_CONFIG' ) ) {
			return 'no CWC_REDIS or WP_REDIS_CONFIG in wp-config.php';
		}
		return '';
	}

	/** @return true|WP_Error */
	public static function enable() {
		$blocker = self::blocker();
		if ( $blocker ) {
			return new WP_Error( 'cwc_blocked', "Redis drop-in not installed: {$blocker}." );
		}
		if ( 'other' === self::slot() ) {
			return new WP_Error( 'cwc_taken', 'wp-content/object-cache.php belongs to another plugin. Disable that one first (Object Cache Pro: wp redis disable).' );
		}
		@touch( WP_CONTENT_DIR . '/cwc-redis-flush' ); // phpcs:ignore
		if ( ! @copy( self::source(), self::target() ) ) { // phpcs:ignore
			return new WP_Error( 'cwc_copy', 'Could not write wp-content/object-cache.php.' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( self::target(), true );
		}
		return true;
	}

	/** @return true|WP_Error */
	public static function disable() {
		if ( 'other' === self::slot() ) {
			return new WP_Error( 'cwc_taken', 'wp-content/object-cache.php belongs to another plugin; left alone.' );
		}
		if ( 'ours' === self::slot() && ! @unlink( self::target() ) ) { // phpcs:ignore
			return new WP_Error( 'cwc_unlink', 'Could not remove wp-content/object-cache.php.' );
		}
		return true;
	}

	public static function activate() {
		if ( ! self::blocker() && 'none' === self::slot() ) {
			self::enable();
		}
	}

	public static function deactivate() {
		self::disable();
		@unlink( WP_CONTENT_DIR . '/cwc-redis-flush' ); // phpcs:ignore
	}

	public static function maybe_update() {
		if ( 'ours' !== self::slot() ) {
			return;
		}
		if ( md5_file( self::source() ) !== md5_file( self::target() ) ) {
			self::enable();
		}
	}

	/** True when this request runs on our drop-in and Redis answered. */
	public static function connected() {
		global $wp_object_cache;
		return wp_using_ext_object_cache() && $wp_object_cache instanceof WP_Object_Cache && method_exists( $wp_object_cache, 'info' ) && $wp_object_cache->info()['connected'];
	}
}
