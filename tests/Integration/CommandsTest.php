<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Admin\DeliveryRecovery;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Operations\Health;
use Onzite\Payments\Operations\Monitor;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use WP_CLI;

require_once dirname( __DIR__ ) . '/verification-fixture.php';
require_once __DIR__ . '/ProductionRecoveryFixture.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class CommandsTest extends TestCase {
	use ProductionRecoveryFixture;

	private string $prefix;
	private string $original;
	private string $destination;
	private array $saved = array();
	private array $posts = array();

	protected function setUp(): void {
		global $wpdb;
		require dirname( __DIR__ ) . '/cli-fixture.php';
		require dirname( __DIR__, 2 ) . '/onzite-payments.php';
		verification_fixture();
		$this->destination = 'cli-' . wp_generate_uuid4();
		sharepoint_fixture( 'enabled', $this->destination );
		$this->original = $wpdb->prefix;
		$wpdb->prefix = 'cli_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix = $wpdb->prefix . 'onz_payments_';
		fresh_payments_install();
		foreach ( array( Monitor::ALERTS, Health::REJECTED, Health::rejection_option( 'production' ), 'onz_payments_heartbeat_delivery',
			'onz_payments_heartbeat_monitor', 'onz_payments_heartbeat_local' ) as $key ) {
			$this->saved[ $key ] = get_option( $key );
			delete_option( $key );
		}
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
			$this->posts[] = array( $url, $args['body'] );
			return array( 'response' => array( 'code' => 200 ), 'headers' => array() );
		}, 10, 3 );
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		foreach ( $this->saved as $key => $value ) {
			false === $value ? delete_option( $key ) : update_option( $key, $value, false );
		}
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events', 'payments',
			'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
	}

	private function invoke( string $name, int $expected, array $args = array(), array $options = array() ): string {
		$key = 'onzite-payments ' . $name;
		self::assertArrayHasKey( $key, WP_CLI::$commands );
		WP_CLI::$output = array();
		$code = 0;
		try {
			WP_CLI::$commands[ $key ]( $args, $options );
		} catch ( \CliExit $exit ) {
			$code = $exit->getCode();
		}
		$output = implode( "\n", WP_CLI::$output );
		self::assertSame( $expected, $code, $output );
		self::assertNotSame( '', $output );
		foreach ( array( 'payer@example.test', 'private draft', 'Invoice 1', 'synthetic1234567', 'fixture-secret',
			'flow.example.test', 'production.example.test', '15% private', $this->destination ) as $sensitive ) {
			self::assertStringNotContainsString( $sensitive, $output );
		}
		return $output;
	}

	private function order(): string {
		global $wpdb;
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		$terms = registration_terms();
		$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => 'private draft',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		wp_set_current_user( 0 );
		return $wpdb->get_var( $wpdb->prepare( "SELECT merchant_order FROM {$this->prefix}attempts WHERE request_id = %s", $query['r'] ) );
	}

	private function queue( bool $fail = false ): array {
		$sale = array( 'Ds_Order' => $this->order(), 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000' );
		self::assertSame( 200, verification_post( verification_fields( $sale ) )->get_status() );
		if ( $fail ) {
			Worker::dispatch( static fn() => array( 'status' => 409, 'retry_after' => null ) );
			self::assertSame( 'failed', $this->delivery()['state'] );
		}
		return $this->delivery();
	}

	private function delivery(): array {
		global $wpdb;
		return $wpdb->get_row( "SELECT * FROM {$this->prefix}deliveries", ARRAY_A );
	}

	public function test_health_returns_fresh_environment_counts_worker_age_and_binary_checks(): void {
		global $wpdb;
		$report = json_decode( $this->invoke( 'health', 1 ), true );
		self::assertTrue( $report['workers']['monitor']['stale'] );
		self::assertTrue( $report['binary_keys'] );
		foreach ( array( 'monitor', 'local', 'delivery' ) as $worker ) {
			Health::heartbeat( $worker );
		}
		$this->invoke( 'health', 0 );
		$this->queue( true );
		$wpdb->query( "INSERT INTO {$this->prefix}local_actions (event_id, environment, payload, available_at)
			SELECT event_id, 'production', '{}', UTC_TIMESTAMP() - INTERVAL 1 HOUR FROM {$this->prefix}events" );
		$report = json_decode( $this->invoke( 'health', 1 ), true );
		self::assertSame( array( 'failed' => 1 ), $report['sandbox']['counts'] );
		self::assertSame( array( 'local_backlog' => 1 ), $report['production']['counts'] );
		self::assertSame( 1, $report['production']['queued']['local'] );
		self::assertFalse( $report['workers']['delivery']['stale'] );
		self::assertFalse( get_option( Monitor::ALERTS ) );
	}

	public function test_health_fails_for_a_missing_series_key_even_with_binary_columns_and_current_workers(): void {
		global $wpdb;
		foreach ( array( 'monitor', 'local', 'delivery' ) as $worker ) {
			Health::heartbeat( $worker );
		}
		self::assertNotFalse( $wpdb->query( "ALTER TABLE {$this->prefix}order_series DROP PRIMARY KEY" ) );
		$report = json_decode( $this->invoke( 'health', 1 ), true );
		self::assertTrue( $report['binary_keys'] );
		self::assertFalse( $report['order_series_valid'] );
		self::assertNotFalse( $wpdb->query( "ALTER TABLE {$this->prefix}order_series ADD PRIMARY KEY (environment)" ) );
		self::assertTrue( json_decode( $this->invoke( 'health', 0 ), true )['order_series_valid'] );
	}

	public function test_reconciliation_refreshes_alerts_without_closing_an_overdue_order(): void {
		global $wpdb;
		$this->order();
		$wpdb->query( "UPDATE {$this->prefix}attempts SET created_at = UTC_TIMESTAMP() - INTERVAL 1 DAY" );
		$before = $wpdb->get_row( "SELECT * FROM {$this->prefix}attempts" );
		$this->invoke( 'reconcile-attempts', 0 );
		self::assertSame( 1, get_option( Monitor::ALERTS )['sandbox']['counts']['overdue'] );
		self::assertFalse( Health::workers()['monitor']['stale'] );
		self::assertEquals( $before, $wpdb->get_row( "SELECT * FROM {$this->prefix}attempts" ) );
		self::assertSame( '1', $wpdb->get_var( "SELECT submission_generation FROM {$this->prefix}requests" ) );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}events" ) );
		self::assertSame( array(), $this->posts );
	}

	public function test_a_recent_cron_heartbeat_cannot_hide_a_failed_scan(): void {
		$this->order();
		// A completed cron pass in this same second can have an indistinguishable timestamp.
		add_filter( 'pre_option_onz_payments_heartbeat_monitor', static fn() => time() );
		add_filter( 'onz_payments_registration_config', static function () {
			throw new \RuntimeException( 'fixture-secret' );
		}, 20 );
		$this->invoke( 'reconcile-attempts', 1 );
		$this->invoke( 'deliver-events', 1 );
		$this->invoke( 'health', 1 );
	}

	private function synthetic_dns(): void {
		function dns_get_record() {
			return array( array( 'ip' => '8.8.8.8' ) );
		}
		function wp_http_validate_url( $url ) {
			return $url;
		}
	}

	public function test_delivery_respects_pause_and_rejects_overrides_then_sends_original_body_once(): void {
		$this->synthetic_dns();
		$row = $this->queue();
		$url = 'https://flow.example.test/synthetic';
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => $url, 'secret' => 'fixture-secret' );
		sharepoint_fixture( 'paused', $this->destination );
		$this->invoke( 'deliver-events', 0 );
		self::assertFalse( Health::workers()['delivery']['stale'] );
		sharepoint_fixture( 'enabled', $this->destination );
		$this->invoke( 'deliver-events', 1, array(), array( 'destination' => $url ) );
		$this->invoke( 'deliver-events', 1, array( $url ) );
		self::assertSame( array(), $this->posts );
		self::assertSame( $row, $this->delivery() );
		$this->invoke( 'deliver-events', 0 );
		$this->invoke( 'deliver-events', 0 );
		self::assertSame( array( array( $url, $row['payload'] ) ), $this->posts );
		self::assertSame( 'delivered', $this->delivery()['state'] );
	}

	private function operator( int $id ): void {
		wp_set_current_user( $id );
		WP_CLI::$config['user'] = (string) $id;
		$GLOBALS['argv'] = array( 'wp', 'onzite-payments', 'replay-event', '--user=' . $id );
	}

	public function test_delivery_scopes_mixed_queues_and_requires_explicit_production_option(): void {
		global $wpdb;
		$this->synthetic_dns();
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$sandbox = $this->queue();
		$url = 'https://flow.example.test/synthetic';
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => $url, 'secret' => 'fixture-secret' );
		$id = $this->production_event( 'production-only', 'pending' );
		$production = fn() => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->prefix}deliveries WHERE event_id = %s", $id ), ARRAY_A );
		$original = $production();
		$options = array( 'environment' => 'production' );
		$GLOBALS['argv'] = array( 'wp', 'onzite-payments', 'deliver-events' );
		foreach ( array( 'production', 'Production', 'all', '', true, null, array() ) as $invalid ) {
			$this->invoke( 'deliver-events', 1, array(), array( 'environment' => $invalid ) );
		}
		$this->invoke( 'health', 1, array(), array( 'environment' => 'sandbox' ) );
		$this->invoke( 'reconcile-attempts', 1, array(), array( 'environment' => 'sandbox' ) );
		self::assertSame( array(), $this->posts );
		$this->invoke( 'deliver-events', 0 );
		self::assertSame( array( array( $url, $sandbox['payload'] ) ), $this->posts );
		self::assertSame( $original, $production() );
		$this->invoke( 'deliver-events', 0, array(), array( 'environment' => 'sandbox' ) );
		$wpdb->update( $this->prefix . 'deliveries', $sandbox, array( 'event_id' => $sandbox['event_id'] ) );
		$GLOBALS['argv'][] = '--environment=production';
		$GLOBALS['registration_config']['production_sharepoint_enabled'] = false;
		$this->invoke( 'deliver-events', 1, array(), $options );
		self::assertSame( $original, $production() );
		$GLOBALS['registration_config']['production_sharepoint_enabled'] = true;
		$this->invoke( 'deliver-events', 0, array(), $options );
		self::assertSame( array( array( $url, $sandbox['payload'] ),
			array( 'https://production.example.test/synthetic', $original['payload'] ) ), $this->posts );
		self::assertSame( 'delivered', $production()['state'] );
		self::assertSame( 'pending', $wpdb->get_var( "SELECT state FROM {$this->prefix}deliveries WHERE environment = 'sandbox'" ) );
	}

	public function test_production_cli_replay_requires_both_explicit_options_capability_and_gate(): void {
		$id = $this->production_event( 'production-only' );
		$failed = $this->delivery();
		$options = array( 'environment' => 'production' );
		$this->operator( username_exists( 'fixture-admin' ) );
		$this->invoke( 'replay-event', 1, array( $id ) );
		$GLOBALS['argv'][] = '--environment=production';
		$this->invoke( 'replay-event', 1, array( $id ), $options );
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$this->operator( registration_config()['sources']['invoice']['user_id'] );
		$GLOBALS['argv'][] = '--environment=production';
		$this->invoke( 'replay-event', 1, array( $id ), $options );
		$this->operator( username_exists( 'fixture-admin' ) );
		$this->invoke( 'replay-event', 1, array( $id ), $options );
		self::assertFalse( DeliveryRecovery::replay_cli( $id, 'production' ) );
		self::assertSame( $failed, $this->delivery() );
		self::assertSame( array(), $this->audits( $id ) );
		$GLOBALS['argv'][] = '--environment=production';
		$this->invoke( 'replay-event', 0, array( $id ), $options );
		self::assertSame( 'pending', $this->delivery()['state'] );
		self::assertSame( $failed['payload'], $this->delivery()['payload'] );
		self::assertSame( 'production', json_decode( $this->audits( $id )[0], true )['environment'] );
		self::assertSame( array(), $this->posts );
	}

	private function audits( string $id ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name LIKE %s AND autoload = %s',
			$wpdb->options, $wpdb->esc_like( 'onz_payments_replay_' . $id . '_' ) . '%', 'no'
		) );
	}

	public function test_only_explicit_capable_operator_can_requeue_and_audit_once(): void {
		$row = $this->queue( true );
		$id = $row['event_id'];
		$admin = username_exists( 'fixture-admin' );
		$this->invoke( 'replay-event', 1, array( $id ) );
		$this->operator( registration_config()['sources']['invoice']['user_id'] );
		$this->invoke( 'replay-event', 1, array( $id ) );
		wp_set_current_user( $admin );
		$this->invoke( 'replay-event', 1, array( $id ) );
		WP_CLI::$config['user'] = (string) $admin;
		$GLOBALS['argv'] = array( 'wp', 'onzite-payments', 'replay-event', $id );
		$this->invoke( 'replay-event', 1, array( $id ) );
		$this->operator( $admin );
		self::assertFalse( DeliveryRecovery::replay( $id, '' ) );
		$this->invoke( 'replay-event', 1, array() );
		$this->invoke( 'replay-event', 1, array( 'fixture-secret' ) );
		$this->invoke( 'replay-event', 1, array( $id, 'fixture-secret' ) );
		$this->invoke( 'replay-event', 1, array( $id ), array( 'secret' => 'fixture-secret' ) );
		self::assertSame( $row, $this->delivery() );
		self::assertSame( array(), $this->audits( $id ) );
		WP_CLI::$config['user'] = 'fixture-admin';
		$GLOBALS['argv'] = array( 'wp', 'onzite-payments', 'replay-event', $id, '--user=fixture-admin' );
		$this->invoke( 'replay-event', 0, array( $id ) );
		$this->invoke( 'replay-event', 1, array( $id ) );
		self::assertSame( 'pending', $this->delivery()['state'] );
		self::assertSame( '0', $this->delivery()['attempts'] );
		self::assertSame( $row['payload'], $this->delivery()['payload'] );
		$audit = $this->audits( $id );
		self::assertCount( 1, $audit );
		$record = json_decode( $audit[0], true );
		self::assertSame( (int) $admin, $record['actor'] );
		self::assertSame( $id, $record['event_id'] );
		self::assertSame( 409, $record['last_status'] );
		self::assertNotEmpty( $record['replayed_at'] );
		self::assertSame( array(), $this->posts );
	}

	public function test_replay_rechecks_failed_row_binding_and_rolls_back_on_audit_failure(): void {
		global $wpdb;
		$row = $this->queue( true );
		$id = $row['event_id'];
		$this->operator( username_exists( 'fixture-admin' ) );
		sharepoint_fixture( 'paused', $this->destination );
		$this->invoke( 'replay-event', 1, array( $id ) );
		sharepoint_fixture( 'enabled', $this->destination );
		foreach ( array( array( 'environment' => 'production' ), array( 'payload' => '{}' ), array( 'destination' => 'other' ),
			array( 'worker_id' => wp_generate_uuid4() ), array( 'state' => 'delivered' ) ) as $change ) {
			$wpdb->update( $this->prefix . 'deliveries', $change + $row, array( 'event_id' => $id ) );
			$this->invoke( 'replay-event', 1, array( $id ) );
			self::assertSame( array_replace( $row, $change ), $this->delivery() );
		}
		$wpdb->update( $this->prefix . 'deliveries', $row, array( 'event_id' => $id ) );
		$trigger = $this->prefix . 'audit';
		self::assertNotFalse( $wpdb->query( $wpdb->prepare(
			"CREATE TRIGGER %i BEFORE INSERT ON %i FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture-secret'",
			$trigger, $wpdb->options
		) ) );
		try {
			$this->invoke( 'replay-event', 1, array( $id ) );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER %i', $trigger ) );
		}
		self::assertSame( $row, $this->delivery() );
		self::assertSame( array(), $this->audits( $id ) );
		$this->invoke( 'replay-event', 0, array( $id ) );
		self::assertCount( 1, $this->audits( $id ) );
	}

	public function test_schema_errors_do_not_report_success_or_refresh_heartbeats(): void {
		update_option( 'onz_payments_schema_version', Schema::VERSION - 1 );
		try {
			foreach ( array( 'health', 'deliver-events', 'reconcile-attempts' ) as $command ) {
				$this->invoke( $command, 1 );
			}
			self::assertTrue( Health::workers()['monitor']['stale'] );
			self::assertTrue( Health::workers()['delivery']['stale'] );
		} finally {
			update_option( 'onz_payments_schema_version', Schema::VERSION );
		}
	}
}
