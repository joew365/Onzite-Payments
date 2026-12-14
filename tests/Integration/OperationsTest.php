<?php
use Onzite\Payments\Admin\HealthPage;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Delivery\Worker;
use Onzite\Payments\Operations\Health;
use Onzite\Payments\Operations\Monitor;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class OperationsTest extends TestCase {
	private string $original;
	private string $prefix;
	private array $sale;
	private string $attempt;
	private array $saved = array();

	protected function setUp(): void {
		global $wpdb;
		verification_fixture();
		$this->original = $wpdb->prefix;
		$wpdb->prefix = 'ops_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix = $wpdb->prefix . 'onz_payments_';
		fresh_payments_install();
		foreach ( array( 'attention', 'heartbeat_delivery', 'heartbeat_local', 'heartbeat_monitor', 'redsys_rejected', 'redsys_rejected_production' ) as $key ) {
			$name = 'onz_payments_' . $key;
			$this->saved[ $name ] = get_option( $name );
			delete_option( $name );
		}
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events', 'payments',
			'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
		foreach ( $this->saved as $name => $value ) {
			false === $value ? delete_option( $name ) : update_option( $name, $value, false );
		}
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function order(): void {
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
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT attempt_id, merchant_order FROM %i WHERE request_id = %s',
			$this->prefix . 'attempts', $query['r'] ) );
		$this->attempt = $row->attempt_id;
		$this->sale = array( 'Ds_Order' => $row->merchant_order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000',
			'Ds_AuthorisationCode' => 'A00001' );
	}

	private function notify( array $changes = array() ): void {
		self::assertSame( 200, verification_post( verification_fields( $changes + $this->sale ) )->get_status() );
	}

	private function scan(): array {
		do_action( 'onz_payments_monitor_operations' );
		$alerts = get_option( 'onz_payments_attention' );
		self::assertIsArray( $alerts );
		return $alerts;
	}

	public function test_overdue_revoked_order_stays_pending_until_a_late_sale(): void {
		global $wpdb;
		$this->order();
		$wpdb->query( "UPDATE {$this->prefix}attempts SET created_at = UTC_TIMESTAMP() - INTERVAL 6 MINUTE" );
		$wpdb->query( "UPDATE {$this->prefix}access_grants SET revoked_at = UTC_TIMESTAMP()" );
		$before = $wpdb->get_row( "SELECT * FROM {$this->prefix}attempts", ARRAY_A );
		self::assertEmpty( $this->scan()['sandbox']['counts']['overdue'] ?? null );
		$GLOBALS['registration_config']['environments']['sandbox']['overdue_minutes'] = 5;
		self::assertSame( 1, $this->scan()['sandbox']['counts']['overdue'] );
		self::assertSame( $before, $wpdb->get_row( "SELECT * FROM {$this->prefix}attempts", ARRAY_A ) );
		self::assertSame( '1', $wpdb->get_var( "SELECT submission_generation FROM {$this->prefix}requests" ) );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}events" ) );
		$this->notify();
		$this->notify();
		self::assertEmpty( $this->scan()['sandbox']['counts']['overdue'] ?? null );
		self::assertSame( 'verified', $wpdb->get_var( "SELECT state FROM {$this->prefix}attempts" ) );
		self::assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}events" ) );
	}

	public function test_local_alerts_group_evidence_by_attempt_without_exposing_receipt_fields(): void {
		$this->order();
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] = 'order_authorisation';
		$this->notify( array( 'Ds_Amount' => '1200' ) );
		$this->notify( array( 'Ds_Amount' => '1300' ) );
		$this->notify();
		$this->notify( array( 'Ds_AuthorisationCode' => 'A00002' ) );
		$alerts = $this->scan();
		self::assertSame( array( 'sandbox' => array( 'type' => 'payment.attention_required',
			'counts' => array( 'review' => 1, 'excess_sale' => 1 ) ) ), $alerts );
		self::assertSame( $alerts, $this->scan() );
	}

	public function test_bad_callback_signatures_raise_one_bounded_warning_without_credit(): void {
		global $wpdb;
		$this->order();
		$fields = verification_fields( $this->sale );
		$fields['Ds_Signature'] = base64_encode( str_repeat( 'x', 64 ) );
		for ( $i = 0; $i < 3; ++$i ) {
			self::assertSame( 403, verification_post( $fields )->get_status() );
		}
		self::assertSame( array( 'rejected_callback' => 1 ), $this->scan()['sandbox']['counts'] );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}evidence" ) );
		update_option( 'onz_payments_redsys_rejected', time() - HOUR_IN_SECONDS );
		self::assertSame( array(), $this->scan() );
	}

	public function test_failed_and_blocked_delivery_remain_visible_while_paused_and_backlog_excludes_leases(): void {
		global $wpdb;
		sharepoint_fixture( 'enabled' );
		$this->order();
		$this->notify();
		Worker::dispatch( static fn() => array( 'status' => 400, 'retry_after' => null ) );
		sharepoint_fixture( 'paused' );
		$this->order();
		$this->notify();
		$queue = $this->prefix . 'deliveries';
		$wpdb->query( "UPDATE $queue SET available_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR,
			locked_until = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE state = 'pending'" );
		self::assertSame( array( 'failed' => 1 ), $this->scan()['sandbox']['counts'] );
		$wpdb->query( "UPDATE $queue SET locked_until = NULL, state = 'blocked' WHERE state = 'pending'" );
		$counts = $this->scan()['sandbox']['counts'];
		self::assertSame( 1, $counts['blocked'] );
		self::assertSame( 1, $counts['delivery_backlog'] );
		$wpdb->query( "UPDATE $queue SET state = 'retry', available_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE WHERE state = 'blocked'" );
		self::assertSame( array( 'failed' => 1 ), $this->scan()['sandbox']['counts'] );
		self::assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}payments" ) );
	}

	public function test_configuration_errors_and_local_queue_are_scoped_and_recoverable(): void {
		global $wpdb;
		sharepoint_fixture( 'enabled', '' );
		$this->order();
		$this->notify();
		$wpdb->query( "INSERT INTO {$this->prefix}local_actions (event_id, environment, payload, available_at)
			SELECT event_id, 'production', '{}', UTC_TIMESTAMP() - INTERVAL 1 HOUR FROM {$this->prefix}events" );
		$alerts = $this->scan();
		self::assertSame( array( 'configuration' => 1 ), $alerts['sandbox']['counts'] );
		self::assertSame( array( 'local_backlog' => 1 ), $alerts['production']['counts'] );
		$wpdb->query( "UPDATE {$this->prefix}delivery_errors SET recovered_at = UTC_TIMESTAMP()" );
		$wpdb->query( "UPDATE {$this->prefix}local_actions SET available_at = NULL, attempts = 3" );
		$alerts = $this->scan();
		self::assertArrayNotHasKey( 'sandbox', $alerts );
		self::assertSame( array( 'local_exhausted' => 1 ), $alerts['production']['counts'] );
	}

	public function test_independent_worker_heartbeats_age_even_if_monitor_stops(): void {
		do_action( 'onz_payments_deliver_events' );
		self::assertGreaterThan( 0, (int) get_option( 'onz_payments_heartbeat_delivery' ) );
		self::assertTrue( Health::workers()['local']['stale'] );
		do_action( 'onz_payments_dispatch_local_actions' );
		$this->scan();
		foreach ( array( 'delivery', 'local', 'monitor' ) as $worker ) {
			self::assertFalse( Health::workers()[ $worker ]['stale'] );
		}
		update_option( 'onz_payments_heartbeat_monitor', time() - HOUR_IN_SECONDS );
		self::assertTrue( Health::workers()['monitor']['stale'] );
		self::assertFalse( Health::workers()['delivery']['stale'] );
	}

	public function test_monitor_schedules_once_and_clears_its_hook(): void {
		$hook = 'onz_payments_monitor_operations';
		self::assertNotFalse( has_action( 'init', array( Monitor::class, 'schedule' ) ) );
		Monitor::schedule();
		Monitor::schedule();
		self::assertSame( 60, wp_get_scheduled_event( $hook )->interval );
		do_action( 'deactivate_' . plugin_basename( dirname( __DIR__, 2 ) . '/onzite-payments.php' ) );
		self::assertFalse( wp_next_scheduled( $hook ) );
	}

	private function health_html( string $method ): string {
		ob_start();
		try {
			call_user_func( array( HealthPage::class, $method ) );
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_health_and_notice_require_staff_and_keep_environments_and_fields_separate(): void {
		$this->order();
		$this->notify( array( 'Ds_Amount' => '1260' ) );
		$this->scan();
		self::assertNotFalse( has_action( 'admin_notices', array( HealthPage::class, 'notice' ) ) );
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		self::assertSame( '', $this->health_html( 'notice' ) );
		self::assertSame( '', $this->health_html( 'render' ) );
		$before = $_GET;
		try {
			wp_set_current_user( username_exists( 'fixture-admin' ) );
			$_GET = array();
			$notice = $this->health_html( 'notice' );
			self::assertStringContainsString( 'onzite-payments-health', $notice );
			self::assertStringNotContainsString( $this->attempt, $notice );
			$html = $this->health_html( 'render' );
			self::assertStringContainsString( $this->attempt, $html );
			self::assertStringContainsString( 'Stale', $html );
			foreach ( array( 'payer@example.test', 'private draft', 'Invoice 1', 'A00001', '999000123' ) as $private ) {
				self::assertStringNotContainsString( $private, $html );
			}
			$_GET['environment'] = 'production';
			self::assertStringNotContainsString( $this->attempt, $this->health_html( 'render' ) );
		} finally {
			$_GET = $before;
		}
	}

	public function test_notice_rechecks_worker_age_even_without_another_scan(): void {
		do_action( 'onz_payments_dispatch_local_actions' );
		do_action( 'onz_payments_deliver_events' );
		self::assertSame( array(), $this->scan() );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		ob_start();
		do_action( 'admin_notices' );
		self::assertStringNotContainsString( 'onzite-payments-health', ob_get_clean() );
		update_option( 'onz_payments_heartbeat_delivery', time() - HOUR_IN_SECONDS );
		ob_start();
		do_action( 'admin_notices' );
		self::assertStringContainsString( 'onzite-payments-health', ob_get_clean() );
	}

	public function test_failed_scan_preserves_previous_alert_and_does_not_refresh_heartbeat(): void {
		$this->order();
		$this->notify( array( 'Ds_Amount' => '0' ) );
		$alerts = $this->scan();
		update_option( 'onz_payments_heartbeat_monitor', 12345 );
		update_option( 'onz_payments_schema_version', Schema::VERSION - 1 );
		try {
			self::assertSame( $alerts, $this->scan() );
			self::assertSame( 12345, (int) get_option( 'onz_payments_heartbeat_monitor' ) );
			wp_set_current_user( username_exists( 'fixture-admin' ) );
			ob_start();
			do_action( 'admin_notices' );
			self::assertStringContainsString( 'onzite-payments-health', ob_get_clean() );
			self::assertStringContainsString( 'unavailable', $this->health_html( 'render' ) );
		} finally {
			update_option( 'onz_payments_schema_version', Schema::VERSION );
		}
	}

	public function test_health_detects_a_case_insensitive_order_series_environment(): void {
		global $wpdb;
		self::assertTrue( Health::binary_keys() );
		self::assertNotFalse( $wpdb->query(
			"ALTER TABLE {$this->prefix}order_series MODIFY environment varchar(16) COLLATE utf8mb4_general_ci NOT NULL"
		) );
		self::assertFalse( Health::binary_keys() );
	}

	public function test_health_detects_a_case_insensitive_source_key(): void {
		global $wpdb;
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertNotFalse( has_action( 'admin_menu', array( HealthPage::class, 'menu' ) ) );
		self::assertTrue( Health::binary_keys() );
		$wpdb->query( "ALTER TABLE {$this->prefix}requests MODIFY source_request_id varchar(100) COLLATE utf8mb4_general_ci NOT NULL" );
		self::assertFalse( Health::binary_keys() );
		self::assertStringContainsString( 'Check database', $this->health_html( 'render' ) );
	}

	public function test_health_shows_queued_work_before_it_becomes_a_backlog_alert(): void {
		global $wpdb;
		sharepoint_fixture( 'paused' );
		$this->order();
		$this->notify();
		$wpdb->query( "UPDATE {$this->prefix}deliveries SET state = 'retry', available_at = UTC_TIMESTAMP() + INTERVAL 1 HOUR" );
		$wpdb->query( "INSERT INTO {$this->prefix}local_actions (event_id, environment, payload, available_at)
			SELECT event_id, 'sandbox', '{}', UTC_TIMESTAMP() FROM {$this->prefix}events" );
		self::assertSame( array(), $this->scan() );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$html = wp_strip_all_tags( $this->health_html( 'render' ) );
		self::assertStringContainsString( 'SharePoint queued 1', $html );
		self::assertStringContainsString( 'Local actions queued 1', $html );
		$wpdb->query( "UPDATE {$this->prefix}deliveries SET state = 'delivered'" );
		$wpdb->query( "UPDATE {$this->prefix}local_actions SET available_at = NULL, attempts = 3" );
		$html = wp_strip_all_tags( $this->health_html( 'render' ) );
		self::assertStringContainsString( 'SharePoint queued 0', $html );
		self::assertStringContainsString( 'Local actions queued 0', $html );
	}

	public function test_production_case_and_warning_are_scoped_to_the_original_environment(): void {
		global $wpdb;
		$this->order();
		$GLOBALS['registration_config']['environments']['production']['redsys'] =
			array( 'secret' => 'operations-test-key' ) + registration_config()['environments']['sandbox']['redsys'];
		$wpdb->query( "UPDATE {$this->prefix}attempts SET environment='production', created_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR" );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$before = $_GET;
		try {
			$_GET = array( 'environment' => 'production' );
			$html = html_entity_decode( $this->health_html( 'render' ) );
			self::assertStringContainsString( 'onzite-payments-cases&environment=production&attempt=' . $this->attempt, $html );
		} finally {
			$_GET = $before;
		}
		$fields = verification_fields( $this->sale );
		$fields['Ds_Signature'] = base64_encode( str_repeat( 'x', 64 ) );
		self::assertSame( 403, verification_post( $fields, 'production/999000123/1' )->get_status() );
		self::assertSame( 1, $this->scan()['production']['counts']['rejected_callback'] );
		self::assertArrayNotHasKey( 'sandbox', $this->scan() );
	}

	public function test_overdue_cases_are_paged_and_visible_without_a_monitor_pass(): void {
		global $wpdb;
		for ( $i = 0; $i < 21; ++$i ) {
			$this->order();
		}
		$wpdb->query( "UPDATE {$this->prefix}attempts SET created_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR" );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$before = $_GET;
		try {
			$_GET = array();
			$html = $this->health_html( 'render' );
			self::assertSame( 20, substr_count( $html, 'onzite-payments-cases' ) );
			self::assertStringContainsString( 'paged=2', $html );
			$_GET['paged'] = '2';
			self::assertSame( 1, substr_count( $this->health_html( 'render' ), 'onzite-payments-cases' ) );
		} finally {
			$_GET = $before;
		}
		self::assertSame( array( 'overdue' => 21 ), $this->scan()['sandbox']['counts'] );
	}
}
