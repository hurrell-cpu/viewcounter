<?php
/**
 * View Counter Pro License Manager.
 *
 * @package ViewCounterPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles license key storage, remote validation, caching, and grace period logic.
 */
final class VC_Pro_License_Manager {
	const OPTION_KEY       = 'vc_pro_license';
	const CRON_HOOK        = 'vc_pro_license_refresh';
	const CACHE_TTL        = 12 * HOUR_IN_SECONDS;
	const GRACE_PERIOD_TTL = 7 * DAY_IN_SECONDS;
	const DEFAULT_API_URL  = 'https://licenses.example.com/wp-json/view-counter-license/v1';

	/**
	 * Singleton.
	 *
	 * @var VC_Pro_License_Manager|null
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return VC_Pro_License_Manager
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
		add_action( self::CRON_HOOK, array( $this, 'refresh_license_via_cron' ) );
	}

	/**
	 * Get license storage payload.
	 *
	 * @return array
	 */
	public function get_license_data() {
		$data = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$defaults = array(
			'license_key'   => '',
			'license_email' => '',
			'site_token'    => wp_generate_uuid4(),
			'status'        => 'inactive',
			'plan'          => '',
			'expires_at'    => '',
			'site_limit'    => 0,
			'features'      => array(),
			'last_verified' => 0,
			'grace_until'   => 0,
			'message'       => '',
			'last_error'    => '',
		);

		$data             = wp_parse_args( $data, $defaults );
		$data['features'] = is_array( $data['features'] ) ? $data['features'] : array();

		return $data;
	}

	/**
	 * Persist license data.
	 *
	 * @param array $data License payload.
	 * @return void
	 */
	public function save_license_data( $data ) {
		$current = $this->get_license_data();
		$data    = is_array( $data ) ? $data : array();
		$merged  = array_merge( $current, $data );
		if ( ! isset( $merged['site_token'] ) || '' === (string) $merged['site_token'] ) {
			$merged['site_token'] = wp_generate_uuid4();
		}
		if ( ! is_array( $merged['features'] ) ) {
			$merged['features'] = array();
		}
		update_option( self::OPTION_KEY, $merged, false );
	}

	/**
	 * Update basic credentials before validation.
	 *
	 * @param string $license_key License key.
	 * @param string $license_email License email.
	 * @return void
	 */
	public function set_credentials( $license_key, $license_email = '' ) {
		$this->save_license_data(
			array(
				'license_key'   => preg_replace( '/[^A-Za-z0-9\-\_]/', '', strtoupper( trim( (string) $license_key ) ) ),
				'license_email' => sanitize_email( (string) $license_email ),
			)
		);
	}

	/**
	 * Get remote license API base URL.
	 *
	 * @return string
	 */
	public function get_api_base_url() {
		$url = (string) apply_filters( 'vc_pro_license_api_base_url', self::DEFAULT_API_URL );
		return untrailingslashit( esc_url_raw( $url ) );
	}

	/**
	 * Whether cached status can be used without remote refresh.
	 *
	 * @param array $data License data.
	 * @return bool
	 */
	public function is_cache_fresh( $data ) {
		$last_verified = isset( $data['last_verified'] ) ? (int) $data['last_verified'] : 0;
		return $last_verified > 0 && ( time() - $last_verified ) < self::CACHE_TTL;
	}

	/**
	 * Get effective license status (cached/validated).
	 *
	 * @param bool $force_refresh Force remote validation.
	 * @return array
	 */
	public function get_status( $force_refresh = false ) {
		$data = $this->get_license_data();
		if ( empty( $data['license_key'] ) ) {
			return $data;
		}

		if ( ! $force_refresh && $this->is_cache_fresh( $data ) ) {
			return $data;
		}

		$refreshed = $this->validate_remote( 'check' );
		return is_array( $refreshed ) ? $refreshed : $this->get_license_data();
	}

	/**
	 * Activate license remotely.
	 *
	 * @return array
	 */
	public function activate() {
		return $this->validate_remote( 'activate' );
	}

	/**
	 * Deactivate license remotely and locally.
	 *
	 * @return array
	 */
	public function deactivate() {
		$data = $this->validate_remote( 'deactivate' );
		$this->save_license_data(
			array(
				'status'        => 'inactive',
				'plan'          => '',
				'expires_at'    => '',
				'site_limit'    => 0,
				'features'      => array(),
				'last_verified' => time(),
				'grace_until'   => 0,
				'message'       => __( 'License deactivated.', 'view-counter-pro' ),
			)
		);

		return is_array( $data ) ? array_merge( $this->get_license_data(), $data ) : $this->get_license_data();
	}

