<?php
/**
 * Nothing is stored in the database. Remove our drop-in (if it is still there) and the flush flag.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$dropin = WP_CONTENT_DIR . '/object-cache.php';
if ( file_exists( $dropin ) && false !== strpos( (string) file_get_contents( $dropin, false, null, 0, 512 ), 'Cloudways Cache (Redis drop-in)' ) ) {
	@unlink( $dropin );
}
@unlink( WP_CONTENT_DIR . '/cwc-redis-flush' );
