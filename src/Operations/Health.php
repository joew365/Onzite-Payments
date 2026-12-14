<?php
namespace Onzite\Payments\Operations;

use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

final class Health {
	const REJECTED = 'onz_payments_redsys_rejected';
	private const STALE_SECONDS = 300;

	/** Record completed passes, including idle passes. A crashed pass must not mask a stalled worker. */
	public static function heartbeat( string $worker ): void {
		update_option( 'onz_payments_heartbeat_' . $worker, time(), false );
	}

	public static function workers(): array {
		$workers = array();
		$now = time();
		foreach ( array( 'delivery', 'local', 'monitor' ) as $worker ) {
			$last = (int) get_option( 'onz_payments_heartbeat_' . $worker );
			$workers[ $worker ] = array(
				'last' => $last,
				'stale' => $last > $now || $last <= $now - self::STALE_SECONDS,
			);
		}
		return $workers;
	}

	public static function rejection_option( string $environment ): string {
		return 'production' === $environment ? self::REJECTED . '_production' : self::REJECTED;
	}

	public static function recent_rejection( string $environment ): bool {
		$last = (int) get_option( self::rejection_option( $environment ) );
		$now = time();
		return $last <= $now && $last > $now - 15 * MINUTE_IN_SECONDS;
	}

	public static function overdue_minutes( string $environment ): int {
		$minutes = RequestService::config()['environments'][ $environment ]['overdue_minutes'] ?? null;
		return is_int( $minutes ) && $minutes >= 2 && $minutes <= 1440 ? $minutes : 15;
	}

	/** Site-wide check. Null indicates a schema mismatch, where the series may not exist yet. */
	public static function order_series_valid(): ?bool {
		global $wpdb;
		if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			return null;
		}
		try {
			return Schema::order_series_valid( $wpdb->dbh );
		} catch ( \Throwable ) {
			// A failed inspection must not break admin screens or disclose database details.
			return false;
		}
	}

	/** Verify the schema's bytewise storage of opaque keys even on case-insensitive WordPress installs. */
	public static function binary_keys(): bool {
		global $wpdb;
		$keys = array(
			'requests' => 'request_id environment source source_request_id',
			'access_grants' => 'request_id environment token_key_id token_digest',
			'attempts' => 'attempt_id request_id environment merchant terminal merchant_order key_id payer_digest submission_digest',
			'payments' => 'payment_id attempt_id sale_key',
			'events' => 'payment_id event_id',
			'evidence' => 'attempt_id digest',
			'deliveries' => 'event_id environment destination worker_id',
			'delivery_errors' => 'event_id destination',
			'local_actions' => 'event_id environment lease_token',
			'redsys_mode' => 'revision previous_mode environment merchant terminal order_prefix binding',
			'order_recovery' => 'revision environment merchant terminal order_prefix',
			'order_series' => 'environment',
			'start_limits' => 'bucket',
		);
		$prefix = $wpdb->prefix . 'onz_payments_';
		$required = array();
		foreach ( $keys as $table => $fields ) {
			foreach ( explode( ' ', $fields ) as $field ) {
				$required[ $prefix . $table ][ $field ] = true;
			}
		}
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$sql = $wpdb->prepare(
			"SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME IN ($placeholders) AND DATA_TYPE IN ('binary','varbinary')",
			array_keys( $required )
		);
		foreach ( Connection::query( $wpdb->dbh, $sql ) as $row ) {
			unset( $required[ $row['TABLE_NAME'] ][ $row['COLUMN_NAME'] ] );
		}
		return ! array_filter( $required );
	}

	/**
	 * One read snapshot. A lease, backoff or future job is not late. Include paused and stranded work.
	 * Counts contain only active warnings, grouped by attempt for financial evidence.
	 *
	 * @return array{overdue_minutes: int, queued: array{delivery: int, local: int}, counts: array<string, int>}
	 */
	public static function snapshot( string $environment ): array {
		global $wpdb;
		if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			throw new \RuntimeException( 'Payment schema unavailable.' );
		}
		$p = $wpdb->prefix . 'onz_payments_';
		$minutes = self::overdue_minutes( $environment );
		$sql = $wpdb->prepare(
			"SELECT
				(SELECT COUNT(*) FROM %i WHERE environment = %s AND state = 'pending'
					AND created_at <= UTC_TIMESTAMP() - INTERVAL %d MINUTE) overdue,
				(SELECT COUNT(DISTINCT x.attempt_id) FROM %i x JOIN %i a USING (attempt_id)
					WHERE a.environment = %s AND x.outcome = 'review') review,
				(SELECT COUNT(DISTINCT x.attempt_id) FROM %i x JOIN %i a USING (attempt_id)
					WHERE a.environment = %s AND x.outcome = 'excess_sale') excess_sale,
				(SELECT COUNT(*) FROM %i x JOIN %i e USING (event_id) JOIN %i p USING (payment_id)
					JOIN %i a USING (attempt_id) WHERE a.environment = %s AND x.recovered_at IS NULL) configuration,
				d.*, l.*
			FROM (SELECT SUM(state IN ('pending','retry','blocked')) delivery_queued,
				SUM(state = 'failed') failed, SUM(state = 'blocked') blocked,
				SUM(state IN ('pending','retry','blocked') AND available_at <= UTC_TIMESTAMP() - INTERVAL %d SECOND
					AND (locked_until IS NULL OR locked_until <= UTC_TIMESTAMP())) delivery_backlog
				FROM %i WHERE environment = %s AND state <> 'delivered') d
			CROSS JOIN (SELECT COUNT(available_at) local_queued, SUM(available_at IS NULL) local_exhausted,
				SUM(available_at <= UTC_TIMESTAMP() - INTERVAL %d SECOND) local_backlog
				FROM %i WHERE environment = %s) l",
			$p . 'attempts', $environment, $minutes,
			$p . 'evidence', $p . 'attempts', $environment,
			$p . 'evidence', $p . 'attempts', $environment,
			$p . 'delivery_errors', $p . 'events', $p . 'payments', $p . 'attempts', $environment,
			self::STALE_SECONDS, $p . 'deliveries', $environment,
			self::STALE_SECONDS, $p . 'local_actions', $environment
		);
		$counts = Connection::query( $wpdb->dbh, $sql )->fetch_assoc();
		$queued = array( 'delivery' => (int) $counts['delivery_queued'], 'local' => (int) $counts['local_queued'] );
		unset( $counts['delivery_queued'], $counts['local_queued'] );
		if ( self::recent_rejection( $environment ) ) {
			$counts['rejected_callback'] = 1;
		}
		return array( 'overdue_minutes' => $minutes, 'queued' => $queued, 'counts' => array_filter( array_map( 'intval', $counts ) ) );
	}
}
