<?php
namespace Onzite\Payments\Checkout;

use mysqli;
use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Providers\Redsys\Mode;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use RuntimeException;

final class OrderRecovery {
	public const MAX_SUFFIX = 99999999;

	private static function authorized(): bool {
		return current_user_can( 'manage_options' ) && Schema::VERSION === (int) get_option( 'onz_payments_schema_version' );
	}

	/**
	 * Under READ COMMITTED, lock the permanent first row before reading the newest audit entry.
	 * The append and the state change are the same write. An unlocked snapshot is for display only.
	 */
	public static function lock( mysqli $db ): void {
		global $wpdb;
		if ( ! Connection::query( $db, $wpdb->prepare( 'SELECT id FROM %i WHERE id = 1 FOR UPDATE', $wpdb->prefix . 'onz_payments_order_recovery' ) )->fetch_row() ) {
			throw new RuntimeException( 'Order recovery unavailable.' );
		}
	}

	private static function state( mysqli $db, ?array $terminal, string $environment ): array {
		global $wpdb;
		// Pay and staff mutations hold the recovery lock here. Callbacks never allocate an order.
		if ( ! Schema::order_series_valid( $db ) ) {
			throw new RuntimeException( 'Unsafe order series.' );
		}
		$table = $wpdb->prefix . 'onz_payments_order_recovery';
		$attempts = $wpdb->prefix . 'onz_payments_attempts';
		// Row 1 supplies the install state for both environments until their first action.
		$last = Connection::query( $db, $wpdb->prepare(
			'SELECT * FROM %i WHERE environment = %s OR id = 1 ORDER BY id DESC LIMIT 1', $table, $environment
		) )->fetch_assoc();
		if ( ! $last || ! in_array( $last['operation'], array( 'install', 'pause', 'advance', 'resume' ), true ) ) {
			throw new RuntimeException( 'Missing order recovery state.' );
		}
		$merchant = $terminal['merchant'] ?? '';
		$prefix = $terminal['order_prefix'] ?? '';
		$number = $terminal['terminal'] ?? '';
		// Old approvals remain binding. The attempt primary key is only a history cursor.
		$row = Connection::query( $db, $wpdb->prepare(
			"SELECT next_suffix AS counter, (SELECT MAX(next_suffix) FROM %i WHERE environment = %s) AS minimum_suffix,
				(SELECT MAX(merchant_order) FROM %i WHERE environment = %s AND merchant = %s
					AND merchant_order BETWEEN %s AND %s) AS retained
			FROM %i WHERE environment = %s",
			$table, $environment, $attempts, $environment, $merchant, $prefix . '00000000', $prefix . '99999999',
			$wpdb->prefix . 'onz_payments_order_series', $environment
		) )->fetch_assoc();
		if ( ! $row || (int) $row['counter'] < 1 ) {
			throw new RuntimeException( 'Missing order counter.' );
		}
		$paused = in_array( $last['operation'], array( 'pause', 'advance' ), true );
		// During recovery also count orders recorded by staff that no longer have a local attempt.
		$retained = $row['retained'];
		if ( $paused && $terminal ) {
			$prior = Connection::query( $db, $wpdb->prepare(
				"SELECT MAX(highest) FROM %i WHERE environment = %s AND merchant = %s AND order_prefix = %s AND highest <> ''",
				$table, $environment, $merchant, $prefix
			) )->fetch_row()[0];
			$retained = max( $retained, $prior );
		}
		$next = max( (int) $row['counter'], (int) $row['minimum_suffix'], 1 + (int) substr( $retained ?? '', 4 ) );
		$matches = $terminal && $merchant === $last['merchant'] && $number === $last['terminal'] && $prefix === $last['order_prefix'];
		return array(
			'environment' => $environment, 'revision' => $last['revision'], 'merchant' => $merchant, 'terminal' => $number, 'prefix' => $prefix,
			'last' => 'install' === $last['operation'] ? null : $last,
			'next' => $next, 'retained' => $retained, 'paused' => $paused,
			'approved' => $matches && 'advance' === $last['operation'] && $next <= self::MAX_SUFFIX && $next === (int) $last['next_suffix'],
			'open' => 'install' === $last['operation'] || ( $matches && 'resume' === $last['operation'] ),
		);
	}

	/** Write on the locked connection so a failed claim or recovery also rolls back its counter. */
	private static function raise_minimum( mysqli $db, string $environment, int $next ): void {
		global $wpdb;
		Connection::query( $db, $wpdb->prepare(
			'UPDATE %i SET next_suffix = %d WHERE environment = %s AND next_suffix < %d',
			$wpdb->prefix . 'onz_payments_order_series', $next, $environment, $next
		) );
	}

