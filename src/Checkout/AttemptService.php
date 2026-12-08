<?php
namespace Onzite\Payments\Checkout;

use mysqli;
use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use RuntimeException;

final class AttemptService {
	public static function start( $locator, array $cookies, array $form ): array {
		global $wpdb;
		if ( ! Access::valid_locator( $locator ) ) {
			return array( 'status' => 403 );
		}
		$db = $wpdb->dbh;
		if ( ! $db instanceof mysqli || Schema::VERSION !== (int) get_option( 'onzp_schema_version' ) ) {
			return array( 'status' => 503 );
		}
		$transaction = false;
		try {
			// wpdb may reconnect and retry an individual write. Keep every claim operation on this connection.
			Connection::query( $db, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
			$transaction = $db->begin_transaction();
			if ( ! $transaction ) {
				return array( 'status' => 503 );
			}
			$row = Connection::query( $db, Access::grant_sql( $locator ) . ' FOR UPDATE' )->fetch_assoc();
			$config = RequestService::config();
			$url = RequestService::checkout_base( $config );
			if ( ! $url ) {
				return array( 'status' => 503 );
			}
			$view = $row ? Access::authorized_view( $row, $config, $cookies ) : array();
			if ( 'active' !== ( $view['access_status'] ?? null ) || ! isset( $view['submission'] ) ) {
				return array( 'status' => 403 );
			}
			$attempts = $wpdb->prefix . 'onzp_attempts';
			// Any prior handoff blocks a new start until a later workflow proves final closure.
			$existing = Connection::query( $db, $wpdb->prepare( 'SELECT attempt_id FROM %i WHERE request_id = %s LIMIT 1', $attempts, $locator ) );
			if ( $existing->num_rows ) {
				return array( 'status' => 200, 'view' => array( 'access_status' => 'pending', 'locale' => $view['locale'] ) );
			}
			if ( ! $view['configured'] ) {
				return array( 'status' => 503, 'view' => $view );
			}
			if ( ! is_string( $form['submission'] ?? null ) || ! hash_equals( $view['submission'], $form['submission'] ) ) {
				return array( 'status' => 403 );
			}
			$email = $form['email'] ?? null;
			$comment = $form['comment'] ?? '';
			if ( '1' !== ( $form['ack'] ?? null ) || ! is_string( $email ) || strlen( $email ) > 254 || ! is_email( $email ) ||
				! is_string( $comment ) || strlen( $comment ) > 2000 || ! preg_match( '/\A.{0,500}\z/us', $comment ) ||
				preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $comment ) || strip_tags( $comment ) !== $comment ) {
				return array( 'status' => 422, 'view' => $view + array( 'invalid' => true ) );
			}
			$terminal = Checkout::terminal( $config, $row['environment'] );
			$limit = $config['environments'][ $row['environment'] ]['merchant_limit'] ?? null;
			if ( ! $terminal || ! is_int( $limit ) || (int) $row['total_cents'] < 1 || (int) $row['total_cents'] > $limit ||
				'EUR' !== $row['currency'] || 'full' !== $row['collection_mode'] ) {
				return array( 'status' => 503 );
			}
			if ( ! self::allow_start( $db, $view['payer_digest'], $config['checkout_limits'] ?? array() ) ) {
				return array( 'status' => 429, 'view' => array( 'access_status' => 'limited', 'locale' => $row['locale'] ) );
			}
			$language = Texts::language( $row['locale'] );
			$id = wp_generate_uuid4();
			Connection::query( $db, $wpdb->prepare(
				"INSERT INTO %i (attempt_id, request_id, generation, payer_digest, reference, amount_cents, currency, locale,
					email, customer_comment, acknowledgement, created_at, state, provider, environment, merchant, terminal, key_id, signature_version)
				VALUES (%s, %s, %d, %s, %s, %d, %s, %s, %s, %s, %s, UTC_TIMESTAMP(), 'pending', 'redsys', %s, %s, %s, %s, %s)",
				$attempts, $id, $locator, $row['submission_generation'], $view['payer_digest'], $row['reference'], $row['total_cents'],
				$row['currency'], $language, $email, $comment, wp_json_encode( $view['acknowledgement'] ), $row['environment'],
				$terminal['merchant'], $terminal['terminal'], $terminal['key_id'], Checkout::VERSION
			) );
			$sequence = (int) $db->insert_id;
			if ( $sequence < 1 || $sequence > 99999999 ) {
				return array( 'status' => 503 );
			}
			$order = $terminal['order_prefix'] . sprintf( '%08d', $sequence );
			Connection::query( $db, $wpdb->prepare( 'UPDATE %i SET merchant_order = %s WHERE attempt_id = %s', $attempts, $order, $id ) );
			// Signing is local. No browser receives these fields unless commit succeeds.
			$handoff = Checkout::handoff( $row, $terminal, $order, $url, $language );
			if ( ! $db->commit() ) {
				return array( 'status' => 503 );
			}
			$transaction = false;
			return array( 'status' => 200, 'handoff' => $handoff );
		} catch ( RuntimeException $error ) {
			return array( 'status' => 503 );
		} finally {
			if ( $transaction ) {
				try {
					$db->rollback();
				} catch ( RuntimeException ) {
					// Disconnect rolls back uncommitted writes. A lost commit acknowledgement stays unresolved.
				}
			}
		}
	}

	/** Charge a ten-minute quota only if the payable attempt commits. Ignore forwarded IP headers. */
	private static function allow_start( mysqli $db, string $payer, array $limits ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'onzp_start_limits';
		$window = intdiv( time(), 600 ) * 600;
		Connection::query( $db, $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d ORDER BY window_start LIMIT 10', $table, $window ) );
		$address = inet_pton( $_SERVER['REMOTE_ADDR'] ?? '' );
		$buckets = array( 'ip' => $address ?: 'unknown', 'payer' => $payer );
		foreach ( $buckets as $scope => $value ) {
			$maximum = $limits[ $scope ] ?? ( 'ip' === $scope ? 120 : 10 );
			if ( ! is_int( $maximum ) || $maximum < 1 ) {
				return false;
			}
			$bucket = hash_hmac( 'sha256', $scope . ':' . $value, wp_salt( 'auth' ) );
			Connection::query( $db, $wpdb->prepare(
				'INSERT INTO %i (bucket, window_start, starts) VALUES (%s, %d, 1) ON DUPLICATE KEY UPDATE starts = starts + 1',
				$table, $bucket, $window
			) );
			$count = Connection::query( $db, $wpdb->prepare( 'SELECT starts FROM %i WHERE bucket = %s AND window_start = %d', $table, $bucket, $window ) )->fetch_row();
			if ( (int) $count[0] > $maximum ) {
				return false;
			}
		}
		return true;
	}
}
