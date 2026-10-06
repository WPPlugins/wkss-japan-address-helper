<?php
/**
 * Plugin Name: WKSS Japan Address Helper
 * Description: Helps WooCommerce stores in Japan fill address fields from Japanese postal codes. Uses a local postal code database for normal address lookup.
 * Version: 1.1.22
 * Author: WKSS
 * Author URI: https://custombox.wakaiss.com/
 * Text Domain: wkss-japan-address-helper
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * Requires Plugins: woocommerce
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-wkjpah-address-core.php';
require_once __DIR__ . '/includes/class-wkjpah-woocommerce-adapter.php';

final class WKSS_Japan_Address_Helper {
	const VERSION = '1.1.22';
	const OPTION_SETTINGS = 'wkjpah_settings';
	const OPTION_DATA_INFO = 'wkjpah_data_info';
	const NONCE_ACTION = 'wkjpah_nonce_action';
	const AJAX_ACTION_LOOKUP = 'wkjpah_lookup_zipcode';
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
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );

		add_action( 'wp_ajax_' . self::AJAX_ACTION_LOOKUP, array( $this, 'ajax_lookup' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION_LOOKUP, array( $this, 'ajax_lookup' ) );

		$this->address_core = new WKJPAH_Address_Core( array( $this, 'lookup_postal_rows' ) );
		$this->woocommerce_adapter = new WKJPAH_WooCommerce_Adapter( $this->address_core, array( __CLASS__, 'get_settings' ) );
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
			town VARCHAR(255) NOT NULL DEFAULT '',
			pref_kana VARCHAR(64) NOT NULL DEFAULT '',
			city_kana VARCHAR(255) NOT NULL DEFAULT '',
			town_kana VARCHAR(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY zip (zip)
		) {$charset_collate};";
		dbDelta( $sql );
	}

	public function plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=wkss-japan-address-helper' ) ) . '">設定</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function admin_menu() {
		add_submenu_page(
			'woocommerce',
			'WKSS Japan Address Helper',
			'WKSS Japan Address Helper',
			'manage_woocommerce',
			'wkss-japan-address-helper',
			array( $this, 'render_admin_page' )
		);
	}

	public function enqueue_admin( $hook ) {
		if ( false === strpos( (string) $hook, 'wkss-japan-address-helper' ) ) {
			return;
		}
		wp_enqueue_style( 'wkjpah-admin', plugin_dir_url( __FILE__ ) . 'assets/css/admin.css', array(), self::VERSION );
		wp_enqueue_script( 'wkjpah-admin', plugin_dir_url( __FILE__ ) . 'assets/js/admin.js', array(), self::VERSION, true );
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
			'checkPrefectureMatch'   => $settings['address_check_prefecture_match'],
			'checkCityMatch'         => $settings['address_check_city_match'],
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
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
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

		if ( 'download_import' === $action ) {
			$force = ! empty( $_POST['force_import'] );
			$result = $this->download_and_import( $force );
			if ( 'skipped' === $result ) {
				$this->redirect_with_notice( 'import_skipped', 'data' );
			}
			$this->redirect_with_notice( $result ? 'import_success' : 'import_failed', 'data' );
		}

		if ( 'upload_import' === $action ) {
			$result = $this->upload_and_import();
			$this->redirect_with_notice( $result ? 'import_success' : 'import_failed', 'data' );
		}

		if ( 'clear_data' === $action ) {
			$this->clear_data();
			$this->redirect_with_notice( 'data_cleared', 'data' );
		}
	}

	private function redirect_with_notice( $notice, $tab = '' ) {
		$args = array(
			'page'                 => 'wkss-japan-address-helper',
			'wkjpah_notice'        => sanitize_key( $notice ),
			'wkjpah_notice_nonce'  => wp_create_nonce( 'wkjpah_notice' ),
		);
		$tab = sanitize_key( (string) $tab );
		if ( in_array( $tab, array( 'basic', 'address-check', 'data', 'spec' ), true ) ) {
			$args['wkjpah_tab'] = $tab;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private function download_and_import( $force = false ) {
		self::create_table();
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();

		$download = $this->download_postal_zip();
		if ( is_wp_error( $download ) ) {
			update_option( 'wkjpah_last_error', $download->get_error_message() );
			return false;
		}

		$tmp = $download['file'];
		$source_url = $download['url'];
		$remote_modified = isset( $download['remote_modified'] ) ? (string) $download['remote_modified'] : '';
		$source_hash = $this->calculate_file_hash( $tmp );

		if ( ! $force && $this->is_current_postal_data( $source_url, $remote_modified, $source_hash ) ) {
			wp_delete_file( $tmp );
			update_option( 'wkjpah_last_error', '' );
			return 'skipped';
		}

		if ( ! $this->looks_like_zip_file( $tmp ) ) {
			$result = $this->import_csv( $tmp, '日本郵便 CSV / ' . ( $remote_modified ? $remote_modified : gmdate( 'Y-m-d H:i:s' ) . ' UTC' ) . ' / ' . esc_url_raw( $source_url ), $source_url, $remote_modified, $source_hash );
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
			return false;
		}

		$csv = $this->find_csv_file( $work_dir );
		if ( ! $csv ) {
			update_option( 'wkjpah_last_error', 'CSVファイルが見つかりませんでした。' );
			return false;
		}

		$result = $this->import_csv( $csv, '日本郵便 CSV / ' . ( $remote_modified ? $remote_modified : gmdate( 'Y-m-d H:i:s' ) . ' UTC' ) . ' / ' . esc_url_raw( $source_url ), $source_url, $remote_modified, $source_hash );
		$this->delete_dir( $work_dir );
		return $result;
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

		return new WP_Error( 'wkjpah_download_failed', '日本郵便CSV ZIPを取得できませんでした。' . ( ! empty( $errors ) ? ' 試行結果: ' . implode( ' / ', $errors ) : '' ) );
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
			update_option( 'wkjpah_last_error', 'CSVファイルがアップロードされていません。' );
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

		return $this->import_csv( $file_path, 'Manual upload: ' . sanitize_file_name( $file_name ) );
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

	private function import_csv( $csv_path, $source, $source_url = '', $remote_modified = '', $source_hash = '' ) {
		global $wpdb;
		self::create_table();
		$table = self::table_name();

		if ( ! is_readable( $csv_path ) ) {
			update_option( 'wkjpah_last_error', 'CSVを開けませんでした。' );
			return false;
		}

		try {
			$csv_file = new SplFileObject( $csv_path, 'rb' );
		} catch ( Exception $e ) {
			update_option( 'wkjpah_last_error', 'CSVを開けませんでした。' );
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated internally from $wpdb->prefix and a fixed suffix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns this table and intentionally replaces its complete dataset during an administrator-initiated import.
		$wpdb->query( "DELETE FROM {$table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$inserted = 0;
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
			$parsed = $this->parse_zip_row( $row );
			if ( ! $parsed ) {
				continue;
			}
			$batch[] = $parsed;
			if ( count( $batch ) >= $batch_size ) {
				$inserted += $this->insert_batch( $batch );
				$batch = array();
			}
		}

		if ( ! empty( $batch ) ) {
			$inserted += $this->insert_batch( $batch );
		}

		update_option( self::OPTION_DATA_INFO, array(
			'updated_at'      => current_time( 'mysql' ),
			'source'          => $source,
			'source_url'      => esc_url_raw( $source_url ),
			'remote_modified' => sanitize_text_field( $remote_modified ),
			'source_hash'     => sanitize_text_field( $source_hash ),
			'rows'            => $inserted,
		) );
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

	private function clean_town( $town ) {
		$town = (string) $town;
		$remove = array( '以下に掲載がない場合', '（その他）' );
		$town = str_replace( $remove, '', $town );
		return trim( $town );
	}

	private function insert_batch( $rows ) {
		global $wpdb;
		$table = self::table_name();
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
			if ( false !== $result ) {
				$inserted++;
			}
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

		$parts = preg_split( '/\s\/\s/', $source, 3 );
		if ( is_array( $parts ) && count( $parts ) >= 3 ) {
			return esc_html( $parts[0] . ' / ' . $parts[1] ) . '<br><span class="wkjpah-source-url">' . esc_html( $parts[2] ) . '</span>';
		}

		return esc_html( $source );
	}

	public function render_admin_page() {
		$settings = self::get_settings();
		$info = get_option( self::OPTION_DATA_INFO, array() );
		$info = wp_parse_args( is_array( $info ) ? $info : array(), array( 'updated_at' => '', 'source' => '', 'rows' => 0 ) );
		$notice = '';
		if ( ! empty( $_GET['wkjpah_notice'] ) && ! empty( $_GET['wkjpah_notice_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['wkjpah_notice_nonce'] ) ), 'wkjpah_notice' ) ) {
			$notice = sanitize_key( wp_unslash( $_GET['wkjpah_notice'] ) );
		}
		$last_error = get_option( 'wkjpah_last_error', '' );
		$active_tab = ! empty( $_GET['wkjpah_tab'] ) ? sanitize_key( wp_unslash( $_GET['wkjpah_tab'] ) ) : 'basic';
		$tabs = array(
			'basic'         => '基本設定',
			'address-check' => '住所不備チェック',
			'data'          => '郵便番号データ',
			'spec'          => '仕様メモ',
			'wkss'          => 'WKSS連携',
		);
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'basic';
		}
		$rows_label = ! empty( $info['rows'] ) ? number_format_i18n( intval( $info['rows'] ) ) . '件' : '未取り込み';
		$check_mode_labels = array(
			'off'     => 'OFF',
			'warning' => '警告モード',
			'block'   => '停止モード',
		);
		$check_mode_label = isset( $check_mode_labels[ $settings['address_check_mode'] ] ) ? $check_mode_labels[ $settings['address_check_mode'] ] : '警告モード';
		?>
		<div class="wrap wkjpah-wrap wkjpah-detail-on">
			<section class="wkjpah-hero" aria-label="WKSS Japan Address Helper overview">
				<div class="wkjpah-hero-main">
					<p class="wkjpah-suite-label">WKSS PLUGIN SUITE</p>
					<div class="wkjpah-title-row">
						<img class="wkjpah-suite-icon" src="<?php echo esc_url( plugins_url( 'assets/images/wkss-wjah-icon-128x128.png', __FILE__ ) ); ?>" alt="" width="48" height="48" aria-hidden="true">
						<div><h1>WKSS Japan Address Helper</h1><p class="wkjpah-role">日本向け住所入力・郵便番号補完・住所整合性チェック</p></div>
						<span class="wkjpah-version-badge">v<?php echo esc_html( self::VERSION ); ?></span>
					</div>
					<p class="wkjpah-lead wkjpah-detail-only">WooCommerceの日本向け住所入力を補助します。<br>郵便番号補完と住所不備チェックを、外部APIに依存しないローカルDB中心の設計で扱います。</p>
				</div>
				<div class="wkjpah-hero-cards">
					<div class="wkjpah-status-card is-ok"><span>運用状態</span><strong><span aria-hidden="true">●</span> ローカルDB補完</strong><small class="wkjpah-detail-only">お客様が住所を入力するときは外部APIへ問い合わせず、このサイト内の郵便番号DBを使います。</small><small class="wkjpah-compact-only">通常補完は外部通信なし</small></div>
					<div class="wkjpah-status-card <?php echo 'off' === $settings['address_check_mode'] ? 'is-muted' : ( 'block' === $settings['address_check_mode'] ? 'is-warning' : 'is-caution' ); ?>"><span>住所確認</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $check_mode_label ); ?></strong><small class="wkjpah-detail-only">郵便番号との不一致や番地不足の可能性を注文時に確認します。</small><small class="wkjpah-compact-only">対象：<?php echo esc_html( $settings['address_check_target'] ); ?></small></div>
					<div class="wkjpah-status-card <?php echo ! empty( $info['rows'] ) ? 'is-ok' : 'is-caution'; ?>"><span>郵便番号DB</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $rows_label ); ?></strong><small class="wkjpah-detail-only">ローカルDBの登録状態です。未取り込みの場合は住所補完を利用できません。</small><small class="wkjpah-compact-only">更新：<?php echo esc_html( $info['updated_at'] ? $info['updated_at'] : '未実施' ); ?></small></div>
					<div class="wkjpah-status-card wkjpah-display-card">
						<div class="wkjpah-toggle-row">
							<span>説明表示</span>
							<label class="wkjpah-switch" for="wkjpah-detail-toggle"><input type="checkbox" id="wkjpah-detail-toggle" checked><span class="wkjpah-switch-slider"></span></label>
						</div>
						<strong class="wkjpah-detail-label">詳細表示</strong>
						<small class="wkjpah-detail-only">ONでは初心者向けの補足説明を表示します。OFFでは設定名と現在値を中心にした簡易表示になります。</small>
					</div>
				</div>
			</section>

			<?php if ( $notice ) : ?>
				<div class="notice <?php echo in_array( $notice, array( 'import_failed' ), true ) ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p>
				<?php
				$messages = array(
					'settings_saved' => '設定を保存しました。',
					'import_success'  => '郵便番号データを取り込みました。',
					'import_skipped'  => '郵便番号データはすでに最新のため、再取り込みをスキップしました。',
					'import_failed'   => '郵便番号データの取り込みに失敗しました。' . ( $last_error ? ' エラー: ' . $last_error : '' ),
					'data_cleared'    => '郵便番号データを削除しました。',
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
					<?php if ( 'data' === $active_tab ) : ?>ローカル郵便番号DBの状態確認と更新を行います。<?php endif; ?>
					<?php if ( 'spec' === $active_tab ) : ?>WJAHの担当範囲と安全方針を確認します。<?php endif; ?>
					<?php if ( 'wkss' === $active_tab ) : ?>関連するWKSSプラグインの役割を確認します。<?php endif; ?>
				</div>
			</div>
			<nav class="wkjpah-tabs" aria-label="WKSS Japan Address Helper settings tabs">
				<?php foreach ( $tabs as $tab_key => $tab_label ) : ?>
					<a class="wkjpah-tab <?php echo $active_tab === $tab_key ? 'is-active' : ''; ?>" <?php echo $active_tab === $tab_key ? 'aria-current="page"' : ''; ?> href="<?php echo esc_url( add_query_arg( array( 'page' => 'wkss-japan-address-helper', 'wkjpah_tab' => $tab_key ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $tab_label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="wkjpah-summary-strip">
				<div class="<?php echo 'yes' === $settings['enabled'] ? 'is-ok' : 'is-muted'; ?>"><span>住所補完</span><strong><span aria-hidden="true">●</span> <?php echo 'yes' === $settings['enabled'] ? '有効' : '無効'; ?></strong></div>
				<div class="<?php echo 'off' === $settings['address_check_mode'] ? 'is-muted' : ( 'block' === $settings['address_check_mode'] ? 'is-warning' : 'is-caution' ); ?>"><span>住所不備チェック</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $check_mode_label ); ?></strong></div>
				<div class="<?php echo ! empty( $info['rows'] ) ? 'is-ok' : 'is-caution'; ?>"><span>郵便番号DB</span><strong><span aria-hidden="true">●</span> <?php echo esc_html( $rows_label ); ?></strong></div>
			</div>

			<?php if ( 'basic' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>基本設定</h2>
					<p class="description wkjpah-detail-only">住所補完をどの画面で利用するかを設定します。<br>まず「住所補完を有効にする」をONにすると、下で選んだ画面に郵便番号補完が反映されます。OFFの場合、このプラグインの住所補完は動作しません。通常の住所補完では外部通信を行いません。</p>
					<form method="post">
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

						<div class="wkjpah-field-grid">
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_checkout" <?php checked( $settings['enable_checkout'], 'yes' ); ?>> <span>チェックアウトで使用する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_cart" <?php checked( $settings['enable_cart'], 'yes' ); ?>> <span>カートで使用する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="enable_account" <?php checked( $settings['enable_account'], 'yes' ); ?>> <span>マイアカウント住所編集で使用する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="auto_fill_addr1" <?php checked( $settings['auto_fill_addr1'], 'yes' ); ?>> <span>町域まで住所1へ自動入力する</span></label>
							<label class="wkjpah-toggle"><input type="checkbox" name="debug" <?php checked( $settings['debug'], 'yes' ); ?>> <span>ブラウザコンソールに簡易ログを出す</span></label>
						</div>
						<label class="wkjpah-field">上書きルール
							<select name="overwrite">
								<option value="empty_only" <?php selected( $settings['overwrite'], 'empty_only' ); ?>>空欄のみ補完する</option>
								<option value="always" <?php selected( $settings['overwrite'], 'always' ); ?>>常に上書きする</option>
							</select>
						</label>
						<p class="wkjpah-form-actions"><button class="button button-primary">基本設定を保存</button><span class="wkjpah-save-state" role="status" aria-live="polite"></span></p>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( 'address-check' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>住所不備チェック</h2>
					<p class="description wkjpah-detail-only">チェックアウト時に、郵便番号と都道府県・市区町村の不一致や、番地以降が未入力の可能性がある住所を警告または停止します。<br>日本住所には例外があるため、最初は警告モードでの検証をおすすめします。<br>住所を勝手に補正・保存する機能ではありません。お客様へ確認を促すための安全補助です。</p>
					<form method="post">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="save_settings">
						<input type="hidden" name="wkjpah_tab" value="address-check">
						<?php if ( 'yes' === $settings['enabled'] ) : ?><input type="hidden" name="enabled" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_checkout'] ) : ?><input type="hidden" name="enable_checkout" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_cart'] ) : ?><input type="hidden" name="enable_cart" value="1"><?php endif; ?>
						<?php if ( 'yes' === $settings['enable_account'] ) : ?><input type="hidden" name="enable_account" value="1"><?php endif; ?>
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

						<label class="wkjpah-field">チェックモード
							<select name="address_check_mode">
								<option value="warning" <?php selected( $settings['address_check_mode'], 'warning' ); ?>>警告モード（注文は続行可能）</option>
								<option value="block" <?php selected( $settings['address_check_mode'], 'block' ); ?>>停止モード（注文を止める）</option>
							</select>
						</label>
						<label class="wkjpah-field">チェック対象
							<select name="address_check_target">
								<option value="both" <?php selected( $settings['address_check_target'], 'both' ); ?>>請求先と配送先</option>
								<option value="shipping" <?php selected( $settings['address_check_target'], 'shipping' ); ?>>配送先のみ</option>
								<option value="billing" <?php selected( $settings['address_check_target'], 'billing' ); ?>>請求先のみ</option>
							</select>
						</label>
						<label class="wkjpah-field">住所1の最小文字数
							<input type="number" min="0" max="20" name="address_check_min_length" value="<?php echo esc_attr( absint( $settings['address_check_min_length'] ) ); ?>">
							<span class="description wkjpah-detail-only">住所1が短すぎる場合に確認します。0の場合は文字数では判定しません。迷う場合は初期値の4文字のままで検証してください。</span>
						</label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_require_number" <?php checked( $settings['address_check_require_number'], 'yes' ); ?>> <span>数字・丁目・番地・番・号・ハイフンなどの番地らしき表記を確認する</span><small class="wkjpah-detail-only">例：「1-2-3」「三丁目」「5番地」などがない場合に、番地不足の可能性として確認します。</small></label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_postal_town" <?php checked( $settings['address_check_postal_town'], 'yes' ); ?>> <span>郵便番号DBの町域名と住所1が一致する場合に警告する</span><small class="wkjpah-detail-only">例：郵便番号で「中央町」まで入っただけで、番地が続いていない可能性を確認します。</small></label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_prefecture_match" <?php checked( $settings['address_check_prefecture_match'], 'yes' ); ?>> <span>郵便番号と都道府県の一致を確認する</span><small class="wkjpah-detail-only">例：871-0006 に対して「東京都」が入力されている場合は不一致として検出します。郵便番号DBの都道府県と注文住所をサーバー側で照合します。</small></label>
						<label class="wkjpah-toggle"><input type="checkbox" name="address_check_city_match" <?php checked( $settings['address_check_city_match'], 'yes' ); ?>> <span>郵便番号と市区町村の一致を確認する</span><small class="wkjpah-detail-only">郵便番号DBの市区町村と注文住所をサーバー側で照合します。表記が一致しない場合は警告または停止します。</small></label>
						<label class="wkjpah-field">警告メッセージ
							<textarea name="address_check_warning_message" rows="3"><?php echo esc_textarea( $settings['address_check_warning_message'] ); ?></textarea>
						</label>
						<label class="wkjpah-field">停止メッセージ
							<textarea name="address_check_block_message" rows="3"><?php echo esc_textarea( $settings['address_check_block_message'] ); ?></textarea>
						</label>
						<p class="wkjpah-form-actions"><button class="button button-primary">住所不備チェック設定を保存</button><span class="wkjpah-save-state" role="status" aria-live="polite"></span></p>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( 'data' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>郵便番号データ</h2>
					<p class="description wkjpah-detail-only">通常の住所補完時は外部通信しません。<br>管理者が更新を実行した場合だけ、日本郵便のCSVを確認します。</p>
					<table class="widefat striped wkjpah-data-table">
						<tbody>
						<tr><th>登録件数</th><td><?php echo esc_html( number_format_i18n( intval( $info['rows'] ) ) ); ?> 件</td></tr>
						<tr><th>更新日時</th><td><?php echo esc_html( $info['updated_at'] ? $info['updated_at'] : '未取り込み' ); ?></td></tr>
						<tr><th>ソース</th><td><?php echo wp_kses_post( $this->format_source_for_display( $info['source'] ) ); ?></td></tr>
						</tbody>
					</table>
					<form method="post" class="wkjpah-action-form wkjpah-download-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="download_import">
						<input type="hidden" name="wkjpah_tab" value="data">
						<button class="button button-primary">日本郵便CSVを確認して必要時のみ更新</button>
						<button class="button" name="force_import" value="1">強制再取り込み</button>
						<p class="description wkjpah-detail-only">同じデータの場合は再取り込みをスキップします。</p>
					</form>
					<form method="post" enctype="multipart/form-data" class="wkjpah-action-form">
						<?php wp_nonce_field( 'wkjpah_admin_action' ); ?>
						<input type="hidden" name="wkjpah_action" value="upload_import">
						<input type="hidden" name="wkjpah_tab" value="data">
						<input type="file" name="zipcode_csv" accept=".csv">
						<button class="button">CSVを手動取り込み</button>
						<p class="description wkjpah-detail-only">サーバーから日本郵便へ接続できない場合用です。UTF-8形式CSVまたは旧KEN_ALL.CSVに対応します。</p>
					</form>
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

			<?php if ( 'wkss' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide wkjpah-integration-page">
					<h2>WKSS連携</h2>
					<p>WJAHは単体で利用できます。次のプラグインを導入すると、住所入力後の業務をそれぞれの専門機能で補助できます。</p>
					<div class="wkjpah-integration-grid">
						<article><span>WST</span><h3>WKSS Shipping Tool</h3><p>配送設定と発送実務を支援します。WJAHが補助した住所を発送前の安全確認に活用できます。</p><strong>任意連携</strong></article>
						<article><span>WEM</span><h3>WKSS Email Manager</h3><p>WooCommerceメールの編集・テスト送信・ログを管理します。住所補完とは独立して動作します。</p><strong>任意連携</strong></article>
						<article><span>WAT</span><h3>WKSS Admin Tool</h3><p>WordPressとWKSS環境の診断、ログ確認、サポート情報の収集を支援します。</p><strong>任意連携</strong></article>
					</div>
					<p class="wkjpah-integration-note"><strong>連携方針：</strong>他のWKSSプラグインが未導入または停止中でも、WJAHの既存機能と設定値は変わりません。</p>
				</div>
			<?php endif; ?>

			<?php if ( 'spec' === $active_tab ) : ?>
				<div class="wkjpah-card wkjpah-wide">
					<h2>仕様メモ</h2>
					<ul>
						<li>外部AjaxZip3は使用しません。</li>
						<li>郵便番号7桁入力後、都道府県・市区町村・住所1を補完します。</li>
						<li>WooCommerce通常チェックアウト、Blocks Checkout/Cart、マイアカウント住所編集を想定しています。</li>
						<li>郵便番号DBが未取り込みの場合、補完は実行されません。まず「郵便番号データ」タブで更新してください。</li>
						<li>住所不備チェックは完全な住所判定ではありません。発送できない住所を減らすための補助機能です。</li>
					</ul>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

}

WKSS_Japan_Address_Helper::instance();
