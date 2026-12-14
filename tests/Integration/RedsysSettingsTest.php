<?php
use Onzite\Payments\Admin\RedsysSettings;
use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Providers\Redsys\Mode;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class RedsysSettingsTest extends TestCase {
	private const OPTION = 'onz_payments_redsys_sandbox';
	private const GROUP = 'onz_payments_redsys';
	private const OTHER = array(
		'terminal' => '999000124/040', 'order_prefix' => '0034', 'payment_timezone' => '', 'pay_methods' => 'C',
	);
	private const PRIMARY = array(
		'terminal' => '999000123/1', 'order_prefix' => '0012', 'payment_timezone' => '', 'pay_methods' => 'omit',
	);
	private array $post;
	private ?string $method;

	protected function setUp(): void {
		$this->post = $_POST;
		$this->method = $_SERVER['REQUEST_METHOD'] ?? null;
		verification_fixture();
		$sandbox = &$GLOBALS['registration_config']['environments']['sandbox'];
		$sandbox['redsys_retained_terminals'] = array(
			'999000124/040' => array(
				'merchant' => '999000124', 'terminal' => '040', 'secret' => 'alternate-synthetic', 'key_id' => 'other-id',
				'signature_version' => 'HMAC_SHA512_V2', 'retained_keys' => array( 'old' => 'old-private' ),
			),
			'999000125/2' => array( 'merchant' => '999000125', 'terminal' => '2' ) + $sandbox['redsys'],
		);
		$sandbox['redsys_checkout_prefixes'] = array( '999000124/040' => array( '0034', '0035' ) );
		$GLOBALS['registration_config']['environments']['production']['redsys'] =
			array( 'merchant' => '999000126', 'secret' => 'other-environment-secret' ) + $sandbox['redsys'];
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		delete_option( self::OPTION );
		delete_option( 'onz_payments_redsys_production' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'option_page' => self::GROUP, 'environment' => 'sandbox', '_wpnonce' => wp_create_nonce( self::GROUP . '-options' ) );
		do_action( 'admin_init' );
	}

	protected function tearDown(): void {
		delete_option( self::OPTION );
		delete_option( 'onz_payments_redsys_production' );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
		$_POST = $this->post;
		$_SERVER['REQUEST_METHOD'] = $this->method;
	}

	private function screen( string $environment = 'sandbox' ): string {
		ob_start();
		try {
			RedsysSettings::render( $environment );
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_forms_offer_only_approved_pairs_and_never_expose_keys(): void {
		self::assertSame( registration_config(), RequestService::config() );
		self::assertArrayHasKey( self::OPTION, get_registered_settings() );
		$html = $this->screen();
		$document = new DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR );
		$xpath = new DOMXPath( $document );
		self::assertSame( 0, $xpath->query( '//*[@id = preceding::*/@id]' )->length );
		$form = '//form[.//input[@value="999000124/040"]]';
		self::assertSame( $_POST['_wpnonce'], $xpath->evaluate( "string($form/input[@name='_wpnonce']/@value)" ) );
		self::assertSame( 'sandbox', $xpath->evaluate( "string($form/input[@name='environment']/@value)" ) );
		foreach ( array( '0034', '0035', 'C', 'omit' ) as $value ) {
			self::assertSame( 1, $xpath->query( "$form//option[@value='$value']" )->length );
		}
		self::assertSame( 0, $xpath->query( "$form//option[@value='0012']" )->length );
		self::assertStringContainsString( '999000123/1', $html );
		self::assertStringNotContainsString( '999000125', $html );
		self::assertStringNotContainsString( '999000126', $html );
		$production = $this->screen( 'production' );
		self::assertStringContainsString( 'Save production settings', $production );
		self::assertStringContainsString( 'View production settings', $html );
		self::assertStringNotContainsString( '999000123', $production );
		self::assertStringContainsString( 'SharePoint', $production );
		self::assertStringContainsString( 'Cancel', $production );
		self::assertStringContainsString( 'real money', $production );
		foreach ( array( 'synthetic1234567', 'fixture-v1', 'other-id', 'old-private', 'alternate-synthetic', 'other-environment-secret' ) as $private ) {
			self::assertStringNotContainsString( $private, $html . $production );
		}
		wp_set_current_user( 0 );
		self::assertSame( '', $this->screen() );
	}

	public function test_key_warning_covers_retained_credentials_without_disclosing_them(): void {
		$production = &$GLOBALS['registration_config']['environments']['production']['redsys'];
		$production['retained_keys']['private-key-id'] = 'old-private00000';
		foreach ( array( 'sandbox', 'production' ) as $env ) {
			$html = $this->screen( $env );
			self::assertStringContainsString( 'Sandbox and Production share a Redsys signing key', $html );
			foreach ( array( 'old-private', 'old-private00000', 'private-key-id', 'alternate-synthetic' ) as $private ) {
				self::assertStringNotContainsString( $private, $html );
			}
		}
		// A historical conflict must not disable checkout on a distinct current key.
		self::assertSame( '999000123', $this->start()['DS_MERCHANT_MERCHANTCODE'] );
		unset( $production['retained_keys'] );
		self::assertStringNotContainsString( 'Sandbox and Production share a Redsys signing key', $this->screen() );
	}

	public function test_saved_production_selection_cannot_activate_with_a_shared_key(): void {
		global $wpdb;
		$name = 'onz_payments_redsys_production';
		$production = &$GLOBALS['registration_config']['environments']['production']['redsys'];
		$production['deployment_id'] = 'fixture-deployment';
		$_POST = array( 'option_page' => $name, 'environment' => 'production', '_wpnonce' => wp_create_nonce( $name . '-options' ) );
		self::assertTrue( update_option( $name, array( 'terminal' => '999000126/1' ) + self::PRIMARY ) );
		$terminal = Checkout::terminal( RequestService::config(), 'production' );
		$mode = array( 'environment' => 'production', 'binding' => Mode::binding( 'production', $terminal ) );
		self::assertTrue( Mode::matches( $mode, 'production', $terminal ) );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['retained_keys']['old'] = $production['secret'];
		// Exercise the exact lookup used by activation, independently of the closed release gate.
		$db = $wpdb->dbh;
		$db->begin_transaction();
		try {
			self::assertNull( Mode::locked_terminal( $db, 'production' ) );
		} finally {
			$db->rollback();
		}
		self::assertFalse( Mode::matches( $mode, 'production', Checkout::terminal( RequestService::config(), 'production' ) ) );
	}

	public function test_selection_cannot_hide_a_conflicting_retained_credential_for_the_same_terminal(): void {
		$env = &$GLOBALS['registration_config']['environments'];
		$env['sandbox']['redsys_retained_terminals']['999000123/1'] = array(
			'secret' => $env['production']['redsys']['secret'], 'key_id' => 'previous',
		) + $env['sandbox']['redsys'];
		self::assertNull( Checkout::terminal( RequestService::config(), 'production' ) );
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		self::assertNull( Checkout::terminal( RequestService::config(), 'production' ) );
	}

	public function test_incomplete_retained_terminal_cannot_hide_a_configured_key_after_selection(): void {
		$env = &$GLOBALS['registration_config']['environments'];
		$env['sandbox']['redsys_retained_terminals']['999000128/2'] = array(
			'retained_keys' => array( 'old' => $env['production']['redsys']['secret'] ),
		);
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		self::assertNull( Checkout::terminal( RequestService::config(), 'production' ) );
	}

	public function test_conflict_after_display_blocks_submission_before_allocation(): void {
		global $wpdb;
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		$terms = registration_terms();
		$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		self::assertTrue( $view['configured'] );
		$GLOBALS['registration_config']['environments']['production']['redsys']['secret'] = 'alternate-synthetic-other';
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test',
		) );
		self::assertSame( 503, $result['status'] );
		self::assertArrayNotHasKey( 'handoff', $result );
		self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $query['r'] ) ) );
	}

	public function test_save_requires_admin_nonce_sandbox_and_exact_deployment_choices(): void {
		self::assertTrue( update_option( self::OPTION, self::PRIMARY ) );
		$before = get_option( self::OPTION );
		$post = $_POST;
		foreach ( array( array( 'environment' => 'production' ), array( '_wpnonce' => 'bad' ), array( '_wpnonce' => array() ),
			array( 'option_page' => 'onz_payments_settings' ) ) as $change ) {
			$_POST = $change + $post;
			self::assertFalse( update_option( self::OPTION, self::OTHER ) );
		}
		$_POST = $post;
		foreach ( array( array( 'terminal' => '999000125/2' ), array( 'terminal' => '999000124/40' ),
			array( 'order_prefix' => '0012' ), array( 'order_prefix' => 34 ), array( 'terminal' => array() ),
			array( 'secret' => 'bad' ), array( 'key_id' => 'old' ), array( 'final_unpaid_evidence' => array() ),
			array( 'payment_timezone' => 'CET' ), array( 'payment_timezone' => 'Europe/Madrid' ),
			array( 'pay_methods' => 'card' ), array( 'pay_methods' => array() ) ) as $change ) {
			self::assertFalse( update_option( self::OPTION, $change + self::OTHER ) );
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertFalse( update_option( self::OPTION, self::OTHER ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		$_POST['_wpnonce'] = wp_create_nonce( self::GROUP . '-options' );
		self::assertFalse( update_option( self::OPTION, self::OTHER ) );
		self::assertSame( $before, get_option( self::OPTION ) );
	}

	public function test_selected_terminal_uses_its_own_credentials_and_sends_only_the_requested_field(): void {
		$deployment = registration_config();
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		$config = RequestService::config();
		self::assertSame( $deployment['environments']['production'], $config['environments']['production'] );
		self::assertSame( '999000126', Checkout::terminal( $config, 'production' )['merchant'] );
		$terminal = Checkout::terminal( $config, 'sandbox' );
		self::assertSame( 'alternate-synthetic', $terminal['secret'] );
		self::assertSame( 'other-id', $terminal['key_id'] );
		self::assertSame( 'old-private', $terminal['retained_keys']['old'] );
		self::assertArrayNotHasKey( 'sale_identity', $terminal );
		self::assertArrayNotHasKey( 'final_unpaid_evidence', $terminal );
		self::assertNull( $terminal['payment_timezone'] ?? null );
		self::assertStringNotContainsString( 'alternate-synthetic', serialize( get_option( self::OPTION ) ) );
		$params = $this->start();
		self::assertSame( 'C', $params['DS_MERCHANT_PAYMETHODS'] );
		self::assertStringStartsWith( '0034', $params['DS_MERCHANT_ORDER'] );
		self::assertSame( '999000124', $params['DS_MERCHANT_MERCHANTCODE'] );
		self::assertSame( '040', $params['DS_MERCHANT_TERMINAL'] );
		self::assertTrue( update_option( self::OPTION, self::PRIMARY ) );
		self::assertArrayNotHasKey( 'DS_MERCHANT_PAYMETHODS', $this->start() );
	}

	public function test_stale_selection_blocks_new_starts_without_losing_callback_bindings(): void {
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		$sandbox = &$GLOBALS['registration_config']['environments']['sandbox'];
		$before = $sandbox;
		foreach ( array( array(), array( '999000124/040' => array( '0035' ) ), array( '999000124/040' => array( 34 ) ) ) as $map ) {
			$sandbox['redsys_checkout_prefixes'] = $map;
			$config = RequestService::config();
			self::assertNull( Checkout::terminal( $config, 'sandbox' ) );
			$retained = $config['environments']['sandbox']['redsys_retained_terminals'];
			self::assertSame( $before['redsys'], $retained['999000123/1'] );
			self::assertSame( $before['redsys_retained_terminals']['999000124/040'], $retained['999000124/040'] );
			self::assertFalse( update_option( self::OPTION, self::OTHER ) );
		}
		$sandbox = $before;
		unset( $sandbox['redsys_retained_terminals']['999000124/040']['secret'] );
		self::assertNull( Checkout::terminal( RequestService::config(), 'sandbox' ) );
		self::assertStringNotContainsString( '999000124/040', $this->screen() );
	}

	public function test_corrupt_storage_cannot_supply_a_zone_or_route_orders(): void {
		foreach ( array( new stdClass(), array( 'pay_methods' => 'omit', 'terminal' => '999000123/1', 'order_prefix' => '0012',
			'timezones' => array( '999000123/1' => 'CET' ) ) ) as $bad ) {
			$filter = static fn() => $bad;
			add_filter( 'pre_option_' . self::OPTION, $filter );
			try {
				$config = RequestService::config();
				self::assertNull( Checkout::terminal( $config, 'sandbox' ) );
				$retained = $config['environments']['sandbox']['redsys_retained_terminals'];
				self::assertSame( registration_config()['environments']['sandbox']['redsys'], $retained['999000123/1'] );
				self::assertStringContainsString( '999000123/1', $this->screen() );
			} finally {
				remove_filter( 'pre_option_' . self::OPTION, $filter );
			}
		}
	}

	public function test_deployment_timezone_and_original_inactive_terminal_are_preserved(): void {
		$sandbox = &$GLOBALS['registration_config']['environments']['sandbox'];
		$sandbox['redsys']['payment_timezone'] = 'Europe/Stockholm';
		$_POST['confirm_timezone'] = '1';
		self::assertFalse( update_option( self::OPTION, array( 'payment_timezone' => 'UTC' ) + self::PRIMARY ) );
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		$config = RequestService::config()['environments']['sandbox'];
		self::assertSame( $sandbox['redsys'], $config['redsys_retained_terminals']['999000123/1'] );
		self::assertSame( $sandbox['redsys_retained_terminals']['999000125/2'], $config['redsys_retained_terminals']['999000125/2'] );
		self::assertNull( $config['redsys']['payment_timezone'] ?? null );
	}

	public function test_terminal_switch_preserves_confirmed_time_and_original_key_for_delayed_sale(): void {
		global $wpdb;
		$_POST['confirm_timezone'] = '1';
		self::assertFalse( update_option( self::OPTION, array( 'payment_timezone' => 'CET' ) + self::PRIMARY ) );
		self::assertTrue( update_option( self::OPTION, array( 'payment_timezone' => 'Europe/Madrid' ) + self::PRIMARY ) );
		$order = $this->start()['DS_MERCHANT_ORDER'];
		self::assertFalse( update_option( self::OPTION, array( 'payment_timezone' => 'UTC' ) + self::PRIMARY ) );
		unset( $_POST['confirm_timezone'] );
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		$active = &$GLOBALS['registration_config']['environments']['sandbox']['redsys'];
		$active['retained_keys']['fixture-v1'] = $active['secret'];
		$active['secret'] = 'fixture-rotated';
		$active['key_id'] = 'fixture-v2';
		$sale = array( 'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000',
			'Ds_Date' => '01/01/2026', 'Ds_Hour' => '00:15' );
		self::assertSame( 200, verification_post( verification_fields( $sale ) )->get_status() );
		$prefix = $wpdb->prefix . 'onz_payments_';
		self::assertSame( '2025-12-31 23:15:00', $wpdb->get_var( $wpdb->prepare(
			'SELECT p.paid_at FROM %i p JOIN %i a USING (attempt_id) WHERE a.merchant_order = %s',
			$prefix . 'payments', $prefix . 'attempts', $order
		) ) );
	}

	public function test_changing_terminal_and_prefix_cannot_release_an_order_recovery_pause(): void {
		global $wpdb;
		$state = OrderRecovery::review();
		$pause = array( 'operation' => 'pause', 'reference' => 'T11-' . wp_generate_uuid4(),
			'nonce_pause' => wp_create_nonce( OrderRecovery::nonce_action( $state, 'pause' ) ) );
		self::assertTrue( OrderRecovery::apply( $pause ) );
		try {
			self::assertTrue( update_option( self::OPTION, self::OTHER ) );
			$after = OrderRecovery::review();
			self::assertSame( '0034', $after['prefix'] );
			self::assertTrue( $after['paused'] );
			self::assertFalse( $after['open'] );
			self::assertNull( OrderRecovery::reserve( $wpdb->dbh, Checkout::terminal( RequestService::config(), 'sandbox' ) ) );
		} finally {
			$wpdb->delete( $wpdb->prefix . 'onz_payments_order_recovery', array( 'reference' => $pause['reference'] ) );
		}
	}

	public function test_production_edits_are_separate_and_cannot_activate_checkout(): void {
		$GLOBALS['registration_config']['environments']['production']['redsys']['deployment_id'] = 'synthetic-instance';
		$name = 'onz_payments_redsys_production';
		self::assertArrayHasKey( $name, get_registered_settings() );
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		$selection = array( 'terminal' => '999000126/1' ) + self::PRIMARY;
		$_POST['environment'] = 'production';
		$_POST['option_page'] = $name;
		self::assertFalse( update_option( $name, $selection ) );
		$_POST['_wpnonce'] = wp_create_nonce( $name . '-options' );
		self::assertFalse( update_option( $name, self::OTHER ) );
		self::assertTrue( update_option( $name, $selection ) );
		self::assertSame( array(), get_option( $name )['timezones'] );
		self::assertSame( '999000124/040', get_option( self::OPTION )['terminal'] );
		self::assertSame( 'sandbox', Mode::current()['environment'] );
		$before = Mode::current();
		$form = array( 'environment' => 'production', 'decision' => 'confirm', 'real_money' => '1',
			'_wpnonce' => Mode::nonce( 'production' ) );
		self::assertFalse( Mode::apply( array( 'real_money' => '' ) + $form ) );
		self::assertFalse( Mode::apply( $form ) );
		self::assertSame( $before, Mode::current() );

		// Evaluate approval identity independently of the non-overridable release gate.
		$terminal = Checkout::terminal( RequestService::config(), 'production' );
		$restored = array( 'environment' => 'production', 'binding' => Mode::binding( 'production', $terminal ) );
		self::assertTrue( Mode::matches( $restored, 'production', $terminal ) );
		self::assertFalse( Mode::allows( $restored, 'production', $terminal ) );
		foreach ( array( 'merchant' => '999000127', 'terminal' => '2', 'order_prefix' => '0035',
			'deployment_id' => 'another-instance', 'secret' => 'another-key', 'key_id' => 'another-id' ) as $key => $value ) {
			self::assertFalse( Mode::matches( $restored, 'production', array( $key => $value ) + $terminal ) );
		}
		self::assertTrue( update_option( $name, array( 'pay_methods' => 'C' ) + $selection ) );
		self::assertTrue( update_option( $name, $selection ) );
		self::assertFalse( Mode::matches( $restored, 'production', Checkout::terminal( RequestService::config(), 'production' ) ) );
		self::assertNotSame( $form['_wpnonce'], Mode::nonce( 'production' ) );
	}

	public function test_confirmation_is_bound_to_site_settings_actor_and_revision(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'onz_payments_redsys_mode';
		$before = Mode::current();
		$form = array( 'environment' => 'sandbox', 'decision' => 'confirm', '_wpnonce' => Mode::nonce( 'sandbox' ) );
		self::assertFalse( Mode::apply( array( 'decision' => 'cancel' ) + $form ) );
		self::assertFalse( Mode::apply( array( '_wpnonce' => 'bad' ) + $form ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertFalse( Mode::apply( $form ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		self::assertFalse( Mode::apply( $form ) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$other = static fn() => 'https://clone.example.test/';
		add_filter( 'home_url', $other );
		try {
			self::assertFalse( Mode::apply( $form ) );
		} finally {
			remove_filter( 'home_url', $other );
		}
		self::assertTrue( update_option( self::OPTION, self::OTHER ) );
		self::assertFalse( Mode::apply( $form ) );
		self::assertSame( $before, Mode::current() );
		$form['_wpnonce'] = Mode::nonce( 'sandbox' );
		try {
			self::assertTrue( Mode::apply( $form ) );
			self::assertNotSame( $before['revision'], Mode::current()['revision'] );
			self::assertFalse( Mode::apply( $form ) );
			$row = $wpdb->get_row( "SELECT * FROM $table ORDER BY id DESC LIMIT 1", ARRAY_A );
			self::assertSame( get_current_user_id(), (int) $row['actor'] );
			self::assertSame( '999000124', $row['merchant'] );
			self::assertSame( '0034', $row['order_prefix'] );
		} finally {
			$wpdb->delete( $table, array( 'actor' => get_current_user_id() ) );
		}
	}

	private function start(): array {
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		$terms = registration_terms();
		$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test',
		) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertArrayHasKey( 'handoff', $result );
		$encoded = $result['handoff']['fields']['Ds_MerchantParameters'];
		return json_decode( base64_decode( strtr( $encoded, '-_', '+/' ) ), true, flags: JSON_THROW_ON_ERROR );
	}
}
