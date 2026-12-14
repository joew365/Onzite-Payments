<?php
namespace Onzite\Payments\Operations;

use Onzite\Payments\Admin\DeliveryRecovery;
use Onzite\Payments\Delivery\Outbox;
use Onzite\Payments\Delivery\PowerAutomate;
use Onzite\Payments\Delivery\Worker;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Schema;
use WP_CLI;

final class Commands {
	public static function register(): void {
		$commands = array(
			'health'             => 'Report worker heartbeats, binary key storage, order series integrity and per-environment queue and warning counts as JSON.',
			'reconcile-attempts' => 'Refresh local attention summaries without making financial decisions.',
			'deliver-events'     => 'Run one SharePoint worker pass. Defaults to sandbox. Use --environment=production for production only.',
			'replay-event'       => 'Requeue one failed delivery with --user=<ID or login> and manage_options. Defaults to sandbox. Production requires --environment=production.',
		);
		foreach ( $commands as $name => $description ) {
			$synopsis = match ( $name ) {
				'replay-event'   => '<event_id> [--environment=<environment>]',
				'deliver-events' => '[--environment=<environment>]',
				default          => '',
			};
			WP_CLI::add_command(
				'onzite-payments ' . $name,
				static function ( array $args, array $options ) use ( $name ): void {
					self::run( $name, $args, $options );
				},
				array( 'shortdesc' => $description, 'synopsis' => $synopsis )
			);
		}
	}

	private static function run( string $name, array $args, array $options ): void {
		$replay = 'replay-event' === $name;
		$environment = 'sandbox';
		if ( ( $replay || 'deliver-events' === $name ) && array_key_exists( 'environment', $options ) ) {
			$environment = $options['environment'];
			unset( $options['environment'] );
		}
		if ( $options || ! in_array( $environment, array( 'sandbox', 'production' ), true ) ||
			count( $args ) !== ( $replay ? 1 : 0 ) || ( $replay && ! wp_is_uuid( $args[0] ?? null, 4 ) ) ) {
			WP_CLI::error( 'Invalid arguments. Delivery commands accept --environment=sandbox or --environment=production. Replay requires one event UUID.' );
		}
		try {
			if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
				throw new \RuntimeException();
			}
			[ $ok, $message ] = match ( $name ) {
				'health'             => self::health(),
				'replay-event'       => array( DeliveryRecovery::replay_cli( $args[0], $environment ), "Failed $environment delivery requeued for the worker." ),
				'reconcile-attempts' => self::pass( 'monitor', array( Monitor::class, 'scan' ), 'Local attention scan complete. Unresolved orders remain open.' ),
				'deliver-events'     => self::deliver( $environment ),
			};
		} catch ( \Throwable ) {
			// Storage and configuration errors can include private details.
			WP_CLI::error( 'Payment operation unavailable. Check storage and configuration.' );
		}
		if ( $replay && ! $ok ) {
			WP_CLI::error( "Replay refused. Check explicit --user, manage_options, $environment binding and failed delivery status." );
		}
		WP_CLI::line( $message );
		if ( ! $ok ) {
			WP_CLI::halt( 1 );
		}
	}

	private static function deliver( string $environment ): array {
		if ( 'production' === $environment ) {
			$config = RequestService::config();
			$module = Outbox::binding( $environment, $config );
			if ( ! in_array( '--environment=production', $GLOBALS['argv'] ?? array(), true ) ||
				! $module || ! PowerAutomate::route_allowed( $environment, $module['destination'], $config ) ) {
				throw new \RuntimeException();
			}
		}
		// A worker from an older build would silently ignore an extra positional scope.
		return self::pass( 'delivery', static fn() => Worker::dispatch( environment: $environment ),
			ucfirst( $environment ) . ' worker pass complete. Check health for outstanding deliveries.' );
	}

	private static function health(): array {
		$report = array(
			'workers'            => Health::workers(),
			'binary_keys'        => Health::binary_keys(),
			'order_series_valid' => Health::order_series_valid(),
			'sandbox'            => Health::snapshot( 'sandbox' ),
			'production'         => Health::snapshot( 'production' ),
		);
		$healthy = $report['binary_keys'] && $report['order_series_valid'] &&
			! in_array( true, array_column( $report['workers'], 'stale' ), true ) &&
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
