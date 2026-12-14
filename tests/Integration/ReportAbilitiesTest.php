<?php

use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\TestCase;

final class ReportAbilitiesTest extends TestCase {
	private const INPUTS = array(
		'daily-summary'      => array( 'environment' => 'sandbox', 'date' => '2024-02-29' ),
		'payment-exceptions' => array( 'environment' => 'sandbox' ),
		'delivery-status'    => array( 'environment' => 'sandbox' ),
	);

	private int $user;
	private string $original;
	private string $prefix;

	protected function setUp(): void {
		global $wpdb;
		$this->user = get_current_user_id();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$this->original = $wpdb->prefix;
		$wpdb->prefix   = 'reports_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix   = $wpdb->prefix . 'onz_payments_';
		fresh_payments_install();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		wp_set_current_user( $this->user );
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events',
			'payments', 'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
	}

	private function ability( string $name ): WP_Ability {
		$abilities = wp_get_abilities( array( 'namespace' => 'onzite-payments', 'meta' => array( 'mcp' => array( 'public' => true ) ) ) );
		self::assertArrayHasKey( 'onzite-payments/' . $name, $abilities );
		return $abilities[ 'onzite-payments/' . $name ];
	}

	public function test_reports_require_manage_options_and_are_read_only_and_hidden_from_rest(): void {
		$user = new WP_User( registration_user( 'report-editor' ) );
		$user->set_role( 'editor' );
		try {
			foreach ( self::INPUTS as $name => $input ) {
				$ability = $this->ability( $name );
				self::assertSame( 'onzite-payments-admin', $ability->get_category() );
				self::assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
				$annotations = $ability->get_meta_item( 'annotations' );
				self::assertTrue( $annotations['readonly'] );
				self::assertTrue( $annotations['idempotent'] );
				self::assertFalse( $annotations['destructive'] );
				foreach ( array( 0, $user->ID ) as $id ) {
					wp_set_current_user( $id );
					$error = $ability->execute( $input );
					self::assertInstanceOf( WP_Error::class, $error );
					self::assertSame( 'ability_invalid_permissions', $error->get_error_code() );
				}
				wp_get_current_user()->add_cap( 'manage_options' );
				self::assertTrue( $ability->check_permissions( $input ) );
				wp_get_current_user()->remove_cap( 'manage_options' );
			}
		} finally {
			wp_delete_user( $user->ID );
		}
	}

	public function test_only_expected_fields_and_real_utc_dates_are_accepted(): void {
		foreach ( self::INPUTS as $name => $input ) {
			$ability = $this->ability( $name );
			self::assertTrue( $ability->validate_input( $input ) );
			foreach ( array( null, array(), array( 'date' => '2024-02-29' ), $input + array( 'details' => true ),
				array( 'environment' => 'live' ) + $input, array( 'environment' => true ) + $input ) as $invalid ) {
				self::assertInstanceOf( WP_Error::class, $ability->execute( $invalid ) );
			}
			if ( 'daily-summary' !== $name ) {
				self::assertInstanceOf( WP_Error::class, $ability->execute( self::INPUTS['daily-summary'] ) );
			}
		}
		$daily = $this->ability( 'daily-summary' );
		self::assertInstanceOf( WP_Error::class, $daily->execute( array( 'environment' => 'sandbox' ) ) );
		foreach ( array( '2023-02-29', '2024-02-30', '2024-00-01', '2024-2-29', '0000-01-01', "2024-02-29\n", 20240229 ) as $date ) {
			self::assertInstanceOf( WP_Error::class, $daily->execute( array( 'environment' => 'sandbox', 'date' => $date ) ) );
		}
	}

	public function test_reports_fail_closed_on_stale_schema_or_storage_failure(): void {
		global $wpdb;
		update_option( 'onz_payments_schema_version', Schema::VERSION - 1 );
		try {
			foreach ( self::INPUTS as $name => $input ) {
				self::assertInstanceOf( WP_Error::class, $this->ability( $name )->execute( $input ) );
			}
		} finally {
			update_option( 'onz_payments_schema_version', Schema::VERSION );
		}
		$wpdb->query( "RENAME TABLE {$this->prefix}payments TO {$this->prefix}missing" );
		try {
			foreach ( self::INPUTS as $name => $input ) {
				$error = $this->ability( $name )->execute( $input );
				self::assertInstanceOf( WP_Error::class, $error );
				self::assertSame( 'report_unavailable', $error->get_error_code() );
				self::assertStringNotContainsString( $this->prefix, wp_json_encode( $error ) );
			}
		} finally {
			$wpdb->query( "RENAME TABLE {$this->prefix}missing TO {$this->prefix}payments" );
		}
	}

