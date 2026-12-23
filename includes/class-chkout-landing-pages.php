<?php
/**
 * Chkout landing pages served on this site.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Answers `<home>/<prefix>/<slug>` with the page Chkout hosts for the linked
 * channel, fetched server to server and signed with a key only this site holds.
 *
 * Nothing is stored in WordPress: no post, no rewrite rule. The path is matched
 * before WordPress parses the request, and anything Chkout does not answer
 * with a page is left to WordPress, whose answer for such a path is its 404.
 *
 * The visitor's query string is passed on under the signature, so Chkout can
 * read a parameter of it without a plugin update. Nothing else of the
 * visitor's request is sent: no cookie, address or header.
 */
final class Chkout_Landing_Pages {
	public const DEFAULT_PREFIX = 'chkout';
	/** The site address an administrator confirmed serves only this site. */
	public const MODULES_DOMAIN_OPTION = 'chkout_page_modules_domain';

	private const OPTION         = 'chkout_landing_pages';
	private const SECRET_KEY     = 'chkout_page_secret_key';
	private const SIGNING_PREFIX = 'chkout-landing-page-wordpress-request/v1';
	// A request that names capabilities is signed with them, as v2.
	private const SIGNING_PREFIX_V2 = 'chkout-landing-page-wordpress-request/v2';
	private const UPSTREAM_PREFIX   = '/wordpress/pages/';
	private const CACHE_SECONDS     = 60;
	// The marker the pages Worker writes before a page that asks for consent.
	private const CONSENT_ASKS    = '<meta name="chkout:consent" content="ask">';
	private const SLUG            = '[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?';
	private const PREFIX          = '/^[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?$/';
	private const RELAYED_HEADERS = array(
		'content-type',
		'cache-control',
		'content-security-policy',
		'x-robots-tag',
		'x-content-type-options',
		'referrer-policy',
		'permissions-policy',
	);

	/** Register the request hook. */
	public static function init() {
		add_filter( 'do_parse_request', array( self::class, 'maybe_serve' ), 1 );
		// A changed site address needs the administrator's word again, even if
		// it later changes back: what shares that domain may have changed.
		add_action( 'update_option_home', array( self::class, 'forget_modules_domain' ) );
	}

	/**
	 * The path prefix pages are served under: one lower-case segment.
	 *
	 * @return string
	 */
	public static function prefix() {
		$prefix = defined( 'CHKOUT_LANDING_PAGE_PREFIX' ) ? (string) CHKOUT_LANDING_PAGE_PREFIX : self::DEFAULT_PREFIX;
		/**
		 * Filters the path prefix Chkout landing pages are served under.
		 *
		 * @param string $prefix One lower-case path segment.
		 */
		$prefix = (string) apply_filters( 'chkout_landing_page_prefix', $prefix );
		return 1 === preg_match( self::PREFIX, $prefix ) ? $prefix : self::DEFAULT_PREFIX;
	}

	/**
	 * Whether this site answers landing page paths: Core said they are on for
	 * the linked channel, and acknowledged this site's key under this prefix.
	 *
	 * @return bool
	 */
	public static function is_serving() {
		$state = get_option( self::OPTION, array() );
		return is_array( $state )
			&& ! empty( $state['enabled'] )
			&& ( $state['prefix'] ?? '' ) === self::prefix()
			&& '' !== self::secret_key()
			&& Chkout_Link_Status::is_active()
			&& '' !== (string) get_option( 'chkout_linked_home_url', '' );
	}

