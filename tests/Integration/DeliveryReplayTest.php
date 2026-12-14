<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Admin\DeliveryRecovery;
use Onzite\Payments\Admin\History;
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use WP_Error;

require_once dirname( __DIR__ ) . '/verification-fixture.php';
require_once __DIR__ . '/ProductionRecoveryFixture.php';

final class DeliveryReplayTest extends TestCase {
	use ProductionRecoveryFixture;

	private string $destination;
	private string $id;
	private string $table;
	private int $http = 0;

	protected function setUp(): void {
		global $wpdb;
		$this->table = $wpdb->prefix . 'onz_payments_deliveries';
		$this->destination = 'fixture-' . wp_generate_uuid4();
		verification_fixture();
		sharepoint_fixture( 'enabled', $this->destination );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );
	}

	public function block_http(): WP_Error {
		++$this->http;
		return new WP_Error( 'unexpected_http' );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->update( $this->table, array( 'available_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'destination' => $this->destination ) );
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http );
	}

	private function queue(): array {
		global $wpdb;
		$terms = registration_terms();
		$request = registration_post( $terms )->get_data()['request_id'];
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $request );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => "Å\n15% private",
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $request ) );
		$sale = array( 'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000' );
		self::assertSame( 200, verification_post( verification_fields( $sale ) )->get_status() );
		$this->id = $wpdb->get_var( $wpdb->prepare( 'SELECT event_id FROM %i WHERE destination = %s', $this->table, $this->destination ) );
		return $this->row();
	}

	private function row(): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s', $this->table, $this->id ), ARRAY_A );
	}

	private function failure(): array {
		global $wpdb;
		$this->queue();
		Worker::dispatch( static fn() => array( 'status' => 409, 'retry_after' => null ) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$wpdb->update( $this->table, array( 'available_at' => '2000-01-01 00:00:00' ), array( 'event_id' => $this->id ) );
		self::assertSame( 'failed', $this->row()['state'] );
		return $this->row();
	}

	private function screen( string $environment ): string {
		ob_start();
		History::render( 'sharepoint', $environment );
		$html = ob_get_clean();
		self::assertStringNotContainsString( '15% private', $html );
		return $html;
	}

	private function nonce( string $environment = 'sandbox' ): string {
		$html = $this->screen( $environment );
		self::assertStringContainsString( 'name="environment" value="' . $environment . '"', $html );
		self::assertSame( 1, preg_match( '/name="replay_' . $this->id . '" value="([^"]+)"/', $html, $matches ) );
		return $matches[1];
	}

	private function audits(): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name LIKE %s AND autoload = %s ORDER BY option_id',
			$wpdb->options, $wpdb->esc_like( 'onz_payments_replay_' . $this->id . '_' ) . '%', 'no'
		) );
	}

	/** Capture admin-post's redirect before exit. Only used in isolated processes. */
	private function submit_production_form( string $action, string $field, string $nonce ): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'event_id' => $this->id, 'environment' => 'production', $field . $this->id => $nonce );
		add_filter( 'wp_redirect', static function ( $location ): never {
			throw new \RuntimeException( $location, 302 );
		} );
		try {
			do_action( 'admin_post_onz_payments_' . $action );
			self::fail( 'Expected a redirect to production delivery history.' );
		} catch ( \RuntimeException $result ) {
			self::assertSame( 302, $result->getCode() );
			self::assertStringContainsString( 'tab=sharepoint&environment=production', $result->getMessage() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_production_replay_requires_current_gate_environment_and_unchanged_failure(): void {
		global $wpdb;
		$this->destination = 'production-' . wp_generate_uuid4();
		$this->id = $this->production_event( $this->destination );
		$original = $this->row();
		$admin = username_exists( 'fixture-admin' );
		wp_set_current_user( $admin );
		self::assertStringNotContainsString( $this->id, $this->screen( 'sandbox' ) );
		self::assertStringNotContainsString( 'replay_' . $this->id, $this->screen( 'production' ) );
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$nonce = $this->nonce( 'production' );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
		self::assertFalse( DeliveryRecovery::replay( $this->id, 'bad', 'production' ) );
		wp_set_current_user( 0 );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce, 'production' ) );
		wp_set_current_user( $admin );
		$GLOBALS['registration_config']['production_sharepoint_enabled'] = false;
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce, 'production' ) );
		$GLOBALS['registration_config']['production_sharepoint_enabled'] = true;
		// The form saw the deployment default. Another request has since saved a production pause.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$option = array( 'option_name' => 'onz_payments_sharepoint_production' );
		$pause = array( 'state' => 'paused', 'destination' => $this->destination );
		$inserted = $other->insert( $wpdb->options, $option + array( 'option_value' => maybe_serialize( $pause ) ) );
		try {
			self::assertSame( 1, $inserted );
			self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce, 'production' ) );
		} finally {
			if ( 1 === $inserted ) {
				$other->delete( $wpdb->options, $option );
			}
			$other->close();
		}
		$where = array( 'event_id' => $this->id );
		$wpdb->update( $this->table, array( 'payload' => $original['payload'] . ' ' ), $where );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $this->nonce( 'production' ), 'production' ) );
		self::assertSame( $original['payload'] . ' ', $this->row()['payload'] );
		$wpdb->update( $this->table, $original, $where );
		self::assertSame( array(), $this->audits() );
		$this->submit_production_form( 'replay_delivery', 'replay_', $nonce );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce, 'production' ) );
		$row = $this->row();
		self::assertSame( 'pending', $row['state'] );
		self::assertSame( '0', $row['attempts'] );
		self::assertSame( $original['destination'], $row['destination'] );
		self::assertSame( $original['payload'], $row['payload'] );
		self::assertCount( 1, $this->audits() );
		$audit = json_decode( $this->audits()[0], true );
		self::assertSame( 'production', $audit['environment'] );
		self::assertSame( 503, $audit['last_status'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_locked_production_recovery_requires_explicit_environment_and_current_paused_selection(): void {
		global $wpdb;
		$this->destination = 'production-' . wp_generate_uuid4();
		$this->id = $this->production_event( $this->destination, 'error' );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		sharepoint_fixture( 'enabled', $this->destination, 'production' );
		$GLOBALS['registration_config']['environments']['production']['sharepoint']['source'] = 'production-invoice';
		self::assertStringNotContainsString( 'nonce_' . $this->id, $this->screen( 'production' ) );
		$selection = array( 'state' => 'paused', 'destination' => $this->destination );
		$option = 'onz_payments_sharepoint_production';
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			self::assertTrue( add_option( $option, $selection ) );
			self::assertSame( 1, preg_match( '/name="nonce_' . $this->id . '" value="([^"]+)"/', $this->screen( 'production' ), $matches ) );
			self::assertFalse( DeliveryRecovery::recover( $this->id, $matches[1] ) );
			$where = array( 'option_name' => $option );
			self::assertSame( 1, $other->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'state' => 'off' ) + $selection ) ), $where ) );
			self::assertFalse( DeliveryRecovery::recover( $this->id, $matches[1], 'production' ) );
			self::assertSame( 1, $other->update( $wpdb->options, array( 'option_value' => maybe_serialize( $selection ) ), $where ) );
			$this->submit_production_form( 'recover_delivery', 'nonce_', $matches[1] );
			self::assertSame( 'production', $this->row()['environment'] );
			self::assertSame( 'pending', $this->row()['state'] );
			self::assertTrue( wp_is_uuid( json_decode( $this->row()['payload'], true )['request_id'], 4 ) );
		} finally {
			$other->close();
			delete_option( $option );
		}
	}

	public function test_replay_audits_each_failure_once_and_leaves_sending_to_worker(): void {
		global $wpdb;
		$original = $this->failure();
		$nonce = $this->nonce();
		self::assertNotFalse( has_action( 'admin_post_onz_payments_replay_delivery', array( DeliveryRecovery::class, 'post_replay' ) ) );
		self::assertTrue( DeliveryRecovery::replay( $this->id, $nonce ) );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
		self::assertSame( 'pending', $this->row()['state'] );
		self::assertSame( '0', $this->row()['attempts'] );
		$audit = $this->audits();
		self::assertCount( 1, $audit );
		self::assertStringNotContainsString( 'private', $audit[0] );
		$record = json_decode( $audit[0], true );
		self::assertSame( get_current_user_id(), $record['actor'] );
		self::assertSame( $this->destination, $record['destination'] );
		self::assertSame( 409, $record['last_status'] );
		self::assertSame( 1, $record['attempts'] );
		self::assertNotEmpty( $record['replayed_at'] );

		Worker::dispatch( static fn() => array( 'status' => 409, 'retry_after' => null ) );
		// Even identical failures within the same second must require a fresh form.
		$wpdb->update( $this->table, $original, array( 'event_id' => $this->id ) );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
		self::assertTrue( DeliveryRecovery::replay( $this->id, $this->nonce() ) );
		$sent = array();
		Worker::dispatch( static function ( $job ) use ( &$sent ) {
			$sent[] = $job;
			return array( 'status' => 200, 'retry_after' => null );
		} );
		self::assertSame( array( array( 'event_id' => $this->id, 'environment' => 'sandbox', 'source' => 'invoice',
			'destination' => $this->destination, 'payload' => $original['payload'] ) ), $sent );
		self::assertSame( 'delivered', $this->row()['state'] );
		self::assertCount( 2, $this->audits() );
	}

	public function test_rechecks_staff_binding_body_and_unleased_failure(): void {
		global $wpdb;
		$original = $this->failure();
		$nonce = $this->nonce();
		self::assertFalse( DeliveryRecovery::replay( $this->id, 'bad' ) );
		$admin = get_current_user_id();
		wp_set_current_user( 0 );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
		wp_set_current_user( $admin );
		$module = &$GLOBALS['registration_config']['environments']['sandbox']['sharepoint'];
		$saved = $module;
		foreach ( array( array( 'state' => 'off' ), array( 'state' => 'paused' ), array( 'source' => 'local' ),
			array( 'destination' => 'different' ), array( 'fields' => array_merge( $saved['fields'], array( 'provider' ) ) ) ) as $change ) {
			$module = $change + $saved;
			self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
		}
		$module = $saved;
		foreach ( array( array( 'environment' => 'production' ), array( 'state' => 'delivered' ), array( 'state' => 'pending' ),
			array( 'state' => 'retry' ), array( 'state' => 'blocked' ), array( 'payload' => '{}' ),
			array( 'attempts' => '5' ), array( 'locked_until' => '2099-01-01 00:00:00' ), array( 'worker_id' => wp_generate_uuid4() ) ) as $change ) {
			$wpdb->update( $this->table, $change + $original, array( 'event_id' => $this->id ) );
			self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
			self::assertSame( array_replace( $original, $change ), $this->row() );
		}
		self::assertSame( array(), $this->audits() );
	}

	public function test_replay_rejects_a_pause_committed_outside_the_request_cache(): void {
		global $wpdb;
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => 'https://flow.example.test/synthetic', 'secret' => 'fixture-only' );
		$selection = array( 'state' => 'enabled', 'destination' => $this->destination );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			self::assertTrue( add_option( SharePointConfig::OPTION, $selection ) );
			$original = $this->failure();
			$nonce = $this->nonce();
			$selection['state'] = 'paused';
			self::assertSame( 1, $other->update( $wpdb->options, array( 'option_value' => maybe_serialize( $selection ) ),
				array( 'option_name' => SharePointConfig::OPTION ) ) );
			self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
			self::assertSame( $original, $this->row() );
			self::assertSame( array(), $this->audits() );
		} finally {
			$other->close();
			delete_option( SharePointConfig::OPTION );
		}
	}

	public function test_even_a_fresh_form_cannot_authorize_changed_receipt_bytes_or_fields(): void {
		global $wpdb;
		$original = $this->failure();
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint']['fields'][] = 'provider';
		self::assertFalse( DeliveryRecovery::replay( $this->id, $this->nonce() ) );
		sharepoint_fixture( 'enabled', $this->destination );
		$wpdb->update( $this->table, array( 'payload' => $original['payload'] . ' ' ), array( 'event_id' => $this->id ) );
		self::assertFalse( DeliveryRecovery::replay( $this->id, $this->nonce() ) );
		self::assertSame( 'failed', $this->row()['state'] );
		self::assertSame( array(), $this->audits() );
	}

	public function test_admin_action_rejects_get_production_and_malformed_requests(): void {
		$original = $this->failure();
		$name = 'replay_' . $this->id;
		$form = array( 'event_id' => $this->id, 'environment' => 'sandbox', $name => $this->nonce() );
		$before = $_POST;
		$method = $_SERVER['REQUEST_METHOD'] ?? null;
		$deny = static fn() => static function ( $message, $title, $args ): never {
			throw new \RuntimeException( $message, $args['response'] );
		};
		add_filter( 'wp_die_handler', $deny );
		try {
			foreach ( array( array( 'GET', $form ), array( 'POST', array( 'environment' => 'production' ) + $form ),
				array( 'POST', array( 'environment' => array() ) + $form ), array( 'POST', array_diff_key( $form, array( 'environment' => '' ) ) ),
				array( 'POST', array( $name => array() ) + $form ), array( 'POST', array( 'event_id' => array() ) + $form ) ) as $case ) {
				[ $_SERVER['REQUEST_METHOD'], $_POST ] = $case;
				try {
					DeliveryRecovery::post_replay();
					self::fail( 'Expected rejected replay' );
				} catch ( \RuntimeException $error ) {
					self::assertSame( 403, $error->getCode() );
				}
			}
		} finally {
			remove_filter( 'wp_die_handler', $deny );
			$_POST = $before;
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
		}
		self::assertSame( $original, $this->row() );
		self::assertSame( array(), $this->audits() );
	}

	public function test_failed_update_rolls_back_audit_and_preserves_exhausted_failure(): void {
		global $wpdb;
		$this->failure();
		$wpdb->update( $this->table, array( 'attempts' => 5, 'last_status' => 503 ), array( 'event_id' => $this->id ) );
		$original = $this->row();
		$nonce = $this->nonce();
		$trigger = 'replay_' . str_replace( '-', '', $this->id );
		self::assertNotFalse( $wpdb->query( $wpdb->prepare(
			"CREATE TRIGGER %i BEFORE UPDATE ON %i FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture write failure'",
			$trigger, $this->table
		) ) );
		try {
			self::assertFalse( DeliveryRecovery::replay( $this->id, $nonce ) );
			self::assertSame( $original, $this->row() );
			self::assertSame( array(), $this->audits() );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER %i', $trigger ) );
		}
		self::assertTrue( DeliveryRecovery::replay( $this->id, $nonce ) );
		Worker::dispatch( static fn() => array( 'status' => 503, 'retry_after' => null ) );
		self::assertSame( 'retry', $this->row()['state'] );
		self::assertSame( '1', $this->row()['attempts'] );
	}
}
