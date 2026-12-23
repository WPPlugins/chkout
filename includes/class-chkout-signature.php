<?php
/**
 * Signed plugin-to-Core requests.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the shared HMAC request signature.
 */
final class Chkout_Signature {
	/**
	 * Sign one request using the linked site's secret.
	 *
	 * @param string $secret    Site secret.
	 * @param int    $timestamp Unix seconds.
	 * @param string $method    HTTP method.
	 * @param string $path      Absolute request path.
	 * @param string $home_url  Normalised WordPress home URL.
	 * @return string
	 */
	public static function sign( $secret, $timestamp, $method, $path, $home_url ) {
		$message = (string) $timestamp . "\n" . strtoupper( $method ) . "\n" . $path . "\n" . $home_url;
		return hash_hmac( 'sha256', $message, $secret );
	}
}
