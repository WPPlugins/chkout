<?php
/**
 * Chkout review ratings in WooCommerce's product JSON-LD (CHK-4238).
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Merges Chkout's `aggregateRating` and `review` into the Product node
 * WooCommerce server-renders, through `woocommerce_structured_data_product`.
 *
 * PHP never decides what may be marked up. The fragment comes from Facet's
 * public product reviews route,
 * `GET /c/{channelId}/commerce/v1/products/handle/{handle}/reviews`, as its
 * `schemaOrg` field: `{ aggregateRating?, review? }`, built server-side by
 * `@chkout/review-schema-org`'s `buildReviewProperties`, which applies the
 * Rich Results guards (no Google Business reviews, nothing when no review is
 * eligible). See
 * docs/platform-architecture/decisions/customer-reviews-serving-and-schema-org.md.
 *
 * That route, and its `schemaOrg` field, belong to the reviews index slice
 * (CHK-4236) and are the contract this class reads. Until they exist, Facet
 * answers 404 and this merges nothing.
 *
 * Off until Core's status read turns `customerReviews` on for this link
 * (`reconcile`), so an unreleased or disabled store makes no Facet request at
 * all. The `chkout_reviews_structured_data_enabled` filter overrides that.
 *
 * A Product that already carries a rating (WooCommerce's own reviews, or
 * another app) is left alone: two ratings on one node is a structured-data
 * error. Any failure returns WooCommerce's markup unchanged, and a failed read
 * is cached as empty so a slow Facet costs a product page at most one timeout
 * per cache period.
 */
final class Chkout_Review_Structured_Data {
	/** Option holding Core's switch for this link: `{ enabled, channel }`. */
	const OPTION = 'chkout_reviews_structured_data';

	/** How long a fragment, or its absence, is reused. */
	const CACHE_TTL = 10 * MINUTE_IN_SECONDS;

	/** Seconds a PDP render waits for Facet. */
	const TIMEOUT = 2;

	/** Largest response body read, in bytes. */
	const MAX_BODY_BYTES = 262144;

	/** Most `Review` nodes accepted. */
	const MAX_REVIEWS = 10;

	/** Review cache marker for "no markup". */
	const NONE = 'none';

	/** Register the WooCommerce filter. */
	public static function init() {
		add_filter( 'woocommerce_structured_data_product', array( self::class, 'merge' ), 20, 2 );
	}

	/**
	 * Whether Core turned review markup on for the channel this site is linked to.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$state   = get_option( self::OPTION, array() );
		$enabled = is_array( $state ) && ! empty( $state['enabled'] ) &&
			( $state['channel'] ?? null ) === (string) get_option( 'chkout_channel_id', '' );
		return (bool) apply_filters( 'chkout_reviews_structured_data_enabled', $enabled );
	}

	/**
	 * Apply Core's `customerReviews` status for the link it was read for.
	 *
	 * @param mixed $status     `{ enabled: bool }`, or null when disconnected.
	 * @param array $connection Credentials the status read was made with.
	 */
	public static function reconcile( $status, $connection ) {
		if ( ! is_array( $status ) || empty( $status['enabled'] ) ) {
			delete_option( self::OPTION );
			return;
		}
		$channel = (string) ( $connection['chkout_channel_id'] ?? '' );
		// An answer for a link this site has since left turns nothing on.
		if ( '' === $channel || (string) get_option( 'chkout_channel_id', '' ) !== $channel ) {
			return;
		}
		update_option(
			self::OPTION,
			array(
				'enabled' => true,
				'channel' => $channel,
			),
			true
		);
	}

	/**
	 * Transient key for one channel's product.
	 *
	 * @param string $channel Channel id.
	 * @param string $handle  Product slug.
	 * @return string
	 */
	public static function cache_key( $channel, $handle ) {
		return 'chkout_reviews_ld_' . md5( $channel . '|' . $handle );
	}

