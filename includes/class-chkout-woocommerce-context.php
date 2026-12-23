<?php
/**
 * Safe WooCommerce page context for the browser analytics bridge.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints public product metadata and private cart or verified-order context.
 */
final class Chkout_WooCommerce_Context {
	/**
	 * Request-local ownership stack for nested REST batch callbacks.
	 *
	 * @var array
	 */
	private static $requests = array();

	/**
	 * Active supported cart mutation, or null for other requests.
	 *
	 * @var string|null
	 */
	private static $operation = null;

	/**
	 * Facts emitted by successful WC_Cart mutation hooks.
	 *
	 * @var array
	 */
	private static $changes = array();

	/**
	 * Per-line quantity before this request's own mutations.
	 *
	 * @var array
	 */
	private static $quantities = array();

	/**
	 * Quantity effects owned by all descendant REST requests.
	 *
	 * @var array
	 */
	private static $descendants = array();

	/** Register WooCommerce hooks. */
	public static function init() {
		add_action( 'wc_ajax_chkout_context', array( self::class, 'ajax_context' ) );
		add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_store_api_context' ) );
		add_action( 'wp_footer', array( self::class, 'print_page_context' ) );
		add_action( 'woocommerce_thankyou', array( self::class, 'print_order_context' ) );
		add_action( 'woocommerce_add_to_cart', array( self::class, 'capture_added' ), 10, 4 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'begin_request' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'end_request' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'private_response' ), 10, 3 );
		// Observe each mutation before merchant hooks can adjust the same line.
		add_action( 'woocommerce_add_to_cart', array( self::class, 'record_add' ), PHP_INT_MIN, 4 );
		add_action( 'woocommerce_cart_item_removed', array( self::class, 'record_remove' ), PHP_INT_MIN, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( self::class, 'record_quantity' ), PHP_INT_MIN, 4 );
	}

	/** Extend the existing private Store API with cart context and operation facts. */
	public static function register_store_api_context() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema::IDENTIFIER,
				'namespace'       => 'chkout',
				'data_callback'   => static function ( $item ) {
					if ( ! Chkout_Link_Status::is_active() ) {
						return array();
					}
					return array(
						'productId'   => (string) absint( $item['product_id'] ),
						'variationId' => (string) absint( $item['variation_id'] ),
					);
				},
				'schema_callback' => static function () {
					return array(
						'productId'   => array(
							'type'     => 'string',
							'readonly' => true,
						),
						'variationId' => array(
							'type'     => 'string',
							'readonly' => true,
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'chkout',
				'data_callback'   => static function () {
					if ( ! Chkout_Link_Status::is_active() ) {
						return array();
					}
					$data = array( 'cart' => self::cart() );
					self::add_pending_record( $data );
					if ( null !== self::$operation ) {
						$data['changes'] = array_values(
							array_filter(
								self::$changes,
								static function ( $change ) {
									return 0.0 !== (float) $change['qty'];
								}
							)
						);
					}
					return $data;
				},
				'schema_callback' => static function () {
					return array(
						'cart'    => array(
							'type'     => 'object',
							'readonly' => true,
						),
						'added'   => array(
							'type'     => 'object',
							'readonly' => true,
						),
						'changes' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'object' ),
							'readonly' => true,
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Start a supported Store API operation without modifying the request.
	 *
	 * @param mixed           $response Pre-dispatch response.
	 * @param array           $handler  REST handler.
	 * @param WP_REST_Request $request  Current request.
	 * @return mixed
	 */
	public static function begin_request( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		self::$requests[]  = array( self::$operation, self::$changes, self::$quantities, self::$descendants );
		self::$operation   = null;
		self::$changes     = array();
		self::$quantities  = array();
		self::$descendants = array();
		if ( Chkout_Link_Status::is_active() && 'POST' === $request->get_method() && preg_match( '#^/wc/store/v1/cart/(add-item|remove-item|update-item)$#', $request->get_route(), $match ) ) {
			self::$operation = $match[1];
		}
		return $response;
	}

	/**
	 * Restore the enclosing request after its response has been serialised.
	 *
	 * @param mixed           $response Handler response.
	 * @param array           $handler  REST handler.
	 * @param WP_REST_Request $request  Current request.
	 * @return mixed
	 */
	public static function end_request( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( self::$requests ) {
			$nested_changes = self::$descendants;
			foreach ( self::$changes as $key => $change ) {
				$nested_changes[ $key ] = ( $nested_changes[ $key ] ?? 0 ) + $change['qty'];
			}
			list( self::$operation, self::$changes, self::$quantities, self::$descendants ) = array_pop( self::$requests );
			if ( ! self::$requests ) {
				return $response;
			}
			// Batch/read wrappers have no own facts, but must pass descendant effects on.
			foreach ( $nested_changes as $key => $change ) {
				if ( array_key_exists( $key, self::$quantities ) ) {
					self::$quantities[ $key ] += $change;
				}
				self::$descendants[ $key ] = ( self::$descendants[ $key ] ?? 0 ) + $change;
			}
		}
		return $response;
	}

	/**
	 * Cart and batch responses must never enter a shared or browser cache.
	 *
	 * @param mixed           $response Dispatched response.
	 * @param WP_REST_Server  $server   REST server.
	 * @param WP_REST_Request $request  Current request.
	 * @return mixed
	 */
	public static function private_response( $response, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( preg_match( '#^/wc/store/v1/(cart(?:/.*)?|batch)$#', $request->get_route() ) && $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
			$response->header( 'Vary', 'Cookie', false );
		}
		return $response;
	}

	/**
	 * Record a new line, or confirm a line already observed by the quantity hook.
	 *
	 * @param string    $key          Cart line key.
	 * @param int       $product_id   Parent product ID.
	 * @param int|float $quantity     Accepted add-hook quantity.
	 * @param int       $variation_id Variation ID, or zero.
	 */
	public static function record_add( $key, $product_id, $quantity, $variation_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The actual line includes any server quantity adjustments.
		if ( Chkout_Link_Status::is_active() && null !== self::$operation ) {
			$item = WC()->cart->get_cart_item( $key );
			self::record_line( $key, $product_id, $variation_id, $item['quantity'], 0 );
		}
	}

	/**
	 * Actual removed line remains available on WC_Cart after deletion.
	 *
	 * @param string  $key  Removed cart line key.
	 * @param WC_Cart $cart Active cart.
	 */
	public static function record_remove( $key, $cart ) {
		if ( Chkout_Link_Status::is_active() && null !== self::$operation && isset( $cart->removed_cart_contents[ $key ] ) ) {
			$item = $cart->removed_cart_contents[ $key ];
			self::record_line( $key, $item['product_id'], $item['variation_id'], 0, $item['quantity'] );
		}
	}

	/**
	 * Store API existing-line adds emit this hook without an add hook.
	 *
	 * @param string    $key          Cart line key.
	 * @param int|float $quantity     New quantity.
	 * @param int|float $old_quantity Previous quantity.
	 * @param WC_Cart   $cart         Active cart.
	 */
	public static function record_quantity( $key, $quantity, $old_quantity, $cart ) {
		if ( Chkout_Link_Status::is_active() && null !== self::$operation ) {
			$item = $cart->get_cart_item( $key );
			self::record_line( $key, $item['product_id'], $item['variation_id'], $quantity, $old_quantity );
		}
	}

	/**
	 * Keep one actual net change per line, including repeated mutation hooks.
	 *
	 * @param string    $key          Cart line key.
	 * @param int       $product_id   Parent product ID.
	 * @param int       $variation_id Variation ID, or zero.
	 * @param int|float $quantity     Current hook-observed quantity.
	 * @param int|float $old_quantity Quantity before the first mutation.
	 */
	private static function record_line( $key, $product_id, $variation_id, $quantity, $old_quantity ) {
		if ( ! array_key_exists( $key, self::$quantities ) ) {
			self::$quantities[ $key ] = $old_quantity;
		}
		self::$changes[ $key ] = array(
			'key'         => $key,
			'productId'   => (string) $product_id,
			'variationId' => (string) $variation_id,
			'qty'         => $quantity - self::$quantities[ $key ],
		);
	}

	/** Print product, cart or checkout context on its matching public page. */
	public static function print_page_context() {
		if ( ! Chkout_Link_Status::is_active() || ! function_exists( 'WC' ) || is_admin() ) {
			return;
		}
		if ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$data            = self::base( 'product' );
				$data['product'] = self::product( $product );
				self::print_block( $data );
			}
			return;
		}
		if ( is_cart() || ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) ) ) {
			$data = self::base( is_cart() ? 'cart' : 'checkout' );
			self::print_block( $data );
			return;
		}
		if ( ! is_wc_endpoint_url( 'order-received' ) ) {
			$data = self::base( 'other' );
			self::print_block( $data );
		}
	}

	/** Resolve visitor data outside cacheable documents through WooCommerce's session-aware AJAX route. */
	public static function ajax_context() {
		nocache_headers();
		header( 'Vary: Cookie', false );
		if ( ! Chkout_Link_Status::is_active() ) {
			wp_send_json( (object) array() );
		}
		$data = array( 'cart' => self::cart() );
		self::add_pending_record( $data );
		wp_send_json( $data );
	}

	/**
	 * Print order data only from WooCommerce's verified thank-you hook.
	 *
	 * @param int $order_id Verified WooCommerce order ID.
	 */
	public static function print_order_context( $order_id ) {
		if ( ! Chkout_Link_Status::is_active() ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || ! $order->is_paid() ) {
			return;
		}
		$data     = self::base( 'order', $order->get_currency() );
		$fees_tax = 0;
		foreach ( $order->get_fees() as $fee ) {
			$fees_tax += (float) $fee->get_total_tax();
		}
		$data['order'] = array(
			'id'          => (string) $order->get_id(),
			'total'       => self::money( $order->get_total() ),
			'tax'         => self::money( $order->get_total_tax() ),
			'discount'    => self::money( $order->get_discount_total() ),
			'shipping'    => self::money( $order->get_shipping_total() ),
			'shippingTax' => self::money( $order->get_shipping_tax() ),
			'fees'        => self::money( $order->get_total_fees() ),
			'feesTax'     => self::money( $fees_tax ),
			'lines'       => self::order_lines( $order ),
		);
		$cart_id       = $order->get_meta( '_chkout_cart_id' );
		if ( is_string( $cart_id ) && preg_match( '/\\A[a-f0-9-]{36}\\z/', $cart_id ) ) {
			$data['order']['cartId'] = $cart_id;
		}
		self::print_block( $data );
	}

	/**
	 * Remember a normal form add for exactly one subsequent private cart read.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @param int    $product_id    Product ID.
	 * @param int    $quantity      Quantity added.
	 * @param int    $variation_id  Variation ID, or zero.
	 */
	public static function capture_added( $cart_item_key, $product_id, $quantity, $variation_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if (
			! Chkout_Link_Status::is_active() ||
			wp_doing_ajax() ||
			! empty( $_GET['wc-ajax'] ) || // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Request-shape detection only.
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
			! WC()->session
		) {
			return;
		}
		WC()->session->set(
			'chkout_last_added',
			array(
				'productId'   => (string) absint( $product_id ),
				'variationId' => (string) absint( $variation_id ),
				'qty'         => max( 1, (int) $quantity ),
			)
		);
	}

	/**
	 * Render one safely encoded context script.
	 *
	 * @param array<string, mixed> $data Context payload.
	 */
	public static function print_block( $data ) {
		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
		if ( false !== $json ) {
			printf( '<script type="application/json" id="chkout-wc">%s</script>', $json ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode with JSON_HEX_TAG/AMP is the script-safe boundary.
		}
	}

	/**
	 * Build the common context envelope.
	 *
	 * @param string      $page     Page kind.
	 * @param string|null $currency Currency override.
	 * @return array<string, mixed>
	 */
	private static function base( $page, $currency = null ) {
		return array(
			'cartIdentity'   => 'cookie',
			'cartContextUrl' => WC_AJAX::get_endpoint( 'chkout_context' ),
			'storeApiUrl'    => rest_url( 'wc/store/v1/cart' ),
			'v'              => 1,
			'page'           => $page,
			'currency'       => $currency ? (string) $currency : get_woocommerce_currency(),
		);
	}

	/**
	 * Serialise a product without customer or cart data.
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @return array<string, mixed>
	 */
	private static function product( $product ) {
		return array(
			'id'           => (string) $product->get_id(),
			'sku'          => (string) $product->get_sku(),
			'price'        => self::money( $product->get_price() ),
			'variationIds' => array_map( 'strval', $product->get_children() ),
		);
	}

	/**
	 * Serialise the active cart.
	 *
	 * @return array<string, mixed>
	 */
	private static function cart() {
		$cart  = WC()->cart;
		$lines = array();
		if ( $cart ) {
			foreach ( $cart->get_cart() as $key => $item ) {
				$product = isset( $item['data'] ) && $item['data'] instanceof WC_Product ? $item['data'] : null;
				if ( ! $product ) {
					continue;
				}
				$line        = self::line(
					$item['product_id'],
					$item['variation_id'],
					$product->get_sku(),
					$item['quantity'],
					$product->get_price()
				);
				$line['key'] = (string) $key;
				$lines[]     = $line;
			}
		}
		$data = array(
			'id'    => Chkout_Order_Attribution::cart_id(),
			'total' => self::money( $cart ? $cart->get_total( 'edit' ) : 0 ),
			'lines' => $lines,
		);
		if ( $cart ) {
			$data['fees']    = self::money( $cart->get_fee_total() );
			$data['feesTax'] = self::money( $cart->get_fee_tax() );
			// A rate not yet calculated is unknown, rather than free shipping.
			if ( ! $cart->needs_shipping() || $cart->has_calculated_shipping() ) {
				$data['shipping']    = self::money( $cart->get_shipping_total() );
				$data['shippingTax'] = self::money( $cart->get_shipping_tax() );
			}
		}
		return $data;
	}

	/**
	 * Serialise verified order lines.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array<int, array<string, mixed>>
	 */
	private static function order_lines( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$product  = $item->get_product();
			$quantity = max( 1, (int) $item->get_quantity() );
			$line     = self::line(
				$item->get_product_id(),
				$item->get_variation_id(),
				$product ? $product->get_sku() : '',
				$quantity,
				(float) $item->get_total() / $quantity
			);
			// Both stored amounts exclude tax; this is the whole line's allocation.
			$line['discount'] = self::money( (float) $item->get_subtotal() - (float) $item->get_total() );
			$lines[]          = $line;
		}
		return $lines;
	}

	/**
	 * Build the stable line-item shape.
	 *
	 * @param int          $product_id   Product ID.
	 * @param int          $variation_id Variation ID.
	 * @param string       $sku          Product SKU.
	 * @param int          $quantity     Quantity.
	 * @param string|float $price        Unit price.
	 * @return array<string, mixed>
	 */
	private static function line( $product_id, $variation_id, $sku, $quantity, $price ) {
		return array(
			'productId'   => (string) absint( $product_id ),
			'variationId' => (string) absint( $variation_id ),
			'sku'         => (string) $sku,
			'qty'         => (int) $quantity,
			'price'       => self::money( $price ),
		);
	}

	/**
	 * Format money to the store's configured decimal precision.
	 *
	 * @param string|float $value Monetary value.
	 * @return string
	 */
	private static function money( $value ) {
		return wc_format_decimal( $value, wc_get_price_decimals() );
	}

	/**
	 * Add and consume the one-time normal-form add record.
	 *
	 * @param array<string, mixed> $data Context payload.
	 */
	private static function add_pending_record( &$data ) {
		if ( ! Chkout_Link_Status::is_active() || ! WC()->session ) {
			return;
		}
		$added = WC()->session->get( 'chkout_last_added' );
		if ( is_array( $added ) ) {
			$data['added'] = $added;
			WC()->session->__unset( 'chkout_last_added' );
		}
	}
}
