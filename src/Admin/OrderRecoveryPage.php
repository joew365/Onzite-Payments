<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\OrderRecovery;

final class OrderRecoveryPage {
	private const SLUG = 'onzite-payments-order-recovery';
	private const ACTION = 'onz_payments_order_recovery';

	public static function hooks(): void {
		add_action( 'admin_menu', static function () {
			add_options_page( 'Redsys order recovery', 'Redsys order recovery', 'manage_options', self::SLUG, array( self::class, 'render' ) );
		} );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'post' ) );
	}

	public static function post(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! OrderRecovery::apply( wp_unslash( $_POST ) ) ) {
			wp_die( 'Unable to confirm this change. Reload recovery and check the recorded state, permissions and order range.', '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( add_query_arg( 'environment', $_POST['environment'] ?? 'sandbox', admin_url( 'options-general.php?page=' . self::SLUG ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$env = 'production' === ( $_GET['environment'] ?? '' ) ? 'production' : 'sandbox';
		$other = 'sandbox' === $env ? 'production' : 'sandbox';
		$state = OrderRecovery::review( $env );
		if ( ! $state ) {
			echo '<div class="notice notice-error"><p>Order recovery is unavailable. Keep checkout offline and check the database upgrade.</p></div>';
			return;
		}
		$last = $state['last'];
		?>
		<div class="wrap">
			<h1>Redsys order recovery · <?php echo esc_html( ucfirst( $env ) ); ?></h1>
			<p><a href="<?php echo esc_url( add_query_arg( 'environment', $other ) ); ?>">Review <?php echo esc_html( $other ); ?> recovery</a></p>
			<p>Sandbox and Production have independent order numbers. Pauses and approvals apply only to the selected environment.</p>
			<p>Keep checkout offline while restoring the database. Pause each affected environment on the restored site before admitting traffic.
				Orders already handed to Redsys may still settle.</p>
			<?php if ( $last ) : ?>
				<p>Last change <strong><?php echo esc_html( $last['operation'] ); ?></strong>
					by user <?php echo esc_html( $last['actor'] ); ?> on <?php echo esc_html( $last['created_at'] ); ?> UTC
					&ensp; Case <code><?php echo esc_html( $last['reference'] ); ?></code></p>
			<?php endif; ?>
			<?php if ( $state['prefix'] !== '' ) : ?>
				<p><?php echo esc_html( ucfirst( $env ) ); ?> merchant <code><?php echo esc_html( $state['merchant'] ); ?></code>
					&ensp; Terminal <code><?php echo esc_html( $state['terminal'] ); ?></code>
					&ensp; Prefix <code><?php echo esc_html( $state['prefix'] ); ?></code></p>
				<?php if ( $state['next'] > OrderRecovery::MAX_SUFFIX ) : ?>
					<p><strong>Order sequence exhausted. Keep checkout offline and contact operations.</strong></p>
				<?php else : ?>
					<p>Next local order <strong><?php echo esc_html( $state['prefix'] . sprintf( '%08d', $state['next'] ) ); ?></strong></p>
				<?php endif; ?>
			<?php else : ?>
				<p>Configure the <?php echo esc_html( $env ); ?> terminal before checking the range.</p>
			<?php endif; ?>
			<p>Use a case reference without personal data, credentials or payment details. Each change records your user ID and the UTC time.</p>
			<?php if ( ! $state['paused'] ) : ?>
				<?php if ( ! $state['open'] ) : ?>
					<p><strong>Starts blocked. The configured terminal or prefix differs from the last approved recovery.</strong></p>
				<?php endif; ?>
				<?php self::form( $state, 'pause', 'Pause new starts' ); ?>
			<?php else : ?>
				<h2>New starts paused</h2>
				<p>Check Redsys or acquirer records and retained attempts, including pending, failed and abandoned orders. SharePoint only corroborates completed sales.
					If the highest issued order is unknown, configure a verified unused prefix and reload.</p>
				<?php if ( $state['retained'] ) : ?>
					<p>Highest order recorded here for this prefix <code><?php echo esc_html( $state['retained'] ); ?></code></p>
				<?php endif; ?>
				<?php if ( '' !== $state['prefix'] && $state['next'] <= OrderRecovery::MAX_SUFFIX ) : ?>
					<?php self::form( $state, 'advance', 'Save next order and stay paused' ); ?>
					<?php if ( $state['approved'] ) : ?>
						<h2>Reconcile before reopening</h2>
						<?php self::form( $state, 'resume', 'Resume new starts' ); ?>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function form( array $state, string $operation, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="environment" value="<?php echo esc_attr( $state['environment'] ); ?>">
			<input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>">
			<?php wp_nonce_field( OrderRecovery::nonce_action( $state, $operation ), 'nonce_' . $operation, false ); ?>
			<?php if ( 'advance' === $operation ) : ?>
				<p><label>Highest issued order, including pending orders
					<input type="text" name="highest" inputmode="numeric" pattern="[0-9]{12}" maxlength="12"></label></p>
				<?php if ( null === $state['retained'] ) : ?>
					<p><label><input type="checkbox" name="unused" value="1"> I verified this prefix has never been used. Leave the highest order blank.</label></p>
				<?php endif; ?>
				<p><label>Next order (12 digits, above the highest issued and at least the local minimum)
					<input type="text" name="next" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" required></label></p>
			<?php elseif ( 'resume' === $operation ) : ?>
				<p><label><input type="checkbox" name="reconciled" value="1" required>
					I reconciled all requests in the restore gap and blocked further charges for paid or unresolved balances.</label></p>
			<?php endif; ?>
			<p><label>Case reference <input type="text" name="reference" maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{0,63}" required></label></p>
			<button class="button button-primary" type="submit"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