	/**
	 * Cron callback to refresh license cache.
	 *
	 * @return void
	 */
	public function refresh_license_via_cron() {
		$data = $this->get_license_data();
		if ( empty( $data['license_key'] ) ) {
			return;
		}
		$this->validate_remote( 'check' );
	}

	/**
	 * Schedule/maintain cron event.
	 *
	 * @return void
	 */
	public function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule cron.
	 *
	 * @return void
	 */
	public function clear_cron() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Validate via remote API.
	 *
	 * @param string $action activate|deactivate|check.
	 * @return array
	 */
	private function validate_remote( $action ) {
		$action = sanitize_key( (string) $action );
		if ( ! in_array( $action, array( 'activate', 'deactivate', 'check' ), true ) ) {
			return $this->get_license_data();
		}

		$data = $this->get_license_data();
		if ( empty( $data['license_key'] ) ) {
			return $data;
		}

		$endpoint = $this->get_api_base_url() . '/license/' . $action;
		$payload  = array(
			'license_key'    => (string) $data['license_key'],
			'license_email'  => (string) $data['license_email'],
			'site_url'       => home_url(),
			'site_token'     => (string) $data['site_token'],
			'plugin_version' => VC_PRO_VERSION,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept' => 'application/json',
				),
				'body'    => $payload,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->handle_remote_error( $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$json = json_decode( (string) $raw, true );

		if ( $code < 200 || $code >= 300 || ! is_array( $json ) ) {
			return $this->handle_remote_error( sprintf( 'License server error (%d).', $code ) );
		}

		$normalized = $this->normalize_remote_status( $json, $data );
		$this->save_license_data( $normalized );
		return $this->get_license_data();
	}

	/**
	 * Normalize remote response.
	 *
	 * @param array $json Raw response.
	 * @param array $current Current cached data.
	 * @return array
	 */
	private function normalize_remote_status( $json, $current ) {
		$status   = sanitize_key( (string) ( $json['status'] ?? 'invalid' ) );
		$plan     = sanitize_key( (string) ( $json['plan'] ?? '' ) );
		$features = array();
		if ( isset( $json['features'] ) && is_array( $json['features'] ) ) {
			foreach ( $json['features'] as $feature => $enabled ) {
				$features[ sanitize_key( (string) $feature ) ] = (bool) $enabled;
			}
		}

		return array(
			'status'        => $status,
			'plan'          => $plan,
			'expires_at'    => sanitize_text_field( (string) ( $json['expires_at'] ?? '' ) ),
			'site_limit'    => isset( $json['site_limit'] ) ? (int) $json['site_limit'] : 0,
			'features'      => $features,
			'last_verified' => time(),
			'grace_until'   => ( 'valid' === $status ) ? ( time() + self::GRACE_PERIOD_TTL ) : 0,
			'message'       => sanitize_text_field( (string) ( $json['message'] ?? '' ) ),
			'last_error'    => '',
			'license_key'   => (string) ( $current['license_key'] ?? '' ),
			'license_email' => (string) ( $current['license_email'] ?? '' ),
			'site_token'    => (string) ( $current['site_token'] ?? '' ),
		);
	}

	/**
	 * Handle remote validation failure with grace period.
	 *
	 * @param string $message Error message.
	 * @return array
	 */
	private function handle_remote_error( $message ) {
		$data = $this->get_license_data();
		$now  = time();

		// Honor grace period if license was previously valid.
		if ( 'valid' === (string) $data['status'] && (int) $data['grace_until'] > $now ) {
			$this->save_license_data(
				array(
					'last_error' => sanitize_text_field( (string) $message ),
					'message'    => __( 'License server temporarily unavailable. Using cached valid status.', 'view-counter-pro' ),
				)
			);
			return $this->get_license_data();
		}

		$this->save_license_data(
			array(
				'status'        => 'error',
				'last_verified' => $now,
				'last_error'    => sanitize_text_field( (string) $message ),
				'message'       => sanitize_text_field( (string) $message ),
			)
		);

		return $this->get_license_data();
	}
}
