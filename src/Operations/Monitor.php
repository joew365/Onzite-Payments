<?php
namespace Onzite\Payments\Operations;

use Onzite\Payments\Providers\Redsys\Notification;

final class Monitor {
	private const HOOK = 'onz_payments_monitor_operations';
	const ALERTS = 'onz_payments_attention';

	public static function hooks( string $plugin_file ): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'scan' ) );
		register_deactivation_hook( $plugin_file, static fn() => wp_clear_scheduled_hook( self::HOOK ) );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'observe' ), 10, 3 );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'onz_payments_every_minute', self::HOOK );
		}
	}

	/** Invalid signatures and unknown orders share a 403. Retain only one timestamp per window. */
	public static function observe( $response, $handler, $request ) {
		if ( $response instanceof \WP_REST_Response && 403 === $response->get_status() &&
			array( Notification::class, 'receive' ) === ( $handler['callback'] ?? null ) &&
			in_array( $request->get_url_params()['environment'] ?? null, array( 'sandbox', 'production' ), true ) ) {
			try {
				$env = $request->get_url_params()['environment'];
				if ( ! Health::recent_rejection( $env ) ) {
					update_option( Health::rejection_option( $env ), time(), false );
				}
			} catch ( \Throwable ) {
				// Optional telemetry cannot change the callback response.
			}
		}
		return $response;
	}

	/** Replace one bounded local inbox. Never enqueue public events or notify external receivers. */
	public static function scan(): void {
		try {
			$alerts = array();
			foreach ( array( 'sandbox', 'production' ) as $environment ) {
				$counts = Health::snapshot( $environment )['counts'];
				if ( $counts ) {
					$alerts[ $environment ] = array( 'type' => 'payment.attention_required', 'counts' => $counts );
				}
			}
			if ( update_option( self::ALERTS, $alerts, false ) || get_option( self::ALERTS ) === $alerts ) {
				Health::heartbeat( 'monitor' );
			}
		} catch ( \Throwable ) {
			// Leave the previous alerts visible and let the heartbeat age on storage failure.
		}
	}
}
