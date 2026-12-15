<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\Formats;
use Onzite\Payments\Checkout\Texts;
use WP_Error;

final class TranslationAbilities {
	private const CATEGORY = 'onzite-payments-admin';

	/** On installations without the Abilities API these hooks simply never fire. */
	public static function hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'abilities' ) );
	}

	public static function category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => 'Onzite Payments admin',
				'description' => 'Manage checkout translations and read aggregate payment reports. Requires manage_options.',
			)
		);
	}

	public static function abilities(): void {
		// Match the absolute end in both JSON Schema and PHP, where $ alone allows a final newline.
		$language = array( 'type' => 'string', 'pattern' => '^[a-z]{2,3}(?![\s\S])' );
		$revision = array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}(?![\s\S])' );
		$keys     = array_keys( Texts::bundled() );
		$string_map = array(
			'type'                 => 'object',
			'minProperties'        => 1,
			'additionalProperties' => false,
		);
		// The settings editor can store longer text. Limit incoming patches only.
		$read_strings  = $string_map + array( 'properties' => array_fill_keys( $keys, array( 'type' => 'string' ) ) );
		$patch_strings = $string_map + array( 'properties' => array_fill_keys( $keys, array( 'type' => 'string', 'maxLength' => 2000 ) ) );
		$summary = array(
			'language' => $language,
			'missing'  => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => $keys ) ),
			'revision' => $revision,
		);
		$row = self::object_schema(
			array(
				'language'   => $language,
				'bundled'    => array( 'type' => 'boolean' ),
				'translated' => array( 'type' => 'integer', 'minimum' => 0 ),
				'total'      => array( 'type' => 'integer', 'minimum' => 0 ),
			)
		);
		$read_formats = $patch_formats = array();
		foreach ( Formats::OPTIONS as $key => $options ) {
			$read_formats[ $key ] = array( 'type' => 'string', 'enum' => array_keys( $options ) );
			$patch_formats[ $key ] = $read_formats[ $key ];
			$patch_formats[ $key ]['enum'][] = '';
		}
		$patch = array(
			'language' => $language,
			'strings'  => $patch_strings,
			'formats'  => $string_map + array( 'properties' => $patch_formats ),
		);

		self::register(
			'list-languages',
			'List checkout languages',
			'List installed languages, whether each is bundled and how many checkout strings are translated.',
			array(),
			array( 'languages' => array( 'type' => 'array', 'items' => $row ) )
		);
		self::register(
			'get-translations',
			'Read checkout translations',
			'Read effective checkout text and formats, keys using fallback text and the revision needed to save or delete.',
			array( 'language' => $language ),
			$summary + array( 'strings' => $read_strings, 'formats' => self::object_schema( $read_formats ) )
		);
		self::register(
			'validate-translations',
			'Validate checkout translations',
			'Check strings, formats or both without saving. Return the resulting fallback keys and the current revision.',
			$patch,
			$summary
		);
		self::register(
			'save-translations',
			'Save checkout translations',
			'Patch strings, formats or both at the supplied revision. Empty values clear overrides. Re-read after a conflict.',
			$patch + array( 'revision' => $revision ),
			$summary
		);
		self::register(
			'delete-language',
			'Delete a checkout language',
			'Remove an unused custom language at the supplied revision. Repeat its language code in confirm.',
			array( 'language' => $language, 'revision' => $revision, 'confirm' => $language ),
			array( 'language' => $language, 'deleted' => array( 'type' => 'boolean', 'enum' => array( true ) ) )
		);
	}

	/** The list operation alone accepts an omitted object. */
	private static function object_schema( array $properties ): array {
		$schema = array( 'type' => 'object', 'additionalProperties' => false );
		if ( ! $properties ) {
			return $schema + array( 'default' => new \stdClass() );
		}
		return $schema + array( 'properties' => $properties, 'required' => array_keys( $properties ) );
	}

	private static function register( string $operation, string $label, string $description, array $input, array $output ): void {
		$write = in_array( $operation, array( 'save-translations', 'delete-language' ), true );
		$schema = self::object_schema( $input );
		if ( isset( $input['formats'] ) ) {
			// With unknown properties forbidden, one additional property requires either patch map.
			$schema['required'] = array_values( array_diff( $schema['required'], array( 'strings', 'formats' ) ) );
			$schema['minProperties'] = count( $schema['required'] ) + 1;
		}
		wp_register_ability(
			'onzite-payments/' . $operation,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $schema,
				'output_schema'       => self::object_schema( $output ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'execute_callback'    => static function ( mixed $given ) use ( $operation ): array|WP_Error {
					// WordPress accepts the empty string as an empty object and passes it through unchanged.
					if ( '' === $given ) {
						return new WP_Error( 'ability_invalid_input', 'Expected a checkout translation input object.' );
					}
					$given = rest_sanitize_object( $given );
					foreach ( array( 'strings', 'formats' ) as $map ) {
						if ( isset( $given[ $map ] ) ) {
							$given[ $map ] = rest_sanitize_object( $given[ $map ] );
						}
					}
					try {
						return TranslationService::execute( $operation, $given );
					} catch ( \Throwable ) {
						// WordPress includes uncaught exception details in the ability response.
						return new WP_Error( 'translation_unavailable', 'Checkout translations are unavailable.' );
					}
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => ! $write,
						'destructive' => $write,
						// Repeating a write at the same revision cannot apply another change.
						'idempotent'  => true,
					),
					'show_in_rest' => false,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}
}
