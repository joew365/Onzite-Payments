<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Payments\Reconciliation;

final class PaymentCases {
	private const PAGE = 'onzite-payments-cases';
	private const ACTION = 'onz_payments_reconcile';

	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'post' ) );
	}

	public static function menu(): void {
		add_management_page( 'Onzite payment cases', 'Onzite payment cases', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	public static function url( array $args = array() ): string {
		$args += array( 'environment' => self::environment() );
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'tools.php' ) );
	}

	private static function environment(): string {
		return 'production' === ( $_GET['environment'] ?? '' ) ? 'production' : 'sandbox';
	}

	public static function post(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! Reconciliation::submit( wp_unslash( $_POST ) ) ) {
			wp_die( 'Decision not applied. Reload the case and check permissions, portal details and terminal evidence.', '',
				array( 'response' => 403, 'back_link' => true ) );
		}
		wp_safe_redirect( self::url( array( 'environment' => $_POST['environment'] ?? 'sandbox', 'attempt' => wp_unslash( $_POST['attempt_id'] ) ) ) );
		exit;
	}

	public static function render(): void {
		global $wpdb;
		if ( ! Reconciliation::authorized() ) {
			return;
		}
		$env = self::environment();
		$other = 'production' === $env ? 'sandbox' : 'production';
		echo '<div class="wrap"><h1>Onzite payment cases · Redsys ' . esc_html( $env ) . '</h1>';
		echo '<p><a href="' . esc_url( self::url( array( 'environment' => $other ) ) ) . '">Review ' . esc_html( $other ) . ' orders</a></p>';
		$sql = $wpdb->prepare(
			"SELECT a.environment, a.attempt_id, a.reference, a.merchant_order, a.merchant, a.terminal, a.amount_cents, a.currency, a.created_at, a.state
			FROM %i a JOIN %i r ON r.request_id = a.request_id AND r.environment = a.environment
			WHERE a.provider = 'redsys' AND a.environment = %s",
			$wpdb->prefix . 'onz_payments_attempts', $wpdb->prefix . 'onz_payments_requests', $env
		);
		if ( isset( $_GET['attempt'] ) ) {
			$id = is_string( $_GET['attempt'] ) ? wp_unslash( $_GET['attempt'] ) : '';
			$row = wp_is_uuid( $id, 4 ) ? $wpdb->get_row( $sql . $wpdb->prepare( ' AND a.attempt_id = %s', $id ) ) : null;
			echo '<p><a href="' . esc_url( self::url() ) . '">All unresolved orders</a></p>';
			if ( $row ) {
				self::detail( $row );
			} else {
				echo '<p>' . esc_html( ucfirst( $env ) ) . ' order unavailable.</p>';
			}
		} else {
			self::listing( $sql );
		}
		echo '</div>';
	}

	private static function listing( string $sql ): void {
		global $wpdb;
		$page = max( 1, min( 1000000, (int) ( $_GET['paged'] ?? 1 ) ) );
		$rows = $wpdb->get_results( $sql . $wpdb->prepare(
			" AND a.state = 'pending' ORDER BY a.created_at, a.attempt_id LIMIT 21 OFFSET %d", ( $page - 1 ) * 20
		) );
		?>
		<p>Open an unresolved order to record a <?php echo esc_html( self::environment() ); ?> portal check. Oldest orders appear first.</p>
		<table class="widefat striped">
			<thead><tr><th>Order</th><th>Reference</th><th>Merchant / terminal</th><th>EUR cents</th><th>Created (UTC)</th></tr></thead>
			<tbody>
			<?php foreach ( array_slice( $rows, 0, 20 ) as $row ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( self::url( array( 'attempt' => $row->attempt_id ) ) ); ?>"><?php echo esc_html( $row->merchant_order ); ?></a></td>
					<td><?php echo esc_html( $row->reference ); ?></td>
					<td><?php echo esc_html( $row->merchant . ' / ' . $row->terminal ); ?></td>
					<td><?php echo esc_html( $row->amount_cents ); ?></td>
					<td><?php echo esc_html( $row->created_at ); ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="5">No unresolved <?php echo esc_html( self::environment() ); ?> orders on this page.</td></tr>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'paged' => $page - 1 ) ) ) . '">Previous</a> ';
		}
		if ( count( $rows ) > 20 ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'paged' => $page + 1 ) ) ) . '">Next</a>';
		}
	}

	/** A reviewed cancellation is a warning only, never evidence of whole-order closure. */
	private static function report_label( object $row, string $json, string $outcome ): ?string {
		$details = json_decode( $json, true );
		$terminal = $details['terminal'] ?? null;
		$amount = $details['amount'] ?? null;
		if ( '0' !== ( $details['transactiontype'] ?? null ) || isset( $details['authorisationcode'] ) ||
			$row->merchant !== ( $details['merchantcode'] ?? null ) || 'EUR' !== $row->currency || '978' !== ( $details['currency'] ?? null ) ||
			! is_string( $terminal ) || ! preg_match( '/\A[0-9]{1,3}\z/', $terminal ) || (int) $terminal !== (int) $row->terminal ||
			! is_string( $amount ) || ! preg_match( '/\A[0-9]{1,12}\z/', $amount ) || (int) $amount !== (int) $row->amount_cents ) {
			return null;
		}
		if ( 'review' === $outcome ) {
			return '9915' === ( $details['response'] ?? null ) && true === ( $details['authorization_conflict'] ?? null )
				&& array_key_exists( 'authorisationcode', $details )
				? 'Cancelled (9915) · Authorization conflict. Review evidence in the Redsys portal.'
				: null;
		}
		return match ( $details['response'] ?? null ) {
			'9915' => 'Cancellation reported (9915)',
			'9142' => 'Timeout reported (9142)',
			default => null,
		};
	}

	/** Keep the latest warning separate from ordinary reports of the same code. */
	private static function reports( object $row ): void {
		global $wpdb;
		$entries = $wpdb->get_results( $wpdb->prepare(
			"SELECT observed_at, details, outcome FROM %i WHERE attempt_id = %s AND source = 'redsys_signed_push' AND outcome IN ('ignored','review')
			ORDER BY observed_at DESC, digest DESC LIMIT 20",
			$wpdb->prefix . 'onz_payments_evidence', $row->attempt_id
		) );
		$error = $wpdb->last_error;
		$reports = array();
		foreach ( $entries as $entry ) {
			$label = self::report_label( $row, $entry->details, $entry->outcome );
			if ( $label ) {
				$reports[ $label ] ??= $entry->observed_at;
			}
		}
		?>
		<h3>Signed Redsys notifications</h3>
		<?php if ( $error ) : ?>
			<p>Unable to load notification evidence.</p>
		<?php elseif ( ! $reports ) : ?>
			<p>No matching cancellation or timeout in the last 20 ignored or reviewed signed notifications for this order.</p>
		<?php else : ?>
			<p>Latest reports from the last 20 ignored or reviewed signed notifications for this order.</p>
			<?php foreach ( $reports as $label => $observed ) : ?>
				<p><?php echo esc_html( $label . ' · Recorded ' . $observed . ' UTC' ); ?></p>
			<?php endforeach; ?>
		<?php endif; ?>
		<p>This order may still be payable. Do not request another payment. Check the order in the Redsys portal
			and record the result below. If the result is missing or uncertain, keep the order pending.</p>
		<?php
	}

	private static function detail( object $row ): void {
		global $wpdb;
		$audit = $wpdb->get_results( $wpdb->prepare(
			"SELECT observed_at, outcome, details FROM %i WHERE attempt_id = %s AND source = 'redsys_portal'
			ORDER BY observed_at DESC, digest DESC LIMIT 20",
			$wpdb->prefix . 'onz_payments_evidence', $row->attempt_id
		) );
		?>
		<h2><?php echo esc_html( $row->reference . ' · ' . $row->merchant_order ); ?></h2>
		<p>Merchant / terminal <strong><?php echo esc_html( $row->merchant . ' / ' . $row->terminal ); ?></strong>
			· <?php echo esc_html( $row->amount_cents . ' ' . $row->currency . ' cents · ' . $row->state ); ?>
			· <a href="<?php echo esc_url( Settings::url( array( 'environment' => $row->environment, 'attempt' => $row->attempt_id ) ) ); ?>">Payment history</a></p>
		<?php if ( $audit ) : ?>
			<h3>Recent portal checks</h3>
			<?php foreach ( $audit as $entry ) :
				$details = json_decode( $entry->details, true );
				?>
				<p><?php echo esc_html( $entry->observed_at . ' UTC · User #' . (int) $details['actor'] . ' · ' .
					$entry->outcome . ' · Evidence ' . $details['evidence_reference'] . ' · Redsys ' . ( $details['redsys_reference'] ?? '—' ) ); ?></p>
			<?php endforeach; ?>
		<?php endif; ?>
		<?php
		if ( 'pending' !== $row->state ) {
			return;
		}
		self::reports( $row );
		$fields = array( 'redsys_reference' => 'Redsys operation reference', 'merchantcode' => 'Merchant code',
			'terminal' => 'Terminal', 'merchant_order' => 'Order (12 digits)', 'amount' => 'Amount in cents',
			'currency' => 'Currency code (978 for EUR)', 'transactiontype' => 'Operation type (0 for sale)',
			'response' => 'Response (4 digits)', 'authorisationcode' => 'Authorization code (6 characters when available)' );
		?>
		<h2>Record a portal check</h2>
		<p>Use references up to 100 characters. Start with a letter or digit and use only English letters, digits, dots, underscores, slashes or hyphens.
			Keep card data, personal information and screenshots out of WordPress.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="attempt_id" value="<?php echo esc_attr( $row->attempt_id ); ?>">
			<input type="hidden" name="environment" value="<?php echo esc_attr( $row->environment ); ?>">
			<?php wp_nonce_field( Reconciliation::nonce_action( $row->environment, $row->attempt_id ), '_wpnonce', false ); ?>
			<p><label>Evidence reference <input name="evidence_reference" maxlength="100" required></label></p>
			<p><label>Decision
				<select name="decision" required>
					<option value="">Select a result</option>
					<option value="inconclusive">No result or uncertain · keep pending</option>
					<option value="sale">Confirmed sale · record payment</option>
					<option value="final_unpaid">Final unpaid closure · allow retry if eligible</option>
				</select>
			</label></p>
			<p>For a confirmed result, copy each field from the <?php echo esc_html( $row->environment ); ?> portal. Preserve leading zeros.
				For an empty or uncertain search, submit only the evidence reference and decision.</p>
			<table class="form-table" role="presentation">
			<?php foreach ( $fields as $name => $label ) : ?>
				<tr><th scope="row"><label for="onz-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label></th>
					<td><input id="onz-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" maxlength="100"></td></tr>
			<?php endforeach; ?>
			</table>
			<p>A decline, cancellation, timeout or elapsed time alone cannot release an order. Closure requires a matching terminal test on file.</p>
			<p><label><input type="checkbox" name="closed" value="1"> For final unpaid closure only, I confirmed the entire order is unpaid and can no longer charge.</label></p>
			<button class="button button-primary" type="submit">Record portal decision</button>
		</form>
		<?php
	}
}
