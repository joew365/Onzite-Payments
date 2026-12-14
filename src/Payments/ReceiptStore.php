<?php
namespace Onzite\Payments\Payments;

use mysqli;
use Onzite\Payments\Storage\Connection;

final class ReceiptStore {
	/** Rebuild the same v1 event from immutable payment, attempt and request columns during recovery. */
	public static function event( array $row ): array {
		return self::receipt( $row ) + array( 'schema_version' => 1, 'type' => 'payment.verified',
			'source' => $row['source'], 'source_request_id' => $row['source_request_id'],
			'request_id' => $row['request_id'], 'reference' => $row['reference'], 'currency' => $row['currency'] );
	}

	/** Receipt fields are immutable across callback replays and source catch-up reads. */
	public static function receipt( array $row ): array {
		return array(
			'payment_id' => $row['payment_id'], 'attempt_id' => $row['attempt_id'], 'event_id' => $row['event_id'],
			'amount_cents' => (int) $row['amount_cents'],
			'paid_at' => isset( $row['paid_at'] ) ? str_replace( ' ', 'T', $row['paid_at'] ) . 'Z' : null,
			'verified_at' => str_replace( ' ', 'T', $row['verified_at'] ) . 'Z',
			'provider' => $row['provider'], 'environment' => $row['environment'], 'merchant_order' => $row['merchant_order'],
			'provider_transaction_id' => null, 'authorization_code' => $row['authorization_code'],
		);
	}

	/** One statement sees pending attempts, quarantines and committed receipts at the same snapshot. */
	public static function projection( mysqli $db, array $request, string $access ): array {
		global $wpdb;
		$rows = Connection::query( $db, $wpdb->prepare(
			"SELECT a.attempt_id, a.generation, a.state, a.amount_cents, a.provider, a.environment, a.merchant_order,
				p.payment_id, p.authorization_code, p.paid_at, p.verified_at, e.event_id,
				EXISTS (SELECT 1 FROM %i q WHERE q.attempt_id = a.attempt_id AND q.outcome = 'review') AS needs_review
				FROM %i a LEFT JOIN %i p ON p.attempt_id = a.attempt_id LEFT JOIN %i e ON e.payment_id = p.payment_id
				WHERE a.request_id = %s ORDER BY p.receipt_sequence",
			$wpdb->prefix . 'onz_payments_evidence', $wpdb->prefix . 'onz_payments_attempts', $wpdb->prefix . 'onz_payments_payments',
			$wpdb->prefix . 'onz_payments_events', $request['request_id']
		) );
		$pending = false;
		$failed = false;
		$review = false;
		$payments = array();
		$paid = 0;
		foreach ( $rows as $row ) {
			$pending = $pending || ! in_array( $row['state'], array( 'verified', 'failed' ), true );
			$failed = $failed || ( 'failed' === $row['state'] && (int) $row['generation'] === (int) $request['submission_generation'] );
			$review = $review || (bool) $row['needs_review'];
			if ( null !== $row['payment_id'] ) {
				$receipt = self::receipt( $row );
				$paid += $receipt['amount_cents'];
				$payments[] = $receipt;
			}
		}
		$total = (int) $request['total_cents'];
		$collection = match ( true ) {
			$paid > $total => 'overpaid', $paid === $total => 'paid', $paid > 0 => 'partially_paid', default => 'unpaid',
		};
		$action = match ( true ) {
			$review || $paid > $total => 'contact_support', $paid === $total => 'show_receipt',
			$pending => 'wait', 'active' !== $access => 'closed', $failed => 'retry_or_abort', default => 'show_form',
		};
		return array( 'total_cents' => $total, 'paid_cents' => $paid, 'outstanding_cents' => max( 0, $total - $paid ),
			'excess_cents' => max( 0, $paid - $total ), 'collection_status' => $collection, 'access_status' => $access,
			'has_unresolved_attempt' => $pending, 'next_check_at' => null, 'checkout_action' => $action, 'payments' => $payments );
	}
}
