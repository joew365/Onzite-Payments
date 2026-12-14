<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Requests\RequestTerms;

final class PowerAutomate {
	private const BLOCKED = array( 'status' => -1, 'retry_after' => null );
	private const DEFERRED = array( 'status' => -2, 'retry_after' => null );
	private const NETWORK_ERROR = array( 'status' => 0, 'retry_after' => null );

	/** Send one frozen sandbox event. Return only the HTTP outcome, never the URL, headers or body. */
	public static function send( array $job, array $config ): array {
		if ( 'sandbox' !== ( $job['environment'] ?? null ) ) {
			return self::BLOCKED;
		}
		$module = Outbox::binding( 'sandbox', $config, $reason );
		if ( ! $module || 'paused' === $module['state'] ) {
			return $reason ? self::BLOCKED : self::DEFERRED;
		}
		if ( 'enabled' !== $module['state'] || $module['source'] !== ( $job['source'] ?? null ) ||
			$module['destination'] !== ( $job['destination'] ?? null ) || ! self::valid_payload( $job, $module ) ) {
			return self::BLOCKED;
		}
		$target = $config['environments']['sandbox']['sharepoint_destinations'][ $module['destination'] ] ?? null;
		if ( ! self::valid_target( $target ) ) {
			return self::BLOCKED;
		}
		$url = $target['url'];
		$secret = $target['secret'];
		$error = self::endpoint_error( $url );
		if ( $error ) {
			return $error;
		}

		try {
			$response = wp_safe_remote_post( $url, array(
				'headers' => array( 'Content-Type' => 'application/json', 'X-Onzite-Webhook-Secret' => $secret ),
				'body' => $job['payload'],
				'timeout' => 10,
				'redirection' => 0,
				'sslverify' => true,
				'limit_response_size' => 4096,
			) );
		} catch ( \Exception ) {
			// A transport exception may contain the trigger URL or credentials.
			return self::NETWORK_ERROR;
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
			return self::NETWORK_ERROR;
		}
		$header = wp_remote_retrieve_header( $response, 'retry-after' );
		return array( 'status' => $status, 'retry_after' => self::retry_after( $header ) );
	}

	/** Preserve long waits for RetryPolicy to evaluate. Ignore malformed or multiple values. */
	private static function retry_after( mixed $header ): ?int {
		if ( ! is_string( $header ) || str_contains( $header, "\0" ) ) {
			return null;
		}
		$value = trim( $header, " \t" );
		if ( preg_match( '/\A[0-9]+\z/', $value ) ) {
			return (int) $value;
		}
		if ( 29 !== strlen( $value ) || ! str_ends_with( $value, ' GMT' ) ) {
			return null;
		}
		$format = 'D, d M Y H:i:s T';
		$date = \DateTimeImmutable::createFromFormat( $format, $value );
		return $date && $date->format( $format ) === $value ? max( 0, $date->getTimestamp() - time() ) : null;
	}

