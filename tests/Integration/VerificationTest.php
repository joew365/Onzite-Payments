<?php
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class VerificationTest extends TestCase {
	use VerificationRace;

	private array $terms;
	private array $query;
	private array $sale;
	private int $payer;

	protected function setUp(): void {
		global $wpdb;
		verification_fixture();
		$this->payer = get_current_user_id();
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->payer, time() + HOUR_IN_SECONDS, 'logged_in' );
		$this->terms = registration_terms();
		$this->terms['access'] = array( 'type' => 'wp_user', 'user_id' => $this->payer );
		$this->query = array( 'r' => onz_payments_v1_register_request( 'local', $this->terms )['request_id'] );
		$url = registration_config()['checkout_url'];
		$view = Page::resolve( 'GET', true, $this->query, array(), $url )['view'];
		$result = Page::resolve( 'POST', true, $this->query, array(), $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => 'private draft',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_attempts', $this->query['r'] ) );
		$this->sale = array( 'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0099' );
	}

	protected function tearDown(): void {
		global $wpdb;
		if ( isset( $this->query['r'] ) && (int) get_option( 'onz_payments_schema_version' ) >= 4 ) {
			// Remove only this fixture's remaining work from the disposable worker queue.
			$wpdb->query( $wpdb->prepare( 'DELETE j FROM %i j JOIN %i e ON j.event_id = e.event_id
				JOIN %i p ON e.payment_id = p.payment_id JOIN %i a ON p.attempt_id = a.attempt_id WHERE a.request_id = %s',
				$wpdb->prefix . 'onz_payments_local_actions', $wpdb->prefix . 'onz_payments_events', $wpdb->prefix . 'onz_payments_payments',
				$wpdb->prefix . 'onz_payments_attempts', $this->query['r'] ) );
		}
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		remove_all_actions( 'onz_payments_v1_payment_verified' );
		wp_set_current_user( 0 );
	}

	private function source_status(): array {
		return onz_payments_v1_get_request( 'local', $this->terms['source_request_id'] );
	}

	private function notify( array $changes = array() ): int {
		return verification_post( verification_fields( $changes + $this->sale ) )->get_status();
	}

	public static function payment_times(): array {
		return array(
			'winter rollover' => array( '01/01/2026', '00:15', 'Europe/Madrid', '2025-12-31T23:15:00Z' ),
			'encoded summer' => array( '10%2F07%2f2026', '12%3A15', 'Europe/Madrid', '2026-07-10T10:15:00Z' ),
			'no zone' => array( '10/07/2026', '12:15', null, null ),
			'abbreviation' => array( '10/07/2026', '12:15', 'CET', null ),
			'unknown' => array( '10/07/2026', '12:15', 'Invalid/Zone', null ),
			'skipped' => array( '29/03/2026', '02:30', 'Europe/Madrid', null ),
			'repeated' => array( '25/10/2026', '02:30', 'Europe/Madrid', null ),
			'invalid date' => array( '31/04/2026', '12:15', 'UTC', null ),
			'invalid hour' => array( '01/04/2026', '24:00', 'UTC', null ),
			'nested' => array( '01/04/2026', array( '12:15' ), 'UTC', null ),
			'double encoding' => array( '01/04/2026', '12%253A15', 'UTC', null ),
		);
	}

	#[DataProvider( 'payment_times' )]
	public function test_signed_payment_time_is_immutable( mixed $date, mixed $hour, ?string $zone, ?string $expected ): void {
		$config = &$GLOBALS['registration_config'];
		$config['sources']['local']['local_action_fields'][] = 'paid_at';
		$config['environments']['sandbox']['redsys']['payment_timezone'] = $zone;
		$seen = array();
		add_action( 'onz_payments_v1_payment_verified', static function ( $event ) use ( &$seen ) {
			$seen[] = $event['paid_at'];
		} );
		self::assertSame( 200, $this->notify( array( 'Ds_Date' => $date, 'Ds_Hour' => $hour ) ) );
		$payments = $this->source_status()['payments'];
		self::assertSame( $expected, $payments[0]['paid_at'] );
		$config['environments']['sandbox']['redsys']['payment_timezone'] = 'UTC';
		self::assertSame( 200, $this->notify( array( 'Ds_Date' => '02/04/2026', 'Ds_Hour' => '12:00' ) ) );
		self::assertSame( $payments, $this->source_status()['payments'] );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertSame( array( $expected ), $seen );
	}

	public function test_matched_late_sale_commits_receipt_and_event_before_allowlisted_action(): void {
		global $wpdb;
		sharepoint_fixture( 'enabled' );
		$wpdb->update( $wpdb->prefix . 'onz_payments_access_grants', array( 'revoked_at' => current_time( 'mysql', true ) ), array( 'request_id' => $this->query['r'] ) );
		$seen = array();
		add_action( 'onz_payments_v1_payment_verified', function ( $event ) use ( &$seen ) {
			global $wpdb;
			// A separate connection sees only committed events, even when the caller can see its own writes.
			$db = new mysqli( '127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME, 34973 );
			try {
				$count = $db->query( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %s',
					$wpdb->prefix . 'onz_payments_events', $event['event_id'] ) )->fetch_row()[0];
				$seen[] = array( $event, (int) $count );
			} finally {
				$db->close();
			}
		} );
		self::assertSame( 200, $this->notify() );
		$status = $this->source_status();
		self::assertSame( 'revoked', $status['access_status'] );
		self::assertSame( array( 1250, 0, 0, 'paid', 'show_receipt', false ), array_map( fn( $key ) => $status[ $key ],
			array( 'paid_cents', 'outstanding_cents', 'excess_cents', 'collection_status', 'checkout_action', 'has_unresolved_attempt' ) ) );
		self::assertCount( 1, $status['payments'] );
		$payment = $status['payments'][0];
		self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %s',
			$wpdb->prefix . 'onz_payments_deliveries', $payment['event_id'] ) ) );
		self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %s',
			$wpdb->prefix . 'onz_payments_delivery_errors', $payment['event_id'] ) ) );
		self::assertSame( $this->sale['Ds_Order'], $payment['merchant_order'] );
		self::assertStringStartsWith( '0012', $payment['merchant_order'] );
		self::assertNull( $payment['paid_at'] );
		self::assertNull( $payment['authorization_code'] );
		self::assertNull( $payment['provider_transaction_id'] );
		self::assertSame( array(), $seen );
		$legacy_dispatches = did_action( 'onzite_payments_v1_payment_verified' );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertCount( 1, $seen );
		self::assertSame( $legacy_dispatches, did_action( 'onzite_payments_v1_payment_verified' ) );
		self::assertEquals( array( 'source' => 'local', 'event_id' => $payment['event_id'], 'merchant_order' => $payment['merchant_order'] ), $seen[0][0] );
		self::assertSame( 1, $seen[0][1] );
		foreach ( array( array(), array( 'Ds_Response' => '9915' ), array( 'Ds_Response' => '0900', 'Ds_TransactionType' => '3', 'Ds_Amount' => '100' ) ) as $signal ) {
			self::assertSame( 200, $this->notify( $signal ) );
		}
		self::assertSame( $status, $this->source_status() );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertCount( 1, $seen );
		wp_set_current_user( $this->payer );
		$view = Page::resolve( 'GET', true, $this->query, array(), registration_config()['checkout_url'] )['view'];
		$html = Page::render( $view, array( 'name' => 'Fixture S.L.', 'address' => 'Example 1', 'tax_id' => 'B12345678' ) );
		foreach ( array( 'Fixture S.L.', 'Example 1', 'B12345678', 'Invoice 1', $payment['merchant_order'], '12.50', $payment['verified_at'] ) as $field ) {
			self::assertStringContainsString( $field, $html );
		}
		self::assertStringNotContainsString( '<form', $html );
		wp_set_current_user( 0 );
		self::assertSame( array(), Page::resolve( 'GET', true, $this->query, array(), registration_config()['checkout_url'] )['view'] );
	}

	public static function mismatches(): array {
		return array( 'merchant' => array( 'Ds_MerchantCode', '999000124' ), 'terminal' => array( 'Ds_Terminal', '002' ),
			'amount' => array( 'Ds_Amount', '1251' ), 'currency' => array( 'Ds_Currency', '840' ),
			'response width' => array( 'Ds_Response', '99' ), 'amount format' => array( 'Ds_Amount', '1250.0' ) );
	}

	#[DataProvider( 'mismatches' )]
	public function test_authenticated_mismatch_durably_holds_for_review( $field, $value ): void {
		self::assertSame( 200, $this->notify( array( $field => $value ) ) );
		self::assertSame( 'contact_support', $this->source_status()['checkout_action'] );
		self::assertSame( array(), $this->source_status()['payments'] );
	}

	public function test_unknown_order_version_signature_environment_and_rotated_key(): void {
		$signed = verification_fields( $this->sale );
		foreach ( array( array( 'Ds_SignatureVersion' => 'HMAC_SHA256_V1' ), array( 'Ds_Signature' => str_repeat( 'A', 86 ) ) ) as $bad ) {
			self::assertGreaterThanOrEqual( 400, verification_post( $bad + $signed )->get_status() );
		}
		self::assertGreaterThanOrEqual( 400, verification_post( $signed, 'production/999000123/1' )->get_status() );
		self::assertGreaterThanOrEqual( 400, $this->notify( array( 'Ds_Order' => '000000000000' ) ) );
		$terminal = &$GLOBALS['registration_config']['environments']['sandbox']['redsys'];
		$terminal['key_id'] = 'new-fixture';
		$terminal['secret'] = 'other-fixture-key';
		self::assertGreaterThanOrEqual( 400, verification_post( $signed )->get_status() );
		self::assertSame( 'wait', $this->source_status()['checkout_action'] );
		$terminal['retained_keys']['fixture-v1'] = 'synthetic1234567';
		self::assertSame( 200, verification_post( $signed )->get_status() );
		self::assertSame( 1250, $this->source_status()['paid_cents'] );
	}

	public function test_only_qualified_distinct_sales_can_create_excess(): void {
		global $wpdb;
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] = 'order_authorisation';
		unset( $GLOBALS['registration_config']['sources']['local']['local_action_fields'] );
		$actions = did_action( 'onz_payments_v1_payment_verified' );
		foreach ( array( '000001', '000001', '000002' ) as $code ) {
			self::assertSame( 200, $this->notify( array( 'Ds_AuthorisationCode' => $code ) ) );
		}
		$status = $this->source_status();
		self::assertSame( 'overpaid', $status['collection_status'] );
		self::assertSame( 'contact_support', $status['checkout_action'] );
		self::assertSame( 1250, $status['excess_cents'] );
		self::assertSame( array( '000001', '000002' ), array_column( $status['payments'], 'authorization_code' ) );
		self::assertCount( 2, array_unique( array_column( $status['payments'], 'event_id' ) ) );
		self::assertCount( 2, array_unique( array_column( $status['payments'], 'payment_id' ) ) );
		$details = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM %i WHERE attempt_id = %s AND outcome = 'excess_sale'",
			$wpdb->prefix . 'onz_payments_evidence', $status['payments'][1]['attempt_id'] ) );
		self::assertNotNull( $details );
		self::assertSame( $status['payments'][1]['payment_id'], json_decode( $details, true )['payment_id'] );
		self::assertSame( 200, $this->notify() );
		self::assertSame( 2500, $this->source_status()['paid_cents'] );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertSame( $actions, did_action( 'onz_payments_v1_payment_verified' ) );
	}

	public static function atomic_writes(): array {
		return array( 'event' => array( 'onz_payments_events' ), 'pending local action' => array( 'onz_payments_local_actions' ) );
	}

	#[DataProvider( 'atomic_writes' )]
	public function test_callback_event_write_failure_is_retryable_without_orphan_receipt( string $name ): void {
		global $wpdb;
		// The bootstrap exclusively targets the disposable loopback database.
		$table = $wpdb->prefix . $name;
		self::assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) );
		$trigger = 'onz_payments_fixture_' . bin2hex( random_bytes( 6 ) );
		$wpdb->query( $wpdb->prepare( "CREATE TRIGGER %i BEFORE INSERT ON %i FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture write failure'", $trigger, $table ) );
		try {
			self::assertSame( 503, $this->notify() );
			self::assertSame( 'wait', $this->source_status()['checkout_action'] );
			self::assertSame( array(), $this->source_status()['payments'] );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER %i', $trigger ) );
		}
		self::assertSame( 200, $this->notify() );
		self::assertCount( 1, $this->source_status()['payments'] );
	}

	public function test_independent_connections_racing_same_signed_sale_converge(): void {
		self::race_sale( $this->sale );
		self::assertCount( 1, $this->source_status()['payments'] );
		self::assertSame( 1250, $this->source_status()['paid_cents'] );
	}

	public function test_known_answer_for_exact_inbound_v2_payload(): void {
		// Generated with Node crypto AES-128-CBC and HMAC-SHA512, independently of the PHP implementation.
		$encoded = 'ewogICJEc19PcmRlciI6ICIwMDAwMDAwMDAwNDIiLAogICJEc19NZXJjaGFudENvZGUiOiAiOTk5MDAwMTIzIiwKICAiRHNfVGVybWluYWwiOiAiMDAxIiwKICAiRHNfQW1vdW50IjogIjEyNTAiLAogICJEc19DdXJyZW5jeSI6ICI5NzgiLAogICJEc19UcmFuc2FjdGlvblR5cGUiOiAiMCIsCiAgIkRzX1Jlc3BvbnNlIjogIjAwOTkiCn0';
		$signature = \Onzite\Payments\Providers\Redsys\Checkout::signature( $encoded, '000000000042', 'synthetic1234567' );
		self::assertSame( 'zpYf3Uhk6PdtxeY6VVjf0CWnKq-WNL8XEIHPRo7UVG5bLeLpNFDwRGqcKdUOmEJwtUjoWNw9PVRA1o4WRxfQ0A',
			rtrim( strtr( base64_encode( $signature ), '+/', '-_' ), '=' ) );
	}

	public function test_untrusted_or_unbounded_transport_cannot_create_review_or_receipt(): void {
		$fields = verification_fields( $this->sale );
		$route = '/onzite-payments/v1/redsys/sandbox/999000123/1';
		wp_set_current_user( 0 );
		$get = new WP_REST_Request( 'GET', $route );
		$get->set_query_params( $fields );
		self::assertGreaterThanOrEqual( 400, rest_do_request( $get )->get_status() );
		$post = new WP_REST_Request( 'POST', $route );
		$post->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		$post->set_query_params( $fields );
		self::assertGreaterThanOrEqual( 400, rest_do_request( $post )->get_status() );
		$post->set_query_params( array() );
		foreach ( array( str_repeat( 'a', 32769 ), http_build_query( $fields ) . '&Ds_SignatureVersion=HMAC_SHA512_V2' ) as $body ) {
			$post->set_body( $body );
			self::assertGreaterThanOrEqual( 400, rest_do_request( $post )->get_status() );
		}
		$_SERVER['HTTPS'] = 'off';
		try {
			self::assertGreaterThanOrEqual( 400, verification_post( $fields )->get_status() );
		} finally {
			$_SERVER['HTTPS'] = 'on';
		}
		self::assertSame( 'wait', $this->source_status()['checkout_action'] );
		self::assertSame( 0, $this->source_status()['paid_cents'] );
	}

	public function test_optional_identifiers_are_required_only_for_an_ambiguous_order(): void {
		unset( $GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] );
		self::assertSame( 200, $this->notify() );
		self::assertSame( 'contact_support', $this->source_status()['checkout_action'] );
		self::assertSame( array(), $this->source_status()['payments'] );
	}

	public function test_provisional_failure_and_browser_return_remain_pending_until_late_success(): void {
		$clock = fn() => strtotime( $this->terms['expires_at'] ) + 1;
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			$fields = verification_fields( $this->sale );
			Page::resolve( 'GET', true, $fields + $this->query, array(), registration_config()['checkout_url'] );
			foreach ( array( '0101', '9915', '9142' ) as $code ) {
				self::assertSame( 200, $this->notify( array( 'Ds_Response' => $code ) ) );
				self::assertSame( 'wait', $this->source_status()['checkout_action'] );
			}
			self::assertSame( 200, $this->notify( array( 'Ds_Response' => '0000' ) ) );
			self::assertSame( 'expired', $this->source_status()['access_status'] );
			self::assertSame( 'show_receipt', $this->source_status()['checkout_action'] );
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
	}

	public function test_uncorroborated_second_authorisation_is_quarantined(): void {
		unset( $GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] );
		self::assertSame( 200, $this->notify( array( 'Ds_AuthorisationCode' => 'AZ0001' ) ) );
		self::assertSame( 'show_receipt', $this->source_status()['checkout_action'] );
		self::assertSame( 200, $this->notify( array( 'Ds_AuthorisationCode' => 'AZ0002' ) ) );
		self::assertSame( 'contact_support', $this->source_status()['checkout_action'] );
		self::assertSame( 1250, $this->source_status()['paid_cents'] );
	}

	public function test_late_callback_uses_retained_terminal_after_merchant_changes(): void {
		$environment = &$GLOBALS['registration_config']['environments']['sandbox'];
		$original = $environment['redsys'];
		$environment['redsys']['merchant'] = '999000124';
		$environment['redsys']['secret'] = 'new-terminal-key';
		self::assertSame( 503, $this->notify() );
		$environment['redsys_retained_terminals']['999000123/1'] = $original;
		$environment['redsys_retained_terminals']['999000123/1']['payment_timezone'] = 'Europe/Madrid';
		$environment['redsys']['payment_timezone'] = 'UTC';
		self::assertSame( 200, $this->notify( array( 'Ds_Date' => '01/05/2026', 'Ds_Hour' => '12:00' ) ) );
		self::assertSame( '2026-05-01T10:00:00Z', $this->source_status()['payments'][0]['paid_at'] );
		self::assertSame( 1250, $this->source_status()['paid_cents'] );
	}

	public function test_incomplete_schema_upgrade_leaves_notification_retryable(): void {
		$installed = get_option( 'onz_payments_schema_version' );
		update_option( 'onz_payments_schema_version', 2 );
		try {
			self::assertSame( 503, $this->notify() );
		} finally {
			update_option( 'onz_payments_schema_version', $installed );
		}
		self::assertSame( 'wait', $this->source_status()['checkout_action'] );
		self::assertSame( 200, $this->notify() );
	}

	public function test_listener_failure_preserves_ack_and_catch_up_by_original_key(): void {
		global $wpdb;
		$attempted = array();
		add_action( 'onz_payments_v1_payment_verified', static function ( $event ) use ( &$attempted ) {
			$attempted[] = $event['event_id'];
			throw new RuntimeException( 'fixture listener unavailable' );
		} );
		self::assertSame( 200, $this->notify() );
		$payment = $this->source_status()['payments'][0];
		self::assertNotEmpty( $payment['event_id'] );
		self::assertSame( array(), $attempted );
		for ( $i = 0; $i < 4; ++$i ) {
			do_action( 'onz_payments_dispatch_local_actions' );
			// Advance expiring leases between runs. Exhausted jobs have no next due time.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET available_at = UTC_TIMESTAMP() WHERE event_id = %s AND available_at IS NOT NULL',
				$wpdb->prefix . 'onz_payments_local_actions', $payment['event_id'] ) );
		}
		self::assertSame( array_fill( 0, 3, $payment['event_id'] ), $attempted );
		self::assertSame( 200, $this->notify() );
		self::assertSame( array( $payment ), $this->source_status()['payments'] );
	}

	public function test_bank_response_returns_while_listener_is_blocked(): void {
		$process = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/local-action-worker.php', 'callback' ),
			array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
		try {
			fwrite( $pipes[0], wp_json_encode( verification_fields( $this->sale ) ) . "\n" );
			// A synchronous listener announces entry and waits for input. Only the bank response may appear.
			self::assertSame( '200', trim( fgets( $pipes[1] ) ) );
		} finally {
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			proc_close( $process );
		}
		self::assertCount( 1, $this->source_status()['payments'] );
	}

	public function test_worker_crash_leaves_reclaimable_event_and_stable_source_receipt(): void {
		global $wpdb;
		self::assertSame( 200, $this->notify() );
		$payment = $this->source_status()['payments'][0];
		$process = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/local-action-worker.php', 'crash' ),
			array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
		$first = trim( (string) fgets( $pipes[1] ) );
		foreach ( $pipes as $pipe ) {
			fclose( $pipe );
		}
		self::assertSame( 23, proc_close( $process ) );
		self::assertSame( $payment['event_id'], $first );

		$seen = array();
		add_action( 'onz_payments_v1_payment_verified', static function ( $event ) use ( &$seen ) { $seen[] = $event; } );
		self::assertSame( 200, $this->notify() );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertSame( array(), $seen );
		// Narrow the allowlist and also add a field which was never authorized at verification time.
		$GLOBALS['registration_config']['sources']['local']['local_action_fields'] = array( 'event_id', 'source', 'reference' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET available_at = UTC_TIMESTAMP() WHERE event_id = %s',
			$wpdb->prefix . 'onz_payments_local_actions', $first ) );
		do_action( 'onz_payments_dispatch_local_actions' );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertEquals( array( array( 'source' => 'local', 'event_id' => $first ) ), $seen );
		self::assertSame( array( $payment ), $this->source_status()['payments'] );
	}

	public function test_dispatcher_leaves_the_remainder_of_a_burst_for_the_next_run(): void {
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] = 'order_authorisation';
		$observed = array();
		add_action( 'onz_payments_v1_payment_verified', static function ( $event ) use ( &$observed ) {
			$observed[] = $event['event_id'];
		} );
		for ( $i = 1; $i <= 11; ++$i ) {
			self::assertSame( 200, $this->notify( array( 'Ds_AuthorisationCode' => sprintf( '%06d', $i ) ) ) );
		}
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertCount( 10, $observed );
		do_action( 'onz_payments_dispatch_local_actions' );
		self::assertEqualsCanonicalizing( array_column( $this->source_status()['payments'], 'event_id' ), $observed );
	}

	public function test_projection_sums_two_distinct_future_share_receipts_in_commit_order(): void {
		global $wpdb;
		// Seed two precommitted reservations solely to exercise the forward-compatible receipt model.
		$table = $wpdb->prefix . 'onz_payments_attempts';
		$where = array( 'merchant_order' => $this->sale['Ds_Order'], 'request_id' => $this->query['r'] );
		$wpdb->update( $table, array( 'amount_cents' => 500 ), $where );
		$other = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE request_id = %s', $table, $this->query['r'] ), ARRAY_A );
		unset( $other['order_sequence'] );
		$other['attempt_id'] = wp_generate_uuid4();
		$other['merchant_order'] = '0013' . substr( $other['merchant_order'], 4 );
		$other['amount_cents'] = 750;
		$other['generation'] = 2;
		self::assertSame( 1, $wpdb->insert( $table, $other ) );
		self::assertSame( 200, $this->notify( array( 'Ds_Order' => $other['merchant_order'], 'Ds_Amount' => '750' ) ) );
		$partial = $this->source_status();
		self::assertSame( 'partially_paid', $partial['collection_status'] );
		self::assertSame( 500, $partial['outstanding_cents'] );
		self::assertTrue( $partial['has_unresolved_attempt'] );
		self::assertSame( 200, $this->notify( array( 'Ds_Amount' => '500' ) ) );
		$paid = $this->source_status();
		self::assertSame( 'paid', $paid['collection_status'] );
		self::assertSame( array( 750, 500 ), array_column( $paid['payments'], 'amount_cents' ) );
		self::assertSame( 0, $paid['excess_cents'] );
	}
}
