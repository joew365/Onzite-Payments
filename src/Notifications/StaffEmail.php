<?php
namespace Onzite\Payments\Notifications;

use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

final class StaffEmail {
	private const KEY = 'onz_payments_staff_email';
	private static bool $busy = false;

	public static function hooks( string $plugin ): void {
		// The generic All Settings editor must never bypass the recipient cutover.
		add_filter( 'pre_update_option', array( self::class, 'protect' ), PHP_INT_MAX, 3 );
		add_action( self::KEY, array( self::class, 'dispatch' ) );
		add_action( 'admin_post_' . self::KEY, static function () {
			$saved = self::save( wp_unslash( $_POST ) );
			wp_safe_redirect( Settings::url( array( 'tab' => 'general', 'staff_saved' => $saved ? 'yes' : 'no' ) ) );
			exit;
		} );
		register_deactivation_hook( $plugin, self::clear( ... ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/** WordPress hooks are case sensitive, while the options unique key can fold case and accents. */
	public static function protect( mixed $input, string $name, mixed $old ): mixed {
		global $wpdb;
		if ( 0 === strcasecmp( trim( $name ), self::KEY ) ) {
			return $old;
		}
		// Only unusual spellings need an indexed comparison under the actual column collation.
		if ( preg_match( '/[^\x20-\x7e]/', $name ) && $wpdb->get_var( $wpdb->prepare(
			'SELECT 1 FROM %i WHERE option_name = %s AND option_name = %s', $wpdb->options, self::KEY, $name
		) ) ) {
			return $old;
		}
		return $input;
	}

	/** Cron filters can reject or throw. Keep optional scheduling outside the success criteria for a save or callback. */
	public static function schedule(): void {
		try {
			$raw = get_option( self::KEY );
			if ( is_string( $raw ) && isset( json_decode( $raw, true )['email'] ) && ! wp_next_scheduled( self::KEY ) ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, 'onz_payments_every_minute', self::KEY );
			}
		} catch ( \Throwable ) {
			// Retry on init. The settings page checks the actual schedule independently.
		}
	}

	private static function clear(): void {
		try {
			wp_clear_scheduled_hook( self::KEY );
		} catch ( \Throwable ) {
			// Disabled state is authoritative. A stale event retries cleanup under the lock.
		}
	}

	private static function scheduled(): bool {
		try {
			return (bool) wp_next_scheduled( self::KEY );
		} catch ( \Throwable ) {
			return false;
		}
	}

	private static function valid( mixed $email ): bool {
		return is_string( $email ) && strlen( $email ) <= 254 && is_email( $email ) === $email &&
			filter_var( $email, FILTER_VALIDATE_EMAIL ) === $email && ! preg_match( '/[,\s<>]/', $email );
	}

	/** Cached options are only scheduling hints. Never authorize mail from a stale object cache. */
	private static function state(): array {
		global $wpdb;
		$row = Connection::query( $wpdb->dbh, $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s AND BINARY option_name = %s', $wpdb->options, self::KEY, self::KEY
		) )->fetch_row();
		return $row ? json_decode( $row[0], true, 8, JSON_THROW_ON_ERROR ) : array();
	}

	private static function store( array $state ): void {
		global $wpdb;
		Connection::query( $wpdb->dbh, $wpdb->prepare(
			"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')
			ON DUPLICATE KEY UPDATE option_name = VALUES(option_name), option_value = VALUES(option_value)",
			$wpdb->options, self::KEY, json_encode( $state, JSON_THROW_ON_ERROR )
		) );
		wp_cache_delete( self::KEY, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Serialize changes and mail handoffs without holding financial transaction locks. */
	private static function exclusive( callable $work ): bool {
		global $wpdb;
		if ( self::$busy || Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			return false;
		}
		$db = $wpdb->dbh;
		$key = hash( 'sha256', DB_NAME . ':' . $wpdb->options . ':' . self::KEY );
		self::$busy = true;
		try {
			if ( ! (int) Connection::query( $db, $wpdb->prepare( 'SELECT IF(@@autocommit, GET_LOCK(%s, 0), 0)', $key ) )->fetch_row()[0] ) {
				return false;
			}
			try {
				// An explicit START TRANSACTION leaves @@autocommit true. Both engines reject
				// this next-statement isolation setting inside it. Only the option read consumes it.
				Connection::query( $db, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
				return $work( self::state() );
			} finally {
				Connection::query( $db, $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
			}
		} catch ( \Throwable ) {
			return false;
		} finally {
			self::$busy = false;
		}
	}

	public static function save( array $post ): bool {
		$email = $post['staff_email'] ?? null;
		$nonce = $post['staff_nonce'] ?? null;
		if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ||
			! is_string( $nonce ) || ( '' !== $email && ! self::valid( $email ) ) ) {
			return false;
		}
		return self::exclusive( static function ( array $state ) use ( $email, $nonce ) {
			global $wpdb;
			if ( ! wp_verify_nonce( $nonce, self::KEY . ( $state['generation'] ?? '' ) ) ) {
				return false;
			}
			if ( '' === $email ) {
				self::store( array( 'generation' => wp_generate_uuid4() ) );
				self::clear();
			} elseif ( $email !== ( $state['email'] ?? null ) ) {
				// Exclude the whole existing sequence range, even if a lower insert commits late.
				$last = Connection::query( $wpdb->dbh, $wpdb->prepare(
					'SELECT receipt_sequence FROM %i ORDER BY receipt_sequence DESC LIMIT 1 LOCK IN SHARE MODE',
					$wpdb->prefix . 'onz_payments_payments'
				) )->fetch_row();
				self::store( array( 'email' => $email, 'generation' => wp_generate_uuid4(), 'cursor' => (int) ( $last[0] ?? 0 ) ) );
			}
			if ( '' !== $email ) {
				self::schedule();
			}
			return true;
		} );
	}

	/** One claim per unique payment_id. A stale cron invocation cannot select a recipient. */
	public static function dispatch(): void {
		$deadline = microtime( true ) + 5;
		for ( $i = 0; $i < 10 && microtime( true ) < $deadline; ++$i ) {
			if ( ! self::exclusive( self::send_next( ... ) ) ) {
				break;
			}
		}
	}

	private static function send_next( array $state ): bool {
		global $wpdb;
		if ( ! isset( $state['email'] ) ) {
			self::clear();
			return false;
		}
		if ( ! self::valid( $state['email'] ?? null ) || ! is_int( $state['cursor'] ?? null ) || $state['cursor'] < 0 ) {
			return false;
		}
		$db = $wpdb->dbh;
		$thread = $db->thread_id;
		$prefix = $wpdb->prefix . 'onz_payments_';
		// Sequence allocation can precede commit. Wait for the first outstanding insert, never skip locked rows.
		$receipt = Connection::query( $db, $wpdb->prepare(
			'SELECT receipt_sequence, payment_id, attempt_id, authorization_code, verified_at
			FROM %i FORCE INDEX (PRIMARY) WHERE receipt_sequence > %d
			ORDER BY receipt_sequence LIMIT 1 LOCK IN SHARE MODE',
			$prefix . 'payments', $state['cursor']
		) )->fetch_assoc();
		if ( ! $receipt ) {
			return false;
		}
		$row = Connection::query( $db, $wpdb->prepare(
			'SELECT a.environment, a.amount_cents, a.merchant_order, r.reference
			FROM %i a JOIN %i r USING (request_id) WHERE a.attempt_id = %s',
			$prefix . 'attempts', $prefix . 'requests', $receipt['attempt_id']
		) )->fetch_assoc();
		if ( ! $row || ! in_array( $row['environment'], array( 'sandbox', 'production' ), true ) ) {
			return false;
		}
		$title = ( 'sandbox' === $row['environment'] ? '[SANDBOX TEST] ' : '' ) . 'Onzite payment verified';
		$cents = (int) $row['amount_cents'];
		$message = array(
			$title,
			'Reference: ' . $row['reference'],
			sprintf( 'Amount: EUR %d.%02d', intdiv( $cents, 100 ), $cents % 100 ),
			'Merchant order: ' . $row['merchant_order'],
			'Verified: ' . $receipt['verified_at'] . ' UTC',
		);
		if ( null !== $receipt['authorization_code'] ) {
			$message[] = 'Authorisation: ' . $receipt['authorization_code'];
		}

		// Consume before calling external filters. A crash or ambiguous failure must not trigger a repeat.
		$state['cursor'] = (int) $receipt['receipt_sequence'];
		self::store( array( 'uncertain' => $receipt['payment_id'] ) + $state );
		try {
			$accepted = wp_mail( $state['email'], $title, implode( "\n", $message ) );
		} catch ( \Throwable ) {
			$accepted = false;
		}
		// Mail filters can reconnect or switch blogs. Never restore old state outside this lock.
		if ( $db !== $wpdb->dbh || $thread !== $db->thread_id || $prefix !== $wpdb->prefix . 'onz_payments_' ) {
			return false;
		}
		if ( $accepted ) {
			self::store( $state );
		}
		return true;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		try {
			$state = self::state();
		} catch ( \Throwable ) {
			echo '<p>Staff email settings unavailable.</p>';
			return;
		}
		?>
		<div class="onz-editor">
			<h2>Staff payment confirmations</h2>
			<?php if ( isset( $state['email'] ) && ! self::scheduled() ) : ?>
				<p class="notice notice-warning inline" role="status">Staff email is enabled but the worker is not scheduled or its schedule could not be checked. Check WP-Cron and save again to retry.</p>
			<?php endif; ?>
			<?php if ( isset( $state['uncertain'] ) ) : ?>
				<p role="status">Last failed or uncertain mail handoff for payment <?php echo esc_html( $state['uncertain'] ); ?>. Check payment history. No automatic resend.</p>
			<?php endif; ?>
			<?php if ( isset( $_GET['staff_saved'] ) ) : ?>
				<p role="status"><?php echo 'yes' === $_GET['staff_saved'] ? 'Staff email saved.' : 'Staff email was not saved. Check the address, refresh and retry.'; ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::KEY ); ?>">
				<?php wp_nonce_field( self::KEY . ( $state['generation'] ?? '' ), 'staff_nonce' ); ?>
				<label for="staff-email">Staff email address</label>
				<input id="staff-email" type="email" name="staff_email" autocomplete="off" value="<?php echo esc_attr( $state['email'] ?? '' ); ?>">
				<p>Leave blank to disable. One mailbox receives new verified payments including sandbox tests. Changing or clearing the address discards pending notices.</p>
				<?php submit_button( 'Save staff email' ); ?>
			</form>
		</div>
		<?php
	}
}
