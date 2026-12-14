<?php
use Onzite\Payments\Admin\GeneralSettings;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Notifications\StaffEmail;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class StaffEmailTest extends TestCase {
	private const HOOK = 'onz_payments_staff_email';
	private array $mail = array();
	private array $server;

	protected function setUp(): void {
		$this->server = $_SERVER;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		add_filter( 'pre_wp_mail', array( $this, 'capture' ), PHP_INT_MAX, 2 );
		$this->admin();
	}

	private function admin(): void {
		wp_set_current_user( (int) username_exists( 'fixture-admin' ) );
	}

	public function capture( $result, $mail ): bool {
		$this->mail[] = $mail;
		return true;
	}

	protected function tearDown(): void {
		delete_option( 'onz_payments_staff_email' );
		wp_clear_scheduled_hook( self::HOOK );
		remove_filter( 'pre_wp_mail', array( $this, 'capture' ), PHP_INT_MAX );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
		$_SERVER = $this->server;
	}

	private function screen(): string {
		ob_start();
		GeneralSettings::render();
		return ob_get_clean();
	}

	private function form( mixed $recipient ): array {
		self::assertSame( 1, preg_match( '/name="staff_nonce" value="([^"]+)"/', $this->screen(), $match ) );
		return array( 'staff_nonce' => $match[1], 'staff_email' => $recipient );
	}

	private function configure( string $address = 'staff@example.test' ): void {
		$this->admin();
		self::assertTrue( StaffEmail::save( $this->form( $address ) ) );
	}

	private function sale( bool $duplicate = false ): string {
		global $wpdb;
		verification_fixture();
		$terms = registration_terms();
		$id = registration_post( $terms )->get_data()['request_id'];
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $id );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => 'private draft',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_attempts', $id ) );
		$fields = verification_fields( array(
			'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0',
			'Ds_Response' => '0099', 'Ds_AuthorisationCode' => 'AZ0001',
		) );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		if ( $duplicate ) {
			self::assertSame( 200, verification_post( $fields )->get_status() );
		}
		return $order;
	}

	public function test_async_once_and_recipient_boundaries(): void {
		$this->sale();
		do_action( self::HOOK );
		$this->configure();
		$this->sale();
		$this->configure( 'next@example.test' );
		do_action( self::HOOK );
		$this->configure( '' );
		$this->sale();
		$this->configure();
		$order = $this->sale( true );
		$this->configure();
		self::assertSame( array(), $this->mail );
		do_action( self::HOOK );
		do_action( self::HOOK );
		self::assertCount( 1, $this->mail );
		$mail = $this->mail[0];
		self::assertSame( 'staff@example.test', $mail['to'] );
		self::assertStringContainsString( 'SANDBOX', $mail['subject'] );
		foreach ( array( 'SANDBOX', 'Invoice 1', 'EUR 12.50', $order, 'AZ0001', 'Verified', 'UTC' ) as $field ) {
			self::assertStringContainsString( $field, $mail['message'] );
		}
		foreach ( array( 'payer@example.test', 'private draft', 'https://' ) as $secret ) {
			self::assertStringNotContainsString( $secret, serialize( $mail ) );
		}
	}

	public function test_mail_failure_does_not_repeat_or_stop_new_sales(): void {
		$this->configure();
		$this->sale();
		$this->sale();
		$last = $this->sale();
		$fail = function () {
			do_action( self::HOOK );
			if ( 1 === count( $this->mail ) ) {
				throw new RuntimeException( 'private transport message' );
			}
			return count( $this->mail ) > 2;
		};
		add_filter( 'pre_wp_mail', $fail, PHP_INT_MAX );
		try {
			do_action( self::HOOK );
		} finally {
			remove_filter( 'pre_wp_mail', $fail, PHP_INT_MAX );
		}
		do_action( self::HOOK );
		self::assertCount( 3, $this->mail );
		self::assertStringContainsString( $last, $this->mail[2]['message'] );
		$this->admin();
		self::assertStringContainsString( 'failed or uncertain', $this->screen() );
		self::assertStringNotContainsString( 'private transport', $this->screen() );
	}

	public function test_blocked_lower_receipt_cannot_be_skipped(): void {
		global $wpdb;
		$this->configure();
		$first = $this->sale();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$timeout = (int) $wpdb->get_var( 'SELECT @@innodb_lock_wait_timeout' );
		try {
			$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
			$other->query( 'START TRANSACTION' );
			// A second connection allocates an intervening sequence but leaves it uncommitted.
			$table = $wpdb->prefix . 'onz_payments_payments';
			$attempt = $wpdb->get_var( $wpdb->prepare( 'SELECT attempt_id FROM %i ORDER BY receipt_sequence DESC LIMIT 1', $table ) );
			self::assertSame( 1, $other->insert( $table, array(
				'payment_id' => wp_generate_uuid4(), 'attempt_id' => $attempt,
				'sale_key' => 'uncommitted', 'verified_at' => gmdate( 'Y-m-d H:i:s' ),
			) ) );
			$second = $this->sale();
			do_action( self::HOOK );
			self::assertCount( 1, $this->mail );
		} finally {
			$other->query( 'ROLLBACK' );
			$other->close();
			$wpdb->query( "SET SESSION innodb_lock_wait_timeout = $timeout" );
		}
		do_action( self::HOOK );
		self::assertCount( 2, $this->mail );
		self::assertStringContainsString( $first, $this->mail[0]['message'] );
		self::assertStringContainsString( $second, $this->mail[1]['message'] );
	}

	public function test_protected_single_recipient_and_stale_forms(): void {
		self::assertFalse( wp_next_scheduled( self::HOOK ) );
		$form = $this->form( 'staff@example.test' );
		foreach ( array( 'invalid', array(), 'a@example.test,b@example.test', "a@example.test\r\nBcc: b@example.test" ) as $bad ) {
			self::assertFalse( StaffEmail::save( $this->form( $bad ) ) );
		}
		self::assertFalse( StaffEmail::save( array( 'staff_nonce' => 'bad' ) + $form ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertFalse( StaffEmail::save( $form ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		self::assertTrue( StaffEmail::save( $form ) );
		self::assertNotFalse( wp_next_scheduled( self::HOOK ) );
		self::assertFalse( StaffEmail::save( array( 'staff_email' => 'other@example.test' ) + $form ) );
		self::assertStringContainsString( 'staff@example.test', $this->screen() );
		wp_set_current_user( registration_user( 'mail-subscriber' ) );
		self::assertSame( '', $this->screen() );
		$generation = json_decode( get_option( self::HOOK ), true )['generation'];
		self::assertFalse( StaffEmail::save( array( 'staff_nonce' => wp_create_nonce( self::HOOK . $generation ) ) + $form ) );
		$this->admin();
		self::assertTrue( StaffEmail::save( $this->form( '' ) ) );
		self::assertFalse( wp_next_scheduled( self::HOOK ) );
		self::assertFalse( StaffEmail::save( $form ) );
	}

	public function test_competing_session_cannot_claim_or_change_recipient_and_backlog_is_bounded(): void {
		global $wpdb;
		$this->configure();
		for ( $i = 0; $i < 11; ++$i ) {
			$this->sale();
		}
		$this->admin();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$key = hash( 'sha256', DB_NAME . ':' . $wpdb->options . ':' . self::HOOK );
		try {
			self::assertSame( '1', $other->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) );
			do_action( self::HOOK );
			self::assertSame( array(), $this->mail );
			self::assertFalse( StaffEmail::save( $this->form( 'other@example.test' ) ) );
		} finally {
			$other->close();
		}
		do_action( self::HOOK );
		self::assertCount( 10, $this->mail );
		do_action( self::HOOK );
		self::assertCount( 11, $this->mail );
		self::assertSame( array( 'staff@example.test' ), array_unique( array_column( $this->mail, 'to' ) ) );
	}

	public static function cron_failures(): array {
		return array( 'rejected' => array( false ), 'exception' => array( true ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'cron_failures' )]
	public function test_schedule_failure_preserves_save_and_callback_and_warns_until_repair( bool $throws ): void {
		$attempts = 0;
		$fail = static function ( $pre, $event ) use ( $throws, &$attempts ) {
			if ( self::HOOK !== $event->hook ) {
				return $pre;
			}
			++$attempts;
			if ( $throws ) {
				throw new RuntimeException( 'private scheduler detail' );
			}
			return false;
		};
		add_filter( 'pre_schedule_event', $fail, 10, 2 );
		try {
			$this->configure();
			do_action( 'init' );
			self::assertGreaterThanOrEqual( 2, $attempts );
			self::assertFalse( wp_next_scheduled( self::HOOK ) );
			self::assertStringContainsString( 'not scheduled', $this->screen() );
			self::assertStringNotContainsString( 'private scheduler detail', $this->screen() );
			$this->sale( true );
			self::assertSame( array(), $this->mail );
		} finally {
			remove_filter( 'pre_schedule_event', $fail );
		}
		$this->admin();
		$this->configure();
		self::assertNotFalse( wp_next_scheduled( self::HOOK ) );
		self::assertStringNotContainsString( 'not scheduled', $this->screen() );
		do_action( self::HOOK );
		self::assertCount( 1, $this->mail );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'cron_failures' )]
	public function test_failed_clear_cannot_reenable_mail( bool $throws ): void {
		$this->configure();
		$fail = static function ( $pre, $hook ) use ( $throws ) {
			if ( self::HOOK !== $hook ) {
				return $pre;
			}
			if ( $throws ) {
				throw new RuntimeException( 'private scheduler detail' );
			}
			return false;
		};
		add_filter( 'pre_clear_scheduled_hook', $fail, 10, 2 );
		try {
			$this->configure( '' );
			self::assertNotFalse( wp_next_scheduled( self::HOOK ) );
			$this->sale();
			do_action( self::HOOK );
			self::assertSame( array(), $this->mail );
		} finally {
			remove_filter( 'pre_clear_scheduled_hook', $fail );
		}
		do_action( self::HOOK );
		self::assertFalse( wp_next_scheduled( self::HOOK ) );
	}

	public function test_schedule_lookup_exception_is_isolated_from_init_and_settings(): void {
		$this->configure();
		$fail = static function ( $pre, $hook ) {
			if ( self::HOOK === $hook ) {
				throw new RuntimeException( 'private scheduler detail' );
			}
			return $pre;
		};
		add_filter( 'pre_get_scheduled_event', $fail, 10, 2 );
		try {
			do_action( 'init' );
			self::assertStringContainsString( 'not scheduled', $this->screen() );
			$this->sale();
		} finally {
			remove_filter( 'pre_get_scheduled_event', $fail );
		}
	}

	public static function aliases(): array {
		return array(
			'case' => array( strtoupper( self::HOOK ) ),
			'case and padding' => array( 'Onz_Payments_Staff_Email   ' ),
			'collation equivalent' => array( 'ónz_payments_staff_email' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'aliases' )]
	public function test_option_alias_cannot_change_recipient_or_rewind_cursor( string $alias ): void {
		$this->configure();
		$before = get_option( self::HOOK );
		$this->sale();
		do_action( self::HOOK );
		$this->sale();
		try {
			$forged = str_replace( 'staff@example.test', 'other@example.test', $before );
			update_option( $alias, $forged );
			do_action( self::HOOK );
			self::assertSame( array( 'staff@example.test', 'staff@example.test' ), array_column( $this->mail, 'to' ) );
		} finally {
			delete_option( $alias );
		}
	}

	public function test_generic_option_edit_cannot_retarget_pending_mail(): void {
		$this->configure();
		$this->sale();
		$state = json_decode( get_option( self::HOOK ), true );
		$state['email'] = 'other@example.test';
		update_option( self::HOOK, wp_json_encode( $state ) );
		do_action( self::HOOK );
		self::assertSame( 'staff@example.test', $this->mail[0]['to'] );
	}

	public function test_cutover_waits_for_an_unsettled_tail(): void {
		global $wpdb;
		$this->configure();
		$this->sale();
		$this->admin();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$timeout = (int) $wpdb->get_var( 'SELECT @@innodb_lock_wait_timeout' );
		try {
			$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
			$other->query( 'START TRANSACTION' );
			$other->get_var( $wpdb->prepare(
				'SELECT receipt_sequence FROM %i ORDER BY receipt_sequence DESC LIMIT 1 FOR UPDATE',
				$wpdb->prefix . 'onz_payments_payments'
			) );
			self::assertFalse( StaffEmail::save( $this->form( 'other@example.test' ) ) );
		} finally {
			$other->query( 'ROLLBACK' );
			$other->close();
			$wpdb->query( "SET SESSION innodb_lock_wait_timeout = $timeout" );
		}
		do_action( self::HOOK );
		self::assertSame( 'staff@example.test', $this->mail[0]['to'] );
	}

	public function test_never_claim_inside_an_existing_transaction(): void {
		global $wpdb;
		$this->configure();
		$this->sale();
		$wpdb->query( 'START TRANSACTION' );
		try {
			do_action( self::HOOK );
			self::assertSame( array(), $this->mail );
		} finally {
			$wpdb->query( 'ROLLBACK' );
		}
		do_action( self::HOOK );
		self::assertCount( 1, $this->mail );
	}
}
