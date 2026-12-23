<?php
/**
 * Storefront tag output.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the Chkout tag early in the storefront head.
 */
final class Chkout_Tag {
	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_head', array( self::class, 'print_tag' ), 1 );
	}

	/**
	 * Print the tag when this is a public storefront response.
	 *
	 * @return void
	 */
	public static function print_tag() {
		if ( ! Chkout_Link_Status::is_active() || self::is_blocked_request() ) {
			return;
		}

		$channel_id = (string) get_option( 'chkout_channel_id', '' );
		$snippet    = Chkout_Snippet::render( $channel_id, Chkout_Env::cdn_host(), Chkout_Tag_Mode::is_fast() );
		if ( empty( $snippet ) ) {
			return;
		}

		printf(
			"<meta name=\"chkout:plugin\" content=\"%s\">\n",
			esc_attr( CHKOUT_PLUGIN_VERSION )
		);
		printf(
			"<meta name=\"chkout:page-type\" content=\"%s\">\n",
			esc_attr( Chkout_Page_Context::page_type() )
		);

		$product_id = Chkout_Page_Context::product_source_ref();
		if ( $product_id > 0 ) {
			printf(
				"<meta name=\"chkout:product-source-ref\" content=\"%s\" data-source-system=\"woocommerce\">\n",
				esc_attr( (string) $product_id )
			);
		}

		// The link is generated from the canonical snippet with a validated host.
		echo $snippet['preconnect'] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		wp_print_inline_script_tag( $snippet['script'], self::script_attributes() );

		if ( is_user_logged_in() ) {
			$user_id = wp_json_encode( (string) get_current_user_id() );
			$command = "window.chkout=window.chkout||{q:[],push:function(a){this.q.push(a)}};window.chkout.push(['setUid',{$user_id}]);";
			wp_print_inline_script_tag( $command, self::script_attributes() );
		}
	}

	/**
	 * Attributes that keep performance plugins from rewriting the tag.
	 *
	 * @return array<string, string>
	 */
	private static function script_attributes() {
		return array(
			'data-cfasync'     => 'false',
			'data-no-defer'    => '1',
			'data-no-optimize' => '1',
		);
	}

	/**
	 * Whether this request must never contain the storefront tag.
	 *
	 * @return bool
	 */
	private static function is_blocked_request() {
		return is_admin() ||
			is_feed() ||
			wp_doing_ajax() ||
			( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
			is_embed() ||
			( function_exists( 'amp_is_request' ) && amp_is_request() );
	}
}
