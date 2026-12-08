<?php
namespace Onzite\Payments\Requests;

use mysqli;
use mysqli_sql_exception;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use RuntimeException;
use WP_Error;

final class RequestService {
	public static function config(): array {
		return (array) apply_filters( 'onzite_payments_registration_config', array() );
	}

	public static function forbidden(): WP_Error {
		return new WP_Error( 'forbidden', 'This payment request operation is forbidden.', array( 'status' => 403 ) );
	}

	private static function unavailable(): WP_Error {
		return new WP_Error( 'temporarily_unavailable', 'Payment requests are temporarily unavailable.', array( 'status' => 503 ) );
	}

	private static function conflict(): WP_Error {
		return new WP_Error( 'request_conflict', 'Request key or token already identifies different terms.', array( 'status' => 409 ) );
	}

	private static function source_binding( array $config, string $source, string $transport, string $operation ): array|WP_Error {
		$binding = $config['sources'][ $source ] ?? array();
		if ( ! preg_match( '/\A[a-z][a-z0-9_-]{0,99}\z/', $source ) ||
			$transport !== ( $binding['transport'] ?? null ) ||
			! in_array( $operation, $binding['operations'] ?? array(), true ) ||
			( 'rest' === $transport && get_current_user_id() !== ( $binding['user_id'] ?? null ) ) ) {
			return self::forbidden();
		}
		return $binding;
	}

	/** Return a receipt and creation flag shared by the PHP and HTTP façades. */
	public function register( string $source, string $transport, array $input ): array|WP_Error {
		global $wpdb;
		$config = self::config();
		$binding = self::source_binding( $config, $source, $transport, 'register' );
		if ( is_wp_error( $binding ) ) {
			return $binding;
		}
		$terms = RequestTerms::normalize( $input, $transport );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$access = $terms['access'];
		unset( $terms['access'] );
		if ( 'php' === $transport ) {
			$eligible = $binding['eligible'] ?? null;
			if ( ! get_userdata( $access['user_id'] ) || ! is_callable( $eligible ) || ! $eligible( $access['user_id'] ) ) {
				return self::forbidden();
			}
		}

		$environment = $binding['environment'] ?? '';
		$settings = $config['environments'][ $environment ] ?? array();
		$limit = $settings['merchant_limit'] ?? null;
		if ( ! in_array( $environment, array( 'sandbox', 'production' ), true ) || ! is_int( $limit ) || $limit < 1 ||
			(int) get_option( 'onzp_schema_version' ) !== Schema::VERSION ) {
			return self::unavailable();
		}

		$db = $wpdb->dbh;
		if ( ! $db instanceof mysqli ) {
			return self::unavailable();
		}
		$requests = $wpdb->prefix . 'onzp_requests';
		$grants = $wpdb->prefix . 'onzp_request_access_grants';
		$key = $terms['source_request_id'];
		$lookup = $wpdb->prepare(
			'SELECT r.*, g.type, g.user_id, g.token_key_id, g.token_digest FROM %i r
			LEFT JOIN %i g ON r.request_id = g.request_id
			WHERE r.environment = %s AND r.source = %s AND r.source_request_id = %s',
			$requests, $grants, $environment, $source, $key
		);

		$lock = null;
		$transaction = false;
		try {
			$digests = array();
			$active_key = null;
			if ( 'invoice_link' === $access['type'] ) {
				$active_key = $settings['active_key'] ?? null;
				foreach ( $settings['keys'] ?? array() as $id => $secret ) {
					if ( ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', (string) $id ) || ! is_string( $secret ) || strlen( $secret ) < 32 ) {
						return self::unavailable();
					}
					$digests[ $id ] = hash_hmac( 'sha256', $access['token'], $secret );
				}
				if ( ! is_string( $active_key ) || ! isset( $digests[ $active_key ] ) ) {
					return self::unavailable();
				}

				// One lock per table and environment serializes token reuse checks across key versions.
				$name = 'onzp:' . substr( hash( 'sha256', DB_NAME . ':' . $grants . ':' . $environment ), 0, 59 );
				$acquired = Connection::query( $db, $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) )->fetch_row();
				if ( '1' !== (string) $acquired[0] ) {
					return self::unavailable();
				}
				$lock = $name;
			}

			$existing = Connection::query( $db, $lookup )->fetch_assoc();
			if ( $existing ) {
				return self::replay( $existing, $terms, $access, $digests );
			}
			if ( RequestTerms::expired( $terms['expires_at'], RequestTerms::current_time() ) ||
				$terms['total_cents'] > $limit ) {
				return RequestTerms::invalid();
			}

			if ( $digests ) {
				$used_keys = Connection::query( $db, $wpdb->prepare( 'SELECT DISTINCT token_key_id FROM %i WHERE environment = %s AND token_key_id IS NOT NULL', $grants, $environment ) );
				foreach ( $used_keys as $used_key ) {
					if ( ! isset( $digests[ $used_key['token_key_id'] ] ) ) {
						return self::unavailable();
					}
				}
				foreach ( $digests as $id => $digest ) {
					$duplicate = Connection::query( $db, $wpdb->prepare( 'SELECT request_id FROM %i WHERE environment = %s AND token_key_id = %s AND token_digest = %s', $grants, $environment, (string) $id, $digest ) );
					if ( $duplicate->num_rows ) {
						return self::conflict();
					}
				}
			}

			$request_id = wp_generate_uuid4();
			// Pin the connection for the entire transaction. wpdb can reconnect and retry individual writes.
			if ( ! $db->begin_transaction() ) {
				return self::unavailable();
			}
			$transaction = true;
			Connection::query( $db, $wpdb->prepare(
				'INSERT INTO %i (request_id, environment, source, source_request_id, reference, total_cents, currency, expires_at, description, locale, collection_mode)
				 VALUES (%s, %s, %s, %s, %s, %d, %s, %s, %s, %s, %s)',
				$requests, $request_id, $environment, $source, $key, $terms['reference'], $terms['total_cents'],
				$terms['currency'], $terms['expires_at'], $terms['description'], $terms['locale'], $terms['collection_mode']
			) );
			$grant_query = $digests
				? $wpdb->prepare( 'INSERT INTO %i (request_id, environment, type, token_key_id, token_digest) VALUES (%s, %s, %s, %s, %s)', $grants, $request_id, $environment, $access['type'], $active_key, $digests[ $active_key ] )
				: $wpdb->prepare( 'INSERT INTO %i (request_id, environment, type, user_id) VALUES (%s, %s, %s, %d)', $grants, $request_id, $environment, $access['type'], $access['user_id'] );
			Connection::query( $db, $grant_query );
			if ( ! $db->commit() ) {
				return self::unavailable();
			}
			$transaction = false;
			return self::receipt( $request_id, $key, true );
		} catch ( mysqli_sql_exception|RuntimeException $error ) {
			if ( 1062 === $error->getCode() && $transaction ) {
				try {
					if ( $db->rollback() ) {
						$transaction = false;
						$winner = Connection::query( $db, $lookup )->fetch_assoc();
						return $winner ? self::replay( $winner, $terms, $access, $digests ) : self::conflict();
					}
				} catch ( mysqli_sql_exception|RuntimeException ) {
					return self::unavailable();
				}
			}
			return self::unavailable();
		} finally {
			try {
				if ( $transaction ) {
					$db->rollback();
				}
				if ( null !== $lock ) {
					Connection::query( $db, $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				}
			} catch ( mysqli_sql_exception|RuntimeException ) {
				// A disconnected session will release its lock and roll back uncommitted writes.
			}
		}
	}

