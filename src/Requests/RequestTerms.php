<?php
namespace Onzite\Payments\Requests;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

final class RequestTerms {
	public static function invalid(): WP_Error {
		return new WP_Error( 'invalid_request', 'Invalid payment request input.', array( 'status' => 400 ) );
	}

	public static function valid_key( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,100}\z/', $value );
	}

	public static function valid_invoice_token( $value ): bool {
		// A 32-byte unpadded encoding uses only four bits in the last character.
		return is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]\z/', $value );
	}

	public static function current_time(): string {
		$now = sprintf( '%.6F', apply_filters( 'onzite_payments_registration_time', microtime( true ) ) );
		$seconds = (int) $now;
		$fraction = rtrim( substr( $now, strcspn( $now, '.' ) ), '0' );
		return gmdate( 'Y-m-d\TH:i:s', $seconds ) . rtrim( $fraction, '.' );
	}

	public static function expired( string $expiry, string $now ): bool {
		// Compare normalized UTC values without their suffix so whole seconds sort before fractions.
		return strcmp( substr( $expiry, 0, -1 ), $now ) <= 0;
	}

	/**
	 * Normalize to RFC 3339 UTC while preserving fractional precision for replay.
	 */
	public static function expiry( $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 128 ||
			! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/i', $value, $parts ) ||
			! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return null;
		}

		$date = new DateTimeImmutable( substr( $value, 0, 19 ) . strtoupper( $parts[6] ) );
		$utc = $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s' );
		if ( 19 !== strlen( $utc ) || str_starts_with( $utc, '0000-' ) ) {
			return null;
		}
		$fraction = rtrim( substr( $parts[5], 1 ), '0' );

		return $utc . ( '' === $fraction ? '' : '.' . $fraction ) . 'Z';
	}

	public static function normalize( array $terms, string $transport ): array|WP_Error {
		if ( array_key_exists( 'split_count', $terms ) || ( isset( $terms['collection_mode'] ) && 'full' !== $terms['collection_mode'] ) ) {
			return new WP_Error( 'unsupported_collection_mode', 'Use full payment.', array( 'status' => 422 ) );
		}
		$fields = array( 'source_request_id', 'reference', 'total_cents', 'currency', 'expires_at', 'description', 'locale', 'collection_mode', 'access' );
		$terms += array( 'description' => '', 'locale' => 'en', 'collection_mode' => 'full' );
		if ( array_diff( array_keys( $terms ), $fields ) ||
			! self::valid_key( $terms['source_request_id'] ?? null ) ||
			! self::plain_text( $terms['reference'] ?? null, 100 ) || '' === trim( $terms['reference'] ) ||
			! self::plain_text( $terms['description'], 250 ) ||
			! is_int( $terms['total_cents'] ?? null ) || $terms['total_cents'] < 1 || $terms['total_cents'] > 99999999 ||
			'EUR' !== ( $terms['currency'] ?? null ) || 'full' !== $terms['collection_mode'] ||
			! is_string( $terms['locale'] ) ||
			! preg_match( '/\A([a-z]{2,3})(?:[-_][a-z0-9]{2,8})*\z/i', $terms['locale'], $locale ) ) {
			return self::invalid();
		}

		$terms['expires_at'] = self::expiry( $terms['expires_at'] ?? null );
		if ( null === $terms['expires_at'] ) {
			return self::invalid();
		}
		// Keep the normalized request stable when an administrator adds or removes translations.
		$terms['locale'] = strtolower( $locale[1] );
		$access = $terms['access'] ?? null;
		if ( ! is_array( $access ) || 2 !== count( $access ) ) {
			return self::invalid();
		}

		if ( 'rest' === $transport ) {
			$token = $access['token'] ?? null;
			if ( 'invoice_link' !== ( $access['type'] ?? null ) || ! self::valid_invoice_token( $token ) ) {
				return self::invalid();
			}
		} elseif ( 'wp_user' !== ( $access['type'] ?? null ) || ! is_int( $access['user_id'] ?? null ) || $access['user_id'] < 1 ) {
			return self::invalid();
		}
		return $terms;
	}

	private static function plain_text( $value, int $max ): bool {
		return is_string( $value ) && strlen( $value ) <= 4 * $max &&
			1 === preg_match( '/\A[^\p{Cc}]*\z/u', $value ) &&
			preg_match_all( '/./us', $value ) <= $max && strip_tags( $value ) === $value;
	}
}
