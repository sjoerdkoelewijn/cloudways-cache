<?php
/**
 * When to purge.
 *
 * Products and pages show up in blocks all over the site (showcase, shop pages, menus), so an editorial
 * change purges the whole domain: on a small shop that is both the simplest and the only safe choice.
 * Only changes that happen during checkout (stock quantity) and comments purge single URLs.
 */

defined( 'ABSPATH' ) || exit;

class CWC_Triggers {

	/** Not "viewable" post types whose content still ends up on pages. */
	const LAYOUT_TYPES = array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation' );

	/** True while wc_update_product_stock() runs: its $product->save() is not an editorial change. */
	private static $stock_update = false;

	/** Options that change what every page shows. */
	const OPTIONS = array( 'blogname', 'blogdescription', 'show_on_front', 'page_on_front', 'page_for_posts', 'permalink_structure', 'category_base', 'tag_base', 'site_icon', 'WPLANG', 'woocommerce_shop_page_id', 'woocommerce_currency', 'woocommerce_permalinks' );

	public static function init() {
		// Posts, pages, products and anything else public.
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_update' ), 10, 2 );

		// Stock changes during checkout: only the product itself, unless it goes in/out of stock.
		add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'before_stock' ) );
		add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'before_stock' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_stock_status' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_stock_status' ), 10, 3 );

		// Terms (categories, tags, product categories) and menus.
		add_action( 'created_term', array( __CLASS__, 'on_term' ), 10, 3 );
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'on_term' ), 10, 3 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'purge_all_menu' ) );
		add_action( 'wp_delete_nav_menu', array( __CLASS__, 'purge_all_menu' ) );

		// ACF options pages (Theme settings) save with a non-numeric post id ("options").
		add_action( 'acf/save_post', array( __CLASS__, 'on_acf_save' ), 20 );

		// Site-wide changes.
		add_action( 'customize_save_after', array( __CLASS__, 'purge_all_site' ) );
		add_action( 'switch_theme', array( __CLASS__, 'purge_all_site' ) );
		add_action( 'activated_plugin', array( __CLASS__, 'purge_all_site' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'purge_all_site' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'purge_all_site' ) );
		foreach ( self::OPTIONS as $option ) {
			add_action( "update_option_{$option}", array( __CLASS__, 'purge_all_site' ) );
		}

		// Comments.
		add_action( 'transition_comment_status', array( __CLASS__, 'on_comment_status' ), 10, 3 );
		add_action( 'comment_post', array( __CLASS__, 'on_comment_post' ), 10, 2 );
		add_action( 'edit_comment', array( __CLASS__, 'on_comment_edit' ) );
	}

	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return; // Drafts, autosaves, revisions, orders in progress: nobody sees them.
		}
		if ( self::matters( $post ) ) {
			CWC_Purge::all( "{$post->post_type} #{$post->ID} {$old_status}->{$new_status}" );
		}
	}

	public static function on_delete( $post_id, $post = null ) {
		$post = $post ? $post : get_post( $post_id );
		if ( $post && 'publish' === $post->post_status && self::matters( $post ) ) {
			CWC_Purge::all( "{$post->post_type} #{$post->ID} deleted" );
		}
	}

	/** Woo CRUD saves (REST, quick edit, bulk edit) can skip wp_update_post when only meta changed. */
	public static function on_product_update( $product_id, $product = null ) {
		if ( ! self::$stock_update && 'publish' === get_post_status( $product_id ) ) {
			CWC_Purge::all( "product #{$product_id} updated" );
		}
	}

	public static function before_stock() {
		self::$stock_update = true;
	}

	public static function on_stock( $product ) {
		self::$stock_update = false;
		$id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		if ( 'publish' === get_post_status( $id ) ) {
			CWC_Purge::url( get_permalink( $id ), "stock product #{$id}" );
		}
	}

	public static function on_stock_status( $product_id, $status, $product = null ) {
		$id = $product && $product->get_parent_id() ? $product->get_parent_id() : $product_id;
		if ( 'publish' === get_post_status( $id ) ) {
			CWC_Purge::all( "stock status product #{$id} -> {$status}" );
		}
	}

	public static function on_term( $term_id, $tt_id, $taxonomy ) {
		if ( 'nav_menu' !== $taxonomy && is_taxonomy_viewable( $taxonomy ) ) {
			CWC_Purge::all( "term {$taxonomy} #{$term_id}" );
		}
	}

	public static function purge_all_menu() {
		CWC_Purge::all( 'menu' );
	}

	public static function on_acf_save( $post_id ) {
		if ( ! is_numeric( $post_id ) && 0 !== strpos( (string) $post_id, 'term_' ) && 0 !== strpos( (string) $post_id, 'user_' ) ) {
			CWC_Purge::all( "acf options {$post_id}" );
		}
	}

	public static function purge_all_site() {
		CWC_Purge::all( current_action() );
	}

	public static function on_comment_status( $new_status, $old_status, $comment ) {
		if ( 'approved' === $new_status || 'approved' === $old_status ) {
			self::purge_comment_post( $comment->comment_post_ID );
		}
	}

	public static function on_comment_post( $comment_id, $approved ) {
		if ( 1 === $approved || '1' === $approved ) {
			self::purge_comment_post( get_comment( $comment_id )->comment_post_ID );
		}
	}

	public static function on_comment_edit( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && '1' === $comment->comment_approved ) {
			self::purge_comment_post( $comment->comment_post_ID );
		}
	}

	private static function purge_comment_post( $post_id ) {
		if ( 'publish' === get_post_status( $post_id ) ) {
			CWC_Purge::url( get_permalink( $post_id ), "comment on #{$post_id}" );
			CWC_Purge::url( get_post_comments_feed_link( $post_id ), "comment on #{$post_id}" );
		}
	}

	/** Public post types plus the block types that are rendered inside pages. */
	private static function matters( $post ) {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		return in_array( $post->post_type, self::LAYOUT_TYPES, true ) || is_post_type_viewable( $post->post_type );
	}
}
