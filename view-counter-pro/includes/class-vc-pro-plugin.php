<?php
/**
 * View Counter Pro plugin controller.
 *
 * @package ViewCounterPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the Pro add-on into WordPress admin and lifecycle hooks.
 */
final class VC_Pro_Plugin {
	/**
	 * Singleton.
	 *
	 * @var VC_Pro_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton.
	 *
	 * @return VC_Pro_Plugin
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
		add_action( 'plugins_loaded', array( $this, 'bootstrap' ) );
		register_activation_hook( VC_PRO_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( VC_PRO_FILE, array( __CLASS__, 'deactivate' ) );
	}

	/**
	 * Activation.
	 *
	 * @return void
	 */
	public static function activate() {
		VC_Pro_License_Manager::instance()->ensure_cron_scheduled();
	}

	/**
	 * Deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		VC_Pro_License_Manager::instance()->clear_cron();
	}

	/**
	 * Bootstrap hooks.
	 *
	 * @return void
	 */
	public function bootstrap() {
		load_plugin_textdomain( 'view-counter-pro', false, dirname( plugin_basename( VC_PRO_FILE ) ) . '/languages' );

		add_action( 'admin_menu', array( $this, 'admin_menu' ), 50 );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'admin_post_vc_pro_save_license', array( $this, 'handle_save_license' ) );
		add_action( 'admin_post_vc_pro_activate_license', array( $this, 'handle_activate_license' ) );
		add_action( 'admin_post_vc_pro_deactivate_license', array( $this, 'handle_deactivate_license' ) );
		add_action( 'admin_post_vc_pro_refresh_license', array( $this, 'handle_refresh_license' ) );

