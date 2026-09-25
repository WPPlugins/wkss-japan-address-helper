<?php
/**
 * Address analysis core for WKSS Japan Address Helper.
 *
 * This layer intentionally has no WooCommerce dependency. Adapters provide
 * normalized address values and a postal-code lookup callback.
 *
 * @package WKSS_Japan_Address_Helper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WKJPAH_Address_Core {
	/**
	 * @var callable
	 */
	private $postal_lookup;

	/**
	 * Canonical Japanese prefecture names by JIS-style two digit code.
	 *
	 * @var array<string,string>
	 */
	private static $prefectures = array(
		'01' => '北海道', '02' => '青森県', '03' => '岩手県', '04' => '宮城県', '05' => '秋田県', '06' => '山形県', '07' => '福島県',
		'08' => '茨城県', '09' => '栃木県', '10' => '群馬県', '11' => '埼玉県', '12' => '千葉県', '13' => '東京都', '14' => '神奈川県',
		'15' => '新潟県', '16' => '富山県', '17' => '石川県', '18' => '福井県', '19' => '山梨県', '20' => '長野県', '21' => '岐阜県',
		'22' => '静岡県', '23' => '愛知県', '24' => '三重県', '25' => '滋賀県', '26' => '京都府', '27' => '大阪府', '28' => '兵庫県',
		'29' => '奈良県', '30' => '和歌山県', '31' => '鳥取県', '32' => '島根県', '33' => '岡山県', '34' => '広島県', '35' => '山口県',
		'36' => '徳島県', '37' => '香川県', '38' => '愛媛県', '39' => '高知県', '40' => '福岡県', '41' => '佐賀県', '42' => '長崎県',
		'43' => '熊本県', '44' => '大分県', '45' => '宮崎県', '46' => '鹿児島県', '47' => '沖縄県',
	);

	/**
	 * English names used by WooCommerce and other integrations.
	 *
	 * @var array<string,string>
	 */
	private static $prefectures_en = array(
		'01' => 'Hokkaido', '02' => 'Aomori', '03' => 'Iwate', '04' => 'Miyagi', '05' => 'Akita', '06' => 'Yamagata', '07' => 'Fukushima',
		'08' => 'Ibaraki', '09' => 'Tochigi', '10' => 'Gunma', '11' => 'Saitama', '12' => 'Chiba', '13' => 'Tokyo', '14' => 'Kanagawa',
		'15' => 'Niigata', '16' => 'Toyama', '17' => 'Ishikawa', '18' => 'Fukui', '19' => 'Yamanashi', '20' => 'Nagano', '21' => 'Gifu',
		'22' => 'Shizuoka', '23' => 'Aichi', '24' => 'Mie', '25' => 'Shiga', '26' => 'Kyoto', '27' => 'Osaka', '28' => 'Hyogo',
		'29' => 'Nara', '30' => 'Wakayama', '31' => 'Tottori', '32' => 'Shimane', '33' => 'Okayama', '34' => 'Hiroshima', '35' => 'Yamaguchi',
		'36' => 'Tokushima', '37' => 'Kagawa', '38' => 'Ehime', '39' => 'Kochi', '40' => 'Fukuoka', '41' => 'Saga', '42' => 'Nagasaki',
		'43' => 'Kumamoto', '44' => 'Oita', '45' => 'Miyazaki', '46' => 'Kagoshima', '47' => 'Okinawa',
	);

	/**
	 * @param callable $postal_lookup Callback receiving a seven-digit postcode and returning DB rows.
	 */
	public function __construct( $postal_lookup ) {
		$this->postal_lookup = $postal_lookup;
	}

	/**
	 * Analyze a Japanese address and return adapter-neutral results.
	 *
	 * @param array $address Normalized adapter input.
	 * @param array $rules   Validation switches.
	 * @return array
	 */
	public function analyze( $address, $rules = array() ) {
		$address = is_array( $address ) ? $address : array();
		$rules   = is_array( $rules ) ? $rules : array();

		$country   = strtoupper( trim( (string) ( isset( $address['country'] ) ? $address['country'] : '' ) ) );
		$postcode  = $this->normalize_postcode( isset( $address['postcode'] ) ? $address['postcode'] : '' );
		$state     = trim( (string) ( isset( $address['state'] ) ? $address['state'] : '' ) );
		$city      = trim( (string) ( isset( $address['city'] ) ? $address['city'] : '' ) );
		$address_1 = trim( (string) ( isset( $address['address_1'] ) ? $address['address_1'] : '' ) );

		$result = array(
			'problem'              => false,
			'reason'               => '',
			'issues'               => array(),
			'postcode'             => $postcode,
			'postcode_found'       => false,
			'expected_prefectures' => array(),
			'expected_cities'      => array(),
			'expected_towns'       => array(),
			'prefecture_match'     => null,
			'city_match'           => null,
			'town_match'           => null,
		);

		// Non-Japanese addresses are outside WJAH's validation scope.
		if ( '' !== $country && 'JP' !== $country ) {
			return $result;
		}

		$rows = array();
		if ( 7 === strlen( $postcode ) && is_callable( $this->postal_lookup ) ) {
			$rows = call_user_func( $this->postal_lookup, $postcode );
			$rows = is_array( $rows ) ? $rows : array();
		}

		if ( ! empty( $rows ) ) {
			$result['postcode_found']       = true;
			$result['expected_prefectures'] = $this->unique_column( $rows, 'pref' );
			$result['expected_cities']      = $this->unique_column( $rows, 'city' );
			$result['expected_towns']       = $this->unique_column( $rows, 'town' );

			if ( ! empty( $rules['check_prefecture_match'] ) && '' !== $state ) {
				$result['prefecture_match'] = $this->prefecture_matches( $state, $result['expected_prefectures'] );
				if ( false === $result['prefecture_match'] ) {
					$result['issues'][] = array( 'reason' => 'prefecture_mismatch' );
				}
			}

			if ( ! empty( $rules['check_city_match'] ) && '' !== $city ) {
				$result['city_match'] = $this->text_matches_any( $city, $result['expected_cities'] );
				if ( false === $result['city_match'] ) {
					$result['issues'][] = array( 'reason' => 'city_mismatch' );
				}
			}

			if ( '' !== $address_1 && ! empty( $result['expected_towns'] ) ) {
				$result['town_match'] = $this->address_contains_expected_town( $address_1, $result['expected_towns'] );
			}
		}

		$address_normalized = $this->normalize_address_text( $address_1 );
		if ( '' === $address_normalized ) {
			$result['issues'][] = array( 'reason' => 'empty_address_1' );
		} else {
			$min_length = isset( $rules['min_length'] ) ? max( 0, (int) $rules['min_length'] ) : 4;
			if ( $min_length > 0 && $this->text_length( $address_normalized ) < $min_length ) {
				$result['issues'][] = array( 'reason' => 'too_short' );
			}

			if ( ! empty( $rules['check_postal_town_only'] ) && ! empty( $result['expected_towns'] ) && $this->text_equals_any( $address_normalized, $result['expected_towns'] ) ) {
				$result['issues'][] = array( 'reason' => 'same_as_postal_town' );
			}

			if ( ! empty( $rules['require_house_number'] ) && ! $this->address_has_house_number_like_text( $address_normalized ) ) {
				$result['issues'][] = array( 'reason' => 'no_house_number_like_text' );
			}
		}

		if ( ! empty( $result['issues'] ) ) {
			$result['problem'] = true;
			$result['reason']  = (string) $result['issues'][0]['reason'];
		}

		return $result;
	}

	/**
	 * @param mixed $postcode Postcode.
	 * @return string
	 */
	public function normalize_postcode( $postcode ) {
		return preg_replace( '/[^0-9]/', '', (string) $postcode );
	}

	/**
	 * @param mixed $text Address text.
	 * @return string
	 */
	public function normalize_address_text( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_convert_kana' ) ) {
			$text = mb_convert_kana( $text, 'asKV', 'UTF-8' );
		}
		$text = str_replace( array( '－', 'ー', '―', '‐', '−' ), '-', $text );
		$text = preg_replace( '/\s+/u', '', $text );
		return trim( (string) $text );
	}

	/**
	 * Resolve a prefecture value to a two-digit canonical code when possible.
	 * Accepts Japanese names, English names, numeric codes and JP-prefixed codes.
	 *
	 * @param mixed $value Prefecture value.
	 * @return string
	 */
	public function prefecture_code( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		if ( preg_match( '/^(?:JP)?0?([1-9]|[1-3][0-9]|4[0-7])$/i', $value, $match ) ) {
			return str_pad( (string) (int) $match[1], 2, '0', STR_PAD_LEFT );
		}

		$normalized = $this->normalize_address_text( $value );
		foreach ( self::$prefectures as $code => $name ) {
			if ( $normalized === $this->normalize_address_text( $name ) ) {
				return str_pad( (string) $code, 2, '0', STR_PAD_LEFT );
			}
		}

		foreach ( self::$prefectures_en as $code => $name ) {
			if ( 0 === strcasecmp( $value, $name ) ) {
				return str_pad( (string) $code, 2, '0', STR_PAD_LEFT );
			}
		}

		return '';
	}

	/**
	 * @param string $state Prefecture input.
	 * @param array  $expected Expected DB prefectures.
	 * @return bool
	 */
	private function prefecture_matches( $state, $expected ) {
		$input_code = $this->prefecture_code( $state );
		if ( '' !== $input_code ) {
			foreach ( $expected as $pref ) {
				if ( $input_code === $this->prefecture_code( $pref ) ) {
					return true;
				}
			}
			return false;
		}

		return $this->text_matches_any( $state, $expected );
	}

	/**
	 * @param string $value Value.
	 * @param array  $expected Expected values.
	 * @return bool
	 */
	private function text_matches_any( $value, $expected ) {
		$needle = $this->normalize_address_text( $value );
		foreach ( $expected as $candidate ) {
			if ( $needle === $this->normalize_address_text( $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $normalized_value Already-normalized value.
	 * @param array  $expected Expected values.
	 * @return bool
	 */
	private function text_equals_any( $normalized_value, $expected ) {
		foreach ( $expected as $candidate ) {
			if ( $normalized_value === $this->normalize_address_text( $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Town matching is informational in v1.1.12; it is not a blocking rule.
	 *
	 * @param string $address_1 Address line 1.
	 * @param array  $towns Expected towns.
	 * @return bool
	 */
	private function address_contains_expected_town( $address_1, $towns ) {
		$address = $this->normalize_address_text( $address_1 );
		foreach ( $towns as $town ) {
			$town = $this->normalize_address_text( $town );
			if ( '' === $town || false !== strpos( $town, '以下に掲載がない場合' ) ) {
				continue;
			}
			if ( false !== strpos( $address, $town ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $address Address text.
	 * @return bool
	 */
	private function address_has_house_number_like_text( $address ) {
		$address = $this->normalize_address_text( $address );
		if ( preg_match( '/[0-9０-９]/u', $address ) ) {
			return true;
		}
		if ( preg_match( '/(丁目|番地|番|号|-)/u', $address ) ) {
			return true;
		}
		return false;
	}

	/**
	 * @param string $text Text.
	 * @return int
	 */
	private function text_length( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text, 'UTF-8' );
		}
		return strlen( $text );
	}

	/**
	 * @param array  $rows Rows.
	 * @param string $key Column key.
	 * @return array
	 */
	private function unique_column( $rows, $key ) {
		$values = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row[ $key ] ) ) {
				continue;
			}
			$value = trim( (string) $row[ $key ] );
			if ( '' !== $value ) {
				$values[] = $value;
			}
		}
		return array_values( array_unique( $values ) );
	}
}
