<?php

use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Providers\Redsys\Mode;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/checkout-fixture.php';

final class InstallUpgradeTest extends TestCase {
	public function test_schema_11_upgrade_preserves_pending_order_and_recovery_pause_on_repeat(): void {
		global $wpdb;
		$original = $wpdb->prefix;
		$version = get_option( 'onz_payments_schema_version' );
		$user = get_current_user_id();
		checkout_fixture();
		$wpdb->prefix = 'upgrade_' . bin2hex( random_bytes( 5 ) ) . '_';
		$prefix = $wpdb->prefix . 'onz_payments_';
		try {
			fresh_payments_install();
			$terms = registration_terms();
			$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
			$url = registration_config()['checkout_url'];
			$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
			$jar = array( $cookie['name'] => $cookie['value'] );
			$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
			$form = array( 'submission' => $view['submission'], 'email' => 'payer@example.test', 'ack' => '1' );
			self::assertArrayHasKey( 'handoff', Page::resolve( 'POST', true, $query, $jar, $url, $form ) );
			$pending = $wpdb->get_results( "SELECT * FROM {$prefix}attempts", ARRAY_A );
			self::assertCount( 1, $pending );
			self::assertSame( 'pending', $pending[0]['state'] );
			self::assertSame( '772000000001', $pending[0]['merchant_order'] );

			wp_set_current_user( registration_user( 'fixture-admin' ) );
			self::assertTrue( OrderRecovery::apply( array(
				'operation' => 'pause', 'reference' => 'BANK-123',
				'nonce_pause' => wp_create_nonce( OrderRecovery::nonce_action( OrderRecovery::review(), 'pause' ) ),
			) ) );
			$audit = $wpdb->get_results( "SELECT * FROM {$prefix}order_recovery ORDER BY id", ARRAY_A );

			// Schema 11 already had recovery history but no mode audit table.
			self::assertNotFalse( $wpdb->query( "DROP TABLE {$prefix}redsys_mode" ) );
			self::assertNotFalse( $wpdb->query( "DROP TABLE IF EXISTS {$prefix}order_series" ) );
			update_option( 'onz_payments_schema_version', 11 );
			self::assertNull( OrderRecovery::review() );
			foreach ( array( 'upgrade', 'upgrade', 'install' ) as $action ) {
				Schema::$action();
				self::assertSame( Schema::VERSION, (int) get_option( 'onz_payments_schema_version' ) );
				self::assertSame( 'sandbox', Mode::current()['environment'] );
				self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}redsys_mode" ) );
				self::assertSame( $audit, $wpdb->get_results( "SELECT * FROM {$prefix}order_recovery ORDER BY id", ARRAY_A ) );
				self::assertTrue( OrderRecovery::review()['paused'] );
				self::assertSame( 'pending', Page::resolve( 'POST', true, $query, $jar, $url, $form )['view']['access_status'] );
				self::assertSame( $pending, $wpdb->get_results( "SELECT * FROM {$prefix}attempts", ARRAY_A ) );
			}
		} finally {
			$wpdb->prefix = $original;
			update_option( 'onz_payments_schema_version', $version );
			remove_filter( 'onz_payments_registration_config', 'registration_config' );
			wp_set_current_user( $user );
			foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events',
				'payments', 'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $prefix . $suffix ) );
			}
		}
	}
}
