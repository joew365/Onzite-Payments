<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Payments\ReceiptStore;
use Onzite\Payments\Requests\RequestService;

/** Seed a separate synthetic verified invoice without starting a production checkout. */
trait ProductionRecoveryFixture {
	private function production_event( string $destination, string $state = 'failed' ): string {
		global $wpdb;
		$prefix = $wpdb->prefix . 'onz_payments_';
		$config = &$GLOBALS['registration_config'];
		$config['sources']['production-invoice'] = array( 'environment' => 'production' ) + $config['sources']['invoice'];
		$config['production_sharepoint_origin'] = 'https://example.test';
		$config['production_sharepoint_enabled'] = true;
		$config['environments']['production'] = array(
			'merchant_limit' => 99999999, 'active_key' => 'first', 'keys' => array( 'first' => random_bytes( 32 ) ),
			'sharepoint_destinations' => array( $destination => array(
				'url' => 'https://production.example.test/synthetic', 'secret' => bin2hex( random_bytes( 32 ) ),
			) ),
		);
		sharepoint_fixture( 'enabled', $destination, 'production' );
		$module = &$config['environments']['production']['sharepoint'];
		$module['source'] = 'production-invoice';
		wp_set_current_user( $config['sources']['production-invoice']['user_id'] );
		$terms = registration_terms();
		$request = ( new RequestService() )->register( 'production-invoice', 'rest', $terms );
		self::assertIsArray( $request );
		$attempt = array(
			'attempt_id' => wp_generate_uuid4(), 'request_id' => $request['receipt']['request_id'], 'generation' => 1,
			'payer_digest' => str_repeat( 'a', 64 ), 'reference' => $terms['reference'], 'amount_cents' => 1250,
			'currency' => 'EUR', 'locale' => 'en', 'email' => '', 'customer_comment' => "Å\n15% private",
			'acknowledgement' => '{}', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'state' => 'verified',
			'provider' => 'redsys', 'environment' => 'production', 'merchant' => '999000123', 'terminal' => '1',
			'key_id' => 'fixture-v1', 'signature_version' => 'HMAC_SHA512_V2', 'merchant_order' => '0012' . random_int( 10000000, 99999999 ),
		);
		$payment = array( 'payment_id' => wp_generate_uuid4(), 'attempt_id' => $attempt['attempt_id'], 'sale_key' => 'test',
			'authorization_code' => null, 'verified_at' => gmdate( 'Y-m-d H:i:s' ) );
		$id = wp_generate_uuid4();
		self::assertSame( 1, $wpdb->insert( $prefix . 'attempts', $attempt ) );
		self::assertSame( 1, $wpdb->insert( $prefix . 'payments', $payment ) );
		self::assertSame( 1, $wpdb->insert( $prefix . 'events', array( 'event_id' => $id, 'payment_id' => $payment['payment_id'] ) ) );
		$event = ReceiptStore::event( $attempt + $payment + array(
			'event_id' => $id, 'source' => 'production-invoice', 'source_request_id' => $terms['source_request_id'],
		) );
		if ( 'error' === $state ) {
			$module['fields'] = array();
		}
		self::assertSame( 'error' !== $state, Outbox::enqueue( $wpdb->dbh, $event, $attempt['customer_comment'], $config ) );
		if ( 'failed' === $state ) {
			self::assertSame( 1, $wpdb->update( $prefix . 'deliveries', array( 'state' => 'failed', 'attempts' => 5,
				'last_status' => 503, 'available_at' => '1999-01-01 00:00:00' ), array( 'event_id' => $id ) ) );
		}
		wp_set_current_user( 0 );
		return $id;
	}
}
