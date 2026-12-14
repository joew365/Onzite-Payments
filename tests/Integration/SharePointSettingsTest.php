<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Admin\DeliveryRecovery;
use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Requests\RequestService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class SharePointSettingsTest extends TestCase {
	private const OPTION = 'onz_payments_sharepoint_sandbox';
	private const GROUP = 'onz_payments_sharepoint';
	private const TARGET = array( 'url' => 'https://flow.example.test/run?sig=private-trigger', 'secret' => 'private-header' );
	public static array $records = array( array( 'ip' => '8.8.8.8' ) );
	public static bool $single_answer = false;

	public static function setUpBeforeClass(): void {
		function dns_get_record() {
			$records = SharePointSettingsTest::$records;
			if ( SharePointSettingsTest::$single_answer ) {
				SharePointSettingsTest::$records = array();
			}
			return $records;
		}
		function wp_http_validate_url( $url ) {
			return $url;
		}
	}

	protected function setUp(): void {
		verification_fixture();
		sharepoint_fixture( 'paused', 'original' );
		$env = &$GLOBALS['registration_config']['environments'];
		$env['sandbox']['sharepoint_destinations'] = array( 'original' => self::TARGET, 'alternate' => self::TARGET );
		$env['production']['sharepoint_destinations'] = array( 'live-only' => self::TARGET );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		delete_option( self::OPTION );
		Settings::register();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'environment' => 'sandbox', 'option_page' => self::GROUP, '_wpnonce' => wp_create_nonce( self::GROUP . '-options' ) );
		add_filter( 'pre_http_request', static function () {
			TestCase::fail( 'Settings must never initiate HTTP.' );
		} );
	}

	protected function tearDown(): void {
		delete_option( self::OPTION );
	}

	private function screen( string $environment = 'sandbox' ): string {
		$_GET = array( 'tab' => 'sharepoint', 'environment' => $environment );
		ob_start();
		try {
			Settings::render();
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_delivery_screen_shows_deployment_selection_and_only_safe_sandbox_ids(): void {
		$targets = &$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'];
		$targets['invalid-url'] = array( 'url' => 'http://example.test', 'secret' => 'test' );
		$targets['https://secret.test/'] = self::TARGET;
		$targets['missing-secret'] = array( 'url' => self::TARGET['url'] );
		self::assertSame( registration_config(), RequestService::config() );
		$html = $this->screen();
		$doc = new \DOMDocument();
		$doc->loadHTML( $html, LIBXML_NOERROR );
		$xpath = new \DOMXPath( $doc );
		$form = '//form[input[@name="option_page" and @value="' . self::GROUP . '"]]';
		self::assertSame( $_POST['_wpnonce'], $xpath->evaluate( "string($form/input[@name='_wpnonce']/@value)" ) );
		self::assertSame( 'sandbox', $xpath->evaluate( "string($form/input[@name='environment']/@value)" ) );
		foreach ( array( 'state' => 'paused', 'destination' => 'original' ) as $key => $value ) {
			$name = self::OPTION . "[$key]";
			self::assertSame( $value, $xpath->evaluate( "string($form//select[@name='$name']/option[@selected]/@value)" ) );
		}
		foreach ( array( 'off', 'paused', 'enabled', 'alternate' ) as $value ) {
			self::assertSame( 1, $xpath->query( "$form//option[@value='$value']" )->length );
		}
		foreach ( array( 'private-trigger', 'private-header', 'flow.example.test', 'secret.test', 'live-only', 'invalid-url', 'missing-secret' ) as $hidden ) {
			self::assertStringNotContainsString( $hidden, $html );
		}
		self::assertStringNotContainsString( self::OPTION, $this->screen( 'production' ) );
		wp_set_current_user( 0 );
		self::assertSame( '', $this->screen() );
	}

	private function invoice_event(): string {
		global $wpdb;
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		$terms = registration_terms();
		$request = registration_post( $terms )->get_data()['request_id'];
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $request );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => 'Frozen',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$prefix = $wpdb->prefix . 'onz_payments_';
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s', $prefix . 'attempts', $request ) );
		$sale = array( 'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000' );
		self::assertSame( 200, verification_post( verification_fields( $sale ) )->get_status() );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		return $wpdb->get_var( $wpdb->prepare(
			'SELECT event_id FROM %i JOIN %i USING (payment_id) JOIN %i USING (attempt_id) WHERE request_id = %s',
			$prefix . 'events', $prefix . 'payments', $prefix . 'attempts', $request
		) );
	}

	public function test_saves_only_state_and_id_and_leaves_existing_queue_and_production_untouched(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'onz_payments_deliveries';
		$id = $this->invoice_event();
		$read = static fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s', $table, $id ), ARRAY_A );
		$row = $read();
		self::assertNotNull( $row );
		try {
			foreach ( array( 'enabled', 'paused', 'off' ) as $state ) {
				$value = array( 'state' => $state, 'destination' => 'alternate' );
				self::assertTrue( update_option( self::OPTION, $value ) );
				self::assertSame( $value, get_option( self::OPTION ) );
				$expected = registration_config();
				$expected['environments']['sandbox']['sharepoint'] = $value + $expected['environments']['sandbox']['sharepoint'];
				self::assertSame( $expected, RequestService::config() );
				self::assertSame( 'enabled' === $state, Outbox::can_send( 'sandbox', 'alternate', RequestService::config() ) );
				self::assertFalse( Outbox::can_send( 'sandbox', 'original', RequestService::config() ) );
				self::assertSame( $row, $read() );
			}
		} finally {
			$wpdb->delete( $table, array( 'event_id' => $id ) );
		}
	}

	public function test_rejects_wrong_user_nonce_environment_method_and_extra_fields_without_replacing_prior_value(): void {
		$before = array( 'state' => 'off', 'destination' => '' );
		$value = array( 'state' => 'enabled', 'destination' => 'alternate' );
		self::assertTrue( update_option( self::OPTION, $before ) );
		$post = $_POST;
		foreach ( array( array( 'environment' => 'production' ), array( '_wpnonce' => 'wrong' ), array( '_wpnonce' => array() ),
			array( 'option_page' => 'onz_payments_settings' ) ) as $change ) {
			$_POST = $change + $post;
			self::assertFalse( update_option( self::OPTION, $value ) );
		}
		$_POST = $post;
		foreach ( array( array( 'state' => 'active' ), array( 'source' => 'invoice' ), array( 'fields' => array() ),
			array( 'secret' => 'private-header' ), array( 'destination' => array() ), array( 'destination' => 'live-only' ),
			array( 'destination' => self::TARGET['url'] ), array( 'destination' => '' ) ) as $change ) {
			self::assertFalse( update_option( self::OPTION, $change + $value ) );
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertFalse( update_option( self::OPTION, $value ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		wp_set_current_user( registration_user( 'settings-subscriber' ) );
		$_POST['_wpnonce'] = wp_create_nonce( self::GROUP . '-options' );
		self::assertFalse( update_option( self::OPTION, $value ) );
		self::assertSame( $before, get_option( self::OPTION ) );
	}

	public function test_rechecks_deployment_on_save_and_at_runtime_without_rerouting_an_invalid_override(): void {
		$env = &$GLOBALS['registration_config']['environments']['sandbox'];
		$original = $env;
		$value = array( 'state' => 'enabled', 'destination' => 'alternate' );
		self::assertTrue( update_option( self::OPTION, $value ) );
		foreach ( array(
			array( 'sharepoint' => array( 'source' => 'local' ) ),
			array( 'sharepoint' => array( 'fields' => array( 'event_id' ) ) ),
			array( 'sharepoint_destinations' => array() ),
			array( 'sharepoint_destinations' => array( 'alternate' => array( 'url' => 'https://example.test:8443', 'secret' => 'fixture' ) ) ),
			array( 'sharepoint_destinations' => array( 'alternate' => array( 'url' => self::TARGET['url'], 'secret' => "bad\nheader" ) ) ),
		) as $change ) {
			$env = $original;
			if ( isset( $change['sharepoint'] ) ) {
				$env['sharepoint'] = $change['sharepoint'] + $original['sharepoint'];
			} else {
				$env['sharepoint_destinations'] = $change['sharepoint_destinations'];
			}
			self::assertFalse( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'alternate' ) ) );
			$config = RequestService::config();
			self::assertNull( Outbox::binding( 'sandbox', $config, $reason ) );
			self::assertNotNull( $reason );
			self::assertSame( 'alternate', $config['environments']['sandbox']['sharepoint']['destination'] );
			self::assertSame( $value, get_option( self::OPTION ) );
		}
		$env = $original;
		self::assertTrue( Outbox::can_send( 'sandbox', 'alternate', RequestService::config() ) );
	}

	public function test_save_requires_public_dns_and_off_remains_available_during_an_outage(): void {
		foreach ( array( array(), array( array( 'ip' => '8.8.8.8' ), array( 'ipv6' => '::1' ) ) ) as $records ) {
			self::$records = $records;
			foreach ( array( 'off', 'paused', 'enabled' ) as $state ) {
				self::assertFalse( update_option( self::OPTION, array( 'state' => $state, 'destination' => 'alternate' ) ) );
				self::assertFalse( get_option( self::OPTION ) );
			}
		}
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'off', 'destination' => '' ) ) );
		self::assertNull( Outbox::binding( 'sandbox', RequestService::config(), $reason ) );
		self::assertNull( $reason );
	}

	public function test_absent_module_stays_off_even_with_an_old_enabled_selection(): void {
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'enabled', 'destination' => 'alternate' ) ) );
		unset( $GLOBALS['registration_config']['environments']['sandbox']['sharepoint'] );
		self::assertSame( registration_config(), RequestService::config() );
		self::assertFalse( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'original' ) ) );
		self::assertStringNotContainsString( 'value="alternate"', $this->screen() );
	}

	public function test_first_save_cannot_persist_an_empty_option_if_dns_changes_during_wordpress_add_option(): void {
		self::$single_answer = true;
		$value = array( 'state' => 'paused', 'destination' => 'alternate' );
		self::assertTrue( update_option( self::OPTION, $value ) );
		self::assertSame( $value, get_option( self::OPTION ) );
	}

	public function test_removed_target_requires_explicit_recovery_for_the_original_id(): void {
		global $wpdb;
		$value = array( 'state' => 'paused', 'destination' => 'alternate' );
		self::assertTrue( update_option( self::OPTION, $value ) );
		unset( $GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations']['alternate'] );
		$id = $this->invoice_event();
		$prefix = $wpdb->prefix . 'onz_payments_';
		$destination = static fn( $table ) => $wpdb->get_var( $wpdb->prepare(
			'SELECT destination FROM %i WHERE event_id = %s', $prefix . $table, $id
		) );
		self::assertSame( 'alternate', $destination( 'delivery_errors' ) );
		self::assertNull( $destination( 'deliveries' ) );
		$html = $this->screen();
		self::assertStringNotContainsString( 'nonce_' . $id, $html );
		$doc = new \DOMDocument();
		$doc->loadHTML( $html, LIBXML_NOERROR );
		self::assertSame( 'paused', ( new \DOMXPath( $doc ) )->evaluate( 'string(//select[@id="onz-sharepoint-state"]/option[@selected]/@value)' ) );
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'original' ) ) );
		self::assertStringNotContainsString( 'nonce_' . $id, $this->screen() );
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations']['alternate'] = self::TARGET;
		self::assertTrue( update_option( self::OPTION, $value ) );
		self::assertNull( $destination( 'deliveries' ) );
		self::assertSame( 1, preg_match( '/name="nonce_' . $id . '" value="([^"]+)"/', $this->screen(), $matches ) );
		self::assertTrue( DeliveryRecovery::recover( $id, $matches[1] ) );
		self::assertSame( 'alternate', $destination( 'deliveries' ) );
	}

	public function test_changed_field_permissions_preserve_the_queue_error_reason(): void {
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'enabled', 'destination' => 'alternate' ) ) );
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint']['fields'] = array( 'email' );
		self::assertNull( Outbox::binding( 'sandbox', RequestService::config(), $reason ) );
		self::assertSame( 'invalid fields', $reason );
	}
}
