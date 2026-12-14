<?php
namespace Onzite\Payments\Operations;

use Onzite\Payments\Admin\DeliveryRecovery;
use Onzite\Payments\Delivery\Worker;
use Onzite\Payments\Storage\Schema;
use WP_CLI;

final class Commands {
	public static function register(): void {
		$commands = array(
			'health'             => 'Report worker heartbeats, binary key storage and per-environment queue and warning counts as JSON.',
			'reconcile-attempts' => 'Refresh local attention summaries without making financial decisions.',
			'deliver-events'     => 'Run one bounded pass of the configured sandbox SharePoint worker.',
			'replay-event'       => 'Requeue one failed sandbox delivery. Supply --user=<ID or login> with manage_options.',
		);
		foreach ( $commands as $name => $description ) {
			WP_CLI::add_command(
				'onzite-payments ' . $name,
				static function ( array $args, array $options ) use ( $name ): void {
					self::run( $name, $args, $options );
				},
				array( 'shortdesc' => $description, 'synopsis' => 'replay-event' === $name ? '<event_id>' : '' )
			);
		}
	}

	private static function run( string $name, array $args, array $options ): void {
		$replay = 'replay-event' === $name;
		if ( $options || count( $args ) !== ( $replay ? 1 : 0 ) || ( $replay && ! wp_is_uuid( $args[0] ?? null, 4 ) ) ) {
			WP_CLI::error( 'Invalid arguments. Only replay-event accepts a single event UUID.' );
		}
		try {
			if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
				throw new \RuntimeException();
			}
			[ $ok, $message ] = match ( $name ) {
				'health'             => self::health(),
				'replay-event'       => array( DeliveryRecovery::replay_cli( $args[0] ), 'Failed sandbox delivery requeued for the worker.' ),
				'reconcile-attempts' => self::pass( 'monitor', array( Monitor::class, 'scan' ), 'Local attention scan complete. Unresolved orders remain open.' ),
				'deliver-events'     => self::pass( 'delivery', array( Worker::class, 'dispatch' ), 'Sandbox worker pass complete. Check health for outstanding deliveries.' ),
			};
		} catch ( \Throwable ) {
			// Storage and configuration errors can include private details.
			WP_CLI::error( 'Payment operation unavailable. Check storage and configuration.' );
		}
		if ( $replay && ! $ok ) {
			WP_CLI::error( 'Replay refused. Check explicit --user, manage_options, sandbox binding and failed delivery status.' );
		}
		WP_CLI::line( $message );
		if ( ! $ok ) {
			WP_CLI::halt( 1 );
		}
	}

	private static function health(): array {
		$report = array(
			'workers'     => Health::workers(),
			'binary_keys' => Health::binary_keys(),
			'sandbox'     => Health::snapshot( 'sandbox' ),
			'production'  => Health::snapshot( 'production' ),
		);
		$healthy = $report['binary_keys'] && ! in_array( true, array_column( $report['workers'], 'stale' ), true ) &&
			! $report['sandbox']['counts'] && ! $report['production']['counts'];
		return array( $healthy, json_encode( $report, JSON_THROW_ON_ERROR ) );
	}

	/** Cron callbacks return void. Check this process reached heartbeat even when another pass wrote the same second. */
	private static function pass( string $name, callable $run, string $message ): array {
		$hook = 'pre_update_option_onz_payments_heartbeat_' . $name;
		$before = did_filter( $hook );
		$started = time();
		$run();
		$worker = Health::workers()[ $name ];
		if ( did_filter( $hook ) === $before || $worker['stale'] || $worker['last'] < $started ) {
			throw new \RuntimeException();
		}
		return array( true, $message );
	}
}
