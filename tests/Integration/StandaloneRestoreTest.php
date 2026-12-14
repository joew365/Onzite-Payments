<?php

use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Operations\Health;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class StandaloneRestoreTest extends TestCase {
	private string $original;
	private string $prefix;
	private int $user;
	private int $version;

	protected function setUp(): void {
		global $wpdb;
		$this->user = get_current_user_id();
		$this->version = (int) get_option( 'onz_payments_schema_version' );
		$this->original = $wpdb->prefix;
		checkout_fixture();
		$wpdb->prefix = 'drill_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix = $wpdb->prefix . 'onz_payments_';
		fresh_payments_install();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		update_option( 'onz_payments_schema_version', $this->version );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( $this->user );
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events',
			'payments', 'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
	}

	private function invoice(): array {
		$terms = registration_terms();
		$response = registration_post( $terms );
		self::assertSame( 201, $response->get_status() );
		$query = array( 'r' => $response->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$form = array( 'submission' => $view['submission'], 'email' => 'payer@example.test', 'ack' => '1' );
		return array( 'POST', true, $query, $jar, $url, $form );
	}

	/** Explicit activation can stop. An automatic upgrade must return control to WordPress. */
	private function upgrade( bool $reactivate = false ): bool {
		$stop = new RuntimeException( 'Installation stopped.' );
		$handler = static fn() => static fn() => throw $stop;
		add_filter( 'wp_die_handler', $handler );
		try {
			if ( $reactivate ) {
				Schema::install();
			} else {
				Schema::upgrade();
			}
			return Schema::VERSION === (int) get_option( 'onz_payments_schema_version' );
		} catch ( RuntimeException $error ) {
			if ( ! $reactivate || $stop !== $error ) {
				throw $error;
			}
			return false;
		} finally {
			remove_filter( 'wp_die_handler', $handler );
		}
	}

	public function test_failed_engine_check_keeps_checkout_closed_and_retry_preserves_pending_order_and_pause(): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		$next = $this->invoice();
		wp_set_current_user( registration_user( 'fixture-admin' ) );
		self::assertTrue( OrderRecovery::apply( array(
			'operation' => 'pause', 'reference' => 'DRILL-17B',
			'nonce_pause' => wp_create_nonce( OrderRecovery::nonce_action( OrderRecovery::review(), 'pause' ) ),
		) ) );
		$pending = $wpdb->get_results( "SELECT * FROM {$this->prefix}attempts", ARRAY_A );
		self::assertSame( array( 'pending' ), array_column( $pending, 'state' ) );
		$audit = $wpdb->get_results( "SELECT * FROM {$this->prefix}order_recovery ORDER BY id", ARRAY_A );
		self::assertSame( array( 'install', 'pause' ), array_column( $audit, 'operation' ) );

		// A partial upgrade left only the Sandbox row in a nontransactional table.
		self::assertSame( 1, $wpdb->delete( $series, array( 'environment' => 'production' ) ) );
		self::assertNotFalse( $wpdb->query( "ALTER TABLE $series ENGINE=MyISAM" ) );
		update_option( 'onz_payments_schema_version', 12 );
		self::assertFalse( $this->upgrade() );
		self::assertSame( 12, (int) get_option( 'onz_payments_schema_version' ) );
		self::assertNull( OrderRecovery::review() );
		self::assertSame( 503, Page::resolve( ...$next )['status'] );

		self::assertNotFalse( $wpdb->query( "ALTER TABLE $series ENGINE=InnoDB" ) );
		foreach ( array( 'upgrade', 'upgrade', 'install' ) as $action ) {
			Schema::$action();
			self::assertSame( Schema::VERSION, (int) get_option( 'onz_payments_schema_version' ) );
			self::assertTrue( Health::binary_keys() );
			self::assertSame( array( '1', '2' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
			self::assertTrue( OrderRecovery::review()['paused'] );
			self::assertSame( 503, Page::resolve( ...$next )['status'] );
			self::assertSame( $pending, $wpdb->get_results( "SELECT * FROM {$this->prefix}attempts", ARRAY_A ) );
			self::assertSame( $audit, $wpdb->get_results( "SELECT * FROM {$this->prefix}order_recovery ORDER BY id", ARRAY_A ) );
		}
	}

	public static function restored_indexes(): array {
		return array( 'intact key' => array( false ), 'missing primary key' => array( true ) );
	}

	#[DataProvider( 'restored_indexes' )]
	public function test_upgrade_cannot_issue_below_retained_cross_prefix_minimum( bool $missing_key ): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['order_prefix'] = '2233';
		self::assertSame( 1, $wpdb->query( "UPDATE $series SET next_suffix = 325 WHERE environment = 'sandbox'" ) );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( '223300000325', $wpdb->get_var( "SELECT merchant_order FROM {$this->prefix}attempts" ) );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['order_prefix'] = '7720';
		$next = $this->invoice();

		// Keep the stale counter identical in both cases. Only the environment key differs.
		self::assertSame( 1, $wpdb->query( "UPDATE $series SET next_suffix = 1 WHERE environment = 'sandbox'" ) );
		if ( $missing_key ) {
			self::assertNotFalse( $wpdb->query( "ALTER TABLE $series DROP PRIMARY KEY" ) );
		}
		update_option( 'onz_payments_schema_version', 12 );
		$completed = $this->upgrade();
		self::assertSame( ! $missing_key, $completed );
		$result = Page::resolve( ...$next );
		$orders = $wpdb->get_col( "SELECT merchant_order FROM {$this->prefix}attempts ORDER BY order_sequence" );
		if ( ! $completed ) {
			self::assertTrue( $missing_key, 'Upgrade rejected a valid environment key.' );
			self::assertSame( 12, (int) get_option( 'onz_payments_schema_version' ) );
			self::assertSame( 503, $result['status'] );
			self::assertSame( array( '223300000325' ), $orders );
			self::assertSame( array( '1', '1' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
			self::assertSame( 503, verification_post( $this->sale( '223300000325' ) )->get_status() );
			self::assertSame( 'pending', $wpdb->get_var( "SELECT state FROM {$this->prefix}attempts" ) );
			return;
		}

		// An intact upgrade must leave one unambiguous counter per environment.
		self::assertSame( Schema::VERSION, (int) get_option( 'onz_payments_schema_version' ) );
		self::assertSame( array( '223300000325', '772000000326' ), $orders );
		self::assertArrayHasKey( 'handoff', $result );
		self::assertSame( array( '1', '327' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
	}

	private function sale( string $order ): array {
		return verification_fields( array(
			'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000',
		) );
	}

	public static function unsafe_series(): array {
		return array(
			'missing key' => array( 'ALTER TABLE %i DROP PRIMARY KEY' ),
			'nonunique' => array( 'ALTER TABLE %i DROP PRIMARY KEY, ADD KEY env (environment)' ),
			'prefix' => array( 'ALTER TABLE %i DROP PRIMARY KEY, ADD UNIQUE KEY env (environment(4))' ),
			'composite' => array( 'ALTER TABLE %i DROP PRIMARY KEY, ADD UNIQUE KEY env (environment, next_suffix)' ),
			'nontransactional' => array( 'ALTER TABLE %i ENGINE=MyISAM' ),
			'text counter' => array( 'ALTER TABLE %i MODIFY next_suffix varchar(8) NOT NULL' ),
			'signed counter' => array( 'ALTER TABLE %i MODIFY next_suffix bigint NOT NULL' ),
			'nullable counter' => array( 'ALTER TABLE %i MODIFY next_suffix bigint unsigned NULL' ),
			'wrong environment type' => array( 'ALTER TABLE %i MODIFY environment varchar(16) NOT NULL' ),
			'wrong environment length' => array( 'ALTER TABLE %i MODIFY environment varbinary(12) NOT NULL' ),
			'nullable environment' => array( 'ALTER TABLE %i DROP PRIMARY KEY, MODIFY environment varbinary(16) NULL, ADD UNIQUE KEY env (environment)' ),
			'missing other environment' => array( "DELETE FROM %i WHERE environment = 'production'" ),
			'unknown environment' => array( "INSERT INTO %i VALUES ('other', 1)" ),
			'zero counter' => array( "UPDATE %i SET next_suffix = 0 WHERE environment = 'production'" ),
			'invalid counter' => array( "UPDATE %i SET next_suffix = 100000001 WHERE environment = 'production'" ),
		);
	}

	#[DataProvider( 'unsafe_series' )]
	public function test_current_schema_blocks_unsafe_series_without_changing_counters( string $damage ): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		$invoice = $this->invoice();
		wp_set_current_user( registration_user( 'fixture-admin' ) );
		$pause = array( 'operation' => 'pause', 'reference' => 'DRILL-17D',
			'nonce_pause' => wp_create_nonce( OrderRecovery::nonce_action( OrderRecovery::review(), 'pause' ) ) );
		self::assertNotFalse( $wpdb->query( $wpdb->prepare( $damage, $series ) ) );
		$before = $wpdb->get_results( "SELECT * FROM $series ORDER BY environment", ARRAY_A );
		self::assertSame( 503, Page::resolve( ...$invoice )['status'] );
		self::assertFalse( Schema::order_series_valid( $wpdb->dbh ) );
		self::assertNull( OrderRecovery::review() );
		self::assertFalse( OrderRecovery::apply( $pause ) );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}attempts" ) );
		self::assertSame( array( 'install' ), $wpdb->get_col( "SELECT operation FROM {$this->prefix}order_recovery" ) );
		self::assertSame( $before, $wpdb->get_results( "SELECT * FROM $series ORDER BY environment", ARRAY_A ) );
	}

	public function test_duplicate_counters_block_starts_but_allow_signed_late_sale_and_replay(): void {
		global $wpdb;
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] = 'single_sale_per_order';
		$series = $this->prefix . 'order_series';
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		$next = $this->invoice();
		self::assertNotFalse( $wpdb->query( "ALTER TABLE $series DROP PRIMARY KEY" ) );
		self::assertSame( 1, $wpdb->query( "INSERT INTO $series VALUES ('sandbox', 500)" ) );
		Schema::upgrade();
		self::assertSame( 503, Page::resolve( ...$next )['status'] );
		$sale = $this->sale( '772000000001' );
		self::assertSame( 200, verification_post( $sale )->get_status() );
		self::assertSame( 200, verification_post( $sale )->get_status() );
		self::assertSame( array( 'verified' ), $wpdb->get_col( "SELECT state FROM {$this->prefix}attempts" ) );
		self::assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}payments" ) );
		self::assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}events" ) );
		self::assertSame( array( '1', '2', '500' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY next_suffix" ) );
	}

	public function test_reactivation_of_current_schema_cannot_reseed_a_lost_counter(): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		self::assertSame( 1, $wpdb->delete( $series, array( 'environment' => 'sandbox' ) ) );
		self::assertFalse( $this->upgrade( reactivate: true ) );
		self::assertSame( Schema::VERSION, (int) get_option( 'onz_payments_schema_version' ) );
		self::assertSame( array( 'production' ), $wpdb->get_col( "SELECT environment FROM $series" ) );
	}

	public static function lost_storage(): array {
		return array(
			'all allocator tables' => array( array( 'order_series', 'order_recovery', 'attempts' ) ),
			'series' => array( array( 'order_series' ) ),
			'recovery' => array( array( 'order_recovery' ) ),
			'attempts' => array( array( 'attempts' ) ),
		);
	}

	#[DataProvider( 'lost_storage' )]
	public function test_current_reactivation_must_refuse_before_recreating_lost_tables( array $missing ): void {
		global $wpdb;
		if ( in_array( 'attempts', $missing, true ) ) {
			// Remove dependent fixture tables in foreign-key order.
			$missing = array_merge( array( 'delivery_errors', 'deliveries', 'local_actions', 'events', 'payments', 'evidence' ), $missing );
		}
		foreach ( $missing as $suffix ) {
			self::assertNotFalse( $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->prefix . $suffix ) ) );
		}
		self::assertFalse( $this->upgrade( reactivate: true ) );
		$tables = $wpdb->get_col( 'SHOW TABLES' );
		foreach ( $missing as $suffix ) {
			self::assertNotContains( $this->prefix . $suffix, $tables );
		}
		self::assertSame( Schema::VERSION, (int) get_option( 'onz_payments_schema_version' ) );
	}

	public function test_current_reactivation_must_not_replace_a_lost_recovery_lock(): void {
		global $wpdb;
		$recovery = $this->prefix . 'order_recovery';
		self::assertSame( 1, $wpdb->delete( $recovery, array( 'id' => 1 ) ) );
		self::assertFalse( $this->upgrade( reactivate: true ) );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM $recovery" ) );
	}

	public function test_failed_automatic_upgrade_on_another_engine_does_not_stop_wordpress(): void {
		global $wpdb;
		self::assertNotFalse( $wpdb->query( "ALTER TABLE {$this->prefix}start_limits ENGINE=MyISAM" ) );
		update_option( 'onz_payments_schema_version', 12 );
		self::assertFalse( $this->upgrade() );
		self::assertSame( 12, (int) get_option( 'onz_payments_schema_version' ) );
		self::assertFalse( $this->upgrade( reactivate: true ) );
	}

	public function test_conflicting_unique_counter_must_not_redirect_upgrade_to_the_other_environment(): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( 2, $wpdb->query( "UPDATE $series SET next_suffix = IF(environment = 'sandbox', 1, 2)" ) );
		self::assertNotFalse( $wpdb->query(
			"ALTER TABLE $series DROP PRIMARY KEY, ADD UNIQUE KEY counter (next_suffix), ADD UNIQUE KEY env (environment)"
		) );
		update_option( 'onz_payments_schema_version', 12 );
		self::assertFalse( $this->upgrade() );
		self::assertSame( 12, (int) get_option( 'onz_payments_schema_version' ) );
		self::assertSame( array( '2', '1' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
	}

	public function test_full_unique_alternative_key_and_exhausted_other_series_allow_upgrade_and_pay(): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		self::assertNotFalse( $wpdb->query( "ALTER TABLE $series DROP PRIMARY KEY, ADD UNIQUE KEY env (environment)" ) );
		self::assertSame( 1, $wpdb->query( "UPDATE $series SET next_suffix = 100000000 WHERE environment = 'production'" ) );
		update_option( 'onz_payments_schema_version', 12 );
		self::assertTrue( $this->upgrade() );
		Schema::install();
		self::assertTrue( Schema::order_series_valid( $wpdb->dbh ) );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( array( '100000000', '2' ), $wpdb->get_col( "SELECT next_suffix FROM $series ORDER BY environment" ) );
	}
}
