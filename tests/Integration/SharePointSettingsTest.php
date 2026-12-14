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
	private const PRODUCTION = 'onz_payments_sharepoint_production';
	private const LIVE_TARGET = array( 'url' => 'https://live.example.test/run?sig=live-trigger', 'secret' => 'private-live-header-synthetic-only-1234567890' );
	private const TARGET = array( 'url' => 'https://flow.example.test/run?sig=private-trigger', 'secret' => 'private-header' );
	private const ALTERNATE = array( 'url' => 'https://flow.example.test/other', 'secret' => 'alternate-fixture-only' );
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
		$env['sandbox']['sharepoint_destinations'] = array( 'original' => self::TARGET, 'alternate' => self::ALTERNATE );
		$env['production']['sharepoint_destinations'] = array( 'live-only' => self::LIVE_TARGET );
		$GLOBALS['registration_config']['sources']['live-invoice'] = array( 'environment' => 'production', 'transport' => 'rest' );
		$env['production']['sharepoint'] = array(
			'state' => 'off', 'source' => 'live-invoice', 'destination' => '',
			'fields' => array_merge( $env['sandbox']['sharepoint']['fields'], array( 'request_id' ) ),
		);
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		delete_option( self::OPTION );
		delete_option( self::PRODUCTION );
		Settings::register();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'environment' => 'sandbox', 'option_page' => self::GROUP, '_wpnonce' => wp_create_nonce( self::GROUP . '-options' ) );
		add_filter( 'pre_http_request', static function () {
			TestCase::fail( 'Settings must never initiate HTTP.' );
		} );
	}

	protected function tearDown(): void {
		delete_option( self::OPTION );
		delete_option( self::PRODUCTION );
	}

	public function test_production_override_cannot_replace_sandbox_or_fall_back_after_target_removal(): void {
		$value = array( 'state' => 'paused', 'destination' => 'live-only' );
		$production = &$GLOBALS['registration_config']['environments']['production'];
		self::assertTrue( add_option( self::PRODUCTION, $value ) );
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'off', 'destination' => '' ) ) );
		$config = RequestService::config();
		self::assertSame( 'off', $config['environments']['sandbox']['sharepoint']['state'] );
		self::assertSame( 'paused', $config['environments']['production']['sharepoint']['state'] );
		self::assertSame( 'live-only', Outbox::binding( 'production', $config )['destination'] );
		self::assertSame( 'off', $production['sharepoint']['state'], 'A staff override must not rewrite the deployment default.' );
		unset( $production['sharepoint_destinations']['live-only'] );
		$config = RequestService::config();
		self::assertNull( Outbox::binding( 'production', $config, $reason ) );
		self::assertSame( 'invalid state', $reason );
		self::assertSame( 'live-only', $config['environments']['production']['sharepoint']['destination'] );
		delete_option( self::PRODUCTION );
		self::assertTrue( add_option( self::PRODUCTION, $value + array( 'source' => 'invoice' ) ) );
		$production['sharepoint']['state'] = 'enabled';
		$module = RequestService::config()['environments']['production']['sharepoint'];
		self::assertSame( 'invalid', $module['state'] );
		self::assertSame( 'live-only', $module['destination'] );
		self::assertSame( 'live-invoice', $module['source'] );
		unset( $production['sharepoint'] );
		self::assertArrayNotHasKey( 'sharepoint', RequestService::config()['environments']['production'] );
	}

	public function test_corrupt_state_keeps_the_original_destination_pinned_through_recovery(): void {
		global $wpdb;
		self::assertTrue( add_option( self::OPTION, array( 'state' => 'broken', 'destination' => 'alternate' ) ) );
		$id = $this->invoice_event();
		$prefix = $wpdb->prefix . 'onz_payments_';
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT destination, reason FROM %i WHERE event_id = %s', $prefix . 'delivery_errors', $id
		), ARRAY_A );
		self::assertSame( array( 'destination' => 'alternate', 'reason' => 'invalid state' ), $row );
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'original' ) ) );
		self::assertStringNotContainsString( 'nonce_' . $id, $this->screen() );
		self::assertTrue( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'alternate' ) ) );
		self::assertSame( 1, preg_match( '/name="nonce_' . $id . '" value="([^"]+)"/', $this->screen(), $matches ) );
		self::assertTrue( DeliveryRecovery::recover( $id, $matches[1] ) );
		self::assertSame( 'alternate', $wpdb->get_var( $wpdb->prepare(
			'SELECT destination FROM %i WHERE event_id = %s', $prefix . 'deliveries', $id
		) ) );
	}

	public function test_corrupt_selection_never_retains_an_unsafe_destination(): void {
		foreach ( array( self::LIVE_TARGET['url'], str_repeat( 'x', 65 ), array( 'alternate' ), 123 ) as $id ) {
			self::assertTrue( add_option( self::PRODUCTION, array( 'state' => 'broken', 'destination' => $id ) ) );
			$module = RequestService::config()['environments']['production']['sharepoint'];
			self::assertSame( 'invalid', $module['state'] );
			self::assertSame( '', $module['destination'] );
			delete_option( self::PRODUCTION );
		}
	}

	public function test_live_selection_checks_only_the_requested_environment_and_rejects_stale_cache(): void {
		global $wpdb;
		$value = array( 'state' => 'paused', 'destination' => 'live-only' );
		$sandbox = array( 'state' => 'enabled', 'destination' => 'original' );
		self::assertTrue( add_option( self::PRODUCTION, $value ) );
		self::assertTrue( add_option( self::OPTION, $sandbox ) );
		self::assertTrue( SharePointConfig::selection_is_current( $wpdb->dbh, $value, 'production' ) );
		self::assertFalse( SharePointConfig::selection_is_current( $wpdb->dbh, $sandbox, 'production' ) );
		self::assertFalse( SharePointConfig::selection_is_current( $wpdb->dbh, $sandbox, 'unknown' ) );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, $other->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'state' => 'off', 'destination' => '' ) ) ),
			array( 'option_name' => self::PRODUCTION ) ) );
		self::assertSame( $value, get_option( self::PRODUCTION ) );
		self::assertFalse( SharePointConfig::selection_is_current( $wpdb->dbh, $value, 'production' ) );
		self::assertTrue( SharePointConfig::selection_is_current( $wpdb->dbh, $sandbox ) );
		$other->close();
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

	private function production_form(): void {
		$_POST = array( 'environment' => 'production', 'option_page' => self::PRODUCTION, '_wpnonce' => wp_create_nonce( self::PRODUCTION . '-options' ) );
	}

	public function test_production_screen_exposes_only_approved_ids_and_locked_controls(): void {
		$this->production_form();
		$module = &$GLOBALS['registration_config']['environments']['production']['sharepoint'];
		$targets = &$GLOBALS['registration_config']['environments']['production']['sharepoint_destinations'];
		$targets['https://secret.test/'] = self::LIVE_TARGET;
		$targets['bad-url'] = array( 'url' => 'http://example.test', 'secret' => 'test' );
		$html = $this->screen( 'production' );
		self::assertSame( 'off', $module['state'], 'Listing candidate destinations must leave the deployment module unchanged.' );
		self::assertSame( '', $module['destination'] );
		self::assertStringContainsString( 'Production SharePoint settings', $html );
		self::assertStringContainsString( 'Production sending is locked', $html );
		$doc = new \DOMDocument();
		$doc->loadHTML( $html, LIBXML_NOERROR );
		$xpath = new \DOMXPath( $doc );
		$form = '//form[input[@name="option_page" and @value="' . self::PRODUCTION . '"]]';
		self::assertSame( $_POST['_wpnonce'], $xpath->evaluate( "string($form/input[@name='_wpnonce']/@value)" ) );
		self::assertSame( 'production', $xpath->evaluate( "string($form/input[@name='environment']/@value)" ) );
		foreach ( array( 'off', 'paused', 'live-only' ) as $value ) {
			self::assertSame( 1, $xpath->query( "$form//option[@value='$value' and not(@disabled)]" )->length );
		}
		self::assertSame( 0, $xpath->query( "$form//option[@value='enabled' and not(@disabled)]" )->length );
		foreach ( array( self::OPTION, 'live-trigger', 'private-live-header', 'live.example.test', 'secret.test', 'bad-url', 'alternate' ) as $hidden ) {
			self::assertStringNotContainsString( $hidden, $html );
		}
		unset( $GLOBALS['registration_config']['environments']['production']['sharepoint'] );
		self::assertStringContainsString( 'Production sending is locked', $this->screen( 'production' ) );
		self::assertStringNotContainsString( 'value="live-only"', $this->screen( 'production' ) );
		wp_set_current_user( 0 );
		self::assertSame( '', $this->screen( 'production' ) );
	}

	public function test_locked_production_permits_pause_and_emergency_off_but_rejects_enabling(): void {
		$this->production_form();
		$paused = array( 'state' => 'paused', 'destination' => 'live-only' );
		self::assertTrue( update_option( self::PRODUCTION, $paused ) );
		self::assertSame( 'paused', RequestService::config()['environments']['production']['sharepoint']['state'] );
		self::assertFalse( update_option( self::PRODUCTION, array( 'state' => 'enabled', 'destination' => 'live-only' ) ) );
		self::assertSame( $paused, get_option( self::PRODUCTION ) );
		self::assertFalse( get_option( self::OPTION ) );
		self::$records = array( array( 'ip' => '10.0.0.1' ) );
		self::assertTrue( update_option( self::PRODUCTION, array( 'state' => 'off', 'destination' => '' ) ) );
		self::assertFalse( update_option( self::PRODUCTION, $paused ) );
		self::$records = array( array( 'ip' => '8.8.8.8' ) );
		$GLOBALS['registration_config']['environments']['production']['sharepoint']['fields'] =
			$GLOBALS['registration_config']['environments']['sandbox']['sharepoint']['fields'];
		self::assertFalse( update_option( self::PRODUCTION, $paused ) );
	}

	public function test_production_save_rejects_sandbox_nonce_group_destination_and_unprivileged_user(): void {
		$sandbox = $_POST;
		$this->production_form();
		$post = $_POST;
		$value = array( 'state' => 'paused', 'destination' => 'live-only' );
		self::assertFalse( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'alternate' ) ) );
		foreach ( array( 'environment', 'option_page', '_wpnonce' ) as $field ) {
			$_POST = array( $field => $sandbox[ $field ] ) + $post;
			self::assertFalse( update_option( self::PRODUCTION, $value ) );
		}
		$_POST = $post;
		foreach ( array( array( 'destination' => 'original' ), array( 'destination' => self::LIVE_TARGET['url'] ),
			array( 'source' => 'invoice' ), array( 'state' => 'Enabled' ), array( 'secret' => 'private-live-header' ) ) as $change ) {
			self::assertFalse( update_option( self::PRODUCTION, $change + $value ) );
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertFalse( update_option( self::PRODUCTION, $value ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		wp_set_current_user( registration_user( 'settings-subscriber' ) );
		$this->production_form();
		self::assertFalse( update_option( self::PRODUCTION, $value ) );
		self::assertFalse( get_option( self::PRODUCTION ) );
	}

	public function test_production_enable_rechecks_route_after_render_and_keeps_sandbox_unchanged(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$config = &$GLOBALS['registration_config'];
		$config['production_sharepoint_enabled'] = true;
		$config['production_sharepoint_origin'] = 'https://example.test';
		$this->production_form();
		$html = $this->screen( 'production' );
		self::assertStringContainsString( 'Production sending is unlocked', $html );
		$enabled = array( 'state' => 'enabled', 'destination' => 'live-only' );
		$config['production_sharepoint_enabled'] = false;
		self::assertFalse( update_option( self::PRODUCTION, $enabled ) );
		$config['production_sharepoint_enabled'] = true;
		$config['production_sharepoint_origin'] = 'https://clone.example.test';
		self::assertFalse( update_option( self::PRODUCTION, $enabled ) );
		$config['production_sharepoint_origin'] = 'https://example.test';
		$targets = &$config['environments']['production']['sharepoint_destinations'];
		$targets['live-only']['secret'] = 'too-short';
		self::assertFalse( update_option( self::PRODUCTION, $enabled ) );
		$targets['live-only'] = self::LIVE_TARGET;
		$sandbox = &$config['environments']['sandbox']['sharepoint_destinations'];
		$sandbox['original']['secret'] = self::LIVE_TARGET['secret'];
		self::assertFalse( update_option( self::PRODUCTION, $enabled ) );
		$sandbox['original'] = self::TARGET;
		self::assertTrue( update_option( self::PRODUCTION, $enabled ) );
		self::assertSame( $enabled, get_option( self::PRODUCTION ) );
		self::assertSame( $config['environments']['sandbox'], RequestService::config()['environments']['sandbox'] );
		$targets['second-live'] = array( 'url' => 'https://second.example.test/run', 'secret' => 'second-synthetic-secret-123456789012345' );
		$targets['live-only']['secret'] = 'too-short';
		$html = $this->screen( 'production' );
		self::assertStringContainsString( 'Production sending is locked for the selected destination', $html );
		self::assertStringNotContainsString( 'Production sending is unlocked', $html );
		self::assertStringContainsString( 'live-only (sending locked)', $html );
		self::assertStringContainsString( 'value="second-live"', $html );
		$targets['live-only'] = self::LIVE_TARGET;
		$config['production_sharepoint_enabled'] = false;
		self::assertStringContainsString( 'Production sending is locked', $this->screen( 'production' ) );
		self::assertTrue( update_option( self::PRODUCTION, array( 'state' => 'paused', 'destination' => 'live-only' ) ) );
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
				$expected['_sharepoint_defaults']['sandbox'] = $expected['environments']['sandbox']['sharepoint'];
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

	public function test_dns_outage_allows_only_a_state_only_pause_of_the_current_override(): void {
		$enabled = array( 'state' => 'enabled', 'destination' => 'alternate' );
		$paused = array( 'state' => 'paused', 'destination' => 'alternate' );
		self::assertTrue( update_option( self::OPTION, $enabled ) );
		self::$records = array();
		// The deployment default is not current while there is a staff override.
		self::assertFalse( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'original' ) ) );
		$nonce = $_POST['_wpnonce'];
		$_POST['_wpnonce'] = 'wrong';
		self::assertFalse( update_option( self::OPTION, $paused ) );
		$_POST['_wpnonce'] = $nonce;
		$settings = &$GLOBALS['registration_config']['environments']['sandbox'];
		$settings['sharepoint_destinations']['alternate']['url'] = 'http://example.test';
		self::assertFalse( update_option( self::OPTION, $paused ) );
		$settings['sharepoint_destinations']['alternate'] = self::ALTERNATE;
		$settings['sharepoint']['source'] = 'local';
		self::assertFalse( update_option( self::OPTION, $paused ) );
		$settings['sharepoint']['source'] = 'invoice';
		self::assertSame( $enabled, get_option( self::OPTION ) );
		self::assertTrue( update_option( self::OPTION, $paused ) );
		self::assertFalse( update_option( self::OPTION, $enabled ) );
		self::assertSame( $paused, get_option( self::OPTION ) );
	}

	public function test_dns_outage_allows_pausing_the_production_deployment_default_while_locked(): void {
		$this->production_form();
		$settings = &$GLOBALS['registration_config']['environments']['production'];
		$settings['sharepoint']['state'] = 'enabled';
		$settings['sharepoint']['destination'] = 'live-only';
		$paused = array( 'state' => 'paused', 'destination' => 'live-only' );
		self::$records = array();
		self::assertFalse( get_option( self::PRODUCTION ) );
		self::assertTrue( update_option( self::PRODUCTION, $paused ) );
		self::assertSame( $paused, get_option( self::PRODUCTION ) );
		self::assertSame( 'paused', Outbox::binding( 'production', RequestService::config() )['state'] );
	}

	public function test_dns_outage_does_not_authorize_a_stale_destination_as_an_unchanged_pause(): void {
		global $wpdb;
		$enabled = array( 'state' => 'enabled', 'destination' => 'alternate' );
		self::assertTrue( update_option( self::OPTION, $enabled ) );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$current = maybe_serialize( array( 'state' => 'enabled', 'destination' => 'original' ) );
		self::assertSame( 1, $other->update( $wpdb->options, array( 'option_value' => $current ), array( 'option_name' => self::OPTION ) ) );
		self::$records = array();
		self::assertSame( $enabled, get_option( self::OPTION ) );
		self::assertFalse( update_option( self::OPTION, array( 'state' => 'paused', 'destination' => 'alternate' ) ) );
		self::assertSame( $current, $other->get_var( $other->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION
		) ) );
		$other->close();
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
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations']['alternate'] = self::ALTERNATE;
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
