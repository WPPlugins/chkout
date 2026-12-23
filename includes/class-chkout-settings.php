<?php
/**
 * Chkout settings page.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders plugin settings.
 */
final class Chkout_Settings {
	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_post_chkout_disconnect', array( self::class, 'disconnect' ) );
	}

	/**
	 * Load appearance and connection controls only on the Chkout settings screen.
	 *
	 * @param string $hook_suffix Current admin screen.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( 'settings_page_chkout' !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'chkout-prism', plugins_url( 'assets/prism.generated.css', CHKOUT_PLUGIN_FILE ), array(), Chkout_Assets::version( 'assets/prism.generated.css' ) );
		wp_enqueue_style( 'chkout-settings', plugins_url( 'assets/settings.css', CHKOUT_PLUGIN_FILE ), array( 'chkout-prism' ), Chkout_Assets::version( 'assets/settings.css' ) );
		wp_enqueue_script( 'chkout-settings', plugins_url( 'assets/settings.js', CHKOUT_PLUGIN_FILE ), array(), Chkout_Assets::version( 'assets/settings.js' ), false );
	}

	/** Explicitly disconnect before allowing a manual channel change. */
	public static function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to disconnect this site.', 'chkout' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'chkout_disconnect' );
		Chkout_Uninstall::disconnect_current_site();
		wp_safe_redirect( admin_url( 'options-general.php?page=chkout' ) );
		exit;
	}

	/**
	 * Whether credentials or ownership metadata still belong to a Core link.
	 * A connection generation alone also exists after an explicit disconnect.
	 *
	 * @return bool
	 */
	private static function has_link_metadata() {
		return '' !== (string) get_option( 'chkout_site_secret', '' ) ||
			'' !== (string) get_option( 'chkout_linked_home_url', '' ) ||
			'' !== (string) get_option( 'chkout_link_state', '' );
	}

	/** Production sites expose environment controls only with a developer opt-in. */
	private static function can_switch_environment() {
		return 'production' !== Chkout_Env::environment() ||
			( defined( 'CHKOUT_ALLOW_ENVIRONMENT_SWITCHING' ) && true === CHKOUT_ALLOW_ENVIRONMENT_SWITCHING );
	}

	/**
	 * Add Settings → Chkout.
	 *
	 * @return void
	 */
	public static function add_page() {
		add_options_page(
			esc_html__( 'Chkout', 'chkout' ),
			esc_html__( 'Chkout', 'chkout' ),
			'manage_options',
			'chkout',
			array( self::class, 'render_page' )
		);
	}

	/**
	 * Register settings and fields.
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			'chkout_environment',
			'chkout_environment',
			array(
				'sanitize_callback' => array( self::class, 'sanitize_environment' ),
				'type'              => 'string',
			)
		);
		register_setting(
			'chkout',
			'chkout_channel_id',
			array(
				'default'           => '',
				'sanitize_callback' => array( self::class, 'sanitize_channel_id' ),
				'type'              => 'string',
			)
		);

		register_setting(
			Chkout_Tag_Mode::OPTION,
			Chkout_Tag_Mode::OPTION,
			array(
				'sanitize_callback' => array( Chkout_Tag_Mode::class, 'sanitize' ),
				'type'              => 'string',
			)
		);
		register_setting(
			'chkout',
			Chkout_Landing_Pages::MODULES_DOMAIN_OPTION,
			array(
				'default'           => '',
				'sanitize_callback' => array( Chkout_Landing_Pages::class, 'sanitize_modules_domain' ),
				'type'              => 'string',
			)
		);

		add_settings_section(
			'chkout_advanced',
			esc_html__( 'Advanced', 'chkout' ),
			'__return_empty_string',
			'chkout'
		);
		add_settings_field(
			'chkout_channel_id',
			esc_html__( 'Channel ID', 'chkout' ),
			array( self::class, 'render_channel_id' ),
			'chkout',
			'chkout_advanced'
		);
		add_settings_field(
			Chkout_Landing_Pages::MODULES_DOMAIN_OPTION,
			esc_html__( 'Landing page modules', 'chkout' ),
			array( self::class, 'render_modules_domain' ),
			'chkout',
			'chkout_advanced'
		);
	}

	/**
	 * Validate the selection and disconnect before changing service origins.
	 *
	 * @param mixed $value Submitted environment.
	 * @return string
	 */
	public static function sanitize_environment( $value ) {
		$current = Chkout_Env::environment();
		if ( ! self::can_switch_environment() ) {
			if ( $value !== $current ) {
				add_settings_error( 'chkout_environment', 'environment_switching_disabled', __( 'Environment changes are disabled on production sites.', 'chkout' ) );
			}
			return $current;
		}
		if ( 'local' === $current && 'local' === $value ) {
			return $current;
		}
		if ( ! in_array( $value, array( 'dev', 'staging', 'production' ), true ) ) {
			add_settings_error( 'chkout_environment', 'invalid_environment', __( 'Choose Production, Staging or Dev.', 'chkout' ) );
			return $current;
		}
		if ( $value !== $current ) {
			Chkout_Uninstall::disconnect_current_site();
		}
		return $value;
	}

	/**
	 * Validate and normalise a channel UUID.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_channel_id( $value ) {
		$value   = strtolower( trim( (string) $value ) );
		$current = (string) get_option( 'chkout_channel_id', '' );
		if ( $value !== $current && self::has_link_metadata() ) {
			add_settings_error(
				'chkout_channel_id',
				'chkout_channel_id_linked',
				esc_html__( 'Disconnect this site before changing its channel ID.', 'chkout' )
			);
			return $current;
		}
		if ( '' === $value ) {
			return '';
		}

		if ( 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value ) ) {
			return $value;
		}

		add_settings_error(
			'chkout_channel_id',
			'chkout_channel_id_invalid',
			esc_html__( 'Enter a valid Chkout channel ID.', 'chkout' )
		);

		return (string) get_option( 'chkout_channel_id', '' );
	}

	/**
	 * Render the manual channel field.
	 *
	 * @return void
	 */
	public static function render_channel_id() {
		$value = (string) get_option( 'chkout_channel_id', '' );
		?>
		<input class="regular-text" id="chkout_channel_id" name="chkout_channel_id" type="text" value="<?php echo esc_attr( $value ); ?>" autocomplete="off" <?php disabled( self::has_link_metadata() ); ?>>
		<p class="description"><?php esc_html_e( 'Only use this if Chkout support asked you to.', 'chkout' ); ?></p>
		<?php if ( self::has_link_metadata() ) : ?>
			<p class="description"><?php esc_html_e( 'Disconnect this site below before changing its channel ID. This clears the saved connection; connect again to resume order sync.', 'chkout' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the page-modules confirmation: the merchant's word that this
	 * domain serves only this WordPress site.
	 *
	 * @return void
	 */
	public static function render_modules_domain() {
		$name = Chkout_Landing_Pages::MODULES_DOMAIN_OPTION;
		?>
		<label for="<?php echo esc_attr( $name ); ?>">
			<input id="<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" type="checkbox" value="<?php echo esc_attr( (string) Chkout_Home_Url::normalise( home_url() ) ); ?>" <?php checked( Chkout_Landing_Pages::modules_domain_confirmed() ); ?>>
			<?php
			/* translators: %s: this site's host name. */
			printf( esc_html__( 'Nothing but this WordPress site is served on %s', 'chkout' ), '<code>' . esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</code>' );
			?>
		</label>
		<p class="description"><?php esc_html_e( 'Lets Chkout landing pages run their interactive modules here. Modules share this address\'s browser storage, so leave this off if another site or application runs on the same domain.', 'chkout' ); ?></p>
		<?php
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connected  = Chkout_Link_Status::is_active() &&
			'' !== (string) get_option( 'chkout_site_secret', '' ) &&
			'' !== (string) get_option( 'chkout_linked_home_url', '' );
		$studio_url = Chkout_Env::studio_url() . '/' . rawurlencode( (string) get_option( 'chkout_channel_id', '' ) ) . '/apps';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only suggestion; approval uses the nonce-protected connect action.
		$requested_channel = isset( $_GET['channel_id'] ) ? Chkout_Connect::channel_hint() : '';
		$approval_url      = wp_nonce_url( add_query_arg( 'channel_id', $requested_channel, admin_url( 'admin-post.php?action=chkout_connect' ) ), 'chkout_connect' );
		$steps             = array(
			array(
				'title'       => __( 'Install the Chkout plugin', 'chkout' ),
				'description' => __( 'The plugin is installed and active on your WordPress site.', 'chkout' ),
				'status'      => 'complete',
			),
			array(
				'title'       => __( 'Connect your store to Chkout', 'chkout' ),
				'description' => $connected ? __( 'Your store is linked to your Chkout channel.', 'chkout' ) : __( 'Sign in to Chkout, choose your organisation, workspace and channel, then approve the connection. You’ll return here when it’s ready.', 'chkout' ),
				'status'      => $connected ? 'complete' : 'current',
			),
			array(
				'title'       => __( 'Add the storefront tag', 'chkout' ),
				'description' => __( 'Chkout adds the tag automatically after you connect. No theme edits or code to paste.', 'chkout' ),
				'status'      => $connected ? 'complete' : 'upcoming',
			),
			array(
				'title'       => __( 'You’re connected', 'chkout' ),
				'description' => class_exists( 'WooCommerce' ) ? __( 'Open Chkout to review your WooCommerce connection and sync progress.', 'chkout' ) : __( 'Open Chkout to review your WordPress connection.', 'chkout' ),
				'status'      => $connected ? 'complete' : 'upcoming',
			),
		);
		?>
		<div class="wrap chkout-settings">
			<div class="chkout-connection-panel">
				<div class="chkout-brand-row">
					<span class="chkout-wordmark">Chkout<span aria-hidden="true">.</span></span>
					<div class="chkout-brand-meta">
						<span class="chkout-settings-version"><?php /* translators: %s: Installed plugin version. */ echo esc_html( sprintf( __( 'Version %s', 'chkout' ), CHKOUT_PLUGIN_VERSION ) ); ?></span>
						<div class="chkout-brand-actions">
							<span class="chkout-platform"><?php echo class_exists( 'WooCommerce' ) ? esc_html__( 'WooCommerce', 'chkout' ) : esc_html__( 'WordPress', 'chkout' ); ?></span>
							<div class="chkout-appearance">
								<label for="chkout_appearance"><?php esc_html_e( 'Appearance', 'chkout' ); ?></label>
								<select id="chkout_appearance" disabled>
									<option value="light"><?php esc_html_e( 'Light', 'chkout' ); ?></option>
									<option value="dark"><?php esc_html_e( 'Dark', 'chkout' ); ?></option>
									<option value="system" selected><?php esc_html_e( 'System', 'chkout' ); ?></option>
								</select>
							</div>
						</div>
					</div>
				</div>
				<h1><?php echo class_exists( 'WooCommerce' ) ? esc_html__( 'Connect WooCommerce Store', 'chkout' ) : esc_html__( 'Connect WordPress Site', 'chkout' ); ?></h1>
				<?php settings_errors( 'chkout_environment' ); ?>
				<?php if ( '' !== $requested_channel && ( ! $connected || get_option( 'chkout_channel_id', '' ) !== $requested_channel ) ) : ?>
					<div class="chkout-connection-request">
						<p><?php esc_html_e( 'Continue to Chkout to approve the channel selected in Studio. Your saved connection will change only after you approve.', 'chkout' ); ?></p>
						<p><span><?php esc_html_e( 'Channel ID', 'chkout' ); ?>:</span> <code><?php echo esc_html( $requested_channel ); ?></code></p>
						<a class="button button-primary" data-chkout-approve-channel href="<?php echo esc_url( $approval_url ); ?>"><?php esc_html_e( 'Continue to Chkout', 'chkout' ); ?></a>
					</div>
				<?php endif; ?>
				<div class="chkout-tutorial">
					<a class="chkout-guide-link" href="#chkout-setup-steps"><span class="dashicons dashicons-controls-play" aria-hidden="true"></span><?php esc_html_e( 'View setup guide', 'chkout' ); ?></a>
				</div>
				<ol id="chkout-setup-steps" class="chkout-steps" aria-label="<?php esc_attr_e( 'Connection setup', 'chkout' ); ?>">
					<?php foreach ( $steps as $index => $step ) : ?>
						<li data-status="<?php echo esc_attr( $step['status'] ); ?>" aria-current="<?php echo 'current' === $step['status'] ? 'step' : 'false'; ?>">
							<span class="chkout-step-marker" aria-hidden="true">
								<?php if ( 'complete' === $step['status'] ) : ?>
									<span class="dashicons dashicons-yes"></span>
								<?php else : ?>
									<?php echo esc_html( (string) ( $index + 1 ) ); ?>
								<?php endif; ?>
							</span>
							<div class="chkout-step-content">
								<h2><?php echo esc_html( $step['title'] ); ?></h2>
								<p><?php echo esc_html( $step['description'] ); ?></p>
								<?php if ( 1 === $index && self::can_switch_environment() ) : ?>
									<details class="chkout-developer-settings">
										<summary><?php esc_html_e( 'Developer settings', 'chkout' ); ?></summary>
										<form id="chkout-environment-form" action="options.php" method="post">
											<?php settings_fields( 'chkout_environment' ); ?>
											<label for="chkout_environment"><?php esc_html_e( 'Environment', 'chkout' ); ?></label>
											<select id="chkout_environment" name="chkout_environment">
												<?php if ( 'local' === Chkout_Env::environment() ) : ?>
													<option value="local" selected><?php esc_html_e( 'Local (configured)', 'chkout' ); ?></option>
												<?php endif; ?>
												<?php
												foreach (
													array(
														'production' => __( 'Production', 'chkout' ),
														'staging'    => __( 'Staging', 'chkout' ),
														'dev'        => __( 'Dev', 'chkout' ),
													) as $value => $label
												) :
													?>
													<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Chkout_Env::environment(), $value ); ?>><?php echo esc_html( $label ); ?></option>
												<?php endforeach; ?>
											</select>
											<p class="description"><?php esc_html_e( 'Changing environment clears this site’s saved connection. Save the environment, then connect again. If the previous service is unreachable, disconnect its site entry in Studio separately.', 'chkout' ); ?></p>
										</form>
									</details>
								<?php endif; ?>
							</div>
							<?php if ( 1 === $index ) : ?>
								<div class="chkout-step-actions">
									<?php
									if ( self::can_switch_environment() ) {
										submit_button( __( 'Save environment', 'chkout' ), 'secondary', 'save_environment', false, array( 'form' => 'chkout-environment-form' ) );
									}
									?>
									<?php if ( ! $connected ) : ?>
										<a class="button button-primary" data-chkout-connect href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=chkout_connect' ), 'chkout_connect' ) ); ?>"><?php esc_html_e( 'Connect to Chkout', 'chkout' ); ?><span class="dashicons dashicons-external" aria-hidden="true"></span></a>
									<?php endif; ?>
								</div>
							<?php elseif ( 3 === $index && $connected ) : ?>
								<div class="chkout-step-actions"><a class="button button-primary" href="<?php echo esc_url( $studio_url ); ?>"><?php esc_html_e( 'Open Chkout', 'chkout' ); ?><span class="dashicons dashicons-external" aria-hidden="true"></span></a></div>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
				<?php
				if ( '' !== (string) get_option( 'chkout_channel_id', '' ) ) {
					Chkout_Tag_Mode::render_settings_section();
				}
				if ( $connected ) {
					Chkout_Content::render_settings_section();
				}
				?>
				<details class="chkout-advanced" <?php echo get_settings_errors( 'chkout_channel_id' ) ? 'open' : ''; ?>>
					<summary><?php esc_html_e( 'Advanced settings', 'chkout' ); ?></summary>
					<form id="chkout-channel-form" action="options.php" method="post">
						<?php
						settings_errors( 'chkout_channel_id' );
						settings_fields( 'chkout' );
						do_settings_sections( 'chkout' );
						?>
					</form>
					<?php if ( self::has_link_metadata() ) : ?>
						<form id="chkout-disconnect-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
							<input type="hidden" name="action" value="chkout_disconnect">
							<?php
							wp_nonce_field( 'chkout_disconnect' );
							?>
						</form>
					<?php endif; ?>
					<div class="chkout-advanced-actions">
						<?php
						submit_button( __( 'Save Changes', 'chkout' ), 'primary', 'submit', false, array( 'form' => 'chkout-channel-form' ) );
						if ( self::has_link_metadata() ) {
							submit_button( __( 'Disconnect this site', 'chkout' ), 'secondary', 'disconnect', false, array( 'form' => 'chkout-disconnect-form' ) );
						}
						?>
					</div>
				</details>
			</div>
		</div>
		<?php
	}
}
