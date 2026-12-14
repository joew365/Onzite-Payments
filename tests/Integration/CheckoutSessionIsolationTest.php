<?php
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class CheckoutSessionIsolationTest extends TestCase {
	private string $url;
	private array $terms;
	private array $query;
	private array $payer;
	private int $expires;
	private array $form;

	protected function setUp(): void {
		verification_fixture();
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] = array( '9915' => 'synthetic-terminal-test' );
		$this->url = registration_config()['checkout_url'];
		$this->terms = registration_terms();
		// Keep the invoice payable beyond the first browser session.
		$this->terms['expires_at'] = gmdate( 'c', time() + DAY_IN_SECONDS );
		$this->query = array( 'r' => registration_post( $this->terms )->get_data()['request_id'] );
		wp_set_current_user( 0 );
		$cookie = $this->invoice()['cookie'];
		$this->expires = $cookie['options']['expires'];
		$this->payer = array( $cookie['name'] => $cookie['value'] );
		$this->form = $this->pay_form( $this->view( $this->payer ) );
	}

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function invoice(): array {
		return Page::resolve( 'GET', true, array( 'token' => $this->terms['access']['token'] ), array(), $this->url );
	}

	private function view( array $cookies ): array {
		return Page::resolve( 'GET', true, $this->query, $cookies, $this->url )['view'];
	}

	private function post( array $cookies, array $form ): array {
		return Page::resolve( 'POST', true, $this->query, $cookies, $this->url, $form );
	}

	private function pay_form( array $view ): array {
		self::assertSame( 1, preg_match( '/name="refresh" value="([^"]+)"/', Page::render( $view ), $match ) );
		return array( 'submission' => $view['submission'], 'refresh' => $match[1], 'ack' => '1',
			'email' => 'original@example.test', 'comment' => 'Private travel note' );
	}

	private function start( array $cookies, array $form ): array {
		$result = $this->post( $cookies, $form );
		self::assertArrayHasKey( 'handoff', $result );
		$encoded = $result['handoff']['fields']['Ds_MerchantParameters'];
		return json_decode( base64_decode( strtr( $encoded, '-_', '+/' ) ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function status_cookie( array $order ): array {
		parse_str( wp_parse_url( $order['DS_MERCHANT_URLOK'], PHP_URL_QUERY ), $query );
		$cookie = Page::resolve( 'GET', true, $query, array(), $this->url )['cookie'];
		return array( $cookie['name'] => $cookie['value'] );
	}

	private function notify( array $order, string $code ): void {
		$params = array( 'Ds_Order' => $order['DS_MERCHANT_ORDER'], 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => $code );
		self::assertSame( 200, verification_post( verification_fields( $params ) )->get_status() );
	}

	private function assert_status_only( string $status, array $cookies ): void {
		$view = $this->view( $cookies );
		self::assertEquals( array( 'access_status' => $status, 'locale' => 'en', 'environment' => 'sandbox' ), $view );
		self::assertStringNotContainsString( '<form', Page::render( $view ) );
	}

	public function test_stale_form_redisplay_requires_the_original_invoice_session(): void {
		$cookie = $this->invoice()['cookie'];
		$other = array( $cookie['name'] => $cookie['value'] );
		$GLOBALS['registration_config']['checkout_merchant']['policy_url'] = 'https://example.test/amended';
		self::assertSame( 'active', $this->view( $other )['access_status'] );
		self::assertSame( array( 'status' => 403 ), $this->post( $other, $this->form ) );
		$original = $this->post( $this->payer, $this->form )['view'];
		self::assertSame( $this->form['email'], $original['email'] );
		self::assertSame( $this->form['comment'], $original['comment'] );
		self::assertNotSame( $this->form['submission'], $original['submission'] );
	}

	public function test_expired_payer_cookie_falls_back_to_unexpired_status_without_retry_authority(): void {
		// Start just before session expiry so the signed return outlives the payer cookie.
		$now = $this->expires - 60;
		$clock = static function () use ( &$now ) { return $now; };
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			$order = $this->start( $this->payer, $this->form );
			$this->notify( $order, '9915' );
			$key = $this->view( $this->payer )['decision_key'];
			$now = $this->expires;
			$mixed = $this->payer + $this->status_cookie( $order );
			self::assertSame( array(), $this->view( $this->payer ) );
			$this->assert_status_only( 'unpaid', $mixed );
			self::assertSame( array( 'status' => 403 ), $this->post( $mixed, $this->form ) );
			self::assertSame( array( 'status' => 403 ), $this->post( $mixed, array( 'action' => 'retry', 'decision_key' => $key ) ) );
			$cookie = $this->invoice()['cookie'];
			$fresh = array( $cookie['name'] => $cookie['value'] ) + $mixed;
			$retry = $this->post( $fresh, array( 'action' => 'retry', 'decision_key' => $this->view( $fresh )['decision_key'] ) )['view'];
			self::assertSame( 'active', $retry['access_status'] );
			foreach ( array( 'email', 'comment', 'acknowledged' ) as $field ) {
				self::assertArrayNotHasKey( $field, $retry );
			}
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
	}

	public function test_revocation_blocks_issued_decisions_and_spent_pay_even_with_a_valid_return(): void {
		$order = $this->start( $this->payer, $this->form );
		$this->notify( $order, '9915' );
		$key = $this->view( $this->payer )['decision_key'];
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		$request = new WP_REST_Request( 'POST', '/onzite-payments/v1/requests/by-key/' . $this->terms['source_request_id'] . '/revoke' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{}' );
		self::assertSame( 'revoked', rest_do_request( $request )->get_data()['access_status'] );
		wp_set_current_user( 0 );

		$status = $this->status_cookie( $order );
		$mixed = $this->payer + $status;
		self::assertArrayNotHasKey( 'cookie', $this->invoice() );
		$closed = $this->view( $mixed );
		self::assertSame( 'revoked', $closed['access_status'] );
		self::assertStringNotContainsString( '<form', Page::render( $closed ) );
		$this->assert_status_only( 'unpaid', $status );
		foreach ( array( 'retry', 'abort' ) as $action ) {
			self::assertSame( array( 'status' => 403 ), $this->post( $mixed, array( 'action' => $action, 'decision_key' => $key ) ) );
		}
		self::assertSame( array( 'status' => 403 ), $this->post( $mixed, $this->form ) );
		$this->notify( $order, '0000' );
		$this->assert_status_only( 'paid', $status );
		self::assertArrayNotHasKey( 'cookie', $this->invoice() );
	}

	public function test_forwarded_return_stays_scoped_to_its_attempt_after_replacement_payment(): void {
		$first = $this->start( $this->payer, $this->form );
		$this->notify( $first, '9915' );
		$decision = array( 'action' => 'retry', 'decision_key' => $this->view( $this->payer )['decision_key'] );
		$retry = $this->post( $this->payer, $decision )['view'];
		$second = $this->start( $this->payer, $this->pay_form( $retry ) );
		$this->notify( $second, '0000' );
		$this->assert_status_only( 'unpaid', $this->status_cookie( $first ) );
		$this->assert_status_only( 'paid', $this->status_cookie( $second ) );
	}
}