	/** Caller holds its request lock and must retain this lock through attempt insertion and commit. */
	public static function reserve( mysqli $db, array $terminal, string $environment = 'sandbox' ): ?int {
		if ( ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
			return null;
		}
		self::lock( $db );
		$state = self::state( $db, $terminal, $environment );
		if ( ! $state['open'] || $state['next'] > self::MAX_SUFFIX ) {
			return null;
		}
		self::raise_minimum( $db, $environment, $state['next'] + 1 );
		return 1 === $db->affected_rows ? $state['next'] : null;
	}

	public static function review( string $environment = 'sandbox' ): ?array {
		global $wpdb;
		if ( ! self::authorized() || ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
			return null;
		}
		try {
			return self::state( $wpdb->dbh, Checkout::terminal( RequestService::config(), $environment ), $environment );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Reject stale forms after another staff action or deployment change, even on a different worker. */
	public static function nonce_action( array $state, string $operation ): string {
		return 'onz_payments_order_' . implode( '_', array( $operation, $state['environment'], $state['revision'], $state['merchant'], $state['terminal'], $state['prefix'] ) );
	}

	private static function valid_order( mixed $order, string $prefix ): bool {
		return is_string( $order ) && preg_match( '/\A[0-9]{12}\z/', $order ) && substr( $order, 0, 4 ) === $prefix &&
			'00000000' !== substr( $order, 4 );
	}

	/** Staff supply full order numbers so that a suffix from the wrong collector cannot be pasted by mistake. */
	private static function proposal( array $state, array $form ): ?int {
		$next = $form['next'] ?? null;
		$highest = $form['highest'] ?? '';
		if ( ! $state['paused'] || ! self::valid_order( $next, $state['prefix'] ) ) {
			return null;
		}
		$suffix = (int) substr( $next, 4 );
		if ( $suffix < $state['next'] ) {
			return null;
		}
		if ( '1' === ( $form['unused'] ?? null ) ) {
			return '' === $highest && null === $state['retained'] ? $suffix : null;
		}
		if ( ! self::valid_order( $highest, $state['prefix'] ) || $highest >= $next || $highest < $state['retained'] ) {
			return null;
		}
		return $suffix;
	}

	/** Pause even with incomplete configuration. Reopening requires a checked range and a separate reconciliation. */
	public static function apply( array $form ): bool {
		global $wpdb;
		$operation = $form['operation'] ?? null;
		$reference = $form['reference'] ?? null;
		if ( ! self::authorized() || ! in_array( $operation, array( 'pause', 'advance', 'resume' ), true ) ||
			! is_string( $reference ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $reference ) ) {
			return false;
		}
		$nonce = $form[ 'nonce_' . $operation ] ?? null;
		$environment = $form['environment'] ?? 'sandbox';
		if ( ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
			return false;
		}
		$db = $wpdb->dbh;
		$transaction = false;
		try {
			Connection::query( $db, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
			$transaction = $db->begin_transaction();
			if ( ! $transaction ) {
				return false;
			}
			$terminal = Mode::locked_terminal( $db, $environment );
			$state = self::state( $db, $terminal, $environment );
			if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::nonce_action( $state, $operation ) ) ) {
				return false;
			}
			$next = match ( $operation ) {
				'pause' => ! $state['paused'] ? $state['next'] : null,
				'advance' => self::proposal( $state, $form ),
				'resume' => $state['approved'] && '1' === ( $form['reconciled'] ?? null ) ? $state['next'] : null,
			};
			if ( null === $next ) {
				return false;
			}
			if ( 'advance' === $operation ) {
				// An equal minimum is valid when staff confirm the existing safe range.
				self::raise_minimum( $db, $environment, $next );
			}
			Connection::query( $db, $wpdb->prepare(
				"INSERT INTO %i (revision, operation, actor, created_at, reference, environment, merchant, terminal,
					order_prefix, highest, previous_suffix, next_suffix)
				VALUES (%s, %s, %d, UTC_TIMESTAMP(), %s, %s, %s, %s, %s, %s, %d, %d)",
				$wpdb->prefix . 'onz_payments_order_recovery', wp_generate_uuid4(), $operation, get_current_user_id(),
				$reference, $environment, $state['merchant'], $state['terminal'], $state['prefix'],
				'advance' === $operation ? ( $form['highest'] ?? '' ) : '', $state['next'], $next
			) );
			if ( 1 === $db->affected_rows && $db->commit() ) {
				$transaction = false;
				return true;
			}
		} catch ( \Throwable ) {
			// A lost acknowledgement requires a fresh review of the durable state.
		} finally {
			if ( $transaction ) {
				try {
					$db->rollback();
				} catch ( RuntimeException ) {
					// Disconnect rolls back an uncommitted transaction.
				}
			}
		}
		return false;
	}
}
