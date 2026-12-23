<?php
/**
 * Local output boundary for complete Chkout landing-page documents.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Keeps page markup, with only the bundled loader and Chkout components executable. */
final class Chkout_Landing_Page_Html {
	/** An opening style tag, including quoted attribute values containing >. */
	private const STYLE_OPEN = '<style\b(?:[^\'">]|"[^"]*"|\'[^\']*\')*>';

	/** A JSON-LD element exactly as channel-pages writes it, with no other attribute. */
	private const JSON_LD = '/\A<script type="application\/ld\+json">([\s\S]*)<\/script>\z/';

	/**
	 * Filter HTML at output, including documents kept by an older plugin build.
	 * Never permit remote inline code through KSES. The page's consent markers
	 * select this plugin's generated loader source; external components must
	 * name this environment's content-addressed bundle and matching SRI hash.
	 *
	 * @param string $html     Complete upstream document.
	 * @param bool   $allow_v2 Whether Chkout sent the page's own policy, so a
	 *                         v2 module descriptor may be kept (see
	 *                         Chkout_Page_Modules::from_document()).
	 * @return void
	 */
	public static function render( $html, $allow_v2 = false ) {
		$loader   = self::local_loader( $html );
		$variants = self::local_asset_variants( $html );
		$modules  = Chkout_Page_Modules::from_document( $html, $allow_v2 );
		// Older supported WordPress releases omit display. Keep layout and hidden
		// content intact, without bypassing KSES's CSS value/protocol checks.
		$safe_styles = static function ( $properties ) {
			if ( ! in_array( 'display', $properties, true ) ) {
				$properties[] = 'display';
			}
			return $properties;
		};
		if ( 1 === preg_match( '/\A<!doctype html>/i', $html ) ) {
			echo '<!doctype html>';
			$html = substr( $html, strlen( '<!doctype html>' ) );
		}
		$parts = preg_split( '/(<script\b[^>]*>[\s\S]*?<\/script\s*>|' . self::STYLE_OPEN . '[\s\S]*?<\/style\s*>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $part ) {
			if ( 1 === preg_match( '/\A<script\b/i', $part ) ) {
				if ( null !== $modules && $part === $modules['source'] ) {
					Chkout_Page_Modules::print_descriptor( $modules['json'] );
					$modules = null;
				} elseif ( null !== $loader && 1 === preg_match( '/\A<script\s*>/i', $part ) ) {
					self::print_loader( $loader );
					$loader = null;
				} elseif ( null !== $variants && 1 === preg_match( '/\A<script\s*>/i', $part ) ) {
					// The renderer writes it second, after the stylesheet it changes.
					self::print_loader( $variants );
					$variants = null;
				} elseif ( 1 === preg_match( self::JSON_LD, $part, $json_ld ) ) {
					self::print_json_ld( $json_ld[1] );
				} else {
					self::print_script( $part );
				}
			} elseif ( 1 === preg_match( '/\A<style\b/i', $part ) ) {
				self::print_style( $part );
			} else {
				add_filter( 'safe_style_css', $safe_styles );
				try {
					echo wp_kses( $part, self::allowed_html(), array( 'https', 'http', 'mailto', 'tel' ) );
				} finally {
					remove_filter( 'safe_style_css', $safe_styles );
				}
			}
		}
	}

