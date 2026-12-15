<?php
/**
 * Plugin Name: Cloudways Cache (Redis drop-in)
 * Description: Lean Redis object cache. Installed and kept up to date by the Cloudways Cache plugin.
 * Version:     1.0.0
 * Author:      Sjoerd Koelewijn
 * License:     GPL-2.0-or-later
 *
 * Config: the constant CWC_REDIS, or else WP_REDIS_CONFIG (Object Cache Pro's, which Cloudways writes
 * into wp-config.php), as an array with host, port, username, password, database, prefix, timeout,
 * read_timeout. Other keys are ignored. WP_REDIS_DISABLED true switches the drop-in off.
 *
 * If phpredis is missing, the config is missing or Redis can't be reached, this file defines nothing
 * and WordPress falls back to its own per-request cache. The site keeps working, only slower.
 * After any outage the first request that reaches Redis again flushes our keys, because writes made
 * while Redis was away never reached it (the cache would otherwise serve stale data).
 *
 * Keys: {prefix}cwc:{blog id or "g" for global groups}:{group}:{key}. Values are serialized with
 * igbinary when available (first byte "i"), else PHP serialize (first byte "s"); anything else is a miss.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cwc_redis_connect' ) ) {

	/** Connect, or return null. */
	function cwc_redis_connect() {
		$config = defined( 'CWC_REDIS' ) ? CWC_REDIS : ( defined( 'WP_REDIS_CONFIG' ) ? WP_REDIS_CONFIG : null );
		if ( ! is_array( $config ) ) {
			return null;
		}
		if ( ( defined( 'WP_REDIS_DISABLED' ) && WP_REDIS_DISABLED ) || ! class_exists( 'Redis' ) ) {
			// Writes in this request never reach Redis: flush it once it is used again.
			file_exists( WP_CONTENT_DIR . '/cwc-redis-flush' ) || @touch( WP_CONTENT_DIR . '/cwc-redis-flush' ); // phpcs:ignore
			return null;
		}
		$config = array_merge(
			array(
				'host'         => '127.0.0.1',
				'port'         => 6379,
				'username'     => '',
				'password'     => '',
				'database'     => 0,
				'prefix'       => '',
				'timeout'      => 1.0,
				'read_timeout' => 1.0,
			),
			$config
		);
		try {
			$redis = new Redis();
			$host  = (string) $config['host'];
			if ( '/' === substr( $host, 0, 1 ) || 0 === strpos( $host, 'unix://' ) ) {
				$redis->connect( preg_replace( '#^unix://#', '', $host ), 0, (float) $config['timeout'] );
			} else {
				$redis->connect( $host, (int) $config['port'], (float) $config['timeout'], null, 0, (float) $config['read_timeout'] );
			}
			if ( '' !== (string) $config['password'] ) {
				$redis->auth( '' !== (string) $config['username'] ? array( $config['username'], $config['password'] ) : $config['password'] );
			}
			if ( (int) $config['database'] ) {
				$redis->select( (int) $config['database'] );
			}
			$redis->ping();
		} catch ( Throwable $e ) {
			error_log( '[cloudways-cache] Redis unavailable, using the non-persistent cache: ' . $e->getMessage() ); // phpcs:ignore
			@touch( WP_CONTENT_DIR . '/cwc-redis-flush' ); // phpcs:ignore
			return null;
		}
		return array( $redis, (string) $config['prefix'] . 'cwc:' );
	}
}

$GLOBALS['cwc_redis_connection'] = cwc_redis_connect();

/*
 * Everything below is declared only after a successful connect. It sits inside an if-block on purpose:
 * PHP declares top-level functions and classes before the file runs, so an early `return` would still
 * leave wp_cache_init() defined and WordPress would think a persistent cache is available.
 * Without a connection nothing is declared and WordPress loads its own wp-includes/cache.php.
 */
