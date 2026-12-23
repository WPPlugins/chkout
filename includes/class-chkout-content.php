<?php
/**
 * Content edits Chkout makes on this site, once an administrator allows them.
 *
 * Chkout calls one signed route, `POST /wp-json/chkout/v1/content`, to read,
 * create, update or bin a page, post, WooCommerce product or product category.
 * Each call is handed to WordPress's or WooCommerce's own REST controller,
 * dispatched internally as the administrator who turned content editing on, so
 * WordPress does its own validation, revisions and hooks (Yoast SEO reindexes
 * on its own save hook) and nothing here writes a content row directly.
 *
 * Acting as that administrator does not lend Chkout their `unfiltered_html`:
 * each value Chkout sends is filtered as it would be for an author, whoever
 * consented, and fields Chkout did not send are left exactly as they were.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Signed, allow-listed content edits from Chkout. */
final class Chkout_Content {
	/** The administrator who allowed content edits; absent means off. */
	const EDITOR_OPTION = 'chkout_content_editor';

	/**
	 * The most items one list request returns.
	 */
	const LIST_MAX = 50;

	/**
	 * The last page a list accepts.
	 */
	const LIST_PAGES = 1000;
	/** Post meta naming the Chkout edit that created a page or post. */
	const CREATED_META = '_chkout_created_by';
	/** Post meta holding the version a draft had when Chkout finished creating it. */
	const CREATED_VERSION_META = '_chkout_created_version';

	const ROUTE_NAMESPACE = 'chkout/v1';
	const ROUTE           = '/content';
	const NONCE_PREFIX    = 'chkout_content_nonce_';
	const MAX_SKEW        = 300;
	const MAX_BODY_BYTES  = 1048576;
	const NONCE_ACTION    = 'chkout_content_editing';
	/** Option, per create reference, that makes one create run at a time. */
	const REFERENCE_PREFIX = 'chkout_content_ref_';
	/** Seconds after which an unfinished create is taken to have stopped. */
	const CLAIM_STALE = 600;
	/** Seconds a link Core confirmed is trusted before Core is asked again. */
	const LINK_CONFIRMED_FOR     = 60;
	private const LINK_CONFIRMED = 'chkout_content_link_confirmed_';

	/** Fields a page or post accepts, by Chkout name. */
	private const POST_FIELDS = array(
		'title'          => 'title',
		'content'        => 'content',
		'excerpt'        => 'excerpt',
		'slug'           => 'slug',
		'status'         => 'status',
		'seoTitle'       => '_yoast_wpseo_title',
		'seoDescription' => '_yoast_wpseo_metadesc',
	);
	/** SEO fields are post meta that Yoast SEO 29+ registers for the REST API. */
	private const SEO_FIELDS = array( 'seoTitle', 'seoDescription' );
	/** Statuses an update may set. A create is always a draft. */
	private const POST_STATUSES = array( 'draft', 'pending', 'private', 'publish' );

	/** Register hooks. */
	public static function init() {
		add_action( 'rest_api_init', array( self::class, 'register_rest_route' ) );
		add_action( 'admin_post_chkout_content_editing', array( self::class, 'consent_action' ) );
	}

	/**
	 * What each entity type maps to and which ops and fields it allows.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function entities() {
		return array(
			'page'        => array(
				'route'     => '/wp/v2/pages',
				'post_type' => 'page',
				'fields'    => self::POST_FIELDS,
				'create'    => true,
				'woo'       => false,
			),
			'post'        => array(
				'route'     => '/wp/v2/posts',
				'post_type' => 'post',
				'fields'    => self::POST_FIELDS,
				'create'    => true,
				'woo'       => false,
			),
			'product'     => array(
				'route'  => '/wc/v3/products',
				'fields' => array(
					'name'             => 'name',
					'slug'             => 'slug',
					'description'      => 'description',
					'shortDescription' => 'short_description',
				),
				'create' => false,
				'woo'    => true,
			),
			'product_cat' => array(
				'route'  => '/wc/v3/products/categories',
				'fields' => array(
					'name'        => 'name',
					'slug'        => 'slug',
					'description' => 'description',
				),
				'create' => false,
				'woo'    => true,
			),
		);
	}

	/**
	 * Sign one request body. Shared with Core's signer by a fixed test vector.
	 *
	 * The prefix keeps this signature from ever matching the plugin-to-Core one
	 * made with the same secret, and the body hash and nonce make it cover
	 * exactly one request.
	 *
	 * @param string $secret    Site secret.
	 * @param int    $timestamp Unix seconds.
	 * @param string $nonce     Single-use request nonce.
	 * @param string $home_url  Normalised linked home URL.
	 * @param string $body      Raw request body.
	 * @return string
	 */
	public static function sign( $secret, $timestamp, $nonce, $home_url, $body ) {
		$message = implode(
			"\n",
			array(
				'chkout-content-v1',
				(string) $timestamp,
				'POST',
				'/' . self::ROUTE_NAMESPACE . self::ROUTE,
				$home_url,
				hash( 'sha256', $body ),
				$nonce,
			)
		);
		return hash_hmac( 'sha256', $message, $secret );
	}

