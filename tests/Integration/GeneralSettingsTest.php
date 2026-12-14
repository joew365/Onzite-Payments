<?php

use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Checkout\Access;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Requests\RequestService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/checkout-fixture.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GeneralSettingsTest extends TestCase {
	private const OPTION = 'onz_payments_general';
	private array $input;
	private array $pages = array();

	private function page( string $status = 'publish' ): int {
		return $this->pages[] = wp_insert_post( array(
			'post_type' => 'page', 'post_status' => $status, 'post_title' => wp_generate_uuid4(), 'post_content' => '[onz_payments]',
		) );
	}

	protected function setUp(): void {
		checkout_fixture();
		delete_option( self::OPTION );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		Settings::register();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'option_page' => self::OPTION, '_wpnonce' => wp_create_nonce( self::OPTION . '-options' ) );
		$this->input = array(
			'page_id' => (string) $this->page(), 'language' => 'sv', 'name' => 'Tours & Golf', 'address' => '1 Example Road',
			'tax_id' => 'TEST123', 'support_email' => 'help@example.test', 'support_phone' => '+34 12345',
			'policy_url' => 'https://example.test/legal?a=1&b=2', 'privacy_url' => 'https://example.test/privacy', 'policy_version' => '1',
		);
	}

	protected function tearDown(): void {
		delete_option( self::OPTION );
		foreach ( $this->pages as $id ) {
			wp_delete_post( $id, true );
		}
	}

	public function test_general_form_is_restricted_and_keeps_protected_settings_private(): void {
		$_GET = array( 'tab' => 'general' );
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		$document = new DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR );
		$xpath = new DOMXPath( $document );
		self::assertSame( $_POST['_wpnonce'], $xpath->evaluate( "string(//form[input[@name='option_page' and @value='onz_payments_general']]/input[@name='_wpnonce']/@value)" ) );
		self::assertStringNotContainsString( 'synthetic1234567', $html );
		foreach ( array( 'policy_url', 'privacy_url', 'policy_version' ) as $legacy ) {
			self::assertStringNotContainsString( self::OPTION . "[$legacy]", $html );
		}
		foreach ( array( 'website', 'licence', 'name', 'address', 'tax_id', 'support_email', 'support_phone', 'page_id', 'language' ) as $key ) {
			self::assertStringContainsString( self::OPTION . "[$key]", $html );
		}
		wp_set_current_user( 0 );
		ob_start();
		Settings::render();
		self::assertSame( '', ob_get_clean() );
		self::assertFalse( update_option( self::OPTION, $this->input ) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$_POST['_wpnonce'] = 'wrong';
		self::assertFalse( update_option( self::OPTION, $this->input ) );
	}

	public function test_new_form_preserves_legacy_documents(): void {
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		$form = $this->input;
		unset( $form['policy_url'], $form['privacy_url'], $form['policy_version'] );
		$form['website'] = 'https://example.test';
		$form['licence'] = 'TA 123';
		self::assertTrue( update_option( self::OPTION, $form ) );
		$merchant = RequestService::config()['checkout_merchant'];
		foreach ( array( 'website', 'licence', 'policy_url', 'privacy_url', 'policy_version' ) as $key ) {
			self::assertSame( ( $form + $this->input )[ $key ], $merchant[ $key ] );
		}
		self::assertFalse( update_option( self::OPTION, array( 'website' => 'http://example.test' ) + $form ) );
	}

	public function test_redsys_tab_renders_the_sandbox_settings(): void {
		$_GET = array( 'tab' => 'redsys' );
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		self::assertStringContainsString( 'tab=redsys', $html );
		self::assertStringContainsString( '999000123/1', $html );
		self::assertStringNotContainsString( 'synthetic1234567', $html );
	}

	public function test_invalid_changes_leave_the_whole_option_untouched(): void {
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		$before = get_option( self::OPTION );
		foreach ( array(
			array( 'page_id' => (string) $this->page( 'draft' ) ), array( 'page_id' => '-1' ), array( 'language' => 'zz' ),
			array( 'name' => '<script>alert(1)</script>' ), array( 'address' => array() ), array( 'support_email' => 'bad' ),
			array( 'privacy_url' => 'http://example.test/' ), array( 'policy_url' => 'https://user:pass@example.test/' ),
			array( 'policy_url' => 'https://example.test/?a=1&amp;b=2' ), array( 'environments' => array() ),
		) as $change ) {
			self::assertFalse( update_option( self::OPTION, $change + $this->input ) );
			self::assertSame( $before, get_option( self::OPTION ) );
		}
	}

	public function test_page_and_legal_overrides_preserve_deployment_and_registered_terms(): void {
		$raw = registration_config();
		self::assertSame( $raw, RequestService::config() );
		$terms = registration_terms();
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		$id = registration_post( $terms )->get_data()['request_id'];
		$cookie = Access::exchange( $terms['access']['token'] )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$old = Access::payer_view( $id, $jar );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		$config = RequestService::config();
		self::assertSame( get_permalink( $this->pages[0] ), $config['checkout_url'] );
		self::assertSame( $raw, RequestService::deployment_config() );
		self::assertSame( $raw['environments'], $config['environments'] );
		$view = Access::payer_view( $id, $jar );
		self::assertSame( 'en', $view['locale'] );
		self::assertNotSame( $old['submission'], $view['submission'] );
		self::assertSame( $this->input['policy_url'], $view['acknowledgement']['policy_url'] );
		self::assertStringContainsString( 'lang="sv"', Page::render( array(), $config['checkout_merchant'] ) );
		self::assertStringContainsString( 'lang="en"', Page::render( $view, $config['checkout_merchant'] ) );
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		self::assertSame( 200, registration_post( $terms )->get_status() );
	}

	public function test_previous_checkout_pages_still_accept_invoice_and_return_links(): void {
		update_option( self::OPTION, $this->input );
		$first = get_permalink( $this->pages[0] );
		$this->input['page_id'] = (string) $this->page();
		update_option( self::OPTION, $this->input );
		$config = RequestService::config();
		self::assertSame( get_permalink( $this->pages[1] ), $config['checkout_url'] );
		wp_parse_str( wp_parse_url( $first, PHP_URL_QUERY ) ?? '', $route );
		foreach ( array( 'token', 'rt', 'r' ) as $key ) {
			self::assertSame( $first, Page::route( $config, wp_parse_url( $first, PHP_URL_PATH ), $route + array( $key => 'example' ) ) );
		}
		wp_update_post( array( 'ID' => $this->pages[1], 'post_status' => 'draft' ) );
		self::assertNull( RequestService::checkout_base( RequestService::config() ) );
		$_GET = array( 'tab' => 'general' );
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		self::assertStringContainsString( 'The selected checkout page is unavailable', $html );
	}

	public function test_overrides_cannot_redirect_checkout_or_clear_the_only_working_route(): void {
		unset( $GLOBALS['registration_config']['checkout_url'] );
		$unsafe = static fn() => 'https://other.example.test/';
		add_filter( 'page_link', $unsafe );
		self::assertFalse( update_option( self::OPTION, $this->input ) );
		remove_filter( 'page_link', $unsafe );
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		$this->input['page_id'] = '';
		self::assertFalse( update_option( self::OPTION, $this->input ) );
		self::assertSame( get_permalink( $this->pages[0] ), RequestService::config()['checkout_url'] );
	}

	public function test_malformed_stored_fields_do_not_break_the_editor_or_override_deployment(): void {
		add_filter( 'pre_option_' . self::OPTION, static fn() => array(
			'name' => array( 'wrong' ), 'language' => array(), 'page_id' => new stdClass(),
			'policy_url' => 'http://example.test', 'environments' => array(),
		) );
		$config = RequestService::config();
		self::assertSame( registration_config()['checkout_merchant'], $config['checkout_merchant'] );
		self::assertSame( registration_config()['environments'], $config['environments'] );
		self::assertNull( RequestService::checkout_base( $config ) );
		$_GET = array( 'tab' => 'general' );
		ob_start();
		try {
			Settings::render();
			self::assertStringNotContainsString( 'http://example.test', ob_get_contents() );
		} finally {
			ob_end_clean();
		}
	}

	public function test_blank_overrides_restore_the_original_configuration_and_keep_custom_languages_available(): void {
		update_option( self::OPTION, $this->input );
		$blank = array_fill_keys( array_keys( $this->input ), '' );
		$blank['language'] = 'en';
		self::assertTrue( update_option( self::OPTION, $blank ) );
		self::assertSame( registration_config(), RequestService::config() );
		add_filter( 'option_onz_payments_checkout_texts', static fn() => array( 'es' => array() ) );
		add_filter( 'default_option_onz_payments_checkout_texts', static fn() => array( 'es' => array() ) );
		$blank['language'] = 'es';
		self::assertTrue( update_option( self::OPTION, $blank ) );
		self::assertStringContainsString( 'lang="es"', Page::render( array(), RequestService::config()['checkout_merchant'] ) );
	}
}
