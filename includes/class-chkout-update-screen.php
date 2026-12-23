<?php
/**
 * Chkout's native plugin-update receipt.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/** Enhances a successful single-plugin update without replacing the upgrader. */
final class Chkout_Update_Screen {
	/** Register the native completion boundary. */
	public static function init() {
		add_action( 'upgrader_process_complete', array( self::class, 'completed' ), 20, 2 );
	}

	/**
	 * Render only after WordPress has successfully replaced this plugin's files.
	 *
	 * @param WP_Upgrader $upgrader Native upgrader.
	 * @param array       $extra Operation scope.
	 * @return void
	 */
	public static function completed( $upgrader, $extra ) {
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'update' !== $screen->base ||
			! current_user_can( 'update_plugins' ) ||
			! ( $upgrader instanceof Plugin_Upgrader ) ||
			'plugin' !== ( $extra['type'] ?? '' ) || ! empty( $extra['bulk'] ) ||
			empty( $upgrader->result ) || ! is_array( $upgrader->result ) ||
			empty( $upgrader->skin->result ) || ! is_array( $upgrader->skin->result ) ) {
			return;
		}
		$upload = $upgrader->skin instanceof Plugin_Installer_Skin &&
			'upload' === $upgrader->skin->type && 'update-plugin' === $upgrader->skin->overwrite;
		$single = $upgrader->skin instanceof Plugin_Upgrader_Skin && 'update' === ( $extra['action'] ?? '' );
		if ( ! ( $upload || $single ) || plugin_basename( CHKOUT_PLUGIN_FILE ) !== $upgrader->plugin_info() ) {
			return;
		}

		// Read the replaced file: the PHP constants still belong to the old version.
		$plugin = get_plugin_data( CHKOUT_PLUGIN_FILE, false, false );
		wp_enqueue_style( 'chkout-prism', plugins_url( 'assets/prism.generated.css', CHKOUT_PLUGIN_FILE ), array(), Chkout_Assets::version( 'assets/prism.generated.css' ) );
		wp_enqueue_style( 'chkout-update', plugins_url( 'assets/update.css', CHKOUT_PLUGIN_FILE ), array( 'chkout-prism' ), Chkout_Assets::version( 'assets/update.css' ) );
		wp_print_styles( 'chkout-update' );
		// Reuse the appearance bootstrap; there are no connection fields on this page.
		wp_enqueue_script( 'chkout-settings', plugins_url( 'assets/settings.js', CHKOUT_PLUGIN_FILE ), array(), Chkout_Assets::version( 'assets/settings.js' ), true );
		wp_enqueue_script( 'chkout-update', plugins_url( 'assets/update.js', CHKOUT_PLUGIN_FILE ), array( 'jquery', 'common', 'chkout-settings' ), Chkout_Assets::version( 'assets/update.js' ), true );
		?>
		<section class="chkout-update" data-chkout-update aria-labelledby="chkout-update-title">
			<header class="chkout-update-header">
				<span class="chkout-update-wordmark">Chkout<span aria-hidden="true">.</span></span>
				<span class="chkout-update-version"><?php /* translators: %s: Installed plugin version. */ echo esc_html( sprintf( __( 'Version %s', 'chkout' ), $plugin['Version'] ) ); ?></span>
			</header>
			<div class="chkout-update-body">
				<div class="chkout-update-halo" aria-hidden="true">
					<span class="chkout-update-check">
						<svg width="36" height="36" viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M2 7 L5.13 10.12 L12 3.25" pathLength="1" /></svg>
					</span>
				</div>
				<p class="chkout-update-eyebrow" role="status"><?php esc_html_e( 'Update complete', 'chkout' ); ?></p>
				<h2 id="chkout-update-title"><?php esc_html_e( 'Chkout updated successfully', 'chkout' ); ?></h2>
				<p class="chkout-update-description"><?php esc_html_e( 'The latest plugin files are installed. Continue to Chkout to manage your store connection.', 'chkout' ); ?></p>
				<div class="chkout-update-actions">
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'options-general.php?page=chkout' ) ); ?>"><?php esc_html_e( 'Open Chkout', 'chkout' ); ?><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>
					<?php endif; ?>
					<a class="button" href="<?php echo esc_url( self_admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Back to plugins', 'chkout' ); ?></a>
				</div>
			</div>
			<details class="chkout-update-details" hidden>
				<summary><?php esc_html_e( 'Update details', 'chkout' ); ?></summary>
				<div data-chkout-update-log></div>
			</details>
		</section>
		<?php
	}
}
