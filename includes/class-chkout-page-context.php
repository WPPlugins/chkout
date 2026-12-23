<?php
/**
 * WordPress and WooCommerce page context.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Derives the stable context consumed by the canonical tag.
 */
final class Chkout_Page_Context {
	/**
	 * Return the canonical single-letter page type.
	 *
	 * @return string
	 */
	public static function page_type() {
		if ( function_exists( 'is_product' ) && is_product() ) {
			return 'p';
		}

		if (
			function_exists( 'is_shop' ) &&
			( is_shop() || is_product_category() || is_product_tag() )
		) {
			return 'c';
		}

		if ( is_home() || is_category() || is_tag() || is_search() ) {
			return 'l';
		}

		if ( is_singular( 'post' ) ) {
			return 'a';
		}

		return 'o';
	}

	/**
	 * Return the parent product source reference on product pages.
	 *
	 * @return int
	 */
	public static function product_source_ref() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return 0;
		}

		$product_id = absint( get_queried_object_id() );
		if ( ! function_exists( 'wc_get_product' ) ) {
			return $product_id;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return 0;
		}

		$parent_id = absint( $product->get_parent_id() );
		return $parent_id > 0 ? $parent_id : $product_id;
	}
}
