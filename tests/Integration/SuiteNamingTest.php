<?php

use PHPUnit\Framework\TestCase;

final class SuiteNamingTest extends TestCase {
	public function test_activation_uses_only_suite_names_under_the_wordpress_site_prefix(): void {
		global $wpdb;

		self::assertSame( 31, strlen( $wpdb->prefix ) );
		self::assertSame( 13, (int) get_option( 'onz_payments_schema_version' ) );
		self::assertFalse( get_option( 'onzp_schema_version' ) );

		$tables = $wpdb->get_col( 'SHOW TABLES' );
		foreach ( array( 'access_grants', 'attempts', 'deliveries', 'delivery_errors', 'events', 'evidence', 'local_actions', 'order_recovery', 'order_series', 'redsys_mode', 'payments', 'requests', 'start_limits' ) as $suffix ) {
			self::assertContains( $wpdb->prefix . 'onz_payments_' . $suffix, $tables );
			self::assertNotContains( $wpdb->prefix . 'onzp_' . $suffix, $tables );
		}
		self::assertNotContains( $wpdb->prefix . 'onzp_request_access_grants', $tables );

		foreach ( array( 'register_request', 'get_request', 'revoke_request', 'checkout_url' ) as $suffix ) {
			self::assertTrue( function_exists( 'onz_payments_v1_' . $suffix ) );
			self::assertFalse( function_exists( 'onzite_payments_v1_' . $suffix ) );
		}
		self::assertTrue( shortcode_exists( 'onz_payments' ) );
		self::assertFalse( shortcode_exists( 'onzite_payments' ) );
		self::assertSame( 60, wp_get_schedules()['onz_payments_every_minute']['interval'] );
		self::assertNotFalse( has_action( 'onz_payments_dispatch_local_actions' ) );
		self::assertFalse( has_action( 'onzp_dispatch_local_actions' ) );
	}
}