	/** Register the signed route. */
	public static function register_rest_route() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'authenticate' ),
			)
		);
	}

	/**
	 * Accept only a fresh request signed with this site's secret.
	 *
	 * Free of side effects: WordPress calls permission callbacks again for the
	 * Allow header and for OPTIONS, so the nonce is claimed by `handle` alone.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	public static function authenticate( $request ) {
		return self::verify( $request, self::connection() );
	}

	/**
	 * Check a request's signature against one connection snapshot.
	 *
	 * @param WP_REST_Request            $request    REST request.
	 * @param array<string, string>|null $connection Connection snapshot.
	 * @return true|WP_Error
	 */
	private static function verify( $request, $connection ) {
		$denied    = new WP_Error( 'chkout_content_unauthorised', __( 'This request is not signed by Chkout.', 'chkout' ), array( 'status' => 401 ) );
		$timestamp = (string) $request->get_header( 'X-Chkout-Timestamp' );
		$nonce     = (string) $request->get_header( 'X-Chkout-Nonce' );
		$signature = (string) $request->get_header( 'X-Chkout-Signature' );
		$body      = (string) $request->get_body();
		if (
			! preg_match( '/\A[0-9]{1,12}\z/', $timestamp ) ||
			! preg_match( '/\A[A-Za-z0-9_-]{16,64}\z/', $nonce ) ||
			! preg_match( '/\A[0-9a-f]{64}\z/', $signature ) ||
			strlen( $body ) > self::MAX_BODY_BYTES
		) {
			return $denied;
		}
		// A copied or disconnected site must never act on the original's behalf.
		if (
			null === $connection ||
			Chkout_Home_Url::normalise( home_url() ) !== $connection['home'] ||
			! Chkout_Link_Status::is_active()
		) {
			return $denied;
		}
		if ( abs( time() - (int) $timestamp ) > self::MAX_SKEW ) {
			return $denied;
		}
		if ( ! hash_equals( self::sign( $connection['secret'], (int) $timestamp, $nonce, $connection['home'], $body ), $signature ) ) {
			return $denied;
		}
		return true;
	}

	/**
	 * The connection as stored, read past the options cache.
	 *
	 * Another request can reconnect the site while this one runs, and a
	 * request-local cache would still hold the old secret; every check a
	 * request makes uses one snapshot read here.
	 *
	 * @return array{channel: string, secret: string, home: string}|null
	 */
	private static function connection() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One uncached snapshot of the connection.
		$rows   = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ('chkout_channel_id', 'chkout_site_secret', 'chkout_linked_home_url', 'chkout_connection_generation')", ARRAY_A );
		$values = array();
		foreach ( (array) $rows as $row ) {
			$values[ $row['option_name'] ] = (string) $row['option_value'];
		}
		$connection = array(
			'channel' => $values['chkout_channel_id'] ?? '',
			'secret'  => $values['chkout_site_secret'] ?? '',
			'home'    => $values['chkout_linked_home_url'] ?? '',
		);
		if ( in_array( '', $connection, true ) ) {
			return null;
		}
		// Disconnect moves the generation on before it clears the rest, so an
		// edit admitted under the old generation is stopped by the last fence.
		$connection['generation'] = $values['chkout_connection_generation'] ?? '';
		return $connection;
	}

	/**
	 * Ask Core whether this link is still live, at most once a minute.
	 *
	 * The storefront tag's link state is refreshed only on admin visits, so an
	 * unattended site could go on accepting a revoked connection's signature.
	 * An edit is administrative, so it waits for Core's word and fails closed.
	 *
	 * @param array{channel: string, secret: string, home: string} $connection Snapshot the request was verified against.
	 * @return true|WP_Error
	 */
	private static function confirm_link( $connection ) {
		$key = self::LINK_CONFIRMED . self::fingerprint( $connection );
		if ( false !== get_transient( $key ) ) {
			return true;
		}
		$state = Chkout_Link_Status::check();
		// Core confirmed whatever connection was stored when it was asked; that
		// must still be the one this request was signed for.
		if ( self::connection() !== $connection ) {
			return new WP_Error( 'chkout_content_unauthorised', __( 'This site was reconnected while the request ran.', 'chkout' ), array( 'status' => 401 ) );
		}
		if ( 'linked' === $state ) {
			set_transient( $key, 1, self::LINK_CONFIRMED_FOR );
			return true;
		}
		if ( 'disconnected' === $state ) {
			return new WP_Error( 'chkout_content_unauthorised', __( 'This site is no longer connected to Chkout.', 'chkout' ), array( 'status' => 401 ) );
		}
		return new WP_Error( 'chkout_content_link_unconfirmed', __( 'Chkout could not confirm this site is still connected. Try again shortly.', 'chkout' ), array( 'status' => 503 ) );
	}

	/** Forget Core's last confirmation, so the next request asks again. */
	public static function forget_link_confirmation() {
		delete_transient( self::LINK_CONFIRMED . self::fingerprint( self::connection() ) );
	}

	/**
	 * Identify a connection without storing its secret again.
	 *
	 * Consent and the link confirmation are tied to it, so a replacement
	 * connection approved through Connect inherits neither.
	 *
	 * @param array{channel: string, secret: string, home: string}|null $connection Snapshot.
	 * @return string Empty when this site is not connected.
	 */
	private static function fingerprint( $connection ) {
		if ( null === $connection ) {
			return '';
		}
		return hash_hmac( 'sha256', "chkout-content-consent\n{$connection['channel']}\n{$connection['home']}", $connection['secret'] );
	}

	/**
	 * Record a nonce once. The insert is the claim, so two concurrent replays
	 * cannot both pass; nonces older than the skew window are swept.
	 *
	 * @param string $nonce Validated nonce.
	 * @return bool Whether this request is the first to use it.
	 */
	private static function claim_nonce( $nonce ) {
		global $wpdb;
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An atomic insert is the only race-free single-use check.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::NONCE_PREFIX . $nonce,
				(string) $now
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Sweep expired nonces this class alone writes.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
				$wpdb->esc_like( self::NONCE_PREFIX ) . '%',
				$now - 2 * self::MAX_SKEW
			)
		);
		return 1 === $claimed;
	}

	/**
	 * The administrator who allowed edits for this connection, or 0.
	 *
	 * @param array{channel: string, secret: string, home: string}|null $connection Snapshot.
	 * @return int
	 */
	private static function consenting_user( $connection ) {
		$consent     = get_option( self::EDITOR_OPTION, array() );
		$fingerprint = self::fingerprint( $connection );
		if (
			! is_array( $consent ) ||
			! is_int( $consent['user'] ?? null ) ||
			! is_string( $consent['connection'] ?? null ) ||
			'' === $fingerprint ||
			! hash_equals( $fingerprint, $consent['connection'] )
		) {
			return 0;
		}
		return $consent['user'];
	}

	/**
	 * Allow content edits for the current connection, made as this administrator.
	 *
	 * @param int         $user_id     Administrator's user ID.
	 * @param string|null $fingerprint The connection the administrator approved;
	 *                                 the current one when omitted.
	 * @return void
	 */
	public static function allow( $user_id, $fingerprint = null ) {
		update_option(
			self::EDITOR_OPTION,
			array(
				'user'       => (int) $user_id,
				'connection' => $fingerprint ?? self::fingerprint( self::connection() ),
			),
			false
		);
	}

	/**
	 * The administrator edits are made as, or why there is none.
	 *
	 * @param array{channel: string, secret: string, home: string} $connection Snapshot.
	 * @return int|WP_Error
	 */
	private static function editor( $connection ) {
		$id = self::consenting_user( $connection );
		if ( $id <= 0 ) {
			return new WP_Error( 'chkout_content_disabled', __( 'Content editing is turned off in Settings → Chkout.', 'chkout' ), array( 'status' => 403 ) );
		}
		$user = get_userdata( $id );
		if ( false === $user || ! user_can( $user, 'manage_options' ) ) {
			return new WP_Error( 'chkout_content_editor_invalid', __( 'The administrator who turned on content editing can no longer allow it. Turn it on again in Settings → Chkout.', 'chkout' ), array( 'status' => 403 ) );
		}
		return $id;
	}

	/**
	 * Run one authenticated content request.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( $request ) {
		// One snapshot for the signature, Core's confirmation and the consent.
		$connection = self::connection();
		$verified   = self::verify( $request, $connection );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}
		if ( ! self::claim_nonce( (string) $request->get_header( 'X-Chkout-Nonce' ) ) ) {
			return new WP_Error( 'chkout_content_replayed', __( 'This request was already used.', 'chkout' ), array( 'status' => 409 ) );
		}
		$linked = self::confirm_link( $connection );
		if ( is_wp_error( $linked ) ) {
			return $linked;
		}
		$editor = self::editor( $connection );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}
		$input = self::parse( json_decode( (string) $request->get_body(), true ) );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		// The last fence before acting: the connection everything above was
		// checked against must still be the one stored.
		if ( self::connection() !== $connection ) {
			return new WP_Error( 'chkout_content_unauthorised', __( 'This site was reconnected while the request ran.', 'chkout' ), array( 'status' => 401 ) );
		}
		$previous = get_current_user_id();
		wp_set_current_user( $editor );
		// Every value Chkout sends is checked in `params()` to hold nothing KSES
		// would strip. WordPress's own KSES save filters would also re-filter the
		// fields Chkout did not send, which an update merges back in, and strip
		// HTML a more trusted user put there.
		kses_remove_filters();
		try {
			$entity = self::run( $input );
		} finally {
			wp_set_current_user( $previous );
			kses_init();
		}
		if ( is_wp_error( $entity ) ) {
			return $entity;
		}
		if ( 'list' === $input['op'] ) {
			return new WP_REST_Response( array( 'ok' => true ) + $entity, 200 );
		}
		return new WP_REST_Response(
			array(
				'ok'     => true,
				'entity' => $entity,
			),
			200
		);
	}

	/**
	 * Validate a request body against the entity's allowlist.
	 *
	 * @param mixed $body Decoded body.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function parse( $body ) {
		$invalid = static function ( $code, $message ) {
			return new WP_Error( $code, $message, array( 'status' => 400 ) );
		};
		if ( ! is_array( $body ) ) {
			return $invalid( 'chkout_content_invalid', __( 'The request body is not a JSON object.', 'chkout' ) );
		}
		$op       = $body['op'] ?? null;
		$type     = $body['entity'] ?? null;
		$entities = self::entities();
		if ( ! in_array( $op, array( 'list', 'read', 'create', 'update', 'trash' ), true ) || ! is_string( $type ) || ! isset( $entities[ $type ] ) ) {
			return $invalid( 'chkout_content_invalid', __( 'Unknown operation or entity type.', 'chkout' ) );
		}
		$spec = $entities[ $type ];
		if ( ( 'create' === $op || 'trash' === $op ) && ! $spec['create'] ) {
			return $invalid( 'chkout_content_op_not_allowed', __( 'Chkout cannot create or bin this kind of content.', 'chkout' ) );
		}
		if ( $spec['woo'] && ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'chkout_content_woocommerce_missing', __( 'WooCommerce is not active on this site.', 'chkout' ), array( 'status' => 404 ) );
		}
		$input = array(
			'op'   => $op,
			'type' => $type,
			'spec' => $spec,
		);
		if ( 'list' === $op ) {
			$search   = $body['search'] ?? '';
			$page     = $body['page'] ?? 1;
			$per_page = $body['perPage'] ?? 20;
			if (
				! is_string( $search ) || mb_strlen( $search, 'UTF-8' ) > 200 ||
				! is_int( $page ) || $page < 1 || $page > self::LIST_PAGES ||
				! is_int( $per_page ) || $per_page < 1 || $per_page > self::LIST_MAX
			) {
				return $invalid( 'chkout_content_invalid', __( 'A list takes a search of up to 200 characters, a page from 1 and up to 50 per page.', 'chkout' ) );
			}
			return $input + array(
				'search'  => $search,
				'page'    => $page,
				'perPage' => $per_page,
			);
		}
		if ( 'create' === $op ) {
			$reference = $body['reference'] ?? null;
			if ( ! is_string( $reference ) || ! preg_match( '/\A[A-Za-z0-9:._-]{1,128}\z/', $reference ) ) {
				return $invalid( 'chkout_content_invalid', __( 'A create needs a reference.', 'chkout' ) );
			}
			$input['reference'] = $reference;
		} else {
			$id = $body['id'] ?? null;
			if ( ! is_int( $id ) || $id <= 0 ) {
				return $invalid( 'chkout_content_invalid', __( 'An id is required.', 'chkout' ) );
			}
			$input['id'] = $id;
		}
		if ( 'trash' === $op ) {
			// Undo bins only the version the merchant approved removing.
			$expected = $body['expectedVersion'] ?? null;
			if ( ! is_string( $expected ) || ! preg_match( '/\Av1:[0-9a-f]{64}\z/', $expected ) ) {
				return $invalid( 'chkout_content_invalid', __( 'A trash needs the version it was approved for.', 'chkout' ) );
			}
			$input['expectedVersion'] = $expected;
		}
		if ( 'create' === $op || 'update' === $op ) {
			$fields = $body['fields'] ?? null;
			if ( ! is_array( $fields ) || array() === $fields ) {
				return $invalid( 'chkout_content_invalid', __( 'At least one field is required.', 'chkout' ) );
			}
			foreach ( $fields as $name => $value ) {
				$allowed = isset( $spec['fields'][ $name ] ) && ! ( 'create' === $op && 'status' === $name );
				if ( ! $allowed ) {
					return $invalid( 'chkout_content_field_not_allowed', __( 'Chkout cannot change this field.', 'chkout' ) );
				}
				if ( ! is_string( $value ) || ( 'status' === $name && ! in_array( $value, self::POST_STATUSES, true ) ) ) {
					return $invalid( 'chkout_content_invalid', __( 'A field value is not valid.', 'chkout' ) );
				}
				if ( in_array( $name, self::SEO_FIELDS, true ) && ! self::seo_supported( $spec['post_type'] ) ) {
					return new WP_Error( 'chkout_content_seo_unsupported', __( 'No SEO plugin on this site lets Chkout set SEO titles and descriptions.', 'chkout' ), array( 'status' => 422 ) );
				}
			}
			$input['fields'] = $fields;
		}
		return $input;
	}

	/**
	 * Whether the SEO meta keys are registered for the REST API on a post type.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	private static function seo_supported( $post_type ) {
		$registered = array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $post_type ) );
		foreach ( self::SEO_FIELDS as $field ) {
			$key = self::POST_FIELDS[ $field ];
			if ( empty( $registered[ $key ]['show_in_rest'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Run a validated request as the current (editor) user.
	 *
	 * @param array<string, mixed> $input Parsed request.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function run( $input ) {
		$spec = $input['spec'];
		if ( 'list' === $input['op'] ) {
			return self::listing( $input );
		}
		// WooCommerce's product routes also resolve variation IDs; a variation is
		// not a product Chkout was asked to read or change.
		if ( 'product' === $input['type'] && 'product' !== get_post_type( $input['id'] ) ) {
			return new WP_Error( 'woocommerce_rest_product_invalid_id', __( 'Invalid product ID.', 'chkout' ), array( 'status' => 404 ) );
		}
		switch ( $input['op'] ) {
			case 'read':
				return self::read( $input['type'], $input['id'] );
			case 'update':
				if ( 'product' === $input['type'] && self::holds_backslash( $input['id'] ) ) {
					// WooCommerce saves a product's name, description and short
					// description together, unslashed, which strips a backslash
					// from any of them, the ones not being changed included.
					return new WP_Error( 'chkout_content_not_stored_as_sent', __( 'This product\'s copy contains a backslash that WooCommerce would remove when saving any change to it, so Chkout did not change it.', 'chkout' ), array( 'status' => 422 ) );
				}
				$params = self::params( $input['type'], $spec, $input['fields'], $input['id'] );
				if ( is_wp_error( $params ) ) {
					return $params;
				}
				$result = self::dispatch( 'POST', $spec['route'] . '/' . $input['id'], $params + array( '_fields' => 'id' ) );
				return is_wp_error( $result ) ? $result : self::read( $input['type'], $input['id'] );
			case 'create':
				return self::create( $input );
			default:
				return self::trash( $input );
		}
	}

	/**
	 * One page of an entity type's items, as its own REST route lists them for
	 * the consenting administrator: drafts included, the bin left out. A
	 * category has no status.
	 *
	 * @param array<string, mixed> $input Parsed request.
	 * @return array{items: array<int, array<string, mixed>>, hasMore: bool}|WP_Error
	 */
	private static function listing( $input ) {
		$spec   = $input['spec'];
		$type   = $input['type'];
		$term   = 'product_cat' === $type;
		$params = array(
			'context'  => 'edit',
			// One more than asked, to say whether another page follows; an
			// offset keeps pages where the caller counts them.
			'offset'   => ( $input['page'] - 1 ) * $input['perPage'],
			'per_page' => $input['perPage'] + 1,
			// The id is unique, so paging by offset neither skips nor repeats.
			'orderby'  => 'id',
			'order'    => $term ? 'asc' : 'desc',
			'_fields'  => $term ? 'id,name,slug,link' : ( $spec['woo'] ? 'id,name,slug,status,date_modified_gmt,permalink' : 'id,title,slug,status,modified_gmt,link' ),
		);
		if ( '' !== $input['search'] ) {
			$params['search'] = $input['search'];
		}
		if ( ! $term ) {
			$params['status'] = $spec['woo'] ? 'any' : array( 'publish', 'future', 'draft', 'pending', 'private' );
		}
		if ( 'post' === $type ) {
			// Sticky posts otherwise lead every page before WordPress 6.8.1.
			$params['ignore_sticky'] = true;
		}
		$rows = self::dispatch( 'GET', $spec['route'], $params );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$items = array();
		foreach ( array_slice( $rows, 0, $input['perPage'] ) as $row ) {
			$title   = $row['title']['raw'] ?? ( $row['name'] ?? '' );
			$items[] = array(
				'type'        => $type,
				'id'          => (int) $row['id'],
				'title'       => (string) $title,
				'slug'        => (string) $row['slug'],
				'status'      => $term ? null : (string) $row['status'],
				'modifiedGmt' => $term ? null : (string) ( $row['modified_gmt'] ?? $row['date_modified_gmt'] ?? '' ),
				'link'        => $term ? self::term_link( (int) $row['id'] ) : (string) ( $row['link'] ?? $row['permalink'] ?? '' ),
			);
		}
		return array(
			'items'   => $items,
			// A list asks for no page past the last one it accepts.
			'hasMore' => count( $rows ) > $input['perPage'] && $input['page'] < self::LIST_PAGES,
		);
	}

	/**
	 * A product category's archive on the site, or "" when it has none.
	 *
	 * @param int $id Term ID.
	 * @return string
	 */
	private static function term_link( $id ) {
		$link = get_term_link( $id, 'product_cat' );
		return is_wp_error( $link ) ? '' : $link;
	}

	/**
	 * Create a draft page or post, or return the one this reference created.
	 *
	 * One create runs per reference: an option claimed by an atomic insert. A
	 * retry while it runs is told so; a retry after it stopped finishes it,
	 * using the draft it made if there is one.
	 *
	 * @param array<string, mixed> $input Parsed request.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function create( $input ) {
		$spec      = $input['spec'];
		$reference = $input['reference'];
		// A create that finished answers with its draft, whatever has happened to
		// the slug since.
		if ( preg_match( '/\Adone:(\d+)\z/', self::reference_state( self::REFERENCE_PREFIX . hash( 'sha256', $reference ) ), $done ) ) {
			return self::read( $input['type'], (int) $done[1] );
		}
		// A retry's own draft already holds the slug; it is not a collision.
		$params = self::params( $input['type'], $spec, $input['fields'], self::created_for( $spec['post_type'], $reference ) );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		$claim = self::claim_reference( $reference );
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}
		if ( is_int( $claim ) ) {
			return self::read( $input['type'], $claim );
		}
		$id = self::created_for( $spec['post_type'], $reference );
		if ( 0 !== $id ) {
			// An earlier attempt made the draft and stopped. Finish every field it
			// was asked for, not only the ones that come after the insert.
			$finished = self::dispatch( 'POST', $spec['route'] . '/' . $id, $params + array( '_fields' => 'id' ) );
			if ( is_wp_error( $finished ) ) {
				self::release_reference( $claim );
				return $finished;
			}
			// No created version: anyone may have worked on this draft since the
			// attempt that made it stopped, so an undo will not bin it.
			self::finish_reference( $claim, $id, false );
			return self::read( $input['type'], $id );
		}
		// The slug follows in a second write: WordPress's create reads an id the
		// new draft does not have yet when a draft is given a slug.
		$slug = $params['slug'] ?? null;
		unset( $params['slug'] );
		$params['status']  = 'draft';
		$params['_fields'] = 'id';
		$create            = new WP_REST_Request( 'POST', $spec['route'] );
		// The stamp goes into this create's own insert, as `meta_input`, which
		// WordPress writes before any save hook runs. A page a hook inserts on
		// the way is not this request's, so it is never stamped.
		$stamp = static function ( $prepared, $request ) use ( $create, $reference ) {
			if ( $request === $create ) {
				$existing             = isset( $prepared->meta_input ) && is_array( $prepared->meta_input ) ? $prepared->meta_input : array();
				$prepared->meta_input = array_merge( $existing, array( self::CREATED_META => $reference ) );
			}
			return $prepared;
		};
		add_filter( 'rest_pre_insert_' . $spec['post_type'], $stamp, PHP_INT_MAX, 2 );
		try {
			$result = self::dispatch_request( $create, $params );
		} finally {
			remove_filter( 'rest_pre_insert_' . $spec['post_type'], $stamp, PHP_INT_MAX );
		}
		if ( is_wp_error( $result ) ) {
			self::release_reference( $claim );
			return $result;
		}
		$id = (int) ( $result['id'] ?? 0 );
		if ( ! self::holds_reference( $claim ) ) {
			// This create stalled long enough for a retry to take its reference
			// over. This draft is stamped, so a retry still running adopts it.
			$state = self::reference_state( $claim['name'] );
			if ( 'done:' . $id === $state ) {
				return self::read( $input['type'], $id );
			}
			if ( 0 === strpos( $state, 'done:' ) ) {
				// The retry finished with a draft of its own, inserted before this
				// one existed. Its draft is the answer; this one stays an
				// unpublished draft, stamped, rather than risk binning a page
				// someone has started using.
				return self::read( $input['type'], (int) substr( $state, 5 ) );
			}
			return new WP_Error( 'chkout_content_create_in_progress', __( 'This page is still being created. Try again shortly.', 'chkout' ), array( 'status' => 409 ) );
		}
		if ( null !== $slug ) {
			$named = self::dispatch(
				'POST',
				$spec['route'] . '/' . $id,
				array(
					'slug'    => $slug,
					'_fields' => 'id',
				)
			);
			if ( is_wp_error( $named ) ) {
				self::release_reference( $claim );
				return $named;
			}
		}
		self::finish_reference( $claim, $id );
		return self::read( $input['type'], $id );
	}

	/**
	 * The page or post made for exactly this reference, or 0.
	 *
	 * The meta lookup follows the database's collation, which ignores case, so
	 * each match is compared byte for byte.
	 *
	 * @param string $post_type Post type.
	 * @param string $reference Create reference.
	 * @return int
	 */
	private static function created_for( $post_type, $reference ) {
		global $wpdb;
		// The stored row, compared byte for byte: references differing only in
		// case are different creates, and the stamp may not be cached yet.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One lookup per create.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft', 'inherit') AND m.meta_key = %s AND BINARY m.meta_value = BINARY %s ORDER BY p.ID ASC LIMIT 1", $post_type, self::CREATED_META, $reference ) );
	}

	/**
	 * Whether WordPress keeps a binned post restorable here, as its REST
	 * delete decides: with `EMPTY_TRASH_DAYS` at 0 a bin is a deletion.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function trashable( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return false;
		}
		if ( (int) EMPTY_TRASH_DAYS <= 0 ) {
			// `wp_trash_post()` and the daily purge go by the constant alone; at
			// 0 or below a binned post is deleted outright or at the next purge.
			return false;
		}
		/** This filter is documented in wp-includes/rest-api/endpoints/class-wp-rest-posts-controller.php */
		return (bool) apply_filters( "rest_{$post->post_type}_trashable", true, $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, applied as its REST delete does.
	}

	/**
	 * Claim a create reference for this request.
	 *
	 * @param string $reference Create reference.
	 * @return array{name: string, token: string}|int|WP_Error The claim to
	 *         finish, the ID a finished create made, or why it cannot run now.
	 */
	private static function claim_reference( $reference ) {
		global $wpdb;
		$name  = self::REFERENCE_PREFIX . hash( 'sha256', $reference );
		$token = 'pending:' . time() . ':' . wp_generate_password( 12, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The insert is the claim; get_option would read a cached copy.
		$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) );
		self::forget_cached_option( $name );
		if ( 1 === $claimed ) {
			return array(
				'name'  => $name,
				'token' => $token,
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the claim as stored, not as cached.
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( preg_match( '/\Adone:(\d+)\z/', $current, $done ) ) {
			return (int) $done[1];
		}
		$started = preg_match( '/\Apending:(\d+):/', $current, $pending ) ? (int) $pending[1] : 0;
		if ( time() - $started < self::CLAIM_STALE ) {
			return new WP_Error( 'chkout_content_create_in_progress', __( 'This page is still being created. Try again shortly.', 'chkout' ), array( 'status' => 409 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Take over a stopped create only if no one else has.
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s", $token, $name, $current ) );
		self::forget_cached_option( $name );
		if ( 1 !== $taken ) {
			return new WP_Error( 'chkout_content_create_in_progress', __( 'This page is still being created. Try again shortly.', 'chkout' ), array( 'status' => 409 ) );
		}
		return array(
			'name'  => $name,
			'token' => $token,
		);
	}

	/**
	 * Whether this request still holds its claim on a reference.
	 *
	 * @param array{name: string, token: string} $claim Claim.
	 * @return bool
	 */
	private static function holds_reference( $claim ) {
		return hash_equals( $claim['token'], self::reference_state( $claim['name'] ) );
	}

	/**
	 * A reference claim as stored, not as cached.
	 *
	 * @param string $name Claim option name.
	 * @return string
	 */
	private static function reference_state( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The claim as stored, not as cached.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	/**
	 * Record what a create made, if this request still holds its claim.
	 *
	 * @param array{name: string, token: string} $claim Claim.
	 * @param int                                $id    Created post ID.
	 * @param bool                               $stamp Whether to record the version Chkout made.
	 * @return void
	 */
	private static function finish_reference( $claim, $id, $stamp = true ) {
		// Recorded before the reference settles, so any answer naming this
		// draft can say what Chkout made, even a retry's after a lost response
		// and a merchant's edit. Not part of the version it records.
		// Opening a draft in the editor marks it; a draft someone opened while
		// Chkout was still making it is not one an undo may bin.
		clean_post_cache( $id );
		$opened = metadata_exists( 'post', $id, '_edit_lock' ) || metadata_exists( 'post', $id, '_edit_last' );
		if ( $stamp && ! $opened ) {
			update_post_meta( $id, self::CREATED_VERSION_META, self::version_of( $id ) );
		}
		self::settle_reference( $claim, 'done:' . (int) $id );
	}

	/**
	 * Mark a create that failed as stopped, so a retry can run at once.
	 *
	 * @param array{name: string, token: string} $claim Claim.
	 * @return void
	 */
	private static function release_reference( $claim ) {
		self::settle_reference( $claim, 'pending:0:released' );
	}

	/**
	 * Replace this request's claim token.
	 *
	 * @param array{name: string, token: string} $claim Claim.
	 * @param string                             $value New value.
	 * @return void
	 */
	private static function settle_reference( $claim, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Conditional on the token this request claimed.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s", $value, $claim['name'], $claim['token'] ) );
		self::forget_cached_option( $claim['name'] );
	}

	/**
	 * Drop an option written with SQL from the object cache.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private static function forget_cached_option( $name ) {
		foreach ( array( $name, 'notoptions', 'alloptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
	}

	/**
	 * Claim a reference as if a create had started at a given time. Tests only.
	 *
	 * @param string $reference Create reference.
	 * @param int    $started   Unix seconds.
	 * @return void
	 */
	public static function claim_reference_for_test( $reference, $started ) {
		update_option( self::REFERENCE_PREFIX . hash( 'sha256', $reference ), 'pending:' . (int) $started . ':test', false );
	}

	/**
	 * Move a page or post Chkout created to the bin. Never deletes permanently.
	 *
	 * @param array<string, mixed> $input Parsed request.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function trash( $input ) {
		$spec = $input['spec'];
		if ( get_post_type( $input['id'] ) !== $spec['post_type'] ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'chkout' ), array( 'status' => 404 ) );
		}
		if ( '' === (string) get_post_meta( $input['id'], self::CREATED_META, true ) ) {
			return new WP_Error( 'chkout_content_not_created_by_chkout', __( 'Chkout only moves content it created to the bin.', 'chkout' ), array( 'status' => 403 ) );
		}
		if ( 'trash' !== get_post_status( $input['id'] ) ) {
			$result = self::trash_if_unchanged( $spec, $input['id'], $input['expectedVersion'] );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return self::read( $input['type'], $input['id'] );
	}

	/**
	 * Bin a post only while it is still the version approved for removal.
	 *
	 * WordPress has no conditional bin, and its own bin rewrites the whole row
	 * from a copy it read earlier, which could put back content a merchant
	 * saved meanwhile. So the bin is one conditional UPDATE of the status,
	 * matched against every field the approved version covers, the SEO meta
	 * included; then WordPress's bin bookkeeping follows, so the post can be
	 * restored from the bin as usual.
	 *
	 * @param array<string, mixed> $spec     Entity spec.
	 * @param int                  $id       Post ID.
	 * @param string               $expected Version the approval saw.
	 * @return true|WP_Error
	 */
	private static function trash_if_unchanged( $spec, $id, $expected ) {
		global $wpdb;
		unset( $spec );
		if ( ! current_user_can( 'delete_post', $id ) ) {
			return new WP_Error( 'rest_cannot_delete', __( 'Sorry, you are not allowed to delete this post.', 'chkout' ), array( 'status' => 403 ) );
		}
		if ( ! self::trashable( $id ) ) {
			// Binning would delete outright here, and an undo never deletes.
			return new WP_Error( 'chkout_content_trash_disabled', __( 'This site empties its bin straight away, so Chkout will not remove the page. Remove it in WordPress if needed.', 'chkout' ), array( 'status' => 422 ) );
		}
		$changed = new WP_Error( 'chkout_content_changed', __( 'This page changed after the change was approved, so Chkout left it alone.', 'chkout' ), array( 'status' => 409 ) );
		$parts   = self::version_parts( $id );
		if ( self::version_hash( $parts ) !== $expected ) {
			return $changed;
		}
		$row = $parts['row'];
		// The versioned meta is matched row by row: the same rows, none added.
		$sql  = "UPDATE {$wpdb->posts} SET post_status = 'trash' WHERE ID = %d AND BINARY post_status = BINARY %s AND BINARY post_title = BINARY %s AND BINARY post_content = BINARY %s AND BINARY post_excerpt = BINARY %s AND BINARY post_name = BINARY %s AND post_modified = %s";
		$sql .= " AND (SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key NOT IN ('_edit_lock', '_edit_last', '_chkout_created_by', '_chkout_created_version', '_wp_trash_meta_status', '_wp_trash_meta_time')) = %d";
		// MySQL cuts GROUP_CONCAT at 1,024 bytes by default, which would hide a
		// category added to a draft that already has many.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A session setting, not data.
		$wpdb->query( 'SET SESSION group_concat_max_len = 4294967295' );
		$sql .= " AND COALESCE((SELECT GROUP_CONCAT(term_taxonomy_id ORDER BY term_taxonomy_id) FROM {$wpdb->term_relationships} WHERE object_id = %d), '') = %s";
		$args = array( $id, $row['post_status'], $row['post_title'], $row['post_content'], $row['post_excerpt'], $row['post_name'], $row['post_modified'], $id, count( $parts['meta_ids'] ), $id, $parts['terms'] );
		foreach ( $parts['meta_ids'] as $index => $meta_id ) {
			$sql   .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND BINARY meta_key = BINARY %s AND BINARY meta_value = BINARY %s)";
			$args[] = $meta_id;
			$args[] = $id;
			$args[] = $parts['meta'][ $index ][0];
			$args[] = $parts['meta'][ $index ][1];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- A conditional bin; WordPress has none. $sql holds placeholders only.
		$binned = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		if ( 1 !== $binned ) {
			return $changed;
		}
		// What `wp_trash_post()` records, so Restore in the bin works as usual.
		add_post_meta( $id, '_wp_trash_meta_status', $row['post_status'] );
		add_post_meta( $id, '_wp_trash_meta_time', time() );
		clean_post_cache( $id );
		// Term counts and other status bookkeeping follow the transition.
		wp_transition_post_status( 'trash', $row['post_status'], get_post( $id ) );
		wp_trash_post_comments( $id );
		/** This action is documented in wp-includes/post.php */
		do_action( 'trashed_post', $id, $row['post_status'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook, fired as wp_trash_post() would.
		return true;
	}

	/**
	 * A page or post's version: every field Chkout writes, as stored, with all
	 * its post meta but editor locks, Chkout's own records and bin bookkeeping
	 * (a custom field, the featured image and SEO fields count), its
	 * categories and tags, and the time of the last save, so a draft a merchant has
	 * worked on since Chkout made it never reads as the one approved for removal.
	 *
	 * The save time alone would not do: it has one-second resolution, so two
	 * saves in one second must still differ by the fields themselves.
	 *
	 * @param int $id Post ID.
	 * @return string
	 */
	private static function version_of( $id ) {
		return self::version_hash( self::version_parts( $id ) );
	}

	/**
	 * The stored fields a version covers. `content` is what a bin leaves alone:
	 * binning changes the status and adds a suffix to the slug.
	 *
	 * @param int $id Post ID.
	 * @return array{content: array<int, mixed>, status: string, slug: string, row: array<string, string>, meta: array<int, array{0: string, 1: string}>, meta_ids: array<int, int>, terms: string}
	 */
	private static function version_parts( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The row as stored, past the object cache.
		$row = (array) $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt, post_name, post_status, post_modified FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The meta as stored.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key NOT IN ('_edit_lock', '_edit_last', '_chkout_created_by', '_chkout_created_version', '_wp_trash_meta_status', '_wp_trash_meta_time') ORDER BY meta_id", $id ), ARRAY_N );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The categories and tags as stored.
		$terms = implode( ',', $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id = %d ORDER BY term_taxonomy_id", $id ) ) );
		$meta  = array();
		$ids   = array();
		foreach ( $rows as $meta_row ) {
			$ids[]  = (int) $meta_row[0];
			$meta[] = array( (string) $meta_row[1], (string) $meta_row[2] );
		}
		return array(
			'content'  => array( $row['post_title'] ?? null, $row['post_content'] ?? null, $row['post_excerpt'] ?? null, $meta, $row['post_modified'] ?? null, $terms ),
			'status'   => (string) ( $row['post_status'] ?? '' ),
			'slug'     => (string) ( $row['post_name'] ?? '' ),
			'row'      => $row,
			'meta'     => $meta,
			'meta_ids' => $ids,
			'terms'    => $terms,
		);
	}

	/**
	 * Hash version parts.
	 *
	 * @param array{content: array<int, mixed>, status: string, slug: string} $parts Parts (extra keys ignored).
	 * @return string
	 */
	private static function version_hash( $parts ) {
		return 'v1:' . hash( 'sha256', (string) wp_json_encode( array( $parts['content'], $parts['status'], $parts['slug'] ) ) );
	}

	/**
	 * REST parameters for Chkout field names, or an error naming a field
	 * WordPress would not store exactly as sent.
	 *
	 * Refused rather than written changed: the edit Chkout's merchant approved
	 * is the value sent, and an undo compares and restores whole values. A
	 * stored copy that differs would read as someone else's later edit, or put
	 * back less than was there.
	 *
	 * @param string                $type   Entity type.
	 * @param array<string, mixed>  $spec   Entity spec.
	 * @param array<string, string> $fields Validated fields.
	 * @param int                   $id     Entity ID, or 0 for a new draft.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function params( $type, $spec, $fields, $id = 0 ) {
		$params = array();
		foreach ( $fields as $name => $value ) {
			if ( self::stored_form( $type, $name, $value, $id ) !== $value ) {
				return new WP_Error(
					'chkout_content_not_stored_as_sent',
					/* translators: %s: Chkout field name, such as content. */
					sprintf( __( 'WordPress would save the %s field differently from what was approved, so Chkout did not change it.', 'chkout' ), $name ),
					array(
						'status' => 422,
						'field'  => $name,
					)
				);
			}
			if ( in_array( $name, self::SEO_FIELDS, true ) ) {
				$params['meta'][ $spec['fields'][ $name ] ] = $value;
			} else {
				$params[ $spec['fields'][ $name ] ] = $value;
			}
		}
		return $params;
	}

	/**
	 * What WordPress would store for a field Chkout writes: the filtering a
	 * user without unfiltered_html gets, then the save filters `wp_insert_post`
	 * or a term save runs, which `handle()` leaves on apart from KSES.
	 *
	 * @param string $type  Entity type.
	 * @param string $name  Chkout field name.
	 * @param string $value Field value.
	 * @param int    $id    Entity ID, or 0 for a new draft.
	 * @return string
	 */
	private static function stored_form( $type, $name, $value, $id = 0 ) {
		global $wpdb;
		if ( in_array( $name, self::SEO_FIELDS, true ) ) {
			return sanitize_text_field( $value );
		}
		if ( 'status' === $name ) {
			return $value;
		}
		if ( 'slug' === $name ) {
			return self::stored_slug( $type, sanitize_title( $value ), $id );
		}
		$woo = 'product' === $type || 'product_cat' === $type;
		if ( $woo && false !== strpos( $value, '\\' ) ) {
			// WooCommerce's REST setters run `wp_filter_post_kses()` on the
			// unslashed value, which consumes a backslash.
			return str_replace( '\\', '', $value );
		}
		// KSES as for a user without unfiltered_html, entity normalisation
		// included: a bare `&` is stored as `&amp;`, so it must be sent so.
		$filtered = 'title' === $name || 'name' === $name ? wp_kses_data( $value ) : wp_kses_post( $value );
		if ( $filtered !== $value ) {
			return $filtered;
		}
		if ( 'product_cat' === $type ) {
			return wp_unslash( sanitize_term_field( $name, wp_slash( $value ), 0, 'product_cat', 'db' ) );
		}
		$columns = array(
			'title'            => 'post_title',
			'name'             => 'post_title',
			'content'          => 'post_content',
			'description'      => 'post_content',
			'excerpt'          => 'post_excerpt',
			'shortDescription' => 'post_excerpt',
		);
		$stored  = wp_unslash( sanitize_post_field( $columns[ $name ], wp_slash( $value ), 0, 'db' ) );
		// As `wp_insert_post()` does where the column cannot hold four-byte characters.
		if ( in_array( $wpdb->get_col_charset( $wpdb->posts, $columns[ $name ] ), array( 'utf8', 'utf8mb3' ), true ) ) {
			$stored = wp_encode_emoji( $stored );
		}
		return $stored;
	}

	/**
	 * Whether a post's stored title, content or excerpt holds a backslash.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function holds_backslash( $id ) {
		$post = get_post( $id );
		return $post && false !== strpos( $post->post_title . $post->post_content . $post->post_excerpt, '\\' );
	}

	/**
	 * The slug WordPress would store: another post's or category's slug is
	 * made unique with a suffix.
	 *
	 * @param string $type Entity type.
	 * @param string $slug Sanitised slug.
	 * @param int    $id   Entity ID, or 0 for a new draft.
	 * @return string
	 */
	private static function stored_slug( $type, $slug, $id ) {
		if ( '' === $slug ) {
			// WordPress makes a blank slug from the title, so never stores it.
			return '-';
		}
		if ( 'product_cat' === $type ) {
			$term = get_term_by( 'slug', $slug, 'product_cat' );
			return $term && (int) $term->term_id !== (int) $id ? $slug . '-2' : $slug;
		}
		// The REST controllers make a slug unique as if the post were published,
		// a draft's included, and a new draft takes its slug in a second write.
		$types     = array(
			'page'    => 'page',
			'post'    => 'post',
			'product' => 'product',
		);
		$post      = (int) $id > 0 ? get_post( $id ) : null;
		$post_type = $post ? $post->post_type : $types[ $type ];
		// REST checks a new or unpublished post's slug at the top level, as it
		// sends no parent, and a published page's under its own parent.
		$unpublished = ! $post || in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true );
		$parent      = $unpublished ? 0 : (int) $post->post_parent;
		return wp_unique_post_slug( $slug, (int) $id, 'publish', $post_type, $parent );
	}

	/**
	 * The fields an entity holds that Chkout could not write back unchanged:
	 * an undo of an edit to one would put back less than was there.
	 *
	 * @param string               $type   Entity type.
	 * @param array<string, mixed> $spec   Entity spec.
	 * @param array<string, mixed> $entity Entity as read.
	 * @return array<int, string>
	 */
	private static function unrestorable( $type, $spec, $entity ) {
		if ( 'product' === $type && self::holds_backslash( (int) $entity['id'] ) ) {
			// WooCommerce saves all three together on any change, so none can.
			return array( 'name', 'slug', 'description', 'shortDescription' );
		}
		$fields = array();
		foreach ( array_keys( $spec['fields'] ) as $name ) {
			if ( 'status' === $name || ! isset( $entity[ $name ] ) || ! is_string( $entity[ $name ] ) ) {
				continue;
			}
			if ( self::stored_form( $type, $name, $entity[ $name ], (int) $entity['id'] ) !== $entity[ $name ] ) {
				$fields[] = $name;
			}
		}
		return $fields;
	}

	/**
	 * Read one entity's editable fields as stored, not as rendered.
	 *
	 * @param string $type Entity type.
	 * @param int    $id   Entity ID.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function read( $type, $id ) {
		$spec   = self::entities()[ $type ];
		$params = array( 'context' => 'edit' );
		if ( ! $spec['woo'] ) {
			// The fields Chkout writes are read from the row below. Asking REST
			// for them would render content, running its shortcodes and blocks as
			// the administrator, and generate an excerpt when there is none.
			$params['_fields'] = 'id,modified_gmt,link';
		}
		$data = self::dispatch( 'GET', $spec['route'] . '/' . $id, $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( 'product' === $type ) {
			$entity                 = array(
				'type'             => $type,
				'id'               => (int) $data['id'],
				'name'             => (string) $data['name'],
				'slug'             => (string) $data['slug'],
				'description'      => (string) $data['description'],
				'shortDescription' => (string) $data['short_description'],
				'status'           => (string) $data['status'],
				'modifiedGmt'      => $data['date_modified_gmt'] ?? null,
				'link'             => (string) ( $data['permalink'] ?? '' ),
			);
			$entity['unrestorable'] = self::unrestorable( $type, $spec, $entity );
			return $entity;
		}
		if ( 'product_cat' === $type ) {
			$link                   = get_term_link( (int) $data['id'], 'product_cat' );
			$entity                 = array(
				'type'        => $type,
				'id'          => (int) $data['id'],
				'name'        => (string) $data['name'],
				'slug'        => (string) $data['slug'],
				'description' => (string) $data['description'],
				'link'        => is_wp_error( $link ) ? '' : $link,
			);
			$entity['unrestorable'] = self::unrestorable( $type, $spec, $entity );
			return $entity;
		}
		// The REST read above checks the administrator may edit this post and
		// supplies the link. What Chkout writes, and its version, come from one
		// read of the stored row, so the copy returned is the copy versioned.
		$parts   = self::version_parts( $id );
		$row     = $parts['row'];
		$seo     = self::seo_supported( $spec['post_type'] );
		$created = (string) get_post_meta( $id, self::CREATED_META, true );
		$made_as = (string) get_post_meta( $id, self::CREATED_VERSION_META, true );
		$entity  = array(
			'type'            => $type,
			'id'              => (int) $data['id'],
			'title'           => (string) ( $row['post_title'] ?? '' ),
			'content'         => (string) ( $row['post_content'] ?? '' ),
			'excerpt'         => (string) ( $row['post_excerpt'] ?? '' ),
			'slug'            => (string) ( $row['post_name'] ?? '' ),
			'status'          => (string) ( $row['post_status'] ?? '' ),
			'modifiedGmt'     => $data['modified_gmt'] ?? null,
			'version'         => self::version_hash( $parts ),
			'link'            => (string) ( $data['link'] ?? '' ),
			'seoSupported'    => $seo,
			'createdByChkout' => '' === $created ? null : $created,
			// The version Chkout created this draft at. An undo may bin it only
			// while `version` still equals this.
			'createdVersion'  => '' === $made_as ? null : $made_as,
		);
		if ( $seo ) {
			$stored = array();
			foreach ( $parts['meta'] as $pair ) {
				$stored[ $pair[0] ] = $stored[ $pair[0] ] ?? (string) $pair[1];
			}
			$entity['seoTitle']       = $stored['_yoast_wpseo_title'] ?? '';
			$entity['seoDescription'] = $stored['_yoast_wpseo_metadesc'] ?? '';
		}
		$entity['unrestorable'] = self::unrestorable( $type, $spec, $entity );
		return $entity;
	}

	/**
	 * Dispatch to a core or WooCommerce REST controller as the current user.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  REST route.
	 * @param array<string, mixed> $params Parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function dispatch( $method, $route, $params ) {
		return self::dispatch_request( new WP_REST_Request( $method, $route ), $params );
	}

	/**
	 * Dispatch a request object, for a caller that needs to recognise it in a hook.
	 *
	 * @param WP_REST_Request      $request Request.
	 * @param array<string, mixed> $params  Parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function dispatch_request( $request, $params ) {
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data = $response->get_data();
		return is_array( $data ) ? $data : new WP_Error( 'chkout_content_invalid_response', __( 'WordPress returned an unexpected response.', 'chkout' ), array( 'status' => 502 ) );
	}

	/** The settings form's admin-post action: save, then return to the settings page. */
	public static function consent_action() {
		self::save_consent();
		wp_safe_redirect( admin_url( 'options-general.php?page=chkout' ) );
		exit;
	}

	/**
	 * Turn content editing on or off from Settings → Chkout.
	 *
	 * @return void
	 */
	public static function save_consent() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change content editing.', 'chkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		$enabled = isset( $_POST['enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) );
		if ( $enabled ) {
			// The form names the connection it was shown for. If the site was
			// reconnected since, that connection's opt-in is not this one's.
			$shown   = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
			$current = self::fingerprint( self::connection() );
			if ( '' === $current || ! hash_equals( $current, $shown ) ) {
				wp_die( esc_html__( 'This site was reconnected to Chkout after this page loaded. Reload Settings → Chkout and choose again.', 'chkout' ), '', array( 'response' => 409 ) );
			}
			// Recorded for the connection the administrator saw, never a re-read:
			// a reconnect after the check above must not inherit this opt-in.
			self::allow( get_current_user_id(), $current );
		} else {
			delete_option( self::EDITOR_OPTION );
		}
	}

	/**
	 * The settings section for a connected site.
	 *
	 * @return void
	 */
	public static function render_settings_section() {
		$connection = self::connection();
		$editor     = self::consenting_user( $connection );
		$user       = $editor > 0 ? get_userdata( $editor ) : false;
		?>
		<section class="chkout-content-editing" aria-labelledby="chkout-content-editing-title">
			<h2 id="chkout-content-editing-title"><?php esc_html_e( 'Content editing', 'chkout' ); ?></h2>
			<p><?php esc_html_e( 'Let Chkout create draft pages and posts and update page, post, product and category copy and SEO fields when you approve a change in Chkout. Every change is recorded and can be undone. Chkout never deletes content.', 'chkout' ); ?></p>
			<?php if ( false !== $user ) : ?>
				<?php /* translators: %s: Administrator display name. */ ?>
				<p><strong><?php echo esc_html( sprintf( __( 'On. Changes are made as %s.', 'chkout' ), $user->display_name ) ); ?></strong></p>
			<?php else : ?>
				<p><strong><?php esc_html_e( 'Off.', 'chkout' ); ?></strong></p>
			<?php endif; ?>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="chkout_content_editing">
				<input type="hidden" name="enabled" value="<?php echo false !== $user ? '0' : '1'; ?>">
				<input type="hidden" name="connection" value="<?php echo esc_attr( self::fingerprint( $connection ) ); ?>">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<?php submit_button( false !== $user ? __( 'Turn off content editing', 'chkout' ) : __( 'Allow Chkout to edit content', 'chkout' ), false !== $user ? 'secondary' : 'primary', 'submit', false ); ?>
			</form>
		</section>
		<?php
	}
}
