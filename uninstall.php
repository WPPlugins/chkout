<?php
/**
 * Chkout uninstall entry point.
 *
 * @package Chkout
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-chkout-env.php';
require_once __DIR__ . '/includes/class-chkout-home-url.php';
require_once __DIR__ . '/includes/class-chkout-signature.php';
require_once __DIR__ . '/includes/class-chkout-woocommerce-webhooks.php';
require_once __DIR__ . '/includes/class-chkout-uninstall.php';

Chkout_Uninstall::run();
