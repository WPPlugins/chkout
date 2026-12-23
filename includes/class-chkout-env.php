<?php
/**
 * Plugin environment mapping.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves environment-specific service origins.
 */
final class Chkout_Env {
	/**
	 * Resolve an environment, preserving existing configuration until selected.
	 *
	 * @param string|null $saved Optional persisted snapshot, bypassing the option cache.
	 * @return string
	 */
	public static function environment( $saved = null ) {
		$saved = null === $saved ? get_option( 'chkout_environment', '' ) : $saved;
		if ( in_array( $saved, array( 'dev', 'staging', 'production' ), true ) ) {
			return $saved;
		}
		$configured = defined( 'CHKOUT_ENV' ) ? strtolower( (string) CHKOUT_ENV ) : 'production';
		return in_array( $configured, array( 'local', 'dev', 'staging', 'production' ), true ) ? $configured : 'production';
	}

	/**
	 * Return the canonical CDN host for this environment.
	 *
	 * @return string
	 */
	public static function cdn_host() {
		$environment = self::environment();
		$hosts       = array(
			'dev'     => 'https://cdn-dev.chkout.dev',
			'local'   => 'https://facet.local.chkout.dev',
			'staging' => 'https://cdn-staging.chkout.dev',
		);

		return isset( $hosts[ $environment ] ) ? $hosts[ $environment ] : 'https://cdn.chkout.app';
	}

	/**
	 * Return the Studio origin for this environment.
	 *
	 * @return string
	 */
	public static function studio_url() {
		return self::service_url(
			array(
				'dev'     => 'https://studio-dev.chkout.dev',
				'local'   => 'https://studio-local.chkout.dev',
				'staging' => 'https://studio-staging.chkout.dev',
			),
			'https://studio.chkout.app'
		);
	}

	/**
	 * Return the Core API origin for this environment.
	 *
	 * @param string|null $saved_environment Optional persisted environment snapshot.
	 * @return string
	 */
	public static function api_url( $saved_environment = null ) {
		return self::service_url(
			array(
				'dev'     => 'https://edge-dev.chkout.dev',
				'local'   => 'http://localhost:8787',
				'staging' => 'https://edge-staging.chkout.dev',
			),
			'https://edge.chkout.app',
			self::environment( $saved_environment )
		);
	}

	/**
	 * Resolve one environment URL map.
	 *
	 * @param array<string, string> $urls       Non-production origins.
	 * @param string                $production Production origin.
	 * @param string|null           $environment Optional resolved environment.
	 * @return string
	 */
	private static function service_url( $urls, $production, $environment = null ) {
		$environment = null === $environment ? self::environment() : $environment;
		return isset( $urls[ $environment ] ) ? $urls[ $environment ] : $production;
	}
}
