<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Delivery\Outbox;
use Onzite\Payments\Delivery\PowerAutomate;
use Onzite\Payments\Delivery\SharePointConfig;
use Onzite\Payments\Payments\ReceiptStore;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

final class DeliveryRecovery {
	private const PAGE = 'options-general.php?page=onzite-payments&tab=sharepoint';
	private const ACTION = 'onz_payments_recover_delivery';
	private const REPLAY = 'onz_payments_replay_delivery';

	public static function hooks(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'post' ) );
		add_action( 'admin_post_' . self::REPLAY, array( self::class, 'post_replay' ) );
	}

	private static function authorized(): bool {
		return current_user_can( 'manage_options' ) && Schema::VERSION === (int) get_option( 'onz_payments_schema_version' );
	}

	/** Include the previous audit ID so even identical same-second failures need a fresh form. */
	private static function replay_terms( array $row, array $module ): array {
		global $wpdb;
		$prefix = 'onz_payments_replay_' . $row['event_id'] . '_';
		$previous = Connection::query( $wpdb->dbh, $wpdb->prepare(
			'SELECT COALESCE(MAX(option_id), 0) FROM %i WHERE option_name LIKE %s',
			$wpdb->options, $wpdb->esc_like( $prefix ) . '%'
		) )->fetch_row()[0];
		$key = $prefix . $previous;
		$terms = array( $key, $row['environment'], $row['source'], $row['destination'], $module['fields'], $row['digest'],
			$row['attempts'], $row['last_status'], $row['last_attempt_at'], $row['available_at'] );
		return array( $key, self::REPLAY . '_' . hash( 'sha256', json_encode( $terms, JSON_THROW_ON_ERROR ) ) );
	}

	public static function replay_form( array $row, array $module ): void {
		if ( ! self::authorized() || 'enabled' !== $module['state'] || $row['source'] !== $module['source'] ||
			$row['destination'] !== $module['destination'] || null !== $row['worker_id'] || null !== $row['locked_until'] ) {
			return;
		}
		try {
			[, $action] = self::replay_terms( $row, $module );
		} catch ( \Throwable ) {
			echo '<p>Replay unavailable. Reload to try again.</p>';
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::REPLAY ); ?>">
			<input type="hidden" name="environment" value="<?php echo esc_attr( $row['environment'] ); ?>">
			<input type="hidden" name="event_id" value="<?php echo esc_attr( $row['event_id'] ); ?>">
			<?php wp_nonce_field( $action, 'replay_' . $row['event_id'], false ); ?>
			<p><button class="button" type="submit">Requeue failed <?php echo esc_html( $row['environment'] ); ?> delivery</button></p>
			Restarts automatic retries with the original event ID and body.
		</form>
		<?php
	}

	public static function post_replay(): void {
		$id = $_POST['event_id'] ?? null;
		$environment = $_POST['environment'] ?? null;
		$nonce = is_string( $id ) ? ( $_POST[ 'replay_' . $id ] ?? null ) : null;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_string( $environment ) ||
			! is_string( $nonce ) || ! self::replay( $id, $nonce, $environment ) ) {
			wp_die( 'Unable to requeue this delivery. Check permissions, configuration and delivery status, then reload.', '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( admin_url( self::PAGE . '&environment=' . $environment ) );
		exit;
	}

	public static function replay( string $id, string $nonce, string $environment = 'sandbox' ): bool {
		return self::requeue( $id, $nonce, $environment );
	}

	/** Require explicit user and production opt-in on this invocation. Inherited defaults are insufficient. */
	public static function replay_cli( string $id, string $environment = 'sandbox' ): bool {
		if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI ||
			( 'production' === $environment && ! in_array( '--environment=production', $GLOBALS['argv'] ?? array(), true ) ) ) {
			return false;
		}
		$operator = \WP_CLI::get_config( 'user' );
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! is_string( $operator ) || ! in_array( '--user=' . $operator, $GLOBALS['argv'] ?? array(), true ) ||
			! in_array( $operator, array( (string) $user->ID, $user->user_login ), true ) ) {
			return false;
		}
		return self::requeue( $id, null, $environment );
	}

	/** Lock the original failure and its verified invoice. Only the CLI entry point can omit a form nonce. */
	private static function requeue( string $id, ?string $nonce, string $environment ): bool {
		global $wpdb;
		if ( ! self::authorized() || ! wp_is_uuid( $id, 4 ) || ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
			return false;
		}
		$config = RequestService::config();
		$module = Outbox::binding( $environment, $config );
		if ( 'enabled' !== ( $module['state'] ?? null ) ||
			( 'production' === $environment && ! PowerAutomate::route_allowed( $environment, $module['destination'], $config ) ) ) {
			return false;
		}
		$prefix = $wpdb->prefix . 'onz_payments_';
		$db = $wpdb->dbh;
		if ( ! $db->begin_transaction() ) {
			return false;
		}
		try {
			$row = Connection::query( $db, $wpdb->prepare(
				"SELECT d.event_id, d.environment, d.destination, d.payload, SHA2(d.payload, 256) AS digest,
					d.attempts, d.last_status, d.last_attempt_at, d.available_at, p.payment_id, p.authorization_code,
					p.paid_at, p.verified_at, a.attempt_id, a.request_id, a.provider, a.merchant_order, a.reference,
					a.amount_cents, a.currency, a.customer_comment, r.source, r.source_request_id
				FROM %i d JOIN %i e USING (event_id) JOIN %i p USING (payment_id) JOIN %i a USING (attempt_id)
				JOIN %i r ON r.request_id = a.request_id AND r.environment = a.environment
				JOIN %i g ON g.request_id = r.request_id AND g.environment = r.environment
				WHERE d.event_id = %s AND d.destination = %s AND d.environment = %s AND a.environment = d.environment
					AND d.state = 'failed' AND d.worker_id IS NULL AND d.locked_until IS NULL
					AND a.state = 'verified' AND g.type = 'invoice_link' FOR UPDATE",
				$prefix . 'deliveries', $prefix . 'events', $prefix . 'payments', $prefix . 'attempts',
				$prefix . 'requests', $prefix . 'access_grants', $id, $module['destination'], $environment
			) )->fetch_assoc();
			if ( ! $row || $module['source'] !== $row['source'] ) {
				$db->rollback();
				return false;
			}
			[ $key, $action ] = self::replay_terms( $row, $module );
			$event = ReceiptStore::event( $row ) + array( 'customer_comment' => $row['customer_comment'] );
			if ( ( null !== $nonce && ! wp_verify_nonce( $nonce, $action ) ) ||
				! SharePointConfig::selection_is_current( $db, $module, environment: $environment ) ||
				json_encode( array_intersect_key( $event, array_flip( $module['fields'] ) ) ) !== $row['payload'] ) {
				$db->rollback();
				return false;
			}

			// Append a non-autoloaded option on the pinned connection. A nontransactional audit must fail closed.
			$audit = array( 'actor' => get_current_user_id(), 'replayed_at' => gmdate( 'c' ), 'event_id' => $id,
				'environment' => $environment, 'destination' => $row['destination'], 'source' => $row['source'],
				'attempts' => (int) $row['attempts'], 'last_status' => (int) $row['last_status'], 'last_attempt_at' => $row['last_attempt_at'] );
			Connection::query( $db, $wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload)
				SELECT %s, %s, 'no' FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND ENGINE = 'InnoDB'",
				$wpdb->options, $key, json_encode( $audit, JSON_THROW_ON_ERROR ), $wpdb->options
			) );
			if ( 1 !== $db->affected_rows ) {
				$db->rollback();
				return false;
			}
			Connection::query( $db, $wpdb->prepare(
				"UPDATE %i SET state = 'pending', attempts = 0, available_at = UTC_TIMESTAMP(), last_status = NULL, last_attempt_at = NULL
				WHERE event_id = %s AND destination = %s AND environment = %s AND state = 'failed' AND worker_id IS NULL AND locked_until IS NULL",
				$prefix . 'deliveries', $id, $row['destination'], $environment
			) );
			if ( 1 === $db->affected_rows && $db->commit() ) {
				return true;
			}
		} catch ( \Throwable ) {
			// Keep receipt and database details out of the admin response.
		}
		$db->rollback();
		return false;
	}

	public static function notice(): void {
		global $wpdb;
		if ( ! self::authorized() ) {
			return;
		}
		foreach ( $wpdb->get_col( $wpdb->prepare(
			'SELECT DISTINCT a.environment FROM %i x JOIN %i e USING (event_id) JOIN %i p USING (payment_id)
			JOIN %i a USING (attempt_id) WHERE x.recovered_at IS NULL',
			$wpdb->prefix . 'onz_payments_delivery_errors', $wpdb->prefix . 'onz_payments_events',
			$wpdb->prefix . 'onz_payments_payments', $wpdb->prefix . 'onz_payments_attempts'
		) ) as $environment ) {
			echo '<div class="notice notice-error"><p>' . esc_html( ucfirst( $environment ) ) . ' SharePoint configuration prevented payment queueing. ';
			echo '<a href="' . esc_url( admin_url( self::PAGE . '&environment=' . rawurlencode( $environment ) . '#recovery' ) ) . '">Review affected events</a></p></div>';
		}
	}

	/** Never accept a destination or field list from the browser. Pin exactly what staff reviewed. */
	private static function proposal( array $row, array $config ): ?array {
		$module = Outbox::binding( $row['environment'], $config );
		if ( ! $module || $row['source'] !== $module['source'] ||
			( 'production' === $row['environment'] && 'enabled' === $module['state'] &&
				! PowerAutomate::route_allowed( 'production', $module['destination'], $config ) ) ||
			( null !== $row['destination'] && $row['destination'] !== $module['destination'] ) ) {
			return null;
		}
		$terms = array( $row['event_id'], $row['environment'], $row['source'], $module['state'], $module['destination'], $module['fields'] );
		return array( 'action' => self::ACTION . '_' . hash( 'sha256', wp_json_encode( $terms ) ),
			'destination' => $module['destination'], 'state' => $module['state'], 'fields' => $module['fields'] );
	}

	/** Only load receipt and comment columns for the one locked event being recovered. */
	private static function pending( ?string $event = null, ?string $environment = null ): string {
		global $wpdb;
		$details = null === $event ? '' : ', a.request_id, a.amount_cents, a.currency, a.provider,
			a.merchant_order, a.customer_comment, p.payment_id, p.authorization_code, p.paid_at, p.verified_at, r.source_request_id';
		$sql = $wpdb->prepare(
			"SELECT x.event_id, x.destination, x.reason, a.environment, a.attempt_id, a.reference, r.source $details
			FROM %i x JOIN %i e ON e.event_id = x.event_id JOIN %i p ON p.payment_id = e.payment_id
			JOIN %i a ON a.attempt_id = p.attempt_id JOIN %i r ON r.request_id = a.request_id AND r.environment = a.environment
			JOIN %i g ON g.request_id = r.request_id AND g.environment = r.environment
			WHERE x.recovered_at IS NULL AND g.type = 'invoice_link' AND a.state = 'verified'",
			$wpdb->prefix . 'onz_payments_delivery_errors', $wpdb->prefix . 'onz_payments_events',
			$wpdb->prefix . 'onz_payments_payments', $wpdb->prefix . 'onz_payments_attempts',
			$wpdb->prefix . 'onz_payments_requests', $wpdb->prefix . 'onz_payments_access_grants'
		);
		if ( null !== $environment ) {
			$sql .= $wpdb->prepare( ' AND a.environment = %s', $environment );
		}
		return $sql . ( null === $event ? ' ORDER BY x.created_at, x.event_id' : $wpdb->prepare( ' AND x.event_id = %s FOR UPDATE', $event ) );
	}

	public static function render( ?string $environment = null ): void {
		global $wpdb;
		if ( ! self::authorized() ) {
			return;
		}
		$config = RequestService::config();
		foreach ( $wpdb->get_results( self::pending( null, $environment ), ARRAY_A ) as $row ) {
			$id = $row['event_id'];
			$link = Settings::url( array( 'environment' => $row['environment'], 'attempt' => $row['attempt_id'] ) );
			$proposal = self::proposal( $row, $config );
			?>
			<div class="notice notice-warning inline">
				<p><strong>Recovery needed for <a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $row['reference'] ); ?></a></strong>
					— <?php echo esc_html( $row['reason'] ); ?> at verification</p>
				<p>SharePoint event <code><?php echo esc_html( $id ); ?></code>
					<?php echo esc_html( $row['environment'] . ' / ' . $row['source'] ); ?></p>
				<?php if ( $proposal ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="environment" value="<?php echo esc_attr( $row['environment'] ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
						<input type="hidden" name="event_id" value="<?php echo esc_attr( $id ); ?>">
						<?php wp_nonce_field( $proposal['action'], 'nonce_' . $id, false ); ?>
						<p>Queue for <?php echo esc_html( $proposal['destination'] . ' (' . $proposal['state'] . ')' ); ?></p>
						<p>Included fields &nbsp; <?php echo esc_html( implode( ', ', $proposal['fields'] ) ); ?></p>
						<p><button class="button" type="submit">Queue this verified event</button></p>
					</form>
				<?php else : ?>
					<p>Correct the deployment configuration for this source and reload.
						<?php echo $row['destination'] ? esc_html( 'Original destination ID ' . $row['destination'] ) : ''; ?></p>
				<?php endif; ?>
			</div>
			<?php
		}
	}

	public static function post(): void {
		$id = $_POST['event_id'] ?? null;
		$environment = $_POST['environment'] ?? null;
		$nonce = is_string( $id ) ? ( $_POST[ 'nonce_' . $id ] ?? null ) : null;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_string( $environment ) ||
			! is_string( $nonce ) || ! self::recover( $id, $nonce, $environment ) ) {
			wp_die( 'Unable to queue this event. Check permissions and configuration, then reload.', '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( admin_url( self::PAGE . '&environment=' . $environment ) );
		exit;
	}

	/** Serialize competing staff submissions. Keep the audit marker even after future delivery. */
	public static function recover( string $id, string $nonce, string $environment = 'sandbox' ): bool {
		global $wpdb;
		if ( ! self::authorized() || ! wp_is_uuid( $id, 4 ) || ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
			return false;
		}
		$config = RequestService::config();
		$db = $wpdb->dbh;
		if ( ! $db->begin_transaction() ) {
			return false;
		}
		try {
			$row = Connection::query( $db, self::pending( $id, $environment ) )->fetch_assoc();
			$proposal = $row ? self::proposal( $row, $config ) : null;
			if ( ! $proposal || ! wp_verify_nonce( $nonce, $proposal['action'] ) ||
				! SharePointConfig::selection_is_current( $db, $proposal, environment: $environment ) ) {
				$db->rollback();
				return false;
			}
			if ( ! Outbox::enqueue( $db, ReceiptStore::event( $row ), $row['customer_comment'], $config ) ) {
				$db->rollback();
				return false;
			}
			Connection::query( $db, $wpdb->prepare(
				'UPDATE %i SET recovered_at = UTC_TIMESTAMP(), recovered_by = %d, destination = %s WHERE event_id = %s AND recovered_at IS NULL',
				$wpdb->prefix . 'onz_payments_delivery_errors', get_current_user_id(), $proposal['destination'], $id
			) );
			if ( 1 === $db->affected_rows && $db->commit() ) {
				return true;
			}
		} catch ( \Throwable ) {
			// Never expose database or receipt details in the staff response.
		}
		$db->rollback();
		return false;
	}
}
