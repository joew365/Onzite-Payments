<?php
namespace Onzite\Payments\Payments;

use mysqli;
use Onzite\Payments\Operations\Health;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

final class LocalActions {
	private const HOOK = 'onz_payments_dispatch_local_actions';
	private const INTERVAL = 'onz_payments_every_minute';
	private const MAX_ATTEMPTS = 3;

	public static function hooks( string $plugin_file ): void {
		add_filter( 'cron_schedules', static fn( $schedules ) => $schedules + array(
			self::INTERVAL => array( 'interval' => MINUTE_IN_SECONDS, 'display' => 'Every minute (Onzite Payments)' ),
		) );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time(), self::INTERVAL, self::HOOK );
			}
		} );
		add_action( self::HOOK, array( self::class, 'dispatch' ) );
		register_deactivation_hook( $plugin_file, static fn() => wp_clear_scheduled_hook( self::HOOK ) );
	}

	/** Freeze only approved event fields in the same transaction as the verified sale. */
	public static function enqueue( mysqli $db, array $event, array $config ): void {
		global $wpdb;
		$payload = self::allowed( $event, $event['environment'], $config );
		if ( $payload ) {
			Connection::query( $db, $wpdb->prepare(
				'INSERT INTO %i (event_id, environment, payload, available_at) VALUES (%s, %s, %s, UTC_TIMESTAMP())',
				$wpdb->prefix . 'onz_payments_local_actions', $event['event_id'], $event['environment'], json_encode( $payload, JSON_THROW_ON_ERROR )
			) );
		}
	}

	private static function allowed( array $event, string $environment, array $config ): array {
		$binding = $config['sources'][ $event['source'] ] ?? array();
		$fields = $binding['local_action_fields'] ?? array();
		if ( 'php' !== ( $binding['transport'] ?? null ) || $environment !== ( $binding['environment'] ?? null ) ||
			! is_array( $fields ) || ! in_array( 'event_id', $fields, true ) || ! in_array( 'source', $fields, true ) ) {
			return array();
		}
		return array_intersect_key( $event, array_flip( $fields ) );
	}

	/**
	 * Dispatch outside the financial transaction. An expired lease may repeat the event ID.
	 * Returning from do_action() retires the job even when no listener ran.
	 * Consumers must catch up via status reads until explicit acknowledgement exists.
	 */
	public static function dispatch(): void {
		global $wpdb;
		if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			return;
		}
		$db = $wpdb->dbh;
		$table = $wpdb->prefix . 'onz_payments_local_actions';
		$deadline = microtime( true ) + 5;
		for ( $i = 0; $i < 10 && microtime( true ) < $deadline; ++$i ) {
			$token = wp_generate_uuid4();
			Connection::query( $db, $wpdb->prepare(
				'UPDATE %i SET available_at = IF(attempts + 1 < %d, UTC_TIMESTAMP() + INTERVAL 5 MINUTE, NULL),
					attempts = attempts + 1, lease_token = %s
					WHERE available_at <= UTC_TIMESTAMP() ORDER BY available_at, event_id LIMIT 1',
				$table, self::MAX_ATTEMPTS, $token
			) );
			if ( 0 === $db->affected_rows ) {
				break;
			}
			$row = Connection::query( $db, $wpdb->prepare( 'SELECT event_id, payload, environment FROM %i WHERE lease_token = %s',
				$table, $token ) )->fetch_assoc();
			if ( ! $row ) {
				continue;
			}
			try {
				// Recheck the current PHP source and allowlist before disclosing the frozen payload.
				$event = self::allowed( json_decode( $row['payload'], true, 16, JSON_THROW_ON_ERROR ), $row['environment'], RequestService::config() );
				if ( $event ) {
					do_action( 'onz_payments_v1_payment_verified', $event );
				}
			} catch ( \Throwable ) {
				error_log( 'Onzite Payments local action failed for event ' . $row['event_id'] . '.' );
				continue;
			}
			// A stalled listener cannot retire another worker's claim after expiry.
			Connection::query( $db, $wpdb->prepare( 'DELETE FROM %i WHERE lease_token = %s', $table, $token ) );
		}
		Health::heartbeat( 'local' );
	}
}
