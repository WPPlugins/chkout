<?php
/**
 * Page-module descriptor boundary: version one (CHK-4022) and version two
 * (landing-page-modules ADR, "WordPress filters the page locally").
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps non-executable module data only for this page and linked channel.
 *
 * A v2 descriptor names the scripts the SRI-pinned components.js loads with
 * their own SRI: each at this environment's CDN, on the linked channel's
 * `/x/<channel>/<sha256>/<generation>` address, with an integrity equal to
 * that hash, and each library pin at `/lib/vendor/<name>/<version>/<sha256>.js`.
 * Drafts (capability URLs) are refused: they need a single-use check token
 * this plugin does not take yet.
 */
final class Chkout_Page_Modules {
	/** What this plugin's filter keeps, on the signed page request. */
	public const CAPABILITY = 'page-modules/1';

	private const ELEMENT_ID     = 'chkout-page-modules';
	private const MAX_BYTES      = 262144;
	private const MAX_MODULES    = 32;
	private const MAX_PINS       = 8;
	private const MAX_GENERATION = 2147483647;
	private const HASH           = '[a-f0-9]{64}';

	/**
	 * Parse exactly one descriptor, reject ambiguity, and re-encode safe JSON.
	 * Never fetch code here: components.js loads module code with SRI.
	 *
	 * @param string $html     Complete fetched document.
	 * @param bool   $allow_v2 Whether a v2 descriptor (executable modules) may
	 *                         be kept: only when Chkout sent the page's policy.
	 * @return array{source: string, json: string, css: bool, version: int}|null
	 */
	public static function from_document( $html, $allow_v2 = false ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		$ids       = 0;
		$pages     = array();
		while ( $processor->next_tag() ) {
			if ( self::ELEMENT_ID === $processor->get_attribute( 'id' ) ) {
				++$ids;
			}
			if ( 'META' === $processor->get_tag() ) {
				$name = $processor->get_attribute( 'name' );
				if ( 'chkout:preview' === $name ) {
					return null;
				}
				if ( 'chkout:landing-page' === $name ) {
					$pages[] = $processor->get_attribute( 'content' );
				}
			}
		}
		if ( 1 !== $ids || 1 !== count( $pages ) || ! is_string( $pages[0] ) ) {
			return null;
		}
		preg_match_all( '/<script\b[^>]*>[\s\S]*?<\/script\s*>/i', $html, $scripts );
		foreach ( $scripts[0] as $source ) {
			$tag = new WP_HTML_Tag_Processor( $source );
			if ( ! $tag->next_tag( 'script' ) || self::ELEMENT_ID !== $tag->get_attribute( 'id' ) ) {
				continue;
			}
			if ( 'application/json' !== $tag->get_attribute( 'type' ) || null !== $tag->get_attribute( 'src' ) || 1 !== preg_match( '/\A<script\b[^>]*>([\s\S]*)<\/script\s*>\z/i', $source, $match ) || strlen( $match[1] ) > self::MAX_BYTES ) {
				return null;
			}
			$data = json_decode( $match[1], false, 64 );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( $data ) ) {
				return null;
			}
			$version = $data->version ?? null;
			if ( ! ( 1 === $version && self::valid( $data, $pages[0] ) ) && ! ( 2 === $version && $allow_v2 && self::valid_v2( $data, $pages[0] ) ) ) {
				return null;
			}
			$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP, 64 );
			if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
				return null;
			}
			$css = false;
			foreach ( $data->modules as $module ) {
				$css = $css || property_exists( $module, 'css' );
			}
			return array(
				'source'  => $source,
				'json'    => $json,
				'css'     => $css,
				'version' => $version,
			);
		}
		return null;
	}

	/**
	 * Print only re-encoded data, with a fixed non-executable script type/id.
	 *
	 * @param string $json JSON previously validated by from_document().
	 * @return void
	 */
	public static function print_descriptor( $json ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated JSON encoded with JSON_HEX_TAG | JSON_HEX_AMP; HTML escaping would corrupt the data block.
		echo '<script type="application/json" id="chkout-page-modules">' . $json . '</script>';
	}

	/**
	 * Check the closed v1 shape. Metadata is data; executable references are
	 * only js/css. A future executable field requires a new descriptor version.
	 *
	 * @param mixed  $data Descriptor value.
	 * @param string $page Page/revision marker from this document.
	 * @return bool
	 */
	private static function valid( $data, $page ) {
		if ( ! self::keys( $data, array( 'version', 'channelId', 'pageId', 'revisionId', 'modules' ) ) ) {
			return false;
		}
		$fields = get_object_vars( $data );
		if ( 1 !== $fields['version'] || ! self::token( $fields['channelId'] ) || strlen( $fields['channelId'] ) > 64 || get_option( 'chkout_channel_id', '' ) !== $fields['channelId'] || ! self::token( $fields['pageId'] ) || ! self::token( $fields['revisionId'] ) || $fields['pageId'] . ':' . $fields['revisionId'] !== $page || ! is_array( $fields['modules'] ) || count( $fields['modules'] ) < 1 || count( $fields['modules'] ) > 32 ) {
			return false;
		}
		$seen = array();
		foreach ( $data->modules as $module ) {
			if ( ! self::keys( $module, array( 'key', 'revisionId', 'contractMajor', 'js', 'settings', 'manifest' ), array( 'css' ) ) ) {
				return false;
			}
			$entry = get_object_vars( $module );
			if ( ! self::token( $entry['key'] ) || isset( $seen[ $entry['key'] ] ) || ! self::token( $entry['revisionId'] ) || ! is_int( $entry['contractMajor'] ) || $entry['contractMajor'] < 1 || $entry['contractMajor'] > 1000 || ! is_object( $entry['settings'] ) || ! is_object( $entry['manifest'] ) || ! self::asset( $entry['js'], $fields['channelId'], 'js' ) || ( property_exists( $module, 'css' ) && ! self::asset( $entry['css'], $fields['channelId'], 'css' ) ) ) {
				return false;
			}
			$seen[ $module->key ] = true;
		}
		return true;
	}

	/**
	 * An asset stays on this environment's CDN and the linked channel's path.
	 *
	 * @param mixed  $asset     Asset reference.
	 * @param string $channel   Linked channel.
	 * @param string $extension js or css.
	 * @return bool
	 */
	private static function asset( $asset, $channel, $extension ) {
		if ( ! self::keys( $asset, array( 'hash', 'url', 'integrity' ) ) || ! is_string( $asset->hash ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $asset->hash ) || Chkout_Env::cdn_host() . '/x/' . $channel . '/' . $asset->hash . '.' . $extension !== $asset->url || ! is_string( $asset->integrity ) || 1 !== preg_match( '/\Asha256-[A-Za-z0-9+\/]{43}=\z/', $asset->integrity ) ) {
			return false;
		}
		$digest = substr( $asset->integrity, 7 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SRI digest validation, never decoded executable content.
		$bytes = base64_decode( $digest, true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Require a canonical 32-byte SHA-256 SRI digest.
		if ( false === $bytes || 32 !== strlen( $bytes ) || base64_encode( $bytes ) !== $digest ) {
			return false;
		}
		// Facet wraps JS factories: their SRI covers the wrapper, not the path hash.
		// CSS is served unchanged, so its path hash and SRI must match locally.
		return 'css' !== $extension || hash_equals( hex2bin( $asset->hash ), $bytes );
	}

	/**
	 * Check the closed v2 shape (`PageModuleDescriptorV2` in
	 * landing-page-contracts). Every URL must be the one the contract builds
	 * from this environment's CDN, the linked channel and the asset's hash.
	 *
	 * @param mixed  $data Descriptor value.
	 * @param string $page Page/revision marker from this document.
	 * @return bool
	 */
	private static function valid_v2( $data, $page ) {
		if ( ! self::keys( $data, array( 'version', 'channelId', 'pageId', 'revisionId', 'draft', 'modules' ) ) ) {
			return false;
		}
		$fields  = get_object_vars( $data );
		$channel = $fields['channelId'];
		if ( 2 !== $fields['version'] || false !== $fields['draft'] || ! self::token( $channel ) || strlen( $channel ) > 64 || get_option( 'chkout_channel_id', '' ) !== $channel || ! self::token( $fields['pageId'] ) || ! self::token( $fields['revisionId'] ) || $fields['pageId'] . ':' . $fields['revisionId'] !== $page || ! is_array( $fields['modules'] ) || count( $fields['modules'] ) < 1 || count( $fields['modules'] ) > self::MAX_MODULES ) {
			return false;
		}
		$seen = array();
		foreach ( $fields['modules'] as $module ) {
			if ( ! self::keys( $module, array( 'key', 'revisionId', 'contractMajor', 'registrationKey', 'graphHash', 'scopeToken', 'settings', 'manifest', 'js', 'pins' ), array( 'writtenBinds', 'css' ) ) ) {
				return false;
			}
			$entry = get_object_vars( $module );
			if ( ! self::token( $entry['key'] ) || isset( $seen[ $entry['key'] ] ) || ! self::token( $entry['revisionId'] ) || ! is_int( $entry['contractMajor'] ) || $entry['contractMajor'] < 1 || $entry['contractMajor'] > 1000 || ! self::hash( $entry['registrationKey'] ) || ! self::hash( $entry['graphHash'] ) || ! is_string( $entry['scopeToken'] ) || 1 !== preg_match( '/\Ax-[a-f0-9]{16}\z/', $entry['scopeToken'] ) || ! is_object( $entry['settings'] ) || ! is_object( $entry['manifest'] ) ) {
				return false;
			}
			if ( array_key_exists( 'writtenBinds', $entry ) && ! self::binds( $entry['writtenBinds'] ) ) {
				return false;
			}
			if ( ! self::live_asset( $entry['js'], $channel, 'js' ) || ( array_key_exists( 'css', $entry ) && ! self::live_asset( $entry['css'], $channel, 'css' ) ) || ! self::pins( $entry['pins'] ) ) {
				return false;
			}
			$seen[ $entry['key'] ] = true;
		}
		return true;
	}

	/**
	 * A live v2 asset: `<cdn>/x/<channel>/<sha256>/<generation>.<ext>`, whose
	 * SRI digest is exactly that hash (the served bytes are the hashed bytes).
	 *
	 * @param mixed  $asset     Asset reference.
	 * @param string $channel   Linked channel.
	 * @param string $extension js or css.
	 * @return bool
	 */
	private static function live_asset( $asset, $channel, $extension ) {
		if ( ! self::keys( $asset, array( 'hash', 'url', 'integrity' ) ) || ! self::hash( $asset->hash ) || ! is_string( $asset->url ) ) {
			return false;
		}
		$pattern = '#\A' . preg_quote( Chkout_Env::cdn_host() . '/x/' . $channel . '/' . $asset->hash . '/', '#' ) . '(0|[1-9][0-9]{0,9})' . preg_quote( '.' . $extension, '#' ) . '\z#';
		if ( 1 !== preg_match( $pattern, $asset->url, $match ) || (int) $match[1] > self::MAX_GENERATION ) {
			return false;
		}
		return self::integrity_of( $asset->integrity, $asset->hash );
	}

	/**
	 * Library pins in their closed shape, each on this environment's CDN at
	 * its content-addressed `/lib/vendor/` path with a matching SRI.
	 *
	 * @param mixed $pins Pin list.
	 * @return bool
	 */
	private static function pins( $pins ) {
		if ( ! is_array( $pins ) || count( $pins ) > self::MAX_PINS ) {
			return false;
		}
		$names = array();
		foreach ( $pins as $pin ) {
			if ( ! self::keys( $pin, array( 'name', 'version', 'url', 'integrity' ) ) || ! is_string( $pin->name ) || 1 !== preg_match( '/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $pin->name ) || 1 === preg_match( '/\A\.+\z/', $pin->name ) || isset( $names[ $pin->name ] ) ) {
				return false;
			}
			if ( ! is_string( $pin->version ) || strlen( $pin->version ) > 64 || 1 !== preg_match( '/\A(?:0|[1-9]\d{0,8})\.(?:0|[1-9]\d{0,8})\.(?:0|[1-9]\d{0,8})(?:-[0-9A-Za-z]+(?:\.[0-9A-Za-z]+)*)?\z/', $pin->version ) || ! is_string( $pin->url ) ) {
				return false;
			}
			$pattern = '#\A' . preg_quote( Chkout_Env::cdn_host() . '/lib/vendor/' . $pin->name . '/' . $pin->version . '/', '#' ) . '(' . self::HASH . ')\.js\z#';
			if ( 1 !== preg_match( $pattern, $pin->url, $match ) || ! self::integrity_of( $pin->integrity, $match[1] ) ) {
				return false;
			}
			$names[ $pin->name ] = true;
		}
		return true;
	}

	/**
	 * The compiler's bind keys: a list of non-empty strings.
	 *
	 * @param mixed $binds Bind keys.
	 * @return bool
	 */
	private static function binds( $binds ) {
		if ( ! is_array( $binds ) ) {
			return false;
		}
		foreach ( $binds as $bind ) {
			if ( ! is_string( $bind ) || '' === $bind ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A canonical SHA-256 SRI value whose digest is the given hex hash.
	 *
	 * @param mixed  $integrity SRI value.
	 * @param string $hash      Lower-case hex SHA-256.
	 * @return bool
	 */
	private static function integrity_of( $integrity, $hash ) {
		// The canonical spelling only, as the page loader compares it.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SRI represents the asset's SHA-256 digest in base64.
		return is_string( $integrity ) && hash_equals( 'sha256-' . base64_encode( hex2bin( $hash ) ), $integrity );
	}

	/**
	 * A lower-case hex SHA-256.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function hash( $value ) {
		return is_string( $value ) && 1 === preg_match( '/\A' . self::HASH . '\z/', $value );
	}

	/**
	 * Require every mandatory key and reject every unknown key.
	 *
	 * @param mixed    $value    Object value.
	 * @param string[] $required Mandatory fields.
	 * @param string[] $optional Optional fields.
	 * @return bool
	 */
	private static function keys( $value, $required, $optional = array() ) {
		if ( ! is_object( $value ) ) {
			return false;
		}
		$keys = array_keys( get_object_vars( $value ) );
		return ! array_diff( $required, $keys ) && ! array_diff( $keys, array_merge( $required, $optional ) );
	}

	/**
	 * A page/channel/module identifier with no URL or marker delimiters.
	 *
	 * @param mixed $value Identifier.
	 * @return bool
	 */
	private static function token( $value ) {
		return is_string( $value ) && 1 === preg_match( '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}\z/', $value );
	}
}
