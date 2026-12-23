<?php
/**
 * Fast mode: whether the storefront loads tag.js as a blocking script.
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

/**
 * The site's fast mode switch, on Settings → Chkout (CHK-4697). An
 * administrator turns it on or off here; the plugin no longer reads Chkout's
 * staff switch (CHK-3243) from Facet.
 */
final class Chkout_Tag_Mode {
	public const OPTION = 'chkout_fast_mode';

	/** The staff switch as the plugin last read it, before CHK-4697. */
	private const STAFF_OPTION = 'chkout_tag_mode';
	/** The WP-Cron event that read it every ten minutes. */
	private const STAFF_HOOK = 'chkout_tag_mode_refresh';
	/** Older reads printed the async loader before the upgrade. */
	private const STAFF_MAX_AGE = HOUR_IN_SECONDS;

	/** Register WordPress hooks. */
	public static function init() {
		add_action( 'init', array( self::class, 'adopt_staff_switch' ) );
	}

	/**
	 * Whether the site's switch is on.
	 *
	 * @return bool
	 */
	public static function is_fast() {
		return '1' === get_option( self::OPTION, '' );
	}

	/**
	 * Store the switch as on (`1`) or off (empty).
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize( $value ) {
		return '1' === $value ? '1' : '';
	}

	/**
	 * Once, on the first request after the upgrade, set the switch to the
	 * loader the site was printing (fast only for this channel's read within
	 * the hour, as before), and stop reading the staff switch. A site whose
	 * refresh had stopped (disconnected, cron off, Facet failing) was printing
	 * async, so it stays off rather than turn blocking on an old read.
	 * Every later request stops at the stored switch.
	 */
	public static function adopt_staff_switch() {
		if ( null !== get_option( self::OPTION, null ) ) {
			return;
		}
		$stored  = get_option( self::STAFF_OPTION );
		$channel = (string) get_option( 'chkout_channel_id', '' );
		$fast    = is_array( $stored ) &&
			( $stored['channel'] ?? null ) === $channel &&
			'fast' === ( $stored['mode'] ?? null ) &&
			is_int( $stored['read_at'] ?? null ) &&
			time() - $stored['read_at'] <= self::STAFF_MAX_AGE;
		add_option( self::OPTION, $fast ? '1' : '' );
		delete_option( self::STAFF_OPTION );
		wp_clear_scheduled_hook( self::STAFF_HOOK );
	}

	/** Render the switch on Settings → Chkout. */
	public static function render_settings_section() {
		?>
		<section class="chkout-setting" aria-labelledby="chkout-fast-mode-title">
			<form class="chkout-switch-form" action="options.php" method="post" autocomplete="off" data-chkout-autosave>
				<?php settings_fields( self::OPTION ); ?>
				<div class="chkout-setting-text">
					<h2 id="chkout-fast-mode-title"><label for="chkout_fast_mode"><?php esc_html_e( 'Fast mode', 'chkout' ); ?></label></h2>
					<p id="chkout-fast-mode-description"><?php esc_html_e( 'Loads Chkout before your pages first appear, so visitors see your experiences straight away, without a flicker. Each page waits for Chkout to load before it shows.', 'chkout' ); ?></p>
				</div>
				<div class="chkout-setting-control">
					<?php // Unchecked, the switch posts nothing; options.php then saves null, stored as off. ?>
					<input class="chkout-switch" id="chkout_fast_mode" type="checkbox" role="switch" name="<?php echo esc_attr( self::OPTION ); ?>" value="1" aria-describedby="chkout-fast-mode-description" <?php checked( self::is_fast() ); ?>>
					<?php submit_button( __( 'Save', 'chkout' ), 'secondary', 'chkout_fast_mode_save', false, array( 'data-chkout-autosave-fallback' => '' ) ); ?>
				</div>
			</form>
		</section>
		<?php
	}
}
