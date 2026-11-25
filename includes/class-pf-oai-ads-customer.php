<?php

defined( 'ABSPATH' ) || exit;

/**
 * Customer matching fields for OpenAI Ads, normalised and hashed the way OpenAI documents:
 * e-mail trimmed and lowercased; phone digits with the country code and without leading zeros;
 * names lowercased without whitespace and ASCII punctuation, accents kept; city and region
 * lowercased; postal code trimmed. Raw values are only read here; callers keep the hashes.
 */
final class PF_OAI_Ads_Customer {
	// ITU calling codes: a phone number typed without a prefix is completed from the address country.
	const CALLING_CODES = array(
		'PL' => '48',
		'DE' => '49',
		'CZ' => '420',
		'SK' => '421',
		'GB' => '44',
		'FR' => '33',
		'IT' => '39',
		'ES' => '34',
		'NL' => '31',
		'BE' => '32',
		'AT' => '43',
		'LT' => '370',
		'LV' => '371',
		'EE' => '372',
		'HU' => '36',
		'RO' => '40',
		'UA' => '380',
		'IE' => '353',
		'SE' => '46',
		'DK' => '45',
		'NO' => '47',
		'FI' => '358',
		'PT' => '351',
		'CH' => '41',
		'LU' => '352',
		'HR' => '385',
		'SI' => '386',
		'BG' => '359',
		'GR' => '30',
		'US' => '1',
		'CA' => '1',
	);

	private $email;
	private $phone;
	private $external_id;
	private $first_name;
	private $last_name;
	private $postal_code;
	private $city;
	private $region;
	private $country;

	private function __construct( array $values ) {
		$this->country     = self::country( isset( $values['country'] ) ? $values['country'] : '' );
		$this->email       = self::email( isset( $values['email'] ) ? $values['email'] : '' );
		$this->phone       = self::phone( isset( $values['phone'] ) ? $values['phone'] : '', $this->country );
		$this->external_id = self::external_id( isset( $values['external_id'] ) ? $values['external_id'] : '' );
		$this->first_name  = self::name( isset( $values['first_name'] ) ? $values['first_name'] : '' );
		$this->last_name   = self::name( isset( $values['last_name'] ) ? $values['last_name'] : '' );
		$this->postal_code = self::postal_code( isset( $values['postal_code'] ) ? $values['postal_code'] : '' );
		$this->city        = self::city( isset( $values['city'] ) ? $values['city'] : '' );
		$this->region      = self::city( isset( $values['region'] ) ? $values['region'] : '' );
	}

	public static function from_order( WC_Order $order ) {
		$country = $order->get_billing_country();
		return new self(
			array(
				'email'       => $order->get_billing_email(),
				'phone'       => $order->get_billing_phone(),
				'external_id' => $order->get_customer_id(),
				'first_name'  => $order->get_billing_first_name(),
				'last_name'   => $order->get_billing_last_name(),
				'postal_code' => $order->get_billing_postcode(),
				'city'        => $order->get_billing_city(),
				'region'      => self::state_name( $country, $order->get_billing_state() ),
				'country'     => $country,
			)
		);
	}

	public static function from_customer( WC_Customer $customer ) {
		$country = $customer->get_billing_country();
		return new self(
			array(
				'email'       => $customer->get_billing_email() ? $customer->get_billing_email() : $customer->get_email(),
				'phone'       => $customer->get_billing_phone(),
				'external_id' => $customer->get_id(),
				'first_name'  => $customer->get_billing_first_name() ? $customer->get_billing_first_name() : $customer->get_first_name(),
				'last_name'   => $customer->get_billing_last_name() ? $customer->get_billing_last_name() : $customer->get_last_name(),
				'postal_code' => $customer->get_billing_postcode(),
				'city'        => $customer->get_billing_city(),
				'region'      => self::state_name( $country, $customer->get_billing_state() ),
				'country'     => $country,
			)
		);
	}

