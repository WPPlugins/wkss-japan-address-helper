<?php
/**
 * WooCommerce adapter for WKSS Japan Address Helper.
 *
 * @package WKSS_Japan_Address_Helper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WKJPAH_WooCommerce_Adapter {
	/** @var WKJPAH_Address_Core */
	private $core;

	/** @var callable */
	private $settings_callback;

	/**
	 * @param WKJPAH_Address_Core $core Core analyzer.
	 * @param callable            $settings_callback Settings callback.
	 */
	public function __construct( $core, $settings_callback ) {
		$this->core              = $core;
		$this->settings_callback = $settings_callback;

		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api_checkout' ), 90, 2 );
	}

	/**
	 * Classic checkout server-side validation.
	 *
	 * @param array    $data Checkout data.
	 * @param WP_Error $errors Validation errors.
	 * @return void
	 */
	public function validate_classic_checkout( $data, $errors ) {
		$settings = $this->get_settings();
		$mode     = $this->get_mode( $settings );
		if ( '' === $mode ) {
			return;
		}

		$data     = is_array( $data ) ? $data : array();
		$targets  = $this->get_classic_targets( $settings, $data );
		$messages = array();

		foreach ( $targets as $target ) {
			$analysis = $this->core->analyze( $this->classic_address( $target, $data ), $this->core_rules( $settings ) );
			if ( empty( $analysis['problem'] ) ) {
				continue;
			}
			$message = $this->format_message( $target, $analysis, $settings, $mode );
			if ( '' !== $message ) {
				$messages[] = $message;
			}
		}

		$this->emit_classic_messages( $messages, $errors, $mode );
	}

	/**
	 * Checkout Block / Store API server-side validation.
	 * WooCommerce documents this hook as suitable for address validation and
	 * supports throwing an Exception to stop checkout.
	 *
	 * @param WC_Order        $order Order object.
	 * @param WP_REST_Request $request Store API request.
	 * @return void
	 * @throws Exception When blocking mode detects an invalid address.
	 */
	public function validate_store_api_checkout( $order, $request ) {
		unset( $request ); // Address values are already applied to the order at this hook.

		$settings = $this->get_settings();
		$mode     = $this->get_mode( $settings );
		if ( '' === $mode || ! is_object( $order ) || ! method_exists( $order, 'get_address' ) ) {
			return;
		}

		$targets  = $this->get_order_targets( $settings, $order );
		$messages = array();
		foreach ( $targets as $target ) {
			$analysis = $this->core->analyze( $this->order_address( $target, $order ), $this->core_rules( $settings ) );
			if ( empty( $analysis['problem'] ) ) {
				continue;
			}
			$message = $this->format_message( $target, $analysis, $settings, $mode );
			if ( '' !== $message ) {
				$messages[] = $message;
			}
		}

		$messages = array_values( array_unique( array_filter( $messages ) ) );
		if ( empty( $messages ) ) {
			return;
		}

		if ( 'block' === $mode ) {
			throw new Exception( esc_html( implode( ' ', $messages ) ) );
		}

		// Store API does not reliably render non-error wc_add_notice() messages in
		// Checkout Blocks. Non-blocking warnings are therefore handled by the
		// Woo adapter's scoped frontend UI, while blocking mode remains enforced here.
	}

	/**
	 * @return array
	 */
	private function get_settings() {
		$settings = is_callable( $this->settings_callback ) ? call_user_func( $this->settings_callback ) : array();
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * @param array $settings Settings.
	 * @return string Empty when validation should not run.
	 */
	private function get_mode( $settings ) {
		if ( 'yes' !== ( isset( $settings['enabled'] ) ? $settings['enabled'] : 'yes' ) || 'yes' !== ( isset( $settings['enable_checkout'] ) ? $settings['enable_checkout'] : 'yes' ) ) {
			return '';
		}
		$mode = isset( $settings['address_check_mode'] ) ? (string) $settings['address_check_mode'] : 'warning';
		return in_array( $mode, array( 'warning', 'block' ), true ) ? $mode : '';
	}

	/**
	 * @param array $settings Settings.
	 * @return array
	 */
	private function core_rules( $settings ) {
		return array(
			'check_prefecture_match' => 'yes' === ( isset( $settings['address_check_prefecture_match'] ) ? $settings['address_check_prefecture_match'] : 'yes' ),
			'check_city_match'       => 'yes' === ( isset( $settings['address_check_city_match'] ) ? $settings['address_check_city_match'] : 'yes' ),
			'min_length'             => isset( $settings['address_check_min_length'] ) ? absint( $settings['address_check_min_length'] ) : 4,
			'require_house_number'   => 'yes' === ( isset( $settings['address_check_require_number'] ) ? $settings['address_check_require_number'] : 'yes' ),
			'check_postal_town_only' => 'yes' === ( isset( $settings['address_check_postal_town'] ) ? $settings['address_check_postal_town'] : 'yes' ),
		);
	}

	/**
	 * @param array $settings Settings.
	 * @param array $data Checkout data.
	 * @return array
	 */
	private function get_classic_targets( $settings, $data ) {
		$target            = isset( $settings['address_check_target'] ) ? (string) $settings['address_check_target'] : 'both';
		$targets           = array();
		$ship_to_different = ! empty( $data['ship_to_different_address'] );

		if ( 'billing' === $target || 'both' === $target ) {
			$targets[] = 'billing';
		}
		if ( ( 'shipping' === $target || 'both' === $target ) && $ship_to_different ) {
			$targets[] = 'shipping';
		}
		if ( 'shipping' === $target && ! $ship_to_different ) {
			$targets[] = 'billing';
		}
		return array_values( array_unique( $targets ) );
	}

	/**
	 * @param string $target billing|shipping.
	 * @param array  $data Checkout data.
	 * @return array
	 */
	private function classic_address( $target, $data ) {
		$prefix = 'shipping' === $target ? 'shipping' : 'billing';
		return array(
			'country'   => isset( $data[ $prefix . '_country' ] ) ? sanitize_text_field( (string) $data[ $prefix . '_country' ] ) : '',
			'postcode'  => isset( $data[ $prefix . '_postcode' ] ) ? sanitize_text_field( (string) $data[ $prefix . '_postcode' ] ) : '',
			'state'     => isset( $data[ $prefix . '_state' ] ) ? sanitize_text_field( (string) $data[ $prefix . '_state' ] ) : '',
			'city'      => isset( $data[ $prefix . '_city' ] ) ? sanitize_text_field( (string) $data[ $prefix . '_city' ] ) : '',
			'address_1' => isset( $data[ $prefix . '_address_1' ] ) ? sanitize_text_field( (string) $data[ $prefix . '_address_1' ] ) : '',
		);
	}

	/**
	 * @param array    $settings Settings.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function get_order_targets( $settings, $order ) {
		$target   = isset( $settings['address_check_target'] ) ? (string) $settings['address_check_target'] : 'both';
		$billing  = $this->order_address( 'billing', $order );
		$shipping = $this->order_address( 'shipping', $order );
		$has_ship = $this->address_has_meaningful_values( $shipping );
		$targets  = array();

		if ( 'billing' === $target || 'both' === $target ) {
			$targets[] = 'billing';
		}
		if ( 'shipping' === $target ) {
			$targets[] = $has_ship ? 'shipping' : 'billing';
		} elseif ( 'both' === $target && $has_ship && $this->address_signature( $shipping ) !== $this->address_signature( $billing ) ) {
			$targets[] = 'shipping';
		}
		return array_values( array_unique( $targets ) );
	}

	/**
	 * @param string   $target billing|shipping.
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function order_address( $target, $order ) {
		$raw = $order->get_address( 'shipping' === $target ? 'shipping' : 'billing' );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'country'   => isset( $raw['country'] ) ? sanitize_text_field( (string) $raw['country'] ) : '',
			'postcode'  => isset( $raw['postcode'] ) ? sanitize_text_field( (string) $raw['postcode'] ) : '',
			'state'     => isset( $raw['state'] ) ? sanitize_text_field( (string) $raw['state'] ) : '',
			'city'      => isset( $raw['city'] ) ? sanitize_text_field( (string) $raw['city'] ) : '',
			'address_1' => isset( $raw['address_1'] ) ? sanitize_text_field( (string) $raw['address_1'] ) : '',
		);
	}

	/**
	 * @param array $address Address.
	 * @return bool
	 */
	private function address_has_meaningful_values( $address ) {
		foreach ( array( 'postcode', 'state', 'city', 'address_1' ) as $key ) {
			if ( ! empty( $address[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array $address Address.
	 * @return string
	 */
	private function address_signature( $address ) {
		$country = isset( $address['country'] ) ? strtoupper( trim( (string) $address['country'] ) ) : '';
		$postcode = $this->core->normalize_postcode( isset( $address['postcode'] ) ? $address['postcode'] : '' );
		$state = $this->core->prefecture_code( isset( $address['state'] ) ? $address['state'] : '' );
		$city = $this->core->normalize_address_text( isset( $address['city'] ) ? $address['city'] : '' );
		$address_1 = $this->core->normalize_address_text( isset( $address['address_1'] ) ? $address['address_1'] : '' );
		return implode( '|', array( $country, $postcode, $state, $city, $address_1 ) );
	}

	/**
	 * @param array    $messages Messages.
	 * @param WP_Error $errors Errors object.
	 * @param string   $mode warning|block.
	 * @return void
	 */
	private function emit_classic_messages( $messages, $errors, $mode ) {
		$messages = array_values( array_unique( array_filter( $messages ) ) );
		foreach ( $messages as $index => $message ) {
			if ( 'block' === $mode ) {
				if ( is_object( $errors ) && method_exists( $errors, 'add' ) ) {
					$errors->add( 'wkjpah_address_check_' . $index, $message );
				}
			} elseif ( function_exists( 'wc_add_notice' ) ) {
				$this->add_wc_notice_once( $message, 'notice' );
			}
		}
	}

	/**
	 * @param string $target Target.
	 * @param array  $analysis Core result.
	 * @param array  $settings Settings.
	 * @param string $mode Mode.
	 * @return string
	 */
	private function format_message( $target, $analysis, $settings, $mode ) {
		$label  = 'shipping' === $target ? '配送先住所' : '請求先住所';
		$reason = isset( $analysis['reason'] ) ? (string) $analysis['reason'] : '';

		if ( 'prefecture_mismatch' === $reason ) {
			$expected = $this->format_expected( isset( $analysis['expected_prefectures'] ) ? $analysis['expected_prefectures'] : array() );
			return $label . '：郵便番号と都道府県が一致しません。郵便番号 ' . $this->format_postcode( isset( $analysis['postcode'] ) ? $analysis['postcode'] : '' ) . ( '' !== $expected ? ' は「' . $expected . '」です。' : 'をご確認ください。' ) . '都道府県を確認してください。';
		}

		if ( 'city_mismatch' === $reason ) {
			$expected = $this->format_expected( isset( $analysis['expected_cities'] ) ? $analysis['expected_cities'] : array() );
			return $label . '：郵便番号と市区町村が一致しません。郵便番号 ' . $this->format_postcode( isset( $analysis['postcode'] ) ? $analysis['postcode'] : '' ) . ( '' !== $expected ? ' は「' . $expected . '」です。' : 'をご確認ください。' ) . '市区町村を確認してください。';
		}

		$defaults = array(
			'address_check_warning_message' => '番地以降が未入力の可能性があります。発送先住所に番地、建物名、部屋番号などがある場合は入力してください。',
			'address_check_block_message'   => '番地以降が未入力の可能性があります。番地、建物名、部屋番号などをご確認ください。',
		);
		$key     = 'block' === $mode ? 'address_check_block_message' : 'address_check_warning_message';
		$message = isset( $settings[ $key ] ) ? trim( (string) $settings[ $key ] ) : $defaults[ $key ];
		if ( '' === $message ) {
			$message = $defaults[ $key ];
		}
		return $label . '：' . $message;
	}

	/**
	 * @param array $values Values.
	 * @return string
	 */
	private function format_expected( $values ) {
		$values = is_array( $values ) ? array_values( array_unique( array_filter( array_map( 'strval', $values ) ) ) ) : array();
		if ( count( $values ) > 3 ) {
			$values = array_slice( $values, 0, 3 );
		}
		return implode( ' / ', $values );
	}

	/**
	 * @param string $postcode Seven digit postcode.
	 * @return string
	 */
	private function format_postcode( $postcode ) {
		$postcode = preg_replace( '/[^0-9]/', '', (string) $postcode );
		if ( 7 === strlen( $postcode ) ) {
			return substr( $postcode, 0, 3 ) . '-' . substr( $postcode, 3 );
		}
		return $postcode;
	}

	/**
	 * @param string $message Notice message.
	 * @param string $type Notice type.
	 * @return void
	 */
	private function add_wc_notice_once( $message, $type ) {
		if ( function_exists( 'wc_has_notice' ) && wc_has_notice( $message, $type ) ) {
			return;
		}
		wc_add_notice( $message, $type );
	}
}
