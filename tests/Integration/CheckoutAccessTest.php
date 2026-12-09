<?php

use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\TestCase;

final class CheckoutAccessTest extends TestCase {
	private const URL = 'https://example.test/betala';
	private int $payer;

	protected function setUp(): void {
		$this->payer = registration_user( 'task3-payer' );
		registration_configure( $this->payer );
		$GLOBALS['registration_config']['checkout_url'] = self::URL;
		$GLOBALS['registration_config']['sources']['invoice']['operations'][] = 'revoke';
		$GLOBALS['registration_config']['sources']['local']['operations'][] = 'checkout';
		delete_option( 'onz_payments_checkout_texts' );
	}

	protected function tearDown(): void {
		delete_option( 'onz_payments_checkout_texts' );
		wp_set_current_user( 0 );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
	}

	private function invoice( string $reference = 'Invoice A', string $locale = 'en' ): array {
		$terms = registration_terms();
		$terms['reference'] = $reference;
		$terms['description'] = 'Deposit & travel';
		$terms['locale'] = $locale;
		$response = registration_post( $terms );
		self::assertSame( 201, $response->get_status() );
		return array( $terms, $response->get_data()['request_id'] );
	}

	public function test_scanner_get_only_reads_and_redirects_without_the_bearer(): void {
		self::assertTrue( shortcode_exists( 'onz_payments' ) );
		list( $terms, $locator ) = $this->invoice();
		$queries = array();
		$record = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		try {
			$exchange = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'], 'redirect_to' => 'https://other.invalid' ), array(), self::URL );
		} finally {
			remove_filter( 'query', $record );
		}
		self::assertSame( 302, $exchange['status'] );
		self::assertSame( self::URL . '?r=' . $locator, $exchange['location'] );
		self::assertSame( '__Host-onz-payments-' . $locator, $exchange['cookie']['name'] );
		self::assertStringNotContainsString( $terms['access']['token'], $exchange['cookie']['value'] );
		self::assertSame( array( 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax' ), array_diff_key( $exchange['cookie']['options'], array( 'expires' => true ) ) );
		foreach ( $queries as $sql ) {
			self::assertStringStartsWith( 'SELECT ', ltrim( $sql ) );
		}
		self::assertSame( '', do_shortcode( '[onz_payments]' ) );
	}

	public function test_locator_requires_its_own_current_invoice_cookie(): void {
		list( $a, $first ) = $this->invoice();
		list( $b, $second ) = $this->invoice( 'Invoice B' );
		$one = $this->exchange( $a )['cookie'];
		$two = $this->exchange( $b )['cookie'];
		self::assertNotSame( $one['name'], $two['name'] );
		$jar = array( $one['name'] => $one['value'], $two['name'] => $two['value'] );
		self::assertSame( 'Invoice A', $this->view( $first, $jar )['reference'] );
		self::assertSame( 'Invoice B', $this->view( $second, $jar )['reference'] );
		self::assertSame( array(), $this->view( $first ) );
		self::assertSame( array(), $this->view( $first, array( $one['name'] => $two['value'] ) ) );
		self::assertSame( array(), $this->view( $first, array( $one['name'] => $one['value'] . '0' ) ) );
		$clock = static fn() => $one['options']['expires'];
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			self::assertSame( array(), $this->view( $first, $jar ) );
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
	}

	public function test_live_grant_is_checked_after_cookie_exchange(): void {
		list( $terms, $locator ) = $this->invoice();
		$cookie = $this->exchange( $terms )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$clock = static fn() => strtotime( $terms['expires_at'] );
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			// A browser can still hold a genuine cookie when the grant expires.
			self::assertSame( 'expired', $this->view( $locator, $jar )['access_status'] );
			self::assertArrayNotHasKey( 'cookie', $this->exchange( $terms ) );
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
		$request = new WP_REST_Request( 'POST', '/onzite-payments/v1/requests/by-key/' . $terms['source_request_id'] . '/revoke' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( '{}' );
		self::assertSame( 200, rest_do_request( $request )->get_status() );
		$view = $this->view( $locator, $jar );
		self::assertSame( 'revoked', $view['access_status'] );
		self::assertStringNotContainsString( 'Deposit', Page::render( $view ) );
		self::assertArrayNotHasKey( 'cookie', $this->exchange( $terms ) );
	}

	public function test_wp_account_is_checked_on_every_display(): void {
		$terms = registration_terms();
		$terms['access'] = array( 'type' => 'wp_user', 'user_id' => $this->payer );
		$receipt = onz_payments_v1_register_request( 'local', $terms );
		$locator = $receipt['request_id'];
		self::assertSame( self::URL . '?r=' . $locator, onz_payments_v1_checkout_url( 'local', $terms['source_request_id'] ) );
		self::assertSame( 'Invoice 1', $this->view( $locator )['reference'] );
		wp_set_current_user( registration_user( 'task3-other-payer' ) );
		self::assertSame( array(), $this->view( $locator ) );
		wp_set_current_user( 0 );
		self::assertSame( array(), $this->view( $locator ) );
	}

	public function test_malformed_links_and_unsupported_methods_fail_closed(): void {
		list( $terms, $locator ) = $this->invoice();
		foreach ( array( array( 'token' => array() ), array( 'rt' => $terms['access']['token'], 'r' => $locator ) ) as $query ) {
			self::assertSame( array( 'status' => 302, 'location' => self::URL ), Page::resolve( 'GET', true, $query, array(), self::URL ) );
		}
		self::assertSame( array( 'status' => 405 ), Page::resolve( 'PUT', true, array( 'r' => $locator ), array(), self::URL ) );
		self::assertSame( array( 'status' => 403 ), Page::resolve( 'POST', true, array( 'r' => $locator ), array(), self::URL ) );
		self::assertSame( array( 'status' => 403 ), Page::resolve( 'GET', false, array( 'token' => $terms['access']['token'] ), array(), self::URL ) );
		self::assertSame( array(), $this->view( array( $locator ) ) );
	}

	public function test_retained_key_can_exchange_and_read_during_rotation(): void {
		list( $terms, $locator ) = $this->invoice();
		$before = $this->exchange( $terms )['cookie'];
		$jar = array( $before['name'] => $before['value'] );
		$keys = &$GLOBALS['registration_config']['environments']['sandbox'];
		$keys['active_key'] = 'second';
		$keys['keys']['second'] = hash( 'sha256', 'second-disposable-key', true );
		self::assertArrayHasKey( 'cookie', $this->exchange( $terms ) );
		self::assertSame( 'Invoice A', $this->view( $locator, $jar )['reference'] );
		unset( $keys['keys']['first'] );
		self::assertArrayNotHasKey( 'cookie', $this->exchange( $terms ) );
		self::assertSame( array(), $this->view( $locator, $jar ) );
	}

	public function test_duplicate_bearer_in_two_environments_is_ambiguous(): void {
		list( $terms ) = $this->invoice();
		$config = &$GLOBALS['registration_config'];
		$config['sources']['invoice']['environment'] = 'production';
		$config['environments']['production'] = $config['environments']['sandbox'];
		self::assertSame( 201, registration_post( $terms )->get_status() );
		self::assertSame( array( 'status' => 302, 'location' => self::URL ), $this->exchange( $terms ) );
	}

	public function test_form_displays_escaped_stored_terms_and_requires_a_configured_terminal(): void {
		list( $terms, $locator ) = $this->invoice( 'Invoice "A" & B', 'sv-SE' );
		$cookie = $this->exchange( $terms )['cookie'];
		$html = Page::render( $this->view( $locator, array( $cookie['name'] => $cookie['value'] ) ) );
		self::assertStringContainsString( 'lang="sv"', $html );
		self::assertStringContainsString( 'Invoice &quot;A&quot; &amp; B', $html );
		self::assertStringContainsString( 'Deposit &amp; travel', $html );
		self::assertStringContainsString( '12,50', $html );
		self::assertStringContainsString( 'E-postadress', $html );
		self::assertStringContainsString( 'type="email"', $html );
		self::assertStringContainsString( 'maxlength="500"', $html );
		self::assertStringContainsString( 'type="checkbox"', $html );
		self::assertStringContainsString( "disabled='disabled'", $html );
		self::assertStringNotContainsString( $terms['access']['token'], $html );
		self::assertDoesNotMatchRegularExpression( '/name="(?:amount|total_cents)"/', $html );
	}

	public function test_copy_overrides_are_plain_text_and_fall_back_per_language(): void {
		self::assertSame( 'Email address', Texts::for_language( 'en' )['email'] );
		self::assertSame( 'E-postadress', Texts::for_language( 'sv' )['email'] );
		self::assertSame( 'E-Mail-Adresse', Texts::for_language( 'de' )['email'] );
		list( $terms, $locator ) = $this->invoice( 'Invoice ES', 'es-ES' );
		$cookie = $this->exchange( $terms )['cookie'];
		$view = $this->view( $locator, array( $cookie['name'] => $cookie['value'] ) );
		self::assertStringContainsString( 'lang="en"', Page::render( $view ) );
		update_option( 'onz_payments_checkout_texts', Settings::sanitize( array( 'sv' => array( 'email' => '<b>Kontakt</b>', 'unknown' => 'ignore' ) ) ) );
		update_option( 'onz_payments_checkout_texts', Settings::sanitize( array( 'es' => array( 'email' => 'Correo' ) ) ) );
		self::assertSame( 'Kontakt', Texts::for_language( 'sv' )['email'] );
		self::assertSame( 'E-Mail-Adresse', Texts::for_language( 'de' )['email'] );
		self::assertSame( 'Email address', Texts::for_language( 'xx' )['email'] );
		self::assertSame( 'Correo', Texts::for_language( 'es' )['email'] );
		self::assertSame( Texts::for_language( 'en' )['comment'], Texts::for_language( 'es' )['comment'] );
		self::assertSame( 200, registration_post( $terms )->get_status() );
		self::assertStringContainsString( 'lang="es"', Page::render( $view ) );
		self::assertStringContainsString( 'Correo', Page::render( $view ) );
	}

	private function exchange( array $terms ): array {
		return Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), self::URL );
	}

	private function view( $locator, array $cookies = array() ): array {
		return Page::resolve( 'GET', true, array( 'r' => $locator ), $cookies, self::URL )['view'];
	}
}
