<?php
namespace Onzite\Payments\Checkout;

use Onzite\Payments\Requests\RequestTerms;

/** Separate, attempt-scoped credentials for the hosted return and the clean status page. */
final class ReturnStatus {
	private const PREFIX = '__Host-onz-payments-status-';

	public static function url( string $url, string $attempt, array $row ): string {
		$expires = strtotime( RequestTerms::current_time() . 'Z' ) + HOUR_IN_SECONDS;
		$token = self::sign( 'return', $attempt, $row, $expires );
		return add_query_arg( 'rt', $token, $url );
	}

	public static function exchange( mixed $token ): ?array {
		$row = self::verify( 'return', $token );
		if ( ! $row ) {
			return null;
		}
		return array( 'locator' => $row['request_id'], 'cookie' => array(
			'name' => self::PREFIX . $row['request_id'],
			'value' => self::sign( 'status', $row['attempt_id'], $row, $row['expires'] ),
			'options' => array( 'expires' => $row['expires'], 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ),
		) );
	}

	public static function view( string $locator, array $cookies ): array {
		$row = self::verify( 'status', $cookies[ self::PREFIX . $locator ] ?? null );
		if ( ! $row || $row['request_id'] !== $locator ) {
			return array();
		}
		$status = match ( true ) {
			(bool) $row['review'] => 'support',
			(bool) $row['paid'] => 'paid',
			'failed' === $row['state'] => 'unpaid',
			default => 'pending',
		};
		return array( 'access_status' => $status, 'locale' => $row['locale'], 'environment' => $row['environment'] );
	}

	private static function sign( string $purpose, string $attempt, array $row, int $expires ): string {
		$body = $attempt . '.' . $expires;
		$context = array( 'onz-payments-status-v1', $purpose, home_url( '/', 'https' ), get_current_blog_id(),
			$row['environment'], $row['request_id'], $body );
		return $body . '.' . hash_hmac( 'sha256', implode( "\0", $context ), wp_salt( 'secure_auth' ) );
	}

	private static function verify( string $purpose, mixed $token ): ?array {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/\A([a-f0-9-]{36})\.([1-9][0-9]{0,11})\.[a-f0-9]{64}\z/', $token, $parts ) ||
			! Access::valid_locator( $parts[1] ) || (int) $parts[2] <= strtotime( RequestTerms::current_time() . 'Z' ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT a.attempt_id, a.request_id, a.environment, a.locale, a.state,
				EXISTS (SELECT 1 FROM %i p WHERE p.attempt_id = a.attempt_id) AS paid,
				EXISTS (SELECT 1 FROM %i q WHERE q.attempt_id = a.attempt_id AND q.outcome IN ('review','excess_sale')) AS review
				FROM %i a WHERE a.attempt_id = %s",
			$wpdb->prefix . 'onz_payments_payments', $wpdb->prefix . 'onz_payments_evidence', $wpdb->prefix . 'onz_payments_attempts', $parts[1]
		), ARRAY_A );
		if ( ! $row || ! hash_equals( self::sign( $purpose, $parts[1], $row, (int) $parts[2] ), $token ) ) {
			return null;
		}
		return $row + array( 'expires' => (int) $parts[2] );
	}
}
