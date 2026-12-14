<?php
namespace Onzite\Payments\Providers\Redsys;

use Onzite\Payments\Payments\Verification;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use WP_REST_Request;
use WP_REST_Response;

final class Notification {
	public static function routes(): void {
		register_rest_route( 'onzite-payments/v1', '/redsys/(?P<environment>sandbox|production)/(?P<merchant>[0-9]{9})/(?P<terminal>[0-9]{1,3})', array(
			'methods' => 'POST', 'callback' => array( self::class, 'receive' ),
			// This public bank route authenticates the exact signed form inside receive().
			'permission_callback' => '__return_true',
		) );
	}

	/**
	 * Resolve the stored attempt before authenticating the exact encoded payload.
	 * The active checkout mode may have changed since this order was issued.
	 * Acknowledging a handled notification does not imply a successful sale.
	 */
	public static function receive( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$route = $request->get_url_params();
		$type = $request->get_content_type();
		$body = $request->get_body();
		if ( ! is_ssl() || 'application/x-www-form-urlencoded' !== ( $type['value'] ?? null ) ||
			! is_string( $body ) || strlen( $body ) > 32768 || array_diff( array_keys( $request->get_query_params() ), array( 'rest_route' ) ) ) {
			return self::response( 400 );
		}
		$fields = array();
		foreach ( explode( '&', $body ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			$name = urldecode( $parts[0] );
			if ( 2 !== count( $parts ) || isset( $fields[ $name ] ) ||
				! in_array( $name, array( 'Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature' ), true ) ) {
				return self::response( 400 );
			}
			$fields[ $name ] = urldecode( $parts[1] );
		}
		$encoded = $fields['Ds_MerchantParameters'] ?? '';
		$signature = self::decode( $fields['Ds_Signature'] ?? '' );
		$json = self::decode( $encoded );
		$params = $json ? json_decode( $json, true, 16 ) : null;
		if ( Checkout::VERSION !== ( $fields['Ds_SignatureVersion'] ?? null ) || ! is_array( $params ) || 64 !== strlen( $signature ?? '' ) ) {
			return self::response( 400 );
		}
		$data = array_change_key_case( $params, CASE_LOWER );
		$order = $data['ds_order'] ?? null;
		if ( count( $data ) !== count( $params ) || ! is_string( $order ) || ! preg_match( '/\A[0-9]{12}\z/', $order ) ) {
			return self::response( 400 );
		}
		if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			return self::response( 503 );
		}
		try {
			$db = $wpdb->dbh;
			// Untrusted order selects a candidate only within the fixed callback path.
			$attempt = Connection::query( $db, $wpdb->prepare(
				"SELECT request_id, attempt_id, reference, amount_cents, currency, provider, environment, merchant, terminal,
					merchant_order, key_id, signature_version, final_unpaid_evidence, customer_comment FROM %i
					WHERE environment = %s AND merchant = %s AND terminal = %s AND merchant_order = %s AND provider = 'redsys'",
				$wpdb->prefix . 'onz_payments_attempts', $route['environment'], $route['merchant'], $route['terminal'], $order
			) )->fetch_assoc();
			if ( ! $attempt ) {
				return self::response( 403 );
			}
			$config = RequestService::config();
			$environment = $config['environments'][ $attempt['environment'] ] ?? array();
			$terminal = $environment['redsys'] ?? array();
			if ( $attempt['merchant'] !== ( $terminal['merchant'] ?? null ) || $attempt['terminal'] !== ( $terminal['terminal'] ?? null ) ) {
				$terminal = $environment['redsys_retained_terminals'][ $attempt['merchant'] . '/' . $attempt['terminal'] ] ?? array();
			}
			if ( Checkout::VERSION !== $attempt['signature_version'] || Checkout::VERSION !== ( $terminal['signature_version'] ?? null ) ||
				$attempt['merchant'] !== ( $terminal['merchant'] ?? null ) || $attempt['terminal'] !== ( $terminal['terminal'] ?? null ) ) {
				return self::response( 503 );
			}
			// A numeric key ID must never select a byte from a misconfigured string.
			$retained = is_array( $terminal['retained_keys'] ?? null ) ? $terminal['retained_keys'] : array();
			$secret = $attempt['key_id'] === ( $terminal['key_id'] ?? null ) ? ( $terminal['secret'] ?? null ) :
				( $retained[ $attempt['key_id'] ] ?? null );
			if ( ! is_string( $secret ) || '' === $secret || Configuration::shared_key( $config, $attempt['environment'], $secret ) ) {
				return self::response( 503 );
			}
			if ( ! hash_equals( Checkout::signature( $encoded, $attempt['merchant_order'], $secret ), $signature ) ) {
				return self::response( 403 );
			}
			$evidence = self::evidence( $data, $attempt, $terminal );
			Verification::record( $db, $attempt, $evidence, hash( 'sha256', $encoded ), $terminal['sale_identity'] ?? '', $config );
		} catch ( \Throwable ) {
			return self::response( 503 );
		}
		return self::response( 200 );
	}

