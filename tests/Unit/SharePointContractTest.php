<?php
namespace Onzite\Payments\Delivery;

use PHPUnit\Framework\TestCase;

final class SharePointContractTest extends TestCase {
	private function document( string $name, string $environment = 'sandbox' ): array {
		$file = dirname( __DIR__, 2 ) . "/docs/payment-verified.$environment.$name.json";
		self::assertFileExists( $file );
		return json_decode( file_get_contents( $file ), true, flags: JSON_THROW_ON_ERROR );
	}

	public function test_example_and_schema_match_minimum_and_extended_outbox_bindings(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Delivery/Outbox.php';
		$schema = $this->document( 'schema' );
		$required = $schema['required'];
		$all = array_keys( $schema['properties'] );
		self::assertEqualsCanonicalizing( $required, array_keys( $this->document( 'example' ) ) );
		self::assertEqualsCanonicalizing(
			array( 'attempt_id', 'request_id', 'source', 'source_request_id', 'provider', 'provider_transaction_id' ),
			array_values( array_diff( $all, $required ) )
		);
		self::assertFalse( $schema['additionalProperties'] );

		$config = array( 'sources' => array( 'invoice' => array( 'transport' => 'rest', 'environment' => 'sandbox' ) ) );
		$module = array( 'state' => 'enabled', 'source' => 'invoice', 'destination' => 'inbox' );
		foreach ( array( $required, $all ) as $fields ) {
			$config['environments']['sandbox']['sharepoint'] = $module + array( 'fields' => $fields );
			self::assertNotNull( Outbox::binding( 'sandbox', $config ) );
		}
		foreach ( $required as $field ) {
			$config['environments']['sandbox']['sharepoint']['fields'] = array_values( array_diff( $all, array( $field ) ) );
			self::assertNull( Outbox::binding( 'sandbox', $config ), $field );
		}
	}

	public function test_production_requires_the_registered_obligation_even_with_a_shared_reference(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Delivery/Outbox.php';
		$config = array( 'sources' => array( 'invoice' => array( 'transport' => 'rest', 'environment' => 'production' ) ) );
		$module = array( 'state' => 'paused', 'source' => 'invoice', 'destination' => 'production-inbox',
			'fields' => $this->document( 'schema' )['required'] );
		$config['environments']['production']['sharepoint'] = $module;
		self::assertNull( Outbox::binding( 'production', $config, $reason ) );
		self::assertSame( 'invalid fields', $reason );
		$config['environments']['production']['sharepoint']['fields'][] = 'request_id';
		self::assertNotNull( Outbox::binding( 'production', $config ) );
	}

	public function test_receiver_examples_distinguish_the_two_environments_and_obligation_requirements(): void {
		$production = $this->document( 'schema', 'production' );
		$event = $this->document( 'example', 'production' );
		self::assertSame( 'production', $event['environment'] );
		self::assertSame( array( 'production' ), $production['properties']['environment']['enum'] );
		self::assertSame( array( 'sandbox' ), $this->document( 'schema' )['properties']['environment']['enum'] );
		self::assertFalse( $production['additionalProperties'] );
		self::assertEqualsCanonicalizing( array_merge( $this->document( 'schema' )['required'], array( 'request_id' ) ), $production['required'] );
		self::assertEqualsCanonicalizing( $production['required'], array_keys( $event ) );
		self::assertMatchesRegularExpression( '~' . $production['properties']['request_id']['pattern'] . '~D', $event['request_id'] );
	}

	public function test_schema_distinguishes_blank_text_null_dates_and_integer_cents(): void {
		$fields = $this->document( 'schema' )['properties'];
		$example = $this->document( 'example' );
		self::assertSame( 99999999, $fields['amount_cents']['maximum'] ?? null );
		self::assertSame( '', $example['customer_comment'] );
		self::assertSame( 'string', $fields['customer_comment']['type'] );
		foreach ( array( 'customer_comment', 'authorization_code', 'provider_transaction_id' ) as $key ) {
			self::assertSame( 0, $fields[ $key ]['minLength'] ?? 0 );
		}
		foreach ( array( 'paid_at', 'authorization_code', 'provider_transaction_id' ) as $key ) {
			self::assertEqualsCanonicalizing( array( 'string', 'null' ), $fields[ $key ]['type'] );
		}
		self::assertSame( 'string', $fields['verified_at']['type'] );
		foreach ( array( 'paid_at', 'verified_at', 'merchant_order', 'event_id', 'payment_id', 'reference' ) as $key ) {
			$pattern = '~' . $fields[ $key ]['pattern'] . '~D';
			self::assertMatchesRegularExpression( $pattern, $example[ $key ] );
			self::assertDoesNotMatchRegularExpression( $pattern, '', $key );
		}
		self::assertSame( 'integer', $fields['amount_cents']['type'] );
		self::assertSame( 1, $fields['amount_cents']['minimum'] );
		self::assertSame( 123445, $example['amount_cents'] );
	}
}