	/** Read source status, close the grant, or issue a same-site handoff for its current WP user. */
	public function access( $source, string $transport, $key, string $operation ): array|string|WP_Error {
		global $wpdb;
		if ( ! is_string( $source ) || ! RequestTerms::valid_key( $key ) ) {
			return RequestTerms::invalid();
		}
		$config = self::config();
		$binding = self::source_binding( $config, $source, $transport, $operation );
		if ( is_wp_error( $binding ) ) {
			return $binding;
		}
		$current_user = get_current_user_id();
		if ( 'checkout' === $operation && 0 === $current_user ) {
			return self::forbidden();
		}
		$environment = $binding['environment'] ?? '';
		$db = $wpdb->dbh;
		if ( ! in_array( $environment, array( 'sandbox', 'production' ), true ) || ! isset( $config['environments'][ $environment ] ) ||
			(int) get_option( 'onzp_schema_version' ) !== Schema::VERSION || ! $db instanceof mysqli ) {
			return self::unavailable();
		}
		$grants = $wpdb->prefix . 'onzp_request_access_grants';
		try {
			$row = Connection::query(
				$db,
				$wpdb->prepare(
					'SELECT r.request_id, r.source_request_id, r.reference, r.currency, r.total_cents, r.expires_at,
						g.type, g.user_id, g.revoked_at,
						EXISTS (SELECT 1 FROM %i a WHERE a.request_id = r.request_id AND a.state = %s) AS unresolved FROM %i r
					LEFT JOIN %i g ON r.request_id = g.request_id AND r.environment = g.environment
					WHERE r.environment = %s AND r.source = %s AND r.source_request_id = %s',
					$wpdb->prefix . 'onzp_attempts', 'pending', $wpdb->prefix . 'onzp_requests', $grants, $environment, $source, $key
				)
			)->fetch_assoc();
			if ( ! $row ) {
				return new WP_Error( 'request_not_found', 'No accessible payment request was found.', array( 'status' => 404 ) );
			}
			if ( null === $row['type'] ) {
				return self::unavailable();
			}
			$now = RequestTerms::current_time();
			if ( 'revoke' === $operation && null === $row['revoked_at'] ) {
				// Compare and set in one statement so concurrent revokes preserve the first timestamp.
				Connection::query(
					$db,
					$wpdb->prepare(
						'UPDATE %i SET revoked_at = %s WHERE request_id = %s AND environment = %s AND revoked_at IS NULL',
						$grants, str_replace( 'T', ' ', substr( $now, 0, 19 ) ), $row['request_id'], $environment
					)
				);
				// A claim may have committed between our first read and the grant update.
				$row['unresolved'] = Connection::query( $db, $wpdb->prepare(
					"SELECT 1 FROM %i WHERE request_id = %s AND state = 'pending' LIMIT 1",
					$wpdb->prefix . 'onzp_attempts', $row['request_id']
				) )->num_rows;
			}
			$access = 'active';
			if ( 'revoke' === $operation || null !== $row['revoked_at'] ) {
				$access = 'revoked';
			} elseif ( RequestTerms::expired( $row['expires_at'], $now ) ) {
				$access = 'expired';
			}
			if ( 'checkout' === $operation ) {
				if ( 'wp_user' !== $row['type'] || $current_user !== (int) $row['user_id'] || 'active' !== $access ) {
					return self::forbidden();
				}
				$url = self::checkout_base( $config );
				return $url ? add_query_arg( 'r', $row['request_id'], $url ) : self::unavailable();
			}
			return self::status( $row, $access );
		} catch ( mysqli_sql_exception|RuntimeException ) {
			return self::unavailable();
		}
	}

