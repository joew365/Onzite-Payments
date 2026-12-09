<?php
namespace Onzite\Payments\Payments;

use mysqli;
use Onzite\Payments\Storage\Connection;
use RuntimeException;

final class Verification {
	/** Serialize financial writes for a request before assigning receipt sequence or committing evidence. */
	public static function record( mysqli $db, array $attempt, array $signal, string $digest, string $identity, array $config ): void {
		global $wpdb;
		if ( ! $db->begin_transaction() ) {
			throw new RuntimeException( 'Cannot start verification.' );
		}
		try {
			$request = Connection::query( $db, $wpdb->prepare(
				'SELECT source, source_request_id, total_cents FROM %i WHERE request_id = %s FOR UPDATE',
				$wpdb->prefix . 'onz_payments_requests', $attempt['request_id']
			) )->fetch_assoc();
			if ( ! $request ) {
				throw new RuntimeException( 'Missing payment request.' );
			}
			$evidence = $wpdb->prefix . 'onz_payments_evidence';
			$existing = Connection::query( $db, $wpdb->prepare( 'SELECT 1 FROM %i WHERE attempt_id = %s AND digest = %s',
				$evidence, $attempt['attempt_id'], $digest ) );
			if ( ! $existing->num_rows ) {
				$outcome = $signal['outcome'];
				if ( 'final_unpaid' === $outcome ) {
					// A later matched sale remains collectible. A closure can never downgrade a receipt.
					Connection::query( $db, $wpdb->prepare( "UPDATE %i SET state = 'failed' WHERE attempt_id = %s AND state = 'pending'",
						$wpdb->prefix . 'onz_payments_attempts', $attempt['attempt_id'] ) );
				} elseif ( 'sale' === $outcome ) {
					list( $outcome, $event ) = self::sale( $db, $request, $attempt, $signal['details']['authorisationcode'], $identity );
					if ( $event ) {
						$signal['details']['payment_id'] = $event['payment_id'];
						LocalActions::enqueue( $db, $event, $config );
					}
				}
				Connection::query( $db, $wpdb->prepare(
					"INSERT INTO %i (attempt_id, digest, source, outcome, details, observed_at) VALUES (%s, %s, 'redsys_signed_push', %s, %s, UTC_TIMESTAMP())",
					$evidence, $attempt['attempt_id'], $digest, $outcome, wp_json_encode( $signal['details'] )
				) );
			}
			if ( ! $db->commit() ) {
				throw new RuntimeException( 'Cannot commit verification.' );
			}
		} catch ( \Throwable $error ) {
			$db->rollback();
			throw $error;
		}
	}

	private static function sale( mysqli $db, array $request, array $attempt, ?string $code, string $identity ): array {
		global $wpdb;
		// The attempt uniquely fixes environment, merchant, terminal and exact merchant order.
		// Never infer a distinct capture from a digest, timestamp or optional field appearing on replay.
		$key = match ( $identity ) {
			'single_sale_per_order' => 'order',
			'', 'order_authorisation' => $code === null ? null : 'auth:' . $code,
			default => null,
		};
		if ( $key === null ) {
			return array( 'review', null );
		}
		$payments = $wpdb->prefix . 'onz_payments_payments';
		$prior = Connection::query( $db, $wpdb->prepare( 'SELECT sale_key, authorization_code FROM %i WHERE attempt_id = %s',
			$payments, $attempt['attempt_id'] ) );
		foreach ( $prior as $row ) {
			if ( $key === $row['sale_key'] ) {
				if ( 'order' === $key && $code !== null && $row['authorization_code'] !== null && $code !== $row['authorization_code'] ) {
					return array( 'review', null );
				}
				return array( 'replay', null );
			}
			if ( 'order_authorisation' !== $identity || 'order' === $row['sale_key'] ) {
				return array( 'review', null );
			}
		}
		$id = wp_generate_uuid4();
		$event_id = wp_generate_uuid4();
		$time = gmdate( 'Y-m-d H:i:s' );
		Connection::query( $db, $wpdb->prepare(
			"INSERT INTO %i (payment_id, attempt_id, sale_key, authorization_code, verified_at) VALUES (%s, %s, %s, NULLIF(%s, ''), %s)",
			$payments, $id, $attempt['attempt_id'], $key, $code ?? '', $time
		) );
		Connection::query( $db, $wpdb->prepare( 'INSERT INTO %i (event_id, payment_id) VALUES (%s, %s)',
			$wpdb->prefix . 'onz_payments_events', $event_id, $id ) );
		Connection::query( $db, $wpdb->prepare( "UPDATE %i SET state = 'verified' WHERE attempt_id = %s",
			$wpdb->prefix . 'onz_payments_attempts', $attempt['attempt_id'] ) );
		$receipt = ReceiptStore::receipt( $attempt + array( 'payment_id' => $id, 'event_id' => $event_id,
			'authorization_code' => $code, 'verified_at' => $time ) );
		$gross = Connection::query( $db, $wpdb->prepare(
			'SELECT SUM(a.amount_cents) FROM %i p JOIN %i a ON p.attempt_id = a.attempt_id WHERE a.request_id = %s',
			$payments, $wpdb->prefix . 'onz_payments_attempts', $attempt['request_id']
		) )->fetch_row()[0];
		$outcome = (int) $gross > (int) $request['total_cents'] ? 'excess_sale' : 'sale';
		return array( $outcome, $receipt + array( 'schema_version' => 1, 'type' => 'payment.verified',
			'source' => $request['source'], 'source_request_id' => $request['source_request_id'],
			'request_id' => $attempt['request_id'], 'reference' => $attempt['reference'], 'currency' => $attempt['currency'] ) );
	}

}