	private static function decode( string $encoded ): ?string {
		// Accept the provider's padded or unpadded Base64(URL) representation.
		if ( ! preg_match( '/\A[A-Za-z0-9_+\/-]+={0,2}\z/', $encoded ) ) {
			return null;
		}
		$bytes = base64_decode( strtr( $encoded, '-_', '+/' ), true );
		return false === $bytes ? null : $bytes;
	}

	/** Keep only bounded reconciliation fields. Optional card data and the signed body are discarded. */
	private static function evidence( array $data, array $attempt, array $terminal ): array {
		$fields = array( 'merchantcode' => '[0-9]{9}', 'terminal' => '[0-9]{1,3}', 'amount' => '[0-9]{1,12}',
			'currency' => '[0-9]{3,4}', 'transactiontype' => '[A-Za-z0-9]{1,2}', 'response' => '[0-9]{4}',
			'authorisationcode' => '[A-Za-z0-9]{6}' );
		$details = array();
		foreach ( $fields as $field => $pattern ) {
			$value = $data[ 'ds_' . $field ] ?? null;
			$details[ $field ] = is_string( $value ) && preg_match( '/\A' . $pattern . '\z/', $value ) ? $value : null;
		}
		$operation = $details['transactiontype'];
		$response = $details['response'];
		$outcome = 'ignored';
		if ( $attempt['merchant'] !== $details['merchantcode'] || null === $details['terminal'] ||
			(int) $attempt['terminal'] !== (int) $details['terminal'] || 'EUR' !== $attempt['currency'] ||
			'978' !== $details['currency'] || null === $response || null === $operation || null === $details['amount'] ) {
			$outcome = 'review';
		} elseif ( '3' === $operation && '0900' === $response ) {
			$outcome = 'refund_observed';
		} elseif ( '0' === $operation ) {
			if ( (int) $attempt['amount_cents'] !== (int) $details['amount'] ) {
				$outcome = 'review';
			} elseif ( (int) $response <= 99 ) {
				$outcome = 'sale';
				$details['paid_at'] = self::payment_time( $data, $terminal['payment_timezone'] ?? null );
			} else {
				// Signed card failures can still leave the hosted order payable. Deployment must
				// identify a documented whole-order closure test for this exact terminal and code.
				$code = array_key_exists( 'ds_authorisationcode', $data ) ? $data['ds_authorisationcode'] : '';
				$proof = Configuration::unpaid_proof( $terminal, $attempt, $response, $code );
				if ( '' !== $code ) {
					// Even a malformed authorization conflicts with a failure. Never report
					// it as an ordinary cancellation or timeout after normalization.
					$outcome = 'review';
					$details['authorization_conflict'] = true;
				} elseif ( null !== $proof ) {
					$outcome = 'final_unpaid';
					$details['terminal_test'] = $proof;
				}
			}
		}
		return array( 'outcome' => $outcome, 'details' => $details );
	}

	/** Signed Redsys wall minutes have no offset. Only a unique UTC instant is usable. */
	private static function payment_time( array $data, mixed $zone ): ?string {
		$date = $data['ds_date'] ?? null;
		$hour = $data['ds_hour'] ?? null;
		if ( ! is_string( $date ) || ! is_string( $hour ) || ! is_string( $zone ) ||
			! in_array( $zone, \DateTimeZone::listIdentifiers(), true ) ) {
			return null;
		}
		$date = rawurldecode( $date );
		$hour = rawurldecode( $hour );
		if ( ! preg_match( '~\A[0-9]{2}/[0-9]{2}/[1-9][0-9]{3}\z~', $date ) ||
			! preg_match( '/\A[0-9]{2}:[0-9]{2}\z/', $hour ) ) {
			return null;
		}
		$minute = $date . ' ' . $hour;
		$wall = \DateTimeImmutable::createFromFormat( '!d/m/Y H:i', $minute, new \DateTimeZone( 'UTC' ) );
		if ( ! $wall || $minute !== $wall->format( 'd/m/Y H:i' ) ) {
			return null;
		}
		// Try every nearby offset and round-trip to detect gaps and folds, including non-hour changes.
		$timezone = new \DateTimeZone( $zone );
		$seconds = $wall->getTimestamp();
		$changes = $timezone->getTransitions( $seconds - DAY_IN_SECONDS, $seconds + DAY_IN_SECONDS );
		$matches = array();
		foreach ( array_unique( array_column( $changes, 'offset' ) ) as $offset ) {
			$utc = $wall->setTimestamp( $seconds - $offset );
			if ( $minute === $utc->setTimezone( $timezone )->format( 'd/m/Y H:i' ) && $utc->format( 'Y' ) >= 1000 && $utc->format( 'Y' ) <= 9999 ) {
				$matches[] = $utc->format( 'Y-m-d H:i:s' );
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private static function response( int $status ): WP_REST_Response {
		return new WP_REST_Response( null, $status, array( 'Cache-Control' => 'no-store' ) );
	}
}
