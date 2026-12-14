<?php

use PHPUnit\Framework\TestCase;

/** Keep the entire MCP surface explicit, including capability checks after discovery. */
final class AbilityBoundaryTest extends TestCase {
	public function test_failing_capability_filters_never_expose_internal_errors(): void {
		$previous = get_current_user_id();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		try {
			foreach ( array( 'list-languages' => array(), 'delivery-status' => array( 'environment' => 'sandbox' ) ) as $name => $input ) {
				$ability = wp_get_ability( 'onzite-payments/' . $name );
				foreach ( array( 1, 2 ) as $fail_at ) {
					$calls = 0;
					$fail = static function ( $caps, $needed ) use ( &$calls, $fail_at ) {
						if ( in_array( 'manage_options', $needed, true ) && ++$calls === $fail_at ) {
							throw new RuntimeException( 'private capability details' );
						}
						return $caps;
					};
					add_filter( 'user_has_cap', $fail, 10, 2 );
					try {
						$result = $ability->execute( $input );
						self::assertSame( $fail_at, $calls );
						self::assertInstanceOf( WP_Error::class, $result );
						self::assertStringNotContainsString( 'private capability details', $result->get_error_message() );
					} finally {
						remove_filter( 'user_has_cap', $fail );
					}
				}
			}
		} finally {
			wp_set_current_user( $previous );
		}
	}

	public function test_translation_errors_do_not_publish_exception_messages_from_site_filters(): void {
		$previous = get_current_user_id();
		$unavailable = static function (): never {
			throw new RuntimeException( 'private fixture detail' );
		};
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		add_filter( 'pre_option_onz_payments_checkout_texts', $unavailable );
		try {
			$result = wp_get_ability( 'onzite-payments/list-languages' )->execute( array() );
			self::assertInstanceOf( WP_Error::class, $result );
			self::assertStringNotContainsString( 'private fixture detail', $result->get_error_message() );
		} finally {
			remove_filter( 'pre_option_onz_payments_checkout_texts', $unavailable );
			wp_set_current_user( $previous );
		}
	}

	public function test_only_approved_operations_are_exposed_and_anonymous_execution_is_denied(): void {
		$operations = array(
			'list-languages', 'get-translations', 'validate-translations', 'save-translations', 'delete-language',
			'daily-summary', 'payment-exceptions', 'delivery-status',
		);
		$names = array_map( static fn( $name ) => 'onzite-payments/' . $name, $operations );
		$registered = wp_get_abilities( array( 'namespace' => 'onzite-payments' ) );
		self::assertEqualsCanonicalizing( $names, array_keys( $registered ) );
		$previous = get_current_user_id();
		try {
			wp_set_current_user( 0 );
			foreach ( $registered as $name => $ability ) {
				self::assertFalse( $ability->get_meta_item( 'show_in_rest' ), $name );
				self::assertSame( array( 'public' => true ), $ability->get_meta_item( 'mcp' ), $name );
				$write = in_array( $name, array( 'onzite-payments/save-translations', 'onzite-payments/delete-language' ), true );
				$flags = $ability->get_meta_item( 'annotations' );
				self::assertSame( ! $write, $flags['readonly'], $name );
				self::assertSame( $write, $flags['destructive'], $name );
				self::assertFalse( $ability->check_permissions( array() ), $name );
			}
		} finally {
			wp_set_current_user( $previous );
		}
	}
}
