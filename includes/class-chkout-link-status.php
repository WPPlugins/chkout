<?php
/**
 * Linked-site clone and disconnect safety.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks link health from WP admin only.
 */
final class Chkout_Link_Status {
	private const TRANSIENT = 'chkout_link_status_checked';

	/** Register admin-only hooks. */
	public static function init() {
		add_action( 'admin_init', array( self::class, 'maybe_check' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * Whether a connected site still matches the address used at link time.
	 * Manual installs have no linked address and are intentionally allowed.
	 *
	 * @return bool
	 */
	public static function address_matches() {
		$linked = (string) get_option( 'chkout_linked_home_url', '' );
		return '' === $linked || Chkout_Home_Url::normalise( home_url() ) === $linked;
	}

	/**
	 * Whether the storefront tag is safe to serve.
	 *
	 * @return bool
	 */
	public static function may_serve_tag() {
		return self::address_matches() && 'disconnected' !== get_option( 'chkout_link_state', '' );
	}

	/**
	 * Whether this installation may collect storefront visitor data.
	 * Request type is deliberately separate: Store API checkout uses REST.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return '' !== (string) get_option( 'chkout_channel_id', '' ) && self::may_serve_tag();
	}

	/** Check Core at most every 12 hours, except on the settings page. */
	public static function maybe_check() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$is_settings = 'chkout' === filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$connection  = self::connection();
		if ( null === $connection || ( ! $is_settings && false !== get_transient( self::cache_key( $connection ) ) ) ) {
			return;
		}
		self::check();
	}

	/**
	 * Perform one signed status request. Network failures preserve known state.
	 *
	 * @return string|null What Core answered and this site recorded, `linked` or
	 *                     `disconnected`, or null when there is no answer to trust.
	 */
	public static function check() {
		$connection = self::connection();
		if ( null === $connection ) {
			return null;
		}
		$secret   = $connection['chkout_site_secret'];
		$home_url = $connection['chkout_linked_home_url'];
		if ( '' === $secret || '' === $home_url || Chkout_Home_Url::normalise( home_url() ) !== $home_url ) {
			return null;
		}
		$path      = '/v1/integrations/wordpress/status';
		$timestamp = time();
		$response  = wp_remote_get(
			Chkout_Env::api_url( $connection['chkout_environment'] ) . $path,
			array(
				'headers' => self::headers( 'GET', $path, $home_url, $secret, $timestamp ),
				'timeout' => 5,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		if ( 401 === wp_remote_retrieve_response_code( $response ) ) {
			$state = 'disconnected';
		} elseif ( 200 === wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $data ) || ! in_array( $data['state'] ?? null, array( 'linked', 'disconnected' ), true ) ) {
				return null;
			}
			$state = $data['state'];
		} else {
			return null;
		}
		if ( false === self::store_status( $connection, 'disconnected' === $state ? 'disconnected' : '' ) ) {
			return null;
		}
		if ( 'disconnected' === $state ) {
			Chkout_WooCommerce_Webhooks::reconcile( null, $connection );
		} elseif ( isset( $data ) && array_key_exists( 'woocommerceWebhooks', $data ) ) {
			Chkout_WooCommerce_Webhooks::reconcile( $data['woocommerceWebhooks'], $connection );
		}
		if ( 'disconnected' === $state ) {
			Chkout_Review_Structured_Data::reconcile( null, $connection );
		} elseif ( isset( $data ) && array_key_exists( 'customerReviews', $data ) ) {
			Chkout_Review_Structured_Data::reconcile( $data['customerReviews'], $connection );
		}
		// Landing pages are served only while Core says they are on for this link.
		Chkout_Landing_Pages::reconcile( 'disconnected' !== $state && isset( $data ) ? ( $data['landingPages'] ?? null ) : null, $connection );
		// A reconnect between the status write and this cache write gets a different key.
		set_transient( self::cache_key( $connection ), 1, 12 * HOUR_IN_SECONDS );
		return $state;
	}

	/**
	 * Capture credentials and environment together, outside the request-local cache.
	 *
	 * @return array<string, string>|null
	 */
	private static function connection() {
		global $wpdb;
		$connection = array_fill_keys( array( 'chkout_connection_generation', 'chkout_channel_id', 'chkout_site_secret', 'chkout_linked_home_url', 'chkout_environment' ), '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The request and its write fence must use one persisted connection snapshot.
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ('chkout_connection_generation', 'chkout_channel_id', 'chkout_site_secret', 'chkout_linked_home_url', 'chkout_environment')", ARRAY_A );
		if ( null === $rows ) {
			return null;
		}
		foreach ( $rows as $row ) {
			$connection[ $row['option_name'] ] = $row['option_value'];
		}
		return $connection;
	}

	/**
	 * Scope the throttle to the captured connection, including persistent caches.
	 *
	 * @param array<string, string> $connection Persisted request snapshot.
	 * @return string
	 */
	private static function cache_key( $connection ) {
		return self::TRANSIENT . '_' . hash( 'sha256', wp_json_encode( $connection ) );
	}

	/**
	 * Apply a response only while the request's persisted credentials still match.
	 *
	 * @param array<string, string> $connection Persisted request snapshot.
	 * @param string                $state Connected or disconnected flag.
	 * @return int|false
	 */
	private static function store_status( $connection, $state ) {
		global $wpdb;
		// Match redeem's generation-first lock order; never hold a lock across HTTP.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A locking conditional write prevents old responses from changing a newer connection.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
				 SELECT STRAIGHT_JOIN incoming.name, incoming.value, 'no'
				 FROM (SELECT 'chkout_link_state' AS name, %s AS value) incoming
				 LEFT JOIN {$wpdb->options} generation ON generation.option_name = 'chkout_connection_generation'
				 INNER JOIN {$wpdb->options} channel ON channel.option_name = 'chkout_channel_id'
				 INNER JOIN {$wpdb->options} secret ON secret.option_name = 'chkout_site_secret'
				 INNER JOIN {$wpdb->options} home ON home.option_name = 'chkout_linked_home_url'
				 LEFT JOIN {$wpdb->options} environment ON environment.option_name = 'chkout_environment'
				 WHERE BINARY COALESCE(generation.option_value, '') = BINARY %s
				 AND BINARY channel.option_value = BINARY %s AND BINARY secret.option_value = BINARY %s
				 AND BINARY home.option_value = BINARY %s AND BINARY COALESCE(environment.option_value, '') = BINARY %s
				 FOR UPDATE
				 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
				$state,
				$connection['chkout_connection_generation'],
				$connection['chkout_channel_id'],
				$connection['chkout_site_secret'],
				$connection['chkout_linked_home_url'],
				$connection['chkout_environment']
			)
		);
		foreach ( array( 'chkout_link_state', 'alloptions', 'notoptions' ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}
		return $written;
	}

	/**
	 * Build signed request headers.
	 *
	 * @param string $method    HTTP method.
	 * @param string $path      Absolute API path.
	 * @param string $home_url  Normalised linked home URL.
	 * @param string $secret    Linked site secret.
	 * @param int    $timestamp Unix seconds.
	 * @return array<string, string>
	 */
	public static function headers( $method, $path, $home_url, $secret, $timestamp ) {
		return array(
			'X-Chkout-Home-Url'  => $home_url,
			'X-Chkout-Timestamp' => (string) $timestamp,
			'X-Chkout-Signature' => Chkout_Signature::sign( $secret, $timestamp, $method, $path, $home_url ),
		);
	}

	/** Render a reconnect warning for cloned or disconnected sites. */
	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || self::may_serve_tag() ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=chkout_connect' ), 'chkout_connect' );
		?>
		<div class="notice notice-warning is-dismissible"><p>
			<?php esc_html_e( 'Chkout is disconnected because this site moved, was copied, or was disconnected in Studio.', 'chkout' ); ?>
			<a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Reconnect', 'chkout' ); ?></a>
		</p></div>
		<?php
	}
}
