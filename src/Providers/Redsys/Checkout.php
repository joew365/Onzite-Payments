<?php
namespace Onzite\Payments\Providers\Redsys;

use RuntimeException;

final class Checkout {
	public const VERSION = 'HMAC_SHA512_V2';
	private const GATEWAYS = array(
		'sandbox' => 'https://sis-t.redsys.es:25443/sis/realizarPago',
		'production' => 'https://sis.redsys.es/sis/realizarPago',
	);

	/** Lookup alone never authorizes checkout. */
	public static function terminal( array $config, string $environment ): ?array {
		$terminal = $config['environments'][ $environment ]['redsys'] ?? array();
		if ( ! isset( Configuration::OPTIONS[ $environment ] ) || ! is_array( $terminal ) || ! self::valid_terminal( $terminal ) ||
			Configuration::shared_key( $config, $environment, $terminal['secret'] ) ) {
			return null;
		}
		return $terminal;
	}

	public static function valid_terminal( array $terminal ): bool {
		if ( self::VERSION !== ( $terminal['signature_version'] ?? null ) ||
			! in_array( $terminal['pay_methods'] ?? 'omit', array( 'omit', 'C' ), true ) ||
			! function_exists( 'openssl_encrypt' ) || ! is_string( $terminal['secret'] ?? null ) || '' === $terminal['secret'] ) {
			return false;
		}
		foreach ( array( 'merchant' => '/\A[0-9]{9}\z/', 'terminal' => '/\A[0-9]{1,3}\z/',
			'order_prefix' => '/\A[0-9]{4}\z/', 'key_id' => '/\A[A-Za-z0-9_-]{1,64}\z/' ) as $field => $pattern ) {
			if ( ! is_string( $terminal[ $field ] ?? null ) || ! preg_match( $pattern, $terminal[ $field ] ) ) {
				return false;
			}
		}
		return true;
	}

	public static function handoff( array $row, array $terminal, string $order, string $return_url, string $language ): array {
		$env = $row['environment'] ?? '';
		if ( ! isset( self::GATEWAYS[ $env ] ) || ( 'production' === $env && ! Mode::PRODUCTION_ENABLED ) ) {
			throw new RuntimeException( 'Redsys checkout unavailable.' );
		}
		$callback = get_rest_url( null, 'onzite-payments/v1/redsys/' . $row['environment'] . '/' . $terminal['merchant'] . '/' . $terminal['terminal'], 'https' );
		if ( 'https' !== wp_parse_url( $callback, PHP_URL_SCHEME ) || max( strlen( $callback ), strlen( $return_url ) ) > 250 ) {
			throw new RuntimeException( 'Invalid payment callback or return URL.' );
		}
		$params = array(
			'DS_MERCHANT_AMOUNT' => (string) $row['total_cents'],
			'DS_MERCHANT_ORDER' => $order,
			'DS_MERCHANT_MERCHANTCODE' => $terminal['merchant'],
			'DS_MERCHANT_CURRENCY' => '978',
			'DS_MERCHANT_TRANSACTIONTYPE' => '0',
			'DS_MERCHANT_TERMINAL' => $terminal['terminal'],
			'DS_MERCHANT_MERCHANTURL' => $callback,
			'DS_MERCHANT_URLOK' => $return_url,
			'DS_MERCHANT_URLKO' => $return_url,
			'DS_MERCHANT_CONSUMERLANGUAGE' => array( 'sv' => '008', 'de' => '005', 'es' => '001' )[ $language ] ?? '002',
		);
		if ( 'C' === ( $terminal['pay_methods'] ?? null ) ) {
			$params['DS_MERCHANT_PAYMETHODS'] = 'C';
		}
		return array( 'url' => self::GATEWAYS[ $env ], 'fields' => self::signed_fields( $params, $terminal['secret'] ), 'locale' => $language );
	}

	/** V2 uses the base64 text of the AES-diversified key as its HMAC key. */
	public static function signed_fields( array $params, string $secret ): array {
		$payload = self::base64url( json_encode( $params, JSON_THROW_ON_ERROR ) );
		return array(
			'Ds_SignatureVersion' => self::VERSION, 'Ds_MerchantParameters' => $payload,
			'Ds_Signature' => self::base64url( self::signature( $payload, $params['DS_MERCHANT_ORDER'], $secret ) ),
		);
	}

	private static function signing_key( string $secret ): string {
		return str_pad( substr( $secret, 0, 16 ), 16, '0' );
	}

	/** V2 truncation and padding can make different deployment secrets equivalent. */
	public static function same_signing_key( string $first, string $second ): bool {
		return hash_equals( self::signing_key( $first ), self::signing_key( $second ) );
	}

	/** Return the raw V2 MAC. Inbound verification uses the exact encoded field as received. */
	public static function signature( string $payload, string $order, string $secret ): string {
		$encrypted = openssl_encrypt( $order, 'aes-128-cbc', self::signing_key( $secret ), OPENSSL_RAW_DATA, str_repeat( "\0", 16 ) );
		if ( false === $encrypted ) {
			throw new RuntimeException( 'Redsys signing unavailable.' );
		}
		return hash_hmac( 'sha512', $payload, base64_encode( $encrypted ), true );
	}

	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
