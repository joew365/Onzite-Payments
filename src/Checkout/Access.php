<?php
namespace Onzite\Payments\Checkout;

use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Providers\Redsys\Mode;
use Onzite\Payments\Payments\ReceiptStore;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Requests\RequestTerms;
use Onzite\Payments\Storage\Connection;

final class Access {
	private const COOKIE_PREFIX = '__Host-onz-payments-';
	private const SESSION_TTL = 8 * HOUR_IN_SECONDS;
	private const SELECT_GRANT = 'SELECT r.request_id, r.environment, r.source, r.reference, r.description,
		r.total_cents, r.currency, r.expires_at, r.locale, r.submission_generation, r.collection_mode,
		g.type, g.user_id, g.token_key_id, g.token_digest, g.revoked_at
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
						$wpdb->prefix . 'onz_payments_requests', $wpdb->prefix . 'onz_payments_access_grants', $environment, (string) $id, hash_hmac( 'sha256', $token, $key )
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
		if ( ! self::valid_locator( $locator ) ) {
			return array();
		}
		$config = RequestService::config();
		$row = $wpdb->get_row( self::grant_sql( $locator ), ARRAY_A );
		$view = $row ? self::authorized_view( $row, $config, $cookies ) : array();
		try {
			return $view ? self::payment_view( $wpdb->dbh, $row, $view ) : ReturnStatus::view( $locator, $cookies );
		} catch ( \Throwable ) {
			return array( 'access_status' => 'unavailable' );
		}
	}

	/** Apply the same financial projection to an authorized page read or a repeated Pay. */
	public static function payment_view( \mysqli $db, array $row, array $view ): array {
		$status = ReceiptStore::projection( $db, $row, $view['access_status'] );
		if ( 'contact_support' === $status['checkout_action'] ) {
			return array( 'access_status' => 'support', 'locale' => $row['locale'], 'environment' => $row['environment'] );
		}
		if ( 'show_receipt' === $status['checkout_action'] ) {
			$fields = array_flip( array( 'amount_cents', 'merchant_order', 'verified_at', 'paid_at', 'authorization_code' ) );
			return array( 'access_status' => 'receipt', 'locale' => $row['locale'], 'environment' => $row['environment'], 'reference' => $row['reference'],
				'receipts' => array_map( static fn( $p ) => array_intersect_key( $p, $fields ), $status['payments'] ) );
		}
		if ( 'wait' === $status['checkout_action'] ) {
			return array( 'access_status' => 'pending', 'locale' => $row['locale'], 'environment' => $row['environment'] );
		}
		// This release collects only the full amount. A partial receipt requires review.
		if ( 'partially_paid' === $status['collection_status'] ) {
			return array( 'access_status' => 'support', 'locale' => $row['locale'], 'environment' => $row['environment'] );
		}
		if ( 'retry_or_abort' === $status['checkout_action'] ) {
			$result = array( 'access_status' => 'retry_or_abort', 'locale' => $row['locale'], 'environment' => $row['environment'] );
			if ( isset( $view['submission'] ) ) {
				$result['form_url'] = $view['form_url'];
				$result['decision_key'] = hash_hmac( 'sha256', 'retry-or-abort:' . $view['submission'], wp_salt( 'nonce' ) );
			}
			return $result;
		}
		return $view;
	}

	public static function valid_locator( $locator ): bool {
		return is_string( $locator ) && wp_is_uuid( $locator, 4 );
	}

	public static function grant_sql( string $locator ): string {
		global $wpdb;
		return $wpdb->prepare( self::SELECT_GRANT . ' WHERE r.request_id = %s',
			$wpdb->prefix . 'onz_payments_requests', $wpdb->prefix . 'onz_payments_access_grants', $locator );
	}

	/** Use the same authorization on display and against the locked request and grant at submission. */
	public static function authorized_view( array $row, array $config, array $cookies ): array {
		if ( ! self::valid_source( $row, $config ) ) {
			return array();
		}
		$now = RequestTerms::current_time();
		if ( 'invoice_link' === $row['type'] ) {
			$key = self::key( $row, $config );
			$cookie = $cookies[ self::COOKIE_PREFIX . $row['request_id'] ] ?? null;
			if ( ! is_string( $key ) || strlen( $key ) < 32 || ! is_string( $cookie ) ||
				! preg_match( '/\A(([1-9][0-9]{0,11})\.[0-9a-f]{32})\.([0-9a-f]{64})\z/', $cookie, $parts ) ||
				(int) $parts[2] <= strtotime( $now . 'Z' ) || ! hash_equals( self::signature( $row, $parts[1], $key ), $parts[3] ) ) {
				return array();
			}
		} elseif ( get_current_user_id() < 1 || get_current_user_id() !== (int) $row['user_id'] ) {
			return array();
		}

		$status = self::status( $row, $now );
		$fields = array( 'reference', 'locale', 'environment' );
		if ( 'active' === $status ) {
			$fields = array_merge( $fields, array( 'description', 'total_cents', 'currency', 'expires_at' ) );
		}
		$view = array_intersect_key( $row, array_flip( $fields ) ) + array( 'access_status' => $status );
		if ( 'active' === $status ) {
			$view['form_url'] = add_query_arg( 'r', $row['request_id'], RequestService::checkout_base( $config ) );
			$session = $cookie ?? wp_get_session_token();
			if ( '' !== $session ) {
				$view += self::form_context( $row, $config, $session );
			}
		}
		return $view;
	}

	/** A session-bound MAC doubles as CSRF protection. The browser never supplies payable terms. */
	private static function form_context( array $row, array $config, string $session ): array {
		$language = Texts::language( $row['locale'] );
		$merchant = $config['checkout_merchant'] ?? array();
		$resolved = Documents::resolve( $language, $merchant );
		$ack = Disclosure::evidence( $resolved, $language, RequestService::checkout_base( $config ) ?? '' );
		$ack['policy_version'] = $merchant['policy_version'] ?? '';
		$payer = hash_hmac( 'sha256', $session, wp_salt( 'auth' ) );
		$terminal = Checkout::terminal( $config, $row['environment'] );
		try {
			$mode = Mode::current();
		} catch ( \Throwable ) {
			// A mode storage problem must not hide an existing receipt or pending order.
			$mode = array( 'environment' => '', 'revision' => 'unavailable' );
		}
		$limit = $config['environments'][ $row['environment'] ]['merchant_limit'] ?? null;
		return array(
			'payer_digest' => $payer, 'acknowledgement' => $ack,
			'mode_revision' => $mode['revision'],
			'submission' => self::submission_key( $row, $payer, $language, $ack, $mode['revision'] ),
			'configured' => $resolved['valid'] && isset( $ack['documents']['terms'] ) && Mode::allows( $mode, $row['environment'], $terminal ) &&
				is_int( $limit ) && (int) $row['total_cents'] >= 1 && (int) $row['total_cents'] <= $limit &&
				'EUR' === $row['currency'] && 'full' === $row['collection_mode'],
		);
	}

	private static function submission_key( array $row, string $payer, string $language, array $ack, ?string $revision = null ): string {
		$terms = array( get_current_blog_id(), $row['request_id'], $row['environment'], $row['type'], $row['user_id'],
			$row['reference'], $row['description'], $row['total_cents'], $row['currency'], $row['expires_at'],
			(string) $row['submission_generation'], $language, $ack, $payer );
		// Null reconstructs a pre-upgrade spent key only. Every new form includes the mode revision.
		if ( null !== $revision ) {
			$terms[] = $revision;
		}
		return hash_hmac( 'sha256', wp_json_encode( $terms ), wp_salt( 'nonce' ) );
	}

	/** Check under the request lock, after authorizing the current grant and payer session. */
	public static function spent_submission( \mysqli $db, array $row, string $payer, string $submission ): bool {
		global $wpdb;
		$attempts = Connection::query( $db, $wpdb->prepare(
			'SELECT submission_digest, generation, locale, acknowledgement FROM %i
				WHERE request_id = %s AND payer_digest = %s AND (submission_digest = %s OR submission_digest IS NULL)',
			$wpdb->prefix . 'onz_payments_attempts', $row['request_id'], $payer, hash( 'sha256', $submission )
		) );
		foreach ( $attempts as $attempt ) {
			if ( null !== $attempt['submission_digest'] ) {
				return true;
			}
			// Pre-v6 claims retain the immutable request terms and the exact displayed policy.
			$row['submission_generation'] = $attempt['generation'];
			$ack = json_decode( $attempt['acknowledgement'], true );
			if ( is_array( $ack ) && hash_equals( self::submission_key( $row, $payer, $attempt['locale'], $ack ), $submission ) ) {
				return true;
			}
		}
		return false;
	}

	/** Use an absolute policy URI that WordPress can render as the same browser destination. */
	private static function policy_url( mixed $value ): string {
		if ( ! is_string( $value ) || false === filter_var( $value, FILTER_VALIDATE_URL ) || str_contains( $value, '\\' ) ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) ||
			isset( $parts['pass'] ) || 0 === ( $parts['port'] ?? 443 ) ) {
			return '';
		}
		$url = sanitize_url( $value, array( 'https' ) );
		// Store the URI, never HTML entities. Refuse ambiguous, already HTML-encoded configuration.
		return html_entity_decode( esc_url( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $url ? $url : '';
	}

	private static function key( array $row, array $config ): ?string {
		$key = $config['environments'][ $row['environment'] ]['keys'][ $row['token_key_id'] ] ?? null;
		return is_string( $key ) ? $key : null;
	}

	private static function signature( array $row, string $session, string $key ): string {
		// Bind host, site, environment and the exact credential, including when a key is rotated.
		$data = array( 'onz-payments-checkout-v1', home_url( '/', 'https' ), get_current_blog_id(), $row['environment'], $row['request_id'], $row['token_digest'], $session );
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
