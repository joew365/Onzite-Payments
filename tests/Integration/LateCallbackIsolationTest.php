<?php
use Onzite\Payments\Providers\Redsys\Mode;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class LateCallbackIsolationTest extends TestCase {
	private const SALE = array(
		'Ds_Order' => '001200000001', 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
		'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000',
	);
	private const PRODUCTION_ROUTE = 'production/999000123/1';
	private string $original;
	private string $prefix;
	private array $warnings;

	protected function setUp(): void {
		global $wpdb;
		verification_fixture();
		$this->original = $wpdb->prefix;
		$wpdb->prefix = 'late_' . bin2hex( random_bytes( 5 ) ) . '_';
		$this->prefix = $wpdb->prefix . 'onz_payments_';
		fresh_payments_install();
		foreach ( array( 'onz_payments_redsys_rejected', 'onz_payments_redsys_rejected_production' ) as $option ) {
			$this->warnings[ $option ] = get_option( $option );
		}
		$config = &$GLOBALS['registration_config'];
		$config['environments']['production'] = $config['environments']['sandbox'];
		$config['environments']['production']['keys']['first'] = random_bytes( 32 );
		$config['environments']['production']['redsys']['secret'] = 'synthetic-second';

		// Model two restored orders with identical public identifiers. Never start a production checkout.
		foreach ( array( 'production', 'sandbox' ) as $env ) {
			$config['sources']['invoice']['environment'] = $env;
			$request = registration_post( registration_terms() )->get_data();
			self::assertSame( 1, $wpdb->insert( $this->prefix . 'attempts', array(
				'attempt_id' => wp_generate_uuid4(), 'request_id' => $request['request_id'], 'generation' => 1,
				'payer_digest' => str_repeat( 'a', 64 ), 'reference' => 'Invoice 1', 'amount_cents' => 1250,
				'currency' => 'EUR', 'locale' => 'en', 'email' => '', 'customer_comment' => $env,
				'acknowledgement' => '{}', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'state' => 'pending',
				'provider' => 'redsys', 'environment' => $env, 'merchant' => '999000123', 'terminal' => '1',
				'key_id' => 'fixture-v1', 'signature_version' => 'HMAC_SHA512_V2', 'merchant_order' => self::SALE['Ds_Order'],
			) ) );
		}
		sharepoint_fixture( 'paused' );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->prefix = $this->original;
		foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events',
			'payments', 'evidence', 'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->prefix . $suffix ) );
		}
		foreach ( $this->warnings as $option => $value ) {
			false === $value ? delete_option( $option ) : update_option( $option, $value );
		}
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function restored_mode( string $env ): void {
		global $wpdb;
		self::assertSame( 1, $wpdb->insert( $this->prefix . 'redsys_mode', array(
			'actor' => 1, 'revision' => wp_generate_uuid4(), 'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'previous_mode' => Mode::current()['environment'], 'environment' => $env, 'merchant' => '999000123',
			'terminal' => '1', 'order_prefix' => '0012', 'binding' => str_repeat( 'a', 64 ),
		) ) );
		self::assertSame( $env, Mode::current()['environment'] );
	}

	public function test_paused_production_delivery_retains_the_original_request_after_checkout_switch(): void {
		global $wpdb;
		$this->restored_mode( 'sandbox' );
		$GLOBALS['registration_config']['sources']['invoice']['environment'] = 'production';
		sharepoint_fixture( 'paused', 'fixture-live', 'production' );
		$request = $wpdb->get_var( "SELECT request_id FROM {$this->prefix}attempts WHERE environment = 'production'" );
		$fields = verification_fields( self::SALE );
		$key = openssl_encrypt( self::SALE['Ds_Order'], 'aes-128-cbc', 'synthetic-second', 0, str_repeat( "\0", 16 ) );
		$fields['Ds_Signature'] = base64_encode( hash_hmac( 'sha512', $fields['Ds_MerchantParameters'], $key, true ) );
		self::assertSame( 200, verification_post( $fields, self::PRODUCTION_ROUTE )->get_status() );
		self::assertSame( 200, verification_post( $fields, self::PRODUCTION_ROUTE )->get_status() );
		$rows = $wpdb->get_results( "SELECT environment, destination, payload FROM {$this->prefix}deliveries" );
		self::assertCount( 1, $rows );
		self::assertSame( 'production', $rows[0]->environment );
		self::assertSame( 'fixture-live', $rows[0]->destination );
		$body = json_decode( $rows[0]->payload, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( $request, $body['request_id'] );
		self::assertSame( 'production', $body['environment'] );
		self::assertSame( self::SALE['Ds_Order'], $body['merchant_order'] );
	}

	public function test_late_sales_and_replays_follow_stored_credentials_across_switches(): void {
		global $wpdb;
		$sandbox = verification_fields( self::SALE );
		$production = $sandbox;
		$key = openssl_encrypt( self::SALE['Ds_Order'], 'aes-128-cbc', 'synthetic-second', 0, str_repeat( "\0", 16 ) );
		$production['Ds_Signature'] = base64_encode( hash_hmac( 'sha512', $production['Ds_MerchantParameters'], $key, true ) );
		$this->restored_mode( 'production' );
		self::assertSame( 403, verification_post( $sandbox, self::PRODUCTION_ROUTE )->get_status() );
		self::assertSame( 403, verification_post( $production )->get_status() );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}evidence" ) );
		self::assertSame( 200, verification_post( $sandbox )->get_status() );
		self::assertSame( 'pending', $wpdb->get_var( "SELECT state FROM {$this->prefix}attempts WHERE environment = 'production'" ) );

		$this->restored_mode( 'sandbox' );
		$env = &$GLOBALS['registration_config']['environments']['production'];
		$env['redsys_retained_terminals']['999000123/1'] = array( 'key_id' => 'new', 'secret' => 'rotated-fixture' ) + $env['redsys'];
		unset( $env['redsys'] );
		self::assertSame( 503, verification_post( $production, self::PRODUCTION_ROUTE )->get_status() );
		$env['redsys_retained_terminals']['999000123/1']['retained_keys']['fixture-v1'] = 'synthetic-second';
		self::assertSame( 200, verification_post( $production, self::PRODUCTION_ROUTE )->get_status() );
		self::assertSame( 200, verification_post( $sandbox )->get_status() );
		self::assertSame( 200, verification_post( $production, self::PRODUCTION_ROUTE )->get_status() );
		self::assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}evidence" ) );
		self::assertSame( array( 'production', 'sandbox' ), $wpdb->get_col(
			"SELECT a.environment FROM {$this->prefix}attempts a JOIN {$this->prefix}payments p USING (attempt_id)
			JOIN {$this->prefix}events e USING (payment_id) WHERE a.state = 'verified' ORDER BY a.environment"
		) );
		self::assertSame( array( 'sandbox' ), $wpdb->get_col(
			"SELECT a.environment FROM {$this->prefix}deliveries d JOIN {$this->prefix}events e USING (event_id)
			JOIN {$this->prefix}payments p USING (payment_id) JOIN {$this->prefix}attempts a USING (attempt_id)"
		) );
	}

	public function test_sandbox_signature_cannot_credit_production_when_effective_keys_overlap(): void {
		global $wpdb;
		// V2 uses only the first 16 bytes, even though the configured strings differ.
		$GLOBALS['registration_config']['environments']['production']['redsys']['secret'] = 'synthetic1234567-production';
		$response = verification_post( verification_fields( self::SALE ), self::PRODUCTION_ROUTE );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}payments" ) );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}events" ) );
		self::assertSame( 503, $response->get_status() );
	}

	public function test_numeric_key_id_requires_a_retained_key_map(): void {
		global $wpdb;
		self::assertSame( 1, $wpdb->update( $this->prefix . 'attempts', array( 'key_id' => '1' ), array( 'environment' => 'sandbox' ) ) );
		$terminal = &$GLOBALS['registration_config']['environments']['sandbox']['redsys'];
		$terminal['secret'] = 'rotated-fixture';
		$terminal['retained_keys'] = 'invalid-map';
		$fields = verification_fields( self::SALE );
		self::assertSame( 503, verification_post( $fields )->get_status() );
		self::assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}evidence" ) );
		self::assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}attempts WHERE state = 'pending'" ) );

		$terminal['retained_keys'] = array( '1' => 'synthetic1234567' );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		self::assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}payments" ) );
	}

	public static function overlapping_credentials(): array {
		return array(
			'production current key' => array( 'sandbox', 'current' ),
			'sandbox rotated key' => array( 'production', 'rotated' ),
			'production retained terminal' => array( 'sandbox', 'terminal' ),
			'sandbox retained terminal and rotated key' => array( 'production', 'both' ),
		);
	}

	#[DataProvider( 'overlapping_credentials' )]
	public function test_ambiguous_retained_attempt_stays_pending_without_evidence_or_work( string $target, string $kind ): void {
		global $wpdb;
		$other = 'sandbox' === $target ? 'production' : 'sandbox';
		$env = &$GLOBALS['registration_config']['environments'];
		$original = $env[ $target ]['redsys'];
		$env[ $target ]['redsys'] = array( 'secret' => 'new-target-secret', 'key_id' => 'new',
			'retained_keys' => array( 'fixture-v1' => 'synthetic1234567' ) ) + $original;
		$conflict = in_array( $kind, array( 'rotated', 'both' ), true )
			? array( 'secret' => 'different-current', 'retained_keys' => array( 'another-id' => 'synthetic1234567-old' ) )
			: array( 'secret' => 'synthetic1234567' );
		$env[ $other ]['redsys']['secret'] = 'other-environment';
		if ( in_array( $kind, array( 'terminal', 'both' ), true ) ) {
			$env[ $other ]['redsys_retained_terminals']['999000124/040'] =
				$conflict + array( 'merchant' => '999000124', 'terminal' => '040' ) + $original;
		} else {
			$env[ $other ]['redsys'] = $conflict + $original;
		}
		$route = $target . '/999000123/1';
		$fields = verification_fields( self::SALE );
		self::assertSame( 503, verification_post( $fields, $route )->get_status() );
		self::assertSame( 503, verification_post( $fields, $route )->get_status() );
		self::assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}attempts WHERE state = 'pending'" ) );
		foreach ( array( 'evidence', 'payments', 'events', 'deliveries', 'delivery_errors', 'local_actions' ) as $table ) {
			self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->prefix . $table ) ), $table );
		}
	}

	public function test_unrelated_retained_key_overlap_does_not_block_a_distinct_pinned_key(): void {
		global $wpdb;
		foreach ( array( 'sandbox', 'production' ) as $env ) {
			$GLOBALS['registration_config']['environments'][ $env ]['redsys']['retained_keys']['old'] = 'old-shared-key';
		}
		self::assertSame( 200, verification_post( verification_fields( self::SALE ) )->get_status() );
		self::assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->prefix}payments" ) );
	}
}
