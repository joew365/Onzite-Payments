<?php
namespace Onzite\Payments\Checkout;

use mysqli;
use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Providers\Redsys\Configuration;
use Onzite\Payments\Providers\Redsys\Mode;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use RuntimeException;

final class AttemptService {
	/**
	 * Recheck the payer and claim one order under the request lock.
	 * Only a committed claim returns a handoff. A repeated submission can
	 * return a status view without creating another order or redirect.
	 */
	public static function start( $locator, array $cookies, array $form ): array {
		global $wpdb;
		if ( ! Access::valid_locator( $locator ) ) {
			return array( 'status' => 403 );
		}
		$db = $wpdb->dbh;
		if ( ! $db instanceof mysqli || Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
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
			$attempts = $wpdb->prefix . 'onz_payments_attempts';
			$current = Access::payment_view( $db, $row, $view );
			if ( array_key_exists( 'action', $form ) ) {
				if ( ! in_array( $form['action'], array( 'retry', 'abort' ), true ) || ! isset( $current['decision_key'] ) ||
					! is_string( $form['decision_key'] ?? null ) || ! hash_equals( $current['decision_key'], $form['decision_key'] ) ) {
					return array( 'status' => 403 );
				}
				if ( 'retry' === $form['action'] && ! $view['configured'] ) {
					return array( 'status' => 503 );
				}
				$result = self::decide( $db, $row, $config, $cookies, $form['action'], $view['payer_digest'] );
				if ( ! $db->commit() ) {
					return array( 'status' => 503 );
				}
				$transaction = false;
				return array( 'status' => 200, 'view' => $result );
			}
			$submission = $form['submission'] ?? null;
			if ( ! is_string( $submission ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $submission ) ) {
				return array( 'status' => 403 );
			}
			$current_key = hash_equals( $view['submission'], $submission );
			if ( ! $current_key && ! Access::spent_submission( $db, $row, $view['payer_digest'], $submission ) ) {
				return array( 'status' => 403 );
			}
			if ( ! $current_key || 'active' !== $current['access_status'] ) {
				// A repeated Pay can report the closed attempt or a later settlement. Only a
				// fresh visit or explicit retry decision may supply another actionable form.
				if ( in_array( $current['access_status'], array( 'active', 'retry_or_abort' ), true ) ) {
					$current = array( 'access_status' => 'unpaid', 'locale' => $row['locale'], 'environment' => $row['environment'] );
				}
				return array( 'status' => 200, 'view' => $current );
			}
			if ( ! $view['configured'] ) {
				return array( 'status' => 503, 'view' => $view );
			}
			$email = $form['email'] ?? null;
			$comment = $form['comment'] ?? '';
			$ack = $view['acknowledgement'];
			$accepted = 'hidden' !== $ack['mode'] && '1' === ( $form['ack'] ?? null );
			$valid_choice = match ( $ack['mode'] ) {
				'required' => $accepted,
				'optional' => $accepted || ! array_key_exists( 'ack', $form ),
				'hidden'   => true,
				default    => false,
			};
			if ( ! $valid_choice || ! is_string( $email ) || strlen( $email ) > 254 || ! is_email( $email ) ||
				! is_string( $comment ) || strlen( $comment ) > 2000 || ! preg_match( '/\A.{0,500}\z/us', $comment ) ||
				preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $comment ) || strip_tags( $comment ) !== $comment ) {
				return array( 'status' => 422, 'view' => $view + array( 'invalid' => true, 'acknowledged' => $accepted ) );
			}
			$ack['response'] = 'hidden' === $ack['mode'] ? 'not_shown' : ( $accepted ? 'accepted' : 'unchecked' );
			$ack['submitted_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
			$evidence = wp_json_encode( $ack );
			if ( false === $evidence || strlen( $evidence ) > 65535 ) {
				return array( 'status' => 503 );
			}
			// Keep the sentinel lock through signing and commit. A switch back also changes revision.
			$env = $row['environment'];
			$terminal = Mode::locked_terminal( $db, $env );
			$mode = Mode::current( $db );
			if ( $mode['revision'] !== $view['mode_revision'] || ! Mode::allows( $mode, $env, $terminal ) ||
				$terminal !== Checkout::terminal( $config, $env ) ) {
				return array( 'status' => 503 );
			}
			$suffix = OrderRecovery::reserve( $db, $terminal, $env );
			if ( null === $suffix ) {
				$view['configured'] = false;
				return array( 'status' => 503, 'view' => $view );
			}
			if ( ! self::allow_start( $db, $locator, $view['payer_digest'], $config['checkout_limits'] ?? array() ) ) {
				return array( 'status' => 429, 'view' => array( 'access_status' => 'limited', 'locale' => $row['locale'], 'environment' => $row['environment'] ) );
			}
			$language = Texts::language( $row['locale'] );
			$id = wp_generate_uuid4();
			// Let InnoDB assign the shared order_sequence independently of the external series.
			$order = $terminal['order_prefix'] . sprintf( '%08d', $suffix );
			Connection::query( $db, $wpdb->prepare(
				"INSERT INTO %i (merchant_order, attempt_id, request_id, generation, payer_digest, submission_digest, reference, amount_cents, currency, locale,
					email, customer_comment, acknowledgement, created_at, state, provider, environment, merchant, terminal, key_id, signature_version, final_unpaid_evidence)
				VALUES (%s, %s, %s, %d, %s, %s, %s, %d, %s, %s, %s, %s, %s, UTC_TIMESTAMP(), 'pending', 'redsys', %s, %s, %s, %s, %s, %s)",
				$attempts, $order, $id, $locator, $row['submission_generation'], $view['payer_digest'], hash( 'sha256', $submission ), $row['reference'], $row['total_cents'],
				$row['currency'], $language, $email, $comment, $evidence, $row['environment'],
				$terminal['merchant'], $terminal['terminal'], $terminal['key_id'], Checkout::VERSION,
				wp_json_encode( Configuration::unpaid_proofs( $terminal['final_unpaid_evidence'] ?? null ) )
			) );
			// Signing is local. No browser receives these fields unless commit succeeds.
			$handoff = Checkout::handoff( $row, $terminal, $order, ReturnStatus::url( $url, $id, $row ), $language );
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

	/** Consume a closed generation under the same request lock as Pay and the signed callback. */
	private static function decide( mysqli $db, array $row, array $config, array $cookies, string $action, string $payer ): array {
		global $wpdb;
		$generation = (int) $row['submission_generation'];
		++$row['submission_generation'];
		Connection::query( $db, $wpdb->prepare( 'UPDATE %i SET submission_generation = %d WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_requests', $row['submission_generation'], $row['request_id'] ) );
		if ( 'abort' === $action ) {
			// Consuming the generation discards draft access. The immutable attempt remains for a late sale.
			return array( 'access_status' => 'aborted', 'locale' => $row['locale'], 'environment' => $row['environment'] );
		}
		$draft = Connection::query( $db, $wpdb->prepare(
			"SELECT email, customer_comment AS comment, acknowledgement FROM %i WHERE request_id = %s AND generation = %d
				AND payer_digest = %s AND state = 'failed' AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR",
			$wpdb->prefix . 'onz_payments_attempts', $row['request_id'], $generation, $payer
		) )->fetch_assoc();
		$view = Access::authorized_view( $row, $config, $cookies );
		if ( $draft && isset( $view['submission'] ) ) {
			$view['email'] = $draft['email'];
			$view['comment'] = $draft['comment'];
			$previous = json_decode( $draft['acknowledgement'], true );
			$accepted = 'accepted' === ( $previous['response'] ?? null );
			unset( $previous['response'], $previous['submitted_at'] );
			$view['acknowledged'] = $accepted && $previous === $view['acknowledgement'];
		}
		return $view;
	}

	/** Charge a ten-minute quota only if the payable attempt commits. Ignore forwarded IP headers. */
	private static function allow_start( mysqli $db, string $locator, string $payer, array $limits ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'onz_payments_start_limits';
		$window = intdiv( time(), 600 ) * 600;
		Connection::query( $db, $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d ORDER BY window_start LIMIT 10', $table, $window ) );
		$address = inet_pton( $_SERVER['REMOTE_ADDR'] ?? '' );
		$buckets = array( 'ip' => $address ?: 'unknown', 'payer' => $payer, 'request' => $locator );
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
