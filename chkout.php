<?php
/**
 * Plugin Name: Chkout
 * Description: Connect your WordPress or WooCommerce site to Chkout to understand visitor behaviour, run A/B tests and personalise experiences to help turn more visitors into customers.
 * Version: 0.7.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Chkout
 * Author URI: https://chkout.ai/
 * License: GPLv2 or later
 * Text Domain: chkout
 *
 * @package Chkout
 */

defined( 'ABSPATH' ) || exit;

define( 'CHKOUT_PLUGIN_VERSION', '0.7.1' );
define( 'CHKOUT_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-chkout-snippet.php';
require_once __DIR__ . '/includes/class-chkout-env.php';
require_once __DIR__ . '/includes/class-chkout-home-url.php';
require_once __DIR__ . '/includes/class-chkout-signature.php';
require_once __DIR__ . '/includes/class-chkout-link-status.php';
require_once __DIR__ . '/includes/class-chkout-page-modules.php';
require_once __DIR__ . '/includes/class-chkout-landing-page-html.php';
require_once __DIR__ . '/includes/class-chkout-landing-pages.php';
require_once __DIR__ . '/includes/class-chkout-woocommerce-webhooks.php';
require_once __DIR__ . '/includes/class-chkout-content.php';
require_once __DIR__ . '/includes/class-chkout-assets.php';
require_once __DIR__ . '/includes/class-chkout-settings.php';
require_once __DIR__ . '/includes/class-chkout-update-screen.php';
require_once __DIR__ . '/includes/class-chkout-connect.php';
require_once __DIR__ . '/includes/class-chkout-page-context.php';
require_once __DIR__ . '/includes/class-chkout-tag-mode.php';
require_once __DIR__ . '/includes/class-chkout-tag.php';
require_once __DIR__ . '/includes/class-chkout-optimisers.php';
require_once __DIR__ . '/includes/class-chkout-woocommerce-context.php';
require_once __DIR__ . '/includes/class-chkout-review-structured-data.php';
require_once __DIR__ . '/includes/class-chkout-order-attribution.php';
require_once __DIR__ . '/includes/class-chkout-uninstall.php';

Chkout_Settings::init();
Chkout_Update_Screen::init();
Chkout_Connect::init();
Chkout_Link_Status::init();
Chkout_Landing_Pages::init();
Chkout_WooCommerce_Webhooks::init();
Chkout_Content::init();
Chkout_Tag_Mode::init();
Chkout_Tag::init();
Chkout_Optimisers::init();
Chkout_WooCommerce_Context::init();
Chkout_Review_Structured_Data::init();
Chkout_Order_Attribution::init();
add_action( 'before_woocommerce_init', array( Chkout_Order_Attribution::class, 'declare_hpos_compatibility' ) );

register_deactivation_hook( CHKOUT_PLUGIN_FILE, array( Chkout_WooCommerce_Webhooks::class, 'deactivate' ) );
