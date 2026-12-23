<?php
/**
 * Shared WordPress site URL normalisation.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Canonicalises WordPress home URLs to the backend contract.
 */
final class Chkout_Home_Url {
	/**
	 * Normalise one home URL, preserving subdirectory multisite paths.
	 *
	 * @param string $input Candidate URL.
	 * @return string|null
	 */
	public static function normalise( $input ) {
		$parts = wp_parse_url( (string) $input );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && 'localhost' === $host ) ) {
			return null;
		}

		$port = isset( $parts['port'] ) ? absint( $parts['port'] ) : 0;
		if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			$port = 0;
		}
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';

		return $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $path;
	}
}
