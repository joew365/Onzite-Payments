<?php
namespace Onzite\Payments\Delivery;

use mysqli;
use Onzite\Payments\Operations\Health;
use Onzite\Payments\Payments\ReceiptStore;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

final class Worker {
	private const HOOK = 'onz_payments_deliver_events';
	private const DUE = "environment = %s AND destination = %s AND state IN ('pending', 'retry', 'blocked')
		AND available_at <= UTC_TIMESTAMP() AND (locked_until IS NULL OR locked_until <= UTC_TIMESTAMP())";

	public static function hooks( string $plugin_file ): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'dispatch' ), 10, 0 );
		register_deactivation_hook( $plugin_file, static fn() => wp_clear_scheduled_hook( self::HOOK ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'onz_payments_every_minute', self::HOOK );
		}
	}

	/** Cron gives each queue its own budget. A scoped dispatch must never fall back to another environment. */
	public static function dispatch( ?callable $send = null, ?string $environment = null ): void {
		$queues = array( 'sandbox', 'production' );
		if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ||
			( null !== $environment && ! in_array( $environment, $queues, true ) ) ) {
			return;
		}
		foreach ( null === $environment ? $queues : array( $environment ) as $queue ) {
			self::dispatch_queue( $queue, $send );
		}
		Health::heartbeat( 'delivery' );
	}

	/** Run in autocommit. The initial list is advisory. Only the conditional update grants a lease. */
	private static function dispatch_queue( string $environment, ?callable $send ): void {
		global $wpdb;
		$module = Outbox::binding( $environment, RequestService::config() );
		if ( 'enabled' !== ( $module['state'] ?? null ) ) {
			return;
		}
		$db = $wpdb->dbh;
		$table = $wpdb->prefix . 'onz_payments_deliveries';
		$destination = $module['destination'];
		$deadline = microtime( true ) + 15;
		$due = Connection::query( $db, $wpdb->prepare(
			'SELECT event_id FROM %i WHERE ' . self::DUE . ' ORDER BY available_at, event_id LIMIT 10',
			$table, $environment, $destination
		) );
		foreach ( $due as $candidate ) {
			if ( microtime( true ) >= $deadline ||
				( 'production' === $environment && ! PowerAutomate::route_allowed( $environment, $destination, RequestService::config() ) ) ) {
				break;
			}
			$id = $candidate['event_id'];
			$token = wp_generate_uuid4();
			Connection::query( $db, $wpdb->prepare(
				'UPDATE %i SET worker_id = %s, locked_until = UTC_TIMESTAMP() + INTERVAL 2 MINUTE
				WHERE event_id = %s AND ' . self::DUE, $table, $token, $id, $environment, $destination
			) );
			if ( 1 !== $db->affected_rows ) {
				continue;
			}
			$row = self::claimed( $db, $table, $id, $environment, $destination, $token );
			if ( ! $row ) {
				continue;
			}
			$response = self::deliver( $db, $table, $row, $token, $send );
			$decision = RetryPolicy::decide( $response['status'], (int) $row['attempts'] + 1, $response['retry_after'] );
			self::complete( $db, $table, $row, $token, $response['status'], $decision );
		}
	}

	private static function claimed( mysqli $db, string $table, string $id, string $environment, string $destination, string $token ): ?array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'onz_payments_';
		return Connection::query( $db, $wpdb->prepare(
			"SELECT d.event_id, d.environment, d.destination, d.payload, d.attempts,
				p.payment_id, p.authorization_code, p.paid_at, p.verified_at, a.attempt_id, a.request_id,
				a.provider, a.merchant_order, a.reference, a.amount_cents, a.currency, a.customer_comment,
				r.source, r.source_request_id, g.type
			FROM %i d JOIN %i e USING (event_id) JOIN %i p USING (payment_id) JOIN %i a USING (attempt_id)
			JOIN %i r USING (request_id)
			LEFT JOIN %i g ON g.request_id = r.request_id AND g.environment = r.environment
				AND r.environment = a.environment AND a.environment = d.environment AND a.state = 'verified'
			WHERE d.event_id = %s AND d.environment = %s AND d.destination = %s AND d.worker_id = %s AND d.locked_until > UTC_TIMESTAMP()",
			$table, $prefix . 'events', $prefix . 'payments', $prefix . 'attempts', $prefix . 'requests',
			$prefix . 'access_grants', $id, $environment, $destination, $token
		) )->fetch_assoc();
	}

	/** Recheck authorization after claiming. Compare with the v1 serializer, but send only the stored bytes. */
	private static function deliver( mysqli $db, string $table, array $row, string $token, ?callable $send ): array {
		$config = RequestService::config();
		$environment = $row['environment'];
		$module = Outbox::binding( $environment, $config, $reason );
		if ( ! $reason && ( ! $module || 'paused' === $module['state'] ) ) {
			return array( 'status' => -2, 'retry_after' => null );
		}
		if ( ! $module || 'invoice_link' !== $row['type'] ||
			$module['source'] !== $row['source'] || $module['destination'] !== $row['destination'] ) {
			return array( 'status' => -1, 'retry_after' => null );
		}
		$event = ReceiptStore::event( $row ) + array( 'customer_comment' => $row['customer_comment'] );
		if ( json_encode( array_intersect_key( $event, array_flip( $module['fields'] ) ) ) !== $row['payload'] ) {
			return array( 'status' => -1, 'retry_after' => null );
		}
		// A standalone custom sandbox sender may have no HTTP targets. Always check configured routes.
		$has_routes = isset( $config['environments']['production'] ) || isset( $config['environments']['sandbox']['sharepoint_destinations'] );
		if ( ( null === $send || $has_routes ) && ! PowerAutomate::route_allowed( $environment, $row['destination'], $config ) ) {
			return array( 'status' => 'production' === $environment ? -2 : -1, 'retry_after' => null );
		}
		if ( ! SharePointConfig::selection_is_current( $db, $module, $environment ) ) {
			return array( 'status' => -2, 'retry_after' => null );
		}
		$job = array( 'event_id' => $row['event_id'], 'environment' => $row['environment'], 'source' => $row['source'],
			'destination' => $row['destination'], 'payload' => $row['payload'] );
		try {
			if ( null !== $send ) {
				return $send( $job, $config );
			}
			$target = $config['environments'][ $environment ]['sharepoint_destinations'][ $row['destination'] ];
			return PowerAutomate::send( $job, $config,
				static fn() => self::still_authorized( $db, $table, $row, $token, $module, $target ) );
		} catch ( \Throwable ) {
			// A send may already have reached the receiver. Keep exception text out of cron logs.
			return array( 'status' => 0, 'retry_after' => null );
		}
	}

	/** After DNS, read the live option and require the original unexpired lease and unchanged verified receipt. */
	private static function still_authorized( mysqli $db, string $table, array $row, string $token, array $module, array $target ): bool {
		$environment = $row['environment'];
		$destination = $row['destination'];
		$current = RequestService::config();
		return Outbox::binding( $environment, $current ) === $module &&
			PowerAutomate::route_allowed( $environment, $destination, $current ) &&
			$current['environments'][ $environment ]['sharepoint_destinations'][ $destination ] === $target &&
			SharePointConfig::selection_is_current( $db, $module, $environment ) &&
			self::claimed( $db, $table, $row['event_id'], $environment, $destination, $token ) === $row;
	}

	/** A crash or expired lease can repeat a send. A stale completion cannot retire a replacement claim. */
	private static function complete( mysqli $db, string $table, array $row, string $token, int $status, array $decision ): void {
		global $wpdb;
		$outcome = $decision['outcome'];
		if ( 'deferred' === $outcome ) {
			$update = '';
		} elseif ( 'blocked' === $outcome ) {
			$update = "state = 'blocked', available_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE,";
		} else {
			$update = $wpdb->prepare(
				'state = %s, attempts = attempts + 1, last_status = %d, last_attempt_at = UTC_TIMESTAMP(),
				available_at = UTC_TIMESTAMP() + INTERVAL %d SECOND,', $outcome, $status, $decision['delay']
			);
		}
		Connection::query( $db, $wpdb->prepare(
			"UPDATE %i SET $update worker_id = NULL, locked_until = NULL
			WHERE event_id = %s AND environment = %s AND destination = %s AND worker_id = %s AND locked_until > UTC_TIMESTAMP()",
			$table, $row['event_id'], $row['environment'], $row['destination'], $token
		) );
	}
}
