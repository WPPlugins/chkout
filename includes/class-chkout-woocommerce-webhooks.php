<?php
/**
 * Native WooCommerce change notifications, using the linked site's secret.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Manages only the subscriptions recorded in this installation's own option. */
final class Chkout_WooCommerce_Webhooks {
	private const OPTION = 'chkout_woo_webhooks';
	/** Current Action Scheduler retry attempt.
	 *
	 * @var int
	 */
	private static $retry_attempt = 0;
	private const CRON            = 'chkout_woo_webhooks_check';
	private const TOPICS          = array( 'product.created', 'product.updated', 'product.deleted', 'customer.created', 'customer.updated', 'customer.deleted', 'order.created', 'order.updated', 'order.deleted' );

	/** Register delivery guards and periodic recovery. */
	public static function init() {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::CRON, array( 'Chkout_Link_Status', 'check' ) );
		add_filter( 'woocommerce_webhook_payload', array( self::class, 'payload' ), 10, 4 );
		add_filter( 'woocommerce_webhook_should_deliver', array( self::class, 'may_deliver' ), 10, 3 );
		add_filter( 'woocommerce_webhook_hooks', array( self::class, 'hooks' ), 10, 2 );
		add_action( 'woocommerce_product_set_stock', array( self::class, 'product_changed' ) );
		add_action( 'woocommerce_variation_set_stock', array( self::class, 'product_changed' ) );
		add_action( 'before_delete_post', array( self::class, 'variation_deleted' ) );
		add_action( 'woocommerce_before_delete_product_variation', array( self::class, 'variation_deleted' ) );
		add_action( 'woocommerce_refund_deleted', array( self::class, 'refund_deleted' ), 10, 2 );
		add_action( 'set_user_role', array( self::class, 'role_changed' ), 5 );
		add_action( 'add_user_role', array( self::class, 'role_changed' ), 5 );
		add_action( 'remove_user_role', array( self::class, 'role_changed' ), 5 );
		add_action( 'woocommerce_webhook_delivery', array( self::class, 'retry_failed_delivery' ), 10, 5 );
		add_action( 'chkout_woo_webhook_retry', array( self::class, 'retry' ), 10, 4 );
	}

	/** Recover missing or failure-disabled subscriptions on linked installations. */
	public static function schedule() {
		if ( ! class_exists( 'WC_Webhook' ) || ! Chkout_Link_Status::is_active() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::CRON );
		}
	}

	/**
	 * Reconcile a signed status response against its captured connection.
	 *
	 * @param array|null $config Core's connection-specific callback configuration.
	 * @param array      $connection Credentials used for the status request.
	 */
	public static function reconcile( $config, $connection ) {
		if ( ! class_exists( 'WC_Webhook' ) || ! self::matches( $connection ) ) {
			return;
		}
		if ( null === $config ) {
			self::remove( ! Chkout_Link_Status::is_active() );
			return;
		}
		if ( ! Chkout_Link_Status::is_active() || ! is_array( $config ) ) {
			return;
		}
		$generation = $config['generation'] ?? '';
		$base       = $config['baseUrl'] ?? '';
		$expected   = Chkout_Env::api_url( $connection['chkout_environment'] ) . '/v1/integrations/wordpress/woocommerce/webhook/';
		if ( ! is_string( $generation ) || ! preg_match( '/\A(?:[0-9a-f-]{36}|legacy)\z/', $generation ) || ! is_string( $base ) || 0 !== strpos( $base, $expected ) || substr( $base, -strlen( $generation ) - 2 ) !== '/' . $generation . '/' ) {
			return;
		}
		// add_option is atomic: overlapping admin and cron checks cannot create duplicates.
		if ( ! add_option( 'chkout_woo_webhooks_lock', time(), '', false ) ) {
			$locked = (int) get_option( 'chkout_woo_webhooks_lock', 0 );
			if ( $locked < time() - 300 ) {
				delete_option( 'chkout_woo_webhooks_lock' );
			}
			return;
		}
		try {
			$ids = get_option( self::OPTION, array() );
			foreach ( self::TOPICS as $topic ) {
				if ( ! self::matches( $connection ) ) {
					return;
				}
				$hook = new WC_Webhook( (int) ( $ids[ $topic ] ?? 0 ) );
				$hook->set_name( 'Chkout: ' . $topic );
				$hook->set_topic( $topic );
				$hook->set_delivery_url( $base . $topic );
				$hook->set_secret( hash_hmac( 'sha256', "woocommerce\n" . $generation . "\n" . $topic, $connection['chkout_site_secret'] ) );
				$hook->set_api_version( 'wp_api_v3' );
				$hook->set_status( 'active' );
				$hook->set_pending_delivery( false );
				$hook->save();
				$ids[ $topic ] = $hook->get_id();
				update_option( self::OPTION, $ids, false );
			}
		} finally {
			delete_option( 'chkout_woo_webhooks_lock' );
		}
	}

	/**
	 * A stale status check must not write subscriptions for newer credentials.
	 *
	 * @param array $connection Captured credentials.
	 * @return bool
	 */
	private static function matches( $connection ) {
		foreach ( $connection as $name => $value ) {
			wp_cache_delete( $name, 'options' );
			if ( (string) get_option( $name, '' ) !== $value ) {
				return false;
			}
		}
		return Chkout_Link_Status::address_matches();
	}

	/** Stop subscriptions for each site affected by plugin deactivation.
	 *
	 * @param bool $network_wide Whether deactivated across the network.
	 */
	public static function deactivate( $network_wide ) {
		if ( ! $network_wide || ! is_multisite() ) {
			self::remove();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				try {
					self::remove();
				} finally {
					restore_current_blog();
				}
			}
			$page_size = count( $ids );
			$offset   += $page_size;
		} while ( 100 === $page_size );
	}

	/** Remove this plugin's subscriptions and optionally the scheduled check.
	 *
	 * @param bool $clear_schedule Whether to stop the linked-site check.
	 */
	public static function remove( $clear_schedule = true ) {
		if ( class_exists( 'WC_Webhook' ) ) {
			foreach ( get_option( self::OPTION, array() ) as $id ) {
				$hook = new WC_Webhook( (int) $id );
				$hook->delete( true );
			}
		}
		delete_option( self::OPTION );
		if ( $clear_schedule ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/**
	 * Avoid sending personal data; the receiver reads current state with read-only keys.
	 *
	 * @param mixed  $payload Native payload.
	 * @param string $resource_type Native resource.
	 * @param mixed  $resource_id Native object ID.
	 * @param int    $webhook_id Webhook ID.
	 * @return mixed
	 */
	public static function payload( $payload, $resource_type, $resource_id, $webhook_id ) {
		$ids   = get_option( self::OPTION, array() );
		$topic = array_search( $webhook_id, $ids, true );
		if ( false === $topic ) {
			return $payload;
		}
		$id = is_object( $resource_id ) && method_exists( $resource_id, 'get_id' ) ? $resource_id->get_id() : (int) $resource_id;
		if ( 'product' === $resource_type ) {
			$product = wc_get_product( $id );
			if ( $product && $product->get_parent_id() ) {
				$id = $product->get_parent_id();
			}
		}
		return array(
			'id'         => $id,
			'topic'      => $topic,
			'occurredAt' => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			'deliveryId' => wp_generate_uuid4(),
		);
	}

	/**
	 * Fence cloned, disconnected and replaced credentials before Woo enqueues a delivery.
	 *
	 * @param bool       $should Native validation result.
	 * @param WC_Webhook $hook Native subscription.
	 * @param mixed      $arg Native resource ID.
	 * @return bool
	 */
	public static function may_deliver( $should, $hook, $arg ) {
		$ids = get_option( self::OPTION, array() );
		if ( ! in_array( $hook->get_id(), $ids, true ) ) {
			return $should;
		}
		if ( ! Chkout_Link_Status::is_active() || ( is_numeric( $arg ) && (int) $arg <= 0 ) ) {
			return false;
		}
		// Woo's native delete_user validation admits only role=customer. Subscriber
		// and custom buyer roles must reach the same scope filter as full syncs.
		if ( 'customer.deleted' === $hook->get_topic() && doing_action( 'delete_user' ) ) {
			return true;
		}
		return $should;
	}

	/** Include Chkout's additional events in its native subscriptions only.
	 *
	 * @param array $hooks Native hook names.
	 * @param int   $webhook_id Subscription ID.
	 * @return array
	 */
	public static function hooks( $hooks, $webhook_id ) {
		$topic = array_search( (int) $webhook_id, get_option( self::OPTION, array() ), true );
		$extra = array(
			'customer.updated' => array( 'set_user_role', 'add_user_role', 'remove_user_role' ),
			'product.updated'  => array( 'chkout_woocommerce_product_changed', 'untrashed_post' ),
			'product.deleted'  => array( 'woocommerce_before_delete_product' ),
			'order.updated'    => array( 'woocommerce_order_refunded', 'chkout_woocommerce_order_changed', 'untrashed_post', 'woocommerce_untrash_order' ),
			'order.deleted'    => array( 'woocommerce_before_delete_order' ),
		);
		return array_values( array_unique( array_merge( $hooks, $extra[ $topic ] ?? array() ) ) );
	}

	/** Bridge stock changes to a native product notification.
	 *
	 * @param WC_Product $product Changed product.
	 */
	public static function product_changed( $product ) {
		if ( is_a( $product, 'WC_Product' ) ) {
			do_action( 'chkout_woocommerce_product_changed', $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
		}
	}

	/** Queue the parent before a variation disappears from the database.
	 *
	 * @param int $id Deleted post ID.
	 */
	public static function variation_deleted( $id ) {
		if ( 'product_variation' === get_post_type( $id ) ) {
			$parent = wp_get_post_parent_id( $id );
			if ( $parent ) {
				do_action( 'chkout_woocommerce_product_changed', $parent );
			}
		}
	}

	/** Bridge refund deletion to its parent order; Woo passes the refund ID first.
	 *
	 * @param int $refund_id Deleted refund ID.
	 * @param int $order_id Parent order ID.
	 */
	public static function refund_deleted( $refund_id, $order_id ) {
		unset( $refund_id );
		if ( $order_id ) {
			do_action( 'chkout_woocommerce_order_changed', (int) $order_id );
		}
	}

	/** Advance Woo's customer modification time, which role changes leave alone.
	 *
	 * Buyer scope follows the role, so a demotion and a later restore need
	 * distinct versions for Chkout to order them.
	 *
	 * @param int $user_id Changed user ID.
	 */
	public static function role_changed( $user_id ) {
		if ( function_exists( 'wc_set_user_last_update_time' ) && Chkout_Link_Status::is_active() ) {
			wc_set_user_last_update_time( (int) $user_id );
		}
	}

	/** Retry a failed outbound request using Woo's durable Action Scheduler.
	 *
	 * @param array $args HTTP request arguments.
	 * @param mixed $response HTTP response.
	 * @param float $duration Elapsed seconds.
	 * @param mixed $arg Resource ID.
	 * @param int   $webhook_id Subscription ID.
	 */
	public static function retry_failed_delivery( $args, $response, $duration, $arg, $webhook_id ) {
		unset( $args, $duration );
		if ( ! in_array( $webhook_id, get_option( self::OPTION, array() ), true ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( ! is_wp_error( $response ) && $code >= 200 && $code < 300 ) {
			return;
		}
		// A removed or superseded connection is terminal.
		if ( in_array( $code, array( 400, 401, 404, 410, 413 ), true ) ) {
			return;
		}
		$delays = array( 60, 300, 900, 3600 );
		if ( self::$retry_attempt >= count( $delays ) ) {
			return;
		}
		$hook = new WC_Webhook( $webhook_id );
		$id   = is_object( $arg ) && method_exists( $arg, 'get_id' ) ? $arg->get_id() : (int) $arg;
		// Older table stores deduplicate unique jobs by hook/group, ignoring
		// arguments and including the running retry. Each delivery needs its job.
		as_schedule_single_action( time() + $delays[ self::$retry_attempt ], 'chkout_woo_webhook_retry', array( $webhook_id, $id, self::$retry_attempt + 1, hash( 'sha256', $hook->get_secret() . $hook->get_delivery_url() ) ), 'chkout', false );
	}

	/** Execute one fenced retry; replacement credentials invalidate old jobs.
	 *
	 * @param int    $webhook_id Subscription ID.
	 * @param int    $id Resource ID.
	 * @param int    $attempt Retry number.
	 * @param string $fingerprint Original subscription identity.
	 */
	public static function retry( $webhook_id, $id, $attempt, $fingerprint ) {
		$hook = new WC_Webhook( $webhook_id );
		if ( ! in_array( $webhook_id, get_option( self::OPTION, array() ), true ) || ! self::may_deliver( true, $hook, $id ) || ! hash_equals( $fingerprint, hash( 'sha256', $hook->get_secret() . $hook->get_delivery_url() ) ) ) {
			return;
		}
		self::$retry_attempt = (int) $attempt;
		try {
			$hook->deliver( $id );
		} finally {
			self::$retry_attempt = 0;
		}
	}
}
