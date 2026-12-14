<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Delivery\Outbox;
use Onzite\Payments\Delivery\PowerAutomate;
use Onzite\Payments\Requests\RequestService;

/** Read-only projections. Never select payer data, raw evidence, credentials or delivery bodies. */
final class History {
	private const SIZE = 20;
	private const STATES = array( '' => 'All states', 'pending' => 'Pending', 'verified' => 'Verified', 'failed' => 'Failed' );

	private static function input( string $name ): string {
		return is_string( $_GET[ $name ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	public static function render( string $tab, string $environment ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$page = max( 1, min( 1000000, (int) self::input( 'paged' ) ) );
		$args = array( 'tab' => $tab, 'environment' => $environment, 'paged' => $page );
		$other = 'sandbox' === $environment ? 'production' : 'sandbox';
		$switch = Settings::url( array( 'tab' => $tab, 'environment' => $other ) );
		?>
		<div class="onz-context onz-<?php echo esc_attr( $environment ); ?>">
			<strong><?php echo esc_html( ucfirst( $environment ) ); ?></strong>
			<span><?php echo 'sandbox' === $environment ? 'Test records only' : 'Live records only'; ?></span>
			<a href="<?php echo esc_url( $switch ); ?>">Switch to <?php echo esc_html( $other ); ?></a>
		</div>
		<?php
		if ( 'sharepoint' === $tab ) {
			self::queue( $args );
			return;
		}
		$state = self::input( 'state' );
		$args['state'] = isset( self::STATES[ $state ] ) ? $state : '';
		$args['q'] = mb_substr( self::input( 'q' ), 0, 100 );
		if ( isset( $_GET['attempt'] ) ) {
			self::detail( self::input( 'attempt' ), $args );
		} else {
			self::listing( $args );
		}
	}

	private static function amount( object $row ): string {
		return $row->currency . ' ' . number_format( $row->amount_cents / 100, 2, '.', ',' );
	}

	private static function status( object $row ): void {
		echo '<span class="onz-status onz-' . esc_attr( $row->state ) . '">' . esc_html( ucfirst( $row->state ) ) . '</span>';
		if ( $row->attention ) {
			echo ' <strong class="onz-review">Review evidence</strong>';
		}
	}

	/** Shared by the paginated list and its all-pages CSV. */
	public static function rows( array $args, ?object $after = null ): array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'onz_payments_';
		$sql = $wpdb->prepare(
			"SELECT a.order_sequence, p.receipt_sequence, a.attempt_id, a.reference, a.merchant_order, a.created_at,
			a.state, a.currency, a.amount_cents, p.payment_id, p.paid_at, p.verified_at,
			EXISTS (SELECT 1 FROM %i x WHERE x.attempt_id = a.attempt_id AND x.outcome IN ('review','excess_sale')) attention
			FROM %i a LEFT JOIN %i p USING (attempt_id) WHERE a.environment = %s",
			$prefix . 'evidence', $prefix . 'attempts', $prefix . 'payments', $args['environment']
		);
		if ( '' !== $args['state'] ) {
			$sql .= $wpdb->prepare( ' AND a.state = %s', $args['state'] );
		}
		if ( '' !== $args['q'] ) {
			$like = '%' . $wpdb->esc_like( $args['q'] ) . '%';
			$sql .= $wpdb->prepare( ' AND (a.reference LIKE %s OR a.merchant_order LIKE %s OR p.payment_id LIKE %s)', $like, $like, $like );
		}
		// Continue within a multi-receipt attempt without shifting offsets as new sales arrive.
		if ( $after ) {
			$sql .= $wpdb->prepare( ' AND (a.order_sequence < %d OR (a.order_sequence = %d AND p.receipt_sequence < %d))',
				$after->order_sequence, $after->order_sequence, $after->receipt_sequence ?? 0 );
		}
		$limit = isset( $args['paged'] ) ? self::limit( $args ) : ' LIMIT 100';
		return $wpdb->get_results( $sql . ' ORDER BY a.order_sequence DESC, p.receipt_sequence DESC' . $limit );
	}

	private static function listing( array $args ): void {
		global $wpdb;
		$rows = self::rows( $args );
		$error = $wpdb->last_error;
		?>
		<h2>Payments and attempts</h2>
		<form class="onz-filters" method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
			<input type="hidden" name="page" value="onzite-payments">
			<input type="hidden" name="environment" value="<?php echo esc_attr( $args['environment'] ); ?>">
			<label>Booking reference, order or payment ID
				<input type="search" name="q" maxlength="100" value="<?php echo esc_attr( $args['q'] ); ?>">
			</label>
			<label>Attempt state
				<select name="state">
					<?php foreach ( self::STATES as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $args['state'] ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<button class="button button-primary">Search</button>
			<a href="<?php echo esc_url( Settings::url( array( 'environment' => $args['environment'] ) ) ); ?>">Reset</a>
		</form>
		<?php
		HistoryCsv::form( $args );
		self::table( array( 'Booking reference', 'Created (UTC)', 'State', 'Amount', 'Merchant order', 'Payment ID' ) );
		foreach ( array_slice( $rows, 0, self::SIZE ) as $row ) {
			$link = Settings::url( $args + array( 'attempt' => $row->attempt_id ) );
			?>
			<tr>
				<td><a class="row-title" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $row->reference ); ?></a></td>
				<td><?php echo esc_html( $row->created_at ); ?></td>
				<td><?php self::status( $row ); ?></td>
				<td class="onz-money"><?php echo esc_html( self::amount( $row ) ); ?></td>
				<td><?php echo esc_html( $row->merchant_order ?? '—' ); ?></td>
				<td class="onz-id"><?php echo esc_html( $row->payment_id ?? '—' ); ?></td>
			</tr>
			<?php
		}
		self::footer( $args, count( $rows ), $error );
	}

	private static function detail( string $id, array $args ): void {
		global $wpdb;
		echo '<p><a href="' . esc_url( Settings::url( $args ) ) . '">← Back to payment history</a></p>';
		$prefix = $wpdb->prefix . 'onz_payments_';
		$rows = wp_is_uuid( $id, 4 ) ? $wpdb->get_results( $wpdb->prepare(
			"SELECT a.reference, a.request_id, a.attempt_id, a.created_at, a.provider, a.terminal, a.merchant_order, a.state,
			a.amount_cents, a.currency, p.payment_id, p.authorization_code, p.paid_at, p.verified_at, e.event_id,
			EXISTS (SELECT 1 FROM %i x WHERE x.attempt_id = a.attempt_id AND x.outcome IN ('review','excess_sale')) attention
			FROM %i a LEFT JOIN %i p USING (attempt_id) LEFT JOIN %i e USING (payment_id)
			WHERE a.attempt_id = %s AND a.environment = %s ORDER BY p.receipt_sequence",
			$prefix . 'evidence', $prefix . 'attempts', $prefix . 'payments', $prefix . 'events', $id, $args['environment']
		) ) : array();
		if ( ! $rows ) {
			echo '<p>Attempt unavailable in this environment.</p>';
			return;
		}
		$row = $rows[0];
		echo '<h2>' . esc_html( $row->reference ) . ' &nbsp; ';
		self::status( $row );
		echo '</h2><div class="onz-panels">';
		self::panel( 'Checkout attempt', array(
			'Amount' => self::amount( $row ), 'Created (UTC)' => $row->created_at,
			'Provider' => ucfirst( $row->provider ), 'Merchant order' => $row->merchant_order,
			'Terminal' => $row->terminal, 'Attempt ID' => $id, 'Request ID' => $row->request_id,
		) );
		foreach ( $rows as $receipt ) {
			if ( ! $receipt->payment_id ) {
				echo '<p>No verified payment recorded for this attempt.</p>';
				break;
			}
			self::panel( 'Verified payment', array(
				'Paid at (UTC)' => $receipt->paid_at ?? 'Not supplied by provider',
				'Verified at (UTC)' => $receipt->verified_at, 'Authorization code' => $receipt->authorization_code,
				'Payment ID' => $receipt->payment_id, 'Event ID' => $receipt->event_id,
			) );
		}
		echo '</div>';
	}

	private static function panel( string $title, array $values ): void {
		echo '<section class="postbox"><h3>' . esc_html( $title ) . '</h3><dl>';
		foreach ( $values as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ?? '—' ) . '</dd>';
		}
		echo '</dl></section>';
	}

	private static function queue( array $args ): void {
		global $wpdb;
		$env = $args['environment'];
		$config = RequestService::config();
		$module = Outbox::binding( $env, $config, $reason );
		$locked = 'production' === $env && $module && ! PowerAutomate::route_allowed( $env, $module['destination'], $config );
		$state = $reason ? 'Configuration error — ' . $reason : ucfirst( $module['state'] ?? 'off' );
		echo '<h2>SharePoint delivery</h2><p>Module state &nbsp; <strong>' . esc_html( $state ) . '</strong>';
		if ( $module ) {
			echo ' &nbsp; · &nbsp; Source &nbsp; ' . esc_html( $module['source'] ) . ' &nbsp; · &nbsp; Destination ID &nbsp; ' . esc_html( $module['destination'] );
		}
		echo '</p>';
		if ( $locked ) {
			echo '<p>Production sending and replay are locked. Select Paused to prepare verified events for later delivery.</p>';
		}
		echo '<p>Delivery does not change payment status. Check the Power Automate inbox before requeueing a failure.</p>';
		echo '<div id="recovery">';
		DeliveryRecovery::render( $env );
		echo '</div><h3>Delivery records</h3>';
		$prefix = $wpdb->prefix . 'onz_payments_';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT d.event_id, d.environment, d.destination, d.available_at, d.state, d.attempts, d.last_status,
				d.last_attempt_at, d.worker_id, d.locked_until, r.source,
				CASE WHEN d.state = 'failed' THEN SHA2(d.payload, 256) END AS digest,
				d.locked_until > UTC_TIMESTAMP() AS leased, a.reference, a.attempt_id, a.merchant_order
			FROM %i d JOIN %i e USING (event_id) JOIN %i p USING (payment_id) JOIN %i a USING (attempt_id)
			JOIN %i r ON r.request_id = a.request_id AND r.environment = a.environment
			WHERE d.environment = %s AND a.environment = %s
			ORDER BY d.state = 'delivered', d.available_at, d.event_id, d.destination",
			$prefix . 'deliveries', $prefix . 'events', $prefix . 'payments', $prefix . 'attempts', $prefix . 'requests', $env, $env
		) . self::limit( $args ) );
		self::table( array( 'Booking reference', 'Merchant order', 'Status', 'Attempts', 'Last result', 'Available (UTC)', 'Destination ID', 'Event ID' ) );
		foreach ( array_slice( $rows, 0, self::SIZE ) as $row ) {
			$link = Settings::url( array( 'attempt' => $row->attempt_id, 'environment' => $env ) );
			echo '<tr><td><a class="row-title" href="' . esc_url( $link ) . '">' . esc_html( $row->reference ) . '</a></td>';
			$finished = in_array( $row->state, array( 'failed', 'delivered' ), true );
			$status = $row->leased ? 'Sending' : ucfirst( $row->state );
			if ( ! $finished && ! $row->leased && $module && $row->destination !== $module['destination'] ) {
				$status = 'Destination changed';
			}
			$result = match ( $row->last_status ) {
				null => '—', '0' => 'Network error', default => 'HTTP ' . $row->last_status,
			};
			foreach ( array( $row->merchant_order, $status, $row->attempts, $result, $finished ? '—' : $row->available_at, $row->destination ) as $value ) {
				echo '<td>' . esc_html( $value ) . '</td>';
			}
			echo '<td>' . esc_html( $row->event_id );
			if ( ! $locked && 'failed' === $row->state && $module ) {
				DeliveryRecovery::replay_form( (array) $row, $module );
			}
			echo '</td></tr>';
		}
		self::footer( $args, count( $rows ), $wpdb->last_error );
	}

	private static function limit( array $args ): string {
		global $wpdb;
		return $wpdb->prepare( ' LIMIT %d OFFSET %d', self::SIZE + 1, ( $args['paged'] - 1 ) * self::SIZE );
	}

	private static function table( array $headers ): void {
		echo '<div class="onz-scroll" tabindex="0"><table class="widefat striped"><thead><tr>';
		foreach ( $headers as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	private static function footer( array $args, int $count, string $error ): void {
		if ( ! $count ) {
			echo '<tr><td colspan="' . ( 'history' === $args['tab'] ? 6 : 8 ) . '">' . ( $error ? 'Unable to load records.' : 'No matching records.' ) . '</td></tr>';
		}
		echo '</tbody></table></div><div class="onz-pages">';
		foreach ( array( -1 => 'Previous', 0 => '', 1 => 'Next' ) as $step => $label ) {
			if ( 0 === $step ) {
				echo 'Page ' . (int) $args['paged'];
			} elseif ( -1 === $step ? $args['paged'] > 1 : $count > self::SIZE ) {
				$url = Settings::url( array( 'paged' => $args['paged'] + $step ) + $args );
				echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		echo '</div>';
	}
}
