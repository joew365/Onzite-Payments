<?php
use Onzite\Payments\Admin\OrderRecoveryPage;
use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/checkout-fixture.php';

final class OrderRecoveryTest extends TestCase {
	private string $original;
	private string $attempts;
	private string $audit;
	private int $admin;

	protected function setUp(): void {
		global $wpdb;
		checkout_fixture();
		$this->admin = registration_user( 'fixture-admin' );
		$this->original = $wpdb->prefix;
		$wpdb->prefix = 'restore_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->attempts = $wpdb->prefix . 'onz_payments_attempts';
		$this->audit = $wpdb->prefix . 'onz_payments_order_recovery';
		fresh_payments_install();
	}

	protected function tearDown(): void {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$wpdb->prefix = $this->original;
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events', 'payments',
			'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $prefix . 'onz_payments_' . $suffix ) );
		}
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function invoice(): array {
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		$terms = registration_terms();
		$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$form = array( 'submission' => $view['submission'], 'email' => 'payer@example.test', 'ack' => '1' );
		wp_set_current_user( $this->admin );
		return array( 'POST', true, $query, $jar, $url, $form );
	}

	private function screen(): string {
		ob_start();
		OrderRecoveryPage::render();
		return ob_get_clean();
	}

	private function form( string $operation ): array {
		wp_set_current_user( $this->admin );
		$html = $this->screen();
		self::assertSame( 1, preg_match( '/name="nonce_' . $operation . '" value="([^"]+)"/', $html, $match ), $html );
		return array( 'operation' => $operation, 'nonce_' . $operation => $match[1], 'reference' => 'BANK-123' );
	}

