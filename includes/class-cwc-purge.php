<?php
/**
 * Varnish purging, Cloudways style.
 *
 * Cloudways' VCL (recv/woocommerce.vcl, recv/wordpress.vcl) knows two methods, both only from localhost:
 *   URLPURGE  -> ban( host == Host && url == exact path )   one page
 *   PURGE     -> ban( host ~ Host )                          the whole domain
 * Varnish itself listens on 127.0.0.1:8080, so we talk to it directly instead of going through nginx.
 * nginx normally adds "X-Application: <app type>", which selects that VCL; without it Varnish uses
 * recv/default.vcl, which has no URLPURGE (501). So we send it ourselves (CWC_VARNISH_APP).
 *
 * Purges are collected during the request and sent once on shutdown (debounce).
 * Constants (all optional, in wp-config.php):
 *   CWC_VARNISH       false to switch purging off (e.g. on a dev site without Varnish)
 *   CWC_VARNISH_HOST  default 127.0.0.1
 *   CWC_VARNISH_PORT  default 8080
 *   CWC_VARNISH_APP   X-Application value that selects the VCL, default woocommerce
 *   CWC_DEBUG         true to error_log() every purge request
 */

defined( 'ABSPATH' ) || exit;

class CWC_Purge {

	/** Above this many single URLs one full purge is cheaper. */
	const MAX_URLS = 30;

	private static $all       = false;
	private static $urls      = array();
	private static $reasons   = array();
	private static $scheduled = false;

	public static function enabled() {
		return ! defined( 'CWC_VARNISH' ) || CWC_VARNISH;
	}

	/** Queue a purge of the whole domain. */
	public static function all( $reason = '' ) {
		self::$all = true;
		self::note( $reason );
		self::schedule();
	}

	/** Queue a purge of one URL (full URL or path). */
	public static function url( $url, $reason = '' ) {
		$path = self::path( $url );
		if ( null === $path ) {
			return;
		}
		self::$urls[ $path ] = true;
		self::note( $reason );
		self::schedule();
	}

	/** What is queued right now (for tests and the CLI). */
	public static function queued() {
		return array(
			'all'     => self::$all,
			'urls'    => array_keys( self::$urls ),
			'reasons' => array_keys( self::$reasons ),
		);
	}

	/** Send whatever is queued. Runs on shutdown; safe to call more than once. */
	public static function send_queued() {
		if ( ! self::$all && ! self::$urls ) {
			return;
		}
		$all  = self::$all || count( self::$urls ) > self::MAX_URLS;
		$urls = array_keys( self::$urls );

		self::$all     = false;
		self::$urls    = array();
		self::$reasons = array();

		if ( $all ) {
			self::request( 'PURGE', '/' );
			return;
		}
		foreach ( $urls as $path ) {
			self::request( 'URLPURGE', $path );
		}
	}

	/**
	 * Send one purge request right away.
	 *
	 * @param string $method   PURGE (whole domain) or URLPURGE (exact path).
	 * @param string $path     Path plus query string, e.g. "/shop/".
	 * @param bool   $blocking Wait for Varnish' answer (CLI and the admin-bar button do).
	 * @return array|WP_Error|null Response, error, or null when purging is off.
	 */
	public static function request( $method, $path = '/', $blocking = false ) {
		if ( ! self::enabled() ) {
			self::log( "skipped (CWC_VARNISH is false): {$method} {$path}" );
			return null;
		}
		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$target   = sprintf(
			'http://%s:%d%s',
			defined( 'CWC_VARNISH_HOST' ) ? CWC_VARNISH_HOST : '127.0.0.1',
			defined( 'CWC_VARNISH_PORT' ) ? (int) CWC_VARNISH_PORT : 8080,
			$path
		);
		$args     = array(
			'method'      => $method,
			'headers'     => array(
				'Host'          => $host,
				'X-Application' => defined( 'CWC_VARNISH_APP' ) ? CWC_VARNISH_APP : 'woocommerce',
			),
			'blocking'    => $blocking,
			'timeout'     => $blocking ? 5 : 1,
			'redirection' => 0,
			'sslverify'   => false,
		);
		$response = wp_remote_request( $target, $args );

		self::log(
			sprintf(
				'%s %s Host: %s -> %s',
				$method,
				$target,
				$host,
				is_wp_error( $response ) ? 'error: ' . $response->get_error_message() : ( $blocking ? wp_remote_retrieve_response_code( $response ) : 'sent' )
			)
		);
		do_action( 'cwc_purge_request', $method, $path, $host, $response );
		return $response;
	}

	/** Path + query of a URL on this site, or null for other hosts. */
	private static function path( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! $parts ) {
			return null;
		}
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! empty( $parts['host'] ) && strcasecmp( $parts['host'], $home ) !== 0 ) {
			return null;
		}
		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$path .= '?' . $parts['query'];
		}
		return $path;
	}

	private static function schedule() {
		if ( ! self::$scheduled ) {
			self::$scheduled = true;
			add_action( 'shutdown', array( __CLASS__, 'send_queued' ), 1 );
		}
	}

	private static function note( $reason ) {
		if ( '' !== $reason ) {
			self::$reasons[ $reason ] = true;
		}
	}

	private static function log( $message ) {
		if ( defined( 'CWC_DEBUG' ) && CWC_DEBUG ) {
			error_log( '[cloudways-cache] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
