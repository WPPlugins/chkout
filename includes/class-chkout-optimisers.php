<?php
/**
 * Performance plugin compatibility.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the storefront tag early and byte-identical.
 */
final class Chkout_Optimisers {
	/**
	 * Register supported optimiser exclusions.
	 *
	 * @return void
	 */
	public static function init() {
		$filters = array(
			'litespeed_optimize_js_excludes',
			'litespeed_optm_js_defer_exc',
			'litespeed_optm_gm_js_exc',
			'rocket_exclude_js',
			'rocket_exclude_defer_js',
			'rocket_delay_js_exclusions',
		);

		foreach ( $filters as $filter ) {
			add_filter( $filter, array( self::class, 'add_exclusions' ) );
		}
	}

	/**
	 * Add stable identifiers recognised by LiteSpeed Cache and WP Rocket.
	 *
	 * @param mixed $exclusions Existing exclusions.
	 * @return array<int, string>
	 */
	public static function add_exclusions( $exclusions ) {
		$exclusions = is_array( $exclusions ) ? $exclusions : array();
		return array_values(
			array_unique(
				array_merge(
					$exclusions,
					array(
						'data-chkout-tag',
						'cdn.chkout.app',
						'cdn-dev.chkout.dev',
						'cdn-staging.chkout.dev',
					)
				)
			)
		);
	}
}
