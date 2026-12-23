<?php
/**
 * Chkout visitor attribution stored on WooCommerce orders.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Saves validated browser identifiers through the HPOS-compatible order API. */
final class Chkout_Order_Attribution {
	/** Register both classic and Store API checkout hooks. */
	public static function init() {
		add_filter( 'woocommerce_set_cookie_options', array( self::class, 'cart_cookie_options' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_created', array( self::class, 'save' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'save' ) );
		add_action( 'woocommerce_cart_emptied', array( self::class, 'clear_cart_id' ) );
	}

	/** Keep PHP writes on the same host-only path used by the browser bridge.
	 *
	 * @param array  $options Cookie options.
	 * @param string $name Cookie name.
	 * @return array
	 */
	public static function cart_cookie_options( $options, $name ) {
		if ( 'chkcart' === $name ) {
			$options['path']     = '/';
			$options['domain']   = '';
			$options['httponly'] = false;
			$options['samesite'] = 'Lax';
		}
		return $options;
	}

	/** Return an opaque cart identity without exposing WooCommerce session credentials. */
	public static function cart_id() {
		if ( ! Chkout_Link_Status::is_active() ) {
			return null;
		}
		$cookie = isset( $_COOKIE['chkcart'] ) && is_string( $_COOKIE['chkcart'] ) ? wp_unslash( $_COOKIE['chkcart'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The strict UUID validation below rejects malformed input instead of repairing it into an identity.
		if ( is_string( $cookie ) && preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $cookie ) ) {
			return $cookie;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->session->has_session() ) {
			return null;
		}
		$id = WC()->session->get( 'chkout_cart_id' );
		if ( ! is_string( $id ) || ! preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $id ) ) {
			$id = wp_generate_uuid4();
			WC()->session->set( 'chkout_cart_id', $id );
		}
		if ( ! headers_sent() ) {
			wc_setcookie( 'chkcart', $id, time() + 2 * DAY_IN_SECONDS, is_ssl(), false );
			$_COOKIE['chkcart'] = $id;
		}
		return $id;
	}

	/** A new basket gets a new identity after checkout or a full cart clear. */
	public static function clear_cart_id() {
		if ( ! Chkout_Link_Status::is_active() ) {
			return;
		}
		if ( ! headers_sent() ) {
			wc_setcookie( 'chkcart', '', time() - HOUR_IN_SECONDS, is_ssl(), false );
		}
		unset( $_COOKIE['chkcart'] );
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( 'chkout_cart_id' );
		}
	}

	/** Declare High-Performance Order Storage compatibility. */
	public static function declare_hpos_compatibility() {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CHKOUT_PLUGIN_FILE, true );
		}
	}

	/**
	 * Save valid visitor and session cookie values on an order.
	 *
	 * @param WC_Order $order Created WooCommerce order.
	 */
	public static function save( $order ) {
		if ( ! Chkout_Link_Status::is_active() || ! $order instanceof WC_Order ) {
			return;
		}
		$values  = array(
			'_chkout_vid'     => self::cookie( 'chkvid' ),
			'_chkout_sid'     => self::cookie( 'chksid' ),
			'_chkout_cart_id' => self::cart_id(),
		);
		$changed = false;
		foreach ( $values as $key => $value ) {
			if ( null !== $value && '' === $order->get_meta( $key ) ) {
				$order->update_meta_data( $key, $value );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * Read and validate one attribution cookie.
	 *
	 * @param string $name Cookie name.
	 * @return string|null
	 */
	private static function cookie( $name ) {
		if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
			return null;
		}
		$value = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
		return preg_match( '/\A[A-Za-z0-9._%:-]{1,128}\z/', $value ) ? $value : null;
	}
}