	/**
	 * Use the plugin's loader even if the page service ships a different build.
	 * The renderer's markers retain consent and preview behaviour; remote
	 * JavaScript is discarded. No loader is made for withheld consent, a
	 * preview, malformed markers, or a document without an inline bootstrap.
	 *
	 * @param string $html Complete upstream document.
	 * @return string|null
	 */
	private static function local_loader( $html ) {
		if ( 1 !== preg_match( '/<script\s*>/i', $html ) ) {
			return null;
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		$markers   = array();
		while ( $processor->next_tag( 'meta' ) ) {
			$name = $processor->get_attribute( 'name' );
			if ( in_array( $name, array( 'chkout:landing-page', 'chkout:consent', 'chkout:preview' ), true ) ) {
				if ( array_key_exists( $name, $markers ) ) {
					return null;
				}
				$markers[ $name ] = $processor->get_attribute( 'content' );
			}
		}
		// The renderer emits no consent marker when Core has published no rule.
		// An explicitly malformed/withheld marker still fails closed.
		$mode = array_key_exists( 'chkout:consent', $markers ) ? $markers['chkout:consent'] : 'off';
		if ( ! isset( $markers['chkout:landing-page'] ) || array_key_exists( 'chkout:preview', $markers ) || ! in_array( $mode, array( 'ask', 'granted-by-default', 'off' ), true ) ) {
			return null;
		}
		$consent = 'ask' === $mode ? 'decide' : ( 'off' === $mode ? null : $mode );
		$snippet = Chkout_Snippet::render( (string) get_option( 'chkout_channel_id', '' ), Chkout_Env::cdn_host(), false, $consent );
		return $snippet['script'] ?? null;
	}

	/**
	 * The plugin's own script for the asset variants a page names for the
	 * linked channel (CHK-4089), only where the tag runs: it acts on what the
	 * tag's library chose, with the consent the loader needs.
	 *
	 * @param string $html Complete upstream document.
	 * @return string|null
	 */
	private static function local_asset_variants( $html ) {
		if ( null === self::local_loader( $html ) ) {
			return null;
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		$found     = array();
		while ( $processor->next_tag( 'meta' ) ) {
			if ( 'chkout:asset-variants' === $processor->get_attribute( 'name' ) ) {
				$found[] = $processor->get_attribute( 'content' );
			}
		}
		$data = 1 === count( $found ) && is_string( $found[0] ) ? json_decode( $found[0], true ) : null;
		if ( ! is_array( $data ) || ( $data['c'] ?? null ) !== (string) get_option( 'chkout_channel_id', '' ) ) {
			return null;
		}
		return Chkout_Snippet::asset_variants();
	}

	/**
	 * Allow only the bundled bootstrap's exact bytes alongside the page policy.
	 * This keeps independently released plugin and page-service builds working
	 * together without accepting a new executable source from the response.
	 * Review JSON-LD (`print_json_ld`) needs no hash: a browser never executes
	 * an `application/ld+json` element, so script-src does not apply to it.
	 *
	 * @param string $html   Complete upstream document.
	 * @param string $policy Upstream content security policy.
	 * @return string
	 */
	public static function content_security_policy( $html, $policy ) {
		$loader = self::local_loader( $html );
		// A v2 descriptor runs module code: only under Chkout's own policy for
		// the page, never this plugin's fallback, which allows any HTTPS image.
		$upstream = '' !== trim( $policy );
		$modules  = Chkout_Page_Modules::from_document( $html, $upstream );
		if ( ! $upstream ) {
			$policy = self::fallback_policy( $html, null !== $loader );
		}
		if ( null !== $modules && $modules['css'] ) {
			$policy = self::permit_source( $policy, 'style-src', Chkout_Env::cdn_host() );
		}
		if ( null === $loader ) {
			return $policy;
		}
		foreach ( array_filter( array( $loader, self::local_asset_variants( $html ) ) ) as $script ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- CSP hashes encode a SHA-256 digest, never executable content.
			$hash   = "'sha256-" . base64_encode( hash( 'sha256', $script, true ) ) . "'";
			$policy = self::permit_source( $policy, 'script-src', $hash );
		}
		return $policy;
	}

	/**
	 * Add one locally selected source to a directive and its element override.
	 *
	 * @param string $policy    Existing policy.
	 * @param string $name      script-src or style-src.
	 * @param string $source    Fixed CDN origin or locally computed hash.
	 * @return string
	 */
	private static function permit_source( $policy, $name, $source ) {
		$directives = explode( ';', $policy );
		$found      = false;
		foreach ( $directives as &$directive ) {
			if ( 1 === preg_match( '/\A\s*(' . preg_quote( $name, '/' ) . '(?:-elem)?)(\s|$)/i', $directive, $match ) ) {
				$directive = trim( str_replace( "'none'", '', trim( $directive ) ) );
				if ( ! in_array( $source, preg_split( '/\s+/', $directive ), true ) ) {
					$directive .= ' ' . $source;
				}
				$found = $found || strtolower( $match[1] ) === $name;
			}
		}
		unset( $directive );
		if ( ! $found ) {
			$directives[] = $name . ' ' . $source;
		}
		return implode( ';', $directives );
	}

	/**
	 * A local policy when the page service sends none. Passive page assets may
	 * use HTTPS; executable and submission sources stay environment-specific.
	 * Provider names select fixed sources, never URLs copied from the document.
	 *
	 * @param string $html Complete upstream document.
	 * @param bool   $tag  Whether the bundled tag loader runs.
	 * @return string
	 */
	private static function fallback_policy( $html, $tag ) {
		$cdn     = Chkout_Env::cdn_host();
		$api     = Chkout_Env::api_url();
		$scripts = array( $cdn );
		$connect = array( $cdn, $api );
		$frames  = array();
		if ( $tag ) {
			// Match the renderer: legacy tag experiences compile DTL operations.
			$scripts[] = "'unsafe-eval'";
		}
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'form' ) ) {
			$url = $processor->get_attribute( 'data-submit-url' );
			if ( ! is_string( $url ) || ! self::is_submit_url( $url ) ) {
				continue;
			}
			$provider = $processor->get_attribute( 'data-bot-provider' );
			// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- CSP source declarations for merchant-configured CAPTCHA forms, not offloaded plugin files; disclosed in readme.txt.
			if ( 'turnstile' === $provider ) {
				$scripts[] = 'https://challenges.cloudflare.com';
				$frames[]  = 'https://challenges.cloudflare.com';
			} elseif ( 'recaptcha_v2' === $provider ) {
				$scripts[] = 'https://www.google.com/recaptcha/';
				$scripts[] = 'https://www.gstatic.com/recaptcha/';
				$frames[]  = 'https://www.google.com/recaptcha/';
				$frames[]  = 'https://recaptcha.google.com/recaptcha/';
				$connect[] = 'https://www.google.com/recaptcha/';
			}
			// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
		}
		return implode(
			'; ',
			array(
				"default-src 'none'",
				'script-src ' . implode( ' ', array_unique( $scripts ) ),
				"style-src 'unsafe-inline' https:",
				"img-src 'self' https: data:",
				"font-src 'self' https: data:",
				"media-src 'self' https:",
				'connect-src ' . implode( ' ', array_unique( $connect ) ),
				'frame-src ' . ( $frames ? implode( ' ', array_unique( $frames ) ) : "'none'" ),
				"object-src 'none'",
				"form-action 'none'",
				"frame-ancestors 'none'",
				"base-uri 'none'",
			)
		);
	}