	/** Validate the frozen bytes against the current permissions. Never rebuild a narrower or wider event. */
	private static function valid_payload( array $job, array $module ): bool {
		$json = $job['payload'] ?? null;
		if ( ! is_string( $json ) ) {
			return false;
		}
		$event = json_decode( $json, true, 2 );
		// v1 is flat. Count separators outside strings to catch duplicate keys discarded by json_decode.
		if ( ! is_array( $event ) || array_diff( array_keys( $event ), $module['fields'] ) ||
			count( $event ) !== preg_match_all( '/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|:/', $json ) ) {
			return false;
		}
		if ( 1 !== ( $event['schema_version'] ?? null ) || 'payment.verified' !== ( $event['type'] ?? null ) ||
			$job['environment'] !== ( $event['environment'] ?? null ) || ( $job['event_id'] ?? null ) !== ( $event['event_id'] ?? null ) ||
			! wp_is_uuid( $event['event_id'] ?? null, 4 ) || ! wp_is_uuid( $event['payment_id'] ?? null, 4 ) ||
			'EUR' !== ( $event['currency'] ?? null ) || ! is_int( $event['amount_cents'] ?? null ) ||
			$event['amount_cents'] < 1 || $event['amount_cents'] > 99999999 ) {
			return false;
		}
		if ( ! is_string( $event['merchant_order'] ?? null ) || ! preg_match( '/\A[0-9]{12}\z/', $event['merchant_order'] ) ||
			! is_string( $event['reference'] ?? null ) || '' === trim( $event['reference'] ) ||
			! is_string( $event['customer_comment'] ?? null ) || ! array_key_exists( 'authorization_code', $event ) ||
			( null !== $event['authorization_code'] && ! is_string( $event['authorization_code'] ) ) ||
			! self::utc_time( $event['verified_at'] ?? null ) || ! array_key_exists( 'paid_at', $event ) ||
			( null !== $event['paid_at'] && ! self::utc_time( $event['paid_at'] ) ) ) {
			return false;
		}
		return ( ! array_key_exists( 'source', $event ) || $job['source'] === $event['source'] ) &&
			( ! array_key_exists( 'request_id', $event ) || wp_is_uuid( $event['request_id'], 4 ) ) &&
			( ! array_key_exists( 'attempt_id', $event ) || wp_is_uuid( $event['attempt_id'], 4 ) ) &&
			( ! array_key_exists( 'source_request_id', $event ) || RequestTerms::valid_key( $event['source_request_id'] ) ) &&
			( ! array_key_exists( 'provider', $event ) || 'redsys' === $event['provider'] ) &&
			( ! isset( $event['provider_transaction_id'] ) || is_string( $event['provider_transaction_id'] ) );
	}

	private static function utc_time( mixed $value ): bool {
		return is_string( $value ) && str_ends_with( $value, 'Z' ) && RequestTerms::expiry( $value ) === $value;
	}

	/** Check deployment syntax locally. Resolve addresses only on staff save and immediately before sending. */
	public static function valid_target( mixed $target, bool $resolve = false ): bool {
		$url = is_array( $target ) ? ( $target['url'] ?? null ) : null;
		$secret = is_array( $target ) ? ( $target['secret'] ?? null ) : null;
		return is_string( $secret ) && preg_match( '/\A[!-~]+\z/', $secret ) &&
			is_string( $url ) && filter_var( $url, FILTER_VALIDATE_URL ) &&
			preg_match( '~\Ahttps://([a-z0-9.-]+\.[a-z]{2,63})(?::443)?(?:[/?][^#\\\\\s]*)?\z~i', $url, $parts ) &&
			! str_ends_with( strtolower( $parts[1] ), '.localhost' ) && function_exists( 'dns_get_record' ) &&
			( ! $resolve || null === self::endpoint_error( $url ) );
	}

	/** Check all A and AAAA answers, including mixed public/private records, before WordPress's own check. */
	private static function endpoint_error( string $url ): ?array {
		$records = @dns_get_record( parse_url( $url, PHP_URL_HOST ), DNS_A | DNS_AAAA );
		$addresses = array_merge( array_column( $records ?: array(), 'ip' ), array_column( $records ?: array(), 'ipv6' ) );
		if ( ! $addresses ) {
			return self::NETWORK_ERROR;
		}
		foreach ( $addresses as $address ) {
			if ( ! self::public_address( $address ) ) {
				return self::BLOCKED;
			}
		}
		return wp_http_validate_url( $url ) === $url ? null : self::BLOCKED;
	}

	private static function public_address( string $address ): bool {
		if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) {
			return false;
		}
		$bytes = inet_pton( $address );
		if ( 4 === strlen( $bytes ) ) {
			// PHP's global range includes multicast and the deprecated 6to4 relay prefix.
			return ord( $bytes[0] ) < 224 && ! str_starts_with( $address, '192.88.99.' );
		}
		// Global unicast only (2000::/3), excluding documentation (3fff::/20) and translation prefixes.
		return ( ord( $bytes[0] ) & 0xe0 ) === 0x20 &&
			! ( str_starts_with( $bytes, "\x3f\xff" ) && ord( $bytes[2] ) < 16 );
	}
}