if ( ! empty( $GLOBALS['cwc_redis_connection'] ) && ! function_exists( 'wp_cache_init' ) ) {

	class WP_Object_Cache {

		/** @var Redis|null Null after a failure mid-request: from then on only the runtime cache is used. */
		private $redis;
		private $prefix;
		private $blog_prefix;
		private $serializer;

		/** Runtime copy, keyed by full Redis key. Public for code that pokes at $wp_object_cache->cache. */
		public $cache = array();

		private $global_groups         = array();
		private $non_persistent_groups = array();

		public $cache_hits   = 0;
		public $cache_misses = 0;
		public $redis_calls  = 0;

		public function __construct( $redis, $prefix ) {
			$this->redis       = $redis;
			$this->prefix      = $prefix;
			$this->blog_prefix = is_multisite() ? get_current_blog_id() : 1;
			$this->serializer  = function_exists( 'igbinary_serialize' ) ? 'i' : 's';

			$flag = WP_CONTENT_DIR . '/cwc-redis-flush';
			if ( file_exists( $flag ) ) {
				// Redis was unreachable (or the drop-in was just installed): its data may be stale.
				if ( $this->flush() ) {
					@unlink( $flag ); // phpcs:ignore
				}
			}
		}

		/* ----- Public API (wrapped by the wp_cache_* functions below) ----- */

		public function add( $key, $data, $group = 'default', $expire = 0 ) {
			if ( wp_suspend_cache_addition() ) {
				return false;
			}
			$k = $this->key( $key, $group );
			if ( array_key_exists( $k, $this->cache ) ) {
				return false;
			}
			if ( $this->persistent( $group ) && ! $this->write( $k, $data, $expire, 'NX' ) ) {
				return false;
			}
			$this->cache[ $k ] = $this->copy( $data );
			return true;
		}

		public function add_multiple( array $data, $group = '', $expire = 0 ) {
			$out = array();
			foreach ( $data as $key => $value ) {
				$out[ $key ] = $this->add( $key, $value, $group, $expire );
			}
			return $out;
		}

		public function replace( $key, $data, $group = 'default', $expire = 0 ) {
			$k = $this->key( $key, $group );
			if ( $this->persistent( $group ) ) {
				if ( ! $this->write( $k, $data, $expire, 'XX' ) ) {
					return false;
				}
			} elseif ( ! array_key_exists( $k, $this->cache ) ) {
				return false;
			}
			$this->cache[ $k ] = $this->copy( $data );
			return true;
		}

		public function replace_multiple( array $data, $group = '', $expire = 0 ) {
			$out = array();
			foreach ( $data as $key => $value ) {
				$out[ $key ] = $this->replace( $key, $value, $group, $expire );
			}
			return $out;
		}

		public function set( $key, $data, $group = 'default', $expire = 0 ) {
			$k                 = $this->key( $key, $group );
			$this->cache[ $k ] = $this->copy( $data );
			if ( $this->persistent( $group ) ) {
				return $this->write( $k, $data, $expire );
			}
			return true;
		}

		public function set_multiple( array $data, $group = '', $expire = 0 ) {
			$out = array();
			if ( ! $this->persistent( $group ) || ! $this->redis ) {
				foreach ( $data as $key => $value ) {
					$out[ $key ] = $this->set( $key, $value, $group, $expire );
				}
				return $out;
			}
			$keys = array();
			foreach ( $data as $key => $value ) {
				$k                 = $this->key( $key, $group );
				$keys[ $key ]      = $k;
				$this->cache[ $k ] = $this->copy( $value );
			}
			$results = $this->call(
				function ( $redis ) use ( $data, $keys, $expire ) {
					$pipe = $redis->multi( Redis::PIPELINE );
					foreach ( $data as $key => $value ) {
						$expire > 0 ? $pipe->setex( $keys[ $key ], (int) $expire, $this->pack( $value ) ) : $pipe->set( $keys[ $key ], $this->pack( $value ) );
					}
					return $pipe->exec();
				}
			);
			$i = 0;
			foreach ( $data as $key => $value ) {
				$out[ $key ] = is_array( $results ) && ! empty( $results[ $i ] );
				$i++;
			}
			return $out;
		}

		public function get( $key, $group = 'default', $force = false, &$found = null ) {
			$k = $this->key( $key, $group );
			if ( ! $force && array_key_exists( $k, $this->cache ) ) {
				$found = true;
				$this->cache_hits++;
				return $this->copy( $this->cache[ $k ] );
			}
			if ( ! $this->persistent( $group ) ) {
				$found = false;
				$this->cache_misses++;
				return false;
			}
			$raw = $this->call(
				function ( $redis ) use ( $k ) {
					return $redis->get( $k );
				}
			);
			$found = $this->unpack( $raw, $value );
			if ( ! $found ) {
				$this->cache_misses++;
				return false;
			}
			$this->cache_hits++;
			$this->cache[ $k ] = $value;
			return $this->copy( $value );
		}

		public function get_multiple( $keys, $group = 'default', $force = false ) {
			$out     = array();
			$missing = array();
			foreach ( $keys as $key ) {
				$k = $this->key( $key, $group );
				if ( ! $force && array_key_exists( $k, $this->cache ) ) {
					$out[ $key ] = $this->copy( $this->cache[ $k ] );
					$this->cache_hits++;
				} else {
					$out[ $key ]     = false;
					$missing[ $key ] = $k;
				}
			}
			if ( ! $missing ) {
				return $out;
			}
			if ( ! $this->persistent( $group ) ) {
				$this->cache_misses += count( $missing );
				return $out;
			}
			$raw = $this->call(
				function ( $redis ) use ( $missing ) {
					return $redis->mget( array_values( $missing ) );
				}
			);
			$i = 0;
			foreach ( $missing as $key => $k ) {
				if ( is_array( $raw ) && $this->unpack( $raw[ $i ], $value ) ) {
					$this->cache[ $k ] = $value;
					$out[ $key ]       = $this->copy( $value );
					$this->cache_hits++;
				} else {
					$this->cache_misses++;
				}
				$i++;
			}
			return $out;
		}

		public function delete( $key, $group = 'default' ) {
			$k       = $this->key( $key, $group );
			$existed = array_key_exists( $k, $this->cache );
			unset( $this->cache[ $k ] );
			if ( ! $this->persistent( $group ) ) {
				return $existed;
			}
			return (bool) $this->call(
				function ( $redis ) use ( $k ) {
					return $redis->del( $k );
				}
			) || $existed;
		}

		public function delete_multiple( array $keys, $group = '' ) {
			$out = array();
			foreach ( $keys as $key ) {
				$out[ $key ] = $this->delete( $key, $group );
			}
			return $out;
		}

		public function incr( $key, $offset = 1, $group = 'default' ) {
			return $this->change( $key, (int) $offset, $group );
		}

		public function decr( $key, $offset = 1, $group = 'default' ) {
			return $this->change( $key, -(int) $offset, $group );
		}

		/** Remove all our keys (SCAN + UNLINK on our prefix; safe on a shared database). */
		public function flush() {
			$this->cache = array();
			return $this->unlink_matching( $this->prefix . '*' );
		}

		public function flush_runtime() {
			$this->cache = array();
			return true;
		}

		public function flush_group( $group ) {
			$group = $this->group( $group );
			$start = $this->prefix . ( isset( $this->global_groups[ $group ] ) ? 'g' : $this->blog_prefix ) . ':' . $group . ':';
			foreach ( array_keys( $this->cache ) as $k ) {
				if ( 0 === strpos( $k, $start ) ) {
					unset( $this->cache[ $k ] );
				}
			}
			if ( ! $this->persistent( $group ) ) {
				return true;
			}
			return $this->unlink_matching( addcslashes( $start, '*?[]\\' ) . '*' );
		}

		public function add_global_groups( $groups ) {
			foreach ( (array) $groups as $group ) {
				$this->global_groups[ $group ] = true;
			}
		}

		public function add_non_persistent_groups( $groups ) {
			foreach ( (array) $groups as $group ) {
				$this->non_persistent_groups[ $group ] = true;
			}
		}

		public function switch_to_blog( $blog_id ) {
			$this->blog_prefix = (int) $blog_id;
		}

		public function close() {
			return true; // Keep the connection; PHP closes it at the end of the request.
		}

		/** For `wp cloudways-cache status`. */
		public function info() {
			$info = array(
				'connected' => (bool) $this->redis,
				'prefix'    => $this->prefix,
				'hits'      => $this->cache_hits,
				'misses'    => $this->cache_misses,
				'calls'     => $this->redis_calls,
			);
			$server = $this->call(
				function ( $redis ) {
					return $redis->info( 'server' );
				}
			);
			if ( is_array( $server ) && isset( $server['redis_version'] ) ) {
				$info['redis_version'] = $server['redis_version'];
			}
			return $info;
		}

		public function stats() {
			echo '<p><strong>Cache hits:</strong> ' . (int) $this->cache_hits . '<br><strong>Cache misses:</strong> ' . (int) $this->cache_misses . '<br><strong>Redis calls:</strong> ' . (int) $this->redis_calls . '</p>';
		}

		/* ----- Internals ----- */

		private function key( $key, $group ) {
			$group = $this->group( $group );
			return $this->prefix . ( isset( $this->global_groups[ $group ] ) ? 'g' : $this->blog_prefix ) . ':' . $group . ':' . $key;
		}

		private function group( $group ) {
			return '' === (string) $group ? 'default' : (string) $group;
		}

		private function persistent( $group ) {
			return $this->redis && ! isset( $this->non_persistent_groups[ $this->group( $group ) ] );
		}

		private function write( $k, $data, $expire, $mode = null ) {
			$options = array();
			if ( $mode ) {
				$options[] = $mode;
			}
			if ( (int) $expire > 0 ) {
				$options['ex'] = (int) $expire;
			}
			$packed = $this->pack( $data );
			return (bool) $this->call(
				function ( $redis ) use ( $k, $packed, $options ) {
					return $options ? $redis->set( $k, $packed, $options ) : $redis->set( $k, $packed );
				}
			);
		}

		/** incr/decr like core: non-numeric becomes 0, never below 0. Keeps the key's TTL. */
		private function change( $key, $offset, $group ) {
			$value = $this->get( $key, $group, false, $found );
			if ( ! $found ) {
				return false;
			}
			$value = is_numeric( $value ) ? (int) $value + $offset : $offset;
			$value = max( 0, $value );
			$k     = $this->key( $key, $group );

			$this->cache[ $k ] = $value;
			if ( $this->persistent( $group ) ) {
				$packed = $this->pack( $value );
				$this->call(
					function ( $redis ) use ( $k, $packed ) {
						return $redis->set( $k, $packed, array( 'XX', 'KEEPTTL' ) );
					}
				);
			}
			return $value;
		}

		private function unlink_matching( $pattern ) {
			if ( ! $this->redis ) {
				return false;
			}
			$ok = $this->call(
				function ( $redis ) use ( $pattern ) {
					$redis->setOption( Redis::OPT_SCAN, Redis::SCAN_RETRY );
					$it = null;
					while ( false !== ( $keys = $redis->scan( $it, $pattern, 1000 ) ) ) {
						if ( $keys ) {
							$redis->unlink( $keys );
						}
					}
					return true;
				}
			);
			return true === $ok;
		}

		private function pack( $data ) {
			return 'i' === $this->serializer ? 'i' . igbinary_serialize( $data ) : 's' . serialize( $data );
		}

		/** True and the value in $value when $raw is one of ours; anything else counts as a miss. */
		private function unpack( $raw, &$value ) {
			$value = false;
			if ( ! is_string( $raw ) || '' === $raw ) {
				return false;
			}
			$body = substr( $raw, 1 );
			if ( 'i' === $raw[0] && function_exists( 'igbinary_unserialize' ) ) {
				$value = @igbinary_unserialize( $body ); // phpcs:ignore
				if ( false === $value || null === $value ) {
					return igbinary_serialize( $value ) === $body; // A stored false/null, or garbage.
				}
				return true;
			}
			if ( 's' === $raw[0] ) {
				$value = @unserialize( $body ); // phpcs:ignore
				return false !== $value || 'b:0;' === $body;
			}
			return false;
		}

		/** Objects are copied so callers can't change the cached version by reference (same as core). */
		private function copy( $data ) {
			return is_object( $data ) ? clone $data : $data;
		}

		/** Run a Redis command; on failure drop to runtime-only for the rest of the request. */
		private function call( callable $fn ) {
			if ( ! $this->redis ) {
				return false;
			}
			$this->redis_calls++;
			try {
				return $fn( $this->redis );
			} catch ( Throwable $e ) {
				error_log( '[cloudways-cache] Redis error, continuing without it: ' . $e->getMessage() ); // phpcs:ignore
				$this->redis = null;
				@touch( WP_CONTENT_DIR . '/cwc-redis-flush' ); // phpcs:ignore
				return false;
			}
		}
	}

	/* ----- The wp_cache_* functions WordPress expects ----- */

	function wp_cache_init() {
		global $wp_object_cache;
		list( $redis, $prefix ) = $GLOBALS['cwc_redis_connection'];
		$wp_object_cache        = new WP_Object_Cache( $redis, $prefix );
	}

	function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->add( $key, $data, $group, (int) $expire );
	}

	function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->add_multiple( $data, $group, (int) $expire );
	}

	function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->replace( $key, $data, $group, (int) $expire );
	}

	function wp_cache_replace_multiple( array $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->replace_multiple( $data, $group, (int) $expire );
	}

	function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->set( $key, $data, $group, (int) $expire );
	}

	function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
		return $GLOBALS['wp_object_cache']->set_multiple( $data, $group, (int) $expire );
	}

	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		return $GLOBALS['wp_object_cache']->get( $key, $group, $force, $found );
	}

	function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
		return $GLOBALS['wp_object_cache']->get_multiple( $keys, $group, $force );
	}

	function wp_cache_delete( $key, $group = '' ) {
		return $GLOBALS['wp_object_cache']->delete( $key, $group );
	}

	function wp_cache_delete_multiple( array $keys, $group = '' ) {
		return $GLOBALS['wp_object_cache']->delete_multiple( $keys, $group );
	}

	function wp_cache_incr( $key, $offset = 1, $group = '' ) {
		return $GLOBALS['wp_object_cache']->incr( $key, $offset, $group );
	}

	function wp_cache_decr( $key, $offset = 1, $group = '' ) {
		return $GLOBALS['wp_object_cache']->decr( $key, $offset, $group );
	}

	function wp_cache_flush() {
		return $GLOBALS['wp_object_cache']->flush();
	}

	function wp_cache_flush_runtime() {
		return $GLOBALS['wp_object_cache']->flush_runtime();
	}

	function wp_cache_flush_group( $group ) {
		return $GLOBALS['wp_object_cache']->flush_group( $group );
	}

	function wp_cache_supports( $feature ) {
		return in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ), true );
	}

	function wp_cache_close() {
		return $GLOBALS['wp_object_cache']->close();
	}

	function wp_cache_add_global_groups( $groups ) {
		$GLOBALS['wp_object_cache']->add_global_groups( $groups );
	}

	function wp_cache_add_non_persistent_groups( $groups ) {
		$GLOBALS['wp_object_cache']->add_non_persistent_groups( $groups );
	}

	function wp_cache_switch_to_blog( $blog_id ) {
		$GLOBALS['wp_object_cache']->switch_to_blog( $blog_id );
	}

	function wp_cache_reset() {
		_deprecated_function( __FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()' );
		return false;
	}
}