	private static function status( array $row, string $access ): array {
		$total = (int) $row['total_cents'];
		$pending = (bool) $row['unresolved'];
		return array(
			'request_id'             => $row['request_id'],
			'source_request_id'      => $row['source_request_id'],
			'reference'              => $row['reference'],
			'currency'               => $row['currency'],
			'total_cents'            => $total,
			'paid_cents'             => 0,
			'outstanding_cents'      => $total,
			'excess_cents'           => 0,
			'collection_status'      => 'unpaid',
			'access_status'          => $access,
			'has_unresolved_attempt' => $pending,
			'next_check_at'          => null,
			'checkout_action'        => $pending ? 'wait' : ( 'active' === $access ? 'show_form' : 'closed' ),
			'payments'               => array(),
		);
	}

	/** Validate the shared checkout destination for both payer entry points. */
	public static function checkout_base( array $config ): ?string {
		$url = $config['checkout_url'] ?? null;
		if ( ! is_string( $url ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return null;
		}
		$page = wp_parse_url( $url );
		$home = wp_parse_url( home_url( '/', 'https' ) );
		if ( 'https' !== ( $page['scheme'] ?? null ) || empty( $page['host'] ) ||
			0 !== strcasecmp( $page['host'], $home['host'] ?? '' ) ||
			( $page['port'] ?? 443 ) !== ( $home['port'] ?? 443 ) ||
			isset( $page['user'] ) || isset( $page['pass'] ) || isset( $page['fragment'] ) ) {
			return null;
		}
		wp_parse_str( $page['query'] ?? '', $query );
		if ( array_intersect( array_keys( $query ), array( 'r', 'rt', 'token' ) ) ) {
			return null;
		}
		return $url;
	}

	private static function replay( array $existing, array $terms, array $access, array $digests ): array|WP_Error {
		if ( null === $existing['type'] ) {
			return self::unavailable();
		}
		// Before Task 3, registration mapped every language outside this fixed set to en.
		// A stored en is ambiguous, so apply that old rule only for comparison with en.
		if ( 'en' === $existing['locale'] && ! in_array( $terms['locale'], array( 'en', 'sv', 'de' ), true ) ) {
			$terms['locale'] = 'en';
		}
		foreach ( $terms as $field => $value ) {
			if ( (string) $value !== (string) $existing[ $field ] ) {
				return self::conflict();
			}
		}
		if ( $existing['type'] !== $access['type'] ) {
			return self::conflict();
		}
		if ( 'invoice_link' === $access['type'] ) {
			$digest = $digests[ $existing['token_key_id'] ] ?? null;
			if ( null === $digest || null === $existing['token_digest'] ) {
				return self::unavailable();
			}
			if ( ! hash_equals( $existing['token_digest'], $digest ) ) {
				return self::conflict();
			}
		} elseif ( (int) $existing['user_id'] !== $access['user_id'] ) {
			return self::conflict();
		}
		return self::receipt( $existing['request_id'], $existing['source_request_id'], false );
	}

	private static function receipt( string $id, string $key, bool $created ): array {
		return array( 'receipt' => array( 'request_id' => $id, 'source_request_id' => $key ), 'created' => $created );
	}
}
