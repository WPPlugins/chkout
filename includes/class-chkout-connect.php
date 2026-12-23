<?php
/**
 * Secure WordPress-to-Chkout link handshake.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the plugin side of the one-click connect flow.
 */
final class Chkout_Connect {
	private const TRANSIENT_PREFIX = 'chkout_connect_';

	/**
	 * Register connect hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_chkout_connect', array( self::class, 'start' ) );
		add_action( 'admin_init', array( self::class, 'maybe_finish' ) );
		add_action( 'rest_api_init', array( self::class, 'register_rest_route' ) );
	}

	/**
	 * Redirect an authorised administrator to Studio.
	 *
	 * @return void
	 */
	public static function start() {
		check_admin_referer( 'chkout_connect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot connect this site.', 'chkout' ) );
		}

		$state      = self::create_pending_state( get_current_user_id() );
		$channel_id = self::channel_hint();
		$args       = array(
			'home_url'        => home_url(),
			'pv'              => CHKOUT_PLUGIN_VERSION,
			'rest_url'        => rest_url(),
			'site_url'        => site_url(),
			'wordpress_state' => $state,
		);
		if ( 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $channel_id ) ) {
			$args['channel_id'] = $channel_id;
		}

		$url = add_query_arg(
			$args,
			Chkout_Env::studio_url() . '/wordpress/connect'
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Studio is an environment-owned origin.
		exit;
	}

	/**
	 * Read a channel suggestion without changing this site's saved connection.
	 *
	 * @return string
	 */
	public static function channel_hint() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only suggestion; the connect action still verifies its nonce.
		$value = isset( $_GET['channel_id'] ) ? sanitize_text_field( wp_unslash( $_GET['channel_id'] ) ) : (string) get_option( 'chkout_channel_id', '' );
		$value = strtolower( trim( $value ) );
		return 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value ) ? $value : '';
	}

	/** Create a site-scoped handshake and a persistent index for cache cleanup.
	 *
	 * @param int $user_id Administrator ID.
	 * @return string
	 */
	public static function create_pending_state( $user_id ) {
		// Transients expire automatically; their external-cache cleanup index must
		// also stay bounded when administrators abandon connection attempts.
		global $wpdb;
		$expired = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( 'chkout_pending_connect_' ) . '%', time() - 10 * MINUTE_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Prune plugin-owned handshake indexes on connect only.
		foreach ( $expired as $name ) {
			delete_transient( self::TRANSIENT_PREFIX . substr( $name, strlen( 'chkout_pending_connect_' ) ) );
			delete_option( $name );
		}
		$generation = self::generation();
		if ( '' === $generation ) {
			add_option( 'chkout_connection_generation', wp_generate_uuid4(), '', false );
			$generation = self::generation();
		}
		$state = wp_generate_password( 48, false );
		add_option( 'chkout_pending_connect_' . $state, time(), '', false );
		set_transient(
			self::TRANSIENT_PREFIX . $state,
			array(
				'user_id'     => $user_id,
				'generation'  => $generation,
				'environment' => self::current_environment(),
			),
			10 * MINUTE_IN_SECONDS
		);
		return $state;
	}

	/** Read the fence from the database, including changes by another request.
	 *
	 * @return string
	 */
	public static function generation() {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'chkout_connection_generation' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cross-request connection fence must bypass the options cache.
	}

	/** Read the saved environment without a stale request-local option cache.
	 *
	 * @return string
	 */
	private static function current_environment() {
		global $wpdb;
		$saved = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'chkout_environment' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Part of the cross-request connection fence.
		return null === $saved ? ( defined( 'CHKOUT_ENV' ) ? strtolower( (string) CHKOUT_ENV ) : 'production' ) : $saved;
	}

	/** Validate pending state even when the transient lives in an external cache.
	 *
	 * @param string $state Handshake state.
	 * @return array|false
	 */
	private static function pending_state( $state ) {
		$pending = get_transient( self::TRANSIENT_PREFIX . $state );
		return is_array( $pending ) && ! empty( $pending['generation'] ) && hash_equals( self::generation(), $pending['generation'] ) && ( $pending['environment'] ?? null ) === self::current_environment() ? $pending : false;
	}

	/**
	 * Register the public proof endpoint called by Core.
	 *
	 * @return void
	 */
	public static function register_rest_route() {
		register_rest_route(
			'chkout/v1',
			'/link-proof',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'link_proof' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Prove that this site has the pending state.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function link_proof( $request ) {
		$state = preg_replace( '/[^A-Za-z0-9]/', '', (string) $request->get_param( 'state' ) );
		if ( '' === $state || false === self::pending_state( $state ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 404 );
		}
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'homeUrl' => Chkout_Home_Url::normalise( home_url() ),
			),
			200
		);
	}

	/**
	 * Finish a returned connect and remove credentials from the browser URL.
	 *
	 * @return void
	 */
	public static function maybe_finish() {
		if (
			! is_admin() ||
			! current_user_can( 'manage_options' ) ||
			'chkout' !== filter_input( INPUT_GET, 'page', FILTER_SANITIZE_FULL_SPECIAL_CHARS )
		) {
			return;
		}
		$code  = filter_input( INPUT_GET, 'code', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$state = filter_input( INPUT_GET, 'state', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( ! is_string( $code ) || ! is_string( $state ) ) {
			return;
		}

		$result = self::redeem( $code, $state, get_current_user_id() );
		set_transient(
			'chkout_connect_notice_' . get_current_user_id(),
			is_wp_error( $result ) ? $result->get_error_message() : __( 'Connected to Chkout.', 'chkout' ),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'options-general.php?page=chkout' ) );
		exit;
	}

	/**
	 * Redeem a returned code after validating state ownership.
	 *
	 * @param string $code    One-time code.
	 * @param string $state   Pending state.
	 * @param int    $user_id Current administrator ID.
	 * @return true|WP_Error
	 */
	public static function redeem( $code, $state, $user_id ) {
		if ( ! preg_match( '/\A[0-9a-f]{64}\z/', $code ) || ! preg_match( '/\A[A-Za-z0-9]{32,128}\z/', $state ) ) {
			return new WP_Error( 'invalid_return', __( 'The Chkout connection could not be verified.', 'chkout' ) );
		}
		$key     = self::TRANSIENT_PREFIX . $state;
		$pending = self::pending_state( $state );
		if ( false === $pending || (int) $pending['user_id'] !== (int) $user_id ) {
			return new WP_Error( 'invalid_state', __( 'The Chkout connection has expired or belongs to another user.', 'chkout' ) );
		}

		$home_url = Chkout_Home_Url::normalise( home_url() );
		$args     = array(
			'body'    => wp_json_encode(
				array(
					'code'    => $code,
					'homeUrl' => $home_url,
				)
			),
			'headers' => array( 'Content-Type' => 'application/json' ),
			'timeout' => 15,
		);
		// Retry a temporary proof failure once without extending its original state.
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$response = wp_remote_post( Chkout_Env::api_url() . '/v1/integrations/wordpress/link/redeem', $args );
			$error    = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $error ) || 'site_proof_failed' !== ( $error['error'] ?? null ) ) {
				break;
			}
		}
		// Preserve retryable transport failures; never recreate invalidated state.
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'redeem_failed', __( 'Chkout could not complete the connection. Please try again.', 'chkout' ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status ) {
			$retryable = 429 === $status || $status >= 500 || ( is_array( $data ) && 'site_proof_failed' === ( $data['error'] ?? '' ) );
			if ( ! $retryable ) {
				delete_transient( $key );
				delete_option( 'chkout_pending_connect_' . $state );
			}
			return new WP_Error( 'redeem_failed', __( 'Chkout could not complete the connection. Please try again.', 'chkout' ) );
		}
		if (
			! is_array( $data ) ||
			empty( $data['channelId'] ) ||
			! preg_match( '/\A[0-9a-f-]{36}\z/i', $data['channelId'] ) ||
			empty( $data['siteSecret'] ) ||
			! preg_match( '/\A[0-9a-f]{64}\z/', $data['siteSecret'] )
		) {
			return new WP_Error( 'invalid_response', __( 'Chkout returned an invalid connection response.', 'chkout' ) );
		}
		delete_transient( $key );
		delete_option( 'chkout_pending_connect_' . $state );

		// One conditional statement commits all credentials against the same live
		// generation. There is no database transaction held during the HTTP call.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Conditional commit must check the live generation atomically.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
				 SELECT incoming.name, incoming.value, 'no' FROM (
				 SELECT %s AS name, %s AS value UNION ALL SELECT %s, %s UNION ALL SELECT %s, %s
				 ) incoming INNER JOIN {$wpdb->options} fence ON fence.option_name = %s AND fence.option_value = %s
				 AND COALESCE((SELECT option_value FROM {$wpdb->options} WHERE option_name = 'chkout_environment'), %s) = %s
				 FOR UPDATE
				 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
				'chkout_channel_id',
				strtolower( $data['channelId'] ),
				'chkout_site_secret',
				$data['siteSecret'],
				'chkout_linked_home_url',
				$home_url,
				'chkout_connection_generation',
				$pending['generation'],
				defined( 'CHKOUT_ENV' ) ? strtolower( (string) CHKOUT_ENV ) : 'production',
				$pending['environment']
			)
		);
		foreach ( array( 'chkout_channel_id', 'chkout_site_secret', 'chkout_linked_home_url', 'alloptions', 'notoptions' ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}
		if ( false === $written || ! hash_equals( self::generation(), $pending['generation'] ) || self::current_environment() !== $pending['environment'] ) {
			return new WP_Error( 'invalid_state', __( 'The Chkout connection expired while connecting. Please try again.', 'chkout' ) );
		}
		delete_option( 'chkout_link_state' );
		delete_transient( 'chkout_link_status_checked' );
		return true;
	}
}
