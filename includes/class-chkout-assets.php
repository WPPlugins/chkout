<?php
/**
 * Admin asset cache versions.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Keep ZIP replacements fresh even while the plugin version is unchanged. */
final class Chkout_Assets {
	/**
	 * Version a bundled asset by its contents.
	 *
	 * @param string $relative_path Path within the plugin.
	 * @return string
	 */
	public static function version( $relative_path ) {
		$path = plugin_dir_path( CHKOUT_PLUGIN_FILE ) . $relative_path;
		// Generated styles can be absent in an unbuilt development checkout.
		if ( ! is_file( $path ) ) {
			return CHKOUT_PLUGIN_VERSION;
		}
		return CHKOUT_PLUGIN_VERSION . '-' . substr( hash_file( 'sha256', $path ), 0, 12 );
	}
}
