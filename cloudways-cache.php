<?php
/**
 * Plugin Name:       Cloudways Cache
 * Description:       Lean cache plugin for Cloudways: purges Varnish when content changes and ships a small Redis object cache drop-in. Replaces Breeze and Object Cache Pro; nothing else (no page cache, minify or lazy load).
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Sjoerd Koelewijn
 * License:           GPL-2.0-or-later
 * Text Domain:       cloudways-cache
 */

defined( 'ABSPATH' ) || exit;

define( 'CWC_VERSION', '1.0.0' );
define( 'CWC_FILE', __FILE__ );
define( 'CWC_DIR', plugin_dir_path( __FILE__ ) );

require_once CWC_DIR . 'includes/class-cwc-purge.php';
require_once CWC_DIR . 'includes/class-cwc-triggers.php';
require_once CWC_DIR . 'includes/class-cwc-object-cache.php';
require_once CWC_DIR . 'includes/class-cwc-admin-bar.php';

CWC_Triggers::init();
CWC_Object_Cache::init();
CWC_Admin_Bar::init();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once CWC_DIR . 'includes/class-cwc-cli.php';
	WP_CLI::add_command( 'cloudways-cache', 'CWC_CLI' );
}

register_activation_hook( __FILE__, array( 'CWC_Object_Cache', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CWC_Object_Cache', 'deactivate' ) );
