<?php

use Onzite\Payments\Admin\HealthPage;
use Onzite\Payments\Operations\Health;
use Onzite\Payments\Operations\Monitor;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/checkout-fixture.php';

final class OrderSeriesWarningTest extends TestCase {
	private string $original;
	private string $prefix;
	private int $user;
	private array $saved = array();

	protected function setUp(): void {
		global $wpdb;
		$this->user = get_current_user_id();
		$this->original = $wpdb->prefix;
		checkout_fixture();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$wpdb->prefix = 'serieswarn_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix = $wpdb->prefix . 'onz_payments_';
		foreach ( array( 'onz_payments_schema_version', Monitor::ALERTS, 'onz_payments_heartbeat_delivery',
			'onz_payments_heartbeat_local', 'onz_payments_heartbeat_monitor' ) as $key ) {
			$this->saved[ $key ] = get_option( $key );
		}
		fresh_payments_install();
		delete_option( Monitor::ALERTS );
		foreach ( array( 'delivery', 'local', 'monitor' ) as $worker ) {
			Health::heartbeat( $worker );
		}
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		foreach ( $this->saved as $key => $value ) {
			false === $value ? delete_option( $key ) : update_option( $key, $value, false );
		}
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( $this->user );
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events',
			'payments', 'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
	}

	private function html( string $method ): string {
		ob_start();
		try {
			HealthPage::$method();
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_missing_unique_key_warns_only_administrators_and_clears_after_repair_without_a_scan(): void {
		global $wpdb;
		$series = $this->prefix . 'order_series';
		self::assertSame( '', $this->html( 'notice' ) );
		self::assertSame( 1, $wpdb->update( $series, array( 'next_suffix' => 52384719 ), array( 'environment' => 'sandbox' ) ) );
		self::assertNotFalse( $wpdb->query( "ALTER TABLE $series DROP PRIMARY KEY" ) );
		self::assertTrue( Health::binary_keys() );
		foreach ( array( 'notice', 'render' ) as $method ) {
			$html = $this->html( $method );
			self::assertStringContainsString( 'order series', $html );
			self::assertStringContainsString( 'blocked', $html );
			self::assertStringContainsString( 'reconcile', $html );
			self::assertStringNotContainsString( 'No current alerts', $html );
			foreach ( array( $series, '52384719', '999000123', 'synthetic1234567' ) as $private ) {
				self::assertStringNotContainsString( $private, $html );
			}
		}
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		self::assertSame( '', $this->html( 'notice' ) );
		self::assertSame( '', $this->html( 'render' ) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertNotFalse( $wpdb->query( "ALTER TABLE $series ADD PRIMARY KEY (environment)" ) );
		self::assertSame( '', $this->html( 'notice' ) );
		self::assertStringNotContainsString( 'blocked', $this->html( 'render' ) );
		self::assertSame( '52384719', $wpdb->get_var( "SELECT next_suffix FROM $series WHERE environment = 'sandbox'" ) );
	}

	public function test_incomplete_upgrade_warns_about_callback_recovery_without_assuming_the_cause(): void {
		global $wpdb;
		update_option( 'onz_payments_schema_version', Schema::VERSION - 1 );
		self::assertNotFalse( $wpdb->query( "DROP TABLE {$this->prefix}order_series" ) );
		foreach ( array( 'notice', 'render' ) as $method ) {
			$html = $this->html( $method );
			self::assertStringContainsString( 'upgrade', $html );
			self::assertStringContainsString( 'blocked', $html );
			self::assertStringContainsString( 'callback', $html );
			self::assertStringContainsString( 'reconcile', $html );
			self::assertStringNotContainsString( 'order series', $html );
			self::assertStringNotContainsString( $this->prefix, $html );
		}
	}
}
