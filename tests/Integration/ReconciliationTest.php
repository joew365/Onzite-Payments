<?php
use Onzite\Payments\Admin\PaymentCases;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Payments\Reconciliation;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class ReconciliationTest extends TestCase {
	private array $form;
	private string $key;
	private int $admin;

	protected function setUp(): void {
		global $wpdb;
		verification_fixture();
		sharepoint_fixture( 'enabled' );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] = array( '9915' => 'fixture-whole-order' );
		$terms = registration_terms();
		$this->key = $terms['source_request_id'];
		$request = registration_post( $terms )->get_data()['request_id'];
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $request );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => 'private draft',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT attempt_id, merchant_order FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $request ) );
		$this->admin = username_exists( 'fixture-admin' );
		wp_set_current_user( $this->admin );
		$this->form = array(
			'attempt_id' => $row->attempt_id, '_wpnonce' => wp_create_nonce( 'onz_payments_reconcile_' . $row->attempt_id ),
			'decision' => 'sale', 'merchantcode' => '999000123', 'terminal' => '001', 'merchant_order' => $row->merchant_order,
			'amount' => '1250', 'currency' => '978', 'transactiontype' => '0', 'response' => '0000', 'authorisationcode' => 'A00001',
			'redsys_reference' => 'OP-88', 'evidence_reference' => 'CASE-21',
		);
	}

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function submit( array $changes = array() ): bool {
		return Reconciliation::submit( $changes + $this->form );
	}

	private function source_status(): array {
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		try {
			$request = new WP_REST_Request( 'GET', '/onzite-payments/v1/requests/by-key/' . $this->key );
			$request->set_body( '' );
			$response = rest_do_request( $request );
			self::assertSame( 200, $response->get_status() );
			return $response->get_data();
		} finally {
			wp_set_current_user( $this->admin );
		}
	}

	private function evidence(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE attempt_id = %s AND source = 'redsys_portal'",
			$wpdb->prefix . 'onz_payments_evidence', $this->form['attempt_id'] ), ARRAY_A );
	}

	private function signed_sale(): array {
		return verification_fields( array( 'Ds_Order' => $this->form['merchant_order'], 'Ds_MerchantCode' => '999000123',
			'Ds_Terminal' => '001', 'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0',
			'Ds_Response' => '0000', 'Ds_AuthorisationCode' => 'A00001' ) );
	}

	private function payload(): array {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare(
			'SELECT d.payload FROM %i p JOIN %i e USING (payment_id) JOIN %i d USING (event_id) WHERE p.attempt_id = %s',
			$wpdb->prefix . 'onz_payments_payments', $wpdb->prefix . 'onz_payments_events',
			$wpdb->prefix . 'onz_payments_deliveries', $this->form['attempt_id']
		) );
		self::assertCount( 1, $rows );
		return json_decode( $rows[0], true );
	}

	public function test_portal_sale_after_revocation_freezes_original_fields_and_one_audited_receipt(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i g JOIN %i a USING (request_id) SET g.revoked_at = UTC_TIMESTAMP() WHERE a.attempt_id = %s',
			$wpdb->prefix . 'onz_payments_access_grants', $wpdb->prefix . 'onz_payments_attempts', $this->form['attempt_id'] ) );
		self::assertTrue( $this->submit( array( 'actor' => '42', 'customer_comment' => 'forged', 'paid_at' => '2026-01-01' ) ) );
		$status = $this->source_status();
		self::assertSame( 'revoked', $status['access_status'] );
		self::assertSame( 'show_receipt', $status['checkout_action'] );
		self::assertCount( 1, $status['payments'] );
		$receipt = $status['payments'][0];
		self::assertNull( $receipt['paid_at'] );
		self::assertSame( 'A00001', $receipt['authorization_code'] );
		$payload = $this->payload();
		self::assertSame( $receipt['event_id'], $payload['event_id'] );
		self::assertSame( $receipt['payment_id'], $payload['payment_id'] );
		self::assertSame( 'private draft', $payload['customer_comment'] );
		self::assertSame( 'Invoice 1', $payload['reference'] );
		self::assertSame( 1250, $payload['amount_cents'] );
		self::assertSame( $this->form['merchant_order'], $payload['merchant_order'] );
		self::assertStringNotContainsString( 'CASE-21', wp_json_encode( $payload ) );
		self::assertFalse( $this->submit() );
		self::assertSame( 200, verification_post( $this->signed_sale() )->get_status() );
		self::assertSame( $status, $this->source_status() );
		self::assertSame( $payload, $this->payload() );
		$rows = $this->evidence();
		self::assertCount( 1, $rows );
		self::assertSame( 'sale', $rows[0]['outcome'] );
		self::assertNotEmpty( $rows[0]['observed_at'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $rows[0]['digest'] );
		$details = json_decode( $rows[0]['details'], true );
		self::assertSame( $this->admin, $details['actor'] );
		self::assertSame( $receipt['payment_id'], $details['payment_id'] );
		foreach ( array_diff_key( $this->form, array_flip( array( '_wpnonce', 'attempt_id' ) ) ) as $key => $value ) {
			self::assertSame( $value, $details[ $key ] );
		}
		self::assertStringNotContainsString( 'private draft', $rows[0]['details'] );
	}

	public function test_only_matched_sale_with_terminal_identity_and_staff_authority_can_credit(): void {
		global $wpdb;
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		self::assertFalse( $this->submit( array( '_wpnonce' => wp_create_nonce( 'onz_payments_reconcile_' . $this->form['attempt_id'] ) ) ) );
		wp_set_current_user( $this->admin );
		foreach ( array( '_wpnonce' => wp_create_nonce( 'onz_payments_reconcile_' . wp_generate_uuid4() ), 'merchantcode' => '999000124',
			'terminal' => '2', 'merchant_order' => substr( $this->form['merchant_order'], 1 ), 'currency' => '840', 'amount' => '1251',
			'transactiontype' => '3', 'response' => '0900', 'authorisationcode' => array(), 'redsys_reference' => '',
			'evidence_reference' => '<script>', 'decision' => 'timeout' ) as $key => $bad ) {
			self::assertFalse( $this->submit( array( $key => $bad ) ), $key );
		}
		$env = &$GLOBALS['registration_config']['environments']['sandbox'];
		unset( $env['redsys']['sale_identity'] );
		self::assertFalse( $this->submit( array( 'authorisationcode' => '' ) ) );
		$original = $env['redsys'];
		$env['redsys']['terminal'] = '2';
		self::assertFalse( $this->submit() );
		$env['redsys_retained_terminals']['999000123/1'] = $original;
		$where = array( 'attempt_id' => $this->form['attempt_id'] );
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'environment' => 'production' ), $where );
		self::assertFalse( $this->submit() );
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'environment' => 'sandbox' ), $where );
		self::assertSame( array(), $this->evidence() );
		self::assertSame( 'wait', $this->source_status()['checkout_action'] );
		self::assertTrue( $this->submit() );
		self::assertSame( 1250, $this->source_status()['paid_cents'] );
	}

	public function test_empty_search_and_unproven_closure_stay_pending_until_pinned_whole_order_proof(): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'created_at' => '2020-01-01 00:00:00' ),
			array( 'attempt_id' => $this->form['attempt_id'] ) );
		self::assertTrue( Reconciliation::submit( array( 'decision' => 'inconclusive', 'evidence_reference' => 'SEARCH-1',
			'attempt_id' => $this->form['attempt_id'], '_wpnonce' => $this->form['_wpnonce'] ) ) );
		self::assertSame( 'inconclusive', $this->evidence()[0]['outcome'] );
		$closure = array( 'decision' => 'final_unpaid', 'authorisationcode' => '', 'response' => '9915' );
		self::assertFalse( $this->submit( $closure ) );
		$closure['closed'] = '1';
		$proof = &$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'];
		$proof['9142'] = 'post-handoff';
		foreach ( array( '0000', '0101', '9142', '0900' ) as $code ) {
			self::assertFalse( $this->submit( array( 'response' => $code ) + $closure ) );
		}
		$proof['9915'] = 'different-proof';
		self::assertFalse( $this->submit( $closure ) );
		$status = $this->source_status();
		self::assertTrue( $status['has_unresolved_attempt'] );
		self::assertNull( $status['next_check_at'] );
		self::assertSame( 'wait', $status['checkout_action'] );
		$proof['9915'] = 'fixture-whole-order';
		self::assertTrue( $this->submit( $closure ) );
		self::assertSame( 'retry_or_abort', $this->source_status()['checkout_action'] );
		$audit = array_column( $this->evidence(), 'details', 'outcome' );
		self::assertSame( 'fixture-whole-order', json_decode( $audit['final_unpaid'], true )['terminal_test'] );
		self::assertSame( 200, verification_post( $this->signed_sale() )->get_status() );
		self::assertSame( 'show_receipt', $this->source_status()['checkout_action'] );
		self::assertFalse( $this->submit( $closure ) );
	}

	public function test_racing_signed_sale_and_portal_converge_on_one_receipt_and_delivery(): void {
		global $wpdb;
		$proc = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/verification-worker.php', 'sharepoint' ),
			array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
		try {
			fwrite( $pipes[0], wp_json_encode( $this->signed_sale() ) . "\n" );
			$connection = (int) fgets( $pipes[1] );
			self::assertGreaterThan( 0, $connection );
			self::assertNotSame( $wpdb->dbh->thread_id, $connection );
			fwrite( $pipes[0], "\n" );
			$applied = $this->submit();
			self::assertSame( '200', trim( fgets( $pipes[1] ) ) );
		} finally {
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			proc_close( $proc );
		}
		self::assertCount( (int) $applied, $this->evidence() );
		$status = $this->source_status();
		self::assertSame( 1250, $status['paid_cents'] );
		self::assertCount( 1, $status['payments'] );
		self::assertSame( $status['payments'][0]['event_id'], $this->payload()['event_id'] );
	}

	public function test_failed_audit_rolls_back_sale_and_queue_before_staff_retry(): void {
		global $wpdb;
		$trigger = 'onz_payments_fixture_' . bin2hex( random_bytes( 6 ) );
		$wpdb->query( $wpdb->prepare( "CREATE TRIGGER %i BEFORE INSERT ON %i FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture write failure'",
			$trigger, $wpdb->prefix . 'onz_payments_evidence' ) );
		try {
			self::assertFalse( $this->submit() );
			self::assertSame( 'wait', $this->source_status()['checkout_action'] );
			self::assertSame( array(), $this->source_status()['payments'] );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER %i', $trigger ) );
		}
		self::assertTrue( $this->submit() );
		self::assertSame( 1250, $this->payload()['amount_cents'] );
	}

	private function screen(): string {
		$before = $_GET;
		$_GET = array( 'attempt' => $this->form['attempt_id'] );
		ob_start();
		try {
			PaymentCases::render();
			return ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $before;
		}
	}

	public function test_admin_form_escapes_case_and_never_offers_a_resolved_order_again(): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'reference' => 'Trip <b>' ), array( 'attempt_id' => $this->form['attempt_id'] ) );
		wp_set_current_user( 0 );
		self::assertSame( '', $this->screen() );
		wp_set_current_user( $this->admin );
		$html = $this->screen();
		foreach ( array( 'Trip &lt;b&gt;', $this->form['merchant_order'], $this->form['_wpnonce'], 'admin-post.php' ) as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}
		foreach ( array( 'payer@example.test', 'private draft', 'synthetic1234567' ) as $private ) {
			self::assertStringNotContainsString( $private, $html );
		}
		self::assertSame( array(), $this->evidence() );
		self::assertTrue( $this->submit() );
		$html = $this->screen();
		self::assertStringNotContainsString( '<form', $html );
		self::assertStringContainsString( 'CASE-21', $html );
	}

	public function test_post_handler_keeps_revoked_grant_closed_and_records_whole_order_attestation(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i g JOIN %i a USING (request_id) SET g.revoked_at = UTC_TIMESTAMP() WHERE a.attempt_id = %s',
			$wpdb->prefix . 'onz_payments_access_grants', $wpdb->prefix . 'onz_payments_attempts', $this->form['attempt_id'] ) );
		// The integration bootstrap loads the plugin after WordPress has already fired plugins_loaded.
		self::assertNotFalse( has_action( 'plugins_loaded', array( PaymentCases::class, 'hooks' ) ) );
		PaymentCases::hooks();
		$filters = $GLOBALS['wp_current_filter'];
		$before = $_POST;
		$method = $_SERVER['REQUEST_METHOD'] ?? null;
		$_POST = array( 'decision' => 'final_unpaid', 'closed' => '1', 'authorisationcode' => '', 'response' => '9915' ) + $this->form;
		$die = static fn() => static function ( $message, $title, $args ) {
			throw new RuntimeException( 'denied', $args['response'] );
		};
		$redirect = static function ( $location ) {
			throw new RuntimeException( $location, 302 );
		};
		add_filter( 'wp_die_handler', $die );
		add_filter( 'wp_redirect', $redirect );
		try {
			foreach ( array( 'GET' => 403, 'POST' => 302 ) as $verb => $expected ) {
				$_SERVER['REQUEST_METHOD'] = $verb;
				try {
					do_action( 'admin_post_onz_payments_reconcile' );
					self::fail( 'Expected denial or redirect.' );
				} catch ( RuntimeException $result ) {
					self::assertSame( $expected, $result->getCode() );
					if ( 'GET' === $verb ) {
						self::assertSame( array(), $this->evidence() );
					} else {
						self::assertStringContainsString( $this->form['attempt_id'], $result->getMessage() );
					}
				}
			}
		} finally {
			$_POST = $before;
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
			remove_filter( 'wp_die_handler', $die );
			remove_filter( 'wp_redirect', $redirect );
			$GLOBALS['wp_current_filter'] = $filters;
		}
		$status = $this->source_status();
		self::assertFalse( $status['has_unresolved_attempt'] );
		self::assertSame( 'closed', $status['checkout_action'] );
		self::assertTrue( json_decode( $this->evidence()[0]['details'], true )['closed'] ?? false );
	}

	public function test_callback_first_blocks_stale_portal_even_when_distinct_codes_are_qualified(): void {
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['sale_identity'] = 'order_authorisation';
		self::assertSame( 200, verification_post( $this->signed_sale() )->get_status() );
		$status = $this->source_status();
		self::assertFalse( $this->submit( array( 'authorisationcode' => 'B00002' ) ) );
		self::assertSame( array(), $this->evidence() );
		self::assertSame( $status, $this->source_status() );
		self::assertSame( $status['payments'][0]['event_id'], $this->payload()['event_id'] );
	}

	public function test_portal_sale_without_code_uses_qualified_order_identity_across_replay(): void {
		self::assertTrue( $this->submit( array( 'authorisationcode' => '' ) ) );
		self::assertSame( 200, verification_post( $this->signed_sale() )->get_status() );
		$status = $this->source_status();
		self::assertSame( 'show_receipt', $status['checkout_action'] );
		self::assertCount( 1, $status['payments'] );
		self::assertNull( $status['payments'][0]['authorization_code'] );
		self::assertNull( $this->payload()['authorization_code'] );
		self::assertSame( 'single_sale_per_order', json_decode( $this->evidence()[0]['details'], true )['sale_identity'] ?? null );
	}
}
