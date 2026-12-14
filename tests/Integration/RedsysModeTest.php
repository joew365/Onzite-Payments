<?php
use Onzite\Payments\Admin\PaymentCases;
use Onzite\Payments\Admin\RedsysSettings;
use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Payments\Reconciliation;
use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Providers\Redsys\Mode;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class RedsysModeTest extends TestCase {
	private string $prefix;
	private string $original;
	private ?string $method;
	private mixed $warning;

	protected function setUp(): void {
		global $wpdb;
		verification_fixture();
		$this->original = $wpdb->prefix;
		$wpdb->prefix = 'mode_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix = $wpdb->prefix . 'onz_payments_';
		Onzite\Payments\Storage\Schema::install();
		$this->method = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->warning = get_option( 'onz_payments_redsys_rejected_production' );
		$env = &$GLOBALS['registration_config']['environments'];
		$env['production'] = $env['sandbox'];
		$env['production']['redsys']['secret'] = 'synthetic-second';
		$env['production']['redsys']['deployment_id'] = 'fake-deployment';
		$env['production']['redsys']['selection_revision'] = wp_generate_uuid4();
		$env['production']['keys']['first'] = random_bytes( 32 );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events',
			'payments', 'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
		$_SERVER['REQUEST_METHOD'] = $this->method;
		false === $this->warning ? delete_option( 'onz_payments_redsys_rejected_production' ) :
			update_option( 'onz_payments_redsys_rejected_production', $this->warning );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function invoice( string $env = 'sandbox' ): array {
		$GLOBALS['registration_config']['sources']['invoice']['environment'] = $env;
		wp_set_current_user( registration_user( 'task4-invoice' ) );
		$terms = registration_terms();
		$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$form = array( 'submission' => $view['submission'], 'ack' => '1', 'email' => 'test@example.test' );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		return array( 'POST', true, $query, $jar, $url, $form );
	}

	/** Simulate a database restored with an old approval. No production checkout is created. */
	private function restored_mode(): void {
		global $wpdb;
		$terminal = registration_config()['environments']['production']['redsys'];
		$wpdb->insert( $this->prefix . 'redsys_mode', array(
			'actor' => 1, 'revision' => wp_generate_uuid4(), 'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'previous_mode' => 'sandbox', 'environment' => 'production', 'merchant' => '999000123',
			'terminal' => '1', 'order_prefix' => '0012', 'binding' => Mode::binding( 'production', $terminal ),
		) );
		self::assertSame( 'production', Mode::current()['environment'] );
	}

	public function test_mode_switch_back_invalidates_an_unspent_key_but_keeps_pending_status(): void {
		$paid = $this->invoice();
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$paid ) );
		$fresh = $this->invoice();
		$this->restored_mode();
		self::assertArrayNotHasKey( 'handoff', Page::resolve( ...$fresh ) );
		self::assertSame( 'sandbox', Page::resolve( ...$paid )['view']['environment'] );
		self::assertTrue( Mode::apply( array( 'decision' => 'confirm', 'environment' => 'sandbox', '_wpnonce' => Mode::nonce( 'sandbox' ) ) ) );
		self::assertSame( 403, Page::resolve( ...$fresh )['status'] );
		self::assertSame( 'pending', Page::resolve( ...$paid )['view']['access_status'] );
	}

	public function test_production_is_closed_even_with_a_matching_restored_approval(): void {
		$args = $this->invoice( 'production' );
		self::assertArrayNotHasKey( 'handoff', Page::resolve( ...$args ) );
		$this->restored_mode();
		$args = $this->invoice( 'production' );
		self::assertArrayNotHasKey( 'handoff', Page::resolve( ...$args ) );
		$this->expectException( RuntimeException::class );
		Checkout::handoff( array( 'environment' => 'production', 'total_cents' => 1250 ),
			registration_config()['environments']['production']['redsys'], '001200000001', $args[4], 'en' );
	}

	public function test_warning_uses_mode_and_admin_capability(): void {
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		ob_start();
		RedsysSettings::warning();
		self::assertStringContainsString( 'Onzite Payments · SANDBOX · Test payments only', ob_get_clean() );
		wp_set_current_user( 0 );
		ob_start();
		RedsysSettings::warning();
		self::assertSame( '', ob_get_clean() );
	}

	public function test_recovery_scope_does_not_change_the_other_environments_permissions(): void {
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$state = OrderRecovery::review( 'production' );
		$pause = array( 'operation' => 'pause', 'reference' => 'T11', 'environment' => 'production',
			'nonce_pause' => wp_create_nonce( OrderRecovery::nonce_action( $state, 'pause' ) ) );
		self::assertFalse( OrderRecovery::apply( array( 'environment' => 'sandbox' ) + $pause ) );
		self::assertTrue( OrderRecovery::apply( $pause ) );
		self::assertTrue( OrderRecovery::review( 'production' )['paused'] );
		self::assertTrue( OrderRecovery::review( 'sandbox' )['open'] );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( 1, OrderRecovery::review( 'production' )['next'] );
		self::assertNull( OrderRecovery::review( 'production' )['retained'] );
		$advance = array( 'operation' => 'advance', 'reference' => 'T15', 'environment' => 'production',
			'nonce_advance' => wp_create_nonce( OrderRecovery::nonce_action( OrderRecovery::review( 'production' ), 'advance' ) ),
			'highest' => '001200000099', 'next' => '001200000100' );
		self::assertTrue( OrderRecovery::apply( $advance ) );
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$this->invoice() ) );
		self::assertSame( 3, OrderRecovery::review()['next'] );
		$state = OrderRecovery::review( 'production' );
		self::assertTrue( $state['approved'] );
		self::assertSame( 100, $state['next'] );
		self::assertTrue( OrderRecovery::apply( array(
			'operation' => 'resume', 'reference' => 'T15', 'environment' => 'production', 'reconciled' => '1',
			'nonce_resume' => wp_create_nonce( OrderRecovery::nonce_action( $state, 'resume' ) ),
		) ) );
		// Exercise only allocation with a synthetic terminal. The live handoff gate stays closed.
		global $wpdb;
		$db = $wpdb->dbh;
		$db->begin_transaction();
		try {
			self::assertSame( 100, OrderRecovery::reserve( $db, registration_config()['environments']['production']['redsys'], 'production' ) );
			self::assertSame( 101, OrderRecovery::review( 'production' )['next'] );
			self::assertSame( 3, OrderRecovery::review()['next'] );
		} finally {
			$db->rollback();
		}
		self::assertSame( 100, OrderRecovery::review( 'production' )['next'] );
		self::assertFalse( Mode::PRODUCTION_ENABLED );
	}

	public function test_late_production_sale_after_return_to_sandbox_is_verified_once(): void {
		global $wpdb;
		$this->restored_mode();
		$args = $this->invoice( 'production' );
		$id = wp_generate_uuid4();
		// Fixture for an order handed off before the restore.
		self::assertSame( 1, $wpdb->insert( $this->prefix . 'attempts', array(
			'attempt_id' => $id, 'request_id' => $args[2]['r'], 'generation' => 1, 'payer_digest' => str_repeat( 'a', 64 ),
			'reference' => 'Invoice 1', 'amount_cents' => 1250, 'currency' => 'EUR', 'locale' => 'en', 'email' => '',
			'customer_comment' => '', 'acknowledgement' => '{}', 'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'state' => 'pending', 'provider' => 'redsys', 'environment' => 'production', 'merchant' => '999000123',
			'terminal' => '1', 'key_id' => 'fixture-v1', 'signature_version' => 'HMAC_SHA512_V2', 'merchant_order' => '001200000001',
		) ) );
		self::assertTrue( Mode::apply( array( 'decision' => 'confirm', 'environment' => 'sandbox', '_wpnonce' => Mode::nonce( 'sandbox' ) ) ) );
		$sandbox = $this->invoice();
		self::assertArrayHasKey( 'handoff', Page::resolve( ...$sandbox ) );
		self::assertSame( array( '001200000001', '001200000001' ),
			$wpdb->get_col( "SELECT merchant_order FROM {$this->prefix}attempts ORDER BY order_sequence" ) );
		self::assertSame( 2, OrderRecovery::review( 'production' )['next'] );
		$before = $_GET;
		try {
			$_GET = array( 'environment' => 'production', 'attempt' => $id );
			ob_start();
			PaymentCases::render();
			$html = ob_get_clean();
			self::assertStringContainsString( '001200000001', $html );
			self::assertStringContainsString( 'production portal', $html );
		} finally {
			$_GET = $before;
		}
		$form = array( 'attempt_id' => $id, '_wpnonce' => wp_create_nonce( 'onz_payments_reconcile_production_' . $id ),
			'environment' => 'production', 'decision' => 'inconclusive', 'evidence_reference' => 'CASE1' );
		self::assertFalse( Reconciliation::submit( array( 'environment' => 'sandbox' ) + $form ) );
		self::assertTrue( Reconciliation::submit( $form ) );
		sharepoint_fixture( 'enabled' );
		$sale = array( 'Ds_Order' => '001200000001', 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000' );
		$fields = verification_fields( $sale );
		$route = 'production/999000123/1';
		self::assertSame( 403, verification_post( $fields, $route )->get_status() );
		$key = openssl_encrypt( $sale['Ds_Order'], 'aes-128-cbc', 'synthetic-second', 0, str_repeat( "\0", 16 ) );
		$fields['Ds_Signature'] = base64_encode( hash_hmac( 'sha512', $fields['Ds_MerchantParameters'], $key, true ) );
		for ( $i = 0; $i < 2; ++$i ) {
			self::assertSame( 200, verification_post( $fields, $route )->get_status() );
		}
		self::assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}events" ) );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}deliveries" ) );
		self::assertSame( 'pending', Page::resolve( ...$sandbox )['view']['access_status'] );
		// The fixture reuses one REST source. Restore the original binding for the Production payer.
		$GLOBALS['registration_config']['sources']['invoice']['environment'] = 'production';
		$view = Page::resolve( 'GET', true, $args[2], $args[3], $args[4] )['view'];
		self::assertSame( 'receipt', $view['access_status'] );
		self::assertSame( 'production', $view['environment'] );
	}
}
