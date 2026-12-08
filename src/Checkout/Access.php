<?php
namespace Onzite\Payments\Checkout;

use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Requests\RequestTerms;

final class Access {
	private const COOKIE_PREFIX = '__Host-onzp-';
	private const SESSION_TTL = 8 * HOUR_IN_SECONDS;
	private const SELECT_GRANT = 'SELECT r.request_id, r.environment, r.source, r.reference, r.description,
		r.total_cents, r.currency, r.expires_at, r.locale, g.type, g.user_id, g.token_key_id, g.token_digest, g.revoked_at
		FROM %i r INNER JOIN %i g ON r.request_id = g.request_id AND r.environment = g.environment';

	/**
	 * Exchange the bearer for a short-lived signed cookie without server-side session writes.
	 *
	 * @return array|null Locator and cookie attributes for the redirect, or no exchange.
	 */
	public static function exchange( $token ): ?array {
		global $wpdb;
		if ( ! RequestTerms::valid_invoice_token( $token ) ) {
			return null;
		}
		$config = RequestService::config();
		$match = null;
		foreach ( $config['environments'] ?? array() as $environment => $settings ) {
			foreach ( $settings['keys'] ?? array() as $id => $key ) {
				if ( ! is_string( $key ) || strlen( $key ) < 32 ) {
					continue;
				}
				$row = $wpdb->get_row(
					$wpdb->prepare(
						self::SELECT_GRANT . " WHERE g.environment = %s AND g.token_key_id = %s AND g.token_digest = %s AND g.type = 'invoice_link'",
						$wpdb->prefix . 'onzp_requests', $wpdb->prefix . 'onzp_request_access_grants', $environment, (string) $id, hash_hmac( 'sha256', $token, $key )
					),
					ARRAY_A
				);
				if ( $wpdb->last_error || ( $row && $match ) ) {
					// The URL carries no environment. Ambiguous credentials must fail closed.
					return null;
				}
				$match = $row ?: $match;
			}
		}
		$now = RequestTerms::current_time();
		if ( ! $match || ! self::valid_source( $match, $config ) || 'active' !== self::status( $match, $now ) ) {
			return null;
		}
		$expires = strtotime( $now . 'Z' ) + self::SESSION_TTL;
		$session = $expires . '.' . bin2hex( random_bytes( 16 ) );
		return array(
			'locator' => $match['request_id'],
			'cookie'  => array(
				'name'    => self::COOKIE_PREFIX . $match['request_id'],
				'value'   => $session . '.' . self::signature( $match, $session, self::key( $match, $config ) ),
				'options' => array( 'expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ),
			),
		);
	}

	/**
	 * Read a fresh payer view on HTTPS. Callers handling financial submissions must also validate
	 * access under the attempt claim lock. Display authorization alone grants no permission to pay.
	 */
	public static function payer_view( $locator, array $cookies ): array {
		global $wpdb;
		if ( ! is_string( $locator ) || ! preg_match( '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $locator ) ) {
			return array();
		}
		$config = RequestService::config();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				self::SELECT_GRANT . ' WHERE r.request_id = %s',
				$wpdb->prefix . 'onzp_requests', $wpdb->prefix . 'onzp_request_access_grants', $locator
			),
			ARRAY_A
		);
		if ( ! $row || ! self::valid_source( $row, $config ) ) {
			return array();
		}
		$now = RequestTerms::current_time();
		if ( 'invoice_link' === $row['type'] ) {
			$key = self::key( $row, $config );
			$cookie = $cookies[ self::COOKIE_PREFIX . $locator ] ?? null;
			if ( ! is_string( $key ) || strlen( $key ) < 32 || ! is_string( $cookie ) ||
				! preg_match( '/\A(([1-9][0-9]{0,11})\.[0-9a-f]{32})\.([0-9a-f]{64})\z/', $cookie, $parts ) ||
				(int) $parts[2] <= strtotime( $now . 'Z' ) || ! hash_equals( self::signature( $row, $parts[1], $key ), $parts[3] ) ) {
				return array();
			}
		} elseif ( get_current_user_id() < 1 || get_current_user_id() !== (int) $row['user_id'] ) {
			return array();
		}

		$status = self::status( $row, $now );
		$fields = array( 'reference', 'locale' );
		if ( 'active' === $status ) {
			$fields = array_merge( $fields, array( 'description', 'total_cents', 'currency', 'expires_at' ) );
		}
		return array_intersect_key( $row, array_flip( $fields ) ) + array( 'access_status' => $status );
	}

	private static function key( array $row, array $config ): ?string {
		$key = $config['environments'][ $row['environment'] ]['keys'][ $row['token_key_id'] ] ?? null;
		return is_string( $key ) ? $key : null;
	}

	private static function signature( array $row, string $session, string $key ): string {
		// Bind host, site, environment and the exact credential, including when a key is rotated.
		$data = array( 'onzp-checkout-v1', home_url( '/', 'https' ), get_current_blog_id(), $row['environment'], $row['request_id'], $row['token_digest'], $session );
		return hash_hmac( 'sha256', implode( "\0", $data ), $key );
	}

	private static function valid_source( array $row, array $config ): bool {
		$binding = $config['sources'][ $row['source'] ] ?? array();
		$transport = match ( $row['type'] ) {
			'invoice_link' => 'rest',
			'wp_user'      => 'php',
			default        => null,
		};
		return null !== $transport && $transport === ( $binding['transport'] ?? null ) &&
			$row['environment'] === ( $binding['environment'] ?? null ) &&
			isset( $config['environments'][ $row['environment'] ] );
	}

	private static function status( array $row, string $now ): string {
		if ( null !== $row['revoked_at'] ) {
			return 'revoked';
		}
		return RequestTerms::expired( $row['expires_at'], $now ) ? 'expired' : 'active';
	}
}
