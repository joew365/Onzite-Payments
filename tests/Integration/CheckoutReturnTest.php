<?php
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class CheckoutReturnTest extends TestCase {
	private string $url;
	private array $terms;
	private array $query;
	private array $payer;
	private array $form;
	private array $params;

	protected function setUp(): void {
		verification_fixture();
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] = array( '9915' => 'synthetic-terminal-test' );
		$this->url = registration_config()['checkout_url'];
		$this->terms = registration_terms();
		$this->query = array( 'r' => registration_post( $this->terms )->get_data()['request_id'] );
		$this->payer = $this->invoice_session();
		$this->form = array( 'submission' => $this->view( $this->payer )['submission'], 'ack' => '1',
			'email' => 'return@example.test', 'comment' => 'private & personal' );
		$fields = $this->post( $this->form )['handoff']['fields'];
		$this->params = json_decode( base64_decode( strtr( $fields['Ds_MerchantParameters'], '-_', '+/' ) ), true, 512, JSON_THROW_ON_ERROR );
	}

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function invoice_session(): array {
		$cookie = Page::resolve( 'GET', true, array( 'token' => $this->terms['access']['token'] ), array(), $this->url )['cookie'];
		return array( $cookie['name'] => $cookie['value'] );
	}

	private function view( array $cookies ): array {
		return Page::resolve( 'GET', true, $this->query, $cookies, $this->url )['view'];
	}

	private function post( array $form, ?array $cookies = null ): array {
		return Page::resolve( 'POST', true, $this->query, $cookies ?? $this->payer, $this->url, $form );
	}

	private function claim_state(): array {
		global $wpdb;
		$request = $this->query['r'];
		return array(
			$wpdb->get_var( $wpdb->prepare( 'SELECT submission_generation FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_requests', $request ) ),
			$wpdb->get_results( $wpdb->prepare( 'SELECT attempt_id, merchant_order, state FROM %i WHERE request_id = %s ORDER BY generation',
				$wpdb->prefix . 'onz_payments_attempts', $request ), ARRAY_A ),
			$wpdb->get_var( $wpdb->prepare( 'SELECT SUM(starts) FROM %i WHERE bucket = %s', $wpdb->prefix . 'onz_payments_start_limits',
				hash_hmac( 'sha256', 'request:' . $request, wp_salt( 'auth' ) ) ) ),
		);
	}

	private function assert_spent_replay( array $expected ): void {
		$before = $this->claim_state();
		$response = $this->post( $this->form );
		self::assertStringContainsString( 'SANDBOX', Page::render( $response['view'] ) );
		self::assertSame( array( 'status' => 200, 'view' => $expected ), $response );
		self::assertSame( $before, $this->claim_state() );
	}

	private function notify( string $response ): void {
		$params = array( 'Ds_Order' => $this->params['DS_MERCHANT_ORDER'], 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => $response );
		self::assertSame( 200, verification_post( verification_fields( $params ) )->get_status() );
	}

	private function close_attempt(): array {
		$this->notify( '9915' );
		$view = $this->view( $this->payer );
		self::assertSame( 'retry_or_abort', $view['access_status'] );
		$html = Page::render( $view );
		self::assertStringContainsString( 'value="retry">Try again', $html );
		self::assertStringContainsString( 'value="abort">Abort', $html );
		self::assertStringNotContainsString( 'name="submission"', $html );
		return array( 'decision_key' => $view['decision_key'] );
	}

	public function test_retry_keeps_request_start_limit_across_payer_sessions(): void {
		$this->close_attempt();
		$GLOBALS['registration_config']['checkout_limits']['request'] = 1;
		$new = $this->invoice_session();
		$decision = $this->view( $new );
		$fresh = $this->post( array( 'action' => 'retry', 'decision_key' => $decision['decision_key'] ), $new )['view'];
		$limited = $this->post( array( 'submission' => $fresh['submission'] ) + $this->form, $new );
		self::assertSame( 429, $limited['status'] );
		self::assertStringContainsString( 'SANDBOX', Page::render( $limited['view'] ) );
	}

	public function test_return_exchanges_for_scoped_read_only_status(): void {
		unset( $GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] );
		$return = $this->params['DS_MERCHANT_URLOK'];
		self::assertSame( $return, $this->params['DS_MERCHANT_URLKO'] );
		self::assertStringStartsWith( $this->url . '?rt=', $return );
		self::assertLessThanOrEqual( 250, strlen( $return ) );
		parse_str( wp_parse_url( $return, PHP_URL_QUERY ), $query );
		$exchange = Page::resolve( 'GET', true, $query + array( 'Ds_Response' => '0000', 'r' => wp_generate_uuid4() ), array(), $this->url );
		self::assertSame( add_query_arg( $this->query, $this->url ), $exchange['location'] );
		$cookie = $exchange['cookie'];
		$status = array( $cookie['name'] => $cookie['value'] );
		self::assertTrue( $cookie['options']['secure'] && $cookie['options']['httponly'] );
		self::assertSame( 'Lax', $cookie['options']['samesite'] );
		self::assertSame( array(), $this->view( array( $cookie['name'] => $query['rt'] ) ) );
		$other = registration_post( registration_terms() )->get_data()['request_id'];
		self::assertSame( array(), Page::resolve( 'GET', true, array( 'r' => $other ), array(
			str_replace( $this->query['r'], $other, $cookie['name'] ) => $cookie['value'],
		), $this->url )['view'] );
		self::assertNotSame( array_key_first( $this->payer ), $cookie['name'] );
		self::assertEquals( array( 'access_status' => 'pending', 'locale' => 'en', 'environment' => 'sandbox' ), $this->view( $status ) );
		self::assertSame( 403, $this->post( $this->form, $status )['status'] );
		foreach ( array( '0101', '9915', '9142' ) as $code ) {
			$this->notify( $code );
			self::assertSame( 'pending', $this->view( $this->payer )['access_status'] );
		}
		$this->notify( '0000' );
		self::assertSame( 'receipt', $this->view( $this->payer + $status )['access_status'] );
		self::assertEquals( array( 'access_status' => 'paid', 'locale' => 'en', 'environment' => 'sandbox' ), $this->view( $status ) );
		self::assertSame( array(), $this->view( array() ) );
		$bad = array( 'rt' => $query['rt'] . 'x' );
		self::assertSame( $this->url, Page::resolve( 'GET', true, $bad, array(), $this->url )['location'] );
		$clock = fn() => time() + DAY_IN_SECONDS;
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			self::assertSame( $this->url, Page::resolve( 'GET', true, $query, array(), $this->url )['location'] );
			self::assertSame( array(), $this->view( $status ) );
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
	}

	public function test_only_fresh_pay_can_replace_closed_order(): void {
		$decision = $this->close_attempt();
		$other = $this->invoice_session();
		self::assertSame( 403, $this->post( $decision + array( 'action' => 'retry' ), $other )['status'] );
		self::assertArrayNotHasKey( 'handoff', $this->post( $this->form ) );
		$retry = $this->post( $decision + array( 'action' => 'retry' ) )['view'];
		self::assertSame( $this->form['email'], $retry['email'] );
		self::assertSame( $this->form['comment'], $retry['comment'] );
		self::assertTrue( $retry['acknowledged'] );
		self::assertStringContainsString( 'private &amp; personal', Page::render( $retry ) );
		self::assertNotSame( $this->form['submission'], $retry['submission'] );
		self::assertTrue( hash_equals( $retry['submission'], $this->view( $this->payer )['submission'] ), 'Retry must issue the same form key as a fresh read of its committed generation.' );
		self::assertArrayNotHasKey( 'email', $this->view( $other ) );
		$this->assert_spent_replay( array( 'access_status' => 'unpaid', 'locale' => 'en', 'environment' => 'sandbox' ) );
		self::assertSame( 403, $this->post( $this->form, $other )['status'] );
		self::assertSame( 403, $this->post( $decision + array( 'action' => 'abort' ) )['status'] );
		self::assertArrayHasKey( 'handoff', $this->post( array( 'submission' => $retry['submission'] ) + $this->form ) );
		$this->assert_spent_replay( array( 'access_status' => 'pending', 'locale' => 'en', 'environment' => 'sandbox' ) );
	}

	public function test_abort_discards_draft_and_late_sale_blocks_a_fresh_form(): void {
		$decision = $this->close_attempt();
		$aborted = $this->post( $decision + array( 'action' => 'abort' ) )['view'];
		self::assertSame( 'aborted', $aborted['access_status'] );
		self::assertStringContainsString( 'SANDBOX', Page::render( $aborted ) );
		$next = $this->view( $this->invoice_session() );
		self::assertArrayNotHasKey( 'email', $next );
		self::assertNotSame( $this->form['submission'], $next['submission'] );
		$fresh = $this->view( $this->payer );
		$this->assert_spent_replay( array( 'access_status' => 'unpaid', 'locale' => 'en', 'environment' => 'sandbox' ) );
		$GLOBALS['registration_config']['checkout_merchant']['policy_version'] = 'updated';
		$unspent = array( 'submission' => $fresh['submission'] ) + $this->form;
		self::assertSame( 403, $this->post( $unspent )['status'] );
		$this->notify( '0000' );
		$receipt = $this->view( $this->payer );
		self::assertSame( 'receipt', $receipt['access_status'] );
		self::assertSame( $this->params['DS_MERCHANT_ORDER'], $receipt['receipts'][0]['merchant_order'] );
		$this->assert_spent_replay( $receipt );
		self::assertSame( 403, $this->post( $this->form, $this->invoice_session() )['status'] );
		self::assertSame( 403, $this->post( array( 'submission' => str_repeat( 'a', 64 ) ) )['status'] );
		self::assertSame( 403, $this->post( $unspent )['status'] );
	}

	public function test_committed_spend_remains_recognizable_after_nonce_key_rotation(): void {
		$decision = $this->close_attempt();
		$this->post( $decision + array( 'action' => 'abort' ) );
		$rotate = static fn( $salt, $scheme ) => 'nonce' === $scheme ? 'fixture-rotated-nonce-salt' : $salt;
		add_filter( 'salt', $rotate, 10, 2 );
		try {
			$this->assert_spent_replay( array( 'access_status' => 'unpaid', 'locale' => 'en', 'environment' => 'sandbox' ) );
		} finally {
			remove_filter( 'salt', $rotate );
		}
	}

	public function test_pre_upgrade_attempt_uses_its_committed_terms_and_rechecks_grant(): void {
		global $wpdb;
		$request = array( 'request_id' => $this->query['r'] );
		// Construct an actual v5 submission without a mode revision or modern checkout evidence.
		$row = $wpdb->get_row( Onzite\Payments\Checkout\Access::grant_sql( $request['request_id'] ), ARRAY_A );
		$payer = $wpdb->get_var( $wpdb->prepare( 'SELECT payer_digest FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $request['request_id'] ) );
		$ack = array( 'text' => 'Legacy terms', 'policy_url' => 'https://example.test/terms', 'privacy_url' => '', 'policy_version' => '1' );
		$terms = array( get_current_blog_id(), $row['request_id'], $row['environment'], $row['type'], $row['user_id'],
			$row['reference'], $row['description'], $row['total_cents'], $row['currency'], $row['expires_at'],
			(string) $row['submission_generation'], 'en', $ack, $payer );
		$this->form['submission'] = hash_hmac( 'sha256', wp_json_encode( $terms ), wp_salt( 'nonce' ) );
		self::assertSame( 1, $wpdb->update( $wpdb->prefix . 'onz_payments_attempts',
			array( 'submission_digest' => null, 'acknowledgement' => wp_json_encode( $ack ) ), $request ) );
		$GLOBALS['registration_config']['checkout_merchant']['policy_version'] = 'updated';
		$decision = $this->close_attempt();
		self::assertSame( 'aborted', $this->post( $decision + array( 'action' => 'abort' ) )['view']['access_status'] );
		$this->assert_spent_replay( array( 'access_status' => 'unpaid', 'locale' => 'en', 'environment' => 'sandbox' ) );
		self::assertSame( 403, $this->post( $this->form, $this->invoice_session() )['status'] );
		$wpdb->update( $wpdb->prefix . 'onz_payments_access_grants', array( 'revoked_at' => current_time( 'mysql', true ) ), $request );
		self::assertSame( 403, $this->post( $this->form )['status'] );
	}

	public function test_later_terminal_settings_cannot_qualify_an_earlier_order(): void {
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence']['9142'] = 'different-configuration';
		$this->notify( '9142' );
		self::assertSame( 'pending', $this->view( $this->payer )['access_status'] );
	}

	public function test_old_and_replacement_order_can_each_report_real_money(): void {
		$decision = $this->close_attempt();
		$retry = $this->post( $decision + array( 'action' => 'retry' ) )['view'];
		$fields = $this->post( array( 'submission' => $retry['submission'] ) + $this->form )['handoff']['fields'];
		$replacement = json_decode( base64_decode( strtr( $fields['Ds_MerchantParameters'], '-_', '+/' ) ), true );
		self::assertNotSame( $this->params['DS_MERCHANT_ORDER'], $replacement['DS_MERCHANT_ORDER'] );
		$this->notify( '0000' );
		$this->notify( '0000' );
		$receipt = $this->view( $this->payer );
		self::assertCount( 1, $receipt['receipts'] );
		self::assertSame( $this->params['DS_MERCHANT_ORDER'], $receipt['receipts'][0]['merchant_order'] );
		$this->params = $replacement;
		$this->notify( '0000' );
		self::assertSame( 'support', $this->view( $this->payer )['access_status'] );
		self::assertArrayNotHasKey( 'handoff', $this->post( $this->form ) );
	}

	public function test_expired_draft_is_not_restored(): void {
		global $wpdb;
		$decision = $this->close_attempt();
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ),
			array( 'request_id' => $this->query['r'] ) );
		$retry = $this->post( $decision + array( 'action' => 'retry' ) )['view'];
		self::assertArrayNotHasKey( 'email', $retry );
		self::assertArrayNotHasKey( 'acknowledged', $retry );
	}

	public function test_only_current_policy_may_be_acknowledged_on_retry(): void {
		$this->close_attempt();
		$GLOBALS['registration_config']['checkout_merchant']['policy_version'] = 'updated';
		$decision = $this->view( $this->payer );
		$retry = $this->post( array( 'action' => 'retry', 'decision_key' => $decision['decision_key'] ) )['view'];
		self::assertFalse( $retry['acknowledged'] );
		self::assertSame( $this->form['email'], $retry['email'] );
		self::assertStringNotContainsString( 'checked="checked"', Page::render( $retry ) );
		self::assertSame( 422, $this->post( array( 'submission' => $retry['submission'], 'ack' => '' ) + $this->form )['status'] );
	}

	public function test_return_for_wordpress_user_requires_matching_login_for_actions(): void {
		$user = get_current_user_id();
		$terms = registration_terms();
		$terms['access'] = array( 'type' => 'wp_user', 'user_id' => $user );
		$this->query = array( 'r' => onz_payments_v1_register_request( 'local', $terms )['request_id'] );
		try {
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in' );
			$fields = $this->post( array( 'submission' => $this->view( array() )['submission'] ) + $this->form, array() )['handoff']['fields'];
			$this->params = json_decode( base64_decode( strtr( $fields['Ds_MerchantParameters'], '-_', '+/' ) ), true );
			$this->notify( '9915' );
			parse_str( wp_parse_url( $this->params['DS_MERCHANT_URLKO'], PHP_URL_QUERY ), $query );
			$cookie = Page::resolve( 'GET', true, $query, array(), $this->url )['cookie'];
			$status = array( $cookie['name'] => $cookie['value'] );
			wp_set_current_user( registration_user( 'task6-wrong-account' ) );
			self::assertEquals( array( 'access_status' => 'unpaid', 'locale' => 'en', 'environment' => 'sandbox' ), $this->view( $status ) );
			self::assertSame( 403, $this->post( array( 'action' => 'retry' ), $status )['status'] );
			wp_set_current_user( $user );
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in' );
			$view = $this->view( $status );
			$retry = $this->post( array( 'action' => 'retry', 'decision_key' => $view['decision_key'] ), $status )['view'];
			self::assertSame( 'active', $retry['access_status'] );
			self::assertArrayNotHasKey( 'email', $retry );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	public function test_policy_and_grant_are_rechecked_and_a_new_payer_gets_blank_fields(): void {
		global $wpdb;
		$before = $this->close_attempt();
		$GLOBALS['registration_config']['checkout_merchant']['policy_version'] = 'amended';
		self::assertSame( 403, $this->post( $before + array( 'action' => 'retry' ) )['status'] );
		$other = $this->invoice_session();
		$decision = $this->view( $other );
		$form = array( 'action' => 'retry', 'decision_key' => $decision['decision_key'] );
		$merchant = &$GLOBALS['registration_config']['environments']['sandbox'];
		$merchant['merchant_limit'] = 1;
		self::assertSame( 503, $this->post( $form, $other )['status'] );
		$merchant['merchant_limit'] = 1250;
		$retry = $this->post( $form, $other )['view'];
		self::assertSame( 'active', $retry['access_status'] );
		self::assertArrayNotHasKey( 'email', $retry );
		self::assertArrayNotHasKey( 'comment', $retry );
		self::assertArrayNotHasKey( 'acknowledged', $retry );
		$wpdb->update( $wpdb->prefix . 'onz_payments_access_grants', array( 'revoked_at' => current_time( 'mysql', true ) ), array( 'request_id' => $this->query['r'] ) );
		self::assertSame( 403, $this->post( array( 'submission' => $retry['submission'] ) + $this->form, $other )['status'] );
	}
}
