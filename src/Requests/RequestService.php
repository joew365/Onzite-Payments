<?php
namespace Onzite\Payments\Requests;

use mysqli;
use mysqli_sql_exception;
use RuntimeException;
use WP_Error;

final class RequestService {
	public static function config(): array {
		return (array) apply_filters( 'onzite_payments_registration_config', array() );
	}

	public static function forbidden(): WP_Error {
		return new WP_Error( 'forbidden', 'Registration is forbidden for this identity or source.', array( 'status' => 403 ) );
	}

	private static function unavailable(): WP_Error {
		return new WP_Error( 'temporarily_unavailable', 'Registration is temporarily unavailable.', array( 'status' => 503 ) );
	}

	private static function conflict(): WP_Error {
		return new WP_Error( 'request_conflict', 'Request key or token already identifies different terms.', array( 'status' => 409 ) );
	}

	/** Return a receipt and creation flag shared by the PHP and HTTP façades. */
	public function register( string $source, string $transport, array $input ): array|WP_Error {
		global $wpdb;
		$config = self::config();
		$binding = $config['sources'][ $source ] ?? array();
		if ( ! preg_match( '/\A[a-z][a-z0-9_-]{0,99}\z/', $source ) ||
			$transport !== ( $binding['transport'] ?? null ) || ! in_array( 'register', $binding['operations'] ?? array(), true ) ) {
			return self::forbidden();
		}
		if ( 'rest' === $transport && get_current_user_id() !== ( $binding['user_id'] ?? null ) ) {
			return self::forbidden();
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
			(int) get_option( 'onzp_schema_version' ) !== \Onzite\Payments\Storage\Schema::VERSION ) {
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
				$acquired = self::query( $db, $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) )->fetch_row();
				if ( '1' !== (string) $acquired[0] ) {
					return self::unavailable();
				}
				$lock = $name;
			}

			$existing = self::query( $db, $lookup )->fetch_assoc();
			if ( $existing ) {
				return self::replay( $existing, $terms, $access, $digests );
			}
			$now = sprintf( '%.6F', apply_filters( 'onzite_payments_registration_time', microtime( true ) ) );
			$current = gmdate( 'Y-m-d\TH:i:s', (int) $now ) . substr( $now, strcspn( $now, '.' ) );
			if ( strcmp( substr( $terms['expires_at'], 0, -1 ), rtrim( rtrim( $current, '0' ), '.' ) ) <= 0 ||
				$terms['total_cents'] > $limit ) {
				return RequestTerms::invalid();
			}

			if ( $digests ) {
				$used_keys = self::query( $db, $wpdb->prepare( 'SELECT DISTINCT token_key_id FROM %i WHERE environment = %s AND token_key_id IS NOT NULL', $grants, $environment ) );
				foreach ( $used_keys as $used_key ) {
					if ( ! isset( $digests[ $used_key['token_key_id'] ] ) ) {
						return self::unavailable();
					}
				}
				foreach ( $digests as $id => $digest ) {
					$duplicate = self::query( $db, $wpdb->prepare( 'SELECT request_id FROM %i WHERE environment = %s AND token_key_id = %s AND token_digest = %s', $grants, $environment, (string) $id, $digest ) );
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
			self::query( $db, $wpdb->prepare(
				'INSERT INTO %i (request_id, environment, source, source_request_id, reference, total_cents, currency, expires_at, description, locale, collection_mode)
				 VALUES (%s, %s, %s, %s, %s, %d, %s, %s, %s, %s, %s)',
				$requests, $request_id, $environment, $source, $key, $terms['reference'], $terms['total_cents'],
				$terms['currency'], $terms['expires_at'], $terms['description'], $terms['locale'], $terms['collection_mode']
			) );
			$grant_query = $digests
				? $wpdb->prepare( 'INSERT INTO %i (request_id, environment, type, token_key_id, token_digest) VALUES (%s, %s, %s, %s, %s)', $grants, $request_id, $environment, $access['type'], $active_key, $digests[ $active_key ] )
				: $wpdb->prepare( 'INSERT INTO %i (request_id, environment, type, user_id) VALUES (%s, %s, %s, %d)', $grants, $request_id, $environment, $access['type'], $access['user_id'] );
			self::query( $db, $grant_query );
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
						$winner = self::query( $db, $lookup )->fetch_assoc();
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
					self::query( $db, $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				}
			} catch ( mysqli_sql_exception|RuntimeException ) {
				// A disconnected session will release its lock and roll back uncommitted writes.
			}
		}
	}

	private static function query( mysqli $db, string $sql ): \mysqli_result|bool {
		global $wpdb;
		$result = $db->query( $wpdb->remove_placeholder_escape( $sql ) );
		if ( false === $result ) {
			throw new RuntimeException( 'Registration database query failed.', $db->errno );
		}
		return $result;
	}

	private static function replay( array $existing, array $terms, array $access, array $digests ): array|WP_Error {
		if ( null === $existing['type'] ) {
			return self::unavailable();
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
