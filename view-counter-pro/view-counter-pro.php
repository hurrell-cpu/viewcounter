<?php
/**
 * Plugin Name: View Counter Pro
 * Description: Pro add-on for View Counter with licensing, feature gating, and premium reporting automation.
 * Version: 0.1.0
 * Author: Hurrell CPU
 * Text Domain: view-counter-pro
 *
 * @package ViewCounterPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VC_PRO_VERSION', '0.1.0' );
define( 'VC_PRO_FILE', __FILE__ );
define( 'VC_PRO_PATH', plugin_dir_path( __FILE__ ) );
define( 'VC_PRO_URL', plugin_dir_url( __FILE__ ) );

require_once VC_PRO_PATH . 'includes/class-vc-pro-license-manager.php';
require_once VC_PRO_PATH . 'includes/class-vc-pro-features.php';
require_once VC_PRO_PATH . 'includes/class-vc-pro-plugin.php';

VC_Pro_Plugin::instance();

if ( ! function_exists( 'vc_pro_has_feature' ) ) {
	/**
	 * Check whether a Pro feature is enabled for the current license.
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	function vc_pro_has_feature( $feature ) {
		return VC_Pro_Features::instance()->has_feature( $feature );
	}
}
