<?php
/**
 * Plugin Name: WKSS Japan Address Helper
 * Description: Manages a local Japanese postal-code database and provides address assistance when a supported address platform is active.
 * Version: 1.4.5
 * Author: WKSS
 * Author URI: https://custombox.wakaiss.com/
 * Text Domain: wkss-japan-address-helper
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wkjpah-address-core.php';
require_once __DIR__ . '/includes/class-wkjpah-woocommerce-adapter.php';
require_once __DIR__ . '/wkss-admin-hub.php';

final class WKSS_Japan_Address_Helper {
	const VERSION = '1.4.5';
	const OPTION_SETTINGS = 'wkjpah_settings';
	const OPTION_DATA_INFO = 'wkjpah_data_info';
	const OPTION_OPERATION_LOG = 'wkjpah_operation_log';
	const OPTION_DATA_DIAGNOSIS = 'wkjpah_data_diagnosis';
	const NONCE_ACTION = 'wkjpah_nonce_action';
	const AJAX_ACTION_LOOKUP = 'wkjpah_lookup_zipcode';
	const WSR_POSTAL_MANIFEST_URL = 'https://custombox.wakaiss.com/wkss-shipping-rate-publisher/postal/manifest.json';
	const WSR_POSTAL_HOST = 'custombox.wakaiss.com';
	const WSR_MANIFEST_MAX_BYTES = 262144;
	const WSR_DATASET_MAX_BYTES = 10485760;
	const WSR_CONTENT_MAX_BYTES = 104857600;
	const JP_CSV_URL = 'https://www.post.japanpost.jp/service/search/zipcode/download/utf-zip.html';
	const JP_CSV_FALLBACK_URLS = array(
		'https://www.post.japanpost.jp/service/search/zipcode/download/utf-zip/utf_ken_all.zip',
		'https://www.post.japanpost.jp/service/search/zipcode/download/zip/utf_ken_all.zip',
		'https://www.post.japanpost.jp/service/search/zipcode/download/utf_ken_all.zip',
		'https://www.post.japanpost.jp/zipcode/dl/utf/zip/utf_ken_all.zip',
	);
	const JP_CSV_DOWNLOAD_PAGES = array(
		'https://www.post.japanpost.jp/service/search/zipcode/download/utf-zip.html',
		'https://www.post.japanpost.jp/service/search/zipcode/download/',
		'https://www.post.japanpost.jp/service/search/zipcode/download/index.html',
	);

	private static $instance = null;

	/** @var WKJPAH_Address_Core */
	private $address_core;

	/** @var WKJPAH_WooCommerce_Adapter */
	private $woocommerce_adapter;

	/** @var string */
	private $import_db_error = '';

	/** @var array|null Request-only address test result; never persisted. */
	private $address_test = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend' ), 20 );
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_filter( 'wkss_admin_hub_entries', array( $this, 'register_admin_hub_entry' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
		add_filter( 'upgrader_pre_install', array( $this, 'protect_plugin_update' ), 10, 2 );
		add_filter( 'upgrader_post_install', array( $this, 'consume_zip_update_consent' ), PHP_INT_MAX, 3 );

		add_action( 'wp_ajax_' . self::AJAX_ACTION_LOOKUP, array( $this, 'ajax_lookup' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION_LOOKUP, array( $this, 'ajax_lookup' ) );

		$this->address_core = new WKJPAH_Address_Core( array( $this, 'lookup_postal_rows' ) );
		add_action( 'plugins_loaded', array( $this, 'init_woocommerce_adapter' ), 20 );
	}

	public function init_woocommerce_adapter() {
		if ( class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ) ) {
			$this->woocommerce_adapter = new WKJPAH_WooCommerce_Adapter( $this->address_core, array( __CLASS__, 'get_settings' ) );
		}
	}

	private function admin_capability() {
		return class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ) ? 'manage_woocommerce' : 'manage_options';
	}

	private function admin_page_url( $args = array() ) {
		$hub_available = function_exists( 'wkss_admin_hub_contract_is_compatible' ) && wkss_admin_hub_contract_is_compatible();
		$base_url = $hub_available || class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ) ? 'admin.php' : 'options-general.php';
		return add_query_arg( array_merge( array( 'page' => 'wkss-japan-address-helper' ), $args ), admin_url( $base_url ) );
	}

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wkjpah_zipcodes';
	}

	public static function default_settings() {
		return array(
			'enabled'                         => 'yes',
			'enable_checkout'                 => 'yes',
			'enable_cart'                     => 'yes',
			'enable_account'                  => 'yes',
			'enable_admin_order'              => 'yes',
			'auto_fill_addr1'                 => 'yes',
			'overwrite'                       => 'empty_only',
			'address_check_mode'              => 'warning',
			'address_check_target'            => 'both',
			'address_check_min_length'        => 4,
			'address_check_require_number'    => 'yes',
			'address_check_postal_town'       => 'yes',
			'address_check_prefecture_match'  => 'yes',
			'address_check_city_match'        => 'yes',
			'address_check_warning_message'   => '番地以降が未入力の可能性があります。発送先住所に番地、建物名、部屋番号などがある場合は入力してください。',
			'address_check_block_message'     => '番地以降が未入力の可能性があります。番地、建物名、部屋番号などをご確認ください。',
			'debug'                           => 'no',
		);
	}

	public static function get_settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
	}

	public static function activate() {
		self::create_table();
		if ( function_exists( 'wkss_admin_hub_grant_capability' ) ) {
			wkss_admin_hub_grant_capability();
		}
		if ( false === get_option( self::OPTION_SETTINGS, false ) ) {
			add_option( self::OPTION_SETTINGS, self::default_settings() );
		}
		if ( false === get_option( self::OPTION_DATA_INFO, false ) ) {
			add_option( self::OPTION_DATA_INFO, array(
				'updated_at' => '',
				'source'     => '',
				'rows'       => 0,
			) );
		}
		if ( false === get_option( self::OPTION_DATA_DIAGNOSIS, false ) ) {
			add_option( self::OPTION_DATA_DIAGNOSIS, array() );
		}
		update_option( 'wkjpah_integrity_status', self::calculate_integrity() );
	}

	private static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			zip CHAR(7) NOT NULL,
			pref VARCHAR(32) NOT NULL DEFAULT '',
			city VARCHAR(128) NOT NULL DEFAULT '',
			town TEXT NOT NULL,
			pref_kana VARCHAR(64) NOT NULL DEFAULT '',
			city_kana VARCHAR(255) NOT NULL DEFAULT '',
			town_kana TEXT NOT NULL,
			PRIMARY KEY  (id),
			KEY zip (zip)
		) {$charset_collate};";
		dbDelta( $sql );
	}

	public function plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( $this->admin_page_url() ) . '">設定</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function admin_menu() {
		if ( function_exists( 'wkss_admin_hub_contract_is_compatible' ) && wkss_admin_hub_contract_is_compatible() && function_exists( 'wkss_admin_hub_add_submenu' ) ) {
			wkss_admin_hub_add_submenu(
				'WKSS Japan Address Helper',
				'WKSS Japan Address Helper',
				$this->admin_capability(),
				'wkss-japan-address-helper',
				array( $this, 'render_admin_page' )
			);
			return;
		}

		$parent = class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ) ? 'woocommerce' : 'options-general.php';
		add_submenu_page(
			$parent,
			'WKSS Japan Address Helper',
			'WKSS Japan Address Helper',
			$this->admin_capability(),
			'wkss-japan-address-helper',
			array( $this, 'render_admin_page' )
		);
	}

	public function register_admin_hub_entry( $entries ) {
		$entries = is_array( $entries ) ? $entries : array();
		$entries['wjah'] = array(
			'label'      => 'WKSS Japan Address Helper',
			'slug'       => 'wkss-japan-address-helper',
			'capability' => $this->admin_capability(),
			'order'      => 90,
		);
		return $entries;
	}

	public function enqueue_admin( $hook ) {
		if ( false !== strpos( (string) $hook, 'wkss-japan-address-helper' ) ) {
			wp_enqueue_style( 'wkjpah-admin', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array(), self::VERSION );
			wp_enqueue_script( 'wkjpah-admin', plugin_dir_url( __FILE__ ) . 'assets/js/admin.js', array(), self::VERSION, true );
		}

		$settings = self::get_settings();
		if ( 'yes' !== $settings['enabled'] || 'yes' !== $settings['enable_admin_order'] || ! $this->is_order_admin_screen( $hook ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		wp_enqueue_style( 'wkjpah-admin-order', plugin_dir_url( __FILE__ ) . 'assets/css/admin-order.css', array(), self::VERSION );
		wp_enqueue_script( 'wkjpah-admin-order', plugin_dir_url( __FILE__ ) . 'assets/js/admin-order.js', array(), self::VERSION, true );
		wp_localize_script( 'wkjpah-admin-order', 'WKJPAHAdminOrder', array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'action'        => self::AJAX_ACTION_LOOKUP,
			'nonce'         => wp_create_nonce( self::NONCE_ACTION ),
			'autoFillAddr1' => $settings['auto_fill_addr1'],
			'overwrite'     => $settings['overwrite'],
			'debug'         => $settings['debug'],
		) );
	}

	private function is_order_admin_screen( $hook ) {
		if ( ! class_exists( 'WooCommerce' ) && ! defined( 'WC_VERSION' ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && isset( $screen->post_type ) && 'shop_order' === $screen->post_type && in_array( (string) $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return true;
		}
		return $screen && ( ( isset( $screen->id ) && 'woocommerce_page_wc-orders' === $screen->id ) || ( isset( $screen->base ) && 'woocommerce_page_wc-orders' === $screen->base ) );
	}

	public function enqueue_frontend() {
		if ( is_admin() ) {
			return;
		}
		$settings = self::get_settings();
		if ( 'yes' !== $settings['enabled'] ) {
			return;
		}

		$on_checkout = function_exists( 'is_checkout' ) && is_checkout();
		$on_cart     = function_exists( 'is_cart' ) && is_cart();
		$on_account  = function_exists( 'is_account_page' ) && is_account_page();

		$allowed = ( $on_checkout && 'yes' === $settings['enable_checkout'] ) ||
			( $on_cart && 'yes' === $settings['enable_cart'] ) ||
			( $on_account && 'yes' === $settings['enable_account'] );

		if ( ! $allowed ) {
			return;
		}

		wp_enqueue_style(
			'wkss-japan-address-helper',
			plugin_dir_url( __FILE__ ) . 'assets/css/frontend.css',
			array(),
			self::VERSION
		);

		wp_enqueue_script(
			'wkss-japan-address-helper',
			plugin_dir_url( __FILE__ ) . 'assets/js/frontend.js',
			array(),
			self::VERSION,
			true
		);

		wp_localize_script( 'wkss-japan-address-helper', 'WKJPAH', array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'action'        => self::AJAX_ACTION_LOOKUP,
			'nonce'         => wp_create_nonce( self::NONCE_ACTION ),
			'autoFillAddr1'          => $settings['auto_fill_addr1'],
			'overwrite'              => $settings['overwrite'],
			'addressCheckMode'       => $settings['address_check_mode'],
			'addressCheckTarget'     => $settings['address_check_target'],
			'addressCheckMinLength'  => absint( $settings['address_check_min_length'] ),
			'requireHouseNumber'     => $settings['address_check_require_number'],
			'checkPostalTownOnly'    => $settings['address_check_postal_town'],
			'checkPrefectureMatch'   => $settings['address_check_prefecture_match'],
			'checkCityMatch'         => $settings['address_check_city_match'],
			'addressCheckWarningMessage' => $settings['address_check_warning_message'],
			'debug'                  => $settings['debug'],
		) );
	}

	/**
	 * Read local postal-code rows for the adapter-neutral address core.
	 *
	 * @param string $postcode Seven-digit postcode.
	 * @param int    $limit Maximum rows.
	 * @return array
	 */
	public function lookup_postal_rows( $postcode, $limit = 20 ) {
		$postcode = preg_replace( '/[^0-9]/', '', (string) $postcode );
		$limit    = max( 1, min( 50, absint( $limit ) ) );
		if ( 7 !== strlen( $postcode ) ) {
			return array();
		}

		global $wpdb;
		$table = self::table_name();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated internally from $wpdb->prefix and a fixed suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runtime postcode lookup uses the plugin's dedicated local table; persistent result caching would become stale after a postal-data refresh.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT zip, pref, city, town FROM {$table} WHERE zip = %s ORDER BY id ASC LIMIT %d",
				$postcode,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	public function ajax_lookup() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$zip = isset( $_POST['zip'] ) ? preg_replace( '/[^0-9]/', '', sanitize_text_field( wp_unslash( $_POST['zip'] ) ) ) : '';
		if ( 7 !== strlen( $zip ) ) {
			wp_send_json_error( array( 'message' => '郵便番号は7桁で指定してください。' ), 400 );
		}

		$rows = $this->lookup_postal_rows( $zip, 10 );

		if ( empty( $rows ) ) {
			wp_send_json_error( array( 'message' => '該当する住所が見つかりません。' ), 404 );
		}

		wp_send_json_success( array( 'zip' => $zip, 'addresses' => $rows ) );
	}

	public function handle_admin_actions() {
		if ( ! current_user_can( $this->admin_capability() ) ) {
			return;
		}
		if ( empty( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'wkjpah_admin_action' ) ) {
			return;
		}
		if ( empty( $_POST['wkjpah_action'] ) ) {
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_POST['wkjpah_action'] ) );
		$active_tab = isset( $_POST['wkjpah_tab'] ) ? sanitize_key( wp_unslash( $_POST['wkjpah_tab'] ) ) : '';

		if ( 'save_settings' === $action ) {
			$address_check_mode = isset( $_POST['address_check_mode'] ) ? sanitize_key( wp_unslash( $_POST['address_check_mode'] ) ) : 'warning';
			if ( ! in_array( $address_check_mode, array( 'off', 'warning', 'block' ), true ) ) {
				$address_check_mode = 'warning';
			}
			if ( isset( $_POST['wkjpah_tab'] ) && 'address-check' === sanitize_key( wp_unslash( $_POST['wkjpah_tab'] ) ) ) {
				if ( empty( $_POST['address_check_enabled'] ) ) {
					$address_check_mode = 'off';
				} elseif ( 'off' === $address_check_mode ) {
					$address_check_mode = 'warning';
				}
			}
			$address_check_target = isset( $_POST['address_check_target'] ) ? sanitize_key( wp_unslash( $_POST['address_check_target'] ) ) : 'both';
			if ( ! in_array( $address_check_target, array( 'billing', 'shipping', 'both' ), true ) ) {
				$address_check_target = 'both';
			}
			$address_check_min_length = isset( $_POST['address_check_min_length'] ) ? absint( $_POST['address_check_min_length'] ) : 4;
			if ( $address_check_min_length < 0 ) {
				$address_check_min_length = 0;
			}
			if ( $address_check_min_length > 20 ) {
				$address_check_min_length = 20;
			}

			$default_settings = self::default_settings();
			$warning_message = isset( $_POST['address_check_warning_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['address_check_warning_message'] ) ) : $default_settings['address_check_warning_message'];
			$block_message = isset( $_POST['address_check_block_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['address_check_block_message'] ) ) : $default_settings['address_check_block_message'];
			if ( '' === trim( $warning_message ) ) {
				$warning_message = $default_settings['address_check_warning_message'];
			}
			if ( '' === trim( $block_message ) ) {
				$block_message = $default_settings['address_check_block_message'];
			}

			$settings = array(
				'enabled'                         => ! empty( $_POST['enabled'] ) ? 'yes' : 'no',
				'enable_checkout'                 => ! empty( $_POST['enable_checkout'] ) ? 'yes' : 'no',
				'enable_cart'                     => ! empty( $_POST['enable_cart'] ) ? 'yes' : 'no',
				'enable_account'                  => ! empty( $_POST['enable_account'] ) ? 'yes' : 'no',
				'enable_admin_order'              => ! empty( $_POST['enable_admin_order'] ) ? 'yes' : 'no',
				'auto_fill_addr1'                 => ! empty( $_POST['auto_fill_addr1'] ) ? 'yes' : 'no',
				'overwrite'                       => isset( $_POST['overwrite'] ) && 'always' === $_POST['overwrite'] ? 'always' : 'empty_only',
				'address_check_mode'              => $address_check_mode,
				'address_check_target'            => $address_check_target,
				'address_check_min_length'        => $address_check_min_length,
				'address_check_require_number'    => ! empty( $_POST['address_check_require_number'] ) ? 'yes' : 'no',
				'address_check_postal_town'       => ! empty( $_POST['address_check_postal_town'] ) ? 'yes' : 'no',
				'address_check_prefecture_match'  => ! empty( $_POST['address_check_prefecture_match'] ) ? 'yes' : 'no',
				'address_check_city_match'        => ! empty( $_POST['address_check_city_match'] ) ? 'yes' : 'no',
				'address_check_warning_message'   => $warning_message,
				'address_check_block_message'     => $block_message,
				'debug'                           => ! empty( $_POST['debug'] ) ? 'yes' : 'no',
			);
			update_option( self::OPTION_SETTINGS, $settings );
			$this->redirect_with_notice( 'settings_saved', $active_tab );
		}

		if ( 'run_address_test' === $action ) {
			$this->address_test = $this->run_address_test();
			return;
		}

		if ( 'run_data_diagnosis' === $action ) {
			$recorded_rows = $this->current_data_rows();
			$result = $this->diagnose_postal_table( self::table_name(), $recorded_rows, $recorded_rows, 'manual' );
			$this->save_data_diagnosis( $result );
			$this->redirect_with_notice( 'ready' === $result['status'] ? 'diagnosis_ready' : 'diagnosis_review', 'data' );
		}

		if ( 'download_import' === $action ) {
			$rows_before = $this->current_data_rows();
			if ( ! $this->acquire_import_lock() ) {
				update_option( 'wkjpah_last_error', '別の郵便番号データ更新が実行中です。完了後に再度お試しください。' );
				$this->record_operation_log( ! empty( $_POST['force_import'] ) ? 'forced_download' : 'download', 'failed', $rows_before, $rows_before, '別の更新処理が実行中です。' );
				$this->redirect_with_notice( 'import_failed', 'data' );
			}
			$force = ! empty( $_POST['force_import'] );
			$result = $this->download_and_import( $force );
			$this->release_import_lock();
			if ( 'skipped' === $result ) {
				$current_rows = $this->current_data_rows();
				$diagnosis = $this->diagnose_postal_table( self::table_name(), $current_rows, $current_rows, 'manual' );
				$this->save_data_diagnosis( $diagnosis );
				$message = 'ready' === $diagnosis['status'] ? '同一データのため更新を省略し、現在のデータを診断しました。' : '同一データのため更新を省略しました。現在のデータに確認が必要な項目があります。';
				$this->record_operation_log( $force ? 'forced_download' : 'download', 'skipped', $rows_before, $this->current_data_rows(), $this->append_data_source_summary( $message ) );
				$this->redirect_with_notice( 'ready' === $diagnosis['status'] ? 'import_skipped' : 'diagnosis_review', 'data' );
			}
			$this->record_operation_log( $force ? 'forced_download' : 'download', $result ? 'success' : 'failed', $rows_before, $this->current_data_rows(), $result ? $this->append_data_source_summary( '郵便番号データを更新し、診断結果に問題は見つかりませんでした。' ) : $this->safe_last_error() );
			$this->redirect_with_notice( $result ? 'import_success' : 'import_failed', 'data' );
		}

		if ( 'upload_import' === $action ) {
			$rows_before = $this->current_data_rows();
			if ( ! $this->acquire_import_lock() ) {
				update_option( 'wkjpah_last_error', '別の郵便番号データ更新が実行中です。完了後に再度お試しください。' );
				$this->record_operation_log( 'manual_upload', 'failed', $rows_before, $rows_before, '別の更新処理が実行中です。' );
				$this->redirect_with_notice( 'import_failed', 'data' );
			}
			$result = $this->upload_and_import();
			$this->release_import_lock();
			$this->record_operation_log( 'manual_upload', $result ? 'success' : 'failed', $rows_before, $this->current_data_rows(), $result ? '手動ファイルを取り込み、診断結果に問題は見つかりませんでした。' : $this->safe_last_error() );
			$this->redirect_with_notice( $result ? 'import_success' : 'import_failed', 'data' );
		}

		if ( 'clear_data' === $action ) {
			$rows_before = $this->current_data_rows();
			$this->clear_data();
			$this->save_data_diagnosis( array(
				'status'     => 'not_ready',
				'checked_at' => current_time( 'mysql' ),
				'trigger'    => 'clear',
				'summary'    => '診断できる郵便番号データがありません。データを取り込んでください。',
				'details'    => array(),
				'issues'     => array(),
			) );
			$this->record_operation_log( 'clear_data', 'success', $rows_before, 0, '郵便番号データを削除しました。' );
			$this->redirect_with_notice( 'data_cleared', 'data' );
		}

		if ( 'export_settings' === $action ) {
			$this->export_settings();
		}

		if ( 'export_diagnostic_report' === $action ) {
			$this->export_diagnostic_report();
		}

		if ( 'restore_settings' === $action ) {
			$result = $this->restore_settings();
			$this->redirect_with_notice( $result ? 'restore_success' : 'restore_failed', 'backup' );
		}

		if ( 'reset_settings' === $action ) {
			update_option( self::OPTION_SETTINGS, self::default_settings() );
			$this->redirect_with_notice( 'reset_success', 'backup' );
		}

		if ( 'allow_update' === $action ) {
			set_site_transient( 'wkjpah_update_consent', self::VERSION, 15 * MINUTE_IN_SECONDS );
			$this->redirect_with_notice( 'update_allowed', 'backup' );
		}

		if ( 'complete_delete' === $action ) {
			$confirmation = isset( $_POST['complete_delete_confirmation'] ) ? sanitize_text_field( wp_unslash( $_POST['complete_delete_confirmation'] ) ) : '';
			if ( 'WJAHのデータを完全削除' !== $confirmation ) {
				$this->redirect_with_notice( 'delete_confirmation_failed', 'backup' );
			}
			$this->complete_delete();
		}
	}

	private function run_address_test() {
		$settings = self::get_settings();
		$country = isset( $_POST['test_country'] ) ? strtoupper( sanitize_key( wp_unslash( $_POST['test_country'] ) ) ) : 'JP';
		if ( ! in_array( $country, array( 'JP', 'US' ), true ) ) {
			$country = 'JP';
		}
		$input = array(
			'country'   => $country,
			'postcode'  => isset( $_POST['test_postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['test_postcode'] ) ) : '',
			'state'     => isset( $_POST['test_state'] ) ? sanitize_text_field( wp_unslash( $_POST['test_state'] ) ) : '',
			'city'      => isset( $_POST['test_city'] ) ? sanitize_text_field( wp_unslash( $_POST['test_city'] ) ) : '',
			'address_1' => isset( $_POST['test_address_1'] ) ? sanitize_text_field( wp_unslash( $_POST['test_address_1'] ) ) : '',
		);
		$rules = array(
			'min_length'                => absint( $settings['address_check_min_length'] ),
			'require_house_number'       => 'yes' === $settings['address_check_require_number'],
			'check_postal_town_only'     => 'yes' === $settings['address_check_postal_town'],
			'check_prefecture_match'     => 'yes' === $settings['address_check_prefecture_match'],
			'check_city_match'           => 'yes' === $settings['address_check_city_match'],
		);
		$result = $this->address_core->analyze( $input, $rules );
		$reason_labels = array(
			'prefecture_mismatch'        => '郵便番号と都道府県が一致しません。',
			'city_mismatch'              => '郵便番号と市区町村が一致しません。',
			'empty_address_1'            => '住所1が空欄です。',
			'too_short'                  => '住所1が設定された最小文字数より短いです。',
			'same_as_postal_town'        => '住所1が郵便番号データの町域名だけで、番地が不足している可能性があります。',
			'no_house_number_like_text'  => '住所1に番地らしい表記を確認できません。',
		);
		$messages = array();
		foreach ( isset( $result['issues'] ) && is_array( $result['issues'] ) ? $result['issues'] : array() as $issue ) {
			$reason = isset( $issue['reason'] ) ? sanitize_key( $issue['reason'] ) : '';
			$messages[] = isset( $reason_labels[ $reason ] ) ? $reason_labels[ $reason ] : '確認事項があります。';
		}
		return array(
			'input'    => $input,
			'result'   => $result,
			'messages' => array_values( array_unique( $messages ) ),
		);
	}

	private function current_data_rows() {
		$info = get_option( self::OPTION_DATA_INFO, array() );
		return isset( $info['rows'] ) ? absint( $info['rows'] ) : 0;
	}

	private function safe_last_error() {
		$error = sanitize_text_field( (string) get_option( 'wkjpah_last_error', '' ) );
		return '' !== $error ? $error : '更新処理に失敗しました。';
	}

	private function append_data_source_summary( $message ) {
		$info = get_option( self::OPTION_DATA_INFO, array() );
		if ( ! is_array( $info ) ) return $message;
		if ( isset( $info['source_kind'] ) && 'wsr_postal_manifest' === $info['source_kind'] ) {
			$snapshot = ! empty( $info['snapshot_id'] ) ? '（データ識別子: ' . sanitize_text_field( $info['snapshot_id'] ) . '）' : '';
			return $message . ' WKSSで確認済みの公開データを使用しました。' . $snapshot;
		}
		if ( isset( $info['source_kind'] ) && 'japanpost_direct' === $info['source_kind'] ) {
			$reason = ! empty( $info['fallback_reason'] ) ? ' ' . sanitize_text_field( $info['fallback_reason'] ) : '';
			return $message . ' 日本郵便の公開データを直接使用しました。' . $reason;
		}
		return $message;
	}

	private function record_operation_log( $action, $status, $rows_before, $rows_after, $message ) {
		$allowed_actions = array( 'download', 'forced_download', 'manual_upload', 'clear_data' );
		$allowed_statuses = array( 'success', 'failed', 'skipped' );
		$entry = array(
			'time'        => current_time( 'mysql' ),
			'action'      => in_array( $action, $allowed_actions, true ) ? $action : 'download',
			'status'      => in_array( $status, $allowed_statuses, true ) ? $status : 'failed',
			'rows_before' => absint( $rows_before ),
			'rows_after'  => absint( $rows_after ),
			'message'     => sanitize_text_field( $message ),
		);
		$log = get_option( self::OPTION_OPERATION_LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_option( self::OPTION_OPERATION_LOG, array_slice( $log, 0, 50 ), false );
	}

	private function get_operation_log() {
		$log = get_option( self::OPTION_OPERATION_LOG, array() );
		return is_array( $log ) ? array_slice( $log, 0, 20 ) : array();
	}

	private function save_data_diagnosis( $result ) {
		$result = is_array( $result ) ? $result : array();
		update_option( self::OPTION_DATA_DIAGNOSIS, $result, false );
	}

	private function get_data_diagnosis() {
		$result = get_option( self::OPTION_DATA_DIAGNOSIS, array() );
		return is_array( $result ) ? $result : array();
	}

	private function diagnose_postal_table( $table, $expected_rows = 0, $previous_rows = 0, $trigger = 'automatic' ) {
		global $wpdb;
		$actual_rows = 0;
		$invalid_rows = 0;
		$prefecture_count = 0;
		$samples = array();
		$issues = array();
		$details = array();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The table name is generated internally and diagnostics are read-only.
		$actual_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$invalid_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE zip NOT REGEXP '^[0-9]{7}$' OR pref = '' OR city = ''" );
		$prefecture_count = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT pref) FROM {$table} WHERE pref <> ''" );
		foreach ( array( '1000001', '1810002' ) as $postcode ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT pref, city, town FROM {$table} WHERE zip = %s ORDER BY id ASC LIMIT 1", $postcode ), ARRAY_A );
			$samples[ $postcode ] = is_array( $row ) ? $row : null;
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$details[] = '登録件数：' . number_format_i18n( $actual_rows ) . '件';
		$details[] = 47 === $prefecture_count ? '都道府県：47都道府県を確認' : '都道府県：' . number_format_i18n( $prefecture_count ) . '件を確認';
		$details[] = 0 === $invalid_rows ? '基本項目：郵便番号・都道府県・市区町村の空欄なし' : '基本項目：確認が必要なデータ ' . number_format_i18n( $invalid_rows ) . '件';

		if ( $actual_rows < 100000 ) {
			$issues[] = '登録件数が通常より少ないため、この取り込み結果は利用しません。';
		}
		if ( $expected_rows > 0 && $actual_rows !== absint( $expected_rows ) ) {
			$issues[] = '取り込み件数と診断で確認した件数が一致しません。';
		}
		if ( $previous_rows >= 100000 && $actual_rows < (int) floor( absint( $previous_rows ) * 0.9 ) ) {
			$issues[] = '前回より登録件数が大幅に少ないため、この取り込み結果は利用しません。';
		}
		if ( $invalid_rows > 0 ) {
			$issues[] = '郵便番号・都道府県・市区町村に確認が必要なデータがあります。';
		}
		if ( 47 !== $prefecture_count ) {
			$issues[] = '47都道府県すべてを確認できませんでした。';
		}

		foreach ( $samples as $postcode => $sample ) {
			$label = substr( $postcode, 0, 3 ) . '-' . substr( $postcode, 3 );
			if ( ! $sample ) {
				$issues[] = '確認用の郵便番号 ' . $label . ' の住所を確認できませんでした。';
				$details[] = '住所例 ' . $label . '：確認できません';
				continue;
			}
			$details[] = '住所例 ' . $label . '：' . sanitize_text_field( $sample['pref'] . $sample['city'] . $sample['town'] );
		}

		$status = empty( $issues ) ? 'ready' : 'review';
		if ( 'ready' === $status ) {
			$summary = '診断した項目に問題は見つかりませんでした。郵便番号データを利用できます。';
		} elseif ( 'manual' === $trigger ) {
			$summary = '確認が必要な項目があります。表示内容を確認してください。';
		} else {
			$summary = '確認が必要な項目があります。取り込み前の郵便番号データを維持しました。';
		}

		return array(
			'status'           => $status,
			'checked_at'       => current_time( 'mysql' ),
			'trigger'          => sanitize_key( $trigger ),
			'rows'             => $actual_rows,
			'prefecture_count' => $prefecture_count,
			'invalid_rows'     => $invalid_rows,
			'samples'          => $samples,
			'summary'          => $summary,
			'details'          => $details,
			'issues'           => array_values( array_unique( $issues ) ),
		);
	}

	private function get_database_diagnostics() {
		global $wpdb;
		$table = self::table_name();
		$actual_rows = null;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated internally from $wpdb->prefix and a fixed suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrator-requested read-only diagnostics for the dedicated plugin table.
		$table_exists = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $table_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrator-requested read-only diagnostics for the dedicated plugin table.
			$actual_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$samples = array();
		foreach ( array( '1000001', '1810002' ) as $postcode ) {
			$rows = $this->lookup_postal_rows( $postcode, 1 );
			$samples[ $postcode ] = ! empty( $rows ) ? $rows[0] : null;
		}
		$info = get_option( self::OPTION_DATA_INFO, array() );
		$recorded_rows = isset( $info['rows'] ) ? absint( $info['rows'] ) : 0;
		return array(
			'table_exists'  => $table_exists,
			'actual_rows'   => $actual_rows,
			'recorded_rows' => $recorded_rows,
			'count_matches' => $table_exists && null !== $actual_rows && $actual_rows === $recorded_rows,
			'samples'       => $samples,
			'lock_active'   => (bool) get_option( 'wkjpah_import_lock', 0 ),
			'last_error'    => sanitize_text_field( (string) get_option( 'wkjpah_last_error', '' ) ),
		);
	}

	private function get_postal_data_freshness( $info = null ) {
		if ( null === $info ) {
			$info = get_option( self::OPTION_DATA_INFO, array() );
		}
		$info = is_array( $info ) ? $info : array();
		if ( empty( $info['rows'] ) || empty( $info['updated_at'] ) ) {
			return array( 'status' => 'missing', 'age_days' => null, 'label' => '更新記録なし', 'detail' => '郵便番号データの登録状態を確認してください。' );
		}
		$updated = strtotime( get_gmt_from_date( sanitize_text_field( $info['updated_at'] ) ) );
		if ( ! $updated ) {
			return array( 'status' => 'unknown', 'age_days' => null, 'label' => '更新日時を確認不能', 'detail' => '更新日時の記録を確認できません。' );
		}
		$age_days = max( 0, (int) floor( ( time() - $updated ) / DAY_IN_SECONDS ) );
		if ( $age_days >= 90 ) {
			return array( 'status' => 'review', 'age_days' => $age_days, 'label' => '更新状況を確認', 'detail' => '最終更新から' . $age_days . '日経過しています。必要に応じて最新データを確認してください。' );
		}
		return array( 'status' => 'recent', 'age_days' => $age_days, 'label' => '更新記録あり', 'detail' => '最終更新から' . $age_days . '日です。' );
	}

	private function acquire_import_lock() {
		$lock = get_option( 'wkjpah_import_lock', 0 );
		if ( $lock && ( time() - absint( $lock ) ) > HOUR_IN_SECONDS ) {
			delete_option( 'wkjpah_import_lock' );
		}
		return add_option( 'wkjpah_import_lock', time(), '', false );
	}

	private function release_import_lock() {
		delete_option( 'wkjpah_import_lock' );
	}

	private function redirect_with_notice( $notice, $tab = '' ) {
		$args = array(
			'page'                 => 'wkss-japan-address-helper',
			'wkjpah_notice'        => sanitize_key( $notice ),
			'wkjpah_notice_nonce'  => wp_create_nonce( 'wkjpah_notice' ),
		);
		$tab = sanitize_key( (string) $tab );
		if ( in_array( $tab, array( 'basic', 'address-check', 'data', 'diagnostics', 'wkss', 'backup' ), true ) ) {
			$args['wkjpah_tab'] = $tab;
		}
		wp_safe_redirect( $this->admin_page_url( $args ) );
		exit;
	}

	public function protect_plugin_update( $response, $hook_extra ) {
		if ( ! is_array( $hook_extra ) || 'plugin' !== ( isset( $hook_extra['type'] ) ? $hook_extra['type'] : '' ) ) return $response;
		$plugins = array();
		if ( ! empty( $hook_extra['plugin'] ) ) $plugins[] = $hook_extra['plugin'];
		if ( ! empty( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) $plugins = array_merge( $plugins, $hook_extra['plugins'] );
		if ( ! in_array( plugin_basename( __FILE__ ), $plugins, true ) ) return $response;
		if ( $this->has_update_consent() ) {
			delete_site_transient( 'wkjpah_update_consent' );
			return $response;
		}
		return new WP_Error( 'wkjpah_update_consent_required', 'WKSS Japan Address Helper の更新には、管理画面の「バックアップ・保守」タブで事前同意が必要です。' );
	}

	// Grants issued by an older version must not survive replacement of its files.
	private function has_update_consent() {
		$consent = get_site_transient( 'wkjpah_update_consent' );
		if ( false === $consent || self::VERSION === $consent ) {
			return self::VERSION === $consent;
		}
		delete_site_transient( 'wkjpah_update_consent' );
		return false;
	}

	public function consume_zip_update_consent( $response, $hook_extra, $result ) {
		if ( true === $response &&
			'plugin' === ( $hook_extra['type'] ?? '' ) &&
			'install' === ( $hook_extra['action'] ?? '' ) &&
			! empty( $result['clear_destination'] ) &&
			dirname( plugin_basename( __FILE__ ) ) === ( $result['destination_name'] ?? '' ) ) {
			delete_site_transient( 'wkjpah_update_consent' );
		}
		return $response;
	}

	private function export_settings() {
		$payload = array(
			'plugin'      => 'wkss-japan-address-helper',
			'version'     => self::VERSION,
			'exported_at' => current_time( 'mysql' ),
			'settings'    => self::get_settings(),
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wkjpah-settings-' . gmdate( 'Ymd-His' ) . '.json"' );
		echo wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		exit;
	}

	private function redact_diagnostic_text( $text ) {
		$text = sanitize_text_field( (string) $text );
		$paths = array( __DIR__ );
		if ( defined( 'ABSPATH' ) ) {
			$paths[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$paths[] = WP_CONTENT_DIR;
		}
		foreach ( array_filter( array_unique( $paths ) ) as $path ) {
			$text = str_ireplace( array( wp_normalize_path( $path ), str_replace( '/', '\\', wp_normalize_path( $path ) ) ), '[redacted-path]', $text );
		}
		return $text;
	}

	private function export_diagnostic_report() {
		global $wp_version;
		$settings    = self::get_settings();
		$diagnostics = $this->get_database_diagnostics();
		$freshness   = $this->get_postal_data_freshness();
		$integrity   = $this->verify_integrity();
		$data_diagnosis = $this->get_data_diagnosis();
		$history     = array();
		foreach ( $this->get_operation_log() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$history[] = array(
				'time'        => isset( $entry['time'] ) ? sanitize_text_field( $entry['time'] ) : '',
				'action'      => isset( $entry['action'] ) ? sanitize_key( $entry['action'] ) : '',
				'status'      => isset( $entry['status'] ) ? sanitize_key( $entry['status'] ) : '',
				'rows_before' => isset( $entry['rows_before'] ) ? absint( $entry['rows_before'] ) : 0,
				'rows_after'  => isset( $entry['rows_after'] ) ? absint( $entry['rows_after'] ) : 0,
				'message'     => isset( $entry['message'] ) ? $this->redact_diagnostic_text( $entry['message'] ) : '',
			);
		}
		$payload = array(
			'schema'      => 'wkjpah-diagnostic-report/1',
			'plugin'      => 'wkss-japan-address-helper',
			'version'     => self::VERSION,
			'exported_at' => current_time( 'mysql' ),
			'environment' => array(
				'wordpress'          => sanitize_text_field( (string) $wp_version ),
				'php'                => sanitize_text_field( PHP_VERSION ),
				'woocommerce_active' => class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' ),
				'woocommerce'        => defined( 'WC_VERSION' ) ? sanitize_text_field( WC_VERSION ) : '',
			),
			'settings_state' => array(
				'address_completion' => 'yes' === $settings['enabled'],
				'checkout'           => 'yes' === $settings['enable_checkout'],
				'cart'               => 'yes' === $settings['enable_cart'],
				'account'            => 'yes' === $settings['enable_account'],
				'admin_order'        => 'yes' === $settings['enable_admin_order'],
				'overwrite'          => sanitize_key( $settings['overwrite'] ),
				'check_mode'         => sanitize_key( $settings['address_check_mode'] ),
				'check_target'       => sanitize_key( $settings['address_check_target'] ),
			),
			'postal_database' => array(
				'table_exists'  => (bool) $diagnostics['table_exists'],
				'recorded_rows' => absint( $diagnostics['recorded_rows'] ),
				'actual_rows'   => null === $diagnostics['actual_rows'] ? null : absint( $diagnostics['actual_rows'] ),
				'count_matches' => (bool) $diagnostics['count_matches'],
				'lock_active'   => (bool) $diagnostics['lock_active'],
				'last_error'    => $this->redact_diagnostic_text( $diagnostics['last_error'] ),
				'freshness'     => array(
					'status'   => sanitize_key( $freshness['status'] ),
					'age_days' => null === $freshness['age_days'] ? null : absint( $freshness['age_days'] ),
				),
				'latest_diagnosis' => array(
					'status'           => isset( $data_diagnosis['status'] ) ? sanitize_key( $data_diagnosis['status'] ) : 'not_run',
					'checked_at'       => isset( $data_diagnosis['checked_at'] ) ? sanitize_text_field( $data_diagnosis['checked_at'] ) : '',
					'rows'             => isset( $data_diagnosis['rows'] ) ? absint( $data_diagnosis['rows'] ) : 0,
					'prefecture_count' => isset( $data_diagnosis['prefecture_count'] ) ? absint( $data_diagnosis['prefecture_count'] ) : 0,
					'invalid_rows'     => isset( $data_diagnosis['invalid_rows'] ) ? absint( $data_diagnosis['invalid_rows'] ) : 0,
					'issues'           => array_map( array( $this, 'redact_diagnostic_text' ), isset( $data_diagnosis['issues'] ) && is_array( $data_diagnosis['issues'] ) ? $data_diagnosis['issues'] : array() ),
				),
			),
			'integrity' => array(
				'status' => isset( $integrity['status'] ) ? sanitize_key( $integrity['status'] ) : 'unavailable',
				'issues' => array_map( array( $this, 'redact_diagnostic_text' ), isset( $integrity['issues'] ) && is_array( $integrity['issues'] ) ? $integrity['issues'] : array() ),
			),
			'postal_operations' => $history,
			'privacy' => array(
				'customer_address_included' => false,
				'customer_postcode_included' => false,
				'user_identity_included'     => false,
				'ip_address_included'        => false,
				'site_url_included'          => false,
				'server_path_included'       => false,
			),
		);
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wkjpah-diagnostic-' . gmdate( 'Ymd-His' ) . '.json"' );
		echo wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		exit;
	}

	private function restore_settings() {
		// The shared admin handler verifies the action nonce before dispatching here.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( empty( $_FILES['settings_backup']['tmp_name'] ) || ! is_uploaded_file( $_FILES['settings_backup']['tmp_name'] ) ) return false;
		$contents = file_get_contents( $_FILES['settings_backup']['tmp_name'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$data = json_decode( (string) $contents, true );
		if ( ! is_array( $data ) || 'wkss-japan-address-helper' !== ( isset( $data['plugin'] ) ? $data['plugin'] : '' ) || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) return false;
		$defaults = self::default_settings();
		$settings = array_intersect_key( $data['settings'], $defaults );
		$settings = wp_parse_args( $settings, $defaults );
		foreach ( array( 'enabled', 'enable_checkout', 'enable_cart', 'enable_account', 'enable_admin_order', 'auto_fill_addr1', 'address_check_require_number', 'address_check_postal_town', 'address_check_prefecture_match', 'address_check_city_match', 'debug' ) as $key ) {
			$settings[ $key ] = 'yes' === $settings[ $key ] ? 'yes' : 'no';
		}
		$settings['overwrite'] = 'always' === $settings['overwrite'] ? 'always' : 'empty_only';
		$settings['address_check_mode'] = in_array( $settings['address_check_mode'], array( 'off', 'warning', 'block' ), true ) ? $settings['address_check_mode'] : 'warning';
		$settings['address_check_target'] = in_array( $settings['address_check_target'], array( 'billing', 'shipping', 'both' ), true ) ? $settings['address_check_target'] : 'both';
		$settings['address_check_min_length'] = min( 20, absint( $settings['address_check_min_length'] ) );
		$settings['address_check_warning_message'] = sanitize_textarea_field( $settings['address_check_warning_message'] );
		$settings['address_check_block_message'] = sanitize_textarea_field( $settings['address_check_block_message'] );
		return update_option( self::OPTION_SETTINGS, $settings ) || self::get_settings() === $settings;
	}

	private function complete_delete() {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Administrator-confirmed complete deletion of the plugin-owned table; the identifier is generated internally.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		foreach ( array( self::OPTION_SETTINGS, self::OPTION_DATA_INFO, self::OPTION_OPERATION_LOG, self::OPTION_DATA_DIAGNOSIS, 'wkjpah_last_error', 'wkjpah_import_lock' ) as $option ) delete_option( $option );
		delete_site_transient( 'wkjpah_update_consent' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( plugin_basename( __FILE__ ), true );
		wp_safe_redirect( add_query_arg( 'wkjpah_complete_delete', '1', admin_url( 'plugins.php' ) ) );
		exit;
	}

	private static function calculate_integrity() {
		$manifest_file = __DIR__ . '/wkss-integrity.json';
		if ( ! is_readable( $manifest_file ) ) return array( 'status' => 'unavailable', 'issues' => array( '配布ファイルの確認情報がありません。' ) );
		$manifest = json_decode( (string) file_get_contents( $manifest_file ), true );
		if ( ! is_array( $manifest ) || empty( $manifest['files'] ) || ! is_array( $manifest['files'] ) ) return array( 'status' => 'unavailable', 'issues' => array( '配布ファイルの確認情報を読み取れません。' ) );
		$issues = array();
		$known = array();
		foreach ( $manifest['files'] as $relative => $expected ) {
			$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
			$known[] = $relative;
			$path = __DIR__ . '/' . $relative;
			if ( ! is_readable( $path ) ) { $issues[] = $relative . '：欠落'; continue; }
			if ( ! hash_equals( strtolower( $expected ), strtolower( hash_file( 'sha256', $path ) ) ) ) $issues[] = $relative . '：hash不一致';
		}
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( __DIR__, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) continue;
			$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( __DIR__ ) ) ), '/' );
			if ( 'wkss-integrity.json' === $relative ) continue;
			if ( ! in_array( $relative, $known, true ) ) $issues[] = $relative . '：未知のファイル';
		}
		return array( 'status' => empty( $issues ) ? 'verified' : 'mismatch', 'issues' => $issues );
	}

	private function verify_integrity() {
		$result = self::calculate_integrity();
		update_option( 'wkjpah_integrity_status', $result );
		return $result;
	}

	private function download_and_import( $force = false ) {
		self::create_table();
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();

		$wsr = $this->download_wsr_postal_dataset();
		if ( ! is_wp_error( $wsr ) ) {
			if ( ! $force && $this->is_current_postal_data( $wsr['dataset_url'], $wsr['dataset_generated_at'], $wsr['file_sha256'] ) ) {
				wp_delete_file( $wsr['csv_file'] );
				update_option( 'wkjpah_last_error', '' );
				return 'skipped';
			}
			$wsr_result = $this->import_csv(
				$wsr['csv_file'],
				'WKSSで確認済みの郵便番号データ / ' . $wsr['snapshot_id'] . ' / ' . esc_url_raw( $wsr['dataset_url'] ),
				$wsr['dataset_url'],
				$wsr['dataset_generated_at'],
				$wsr['file_sha256'],
				'wsr',
				array(
					'source_kind'       => 'wsr_postal_manifest',
					'snapshot_id'       => $wsr['snapshot_id'],
					'manifest_status'   => 'ready',
					'manifest_url'      => $wsr['manifest_url'],
					'dataset_generated' => $wsr['dataset_generated_at'],
					'published_at'      => $wsr['published_at'],
					'file_sha256'       => $wsr['file_sha256'],
					'content_sha256'    => $wsr['content_sha256'],
					'source_checked_at' => current_time( 'mysql' ),
					'fallback_reason'   => '',
				)
			);
			wp_delete_file( $wsr['csv_file'] );
			if ( $wsr_result ) {
				return $wsr_result;
			}
			$wsr = new WP_Error( 'staging_import_failed', 'WKSSの配信データを確認できなかったため、日本郵便の公開データを直接確認します。' );
		}
		$wsr_reason = $this->wsr_fallback_message( $wsr );

		$download = $this->download_postal_zip();
		if ( is_wp_error( $download ) ) {
			update_option( 'wkjpah_last_error', $wsr_reason . ' ' . $download->get_error_message() );
			return false;
		}

		$tmp = $download['file'];
		$source_url = $download['url'];
		$remote_modified = isset( $download['remote_modified'] ) ? (string) $download['remote_modified'] : '';
		$source_hash = $this->calculate_file_hash( $tmp );

		if ( ! $force && $this->is_current_postal_data( $source_url, $remote_modified, $source_hash ) ) {
			wp_delete_file( $tmp );
			$info = get_option( self::OPTION_DATA_INFO, array() );
			if ( is_array( $info ) ) {
				$info['source_checked_at'] = current_time( 'mysql' );
				$info['fallback_reason'] = $wsr_reason;
				update_option( self::OPTION_DATA_INFO, $info );
			}
			update_option( 'wkjpah_last_error', '' );
			return 'skipped';
		}
		$fallback_meta = array(
			'source_kind'       => 'japanpost_direct',
			'source_checked_at' => current_time( 'mysql' ),
			'fallback_reason'   => $wsr_reason,
		);

		if ( ! $this->looks_like_zip_file( $tmp ) ) {
			$result = $this->import_csv( $tmp, '日本郵便 CSV / ' . ( $remote_modified ? $remote_modified : gmdate( 'Y-m-d H:i:s' ) . ' UTC' ) . ' / ' . esc_url_raw( $source_url ), $source_url, $remote_modified, $source_hash, 'japanpost', $fallback_meta );
			wp_delete_file( $tmp );
			return $result;
		}

		$upload_dir = wp_upload_dir();
		$work_dir = trailingslashit( $upload_dir['basedir'] ) . 'wkjpah-import-' . time();
		wp_mkdir_p( $work_dir );

		$unzipped = unzip_file( $tmp, $work_dir );
		wp_delete_file( $tmp );
		if ( is_wp_error( $unzipped ) ) {
			update_option( 'wkjpah_last_error', $unzipped->get_error_message() );
			$this->delete_dir( $work_dir );
			return false;
		}

		$csv = $this->find_csv_file( $work_dir );
		if ( ! $csv ) {
			update_option( 'wkjpah_last_error', 'CSVファイルが見つかりませんでした。' );
			$this->delete_dir( $work_dir );
			return false;
		}

		$result = $this->import_csv( $csv, '日本郵便 CSV / ' . ( $remote_modified ? $remote_modified : gmdate( 'Y-m-d H:i:s' ) . ' UTC' ) . ' / ' . esc_url_raw( $source_url ), $source_url, $remote_modified, $source_hash, 'japanpost', $fallback_meta );
		$this->delete_dir( $work_dir );
		return $result;
	}


	private function download_wsr_postal_dataset() {
		$manifest_url = defined( 'WKJPAH_WSR_POSTAL_MANIFEST_URL' ) ? WKJPAH_WSR_POSTAL_MANIFEST_URL : self::WSR_POSTAL_MANIFEST_URL;
		$manifest_url = apply_filters( 'wkjpah_wsr_postal_manifest_url', $manifest_url );
		$allowed_host = defined( 'WKJPAH_WSR_POSTAL_HOST' ) ? WKJPAH_WSR_POSTAL_HOST : self::WSR_POSTAL_HOST;
		$allowed_host = strtolower( (string) apply_filters( 'wkjpah_wsr_postal_host', $allowed_host ) );
		if ( ! $this->is_allowed_wsr_url( $manifest_url, $allowed_host ) ) return new WP_Error( 'host_not_allowed', 'WKSSの配信先を安全に確認できませんでした。' );
		$response = $this->wsr_remote_get( $manifest_url, $allowed_host, false );
		if ( is_wp_error( $response ) ) return $response;
		$body = wp_remote_retrieve_body( $response['response'] );
		if ( ! is_string( $body ) || '' === $body || strlen( $body ) > self::WSR_MANIFEST_MAX_BYTES ) return new WP_Error( 'manifest_too_large', 'WKSSの配信案内を確認できませんでした。' );
		$manifest = json_decode( $body, true );
		if ( ! is_array( $manifest ) ) return new WP_Error( 'manifest_invalid_json', 'WKSSの配信案内を読み取れませんでした。' );
		$required = array( 'schema' => 'wkss-postal-dataset-manifest', 'schema_version' => '1.0', 'contract_version' => '1.0', 'dataset_schema' => 'wkss-postal-dataset', 'dataset_schema_version' => '1.0', 'dataset_kind' => 'full', 'canonical_host' => self::WSR_POSTAL_HOST, 'redirect_policy' => 'same_host_only', 'format' => 'csv', 'compression' => 'gzip' );
		foreach ( $required as $key => $value ) if ( ! isset( $manifest[ $key ] ) || (string) $manifest[ $key ] !== $value ) return new WP_Error( 'contract_unsupported', 'WKSSの配信形式がこのVersionに対応していません。' );
		$required_values = array( 'manifest_url', 'dataset_url', 'generated_at', 'published_at', 'dataset_generated_at', 'source_url', 'source_modified', 'source_sha256', 'row_count', 'prefecture_count', 'invalid_rows', 'columns', 'content_sha256', 'file_sha256', 'file_size', 'samples', 'issues' );
		foreach ( $required_values as $required_key ) if ( ! array_key_exists( $required_key, $manifest ) ) return new WP_Error( 'contract_unsupported', 'WKSSの配信案内に必要な情報がありません。' );
		$status = isset( $manifest['status'] ) ? sanitize_key( $manifest['status'] ) : '';
		if ( 'ready' !== $status ) return new WP_Error( 'stale' === $status ? 'status_stale' : 'status_not_ready', 'WKSSの配信データが利用可能な状態ではありません。' );
		$snapshot_id = isset( $manifest['snapshot_id'] ) ? (string) $manifest['snapshot_id'] : '';
		if ( ! preg_match( '/^postal-\d{8}-\d{6}-[A-Za-z0-9]{10}$/', $snapshot_id ) ) return new WP_Error( 'contract_unsupported', 'WKSSの配信データ識別子を確認できませんでした。' );
		$columns = array( 'postcode', 'prefecture', 'city', 'town', 'prefecture_kana', 'city_kana', 'town_kana' );
		if ( ! isset( $manifest['columns'] ) || $columns !== array_values( (array) $manifest['columns'] ) ) return new WP_Error( 'contract_unsupported', 'WKSSの配信データ項目が一致しません。' );
		if ( absint( $manifest['row_count'] ) < 100000 || 47 !== absint( $manifest['prefecture_count'] ) || 0 !== absint( $manifest['invalid_rows'] ) || ! is_array( $manifest['samples'] ) || ! isset( $manifest['samples']['1000001'], $manifest['samples']['1810002'] ) ) return new WP_Error( 'dataset_invalid', 'WKSSの配信データ件数または確認用住所が一致しません。' );
		$dataset_url = isset( $manifest['dataset_url'] ) ? (string) $manifest['dataset_url'] : '';
		$file_size = isset( $manifest['file_size'] ) ? absint( $manifest['file_size'] ) : 0;
		$file_sha256 = isset( $manifest['file_sha256'] ) ? strtolower( (string) $manifest['file_sha256'] ) : '';
		$content_sha256 = isset( $manifest['content_sha256'] ) ? strtolower( (string) $manifest['content_sha256'] ) : '';
		if ( ! $this->is_allowed_wsr_url( $dataset_url, $allowed_host ) || $file_size < 1 || $file_size > self::WSR_DATASET_MAX_BYTES || ! preg_match( '/^[a-f0-9]{64}$/', $file_sha256 ) || ! preg_match( '/^[a-f0-9]{64}$/', $content_sha256 ) ) return new WP_Error( 'dataset_invalid', 'WKSSの配信データを安全に確認できませんでした。' );
		$gzip_file = wp_tempnam( 'wkjpah-wsr-postal.gz' );
		$csv_file = wp_tempnam( 'wkjpah-wsr-postal.csv' );
		if ( ! $gzip_file || ! $csv_file ) { if ( $gzip_file ) wp_delete_file( $gzip_file ); if ( $csv_file ) wp_delete_file( $csv_file ); return new WP_Error( 'wkjpah_temp_file_failed', '一時ファイルを作成できませんでした。' ); }
		$dataset_response = $this->wsr_remote_get( $dataset_url, $allowed_host, true, $gzip_file );
		if ( is_wp_error( $dataset_response ) ) { wp_delete_file( $gzip_file ); wp_delete_file( $csv_file ); return $dataset_response; }
		$content_type = strtolower( (string) wp_remote_retrieve_header( $dataset_response['response'], 'content-type' ) );
		$content_encoding = trim( (string) wp_remote_retrieve_header( $dataset_response['response'], 'content-encoding' ) );
		if ( false === strpos( $content_type, 'application/gzip' ) || '' !== $content_encoding || ! is_file( $gzip_file ) || filesize( $gzip_file ) !== $file_size || ! hash_equals( $file_sha256, $this->calculate_file_hash( $gzip_file ) ) ) { wp_delete_file( $gzip_file ); wp_delete_file( $csv_file ); return new WP_Error( 'dataset_hash_mismatch', 'WKSSの配信データの確認に失敗しました。' ); }
		$expanded = $this->expand_gzip_file( $gzip_file, $csv_file );
		wp_delete_file( $gzip_file );
		if ( is_wp_error( $expanded ) || ! hash_equals( $content_sha256, $this->calculate_file_hash( $csv_file ) ) ) { wp_delete_file( $csv_file ); return is_wp_error( $expanded ) ? $expanded : new WP_Error( 'content_hash_mismatch', 'WKSSの配信データを展開後に確認できませんでした。' ); }
		$validation = $this->validate_wsr_csv( $csv_file, $manifest );
		if ( is_wp_error( $validation ) ) { wp_delete_file( $csv_file ); return $validation; }
		return array( 'csv_file' => $csv_file, 'manifest_url' => $response['url'], 'dataset_url' => $dataset_response['url'], 'snapshot_id' => $snapshot_id, 'dataset_generated_at' => isset( $manifest['dataset_generated_at'] ) ? sanitize_text_field( $manifest['dataset_generated_at'] ) : '', 'published_at' => isset( $manifest['published_at'] ) ? sanitize_text_field( $manifest['published_at'] ) : '', 'file_sha256' => $file_sha256, 'content_sha256' => $content_sha256 );
	}

	private function is_allowed_wsr_url( $url, $allowed_host ) {
		$parts = wp_parse_url( (string) $url );
		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) && 'https' === strtolower( $parts['scheme'] ) && strtolower( $parts['host'] ) === strtolower( $allowed_host ) && empty( $parts['user'] ) && empty( $parts['pass'] ) && ( empty( $parts['port'] ) || 443 === (int) $parts['port'] );
	}

	private function wsr_remote_get( $url, $allowed_host, $stream = false, $filename = '' ) {
		$current = (string) $url;
		for ( $redirects = 0; $redirects <= 3; $redirects++ ) {
			if ( ! $this->is_allowed_wsr_url( $current, $allowed_host ) ) return new WP_Error( 'host_not_allowed', 'WKSSの配信先を安全に確認できませんでした。' );
			$args = array( 'timeout' => 60, 'redirection' => 0, 'reject_unsafe_urls' => true, 'headers' => array( 'User-Agent' => 'WordPress/WKSS-Japan-Address-Helper-' . self::VERSION, 'Accept' => $stream ? 'application/gzip' : 'application/json' ) );
			if ( $stream ) { $args['stream'] = true; $args['filename'] = $filename; }
			$response = wp_safe_remote_get( $current, $args );
			if ( is_wp_error( $response ) ) return new WP_Error( 'manifest_unavailable', 'WKSSの配信データへ接続できませんでした。' );
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) { $next = $this->resolve_url( wp_remote_retrieve_header( $response, 'location' ), $current ); if ( ! $next || ! $this->is_allowed_wsr_url( $next, $allowed_host ) ) return new WP_Error( 'redirect_not_allowed', 'WKSSの配信先が許可された範囲外へ移動しました。' ); $current = $next; continue; }
			if ( 200 !== $code ) return new WP_Error( $stream ? 'dataset_http_invalid' : 'manifest_http_invalid', 'WKSSの配信データを取得できませんでした。' );
			return array( 'response' => $response, 'url' => $current );
		}
		return new WP_Error( 'redirect_not_allowed', 'WKSSの配信先の移動回数が上限を超えました。' );
	}

	private function expand_gzip_file( $source, $destination ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming a validated gzip file into a bounded temporary CSV avoids loading up to 100 MB into memory; WP_Filesystem has no streaming gzip API.
		if ( ! function_exists( 'gzopen' ) ) return new WP_Error( 'dataset_invalid', 'このサーバーでは圧縮データを展開できません。' );
		$input = gzopen( $source, 'rb' ); $output = fopen( $destination, 'wb' );
		if ( ! $input || ! $output ) { if ( $input ) gzclose( $input ); if ( $output ) fclose( $output ); return new WP_Error( 'dataset_invalid', '圧縮データを展開できませんでした。' ); }
		$total = 0;
		while ( ! gzeof( $input ) ) { $chunk = gzread( $input, 1048576 ); if ( false === $chunk ) { gzclose( $input ); fclose( $output ); return new WP_Error( 'dataset_invalid', '圧縮データを読み取れませんでした。' ); } $total += strlen( $chunk ); if ( $total > self::WSR_CONTENT_MAX_BYTES || strlen( $chunk ) !== fwrite( $output, $chunk ) ) { gzclose( $input ); fclose( $output ); return new WP_Error( 'dataset_invalid', '展開後のデータサイズを安全に確認できませんでした。' ); } }
		gzclose( $input ); fclose( $output );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		return true;
	}

	private function validate_wsr_csv( $csv_file, $manifest ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- The verified temporary CSV is streamed row-by-row to keep memory use bounded; WP_Filesystem does not provide a CSV stream reader.
		$handle = fopen( $csv_file, 'rb' ); if ( ! $handle ) return new WP_Error( 'dataset_invalid', 'WKSSの配信データを開けませんでした。' );
		$expected_header = array( 'postcode', 'prefecture', 'city', 'town', 'prefecture_kana', 'city_kana', 'town_kana' );
		if ( $expected_header !== fgetcsv( $handle ) ) { fclose( $handle ); return new WP_Error( 'dataset_header_invalid', 'WKSSの配信データ項目が一致しません。' ); }
		$rows = 0; $invalid = 0; $prefectures = array(); $samples = array();
		while ( false !== ( $row = fgetcsv( $handle ) ) ) { if ( array( null ) === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) continue; if ( 7 !== count( $row ) || ! preg_match( '/^\d{7}$/', (string) $row[0] ) || '' === trim( (string) $row[1] ) || '' === trim( (string) $row[2] ) ) { $invalid++; continue; } $rows++; $prefectures[ (string) $row[1] ] = true; if ( in_array( (string) $row[0], array( '1000001', '1810002' ), true ) ) $samples[ (string) $row[0] ] = array( $row[1], $row[2], $row[3] ); }
		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $rows < 100000 || 47 !== count( $prefectures ) || 0 !== $invalid || $rows !== absint( $manifest['row_count'] ) || 47 !== absint( $manifest['prefecture_count'] ) || 0 !== absint( $manifest['invalid_rows'] ) || ! isset( $samples['1000001'], $samples['1810002'] ) || array( '東京都', '千代田区', '千代田' ) !== $samples['1000001'] || array( '東京都', '三鷹市', '牟礼' ) !== $samples['1810002'] ) return new WP_Error( 'dataset_invalid', 'WKSSの配信データ件数または確認用住所が一致しません。' );
		return true;
	}

	private function wsr_fallback_message( $error ) {
		$code = is_wp_error( $error ) ? $error->get_error_code() : '';
		if ( 'status_stale' === $code ) return 'WKSSの公開データが更新目安を過ぎているため、日本郵便の公開データを直接確認しました。';
		if ( 'status_not_ready' === $code ) return 'WKSSの公開データが準備中のため、日本郵便の公開データを直接確認しました。';
		if ( in_array( $code, array( 'host_not_allowed', 'redirect_not_allowed', 'contract_unsupported' ), true ) ) return 'WKSSの公開データを安全に確認できなかったため、日本郵便の公開データを直接確認しました。';
		return 'WKSSの公開データを利用できなかったため、日本郵便の公開データを直接確認しました。';
	}

	private function download_postal_zip() {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$urls = self::JP_CSV_FALLBACK_URLS;
		$discovered = $this->discover_postal_zip_urls();
		if ( ! empty( $discovered ) ) {
			$urls = array_merge( $discovered, $urls );
		}
		$urls = array_values( array_unique( array_filter( array_map( 'esc_url_raw', $urls ) ) ) );

		$errors = array();
		foreach ( $urls as $url ) {
			$tmp = $this->download_zip_to_temp_file( $url );
			if ( is_wp_error( $tmp ) ) {
				$errors[] = $url . ' => ' . $tmp->get_error_message();
				continue;
			}

			$valid = $this->looks_like_zip_file( $tmp ) || $this->looks_like_csv_file( $tmp );
			if ( ! $valid ) {
				wp_delete_file( $tmp );
				$errors[] = $url . ' => ZIPまたはCSV形式として確認できませんでした。';
				continue;
			}

			return array(
				'file'            => $tmp,
				'url'             => $url,
				'remote_modified' => $this->get_remote_last_modified( $url ),
			);
		}

		return new WP_Error( 'wkjpah_download_failed', '日本郵便の郵便番号データを取得できませんでした。' . ( ! empty( $errors ) ? ' 試行結果: ' . implode( ' / ', $errors ) : '' ) );
	}

	private function get_remote_last_modified( $url ) {
		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 5,
				'headers'     => array(
					'User-Agent' => 'Mozilla/5.0 (WordPress; WKSS Japan Address Helper; ' . home_url( '/' ) . ')',
					'Accept'     => 'application/zip,application/octet-stream,*/*;q=0.8',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return '';
		}

		$last_modified = wp_remote_retrieve_header( $response, 'last-modified' );
		return is_string( $last_modified ) ? sanitize_text_field( $last_modified ) : '';
	}

	private function is_current_postal_data( $source_url, $remote_modified, $source_hash = '' ) {
		$info = get_option( self::OPTION_DATA_INFO, array() );
		if ( ! is_array( $info ) || empty( $info['rows'] ) ) {
			return false;
		}

		$stored_url = isset( $info['source_url'] ) ? (string) $info['source_url'] : '';
		$stored_modified = isset( $info['remote_modified'] ) ? (string) $info['remote_modified'] : '';
		$stored_hash = isset( $info['source_hash'] ) ? (string) $info['source_hash'] : '';

		if ( '' !== $source_hash && '' !== $stored_hash ) {
			return hash_equals( $stored_hash, $source_hash );
		}

		if ( '' !== $remote_modified && '' !== $stored_modified ) {
			return ( $stored_url === $source_url && $stored_modified === $remote_modified );
		}

		if ( ! empty( $info['updated_at'] ) ) {
			$updated = strtotime( get_gmt_from_date( $info['updated_at'] ) );
			if ( $updated && ( time() - $updated ) < DAY_IN_SECONDS ) {
				return true;
			}
		}

		return false;
	}

	private function calculate_file_hash( $file_path ) {
		if ( ! is_readable( $file_path ) ) {
			return '';
		}
		$hash = hash_file( 'sha256', $file_path );
		return is_string( $hash ) ? $hash : '';
	}

	private function download_zip_to_temp_file( $url ) {
		$tmp = wp_tempnam( $url );
		if ( ! $tmp ) {
			return new WP_Error( 'wkjpah_temp_file_failed', '一時ファイルを作成できませんでした。' );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 60,
				'redirection' => 5,
				'stream'      => true,
				'filename'    => $tmp,
				'headers'     => array(
					'User-Agent' => 'Mozilla/5.0 (WordPress; WKSS Japan Address Helper; ' . home_url( '/' ) . ')',
					'Accept'     => 'application/zip,application/octet-stream,*/*;q=0.8',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			wp_delete_file( $tmp );
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'wkjpah_http_error', 'HTTP ' . (int) $code );
		}

		return $tmp;
	}

	private function discover_postal_zip_urls() {
		$urls = array();

		foreach ( self::JP_CSV_DOWNLOAD_PAGES as $page_url ) {
			$response = wp_remote_get(
				$page_url,
				array(
					'timeout'     => 20,
					'redirection' => 5,
					'headers'     => array(
						'User-Agent' => 'Mozilla/5.0 (WordPress; WKSS Japan Address Helper; ' . home_url( '/' ) . ')',
						'Accept'     => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				continue;
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				continue;
			}
			$body = wp_remote_retrieve_body( $response );
			if ( '' === $body ) {
				continue;
			}

			if ( preg_match_all( '/href=["\']([^"\']+\.(?:zip|csv)(?:\?[^"\']*)?)["\']/i', $body, $matches ) ) {
				foreach ( $matches[1] as $href ) {
					if ( false === stripos( $href, 'ken_all' ) && false === stripos( $href, 'utf_ken_all' ) && false === stripos( $href, 'KEN_ALL' ) ) {
						continue;
					}
					$resolved = $this->resolve_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ), $page_url );
					if ( $resolved ) {
						$urls[] = $resolved;
					}
				}
			}
		}

		return array_values( array_unique( array_map( 'esc_url_raw', $urls ) ) );
	}

	private function resolve_url( $href, $base_url ) {
		$href = trim( (string) $href );
		if ( '' === $href ) {
			return '';
		}
		if ( wp_http_validate_url( $href ) ) {
			return $href;
		}
		if ( 0 === strpos( $href, '//' ) ) {
			return 'https:' . $href;
		}

		$parts = wp_parse_url( $base_url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$root = $parts['scheme'] . '://' . $parts['host'];
		$base_path = isset( $parts['path'] ) ? $parts['path'] : '/';

		if ( 0 === strpos( $href, '/' ) ) {
			return $root . $href;
		}

		$dir = trailingslashit( dirname( $base_path ) );
		$path = $dir . $href;
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $segments );
				continue;
			}
			$segments[] = $segment;
		}

		return $root . '/' . implode( '/', $segments );
	}

	private function get_file_sample( $file_path, $length = 512 ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem || ! $wp_filesystem->exists( $file_path ) ) {
			return '';
		}

		$contents = $wp_filesystem->get_contents( $file_path );
		if ( ! is_string( $contents ) || '' === $contents ) {
			return '';
		}

		return substr( $contents, 0, absint( $length ) );
	}

	private function looks_like_zip_file( $file_path ) {
		$head = $this->get_file_sample( $file_path, 4 );
		return in_array( $head, array( "PK\x03\x04", "PK\x05\x06", "PK\x07\x08" ), true );
	}

	private function looks_like_csv_file( $file_path ) {
		$sample = $this->get_file_sample( $file_path, 512 );
		if ( '' === $sample ) {
			return false;
		}
		return ( false !== strpos( $sample, ',' ) && false === strpos( $sample, '<html' ) && false === strpos( $sample, '<!DOCTYPE' ) );
	}
	private function upload_and_import() {
		if ( empty( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'wkjpah_admin_action' ) ) {
			update_option( 'wkjpah_last_error', 'セキュリティ確認に失敗しました。' );
			return false;
		}

		if ( empty( $_FILES['zipcode_csv'] ) || ! is_array( $_FILES['zipcode_csv'] ) ) {
			update_option( 'wkjpah_last_error', '郵便番号データファイルが選択されていません。' );
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$zipcode_csv_file = array(
			'name'     => isset( $_FILES['zipcode_csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['zipcode_csv']['name'] ) ) : '',
			'type'     => isset( $_FILES['zipcode_csv']['type'] ) ? sanitize_mime_type( wp_unslash( $_FILES['zipcode_csv']['type'] ) ) : '',
			'tmp_name' => isset( $_FILES['zipcode_csv']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['zipcode_csv']['tmp_name'] ) ) : '',
			'error'    => isset( $_FILES['zipcode_csv']['error'] ) ? absint( $_FILES['zipcode_csv']['error'] ) : 0,
			'size'     => isset( $_FILES['zipcode_csv']['size'] ) ? absint( $_FILES['zipcode_csv']['size'] ) : 0,
		);
		$uploaded = wp_handle_upload(
			$zipcode_csv_file,
			array(
				'test_form' => false,
				'mimes'     => array(
					'csv' => 'text/csv',
					'txt' => 'text/plain',
				),
			)
		);

		if ( isset( $uploaded['error'] ) ) {
			update_option( 'wkjpah_last_error', 'アップロードエラー: ' . sanitize_text_field( $uploaded['error'] ) );
			return false;
		}

		$file_path = isset( $uploaded['file'] ) ? sanitize_text_field( $uploaded['file'] ) : '';
		$file_name = isset( $uploaded['url'] ) ? basename( sanitize_text_field( $uploaded['url'] ) ) : 'uploaded CSV';

		if ( '' === $file_path ) {
			update_option( 'wkjpah_last_error', 'アップロードファイルを確認できませんでした。' );
			return false;
		}

		$result = $this->import_csv( $file_path, 'Manual upload: ' . sanitize_file_name( $file_name ) );
		wp_delete_file( $file_path );
		return $result;
	}

	private function find_csv_file( $dir ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem || ! $wp_filesystem->is_dir( $dir ) ) {
			return false;
		}

		$items = $wp_filesystem->dirlist( $dir, true, true );
		return $this->find_csv_file_in_list( $dir, is_array( $items ) ? $items : array() );
	}

	private function find_csv_file_in_list( $base_dir, $items ) {
		foreach ( $items as $name => $item ) {
			$path = trailingslashit( $base_dir ) . $name;
			if ( isset( $item['type'] ) && 'f' === $item['type'] && preg_match( '/\.csv$/i', $name ) ) {
				return $path;
			}
			if ( isset( $item['type'] ) && 'd' === $item['type'] && ! empty( $item['files'] ) && is_array( $item['files'] ) ) {
				$found = $this->find_csv_file_in_list( $path, $item['files'] );
				if ( $found ) {
					return $found;
				}
			}
		}
		return false;
	}

	private function import_csv( $csv_path, $source, $source_url = '', $remote_modified = '', $source_hash = '', $format = 'japanpost', $source_meta = array() ) {
		global $wpdb;
		self::create_table();
		$table = self::table_name();
		$staging_table = $table . '_staging';
		$old_table = $table . '_previous';
		$failed_table = $table . '_failed';
		$previous_rows = $this->current_data_rows();

		if ( ! is_readable( $csv_path ) ) {
			update_option( 'wkjpah_last_error', '郵便番号データファイルを開けませんでした。' );
			return false;
		}

		try {
			$csv_file = new SplFileObject( $csv_path, 'rb' );
		} catch ( Exception $e ) {
			update_option( 'wkjpah_last_error', '郵便番号データファイルを開けませんでした。' );
			return false;
		}

		// Import into an isolated table. The live dataset is swapped only after the
		// complete CSV has parsed and every row has been inserted successfully.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- All identifiers are generated internally from the WordPress prefix and fixed plugin suffixes.
		$wpdb->query( "DROP TABLE IF EXISTS {$staging_table}" );
		$created = $wpdb->query( "CREATE TABLE {$staging_table} LIKE {$table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $created ) {
			update_option( 'wkjpah_last_error', '郵便番号データの取り込み準備に失敗しました。既存データは保持されています。' );
			return false;
		}
		$inserted = 0;
		$failed = false;
		$batch = array();
		$batch_size = 300;

		while ( ! $csv_file->eof() ) {
			$line = $csv_file->fgets();
			if ( false === $line ) {
				continue;
			}
			if ( '' === trim( $line ) ) {
				continue;
			}
			$line = $this->normalize_csv_encoding( $line );
			$row = str_getcsv( $line );
			$parsed = 'wsr' === $format ? $this->parse_wsr_zip_row( $row ) : $this->parse_zip_row( $row );
			if ( ! $parsed ) {
				continue;
			}
			$batch[] = $parsed;
			if ( count( $batch ) >= $batch_size ) {
				$result = $this->insert_batch( $batch, $staging_table );
				if ( false === $result ) {
					$failed = true;
					break;
				}
				$inserted += $result;
				$batch = array();
			}
		}

		if ( ! $failed && ! empty( $batch ) ) {
			$result = $this->insert_batch( $batch, $staging_table );
			if ( false === $result ) {
				$failed = true;
			} else {
				$inserted += $result;
			}
		}

		if ( $failed || $inserted < 1 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Removes only the internally named staging table after a failed import.
			$wpdb->query( "DROP TABLE IF EXISTS {$staging_table}" );
			$detail = $this->import_db_error ? ' 詳細: ' . sanitize_text_field( $this->import_db_error ) : '';
			update_option( 'wkjpah_last_error', $failed ? '郵便番号データの書き込みに失敗しました。既存データは保持されています。' . $detail : '有効な郵便番号データが見つかりませんでした。既存データは保持されています。' );
			return false;
		}

		$pre_switch_diagnosis = $this->diagnose_postal_table( $staging_table, $inserted, $previous_rows, 'automatic' );
		if ( 'ready' !== $pre_switch_diagnosis['status'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removes only the internally named staging table after a failed diagnosis.
			$wpdb->query( "DROP TABLE IF EXISTS {$staging_table}" );
			$this->save_data_diagnosis( $pre_switch_diagnosis );
			update_option( 'wkjpah_last_error', $pre_switch_diagnosis['summary'] . ' ' . implode( ' ', $pre_switch_diagnosis['issues'] ) );
			return false;
		}

		// RENAME TABLE is atomic in MySQL/MariaDB. A failed swap leaves the live
		// table untouched and the staging table is removed below.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Atomic replacement of plugin-owned tables with internally generated identifiers.
		$wpdb->query( "DROP TABLE IF EXISTS {$old_table}" );
		$swapped = $wpdb->query( "RENAME TABLE {$table} TO {$old_table}, {$staging_table} TO {$table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $swapped ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Removes only the internally named staging table after a failed swap.
			$wpdb->query( "DROP TABLE IF EXISTS {$staging_table}" );
			update_option( 'wkjpah_last_error', '郵便番号データを切り替えられませんでした。既存データは保持されています。' );
			return false;
		}

		$post_switch_diagnosis = $this->diagnose_postal_table( $table, $inserted, $previous_rows, 'automatic' );
		if ( 'ready' !== $post_switch_diagnosis['status'] ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- All table names are generated internally; this restores the prior live data after a failed post-switch diagnosis.
			$wpdb->query( "DROP TABLE IF EXISTS {$failed_table}" );
			$rolled_back = $wpdb->query( "RENAME TABLE {$table} TO {$failed_table}, {$old_table} TO {$table}" );
			if ( false !== $rolled_back ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$failed_table}" );
			} else {
				$post_switch_diagnosis['summary'] = '診断後に以前の郵便番号データへ戻せませんでした。管理者へ連絡してください。';
			}
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$this->save_data_diagnosis( $post_switch_diagnosis );
			update_option( 'wkjpah_last_error', $post_switch_diagnosis['summary'] . ' ' . implode( ' ', $post_switch_diagnosis['issues'] ) );
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Removes only the internally named previous table after a successful atomic swap.
		$wpdb->query( "DROP TABLE IF EXISTS {$old_table}" );

		$data_info = array(
			'updated_at'      => current_time( 'mysql' ),
			'source'          => $source,
			'source_url'      => esc_url_raw( $source_url ),
			'remote_modified' => sanitize_text_field( $remote_modified ),
			'source_hash'     => sanitize_text_field( $source_hash ),
			'rows'            => $inserted,
		);
		foreach ( (array) $source_meta as $meta_key => $meta_value ) {
			if ( is_scalar( $meta_value ) ) $data_info[ sanitize_key( $meta_key ) ] = sanitize_text_field( (string) $meta_value );
		}
		update_option( self::OPTION_DATA_INFO, $data_info );
		$this->save_data_diagnosis( $post_switch_diagnosis );
		update_option( 'wkjpah_last_error', '' );

		return $inserted > 0;
	}


	private function normalize_csv_encoding( $contents ) {
		if ( function_exists( 'mb_check_encoding' ) && function_exists( 'mb_convert_encoding' ) ) {
			if ( ! mb_check_encoding( $contents, 'UTF-8' ) ) {
				$converted = mb_convert_encoding( $contents, 'UTF-8', 'SJIS-win,CP932,Shift_JIS,EUC-JP,UTF-8' );
				if ( false !== $converted && '' !== $converted ) {
					return $converted;
				}
			}
		}
		return $contents;
	}

	private function parse_zip_row( $row ) {
		// 日本郵便 UTF-8 1レコード1行形式: pref_kana, city_kana, town_kana, pref, city, town, ... , zip
		// 旧KEN_ALL形式: ... , zip(2), pref_kana(3), city_kana(4), town_kana(5), pref(6), city(7), town(8), ...
		if ( count( $row ) >= 15 && preg_match( '/^\d{7}$/', isset( $row[2] ) ? $row[2] : '' ) ) {
			return array(
				'zip'       => $row[2],
				'pref_kana' => $row[3],
				'city_kana' => $row[4],
				'town_kana' => $row[5],
				'pref'      => $row[6],
				'city'      => $row[7],
				'town'      => $this->clean_town( $row[8] ),
			);
		}

		$last = end( $row );
		if ( count( $row ) >= 7 && preg_match( '/^\d{7}$/', (string) $last ) ) {
			return array(
				'zip'       => (string) $last,
				'pref_kana' => isset( $row[0] ) ? $row[0] : '',
				'city_kana' => isset( $row[1] ) ? $row[1] : '',
				'town_kana' => isset( $row[2] ) ? $row[2] : '',
				'pref'      => isset( $row[3] ) ? $row[3] : '',
				'city'      => isset( $row[4] ) ? $row[4] : '',
				'town'      => isset( $row[5] ) ? $this->clean_town( $row[5] ) : '',
			);
		}

		return false;
	}

	private function parse_wsr_zip_row( $row ) {
		if ( 7 !== count( $row ) || 'postcode' === (string) $row[0] || ! preg_match( '/^\d{7}$/', (string) $row[0] ) ) return false;
		return array( 'zip' => $row[0], 'pref' => $row[1], 'city' => $row[2], 'town' => $this->clean_town( $row[3] ), 'pref_kana' => $row[4], 'city_kana' => $row[5], 'town_kana' => $row[6] );
	}

	private function clean_town( $town ) {
		$town = (string) $town;
		$remove = array( '以下に掲載がない場合', '（その他）' );
		$town = str_replace( $remove, '', $town );
		return trim( $town );
	}

	private function insert_batch( $rows, $table = '' ) {
		global $wpdb;
		$table = $table ? (string) $table : self::table_name();
		$inserted = 0;

		foreach ( $rows as $r ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Bulk import writes to the plugin's dedicated table through wpdb with explicit formats.
			$result = $wpdb->insert(
				$table,
				array(
					'zip'       => isset( $r['zip'] ) ? sanitize_text_field( $r['zip'] ) : '',
					'pref'      => isset( $r['pref'] ) ? sanitize_text_field( $r['pref'] ) : '',
					'city'      => isset( $r['city'] ) ? sanitize_text_field( $r['city'] ) : '',
					'town'      => isset( $r['town'] ) ? sanitize_text_field( $r['town'] ) : '',
					'pref_kana' => isset( $r['pref_kana'] ) ? sanitize_text_field( $r['pref_kana'] ) : '',
					'city_kana' => isset( $r['city_kana'] ) ? sanitize_text_field( $r['city_kana'] ) : '',
					'town_kana' => isset( $r['town_kana'] ) ? sanitize_text_field( $r['town_kana'] ) : '',
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( false === $result ) {
				$this->import_db_error = (string) $wpdb->last_error;
				return false;
			}
			$inserted++;
		}

		return $inserted;
	}

	private function clear_data() {
		global $wpdb;
		$table = self::table_name();
		self::create_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated internally from $wpdb->prefix and a fixed suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This administrator-confirmed action clears the complete plugin-owned postal dataset.
		$wpdb->query( "DELETE FROM {$table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		update_option( self::OPTION_DATA_INFO, array( 'updated_at' => '', 'source' => '', 'rows' => 0 ) );
	}

	private function delete_dir( $dir ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		if ( $wp_filesystem && $wp_filesystem->is_dir( $dir ) ) {
			$wp_filesystem->delete( $dir, true );
		}
	}

	private function format_source_for_display( $source ) {
		$source = is_string( $source ) ? $source : '';
		if ( '' === $source ) {
			return esc_html__( '未取り込み', 'wkss-japan-address-helper' );
		}

		$source = str_replace( array( '日本郵便 CSV', 'Manual upload' ), array( '日本郵便の公開データ', '手動ファイル' ), $source );
		$parts = preg_split( '/\s\/\s/', $source, 3 );
		if ( is_array( $parts ) && count( $parts ) >= 3 ) {
			return esc_html( $parts[0] . ' / ' . $parts[1] ) . '<br><span class="wkjpah-source-url">' . esc_html( $parts[2] ) . '</span>';
		}

		return esc_html( $source );
	}

	private function render_guidance_panel( $active_tab, $commerce_active, $settings, $info, $rows_label, $check_mode_label ) {
		$data_diagnosis = $this->get_data_diagnosis();
		$configs = array(
			'basic' => array(
				'title' => '住所補完の利用範囲を確認',
				'purpose' => '郵便番号から住所を補完する画面と、入力済み住所の扱いを設定します。',
				'steps' => array( '郵便番号データの登録状態を確認する', '住所補完を利用する画面を選ぶ', '上書きルールを確認して保存する' ),
			),
			'address-check' => array(
				'title' => '注文時の住所確認を設定',
				'purpose' => '郵便番号との不一致や番地不足の可能性を、警告または停止として扱います。',
				'steps' => array( '警告・停止・OFFから運用を選ぶ', '請求先・配送先の対象を選ぶ', 'メッセージと判定項目を確認して保存する' ),
			),
			'data' => array(
				'title' => '郵便番号データの状態を確認',
				'purpose' => '住所補完と住所確認に使う、このサイト内の郵便番号データを管理します。',
				'steps' => array( '登録件数と更新日時を確認する', '必要な場合だけ日本郵便の公開データを確認して更新する', '取り込み後の診断結果を確認する' ),
			),
			'diagnostics' => array(
				'title' => '住所と郵便番号データを確認',
				'purpose' => '現在の設定による住所判定、郵便番号データの状態、更新履歴を確認します。',
				'steps' => array( '保存されないテスト入力で住所判定を確認する', '登録件数と住所例を確認する', '更新履歴に失敗や件数の異常がないか確認する' ),
			),
			'wkss' => array(
				'title' => 'WKSS連携の役割を確認',
				'purpose' => 'WJAHを単体利用しながら、他のWKSSプラグインが担当する機能を確認します。',
				'steps' => array( 'WJAH単体で使う機能を確認する', '導入済みプラグインの担当範囲を確認する', '未導入時もWJAHの設定が変わらないことを確認する' ),
			),
			'backup' => array(
				'title' => '設定と更新前の保護を確認',
				'purpose' => '設定の書き出し・復元と、初期化・完全削除の違いを確認します。',
				'steps' => array( '変更前に設定を書き出す', '整合性の現在の状態を確認する', '初期化・完全削除は必要な場合だけ実行する' ),
			),
		);
		$config = isset( $configs[ $active_tab ] ) ? $configs[ $active_tab ] : $configs['data'];
		$states = array();
		if ( 'basic' === $active_tab ) {
			$enabled_screens = count( array_filter( array( $settings['enable_checkout'], $settings['enable_cart'], $settings['enable_account'], $settings['enable_admin_order'] ), function( $value ) { return 'yes' === $value; } ) );
			$states[] = array( 'yes' === $settings['enabled'] ? 'success' : 'neutral', 'yes' === $settings['enabled'] ? '有効' : '無効', '住所補完', 'yes' === $settings['enabled'] ? '選択した画面で利用します' : 'WJAHによる住所補完は停止中です' );
			$states[] = array( $enabled_screens ? 'info' : 'warning', $enabled_screens ? '設定済み' : '要確認', '対象画面', $enabled_screens . '画面を選択中' );
			$states[] = array( 'empty_only' === $settings['overwrite'] ? 'success' : 'warning', 'empty_only' === $settings['overwrite'] ? '入力保護' : '上書き', '上書きルール', 'empty_only' === $settings['overwrite'] ? '入力済みの番地・建物名を保持します' : '住所1を上書きする設定です' );
		} elseif ( 'address-check' === $active_tab ) {
			$target_labels = array( 'both' => '請求先と配送先', 'shipping' => '配送先のみ', 'billing' => '請求先のみ' );
			$states[] = array( 'off' === $settings['address_check_mode'] ? 'neutral' : ( 'block' === $settings['address_check_mode'] ? 'warning' : 'info' ), 'off' === $settings['address_check_mode'] ? 'OFF' : '有効', 'チェックモード', $check_mode_label );
			$states[] = array( 'info', '設定済み', 'チェック対象', isset( $target_labels[ $settings['address_check_target'] ] ) ? $target_labels[ $settings['address_check_target'] ] : '請求先と配送先' );
			$states[] = array( 'neutral', '補助判定', '判定範囲', '住所の完全性を保証する機能ではありません' );
		} elseif ( 'data' === $active_tab ) {
			$states[] = array( ! empty( $info['rows'] ) ? 'success' : 'warning', ! empty( $info['rows'] ) ? '利用可能' : '未取り込み', '登録件数', $rows_label );
			$states[] = array( ! empty( $info['updated_at'] ) ? 'info' : 'neutral', ! empty( $info['updated_at'] ) ? '記録あり' : '未実施', '最終更新', ! empty( $info['updated_at'] ) ? $info['updated_at'] : '更新履歴はありません' );
			$diagnosis_status = isset( $data_diagnosis['status'] ) ? $data_diagnosis['status'] : '';
			$states[] = array( 'ready' === $diagnosis_status ? 'success' : ( 'review' === $diagnosis_status ? 'warning' : 'neutral' ), 'ready' === $diagnosis_status ? '利用可能' : ( 'review' === $diagnosis_status ? '要確認' : '未実施' ), '診断結果', 'ready' === $diagnosis_status ? '診断した項目に問題は見つかりませんでした' : ( 'review' === $diagnosis_status ? '確認が必要な項目があります' : '取り込み後またはボタン操作で診断します' ) );
		} elseif ( 'diagnostics' === $active_tab ) {
			$diagnostics = $this->get_database_diagnostics();
			$operation_log = $this->get_operation_log();
			$states[] = array( $diagnostics['count_matches'] ? 'success' : 'warning', $diagnostics['count_matches'] ? '一致' : '要確認', '登録件数', $diagnostics['table_exists'] ? number_format_i18n( (int) $diagnostics['actual_rows'] ) . '件' : '保存場所を確認できません' );
			$states[] = array( $diagnostics['lock_active'] ? 'warning' : 'success', $diagnostics['lock_active'] ? '処理中' : '待機中', '更新処理', $diagnostics['lock_active'] ? '別の更新処理が実行中です' : '実行中の更新はありません' );
			$states[] = array( ! empty( $operation_log ) ? 'info' : 'neutral', ! empty( $operation_log ) ? '記録あり' : '未記録', '更新履歴', ! empty( $operation_log ) ? count( $operation_log ) . '件を表示できます' : 'v1.2.0以降の操作から記録します' );
		} elseif ( 'wkss' === $active_tab ) {
			$states[] = array( 'success', '利用可能', '単体動作', '他のWKSSプラグインは必須ではありません' );
			$states[] = array( 'info', '任意', '連携対象', 'WST・WSR・WEM・WATの役割を案内します' );
			$states[] = array( 'success', '維持', '未導入時', 'WJAHの既存機能と設定を維持します' );
		} else {
			$integrity = $this->verify_integrity();
			$integrity_label = 'verified' === $integrity['status'] ? '確認済み' : ( 'mismatch' === $integrity['status'] ? '差分あり' : '確認不能' );
			$states[] = array( 'verified' === $integrity['status'] ? 'success' : 'warning', $integrity_label, 'ファイル整合性', empty( $integrity['issues'] ) ? '記録された配布ファイルを確認しました' : count( $integrity['issues'] ) . '件の確認事項があります' );
			$states[] = array( 'info', '対象限定', '設定バックアップ', '郵便番号データ本体は含みません' );
			$states[] = array( 'warning', '要確認', '初期化・完全削除', '実行前に対象データを確認してください' );
		}
		?>
		<section class="wkjpah-guidance-panel" aria-labelledby="wkjpah-guidance-title">
			<div class="wkjpah-guidance-head"><div><span class="wkjpah-guidance-eyebrow">この画面のガイド</span><h2 id="wkjpah-guidance-title"><?php echo esc_html( $config['title'] ); ?></h2><p><?php echo esc_html( $config['purpose'] ); ?></p></div></div>
			<div class="wkjpah-guidance-state-grid" aria-label="現在の状態">
			<?php foreach ( $states as $state ) : ?>
				<div class="wkjpah-guidance-state is-<?php echo esc_attr( $state[0] ); ?>"><span class="wkjpah-guidance-state-mark" aria-hidden="true">●</span><div><span class="wkjpah-guidance-state-label">現在の状態</span><strong><?php echo esc_html( $state[2] ); ?>：<?php echo esc_html( $state[1] ); ?></strong><small><?php echo esc_html( $state[3] ); ?></small></div></div>
			<?php endforeach; ?>
			</div>
			<div class="wkjpah-guidance-body"><div class="wkjpah-guidance-steps"><h3>おすすめの進め方</h3><ol><?php foreach ( $config['steps'] as $step ) : ?><li><?php echo esc_html( $step ); ?></li><?php endforeach; ?></ol></div></div>
		</section>
		<?php
	}

	public function render_admin_page() {
		$settings = self::get_settings();
		$commerce_active = class_exists( 'WooCommerce' ) || defined( 'WC_VERSION' );
		$info = get_option( self::OPTION_DATA_INFO, array() );
		$info = wp_parse_args( is_array( $info ) ? $info : array(), array( 'updated_at' => '', 'source' => '', 'rows' => 0 ) );
		$data_diagnosis = $this->get_data_diagnosis();
		$notice = '';
		if ( ! empty( $_GET['wkjpah_notice'] ) && ! empty( $_GET['wkjpah_notice_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['wkjpah_notice_nonce'] ) ), 'wkjpah_notice' ) ) {
			$notice = sanitize_key( wp_unslash( $_GET['wkjpah_notice'] ) );
		}
		$last_error = get_option( 'wkjpah_last_error', '' );
		$active_tab = ! empty( $_GET['wkjpah_tab'] ) ? sanitize_key( wp_unslash( $_GET['wkjpah_tab'] ) ) : ( $commerce_active ? 'basic' : 'data' );
		$tabs = $commerce_active
			? array(
				'basic'         => '基本設定',
				'address-check' => '住所不備チェック',
				'data'          => '郵便番号データ',
				'diagnostics'   => '診断',
				'wkss'          => 'WKSS連携',
				'backup'        => 'バックアップ・保守',
			)
			: array(
				'data'        => '郵便番号データ',
				'diagnostics' => '診断',
				'backup'      => 'バックアップ・保守',
			);
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = $commerce_active ? 'basic' : 'data';
		}
		$rows_label = ! empty( $info['rows'] ) ? number_format_i18n( intval( $info['rows'] ) ) . '件' : '未取り込み';
		$check_mode_labels = array(
			'off'     => 'OFF',
			'warning' => '警告モード',
			'block'   => '停止モード',
		);
		$check_mode_label = isset( $check_mode_labels[ $settings['address_check_mode'] ] ) ? $check_mode_labels[ $settings['address_check_mode'] ] : '警告モード';
		$address_target_labels = array(
			'both'     => '請求先と配送先',
			'shipping' => '配送先のみ',
			'billing'  => '請求先のみ',
		);
		$freshness       = $this->get_postal_data_freshness( $info );
		$server_now       = current_datetime();
		?>
		<script>(function(){try{if(window.localStorage.getItem('wkss_ui_header_compact')==='1'){document.documentElement.classList.add('wkjpah-header-compact')}}catch(e){}}());</script>
		<div class="wrap wkjpah-wrap wkjpah-guidance-standard wkjpah-detail-off" data-wkjpah-guidance-mode="standard">
			<div id="wkjpah-compact-header" class="wkjpah-compact-header" aria-hidden="true">
				<button type="button" class="wkjpah-header-toggle wkjpah-header-expand" aria-expanded="false" aria-controls="wkjpah-main-header" title="通常のヘッダーへ戻す"><span aria-hidden="true">▼</span><span>復元</span></button>
				<strong class="wkjpah-compact-title">WKSS Japan Address Helper <span class="wkjpah-version-badge">v<?php echo esc_html( self::VERSION ); ?></span></strong>
				<span class="wkjpah-compact-spacer" aria-hidden="true"></span>
				<span class="wkjpah-server-clock" title="WordPress設定タイムゾーン（<?php echo esc_attr( wp_timezone_string() ); ?>）の日時"><span>サーバー日時</span> <time class="wkjpah-server-time" data-server-epoch="<?php echo esc_attr( $server_now->getTimestamp() ); ?>" data-server-offset="<?php echo esc_attr( $server_now->getOffset() ); ?>">取得中</time></span>
				<label class="wkjpah-compact-guidance"><span>画面案内</span><select class="wkjpah-guidance-select" aria-label="画面案内の表示量"><option value="guide">ガイド付き</option><option value="standard" selected>標準</option><option value="compact">コンパクト</option></select></label>
			</div>
			<section id="wkjpah-main-header" class="wkjpah-hero" aria-label="WKSS Japan Address Helper overview">
				<div class="wkjpah-hero-main">
					<div class="wkjpah-suite-heading"><button type="button" class="wkjpah-header-toggle wkjpah-header-collapse" aria-expanded="true" aria-controls="wkjpah-main-header" title="ヘッダーを最小化して作業領域を広げる"><span aria-hidden="true">▲</span><span>最小化</span></button><p class="wkjpah-suite-label">WKSS PLUGIN SUITE</p></div>
					<div class="wkjpah-title-row">
						<img class="wkjpah-suite-icon" src="<?php echo esc_url( plugins_url( 'assets/images/wkss-wjah-icon-128x128.png', __FILE__ ) ); ?>" alt="" width="48" height="48" aria-hidden="true">
						<div><h1>WKSS Japan Address Helper</h1><p class="wkjpah-role"><?php echo esc_html( $commerce_active ? '日本向け住所入力・郵便番号補完・住所整合性チェック' : '日本郵便番号データ管理' ); ?></p></div>
						<span class="wkjpah-version-badge">v<?php echo esc_html( self::VERSION ); ?></span>
					</div>
					<?php if ( $commerce_active ) : ?><p class="wkjpah-lead wkjpah-detail-only">WooCommerceの日本向け住所入力を補助します。<br>住所入力時は、このサイト内の郵便番号データを使って補完と確認を行います。</p><?php else : ?><p class="wkjpah-lead wkjpah-detail-only">日本の郵便番号データをこのサイト内で管理します。</p><?php endif; ?>
				</div>
				<div class="wkjpah-hero-cards">
					<?php if ( $commerce_active ) : ?>
					<div class="wkjpah-status-card is-ok"><span>運用状態</span><strong><span aria-hidden="true">●</span> サイト内データで補完</strong><small class="wkjpah-detail-only">お客様が住所を入力するときは外部の住所検索サービスへ問い合わせず、このサイト内の郵便番号データを使います。</small><small class="wkjpah-compact-only">通常補完は外部通信なし</small></div>
					<div class="wkjpah-status-card <?php echo 'off' === $settings['address_check_mode'] ? 'is-muted' : ( 'block' === $settings['address_check_mode'] ? 'is-warning' : 'is-caution' ); ?>"><span>住所確認</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $check_mode_label ); ?></strong><small class="wkjpah-detail-only">郵便番号との不一致や番地不足の可能性を注文時に確認します。</small><small class="wkjpah-compact-only">対象：<?php echo esc_html( isset( $address_target_labels[ $settings['address_check_target'] ] ) ? $address_target_labels[ $settings['address_check_target'] ] : '請求先と配送先' ); ?></small></div>
					<?php endif; ?>
					<div class="wkjpah-status-card <?php echo ! empty( $info['rows'] ) ? 'is-ok' : 'is-caution'; ?>"><span>郵便番号データ</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $rows_label ); ?></strong><small class="wkjpah-detail-only">住所補完に使うデータの登録状態です。未取り込みの場合は住所補完を利用できません。</small><small class="wkjpah-compact-only">更新：<?php echo esc_html( $info['updated_at'] ? $info['updated_at'] : '未実施' ); ?></small></div>
					<div class="wkjpah-status-card wkjpah-display-card">
						<span class="wkjpah-guidance-title">画面案内</span>
						<div class="wkjpah-guidance-switch" role="group" aria-label="画面案内の表示量">
							<button type="button" class="wkjpah-guidance-button" data-wkjpah-guidance-mode="guide" aria-pressed="false">ガイド付き</button><button type="button" class="wkjpah-guidance-button is-active" data-wkjpah-guidance-mode="standard" aria-pressed="true">標準</button><button type="button" class="wkjpah-guidance-button" data-wkjpah-guidance-mode="compact" aria-pressed="false">コンパクト</button>
						</div>
						<small class="wkjpah-guidance-summary" aria-live="polite">要点を確認しながら設定できます。</small>
					</div>
				</div>
			</section>

			<?php if ( $notice ) : ?>
				<div class="notice <?php echo in_array( $notice, array( 'import_failed', 'restore_failed', 'delete_confirmation_failed' ), true ) ? 'notice-error' : ( 'diagnosis_review' === $notice ? 'notice-warning' : 'notice-success' ); ?> is-dismissible"><p>
				<?php
				$messages = array(
					'settings_saved' => '設定を保存しました。',
					'import_success'  => '郵便番号データを取り込み、診断しました。結果に問題は見つかりませんでした。',
					'import_skipped'  => '郵便番号データはすでに最新です。現在のデータを診断しました。',
					'import_failed'   => '郵便番号データの取り込みに失敗しました。' . ( $last_error ? ' エラー: ' . $last_error : '' ),
					'diagnosis_ready' => '郵便番号データを診断しました。結果に問題は見つかりませんでした。',
					'diagnosis_review' => '郵便番号データを診断しました。確認が必要な項目があります。',
					'data_cleared'    => '郵便番号データを削除しました。',
					'restore_success' => '設定バックアップを復元しました。',
					'restore_failed'  => '設定バックアップを復元できませんでした。ファイル内容を確認してください。',
					'reset_success'   => '設定を初期値へ戻しました。郵便番号データは保持されています。',
					'update_allowed'  => '次のWJAH更新を15分間だけ許可しました。',
					'delete_confirmation_failed' => '完全削除の確認文が一致しません。データは削除されていません。',
				);
				echo esc_html( isset( $messages[ $notice ] ) ? $messages[ $notice ] : $notice );
				?>
				</p></div>
			<?php endif; ?>

			<div class="wkjpah-menu-head">
				<div class="wkjpah-menu-label">設定メニュー</div>
				<div class="wkjpah-tab-note wkjpah-detail-only">
					<?php if ( 'basic' === $active_tab ) : ?>住所補完を利用する画面と、補完時の上書きルールを設定します。<?php endif; ?>
					<?php if ( 'address-check' === $active_tab ) : ?>住所不備チェックの対象と、警告・停止の動作を設定します。<?php endif; ?>
					<?php if ( 'data' === $active_tab ) : ?>このサイト内の郵便番号データの状態確認と更新を行います。<?php endif; ?>
					<?php if ( 'diagnostics' === $active_tab ) : ?>住所判定、郵便番号データ、更新履歴を確認します。<?php endif; ?>
					<?php if ( 'wkss' === $active_tab ) : ?>関連するWKSSプラグインの役割を確認します。<?php endif; ?>
					<?php if ( 'backup' === $active_tab ) : ?>設定の書き出し・復元・初期化、整合性確認、完全削除を行います。<?php endif; ?>
				</div>
			</div>
			<nav class="wkjpah-tabs" aria-label="WKSS Japan Address Helper settings tabs">
				<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
					<a class="wkjpah-tab <?php echo $active_tab === $tab_key ? 'is-active' : ''; ?>" <?php echo $active_tab === $tab_key ? 'aria-current="page"' : ''; ?> href="<?php echo esc_url( $this->admin_page_url( array( 'wkjpah_tab' => $tab_key ) ) ); ?>"><?php echo esc_html( $tab_label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php $this->render_guidance_panel( $active_tab, $commerce_active, $settings, $info, $rows_label, $check_mode_label ); ?>

			<div class="wkjpah-summary-strip">
				<?php if ( $commerce_active ) : ?>
				<div class="<?php echo 'yes' === $settings['enabled'] ? 'is-ok' : 'is-muted'; ?>"><span>住所補完</span><strong><span aria-hidden="true">●</span> <?php echo 'yes' === $settings['enabled'] ? '有効' : '無効'; ?></strong></div>
				<div class="<?php echo 'off' === $settings['address_check_mode'] ? 'is-muted' : ( 'block' === $settings['address_check_mode'] ? 'is-warning' : 'is-caution' ); ?>"><span>住所不備チェック</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $check_mode_label ); ?></strong></div>
				<?php endif; ?>
				<div class="<?php echo ! empty( $info['rows'] ) ? 'is-ok' : 'is-caution'; ?>"><span>郵便番号データ</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $rows_label ); ?></strong></div>
			</div>

			<?php if ( $commerce_active && 'basic' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>基本設定</h2>
					<p class="description wkjpah-detail-only">住所補完をどの画面で利用するかを設定します。<br>まず「住所補完を有効にする」をONにすると、下で選んだ画面に郵便番号補完が反映されます。OFFの場合、このプラグインの住所補完は動作しません。通常の住所補完では外部通信を行いません。</p>
					<form method="post" class="wkjpah-standard-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="save_settings">
						<input type="hidden" name="wkjpah_tab" value="basic">
						<?php if ( 'yes' === $settings['address_check_require_number'] ) : ?><input type="hidden" name="address_check_require_number" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['address_check_postal_town'] ) : ?><input type="hidden" name="address_check_postal_town" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['address_check_prefecture_match'] ) : ?><input type="hidden" name="address_check_prefecture_match" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['address_check_city_match'] ) : ?><input type="hidden" name="address_check_city_match" value="1"><?php endif; ?>
						<input type="hidden" name="address_check_mode" value="<?php echo esc_attr( $settings['address_check_mode'] ); ?>">
						<input type="hidden" name="address_check_target" value="<?php echo esc_attr( $settings['address_check_target'] ); ?>">
						<input type="hidden" name="address_check_min_length" value="<?php echo esc_attr( absint( $settings['address_check_min_length'] ) ); ?>">
						<input type="hidden" name="address_check_warning_message" value="<?php echo esc_attr( $settings['address_check_warning_message'] ); ?>">
						<input type="hidden" name="address_check_block_message" value="<?php echo esc_attr( $settings['address_check_block_message'] ); ?>">

						<div class="wkjpah-main-toggle-card">
							<div>
								<strong>住所補完の有効化</strong>
								<p class="description wkjpah-detail-only">このスイッチをONにしたときだけ、選択した画面で郵便番号からの住所補完を行います。</p>
							</div>
							<label class="wkjpah-switch" for="wkjpah-enabled-toggle"><input type="checkbox" id="wkjpah-enabled-toggle" name="enabled" <?php checked( $settings['enabled'], 'yes' ); ?>><span class="wkjpah-switch-slider"></span></label>
						</div>

						<div class="wkjpah-checkbox-list" role="group" aria-label="住所補完を使用する画面と動作">
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_checkout" <?php checked( $settings['enable_checkout'], 'yes' ); ?>> <span>チェックアウトで使用する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_cart" <?php checked( $settings['enable_cart'], 'yes' ); ?>> <span>カートで使用する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_account" <?php checked( $settings['enable_account'], 'yes' ); ?>> <span>マイアカウント住所編集で使用する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_admin_order" <?php checked( $settings['enable_admin_order'], 'yes' ); ?>> <span>管理画面の注文追加・編集で使用する</span><small class="wkjpah-detail-only">請求先・配送先の郵便番号から住所を補完します。HPOSと従来注文画面に対応します。</small></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="auto_fill_addr1" <?php checked( $settings['auto_fill_addr1'], 'yes' ); ?>> <span>町域まで住所1へ自動入力する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="debug" <?php checked( $settings['debug'], 'yes' ); ?>> <span>ブラウザコンソールに簡易ログを出す</span></label>
						</div>
						<div class="wkjpah-guide-only wkjpah-context-help" role="note">
							<button type="button" class="wkjpah-context-help-toggle">設定のポイント</button>
							<ul><li>住所補完を使いたい画面だけにチェックを入れます。</li><li>「町域まで住所1へ自動入力する」を有効にすると、郵便番号から取得した町域を住所1へ入れます。</li><li>簡易ログは不具合調査時だけ有効にし、通常運用ではOFFのままにします。</li></ul>
						</div>
						<label class="wkjpah-field wkjpah-standard-row">上書きルール
							<select name="overwrite">
								<option value="empty_only" <?php selected( $settings['overwrite'], 'empty_only' ); ?>>空欄のみ補完する</option>
								<option value="always" <?php selected( $settings['overwrite'], 'always' ); ?>>常に上書きする</option>
							</select>
						</label>
						<div class="wkjpah-guide-only wkjpah-context-help" role="note">
							<button type="button" class="wkjpah-context-help-toggle">選択結果</button>
							<p>「空欄のみ補完する」は利用者が入力した番地や建物名を残します。「常に上書きする」は住所1を郵便番号データの町域で置き換えるため、運用上の必要がある場合だけ選びます。</p>
						</div>
						<p class="wkjpah-form-actions wkjpah-standard-form-actions"><button class="button button-primary">基本設定を保存</button><span class="wkjpah-save-state" role="status" aria-live="polite"></span></p>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( $commerce_active && 'address-check' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>住所不備チェック</h2>
					<p class="description wkjpah-detail-only">チェックアウト時に、郵便番号と都道府県・市区町村の不一致や、番地以降が未入力の可能性がある住所を警告または停止します。<br>日本住所には例外があるため、最初は警告モードでの検証をおすすめします。<br>住所を勝手に補正・保存する機能ではありません。お客様へ確認を促すための安全補助です。</p>
					<form method="post" class="wkjpah-standard-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="save_settings">
						<input type="hidden" name="wkjpah_tab" value="address-check">
						<?php if ( 'yes' === $settings['enabled'] ) : ?><input type="hidden" name="enabled" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_checkout'] ) : ?><input type="hidden" name="enable_checkout" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_cart'] ) : ?><input type="hidden" name="enable_cart" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_account'] ) : ?><input type="hidden" name="enable_account" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_admin_order'] ) : ?><input type="hidden" name="enable_admin_order" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['auto_fill_addr1'] ) : ?><input type="hidden" name="auto_fill_addr1" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['debug'] ) : ?><input type="hidden" name="debug" value="1"><?php endif; ?>
						<input type="hidden" name="overwrite" value="<?php echo esc_attr( $settings['overwrite'] ); ?>">

						<div class="wkjpah-main-toggle-card">
							<div>
								<strong>住所不備チェックの有効化</strong>
								<p class="description wkjpah-detail-only">ONにすると、チェックアウト時に郵便番号との整合性と住所1の入力内容を確認します。OFFの場合は警告も停止も行いません。</p>
							</div>
							<label class="wkjpah-switch" for="wkjpah-address-check-enabled"><input type="checkbox" id="wkjpah-address-check-enabled" name="address_check_enabled" <?php checked( $settings['address_check_mode'] !== 'off' ); ?>><span class="wkjpah-switch-slider"></span></label>
						</div>

						<label class="wkjpah-field wkjpah-standard-row">チェックモード
							<select name="address_check_mode">
								<option value="warning" <?php selected( $settings['address_check_mode'], 'warning' ); ?>>警告モード（注文は続行可能）</option>
								<option value="block" <?php selected( $settings['address_check_mode'], 'block' ); ?>>停止モード（注文を止める）</option>
							</select>
						</label>
						<label class="wkjpah-field wkjpah-standard-row">チェック対象
							<select name="address_check_target">
								<option value="both" <?php selected( $settings['address_check_target'], 'both' ); ?>>請求先と配送先</option>
								<option value="shipping" <?php selected( $settings['address_check_target'], 'shipping' ); ?>>配送先のみ</option>
								<option value="billing" <?php selected( $settings['address_check_target'], 'billing' ); ?>>請求先のみ</option>
							</select>
						</label>
						<div class="wkjpah-guide-only wkjpah-context-help" role="note">
							<button type="button" class="wkjpah-context-help-toggle">設定のポイント</button>
							<ul><li>初めて使う場合は「警告モード」で実際の入力傾向を確認します。</li><li>警告モードでは確認メッセージを表示しますが、注文は続けられます。</li><li>停止モードでは条件に該当した住所で注文を完了できません。</li><li>配送先が別指定される運用では、対象を「配送先のみ」にするかを検討します。</li></ul>
						</div>
						<label class="wkjpah-field wkjpah-standard-row wkjpah-standard-row-with-help">住所1の最小文字数
							<input type="number" min="0" max="20" name="address_check_min_length" value="<?php echo esc_attr( absint( $settings['address_check_min_length'] ) ); ?>">
							<span class="description wkjpah-detail-only">住所1が短すぎる場合に確認します。0の場合は文字数では判定しません。迷う場合は初期値の4文字のままで検証してください。</span>
						</label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_require_number" <?php checked( $settings['address_check_require_number'], 'yes' ); ?>> <span>数字・丁目・番地・番・号・ハイフンなどの番地らしき表記を確認する</span><small class="wkjpah-detail-only">例：「1-2-3」「三丁目」「5番地」などがない場合に、番地不足の可能性として確認します。</small></label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_postal_town" <?php checked( $settings['address_check_postal_town'], 'yes' ); ?>> <span>郵便番号データの町域名と住所1が一致する場合に警告する</span><small class="wkjpah-detail-only">例：郵便番号で「中央町」まで入っただけで、番地が続いていない可能性を確認します。</small></label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_prefecture_match" <?php checked( $settings['address_check_prefecture_match'], 'yes' ); ?>> <span>郵便番号と都道府県の一致を確認する</span><small class="wkjpah-detail-only">例：871-0006 に対して「東京都」が入力されている場合は不一致として検出します。登録済みの都道府県と注文住所を照合します。</small></label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_city_match" <?php checked( $settings['address_check_city_match'], 'yes' ); ?>> <span>郵便番号と市区町村の一致を確認する</span><small class="wkjpah-detail-only">登録済みの市区町村と注文住所を照合します。表記が一致しない場合は警告または停止します。</small></label>
						<label class="wkjpah-field">警告メッセージ
							<textarea name="address_check_warning_message" rows="3"><?php echo esc_textarea( $settings['address_check_warning_message'] ); ?></textarea>
						</label>
						<label class="wkjpah-field">停止メッセージ
							<textarea name="address_check_block_message" rows="3"><?php echo esc_textarea( $settings['address_check_block_message'] ); ?></textarea>
						</label>
						<div class="wkjpah-guide-only wkjpah-context-help" role="note">
							<button type="button" class="wkjpah-context-help-toggle">保存後の動作</button>
							<p>保存後の新しいチェックアウトから設定が使われます。住所を自動修正するのではなく、確認メッセージの表示または注文停止を行います。</p>
						</div>
						<p class="wkjpah-form-actions wkjpah-standard-form-actions"><button class="button button-primary">住所不備チェック設定を保存</button><span class="wkjpah-save-state" role="status" aria-live="polite"></span></p>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( 'data' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>郵便番号データ</h2>
					<p class="description wkjpah-detail-only">通常の住所補完時は外部通信しません。<br>管理者が更新を実行した場合だけ、WKSSで確認済みの配信データを優先して確認し、利用できない場合は日本郵便の公開データを直接確認します。</p>
					<div class="notice <?php echo 'recent' === $freshness['status'] ? 'notice-info' : 'notice-warning'; ?> inline wkjpah-freshness-notice" role="status"><p><strong><?php echo esc_html( $freshness['label'] ); ?></strong><br><?php echo esc_html( $freshness['detail'] ); ?> この案内だけでは自動更新を行いません。</p></div>
					<div class="wkjpah-table-scroll" role="region" aria-label="郵便番号データの現在の状態" tabindex="0">
					<table class="widefat striped wkjpah-data-table">
						<tbody>
						<tr><th>登録件数</th><td><?php echo esc_html( number_format_i18n( intval( $info['rows'] ) ) ); ?> 件</td></tr>
						<tr><th>更新日時</th><td><?php echo esc_html( $info['updated_at'] ? $info['updated_at'] : '未取り込み' ); ?></td></tr>
						<tr><th>ソース</th><td><?php echo wp_kses_post( $this->format_source_for_display( $info['source'] ) ); ?></td></tr>
						<?php if ( ! empty( $info['source_kind'] ) ) : ?><tr><th>取得元</th><td><?php echo esc_html( 'wsr_postal_manifest' === $info['source_kind'] ? 'WKSSで確認済みの公開データ' : ( 'japanpost_direct' === $info['source_kind'] ? '日本郵便の公開データ（直接取得）' : '手動ファイル' ) ); ?></td></tr><?php endif; ?>
						<?php if ( ! empty( $info['manifest_status'] ) ) : ?><tr><th>公開状態</th><td><?php echo esc_html( 'ready' === $info['manifest_status'] ? '利用可能' : '確認が必要' ); ?></td></tr><?php endif; ?>
						<?php if ( ! empty( $info['snapshot_id'] ) ) : ?><tr><th>データ識別子</th><td><?php echo esc_html( $info['snapshot_id'] ); ?></td></tr><?php endif; ?>
						<?php if ( ! empty( $info['dataset_generated'] ) ) : ?><tr><th>データ生成日時</th><td><?php echo esc_html( $info['dataset_generated'] ); ?></td></tr><?php endif; ?>
						<?php if ( ! empty( $info['source_checked_at'] ) ) : ?><tr><th>取得元の確認日時</th><td><?php echo esc_html( $info['source_checked_at'] ); ?></td></tr><?php endif; ?>
						<?php if ( ! empty( $info['fallback_reason'] ) ) : ?><tr><th>取得方法の切替</th><td><?php echo esc_html( $info['fallback_reason'] ); ?></td></tr><?php endif; ?>
						</tbody>
					</table>
					</div>
					<section class="notice <?php echo isset( $data_diagnosis['status'] ) && 'ready' === $data_diagnosis['status'] ? 'notice-success' : ( isset( $data_diagnosis['status'] ) && 'review' === $data_diagnosis['status'] ? 'notice-warning' : 'notice-info' ); ?> inline wkjpah-data-diagnosis" aria-labelledby="wkjpah-data-diagnosis-title" role="status" aria-live="polite">
						<h3 id="wkjpah-data-diagnosis-title">郵便番号データの診断結果</h3>
						<?php if ( empty( $data_diagnosis ) ) : ?>
							<p><strong>まだ診断していません。</strong> データを取り込むと自動で診断します。現在のデータは、下のボタンからいつでも診断できます。</p>
						<?php else : ?>
							<p><strong><?php echo esc_html( isset( $data_diagnosis['status'] ) && 'ready' === $data_diagnosis['status'] ? '利用できます' : ( isset( $data_diagnosis['status'] ) && 'not_ready' === $data_diagnosis['status'] ? 'データがありません' : '確認が必要です' ) ); ?></strong><br><?php echo esc_html( isset( $data_diagnosis['summary'] ) ? $data_diagnosis['summary'] : '診断結果を確認できません。' ); ?></p>
							<?php if ( ! empty( $data_diagnosis['details'] ) && is_array( $data_diagnosis['details'] ) ) : ?><ul><?php foreach ( $data_diagnosis['details'] as $detail ) : ?><li><?php echo esc_html( $detail ); ?></li><?php endforeach; ?></ul><?php endif; ?>
							<?php if ( ! empty( $data_diagnosis['issues'] ) && is_array( $data_diagnosis['issues'] ) ) : ?><p><strong>確認する内容</strong></p><ul><?php foreach ( $data_diagnosis['issues'] as $issue ) : ?><li><?php echo esc_html( $issue ); ?></li><?php endforeach; ?></ul><?php endif; ?>
							<?php if ( ! empty( $data_diagnosis['checked_at'] ) ) : ?><p class="description">診断日時：<?php echo esc_html( $data_diagnosis['checked_at'] ); ?></p><?php endif; ?>
						<?php endif; ?>
						<form method="post" class="wkjpah-action-form">
							<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
							<input type="hidden" name="wkjpah_action" value="run_data_diagnosis">
							<input type="hidden" name="wkjpah_tab" value="data">
							<button class="button button-secondary">郵便番号データを診断する</button>
						</form>
					</section>
					<div class="wkjpah-guide-only wkjpah-context-help" role="note">
						<button type="button" class="wkjpah-context-help-toggle">診断内容</button>
						<p>現在保存されているデータの件数、必要項目、都道府県、確認用住所を調べ、結果をこの画面に表示します。診断ボタンではデータを追加・削除・変更しません。</p>
					</div>
					<div class="notice notice-info inline wkjpah-import-notice" role="note">
						<p><strong>取り込みには時間がかかる場合があります。</strong><br>サーバー環境や通信状況により、完了まで数分かかることがあります。完了またはエラーのメッセージが表示されるまで、この画面を閉じたり再読み込みしたりせず、そのままお待ちください。</p>
					</div>
					<form method="post" class="wkjpah-action-form wkjpah-download-form wkjpah-import-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="download_import">
						<input type="hidden" name="wkjpah_tab" value="data">
						<button class="button button-primary">公開データを確認して必要時のみ更新</button>
						<button class="button button-secondary" name="force_import" value="1">強制再取り込み</button>
						<p class="description wkjpah-detail-only">同じデータの場合は再取り込みをスキップします。</p>
						<p class="wkjpah-import-state" role="status" aria-live="polite"></p>
					</form>
					<form method="post" enctype="multipart/form-data" class="wkjpah-action-form wkjpah-import-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="upload_import">
						<input type="hidden" name="wkjpah_tab" value="data">
						<input type="file" name="zipcode_csv" accept=".csv">
						<button class="button button-secondary">郵便番号データファイルを手動で取り込む</button>
						<p class="description wkjpah-detail-only">このサイトから日本郵便へ接続できない場合に使用します。対応ファイルはUTF-8形式のCSV、または旧KEN_ALL.CSVです。</p>
						<p class="wkjpah-import-state" role="status" aria-live="polite"></p>
					</form>
					<div class="wkjpah-guide-only wkjpah-context-help" role="note">
						<button type="button" class="wkjpah-context-help-toggle">更新方法</button>
						<ul><li>通常は「公開データを確認して必要時のみ更新」を使います。WKSSで確認済みのデータを優先し、利用できない場合は日本郵便の公開データを直接確認します。</li><li>同じ内容なら取り込みを省略します。</li><li>「強制再取り込み」は、同じデータをもう一度取り込む必要がある場合だけ使います。</li><li>新しいデータは診断に合格した場合だけ採用し、確認が必要な場合は以前のデータを維持します。</li></ul>
					</div>
					<section class="wkjpah-danger-zone" aria-labelledby="wkjpah-danger-title">
						<h3 id="wkjpah-danger-title"><span aria-hidden="true">⚠</span> 高影響操作</h3>
						<p>郵便番号データを削除すると、再取り込みが完了するまで住所補完と郵便番号による整合性確認を利用できません。</p>
					<form method="post" class="wkjpah-action-form" onsubmit="return confirm('郵便番号データを削除します。再取り込みまで住所補完を利用できなくなります。よろしいですか？');">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="clear_data">
						<input type="hidden" name="wkjpah_tab" value="data">
						<button class="button button-link-delete">郵便番号データを削除</button>
					</form>
					</section>
				</div>
			<?php endif; ?>

			<?php if ( 'diagnostics' === $active_tab ) : ?>
				<?php
				$diagnostics  = $this->get_database_diagnostics();
				$operation_log = $this->get_operation_log();
				$test_input   = ! empty( $this->address_test['input'] ) ? $this->address_test['input'] : array( 'country' => 'JP', 'postcode' => '', 'state' => '', 'city' => '', 'address_1' => '' );
				$action_labels = array( 'download' => '公開データ更新', 'forced_download' => '強制再取り込み', 'manual_upload' => '手動ファイル取り込み', 'clear_data' => '郵便番号データ削除' );
				$status_labels = array( 'success' => '成功', 'failed' => '失敗', 'skipped' => 'スキップ' );
				?>
				<div class="wkjpah-card wkjpah-wide wkjpah-diagnostics-intro">
					<h2>診断タブでできること</h2>
					<p>WJAHが現在どのように動くかを、実際の注文を作らずに確認する画面です。</p>
					<ul>
						<li>入力例を使って、住所が警告や停止の対象になるか試す</li>
						<li>郵便番号データの保存件数や検索結果を確認する</li>
						<li>データ更新の成功・失敗の履歴を確認する</li>
					</ul>
					<p>住所テストの入力内容は保存されず、注文や顧客データも作成しません。</p>
				</div>
				<div class="wkjpah-card wkjpah-wide">
					<h2>住所チェックを試す</h2>
					<p>現在の住所不備チェック設定と郵便番号データを使って、入力例がどのように判定されるか確認します。入力内容は保存されません。</p>
					<form method="post" class="wkjpah-action-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="export_diagnostic_report">
						<input type="hidden" name="wkjpah_tab" value="diagnostics">
						<button class="button button-secondary">サポート用の診断情報を書き出す</button>
						<p class="description">不具合の相談に必要なWJAHの状態をファイルへ保存します。お客様の住所、郵便番号、利用者情報、IPアドレス、サイトURLは含めません。</p>
					</form>
					<form method="post" class="wkjpah-diagnostic-form wkjpah-standard-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="run_address_test">
						<input type="hidden" name="wkjpah_tab" value="diagnostics">
						<div class="wkjpah-test-presets" role="group" aria-label="住所テストの固定例">
							<span>固定テスト例</span>
							<button type="button" class="button button-secondary wkjpah-test-preset" data-country="JP" data-postcode="181-0002" data-state="東京都" data-city="三鷹市" data-address="牟礼1-2-3">正常例</button>
							<button type="button" class="button button-secondary wkjpah-test-preset" data-country="JP" data-postcode="181-0002" data-state="大阪府" data-city="三鷹市" data-address="牟礼1-2-3">都道府県不一致</button>
							<button type="button" class="button button-secondary wkjpah-test-preset" data-country="JP" data-postcode="181-0002" data-state="東京都" data-city="武蔵野市" data-address="牟礼1-2-3">市区町村不一致</button>
							<button type="button" class="button button-secondary wkjpah-test-preset" data-country="JP" data-postcode="181-0002" data-state="東京都" data-city="三鷹市" data-address="牟礼">番地不足例</button>
							<button type="button" class="button button-secondary wkjpah-test-preset" data-country="US" data-postcode="90210" data-state="CA" data-city="Beverly Hills" data-address="123 Example St">日本国外</button>
							<button type="button" class="button button-secondary wkjpah-test-preset" data-country="JP" data-postcode="000-0000" data-state="東京都" data-city="三鷹市" data-address="牟礼1-2-3">登録データに該当なし</button>
						</div>
						<div class="wkjpah-guide-only wkjpah-context-help" role="note">
							<button type="button" class="wkjpah-context-help-toggle">確認手順</button>
							<ol><li>確認したい固定例を選ぶか、入力欄へ住所を入れます。</li><li>「住所をテストする」を押します。</li><li>現在の設定で表示される警告・停止内容と、郵便番号データの候補を確認します。</li></ol><p>この操作では注文を作らず、入力した住所も保存しません。</p>
						</div>
						<p class="description wkjpah-detail-only">固定例は入力欄を埋めるだけです。現在の設定によって表示結果は異なり、自動送信や保存は行いません。</p>
						<p class="wkjpah-preset-status screen-reader-text" role="status" aria-live="polite"></p>
						<div class="wkjpah-field-grid">
							<label class="wkjpah-field wkjpah-standard-row">国
								<select name="test_country"><option value="JP" <?php selected( $test_input['country'], 'JP' ); ?>>日本（JP）</option><option value="US" <?php selected( $test_input['country'], 'US' ); ?>>日本国外の確認用（US）</option></select>
							</label>
							<label class="wkjpah-field wkjpah-standard-row">郵便番号<input type="text" name="test_postcode" inputmode="numeric" value="<?php echo esc_attr( $test_input['postcode'] ); ?>" placeholder="181-0002"></label>
							<label class="wkjpah-field wkjpah-standard-row">都道府県<input type="text" name="test_state" value="<?php echo esc_attr( $test_input['state'] ); ?>" placeholder="東京都"></label>
							<label class="wkjpah-field wkjpah-standard-row">市区町村<input type="text" name="test_city" value="<?php echo esc_attr( $test_input['city'] ); ?>" placeholder="三鷹市"></label>
							<label class="wkjpah-field wkjpah-diagnostic-address wkjpah-standard-row">住所1<input type="text" name="test_address_1" value="<?php echo esc_attr( $test_input['address_1'] ); ?>" placeholder="牟礼1-2-3"></label>
						</div>
						<p class="wkjpah-form-actions wkjpah-standard-form-actions"><button class="button button-primary">住所をテストする</button></p>
					</form>
					<?php if ( $this->address_test ) : ?>
						<?php $test_result = $this->address_test['result']; ?>
						<div class="notice <?php echo ! empty( $test_result['problem'] ) ? 'notice-warning' : 'notice-success'; ?> inline wkjpah-diagnostic-result" role="status">
							<?php if ( 'JP' !== $this->address_test['input']['country'] ) : ?>
								<p><strong>日本国外の住所はWJAHの判定対象外です。</strong> 入力内容の補正や保存は行いません。</p>
							<?php elseif ( ! empty( $this->address_test['messages'] ) ) : ?>
								<p><strong>現在の設定で確認事項があります。</strong></p><ul><?php foreach ( $this->address_test['messages'] as $message ) : ?><li><?php echo esc_html( $message ); ?></li><?php endforeach; ?></ul>
							<?php else : ?>
								<p><strong>現在の設定では確認事項を検出しませんでした。</strong> 配送可否や住所の完全性を保証する結果ではありません。</p>
							<?php endif; ?>
							<?php if ( 'JP' === $this->address_test['input']['country'] ) : ?>
								<p>郵便番号データ：<?php echo ! empty( $test_result['postcode_found'] ) ? '該当あり' : '該当なし'; ?>
								<?php if ( ! empty( $test_result['expected_prefectures'] ) ) : ?><br>都道府県候補：<?php echo esc_html( implode( '、', $test_result['expected_prefectures'] ) ); ?><?php endif; ?>
								<?php if ( ! empty( $test_result['expected_cities'] ) ) : ?><br>市区町村候補：<?php echo esc_html( implode( '、', $test_result['expected_cities'] ) ); ?><?php endif; ?>
								<?php if ( ! empty( $test_result['expected_towns'] ) ) : ?><br>町域候補：<?php echo esc_html( implode( '、', $test_result['expected_towns'] ) ); ?><?php endif; ?></p>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>

				<div class="wkjpah-card wkjpah-wide">
					<h2>郵便番号データの診断</h2>
					<p>住所補完に使うデータが保存されているか、記録された件数と実際の件数が一致するか、確認用の郵便番号を検索できるかを表示します。この確認ではデータを変更しません。</p>
					<div class="notice <?php echo 'recent' === $freshness['status'] ? 'notice-info' : 'notice-warning'; ?> inline wkjpah-freshness-notice" role="status"><p><strong><?php echo esc_html( $freshness['label'] ); ?></strong><br><?php echo esc_html( $freshness['detail'] ); ?></p></div>
					<div class="wkjpah-table-scroll" role="region" aria-label="郵便番号データの診断結果" tabindex="0"><table class="widefat striped wkjpah-data-table"><tbody>
						<tr><th>データの保存状態</th><td><?php echo esc_html( $diagnostics['table_exists'] ? '確認済み' : '確認できません' ); ?></td></tr>
						<tr><th>登録件数</th><td>記録値 <?php echo esc_html( number_format_i18n( $diagnostics['recorded_rows'] ) ); ?> 件 ／ 実データ <?php echo esc_html( null === $diagnostics['actual_rows'] ? '確認不能' : number_format_i18n( $diagnostics['actual_rows'] ) . ' 件' ); ?>（<?php echo esc_html( $diagnostics['count_matches'] ? '一致' : '要確認' ); ?>）</td></tr>
						<tr><th>更新処理</th><td><?php echo esc_html( $diagnostics['lock_active'] ? '別の処理を実行中' : '待機中' ); ?></td></tr>
						<tr><th>直近エラー</th><td><?php echo esc_html( '' !== $diagnostics['last_error'] ? $diagnostics['last_error'] : '記録なし' ); ?></td></tr>
						<?php foreach ( $diagnostics['samples'] as $postcode => $sample ) : ?><tr><th>検索 <?php echo esc_html( substr( $postcode, 0, 3 ) . '-' . substr( $postcode, 3 ) ); ?></th><td><?php echo esc_html( $sample ? ( isset( $sample['pref'] ) ? $sample['pref'] : '' ) . ( isset( $sample['city'] ) ? $sample['city'] : '' ) . ( isset( $sample['town'] ) ? $sample['town'] : '' ) : '該当なし' ); ?></td></tr><?php endforeach; ?>
					</tbody></table></div>
					<?php if ( ! $diagnostics['count_matches'] || ! $diagnostics['table_exists'] ) : ?><div class="notice notice-warning inline"><p>郵便番号データの記録値と実データを確認してください。診断画面からデータは変更しません。</p></div><?php endif; ?>
				</div>

				<div class="wkjpah-card wkjpah-wide">
					<h2>郵便番号データ更新履歴</h2>
					<p>郵便番号データの更新、手動取り込み、失敗、削除など、最近の操作結果を確認します。お客様の住所、郵便番号、利用者名、IPアドレスは記録しません。</p>
					<?php if ( empty( $operation_log ) ) : ?><p>更新履歴はまだありません。</p><?php else : ?>
					<div class="wkjpah-table-scroll" role="region" aria-label="郵便番号データ更新履歴" tabindex="0"><table class="widefat striped wkjpah-operation-log"><thead><tr><th>日時</th><th>操作</th><th>結果</th><th>登録件数</th><th>内容</th></tr></thead><tbody>
					<?php foreach ( $operation_log as $entry ) : ?><?php $entry = is_array( $entry ) ? $entry : array(); ?><tr><td><?php echo esc_html( isset( $entry['time'] ) ? $entry['time'] : '' ); ?></td><td><?php echo esc_html( isset( $entry['action'], $action_labels[ $entry['action'] ] ) ? $action_labels[ $entry['action'] ] : 'データ操作' ); ?></td><td><?php echo esc_html( isset( $entry['status'], $status_labels[ $entry['status'] ] ) ? $status_labels[ $entry['status'] ] : '確認' ); ?></td><td><?php echo esc_html( number_format_i18n( isset( $entry['rows_before'] ) ? absint( $entry['rows_before'] ) : 0 ) . ' → ' . number_format_i18n( isset( $entry['rows_after'] ) ? absint( $entry['rows_after'] ) : 0 ) ); ?></td><td><?php echo esc_html( isset( $entry['message'] ) ? $entry['message'] : '' ); ?></td></tr><?php endforeach; ?>
					</tbody></table></div>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( $commerce_active && 'wkss' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide wkjpah-integration-page">
					<h2>WKSS連携</h2>
					<p>WJAHは単体で利用できます。次のプラグインを導入すると、住所入力後の業務をそれぞれの専門機能で補助できます。</p>
					<div class="wkjpah-integration-grid">
						<article><span>WST</span><h3>WKSS Shipping Tool</h3><p>配送設定と発送実務を支援します。WJAHが補助した住所を発送前の安全確認に活用できます。</p><strong>任意連携</strong></article>
						<article><span>WSR</span><h3>WKSS Shipping Rates</h3><p>CustomBox側で配送会社の公式料金データを収集・検証し、WST向けに公開します。WJAHの住所補完とは独立して動作します。</p><strong>関連サービス</strong></article>
						<article><span>WEM</span><h3>WKSS Email Manager</h3><p>WooCommerceメールの編集・テスト送信・ログを管理します。住所補完とは独立して動作します。</p><strong>任意連携</strong></article>
						<article><span>WAT</span><h3>WKSS Admin Tool</h3><p>WordPressとWKSS環境の診断、ログ確認、サポート情報の収集を支援します。</p><strong>任意連携</strong></article>
					</div>
					<div class="wkjpah-guide-only wkjpah-context-help" role="note">
						<button type="button" class="wkjpah-context-help-toggle">確認ポイント</button>
						<p>WJAHは単体で住所補完を行えます。ここでは、配送・料金・メール・環境診断を担当する関連製品の役割だけを確認します。この画面から他プラグインを有効化したり、設定を変更したりはしません。</p>
					</div>
					<p class="wkjpah-integration-note"><strong>連携方針：</strong>他のWKSSプラグインが未導入または停止中でも、WJAHの既存機能と設定値は変わりません。</p>
				</div>
			<?php endif; ?>

			<?php if ( 'backup' === $active_tab ) : ?>
				<?php
				$integrity = $this->verify_integrity();
				$update_allowed = $this->has_update_consent();
				?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>バックアップ・保守</h2>
					<h3>設定の書き出し・復元</h3>
					<p><?php echo esc_html( $commerce_active ? '住所補完と住所不備チェックの設定を設定ファイルとして保存します。郵便番号データ本体は含みません。' : 'プラグイン設定を設定ファイルとして保存します。郵便番号データ本体は含みません。' ); ?></p>
					<div class="wkjpah-guide-only wkjpah-context-help" role="note">
						<button type="button" class="wkjpah-context-help-toggle">操作結果</button>
						<ul><li>「設定を書き出す」は、現在のWJAH設定を復元用ファイルとして保存します。</li><li>「設定を復元する」は、選択した設定ファイルの内容で現在の設定を置き換えます。</li><li>郵便番号データは書き出し・復元の対象外です。</li></ul>
					</div>
					<form method="post" class="wkjpah-action-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="export_settings">
						<input type="hidden" name="wkjpah_tab" value="backup">
						<button class="button button-primary">設定を書き出す</button>
					</form>
					<form method="post" enctype="multipart/form-data" class="wkjpah-action-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="restore_settings">
						<input type="hidden" name="wkjpah_tab" value="backup">
						<input type="file" name="settings_backup" accept="application/json,.json" required>
						<button class="button button-secondary">設定を復元する</button>
					</form>

					<h3>配布ファイルの確認と更新保護</h3>
					<p>WJAHは、意図しないファイルで上書きされないようにプラグイン更新を保護しています。<br>通常は操作不要です。管理者が確認済みのWJAH更新ファイルをWordPressへアップロードするときだけ、先に下のボタンを押してください。</p>
					<p><strong>現在の状態：</strong><?php echo esc_html( 'verified' === $integrity['status'] ? '確認済み' : ( 'mismatch' === $integrity['status'] ? '差分あり' : '確認不能' ) ); ?></p>
					<?php if ( ! empty( $integrity['issues'] ) ) : ?><ul><?php foreach ( $integrity['issues'] as $issue ) : ?><li><?php echo esc_html( $issue ); ?></li><?php endforeach; ?></ul><?php endif; ?>
					<div class="notice <?php echo $update_allowed ? 'notice-warning' : 'notice-info'; ?> inline"><p><strong>更新の保護：</strong><?php echo esc_html( $update_allowed ? '更新を許可中です。次のWJAH更新1回で許可を使い、15分経過した場合も自動で保護へ戻ります。' : '保護中です。WJAHの更新は、下のボタンで一時的に許可するまで開始されません。' ); ?></p></div>
					<div class="wkjpah-guide-only wkjpah-context-help" role="note">
						<button type="button" class="wkjpah-context-help-toggle">更新手順</button>
						<ol><li>設定を書き出して保管します。</li><li>更新ファイルの配布元とVersionを確認します。</li><li>「WJAHの更新を15分間許可する」を押します。</li><li>WordPressのプラグイン画面でWJAHを更新します。</li></ol>
					</div>
					<form method="post" class="wkjpah-action-form" onsubmit="return confirm('次のWJAH更新を15分間許可します。更新元とバックアップを確認しましたか？');">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="allow_update">
						<input type="hidden" name="wkjpah_tab" value="backup">
						<button class="button button-secondary">WJAHの更新を15分間許可する</button>
						<p class="description">許可は次のWJAH更新1回で終了します。更新しなかった場合も15分後に自動で終了します。</p>
					</form>

					<section class="wkjpah-danger-zone" aria-labelledby="wkjpah-maintenance-danger-title">
						<h3 id="wkjpah-maintenance-danger-title"><span aria-hidden="true">⚠</span> 初期化・完全削除</h3>
						<form method="post" class="wkjpah-action-form" onsubmit="return confirm('設定を初期値へ戻します。郵便番号データは保持されます。よろしいですか？');">
							<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
							<input type="hidden" name="wkjpah_action" value="reset_settings">
							<input type="hidden" name="wkjpah_tab" value="backup">
							<button class="button button-secondary">設定を初期化</button>
						</form>
						<p>完全削除では、WJAH設定、郵便番号データ、更新情報、処理中の記録を削除し、プラグインを停止します。プラグインファイル自体はWordPressのプラグイン画面に残ります。</p>
						<form method="post" class="wkjpah-action-form" onsubmit="return confirm('WJAHの保存データを完全削除して停止します。この操作は元に戻せません。よろしいですか？');">
							<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
							<input type="hidden" name="wkjpah_action" value="complete_delete">
							<input type="hidden" name="wkjpah_tab" value="backup">
							<label>確認のため「WJAHのデータを完全削除」と入力してください。<input type="text" name="complete_delete_confirmation" autocomplete="off" required></label>
							<button class="button button-link-delete">保存データを完全削除して停止</button>
						</form>
					</section>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

}

WKSS_Japan_Address_Helper::instance();