	/**
	 * Apply what Core's status read says about landing pages. Registers this
	 * site's public key when Core does not hold it, and stops serving when
	 * Core says they are off.
	 *
	 * @param mixed                 $status     The status response's `landingPages`.
	 * @param array<string, string> $connection The connection the status was read with.
	 * @return void
	 */
	public static function reconcile( $status, $connection ) {
		if ( ! is_array( $status ) || empty( $status['enabled'] ) || ! self::can_sign() || ! self::has_pretty_permalinks() ) {
			self::stop();
			return;
		}
		$prefix     = self::prefix();
		$public_key = self::public_key( true );
		if ( '' === $public_key ) {
			self::stop();
			return;
		}
		if ( ( $status['publicKey'] ?? null ) !== $public_key || ( $status['pathPrefix'] ?? null ) !== $prefix ) {
			$registered = self::register( $public_key, $prefix, $connection );
			if ( 'key_in_use' === $registered ) {
				// A copy of this site registered the key first: this site takes a new one.
				delete_option( self::SECRET_KEY );
				$public_key = self::public_key( true );
				$registered = '' === $public_key ? 'failed' : self::register( $public_key, $prefix, $connection );
			}
			if ( 'registered' !== $registered ) {
				self::stop();
				return;
			}
		}
		update_option(
			self::OPTION,
			array(
				'enabled' => true,
				'prefix'  => $prefix,
			),
			true
		);
	}

	/** Stop answering page paths. The key is kept for the next time they are on. */
	public static function stop() {
		delete_option( self::OPTION );
	}

	/** Forget everything, key included: the site was disconnected or removed. */
	public static function forget() {
		delete_option( self::OPTION );
		delete_option( self::SECRET_KEY );
	}

	/**
	 * Serve a landing page path, before WordPress parses the request.
	 *
	 * @param bool $parse Whether WordPress should parse the request.
	 * @return bool
	 */
	public static function maybe_serve( $parse ) {
		$target = self::target();
		if ( null === $target ) {
			return $parse;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$page   = in_array( $method, array( 'GET', 'HEAD' ), true ) ? self::fetch( $target ) : null;
		if ( null === $page ) {
			// Not a page Chkout serves: WordPress carries on as if this plugin
			// were not here, which for a path it has no content at is its own
			// 404, through its usual query and template.
			return $parse;
		}
		self::send( $page, 'HEAD' === $method );
		return false;
	}

	/**
	 * The page the current request path names and the query to pass on, or null.
	 *
	 * @return array{path: string, query: string}|null
	 */
	private static function target() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! self::is_serving() ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The path is matched against a fixed pattern and the query is re-encoded below.
		$uri     = wp_unslash( $_SERVER['REQUEST_URI'] );
		$request = wp_parse_url( $uri, PHP_URL_PATH );
		$home    = wp_parse_url( home_url(), PHP_URL_PATH );
		$home    = is_string( $home ) ? rtrim( $home, '/' ) : '';
		if ( ! is_string( $request ) || ( '' !== $home && 0 !== strpos( $request, $home . '/' ) ) ) {
			return null;
		}
		$relative = substr( $request, strlen( $home ) );
		if ( 1 !== preg_match( '#^/' . preg_quote( self::prefix(), '#' ) . '/(' . self::SLUG . ')/?$#', $relative, $match ) ) {
			return null;
		}
		$query = wp_parse_url( $uri, PHP_URL_QUERY );
		return array(
			'path'  => self::UPSTREAM_PREFIX . $match[1],
			'query' => self::canonical_query( is_string( $query ) ? $query : '' ),
		);
	}