	private function seed(): void {
		global $wpdb;
		$p = $this->prefix;
		foreach ( array(
			'a' => array( 'sandbox', 1250, 'EUR', 'verified' ),
			'b' => array( 'sandbox', 502, 'EUR', 'verified' ),
			'c' => array( 'sandbox', 900, 'USD', 'verified' ),
			'd' => array( 'production', 100, 'EUR', 'verified' ),
			'e' => array( 'sandbox', 501, 'EUR', 'pending' ),
		) as $id => list( $environment, $amount, $currency, $state ) ) {
			self::assertSame( 1, $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$p}requests (request_id, environment, source, source_request_id, reference, total_cents, currency,
					expires_at, description, locale, collection_mode) VALUES (%s,%s,'invoice',%s,'private',%d,%s,'','','en','full')",
				$id, $environment, $id, $amount, $currency
			) ) );
			self::assertSame( 1, $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$p}attempts (attempt_id, request_id, generation, payer_digest, reference, amount_cents, currency,
					locale, email, customer_comment, acknowledgement, created_at, state, provider, environment, merchant, terminal, key_id, signature_version)
					VALUES (%s,%s,1,'','private',%d,%s,'en','private@example.test','private','','2024-01-01',%s,'redsys',%s,'','','','')",
				$id, $id, $amount, $currency, $state, $environment
			) ) );
		}
		self::assertSame( 7, $wpdb->query( "INSERT INTO {$p}payments (payment_id,attempt_id,sale_key,verified_at,paid_at) VALUES
			('1','a','first','2024-02-29 00:00:00',NULL), ('2','a','excess','2024-02-29 23:59:59','2024-02-28'),
			('3','b','first','2024-02-29 12:00:00',NULL), ('4','c','first','2024-02-29 12:00:00',NULL),
			('5','d','first','2024-02-29 12:00:00',NULL), ('6','b','early','2024-02-28 23:59:59','2024-02-29'),
			('7','b','late','2024-03-01 00:00:00','2024-02-29')" ) );
		self::assertSame( 4, $wpdb->query( "INSERT INTO {$p}evidence (attempt_id,digest,source,outcome,details,observed_at) VALUES
			('a','1','callback','review','private',UTC_TIMESTAMP()), ('a','2','callback','review','private',UTC_TIMESTAMP()),
			('a','3','callback','excess_sale','private',UTC_TIMESTAMP()), ('a','4','portal','refund','private',UTC_TIMESTAMP())" ) );
		self::assertSame( 5, $wpdb->query( "INSERT INTO {$p}events VALUES ('x','1'),('y','2'),('z','3'),('w','4'),('v','5')" ) );
		self::assertSame( 5, $wpdb->query( "INSERT INTO {$p}deliveries (event_id,environment,destination,payload,available_at,state) VALUES
			('x','sandbox','one','private','2024-01-01','blocked'), ('x','sandbox','two','private','2024-01-01','failed'),
			('y','sandbox','one','private',UTC_TIMESTAMP() + INTERVAL 1 HOUR,'retry'), ('z','sandbox','one','private','2024-01-01','delivered'),
			('v','production','one','private','2024-01-01','failed')" ) );
		self::assertSame( 2, $wpdb->query( "INSERT INTO {$p}delivery_errors (event_id,reason,created_at,recovered_at) VALUES
			('w','private',UTC_TIMESTAMP(),NULL), ('z','private','2024-01-01',UTC_TIMESTAMP())" ) );
	}

	public function test_daily_gross_counts_each_receipt_once_by_verification_day_currency_and_environment(): void {
		$this->seed();
		$daily = $this->ability( 'daily-summary' );
		$input = self::INPUTS['daily-summary'];
		$result = $daily->execute( (object) $input );
		self::assertSame( array(
			'environment' => 'sandbox', 'verified_date_utc' => '2024-02-29',
			'totals' => array(
				array( 'currency' => 'EUR', 'payment_count' => 3, 'gross_cents' => 3002 ),
				array( 'currency' => 'USD', 'payment_count' => 1, 'gross_cents' => 900 ),
			),
		), $result );
		self::assertSame( array(
			'environment' => 'production', 'verified_date_utc' => '2024-02-29',
			'totals' => array( array( 'currency' => 'EUR', 'payment_count' => 1, 'gross_cents' => 100 ) ),
		), $daily->execute( array( 'environment' => 'production' ) + $input ) );
		self::assertSame( array( 'environment' => 'sandbox', 'verified_date_utc' => '2024-03-02', 'totals' => array() ),
			$daily->execute( array( 'date' => '2024-03-02' ) + $input ) );
		$result['totals'][0]['payment_id'] = 'private';
		self::assertInstanceOf( WP_Error::class, rest_validate_value_from_schema( $result, $daily->get_output_schema() ) );
	}

	public function test_last_datetime_day_does_not_lose_its_receipts_to_an_out_of_range_upper_bound(): void {
		global $wpdb;
		$this->seed();
		self::assertSame( 1, $wpdb->query( "UPDATE {$this->prefix}payments SET verified_at='9999-12-31 23:59:59' WHERE payment_id='1'" ) );
		$result = $this->ability( 'daily-summary' )->execute( array( 'environment' => 'sandbox', 'date' => '9999-12-31' ) );
		self::assertSame( array(
			'environment' => 'sandbox', 'verified_date_utc' => '9999-12-31',
			'totals' => array( array( 'currency' => 'EUR', 'payment_count' => 1, 'gross_cents' => 1250 ) ),
		), $result );
	}

	public function test_health_counts_overlap_and_stay_scoped_without_scanning_or_exposing_other_fields(): void {
		$this->seed();
		$config = static fn() => array( 'environments' => array( 'sandbox' => array( 'overdue_minutes' => 7 ) ) );
		add_filter( 'onz_payments_registration_config', $config );
		$heartbeat = get_option( 'onz_payments_heartbeat_monitor' );
		try {
			$exceptions = $this->ability( 'payment-exceptions' );
			$delivery   = $this->ability( 'delivery-status' );
			self::assertSame( array( 'environment' => 'sandbox', 'overdue_minutes' => 7, 'overdue' => 1, 'review' => 1, 'excess_sale' => 1 ),
				$exceptions->execute( self::INPUTS['payment-exceptions'] ) );
			self::assertSame( array( 'environment' => 'production', 'overdue_minutes' => 15, 'overdue' => 0, 'review' => 0, 'excess_sale' => 0 ),
				$exceptions->execute( array( 'environment' => 'production' ) ) );
			self::assertSame( array( 'environment' => 'sandbox', 'queued' => 2, 'failed' => 1, 'blocked' => 1, 'configuration' => 1, 'delivery_backlog' => 1 ),
				$delivery->execute( self::INPUTS['delivery-status'] ) );
			self::assertSame( array( 'environment' => 'production', 'queued' => 0, 'failed' => 1, 'blocked' => 0, 'configuration' => 0, 'delivery_backlog' => 0 ),
				$delivery->execute( array( 'environment' => 'production' ) ) );
			self::assertSame( $heartbeat, get_option( 'onz_payments_heartbeat_monitor' ) );
		} finally {
			remove_filter( 'onz_payments_registration_config', $config );
		}
	}

	public function test_schemas_require_every_output_and_forbid_extra_fields(): void {
		foreach ( self::INPUTS as $name => $input ) {
			$ability = $this->ability( $name );
			$schema  = $ability->get_output_schema();
			$result  = $ability->execute( $input );
			self::assertIsArray( $result );
			self::assertInstanceOf( WP_Error::class, rest_validate_value_from_schema( $result + array( 'details' => 'private' ), $schema ) );
			foreach ( $result as $key => $value ) {
				$partial = $result;
				unset( $partial[ $key ] );
				self::assertInstanceOf( WP_Error::class, rest_validate_value_from_schema( $partial, $schema ) );
				if ( is_int( $value ) ) {
					self::assertInstanceOf( WP_Error::class, rest_validate_value_from_schema( array( $key => -1 ) + $result, $schema ) );
				}
			}
		}
	}
}
