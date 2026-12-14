<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Operations\Health;
use Onzite\Payments\Operations\Monitor;
use Onzite\Payments\Storage\Connection;

final class HealthPage {
	private const PAGE = 'onzite-payments-health';
	private const LABELS = array(
		'overdue' => 'Overdue unresolved orders',
		'review' => 'Orders with mismatched or ambiguous evidence',
		'excess_sale' => 'Orders with excess captures for finance review',
		'rejected_callback' => 'Redsys rejection warning in the last 15 minutes (unknown order or signature failure)',
		'configuration' => 'Unrecovered delivery configuration errors',
		'failed' => 'Failed deliveries',
		'blocked' => 'Blocked deliveries',
		'delivery_backlog' => 'SharePoint jobs due for at least five minutes',
		'local_backlog' => 'Local actions due for at least five minutes',
		'local_exhausted' => 'Local actions on or past their final claim',
	);

	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function menu(): void {
		add_management_page( 'Onzite payment health', 'Onzite payment health', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	private static function url( string $environment, int $page = 1 ): string {
		return add_query_arg( array( 'page' => self::PAGE, 'environment' => $environment, 'paged' => $page ), admin_url( 'tools.php' ) );
	}

	private static function storage_warning( ?bool $series_valid ): string {
		return match ( $series_valid ) {
			null => 'Payment health unavailable. Check for an incomplete database upgrade. New payments are blocked. ' .
				'After repair, request a retry of missed Redsys callbacks or reconcile the affected orders with Redsys.',
			false => 'New payments are blocked. The Redsys order series could not be verified. ' .
				'Ask a database administrator to check the unique indexes and both counters. ' .
				'Keep new payments paused until you reconcile all issued orders with Redsys.',
			true => '',
		};
	}

	/** Recheck storage and the clock independently of the scheduled scan. */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$alerts = get_option( Monitor::ALERTS, array() );
		$stale = in_array( true, array_column( Health::workers(), 'stale' ), true );
		$warning = self::storage_warning( Health::order_series_valid() );
		if ( ! $alerts && ! $stale && ! $warning ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>Onzite Payments needs attention.</strong> ';
		if ( $warning ) {
			echo esc_html( $warning ) . ' ';
		}
		if ( $stale ) {
			echo 'Worker heartbeat missing or stale. ';
		}
		foreach ( array( 'sandbox', 'production' ) as $environment ) {
			if ( isset( $alerts[ $environment ] ) || ( ! $alerts && 'sandbox' === $environment ) ) {
				echo '<a href="' . esc_url( self::url( $environment ) ) . '">Review ' . esc_html( $environment ) . ' health</a> ';
			}
		}
		echo '</p></div>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$env = 'production' === ( $_GET['environment'] ?? '' ) ? 'production' : 'sandbox';
		$other = 'sandbox' === $env ? 'production' : 'sandbox';
		echo '<div class="wrap"><h1>Onzite payment health · ' . esc_html( ucfirst( $env ) ) . '</h1>';
		echo '<p><a href="' . esc_url( self::url( $other ) ) . '">Switch to ' . esc_html( $other ) . '</a></p>';
		echo '<h2>Site workers</h2><p>Check the system scheduler if a pass has not completed in five minutes. Idle passes count.</p>';
		$workers = Health::workers();
		foreach ( array( 'delivery' => 'SharePoint', 'local' => 'Local actions', 'monitor' => 'Operations monitor' ) as $key => $label ) {
			$last = $workers[ $key ]['last'];
			$status = $workers[ $key ]['stale'] ? 'Stale or missing' : 'Current';
			echo '<p><strong>' . esc_html( $label ) . '</strong> · ' . esc_html( $status ) . ' · ' .
				esc_html( $last ? gmdate( 'Y-m-d H:i:s', $last ) . ' UTC' : 'No heartbeat recorded' ) . '</p>';
		}
		$series_valid = Health::order_series_valid();
		if ( ! $series_valid ) {
			echo '<p><strong>' . esc_html( self::storage_warning( $series_valid ) ) . '</strong></p>';
		}
		if ( null === $series_valid ) {
			echo '</div>';
			return;
		}
		try {
			$snapshot = Health::snapshot( $env );
			$counts = $snapshot['counts'];
			echo '<p>' . ( Health::binary_keys() ? 'Binary identifier storage confirmed.' : '<strong>Check database key collations and missing columns.</strong>' ) . '</p>';
			echo '<h2>Delivery queues</h2><p>SharePoint queued <strong>' . esc_html( $snapshot['queued']['delivery'] ) .
				'</strong> · Local actions queued <strong>' . esc_html( $snapshot['queued']['local'] ) . '</strong></p>';
			echo '<p>Totals include paused work, active leases and scheduled retries. ' .
				'<a href="' . esc_url( Settings::url( array( 'tab' => 'sharepoint', 'environment' => $env ) ) ) . '">Review payment delivery</a></p>';
			echo '<h2>Current alerts</h2><p>Orders become overdue after ' . esc_html( $snapshot['overdue_minutes'] ) .
				' minutes. Elapsed time never releases an order.</p>';
			if ( ! $counts && $series_valid ) {
				echo '<p>No current alerts for this environment.</p>';
			}
			foreach ( $counts as $key => $count ) {
				echo '<p><strong>' . esc_html( $count ) . '</strong> · ' . esc_html( self::LABELS[ $key ] ) . '</p>';
			}
			if ( isset( $counts['overdue'] ) || isset( $counts['review'] ) || isset( $counts['excess_sale'] ) ) {
				self::attempts( $env, $snapshot['overdue_minutes'] );
			}
		} catch ( \Throwable ) {
			echo '<p><strong>Payment health unavailable. Check storage and schema upgrades.</strong></p>';
		}
		echo '</div>';
	}

	/** Keep attempt identifiers out of notifications. Link only to existing restricted staff views. */
	private static function attempts( string $env, int $minutes ): void {
		global $wpdb;
		$page = max( 1, min( 1000000, (int) ( $_GET['paged'] ?? 1 ) ) );
		$prefix = $wpdb->prefix . 'onz_payments_';
		$sql = $wpdb->prepare(
			"SELECT a.attempt_id, a.created_at, a.state = 'pending' AND a.created_at <= UTC_TIMESTAMP() - INTERVAL %d MINUTE AS overdue,
				EXISTS (SELECT 1 FROM %i x WHERE x.attempt_id = a.attempt_id AND x.outcome = 'review') AS review,
				EXISTS (SELECT 1 FROM %i x WHERE x.attempt_id = a.attempt_id AND x.outcome = 'excess_sale') AS excess_sale
			FROM %i a WHERE a.environment = %s HAVING overdue OR review OR excess_sale
			ORDER BY a.created_at, a.attempt_id LIMIT 21 OFFSET %d",
			$minutes, $prefix . 'evidence', $prefix . 'evidence', $prefix . 'attempts', $env, ( $page - 1 ) * 20
		);
		$rows = Connection::query( $wpdb->dbh, $sql )->fetch_all( MYSQLI_ASSOC );
		echo '<h2>Orders for review</h2><table class="widefat striped"><thead><tr><th>Created (UTC)</th><th>Reason</th><th>Review</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 20 ) as $row ) {
			$reasons = array_intersect_key( self::LABELS, array_filter( $row ) );
			$link = Settings::url( array( 'environment' => $env, 'attempt' => $row['attempt_id'] ) );
			echo '<tr><td>' . esc_html( $row['created_at'] ) . '</td><td>' . esc_html( implode( ', ', $reasons ) ) .
				'</td><td><a href="' . esc_url( $link ) . '">Payment history</a>';
			if ( $row['overdue'] ) {
				$case = add_query_arg( array( 'page' => 'onzite-payments-cases', 'environment' => $env, 'attempt' => $row['attempt_id'] ), admin_url( 'tools.php' ) );
				echo ' · <a href="' . esc_url( $case ) . '">Portal review</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( $env, $page - 1 ) ) . '">Previous</a> ';
		}
		if ( count( $rows ) > 20 ) {
			echo '<a class="button" href="' . esc_url( self::url( $env, $page + 1 ) ) . '">Next</a>';
		}
	}
}