	public function test_schema_12_upgrade_seeds_each_continuation_across_prefixes_without_rewriting_history(): void {
		global $wpdb;
		$series = $wpdb->prefix . 'onz_payments_order_series';
		$version = get_option( 'onz_payments_schema_version' );
		try {
			foreach ( array( '001200000325', '772000000010', '772000000040' ) as $index => $order ) {
				$invoice = $this->invoice();
				self::assertArrayHasKey( 'handoff', Page::resolve( ...$invoice ) );
				$env = 2 === $index ? 'production' : 'sandbox';
				self::assertSame( 1, $wpdb->update( $this->attempts, array( 'environment' => $env, 'merchant_order' => $order ),
					array( 'request_id' => $invoice[2]['r'] ) ) );
			}
			self::assertTrue( OrderRecovery::apply( $this->form( 'pause' ) ) );
			$attempts = $wpdb->get_results( "SELECT * FROM {$this->attempts} ORDER BY order_sequence", ARRAY_A );
			$audit = $wpdb->get_results( "SELECT * FROM {$this->audit} ORDER BY id", ARRAY_A );
			self::assertNotFalse( $wpdb->query( "DROP TABLE IF EXISTS $series" ) );
			update_option( 'onz_payments_schema_version', 12 );
			Schema::upgrade();
			self::assertContains( $series, $wpdb->get_col( 'SHOW TABLES' ) );
			self::assertSame( $attempts, $wpdb->get_results( "SELECT * FROM {$this->attempts} ORDER BY order_sequence", ARRAY_A ) );
			self::assertSame( $audit, $wpdb->get_results( "SELECT * FROM {$this->audit} ORDER BY id", ARRAY_A ) );
			self::assertTrue( OrderRecovery::review()['paused'] );
			self::assertSame( array( '41', '326' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
			// A later partial restore and reactivation must never lower a surviving counter.
			self::assertSame( 1, $wpdb->delete( $this->attempts, array( 'merchant_order' => '001200000325' ) ) );
			Schema::install();
			self::assertSame( array( '41', '326' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
		} finally {
			update_option( 'onz_payments_schema_version', $version );
		}
	}

	public function test_schema_12_audited_minimum_above_retained_orders_survives_upgrade_and_counter_rewind(): void {
		global $wpdb;
		$series = $wpdb->prefix . 'onz_payments_order_series';
		$version = get_option( 'onz_payments_schema_version' );
		try {
			self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
			self::assertTrue( OrderRecovery::apply( $this->form( 'pause' ) ) );
			self::assertTrue( OrderRecovery::apply( $this->form( 'advance' ) + array( 'highest' => '772000000502', 'next' => '772000000510' ) ) );
			$audit = $wpdb->get_results( "SELECT * FROM {$this->audit} ORDER BY id", ARRAY_A );
			self::assertNotFalse( $wpdb->query( "DROP TABLE $series" ) );
			update_option( 'onz_payments_schema_version', 12 );
			Schema::upgrade();
			self::assertSame( $audit, $wpdb->get_results( "SELECT * FROM {$this->audit} ORDER BY id", ARRAY_A ) );
			self::assertSame( array( '1', '510' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
			self::assertTrue( OrderRecovery::review()['approved'] );
			self::assertTrue( OrderRecovery::apply( $this->form( 'resume' ) + array( 'reconciled' => '1' ) ) );
			self::assertSame( 1, $wpdb->query( "UPDATE $series SET next_suffix = 2 WHERE environment = 'sandbox'" ) );
			self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
			self::assertSame( array( '772000000001', '772000000510' ),
				$wpdb->get_col( "SELECT merchant_order FROM {$this->attempts} ORDER BY order_sequence" ) );
			self::assertSame( array( '1', '511' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
		} finally {
			update_option( 'onz_payments_schema_version', $version );
		}
	}

	public function test_restore_after_100_skips_issued_101_and_pending_102_and_keeps_mappings(): void {
		global $wpdb;
		$series = $wpdb->prefix . 'onz_payments_order_series';
		$wpdb->query( "ALTER TABLE {$this->attempts} AUTO_INCREMENT = 100" );
		self::assertSame( 1, $wpdb->query( "UPDATE $series SET next_suffix = 100 WHERE environment = 'sandbox'" ) );
		$first = $this->invoice();
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$first ) );
		$original = $wpdb->get_row( "SELECT * FROM {$this->attempts}", ARRAY_A );
		self::assertSame( '772000000100', $original['merchant_order'] );
		foreach ( array( 101, 102 ) as $issued ) {
			self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
			self::assertSame( 'pending', $wpdb->get_var( "SELECT state FROM {$this->attempts} WHERE merchant_order = '772000000$issued'" ) );
		}
		// Rewind both counters and this fixture's attempts to the snapshot after order 100.
		$wpdb->query( "DELETE FROM {$this->attempts} WHERE order_sequence > 100" );
		$wpdb->query( "ALTER TABLE {$this->attempts} AUTO_INCREMENT = 101" );
		$wpdb->query( "UPDATE $series SET next_suffix = 101 WHERE environment = 'sandbox'" );
		$next = $this->invoice();
		$pause = $this->form( 'pause' );
		self::assertTrue( OrderRecovery::apply( $pause ) );
		Schema::install();
		self::assertSame( 503, Page::resolve( ...$next )['status'] );
		self::assertSame( 'pending', Page::resolve( ...$first )['view']['access_status'] );
		self::assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->attempts}" ) );
		$advance = $this->form( 'advance' ) + array( 'highest' => '772000000102', 'next' => '772000000103' );
		self::assertTrue( OrderRecovery::apply( $advance ) );
		self::assertSame( 503, Page::resolve( ...$next )['status'] );
		$review = $this->screen();
		self::assertStringContainsString( 'BANK-123', $review );
		self::assertStringContainsString( '772000000102', $review );
		self::assertStringContainsString( '772000000103', $review );
		self::assertStringNotContainsString( registration_config()['environments']['sandbox']['redsys']['secret'], $review );
		$resume = $this->form( 'resume' );
		self::assertFalse( OrderRecovery::apply( $resume ) );
		self::assertTrue( OrderRecovery::apply( $resume + array( 'reconciled' => '1' ) ) );
		self::assertFalse( OrderRecovery::apply( $pause ) );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$next ) );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( array( '772000000100', '772000000103', '772000000104' ),
			$wpdb->get_col( "SELECT merchant_order FROM {$this->attempts} ORDER BY order_sequence" ) );
		self::assertSame( array( '100', '101', '102' ), $wpdb->get_col( "SELECT order_sequence FROM {$this->attempts} ORDER BY order_sequence" ) );
		self::assertSame( $original, $wpdb->get_row( "SELECT * FROM {$this->attempts} WHERE order_sequence = 100", ARRAY_A ) );
		$log = $wpdb->get_results( "SELECT * FROM {$this->audit} WHERE actor > 0 ORDER BY id", ARRAY_A );
		self::assertSame( array( 'pause', 'advance', 'resume' ), array_column( $log, 'operation' ) );
		self::assertSame( '101', $log[1]['previous_suffix'] );
		self::assertSame( '103', $log[1]['next_suffix'] );
		self::assertSame( '772000000102', $log[1]['highest'] );
		foreach ( $log as $entry ) {
			self::assertSame( $this->admin, (int) $entry['actor'] );
			self::assertSame( 'BANK-123', $entry['reference'] );
			self::assertSame( '7720', $entry['order_prefix'] );
			self::assertNotEmpty( $entry['created_at'] );
		}
	}

	public function test_internal_ids_can_exceed_the_external_limit_and_retained_counter_survives_partial_loss(): void {
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$this->attempts} AUTO_INCREMENT = 100000000" );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( '772000000001', $wpdb->get_var( "SELECT merchant_order FROM {$this->attempts} WHERE order_sequence = 100000000" ) );
		self::assertSame( 1, $wpdb->query( "DELETE FROM {$this->attempts}" ) );
		Schema::install();
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( '772000000002', $wpdb->get_var( "SELECT merchant_order FROM {$this->attempts} WHERE order_sequence = 100000001" ) );
	}

	public function test_reservation_rolls_back_with_a_failed_attempt_and_missing_series_blocks_new_starts(): void {
		global $wpdb;
		$series = $wpdb->prefix . 'onz_payments_order_series';
		$invoice = $this->invoice();
		$db = $wpdb->dbh;
		$db->begin_transaction();
		try {
			self::assertSame( 1, OrderRecovery::reserve( $db, registration_config()['environments']['sandbox']['redsys'] ) );
			self::assertSame( 2, OrderRecovery::review()['next'] );
		} finally {
			$db->rollback();
		}
		self::assertSame( 1, OrderRecovery::review()['next'] );
		self::assertSame( 1, $wpdb->delete( $series, array( 'environment' => 'sandbox' ) ) );
		self::assertNull( OrderRecovery::review() );
		self::assertSame( 503, Page::resolve( ...$invoice )['status'] );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->attempts}" ) );
	}

	public function test_only_authorized_current_forms_can_change_the_recovery_state(): void {
		$pause = $this->form( 'pause' );
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		self::assertSame( '', $this->screen() );
		self::assertFalse( OrderRecovery::apply( $pause ) );
		wp_set_current_user( $this->admin );
		self::assertFalse( OrderRecovery::apply( array( 'nonce_pause' => 'bogus' ) + $pause ) );
		self::assertFalse( OrderRecovery::apply( array( 'reference' => '' ) + $pause ) );
		self::assertTrue( OrderRecovery::apply( $pause ) );
		self::assertStringNotContainsString( 'nonce_resume', $this->screen() );
		$advance = $this->form( 'advance' ) + array( 'next' => '772000000103', 'highest' => '772000000102' );
		foreach ( array( '772000000000', '772000000102', '77200000001', '7720100000000', '77200000010a', '772100000103', array() ) as $invalid ) {
			self::assertFalse( OrderRecovery::apply( array( 'next' => $invalid ) + $advance ) );
		}
		self::assertFalse( OrderRecovery::apply( array( 'highest' => '111100000102' ) + $advance ) );
		self::assertTrue( OrderRecovery::apply( $advance ) );
		$stale = $this->form( 'resume' ) + array( 'reconciled' => '1' );
		$current = $this->form( 'advance' ) + array( 'highest' => '772000000100' );
		self::assertFalse( OrderRecovery::apply( array( 'highest' => '772000000102', 'next' => '772000000102' ) + $current ) );
		self::assertFalse( OrderRecovery::apply( $current + array( 'next' => '772000000110' ) ) );
		self::assertFalse( OrderRecovery::apply( array( 'unused' => '1', 'highest' => '', 'next' => '772000000110' ) + $current ) );
		self::assertTrue( OrderRecovery::apply( array( 'highest' => '772000000109', 'next' => '772000000110' ) + $current ) );
		self::assertTrue( OrderRecovery::apply( $this->form( 'advance' ) + array( 'highest' => '772000000109', 'next' => '772000000120' ) ) );
		self::assertFalse( OrderRecovery::apply( $this->form( 'advance' ) + array( 'highest' => '772000000109', 'next' => '772000000119' ) ) );
		self::assertFalse( OrderRecovery::apply( $stale ) );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['order_prefix'] = '0012';
		self::assertStringNotContainsString( 'nonce_resume', $this->screen() );
		self::assertFalse( OrderRecovery::apply( $current + array( 'next' => '001200000111' ) ) );
		self::assertTrue( OrderRecovery::apply( $this->form( 'advance' ) + array( 'unused' => '1', 'next' => '001200000120' ) ) );
		self::assertTrue( OrderRecovery::apply( $this->form( 'resume' ) + array( 'reconciled' => '1' ) ) );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['order_prefix'] = '7720';
		self::assertSame( 503, Page::resolve( ...$this->invoice() )['status'] );
	}

	public function test_upgrade_preserves_a_pending_attempt_and_honors_the_larger_retained_order(): void {
		global $wpdb;
		$pending = $this->invoice();
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$pending ) );
		// A retained external mapping can be ahead of the restored local counter.
		$wpdb->query( "UPDATE {$this->attempts} SET merchant_order = '772000000325'" );
		$before = $wpdb->get_row( "SELECT * FROM {$this->attempts}", ARRAY_A );
		$wpdb->query( "DROP TABLE {$this->audit}" );
		$version = get_option( 'onz_payments_schema_version' );
		try {
			update_option( 'onz_payments_schema_version', 10 );
			Schema::upgrade();
			self::assertSame( 13, (int) get_option( 'onz_payments_schema_version' ) );
			self::assertSame( $before, $wpdb->get_row( "SELECT * FROM {$this->attempts}", ARRAY_A ) );
			self::assertTrue( OrderRecovery::apply( $this->form( 'pause' ) ) );
			$advance = $this->form( 'advance' ) + array( 'next' => '772000000326' );
			self::assertFalse( OrderRecovery::apply( $advance + array( 'unused' => '1' ) ) );
			self::assertFalse( OrderRecovery::apply( $advance + array( 'highest' => '772000000324' ) ) );
			self::assertTrue( OrderRecovery::apply( $advance + array( 'highest' => '772000000325' ) ) );
			self::assertTrue( OrderRecovery::apply( $this->form( 'resume' ) + array( 'reconciled' => '1' ) ) );
			self::assertSame( 'pending', Page::resolve( ...$pending )['view']['access_status'] );
			self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
			self::assertSame( '772000000326', $wpdb->get_var( "SELECT MAX(merchant_order) FROM {$this->attempts}" ) );
		} finally {
			update_option( 'onz_payments_schema_version', $version );
		}
	}

	public function test_pause_with_missing_config_and_reject_a_form_after_terminal_change(): void {
		$terminal = &$GLOBALS['registration_config']['environments']['sandbox']['redsys'];
		$terminal['order_prefix'] = '999';
		self::assertTrue( OrderRecovery::apply( $this->form( 'pause' ) ) );
		self::assertStringNotContainsString( 'nonce_advance', $this->screen() );
		$terminal['order_prefix'] = '0012';
		$form = $this->form( 'advance' ) + array( 'unused' => '1', 'next' => '001200000001' );
		$terminal['terminal'] = '2';
		self::assertFalse( OrderRecovery::apply( $form ) );
		self::assertSame( 503, Page::resolve( ...$this->invoice() )['status'] );
	}

	public function test_shared_lock_blocks_pay_and_staff_and_exhaustion_never_wraps(): void {
		global $wpdb;
		$invoice = $this->invoice();
		$pause = $this->form( 'pause' );
		$db = new mysqli( '127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME, (int) explode( ':', DB_HOST )[1] );
		$timeout = (int) $wpdb->get_var( 'SELECT @@innodb_lock_wait_timeout' );
		try {
			$db->begin_transaction();
			$db->query( "SELECT id FROM {$this->audit} WHERE id = 1 FOR UPDATE" );
			$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
			self::assertSame( 503, Page::resolve( ...$invoice )['status'] );
			self::assertFalse( OrderRecovery::apply( $pause ) );
		} finally {
			$db->rollback();
			$db->close();
			$wpdb->query( "SET SESSION innodb_lock_wait_timeout = $timeout" );
		}
		self::assertTrue( OrderRecovery::apply( $pause ) );
		self::assertTrue( OrderRecovery::apply( $this->form( 'advance' ) + array( 'next' => '772099999999', 'highest' => '772099999998' ) ) );
		self::assertTrue( OrderRecovery::apply( $this->form( 'resume' ) + array( 'reconciled' => '1' ) ) );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$invoice ) );
		self::assertSame( 503, Page::resolve( ...$this->invoice() )['status'] );
		self::assertSame( array( '772099999999' ), $wpdb->get_col( "SELECT merchant_order FROM {$this->attempts}" ) );
		self::assertSame( 100000000, OrderRecovery::review()['next'] );
		self::assertSame( 1, OrderRecovery::review( 'production' )['next'] );
		self::assertStringContainsString( 'Order sequence exhausted', $this->screen() );
	}
}
