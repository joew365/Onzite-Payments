<?php

use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\TestCase;

final class TranslationRegistryTest extends TestCase {
	private const REVISION = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
	private const INPUTS = array(
		'list-languages'        => array(),
		'get-translations'      => array( 'language' => 'sv' ),
		'validate-translations' => array( 'language' => 'spa', 'strings' => array( 'title' => 'Pago', 'email' => '' ) ),
		'save-translations'     => array( 'language' => 'es', 'strings' => array( 'title' => 'Pago' ), 'revision' => self::REVISION ),
		'delete-language'       => array( 'language' => 'es', 'confirm' => 'es', 'revision' => self::REVISION ),
	);

	private function ability( string $operation ): WP_Ability {
		$ability = wp_get_ability( 'onzite-payments/' . $operation );
		self::assertInstanceOf( WP_Ability::class, $ability, $operation );
		return $ability;
	}

	public function test_translation_abilities_are_discoverable_by_mcp_and_hidden_from_rest(): void {
		$registered = wp_get_abilities( array( 'namespace' => 'onzite-payments', 'meta' => array( 'mcp' => array( 'public' => true ) ) ) );
		self::assertNotNull( wp_get_ability_category( 'onzite-payments-admin' ) );
		foreach ( array_keys( self::INPUTS ) as $name ) {
			self::assertArrayHasKey( 'onzite-payments/' . $name, $registered );
			$ability = $registered[ 'onzite-payments/' . $name ];
			$write   = in_array( $name, array( 'save-translations', 'delete-language' ), true );
			self::assertSame( 'onzite-payments-admin', $ability->get_category() );
			self::assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
			self::assertSame( array( 'public' => true ), $ability->get_meta_item( 'mcp' ) );
			$annotations = $ability->get_meta_item( 'annotations' );
			self::assertSame( ! $write, $annotations['readonly'], $name );
			self::assertSame( $write, $annotations['destructive'], $name );
			self::assertTrue( $annotations['idempotent'], $name );
		}
	}

	public function test_every_operation_requires_manage_options_at_call_time(): void {
		$previous = get_current_user_id();
		$user     = new WP_User( registration_user( 'translation-registry-' . wp_generate_uuid4() ) );
		$user->set_role( 'editor' );
		try {
			foreach ( self::INPUTS as $operation => $input ) {
				$ability = $this->ability( $operation );
				foreach ( array( 0, $user->ID ) as $id ) {
					wp_set_current_user( $id );
					self::assertFalse( $ability->check_permissions( $input ), $operation );
					$error = $ability->execute( $input );
					self::assertWPErrorCode( 'ability_invalid_permissions', $error );
				}
				wp_get_current_user()->add_cap( 'manage_options' );
				self::assertTrue( $ability->check_permissions( $input ), $operation );
				wp_get_current_user()->remove_cap( 'manage_options' );
			}
		} finally {
			wp_set_current_user( $previous );
			wp_delete_user( $user->ID );
		}
	}

	private static function assertWPErrorCode( string $code, mixed $result ): void {
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( $code, $result->get_error_code() );
	}

