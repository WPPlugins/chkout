<?php
/**
 * Canonical Chkout tag snippet renderer.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the generated canonical snippet for validated inputs.
 */
final class Chkout_Snippet {
	/**
	 * A Chkout channel id.
	 *
	 * @var string
	 */
	public const CHANNEL_ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

	/**
	 * Hosts a plugin build may target.
	 *
	 * @var string[]
	 */
	private const ALLOWED_CDN_HOSTS = array(
		'https://facet.local.chkout.dev',
		'https://cdn-dev.chkout.dev',
		'https://cdn-staging.chkout.dev',
		'https://cdn.chkout.app',
	);

	/**
	 * Render the preconnect tag and script body.
	 *
	 * @param string      $channel_id Chkout channel UUID.
	 * @param string      $cdn_host   Exact Chkout CDN origin.
	 * @param bool        $fast       Load tag.js as a blocking script (CHK-3243).
	 * @param string|null $consent    Landing-page consent mode, or no consent gate.
	 * @return array{preconnect: string, script: string}|array{}
	 */
	public static function render( $channel_id, $cdn_host, $fast = false, $consent = null ) {
		if ( 1 !== preg_match( self::CHANNEL_ID_PATTERN, $channel_id ) ) {
			return array();
		}

		if ( ! in_array( $cdn_host, self::ALLOWED_CDN_HOSTS, true ) ) {
			return array();
		}

		$snippet = require __DIR__ . '/snippet.generated.php';
		$search  = array( '__CHKOUT_CHANNEL_ID__', '__CHKOUT_CDN_HOST__' );
		$replace = array( $channel_id, $cdn_host );

		$script_key = $fast ? 'script_fast' : 'script';
		if ( null !== $consent ) {
			if ( $fast || ! in_array( $consent, array( 'decide', 'granted-by-default' ), true ) ) {
				return array();
			}
			$script_key = 'script_' . $consent;
		}
		return array(
			'preconnect' => str_replace( $search, $replace, $snippet['preconnect'] ),
			'script'     => str_replace( $search, $replace, $snippet[ $script_key ] ),
		);
	}

	/**
	 * The script that shows a landing page with the asset variants its visitor
	 * was given last time (CHK-4089). The page's own meta says what it is for.
	 *
	 * @return string
	 */
	public static function asset_variants() {
		$snippet = require __DIR__ . '/snippet.generated.php';
		return $snippet['asset_variants'];
	}
}
