<?php
// phpcs:ignoreFile WordPress.Files.FileName.InvalidClassFileName,Universal.Files.SeparateFunctionsFromOO.Mixed -- Single-file plugin bootstrap by design.
/**
 * Plugin Name: View Counter
 * Plugin URI:  https://github.com/hurrell-cpu/viewcounter
 * Description: Fast, privacy-first post/page view tracking for WordPress with PHP, JavaScript, and REST counting modes.
 * Version:     1.0.0
 * Author:      Hurrell CPU
 * Text Domain: view-counter
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 *
 * @package ViewCounter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'VC_View_Counter' ) ) {
	/**
	 * Main plugin class.
	 */
	final class VC_View_Counter {
		const VERSION        = '1.0.0';
		const DB_VERSION     = '1.1.0';
		const OPTION_KEY     = 'vc_settings';
		const REPORTING_OPTION_KEY = 'vc_reporting_settings';
		const DB_OPTION_KEY  = 'vc_db_version';
		const META_KEY       = '_vc_view_count';
		const REST_NAMESPACE = 'view-counter/v1';
		const CRON_HOOK_SCHEDULED_REPORT = 'vc_send_scheduled_report';

		/**
		 * Singleton instance.
		 *
		 * @var VC_View_Counter|null
		 */
		private static $instance = null;

		/**
		 * Runtime cache of settings.
		 *
		 * @var array|null
		 */
		private $settings = null;

		/**
		 * Prevent duplicate count in same request.
		 *
		 * @var array<int,bool>
		 */
		private $request_counted = array();

		/**
		 * Get singleton instance.
		 *
		 * @return VC_View_Counter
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
			add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
			add_action( 'plugins_loaded', array( $this, 'maybe_install_schema' ) );
			add_action( 'init', array( $this, 'register_shortcodes' ) );
			add_action( 'init', array( $this, 'register_block' ) );
			add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
			add_action( 'init', array( $this, 'register_admin_columns_hooks' ) );
			add_action( 'init', array( $this, 'register_query_vars' ) );
			add_action( 'template_redirect', array( $this, 'maybe_track_php_view' ), 20 );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_tracking_script' ) );
			add_filter( 'the_content', array( $this, 'filter_the_content' ), 20 );
			add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
			add_action( 'wp_ajax_vc_track_view', array( $this, 'ajax_track_view' ) );
			add_action( 'wp_ajax_nopriv_vc_track_view', array( $this, 'ajax_track_view' ) );
			add_action( 'admin_menu', array( $this, 'admin_menu' ) );
			add_action( 'admin_post_vc_save_settings', array( $this, 'handle_save_settings' ) );
			add_action( 'admin_post_vc_run_import', array( $this, 'handle_import' ) );
			add_action( 'admin_post_vc_test_import', array( $this, 'handle_test_import' ) );
			add_action( 'admin_notices', array( $this, 'admin_notices' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_dashboard_assets' ) );
			add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
			add_action( 'wp_ajax_vc_dashboard_month_stats', array( $this, 'ajax_dashboard_month_stats' ) );
			add_action( 'admin_post_vc_export_dashboard_csv', array( $this, 'handle_dashboard_month_csv_export' ) );
			add_action( 'admin_post_vc_export_dashboard_json', array( $this, 'handle_dashboard_month_json_export' ) );
			add_action( 'admin_post_vc_export_report_pdf', array( $this, 'handle_report_pdf_export' ) );
			add_action( 'admin_post_vc_save_reporting_settings', array( $this, 'handle_save_reporting_settings' ) );
			add_action( 'add_meta_boxes', array( $this, 'register_meta_boxes' ) );
			add_action( 'post_submitbox_misc_actions', array( $this, 'render_publish_box_views_row' ) );
			add_action( 'save_post', array( $this, 'save_post_views_meta_box' ), 10, 2 );
			add_action( 'pre_get_posts', array( $this, 'handle_admin_and_custom_query_sorting' ) );
			add_action( 'wpmu_new_blog', array( $this, 'on_new_blog' ), 10, 1 );
			add_filter( 'cron_schedules', array( $this, 'register_cron_schedules' ) );
			add_action( self::CRON_HOOK_SCHEDULED_REPORT, array( $this, 'send_scheduled_report_email' ) );
			add_action( 'init', array( $this, 'ensure_scheduled_report_cron' ) );

			add_filter( 'vc_format_count', array( $this, 'default_format_count' ), 10, 2 );
		}

		/**
		 * Activation handler (supports network activation).
		 *
		 * @param bool $network_wide Network activation flag.
		 * @return void
		 */
		public static function activate( $network_wide ) {
			if ( is_multisite() && $network_wide ) {
				$sites = get_sites(
					array(
						'fields' => 'ids',
						'number' => 0,
					)
				);

				foreach ( $sites as $site_id ) {
					switch_to_blog( (int) $site_id );
					self::ensure_default_options();
					self::install_schema();
					restore_current_blog();
				}
			} else {
				self::ensure_default_options();
				self::install_schema();
			}
		}

		/**
		 * Ensure plugin defaults exist.
		 *
		 * @return void
		 */
		public static function ensure_default_options() {
			$defaults = self::get_default_settings();
			$current  = get_option( self::OPTION_KEY, array() );
			if ( ! is_array( $current ) ) {
				$current = array();
			}
			update_option( self::OPTION_KEY, wp_parse_args( $current, $defaults ) );
		}

		/**
		 * Install/upgrade DB schema on plugin load if needed.
		 *
		 * @return void
		 */
		public function maybe_install_schema() {
			$installed = (string) get_option( self::DB_OPTION_KEY, '' );
			if ( self::DB_VERSION === $installed ) {
				return;
			}

			self::install_schema();
		}

		/**
		 * Create schema used for lightweight daily aggregates.
		 *
		 * @return void
		 */
		public static function install_schema() {
			global $wpdb;

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			$table           = self::get_daily_stats_table_name();
			$charset_collate = $wpdb->get_charset_collate();

			$sql = "CREATE TABLE {$table} (
				day_date date NOT NULL,
				view_count bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day_date)
			) {$charset_collate};";

			dbDelta( $sql );

			$post_table = self::get_daily_post_stats_table_name();
			$sql_post   = "CREATE TABLE {$post_table} (
				day_date date NOT NULL,
				post_id bigint(20) unsigned NOT NULL,
				view_count bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day_date, post_id),
				KEY post_id (post_id),
				KEY day_date (day_date)
			) {$charset_collate};";

			dbDelta( $sql_post );
			update_option( self::DB_OPTION_KEY, self::DB_VERSION );
		}

		/**
		 * Get daily stats table name for current site/blog.
		 *
		 * @return string
		 */
		public static function get_daily_stats_table_name() {
			global $wpdb;
			return $wpdb->prefix . 'vc_daily_views';
		}

		/**
		 * Get daily per-post stats table name for current site/blog.
		 *
		 * @return string
		 */
		public static function get_daily_post_stats_table_name() {
			global $wpdb;
			return $wpdb->prefix . 'vc_daily_post_views';
		}

		/**
		 * Initialize defaults for new multisite blog.
		 *
		 * @param int $blog_id Blog ID.
		 * @return void
		 */
		public function on_new_blog( $blog_id ) {
			if ( ! is_multisite() ) {
				return;
			}

			switch_to_blog( (int) $blog_id );
			self::ensure_default_options();
			self::install_schema();
			restore_current_blog();
		}

		/**
		 * Default settings.
		 *
		 * @return array
		 */
		public static function get_default_settings() {
			return array(
				'enabled_post_types' => array( 'post', 'page' ),
				'counting_mode'      => 'php', // php|js|rest.
				'count_interval'     => 30, // Minutes.
				'exclude_bots'       => 1,
				'exclude_logged_in'  => 0,
				'exclude_roles'      => array(),
				'exclude_ips'        => '',
				'display_position'   => 'none', // none|before|after.
				'display_label'      => __( 'Views', 'view-counter' ),
				'display_format'     => '{label}: {count}',
				'show_admin_column'  => 1,
				'show_dashboard'     => 1,
				'top_limit'          => 10,
			);
		}

		/**
		 * Load text domain for translations.
		 *
		 * @return void
		 */
		public function load_textdomain() {
			load_plugin_textdomain( 'view-counter', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		}

		/**
		 * Get settings.
		 *
		 * @return array
		 */
		public function get_settings() {
			if ( null !== $this->settings ) {
				return $this->settings;
			}

			$saved = get_option( self::OPTION_KEY, array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}

			$this->settings = wp_parse_args( $saved, self::get_default_settings() );
			$this->settings = $this->sanitize_settings( $this->settings, false );

			return $this->settings;
		}

		/**
		 * Get one setting.
		 *
		 * @param string $key Setting key.
		 * @param mixed  $fallback Default value.
		 * @return mixed
		 */
		public function get_setting( $key, $fallback = null ) {
			$settings = $this->get_settings();
			return array_key_exists( $key, $settings ) ? $settings[ $key ] : $fallback;
		}

		/**
		 * Register query vars for developer-friendly ordering.
		 *
		 * @return void
		 */
		public function register_query_vars() {
			add_filter(
				'query_vars',
				static function ( $vars ) {
					$vars[] = 'vc_orderby_views';
					return $vars;
				}
			);
		}

		/**
		 * Register shortcodes.
		 *
		 * @return void
		 */
		public function register_shortcodes() {
			add_shortcode( 'view_counter', array( $this, 'shortcode_view_counter' ) );
			add_shortcode( 'viewcounter', array( $this, 'shortcode_view_counter' ) );
		}

		/**
		 * Register a dynamic block (server-side render).
		 *
		 * @return void
		 */
		public function register_block() {
			if ( ! function_exists( 'register_block_type' ) ) {
				return;
			}

			register_block_type(
				'view-counter/count',
				array(
					'api_version'     => 2,
					'render_callback' => array( $this, 'render_block' ),
					'attributes'      => array(
						'postId' => array(
							'type' => 'integer',
						),
						'label'  => array(
							'type' => 'string',
						),
						'format' => array(
							'type' => 'string',
						),
					),
				)
			);
		}

		/**
		 * Enqueue inline editor script so the block appears in the inserter.
		 *
		 * Kept inline to avoid external build tooling/files.
		 *
		 * @return void
		 */
		public function enqueue_block_editor_assets() {
			if ( ! function_exists( 'wp_register_script' ) ) {
				return;
			}

			wp_register_script(
				'vc-block-editor',
				false,
				array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components' ),
				self::VERSION,
				true
			);
			wp_enqueue_script( 'vc-block-editor' );

			$inline = <<<'JS'
(function(wp){
  if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components || !wp.i18n) { return; }
  var el = wp.element.createElement;
  var __ = wp.i18n.__;
  wp.blocks.registerBlockType('view-counter/count', {
    title: __('View Counter', 'view-counter'),
    icon: 'visibility',
    category: 'widgets',
    attributes: {
      postId: { type: 'number' },
      label: { type: 'string' },
      format: { type: 'string' }
    },
    edit: function(props){
      var a = props.attributes || {};
      function set(key){ return function(value){ var o={}; o[key]=value; props.setAttributes(o); }; }
      return el('div', { className: 'vc-block-editor' },
        el('p', null, __('Displays the tracked view count for the current post or a selected post ID.', 'view-counter')),
        el(wp.components.TextControl, {
          label: __('Post ID (optional)', 'view-counter'),
          type: 'number',
          value: a.postId || '',
          onChange: function(v){ set('postId')(v ? parseInt(v, 10) : undefined); }
        }),
        el(wp.components.TextControl, {
          label: __('Label (optional)', 'view-counter'),
          value: a.label || '',
          onChange: set('label')
        }),
        el(wp.components.TextControl, {
          label: __('Format (optional)', 'view-counter'),
          help: __('Tokens: {label}, {count}, {count_raw}, {post_id}', 'view-counter'),
          value: a.format || '',
          onChange: set('format')
        })
      );
    },
    save: function(){ return null; }
  });
})(window.wp);
JS;
			wp_add_inline_script( 'vc-block-editor', $inline, 'after' );
		}

		/**
		 * Register admin columns hooks for post types.
		 *
		 * @return void
		 */
		public function register_admin_columns_hooks() {
			// Pages use legacy list-table hooks instead of the dynamic `manage_page_posts_*` hooks.
			add_filter( 'manage_pages_columns', array( $this, 'add_views_column' ) );
			add_action( 'manage_pages_custom_column', array( $this, 'render_views_column' ), 10, 2 );

			$post_types = get_post_types(
				array(
					'show_ui' => true,
				),
				'names'
			);

			foreach ( $post_types as $post_type ) {
				add_filter( "manage_{$post_type}_posts_columns", array( $this, 'add_views_column' ) );
				add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'render_views_column' ), 10, 2 );
				add_filter( "manage_edit-{$post_type}_sortable_columns", array( $this, 'make_views_column_sortable' ) );
			}
		}

		/**
		 * Handle PHP tracking mode.
		 *
		 * @return void
		 */
		public function maybe_track_php_view() {
			if ( 'php' !== $this->get_setting( 'counting_mode', 'php' ) ) {
				return;
			}

			if ( ! is_singular() ) {
				return;
			}

			$post_id = (int) get_queried_object_id();
			if ( $post_id <= 0 ) {
				return;
			}

			$this->track_post_view_if_allowed( $post_id, 'php' );
		}

		/**
		 * Enqueue inline JS for JS and REST counting modes.
		 *
		 * @return void
		 */
		public function enqueue_tracking_script() {
			$mode = $this->get_setting( 'counting_mode', 'php' );
			if ( ! in_array( $mode, array( 'js', 'rest' ), true ) ) {
				return;
			}

			if ( is_admin() || ! is_singular() ) {
				return;
			}

			$post_id = (int) get_queried_object_id();
			if ( $post_id <= 0 ) {
				return;
			}

			$preflight = $this->can_count_view( $post_id, 'client_preflight' );
			if ( ! $preflight['allowed'] ) {
				return;
			}

			$config = array(
				'mode'       => $mode,
				'postId'     => $post_id,
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'restUrl'    => esc_url_raw( rest_url( self::REST_NAMESPACE . '/track' ) ),
				'restNonce'  => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'trackNonce' => wp_create_nonce( 'vc_track_public' ),
				'interval'   => (int) $this->get_setting( 'count_interval', 30 ),
			);

			wp_register_script( 'vc-tracker', false, array(), self::VERSION, true );
			wp_enqueue_script( 'vc-tracker' );

			$inline  = 'window.VCViewCounter=' . wp_json_encode( $config ) . ';';
			$inline .= <<<'JS'
(function(){
  var c = window.VCViewCounter;
  if (!c || !c.postId) { return; }
  var sent = false;
  function send() {
    if (sent) { return; }
    sent = true;
    var payload = { post_id: c.postId, nonce: c.trackNonce };
    if (c.mode === 'rest') {
      var headers = { 'Content-Type': 'application/json' };
      if (c.restNonce) { headers['X-WP-Nonce'] = c.restNonce; }
      if (navigator.sendBeacon && !c.restNonce) {
        try {
          var blob = new Blob([JSON.stringify(payload)], {type: 'application/json'});
          navigator.sendBeacon(c.restUrl, blob);
          return;
        } catch (e) {}
      }
      fetch(c.restUrl, {method:'POST', credentials:'same-origin', headers:headers, body: JSON.stringify(payload)}).catch(function(){});
      return;
    }
    payload.action = 'vc_track_view';
    var body = new URLSearchParams(payload).toString();
    if (navigator.sendBeacon) {
      try {
        var blob2 = new Blob([body], {type: 'application/x-www-form-urlencoded; charset=UTF-8'});
        navigator.sendBeacon(c.ajaxUrl, blob2);
        return;
      } catch (e2) {}
    }
    fetch(c.ajaxUrl, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'}, body: body}).catch(function(){});
  }
  if (document.readyState === 'complete') {
    setTimeout(send, 1);
  } else {
    window.addEventListener('load', function(){ setTimeout(send, 1); }, { once: true });
  }
})();
JS;
			wp_add_inline_script( 'vc-tracker', $inline, 'after' );
		}

		/**
		 * Track a post view via admin-ajax.
		 *
		 * @return void
		 */
		public function ajax_track_view() {
			$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;
			$nonce   = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';

			// Public endpoint: nonce is opportunistic (helps limit random abuse, but page visitors are anonymous).
			if ( ! empty( $nonce ) && ! wp_verify_nonce( $nonce, 'vc_track_public' ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Invalid nonce.', 'view-counter' ),
					),
					403
				);
			}

			$result = $this->track_post_view_if_allowed( $post_id, 'ajax' );

			if ( $result['counted'] ) {
				wp_send_json_success( $result );
			}

			wp_send_json_success( $result );
		}

		/**
		 * Register REST routes.
		 *
		 * @return void
		 */
		public function register_rest_routes() {
			register_rest_route(
				self::REST_NAMESPACE,
				'/track',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_track_view' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'post_id' => array(
							'type'     => 'integer',
							'required' => true,
						),
						'nonce'   => array(
							'type' => 'string',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/posts/(?P<id>\d+)',
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'rest_get_post_count' ),
					'permission_callback' => '__return_true',
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/top',
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'rest_get_top_posts' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'post_type' => array(
							'type' => 'string',
						),
						'limit'     => array(
							'type'              => 'integer',
							'default'           => 10,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/dashboard/month',
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'rest_get_dashboard_month_stats' ),
					'permission_callback' => array( $this, 'rest_can_view_dashboard_month_stats' ),
					'args'                => array(
						'month' => array(
							'type' => 'string',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/posts/(?P<id>\d+)/adjust',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_adjust_post_count' ),
					'permission_callback' => array( $this, 'rest_can_adjust_post_count' ),
					'args'                => array(
						'count' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);
		}

		/**
		 * REST: track view.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_track_view( WP_REST_Request $request ) {
			$post_id = absint( $request->get_param( 'post_id' ) );
			$nonce   = (string) $request->get_param( 'nonce' );

			if ( ! empty( $nonce ) && ! wp_verify_nonce( $nonce, 'vc_track_public' ) ) {
				return new WP_Error( 'vc_invalid_nonce', __( 'Invalid nonce.', 'view-counter' ), array( 'status' => 403 ) );
			}

			$result = $this->track_post_view_if_allowed( $post_id, 'rest' );

			return rest_ensure_response( $result );
		}

		/**
		 * REST: get post count.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_get_post_count( WP_REST_Request $request ) {
			$post_id = absint( $request['id'] );
			$post    = get_post( $post_id );

			if ( ! $post ) {
				return new WP_Error( 'vc_not_found', __( 'Post not found.', 'view-counter' ), array( 'status' => 404 ) );
			}

			$count = $this->get_post_views( $post_id );

			return rest_ensure_response(
				array(
					'post_id'         => $post_id,
					'post_type'       => $post->post_type,
					'count'           => $count,
					'formatted_count' => apply_filters( 'vc_format_count', number_format_i18n( $count ), $count ),
				)
			);
		}

		/**
		 * REST: get top posts by views.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public function rest_get_top_posts( WP_REST_Request $request ) {
			$post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );
			$limit     = max( 1, min( 100, absint( $request->get_param( 'limit' ) ) ) );

			$args = array(
				'post_type'              => $post_type ? $post_type : $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) ),
				'posts_per_page'         => $limit,
				'post_status'            => 'publish',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_key'               => self::META_KEY,
				'orderby'                => 'meta_value_num',
				'order'                  => 'DESC',
			);

			$query = new WP_Query( $args );
			$data  = array();

			foreach ( $query->posts as $post ) {
				$data[] = array(
					'id'    => (int) $post->ID,
					'title' => get_the_title( $post ),
					'url'   => get_permalink( $post ),
					'type'  => $post->post_type,
					'count' => $this->get_post_views( (int) $post->ID ),
				);
			}

			return rest_ensure_response(
				array(
					'items' => $data,
				)
			);
		}

		/**
		 * REST permission check for adjusting counts.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return bool
		 */
		public function rest_can_adjust_post_count( WP_REST_Request $request ) {
			$post_id = absint( $request['id'] );
			return current_user_can( 'edit_post', $post_id );
		}

		/**
		 * REST permission check for dashboard month stats.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return bool
		 */
		public function rest_can_view_dashboard_month_stats( WP_REST_Request $request ) {
			unset( $request );
			return current_user_can( 'edit_posts' );
		}

		/**
		 * REST: get dashboard month dataset (daily totals + top posts + comparisons).
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public function rest_get_dashboard_month_stats( WP_REST_Request $request ) {
			$month = sanitize_text_field( (string) $request->get_param( 'month' ) );
			return rest_ensure_response( $this->get_month_daily_totals( $month ) );
		}

		/**
		 * REST: adjust a post count (admin/editor only).
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public function rest_adjust_post_count( WP_REST_Request $request ) {
			$post_id = absint( $request['id'] );
			$count   = absint( $request->get_param( 'count' ) );

			if ( ! get_post( $post_id ) ) {
				return new WP_Error( 'vc_not_found', __( 'Post not found.', 'view-counter' ), array( 'status' => 404 ) );
			}

			$this->set_post_views( $post_id, $count );

			return rest_ensure_response(
				array(
					'post_id' => $post_id,
					'count'   => $count,
				)
			);
		}

		/**
		 * Track a post view if all rules allow it.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $source Source (php|ajax|rest).
		 * @return array
		 */
		public function track_post_view_if_allowed( $post_id, $source = 'php' ) {
			$post_id = absint( $post_id );
			if ( $post_id <= 0 ) {
				return array(
					'counted' => false,
					'reason'  => 'invalid_post',
					'post_id' => 0,
					'count'   => 0,
				);
			}

			if ( isset( $this->request_counted[ $post_id ] ) ) {
				return array(
					'counted' => false,
					'reason'  => 'already_counted_request',
					'post_id' => $post_id,
					'count'   => $this->get_post_views( $post_id ),
				);
			}

			$can_count = $this->can_count_view( $post_id, $source );
			if ( ! $can_count['allowed'] ) {
				return array(
					'counted' => false,
					'reason'  => $can_count['reason'],
					'post_id' => $post_id,
					'count'   => $this->get_post_views( $post_id ),
				);
			}

			$count = $this->increment_post_views( $post_id );
			$this->increment_daily_views_total();
			$this->increment_daily_post_views_total( $post_id );
			$this->set_view_interval_cookie( $post_id );

			$this->request_counted[ $post_id ] = true;

			/**
			 * Fires after a post view is counted.
			 *
			 * @param int    $post_id Post ID.
			 * @param int    $count   New count.
			 * @param string $source  Count source.
			 */
			do_action( 'vc_post_view_counted', $post_id, $count, $source );

			return array(
				'counted' => true,
				'reason'  => 'counted',
				'post_id' => $post_id,
				'count'   => $count,
			);
		}

		/**
		 * Determine whether a view should be counted.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $source Source.
		 * @return array{allowed:bool,reason:string}
		 */
		public function can_count_view( $post_id, $source = 'php' ) {
			$post_id = absint( $post_id );
			$post    = get_post( $post_id );

			if ( ! $post ) {
				return array(
					'allowed' => false,
					'reason'  => 'post_not_found',
				);
			}

			if ( is_admin() && ! in_array( $source, array( 'ajax', 'rest' ), true ) ) {
				return array(
					'allowed' => false,
					'reason'  => 'admin',
				);
			}

			if ( is_feed() || is_preview() || is_trackback() ) {
				return array(
					'allowed' => false,
					'reason'  => 'non_standard_request',
				);
			}

			if ( post_password_required( $post_id ) ) {
				return array(
					'allowed' => false,
					'reason'  => 'password_protected',
				);
			}

			$enabled_types = (array) $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) );
			if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
				return array(
					'allowed' => false,
					'reason'  => 'post_type_disabled',
				);
			}

			if ( 'publish' !== $post->post_status && ! current_user_can( 'read_post', $post_id ) ) {
				return array(
					'allowed' => false,
					'reason'  => 'post_not_public',
				);
			}

			if ( (int) $this->get_setting( 'exclude_bots', 1 ) && $this->is_bot_request() ) {
				return array(
					'allowed' => false,
					'reason'  => 'bot',
				);
			}

			if ( is_user_logged_in() ) {
				if ( (int) $this->get_setting( 'exclude_logged_in', 0 ) ) {
					return array(
						'allowed' => false,
						'reason'  => 'logged_in_excluded',
					);
				}

				$excluded_roles = (array) $this->get_setting( 'exclude_roles', array() );
				if ( ! empty( $excluded_roles ) ) {
					$user = wp_get_current_user();
					if ( array_intersect( (array) $user->roles, $excluded_roles ) ) {
						return array(
							'allowed' => false,
							'reason'  => 'role_excluded',
						);
					}
				}
			}

			$ip = $this->get_request_ip();
			if ( $ip && $this->is_ip_excluded( $ip ) ) {
				return array(
					'allowed' => false,
					'reason'  => 'ip_excluded',
				);
			}

			if ( $this->has_interval_cookie( $post_id ) ) {
				return array(
					'allowed' => false,
					'reason'  => 'interval_cookie',
				);
			}

			$allowed = apply_filters( 'vc_can_count_view', true, $post_id, $source, $post );

			return array(
				'allowed' => (bool) $allowed,
				'reason'  => $allowed ? 'allowed' : 'blocked_by_filter',
			);
		}

		/**
		 * Detect bots using a lightweight UA pattern.
		 *
		 * @return bool
		 */
		private function is_bot_request() {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately after reading server header.
			$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
			if ( '' === $user_agent ) {
				return true;
			}

			$patterns = array(
				'bot',
				'spider',
				'crawler',
				'slurp',
				'curl',
				'wget',
				'headless',
				'phantomjs',
				'pingdom',
				'uptime',
				'monitor',
				'lighthouse',
				'pagespeed',
			);

			foreach ( $patterns as $pattern ) {
				if ( false !== strpos( $user_agent, $pattern ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Get client IP address (best effort).
		 *
		 * @return string
		 */
		private function get_request_ip() {
			$keys = array(
				'HTTP_CF_CONNECTING_IP',
				'HTTP_X_FORWARDED_FOR',
				'HTTP_CLIENT_IP',
				'REMOTE_ADDR',
			);

			foreach ( $keys as $key ) {
				if ( empty( $_SERVER[ $key ] ) ) {
					continue;
				}

				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated with filter_var() before use.
				$value = (string) wp_unslash( $_SERVER[ $key ] );
				if ( 'HTTP_X_FORWARDED_FOR' === $key ) {
					$parts = array_map( 'trim', explode( ',', $value ) );
					$value = (string) reset( $parts );
				}

				if ( filter_var( $value, FILTER_VALIDATE_IP ) ) {
					return $value;
				}
			}

			return '';
		}

		/**
		 * Check IP against exclusions list.
		 *
		 * Supports exact IP and CIDR notation.
		 *
		 * @param string $ip Request IP.
		 * @return bool
		 */
		private function is_ip_excluded( $ip ) {
			$list = (string) $this->get_setting( 'exclude_ips', '' );
			if ( '' === trim( $list ) ) {
				return false;
			}

			$entries = preg_split( '/[\r\n,]+/', $list );
			if ( ! is_array( $entries ) ) {
				return false;
			}

			foreach ( $entries as $entry ) {
				$entry = trim( (string) $entry );
				if ( '' === $entry ) {
					continue;
				}

				if ( false !== strpos( $entry, '/' ) ) {
					if ( $this->ip_in_cidr( $ip, $entry ) ) {
						return true;
					}
					continue;
				}

				if ( $ip === $entry ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * CIDR matcher for IPv4/IPv6.
		 *
		 * @param string $ip IP.
		 * @param string $cidr CIDR.
		 * @return bool
		 */
		private function ip_in_cidr( $ip, $cidr ) {
			$parts = explode( '/', $cidr, 2 );
			if ( 2 !== count( $parts ) ) {
				return false;
			}

			list( $subnet, $mask ) = $parts;
			$mask                  = (int) $mask;

			$ip_bin     = @inet_pton( $ip );
			$subnet_bin = @inet_pton( $subnet );
			if ( false === $ip_bin || false === $subnet_bin ) {
				return false;
			}

			if ( strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
				return false;
			}

			$bits_total = strlen( $ip_bin ) * 8;
			if ( $mask < 0 || $mask > $bits_total ) {
				return false;
			}

			$full_bytes = intdiv( $mask, 8 );
			$remaining  = $mask % 8;

			if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
				return false;
			}

			if ( 0 === $remaining ) {
				return true;
			}

			$mask_byte = ( 0xFF << ( 8 - $remaining ) ) & 0xFF;
			$ip_byte   = ord( $ip_bin[ $full_bytes ] );
			$net_byte  = ord( $subnet_bin[ $full_bytes ] );

			return ( $ip_byte & $mask_byte ) === ( $net_byte & $mask_byte );
		}

		/**
		 * Find the first existing DB table from a list of candidates.
		 *
		 * @param array $candidates Fully-qualified table names.
		 * @return string
		 */
		private function find_existing_table( $candidates ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			global $wpdb;

			foreach ( (array) $candidates as $candidate ) {
				$table_name = (string) $candidate;
				if ( '' === $table_name ) {
					continue;
				}
				$exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
				if ( $exists === $table_name ) {
					// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
					return $table_name;
				}
			}

			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			return '';
		}

		/**
		 * Get a table's column names.
		 *
		 * @param string $table_name Fully-qualified table name.
		 * @return array<int,string>
		 */
		private function get_table_columns( $table_name ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			global $wpdb;
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			return is_array( $columns ) ? array_map( 'strval', $columns ) : array();
		}

		/**
		 * Pick the first matching column name from a candidates list.
		 *
		 * @param array $available Available columns.
		 * @param array $candidates Candidate names in priority order.
		 * @return string
		 */
		private function pick_column_name( $available, $candidates ) {
			$available = array_map( 'strtolower', (array) $available );
			foreach ( (array) $candidates as $candidate ) {
				$candidate = strtolower( (string) $candidate );
				if ( in_array( $candidate, $available, true ) ) {
					return $candidate;
				}
			}
			return '';
		}

		/**
		 * Normalize imported date values to Y-m-d.
		 *
		 * Accepts date strings or Unix timestamps.
		 *
		 * @param mixed $raw Raw date value.
		 * @return string
		 */
		private function normalize_import_day_date( $raw ) {
			if ( is_numeric( $raw ) ) {
				$timestamp = (int) $raw;
				if ( $timestamp > 0 ) {
					return gmdate( 'Y-m-d', $timestamp );
				}
			}

			$value = trim( (string) $raw );
			if ( '' === $value ) {
				return '';
			}

			if ( preg_match( '/^\d{4}\-\d{2}\-\d{2}$/', $value ) ) {
				return $value;
			}

			$parsed = strtotime( $value );
			if ( false === $parsed ) {
				return '';
			}

			return gmdate( 'Y-m-d', (int) $parsed );
		}

		/**
		 * Extract an integer view count from a raw imported value.
		 *
		 * Supports:
		 * - plain numeric strings/ints
		 * - serialized arrays/objects
		 * - JSON arrays/objects
		 * - nested keys like count/views/total
		 *
		 * @param mixed $raw Raw imported value.
		 * @return int
		 */
		private function extract_import_count_from_value( $raw ) {
			if ( is_numeric( $raw ) ) {
				return max( 0, (int) $raw );
			}

			if ( is_string( $raw ) ) {
				$value = trim( $raw );
				if ( '' === $value ) {
					return 0;
				}

				if ( preg_match( '/^\d+$/', $value ) ) {
					return max( 0, (int) $value );
				}

				$unserialized = maybe_unserialize( $value );
				if ( $unserialized !== $value ) {
					return $this->extract_import_count_from_mixed( $unserialized );
				}

				$json = json_decode( $value, true );
				if ( JSON_ERROR_NONE === json_last_error() && null !== $json ) {
					return $this->extract_import_count_from_mixed( $json );
				}

				if ( preg_match_all( '/\d+/', $value, $matches ) && ! empty( $matches[0] ) ) {
					$numbers = array_map( 'intval', $matches[0] );
					return max( 0, max( $numbers ) );
				}
			}

			return $this->extract_import_count_from_mixed( $raw );
		}

		/**
		 * Recursively extract the best candidate count from mixed data.
		 *
		 * @param mixed $value Mixed value.
		 * @return int
		 */
		private function extract_import_count_from_mixed( $value ) {
			if ( is_numeric( $value ) ) {
				return max( 0, (int) $value );
			}

			if ( is_object( $value ) ) {
				$value = (array) $value;
			}

			if ( ! is_array( $value ) ) {
				return 0;
			}

			$priority_keys = array(
				'count',
				'views',
				'view_count',
				'post_views_count',
				'pvc_count',
				'total',
				'total_views',
			);

			foreach ( $priority_keys as $key ) {
				if ( array_key_exists( $key, $value ) ) {
					$count = $this->extract_import_count_from_mixed( $value[ $key ] );
					if ( $count > 0 ) {
						return $count;
					}
				}
			}

			$max_found = 0;
			foreach ( $value as $item ) {
				$count = $this->extract_import_count_from_mixed( $item );
				if ( $count > $max_found ) {
					$max_found = $count;
				}
			}

			return $max_found;
		}

		/**
		 * Build import diagnostics for supported importers.
		 *
		 * @return array<string,array<string,mixed>>
		 */
		private function get_import_diagnostics() {
			global $wpdb;

			$diag = array();

			$diag['wp-postviews'] = array(
				'label'   => 'WP-PostViews',
				'ready'   => false,
				'details' => array(),
			);
			$wp_postviews_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s",
					'views'
				)
			);
			$diag['wp-postviews']['ready']     = $wp_postviews_count > 0;
			$diag['wp-postviews']['details'][] = sprintf(
				/* translators: %d count of rows found */
				__( 'Meta rows found (`views`): %d', 'view-counter' ),
				$wp_postviews_count
			);

			$pvc_total_candidates = array(
				$wpdb->prefix . 'pvc_total',
				$wpdb->prefix . 'post_views_counter_total',
			);
			$pvc_daily_candidates = array(
				$wpdb->prefix . 'pvc_daily',
				$wpdb->prefix . 'post_views_counter_daily',
			);
			$pvc_total = $this->find_existing_table( $pvc_total_candidates );
			$pvc_daily = $this->find_existing_table( $pvc_daily_candidates );
			$legacy_post_views_table = $this->find_existing_table(
				array(
					$wpdb->prefix . 'post_views',
				)
			);
			$pvc_meta_rows = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s,%s)",
					'pvc_count',
					'post_views_count',
					'pvc_views'
				)
			);
			$diag['post-views-counter'] = array(
				'label'   => 'Post Views Counter',
				'ready'   => ( '' !== $pvc_total || '' !== $pvc_daily || '' !== $legacy_post_views_table || $pvc_meta_rows > 0 ),
				'details' => array(
					sprintf( __( 'Total table: %s', 'view-counter' ), '' !== $pvc_total ? $pvc_total : __( 'not found', 'view-counter' ) ),
					sprintf( __( 'Daily table: %s', 'view-counter' ), '' !== $pvc_daily ? $pvc_daily : __( 'not found', 'view-counter' ) ),
					sprintf( __( 'Legacy table (`post_views`): %s', 'view-counter' ), '' !== $legacy_post_views_table ? $legacy_post_views_table : __( 'not found', 'view-counter' ) ),
					sprintf( __( 'Fallback meta rows: %d', 'view-counter' ), $pvc_meta_rows ),
				),
			);
			if ( '' !== $pvc_total ) {
				$diag['post-views-counter']['details'][] = sprintf(
					__( 'Total table columns: %s', 'view-counter' ),
					implode( ', ', $this->get_table_columns( $pvc_total ) )
				);
			}
			if ( '' !== $pvc_daily ) {
				$diag['post-views-counter']['details'][] = sprintf(
					__( 'Daily table columns: %s', 'view-counter' ),
					implode( ', ', $this->get_table_columns( $pvc_daily ) )
				);
			}
			if ( '' !== $legacy_post_views_table ) {
				$diag['post-views-counter']['details'][] = sprintf(
					__( 'Legacy table columns: %s', 'view-counter' ),
					implode( ', ', $this->get_table_columns( $legacy_post_views_table ) )
				);
				$legacy_total_rows = (int) $wpdb->get_var(
					"SELECT COUNT(*) FROM {$legacy_post_views_table} WHERE period = 'total'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);
				$legacy_matching_posts = (int) $wpdb->get_var(
					"SELECT COUNT(DISTINCT v.id)
					 FROM {$legacy_post_views_table} v
					 INNER JOIN {$wpdb->posts} p ON p.ID = v.id
					 WHERE v.period = 'total'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);
				$diag['post-views-counter']['details'][] = sprintf( __( 'Legacy total rows: %d', 'view-counter' ), $legacy_total_rows );
				$diag['post-views-counter']['details'][] = sprintf( __( 'Legacy total rows matching current posts: %d', 'view-counter' ), $legacy_matching_posts );
			}

			$statify_table = $this->find_existing_table( array( $wpdb->prefix . 'statify' ) );
			$statify_cols  = '' !== $statify_table ? $this->get_table_columns( $statify_table ) : array();
			$statify_has_target = in_array( 'target', $statify_cols, true );
			$statify_date_col   = $this->pick_column_name( $statify_cols, array( 'created', 'created_at', 'timestamp', 'date' ) );
			$diag['statify'] = array(
				'label'   => 'Statify (All-time counts)',
				'ready'   => ( '' !== $statify_table && $statify_has_target ),
				'details' => array(
					sprintf( __( 'Table: %s', 'view-counter' ), '' !== $statify_table ? $statify_table : __( 'not found', 'view-counter' ) ),
					sprintf( __( 'Target column: %s', 'view-counter' ), $statify_has_target ? __( 'yes', 'view-counter' ) : __( 'no', 'view-counter' ) ),
				),
			);
			$diag['statify-daily-history'] = array(
				'label'   => 'Statify (Daily history)',
				'ready'   => ( '' !== $statify_table && $statify_has_target && '' !== $statify_date_col ),
				'details' => array(
					sprintf( __( 'Table: %s', 'view-counter' ), '' !== $statify_table ? $statify_table : __( 'not found', 'view-counter' ) ),
					sprintf( __( 'Date column: %s', 'view-counter' ), '' !== $statify_date_col ? $statify_date_col : __( 'not found', 'view-counter' ) ),
				),
			);

			$pvc_count_meta_rows = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s,%s,%s,%s)",
					'page_views',
					'page_views_count',
					'post_views_count',
					'pvc_count',
					'total_views'
				)
			);
			$diag['page-views-count'] = array(
				'label'   => 'Page Views Count',
				'ready'   => $pvc_count_meta_rows > 0,
				'details' => array(
					sprintf( __( 'Candidate meta rows found: %d', 'view-counter' ), $pvc_count_meta_rows ),
				),
			);

			return $diag;
		}

		/**
		 * Render import diagnostics panel.
		 *
		 * @return void
		 */
		private function render_import_diagnostics_panel() {
			$diag = $this->get_import_diagnostics();
			?>
			<div style="background:#fff;border:1px solid #dcdcde;padding:12px;margin:0 0 12px;">
				<h3 style="margin:0 0 8px;"><?php echo esc_html__( 'Import Diagnostics', 'view-counter' ); ?></h3>
				<p class="description" style="margin-top:0;"><?php echo esc_html__( 'Checks what import sources are currently detectable before running an import.', 'view-counter' ); ?></p>
				<div style="display:grid;gap:10px;">
					<?php foreach ( $diag as $key => $item ) : ?>
						<div style="border:1px solid #f0f0f1;padding:10px;">
							<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
								<strong><?php echo esc_html( (string) $item['label'] ); ?></strong>
								<span style="color:<?php echo ! empty( $item['ready'] ) ? '#008a20' : '#8c8f94'; ?>;font-weight:600;">
									<?php echo ! empty( $item['ready'] ) ? esc_html__( 'Detected', 'view-counter' ) : esc_html__( 'Not detected', 'view-counter' ); ?>
								</span>
							</div>
							<?php if ( ! empty( $item['details'] ) && is_array( $item['details'] ) ) : ?>
								<ul style="margin:8px 0 0 18px;list-style:disc;">
									<?php foreach ( $item['details'] as $line ) : ?>
										<li><code><?php echo esc_html( (string) $line ); ?></code></li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
							<input type="hidden" value="<?php echo esc_attr( $key ); ?>" />
						</div>
					<?php endforeach; ?>
				</div>
			</div>
			<?php
		}

		/**
		 * Get interval cookie name.
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		private function get_interval_cookie_name( $post_id ) {
			return 'vcv_' . absint( $post_id );
		}

		/**
		 * Check whether interval cookie exists.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private function has_interval_cookie( $post_id ) {
			$name = $this->get_interval_cookie_name( $post_id );
			return isset( $_COOKIE[ $name ] );
		}

		/**
		 * Set interval cookie to avoid overcounting.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		private function set_view_interval_cookie( $post_id ) {
			$minutes = max( 0, (int) $this->get_setting( 'count_interval', 30 ) );
			if ( $minutes <= 0 ) {
				return;
			}

			$name    = $this->get_interval_cookie_name( $post_id );
			$expires = time() + ( $minutes * MINUTE_IN_SECONDS );
			$path    = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
			$domain  = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';
			$secure  = is_ssl();

			if ( ! headers_sent() ) {
				setcookie( $name, '1', $expires, $path, $domain, $secure, true );
			}

			$_COOKIE[ $name ] = '1';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		/**
		 * Increment post views using a mostly-atomic SQL update.
		 *
		 * @param int $post_id Post ID.
		 * @return int New count.
		 */
		public function increment_post_views( $post_id ) {
			global $wpdb;

			$post_id = absint( $post_id );
			if ( $post_id <= 0 ) {
				return 0;
			}

			$table = $wpdb->postmeta;

			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET meta_value = CAST(meta_value AS UNSIGNED) + 1 WHERE post_id = %d AND meta_key = %s",
					$post_id,
					self::META_KEY
				)
			);

			if ( 0 === (int) $updated ) {
				$added = add_post_meta( $post_id, self::META_KEY, 1, true );
				if ( ! $added ) {
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE {$table} SET meta_value = CAST(meta_value AS UNSIGNED) + 1 WHERE post_id = %d AND meta_key = %s",
							$post_id,
							self::META_KEY
						)
					);
				}
			}

			wp_cache_delete( $post_id, 'post_meta' );

			return $this->get_post_views( $post_id );
		}

		/**
		 * Increment aggregated total views for the current local day.
		 *
		 * Stores one row per day to support dashboard month graphs with low overhead.
		 *
		 * @return void
		 */
		private function increment_daily_views_total() {
			global $wpdb;

			$table = self::get_daily_stats_table_name();
			$day   = current_time( 'Y-m-d' );

			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (day_date, view_count)
					 VALUES (%s, 1)
					 ON DUPLICATE KEY UPDATE view_count = view_count + 1",
					$day
				)
			);
		}

		/**
		 * Increment aggregated views for a post on the current local day.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		private function increment_daily_post_views_total( $post_id ) {
			global $wpdb;

			$post_id = absint( $post_id );
			if ( $post_id <= 0 ) {
				return;
			}

			$table = self::get_daily_post_stats_table_name();
			$day   = current_time( 'Y-m-d' );

			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (day_date, post_id, view_count)
					 VALUES (%s, %d, 1)
					 ON DUPLICATE KEY UPDATE view_count = view_count + 1",
					$day,
					$post_id
				)
			);
		}

		/**
		 * Validate and normalize a YYYY-MM month string.
		 *
		 * @param string $month Month.
		 * @return string
		 */
		private function normalize_month_string( $month ) {
			$month = trim( (string) $month );
			if ( preg_match( '/^\d{4}\-\d{2}$/', $month ) ) {
				$dt = DateTime::createFromFormat( 'Y-m', $month );
				if ( $dt && $dt->format( 'Y-m' ) === $month ) {
					return $month;
				}
			}

			return wp_date( 'Y-m', current_time( 'timestamp' ) );
		}

		/**
		 * Get allowed dashboard months (current month + previous 11).
		 *
		 * @return array<int,string>
		 */
		private function get_dashboard_allowed_months() {
			$months  = array();
			$current = current_time( 'timestamp' );
			$base_dt = new DateTime( wp_date( 'Y-m-01 00:00:00', $current ) );

			for ( $i = 0; $i < 12; $i++ ) {
				$dt       = clone $base_dt;
				$interval = new DateInterval( 'P' . $i . 'M' );
				$dt->sub( $interval );
				$months[] = $dt->format( 'Y-m' );
			}

			return $months;
		}

		/**
		 * Check whether a month is within the dashboard browsing window.
		 *
		 * @param string $month Month (YYYY-MM).
		 * @return bool
		 */
		private function is_dashboard_month_allowed( $month ) {
			return in_array( $month, $this->get_dashboard_allowed_months(), true );
		}

		/**
		 * Get daily totals for a month.
		 *
		 * @param string $month Month in YYYY-MM.
		 * @return array
		 */
		private function get_month_daily_totals( $month ) {
			global $wpdb;

			$month = $this->normalize_month_string( $month );

			if ( ! $this->is_dashboard_month_allowed( $month ) ) {
				$month = wp_date( 'Y-m', current_time( 'timestamp' ) );
			}

			$tz    = wp_timezone();
			$start = new DateTime( $month . '-01 00:00:00', $tz );
			$end   = clone $start;
			$end->modify( 'first day of next month' );
			$last = clone $end;
			$last->modify( '-1 day' );
			$days  = (int) $last->format( 'j' );
			$table = self::get_daily_stats_table_name();

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT day_date, view_count
					 FROM {$table}
					 WHERE day_date >= %s AND day_date < %s
					 ORDER BY day_date ASC",
					$start->format( 'Y-m-d' ),
					$end->format( 'Y-m-d' )
				)
			);

			$map = array();
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$map[ (string) $row->day_date ] = (int) $row->view_count;
				}
			}

			$labels = array();
			$data   = array();
			$total  = 0;
			$max    = 0;

			for ( $day_num = 1; $day_num <= $days; $day_num++ ) {
				$date_str = $month . '-' . str_pad( (string) $day_num, 2, '0', STR_PAD_LEFT );
				$value    = isset( $map[ $date_str ] ) ? max( 0, (int) $map[ $date_str ] ) : 0;

				$labels[] = $day_num;
				$data[]   = $value;
				$total   += $value;
				if ( $value > $max ) {
					$max = $value;
				}
			}

			$allowed_months = $this->get_dashboard_allowed_months();
			$current_index  = array_search( $month, $allowed_months, true );
			$prev_month     = ( false !== $current_index && isset( $allowed_months[ $current_index + 1 ] ) ) ? $allowed_months[ $current_index + 1 ] : '';
			$next_month     = ( false !== $current_index && $current_index > 0 && isset( $allowed_months[ $current_index - 1 ] ) ) ? $allowed_months[ $current_index - 1 ] : '';
			$top_posts      = $this->get_month_top_posts( $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ), 8 );
			$prev_total     = $prev_month ? $this->get_month_total_views_sum( $prev_month ) : 0;
			$delta          = $total - $prev_total;
			$delta_percent  = ( $prev_total > 0 ) ? round( ( $delta / $prev_total ) * 100, 1 ) : ( $total > 0 ? 100 : 0 );
			$chart_scale    = $this->get_chart_scale_data( $max );
			$yoy_month      = '';
			$yoy_total      = 0;
			$yoy_delta      = 0;
			$yoy_percent    = 0;
			$yoy_available  = false;

			try {
				$yoy_dt = clone $start;
				$yoy_dt->sub( new DateInterval( 'P1Y' ) );
				$yoy_month = $yoy_dt->format( 'Y-m' );
				$yoy_total = $this->get_month_total_views_sum( $yoy_month );
				if ( $yoy_total > 0 ) {
					$yoy_available = true;
					$yoy_delta     = $total - $yoy_total;
					$yoy_percent   = round( ( $yoy_delta / $yoy_total ) * 100, 1 );
				}
			} catch ( Exception $e ) {
				unset( $e );
			}

			return array(
				'month'             => $month,
				'month_label'       => wp_date( 'F Y', $start->getTimestamp() ),
				'labels'            => $labels,
				'data'              => $data,
				'total'             => $total,
				'max'               => $max,
				'chart_scale_max'   => (int) $chart_scale['max'],
				'chart_ticks'       => (array) $chart_scale['ticks'],
				'days_in_month'     => $days,
				'prev_month'        => $prev_month,
				'next_month'        => $next_month,
				'prev_total'        => $prev_total,
				'delta'             => $delta,
				'delta_percent'     => $delta_percent,
				'yoy_month'         => $yoy_month,
				'yoy_total'         => $yoy_total,
				'yoy_delta'         => $yoy_delta,
				'yoy_delta_percent' => $yoy_percent,
				'yoy_available'     => $yoy_available,
				'top_posts'         => $top_posts,
				'allowed_months'    => $allowed_months,
				'has_history_data'  => ! empty( array_filter( $data ) ),
			);
		}

		/**
		 * Build chart scale/ticks from a highest value using a rounded 4-step scale.
		 *
		 * @param int $max_value Highest data value.
		 * @return array{max:int,ticks:array<int,int>}
		 */
		private function get_chart_scale_data( $max_value ) {
			$max_value = max( 0, (int) $max_value );
			if ( $max_value <= 0 ) {
				return array(
					'max'   => 4,
					'ticks' => array( 0, 1, 2, 3, 4 ),
				);
			}

			$magnitude = (int) pow( 10, max( 0, strlen( (string) $max_value ) - 1 ) );
			$step      = (int) ceil( $max_value / 4 );
			$step      = (int) max( 1, ceil( $step / $magnitude ) * $magnitude );
			$scale_max = $step * 4;

			return array(
				'max'   => $scale_max,
				'ticks' => array( 0, $step, $step * 2, $step * 3, $scale_max ),
			);
		}

		/**
		 * Get month total views sum from daily aggregate table.
		 *
		 * @param string $month Month in YYYY-MM.
		 * @return int
		 */
		private function get_month_total_views_sum( $month ) {
			global $wpdb;

			$month = $this->normalize_month_string( $month );
			$tz    = wp_timezone();
			$start = new DateTime( $month . '-01 00:00:00', $tz );
			$end   = clone $start;
			$end->modify( 'first day of next month' );
			$table = self::get_daily_stats_table_name();

			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(view_count),0)
					 FROM {$table}
					 WHERE day_date >= %s AND day_date < %s",
					$start->format( 'Y-m-d' ),
					$end->format( 'Y-m-d' )
				)
			);
		}

		/**
		 * Get summary totals for View Counter admin dashboards.
		 *
		 * @return array{total_views:int,tracked_posts:int}
		 */
		private function get_dashboard_summary_stats() {
			global $wpdb;

			$total_views = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(CAST(pm.meta_value AS UNSIGNED)),0)
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key = %s
					 AND p.post_status = 'publish'",
					self::META_KEY
				)
			);

			$tracked_posts = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT pm.post_id)
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key = %s
					 AND CAST(pm.meta_value AS UNSIGNED) > 0
					 AND p.post_status = 'publish'",
					self::META_KEY
				)
			);

			return array(
				'total_views'   => $total_views,
				'tracked_posts' => $tracked_posts,
			);
		}

		/**
		 * Get top posts by views in a date range using daily per-post aggregates.
		 *
		 * @param string $start_date Inclusive start date (Y-m-d).
		 * @param string $end_date Exclusive end date (Y-m-d).
		 * @param int    $limit Result limit.
		 * @return array<int,array<string,mixed>>
		 */
		private function get_month_top_posts( $start_date, $end_date, $limit = 8 ) {
			global $wpdb;

			$limit   = max( 1, min( 20, absint( $limit ) ) );
			$table   = self::get_daily_post_stats_table_name();
			$post_t  = $wpdb->posts;
			$enabled = (array) $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) );
			$enabled = array_values( array_filter( array_map( 'sanitize_key', $enabled ) ) );
			if ( empty( $enabled ) ) {
				return array();
			}

			$placeholders = implode( ',', array_fill( 0, count( $enabled ), '%s' ) );
			$sql          = "SELECT d.post_id, SUM(d.view_count) AS views
				FROM {$table} d
				INNER JOIN {$post_t} p ON p.ID = d.post_id
				WHERE d.day_date >= %s
				AND d.day_date < %s
				AND p.post_status = 'publish'
				AND p.post_type IN ({$placeholders})
				GROUP BY d.post_id
				ORDER BY views DESC
				LIMIT %d";

			$params = array_merge( array( $start_date, $end_date ), $enabled, array( $limit ) );
			$query  = $wpdb->prepare( $sql, $params );
			$rows   = $wpdb->get_results( $query );

			if ( empty( $rows ) ) {
				return array();
			}

			$items = array();
			foreach ( $rows as $row ) {
				$post_id = absint( $row->post_id );
				if ( $post_id <= 0 ) {
					continue;
				}

				$items[] = array(
					'id'    => $post_id,
					'title' => get_the_title( $post_id ),
					'url'   => get_permalink( $post_id ),
					'type'  => get_post_type( $post_id ),
					'views' => max( 0, (int) $row->views ),
				);
			}

			return $items;
		}

		/**
		 * Get month totals for the last 12 months.
		 *
		 * @return array<int,array{month:string,label:string,total:int}>
		 */
		private function get_last_12_month_totals() {
			$months = array_reverse( $this->get_dashboard_allowed_months() );
			$items  = array();

			foreach ( $months as $month ) {
				$items[] = array(
					'month' => $month,
					'label' => wp_date( 'M Y', strtotime( $month . '-01' ) ),
					'total' => $this->get_month_total_views_sum( $month ),
				);
			}

			return $items;
		}

		/**
		 * Get all-time top posts by total tracked views.
		 *
		 * @param int $limit Max rows.
		 * @return array<int,WP_Post>
		 */
		private function get_top_posts_all_time( $limit = 10 ) {
			$query = new WP_Query(
				array(
					'post_type'              => $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) ),
					'post_status'            => 'publish',
					'posts_per_page'         => max( 1, min( 20, absint( $limit ) ) ),
					'ignore_sticky_posts'    => true,
					'no_found_rows'          => true,
					'meta_key'               => self::META_KEY,
					'orderby'                => 'meta_value_num',
					'order'                  => 'DESC',
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			return is_array( $query->posts ) ? $query->posts : array();
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL

		/**
		 * Get post views count.
		 *
		 * @param int $post_id Post ID.
		 * @return int
		 */
		public function get_post_views( $post_id ) {
			return max( 0, (int) get_post_meta( absint( $post_id ), self::META_KEY, true ) );
		}

		/**
		 * Set post views count.
		 *
		 * @param int $post_id Post ID.
		 * @param int $count Count.
		 * @return void
		 */
		public function set_post_views( $post_id, $count ) {
			update_post_meta( absint( $post_id ), self::META_KEY, max( 0, (int) $count ) );
		}

		/**
		 * Shortcode renderer.
		 *
		 * @param array  $atts Shortcode attributes.
		 * @param string $content Enclosed content (unused).
		 * @return string
		 */
		public function shortcode_view_counter( $atts = array(), $content = '' ) {
			unset( $content );

			$atts = shortcode_atts(
				array(
					'post_id' => 0,
					'label'   => '',
					'format'  => '',
					'before'  => '',
					'after'   => '',
					'class'   => '',
				),
				(array) $atts,
				'view_counter'
			);

			$post_id = absint( $atts['post_id'] );
			if ( $post_id <= 0 ) {
				$post_id = get_the_ID() ? (int) get_the_ID() : 0;
			}
			if ( $post_id <= 0 ) {
				return '';
			}

			return $this->get_display_markup(
				$post_id,
				array(
					'label'  => (string) $atts['label'],
					'format' => (string) $atts['format'],
					'before' => (string) $atts['before'],
					'after'  => (string) $atts['after'],
					'class'  => (string) $atts['class'],
				)
			);
		}

		/**
		 * Render server-side block.
		 *
		 * @param array  $attributes Block attributes.
		 * @param string $content Inner content.
		 * @return string
		 */
		public function render_block( $attributes, $content = '' ) {
			unset( $content );

			$post_id = ! empty( $attributes['postId'] ) ? absint( $attributes['postId'] ) : 0;
			if ( $post_id <= 0 ) {
				$post_id = get_the_ID() ? (int) get_the_ID() : 0;
			}
			if ( $post_id <= 0 ) {
				return '';
			}

			return $this->get_display_markup(
				$post_id,
				array(
					'label'  => isset( $attributes['label'] ) ? (string) $attributes['label'] : '',
					'format' => isset( $attributes['format'] ) ? (string) $attributes['format'] : '',
				)
			);
		}

		/**
		 * Automatic display injection.
		 *
		 * @param string $content Post content.
		 * @return string
		 */
		public function filter_the_content( $content ) {
			if ( is_admin() || ! is_main_query() || ! in_the_loop() || ! is_singular() ) {
				return $content;
			}

			$post_id = get_the_ID();
			if ( ! $post_id ) {
				return $content;
			}

			$post_type = get_post_type( $post_id );
			if ( ! in_array( $post_type, (array) $this->get_setting( 'enabled_post_types', array() ), true ) ) {
				return $content;
			}

			$editor_badge = $this->get_frontend_editor_views_badge_markup( (int) $post_id );
			$position = $this->get_setting( 'display_position', 'none' );
			if ( 'none' === $position ) {
				return '' !== $editor_badge ? $editor_badge . $content : $content;
			}

			$markup = $this->get_display_markup( (int) $post_id );
			if ( '' === $markup ) {
				return '' !== $editor_badge ? $editor_badge . $content : $content;
			}

			if ( 'before' === $position ) {
				$prefix = '' !== $editor_badge ? $editor_badge : $markup;
				return $prefix . $content;
			}

			if ( 'after' === $position ) {
				return $editor_badge . $content . $markup;
			}

			return $content;
		}

		/**
		 * Build a front-end editor-only badge shown above content when logged in.
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		private function get_frontend_editor_views_badge_markup( $post_id ) {
			if ( ! is_user_logged_in() ) {
				return '';
			}

			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return '';
			}

			return $this->get_display_markup(
				$post_id,
				array(
					'label'  => __( 'View Counter', 'view-counter' ),
					'format' => '{label}: {count}',
					'class'  => 'vc-editor-view-badge-count',
					'before' => '<div class="vc-editor-view-badge" style="margin:0 0 12px;padding:10px 12px;border:1px solid #dcdcde;border-left:4px solid #2271b1;background:#f6f7f7;border-radius:4px;font-size:13px;line-height:1.4;">',
					'after'  => '<span style="margin-left:8px;color:#50575e;">' . esc_html__( '(visible only to logged-in editors)', 'view-counter' ) . '</span></div>',
				)
			);
		}

		/**
		 * Build display markup for a post count.
		 *
		 * @param int   $post_id Post ID.
		 * @param array $args Override display args.
		 * @return string
		 */
		public function get_display_markup( $post_id, $args = array() ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return '';
			}

			$count          = $this->get_post_views( $post_id );
			$formatted      = apply_filters( 'vc_format_count', number_format_i18n( $count ), $count );
			$default_label  = (string) $this->get_setting( 'display_label', __( 'Views', 'view-counter' ) );
			$default_format = (string) $this->get_setting( 'display_format', '{label}: {count}' );

			$args = wp_parse_args(
				$args,
				array(
					'label'  => $default_label,
					'format' => $default_format,
					'before' => '',
					'after'  => '',
					'class'  => '',
				)
			);

			$label  = '' !== trim( (string) $args['label'] ) ? (string) $args['label'] : $default_label;
			$format = '' !== trim( (string) $args['format'] ) ? (string) $args['format'] : $default_format;

			$text = strtr(
				$format,
				array(
					'{label}'     => $label,
					'{count}'     => $formatted,
					'{count_raw}' => (string) $count,
					'{post_id}'   => (string) absint( $post_id ),
				)
			);

			$class = 'vc-view-count';
			if ( ! empty( $args['class'] ) ) {
				$class .= ' ' . sanitize_html_class( (string) $args['class'] );
			}

			$markup = sprintf(
				'<span class="%1$s" data-post-id="%2$d">%3$s</span>',
				esc_attr( $class ),
				absint( $post_id ),
				esc_html( $text )
			);

			return (string) $args['before'] . $markup . (string) $args['after'];
		}

		/**
		 * Register admin menu pages (top-level dashboard + settings/imports).
		 *
		 * @return void
		 */
		public function admin_menu() {
			add_menu_page(
				__( 'View Counter', 'view-counter' ),
				__( 'View Counter', 'view-counter' ),
				'manage_options',
				'view-counter',
				array( $this, 'render_admin_page' ),
				'dashicons-visibility',
				58
			);

			add_submenu_page(
				'view-counter',
				__( 'Dashboard', 'view-counter' ),
				__( 'Dashboard', 'view-counter' ),
				'manage_options',
				'view-counter',
				array( $this, 'render_admin_page' )
			);
		}

		/**
		 * Single admin page router (tab-based).
		 *
		 * @return void
		 */
		public function render_admin_page() {
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- View routing only.
			if ( ! in_array( $tab, array( 'dashboard', 'reporting', 'settings', 'imports', 'usage', 'license' ), true ) ) {
				$tab = 'dashboard';
			}

			switch ( $tab ) {
				case 'reporting':
					$this->render_reporting_page();
					return;
				case 'settings':
					$this->render_settings_page();
					return;
				case 'imports':
					$this->render_imports_page();
					return;
				case 'usage':
					$this->render_usage_page();
					return;
				case 'license':
					$this->render_license_page();
					return;
				case 'dashboard':
				default:
					$this->render_admin_dashboard_page();
					return;
			}
		}

		/**
		 * Render tab navigation for View Counter admin pages.
		 *
		 * @param string $active Active tab slug.
		 * @return void
		 */
		private function render_admin_tabs( $active ) {
			$tabs = array(
				'dashboard' => __( 'Dashboard', 'view-counter' ),
				'reporting' => __( 'Reporting', 'view-counter' ),
				'settings'  => __( 'Settings', 'view-counter' ),
				'imports'   => __( 'Imports', 'view-counter' ),
				'usage'     => __( 'Usage', 'view-counter' ),
				'license'   => __( 'License', 'view-counter' ),
			);

			echo '<nav class="nav-tab-wrapper" style="margin-bottom:16px;">';
			foreach ( $tabs as $tab_slug => $label ) {
				$url   = add_query_arg(
					array(
						'page' => 'view-counter',
						'tab'  => $tab_slug,
					),
					admin_url( 'admin.php' )
				);
				$class = 'nav-tab' . ( $active === $tab_slug ? ' nav-tab-active' : '' );
				echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
			}
			echo '</nav>';
			$this->render_admin_status_strip();
		}

		/**
		 * Render a persistent status strip beneath plugin tabs.
		 *
		 * @return void
		 */
		private function render_admin_status_strip() {
			$summary       = $this->get_dashboard_summary_stats();
			$current_month = $this->get_month_daily_totals( wp_date( 'Y-m', time() ) );
			$mode          = (string) $this->get_setting( 'counting_mode', 'php' );

			$mode_labels = array(
				'php'  => __( 'PHP', 'view-counter' ),
				'js'   => __( 'JavaScript', 'view-counter' ),
				'rest' => __( 'REST API', 'view-counter' ),
			);
			$mode_label = isset( $mode_labels[ $mode ] ) ? $mode_labels[ $mode ] : strtoupper( $mode );
			?>
			<div style="display:flex;gap:10px;flex-wrap:wrap;margin:0 0 16px;">
				<div style="background:#fff;border:1px solid #dcdcde;padding:8px 10px;min-width:160px;">
					<div style="color:#50575e;font-size:11px;"><?php echo esc_html__( 'Current Month Views', 'view-counter' ); ?></div>
					<div style="font-weight:600;font-size:16px;"><?php echo esc_html( number_format_i18n( (int) $current_month['total'] ) ); ?></div>
				</div>
				<div style="background:#fff;border:1px solid #dcdcde;padding:8px 10px;min-width:160px;">
					<div style="color:#50575e;font-size:11px;"><?php echo esc_html__( 'Total Tracked Views', 'view-counter' ); ?></div>
					<div style="font-weight:600;font-size:16px;"><?php echo esc_html( number_format_i18n( (int) $summary['total_views'] ) ); ?></div>
				</div>
				<div style="background:#fff;border:1px solid #dcdcde;padding:8px 10px;min-width:160px;">
					<div style="color:#50575e;font-size:11px;"><?php echo esc_html__( 'Tracking Mode', 'view-counter' ); ?></div>
					<div style="font-weight:600;font-size:16px;"><?php echo esc_html( (string) $mode_label ); ?></div>
				</div>
				<div style="background:#fff;border:1px solid #dcdcde;padding:8px 10px;min-width:160px;">
					<div style="color:#50575e;font-size:11px;"><?php echo esc_html__( 'Tracked Posts', 'view-counter' ); ?></div>
					<div style="font-weight:600;font-size:16px;"><?php echo esc_html( number_format_i18n( (int) $summary['tracked_posts'] ) ); ?></div>
				</div>
			</div>
			<?php
		}

		/**
		 * Render plugin dashboard page (expanded stats and charts).
		 *
		 * @return void
		 */
		public function render_admin_dashboard_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$current_month = wp_date( 'Y-m', time() );
			$month_data     = $this->get_month_daily_totals( $current_month );
			$summary        = $this->get_dashboard_summary_stats();
			$monthly_trend  = $this->get_last_12_month_totals();
			$all_time_top   = $this->get_top_posts_all_time( 10 );
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'View Counter Dashboard', 'view-counter' ); ?></h1>
				<p><?php echo esc_html__( 'Expanded post view analytics powered by local WordPress data.', 'view-counter' ); ?></p>
				<?php $this->render_admin_tabs( 'dashboard' ); ?>

				<div class="vc-admin-cards" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:16px 0;">
					<div class="vc-admin-card" style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<div style="color:#50575e;font-size:12px;"><?php echo esc_html__( 'Total Tracked Views', 'view-counter' ); ?></div>
						<div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( $summary['total_views'] ) ); ?></div>
					</div>
					<div class="vc-admin-card" style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<div style="color:#50575e;font-size:12px;"><?php echo esc_html__( 'This Month', 'view-counter' ); ?></div>
						<div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $month_data['total'] ) ); ?></div>
					</div>
					<div class="vc-admin-card" style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<div style="color:#50575e;font-size:12px;"><?php echo esc_html__( 'Tracked Posts', 'view-counter' ); ?></div>
						<div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( $summary['tracked_posts'] ) ); ?></div>
					</div>
					<div class="vc-admin-card" style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<div style="color:#50575e;font-size:12px;"><?php echo esc_html__( 'Best Day (Current Month)', 'view-counter' ); ?></div>
						<div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $month_data['max'] ) ); ?></div>
					</div>
				</div>

				<div style="background:#fff;border:1px solid #dcdcde;padding:12px;margin-bottom:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Monthly Detail', 'view-counter' ); ?></h2>
					<?php $this->render_dashboard_monthly_graph( 'admin' ); ?>
				</div>

				<div style="display:grid;grid-template-columns:2fr 1fr;gap:16px;">
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<h2 style="margin-top:0;"><?php echo esc_html__( 'Last 12 Months Trend', 'view-counter' ); ?></h2>
						<?php $this->render_admin_monthly_trend_chart( $monthly_trend ); ?>
					</div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<h2 style="margin-top:0;"><?php echo esc_html__( 'All-Time Top Content', 'view-counter' ); ?></h2>
						<?php $this->render_admin_top_posts_list( $all_time_top ); ?>
					</div>
				</div>
			</div>
			<?php
		}

		/**
		 * Render settings page.
		 *
		 * @return void
		 */
		public function render_settings_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$settings       = $this->get_settings();
			$post_types     = get_post_types( array( 'public' => true ), 'objects' );
			$editable_roles = function_exists( 'get_editable_roles' ) ? get_editable_roles() : array();
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'View Counter', 'view-counter' ); ?></h1>
				<p><?php echo esc_html__( 'Simple, fast, privacy-first post view tracking that runs entirely in WordPress.', 'view-counter' ); ?></p>
				<?php $this->render_admin_tabs( 'settings' ); ?>

				<h2><?php echo esc_html__( 'Settings', 'view-counter' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="vc_save_settings" />
					<?php wp_nonce_field( 'vc_save_settings', 'vc_settings_nonce' ); ?>
					<table class="form-table" role="presentation">
						<tbody>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Enabled Post Types', 'view-counter' ); ?></th>
								<td>
									<?php foreach ( $post_types as $post_type ) : ?>
										<label style="display:block;margin-bottom:4px;">
											<input type="checkbox" name="vc_settings[enabled_post_types][]" value="<?php echo esc_attr( $post_type->name ); ?>" <?php checked( in_array( $post_type->name, (array) $settings['enabled_post_types'], true ) ); ?> />
											<?php echo esc_html( $post_type->labels->singular_name ); ?> <code><?php echo esc_html( $post_type->name ); ?></code>
										</label>
									<?php endforeach; ?>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Counting Mode', 'view-counter' ); ?></th>
								<td>
									<select name="vc_settings[counting_mode]">
										<option value="php" <?php selected( $settings['counting_mode'], 'php' ); ?>><?php echo esc_html__( 'PHP (server-side)', 'view-counter' ); ?></option>
										<option value="js" <?php selected( $settings['counting_mode'], 'js' ); ?>><?php echo esc_html__( 'JavaScript (admin-ajax)', 'view-counter' ); ?></option>
										<option value="rest" <?php selected( $settings['counting_mode'], 'rest' ); ?>><?php echo esc_html__( 'REST API (front-end fetch)', 'view-counter' ); ?></option>
									</select>
									<p class="description"><?php echo esc_html__( 'Use PHP for no front-end request, or JS/REST for better page-cache compatibility.', 'view-counter' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Count Interval (minutes)', 'view-counter' ); ?></th>
								<td>
									<input type="number" min="0" max="10080" name="vc_settings[count_interval]" value="<?php echo esc_attr( (int) $settings['count_interval'] ); ?>" class="small-text" />
									<p class="description"><?php echo esc_html__( 'Prevent recounting the same visitor for the same post within this window. Set 0 to disable interval cookie.', 'view-counter' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Exclusions', 'view-counter' ); ?></th>
								<td>
									<label style="display:block;margin-bottom:6px;">
										<input type="checkbox" name="vc_settings[exclude_bots]" value="1" <?php checked( (int) $settings['exclude_bots'], 1 ); ?> />
										<?php echo esc_html__( 'Exclude bots/crawlers (user-agent based)', 'view-counter' ); ?>
									</label>
									<label style="display:block;margin-bottom:6px;">
										<input type="checkbox" name="vc_settings[exclude_logged_in]" value="1" <?php checked( (int) $settings['exclude_logged_in'], 1 ); ?> />
										<?php echo esc_html__( 'Exclude all logged-in users', 'view-counter' ); ?>
									</label>
									<div style="margin:8px 0;">
										<strong><?php echo esc_html__( 'Exclude specific roles', 'view-counter' ); ?></strong>
										<?php foreach ( $editable_roles as $role_key => $role_data ) : ?>
											<label style="display:block;margin-top:4px;">
												<input type="checkbox" name="vc_settings[exclude_roles][]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, (array) $settings['exclude_roles'], true ) ); ?> />
												<?php echo esc_html( translate_user_role( $role_data['name'] ) ); ?> <code><?php echo esc_html( $role_key ); ?></code>
											</label>
										<?php endforeach; ?>
									</div>
									<div style="margin-top:10px;">
										<label for="vc-exclude-ips"><strong><?php echo esc_html__( 'Exclude IPs / CIDR ranges', 'view-counter' ); ?></strong></label><br />
										<textarea id="vc-exclude-ips" name="vc_settings[exclude_ips]" rows="5" cols="60" class="large-text code"><?php echo esc_textarea( (string) $settings['exclude_ips'] ); ?></textarea>
										<p class="description"><?php echo esc_html__( 'One per line or comma-separated. Supports exact IPs and CIDR (e.g. 203.0.113.10 or 203.0.113.0/24).', 'view-counter' ); ?></p>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Display', 'view-counter' ); ?></th>
								<td>
									<label for="vc-display-position"><?php echo esc_html__( 'Automatic display position', 'view-counter' ); ?></label><br />
									<select id="vc-display-position" name="vc_settings[display_position]">
										<option value="none" <?php selected( $settings['display_position'], 'none' ); ?>><?php echo esc_html__( 'Manual only (shortcode/block)', 'view-counter' ); ?></option>
										<option value="before" <?php selected( $settings['display_position'], 'before' ); ?>><?php echo esc_html__( 'Before content', 'view-counter' ); ?></option>
										<option value="after" <?php selected( $settings['display_position'], 'after' ); ?>><?php echo esc_html__( 'After content', 'view-counter' ); ?></option>
									</select>
									<p style="margin-top:10px;">
										<label for="vc-display-label"><?php echo esc_html__( 'Label', 'view-counter' ); ?></label><br />
										<input id="vc-display-label" type="text" name="vc_settings[display_label]" value="<?php echo esc_attr( (string) $settings['display_label'] ); ?>" class="regular-text" />
									</p>
									<p>
										<label for="vc-display-format"><?php echo esc_html__( 'Format', 'view-counter' ); ?></label><br />
										<input id="vc-display-format" type="text" name="vc_settings[display_format]" value="<?php echo esc_attr( (string) $settings['display_format'] ); ?>" class="large-text code" />
										<span class="description"><?php echo esc_html__( 'Tokens: {label}, {count}, {count_raw}, {post_id}', 'view-counter' ); ?></span>
									</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php echo esc_html__( 'Admin UI', 'view-counter' ); ?></th>
								<td>
									<label style="display:block;margin-bottom:6px;">
										<input type="checkbox" name="vc_settings[show_admin_column]" value="1" <?php checked( (int) $settings['show_admin_column'], 1 ); ?> />
										<?php echo esc_html__( 'Show sortable "Views" column in post lists', 'view-counter' ); ?>
									</label>
									<label style="display:block;margin-bottom:6px;">
										<input type="checkbox" name="vc_settings[show_dashboard]" value="1" <?php checked( (int) $settings['show_dashboard'], 1 ); ?> />
										<?php echo esc_html__( 'Show dashboard stats widget', 'view-counter' ); ?>
									</label>
									<label for="vc-top-limit"><?php echo esc_html__( 'Dashboard top items limit', 'view-counter' ); ?></label><br />
									<input id="vc-top-limit" type="number" min="1" max="50" name="vc_settings[top_limit]" value="<?php echo esc_attr( (int) $settings['top_limit'] ); ?>" class="small-text" />
								</td>
							</tr>
						</tbody>
					</table>
					<?php submit_button( __( 'Save Settings', 'view-counter' ) ); ?>
				</form>
			</div>
			<?php
		}

		/**
		 * Render Imports admin page.
		 *
		 * @return void
		 */
		public function render_imports_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'View Counter Imports', 'view-counter' ); ?></h1>
				<p><?php echo esc_html__( 'Import totals and historical data from other WordPress view tracking plugins.', 'view-counter' ); ?></p>
				<?php $this->render_admin_tabs( 'imports' ); ?>

				<h2><?php echo esc_html__( 'Import Existing View Counts', 'view-counter' ); ?></h2>
				<p><?php echo esc_html__( 'One-click import attempts to copy counts into View Counter post meta. Imports use a safe merge strategy (keeps the larger count). Use dry run to preview results without writing.', 'view-counter' ); ?></p>
				<?php $this->render_import_diagnostics_panel(); ?>
				<?php $this->render_import_forms(); ?>
			</div>
			<?php
		}

		/**
		 * Render Usage admin page.
		 *
		 * @return void
		 */
		public function render_usage_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'View Counter Usage', 'view-counter' ); ?></h1>
				<p><?php echo esc_html__( 'Shortcodes, blocks, developer helpers, and API endpoints for displaying and querying views.', 'view-counter' ); ?></p>
				<?php $this->render_admin_tabs( 'usage' ); ?>
				<?php $this->render_usage_section(); ?>
			</div>
			<?php
		}

		/**
		 * Render License / Upgrade tab.
		 *
		 * @return void
		 */
		public function render_license_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$pro_installed = class_exists( 'VC_Pro_License_Manager' );
			$license       = array();
			$status_code   = 'inactive';
			$status_label  = __( 'Inactive', 'view-counter' );

			if ( $pro_installed ) {
				$license = (array) VC_Pro_License_Manager::instance()->get_status();
				$status_code = sanitize_key( (string) ( $license['status'] ?? 'inactive' ) );
				$status_labels = array(
					'valid'       => __( 'Active', 'view-counter' ),
					'expired'     => __( 'Expired', 'view-counter' ),
					'invalid'     => __( 'Invalid', 'view-counter' ),
					'deactivated' => __( 'Deactivated', 'view-counter' ),
					'error'       => __( 'Check failed', 'view-counter' ),
					'inactive'    => __( 'Inactive', 'view-counter' ),
				);
				$status_label = isset( $status_labels[ $status_code ] ) ? $status_labels[ $status_code ] : ucfirst( $status_code );
			}

			$pro_license_url = admin_url( 'admin.php?page=view-counter-pro-license' );
			$upgrade_urls    = apply_filters(
				'vc_pro_upgrade_urls',
				array(
					'single'  => '#',
					'multi'   => '#',
					'agency'  => '#',
					'pricing' => '#',
				)
			);
			$account_url = (string) apply_filters( 'vc_pro_account_url', '#' );
			$plans       = $this->get_license_plan_matrix_rows();
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'View Counter License & Plans', 'view-counter' ); ?></h1>
				<p><?php echo esc_html__( 'Upgrade to View Counter Pro for advanced reporting, scheduled reports, branded exports, and large migration tools.', 'view-counter' ); ?></p>
				<?php $this->render_admin_tabs( 'license' ); ?>

				<div style="display:grid;grid-template-columns:1.3fr 1fr;gap:16px;align-items:start;">
					<div style="background:#fff;border:1px solid #dcdcde;padding:16px;">
						<h2 style="margin-top:0;"><?php echo esc_html__( 'License Status', 'view-counter' ); ?></h2>
						<?php if ( $pro_installed ) : ?>
							<p>
								<strong><?php echo esc_html__( 'Pro Add-on', 'view-counter' ); ?>:</strong>
								<span style="color:#008a20;"><?php echo esc_html__( 'Installed', 'view-counter' ); ?></span>
							</p>
							<p>
								<strong><?php echo esc_html__( 'Status', 'view-counter' ); ?>:</strong>
								<code><?php echo esc_html( (string) $status_code ); ?></code>
								(<?php echo esc_html( (string) $status_label ); ?>)
							</p>
							<p><strong><?php echo esc_html__( 'Plan', 'view-counter' ); ?>:</strong> <code><?php echo esc_html( (string) ( $license['plan'] ?? '—' ) ); ?></code></p>
							<p><strong><?php echo esc_html__( 'Expires', 'view-counter' ); ?>:</strong> <?php echo esc_html( ! empty( $license['expires_at'] ) ? (string) $license['expires_at'] : '—' ); ?></p>
							<p>
								<a class="button button-primary" href="<?php echo esc_url( $pro_license_url ); ?>">
									<?php echo esc_html__( 'Activate / Manage License', 'view-counter' ); ?>
								</a>
								<a class="button" href="<?php echo esc_url( $account_url ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html__( 'Account Portal', 'view-counter' ); ?>
								</a>
							</p>
							<?php if ( ! empty( $license['message'] ) ) : ?>
								<p class="description"><?php echo esc_html( (string) $license['message'] ); ?></p>
							<?php endif; ?>
						<?php else : ?>
							<p><?php echo esc_html__( 'The Pro add-on is not currently installed/active.', 'view-counter' ); ?></p>
							<p class="description"><?php echo esc_html__( 'Install and activate View Counter Pro, then return here to enter and activate your license key.', 'view-counter' ); ?></p>
							<p>
								<a class="button button-primary" href="<?php echo esc_url( (string) ( $upgrade_urls['pricing'] ?? '#' ) ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html__( 'View Plans / Upgrade', 'view-counter' ); ?>
								</a>
								<a class="button" href="<?php echo esc_url( admin_url( 'plugin-install.php?s=View%20Counter%20Pro&tab=search&type=term' ) ); ?>">
									<?php echo esc_html__( 'Install Pro Add-on', 'view-counter' ); ?>
								</a>
							</p>
						<?php endif; ?>
					</div>

					<div style="background:#fff;border:1px solid #dcdcde;padding:16px;">
						<h2 style="margin-top:0;"><?php echo esc_html__( 'Plans', 'view-counter' ); ?></h2>
						<p style="margin:0 0 8px;"><strong><?php echo esc_html__( 'Single', 'view-counter' ); ?></strong> — <?php echo esc_html__( '1 site license', 'view-counter' ); ?></p>
						<p style="margin:0 0 8px;"><strong><?php echo esc_html__( 'Multi', 'view-counter' ); ?></strong> — <?php echo esc_html__( '5 site license', 'view-counter' ); ?></p>
						<p style="margin:0 0 12px;"><strong><?php echo esc_html__( 'Agency', 'view-counter' ); ?></strong> — <?php echo esc_html__( 'Unlimited sites', 'view-counter' ); ?></p>
						<div style="display:grid;gap:8px;">
							<a class="button button-primary" href="<?php echo esc_url( (string) ( $upgrade_urls['single'] ?? '#' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Upgrade: Single', 'view-counter' ); ?></a>
							<a class="button" href="<?php echo esc_url( (string) ( $upgrade_urls['multi'] ?? '#' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Upgrade: Multi', 'view-counter' ); ?></a>
							<a class="button" href="<?php echo esc_url( (string) ( $upgrade_urls['agency'] ?? '#' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Upgrade: Agency', 'view-counter' ); ?></a>
						</div>
						<p class="description" style="margin-top:12px;">
							<?php echo esc_html__( 'Use the filters vc_pro_upgrade_urls and vc_pro_account_url to connect these buttons to your sales website and customer portal.', 'view-counter' ); ?>
						</p>
					</div>
				</div>

				<div style="background:#fff;border:1px solid #dcdcde;padding:16px;margin-top:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Free vs Pro Comparison', 'view-counter' ); ?></h2>
					<div style="overflow:auto;">
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Feature', 'view-counter' ); ?></th>
									<th><?php echo esc_html__( 'Free', 'view-counter' ); ?></th>
									<th><?php echo esc_html__( 'Single (1 site)', 'view-counter' ); ?></th>
									<th><?php echo esc_html__( 'Multi (5 sites)', 'view-counter' ); ?></th>
									<th><?php echo esc_html__( 'Agency (Unlimited)', 'view-counter' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $plans as $row ) : ?>
									<tr>
										<td><?php echo esc_html( (string) $row['feature'] ); ?></td>
										<td><?php echo esc_html( (string) $row['free'] ); ?></td>
										<td><?php echo esc_html( (string) $row['single'] ); ?></td>
										<td><?php echo esc_html( (string) $row['multi'] ); ?></td>
										<td><?php echo esc_html( (string) $row['agency'] ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>
			<?php
		}

		/**
		 * Build the free/pro plan comparison rows for the License tab.
		 *
		 * @return array<int,array<string,string>>
		 */
		private function get_license_plan_matrix_rows() {
			return array(
				array(
					'feature' => __( 'Core view tracking (PHP / JS / REST)', 'view-counter' ),
					'free'    => __( 'Yes', 'view-counter' ),
					'single'  => __( 'Yes', 'view-counter' ),
					'multi'   => __( 'Yes', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
				array(
					'feature' => __( 'Basic dashboard + basic reporting', 'view-counter' ),
					'free'    => __( 'Yes', 'view-counter' ),
					'single'  => __( 'Yes', 'view-counter' ),
					'multi'   => __( 'Yes', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
				array(
					'feature' => __( 'Advanced reporting filters & breakdowns', 'view-counter' ),
					'free'    => __( 'No', 'view-counter' ),
					'single'  => __( 'Yes', 'view-counter' ),
					'multi'   => __( 'Yes', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
				array(
					'feature' => __( 'Scheduled email reports', 'view-counter' ),
					'free'    => __( 'No', 'view-counter' ),
					'single'  => __( 'Yes', 'view-counter' ),
					'multi'   => __( 'Yes', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
				array(
					'feature' => __( 'Branded PDF reports (logo/company/footer)', 'view-counter' ),
					'free'    => __( 'No', 'view-counter' ),
					'single'  => __( 'Yes', 'view-counter' ),
					'multi'   => __( 'Yes', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
				array(
					'feature' => __( 'Historical imports (1y / 2y / Everything)', 'view-counter' ),
					'free'    => __( 'No (recent only)', 'view-counter' ),
					'single'  => __( 'Yes', 'view-counter' ),
					'multi'   => __( 'Yes', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
				array(
					'feature' => __( 'Site activations included', 'view-counter' ),
					'free'    => __( 'Unlimited (free plugin)', 'view-counter' ),
					'single'  => '1',
					'multi'   => '5',
					'agency'  => __( 'Unlimited', 'view-counter' ),
				),
				array(
					'feature' => __( 'Priority support', 'view-counter' ),
					'free'    => __( 'No', 'view-counter' ),
					'single'  => __( 'Standard', 'view-counter' ),
					'multi'   => __( 'Priority', 'view-counter' ),
					'agency'  => __( 'Priority', 'view-counter' ),
				),
				array(
					'feature' => __( 'White-label / client branding presets', 'view-counter' ),
					'free'    => __( 'No', 'view-counter' ),
					'single'  => __( 'No', 'view-counter' ),
					'multi'   => __( 'No', 'view-counter' ),
					'agency'  => __( 'Yes', 'view-counter' ),
				),
			);
		}

		/**
		 * Render importer action forms.
		 *
		 * @return void
		 */
		private function render_import_forms() {
			$all_window_options      = $this->get_import_window_options();
			$window_options          = $this->get_available_import_window_options();
			$can_advanced_imports    = $this->is_premium_feature_enabled( 'advanced_imports' );
			$historical_import_slugs = array( 'post-views-counter', 'statify-daily-history' );
			?>
			<div style="display:flex;gap:12px;flex-wrap:wrap;">
				<?php
				foreach ( array(
					'wp-postviews'          => 'WP-PostViews',
					'post-views-counter'    => 'Post Views Counter (totals + history)',
					'statify'               => 'Statify (All-time counts)',
					'statify-daily-history' => 'Statify (Daily history, last 12 months)',
					'page-views-count'      => 'Page Views Count',
				) as $slug => $label ) :
					$uses_history_window = in_array( $slug, $historical_import_slugs, true );
					?>
					<div style="border:1px solid #ddd;padding:12px;background:#fff;min-width:260px;">
						<p style="margin:0 0 8px;"><strong><?php echo esc_html( $label ); ?></strong></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px;">
							<input type="hidden" name="action" value="vc_run_import" />
							<input type="hidden" name="source" value="<?php echo esc_attr( $slug ); ?>" />
							<?php if ( $uses_history_window ) : ?>
								<p style="margin:0 0 8px;">
									<label style="display:block;font-size:12px;color:#50575e;margin-bottom:4px;"><?php echo esc_html__( 'History range', 'view-counter' ); ?></label>
									<select name="window">
										<?php foreach ( $window_options as $window_value => $window_label ) : ?>
											<option value="<?php echo esc_attr( $window_value ); ?>"><?php echo esc_html( $window_label ); ?></option>
										<?php endforeach; ?>
									</select>
								</p>
							<?php else : ?>
								<input type="hidden" name="window" value="all" />
								<p class="description" style="margin:0 0 8px;"><?php echo esc_html__( 'Imports totals only (no historical daily range in this source).', 'view-counter' ); ?></p>
							<?php endif; ?>
							<?php wp_nonce_field( 'vc_run_import_' . $slug, 'vc_import_nonce' ); ?>
							<?php submit_button( __( 'Run Import', 'view-counter' ), 'secondary', 'submit', false ); ?>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
							<input type="hidden" name="action" value="vc_test_import" />
							<input type="hidden" name="source" value="<?php echo esc_attr( $slug ); ?>" />
							<?php if ( $uses_history_window ) : ?>
								<p style="margin:0 0 8px;">
									<label style="display:block;font-size:12px;color:#50575e;margin-bottom:4px;"><?php echo esc_html__( 'History range', 'view-counter' ); ?></label>
									<select name="window">
										<?php foreach ( $window_options as $window_value => $window_label ) : ?>
											<option value="<?php echo esc_attr( $window_value ); ?>"><?php echo esc_html( $window_label ); ?></option>
										<?php endforeach; ?>
									</select>
								</p>
							<?php else : ?>
								<input type="hidden" name="window" value="all" />
								<p class="description" style="margin:0 0 8px;"><?php echo esc_html__( 'Imports totals only (no historical daily range in this source).', 'view-counter' ); ?></p>
							<?php endif; ?>
							<?php wp_nonce_field( 'vc_run_import_' . $slug, 'vc_import_nonce' ); ?>
							<?php submit_button( __( 'Test Import (dry run)', 'view-counter' ), 'small', 'submit', false ); ?>
						</form>
						<p class="description" style="margin:8px 0 0;">
							<?php
							echo esc_html(
								$uses_history_window
									? __( 'Range limits historical/daily rows for supported importers. All-time totals may still be imported when available.', 'view-counter' )
									: __( 'This source imports totals/counts only.', 'view-counter' )
							);
							?>
						</p>
						<?php if ( $uses_history_window && ! $can_advanced_imports ) : ?>
							<p class="description" style="margin:6px 0 0;color:#646970;">
								<?php
								printf(
									/* translators: %s: maximum free history range label */
									esc_html__( 'Free version imports recent history only (up to %s). Upgrade to Pro for full historical imports, including Everything.', 'view-counter' ),
									esc_html( $all_window_options['6m'] )
								);
								?>
							</p>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
			<?php if ( ! $can_advanced_imports ) : ?>
				<div style="margin-top:12px;">
					<?php $this->render_pro_locked_panel( __( 'Full Historical Imports', 'view-counter' ), __( 'Unlock last year, last 2 years, and everything import windows for historical migrations, plus future batched/resumable import tools.', 'view-counter' ), 'advanced_imports' ); ?>
				</div>
			<?php endif; ?>
			<?php
		}

		/**
		 * Get import history window options.
		 *
		 * @return array<string,string>
		 */
		private function get_import_window_options() {
			return array(
				'1m'  => __( 'Last month', 'view-counter' ),
				'3m'  => __( 'Last 3 months', 'view-counter' ),
				'6m'  => __( 'Last 6 months', 'view-counter' ),
				'12m' => __( 'Last year', 'view-counter' ),
				'24m' => __( 'Last 2 years', 'view-counter' ),
				'all' => __( 'Everything', 'view-counter' ),
			);
		}

		/**
		 * Get import history window options available in the current license state.
		 *
		 * @return array<string,string>
		 */
		private function get_available_import_window_options() {
			$options = $this->get_import_window_options();
			if ( $this->is_premium_feature_enabled( 'advanced_imports' ) ) {
				return $options;
			}

			return array_intersect_key(
				$options,
				array(
					'1m' => true,
					'3m' => true,
					'6m' => true,
				)
			);
		}

		/**
		 * Sanitize import history window.
		 *
		 * @param string $window Requested window.
		 * @return string
		 */
		private function sanitize_import_window( $window ) {
			$window  = sanitize_key( (string) $window );
			$options = array_keys( $this->get_import_window_options() );

			if ( ! in_array( $window, $options, true ) ) {
				$window = 'all';
			}

			return $window;
		}

		/**
		 * Whether an importer supports historical range limiting.
		 *
		 * @param string $source Import source slug.
		 * @return bool
		 */
		private function import_source_supports_history_window( $source ) {
			return in_array( (string) $source, array( 'post-views-counter', 'statify-daily-history' ), true );
		}

		/**
		 * Enforce import window limits for the current license.
		 *
		 * Free version keeps historical imports to recent windows only.
		 *
		 * @param string $source Import source slug.
		 * @param string $window Requested window slug.
		 * @return array<string,mixed>
		 */
		private function constrain_import_window_by_license( $source, $window ) {
			$window = $this->sanitize_import_window( $window );
			$source = sanitize_key( (string) $source );

			if ( ! $this->import_source_supports_history_window( $source ) ) {
				return array(
					'window'      => $window,
					'downgraded'  => false,
					'requested'   => $window,
				);
			}

			if ( $this->is_premium_feature_enabled( 'advanced_imports' ) ) {
				return array(
					'window'      => $window,
					'downgraded'  => false,
					'requested'   => $window,
				);
			}

			$allowed = array( '1m', '3m', '6m' );
			if ( in_array( $window, $allowed, true ) ) {
				return array(
					'window'      => $window,
					'downgraded'  => false,
					'requested'   => $window,
				);
			}

			return array(
				'window'      => '6m',
				'downgraded'  => true,
				'requested'   => $window,
			);
		}

		/**
		 * Get month count for an import history window.
		 *
		 * @param string $window Window slug.
		 * @return int
		 */
		private function get_import_window_months( $window ) {
			switch ( $window ) {
				case '1m':
					return 1;
				case '3m':
					return 3;
				case '6m':
					return 6;
				case '12m':
					return 12;
				case '24m':
					return 24;
			}

			return 0;
		}

		/**
		 * Get a YYYY-MM-DD lower-bound date for an import history window.
		 *
		 * @param string $window Window slug.
		 * @return string Empty string means no lower bound.
		 */
		private function get_import_window_start_ymd( $window ) {
			$months = $this->get_import_window_months( $window );
			if ( $months <= 0 ) {
				return '';
			}

			try {
				$tz    = wp_timezone();
				$start = new DateTime( 'today', $tz );
				$start->sub( new DateInterval( 'P' . $months . 'M' ) );
				return $start->format( 'Y-m-d' );
			} catch ( Exception $e ) {
				return '';
			}
		}

		/**
		 * Render usage/help section.
		 *
		 * @return void
		 */
		private function render_usage_section() {
			?>
			<h2><?php echo esc_html__( 'Display Views', 'view-counter' ); ?></h2>
			<p><strong><?php echo esc_html__( 'Shortcode', 'view-counter' ); ?>:</strong> <code>[view_counter]</code>, <code>[view_counter post_id="123" format="{count} views"]</code></p>
			<p><strong><?php echo esc_html__( 'Block', 'view-counter' ); ?>:</strong> <code>view-counter/count</code> (dynamic render callback registered).</p>

			<h2><?php echo esc_html__( 'Developer Queries', 'view-counter' ); ?></h2>
			<p><strong><?php echo esc_html__( 'Order by views', 'view-counter' ); ?>:</strong> <code>'orderby' =&gt; 'view_counter_views'</code> or <code>'vc_orderby_views' =&gt; 1</code></p>
			<p><strong><?php echo esc_html__( 'Helper functions', 'view-counter' ); ?>:</strong> <code>vc_get_post_views()</code>, <code>vc_set_post_views()</code>, <code>vc_increment_post_views()</code>, <code>vc_get_most_viewed_posts()</code></p>

			<h2><?php echo esc_html__( 'REST API', 'view-counter' ); ?></h2>
			<p><code><?php echo esc_html( rest_url( self::REST_NAMESPACE . '/track' ) ); ?></code></p>
			<p><code><?php echo esc_html( rest_url( self::REST_NAMESPACE . '/posts/{id}' ) ); ?></code></p>
			<p><code><?php echo esc_html( rest_url( self::REST_NAMESPACE . '/top' ) ); ?></code></p>
			<p><code><?php echo esc_html( rest_url( self::REST_NAMESPACE . '/dashboard/month?month=YYYY-MM' ) ); ?></code></p>

			<h2><?php echo esc_html__( 'Notes', 'view-counter' ); ?></h2>
			<p class="description"><?php echo esc_html__( 'Translation-ready via the view-counter text domain; compatible with multilingual plugins because counts are stored per post ID.', 'view-counter' ); ?></p>
			<?php
		}

		/**
		 * Handle settings save.
		 *
		 * @return void
		 */
		public function handle_save_settings() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do that.', 'view-counter' ) );
			}

			check_admin_referer( 'vc_save_settings', 'vc_settings_nonce' );

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_settings() after nonce/capability checks.
			$raw = isset( $_POST['vc_settings'] ) ? wp_unslash( $_POST['vc_settings'] ) : array();
			if ( ! is_array( $raw ) ) {
				$raw = array();
			}

			$settings       = $this->sanitize_settings( $raw, true );
			$this->settings = $settings;
			update_option( self::OPTION_KEY, $settings );

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'       => 'view-counter',
						'tab'        => 'settings',
						'vc_updated' => '1',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		/**
		 * Sanitize settings.
		 *
		 * @param array $settings Settings.
		 * @param bool  $merge_with_defaults Whether to merge with defaults first.
		 * @return array
		 */
		private function sanitize_settings( $settings, $merge_with_defaults = true ) {
			$settings = is_array( $settings ) ? $settings : array();
			$defaults = self::get_default_settings();

			if ( $merge_with_defaults ) {
				$settings = wp_parse_args( $settings, $defaults );
			}

			$public_post_types = get_post_types( array( 'public' => true ), 'names' );
			$roles             = function_exists( 'get_editable_roles' ) ? array_keys( get_editable_roles() ) : array();

			$enabled_post_types = isset( $settings['enabled_post_types'] ) ? (array) $settings['enabled_post_types'] : array();
			$enabled_post_types = array_values( array_intersect( array_map( 'sanitize_key', $enabled_post_types ), $public_post_types ) );
			if ( empty( $enabled_post_types ) ) {
				$enabled_post_types = (array) $defaults['enabled_post_types'];
			}

			$mode = isset( $settings['counting_mode'] ) ? sanitize_key( (string) $settings['counting_mode'] ) : 'php';
			if ( ! in_array( $mode, array( 'php', 'js', 'rest' ), true ) ) {
				$mode = 'php';
			}

			$position = isset( $settings['display_position'] ) ? sanitize_key( (string) $settings['display_position'] ) : 'none';
			if ( ! in_array( $position, array( 'none', 'before', 'after' ), true ) ) {
				$position = 'none';
			}

			$exclude_roles = isset( $settings['exclude_roles'] ) ? (array) $settings['exclude_roles'] : array();
			$exclude_roles = array_values( array_intersect( array_map( 'sanitize_key', $exclude_roles ), $roles ) );

			$exclude_ips = isset( $settings['exclude_ips'] ) ? (string) $settings['exclude_ips'] : '';
			$exclude_ips = implode(
				"\n",
				array_filter(
					array_map(
						'trim',
						preg_split( '/[\r\n,]+/', $exclude_ips )
					)
				)
			);

			return array(
				'enabled_post_types' => $enabled_post_types,
				'counting_mode'      => $mode,
				'count_interval'     => max( 0, min( 10080, (int) ( $settings['count_interval'] ?? $defaults['count_interval'] ) ) ),
				'exclude_bots'       => ! empty( $settings['exclude_bots'] ) ? 1 : 0,
				'exclude_logged_in'  => ! empty( $settings['exclude_logged_in'] ) ? 1 : 0,
				'exclude_roles'      => $exclude_roles,
				'exclude_ips'        => $exclude_ips,
				'display_position'   => $position,
				'display_label'      => sanitize_text_field( (string) ( $settings['display_label'] ?? $defaults['display_label'] ) ),
				'display_format'     => sanitize_text_field( (string) ( $settings['display_format'] ?? $defaults['display_format'] ) ),
				'show_admin_column'  => ! empty( $settings['show_admin_column'] ) ? 1 : 0,
				'show_dashboard'     => ! empty( $settings['show_dashboard'] ) ? 1 : 0,
				'top_limit'          => max( 1, min( 50, (int) ( $settings['top_limit'] ?? $defaults['top_limit'] ) ) ),
			);
		}

		/**
		 * Display admin notices.
		 *
		 * @return void
		 */
		public function admin_notices() {
			if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
			if ( 'view-counter' !== $page ) {
				return;
			}

			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Admin notices only read query args for display.
			if ( isset( $_GET['vc_updated'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'View Counter settings saved.', 'view-counter' ) . '</p></div>';
			}

			if ( isset( $_GET['vc_imported'] ) && '1' === (string) wp_unslash( $_GET['vc_imported'] ) ) {
				$source     = isset( $_GET['vc_source'] ) ? sanitize_text_field( wp_unslash( $_GET['vc_source'] ) ) : '';
				$window     = isset( $_GET['vc_window'] ) ? $this->sanitize_import_window( wp_unslash( $_GET['vc_window'] ) ) : 'all';
				$updated    = isset( $_GET['vc_updated_posts'] ) ? absint( $_GET['vc_updated_posts'] ) : 0;
				$total_hits = isset( $_GET['vc_total_hits'] ) ? absint( $_GET['vc_total_hits'] ) : 0;
				$message    = sprintf(
					/* translators: 1: source, 2: number of posts, 3: total hits merged */
					__( 'Import complete (%1$s): updated %2$d posts, merged %3$d views.', 'view-counter' ),
					$source,
					$updated,
					$total_hits
				);
				$message .= ' ' . sprintf(
					/* translators: %s: import history range label */
					__( 'History range: %s.', 'view-counter' ),
					$this->get_import_window_options()[ $window ]
				);
				$updated_days = isset( $_GET['vc_updated_days'] ) ? absint( $_GET['vc_updated_days'] ) : 0;
				if ( $updated_days > 0 ) {
					$message .= ' ' . sprintf(
						/* translators: %d: number of daily aggregate rows updated */
						__( 'Daily history rows updated: %d.', 'view-counter' ),
						$updated_days
					);
				}
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			}

			if ( isset( $_GET['vc_tested'] ) && '1' === (string) wp_unslash( $_GET['vc_tested'] ) ) {
				$source       = isset( $_GET['vc_source'] ) ? sanitize_text_field( wp_unslash( $_GET['vc_source'] ) ) : '';
				$window       = isset( $_GET['vc_window'] ) ? $this->sanitize_import_window( wp_unslash( $_GET['vc_window'] ) ) : 'all';
				$updated      = isset( $_GET['vc_updated_posts'] ) ? absint( $_GET['vc_updated_posts'] ) : 0;
				$total_hits   = isset( $_GET['vc_total_hits'] ) ? absint( $_GET['vc_total_hits'] ) : 0;
				$updated_days = isset( $_GET['vc_updated_days'] ) ? absint( $_GET['vc_updated_days'] ) : 0;
				$message      = sprintf(
					/* translators: 1: source, 2: estimated posts, 3: estimated views */
					__( 'Dry run (%1$s): would update %2$d posts and process %3$d views.', 'view-counter' ),
					$source,
					$updated,
					$total_hits
				);
				$message .= ' ' . sprintf(
					/* translators: %s: import history range label */
					__( 'History range: %s.', 'view-counter' ),
					$this->get_import_window_options()[ $window ]
				);
				if ( $updated_days > 0 ) {
					$message .= ' ' . sprintf(
						/* translators: %d: estimated daily rows */
						__( 'Estimated daily rows: %d.', 'view-counter' ),
						$updated_days
					);
				}
				echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			}

			if ( isset( $_GET['vc_import_error'] ) ) {
				$error = sanitize_text_field( wp_unslash( $_GET['vc_import_error'] ) );
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
			}
			if ( isset( $_GET['vc_import_window_locked'] ) && '1' === (string) wp_unslash( $_GET['vc_import_window_locked'] ) ) {
				$requested_window = isset( $_GET['vc_requested_window'] ) ? $this->sanitize_import_window( wp_unslash( $_GET['vc_requested_window'] ) ) : 'all';
				$used_window      = isset( $_GET['vc_window'] ) ? $this->sanitize_import_window( wp_unslash( $_GET['vc_window'] ) ) : '6m';
				$labels           = $this->get_import_window_options();
				$message          = sprintf(
					/* translators: 1: requested window label, 2: applied window label */
					__( 'Requested history range (%1$s) requires Pro. Imported using %2$s instead.', 'view-counter' ),
					isset( $labels[ $requested_window ] ) ? $labels[ $requested_window ] : $requested_window,
					isset( $labels[ $used_window ] ) ? $labels[ $used_window ] : $used_window
				);
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		/**
		 * Handle imports.
		 *
		 * @return void
		 */
		public function handle_import() {
			$this->handle_import_request( false );
		}

		/**
		 * Handle dry-run import request.
		 *
		 * @return void
		 */
		public function handle_test_import() {
			$this->handle_import_request( true );
		}

		/**
		 * Handle import or dry-run import request.
		 *
		 * @param bool $dry_run Whether to run in dry-run mode.
		 * @return void
		 */
		private function handle_import_request( $dry_run ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do that.', 'view-counter' ) );
			}

			$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
			if ( ! in_array( $source, array( 'wp-postviews', 'post-views-counter', 'statify', 'statify-daily-history', 'page-views-count' ), true ) ) {
				wp_die( esc_html__( 'Invalid import source.', 'view-counter' ) );
			}

			check_admin_referer( 'vc_run_import_' . $source, 'vc_import_nonce' );
			$window = isset( $_POST['window'] ) ? $this->sanitize_import_window( wp_unslash( $_POST['window'] ) ) : 'all';
			$window_gate = $this->constrain_import_window_by_license( $source, $window );
			$window      = (string) $window_gate['window'];

			$result = array(
				'updated_posts' => 0,
				'total_hits'    => 0,
			);

			try {
				$result = $this->run_import_source( $source, (bool) $dry_run, $window );
			} catch ( Exception $e ) {
				wp_safe_redirect(
					add_query_arg(
						array(
							'page'            => 'view-counter',
							'tab'             => 'imports',
							'vc_window'       => $window,
							'vc_import_error' => $e->getMessage(),
							'vc_import_window_locked' => ! empty( $window_gate['downgraded'] ) ? '1' : '0',
							'vc_requested_window'     => (string) ( $window_gate['requested'] ?? $window ),
						),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'             => 'view-counter',
						'tab'              => 'imports',
						'vc_imported'      => $dry_run ? '0' : '1',
						'vc_tested'        => $dry_run ? '1' : '0',
						'vc_source'        => $source,
						'vc_window'        => $window,
						'vc_import_window_locked' => ! empty( $window_gate['downgraded'] ) ? '1' : '0',
						'vc_requested_window'     => (string) ( $window_gate['requested'] ?? $window ),
						'vc_updated_posts' => absint( $result['updated_posts'] ?? 0 ),
						'vc_total_hits'    => absint( $result['total_hits'] ?? 0 ),
						'vc_updated_days'  => absint( $result['updated_days'] ?? 0 ),
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		/**
		 * Route an import source to the appropriate importer.
		 *
		 * @param string $source Import source slug.
		 * @param bool   $dry_run Dry-run mode (no writes).
		 * @param string $window Import history window slug.
		 * @return array
		 * @throws Exception When source is unsupported.
		 */
		private function run_import_source( $source, $dry_run = false, $window = 'all' ) {
			$window = $this->sanitize_import_window( $window );

			switch ( $source ) {
				case 'wp-postviews':
					return $this->import_wp_postviews( $dry_run );
				case 'post-views-counter':
					return $this->import_post_views_counter( $dry_run, $window );
				case 'statify':
					return $this->import_statify( $dry_run );
				case 'statify-daily-history':
					return $this->import_statify_daily_history( $dry_run, $window );
				case 'page-views-count':
					return $this->import_page_views_count( $dry_run );
			}

			throw new Exception( esc_html__( 'Unsupported import source.', 'view-counter' ) );
		}

		/**
		 * Import from WP-PostViews (commonly uses post meta key `views`).
		 *
		 * @return array
		 */
		private function import_wp_postviews( $dry_run = false ) {
			return $this->import_from_meta_keys( array( 'views' ), $dry_run );
		}

		/**
		 * Import from the "Post Views Counter" plugin (dFactory et al.).
		 *
		 * Attempts to import:
		 * - all-time totals from `pvc_total` (or compatible table)
		 * - daily history from `pvc_daily` (or compatible table)
		 *
		 * @param bool   $dry_run Whether to skip writes.
		 * @param string $window Import history window slug.
		 * @return array
		 * @throws Exception When no compatible Post Views Counter data source is found.
		 */
		private function import_post_views_counter( $dry_run = false, $window = 'all' ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			global $wpdb;
			$window          = $this->sanitize_import_window( $window );
			$history_start    = $this->get_import_window_start_ymd( $window );
			$history_start_ymd_compact = '' !== $history_start ? str_replace( '-', '', $history_start ) : '';

			$total_table_candidates = array(
				$wpdb->prefix . 'pvc_total',
				$wpdb->prefix . 'post_views_counter_total',
			);
			$daily_table_candidates = array(
				$wpdb->prefix . 'pvc_daily',
				$wpdb->prefix . 'post_views_counter_daily',
			);

			$total_table = $this->find_existing_table( $total_table_candidates );
			$daily_table = $this->find_existing_table( $daily_table_candidates );
			$legacy_post_views_table = $this->find_existing_table(
				array(
					$wpdb->prefix . 'post_views',
				)
			);

			if ( '' === $total_table && '' === $daily_table && '' === $legacy_post_views_table ) {
				// Fallback for installs that only stored post meta.
				$meta_fallback = $this->import_from_meta_keys( array( 'pvc_count', 'post_views_count', 'pvc_views' ), $dry_run );
				if ( (int) ( $meta_fallback['updated_posts'] ?? 0 ) > 0 || (int) ( $meta_fallback['total_hits'] ?? 0 ) > 0 ) {
					return $meta_fallback;
				}

				throw new Exception( esc_html__( 'Post Views Counter tables were not found and no compatible post meta counts were detected.', 'view-counter' ) );
			}

			$result = array(
				'updated_posts' => 0,
				'total_hits'    => 0,
				'updated_days'  => 0,
			);

			// Support schemas like `wp_post_views` with columns: id, type, period, count.
			if ( '' !== $legacy_post_views_table ) {
				$legacy_columns = $this->get_table_columns( $legacy_post_views_table );
				$id_col         = $this->pick_column_name( $legacy_columns, array( 'id', 'post_id', 'object_id' ) );
				$type_col       = $this->pick_column_name( $legacy_columns, array( 'type', 'period_type' ) );
				$period_col     = $this->pick_column_name( $legacy_columns, array( 'period', 'date', 'range_key' ) );
				$count_col      = $this->pick_column_name( $legacy_columns, array( 'count', 'views', 'total' ) );

				if ( '' !== $id_col && '' !== $count_col && '' !== $period_col ) {
					$rows                  = null;
					$used_optimized_legacy = false;
					$total_rows            = array();
					$max_rows              = array();
					$daily_totals          = array();
					$daily_post_totals     = array();

					// Prefer a deterministic query for the common legacy schema shown in diagnostics.
					if ( in_array( 'id', $legacy_columns, true ) && in_array( 'type', $legacy_columns, true ) && in_array( 'period', $legacy_columns, true ) && in_array( 'count', $legacy_columns, true ) ) {
						$used_optimized_legacy = true;

						$total_query_rows = $wpdb->get_results(
							"SELECT `id` AS post_id, MAX(`count`) AS view_count
							 FROM {$legacy_post_views_table}
							 WHERE `period` = 'total' OR `type` = 4 OR LOWER(CAST(`type` AS CHAR)) = 'total'
							 GROUP BY `id`" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						);

						if ( is_array( $total_query_rows ) ) {
							foreach ( $total_query_rows as $row ) {
								$post_id = isset( $row->post_id ) ? absint( $row->post_id ) : 0;
								$count   = isset( $row->view_count ) ? max( 0, (int) $row->view_count ) : 0;
								if ( $post_id > 0 && $count > 0 ) {
									$total_rows[ $post_id ] = $count;
								}
							}
						}

						// Fallback when explicit total rows are absent/unreliable.
						if ( empty( $total_rows ) ) {
							$max_query_rows = $wpdb->get_results(
								"SELECT `id` AS post_id, MAX(`count`) AS view_count
								 FROM {$legacy_post_views_table}
								 GROUP BY `id`" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							);
							if ( is_array( $max_query_rows ) ) {
								foreach ( $max_query_rows as $row ) {
									$post_id = isset( $row->post_id ) ? absint( $row->post_id ) : 0;
									$count   = isset( $row->view_count ) ? max( 0, (int) $row->view_count ) : 0;
									if ( $post_id > 0 && $count > 0 ) {
										$total_rows[ $post_id ] = $count;
									}
								}
							}
						}

						// Import daily rows only when the legacy schema stores them as YYYYMMDD periods.
						if ( '' !== $history_start_ymd_compact ) {
							$daily_query_rows = $wpdb->get_results(
								$wpdb->prepare(
									"SELECT `id` AS post_id, `period` AS period_key, MAX(`count`) AS view_count
									 FROM {$legacy_post_views_table}
									 WHERE `period` REGEXP '^[0-9]{8}$'
									 AND `period` >= %s
									 GROUP BY `id`, `period`",
									$history_start_ymd_compact
								)
							); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						} else {
							$daily_query_rows = $wpdb->get_results(
								"SELECT `id` AS post_id, `period` AS period_key, MAX(`count`) AS view_count
								 FROM {$legacy_post_views_table}
								 WHERE `period` REGEXP '^[0-9]{8}$'
								 GROUP BY `id`, `period`" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							);
						}
						if ( is_array( $daily_query_rows ) ) {
							foreach ( $daily_query_rows as $row ) {
								$post_id = isset( $row->post_id ) ? absint( $row->post_id ) : 0;
								$count   = isset( $row->view_count ) ? max( 0, (int) $row->view_count ) : 0;
								$period  = isset( $row->period_key ) ? strtolower( trim( (string) $row->period_key ) ) : '';

								if ( $post_id <= 0 || $count <= 0 || ! preg_match( '/^\d{8}$/', $period ) ) {
									continue;
								}

								$day = substr( $period, 0, 4 ) . '-' . substr( $period, 4, 2 ) . '-' . substr( $period, 6, 2 );

								if ( ! isset( $daily_totals[ $day ] ) ) {
									$daily_totals[ $day ] = 0;
								}
								$daily_totals[ $day ] += $count;

								$key = $day . '|' . $post_id;
								$daily_post_totals[ $key ] = array(
									'day_date' => $day,
									'post_id'  => $post_id,
									'hits'     => $count,
								);
							}
						}
					} else {
						$rows = $wpdb->get_results( "SELECT * FROM {$legacy_post_views_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					}
					if ( $used_optimized_legacy || is_array( $rows ) ) {
						if ( ! $used_optimized_legacy ) {
						foreach ( $rows as $row ) {
							$post_id = isset( $row->{$id_col} ) ? absint( $row->{$id_col} ) : 0;
							$count   = isset( $row->{$count_col} ) ? max( 0, (int) $row->{$count_col} ) : 0;
							$period  = isset( $row->{$period_col} ) ? (string) $row->{$period_col} : '';
							$type    = ( '' !== $type_col && isset( $row->{$type_col} ) ) ? (string) $row->{$type_col} : '';

							if ( $post_id <= 0 || $count <= 0 ) {
								continue;
							}

							$type_normalized = strtolower( trim( $type ) );
							$period_trimmed  = strtolower( trim( $period ) );

							$is_total = ( 'total' === $period_trimmed )
								|| ( '4' === $type_normalized )
								|| ( 'total' === $type_normalized );

							if ( $is_total ) {
								if ( ! isset( $total_rows[ $post_id ] ) || $count > $total_rows[ $post_id ] ) {
									$total_rows[ $post_id ] = $count;
								}
								continue;
							}

							if ( ! isset( $max_rows[ $post_id ] ) || $count > $max_rows[ $post_id ] ) {
								$max_rows[ $post_id ] = $count;
							}

							// Attempt daily history import for rows encoded as YYYYMMDD or explicit "day" rows.
							$day = '';
							if ( preg_match( '/^\d{8}$/', $period_trimmed ) ) {
								$day = substr( $period_trimmed, 0, 4 ) . '-' . substr( $period_trimmed, 4, 2 ) . '-' . substr( $period_trimmed, 6, 2 );
							} elseif ( 'day' === $type_normalized ) {
								$day = $this->normalize_import_day_date( $period_trimmed );
							}

							if ( '' === $day ) {
								continue;
							}

							if ( '' !== $history_start && $day < $history_start ) {
								continue;
							}

							if ( ! isset( $daily_totals[ $day ] ) ) {
								$daily_totals[ $day ] = 0;
							}
							$daily_totals[ $day ] += $count;

							$key = $day . '|' . $post_id;
							if ( ! isset( $daily_post_totals[ $key ] ) ) {
								$daily_post_totals[ $key ] = array(
									'day_date' => $day,
									'post_id'  => $post_id,
									'hits'     => 0,
								);
							}
							$daily_post_totals[ $key ]['hits'] += $count;
						}
						}

						// Fallback for installs where explicit "total" rows are absent/unreliable.
						if ( empty( $total_rows ) && ! empty( $max_rows ) ) {
							$total_rows = $max_rows;
						}

						// Totals import.
						$updated_posts = 0;
						$total_hits    = 0;
						foreach ( $total_rows as $post_id => $count ) {
							if ( ! get_post( (int) $post_id ) ) {
								continue;
							}
							$current = $this->get_post_views( (int) $post_id );
							if ( (int) $count > $current ) {
								if ( ! $dry_run ) {
									$this->set_post_views( (int) $post_id, (int) $count );
								}
								++$updated_posts;
							}
							$total_hits += (int) $count;
						}

						$result['updated_posts'] += $updated_posts;
						$result['total_hits']    += $total_hits;

						// Daily history import if present in this schema.
						if ( ! empty( $daily_totals ) || ! empty( $daily_post_totals ) ) {
							$daily_table_name      = self::get_daily_stats_table_name();
							$daily_post_table_name = self::get_daily_post_stats_table_name();
							$updated_rows          = 0;

							foreach ( $daily_totals as $day => $hits ) {
								if ( ! $dry_run ) {
									$wpdb->query(
										$wpdb->prepare(
											"INSERT INTO {$daily_table_name} (day_date, view_count)
											 VALUES (%s, %d)
											 ON DUPLICATE KEY UPDATE view_count = GREATEST(view_count, VALUES(view_count))",
											$day,
											(int) $hits
										)
									); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								}
								++$updated_rows;
							}

							foreach ( $daily_post_totals as $item ) {
								if ( ! get_post( (int) $item['post_id'] ) ) {
									continue;
								}
								if ( ! $dry_run ) {
									$wpdb->query(
										$wpdb->prepare(
											"INSERT INTO {$daily_post_table_name} (day_date, post_id, view_count)
											 VALUES (%s, %d, %d)
											 ON DUPLICATE KEY UPDATE view_count = GREATEST(view_count, VALUES(view_count))",
											(string) $item['day_date'],
											(int) $item['post_id'],
											(int) $item['hits']
										)
									); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								}
								++$updated_rows;
							}

							$result['updated_days'] += $updated_rows;
						}
					}
				}
			}

			// Import all-time totals table (preferred for precise cumulative totals).
			if ( '' !== $total_table ) {
				$total_columns = $this->get_table_columns( $total_table );
				$post_col      = $this->pick_column_name( $total_columns, array( 'post_id', 'id', 'postnum', 'object_id' ) );
				$count_col     = $this->pick_column_name( $total_columns, array( 'count', 'views', 'total' ) );
				$type_col      = $this->pick_column_name( $total_columns, array( 'type', 'object_type' ) );

				if ( '' !== $post_col && '' !== $count_col ) {
					$rows = $wpdb->get_results( "SELECT * FROM {$total_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					if ( is_array( $rows ) ) {
						$seen_posts = array();
						$total_hits = 0;
						foreach ( $rows as $row ) {
							if ( '' !== $type_col && isset( $row->{$type_col} ) && ! in_array( strtolower( (string) $row->{$type_col} ), array( 'post', 'page', 'attachment', 'custom' ), true ) ) {
								continue;
							}
							$post_id = isset( $row->{$post_col} ) ? absint( $row->{$post_col} ) : 0;
							$count   = isset( $row->{$count_col} ) ? max( 0, (int) $row->{$count_col} ) : 0;
							if ( $post_id <= 0 || $count <= 0 || ! get_post( $post_id ) ) {
								continue;
							}

							$current = $this->get_post_views( $post_id );
							if ( $count > $current ) {
								if ( ! $dry_run ) {
									$this->set_post_views( $post_id, $count );
								}
								$seen_posts[ $post_id ] = true;
							}
							$total_hits += $count;
						}

						$result['updated_posts'] += count( $seen_posts );
						$result['total_hits']    += $total_hits;
					}
				}
			}

			// Import daily history (all available rows) into View Counter aggregates.
			if ( '' !== $daily_table ) {
				$daily_columns = $this->get_table_columns( $daily_table );
				$post_col      = $this->pick_column_name( $daily_columns, array( 'post_id', 'id', 'postnum', 'object_id' ) );
				$count_col     = $this->pick_column_name( $daily_columns, array( 'count', 'views', 'total' ) );
				$date_col      = $this->pick_column_name( $daily_columns, array( 'date', 'day_date', 'day', 'period', 'created', 'created_at' ) );
				$type_col      = $this->pick_column_name( $daily_columns, array( 'type', 'object_type' ) );

				if ( '' !== $post_col && '' !== $count_col && '' !== $date_col ) {
					$rows = $wpdb->get_results( "SELECT * FROM {$daily_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					if ( is_array( $rows ) ) {
						$daily_totals      = array();
						$daily_post_totals = array();
						$post_ids_seen     = array();

						foreach ( $rows as $row ) {
							if ( '' !== $type_col && isset( $row->{$type_col} ) && ! in_array( strtolower( (string) $row->{$type_col} ), array( 'post', 'page', 'attachment', 'custom' ), true ) ) {
								continue;
							}

							$post_id = isset( $row->{$post_col} ) ? absint( $row->{$post_col} ) : 0;
							$count   = isset( $row->{$count_col} ) ? max( 0, (int) $row->{$count_col} ) : 0;
							$day_raw = isset( $row->{$date_col} ) ? $row->{$date_col} : '';
							$day     = $this->normalize_import_day_date( $day_raw );

							if ( $post_id <= 0 || $count <= 0 || '' === $day || ! get_post( $post_id ) ) {
								continue;
							}

							if ( ! isset( $daily_totals[ $day ] ) ) {
								$daily_totals[ $day ] = 0;
							}
							$daily_totals[ $day ] += $count;

							$key = $day . '|' . $post_id;
							if ( ! isset( $daily_post_totals[ $key ] ) ) {
								$daily_post_totals[ $key ] = array(
									'day_date' => $day,
									'post_id'  => $post_id,
									'hits'     => 0,
								);
							}
							$daily_post_totals[ $key ]['hits'] += $count;
							$post_ids_seen[ $post_id ] = true;
						}

						$daily_table_name      = self::get_daily_stats_table_name();
						$daily_post_table_name = self::get_daily_post_stats_table_name();
						$updated_rows          = 0;

						foreach ( $daily_totals as $day => $hits ) {
							$wpdb->query(
								$wpdb->prepare(
									"INSERT INTO {$daily_table_name} (day_date, view_count)
									 VALUES (%s, %d)
									 ON DUPLICATE KEY UPDATE view_count = GREATEST(view_count, VALUES(view_count))",
									$day,
									(int) $hits
								)
							); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							++$updated_rows;
						}

						foreach ( $daily_post_totals as $item ) {
							$wpdb->query(
								$wpdb->prepare(
									"INSERT INTO {$daily_post_table_name} (day_date, post_id, view_count)
									 VALUES (%s, %d, %d)
									 ON DUPLICATE KEY UPDATE view_count = GREATEST(view_count, VALUES(view_count))",
									(string) $item['day_date'],
									(int) $item['post_id'],
									(int) $item['hits']
								)
							); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
							++$updated_rows;
						}

						$result['updated_days'] += $updated_rows;

						// If totals table did not exist, synthesize post totals from imported daily rows.
						if ( '' === $total_table ) {
							$updated_posts = 0;
							$total_hits    = 0;
							foreach ( array_keys( $post_ids_seen ) as $post_id ) {
								$sum = (int) $wpdb->get_var(
									$wpdb->prepare(
										"SELECT COALESCE(SUM(view_count),0)
										 FROM {$daily_post_table_name}
										 WHERE post_id = %d",
										(int) $post_id
									)
								); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
								$current = $this->get_post_views( (int) $post_id );
								if ( $sum > $current ) {
									if ( ! $dry_run ) {
										$this->set_post_views( (int) $post_id, $sum );
									}
									++$updated_posts;
								}
								$total_hits += $sum;
							}
							$result['updated_posts'] += $updated_posts;
							$result['total_hits']    += $total_hits;
						}
					}
				}
			}

			if ( 0 === (int) $result['updated_posts'] && 0 === (int) $result['updated_days'] && 0 === (int) $result['total_hits'] ) {
				throw new Exception( esc_html__( 'Post Views Counter data was found, but no compatible rows could be imported.', 'view-counter' ) );
			}

			return $result;
			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		}

		/**
		 * Import from Page Views Count plugin using common candidate keys.
		 *
		 * @return array
		 */
		private function import_page_views_count( $dry_run = false ) {
			return $this->import_from_meta_keys(
				array(
					'page_views',
					'page_views_count',
					'post_views_count',
					'pvc_count',
					'total_views',
				),
				$dry_run
			);
		}

		/**
		 * Import view counts from post meta keys.
		 *
		 * Keeps the larger of existing and imported counts.
		 *
		 * @param array $meta_keys Candidate meta keys.
		 * @return array
		 * @throws Exception When import meta keys are invalid.
		 */
		private function import_from_meta_keys( $meta_keys, $dry_run = false ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			global $wpdb;

			$meta_keys = array_values( array_filter( array_map( 'sanitize_key', (array) $meta_keys ) ) );
			if ( empty( $meta_keys ) ) {
				throw new Exception( esc_html__( 'No import keys configured.', 'view-counter' ) );
			}

			$placeholders = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
			$sql          = "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ({$placeholders})";
			$query        = $wpdb->prepare( $sql, $meta_keys );
			$rows         = $wpdb->get_results( $query );

			if ( empty( $rows ) ) {
				return array(
					'updated_posts' => 0,
					'total_hits'    => 0,
				);
			}

			$by_post = array();
			foreach ( $rows as $row ) {
				$post_id = absint( $row->post_id );
				$value   = $this->extract_import_count_from_value( $row->meta_value );
				if ( ! isset( $by_post[ $post_id ] ) || $value > $by_post[ $post_id ] ) {
					$by_post[ $post_id ] = $value;
				}
			}

			$updated_posts = 0;
			$total_hits    = 0;

			foreach ( $by_post as $post_id => $imported_count ) {
				if ( ! get_post( $post_id ) ) {
					continue;
				}

				$current = $this->get_post_views( $post_id );
				$new     = max( $current, (int) $imported_count );

				if ( $new !== $current ) {
					if ( ! $dry_run ) {
						$this->set_post_views( $post_id, $new );
					}
					++$updated_posts;
				}

				$total_hits += (int) $imported_count;
			}

			return array(
				'updated_posts' => $updated_posts,
				'total_hits'    => $total_hits,
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		}

		/**
		 * Import counts from Statify table by aggregating `target` URLs.
		 *
		 * @return array
		 * @throws Exception When Statify tables/schema are unavailable.
		 */
		private function import_statify( $dry_run = false ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			global $wpdb;

			$table = $wpdb->prefix . 'statify';

			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $table !== $exists ) {
				throw new Exception( esc_html__( 'Statify table not found.', 'view-counter' ) );
			}

			$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $columns ) || ! in_array( 'target', $columns, true ) ) {
				throw new Exception( esc_html__( 'Statify table does not contain a target column.', 'view-counter' ) );
			}

			$rows = $wpdb->get_results( "SELECT target, COUNT(*) AS hits FROM {$table} WHERE target IS NOT NULL AND target <> '' GROUP BY target" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( empty( $rows ) ) {
				return array(
					'updated_posts' => 0,
					'total_hits'    => 0,
				);
			}

			$aggregate = array();

			foreach ( $rows as $row ) {
				$target = (string) $row->target;
				$hits   = max( 0, (int) $row->hits );

				if ( '' === $target || $hits <= 0 ) {
					continue;
				}

				if ( 0 === strpos( $target, '/' ) ) {
					$target = home_url( $target );
				}

				if ( ! preg_match( '#^https?://#i', $target ) ) {
					continue;
				}

				$post_id = url_to_postid( $target );
				if ( $post_id > 0 ) {
					if ( ! isset( $aggregate[ $post_id ] ) ) {
						$aggregate[ $post_id ] = 0;
					}
					$aggregate[ $post_id ] += $hits;
				}
			}

			$updated_posts = 0;
			$total_hits    = 0;

			foreach ( $aggregate as $post_id => $hits ) {
				$current = $this->get_post_views( $post_id );
				$new     = max( $current, (int) $hits );
				if ( $new !== $current ) {
					if ( ! $dry_run ) {
						$this->set_post_views( $post_id, $new );
					}
					++$updated_posts;
				}
				$total_hits += (int) $hits;
			}

			return array(
				'updated_posts' => $updated_posts,
				'total_hits'    => $total_hits,
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		}

		/**
		 * Backfill daily history from Statify if a date column exists.
		 *
		 * Populates both daily totals and per-post daily aggregates.
		 *
		 * @param bool   $dry_run Whether to skip writes.
		 * @param string $window Import history window slug.
		 * @return array
		 * @throws Exception When Statify tables/schema/date column are unavailable.
		 */
		private function import_statify_daily_history( $dry_run = false, $window = 'all' ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
			global $wpdb;
			$window = $this->sanitize_import_window( $window );

			$table = $wpdb->prefix . 'statify';

			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $table !== $exists ) {
				throw new Exception( esc_html__( 'Statify table not found.', 'view-counter' ) );
			}

			$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $columns ) ) {
				throw new Exception( esc_html__( 'Unable to read Statify table schema.', 'view-counter' ) );
			}

			if ( ! in_array( 'target', $columns, true ) ) {
				throw new Exception( esc_html__( 'Statify table does not contain a target column.', 'view-counter' ) );
			}

			$date_column = '';
			foreach ( array( 'created', 'created_at', 'timestamp', 'date' ) as $candidate ) {
				if ( in_array( $candidate, $columns, true ) ) {
					$date_column = $candidate;
					break;
				}
			}
			if ( '' === $date_column ) {
				throw new Exception( esc_html__( 'No compatible Statify date column found for daily history backfill.', 'view-counter' ) );
			}

			$start_ymd = $this->get_import_window_start_ymd( $window );

			if ( '' !== $start_ymd ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT DATE({$date_column}) AS day_date, target, COUNT(*) AS hits
						 FROM {$table}
						 WHERE target IS NOT NULL AND target <> ''
						 AND DATE({$date_column}) >= %s
						 GROUP BY DATE({$date_column}), target
						 ORDER BY day_date ASC",
						$start_ymd
					)
				); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			} else {
				$rows = $wpdb->get_results(
					"SELECT DATE({$date_column}) AS day_date, target, COUNT(*) AS hits
					 FROM {$table}
					 WHERE target IS NOT NULL AND target <> ''
					 GROUP BY DATE({$date_column}), target
					 ORDER BY day_date ASC" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);
			}

			if ( empty( $rows ) ) {
				return array(
					'updated_posts' => 0,
					'total_hits'    => 0,
					'updated_days'  => 0,
				);
			}

			$daily_totals      = array();
			$daily_post_totals = array();
			$post_ids_seen     = array();
			$total_hits        = 0;

			foreach ( $rows as $row ) {
				$day_date = isset( $row->day_date ) ? (string) $row->day_date : '';
				$target   = isset( $row->target ) ? (string) $row->target : '';
				$hits     = isset( $row->hits ) ? max( 0, (int) $row->hits ) : 0;

				if ( '' === $day_date || '' === $target || $hits <= 0 ) {
					continue;
				}

				if ( 0 === strpos( $target, '/' ) ) {
					$target = home_url( $target );
				}

				if ( ! preg_match( '#^https?://#i', $target ) ) {
					continue;
				}

				$post_id = url_to_postid( $target );
				if ( $post_id <= 0 || ! get_post( $post_id ) ) {
					continue;
				}

				if ( ! isset( $daily_totals[ $day_date ] ) ) {
					$daily_totals[ $day_date ] = 0;
				}
				$daily_totals[ $day_date ] += $hits;

				$key = $day_date . '|' . $post_id;
				if ( ! isset( $daily_post_totals[ $key ] ) ) {
					$daily_post_totals[ $key ] = array(
						'day_date' => $day_date,
						'post_id'  => (int) $post_id,
						'hits'     => 0,
					);
				}
				$daily_post_totals[ $key ]['hits'] += $hits;

				$post_ids_seen[ $post_id ] = true;
				$total_hits               += $hits;
			}

			$daily_table  = self::get_daily_stats_table_name();
			$updated_rows = 0;
			foreach ( $daily_totals as $day_date => $hits ) {
				if ( ! $dry_run ) {
					$wpdb->query(
						$wpdb->prepare(
							"INSERT INTO {$daily_table} (day_date, view_count)
							 VALUES (%s, %d)
							 ON DUPLICATE KEY UPDATE view_count = GREATEST(view_count, VALUES(view_count))",
							$day_date,
							(int) $hits
						)
					);
				}
				++$updated_rows;
			}

			$post_daily_table = self::get_daily_post_stats_table_name();
			foreach ( $daily_post_totals as $item ) {
				if ( ! $dry_run ) {
					$wpdb->query(
						$wpdb->prepare(
							"INSERT INTO {$post_daily_table} (day_date, post_id, view_count)
							 VALUES (%s, %d, %d)
							 ON DUPLICATE KEY UPDATE view_count = GREATEST(view_count, VALUES(view_count))",
							(string) $item['day_date'],
							(int) $item['post_id'],
							(int) $item['hits']
						)
					);
				}
				++$updated_rows;
			}

			$updated_posts = 0;
			foreach ( array_keys( $post_ids_seen ) as $post_id ) {
				$backfill_total = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COALESCE(SUM(view_count),0)
						 FROM {$post_daily_table}
						 WHERE post_id = %d
						 AND day_date >= %s",
						(int) $post_id,
						$start_ymd
					)
				);

				$current = $this->get_post_views( (int) $post_id );
				if ( $backfill_total > $current ) {
					if ( ! $dry_run ) {
						$this->set_post_views( (int) $post_id, $backfill_total );
					}
					++$updated_posts;
				}
			}

			return array(
				'updated_posts' => $updated_posts,
				'total_hits'    => $total_hits,
				'updated_days'  => $updated_rows,
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		}

		/**
		 * Enqueue dashboard widget assets (inline JS/CSS only on Dashboard).
		 *
		 * @param string $hook_suffix Admin page hook.
		 * @return void
		 */
		public function enqueue_admin_dashboard_assets( $hook_suffix ) {
			if ( ! in_array( $hook_suffix, array( 'index.php', 'toplevel_page_view-counter' ), true ) ) {
				return;
			}

			wp_register_script( 'vc-dashboard-widget', false, array(), self::VERSION, true );
			wp_enqueue_script( 'vc-dashboard-widget' );

			$config = array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( 'vc_dashboard_month_stats' ),
				'exportNonce'      => wp_create_nonce( 'vc_export_dashboard_csv' ),
				'dashboardRestUrl' => rest_url( self::REST_NAMESPACE . '/dashboard/month' ),
			);

			$inline  = 'window.VCDashboardWidget=' . wp_json_encode( $config ) . ';';
			$inline .= <<<'JS'
(function(){
  function el(tag, attrs, text){
    var n = document.createElement(tag);
    if (attrs) { Object.keys(attrs).forEach(function(k){ if (k === 'class') { n.className = attrs[k]; } else if (k === 'html') { n.innerHTML = attrs[k]; } else { n.setAttribute(k, attrs[k]); } }); }
    if (typeof text === 'string') { n.textContent = text; }
    return n;
  }
  function renderChart(root, payload){
    var chart = root.querySelector('.vc-month-chart');
    var topChart = root.querySelector('.vc-month-top-chart');
    var meta = root.querySelector('.vc-month-meta');
    var compare = root.querySelector('.vc-month-compare');
    var compareYoy = root.querySelector('.vc-month-compare-yoy');
    var title = root.querySelector('.vc-month-title');
    var prevBtn = root.querySelector('.vc-month-prev');
    var nextBtn = root.querySelector('.vc-month-next');
    var monthSelect = root.querySelector('.vc-month-select');
    var exportMonthInputs = root.querySelectorAll('input[name="month"]');
    var copyApiBtn = root.querySelector('.vc-copy-api-url');
    var copyApiStatus = root.querySelector('.vc-copy-api-status');
    if (!chart || !payload) { return; }
    chart.innerHTML = '';
    title.textContent = payload.month_label || payload.month;
    meta.textContent = 'Total: ' + (payload.total || 0).toLocaleString() + ' views';
    if (compare) {
      var delta = payload.delta || 0;
      var pct = (typeof payload.delta_percent !== 'undefined') ? payload.delta_percent : 0;
      var prevTotal = payload.prev_total || 0;
      var sign = delta > 0 ? '+' : (delta < 0 ? '-' : '');
      compare.textContent = 'vs previous month: ' + sign + Math.abs(delta).toLocaleString() + ' (' + sign + Math.abs(pct) + '%), previous total ' + prevTotal.toLocaleString();
    }
    if (compareYoy) {
      if (payload.yoy_available) {
        var ydelta = payload.yoy_delta || 0;
        var ypct = (typeof payload.yoy_delta_percent !== 'undefined') ? payload.yoy_delta_percent : 0;
        var yprev = payload.yoy_total || 0;
        var ysign = ydelta > 0 ? '+' : (ydelta < 0 ? '-' : '');
        compareYoy.textContent = 'vs same month last year: ' + ysign + Math.abs(ydelta).toLocaleString() + ' (' + ysign + Math.abs(ypct) + '%), prior-year total ' + yprev.toLocaleString();
        compareYoy.style.display = '';
      } else {
        compareYoy.style.display = 'none';
      }
    }
    if (prevBtn) { prevBtn.disabled = !payload.prev_month; prevBtn.dataset.month = payload.prev_month || ''; }
    if (nextBtn) { nextBtn.disabled = !payload.next_month; nextBtn.dataset.month = payload.next_month || ''; }
    if (monthSelect && payload.month) { monthSelect.value = payload.month; }
    if (exportMonthInputs && payload.month) { exportMonthInputs.forEach(function(i){ i.value = payload.month; }); }
    if (copyApiBtn && payload.month) {
      var base = (window.VCDashboardWidget && window.VCDashboardWidget.dashboardRestUrl) ? window.VCDashboardWidget.dashboardRestUrl : '';
      if (base) {
        copyApiBtn.dataset.url = base + (base.indexOf('?') === -1 ? '?' : '&') + 'month=' + encodeURIComponent(payload.month);
      }
    }
    if (copyApiStatus) { copyApiStatus.textContent = ''; }

    var data = Array.isArray(payload.data) ? payload.data : [];
    var labels = Array.isArray(payload.labels) ? payload.labels : [];
    var max = payload.max || 0;
    var scaleMax = payload.chart_scale_max || max || 1;
    var ticks = Array.isArray(payload.chart_ticks) ? payload.chart_ticks : [0, scaleMax];
    if (!data.length) {
      chart.appendChild(el('p', { class: 'vc-chart-empty' }, 'No data.'));
      return;
    }

    var shell = el('div', { class: 'vc-chart-shell' });
    var yAxis = el('div', { class: 'vc-chart-y' });
    var plot = el('div', { class: 'vc-chart-plot' });
    var grid = el('div', { class: 'vc-chart-grid' });
    ticks.slice().reverse().forEach(function(t){
      grid.appendChild(el('span', { class: 'vc-chart-grid-line' }));
      yAxis.appendChild(el('span', { class: 'vc-chart-y-label' }, Number(t || 0).toLocaleString()));
    });

    var bars = el('div', { class: 'vc-chart-bars' });
    var tooltipDateFormatter = null;
    try {
      tooltipDateFormatter = new Intl.DateTimeFormat(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    } catch (err) {}
    data.forEach(function(v, i){
      var h = scaleMax > 0 ? Math.max(2, Math.round((v / scaleMax) * 100)) : 0;
      var barWrap = el('div', { class: 'vc-chart-bar-wrap' });
      var dayNum = parseInt(labels[i], 10) || (i + 1);
      var dayPadded = String(dayNum).padStart(2, '0');
      var isoDate = payload.month ? (String(payload.month) + '-' + dayPadded) : ('Day ' + dayNum);
      var prettyDate = isoDate;
      if (payload.month && tooltipDateFormatter) {
        var d = new Date(String(payload.month) + '-' + dayPadded + 'T00:00:00');
        if (!isNaN(d.getTime())) {
          prettyDate = tooltipDateFormatter.format(d);
        }
      }
      var bar = el('div', { class: 'vc-chart-bar', tabindex: '0', 'aria-label': prettyDate + ': ' + v.toLocaleString() + ' views' });
      bar.style.height = h + '%';
      if (v === 0) { bar.className += ' is-zero'; }
      var tooltip = el('div', { class: 'vc-chart-tooltip', 'aria-hidden': 'true' });
      tooltip.appendChild(el('div', { class: 'vc-chart-tooltip-date' }, prettyDate));
      tooltip.appendChild(el('div', { class: 'vc-chart-tooltip-value' }, v.toLocaleString() + ' views'));
      barWrap.appendChild(bar);
      barWrap.appendChild(tooltip);
      bars.appendChild(barWrap);
    });
    plot.appendChild(grid);
    plot.appendChild(bars);
    shell.appendChild(yAxis);
    shell.appendChild(plot);
    chart.appendChild(shell);

    var axis = el('div', { class: 'vc-chart-axis' });
    ['1', String(labels[Math.floor((labels.length-1)/2)] || ''), String(labels[labels.length-1] || '')].forEach(function(label){
      axis.appendChild(el('span', null, label));
    });
    chart.appendChild(axis);

    if (topChart) {
      renderTopPostsChart(topChart, payload.top_posts || []);
    }
  }
  function renderTopPostsChart(container, items){
    container.innerHTML = '';
    if (!Array.isArray(items) || !items.length) {
      container.appendChild(el('p', { class: 'vc-chart-empty' }, 'No monthly post data yet.'));
      return;
    }
    var max = 0;
    items.forEach(function(item){ if ((item.views || 0) > max) { max = item.views || 0; } });
    var list = el('div', { class: 'vc-top-bars' });
    items.forEach(function(item){
      var row = el('div', { class: 'vc-top-bar-row' });
      var label = el('div', { class: 'vc-top-bar-label' });
      var link = el(item.url ? 'a' : 'span', item.url ? { href: item.url, target: '_blank', rel: 'noopener noreferrer' } : null, item.title || ('#' + item.id));
      label.appendChild(link);
      var meta = el('div', { class: 'vc-top-bar-value' }, (item.views || 0).toLocaleString());
      var track = el('div', { class: 'vc-top-bar-track' });
      var fill = el('div', { class: 'vc-top-bar-fill' });
      fill.style.width = (max > 0 ? Math.max(2, Math.round(((item.views || 0) / max) * 100)) : 0) + '%';
      track.appendChild(fill);
      row.appendChild(label);
      row.appendChild(track);
      row.appendChild(meta);
      list.appendChild(row);
    });
    container.appendChild(list);
  }
  function fetchMonth(root, month){
    var cfg = window.VCDashboardWidget || {};
    if (!cfg.ajaxUrl || !cfg.nonce || !month) { return; }
    root.classList.add('is-loading');
    var body = new URLSearchParams({
      action: 'vc_dashboard_month_stats',
      nonce: cfg.nonce,
      month: month
    });
    fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function(r){ return r.json(); }).then(function(json){
      if (json && json.success && json.data) { renderChart(root, json.data); }
    }).catch(function(){})
      .finally(function(){ root.classList.remove('is-loading'); });
  }
  document.addEventListener('click', function(e){
    var btn = e.target.closest('.vc-month-nav button');
    if (!btn) { return; }
    var root = e.target.closest('.vc-dashboard-monthly');
    if (!root) { return; }
    var month = btn.dataset.month || '';
    if (!month || btn.disabled) { return; }
    e.preventDefault();
    fetchMonth(root, month);
  });
  document.addEventListener('change', function(e){
    var select = e.target.closest('.vc-month-select');
    if (!select) { return; }
    var root = e.target.closest('.vc-dashboard-monthly');
    if (!root) { return; }
    if (!select.value) { return; }
    fetchMonth(root, select.value);
  });
  document.addEventListener('click', function(e){
    var btn = e.target.closest('.vc-copy-api-url');
    if (!btn) { return; }
    e.preventDefault();
    var root = e.target.closest('.vc-dashboard-monthly');
    var status = root ? root.querySelector('.vc-copy-api-status') : null;
    var url = btn.dataset.url || '';
    if (!url) {
      if (status) { status.textContent = 'URL unavailable'; }
      return;
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url).then(function(){
        if (status) { status.textContent = 'API URL copied'; }
      }).catch(function(){
        if (status) { status.textContent = url; }
      });
      return;
    }
    if (status) { status.textContent = url; }
  });
})();
JS;
			wp_add_inline_script( 'vc-dashboard-widget', $inline, 'after' );

			wp_register_style( 'vc-dashboard-widget', false, array(), self::VERSION );
			wp_enqueue_style( 'vc-dashboard-widget' );
			$css = <<<'CSS'
.vc-dashboard-monthly{margin:12px 0 16px;padding:12px;border:1px solid #dcdcde;background:#fff}
.vc-dashboard-monthly.is-loading{opacity:.6}
.vc-month-header{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px}
.vc-month-controls{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.vc-month-title{font-weight:600}
.vc-month-meta{color:#50575e;font-size:12px}
.vc-month-compare{color:#50575e;font-size:12px}
.vc-month-compare-yoy{color:#50575e;font-size:12px}
.vc-month-nav{display:flex;gap:6px}
.vc-month-select{min-width:140px}
.vc-copy-api-status{font-size:11px;color:#50575e;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vc-month-chart{padding-top:4px}
.vc-chart-shell{display:grid;grid-template-columns:56px 1fr;gap:8px;align-items:stretch}
.vc-chart-y{height:140px;display:flex;flex-direction:column;justify-content:space-between;align-items:flex-end;color:#50575e;font-size:11px}
.vc-chart-y-label{line-height:1}
.vc-chart-plot{position:relative;height:140px}
.vc-chart-grid{position:absolute;inset:0;display:flex;flex-direction:column;justify-content:space-between;pointer-events:none}
.vc-chart-grid-line{display:block;border-top:1px dashed #e2e4e7}
.vc-chart-bars{position:relative;z-index:1;height:140px;display:grid;grid-auto-flow:column;grid-auto-columns:1fr;gap:2px;align-items:end}
.vc-chart-bar-wrap{height:100%;display:flex;align-items:flex-end;position:relative}
.vc-chart-bar{width:100%;min-height:2px;background:#2271b1;border-radius:2px 2px 0 0;outline:none}
.vc-chart-bar.is-zero{background:#dcdcde}
.vc-chart-bar:focus-visible{box-shadow:0 0 0 2px #fff,0 0 0 4px #2271b1}
.vc-chart-tooltip{position:absolute;left:50%;bottom:calc(100% + 8px);transform:translate(-50%,6px);background:#111827;color:#fff;padding:8px 10px;border-radius:8px;box-shadow:0 8px 20px rgba(0,0,0,.18);font-size:11px;line-height:1.25;white-space:nowrap;opacity:0;pointer-events:none;transition:opacity .14s ease,transform .14s ease;z-index:5}
.vc-chart-tooltip:after{content:"";position:absolute;left:50%;top:100%;transform:translateX(-50%);border:6px solid transparent;border-top-color:#111827}
.vc-chart-tooltip-date{font-weight:600}
.vc-chart-tooltip-value{color:#d1d5db;margin-top:2px}
.vc-chart-bar-wrap:hover .vc-chart-tooltip,.vc-chart-bar-wrap:focus-within .vc-chart-tooltip{opacity:1;transform:translate(-50%,0)}
.vc-chart-axis{display:flex;justify-content:space-between;margin-top:6px;margin-left:64px;color:#50575e;font-size:11px}
.vc-chart-empty{margin:0;color:#50575e}
.vc-month-top{margin-top:12px;padding-top:10px;border-top:1px solid #f0f0f1}
.vc-month-top h4{margin:0 0 8px;font-size:13px;line-height:1.4}
.vc-top-bars{display:grid;gap:8px}
.vc-top-bar-row{display:grid;grid-template-columns:minmax(120px,2fr) minmax(80px,4fr) auto;gap:8px;align-items:center}
.vc-top-bar-label{font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vc-top-bar-label a{text-decoration:none}
.vc-top-bar-track{height:8px;background:#f0f0f1;border-radius:999px;overflow:hidden}
.vc-top-bar-fill{height:100%;background:#135e96}
.vc-top-bar-value{font-size:12px;color:#50575e;min-width:52px;text-align:right}
@media (max-width:782px){.vc-chart-tooltip{font-size:10px;padding:7px 8px}}
CSS;
			wp_add_inline_style( 'vc-dashboard-widget', $css );
		}

		/**
		 * AJAX endpoint for dashboard monthly graph data.
		 *
		 * @return void
		 */
		public function ajax_dashboard_month_stats() {
			if ( ! current_user_can( 'edit_posts' ) ) {
				wp_send_json_error( array( 'message' => __( 'Forbidden.', 'view-counter' ) ), 403 );
			}

			$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'vc_dashboard_month_stats' ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'view-counter' ) ), 403 );
			}

			$month = isset( $_POST['month'] ) ? sanitize_text_field( wp_unslash( $_POST['month'] ) ) : '';
			wp_send_json_success( $this->get_month_daily_totals( $month ) );
		}

		/**
		 * Export selected dashboard month dataset as CSV.
		 *
		 * CSV contains two sections:
		 * - daily_totals
		 * - top_posts
		 *
		 * @return void
		 */
		public function handle_dashboard_month_csv_export() {
			if ( ! current_user_can( 'edit_posts' ) ) {
				wp_die( esc_html__( 'You do not have permission to export dashboard stats.', 'view-counter' ) );
			}

			check_admin_referer( 'vc_export_dashboard_csv' );

			$month = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
			$data  = $this->get_month_daily_totals( $month );

			$filename = 'view-counter-' . $data['month'] . '.csv';

			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=' . $filename );

			$output = fopen( 'php://output', 'w' );
			if ( false === $output ) {
				wp_die( esc_html__( 'Unable to open export stream.', 'view-counter' ) );
			}

			fputcsv( $output, array( 'section', 'month', 'date', 'day', 'views', 'post_id', 'post_type', 'post_title', 'post_url' ) );

			$labels = isset( $data['labels'] ) && is_array( $data['labels'] ) ? $data['labels'] : array();
			$values = isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : array();
			foreach ( $labels as $idx => $day_num ) {
				$day_num = absint( $day_num );
				$date    = $data['month'] . '-' . str_pad( (string) $day_num, 2, '0', STR_PAD_LEFT );
				$views   = isset( $values[ $idx ] ) ? absint( $values[ $idx ] ) : 0;
				fputcsv(
					$output,
					array(
						'daily_totals',
						$data['month'],
						$date,
						$day_num,
						$views,
						'',
						'',
						'',
						'',
					)
				);
			}

			$top_posts = isset( $data['top_posts'] ) && is_array( $data['top_posts'] ) ? $data['top_posts'] : array();
			foreach ( $top_posts as $item ) {
				fputcsv(
					$output,
					array(
						'top_posts',
						$data['month'],
						'',
						'',
						isset( $item['views'] ) ? absint( $item['views'] ) : 0,
						isset( $item['id'] ) ? absint( $item['id'] ) : 0,
						isset( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : '',
						isset( $item['title'] ) ? wp_strip_all_tags( (string) $item['title'] ) : '',
						isset( $item['url'] ) ? esc_url_raw( (string) $item['url'] ) : '',
					)
				);
			}

			fclose( $output );
			exit;
		}

		/**
		 * Export selected dashboard month dataset as JSON.
		 *
		 * @return void
		 */
		public function handle_dashboard_month_json_export() {
			if ( ! current_user_can( 'edit_posts' ) ) {
				wp_die( esc_html__( 'You do not have permission to export dashboard stats.', 'view-counter' ) );
			}

			check_admin_referer( 'vc_export_dashboard_json' );

			$month = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
			$data  = $this->get_month_daily_totals( $month );

			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename=view-counter-' . $data['month'] . '.json' );

			echo wp_json_encode(
				array(
					'plugin'      => 'View Counter',
					'exported_at' => current_time( 'mysql' ),
					'dataset'     => $data,
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
			);
			exit;
		}

		/**
		 * Render dashboard monthly graph panel.
		 *
		 * @return void
		 */
		private function render_dashboard_monthly_graph( $context = 'widget' ) {
			$data       = $this->get_month_daily_totals( wp_date( 'Y-m', current_time( 'timestamp' ) ) );
			$export_url = admin_url( 'admin-post.php' );
			$container_class = 'vc-dashboard-monthly';
			if ( 'admin' === $context ) {
				$container_class .= ' vc-dashboard-monthly-admin';
			}
			?>
			<div class="<?php echo esc_attr( $container_class ); ?>" data-month="<?php echo esc_attr( $data['month'] ); ?>">
				<div class="vc-month-header">
					<div>
						<div class="vc-month-title"><?php echo esc_html( $data['month_label'] ); ?></div>
						<div class="vc-month-meta">
							<?php
							printf(
								/* translators: %s: total view count for month */
								esc_html__( 'Total: %s views', 'view-counter' ),
								esc_html( number_format_i18n( (int) $data['total'] ) )
							);
							?>
						</div>
						<div class="vc-month-compare">
							<?php
							$delta_sign = ( (int) $data['delta'] ) > 0 ? '+' : ( ( (int) $data['delta'] ) < 0 ? '-' : '' );
							printf(
								/* translators: 1: delta sign, 2: delta count, 3: percent delta, 4: previous month total */
								esc_html__( 'vs previous month: %1$s%2$s (%1$s%3$s%%), previous total %4$s', 'view-counter' ),
								esc_html( $delta_sign ),
								esc_html( number_format_i18n( absint( abs( (int) $data['delta'] ) ) ) ),
								esc_html( number_format_i18n( (float) abs( (float) $data['delta_percent'] ), 1 ) ),
								esc_html( number_format_i18n( absint( $data['prev_total'] ?? 0 ) ) )
							);
							?>
						</div>
						<div class="vc-month-compare-yoy" 
						<?php
						if ( empty( $data['yoy_available'] ) ) :
							?>
							style="display:none"<?php endif; ?>>
							<?php
							if ( ! empty( $data['yoy_available'] ) ) {
								$y_delta_sign = ( (int) $data['yoy_delta'] ) > 0 ? '+' : ( ( (int) $data['yoy_delta'] ) < 0 ? '-' : '' );
								printf(
									/* translators: 1: delta sign, 2: delta count, 3: percent delta, 4: prior-year total */
									esc_html__( 'vs same month last year: %1$s%2$s (%1$s%3$s%%), prior-year total %4$s', 'view-counter' ),
									esc_html( $y_delta_sign ),
									esc_html( number_format_i18n( absint( abs( (int) $data['yoy_delta'] ) ) ) ),
									esc_html( number_format_i18n( (float) abs( (float) $data['yoy_delta_percent'] ), 1 ) ),
									esc_html( number_format_i18n( absint( $data['yoy_total'] ?? 0 ) ) )
								);
							}
							?>
						</div>
					</div>
					<div class="vc-month-controls">
						<label class="screen-reader-text" for="vc-month-select-<?php echo esc_attr( get_current_blog_id() ); ?>"><?php echo esc_html__( 'Select month', 'view-counter' ); ?></label>
						<select id="vc-month-select-<?php echo esc_attr( get_current_blog_id() ); ?>" class="vc-month-select">
							<?php foreach ( (array) $data['allowed_months'] as $month_key ) : ?>
								<?php
								$month_key = preg_match( '/^\d{4}\-\d{2}$/', (string) $month_key ) ? (string) $month_key : '';
								if ( '' === $month_key ) {
									continue;
								}
								$month_dt    = DateTime::createFromFormat( 'Y-m-d', $month_key . '-01', wp_timezone() );
								$month_label = $month_dt ? wp_date( 'F Y', $month_dt->getTimestamp() ) : $month_key;
								?>
								<option value="<?php echo esc_attr( $month_key ); ?>" <?php selected( $data['month'], $month_key ); ?>><?php echo esc_html( $month_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<div class="vc-month-nav">
							<button type="button" class="button button-secondary vc-month-prev" <?php disabled( empty( $data['prev_month'] ) ); ?> data-month="<?php echo esc_attr( (string) $data['prev_month'] ); ?>">
								<?php echo esc_html__( 'Previous', 'view-counter' ); ?>
							</button>
							<button type="button" class="button button-secondary vc-month-next" <?php disabled( empty( $data['next_month'] ) ); ?> data-month="<?php echo esc_attr( (string) $data['next_month'] ); ?>">
								<?php echo esc_html__( 'Next', 'view-counter' ); ?>
							</button>
						</div>
						<form method="get" action="<?php echo esc_url( $export_url ); ?>" style="margin:0;">
							<input type="hidden" name="action" value="vc_export_dashboard_csv" />
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'vc_export_dashboard_csv' ) ); ?>" />
							<input type="hidden" name="month" value="<?php echo esc_attr( (string) $data['month'] ); ?>" />
							<button type="submit" class="button"><?php echo esc_html__( 'Export CSV', 'view-counter' ); ?></button>
						</form>
						<form method="get" action="<?php echo esc_url( $export_url ); ?>" style="margin:0;">
							<input type="hidden" name="action" value="vc_export_dashboard_json" />
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'vc_export_dashboard_json' ) ); ?>" />
							<input type="hidden" name="month" value="<?php echo esc_attr( (string) $data['month'] ); ?>" />
							<button type="submit" class="button"><?php echo esc_html__( 'Export JSON', 'view-counter' ); ?></button>
						</form>
						<button type="button" class="button vc-copy-api-url" data-url="<?php echo esc_attr( add_query_arg( 'month', (string) $data['month'], rest_url( self::REST_NAMESPACE . '/dashboard/month' ) ) ); ?>">
							<?php echo esc_html__( 'Copy API URL', 'view-counter' ); ?>
						</button>
						<span class="vc-copy-api-status" aria-live="polite"></span>
					</div>
				</div>
				<div class="vc-month-chart">
					<?php $this->render_dashboard_month_chart_markup( $data ); ?>
				</div>
				<div class="vc-month-top">
					<h4><?php echo esc_html__( 'Top Posts This Month', 'view-counter' ); ?></h4>
					<div class="vc-month-top-chart">
						<?php $this->render_dashboard_top_posts_chart_markup( $data ); ?>
					</div>
				</div>
				<p class="description" style="margin-top:8px;">
					<?php echo esc_html__( 'Browse up to the last 12 months. Daily history starts when View Counter daily tracking is enabled in this version.', 'view-counter' ); ?>
				</p>
			</div>
			<?php
		}

		/**
		 * Render chart bars and axis markup for dashboard widget.
		 *
		 * @param array $data Month dataset.
		 * @return void
		 */
		private function render_dashboard_month_chart_markup( $data ) {
			$values = isset( $data['data'] ) && is_array( $data['data'] ) ? array_map( 'absint', $data['data'] ) : array();
			$labels = isset( $data['labels'] ) && is_array( $data['labels'] ) ? array_map( 'absint', $data['labels'] ) : array();
			$month  = isset( $data['month'] ) ? sanitize_text_field( (string) $data['month'] ) : '';
			$max    = isset( $data['max'] ) ? max( 0, (int) $data['max'] ) : 0;
			$scale_max = isset( $data['chart_scale_max'] ) ? max( 1, (int) $data['chart_scale_max'] ) : max( 1, $max );
			$ticks = isset( $data['chart_ticks'] ) && is_array( $data['chart_ticks'] ) ? array_map( 'absint', $data['chart_ticks'] ) : array( 0, $scale_max );

			if ( empty( $values ) ) {
				echo '<p class="vc-chart-empty">' . esc_html__( 'No data.', 'view-counter' ) . '</p>';
				return;
			}

			echo '<div class="vc-chart-shell">';
			echo '<div class="vc-chart-y">';
			foreach ( array_reverse( $ticks ) as $tick ) {
				echo '<span class="vc-chart-y-label">' . esc_html( number_format_i18n( (int) $tick ) ) . '</span>';
			}
			echo '</div>';
			echo '<div class="vc-chart-plot">';
			echo '<div class="vc-chart-grid">';
			foreach ( $ticks as $tick ) {
				unset( $tick );
				echo '<span class="vc-chart-grid-line"></span>';
			}
			echo '</div>';
			echo '<div class="vc-chart-bars">';
			foreach ( $values as $index => $value ) {
				$height = ( $scale_max > 0 ) ? max( 2, (int) round( ( $value / $scale_max ) * 100 ) ) : 0;
				$day_num = isset( $labels[ $index ] ) ? absint( $labels[ $index ] ) : ( $index + 1 );
				$date_label = sprintf(
					/* translators: %d: day of month */
					__( 'Day %d', 'view-counter' ),
					$day_num
				);
				if ( preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
					$iso_date = sprintf( '%s-%02d', $month, $day_num );
					$ts       = strtotime( $iso_date . ' 00:00:00' );
					if ( false !== $ts ) {
						$date_label = wp_date( get_option( 'date_format' ), $ts );
					} else {
						$date_label = $iso_date;
					}
				}
				$aria_label = sprintf(
					/* translators: 1: date label, 2: view count */
					__( '%1$s: %2$s views', 'view-counter' ),
					$date_label,
					number_format_i18n( $value )
				);
				echo '<div class="vc-chart-bar-wrap">';
				echo '<div class="vc-chart-bar' . ( 0 === $value ? ' is-zero' : '' ) . '" style="height:' . esc_attr( (string) $height ) . '%" tabindex="0" aria-label="' . esc_attr( $aria_label ) . '"></div>';
				echo '<div class="vc-chart-tooltip" aria-hidden="true">';
				echo '<div class="vc-chart-tooltip-date">' . esc_html( $date_label ) . '</div>';
				echo '<div class="vc-chart-tooltip-value">' . esc_html( sprintf( __( '%s views', 'view-counter' ), number_format_i18n( $value ) ) ) . '</div>';
				echo '</div>';
				echo '</div>';
			}
			echo '</div>';
			echo '</div>';
			echo '</div>';

			$mid_label = ! empty( $labels ) ? (string) ( $labels[ (int) floor( ( count( $labels ) - 1 ) / 2 ) ] ?? '' ) : '';
			$end_label = ! empty( $labels ) ? (string) end( $labels ) : '';
			echo '<div class="vc-chart-axis"><span>1</span><span>' . esc_html( $mid_label ) . '</span><span>' . esc_html( $end_label ) . '</span></div>';
		}

		/**
		 * Render 12-month trend chart on the plugin dashboard page.
		 *
		 * @param array $monthly_trend Trend rows.
		 * @return void
		 */
		private function render_admin_monthly_trend_chart( $monthly_trend ) {
			$monthly_trend = is_array( $monthly_trend ) ? $monthly_trend : array();
			if ( empty( $monthly_trend ) ) {
				echo '<p>' . esc_html__( 'No monthly trend data yet.', 'view-counter' ) . '</p>';
				return;
			}

			$max = 0;
			foreach ( $monthly_trend as $row ) {
				$max = max( $max, absint( $row['total'] ?? 0 ) );
			}
			$scale = $this->get_chart_scale_data( $max );

			echo '<div class="vc-chart-shell">';
			echo '<div class="vc-chart-y">';
			foreach ( array_reverse( (array) $scale['ticks'] ) as $tick ) {
				echo '<span class="vc-chart-y-label">' . esc_html( number_format_i18n( (int) $tick ) ) . '</span>';
			}
			echo '</div><div class="vc-chart-plot"><div class="vc-chart-grid">';
			foreach ( (array) $scale['ticks'] as $tick ) {
				unset( $tick );
				echo '<span class="vc-chart-grid-line"></span>';
			}
			echo '</div><div class="vc-chart-bars">';
			foreach ( $monthly_trend as $row ) {
				$total  = absint( $row['total'] ?? 0 );
				$height = ( (int) $scale['max'] > 0 ) ? max( 2, (int) round( ( $total / (int) $scale['max'] ) * 100 ) ) : 0;
				$title  = sprintf(
					/* translators: 1: month label, 2: total views */
					__( '%1$s: %2$s views', 'view-counter' ),
					(string) ( $row['label'] ?? '' ),
					number_format_i18n( $total )
				);
				echo '<div class="vc-chart-bar-wrap"><div class="vc-chart-bar" style="height:' . esc_attr( (string) $height ) . '%" title="' . esc_attr( $title ) . '"></div></div>';
			}
			echo '</div></div></div>';

			echo '<div class="vc-chart-axis">';
			echo '<span>' . esc_html( (string) ( $monthly_trend[0]['label'] ?? '' ) ) . '</span>';
			echo '<span>' . esc_html( (string) ( $monthly_trend[ (int) floor( ( count( $monthly_trend ) - 1 ) / 2 ) ]['label'] ?? '' ) ) . '</span>';
			echo '<span>' . esc_html( (string) ( $monthly_trend[ count( $monthly_trend ) - 1 ]['label'] ?? '' ) ) . '</span>';
			echo '</div>';
		}

		/**
		 * Render list of top posts with view counts.
		 *
		 * @param array $posts Posts.
		 * @return void
		 */
		private function render_admin_top_posts_list( $posts ) {
			$posts = is_array( $posts ) ? $posts : array();
			if ( empty( $posts ) ) {
				echo '<p>' . esc_html__( 'No view data yet.', 'view-counter' ) . '</p>';
				return;
			}

			echo '<ol style="margin:0 0 0 20px;">';
			foreach ( $posts as $post ) {
				if ( ! ( $post instanceof WP_Post ) ) {
					continue;
				}
				$count = $this->get_post_views( (int) $post->ID );
				$link  = get_edit_post_link( $post->ID );
				echo '<li style="margin:0 0 8px;">';
				if ( $link ) {
					echo '<a href="' . esc_url( $link ) . '">' . esc_html( get_the_title( $post ) ) . '</a>';
				} else {
					echo esc_html( get_the_title( $post ) );
				}
				echo '<br /><span style="color:#50575e;">' . esc_html( number_format_i18n( $count ) ) . ' ' . esc_html__( 'views', 'view-counter' ) . '</span>';
				echo '</li>';
			}
			echo '</ol>';
		}

		/**
		 * Render top posts monthly bar chart markup for dashboard widget.
		 *
		 * @param array $data Month dataset.
		 * @return void
		 */
		private function render_dashboard_top_posts_chart_markup( $data ) {
			$items = isset( $data['top_posts'] ) && is_array( $data['top_posts'] ) ? $data['top_posts'] : array();
			if ( empty( $items ) ) {
				echo '<p class="vc-chart-empty">' . esc_html__( 'No monthly post data yet.', 'view-counter' ) . '</p>';
				return;
			}

			$max = 0;
			foreach ( $items as $item ) {
				$value = isset( $item['views'] ) ? absint( $item['views'] ) : 0;
				if ( $value > $max ) {
					$max = $value;
				}
			}

			echo '<div class="vc-top-bars">';
			foreach ( $items as $item ) {
				$post_id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
				$title   = isset( $item['title'] ) ? (string) $item['title'] : '';
				$url     = isset( $item['url'] ) ? (string) $item['url'] : '';
				$views   = isset( $item['views'] ) ? absint( $item['views'] ) : 0;
				$width   = ( $max > 0 ) ? max( 2, (int) round( ( $views / $max ) * 100 ) ) : 0;

				echo '<div class="vc-top-bar-row">';
				echo '<div class="vc-top-bar-label">';
				if ( $url ) {
					echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ? $title : '#' . $post_id ) . '</a>';
				} else {
					echo esc_html( $title ? $title : '#' . $post_id );
				}
				echo '</div>';
				echo '<div class="vc-top-bar-track"><div class="vc-top-bar-fill" style="width:' . esc_attr( (string) $width ) . '%"></div></div>';
				echo '<div class="vc-top-bar-value">' . esc_html( number_format_i18n( $views ) ) . '</div>';
				echo '</div>';
			}
			echo '</div>';
		}

		/**
		 * Register dashboard widget.
		 *
		 * @return void
		 */
		public function register_dashboard_widget() {
			if ( ! current_user_can( 'edit_posts' ) ) {
				return;
			}

			if ( ! (int) $this->get_setting( 'show_dashboard', 1 ) ) {
				return;
			}

			wp_add_dashboard_widget(
				'vc_dashboard_widget',
				__( 'Post View Stats', 'view-counter' ),
				array( $this, 'render_dashboard_widget' )
			);
		}

		/**
		 * Render dashboard widget.
		 *
		 * @return void
		 */
		public function render_dashboard_widget() {
			global $wpdb;

			$enabled_types = (array) $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) );
			$limit         = (int) $this->get_setting( 'top_limit', 10 );

			$top = new WP_Query(
				array(
					'post_type'              => $enabled_types,
					'post_status'            => 'publish',
					'posts_per_page'         => max( 1, min( 50, $limit ) ),
					'ignore_sticky_posts'    => true,
					'no_found_rows'          => true,
					'meta_key'               => self::META_KEY,
					'orderby'                => 'meta_value_num',
					'order'                  => 'DESC',
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			$total_views = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(CAST(pm.meta_value AS UNSIGNED)),0)
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key = %s
					 AND p.post_status = 'publish'",
					self::META_KEY
				)
			);

			echo '<p><strong>' . esc_html__( 'Total tracked views', 'view-counter' ) . ':</strong> ' . esc_html( number_format_i18n( $total_views ) ) . '</p>';
			$this->render_dashboard_monthly_graph();

			if ( empty( $top->posts ) ) {
				echo '<p>' . esc_html__( 'No views tracked yet.', 'view-counter' ) . '</p>';
				return;
			}

			echo '<ol style="margin-left:20px;">';
			foreach ( $top->posts as $post ) {
				$count = $this->get_post_views( (int) $post->ID );
				$link  = get_edit_post_link( $post->ID );
				echo '<li>';
				if ( $link ) {
					echo '<a href="' . esc_url( $link ) . '">' . esc_html( get_the_title( $post ) ) . '</a>';
				} else {
					echo esc_html( get_the_title( $post ) );
				}
				echo ' <span style="color:#666">(' . esc_html( number_format_i18n( $count ) ) . ')</span>';
				echo '</li>';
			}
			echo '</ol>';
		}

		/**
		 * Add Views admin column.
		 *
		 * @param array $columns Columns.
		 * @return array
		 */
		public function add_views_column( $columns ) {
			if ( ! (int) $this->get_setting( 'show_admin_column', 1 ) ) {
				return $columns;
			}

			$columns['vc_views'] = __( 'Views', 'view-counter' );
			return $columns;
		}

		/**
		 * Render Views admin column.
		 *
		 * @param string $column Column key.
		 * @param int    $post_id Post ID.
		 * @return void
		 */
		public function render_views_column( $column, $post_id ) {
			if ( 'vc_views' !== $column ) {
				return;
			}

			echo esc_html( number_format_i18n( $this->get_post_views( (int) $post_id ) ) );
		}

		/**
		 * Make Views column sortable.
		 *
		 * @param array $columns Columns.
		 * @return array
		 */
		public function make_views_column_sortable( $columns ) {
			if ( ! (int) $this->get_setting( 'show_admin_column', 1 ) ) {
				return $columns;
			}

			$columns['vc_views'] = 'vc_views';
			return $columns;
		}

		/**
		 * Handle admin sorting and developer-friendly query ordering.
		 *
		 * @param WP_Query $query Query object.
		 * @return void
		 */
		public function handle_admin_and_custom_query_sorting( $query ) {
			if ( ! ( $query instanceof WP_Query ) ) {
				return;
			}

			$orderby = $query->get( 'orderby' );
			$custom  = $query->get( 'vc_orderby_views' );

			if ( is_admin() ) {
				if ( 'vc_views' !== $orderby ) {
					return;
				}

				$query->set( 'meta_key', self::META_KEY );
				$query->set( 'orderby', 'meta_value_num' );
				return;
			}

			if ( 'view_counter_views' === $orderby || ! empty( $custom ) ) {
				$query->set( 'meta_key', self::META_KEY );
				$query->set( 'orderby', 'meta_value_num' );
			}
		}

		/**
		 * Register meta boxes for manual adjustment.
		 *
		 * @return void
		 */
		public function register_meta_boxes() {
			$post_types = get_post_types(
				array(
					'show_ui' => true,
				),
				'names'
			);

			foreach ( $post_types as $post_type ) {
				add_meta_box(
					'vc_post_views',
					__( 'View Counter', 'view-counter' ),
					array( $this, 'render_views_meta_box' ),
					$post_type,
					'side',
					'default'
				);
			}
		}

		/**
		 * Render a read-only current views row in the Publish box.
		 *
		 * @return void
		 */
		public function render_publish_box_views_row() {
			global $post;

			if ( ! ( $post instanceof WP_Post ) ) {
				return;
			}

			if ( wp_is_post_revision( $post->ID ) ) {
				return;
			}

			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				return;
			}

			$enabled_types = (array) $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) );
			if ( ! in_array( $post->post_type, $enabled_types, true ) ) {
				return;
			}

			$count = $this->get_post_views( (int) $post->ID );
			?>
			<div class="misc-pub-section misc-pub-vc-views">
				<span class="dashicons dashicons-visibility" aria-hidden="true" style="margin-top:2px;color:#646970;"></span>
				<strong style="margin-left:4px;"><?php echo esc_html__( 'Views:', 'view-counter' ); ?></strong>
				<span><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
				<span class="description" style="display:block;margin-top:4px;">
					<?php echo esc_html__( 'Edit manually in the View Counter box below.', 'view-counter' ); ?>
				</span>
			</div>
			<?php
		}

		/**
		 * Render views meta box.
		 *
		 * @param WP_Post $post Post.
		 * @return void
		 */
		public function render_views_meta_box( $post ) {
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				return;
			}

			$count = $this->get_post_views( (int) $post->ID );
			wp_nonce_field( 'vc_save_post_views_' . $post->ID, 'vc_post_views_nonce' );
			?>
			<p><?php echo esc_html__( 'Current view count for this item.', 'view-counter' ); ?></p>
			<p>
				<label for="vc-post-views-value"><strong><?php echo esc_html__( 'Views', 'view-counter' ); ?></strong></label>
				<input type="number" class="small-text" min="0" id="vc-post-views-value" name="vc_post_views_value" value="<?php echo esc_attr( $count ); ?>" />
			</p>
			<p class="description"><?php echo esc_html__( 'Manual adjustment is useful after migration or content cleanup.', 'view-counter' ); ?></p>
			<?php
		}

		/**
		 * Save views from meta box.
		 *
		 * @param int     $post_id Post ID.
		 * @param WP_Post $post Post object.
		 * @return void
		 */
		public function save_post_views_meta_box( $post_id, $post ) {
			if ( ! isset( $_POST['vc_post_views_nonce'] ) ) {
				return;
			}

			if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
				return;
			}

			$nonce = sanitize_text_field( wp_unslash( $_POST['vc_post_views_nonce'] ) );
			if ( ! wp_verify_nonce( $nonce, 'vc_save_post_views_' . $post_id ) ) {
				return;
			}

			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return;
			}

			if ( ! isset( $_POST['vc_post_views_value'] ) ) {
				return;
			}

			$value = absint( wp_unslash( $_POST['vc_post_views_value'] ) );
			$this->set_post_views( (int) $post_id, $value );
		}

		/**
		 * Default count formatter filter callback.
		 *
		 * @param string $formatted Formatted string.
		 * @param int    $count Raw count.
		 * @return string
		 */
		/**
		 * Reporting presets for the Reporting tab.
		 *
		 * @return array<string,string>
		 */
		private function get_report_presets() {
			return array(
				'7d'     => __( 'Last 7 days', 'view-counter' ),
				'30d'    => __( 'Last 30 days', 'view-counter' ),
				'90d'    => __( 'Last 90 days', 'view-counter' ),
				'180d'   => __( 'Last 6 months', 'view-counter' ),
				'365d'   => __( 'Last year', 'view-counter' ),
				'730d'   => __( 'Last 2 years', 'view-counter' ),
				'mtd'    => __( 'Month to date', 'view-counter' ),
				'custom' => __( 'Custom range', 'view-counter' ),
			);
		}

		/**
		 * Reporting post type options.
		 *
		 * @return array<string,string>
		 */
		private function get_reporting_post_type_options() {
			$options = array( 'all' => __( 'All enabled post types', 'view-counter' ) );
			foreach ( (array) $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) ) as $post_type ) {
				$obj = get_post_type_object( (string) $post_type );
				$options[ (string) $post_type ] = $obj ? (string) $obj->labels->singular_name : (string) $post_type;
			}
			return $options;
		}

		/**
		 * Sanitize reporting scheduler settings.
		 *
		 * @param array $settings Raw settings.
		 * @return array
		 */
		private function sanitize_reporting_settings( $settings ) {
			$settings  = is_array( $settings ) ? $settings : array();
			$can_scheduled_reports = $this->is_premium_feature_enabled( 'scheduled_reports' );
			$can_advanced_reporting = $this->is_premium_feature_enabled( 'advanced_reporting' );
			$presets   = array_keys( $this->get_report_presets() );
			$posttypes = array_keys( $this->get_reporting_post_type_options() );
			$frequency = isset( $settings['frequency'] ) ? sanitize_key( (string) $settings['frequency'] ) : 'weekly';
			if ( ! in_array( $frequency, array( 'weekly', 'monthly' ), true ) ) {
				$frequency = 'weekly';
			}
			$preset = isset( $settings['preset'] ) ? sanitize_key( (string) $settings['preset'] ) : '30d';
			if ( ! in_array( $preset, $presets, true ) || 'custom' === $preset ) {
				$preset = '30d';
			}
			$post_type = isset( $settings['post_type'] ) ? sanitize_key( (string) $settings['post_type'] ) : 'all';
			if ( ! in_array( $post_type, $posttypes, true ) ) {
				$post_type = 'all';
			}
			if ( ! $can_advanced_reporting ) {
				$post_type = 'all';
			}
			$emails = array();
			foreach ( preg_split( '/[\r\n,;]+/', (string) ( $settings['emails'] ?? '' ) ) as $email ) {
				$email = sanitize_email( trim( (string) $email ) );
				if ( $email && is_email( $email ) ) {
					$emails[] = $email;
				}
			}
			return array(
				'enabled'   => ( $can_scheduled_reports && ! empty( $settings['enabled'] ) ) ? 1 : 0,
				'frequency' => $frequency,
				'emails'    => $can_scheduled_reports ? implode( ', ', array_unique( $emails ) ) : '',
				'preset'    => $preset,
				'post_type' => $post_type,
				'notes'     => $can_advanced_reporting ? sanitize_textarea_field( (string) ( $settings['notes'] ?? '' ) ) : '',
			);
		}

		/**
		 * Get reporting scheduler settings.
		 *
		 * @return array
		 */
		private function get_reporting_settings() {
			$saved = get_option( self::REPORTING_OPTION_KEY, array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}
			$defaults = array(
				'enabled'   => 0,
				'frequency' => 'weekly',
				'emails'    => '',
				'preset'    => '30d',
				'post_type' => 'all',
				'notes'     => '',
			);
			return wp_parse_args( $this->sanitize_reporting_settings( $saved ), $defaults );
		}

		/**
		 * Check whether a premium feature is enabled via Pro add-on.
		 *
		 * @param string $feature Feature key.
		 * @return bool
		 */
		private function is_premium_feature_enabled( $feature ) {
			$feature = sanitize_key( (string) $feature );
			if ( '' === $feature ) {
				return false;
			}

			if ( function_exists( 'vc_pro_has_feature' ) ) {
				return (bool) vc_pro_has_feature( $feature );
			}

			return (bool) apply_filters( 'vc_feature_enabled', false, $feature );
		}

		/**
		 * Render a compact Pro upsell/locked panel.
		 *
		 * @param string $title Panel title.
		 * @param string $description Panel description.
		 * @param string $feature Feature key.
		 * @return void
		 */
		private function render_pro_locked_panel( $title, $description, $feature ) {
			echo '<div style="border:1px dashed #c3c4c7;background:#fcfcfc;padding:12px;border-radius:4px;">';
			echo '<div style="display:flex;justify-content:space-between;gap:8px;align-items:center;">';
			echo '<strong>' . esc_html( $title ) . '</strong>';
			echo '<span style="font-size:11px;background:#f0f0f1;border:1px solid #dcdcde;padding:2px 6px;border-radius:999px;">' . esc_html__( 'Pro', 'view-counter' ) . '</span>';
			echo '</div>';
			echo '<p style="margin:8px 0 0;color:#50575e;">' . esc_html( $description ) . '</p>';
			echo '<p style="margin:8px 0 0;"><code>' . esc_html( $feature ) . '</code> ' . esc_html__( 'feature gate', 'view-counter' ) . '</p>';
			echo '</div>';
		}

		/**
		 * Build report context from request values.
		 *
		 * @param array $request Request array.
		 * @return array
		 */
		private function get_report_context_from_request( $request ) {
			$advanced_reporting_enabled = $this->is_premium_feature_enabled( 'advanced_reporting' );
			$presets = array_keys( $this->get_report_presets() );
			$types   = array_keys( $this->get_reporting_post_type_options() );
			$preset  = isset( $request['report_preset'] ) ? sanitize_key( wp_unslash( $request['report_preset'] ) ) : '30d';
			if ( ! in_array( $preset, $presets, true ) ) {
				$preset = '30d';
			}
			$post_type = isset( $request['report_post_type'] ) ? sanitize_key( wp_unslash( $request['report_post_type'] ) ) : 'all';
			if ( ! in_array( $post_type, $types, true ) ) {
				$post_type = 'all';
			}
			if ( ! $advanced_reporting_enabled ) {
				$post_type = 'all';
			}
			$notes = $advanced_reporting_enabled && isset( $request['report_notes'] ) ? sanitize_textarea_field( wp_unslash( $request['report_notes'] ) ) : '';
			$tz    = wp_timezone();
			$today = new DateTime( current_time( 'Y-m-d' ), $tz );
			$start = clone $today;
			$end   = clone $today;
			switch ( $preset ) {
				case '7d':
					$start->sub( new DateInterval( 'P6D' ) );
					break;
				case '90d':
					$start->sub( new DateInterval( 'P89D' ) );
					break;
				case '180d':
					$start->sub( new DateInterval( 'P179D' ) );
					break;
				case '365d':
					$start->sub( new DateInterval( 'P364D' ) );
					break;
				case '730d':
					$start->sub( new DateInterval( 'P729D' ) );
					break;
				case 'mtd':
					$start = new DateTime( $today->format( 'Y-m-01' ), $tz );
					break;
				case 'custom':
					$req_start = isset( $request['report_start'] ) ? sanitize_text_field( wp_unslash( $request['report_start'] ) ) : '';
					$req_end   = isset( $request['report_end'] ) ? sanitize_text_field( wp_unslash( $request['report_end'] ) ) : '';
					if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $req_start ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $req_end ) ) {
						$start = new DateTime( $req_start, $tz );
						$end   = new DateTime( $req_end, $tz );
					} else {
						$preset = '30d';
						$start->sub( new DateInterval( 'P29D' ) );
					}
					break;
				case '30d':
				default:
					$start->sub( new DateInterval( 'P29D' ) );
					break;
			}
			if ( $start > $end ) {
				$tmp = $start;
				$start = $end;
				$end = $tmp;
			}
			$end_exclusive = clone $end;
			$end_exclusive->modify( '+1 day' );
			$days = (int) $start->diff( $end )->format( '%a' ) + 1;
			$prev_end = clone $start;
			$prev_end->modify( '-1 day' );
			$prev_start = clone $prev_end;
			$prev_start->sub( new DateInterval( 'P' . max( 0, $days - 1 ) . 'D' ) );
			$prev_end_exclusive = clone $prev_end;
			$prev_end_exclusive->modify( '+1 day' );
			return array(
				'preset'              => $preset,
				'post_type'           => $post_type,
				'notes'               => $notes,
				'start'               => $start->format( 'Y-m-d' ),
				'end'                 => $end->format( 'Y-m-d' ),
				'end_exclusive'       => $end_exclusive->format( 'Y-m-d' ),
				'prev_start'          => $prev_start->format( 'Y-m-d' ),
				'prev_end'            => $prev_end->format( 'Y-m-d' ),
				'prev_end_exclusive'  => $prev_end_exclusive->format( 'Y-m-d' ),
				'days'                => $days,
			);
		}

		/**
		 * Build report dataset.
		 *
		 * @param array $context Report context.
		 * @return array
		 */
		private function get_reporting_dataset( $context ) {
			global $wpdb;
			$start        = (string) $context['start'];
			$end_exclusive = (string) $context['end_exclusive'];
			$prev_start   = (string) $context['prev_start'];
			$prev_end_exclusive = (string) $context['prev_end_exclusive'];
			$selected_type = (string) $context['post_type'];
			$daily_table   = self::get_daily_stats_table_name();
			$post_daily    = self::get_daily_post_stats_table_name();
			$enabled_types = array_values( array_filter( array_map( 'sanitize_key', (array) $this->get_setting( 'enabled_post_types', array( 'post', 'page' ) ) ) ) );
			if ( empty( $enabled_types ) ) {
				$enabled_types = array( 'post', 'page' );
			}
			$query_types   = ( 'all' === $selected_type ) ? $enabled_types : array( $selected_type );
			$placeholders  = implode( ',', array_fill( 0, count( $query_types ), '%s' ) );

			if ( 'all' === $selected_type ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT day_date, view_count FROM {$daily_table} WHERE day_date >= %s AND day_date < %s ORDER BY day_date ASC",
						$start,
						$end_exclusive
					)
				);
				$prev_total = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COALESCE(SUM(view_count),0) FROM {$daily_table} WHERE day_date >= %s AND day_date < %s",
						$prev_start,
						$prev_end_exclusive
					)
				);
			} else {
				$sql = "SELECT d.day_date, SUM(d.view_count) AS view_count
					FROM {$post_daily} d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
					WHERE d.day_date >= %s AND d.day_date < %s AND p.post_type IN ({$placeholders})
					GROUP BY d.day_date ORDER BY d.day_date ASC";
				$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $start, $end_exclusive ), $query_types ) ) );
				$sql_prev = "SELECT COALESCE(SUM(d.view_count),0)
					FROM {$post_daily} d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
					WHERE d.day_date >= %s AND d.day_date < %s AND p.post_type IN ({$placeholders})";
				$prev_total = (int) $wpdb->get_var( $wpdb->prepare( $sql_prev, array_merge( array( $prev_start, $prev_end_exclusive ), $query_types ) ) );
			}

			$daily_map = array();
			foreach ( (array) $rows as $row ) {
				$daily_map[ (string) $row->day_date ] = max( 0, (int) $row->view_count );
			}
			$labels = array();
			$values = array();
			$daily_rows = array();
			$total = 0;
			$max   = 0;
			$active_days = 0;
			$cursor = new DateTime( $start, wp_timezone() );
			$end_dt = new DateTime( $end_exclusive, wp_timezone() );
			while ( $cursor < $end_dt ) {
				$day = $cursor->format( 'Y-m-d' );
				$val = isset( $daily_map[ $day ] ) ? (int) $daily_map[ $day ] : 0;
				$labels[] = $day;
				$values[] = $val;
				$daily_rows[] = array(
					'date'  => $day,
					'label' => wp_date( get_option( 'date_format' ), $cursor->getTimestamp() ),
					'views' => $val,
				);
				$total += $val;
				if ( $val > 0 ) {
					++$active_days;
				}
				$max = max( $max, $val );
				$cursor->modify( '+1 day' );
			}

			$top_sql = "SELECT d.post_id, SUM(d.view_count) AS views
				FROM {$post_daily} d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
				WHERE d.day_date >= %s AND d.day_date < %s AND p.post_type IN ({$placeholders}) AND p.post_status IN ('publish','private')
				GROUP BY d.post_id ORDER BY views DESC LIMIT 15";
			$top_rows = $wpdb->get_results( $wpdb->prepare( $top_sql, array_merge( array( $start, $end_exclusive ), $query_types ) ) );
			$top_posts = array();
			foreach ( (array) $top_rows as $row ) {
				$post_id = absint( $row->post_id );
				if ( $post_id <= 0 ) {
					continue;
				}
				$top_posts[] = array(
					'id'    => $post_id,
					'title' => get_the_title( $post_id ),
					'url'   => get_permalink( $post_id ),
					'type'  => get_post_type( $post_id ),
					'views' => max( 0, (int) $row->views ),
				);
			}

			$type_sql = "SELECT p.post_type, SUM(d.view_count) AS views
				FROM {$post_daily} d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
				WHERE d.day_date >= %s AND d.day_date < %s AND p.post_type IN ({$placeholders})
				GROUP BY p.post_type ORDER BY views DESC";
			$type_rows = $wpdb->get_results( $wpdb->prepare( $type_sql, array_merge( array( $start, $end_exclusive ), $query_types ) ) );
			$type_breakdown = array();
			foreach ( (array) $type_rows as $row ) {
				$obj = get_post_type_object( (string) $row->post_type );
				$type_breakdown[] = array(
					'label'     => $obj ? (string) $obj->labels->singular_name : (string) $row->post_type,
					'post_type' => (string) $row->post_type,
					'views'     => max( 0, (int) $row->views ),
				);
			}

			$unique_sql = "SELECT COUNT(DISTINCT d.post_id)
				FROM {$post_daily} d INNER JOIN {$wpdb->posts} p ON p.ID = d.post_id
				WHERE d.day_date >= %s AND d.day_date < %s AND p.post_type IN ({$placeholders})";
			$unique_posts = (int) $wpdb->get_var( $wpdb->prepare( $unique_sql, array_merge( array( $start, $end_exclusive ), $query_types ) ) );

			$weekday_totals = array_fill( 1, 7, 0 );
			foreach ( $daily_rows as $row ) {
				$w = (int) gmdate( 'N', strtotime( (string) $row['date'] ) );
				if ( isset( $weekday_totals[ $w ] ) ) {
					$weekday_totals[ $w ] += (int) $row['views'];
				}
			}
			$weekday_labels = array( 1 => __( 'Mon', 'view-counter' ), 2 => __( 'Tue', 'view-counter' ), 3 => __( 'Wed', 'view-counter' ), 4 => __( 'Thu', 'view-counter' ), 5 => __( 'Fri', 'view-counter' ), 6 => __( 'Sat', 'view-counter' ), 7 => __( 'Sun', 'view-counter' ) );
			$weekday_breakdown = array();
			foreach ( $weekday_totals as $i => $v ) {
				$weekday_breakdown[] = array( 'label' => $weekday_labels[ $i ], 'views' => (int) $v );
			}

			$scale = $this->get_chart_scale_data( $max );
			$delta = $total - $prev_total;
			$delta_pct = $prev_total > 0 ? round( ( $delta / $prev_total ) * 100, 1 ) : ( $total > 0 ? 100.0 : 0.0 );
			$best_index = ( $max > 0 ) ? array_search( $max, $values, true ) : false;
			$best_day = ( false !== $best_index && isset( $daily_rows[ $best_index ]['date'] ) ) ? (string) $daily_rows[ $best_index ]['date'] : '';

			return array(
				'total_views'         => (int) $total,
				'prev_total_views'    => (int) $prev_total,
				'delta'               => (int) $delta,
				'delta_percent'       => (float) $delta_pct,
				'days'                => count( $values ),
				'active_days'         => (int) $active_days,
				'average_daily_views' => count( $values ) ? round( $total / count( $values ), 1 ) : 0,
				'best_day'            => $best_day,
				'best_day_views'      => (int) $max,
				'unique_posts_viewed' => (int) $unique_posts,
				'daily_labels'        => $labels,
				'daily_values'        => $values,
				'daily_rows'          => $daily_rows,
				'chart_scale_max'     => (int) $scale['max'],
				'chart_ticks'         => (array) $scale['ticks'],
				'top_posts'           => $top_posts,
				'post_type_breakdown' => $type_breakdown,
				'weekday_breakdown'   => $weekday_breakdown,
			);
		}

		/**
		 * Render Reporting tab page.
		 *
		 * @return void
		 */
		public function render_reporting_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
			$context      = $this->get_report_context_from_request( $_GET );
			$report       = $this->get_reporting_dataset( $context );
			$presets      = $this->get_report_presets();
			$post_types   = $this->get_reporting_post_type_options();
			$sched        = $this->get_reporting_settings();
			$can_advanced_reporting = $this->is_premium_feature_enabled( 'advanced_reporting' );
			$can_scheduled_reports  = $this->is_premium_feature_enabled( 'scheduled_reports' );
			$can_pdf_branding       = $this->is_premium_feature_enabled( 'pdf_branding' );
			$best_day_str = ! empty( $report['best_day'] ) ? wp_date( get_option( 'date_format' ), strtotime( (string) $report['best_day'] ) ) : __( 'N/A', 'view-counter' );
			?>
			<div class="wrap">
				<h1><?php echo esc_html__( 'View Counter Reporting', 'view-counter' ); ?></h1>
				<p><?php echo esc_html__( 'Date-range reporting with comparisons, top content, and shareable PDF/print output.', 'view-counter' ); ?></p>
				<?php $this->render_admin_tabs( 'reporting' ); ?>

				<div style="background:#fff;border:1px solid #dcdcde;padding:12px;margin-bottom:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Run Report', 'view-counter' ); ?></h2>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
						<input type="hidden" name="page" value="view-counter" />
						<input type="hidden" name="tab" value="reporting" />
						<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;">
							<p style="margin:0;"><label for="vc-report-preset"><strong><?php echo esc_html__( 'Time Frame', 'view-counter' ); ?></strong></label><br /><select id="vc-report-preset" name="report_preset"><?php foreach ( $presets as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) $context['preset'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select></p>
							<p style="margin:0;"><label for="vc-report-start"><strong><?php echo esc_html__( 'Custom Start', 'view-counter' ); ?></strong></label><br /><input id="vc-report-start" type="date" name="report_start" value="<?php echo esc_attr( (string) $context['start'] ); ?>" /></p>
							<p style="margin:0;"><label for="vc-report-end"><strong><?php echo esc_html__( 'Custom End', 'view-counter' ); ?></strong></label><br /><input id="vc-report-end" type="date" name="report_end" value="<?php echo esc_attr( (string) $context['end'] ); ?>" /></p>
							<p style="margin:0;">
								<label for="vc-report-post-type"><strong><?php echo esc_html__( 'Post Type', 'view-counter' ); ?></strong></label><br />
								<select id="vc-report-post-type" name="report_post_type" <?php disabled( ! $can_advanced_reporting ); ?>>
									<?php foreach ( $post_types as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) $context['post_type'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?>
								</select>
								<?php if ( ! $can_advanced_reporting ) : ?><span class="description" style="display:block;"><?php echo esc_html__( 'Post type filtering is a Pro advanced reporting feature.', 'view-counter' ); ?></span><?php endif; ?>
							</p>
						</div>
						<p style="margin:12px 0 0;">
							<label for="vc-report-notes"><strong><?php echo esc_html__( 'Report Notes', 'view-counter' ); ?></strong></label><br />
							<textarea id="vc-report-notes" class="large-text" rows="3" name="report_notes" <?php disabled( ! $can_advanced_reporting ); ?>><?php echo esc_textarea( (string) $context['notes'] ); ?></textarea>
							<span class="description"><?php echo esc_html__( 'Annotations included in PDF export and scheduled emails.', 'view-counter' ); ?></span>
							<?php if ( ! $can_advanced_reporting ) : ?><br /><span class="description"><?php echo esc_html__( 'Notes/annotations are a Pro advanced reporting feature.', 'view-counter' ); ?></span><?php endif; ?>
						</p>
						<p style="margin:12px 0 0;"><?php submit_button( __( 'Run Report', 'view-counter' ), 'primary', 'submit', false ); ?></p>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank" style="margin-top:8px;">
						<input type="hidden" name="action" value="vc_export_report_pdf" />
						<input type="hidden" name="report_preset" value="<?php echo esc_attr( (string) $context['preset'] ); ?>" />
						<input type="hidden" name="report_start" value="<?php echo esc_attr( (string) $context['start'] ); ?>" />
						<input type="hidden" name="report_end" value="<?php echo esc_attr( (string) $context['end'] ); ?>" />
						<input type="hidden" name="report_post_type" value="<?php echo esc_attr( (string) $context['post_type'] ); ?>" />
						<input type="hidden" name="report_notes" value="<?php echo esc_attr( (string) $context['notes'] ); ?>" />
						<?php wp_nonce_field( 'vc_export_report_pdf', 'vc_report_pdf_nonce' ); ?>
						<?php submit_button( __( 'Download PDF (Print)', 'view-counter' ), 'secondary', 'submit', false ); ?>
					</form>
					<?php if ( ! $can_pdf_branding ) : ?>
						<div style="margin-top:10px;">
							<?php $this->render_pro_locked_panel( __( 'Branded PDF Reports', 'view-counter' ), __( 'Add your logo, company details, and custom PDF/report footer for client-ready exports.', 'view-counter' ), 'pdf_branding' ); ?>
						</div>
					<?php endif; ?>
				</div>

				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:16px;">
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Total Views', 'view-counter' ); ?></div><div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $report['total_views'] ) ); ?></div></div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Previous Period', 'view-counter' ); ?></div><div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $report['prev_total_views'] ) ); ?></div></div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Change', 'view-counter' ); ?></div><div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $report['delta'] ) ); ?></div><div style="font-size:12px;color:#50575e;"><?php echo esc_html( (float) $report['delta_percent'] . '%' ); ?></div></div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Average / Day', 'view-counter' ); ?></div><div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (float) $report['average_daily_views'], 1 ) ); ?></div></div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Active Days', 'view-counter' ); ?></div><div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $report['active_days'] ) ); ?></div></div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Best Day', 'view-counter' ); ?></div><div style="font-size:18px;font-weight:600;"><?php echo esc_html( $best_day_str ); ?></div><div style="font-size:12px;color:#50575e;"><?php echo esc_html( number_format_i18n( (int) $report['best_day_views'] ) . ' ' . __( 'views', 'view-counter' ) ); ?></div></div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;"><div style="font-size:12px;color:#50575e;"><?php echo esc_html__( 'Content Viewed', 'view-counter' ); ?></div><div style="font-size:24px;font-weight:600;"><?php echo esc_html( number_format_i18n( (int) $report['unique_posts_viewed'] ) ); ?></div></div>
				</div>

				<div style="background:#fff;border:1px solid #dcdcde;padding:12px;margin-bottom:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Daily Views Trend', 'view-counter' ); ?></h2>
					<?php $this->render_reporting_daily_chart( $report ); ?>
				</div>

				<div style="display:grid;grid-template-columns:2fr 1fr;gap:16px;">
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<h2 style="margin-top:0;"><?php echo esc_html__( 'Top Content', 'view-counter' ); ?></h2>
						<?php $this->render_reporting_top_posts_table( (array) $report['top_posts'] ); ?>
					</div>
					<div style="background:#fff;border:1px solid #dcdcde;padding:12px;">
						<?php if ( $can_advanced_reporting ) : ?>
							<h2 style="margin-top:0;"><?php echo esc_html__( 'Breakdowns', 'view-counter' ); ?></h2>
							<h3 style="margin:0 0 6px;"><?php echo esc_html__( 'By Post Type', 'view-counter' ); ?></h3>
							<?php $this->render_reporting_breakdown_table( (array) $report['post_type_breakdown'] ); ?>
							<h3 style="margin:12px 0 6px;"><?php echo esc_html__( 'By Weekday', 'view-counter' ); ?></h3>
							<?php $this->render_reporting_breakdown_table( (array) $report['weekday_breakdown'] ); ?>
						<?php else : ?>
							<h2 style="margin-top:0;"><?php echo esc_html__( 'Advanced Breakdowns', 'view-counter' ); ?></h2>
							<?php $this->render_pro_locked_panel( __( 'Advanced Reporting Breakdowns', 'view-counter' ), __( 'Unlock post-type filtering, weekday breakdowns, and additional report segmentation.', 'view-counter' ), 'advanced_reporting' ); ?>
						<?php endif; ?>
					</div>
				</div>

				<div style="background:#fff;border:1px solid #dcdcde;padding:12px;margin-top:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Daily Totals', 'view-counter' ); ?></h2>
					<?php $this->render_reporting_daily_table( (array) $report['daily_rows'] ); ?>
				</div>

				<div style="background:#fff;border:1px solid #dcdcde;padding:12px;margin-top:16px;">
					<h2 style="margin-top:0;"><?php echo esc_html__( 'Scheduled Email Reports', 'view-counter' ); ?></h2>
					<?php if ( $can_scheduled_reports ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="vc_save_reporting_settings" />
							<?php wp_nonce_field( 'vc_save_reporting_settings', 'vc_reporting_settings_nonce' ); ?>
							<table class="form-table" role="presentation"><tbody>
								<tr><th scope="row"><?php echo esc_html__( 'Enable', 'view-counter' ); ?></th><td><label><input type="checkbox" name="vc_reporting[enabled]" value="1" <?php checked( (int) $sched['enabled'], 1 ); ?> /> <?php echo esc_html__( 'Send scheduled reports', 'view-counter' ); ?></label></td></tr>
								<tr><th scope="row"><?php echo esc_html__( 'Frequency', 'view-counter' ); ?></th><td><select name="vc_reporting[frequency]"><option value="weekly" <?php selected( (string) $sched['frequency'], 'weekly' ); ?>><?php echo esc_html__( 'Weekly', 'view-counter' ); ?></option><option value="monthly" <?php selected( (string) $sched['frequency'], 'monthly' ); ?>><?php echo esc_html__( 'Monthly', 'view-counter' ); ?></option></select></td></tr>
								<tr><th scope="row"><?php echo esc_html__( 'Recipients', 'view-counter' ); ?></th><td><textarea name="vc_reporting[emails]" rows="3" class="large-text"><?php echo esc_textarea( (string) $sched['emails'] ); ?></textarea></td></tr>
								<tr><th scope="row"><?php echo esc_html__( 'Preset', 'view-counter' ); ?></th><td><select name="vc_reporting[preset]"><?php foreach ( $presets as $k => $v ) : if ( 'custom' === $k ) { continue; } ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) $sched['preset'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select></td></tr>
								<tr><th scope="row"><?php echo esc_html__( 'Post Type', 'view-counter' ); ?></th><td><select name="vc_reporting[post_type]" <?php disabled( ! $can_advanced_reporting ); ?>><?php foreach ( $post_types as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( (string) $sched['post_type'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select><?php if ( ! $can_advanced_reporting ) : ?><p class="description"><?php echo esc_html__( 'Scheduled report segmentation by post type requires Pro Advanced Reporting.', 'view-counter' ); ?></p><?php endif; ?></td></tr>
								<tr><th scope="row"><?php echo esc_html__( 'Notes', 'view-counter' ); ?></th><td><textarea name="vc_reporting[notes]" rows="4" class="large-text" <?php disabled( ! $can_advanced_reporting ); ?>><?php echo esc_textarea( (string) $sched['notes'] ); ?></textarea><?php if ( ! $can_advanced_reporting ) : ?><p class="description"><?php echo esc_html__( 'Scheduled report annotations require Pro Advanced Reporting.', 'view-counter' ); ?></p><?php endif; ?></td></tr>
							</tbody></table>
							<?php submit_button( __( 'Save Scheduled Report Settings', 'view-counter' ) ); ?>
						</form>
					<?php else : ?>
						<?php $this->render_pro_locked_panel( __( 'Scheduled Email Reports', 'view-counter' ), __( 'Send weekly/monthly reports to stakeholders with attachments and annotations.', 'view-counter' ), 'scheduled_reports' ); ?>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}

		private function render_reporting_daily_chart( $report ) {
			$values = array_map( 'absint', (array) ( $report['daily_values'] ?? array() ) );
			$labels = (array) ( $report['daily_labels'] ?? array() );
			$ticks  = array_map( 'absint', (array) ( $report['chart_ticks'] ?? array() ) );
			$scale_max = max( 1, (int) ( $report['chart_scale_max'] ?? 1 ) );
			if ( empty( $values ) ) {
				echo '<p class="vc-chart-empty">' . esc_html__( 'No data.', 'view-counter' ) . '</p>';
				return;
			}
			echo '<div class="vc-chart-shell"><div class="vc-chart-y">';
			foreach ( array_reverse( $ticks ) as $tick ) {
				echo '<span class="vc-chart-y-label">' . esc_html( number_format_i18n( (int) $tick ) ) . '</span>';
			}
			echo '</div><div class="vc-chart-plot"><div class="vc-chart-grid">';
			foreach ( $ticks as $tick ) {
				unset( $tick );
				echo '<span class="vc-chart-grid-line"></span>';
			}
			echo '</div><div class="vc-chart-bars">';
			foreach ( $values as $i => $value ) {
				$height = ( $scale_max > 0 ) ? max( 2, (int) round( ( $value / $scale_max ) * 100 ) ) : 0;
				$date_raw = (string) ( $labels[ $i ] ?? '' );
				$date_label = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_raw ) ? wp_date( get_option( 'date_format' ), strtotime( $date_raw ) ) : $date_raw;
				$tooltip_value = sprintf( __( '%s views', 'view-counter' ), number_format_i18n( $value ) );
				echo '<div class="vc-chart-bar-wrap"><div class="vc-chart-bar' . ( 0 === $value ? ' is-zero' : '' ) . '" tabindex="0" style="height:' . esc_attr( (string) $height ) . '%" aria-label="' . esc_attr( $date_label . ': ' . $tooltip_value ) . '"></div><div class="vc-chart-tooltip" aria-hidden="true"><div class="vc-chart-tooltip-date">' . esc_html( $date_label ) . '</div><div class="vc-chart-tooltip-value">' . esc_html( $tooltip_value ) . '</div></div></div>';
			}
			echo '</div></div></div>';
			$count = count( $labels );
			$idxs = array( 0, (int) floor( max( 0, $count - 1 ) / 2 ), max( 0, $count - 1 ) );
			echo '<div class="vc-chart-axis">';
			foreach ( $idxs as $idx ) {
				$d = (string) ( $labels[ $idx ] ?? '' );
				$txt = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? wp_date( 'j M', strtotime( $d ) ) : $d;
				echo '<span>' . esc_html( $txt ) . '</span>';
			}
			echo '</div>';
		}

		private function render_reporting_top_posts_table( $rows ) {
			if ( empty( $rows ) ) {
				echo '<p class="description">' . esc_html__( 'No top-content data for this range.', 'view-counter' ) . '</p>';
				return;
			}
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Content', 'view-counter' ) . '</th><th>' . esc_html__( 'Type', 'view-counter' ) . '</th><th style="width:120px;text-align:right;">' . esc_html__( 'Views', 'view-counter' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td>';
				if ( ! empty( $row['url'] ) ) {
					echo '<a href="' . esc_url( (string) $row['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) ( $row['title'] ?: '#' . (int) $row['id'] ) ) . '</a>';
				} else {
					echo esc_html( (string) ( $row['title'] ?: '#' . (int) $row['id'] ) );
				}
				echo '</td><td><code>' . esc_html( (string) ( $row['type'] ?? '' ) ) . '</code></td><td style="text-align:right;">' . esc_html( number_format_i18n( (int) ( $row['views'] ?? 0 ) ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		private function render_reporting_breakdown_table( $rows ) {
			if ( empty( $rows ) ) {
				echo '<p class="description">' . esc_html__( 'No data.', 'view-counter' ) . '</p>';
				return;
			}
			echo '<table class="widefat striped"><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</td><td style="width:120px;text-align:right;">' . esc_html( number_format_i18n( (int) ( $row['views'] ?? 0 ) ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		private function render_reporting_daily_table( $rows ) {
			if ( empty( $rows ) ) {
				echo '<p class="description">' . esc_html__( 'No daily totals recorded.', 'view-counter' ) . '</p>';
				return;
			}
			echo '<div style="max-height:320px;overflow:auto;border:1px solid #f0f0f1;"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'view-counter' ) . '</th><th style="width:120px;text-align:right;">' . esc_html__( 'Views', 'view-counter' ) . '</th><th style="width:120px;text-align:right;">' . esc_html__( 'DoD %', 'view-counter' ) . '</th></tr></thead><tbody>';
			$prev_views = null;
			foreach ( $rows as $row ) {
				$views = (int) ( $row['views'] ?? 0 );
				$change_html = '<span style="color:#8c8f94;">-</span>';
				if ( null !== $prev_views ) {
					if ( $prev_views > 0 ) {
						$pct   = round( ( ( $views - $prev_views ) / $prev_views ) * 100, 1 );
						$color = $pct > 0 ? '#008a20' : ( $pct < 0 ? '#b32d2e' : '#646970' );
						$sign  = $pct > 0 ? '+' : '';
						$change_html = '<span style="color:' . esc_attr( $color ) . ';font-weight:600;">' . esc_html( $sign . $pct . '%' ) . '</span>';
					} elseif ( $views > 0 ) {
						$change_html = '<span style="color:#008a20;font-weight:600;">' . esc_html__( 'New', 'view-counter' ) . '</span>';
					} else {
						$change_html = '<span style="color:#646970;">0%</span>';
					}
				}
				echo '<tr><td>' . esc_html( (string) ( $row['label'] ?? $row['date'] ?? '' ) ) . '</td><td style="text-align:right;">' . esc_html( number_format_i18n( $views ) ) . '</td><td style="text-align:right;">' . wp_kses_post( $change_html ) . '</td></tr>';
				$prev_views = $views;
			}
			echo '</tbody></table></div>';
		}

		public function handle_save_reporting_settings() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to do that.', 'view-counter' ) );
			}
			check_admin_referer( 'vc_save_reporting_settings', 'vc_reporting_settings_nonce' );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw = isset( $_POST['vc_reporting'] ) ? wp_unslash( $_POST['vc_reporting'] ) : array();
			if ( ! is_array( $raw ) ) {
				$raw = array();
			}
			if ( ! $this->is_premium_feature_enabled( 'scheduled_reports' ) ) {
				$raw['enabled'] = 0;
				$raw['emails']  = '';
			}
			update_option( self::REPORTING_OPTION_KEY, $this->sanitize_reporting_settings( $raw ) );
			$this->ensure_scheduled_report_cron();
			wp_safe_redirect( add_query_arg( array( 'page' => 'view-counter', 'tab' => 'reporting', 'vc_updated' => '1' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		public function register_cron_schedules( $schedules ) {
			$schedules['vc_weekly']  = array( 'interval' => WEEK_IN_SECONDS, 'display' => __( 'Once Weekly (View Counter)', 'view-counter' ) );
			$schedules['vc_monthly'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => __( 'Every 30 Days (View Counter)', 'view-counter' ) );
			return $schedules;
		}

		public function ensure_scheduled_report_cron() {
			if ( ! $this->is_premium_feature_enabled( 'scheduled_reports' ) ) {
				$event = wp_get_scheduled_event( self::CRON_HOOK_SCHEDULED_REPORT );
				if ( $event ) {
					wp_unschedule_event( $event->timestamp, self::CRON_HOOK_SCHEDULED_REPORT );
				}
				return;
			}
			$settings = $this->get_reporting_settings();
			$event    = wp_get_scheduled_event( self::CRON_HOOK_SCHEDULED_REPORT );
			if ( empty( $settings['enabled'] ) || empty( $settings['emails'] ) ) {
				if ( $event ) {
					wp_unschedule_event( $event->timestamp, self::CRON_HOOK_SCHEDULED_REPORT );
				}
				return;
			}
			$desired = ( 'monthly' === (string) $settings['frequency'] ) ? 'vc_monthly' : 'vc_weekly';
			if ( $event && $event->schedule !== $desired ) {
				wp_unschedule_event( $event->timestamp, self::CRON_HOOK_SCHEDULED_REPORT );
				$event = false;
			}
			if ( ! $event ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, $desired, self::CRON_HOOK_SCHEDULED_REPORT );
			}
		}

		public function send_scheduled_report_email() {
			if ( ! $this->is_premium_feature_enabled( 'scheduled_reports' ) ) {
				return;
			}
			$settings = $this->get_reporting_settings();
			if ( empty( $settings['enabled'] ) || empty( $settings['emails'] ) ) {
				return;
			}
			$context = $this->get_report_context_from_request(
				array(
					'report_preset'    => $settings['preset'],
					'report_post_type' => $settings['post_type'],
					'report_notes'     => $settings['notes'],
				)
			);
			$report = $this->get_reporting_dataset( $context );
			$uploads = wp_upload_dir();
			if ( empty( $uploads['basedir'] ) ) {
				return;
			}
			$dir = trailingslashit( (string) $uploads['basedir'] );
			$stamp = gmdate( 'Ymd-His' );
			$csv_path = $dir . 'vc-report-' . $stamp . '.csv';
			$html_path = $dir . 'vc-report-' . $stamp . '.html';
			$this->write_reporting_csv_file( $csv_path, $context, $report );
			$this->write_reporting_html_file( $html_path, $context, $report );
			$recipients = array_filter( array_map( 'trim', explode( ',', (string) $settings['emails'] ) ) );
			$subject = sprintf( __( '[%1$s] View Counter report (%2$s to %3$s)', 'view-counter' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (string) $context['start'], (string) $context['end'] );
			$body = sprintf(
				/* translators: 1: start date, 2: end date, 3: total views */
				__( "View Counter scheduled report\n\nRange: %1\$s to %2\$s\nTotal views: %3\$s\n\nNotes:\n", 'view-counter' ),
				(string) $context['start'],
				(string) $context['end'],
				number_format_i18n( (int) ( $report['total_views'] ?? 0 ) )
			) . (string) ( $context['notes'] ?? '' );
			wp_mail( $recipients, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ), array_filter( array( file_exists( $csv_path ) ? $csv_path : '', file_exists( $html_path ) ? $html_path : '' ) ) );
			if ( file_exists( $csv_path ) ) {
				wp_delete_file( $csv_path );
			}
			if ( file_exists( $html_path ) ) {
				wp_delete_file( $html_path );
			}
		}

		public function handle_report_pdf_export() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to export reports.', 'view-counter' ) );
			}
			check_admin_referer( 'vc_export_report_pdf', 'vc_report_pdf_nonce' );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$context = $this->get_report_context_from_request( $_POST );
			$report  = $this->get_reporting_dataset( $context );
			nocache_headers();
			header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
			$this->output_reporting_html_document( $context, $report, true );
			exit;
		}

		private function write_reporting_csv_file( $path, $context, $report ) {
			$fh = @fopen( $path, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $fh ) {
				return;
			}
			fputcsv( $fh, array( 'section', 'date', 'label', 'views', 'post_id', 'post_type', 'title', 'url' ) );
			foreach ( (array) ( $report['daily_rows'] ?? array() ) as $row ) {
				fputcsv( $fh, array( 'daily_totals', (string) ( $row['date'] ?? '' ), (string) ( $row['label'] ?? '' ), (int) ( $row['views'] ?? 0 ), '', '', '', '' ) );
			}
			foreach ( (array) ( $report['top_posts'] ?? array() ) as $row ) {
				fputcsv( $fh, array( 'top_posts', '', '', (int) ( $row['views'] ?? 0 ), (int) ( $row['id'] ?? 0 ), (string) ( $row['type'] ?? '' ), (string) ( $row['title'] ?? '' ), (string) ( $row['url'] ?? '' ) ) );
			}
			fputcsv( $fh, array( 'meta', 'start', (string) ( $context['start'] ?? '' ) ) );
			fputcsv( $fh, array( 'meta', 'end', (string) ( $context['end'] ?? '' ) ) );
			fclose( $fh );
		}

		private function write_reporting_html_file( $path, $context, $report ) {
			ob_start();
			$this->output_reporting_html_document( $context, $report, false );
			$html = ob_get_clean();
			if ( is_string( $html ) ) {
				file_put_contents( $path, $html ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		private function output_reporting_html_document( $context, $report, $autoprint ) {
			$pdf_branding_enabled = $this->is_premium_feature_enabled( 'pdf_branding' );
			$branding = array(
				'company_name' => '',
				'logo_url'     => '',
				'footer_text'  => '',
			);
			if ( $pdf_branding_enabled ) {
				$branding = wp_parse_args(
					(array) apply_filters( 'vc_report_pdf_branding', array(), $context, $report ),
					$branding
				);
			}
			?>
			<!doctype html>
			<html <?php language_attributes(); ?>>
			<head>
				<meta charset="<?php bloginfo( 'charset' ); ?>" />
				<meta name="viewport" content="width=device-width, initial-scale=1" />
				<title><?php echo esc_html__( 'View Counter Report', 'view-counter' ); ?></title>
				<style>body{font:14px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111827;margin:24px}h1,h2{margin:0 0 8px}h1{font-size:24px}h2{font-size:16px;margin-top:18px}.meta{color:#4b5563;margin-bottom:16px}.cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:12px 0 18px}.card{border:1px solid #d1d5db;border-radius:8px;padding:10px}.card .k{font-size:11px;color:#4b5563;text-transform:uppercase}.card .v{font-size:20px;font-weight:700}.grid{display:grid;grid-template-columns:2fr 1fr;gap:14px}table{border-collapse:collapse;width:100%;margin-top:8px}th,td{border:1px solid #e5e7eb;padding:6px 8px;text-align:left}th{background:#f9fafb}.num{text-align:right}.note{margin-top:12px;font-size:12px;color:#6b7280}@media print{body{margin:12mm}.no-print{display:none}}@media (max-width:900px){.cards{grid-template-columns:repeat(2,minmax(0,1fr))}.grid{grid-template-columns:1fr}}</style>
			</head>
			<body>
				<div class="no-print" style="margin-bottom:12px;"><button onclick="window.print()" style="padding:8px 12px;border:1px solid #d1d5db;background:#111827;color:#fff;border-radius:6px;"><?php echo esc_html__( 'Print / Save as PDF', 'view-counter' ); ?></button></div>
				<?php if ( $pdf_branding_enabled && ! empty( $branding['logo_url'] ) ) : ?>
					<div style="margin-bottom:8px;"><img src="<?php echo esc_url( (string) $branding['logo_url'] ); ?>" alt="" style="max-height:56px;max-width:240px;" /></div>
				<?php endif; ?>
				<h1><?php echo esc_html__( 'View Counter Report', 'view-counter' ); ?></h1>
				<div class="meta"><?php echo esc_html( ! empty( $branding['company_name'] ) ? (string) $branding['company_name'] : get_bloginfo( 'name' ) ); ?><br /><?php echo esc_html( (string) ( $context['start'] ?? '' ) ); ?> - <?php echo esc_html( (string) ( $context['end'] ?? '' ) ); ?></div>
				<?php if ( ! empty( $context['notes'] ) ) : ?><div style="padding:10px;border:1px solid #d1d5db;background:#f9fafb;"><?php echo nl2br( esc_html( (string) $context['notes'] ) ); ?></div><?php endif; ?>
				<div class="cards">
					<div class="card"><div class="k"><?php echo esc_html__( 'Total Views', 'view-counter' ); ?></div><div class="v"><?php echo esc_html( number_format_i18n( (int) ( $report['total_views'] ?? 0 ) ) ); ?></div></div>
					<div class="card"><div class="k"><?php echo esc_html__( 'Previous Period', 'view-counter' ); ?></div><div class="v"><?php echo esc_html( number_format_i18n( (int) ( $report['prev_total_views'] ?? 0 ) ) ); ?></div></div>
					<div class="card"><div class="k"><?php echo esc_html__( 'Change', 'view-counter' ); ?></div><div class="v"><?php echo esc_html( number_format_i18n( (int) ( $report['delta'] ?? 0 ) ) ); ?></div></div>
					<div class="card"><div class="k"><?php echo esc_html__( 'Avg / Day', 'view-counter' ); ?></div><div class="v"><?php echo esc_html( number_format_i18n( (float) ( $report['average_daily_views'] ?? 0 ), 1 ) ); ?></div></div>
				</div>
				<h2><?php echo esc_html__( 'Top Content', 'view-counter' ); ?></h2>
				<table><thead><tr><th><?php echo esc_html__( 'Title', 'view-counter' ); ?></th><th><?php echo esc_html__( 'Type', 'view-counter' ); ?></th><th class="num"><?php echo esc_html__( 'Views', 'view-counter' ); ?></th></tr></thead><tbody><?php foreach ( (array) ( $report['top_posts'] ?? array() ) as $row ) : ?><tr><td><?php echo esc_html( (string) ( $row['title'] ?? '' ) ); ?></td><td><?php echo esc_html( (string) ( $row['type'] ?? '' ) ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( (int) ( $row['views'] ?? 0 ) ) ); ?></td></tr><?php endforeach; ?></tbody></table>
				<h2><?php echo esc_html__( 'Daily Totals', 'view-counter' ); ?></h2>
				<table>
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Date', 'view-counter' ); ?></th>
							<th class="num"><?php echo esc_html__( 'Views', 'view-counter' ); ?></th>
							<th class="num"><?php echo esc_html__( 'DoD %', 'view-counter' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php $vc_pdf_prev_views = null; ?>
						<?php foreach ( (array) ( $report['daily_rows'] ?? array() ) as $row ) : ?>
							<?php
							$vc_pdf_views   = (int) ( $row['views'] ?? 0 );
							$vc_pdf_change  = '<span style="color:#8c8f94;">-</span>';
							if ( null !== $vc_pdf_prev_views ) {
								if ( $vc_pdf_prev_views > 0 ) {
									$vc_pdf_pct   = round( ( ( $vc_pdf_views - $vc_pdf_prev_views ) / $vc_pdf_prev_views ) * 100, 1 );
									$vc_pdf_color = $vc_pdf_pct > 0 ? '#008a20' : ( $vc_pdf_pct < 0 ? '#b32d2e' : '#646970' );
									$vc_pdf_sign  = $vc_pdf_pct > 0 ? '+' : '';
									$vc_pdf_change = '<span style="color:' . esc_attr( $vc_pdf_color ) . ';font-weight:600;">' . esc_html( $vc_pdf_sign . $vc_pdf_pct . '%' ) . '</span>';
								} elseif ( $vc_pdf_views > 0 ) {
									$vc_pdf_change = '<span style="color:#008a20;font-weight:600;">' . esc_html__( 'New', 'view-counter' ) . '</span>';
								} else {
									$vc_pdf_change = '<span style="color:#646970;">0%</span>';
								}
							}
							?>
							<tr>
								<td><?php echo esc_html( (string) ( $row['label'] ?? '' ) ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( $vc_pdf_views ) ); ?></td>
								<td class="num"><?php echo wp_kses_post( $vc_pdf_change ); ?></td>
							</tr>
							<?php $vc_pdf_prev_views = $vc_pdf_views; ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<div class="note"><?php echo esc_html__( 'Generated from local View Counter aggregates. Use Print/Save as PDF to create a PDF file.', 'view-counter' ); ?><?php if ( $pdf_branding_enabled && ! empty( $branding['footer_text'] ) ) : ?><br /><?php echo esc_html( (string) $branding['footer_text'] ); ?><?php endif; ?></div>
				<?php if ( $autoprint ) : ?><script>window.addEventListener('load',function(){setTimeout(function(){window.print();},250);});</script><?php endif; ?>
			</body></html>
			<?php
		}

		/**
		 * Default count formatter filter callback.
		 *
		 * @param string $formatted Formatted string.
		 * @param int    $count Raw count.
		 * @return string
		 */
		public function default_format_count( $formatted, $count ) {
			unset( $count );
			return (string) $formatted;
		}
	}
}

register_activation_hook( __FILE__, array( 'VC_View_Counter', 'activate' ) );

VC_View_Counter::instance();

/**
 * Developer helper: get a post's tracked views.
 *
 * @param int|null $post_id Post ID (defaults to current post).
 * @return int
 */
function vc_get_post_views( $post_id = null ) {
	$post_id = null === $post_id ? get_the_ID() : $post_id;
	if ( ! $post_id ) {
		return 0;
	}

	return VC_View_Counter::instance()->get_post_views( (int) $post_id );
}

/**
 * Developer helper: set a post's tracked views.
 *
 * @param int $post_id Post ID.
 * @param int $count Count.
 * @return void
 */
function vc_set_post_views( $post_id, $count ) {
	VC_View_Counter::instance()->set_post_views( (int) $post_id, (int) $count );
}

/**
 * Developer helper: increment a post's tracked views.
 *
 * @param int $post_id Post ID.
 * @return int
 */
function vc_increment_post_views( $post_id ) {
	return VC_View_Counter::instance()->increment_post_views( (int) $post_id );
}

/**
 * Developer helper: query most viewed posts.
 *
 * Example:
 * $posts = vc_get_most_viewed_posts( array( 'post_type' => 'post', 'posts_per_page' => 5 ) );
 *
 * @param array $args WP_Query args.
 * @return WP_Query
 */
function vc_get_most_viewed_posts( $args = array() ) {
	$args = wp_parse_args(
		(array) $args,
		array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => 10,
			'ignore_sticky_posts' => true,
			'orderby'             => 'meta_value_num',
			'order'               => 'DESC',
			'meta_key'            => VC_View_Counter::META_KEY,
		)
	);

	return new WP_Query( $args );
}
