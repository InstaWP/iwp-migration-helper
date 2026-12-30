<?php
/**
 * Plugin Name: InstaWP Migration Helper
 * Plugin URI: https://instawp.com/hosting-migration/
 * Description: Migration helper plugin for hosting providers.
 * Version: 1.1.10
 * Text Domain: iwp-migration-helper
 * Author: InstaWP Team
 * Author URI: https://instawp.com/
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;
defined( 'IWP_HOSTING_MIG_PLUGIN_DIR' ) || define( 'IWP_HOSTING_MIG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
defined( 'IWP_HOSTING_MIG_PLUGIN_URL' ) || define( 'IWP_HOSTING_MIG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
defined( 'IWP_HOSTING_MIG_PLUGIN_FILE' ) || define( 'IWP_HOSTING_MIG_PLUGIN_FILE', plugin_basename( __FILE__ ) );
defined( 'IWP_HOSTING_MIG_PLUGIN_VERSION' ) || define( 'IWP_HOSTING_MIG_PLUGIN_VERSION', '1.1.10' );


if ( ! class_exists( 'IWP_HOSTING_MIG_Main' ) ) {
	class IWP_HOSTING_MIG_Main {

		protected static $_instance            = null;
		protected static $_script_version      = null;
		protected static $_connect_plugin_slug = 'instawp-connect';

		private $redirect_url;

		function __construct() {

			if ( is_admin() ) {
				$this->set_locale();
			}

			if ( ! defined( 'INSTAWP_API_DOMAIN' ) || ! defined( 'INSTAWP_API_KEY' ) || ! defined( 'INSTAWP_MIGRATE_ENDPOINT' ) ) {
				add_action( 'admin_notices', array( $this, 'notice_missing_required_settings' ) );
			} elseif ( iwp_cant_auto_bg_migration() ) {
				IWP_Migration_Utils::set_api_domain( INSTAWP_API_DOMAIN );

				self::$_script_version = defined( 'WP_DEBUG' ) && WP_DEBUG ? current_time( 'U' ) : IWP_HOSTING_MIG_PLUGIN_VERSION;
				$this->redirect_url    = esc_url( sprintf( '%s/%s?g_id=%s', IWP_Migration_Utils::get_api_domain(), INSTAWP_MIGRATE_ENDPOINT, IWP_Migration_Utils::get_mig_gid() ) );
				add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
				add_action( 'admin_notices', array( $this, 'display_migration_notice' ) );
				add_action( 'wp_ajax_instawp_connect_website', array( $this, 'instawp_connect_website' ) );
				add_action( 'init', array( $this, 'check_extendify_demo_launch' ) );
				$this->load_text_domain();
				$this->check_update();
			} else {
				add_action( 'admin_enqueue_scripts', array( $this, 'redirect_to_migration_page' ) );
			}
		}

		/**
		 * Redirect to migration page.
		 *
		 * @param $hook
		 */
		public function redirect_to_migration_page( $hook ) {
			if ( 'plugins.php' === $hook && function_exists( 'is_admin' ) && is_admin() && function_exists( 'wp_redirect' ) ) {
				$redirect_url = get_option( 'iwp_migrate_tracking_url' );
				if ( ! empty( $redirect_url ) && filter_var( $redirect_url, FILTER_VALIDATE_URL ) ) {
					delete_option( 'iwp_migrate_tracking_url' );
					delete_option( 'iwp_auto_bg_mig_initiated' );
					if ( wp_redirect( $redirect_url ) ) {
						exit;
					}
				}
			}
		}

		/**
		 * Check and prevent extendify demo launch.
		 *
		 * @return void
		 */
		public function check_extendify_demo_launch() {

			// is_admin() is also true on admin-ajax.php / admin-post.php for logged-out visitors;
			// don't let them trigger the demo-site API lookup below. manage_options (not the
			// migration capability) because Extendify redirects sub-site administrators too.
			if ( ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( class_exists( 'Extendify' ) || class_exists( 'ExtendifySdk' ) ) {
				$extendify_launch_loaded = get_option( 'extendify_launch_loaded' );
				if ( ! empty( $extendify_launch_loaded ) ) {
					return;
				}
				// Prevent launch onboarding if its a demo site
				$iwp_demo_site_id = get_option( 'iwp_demo_site_id' );
				if ( empty( $iwp_demo_site_id ) ) {
					iwp_get_demo_site_data();
					$iwp_demo_site_id = get_option( 'iwp_demo_site_id' );
				}
				if ( ! empty( $iwp_demo_site_id ) ) {
					// extendify/src/Launch/LaunchPage.jsx
					$date = new DateTime();
					$date = $date->format( 'Y-m-d\TH:i:s.v\Z' ); // toISOString
					\update_option( 'extendify_launch_loaded', $date );
					\update_option( 'extendify_attempted_redirect_count', 1 );
					\update_option( 'extendify_attempted_redirect', gmdate( 'Y-m-d H:i:s' ) );
				}
			}
		}

		/**
		 * Displays an admin notice for missing required constants.
		 *
		 * This function is triggered when certain required constants
		 * are not defined, alerting the admin user via a notice.
		 */
		public function notice_missing_required_settings() {
			if ( ! iwp_mig_helper_current_user_can() ) {
				return;
			}

			printf(
				'<div class="%1$s"><p>%2$s <strong>%3$s</strong> %4$s</p></div>',
				'notice notice-warning is-dismissible',
				__( 'Missing IWP migration settings. Please check', 'iwp-migration-helper' ),
				'IWP Migration Helper Settings',
				__( 'plugin is installed, activated and configured properly.', 'iwp-migration-helper' ),
			);
		}

		/**
		 * Checks for any available updates for the plugin.
		 *
		 * This function is intended to verify and handle any necessary updates
		 * for the plugin.
		 *
		 * @return void
		 * @since 1.0.5
		 */
		function check_update() {
			// Self-update from GitHub releases via the embedded updater (replaces the
			// connect-helpers AutoUpdatePluginFromGitHub). The class reads the plugin's
			// own constants for repo, version and basename.
			if ( class_exists( 'IWP_Migration_Helper_Updater' ) ) {
				new IWP_Migration_Helper_Updater();
			} else {
				error_log( 'Update check class not found.' );
			}
		}

		/**
		 * Is end to end migration without connects.
		 */
		function is_e2e_mig_wo_connects() {
			return ! ( empty( $_POST['e2e_mig_wo_connects'] ) || ( defined( 'INSTAWP_AUTO_MIGRATION' ) && INSTAWP_AUTO_MIGRATION ) || ( defined( 'DEMO_SITE_URL' ) && ! empty( DEMO_SITE_URL ) ) || ! defined( 'INSTAWP_MIGRATE_ENDPOINT' ) || empty( INSTAWP_MIGRATE_ENDPOINT ) || false !== strpos( INSTAWP_MIGRATE_ENDPOINT, 'slug' ) || ! empty( get_option( 'iwp_demo_site_url' ) ) );
		}

		function instawp_connect_website() {

			if ( ! iwp_mig_helper_current_user_can() ) {
				wp_send_json_error(
					array(
						'message'  => __( 'You are not allowed to perform this action.', 'iwp-migration-helper' ),
						'response' => false,
					)
				);
			}

			$iwp_nonce = isset( $_POST['iwp_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['iwp_nonce'] ) ) : '';
			if ( empty( $iwp_nonce ) || ! wp_verify_nonce( $iwp_nonce, 'iwp_mig_nonce' ) ) {
				wp_send_json_error(
					array(
						'message'  => __( 'Nonce verification failed!', 'iwp-migration-helper' ),
						'response' => false,
					)
				);
			}

			if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'get_mu_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			// Install and activate the plugin. The connect-helpers Installer class was removed
			// with the dependency, so install via the embedded utils instead (it runs the same
			// is_plugin_active check internally and installs + activates instawp-connect).
			if ( ! is_plugin_active( sprintf( '%1$s/%1$s.php', self::$_connect_plugin_slug ) ) ) {
				$response = IWP_Migration_Utils::installInstaWPConnect();

				// Surface install/activation failures instead of falsely reporting success.
				if ( empty( $response['success'] ) ) {
					wp_send_json_error(
						array(
							'message'  => ! empty( $response['message'] ) ? $response['message'] : __( 'Plugin could not be activated.', 'iwp-migration-helper' ),
							'response' => $response,
						)
					);
				}

				wp_send_json_success(
					array(
						'message'  => __( 'Plugin activated successfully.', 'iwp-migration-helper' ),
						'response' => $response,
					)
				);
			}

			if ( ! function_exists( 'instawp' ) ) {
				wp_send_json_error(
					array(
						'message'  => __( 'Migration might be finished.', 'iwp-migration-helper' ),
						'response' => false,
					)
				);
			}

			// Ready to start the migration
			if ( function_exists( 'instawp' ) ) {
				$this->redirect_url = esc_url( sprintf( '%s/auto-migrate?callback_url=%s', IWP_Migration_Utils::get_api_domain(), admin_url() ) );
				wp_send_json_success(
					array(
						'message'      => __( 'Ready to start migration.', 'iwp-migration-helper' ),
						'response'     => true,
						'redirect_url' => $this->redirect_url,
					)
				);
			}

			// End to end migration without connects
			if ( $this->is_e2e_mig_wo_connects() ) {

				// Get white label migration slug
				$wlm_slug = trim( str_replace( 'migrate/', '', INSTAWP_MIGRATE_ENDPOINT ) );
				if ( empty( $wlm_slug ) ) {
					wp_send_json_error(
						array(
							'message'  => __( 'Migration endpoint is invalid.', 'iwp-migration-helper' ),
							'response' => false,
						)
					);
				}
				// Generate api key and make migration request
				$migration_request = IWP_Migration_Utils::instaMigrateRequest(
					INSTAWP_API_KEY,
					$wlm_slug,
				);

				if ( ! $migration_request['success'] ) {
					wp_send_json_error(
						array(
							'message'  => __( 'Website could not connect successfully.', 'iwp-migration-helper' ),
							'response' => false,
						)
					);
				}

				$this->redirect_url = esc_url( $migration_request['data']['migration_url'] );
				wp_send_json_success(
					array(
						'message'      => __( 'Ready to start migration.', 'iwp-migration-helper' ),
						'response'     => true,
						'redirect_url' => $this->redirect_url,
					)
				);
			}

			wp_send_json_error(
				array(
					'message'  => __( 'Migration might be finished.', 'iwp-migration-helper' ),
					'response' => false,
				)
			);
		}

		function display_migration_notice() {

			if ( ! iwp_mig_helper_current_user_can() ) {
				return;
			}

			// auto-migration.php
			if ( defined( 'INSTAWP_AUTO_MIGRATION' ) && INSTAWP_AUTO_MIGRATION ) {
				require_once IWP_HOSTING_MIG_PLUGIN_DIR . 'templates/auto-migration.php';

				return;
			}

			$auto_activate_mig = defined( 'INSTAWP_AUTO_ACTIVATE_MIGRATION' ) && INSTAWP_AUTO_ACTIVATE_MIGRATION;
			$btn_label         = __( 'Connect', 'iwp-migration-helper' );
			$redirect_url      = '';
			$classes           = array(
				'notice',
				'notice-warning',
				'iwp-hosting-mig-wrap',
			);

			if ( ! function_exists( 'instawp' ) ) {
				$guide_message = __( 'InstaWP Connect plugin not found.', 'iwp-migration-helper' );
			}

			if ( $auto_activate_mig ) {
				$classes[] = 'auto-activate-migration';
			}

			echo '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">';

			if ( $auto_activate_mig ) {
				echo '<p>' . __( 'You are being redirected to the site migrator tool..', 'iwp-migration-helper' ) . '</p>';
			} else {
				echo '<p>' . __( 'Your website will be connected with InstaWP and then you can initiate the migration from other website to this website.', 'iwp-migration-helper' ) . '</p>';
			}

			echo '<div class="mig-button-wrap">';
			echo '<span class="mig-guide-text">' . $guide_message . '</span>';
			echo '<span class="mig-button e2e-mig-wo-connects" data-redirect="' . $redirect_url . '">' . $btn_label . '</span>';
			echo '</div>';
			echo '</div>';
		}

		function load_text_domain() {
			if ( ! function_exists( 'load_plugin_textdomain' ) ) {
				return;
			}
			load_plugin_textdomain( 'iwp-hosting-mig', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/' );
		}

		function admin_scripts() {

			// The script carries the iwp_mig_nonce; only hand it to users who may use it.
			if ( ! iwp_mig_helper_current_user_can() ) {
				return;
			}

			$localize_scripts = array(
				'ajax_url'               => admin_url( 'admin-ajax.php' ),
				'iwp_nonce'              => wp_create_nonce( 'iwp_mig_nonce' ),
				'copy_text'              => __( 'Copied.', 'iwp-migration-helper' ),
				'text_transferring'      => __( 'Preparing...', 'iwp-migration-helper' ),
				'has_demo_url_box'       => ( defined( 'DEMO_SITE_URL_INPUT_BOX' ) && DEMO_SITE_URL_INPUT_BOX ),
				'connect_btn_name'       => __( 'Connect', 'iwp-migration-helper' ),
				'demo_site_url_required' => __( 'Demo site url is required', 'iwp-migration-helper' ),
				'transfer_site'          => __( 'Transfer Site', 'iwp-migration-helper' ),
			);

			if ( defined( 'INSTAWP_AUTO_MIGRATION' ) ) {
				$localize_scripts['iwp_auto_migration']   = INSTAWP_AUTO_MIGRATION || INSTAWP_AUTO_MIGRATION == 'true';
				$localize_scripts['iwp_auto_migrate_url'] = esc_url( sprintf( '%s/auto-migrate?callback_url=%s', IWP_Migration_Utils::get_api_domain(), admin_url() ) );
			}

			wp_enqueue_script( 'iwp-hosting-mig', plugins_url( '/assets/js/scripts.js', __FILE__ ), array( 'jquery' ), self::$_script_version );
			wp_localize_script( 'iwp-hosting-mig', 'iwp_hosting_mig', $localize_scripts );

			wp_enqueue_style( 'iwp-hosting-mig', IWP_HOSTING_MIG_PLUGIN_URL . 'assets/css/style.css', array(), self::$_script_version );
		}

		public static function instance() {
			if ( is_null( self::$_instance ) ) {
				self::$_instance = new self();
			}

			return self::$_instance;
		}

		private function set_locale() {
			load_plugin_textdomain( 'iwp-migration-helper', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/' );
		}
	}
}

// Load the self-contained migration utilities first so the includes below can use it.
// This replaces the former Composer autoloader (instawp/connect-helpers) — the embedded
// IWP_Migration_Utils class provides the same Helper/Curl surface this plugin relies on.
require_once plugin_dir_path( __FILE__ ) . 'migration-utils/iwp-migration-utils.php';
foreach ( array(
	'class-iwp-github-updater',
	'functions',
	'class-ajax',
	'class-demo-mig',
) as $file_name ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/' . $file_name . '.php';
}

// Plugin activation
register_activation_hook( __FILE__, 'iwp_mig_helper_auto_bg_migration' );
// plugin loaded
add_action( 'plugin_loaded', array( 'IWP_HOSTING_MIG_Main', 'instance' ) );