	/**
	 * The SDK's `user` object: hashed identifiers and plain location.
	 */
	public function sdk_user() {
		$user = array_filter(
			array(
				'email_sha256'        => $this->hash( $this->email ),
				'external_id_sha256'  => $this->hash( $this->external_id ),
				'phone_number_sha256' => $this->hash( $this->phone ),
				'first_name_sha256'   => $this->hash( $this->first_name ),
				'last_name_sha256'    => $this->hash( $this->last_name ),
				'country'             => $this->country,
				'city'                => $this->city,
				'region'              => $this->region,
				'postal_code'         => $this->postal_code,
			),
			'strlen'
		);
		return $user;
	}

	/**
	 * The Conversions API `user` object: the same values as lists.
	 */
	public function capi_user() {
		$user = array(
			'emails_sha256'        => $this->hash( $this->email ),
			'phone_numbers_sha256' => $this->hash( $this->phone ),
			'external_ids_sha256'  => $this->hash( $this->external_id ),
			'first_names_sha256'   => $this->hash( $this->first_name ),
			'last_names_sha256'    => $this->hash( $this->last_name ),
			'postal_codes'         => $this->postal_code,
			'countries'            => $this->country,
			'cities'               => $this->city,
		);
		$lists = array();
		foreach ( $user as $key => $value ) {
			if ( '' !== $value ) {
				$lists[ $key ] = array( $value );
			}
		}
		return $lists;
	}

	public static function email( $value ) {
		$email = strtolower( trim( (string) $value ) );
		return strlen( $email ) <= 254 && preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email ) ? $email : '';
	}

	public static function phone( $value, $country = '' ) {
		$text = preg_replace( '/[\s().-]/', '', trim( (string) $value ) );
		if ( ! preg_match( '/^\+?\d+$/', $text ) ) {
			return '';
		}
		$international = 0 === strpos( $text, '+' ) || 0 === strpos( $text, '00' );
		$digits        = ltrim( ltrim( $text, '+' ), '0' );
		$country       = strtoupper( (string) $country );
		$code          = isset( self::CALLING_CODES[ $country ] ) ? self::CALLING_CODES[ $country ] : '';
		if ( ! $international && '' !== $code && ! ( 0 === strpos( $digits, $code ) && strlen( $digits ) > 9 ) ) {
			$digits = $code . $digits;
		}
		$length = strlen( $digits );
		return $length >= 8 && $length <= 15 ? $digits : '';
	}

	public static function external_id( $value ) {
		$text = trim( (string) $value );
		return preg_match( '/^[1-9][0-9]{0,19}$/', $text ) ? $text : '';
	}

	public static function name( $value ) {
		$value = (string) $value;
		if ( strlen( $value ) > 1024 ) {
			return '';
		}
		$name = preg_replace( '/[!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]^_`{|}~\s]+/u', '', $value );
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		return '' !== $name && ! preg_match( '/^\d+$/', $name ) ? $name : '';
	}

	public static function country( $value ) {
		$code = strtoupper( trim( (string) $value ) );
		return preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	public static function city( $value ) {
		$city = trim( preg_replace( '/\s+/u', ' ', (string) $value ) );
		$city = function_exists( 'mb_strtolower' ) ? mb_strtolower( $city, 'UTF-8' ) : strtolower( $city );
		$size = function_exists( 'mb_strlen' ) ? mb_strlen( $city, 'UTF-8' ) : strlen( $city );
		return $size > 0 && $size <= 128 ? $city : '';
	}

	public static function postal_code( $value ) {
		$code = trim( preg_replace( '/\s+/', ' ', (string) $value ) );
		return preg_match( '/^(?=[a-z0-9 -]*\d)[a-z0-9][a-z0-9 -]{0,31}$/i', $code ) ? $code : '';
	}

	private static function state_name( $country, $state ) {
		$states = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_states( $country ) : array();
		return is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( $states[ $state ], ENT_QUOTES, 'UTF-8' ) : (string) $state;
	}

	private function hash( $value ) {
		return '' === $value ? '' : hash( 'sha256', $value );
	}
}
