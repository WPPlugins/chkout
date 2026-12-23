<?php
/**
 * Clean plugin removal helpers.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Removes site-scoped Chkout data and best-effort unlinks Core. */
final class Chkout_Uninstall {
	/** Run for every site in a multisite network, or the current site. */
	public static function run() {
		if ( is_multisite() ) {
			$offset = 0;
			do {
				$site_ids = get_sites(
					array(
						'fields'  => 'ids',
						'number'  => 100,
						'offset'  => $offset,
						'orderby' => 'id',
						'order'   => 'ASC',
					)
				);
				foreach ( $site_ids as $site_id ) {
					switch_to_blog( (int) $site_id );
					try {
						self::run_current_site();
					} finally {
						restore_current_blog();
					}
				}
				$page_size = count( $site_ids );
				$offset   += $page_size;
			} while ( 100 === $page_size );
			return;
		}
		self::run_current_site();
	}

	/** Best-effort unlink using the current environment, then clear local credentials. */
	public static function disconnect_current_site() {
		Chkout_WooCommerce_Webhooks::remove();
		// Invalidate in-flight redeems before a potentially slow unlink request.
		update_option( 'chkout_connection_generation', wp_generate_uuid4(), false );
		self::clear_pending_states();
		$secret   = (string) get_option( 'chkout_site_secret', '' );
		$home_url = (string) get_option( 'chkout_linked_home_url', '' );
		// Copied credentials must never disconnect the original storefront.
		if ( '' !== $secret && '' !== $home_url && Chkout_Home_Url::normalise( home_url() ) === $home_url ) {
			$path      = '/v1/integrations/wordpress/unlink';
			$timestamp = time();
			wp_remote_post(
				Chkout_Env::api_url() . $path,
				array(
					'headers' => array(
						'X-Chkout-Home-Url'  => $home_url,
						'X-Chkout-Timestamp' => (string) $timestamp,
						'X-Chkout-Signature' => Chkout_Signature::sign( $secret, $timestamp, 'POST', $path, $home_url ),
					),
					'timeout' => 3,
				)
			);
		}

		// The landing page key and content-editing consent belong to the link: a new link asks again.
		foreach ( array( 'chkout_channel_id', 'chkout_site_secret', 'chkout_linked_home_url', 'chkout_link_state', 'chkout_landing_pages', 'chkout_page_secret_key', 'chkout_content_editor', 'chkout_reviews_structured_data', 'chkout_page_modules_domain' ) as $name ) {
			delete_option( $name );
		}
		delete_transient( 'chkout_link_status_checked' );
	}

	/** Remove indexed handshakes from both persistent caches and the database. */
	private static function clear_pending_states() {
		global $wpdb;
		$pending = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'chkout_pending_connect_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Discover only plugin-owned pending states.
		foreach ( $pending as $name ) {
			delete_transient( 'chkout_connect_' . substr( $name, strlen( 'chkout_pending_connect_' ) ) );
			delete_option( $name );
		}
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Invalidate all pending handshakes when changing environment.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_chkout_connect_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_chkout_connect_' ) . '%'
			)
		);
		foreach ( $names as $name ) {
			if ( 0 === strpos( $name, '_transient_chkout_connect_' ) ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			}
			delete_option( $name );
		}
	}

	/** Best-effort unlink, then delete every plugin option and transient. */
	public static function run_current_site() {
		self::disconnect_current_site();
		// The staff fast mode refresh (CHK-3243), still scheduled on a site
		// uninstalled before its first request after the CHK-4697 upgrade.
		wp_clear_scheduled_hook( 'chkout_tag_mode_refresh' );
		// Left by the self-updater in 0.4.0 to 0.7.0; a network-wide site transient the option sweep below misses.
		delete_site_transient( 'chkout_self_update_manifest' );
		global $wpdb;
		$prefix = $wpdb->esc_like( 'chkout_' ) . '%';
		$names  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix cleanup must include unknown future plugin options.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$prefix,
				$wpdb->esc_like( '_transient_chkout_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_chkout_' ) . '%'
			)
		);
		foreach ( $names as $name ) {
			delete_option( $name );
		}
	}
}