	/**
	 * Print bundled source without changing the bytes named by the CSP hash.
	 *
	 * @param string $script Locally generated JavaScript for validated inputs.
	 * @return void
	 */
	private static function print_loader( $script ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Bundled canonical JavaScript, never remote code; escaping would change executable syntax and the CSP hash.
		echo '<script>' . $script . '</script>';
	}

	/**
	 * Print the page's review schema.org JSON-LD (CHK-4238), which search
	 * engines read from the served document. Only a JSON object or array is
	 * kept, and it is re-encoded locally with <, >, &, ' and " escaped, so no
	 * response, cached or upstream, can close the element or add markup. The
	 * type is fixed, so the element is data a browser never executes.
	 *
	 * @param string $json The element's text as channel-pages wrote it.
	 * @return void
	 */
	private static function print_json_ld( $json ) {
		$decoded = json_decode( $json );
		if ( ! is_object( $decoded ) && ! is_array( $decoded ) ) {
			return;
		}
		$encoded = wp_json_encode( $decoded, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( false === $encoded ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON re-encoded locally with every HTML-significant character escaped; HTML escaping would corrupt the JSON.
		echo '<script type="application/ld+json">' . $encoded . '</script>';
	}

	/**
	 * Print only scripts whose executable source is constrained locally.
	 *
	 * @param string $html One script element, including its closing tag.
	 * @return void
	 */
	private static function print_script( $html ) {
		if ( 1 !== preg_match( '/\A<script\b([^>]*)>\s*<\/script\s*>\z/i', $html, $match ) ) {
			return;
		}
		$attrs     = wp_kses_hair( $match[1], array( 'https' ) );
		$src       = $attrs['src']['value'] ?? '';
		$integrity = $attrs['integrity']['value'] ?? '';
		$pattern   = '#\A' . preg_quote( Chkout_Env::cdn_host(), '#' ) . '/lib/pages/([a-f0-9]{64})/components\.js\z#';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SRI represents the content-addressed bundle's SHA-256 digest in base64.
		if ( 1 !== preg_match( $pattern, $src, $hash ) || ! hash_equals( 'sha256-' . base64_encode( hex2bin( $hash[1] ) ), $integrity ) ) {
			return;
		}
		// The page loader starts modules, and review elements read reviews, only
		// for the channel named here: kept only when it is the linked channel.
		$channel = $attrs['data-chkout-channel']['value'] ?? '';
		$linked  = (string) get_option( 'chkout_channel_id', '' );
		$named   = '' !== $linked && $channel === $linked && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $linked ) ? sprintf( ' data-chkout-channel="%s"', esc_attr( $linked ) ) : '';
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript, WordPress.Security.EscapeOutput.OutputNotEscaped -- A standalone document does not run the WordPress theme or enqueue hooks; $named is built above with esc_attr().
		printf( '<script src="%s" integrity="%s" crossorigin="anonymous"%s defer></script>', esc_url( $src ), esc_attr( $integrity ), $named );
	}

	/**
	 * Preserve Core-sanitised stylesheet bytes in HTML's raw-text context.
	 * KSES rewrites > to &gt;, which a browser does not decode inside style.
	 * Recheck Core's no-< invariant locally before emitting CSS, so neither
	 * a cached nor an upstream response can close the element or inject HTML.
	 *
	 * @param string $html One complete style element.
	 * @return void
	 */
	private static function print_style( $html ) {
		if ( 1 !== preg_match( '/\A(' . self::STYLE_OPEN . ')([\s\S]*)<\/style\s*>\z/i', $html, $match ) || false !== strpos( $match[2], '<' ) ) {
			return;
		}
		$opening = new WP_HTML_Tag_Processor( $match[1] . '</style>' );
		if ( ! $opening->next_tag( 'style' ) ) {
			return;
		}
		echo '<style';
		foreach ( array( 'type', 'media' ) as $name ) {
			$value = $opening->get_attribute( $name );
			if ( is_string( $value ) ) {
				printf( ' %s="%s"', esc_attr( $name ), esc_attr( $value ) );
			}
		}
		echo '>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSS raw text must preserve >; the local no-< check prevents HTML injection and Core sanitises CSS before rendering.
		echo $match[2];
		echo '</style>';
	}

	/**
	 * HTML needed by the renderer and its server-rendered forms/components.
	 * Scripts, event handlers, frames, refresh directives and native form
	 * destinations are deliberately absent. KSES also checks URL protocols
	 * and inline style attributes.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function allowed_html() {
		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( array( 'script', 'style', 'iframe', 'object', 'embed', 'base', 'svg', 'math' ) as $tag ) {
			unset( $allowed[ $tag ] );
		}
		// KSES recognises data-* only; ARIA attributes must be named explicitly.
		$aria   = array(
			'aria-activedescendant',
			'aria-atomic',
			'aria-autocomplete',
			'aria-braillelabel',
			'aria-brailleroledescription',
			'aria-busy',
			'aria-checked',
			'aria-colcount',
			'aria-colindex',
			'aria-colindextext',
			'aria-colspan',
			'aria-controls',
			'aria-current',
			'aria-describedby',
			'aria-description',
			'aria-details',
			'aria-disabled',
			'aria-dropeffect',
			'aria-errormessage',
			'aria-expanded',
			'aria-flowto',
			'aria-grabbed',
			'aria-haspopup',
			'aria-hidden',
			'aria-invalid',
			'aria-keyshortcuts',
			'aria-label',
			'aria-labelledby',
			'aria-level',
			'aria-live',
			'aria-modal',
			'aria-multiline',
			'aria-multiselectable',
			'aria-orientation',
			'aria-owns',
			'aria-placeholder',
			'aria-posinset',
			'aria-pressed',
			'aria-readonly',
			'aria-relevant',
			'aria-required',
			'aria-roledescription',
			'aria-rowcount',
			'aria-rowindex',
			'aria-rowindextext',
			'aria-rowspan',
			'aria-selected',
			'aria-setsize',
			'aria-sort',
			'aria-valuemax',
			'aria-valuemin',
			'aria-valuenow',
			'aria-valuetext',
		);
		$global = array_fill_keys( array_merge( array( 'id', 'class', 'style', 'title', 'lang', 'dir', 'role', 'hidden', 'tabindex', 'data-*' ), $aria ), true );
		$extra  = array(
			'html'                   => array( 'lang', 'dir' ),
			'head'                   => array(),
			'body'                   => array(),
			'title'                  => array(),
			'meta'                   => array( 'charset', 'name', 'property', 'content' ),
			'link'                   => array( 'rel', 'href', 'type', 'crossorigin' ),
			'picture'                => array(),
			'source'                 => array( 'srcset', 'sizes', 'media', 'type' ),
			'time'                   => array( 'datetime' ),
			'form'                   => array( 'method', 'novalidate' ),
			'input'                  => array( 'type', 'name', 'value', 'required', 'disabled', 'checked', 'placeholder', 'maxlength', 'min', 'max', 'step', 'autocomplete', 'inputmode' ),
			'select'                 => array( 'name', 'required', 'disabled', 'multiple' ),
			'option'                 => array( 'value', 'selected', 'disabled' ),
			'textarea'               => array( 'name', 'required', 'disabled', 'placeholder', 'maxlength', 'rows', 'cols' ),
			'button'                 => array( 'type', 'name', 'value', 'disabled' ),
			'label'                  => array( 'for' ),
			'fieldset'               => array( 'disabled' ),
			'legend'                 => array(),
			'details'                => array( 'open', 'name' ),
			'chkout-consent'         => array(),
			'chkout-form'            => array( 'form' ),
			'chkout-cta'             => array( 'href', 'target', 'rel' ),
			'chkout-price'           => array( 'product', 'handle' ),
			'chkout-add-to-cart'     => array( 'product', 'variant', 'handle', 'href' ),
			'chkout-product-card'    => array( 'product', 'handle', 'href' ),
			'chkout-product-grid'    => array( 'collection', 'limit' ),
			'chkout-batched-product' => array( 'handle', 'batch' ),
		);
		foreach ( $extra as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( $global, array_fill_keys( $attributes, true ) );
		}
		$allowed['img'] = array_merge( $allowed['img'], $global, array_fill_keys( array( 'srcset', 'sizes', 'loading', 'decoding' ), true ) );

		$allowed['form']['data-submit-url']       = array( 'value_callback' => array( self::class, 'is_submit_url' ) );
		$allowed['form']['data-success-redirect'] = array( 'value_callback' => array( self::class, 'is_redirect_url' ) );
		return $allowed;
	}

	/**
	 * Keep form data on the selected Chkout environment's submission endpoint.
	 *
	 * @param string $url Attribute value.
	 * @return bool
	 */
	public static function is_submit_url( $url ) {
		return 1 === preg_match( '#\A' . preg_quote( Chkout_Env::api_url(), '#' ) . '/v1/public/forms/[a-zA-Z0-9_-]+/submissions\z#', $url );
	}

	/**
	 * A form success link may navigate only to a web URL or a local path.
	 *
	 * @param string $url Attribute value.
	 * @return bool
	 */
	public static function is_redirect_url( $url ) {
		return '' !== esc_url( $url, array( 'http', 'https' ) );
	}
}
