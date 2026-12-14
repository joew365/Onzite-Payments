<?php
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Providers\Redsys\Checkout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/checkout-fixture.php';
require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class CheckoutAttemptTest extends TestCase {
	private array $terms;
	private array $query;
	private array $jar;
	private string $url;

	protected function setUp(): void {
		checkout_fixture();
		$this->url = registration_config()['checkout_url'];
		$this->terms = registration_terms();
		$this->terms['locale'] = 'sv';
		$receipt = registration_post( $this->terms );
		self::assertSame( 201, $receipt->get_status() );
		$this->query = array( 'r' => $receipt->get_data()['request_id'] );
		$this->jar = $this->exchange();
	}

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function exchange(): array {
		$cookie = Page::resolve( 'GET', true, array( 'token' => $this->terms['access']['token'] ), array(), $this->url )['cookie'];
		return array( $cookie['name'] => $cookie['value'] );
	}

	private function form_html( array $jar ): string {
		$view = Page::resolve( 'GET', true, $this->query, $jar, $this->url )['view'];
		return Page::render( $view, registration_config()['checkout_merchant'] );
	}

	private function form( array $jar ): array {
		$html = $this->form_html( $jar );
		self::assertStringContainsString( 'method="post"', $html );
		$form = array( 'email' => 'fixture@example.test', 'comment' => "Two lines\n& a note", 'ack' => '1' );
		preg_match_all( '/type="hidden" name="([^"]+)" value="([^"]+)"/', $html, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$form[ $match[1] ] = html_entity_decode( $match[2] );
		}
		return $form;
	}

	private function post( array $form, ?array $jar = null ): array {
		return Page::resolve( 'POST', true, $this->query, $jar ?? $this->jar, $this->url, $form );
	}

	private function attempts(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_attempts', $this->query['r'] ), ARRAY_A );
	}

	public function test_sale_is_frozen_before_one_same_tab_handoff(): void {
		// WordPress percent-encodes query brackets when rendering a URL.
		$GLOBALS['registration_config']['checkout_merchant']['policy_url'] = 'https://example.test/policy?lang[]=sv&revision=2#refunds';
		$page = new WP_HTML_Tag_Processor( $this->form_html( $this->jar ) );
		self::assertTrue( $page->next_tag( 'a' ) );
		$visible_policy = $page->get_attribute( 'href' );
		self::assertSame( 'https://example.test/policy?lang%5B%5D=sv&revision=2#refunds', $visible_policy );
		self::assertTrue( $page->next_tag( array( 'class_name' => 'onz-payments-pay' ) ) );
		self::assertNull( $page->get_attribute( 'disabled' ) );
		$form = $this->form( $this->jar );
		$result = $this->post( $form + array( 'total_cents' => '1', 'terminal' => '2' ) );
		self::assertArrayHasKey( 'handoff', $result );
		$handoff = $result['handoff'];
		self::assertSame( 'https://sis-t.redsys.es:25443/sis/realizarPago', $handoff['url'] );
		$fields = $handoff['fields'];
		self::assertSame( 'HMAC_SHA512_V2', $fields['Ds_SignatureVersion'] );
		$json = base64_decode( strtr( $fields['Ds_MerchantParameters'], '-_', '+/' ), true );
		$params = json_decode( $json, true );
		$rows = $this->attempts();
		self::assertCount( 1, $rows );
		$row = $rows[0];
		self::assertSame( $visible_policy, json_decode( $row['acknowledgement'], true, 512, JSON_THROW_ON_ERROR )['policy_url'] );
		self::assertMatchesRegularExpression( '/^7720[0-9]{8}$/', $row['merchant_order'] );
		self::assertSame( $row['merchant_order'], $params['DS_MERCHANT_ORDER'] );
		self::assertSame( '1250', $params['DS_MERCHANT_AMOUNT'] );
		self::assertSame( '978', $params['DS_MERCHANT_CURRENCY'] );
		self::assertSame( '0', $params['DS_MERCHANT_TRANSACTIONTYPE'] );
		self::assertSame( '1', $params['DS_MERCHANT_TERMINAL'] );
		self::assertSame( '999000123', $params['DS_MERCHANT_MERCHANTCODE'] );
		self::assertSame( 8, (int) $params['DS_MERCHANT_CONSUMERLANGUAGE'] );
		self::assertSame( $params['DS_MERCHANT_URLOK'], $params['DS_MERCHANT_URLKO'] );
		self::assertStringContainsString( 'onzite-payments/v1/', $params['DS_MERCHANT_MERCHANTURL'] );
		self::assertSame( $form['email'], $row['email'] );
		self::assertSame( $form['comment'], $row['customer_comment'] );
		self::assertSame( 'fixture-v1', $row['key_id'] );
		foreach ( array( $form['email'], 'Two lines', $this->terms['access']['token'], 'synthetic1234567' ) as $private ) {
			self::assertStringNotContainsString( $private, $json );
		}
		self::assertSame( 'pending', $this->post( $form )['view']['access_status'] );
		self::assertSame( 'pending', Page::resolve( 'GET', true, $this->query, $this->exchange(), $this->url )['view']['access_status'] );
		$request = new WP_REST_Request( 'GET', '/onzite-payments/v1/requests/by-key/' . $this->terms['source_request_id'] );
		$request->set_body( '' );
		$response = rest_do_request( $request );
		self::assertSame( 200, $response->get_status() );
		$status = $response->get_data();
		self::assertTrue( $status['has_unresolved_attempt'] );
		self::assertSame( 'wait', $status['checkout_action'] );
		$revoke = new WP_REST_Request( 'POST', $request->get_route() . '/revoke' );
		$revoke->set_header( 'Content-Type', 'application/json' );
		$revoke->set_body( '{}' );
		$closed = rest_do_request( $revoke )->get_data();
		self::assertSame( 'revoked', $closed['access_status'] );
		self::assertTrue( $closed['has_unresolved_attempt'] );
		self::assertSame( 'wait', $closed['checkout_action'] );
		self::assertCount( 1, $this->attempts() );
	}

	public static function unusable_policies(): array {
		return array(
			'missing' => array( null ), 'empty' => array( '' ), 'http' => array( 'http://example.test/policy' ),
			'relative' => array( '/policy' ), 'scheme-relative' => array( '//example.test/policy' ),
			'missing host' => array( 'https:///policy' ), 'invalid host' => array( 'https://bad host/policy' ),
			'non-string' => array( array( 'https://example.test/policy' ) ),
		);
	}

	#[DataProvider( 'unusable_policies' )]
	public function test_unusable_policy_blocks_displayed_and_previously_issued_forms( $invalid ): void {
		$previous = $this->form( $this->jar );
		$merchant = &$GLOBALS['registration_config']['checkout_merchant'];
		unset( $merchant['policy_url'] );
		if ( null !== $invalid ) {
			$merchant['policy_url'] = $invalid;
		}
		$stale = $this->post( $previous );
		self::assertArrayNotHasKey( 'handoff', $stale );
		self::assertCount( 0, $this->attempts() );

		// Submit the current disabled form directly, bypassing browser controls.
		$result = $this->post( $this->form( $this->jar ) );
		self::assertArrayNotHasKey( 'handoff', $result );
		self::assertCount( 0, $this->attempts() );
		$html = $this->form_html( $this->jar );
		self::assertStringNotContainsString( '>Avboknings- och återbetalningsvillkor</a>', $html );
		$page = new WP_HTML_Tag_Processor( $html );
		self::assertTrue( $page->next_tag( array( 'class_name' => 'onz-payments-pay' ) ) );
		self::assertNotNull( $page->get_attribute( 'disabled' ) );
	}

	public function test_only_current_grant_session_terms_and_generation_can_claim(): void {
		global $wpdb;
		$form = $this->form( $this->jar );
		foreach ( array( array( 'ack' => '' ), array( 'email' => 'invalid' ), array( 'comment' => str_repeat( 'x', 501 ) ) ) as $invalid ) {
			self::assertSame( 422, $this->post( $invalid + $form )['status'] );
		}
		self::assertSame( 403, $this->post( array( 'submission' => '' ) + $form )['status'] );
		self::assertSame( array( 'status' => 302, 'location' => $this->url ),
			Page::resolve( 'POST', true, $this->query + array( 'rt' => 'unsupported' ), $this->jar, $this->url, $form ) );
		self::assertArrayNotHasKey( 'handoff', $this->post( $form, $this->exchange() ) );
		self::assertArrayNotHasKey( 'handoff', $this->post( $form, array() ) );
		$clock = fn() => strtotime( $this->terms['expires_at'] );
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			self::assertArrayNotHasKey( 'handoff', $this->post( $form ) );
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
		$GLOBALS['registration_config']['checkout_merchant']['policy_url'] = 'https://example.test/new-policy';
		self::assertArrayNotHasKey( 'handoff', $this->post( $form ) );
		$form = $this->form( $this->jar );
		$wpdb->update( $wpdb->prefix . 'onz_payments_requests', array( 'submission_generation' => 2 ), array( 'request_id' => $this->query['r'] ) );
		self::assertArrayNotHasKey( 'handoff', $this->post( $form ) );
		$form = $this->form( $this->jar );
		$wpdb->update( $wpdb->prefix . 'onz_payments_access_grants', array( 'revoked_at' => current_time( 'mysql', true ) ), array( 'request_id' => $this->query['r'] ) );
		self::assertArrayNotHasKey( 'handoff', $this->post( $form ) );
		self::assertCount( 0, $this->attempts() );
	}

	public static function competing_sessions(): array {
		return array( 'same browser' => array( false ), 'forwarded invoice' => array( true ) );
	}

	public function test_unused_key_from_the_same_payer_and_generation_remains_stale_after_pay(): void {
		$unused = $this->form( $this->jar );
		$GLOBALS['registration_config']['checkout_merchant']['policy_version'] = 'updated';
		$spent = $this->form( $this->jar );
		self::assertArrayHasKey( 'handoff', $this->post( $spent ) );
		self::assertSame( 403, $this->post( $unused )['status'] );
		self::assertSame( 'pending', $this->post( $spent )['view']['access_status'] );
		self::assertCount( 1, $this->attempts() );
	}

	public function test_spent_key_is_scoped_to_one_request_in_a_shared_wordpress_session(): void {
		$user = get_current_user_id();
		$forms = array();
		try {
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in' );
			for ( $i = 0; $i < 2; ++$i ) {
				$terms = registration_terms();
				$terms['access'] = array( 'type' => 'wp_user', 'user_id' => $user );
				$this->query['r'] = onz_payments_v1_register_request( 'local', $terms )['request_id'];
				$forms[ $i ] = $this->form( array() );
				self::assertArrayHasKey( 'handoff', $this->post( $forms[ $i ], array() ) );
			}
			self::assertSame( 403, $this->post( $forms[0], array() )['status'] );
			self::assertSame( 'pending', $this->post( $forms[1], array() )['view']['access_status'] );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	#[DataProvider( 'competing_sessions' )]
	public function test_competing_payers_receive_only_one_handoff_across_connections( bool $other_payer ): void {
		$second = $other_payer ? $this->exchange() : $this->jar;
		$outcomes = $this->race( array( array( $this->jar, $this->form( $this->jar ) ), array( $second, $this->form( $second ) ) ) );
		self::assertSame( array( 'handoff', 'pending' ), $outcomes );
		self::assertCount( 1, $this->attempts() );
	}

	public function test_competing_retry_and_abort_consume_only_one_closed_generation(): void {
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence']['9915'] = 'fixture-proof';
		$original = $this->form( $this->jar );
		self::assertArrayHasKey( 'handoff', $this->post( $original ) );
		$signal = array( 'Ds_Order' => $this->attempts()[0]['merchant_order'], 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '9915' );
		self::assertSame( 200, verification_post( verification_fields( $signal ) )->get_status() );
		$view = Page::resolve( 'GET', true, $this->query, $this->jar, $this->url )['view'];
		$decision = array( 'decision_key' => $view['decision_key'] );
		$result = $this->race( array( array( $this->jar, $decision + array( 'action' => 'retry' ) ),
			array( $this->jar, $decision + array( 'action' => 'abort' ) ) ) );
		self::assertContains( $result, array( array( 'aborted', 'error' ), array( 'active', 'error' ) ) );
		self::assertSame( array( 'status' => 200, 'view' => array( 'access_status' => 'unpaid', 'locale' => 'sv', 'environment' => 'sandbox' ) ), $this->post( $original ) );
		self::assertCount( 1, $this->attempts() );
	}

	public function test_concurrent_distinct_invoices_each_get_one_successive_order(): void {
		global $wpdb;
		$first = array( $this->jar, $this->form( $this->jar ), $this->query );
		$this->terms = registration_terms();
		$this->query = array( 'r' => registration_post( $this->terms )->get_data()['request_id'] );
		$jar = $this->exchange();
		self::assertSame( array( 'handoff', 'handoff' ), $this->race( array( $first, array( $jar, $this->form( $jar ) ) ) ) );
		$orders = $wpdb->get_col( $wpdb->prepare(
			'SELECT merchant_order FROM %i WHERE request_id IN (%s, %s) ORDER BY order_sequence',
			$wpdb->prefix . 'onz_payments_attempts', $first[2]['r'], $this->query['r']
		) );
		self::assertCount( 2, $orders );
		self::assertSame( (int) $orders[0] + 1, (int) $orders[1] );
		self::assertSame( (int) substr( $orders[1], 4 ) + 1, (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT next_suffix FROM %i WHERE environment = 'sandbox'", $wpdb->prefix . 'onz_payments_order_series'
		) ) );
	}

	private function race( array $submissions ): array {
		$workers = array();
		try {
			foreach ( $submissions as $submission ) {
				list( $jar, $form ) = $submission;
				$process = proc_open( array( PHP_BINARY, dirname( __DIR__ ) . '/checkout-worker.php' ),
					array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
				self::assertIsResource( $process );
				$workers[] = array( $process, $pipes );
				fwrite( $pipes[0], wp_json_encode( array( 'query' => $submission[2] ?? $this->query, 'jar' => $jar, 'form' => $form ) ) . "\n" );
			}
			$connections = array();
			foreach ( $workers as list( , $pipes ) ) {
				$connections[] = (int) fgets( $pipes[1] );
			}
			self::assertGreaterThan( 0, min( $connections ) );
			self::assertNotSame( $connections[0], $connections[1] );
			foreach ( $workers as list( , $pipes ) ) {
				fwrite( $pipes[0], "\n" );
			}
			$outcomes = array();
			foreach ( $workers as list( , $pipes ) ) {
				$outcomes[] = trim( fgets( $pipes[1] ) );
			}
			sort( $outcomes );
			return $outcomes;
		} finally {
			foreach ( $workers as list( $process, $pipes ) ) {
				foreach ( $pipes as $pipe ) {
					fclose( $pipe );
				}
				proc_close( $process );
			}
		}
	}

	public function test_wordpress_user_needs_the_original_authenticated_session(): void {
		$user = get_current_user_id();
		$terms = registration_terms();
		$terms['access'] = array( 'type' => 'wp_user', 'user_id' => $user );
		$this->query['r'] = onz_payments_v1_register_request( 'local', $terms )['request_id'];
		$cookie = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in' );
		try {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
			$form = $this->form( array() );
			wp_set_current_user( registration_user( 'task4-other-payer' ) );
			self::assertSame( 403, $this->post( $form, array() )['status'] );
			wp_set_current_user( $user );
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in' );
			self::assertSame( 403, $this->post( $form, array() )['status'] );
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
			self::assertSame( 403, $this->post( $form, array() )['status'] );
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
			self::assertArrayHasKey( 'handoff', $this->post( $form, array() ) );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	public function test_unusable_terminal_or_signing_destination_rolls_back_the_claim(): void {
		$form = $this->form( $this->jar );
		$config = &$GLOBALS['registration_config'];
		$config['environments']['sandbox']['redsys']['signature_version'] = 'unsupported';
		self::assertSame( 503, $this->post( $form )['status'] );
		$config['environments']['sandbox']['redsys']['signature_version'] = 'HMAC_SHA512_V2';
		$config['environments']['sandbox']['merchant_limit'] = 1249;
		self::assertSame( 503, $this->post( $form )['status'] );
		$config['environments']['sandbox']['merchant_limit'] = 1250;
		$config['checkout_url'] = $this->url . str_repeat( 'x', 251 );
		self::assertSame( 503, $this->post( $form )['status'] );
		self::assertCount( 0, $this->attempts() );
		$config['checkout_url'] = $this->url;
		self::assertArrayHasKey( 'handoff', $this->post( $form ) );
	}

	public function test_secondary_ip_start_limit_is_shared_across_grants_and_replay_stays_pending(): void {
		global $wpdb;
		$config = &$GLOBALS['registration_config'];
		$config['checkout_limits'] = array( 'ip' => 1 );
		$old_ip = $_SERVER['REMOTE_ADDR'];
		// Isolate each test run inside the reserved documentation IPv6 range.
		$_SERVER['REMOTE_ADDR'] = '2001:db8::' . bin2hex( random_bytes( 2 ) ) . ':' . bin2hex( random_bytes( 2 ) );
		try {
			$form = $this->form( $this->jar );
			self::assertArrayHasKey( 'handoff', $this->post( $form ) );
			self::assertSame( 'pending', $this->post( $form )['view']['access_status'] );
			$this->terms = registration_terms();
			$this->query['r'] = registration_post( $this->terms )->get_data()['request_id'];
			$this->jar = $this->exchange();
			$sql = $wpdb->prepare( "SELECT next_suffix FROM %i WHERE environment = 'sandbox'", $wpdb->prefix . 'onz_payments_order_series' );
			$before = $wpdb->get_var( $sql );
			self::assertNotNull( $before );
			self::assertSame( 429, $this->post( $this->form( $this->jar ) )['status'] );
			self::assertCount( 0, $this->attempts() );
			self::assertSame( $before, $wpdb->get_var( $sql ) );
		} finally {
			$_SERVER['REMOTE_ADDR'] = $old_ip;
		}
	}

	public function test_v2_signature_matches_independent_synthetic_vector(): void {
		$params = array(
			'DS_MERCHANT_AMOUNT' => '1250', 'DS_MERCHANT_ORDER' => '772000000042', 'DS_MERCHANT_CURRENCY' => '978',
		);
		// Known answer computed independently using Node crypto with this disposable key.
		$fields = Checkout::signed_fields( $params, 'fixture-key-0001' );
		self::assertSame( '53a1GpTmdEvhQ_p1PtwJEIBwA2JwJw8a4TG4ZaZ5r4Ncq8xQ_Cy_UPJKlxTOKLdAY8GofRm_8zCFJZKbQ-pbvQ', $fields['Ds_Signature'] );
	}
}
