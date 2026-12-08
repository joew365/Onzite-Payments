<?php
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class RequestAccessTest extends TestCase {
	private int $user;

	protected function setUp(): void {
		$this->user = registration_user( 'invoice-service' );
		registration_configure( $this->user );
		$GLOBALS['registration_config']['sources']['invoice']['operations'] = array( 'register', 'status', 'revoke' );
		$GLOBALS['registration_config']['sources']['local']['operations'] = array( 'register', 'status', 'revoke', 'checkout' );
		$GLOBALS['registration_config']['checkout_url'] = 'https://example.test/betala';
	}

	public function test_status_returns_only_the_initial_public_projection_at_expiry_boundary(): void {
		$terms = registration_terms();
		$receipt = registration_post( $terms )->get_data();
		$key = $terms['source_request_id'];
		$expiry = strtotime( $terms['expires_at'] );
		$now = $expiry - 1;
		$clock = static function () use ( &$now ) { return $now; };
		add_filter( 'onzite_payments_registration_time', $clock );
		try {
			$status = $this->dispatch( 'GET', $key );
			self::assertSame( 200, $status->get_status() );
			self::assertSame(
				$receipt + array(
					'reference' => 'Invoice 1',
					'currency' => 'EUR',
					'total_cents' => 1250,
					'paid_cents' => 0,
					'outstanding_cents' => 1250,
					'excess_cents' => 0,
					'collection_status' => 'unpaid',
					'access_status' => 'active',
					'has_unresolved_attempt' => false,
					'next_check_at' => null,
					'checkout_action' => 'show_form',
					'payments' => array(),
				),
				$status->get_data()
			);
			$now = $expiry;
			$expired = $this->dispatch( 'GET', $key );
			self::assertSame( 200, $expired->get_status() );
			self::assertSame( 'expired', $expired->get_data()['access_status'] );
			self::assertSame( 'closed', $expired->get_data()['checkout_action'] );
		} finally {
			remove_filter( 'onzite_payments_registration_time', $clock );
		}
	}

	public function test_revocation_retains_the_original_timestamp_and_registration(): void {
		global $wpdb;
		$terms = registration_terms();
		$receipt = registration_post( $terms )->get_data();
		$key = $terms['source_request_id'];
		$now = strtotime( $terms['expires_at'] );
		$clock = static function () use ( &$now ) { return $now; };
		$query = $wpdb->prepare( 'SELECT revoked_at FROM %i WHERE request_id = %s', $wpdb->prefix . 'onzp_request_access_grants', $receipt['request_id'] );
		add_filter( 'onzite_payments_registration_time', $clock );
		try {
			$revoked = $this->dispatch( 'POST', $key, '{}' );
			self::assertSame( 200, $revoked->get_status() );
			self::assertSame( 'revoked', $revoked->get_data()['access_status'] );
			self::assertSame( 'closed', $revoked->get_data()['checkout_action'] );
			$timestamp = $wpdb->get_var( $query );
			self::assertSame( gmdate( 'Y-m-d H:i:s', $now ), $timestamp );
			$now += 10;
			$again = $this->dispatch( 'POST', $key, '{}' );
			self::assertSame( 200, $again->get_status() );
			self::assertSame( $revoked->get_data(), $again->get_data() );
			self::assertSame( $timestamp, $wpdb->get_var( $query ) );
			$replay = registration_post( $terms );
			self::assertSame( 200, $replay->get_status() );
			self::assertSame( $receipt, $replay->get_data() );
			self::assertSame( $revoked->get_data(), $this->dispatch( 'GET', $key )->get_data() );
		} finally {
			remove_filter( 'onzite_payments_registration_time', $clock );
		}
	}

	public function test_rest_lookup_and_revoke_cannot_cross_source_or_environment(): void {
		$terms = registration_terms();
		$terms['source_request_id'] = 'Case-' . wp_generate_uuid4();
		$key = $terms['source_request_id'];
		self::assertSame( 201, registration_post( $terms )->get_status() );
		$config = &$GLOBALS['registration_config'];
		$invoice = $config['sources']['invoice'];
		$other = registration_user( 'other-service' );
		$config['sources']['other'] = array_replace( $invoice, array( 'user_id' => $other ) );
		wp_set_current_user( $other );
		$this->assertError( $this->dispatch( 'GET', $key ), 404, 'request_not_found' );
		$this->assertError( $this->dispatch( 'POST', $key, '{}' ), 404, 'request_not_found' );
		$other_terms = array_replace( registration_terms(), array( 'source_request_id' => $key ) );
		$other_receipt = registration_post( $other_terms );
		self::assertSame( 201, $other_receipt->get_status() );
		self::assertSame( $other_receipt->get_data()['request_id'], $this->dispatch( 'POST', $key, '{}' )->get_data()['request_id'] );
		wp_set_current_user( $this->user );
		// The production label is a fixture in the loopback database.
		$config['environments']['production'] = $config['environments']['sandbox'];
		$config['sources']['invoice']['environment'] = 'production';
		$this->assertError( $this->dispatch( 'GET', $key ), 404, 'request_not_found' );
		$this->assertError( $this->dispatch( 'POST', $key, '{}' ), 404, 'request_not_found' );
		$other_receipt = registration_post( $other_terms );
		self::assertSame( 201, $other_receipt->get_status() );
		self::assertSame( $other_receipt->get_data()['request_id'], $this->dispatch( 'POST', $key, '{}' )->get_data()['request_id'] );
		$config['sources']['invoice'] = $invoice;
		$this->assertError( $this->dispatch( 'GET', strtolower( $key ) ), 404, 'request_not_found' );
		self::assertSame( 'active', $this->dispatch( 'GET', $key )->get_data()['access_status'] );
	}

	public function test_rest_requires_the_operation_password_and_exact_input(): void {
		$terms = registration_terms();
		self::assertSame( 201, registration_post( $terms )->get_status() );
		$key = $terms['source_request_id'];
		$operations = &$GLOBALS['registration_config']['sources']['invoice']['operations'];
		$operations = array( 'register' );
		$this->assertError( $this->dispatch( 'GET', $key ), 403, 'forbidden' );
		$this->assertError( $this->dispatch( 'POST', $key, '{' ), 403, 'forbidden' );
		$operations = array( 'status', 'revoke' );
		foreach ( array( '', '[]', 'null', '{', '{"source":"other"}', '{"environment":"production"}' ) as $body ) {
			$this->assertError( $this->dispatch( 'POST', $key, $body ), 400, 'invalid_request' );
		}
		$this->assertError( $this->dispatch( 'POST', $key, '{}', array(), 'text/plain' ), 400, 'invalid_request' );
		$this->assertError( $this->dispatch( 'GET', $key, '', array( 'source_request_id' => 'other' ) ), 400, 'invalid_request' );
		$this->assertError( $this->dispatch( 'GET', $key, '{}' ), 400, 'invalid_request' );
		self::assertSame( 'active', $this->dispatch( 'GET', $key )->get_data()['access_status'] );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$this->assertError( $this->dispatch( 'GET', $key ), 403, 'forbidden' );
		wp_set_current_user( 0 );
		$this->assertError( $this->dispatch( 'GET', $key ), 401, 'unauthenticated' );
		$this->assertError( $this->dispatch( 'POST', $key, '{' ), 401, 'unauthenticated' );
	}

	public function test_php_source_status_and_revocation_use_the_same_contract(): void {
		self::assertTrue( function_exists( 'onzite_payments_v1_get_request' ) );
		self::assertTrue( function_exists( 'onzite_payments_v1_revoke_request' ) );
		$key = $this->register_member_request()['source_request_id'];
		self::assertSame( 'forbidden', onzite_payments_v1_get_request( 'invoice', $key )->get_error_code() );
		self::assertSame( 'forbidden', onzite_payments_v1_revoke_request( 'invoice', $key )->get_error_code() );
		self::assertSame( 'invalid_request', onzite_payments_v1_get_request( 'local', array( $key ) )->get_error_code() );
		wp_set_current_user( 0 );
		self::assertSame( 'active', onzite_payments_v1_get_request( 'local', $key )['access_status'] );
		$revoked = onzite_payments_v1_revoke_request( 'local', $key );
		self::assertSame( 'revoked', $revoked['access_status'] );
		self::assertSame( $revoked, onzite_payments_v1_get_request( 'local', $key ) );
		self::assertSame( $revoked, onzite_payments_v1_revoke_request( 'local', $key ) );
	}

	public function test_checkout_helper_requires_the_current_grantee_and_checkout_permission(): void {
		self::assertTrue( function_exists( 'onzite_payments_v1_checkout_url' ) );
		$receipt = $this->register_member_request();
		$key = $receipt['source_request_id'];
		self::assertSame( 'https://example.test/betala?r=' . $receipt['request_id'], onzite_payments_v1_checkout_url( 'local', $key ) );
		foreach ( array( registration_user( 'other-member' ), 0 ) as $current_user ) {
			wp_set_current_user( $current_user );
			self::assertSame( 'forbidden', onzite_payments_v1_checkout_url( 'local', $key )->get_error_code() );
		}
		wp_set_current_user( $this->user );
		self::assertSame( 'forbidden', onzite_payments_v1_checkout_url( 'invoice', $key )->get_error_code() );
		onzite_payments_v1_revoke_request( 'local', $key );
		self::assertSame( 'forbidden', onzite_payments_v1_checkout_url( 'local', $key )->get_error_code() );
		$key = $this->register_member_request()['source_request_id'];
		$expired_clock = static fn() => time() + HOUR_IN_SECONDS;
		add_filter( 'onzite_payments_registration_time', $expired_clock );
		try {
			self::assertSame( 'forbidden', onzite_payments_v1_checkout_url( 'local', $key )->get_error_code() );
		} finally {
			remove_filter( 'onzite_payments_registration_time', $expired_clock );
		}
		$GLOBALS['registration_config']['sources']['local']['operations'] = array( 'register' );
		self::assertSame( 'forbidden', onzite_payments_v1_checkout_url( 'local', $key )->get_error_code() );
	}

	public function test_checkout_helper_rejects_missing_or_unsafe_destination(): void {
		self::assertTrue( function_exists( 'onzite_payments_v1_checkout_url' ) );
		$receipt = $this->register_member_request();
		$destination = &$GLOBALS['registration_config']['checkout_url'];
		$destination = 'https://example.test/?page_id=123';
		self::assertSame( $destination . '&r=' . $receipt['request_id'], onzite_payments_v1_checkout_url( 'local', $receipt['source_request_id'] ) );
		foreach ( array( '', 'https://other.test/pay', 'https://example.test:444/pay', 'http://example.test/pay', 'https://fake@example.test/pay', 'https://example.test/pay?token=unexpected', 'https://example.test/pay?%72=other' ) as $destination ) {
			self::assertSame( 'temporarily_unavailable', onzite_payments_v1_checkout_url( 'local', $receipt['source_request_id'] )->get_error_code() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_checkout_helper_denies_cron_current_user_zero(): void {
		define( 'DOING_CRON', true );
		self::assertTrue( function_exists( 'onzite_payments_v1_checkout_url' ) );
		$key = $this->register_member_request()['source_request_id'];
		wp_set_current_user( 0 );
		self::assertTrue( wp_doing_cron() );
		self::assertSame( 'forbidden', onzite_payments_v1_checkout_url( 'local', $key )->get_error_code() );
	}

	private function register_member_request(): array {
		$terms = registration_terms();
		$terms['access'] = array( 'type' => 'wp_user', 'user_id' => $this->user );
		$receipt = onzite_payments_v1_register_request( 'local', $terms );
		self::assertIsArray( $receipt );
		return $receipt;
	}

	private function dispatch( string $method, string $key, string $body = '', array $query = array(), string $content_type = 'application/json' ): WP_REST_Response {
		$route = '/onzite-payments/v1/requests/by-key/' . $key . ( 'POST' === $method ? '/revoke' : '' );
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', $content_type );
		$request->set_body( $body );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	private function assertError( WP_REST_Response $response, int $status, string $code ): void {
		self::assertSame( $status, $response->get_status() );
		self::assertSame( $code, $response->get_data()['code'] );
	}
}