		VC_Pro_License_Manager::instance()->ensure_cron_scheduled();
	}

	/**
	 * Add license/settings submenu under View Counter.
	 *
	 * @return void
	 */
	public function admin_menu() {
		add_submenu_page(
			'view-counter',
			__( 'View Counter Pro License', 'view-counter-pro' ),
			__( 'Pro License', 'view-counter-pro' ),
			'manage_options',
			'view-counter-pro-license',
			array( $this, 'render_license_page' )
		);
	}

	/**
	 * Render admin notices.
	 *
	 * @return void
	 */
	public function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query args.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'view-counter-pro-license' !== $page ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query args.
		if ( isset( $_GET['vc_pro_notice'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query args.
			$type = isset( $_GET['vc_pro_notice_type'] ) ? sanitize_key( wp_unslash( $_GET['vc_pro_notice_type'] ) ) : 'info';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only query args.
			$msg = sanitize_text_field( wp_unslash( $_GET['vc_pro_notice'] ) );
			echo '<div class="notice notice-' . esc_attr( in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info' ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	/**
	 * Render license page.
	 *
	 * @return void
	 */
	public function render_license_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$license  = VC_Pro_License_Manager::instance()->get_status();
		$features = VC_Pro_Features::instance()->get_plan_feature_matrix();
		$free_ok  = class_exists( 'VC_View_Counter' );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'View Counter Pro License', 'view-counter-pro' ); ?></h1>
			<p><?php echo esc_html__( 'Activate your Pro license to unlock premium features and updates.', 'view-counter-pro' ); ?></p>

			<?php if ( ! $free_ok ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html__( 'View Counter (free) is not active. Activate the free plugin first, then activate Pro.', 'view-counter-pro' ); ?></p></div>
			<?php endif; ?>

			<div style="display:grid;grid-template-columns:2fr 1fr;gap:16px;align-items:start;">
				<div style="background:#fff;border:1px solid #dcdcde;padding:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'License', 'view-counter-pro' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="vc_pro_save_license" />
						<?php wp_nonce_field( 'vc_pro_save_license', 'vc_pro_license_nonce' ); ?>
						<table class="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row"><label for="vc-pro-license-key"><?php echo esc_html__( 'License Key', 'view-counter-pro' ); ?></label></th>
									<td><input id="vc-pro-license-key" type="text" name="license_key" class="regular-text code" value="<?php echo esc_attr( (string) ( $license['license_key'] ?? '' ) ); ?>" autocomplete="off" /></td>
								</tr>
								<tr>
									<th scope="row"><label for="vc-pro-license-email"><?php echo esc_html__( 'License Email', 'view-counter-pro' ); ?></label></th>
									<td><input id="vc-pro-license-email" type="email" name="license_email" class="regular-text" value="<?php echo esc_attr( (string) ( $license['license_email'] ?? '' ) ); ?>" autocomplete="email" /></td>
								</tr>
							</tbody>
						</table>
						<?php submit_button( __( 'Save License Details', 'view-counter-pro' ) ); ?>
					</form>

					<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="vc_pro_activate_license" />
							<?php wp_nonce_field( 'vc_pro_activate_license', 'vc_pro_license_nonce' ); ?>
							<?php submit_button( __( 'Activate License', 'view-counter-pro' ), 'primary', 'submit', false ); ?>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="vc_pro_refresh_license" />
							<?php wp_nonce_field( 'vc_pro_refresh_license', 'vc_pro_license_nonce' ); ?>
							<?php submit_button( __( 'Refresh Status', 'view-counter-pro' ), 'secondary', 'submit', false ); ?>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="vc_pro_deactivate_license" />
							<?php wp_nonce_field( 'vc_pro_deactivate_license', 'vc_pro_license_nonce' ); ?>
							<?php submit_button( __( 'Deactivate License', 'view-counter-pro' ), 'delete', 'submit', false ); ?>
						</form>
					</div>
				</div>

				<div style="background:#fff;border:1px solid #dcdcde;padding:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Current Status', 'view-counter-pro' ); ?></h2>
					<p><strong><?php echo esc_html__( 'Status', 'view-counter-pro' ); ?>:</strong> <code><?php echo esc_html( (string) ( $license['status'] ?? 'inactive' ) ); ?></code></p>
					<p><strong><?php echo esc_html__( 'Plan', 'view-counter-pro' ); ?>:</strong> <code><?php echo esc_html( (string) ( $license['plan'] ?? '' ) ); ?></code></p>
					<p><strong><?php echo esc_html__( 'Expires', 'view-counter-pro' ); ?>:</strong> <?php echo esc_html( ! empty( $license['expires_at'] ) ? (string) $license['expires_at'] : '—' ); ?></p>
					<p><strong><?php echo esc_html__( 'Site Limit', 'view-counter-pro' ); ?>:</strong> <?php echo esc_html( number_format_i18n( (int) ( $license['site_limit'] ?? 0 ) ) ); ?></p>
					<p><strong><?php echo esc_html__( 'Last Verified', 'view-counter-pro' ); ?>:</strong> <?php echo ! empty( $license['last_verified'] ) ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $license['last_verified'] ) ) : '—'; ?></p>
					<?php if ( ! empty( $license['message'] ) ) : ?>
						<p class="description"><?php echo esc_html( (string) $license['message'] ); ?></p>
					<?php endif; ?>
					<?php if ( ! empty( $license['last_error'] ) ) : ?>
						<p class="description" style="color:#b32d2e;"><?php echo esc_html( (string) $license['last_error'] ); ?></p>
					<?php endif; ?>
				</div>
			</div>

			<div style="background:#fff;border:1px solid #dcdcde;padding:16px;margin-top:16px;">
				<h2 style="margin-top:0;"><?php echo esc_html__( 'Feature Matrix (Plan Defaults)', 'view-counter-pro' ); ?></h2>
				<p class="description"><?php echo esc_html__( 'Final feature access comes from your license server response. This matrix is the local fallback/default mapping.', 'view-counter-pro' ); ?></p>
				<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;">
					<?php foreach ( $features as $plan => $feature_list ) : ?>
						<div style="border:1px solid #e2e4e7;padding:12px;">
							<h3 style="margin-top:0;text-transform:capitalize;"><?php echo esc_html( $plan ); ?></h3>
							<ul style="margin:0 0 0 18px;list-style:disc;">
								<?php foreach ( (array) $feature_list as $feature ) : ?>
									<li><code><?php echo esc_html( (string) $feature ); ?></code></li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Save license credentials.
	 *
	 * @return void
	 */
	public function handle_save_license() {
		$this->require_manage_options();
		check_admin_referer( 'vc_pro_save_license', 'vc_pro_license_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$key = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$email = isset( $_POST['license_email'] ) ? sanitize_email( wp_unslash( $_POST['license_email'] ) ) : '';

		VC_Pro_License_Manager::instance()->set_credentials( $key, $email );
		$this->redirect_with_notice( __( 'License details saved.', 'view-counter-pro' ), 'success' );
	}

	/**
	 * Activate license.
	 *
	 * @return void
	 */
	public function handle_activate_license() {
		$this->require_manage_options();
		check_admin_referer( 'vc_pro_activate_license', 'vc_pro_license_nonce' );
		$status = VC_Pro_License_Manager::instance()->activate();
		$type   = ( 'valid' === (string) ( $status['status'] ?? '' ) ) ? 'success' : 'error';
		$msg    = ! empty( $status['message'] ) ? (string) $status['message'] : __( 'License activation completed.', 'view-counter-pro' );
		$this->redirect_with_notice( $msg, $type );
	}

	/**
	 * Deactivate license.
	 *
	 * @return void
	 */
	public function handle_deactivate_license() {
		$this->require_manage_options();
		check_admin_referer( 'vc_pro_deactivate_license', 'vc_pro_license_nonce' );
		$status = VC_Pro_License_Manager::instance()->deactivate();
		$msg    = ! empty( $status['message'] ) ? (string) $status['message'] : __( 'License deactivated.', 'view-counter-pro' );
		$this->redirect_with_notice( $msg, 'success' );
	}

	/**
	 * Refresh license status.
	 *
	 * @return void
	 */
	public function handle_refresh_license() {
		$this->require_manage_options();
		check_admin_referer( 'vc_pro_refresh_license', 'vc_pro_license_nonce' );
		$status = VC_Pro_License_Manager::instance()->get_status( true );
		$type   = ( 'valid' === (string) ( $status['status'] ?? '' ) ) ? 'success' : 'info';
		$msg    = ! empty( $status['message'] ) ? (string) $status['message'] : __( 'License status refreshed.', 'view-counter-pro' );
		$this->redirect_with_notice( $msg, $type );
	}

	/**
	 * Guard for admin actions.
	 *
	 * @return void
	 */
	private function require_manage_options() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'view-counter-pro' ) );
		}
	}

	/**
	 * Redirect back to license page with a notice.
	 *
	 * @param string $message Notice text.
	 * @param string $type Notice type.
	 * @return void
	 */
	private function redirect_with_notice( $message, $type = 'info' ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'               => 'view-counter-pro-license',
					'vc_pro_notice'      => rawurlencode( (string) $message ),
					'vc_pro_notice_type' => sanitize_key( (string) $type ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
