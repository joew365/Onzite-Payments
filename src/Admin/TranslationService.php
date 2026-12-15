<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\Disclosure;
use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Formats;
use Onzite\Payments\Checkout\Texts;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use WP_Error;

final class TranslationService {
	public static function execute( string $operation, array $input ): array|WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'forbidden', 'Administrator permission required.' );
		}
		$fields = match ( $operation ) {
			'list-languages' => array(),
			'get-translations' => array( 'language' ),
			'validate-translations' => array( 'language' ),
			'save-translations' => array( 'language', 'revision' ),
			'delete-language' => array( 'language', 'confirm', 'revision' ),
			default => null,
		};
		$language = $input['language'] ?? '';
		$invalid = new WP_Error( 'invalid_translation', 'Invalid translation request.' );
		if ( in_array( $operation, array( 'validate-translations', 'save-translations' ), true ) ) {
			$maps = array_intersect( array( 'strings', 'formats' ), array_keys( $input ) );
			if ( ! $maps || array_any( $maps, static fn( $map ) => ! is_array( $input[ $map ] ) || ! $input[ $map ] ) ) {
				return $invalid;
			}
			$fields = array_merge( $fields, $maps );
		}
		if ( null === $fields || count( $input ) !== count( $fields ) || array_diff( $fields, array_keys( $input ) ) ||
			( $fields && ! Settings::valid_language( $language ) ) ) {
			return $invalid;
		}
		$option = get_option( Texts::OPTION );
		$overrides = false === $option ? array() : $option;
		if ( ! is_array( $overrides ) || array_any( $overrides, static fn( $row ) =>
			! is_array( $row ) || array_any( $row, static fn( $value ) => ! is_string( $value ) )
		) ) {
			return new WP_Error( 'translation_storage', 'Translations are unavailable.' );
		}
		if ( 'list-languages' === $operation ) {
			$languages = array();
			$total = count( Texts::bundled() );
			foreach ( GeneralSettings::languages() as $language => $name ) {
				$bundled = in_array( $language, Texts::bundled_languages(), true );
				$translated = $total - count( self::missing( $language, $overrides ) );
				$languages[] = compact( 'language', 'bundled', 'translated', 'total' );
			}
			return compact( 'languages' );
		}
		$revision = self::revision( $language, $overrides );
		if ( 'get-translations' === $operation ) {
			$strings = self::effective( $language, $overrides );
			$missing = self::missing( $language, $overrides );
			$formats = Formats::resolve( $language, $overrides );
			return compact( 'language', 'strings', 'formats', 'missing', 'revision' );
		}
		$conflict = new WP_Error( 'translation_conflict', 'Could not save translations. Read the current copy and retry.' );
		if ( 'validate-translations' !== $operation && $revision !== $input['revision'] ) {
			return $conflict;
		}
		if ( 'delete-language' === $operation ) {
			if ( $language !== $input['confirm'] || ! self::remove( $language, $overrides ) ) {
				return new WP_Error( 'translation_protected', 'This language cannot be removed.' );
			}
			return array( 'language' => $language, 'deleted' => true );
		}
		$patch = $input['strings'] ?? array();
		$formats = $input['formats'] ?? array();
		if ( array_diff_key( $patch, Texts::bundled() ) || array_diff_key( $formats, Formats::OPTIONS ) ) {
			return $invalid;
		}
		$next = $overrides;
		$next[ $language ] ??= array();
		foreach ( $formats as $key => $value ) {
			if ( ! Formats::valid( $key, $value ) ) {
				return $invalid;
			}
			if ( '' === $value ) {
				unset( $next[ $language ][ $key ] );
			} else {
				$next[ $language ][ $key ] = $value;
			}
		}
		foreach ( $patch as $key => $value ) {
			if ( '' === $value ) {
				unset( $next[ $language ][ $key ] );
			} elseif ( ! is_string( $value ) || strlen( $value ) > 8000 || mb_strlen( $value, 'UTF-8' ) > 2000 ||
				0 !== preg_match( '/[\p{Cc}\p{Zl}\p{Zp}<>]|\A[\p{Z}\p{Cf}]+\z|&#(?:\d+|[xX][\da-fA-F]+);/u', $value ) ||
				html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $value ||
				sanitize_text_field( $value ) !== $value || ! Settings::valid_tokens( $key, $value ) ) {
				return $invalid;
			} else {
				$next[ $language ][ $key ] = $value;
			}
		}
		$error = self::check_disclosures( $language, $overrides, $next );
		if ( $error ) {
			return $error;
		}
		$missing = self::missing( $language, $next );
		if ( 'save-translations' === $operation ) {
			if ( ! self::persist( $option, $next ) ) {
				return $conflict;
			}
			$revision = self::revision( $language, $next );
		}
		return compact( 'language', 'missing', 'revision' );
	}

	/** Include inherited copy and distinguish an absent language from an installed empty row. */
	public static function revision( string $language, array $overrides ): string {
		return hash( 'sha256', serialize( array( $language, $overrides[ $language ] ?? null, self::effective( $language, $overrides ) ) ) );
	}

	/** English edits can change the links and expanded evidence of every inheriting language. */
	private static function check_disclosures( string $language, array $before, array $after ): ?WP_Error {
		$languages = 'en' === $language ? array_keys( GeneralSettings::languages() ) : array( $language );
		$fields = array_flip( array_merge( Documents::KEYS, array( 'acknowledge_redsys', 'required', 'optional' ) ) );
		foreach ( $languages as $code ) {
			$installed = isset( $before[ $code ] ) || in_array( $code, Texts::bundled_languages(), true );
			$old = $installed ? self::effective( $code, $before ) : array();
			$new = self::effective( $code, $after );
			if ( array_intersect_key( $old, $fields ) === array_intersect_key( $new, $fields ) ) {
				continue;
			}
			$config ??= RequestService::config();
			$merchant = $config['checkout_merchant'] ?? array();
			$view = Documents::preview( $code, $merchant, get_option( Documents::OPTION, array() ), $new );
			foreach ( Documents::KEYS as $key ) {
				$token = '{' . $key . '}';
				if ( 'hidden' !== $view['mode'] && '' === $view['documents'][ $key ]['url'] &&
					str_contains( $new['acknowledge_redsys'], $token ) && ! str_contains( $old['acknowledge_redsys'] ?? '', $token ) ) {
					return new WP_Error( 'translation_document', 'An acknowledgement references an unavailable document.' );
				}
			}
			// Include Access::form_context metadata and the longest valid AttemptService response for this mode.
			$ack = Disclosure::evidence( $view, $code, RequestService::checkout_base( $config ) ?? '', $new );
			$ack['policy_version'] = $merchant['policy_version'] ?? '';
			$ack['response'] = match ( $ack['mode'] ) {
				'hidden' => 'not_shown', 'optional' => 'unchecked', default => 'accepted',
			};
			$ack['submitted_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
			$json = wp_json_encode( $ack );
			if ( false === $json || strlen( $json ) > 65535 ) {
				return new WP_Error( 'translation_length', 'Shorten the acknowledgement or its linked labels to fit checkout storage.' );
			}
		}
		return null;
	}

	/** Check historical usage and pin both settings snapshots in the same statement as removal. */
	private static function remove( string $language, array $overrides ): bool {
		global $wpdb;
		if ( ! isset( $overrides[ $language ] ) || in_array( $language, Texts::bundled_languages(), true ) ||
			Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ||
			$language === ( RequestService::deployment_config()['checkout_merchant']['language'] ?? null ) ) {
			return false;
		}
		$general = get_option( 'onz_payments_general' );
		$documents = get_option( Documents::OPTION );
		if ( ( false !== $general && ! is_array( $general ) ) || $language === ( $general['language'] ?? null ) ||
			( false !== $documents && ! is_array( $documents ) ) ||
			( is_array( $documents ) && array_key_exists( 'languages', $documents ) &&
				( ! is_array( $documents['languages'] ) || array_key_exists( $language, $documents['languages'] ) ) ) ) {
			return false;
		}
		$next = $overrides;
		unset( $next[ $language ] );
		$sql = $wpdb->prepare(
			'UPDATE %i t
			LEFT JOIN %i g ON g.option_name = %s
			LEFT JOIN %i d ON d.option_name = %s
			SET t.option_value = %s
			WHERE t.option_name = %s AND BINARY t.option_value = %s
			AND NOT EXISTS (SELECT 1 FROM %i WHERE locale = %s)
			AND NOT EXISTS (SELECT 1 FROM %i WHERE locale = %s)',
			$wpdb->options, $wpdb->options, 'onz_payments_general', $wpdb->options, Documents::OPTION,
			maybe_serialize( $next ), Texts::OPTION, maybe_serialize( $overrides ),
			$wpdb->prefix . 'onz_payments_requests', $language, $wpdb->prefix . 'onz_payments_attempts', $language
		);
		$sql .= false === $general ? ' AND g.option_id IS NULL' : $wpdb->prepare( ' AND BINARY g.option_value = %s', maybe_serialize( $general ) );
		$sql .= false === $documents ? ' AND d.option_id IS NULL' : $wpdb->prepare( ' AND BINARY d.option_value = %s', maybe_serialize( $documents ) );
		return self::conditional_write( $sql );
	}

	/** update_option merges removed keys via Settings::sanitize and has no compare-and-swap. */
	private static function persist( array|false $option, array $next ): bool {
		global $wpdb;
		if ( false === $option ) {
			return self::conditional_write( $wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				$wpdb->options, Texts::OPTION, maybe_serialize( $next )
			) );
		}
		// A no-op UPDATE cannot distinguish an identical value from a failed revision check.
		$sql = $option === $next ? $wpdb->prepare( 'SELECT 1 FROM %i', $wpdb->options ) :
			$wpdb->prepare( 'UPDATE %i SET option_value = %s', $wpdb->options, maybe_serialize( $next ) );
		return self::conditional_write( $sql . $wpdb->prepare(
			' WHERE option_name = %s AND BINARY option_value = %s', Texts::OPTION, maybe_serialize( $option )
		) );
	}

	private static function conditional_write( string $sql ): bool {
		global $wpdb;
		$db = $wpdb->dbh;
		if ( ! $db instanceof \mysqli ) {
			return false;
		}
		try {
			Connection::query( $db, $sql );
			return 1 === $db->affected_rows;
		} catch ( \RuntimeException ) {
			return false;
		} finally {
			foreach ( array( Texts::OPTION, 'alloptions', 'notoptions' ) as $key ) {
				wp_cache_delete( $key, 'options' );
			}
		}
	}

	private static function effective( string $language, array $overrides ): array {
		$strings = array_intersect_key( Texts::resolve( $language, $overrides ), Texts::bundled() );
		if ( '' === $strings['acknowledge_redsys'] ) {
			$strings['acknowledge_redsys'] = $strings['acknowledge'];
		}
		return $strings;
	}

	private static function missing( string $language, array $overrides ): array {
		if ( in_array( $language, Texts::bundled_languages(), true ) ) {
			return array();
		}
		$local = $overrides[ $language ] ?? array();
		if ( isset( $local['acknowledge'] ) && '' === ( $overrides['en']['acknowledge_redsys'] ?? '' ) ) {
			$local['acknowledge_redsys'] = $local['acknowledge'];
		}
		if ( isset( $local['policy'] ) ) {
			$local['cancellation_policy'] = $local['policy'];
		}
		return array_keys( array_diff_key( Texts::bundled(), $local ) );
	}
}