	public function test_list_accepts_omitted_or_empty_input(): void {
		$previous = get_current_user_id();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		try {
			$list   = $this->ability( 'list-languages' );
			$result = $list->execute();
			self::assertIsArray( $result );
			self::assertContains( 'sv', array_column( $result['languages'], 'language' ) );
			self::assertSame( $result, $list->execute( array() ) );
			self::assertSame( $result, $list->execute( new stdClass() ) );
			self::assertWPErrorCode( 'ability_invalid_input', $list->execute( '' ) );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	public function test_existing_long_editor_text_is_readable_but_cannot_be_submitted_as_a_patch(): void {
		$previous = get_current_user_id();
		$original = get_option( Texts::OPTION );
		$title    = str_repeat( 'å', 2001 );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		try {
			$strings = array( 'title' => $title );
			update_option( Texts::OPTION, Settings::sanitize( array( 'sv' => $strings ) ) );
			self::assertSame( $title, Texts::overrides()['sv']['title'] );
			$result = $this->ability( 'get-translations' )->execute( array( 'language' => 'sv' ) );
			self::assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			self::assertSame( $title, $result['strings']['title'] );

			$patch = array( 'language' => 'sv', 'strings' => $strings );
			self::assertWPErrorCode( 'ability_invalid_input', $this->ability( 'validate-translations' )->execute( $patch ) );
			$patch['revision'] = $result['revision'];
			self::assertWPErrorCode( 'ability_invalid_input', $this->ability( 'save-translations' )->execute( $patch ) );
		} finally {
			delete_option( Texts::OPTION );
			if ( false !== $original ) {
				update_option( Texts::OPTION, $original );
			}
			wp_set_current_user( $previous );
		}
	}

	public function test_validation_accepts_nested_json_objects_without_losing_the_patch(): void {
		$previous = get_current_user_id();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		try {
			$input  = (object) array( 'language' => 'zzy', 'strings' => (object) array( 'title' => 'Pago' ) );
			$result = $this->ability( 'validate-translations' )->execute( $input );
			self::assertIsArray( $result );
			self::assertSame( 'zzy', $result['language'] );
			self::assertNotContains( 'title', $result['missing'] );
			self::assertContains( 'email', $result['missing'] );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	public function test_only_operation_specific_properties_are_allowed_and_all_are_required(): void {
		$fields = self::INPUTS['save-translations'] + array( 'confirm' => 'es', 'user_id' => 1 );
		foreach ( self::INPUTS as $operation => $input ) {
			$ability = $this->ability( $operation );
			self::assertTrue( $ability->validate_input( $input ), $operation );
			foreach ( array_keys( $input ) as $key ) {
				$partial = $input;
				unset( $partial[ $key ] );
				self::assertWPErrorCode( 'ability_invalid_input', $ability->validate_input( $partial ) );
			}
			foreach ( array_diff_key( $fields, $input ) as $field => $value ) {
				self::assertWPErrorCode( 'ability_invalid_input', $ability->validate_input( $input + array( $field => $value ) ) );
			}
		}
	}

	public function test_input_schemas_reject_malformed_codes_revisions_and_patches(): void {
		$invalid = array(
			'language' => array( 'a', 'abcd', 'ES', 'e1', "es\n", 'es-ES', 12 ),
			'confirm'  => array( 'ES', true, 'e' ),
			'revision' => array( strtoupper( self::REVISION ), substr( self::REVISION, 1 ), self::REVISION . "\n", str_repeat( 'g', 64 ) ),
			'strings'  => array(
				array(), array( 'title' ), array( 'title' => null ), array( 'title' => 123 ),
				array( 'title' => 'Pago', 'policy_url' => '' ), array( 'title' => str_repeat( 'å', 2001 ) ),
			),
		);
		foreach ( self::INPUTS as $operation => $input ) {
			$ability = $this->ability( $operation );
			foreach ( array_intersect_key( $invalid, $input ) as $key => $values ) {
				foreach ( $values as $value ) {
					self::assertWPErrorCode( 'ability_invalid_input', $ability->validate_input( array( $key => $value ) + $input ) );
				}
			}
			if ( isset( $input['strings'] ) ) {
				$input['strings'] = array( 'title' => str_repeat( 'å', 2000 ), 'acknowledge_redsys' => '' );
				self::assertTrue( $ability->validate_input( $input ) );
			}
		}
	}

	public function test_output_schemas_restrict_results_to_checkout_copy_and_status(): void {
		$summary = array( 'language' => 'es', 'revision' => self::REVISION, 'missing' => array( 'email' ) );
		$row     = array( 'language' => 'es', 'bundled' => false, 'translated' => 1, 'total' => 2 );
		$results = array(
			'list-languages'        => array( 'languages' => array( $row ) ),
			'get-translations'      => $summary + array(
				'strings' => array( 'email' => 'Email address', 'title' => 'Pago' ),
				'formats' => array( 'amount_format' => 'es', 'date_format' => 'es' ),
			),
			'validate-translations' => $summary,
			'save-translations'     => $summary,
			'delete-language'       => array( 'language' => 'es', 'deleted' => true ),
		);
		foreach ( $results as $operation => $result ) {
			$schema = $this->ability( $operation )->get_output_schema();
			self::assertTrue( rest_validate_value_from_schema( $result, $schema ), $operation );
			self::assertWPErrorCode( 'rest_additional_properties_forbidden', rest_validate_value_from_schema( $result + array( 'records' => array() ), $schema ) );
			foreach ( array_keys( $result ) as $field ) {
				$partial = $result;
				unset( $partial[ $field ] );
				self::assertWPErrorCode( 'rest_property_required', rest_validate_value_from_schema( $partial, $schema ) );
			}
		}
		$invalid = array(
			'list-languages'        => array( 'languages' => array( $row + array( 'recipient' => 'extra' ) ) ),
			'get-translations'      => array( 'strings' => array( 'policy_url' => 'extra' ) ),
			'validate-translations' => array( 'missing' => array( 'records' ) ),
			'save-translations'     => array( 'revision' => 'old' ),
			'delete-language'       => array( 'deleted' => false ),
		);
		foreach ( $invalid as $operation => $patch ) {
			$schema = $this->ability( $operation )->get_output_schema();
			self::assertInstanceOf( WP_Error::class, rest_validate_value_from_schema( $patch + $results[ $operation ], $schema ), $operation );
		}
	}
}
