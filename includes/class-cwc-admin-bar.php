<?php
/**
 * Admin-bar menu "Cache" with two manual purges. Only for users with manage_options.
 */

defined( 'ABSPATH' ) || exit;

class CWC_Admin_Bar {

	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'menu' ), 90 );
		add_action( 'admin_post_cwc_purge', array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	public static function menu( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'cwc',
				'title' => 'Cache',
			)
		);
		$bar->add_node(
			array(
				'parent' => 'cwc',
				'id'     => 'cwc-pages',
				'title'  => 'Purge pages (Varnish)',
				'href'   => self::link( 'pages' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'cwc',
				'id'     => 'cwc-all',
				'title'  => 'Purge pages + object cache',
				'href'   => self::link( 'all' ),
			)
		);
	}

	private static function link( $what ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=cwc_purge&what=' . $what ), 'cwc_purge' );
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'cwc_purge' );

		$what     = isset( $_GET['what'] ) && 'all' === $_GET['what'] ? 'all' : 'pages';
		$response = CWC_Purge::request( 'PURGE', '/', true );
		if ( null === $response ) {
			$result = 'off';
		} elseif ( is_wp_error( $response ) ) {
			$result = 'error';
		} else {
			$result = (string) wp_remote_retrieve_response_code( $response );
		}
		if ( 'all' === $what ) {
			wp_cache_flush();
		}

		$back = wp_get_referer();
		$back = $back ? $back : admin_url();
		if ( false !== strpos( $back, '/wp-admin/' ) ) {
			$back = add_query_arg( array( 'cwc_purged' => $what, 'cwc_varnish' => $result ), $back );
		}
		wp_safe_redirect( $back );
		exit;
	}

	public static function notice() {
		if ( empty( $_GET['cwc_purged'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$what    = 'all' === $_GET['cwc_purged'] ? 'Pages and object cache purged.' : 'Pages purged.';
		$varnish = isset( $_GET['cwc_varnish'] ) ? sanitize_key( $_GET['cwc_varnish'] ) : '';
		$ok      = '200' === $varnish;
		$detail  = $ok ? '' : ( 'off' === $varnish ? ' (Varnish purging is off on this site.)' : " (Varnish answered: {$varnish}.)" );
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'warning', esc_html( $what . $detail ) );
	}
}
