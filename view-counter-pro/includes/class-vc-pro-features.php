<?php
/**
 * View Counter Pro feature gates.
 *
 * @package ViewCounterPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps plans to features and exposes feature-gate checks.
 */
final class VC_Pro_Features {
	/**
	 * Singleton.
	 *
	 * @var VC_Pro_Features|null
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return VC_Pro_Features
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_filter( 'vc_feature_enabled', array( $this, 'filter_free_plugin_feature_gate' ), 10, 2 );
	}

	/**
	 * Check if feature is enabled for current license.
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	public function has_feature( $feature ) {
		$feature = sanitize_key( (string) $feature );
		if ( '' === $feature ) {
			return false;
		}

		$status = VC_Pro_License_Manager::instance()->get_status();
		if ( 'valid' !== (string) ( $status['status'] ?? '' ) ) {
			return false;
		}

		$features = isset( $status['features'] ) && is_array( $status['features'] ) ? $status['features'] : array();
		if ( array_key_exists( $feature, $features ) ) {
			return (bool) $features[ $feature ];
		}

		$plan = sanitize_key( (string) ( $status['plan'] ?? '' ) );
		return $this->is_feature_in_plan( $feature, $plan );
	}

	/**
	 * Check if plan supports a feature.
	 *
	 * @param string $feature Feature key.
	 * @param string $plan Plan key.
	 * @return bool
	 */
	public function is_feature_in_plan( $feature, $plan ) {
		$matrix = $this->get_plan_feature_matrix();
		if ( ! isset( $matrix[ $plan ] ) || ! is_array( $matrix[ $plan ] ) ) {
			return false;
		}
		return in_array( $feature, $matrix[ $plan ], true );
	}

	/**
	 * Get plan -> feature matrix.
	 *
	 * @return array<string,array<int,string>>
	 */
	public function get_plan_feature_matrix() {
		$base = array(
			'advanced_reporting',
			'scheduled_reports',
			'pdf_branding',
			'advanced_imports',
			'advanced_exports',
			'background_imports',
			'wp_cli_tools',
			'webhooks',
			'reporting_api',
			'author_reporting',
			'taxonomy_breakdowns',
			'annotations',
			'email_alerts',
		);

		return apply_filters(
			'vc_pro_plan_feature_matrix',
			array(
				'single' => $base,
				'multi'  => array_merge( $base, array( 'priority_support' ) ),
				'agency' => array_merge(
					$base,
					array(
						'priority_support',
						'white_label_reports',
						'multisite_rollup',
						'client_brand_presets',
					)
				),
			)
		);
	}

	/**
	 * Bridge filter so the free plugin can ask for premium features.
	 *
	 * @param bool   $enabled Existing state.
	 * @param string $feature Feature key.
	 * @return bool
	 */
	public function filter_free_plugin_feature_gate( $enabled, $feature ) {
		return (bool) $enabled || $this->has_feature( $feature );
	}
}