	/**
	 * The query string re-encoded so every URL parser between here and Chkout
	 * leaves it byte for byte as it was signed: each name and value decoded and
	 * percent-encoded again (RFC 3986), order and repeats kept.
	 *
	 * @param string $query Raw query string, without its `?`.
	 * @return string
	 */
	public static function canonical_query( $query ) {
		$pairs = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts   = explode( '=', $pair, 2 );
			$encoded = rawurlencode( urldecode( $parts[0] ) );
			if ( isset( $parts[1] ) ) {
				$encoded .= '=' . rawurlencode( urldecode( $parts[1] ) );
			}
			$pairs[] = $encoded;
		}
		return implode( '&', $pairs );
	}

	/**
	 * The page Chkout answers for the target, or null for anything but a 200,
	 * or, for a preview request (`chkout_preview`), the 410 page saying its
	 * link has expired: it must never become a page WordPress has at the same
	 * path (CHK-3573).
	 *
	 * @param array{path: string, query: string} $target Upstream path and query.
	 * @return array{headers: array<string, string>, body: string, status?: int}|null
	 */
	private static function fetch( $target ) {
		// Only a request without a query is answered from, or kept in, this
		// site's short copy: a query may ask Chkout for something else, and
		// distinct queries must not fill the options table.
		$cacheable = '' === $target['query'];
		// The copy belongs to this connection and prefix: its key names both.
		// And this build: another plugin version may filter a page differently.
		// And what it told Chkout it keeps, as the Worker's own cache does.
		$capabilities = self::capabilities();
		$cache_key    = 'chkout_lp_' . md5( self::public_key() . '|' . self::prefix() . '|' . CHKOUT_PLUGIN_VERSION . '|' . $capabilities . '|' . $target['path'] );
		if ( $cacheable ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['headers'], $cached['body'] ) ) {
				if ( null === Chkout_Page_Modules::from_document( $cached['body'], true ) ) {
					return $cached;
				}
				// A module-off response must replace descriptors cached by older builds.
				delete_transient( $cache_key );
			}
		}
		$timestamp = time();
		$signature = self::sign( 'GET', $target['path'], $target['query'], $timestamp, $capabilities );
		if ( null === $signature ) {
			return null;
		}
		$headers = array(
			'X-Chkout-Page-Key'       => $signature['public_key'],
			'X-Chkout-Page-Timestamp' => (string) $timestamp,
			'X-Chkout-Page-Signature' => $signature['signature'],
		);
		if ( '' !== $capabilities ) {
			$headers['X-Chkout-Page-Capabilities'] = $capabilities;
		}
		$response = wp_remote_get(
			Chkout_Env::cdn_host() . $target['path'] . ( '' === $target['query'] ? '' : '?' . $target['query'] ),
			array(
				'headers'     => $headers,
				'timeout'     => 5,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status && ! ( 410 === $status && self::asks_for_preview( $target['query'] ) ) ) {
			return null;
		}
		$headers = array();
		foreach ( self::RELAYED_HEADERS as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_string( $value ) && '' !== $value ) {
				$headers[ $name ] = $value;
			}
		}
		if ( 0 !== strpos( $headers['content-type'] ?? '', 'text/html' ) ) {
			return null;
		}
		// Every site asks Chkout the same URL, so its answer is `no-store` for
		// any cache on the way. The page's own policy, for this site's copy
		// and for the visitor, comes in its own header; without it the page
		// is kept nowhere.
		$policy                   = wp_remote_retrieve_header( $response, 'x-chkout-page-cache-control' );
		$headers['cache-control'] = is_string( $policy ) && '' !== $policy ? $policy : 'no-store';
		$page                     = array(
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'status'  => $status,
		);
		if ( null !== Chkout_Page_Modules::from_document( $page['body'], true ) ) {
			// Module removal must reach the next visit, including browser caches.
			$page['headers']['cache-control'] = 'no-store';
			return $page;
		}
		// Only a page Chkout marks public is kept, and only briefly; never one
		// it marks `no-store` or `private`, such as a draft. And only a page
		// that asks for consent: one that does not is fetched on every visit,
		// so a stricter consent rule reaches the next visitor through
		// Chkout's own check of its copy.
		$cache_control = strtolower( $headers['cache-control'] ?? '' );
		if ( $cacheable && 0 === strpos( $cache_control, 'public' ) && false === strpos( $cache_control, 'no-store' ) && false === strpos( $cache_control, 'private' ) && false !== strpos( $page['body'], self::CONSENT_ASKS ) ) {
			set_transient( $cache_key, $page, self::CACHE_SECONDS );
		}
		return $page;
	}

	/**
	 * Send the page as Chkout rendered it and end the request. The document is
	 * complete and carries the Chkout tag, so the theme and `wp_head` never run.
	 *
	 * @param array{headers: array<string, string>, body: string, status?: int} $page      Page to send.
	 * @param bool                                                              $head_only Whether to omit the body.
	 * @return void
	 */
	private static function send( $page, $head_only ) {
		// Page caches and optimisers must not keep or rewrite the document: its
		// inline tag is allowed by hash, and unpublishing must take effect.
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTMINIFY', 'DONOTROCKETOPTIMIZE' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- The constants page caches and optimisers read.
				define( $constant, true );
			}
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
		do_action( 'litespeed_control_set_nocache', 'Chkout landing page' );
		/**
		 * Filters whether the request ends once the page is sent. Tests return
		 * false to read the output.
		 *
		 * @param bool $exit Whether to exit.
		 */
		$exit = apply_filters( 'chkout_landing_page_exit', true );
		// Module code runs only under the policy Chkout sent for the page.
		$allow_v2                                   = '' !== trim( $page['headers']['content-security-policy'] ?? '' );
		$modules                                    = null !== Chkout_Page_Modules::from_document( $page['body'], $allow_v2 );
		$page['headers']['content-security-policy'] = Chkout_Landing_Page_Html::content_security_policy( $page['body'], $page['headers']['content-security-policy'] ?? '' );
		$lines                                      = array();
		foreach ( $page['headers'] as $name => $value ) {
			// On a page that runs module code, Chkout's policy is added to any
			// policy already set (a security plugin's): the stricter applies.
			// Other pages keep replacing it, as before.
			$lines[] = array( $name . ': ' . $value, ! ( $modules && 'content-security-policy' === $name ) );
		}
		/**
		 * Filters how the page's headers are sent. Return true once they are
		 * sent, false when they cannot be; null sends them with header().
		 * Tests return true to read them.
		 *
		 * @param bool|null                     $sent   Null to send them here.
		 * @param array<int, array{0: string, 1: bool}> $lines  Header line and whether it replaces.
		 * @param int                           $status Response status.
		 */
		$sent = apply_filters( 'chkout_landing_page_send_headers', null, $lines, $page['status'] ?? 200 );
		if ( null === $sent ) {
			$sent = ! headers_sent();
			if ( $sent ) {
				status_header( $page['status'] ?? 200 );
				// A status_header filter may have flushed output: check again.
				$sent = ! headers_sent();
			}
			if ( $sent ) {
				foreach ( $lines as $line ) {
					header( $line[0], $line[1] );
				}
			}
		}
		// Output already flushed (by another plugin, say) means the visitor
		// never gets Chkout's policy: then the page is served without modules.
		$allow_v2 = $allow_v2 && true === $sent;
		if ( ! $head_only ) {
			Chkout_Landing_Page_Html::render( $page['body'], $allow_v2 );
		}
		if ( $exit ) {
			exit;
		}
	}

	/**
	 * Whether a canonical query asks for a draft preview.
	 *
	 * @param string $query Canonical query string, without its `?`.
	 * @return bool
	 */
	private static function asks_for_preview( $query ) {
		return 1 === preg_match( '/(^|&)chkout_preview(=|&|$)/', $query );
	}

	/**
	 * Register this site's public key and prefix with Core.
	 *
	 * @param string                $public_key Public key, lower-case hex.
	 * @param string                $prefix     Path prefix.
	 * @param array<string, string> $connection Connection snapshot.
	 * @return string `registered`, `key_in_use` or `failed`.
	 */
	private static function register( $public_key, $prefix, $connection ) {
		$secret   = $connection['chkout_site_secret'] ?? '';
		$home_url = $connection['chkout_linked_home_url'] ?? '';
		if ( '' === $secret || '' === $home_url ) {
			return 'failed';
		}
		$path      = '/v1/integrations/wordpress/landing-pages/key/' . $public_key . '/' . $prefix;
		$timestamp = time();
		$response  = wp_remote_post(
			Chkout_Env::api_url( $connection['chkout_environment'] ?? null ) . $path,
			array(
				'headers' => Chkout_Link_Status::headers( 'POST', $path, $home_url, $secret, $timestamp ),
				'timeout' => 5,
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'failed';
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return 'registered';
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return 409 === $code && is_array( $data ) && 'key_in_use' === ( $data['error'] ?? null ) ? 'key_in_use' : 'failed';
	}

	/**
	 * Sign one upstream request.
	 *
	 * @param string $method    HTTP method.
	 * @param string $path      Upstream path.
	 * @param string $query     Query string as sent, without its `?`.
	 * @param int    $timestamp    Unix seconds.
	 * @param string $capabilities Capabilities header as sent, or empty for none.
	 * @return array{public_key: string, signature: string}|null
	 */
	public static function sign( $method, $path, $query, $timestamp, $capabilities = '' ) {
		$secret_key = self::secret_key();
		if ( '' === $secret_key || ! self::can_sign() ) {
			return null;
		}
		return self::sign_with( $secret_key, $method, $path, $query, $timestamp, $capabilities );
	}

	/**
	 * What this site's filter keeps, for the signed capabilities header: page
	 * modules only where this site has its origin to itself, since a module's
	 * browser storage belongs to the origin, not the path. A subdirectory
	 * multisite, or WordPress under a path, shares its origin with what else
	 * the server answers there, so its pages are served without modules.
	 *
	 * @return string Space-separated `name/major` tokens, or empty.
	 */
	public static function capabilities() {
		$home = wp_parse_url( home_url() );
		$path = $home['path'] ?? '';
		$own  = is_array( $home ) && '' === trim( (string) $path, '/' ) && ( ! is_multisite() || is_subdomain_install() ) && self::on_home_origin( $home ) && self::modules_domain_confirmed();
		/**
		 * Filters whether this site's landing pages may run page modules. It
		 * can only turn them off: a site that shares its origin, or a request
		 * on another origin than the site's address, never gets them.
		 *
		 * @param bool $own Whether this site has its origin to itself.
		 */
		return $own && true === apply_filters( 'chkout_landing_page_modules', true ) ? Chkout_Page_Modules::CAPABILITY : '';
	}

	/**
	 * Whether an administrator confirmed that this site's current address
	 * serves nothing but this site (landing-page-modules ADR: no plugin check
	 * can see another application on the same origin). Tied to the address it
	 * was given for, so a changed site address asks again.
	 *
	 * @return bool
	 */
	public static function modules_domain_confirmed() {
		$confirmed = (string) get_option( self::MODULES_DOMAIN_OPTION, '' );
		$home      = Chkout_Home_Url::normalise( home_url() );
		return '' !== $confirmed && is_string( $home ) && hash_equals( $home, $confirmed );
	}

	/**
	 * Forget the page-modules confirmation.
	 *
	 * @return void
	 */
	public static function forget_modules_domain() {
		delete_option( self::MODULES_DOMAIN_OPTION );
	}

	/**
	 * The checkbox submits the address the administrator was shown; it is
	 * kept only while that is still this site's address. Idempotent, as
	 * WordPress may sanitise a value twice (update_option, then add_option).
	 *
	 * @param mixed $value Submitted address.
	 * @return string
	 */
	public static function sanitize_modules_domain( $value ) {
		$home = Chkout_Home_Url::normalise( home_url() );
		return is_string( $value ) && is_string( $home ) && hash_equals( $home, $value ) ? $home : '';
	}

	/**
	 * Whether the visitor asked for the page on the site's own host: an
	 * alias host may share its origin with something
	 * else, so its pages are served without modules.
	 *
	 * @param array<string, mixed> $home Parsed home URL.
	 * @return bool
	 */
	private static function on_home_origin( $home ) {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		if ( '' === $host || ! isset( $home['host'] ) ) {
			return false;
		}
		$scheme   = strtolower( (string) ( $home['scheme'] ?? '' ) );
		$expected = strtolower( (string) $home['host'] );
		$default  = 'https' === $scheme ? 443 : 80;
		if ( isset( $home['port'] ) && (int) $home['port'] !== $default ) {
			$expected .= ':' . (int) $home['port'];
		}
		$actual = 1 === preg_match( '/\A(.+):(' . $default . ')\z/', $host, $match ) ? $match[1] : $host;
		return $expected === $actual && ( 'https' !== $scheme || self::visitor_on_https() );
	}

	/**
	 * Whether the visitor's request came over HTTPS. A proxy in front of
	 * WordPress reports the visitor's scheme, which wins over is_ssl() (the
	 * proxy may reach WordPress over HTTPS for an HTTP visitor). A visitor who
	 * sets the header themselves only changes what their own browser runs.
	 *
	 * @return bool
	 */
	private static function visitor_on_https() {
		if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
			$forwarded = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) );
			return 'https' === trim( explode( ',', $forwarded )[0] );
		}
		if ( isset( $_SERVER['HTTP_CF_VISITOR'] ) ) {
			$visitor = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_VISITOR'] ) ) );
			return false !== strpos( $visitor, '"scheme":"https"' );
		}
		return is_ssl();
	}

	/**
	 * Sign with an explicit key: the message is the prefix, method, public key,
	 * path, query string and time, one per line. With capabilities, the v2
	 * prefix, and the capabilities on their own line before the time.
	 *
	 * @param string $secret_key Ed25519 secret key, hex (64 bytes).
	 * @param string $method     HTTP method.
	 * @param string $path       Upstream path.
	 * @param string $query      Query string as sent, without its `?`.
	 * @param int    $timestamp  Unix seconds.
	 * @param string $capabilities Capabilities header as sent, or empty for none.
	 * @return array{public_key: string, signature: string}|null
	 */
	public static function sign_with( $secret_key, $method, $path, $query, $timestamp, $capabilities = '' ) {
		try {
			$secret     = sodium_hex2bin( $secret_key );
			$public_key = sodium_bin2hex( sodium_crypto_sign_publickey_from_secretkey( $secret ) );
			$lines      = '' === $capabilities
				? array( self::SIGNING_PREFIX, strtoupper( $method ), $public_key, $path, $query, (string) $timestamp )
				: array( self::SIGNING_PREFIX_V2, strtoupper( $method ), $public_key, $path, $query, $capabilities, (string) $timestamp );
			$message    = implode( "\n", $lines );
			return array(
				'public_key' => $public_key,
				'signature'  => sodium_bin2hex( sodium_crypto_sign_detached( $message, $secret ) ),
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/**
	 * This site's public key, creating the key pair when asked and absent.
	 *
	 * @param bool $create Whether to create a missing key pair.
	 * @return string Lower-case hex, or empty.
	 */
	public static function public_key( $create = false ) {
		$secret_key = self::secret_key();
		if ( '' === $secret_key && $create && self::can_sign() ) {
			try {
				$secret_key = sodium_bin2hex( sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) );
			} catch ( Throwable $error ) {
				return '';
			}
			update_option(
				self::SECRET_KEY,
				array(
					'key'        => $secret_key,
					'connection' => self::connection_id(),
				),
				false
			);
		}
		if ( '' === $secret_key ) {
			return '';
		}
		try {
			return sodium_bin2hex( sodium_crypto_sign_publickey_from_secretkey( sodium_hex2bin( $secret_key ) ) );
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/**
	 * The stored secret key when it is well formed and was made under the
	 * current connection. A key belongs to one connection: connecting the site
	 * again makes a new one, so the old key serves nothing.
	 *
	 * @return string
	 */
	private static function secret_key() {
		$stored = get_option( self::SECRET_KEY, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['key'], $stored['connection'] ) ) {
			return '';
		}
		$connection = self::connection_id();
		if ( '' === $connection || ! hash_equals( $connection, (string) $stored['connection'] ) ) {
			return '';
		}
		return 1 === preg_match( '/^[0-9a-f]{128}$/', (string) $stored['key'] ) ? (string) $stored['key'] : '';
	}

	/**
	 * What identifies the current connection without revealing its secret.
	 *
	 * @return string
	 */
	private static function connection_id() {
		$secret = (string) get_option( 'chkout_site_secret', '' );
		return '' === $secret ? '' : hash( 'sha256', 'chkout-landing-pages|' . $secret . '|' . (string) get_option( 'chkout_channel_id', '' ) );
	}

	/**
	 * Whether Ed25519 signing is available (WordPress bundles it).
	 *
	 * @return bool
	 */
	private static function can_sign() {
		return function_exists( 'sodium_crypto_sign_detached' ) && function_exists( 'sodium_crypto_sign_keypair' );
	}

	/**
	 * Whether the web server routes unknown paths to WordPress.
	 *
	 * @return bool
	 */
	private static function has_pretty_permalinks() {
		return '' !== (string) get_option( 'permalink_structure', '' );
	}
}
