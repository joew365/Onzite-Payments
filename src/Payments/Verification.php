<?php
namespace Onzite\Payments\Payments;

use mysqli;
use Onzite\Payments\Delivery\Outbox;
use Onzite\Payments\Storage\Connection;
use RuntimeException;

final class Verification {
	/**
	 * Accept an authenticated provider result or audited staff decision.
	 * Lock the request before assigning receipt sequence. Evidence, receipts
	 * and eligible queue entries commit together. Keep network I/O outside.
	 *
	 * @return bool False when staff lost the race or review evidence prevents closure.
	 *              True means the evidence was handled, including duplicates.
	 */
	public static function record( mysqli $db, array $attempt, array $signal, string $digest, string $identity, array $config ): bool {
		global $wpdb;
		if ( ! $db->begin_transaction() ) {
			throw new RuntimeException( 'Cannot start verification.' );
		}
		try {
			$request = Connection::query( $db, $wpdb->prepare(
				'SELECT r.source, r.source_request_id, r.total_cents, r.environment, g.type FROM %i r
				LEFT JOIN %i g ON g.request_id = r.request_id AND g.environment = r.environment WHERE r.request_id = %s FOR UPDATE',
				$wpdb->prefix . 'onz_payments_requests', $wpdb->prefix . 'onz_payments_access_grants', $attempt['request_id']
			) )->fetch_assoc();
			if ( ! $request || $request['environment'] !== $attempt['environment'] ||
				! in_array( $attempt['environment'], array( 'sandbox', 'production' ), true ) ) {
				throw new RuntimeException( 'Missing payment request.' );
			}
			$source = $signal['source'] ?? 'redsys_signed_push';
			// A callback may have won the request lock since staff loaded this case. Only a
			// signed push may report a late sale on an already closed or verified order.
			if ( 'redsys_portal' === $source ) {
				$pending = Connection::query( $db, $wpdb->prepare(
					"SELECT 1 FROM %i WHERE request_id = %s AND attempt_id = %s AND state = 'pending'
					AND environment = %s AND provider = 'redsys' FOR UPDATE",
					$wpdb->prefix . 'onz_payments_attempts', $attempt['request_id'], $attempt['attempt_id'], $attempt['environment']
				) );
				if ( ! $pending->num_rows ) {
					$db->rollback();
					return false;
				}
			}
			$evidence = $wpdb->prefix . 'onz_payments_evidence';
			$existing = Connection::query( $db, $wpdb->prepare( 'SELECT 1 FROM %i WHERE attempt_id = %s AND digest = %s',
				$evidence, $attempt['attempt_id'], $digest ) );
			if ( ! $existing->num_rows ) {
				$outcome = $signal['outcome'];
				if ( 'final_unpaid' === $outcome ) {
					// Recheck under the request lock. A later clean failure cannot resolve
					// conflicting evidence or remove a pending order from the staff queue.
					// Before conflict classification, ignored type-0 pushes were matched
					// failures. Only valid six-character authorizations survived as strings.
					// Exact replays retain that original row, so inspect it at closure.
					$json = 'IF(JSON_VALID(details), details, NULL)';
					$review = Connection::query( $db, $wpdb->prepare(
						"SELECT 1 FROM %i WHERE attempt_id = %s AND (outcome = 'review' OR
							(source = 'redsys_signed_push' AND outcome = 'ignored'
							AND JSON_UNQUOTE(JSON_EXTRACT($json, '$.transactiontype')) = '0'
							AND JSON_TYPE(JSON_EXTRACT($json, '$.authorisationcode')) = 'STRING'))
							LIMIT 1 FOR UPDATE",
						$evidence, $attempt['attempt_id']
					) );
					if ( $review->num_rows ) {
						if ( 'redsys_portal' === $source ) {
							$db->rollback();
							return false;
						}
						$outcome = 'review';
					} else {
						// A later matched sale remains collectible. A closure can never downgrade a receipt.
						Connection::query( $db, $wpdb->prepare( "UPDATE %i SET state = 'failed' WHERE attempt_id = %s AND state = 'pending'",
							$wpdb->prefix . 'onz_payments_attempts', $attempt['attempt_id'] ) );
					}
				} elseif ( 'sale' === $outcome ) {
					list( $outcome, $event ) = self::sale( $db, $request, $attempt, $signal['details'], $identity );
					if ( $event ) {
						$signal['details']['payment_id'] = $event['payment_id'];
						LocalActions::enqueue( $db, $event, $config );
						if ( 'invoice_link' === $request['type'] ) {
							Outbox::enqueue( $db, $event, $attempt['customer_comment'], $config );
						}
					}
				}
				Connection::query( $db, $wpdb->prepare(
					'INSERT INTO %i (attempt_id, digest, source, outcome, details, observed_at) VALUES (%s, %s, %s, %s, %s, UTC_TIMESTAMP())',
					$evidence, $attempt['attempt_id'], $digest, $source, $outcome, json_encode( $signal['details'], JSON_THROW_ON_ERROR )
				) );
			}
			if ( ! $db->commit() ) {
				throw new RuntimeException( 'Cannot commit verification.' );
			}
			return true;
		} catch ( \Throwable $error ) {
			$db->rollback();
			throw $error;
		}
	}

	private static function sale( mysqli $db, array $request, array $attempt, array $details, string $identity ): array {
		global $wpdb;
		$code = $details['authorisationcode'];
		$paid_at = $details['paid_at'] ?? null;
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
			"INSERT INTO %i (payment_id, attempt_id, sale_key, authorization_code, paid_at, verified_at)
			 VALUES (%s, %s, %s, NULLIF(%s, ''), NULLIF(%s, ''), %s)",
			$payments, $id, $attempt['attempt_id'], $key, $code ?? '', $paid_at ?? '', $time
		) );
		Connection::query( $db, $wpdb->prepare( 'INSERT INTO %i (event_id, payment_id) VALUES (%s, %s)',
			$wpdb->prefix . 'onz_payments_events', $event_id, $id ) );
		Connection::query( $db, $wpdb->prepare( "UPDATE %i SET state = 'verified' WHERE attempt_id = %s",
			$wpdb->prefix . 'onz_payments_attempts', $attempt['attempt_id'] ) );
		$event = ReceiptStore::event( $attempt + $request + array( 'payment_id' => $id, 'event_id' => $event_id,
			'authorization_code' => $code, 'paid_at' => $paid_at, 'verified_at' => $time ) );
		$gross = Connection::query( $db, $wpdb->prepare(
			'SELECT SUM(a.amount_cents) FROM %i p JOIN %i a ON p.attempt_id = a.attempt_id WHERE a.request_id = %s',
			$payments, $wpdb->prefix . 'onz_payments_attempts', $attempt['request_id']
		) )->fetch_row()[0];
		$outcome = (int) $gross > (int) $request['total_cents'] ? 'excess_sale' : 'sale';
		return array( $outcome, $event );
	}

}
