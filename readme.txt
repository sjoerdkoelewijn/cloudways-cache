=== Cloudways Cache ===
Requires at least: 6.4
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later

Lean replacement for Breeze and Object Cache Pro on Cloudways. Two jobs, nothing else:

1. Purge Cloudways Varnish when content changes.
2. A small Redis object cache drop-in.

No page cache of its own, no minify, no lazy load, no gzip or expire headers: nginx and Varnish on Cloudways already do the caching and compression, and the theme handles the front-end optimisations.

== Varnish purging ==

Cloudways' Varnish listens on 127.0.0.1:8080 and accepts two methods from localhost:

* URLPURGE /path  -> drops that exact URL (incl. query string) for the site's host
* PURGE /         -> drops everything for the site's host

The Host header is the host of home_url(). Requests also carry "X-Application: woocommerce", which nginx normally adds and which selects the WooCommerce VCL; without it Varnish falls back to a VCL that answers URLPURGE with 501. Purges are collected during a request and sent once at shutdown, without waiting for an answer.

What triggers a purge:

* Whole domain: publishing, updating, unpublishing, trashing or deleting a public post, page or product (also Woo CRUD saves); reusable blocks, templates and navigation; product going in or out of stock; categories/tags/product categories; menus; ACF options pages (Theme settings); customizer, theme switch, plugin (de)activation and updates; a few site options (site title, front page, permalinks, shop page, currency).
* Single URL: stock quantity changes during checkout (the product page); approved comments (the post and its comment feed).

Drafts, revisions, autosaves and orders never purge.

Manual: admin bar -> Cache -> "Purge pages (Varnish)" or "Purge pages + object cache" (manage_options only).

== Redis object cache ==

On activation the plugin copies dropin/object-cache.php to wp-content/object-cache.php, but only when that slot is free (it never overwrites another plugin's drop-in) and phpredis plus a config are present. Config, in wp-config.php:

* CWC_REDIS array: host, port, username, password, database, prefix, timeout, read_timeout
* or, if that is missing, WP_REDIS_CONFIG (Object Cache Pro's constant, which Cloudways writes); only those keys are used, the rest is ignored.

Keys live under {prefix}cwc:, so flushing never touches other apps on a shared database (SCAN + UNLINK on that prefix). Values are serialized with igbinary when available.

If Redis is unreachable the drop-in steps aside and WordPress runs with its normal per-request cache. The first request that reaches Redis again flushes our keys, because writes made in between never reached Redis. The same happens right after (re)installing the drop-in.

Deactivating the plugin removes the drop-in.

== Constants (optional) ==

  define( 'CWC_VARNISH', false );          // no Varnish here (dev site): skip purge requests
  define( 'CWC_VARNISH_HOST', '127.0.0.1' );
  define( 'CWC_VARNISH_PORT', 8080 );
  define( 'CWC_VARNISH_APP', 'woocommerce' ); // X-Application header: picks Cloudways' VCL (wordpress/woocommerce know URLPURGE)
  define( 'CWC_DEBUG', true );             // error_log() every purge request
  define( 'WP_REDIS_DISABLED', true );     // switch the drop-in off without removing it

Hook: do_action( 'cwc_purge_request', $method, $path, $host, $response ) after every purge request.

== WP-CLI ==

  wp cloudways-cache status
  wp cloudways-cache purge                   # whole domain
  wp cloudways-cache purge /shop/            # one URL (full URL or path)
  wp cloudways-cache purge --object-cache    # also flush Redis
  wp cloudways-cache redis enable|disable|flush

== Changelog ==

= 1.0.0 =
* First version: Varnish purging (Cloudways URLPURGE/PURGE) and Redis object cache drop-in.