	/**
	 * Add Chkout's review markup to WooCommerce's Product node.
	 *
	 * @param mixed $markup  WooCommerce's Product structured data.
	 * @param mixed $product The WC_Product being rendered.
	 * @return mixed
	 */
	public static function merge( $markup, $product = null ) {
		// No switch, no request: nothing below may reach Facet.
		if ( ! self::is_enabled() ) {
			return $markup;
		}
		// WooCommerce also builds Product data for each product in a shop,
		// archive or collection loop; a rating belongs only on its own page.
		if ( function_exists( 'is_product' ) && ! is_product() ) {
			return $markup;
		}
		// A related, upsell or cross-sell product built on this page is not the
		// product the page shows, so its node gets no rating either.
		if ( function_exists( 'get_queried_object_id' ) && is_object( $product ) && method_exists( $product, 'get_id' ) && (int) $product->get_id() !== (int) get_queried_object_id() ) {
			return $markup;
		}
		if ( ! is_array( $markup ) || array_key_exists( 'aggregateRating', $markup ) || array_key_exists( 'review', $markup ) ) {
			return $markup;
		}
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_slug' ) || ! Chkout_Link_Status::is_active() ) {
			return $markup;
		}
		$channel = (string) get_option( 'chkout_channel_id', '' );
		$handle  = (string) $product->get_slug();
		if ( 1 !== preg_match( Chkout_Snippet::CHANNEL_ID_PATTERN, $channel ) || '' === $handle ) {
			return $markup;
		}

		$fragment = self::fragment( $channel, $handle );
		if ( null === $fragment ) {
			return $markup;
		}
		foreach ( $fragment as $key => $value ) {
			$markup[ $key ] = $value;
		}
		return $markup;
	}

	/**
	 * The product's validated fragment, cached; null when there is none.
	 *
	 * @param string $channel Channel id.
	 * @param string $handle  Product slug.
	 * @return array|null
	 */
	private static function fragment( $channel, $handle ) {
		$key    = self::cache_key( $channel, $handle );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( self::NONE === $cached ) {
			return null;
		}

		$fragment = self::fetch( $channel, $handle );
		set_transient( $key, null === $fragment ? self::NONE : $fragment, self::CACHE_TTL );
		return $fragment;
	}

	/**
	 * Read and validate the fragment from Facet.
	 *
	 * @param string $channel Channel id.
	 * @param string $handle  Product slug.
	 * @return array|null
	 */
	private static function fetch( $channel, $handle ) {
		$response = wp_remote_get(
			Chkout_Env::cdn_host() . '/c/' . $channel . '/commerce/v1/products/handle/' . rawurlencode( $handle ) . '/reviews?limit=' . self::MAX_REVIEWS,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BODY_BYTES,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BODY_BYTES ) {
			return null;
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['schemaOrg'] ) ) {
			return null;
		}
		return self::validate( $data['schemaOrg'] );
	}

	/**
	 * The fragment when its shape is exactly what the builder emits.
	 *
	 * @param mixed $fragment Decoded `schemaOrg` field.
	 * @return array|null
	 */
	private static function validate( $fragment ) {
		if ( ! is_array( $fragment ) || array() === $fragment ) {
			return null;
		}
		if ( array() !== array_diff( array_keys( $fragment ), array( 'aggregateRating', 'review' ) ) ) {
			return null;
		}
		if ( array_key_exists( 'aggregateRating', $fragment ) && ! self::is_aggregate_rating( $fragment['aggregateRating'] ) ) {
			return null;
		}
		if ( array_key_exists( 'review', $fragment ) && ! self::is_review_list( $fragment['review'] ) ) {
			return null;
		}
		return $fragment;
	}

	/**
	 * Whether a value is an AggregateRating with a 1–5 value and a count.
	 *
	 * @param mixed $rating Candidate node.
	 * @return bool
	 */
	private static function is_aggregate_rating( $rating ) {
		return is_array( $rating ) &&
			'AggregateRating' === ( $rating['@type'] ?? null ) &&
			self::is_star_value( $rating['ratingValue'] ?? null ) &&
			is_int( $rating['reviewCount'] ?? null ) &&
			$rating['reviewCount'] >= 1;
	}

	/**
	 * Whether a value is a non-empty list of Review nodes.
	 *
	 * @param mixed $reviews Candidate list.
	 * @return bool
	 */
	private static function is_review_list( $reviews ) {
		if ( ! is_array( $reviews ) || array() === $reviews || array_keys( $reviews ) !== range( 0, count( $reviews ) - 1 ) || count( $reviews ) > self::MAX_REVIEWS ) {
			return false;
		}
		foreach ( $reviews as $review ) {
			if (
				! is_array( $review ) ||
				'Review' !== ( $review['@type'] ?? null ) ||
				! is_array( $review['reviewRating'] ?? null ) ||
				'Rating' !== ( $review['reviewRating']['@type'] ?? null ) ||
				! self::is_star_value( $review['reviewRating']['ratingValue'] ?? null ) ||
				! is_array( $review['author'] ?? null ) ||
				! is_string( $review['author']['name'] ?? null ) ||
				'' === $review['author']['name']
			) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a JSON number lies on the 1–5 star scale.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private static function is_star_value( $value ) {
		return ( is_int( $value ) || is_float( $value ) ) && $value >= 1 && $value <= 5;
	}
}
