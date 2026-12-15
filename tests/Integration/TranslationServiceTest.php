<?php

use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Admin\TranslationService;
use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class TranslationServiceTest extends TestCase {
	protected function setUp(): void {
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		delete_option( Texts::OPTION );
	}

	protected function tearDown(): void {
		delete_option( Texts::OPTION );
		delete_option( Documents::OPTION );
		delete_option( 'onz_payments_general' );
		wp_set_current_user( 0 );
	}

	public function test_effective_copy_inherits_without_exposing_other_settings(): void {
		update_option( Texts::OPTION, array(
			'en'  => array( 'title' => 'Pay online' ),
			'zzt' => array( 'acknowledge' => 'Accept {terms}', 'policy' => 'Conditions', 'unknown' => 'private' ),
			'BAD' => array( 'title' => 'hidden' ),
		) );
		self::assertTrue( is_callable( array( TranslationService::class, 'execute' ) ) );
		$list = TranslationService::execute( 'list-languages', array() )['languages'];
		self::assertSame( array( 'en', 'sv', 'de', 'zzt' ), array_column( $list, 'language' ) );
		foreach ( array_slice( $list, 0, 3 ) as $entry ) {
			self::assertTrue( $entry['bundled'] );
			self::assertSame( $entry['total'], $entry['translated'] );
		}
		$view = TranslationService::execute( 'get-translations', array( 'language' => 'zzt' ) );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $view['revision'] );
		self::assertSame( 'Pay online', $view['strings']['title'] );
		self::assertSame( 'Conditions', $view['strings']['cancellation_policy'] );
		self::assertSame( 'Accept {terms}', $view['strings']['acknowledge_redsys'] );
		self::assertArrayNotHasKey( 'unknown', $view['strings'] );
		self::assertContains( 'title', $view['missing'] );
		self::assertNotContains( 'acknowledge_redsys', $view['missing'] );
		self::assertFalse( $list[3]['bundled'] );
		self::assertSame( count( $view['strings'] ), $list[3]['total'] );
		self::assertSame( $list[3]['total'] - count( $view['missing'] ), $list[3]['translated'] );
	}

	private function read( string $language = 'zzt' ): array {
		return TranslationService::execute( 'get-translations', compact( 'language' ) );
	}

	public function test_service_denies_direct_calls_without_manage_options(): void {
		update_option( Texts::OPTION, array( 'zzt' => array( 'title' => 'Before' ) ) );
		$target = array( 'language' => 'zzt' );
		$revision = array( 'revision' => $this->read()['revision'] );
		$patch = $target + array( 'strings' => array( 'title' => 'After' ) );
		wp_set_current_user( registration_user( 'translation-subscriber' ) );
		foreach ( array(
			'list-languages' => array(), 'get-translations' => $target,
			'validate-translations' => $patch, 'save-translations' => $patch + $revision,
			'delete-language' => $target + $revision + array( 'confirm' => 'zzt' ),
		) as $operation => $input ) {
			self::assertInstanceOf( WP_Error::class, TranslationService::execute( $operation, $input ) );
		}
		self::assertSame( 'Before', Texts::overrides()['zzt']['title'] );
	}

	public function test_preview_and_atomic_patch_with_admin_filters_and_unicode(): void {
		Settings::register();
		$initial = $this->read();
		$label = str_repeat( '💶', 2000 );
		$patch = array( 'language' => 'zzt', 'strings' => array( 'title' => $label, 'pay' => 'Pagar {amount}' ) );
		$preview = TranslationService::execute( 'validate-translations', $patch );
		self::assertIsArray( $preview );
		self::assertSame( $initial['revision'], $preview['revision'] );
		self::assertNotContains( 'title', $preview['missing'] );
		self::assertFalse( get_option( Texts::OPTION ) );
		$save = $patch + array( 'revision' => $preview['revision'] );
		$stored = TranslationService::execute( 'save-translations', $save );
		self::assertIsArray( $stored );
		self::assertSame( $this->read()['revision'], $stored['revision'] );
		self::assertSame( $label, Texts::for_language( 'zzt' )['title'] );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $save ) );
		update_option( Texts::OPTION, array( 'sv' => array( 'email' => 'Kontakt' ) ) );
		$clear = array( 'language' => 'zzt', 'strings' => array( 'title' => '' ), 'revision' => $stored['revision'] );
		$result = TranslationService::execute( 'save-translations', $clear );
		self::assertIsArray( $result );
		self::assertContains( 'title', $result['missing'] );
		self::assertSame( array( 'pay' => 'Pagar {amount}' ), Texts::overrides()['zzt'] );
		self::assertSame( 'Kontakt', Texts::for_language( 'sv' )['email'] );
		update_option( Texts::OPTION, array( 'en' => array( 'title' => 'New fallback' ) ) );
		$clear['revision'] = $result['revision'];
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $clear ) );
	}

	public function test_strict_input_never_partially_applies_a_bad_patch(): void {
		$target = array( 'language' => 'zzt' );
		$revision = $this->read()['revision'];
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'get-translations', $target + array( 'extra' => true ) ) );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'list-languages', $target ) );
		foreach ( array( 'en-US', "en\n", 'EN', 1, array() ) as $bad ) {
			self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'get-translations', array( 'language' => $bad ) ) );
		}
		$invalid = array(
			array(), 'title', array( 'policy_url' => 'private' ), array( 'pay' => 'Pay' ),
			array( 'pay' => '{amount} {amount}' ), array( 'acknowledge' => '{amount}' ),
			array( 'acknowledge_redsys' => '{unsupported}' ), array( 'title' => '{terms}' ),
		);
		foreach ( array( null, 2, array(), '<b>Title</b>', "A\x01B", "A\nB", "\xff", '  ', 'A%20B', str_repeat( 'ø', 2001 ) ) as $value ) {
			$invalid[] = array( 'paid' => 'Valid', 'title' => $value );
		}
		foreach ( $invalid as $strings ) {
			$input = $target + compact( 'strings' );
			self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
			self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $input + compact( 'revision' ) ) );
		}
		self::assertFalse( get_option( Texts::OPTION ) );
	}

	public function test_new_document_tokens_must_resolve_for_each_affected_language(): void {
		$merchant = array( 'policy_url' => 'https://example.test/terms' );
		add_filter( 'onz_payments_registration_config', static fn() => array( 'checkout_merchant' => $merchant ) );
		update_option( Texts::OPTION, array( 'zzt' => array( 'title' => 'Pago' ) ) );
		$sources = array_fill_keys( Documents::KEYS, array( 'source' => 'default' ) );
		$sources['company'] = array( 'source' => 'external', 'url' => 'https://example.test/company' );
		update_option( Documents::OPTION, array( 'languages' => array( 'en' => $sources ) ) );
		self::assertTrue( Documents::resolve( 'zzt', $merchant )['valid'] );
		$input = array( 'language' => 'en', 'strings' => array( 'acknowledge' => 'Read {company}' ) );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
		$input['revision'] = $this->read( 'en' )['revision'];
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $input ) );
		$input['strings'] = array( 'acknowledge_redsys' => 'Read {terms}' );
		self::assertIsArray( TranslationService::execute( 'save-translations', $input ) );
		self::assertSame( 'Read {terms}', Documents::resolve( 'zzt', $merchant )['text'] );
		self::assertTrue( Documents::resolve( 'zzt', $merchant )['valid'] );
	}

	public function test_same_value_save_cannot_claim_success_after_a_racing_edit(): void {
		$before = array( 'zzt' => array( 'title' => 'Before' ) );
		update_option( Texts::OPTION, $before );
		$input = array( 'language' => 'zzt', 'revision' => $this->read()['revision'], 'strings' => $before['zzt'] );
		self::assertIsArray( TranslationService::execute( 'save-translations', $input ) );
		$competing = array( 'zzt' => array( 'title' => 'Another author' ), 'sv' => array( 'email' => 'Kontakt' ) );
		add_filter( 'sanitize_text_field', static function ( $text ) use ( $competing ) {
			if ( 'Before' === $text ) {
				update_option( Texts::OPTION, $competing );
			}
			return $text;
		} );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $input ) );
		self::assertSame( $competing, Texts::overrides() );
	}

	private function remove( string $language = 'zzt' ): array|WP_Error {
		return TranslationService::execute( 'delete-language', array(
			'language' => $language, 'confirm' => $language, 'revision' => $this->read( $language )['revision'],
		) );
	}

	public function test_deletion_protects_defaults_documents_and_bundled_languages_with_settings_active(): void {
		$before = array( 'zzt' => array(), 'sv' => array( 'title' => 'Test' ) );
		update_option( Texts::OPTION, $before );
		foreach ( array( 'en', 'sv', 'de', 'zzx' ) as $code ) {
			self::assertInstanceOf( WP_Error::class, $this->remove( $code ) );
		}
		$input = array( 'language' => 'zzt', 'revision' => $this->read()['revision'], 'confirm' => 'zzz' );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'delete-language', $input ) );
		update_option( 'onz_payments_general', array( 'language' => 'zzt' ) );
		self::assertInstanceOf( WP_Error::class, $this->remove() );
		delete_option( 'onz_payments_general' );
		$default = static fn() => array( 'checkout_merchant' => array( 'language' => 'zzt' ) );
		add_filter( 'onz_payments_registration_config', $default );
		self::assertInstanceOf( WP_Error::class, $this->remove() );
		remove_filter( 'onz_payments_registration_config', $default );
		update_option( Documents::OPTION, array( 'languages' => array( 'zzt' => array() ) ) );
		self::assertInstanceOf( WP_Error::class, $this->remove() );
		delete_option( Documents::OPTION );
		global $wpdb;
		$prefix = $wpdb->prefix;
		try {
			$wpdb->prefix = $prefix . 'missing_';
			self::assertInstanceOf( WP_Error::class, $this->remove() );
		} finally {
			$wpdb->prefix = $prefix;
		}
		self::assertSame( $before, Texts::overrides() );
		Settings::register();
		self::assertSame( array( 'language' => 'zzt', 'deleted' => true ), $this->remove() );
		self::assertSame( array( 'sv' => $before['sv'] ), Texts::overrides() );
	}

	public function test_historical_request_and_attempt_independently_block_deletion(): void {
		global $wpdb;
		$requests = $wpdb->prefix . 'onz_payments_requests';
		$attempts = $wpdb->prefix . 'onz_payments_attempts';
		$id = wp_generate_uuid4();
		$before = array( 'zzr' => array(), 'zza' => array(), 'zzt' => array() );
		update_option( Texts::OPTION, $before );
		try {
			self::assertSame( 1, $wpdb->insert( $requests, array(
				'request_id' => $id, 'environment' => 'production', 'source' => 'test', 'source_request_id' => $id,
				'reference' => 'Fixture', 'total_cents' => 100, 'currency' => 'EUR', 'expires_at' => '2000-01-01',
				'description' => '', 'locale' => 'zzr', 'collection_mode' => 'full',
			) ) );
			self::assertSame( 1, $wpdb->insert( $attempts, array(
				'attempt_id' => wp_generate_uuid4(), 'request_id' => $id, 'generation' => 1, 'payer_digest' => 'fixture',
				'reference' => 'Fixture', 'amount_cents' => 100, 'currency' => 'EUR', 'locale' => 'zza',
				'email' => 'fixture@example.test', 'customer_comment' => '', 'acknowledgement' => '{}',
				'created_at' => '2000-01-01 00:00:00', 'state' => 'closed', 'provider' => 'redsys',
				'environment' => 'production', 'merchant' => '123456789', 'terminal' => '001',
				'key_id' => 'fixture', 'signature_version' => 'fixture',
			) ) );
			self::assertInstanceOf( WP_Error::class, $this->remove( 'zzr' ) );
			self::assertInstanceOf( WP_Error::class, $this->remove( 'zza' ) );
			self::assertSame( $before, Texts::overrides() );
			self::assertIsArray( $this->remove( 'zzt' ) );
		} finally {
			$wpdb->delete( $attempts, array( 'request_id' => $id ) );
			$wpdb->delete( $requests, array( 'request_id' => $id ) );
		}
	}

	public function test_new_language_cannot_inherit_a_link_only_available_in_english(): void {
		$sources = array_fill_keys( Documents::KEYS, array( 'source' => 'default' ) );
		$sources['company'] = array( 'source' => 'external', 'url' => 'https://example.test/company' );
		update_option( Documents::OPTION, array( 'languages' => array( 'en' => $sources ) ) );
		update_option( Texts::OPTION, array( 'en' => array( 'acknowledge' => 'Read {company}' ) ) );
		$input = array( 'language' => 'zzt', 'strings' => array( 'title' => 'Pago' ) );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
		$input['strings']['acknowledge'] = 'Acepto';
		self::assertIsArray( TranslationService::execute( 'validate-translations', $input ) );
	}

	public function test_racing_first_insert_cannot_replace_the_other_language(): void {
		$input = array( 'language' => 'zzt', 'revision' => $this->read()['revision'], 'strings' => array( 'title' => 'Pago' ) );
		$competing = array( 'sv' => array( 'title' => 'Test' ) );
		add_filter( 'sanitize_text_field', static function ( $text ) use ( $competing ) {
			if ( 'Pago' === $text ) {
				update_option( Texts::OPTION, $competing );
			}
			return $text;
		} );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $input ) );
		self::assertSame( $competing, Texts::overrides() );
	}

	public function test_editor_and_service_reject_nested_document_tokens(): void {
		$strings = array( 'acknowledge' => 'Accept {pri{terms}vacy}' );
		self::assertSame( array(), Settings::sanitize( array( 'en' => $strings ) ) );
		$input = array( 'language' => 'en', 'strings' => $strings );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
	}

	public function test_an_inherited_english_processor_override_is_still_missing_locally(): void {
		update_option( Texts::OPTION, array(
			'en' => array( 'acknowledge_redsys' => 'Bank conditions' ),
			'zzt' => array( 'acknowledge' => 'Acepto' ),
		) );
		$view = $this->read();
		self::assertSame( 'Bank conditions', $view['strings']['acknowledge_redsys'] );
		self::assertContains( 'acknowledge_redsys', $view['missing'] );
		$_GET = array( 'language' => 'zzt' );
		ob_start();
		Settings::render();
		self::assertStringContainsString( 'id="onz-default-acknowledge_redsys">Default: Bank conditions</p>', ob_get_clean() );
	}

	public function test_malformed_stored_copy_cannot_expose_an_arbitrary_array(): void {
		update_option( Texts::OPTION, array( 'zzt' => array( 'email' => array( 'hidden' => 'fixture' ) ) ) );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'get-translations', array( 'language' => 'zzt' ) ) );
	}

	public function test_html_entities_cannot_hide_or_change_plain_text(): void {
		$target = array( 'language' => 'sv' );
		$revision = $this->read( 'sv' )['revision'];
		foreach ( array( '&nbsp;', '&#160;', '&#xA0;', '&amp;nbsp;', '&lt;span&gt;', 'A &amp; B', '&ZeroWidthSpace;' ) as $entity ) {
			$input = $target + array( 'strings' => array( 'terms' => $entity, 'sandbox' => $entity ) );
			self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ), $entity );
			self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $input + compact( 'revision' ) ) );
		}
		self::assertFalse( get_option( Texts::OPTION ) );
		$plain = $target + array( 'strings' => array( 'terms' => 'A & B' ), 'revision' => $revision );
		self::assertIsArray( TranslationService::execute( 'save-translations', $plain ) );
		self::assertSame( 'A & B', Texts::for_language( 'sv' )['terms'] );
	}

	public function test_expanded_evidence_in_inheriting_language_must_fit_the_checkout_column(): void {
		$merchant = array( 'policy_url' => 'https://example.test/terms', 'policy_version' => '2026' );
		add_filter( 'onz_payments_registration_config', static fn() => array( 'checkout_merchant' => $merchant ) );
		$initial = array( 'zzt' => array( 'acknowledge' => str_repeat( '{terms}', 6 ) ) );
		update_option( Texts::OPTION, $initial );
		$label = str_repeat( '條', 2000 );
		$input = array( 'language' => 'en', 'strings' => array( 'terms' => $label ) );
		$revision = $this->read( 'en' )['revision'];
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'save-translations', $input + compact( 'revision' ) ) );
		self::assertSame( $initial, Texts::overrides() );

		// Reducing repetition makes the same translated label safe for this checkout.
		update_option( Texts::OPTION, array( 'zzt' => array( 'acknowledge' => str_repeat( '{terms}', 3 ) ) ) );
		self::assertIsArray( TranslationService::execute( 'save-translations', $input + compact( 'revision' ) ) );
		$resolved = Documents::resolve( 'zzt', $merchant );
		$ack = \Onzite\Payments\Checkout\Disclosure::evidence( $resolved, 'zzt', '' );
		self::assertStringStartsWith( str_repeat( $label, 3 ), $ack['text'] );
		self::assertLessThan( 65535, strlen( wp_json_encode( $ack ) ) );
		// The mode suffix appears in both template and expanded text.
		$input = array( 'language' => 'zzt', 'strings' => array( 'required' => str_repeat( '是', 2000 ) ) );
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
	}

	public function test_evidence_limit_counts_actual_checkout_metadata_and_longest_possible_response(): void {
		$merchant = array( 'policy_url' => 'https://example.test/terms', 'policy_version' => '2026' );
		add_filter( 'onz_payments_registration_config', static fn() => array( 'checkout_merchant' => $merchant ) );
		$terms = str_repeat( '條', 2000 );
		$base = array( 'terms' => $terms, 'acknowledge_redsys' => str_repeat( '{terms}', 3 ), 'required' => 'x' );
		update_option( Texts::OPTION, array( 'zzt' => $base ) );
		$ack = \Onzite\Payments\Checkout\Disclosure::evidence( Documents::resolve( 'zzt', $merchant ), 'zzt', '' );
		$ack += array( 'policy_version' => '2026', 'response' => 'accepted', 'submitted_at' => '2026-01-01T00:00:00Z' );
		$room = 65535 - strlen( wp_json_encode( $ack ) );
		self::assertGreaterThan( 0, $room );
		$fit = 'x' . str_repeat( '是', intdiv( $room, 12 ) ) . str_repeat( 'a', intdiv( $room % 12, 2 ) );
		$input = array( 'language' => 'zzt', 'strings' => array( 'required' => $fit ) );
		self::assertIsArray( TranslationService::execute( 'validate-translations', $input ) );
		$input['strings']['required'] .= 'a';
		self::assertInstanceOf( WP_Error::class, TranslationService::execute( 'validate-translations', $input ) );
	}

	/** Submit the rendered inputs through the same options.php boundary as WordPress. */
	private function editor_form( string $language ): array {
		$_GET = compact( 'language' );
		ob_start();
		Settings::render();
		$document = new DOMDocument();
		$document->loadHTML( '<meta charset="utf-8">' . ob_get_clean(), LIBXML_NOERROR );
		$fields = array();
		$xpath = new DOMXPath( $document );
		foreach ( $xpath->query( '//form[@method="post"]//input[@name]' ) as $input ) {
			$fields[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
		}
		foreach ( $xpath->query( '//form[@method="post"]//select[@name]' ) as $select ) {
			$id = $select->getAttribute( 'id' );
			self::assertNotEmpty( $xpath->evaluate( "string(//label[@for='$id'])" ) );
			$selected = $xpath->query( 'option[@selected]', $select );
			self::assertCount( 1, $selected );
			$fields[ $select->getAttribute( 'name' ) ] = $selected->item( 0 )->getAttribute( 'value' );
		}
		parse_str( http_build_query( $fields ), $form );
		return $form;
	}

	private function submit_form( array $form ): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = wp_slash( $form );
		$GLOBALS['wp_settings_errors'] = array();
		try {
			update_option( Texts::OPTION, wp_unslash( $_POST[ Texts::OPTION ] ) );
		} finally {
			$_POST = array();
		}
	}

	public function test_editor_saves_and_resets_independent_formats_without_changing_copy(): void {
		Settings::register();
		update_option( Texts::OPTION, array( 'es' => array( 'title' => 'Pago' ) ) );
		$form = $this->editor_form( 'es' );
		$formats = array( 'amount_format' => 'sv', 'date_format' => 'de' );
		self::assertSame( array( 'amount_format' => '', 'date_format' => '' ), array_intersect_key( $form[ Texts::OPTION ]['es'], $formats ) );
		$form[ Texts::OPTION ]['es'] = $formats;
		$this->submit_form( $form );
		self::assertSame( array( 'title' => 'Pago' ) + $formats, Texts::overrides()['es'] );
		$form = $this->editor_form( 'es' );
		self::assertSame( $formats, array_intersect_key( $form[ Texts::OPTION ]['es'], $formats ) );
		$form[ Texts::OPTION ]['es'] = array( 'title' => 'Nuevo', 'amount_format' => ' sv ' );
		$this->submit_form( $form );
		self::assertNotEmpty( get_settings_errors( Texts::OPTION ) );
		self::assertSame( array( 'title' => 'Pago' ) + $formats, Texts::overrides()['es'] );
		$form[ Texts::OPTION ]['es'] = array( 'title' => 'Nuevo', 'amount_format' => '' );
		$this->submit_form( $form );
		self::assertSame( array( 'title' => 'Nuevo', 'date_format' => 'de' ), Texts::overrides()['es'] );
	}

	public function test_format_sanitization_rejects_malformed_values_and_preserves_omissions(): void {
		$initial = array( 'es' => array( 'title' => 'Pago', 'date_format' => 'de' ) );
		update_option( Texts::OPTION, $initial );
		self::assertSame( $initial, Settings::sanitize( array( 'es' => array( 'title' => 'Nuevo', 'date_format' => array() ) ) ) );
		$clean = Settings::sanitize( array( 'es' => array( 'amount_format' => 'sv', 'date_format' => '' ) ) );
		self::assertSame( array( 'title' => 'Pago', 'amount_format' => 'sv' ), $clean['es'] );
	}

	public function test_stale_editor_cannot_replace_an_ability_save_or_revive_deleted_language(): void {
		Settings::register();
		update_option( Texts::OPTION, array( 'zzt' => array( 'title' => 'Original' ) ) );
		$form = $this->editor_form( 'zzt' );
		$form[ Texts::OPTION ]['zzt']['title'] = 'Editor';
		$input = array( 'language' => 'zzt', 'revision' => $this->read()['revision'], 'strings' => array( 'title' => 'Ability' ) );
		self::assertIsArray( TranslationService::execute( 'save-translations', $input ) );
		$this->submit_form( $form );
		self::assertSame( 'Ability', $this->read()['strings']['title'] );
		self::assertNotEmpty( get_settings_errors( Texts::OPTION ) );
		$form = $this->editor_form( 'zzt' );
		self::assertIsArray( $this->remove() );
		$this->submit_form( $form );
		self::assertArrayNotHasKey( 'zzt', Texts::overrides() );
		self::assertNotEmpty( get_settings_errors( Texts::OPTION ) );
	}

	public function test_editor_race_with_another_language_preserves_the_committed_patch(): void {
		Settings::register();
		update_option( Texts::OPTION, array( 'sv' => array( 'title' => 'Original' ) ) );
		$form = $this->editor_form( 'sv' );
		$form[ Texts::OPTION ]['sv']['title'] = 'Editor';
		$input = array( 'language' => 'zzt', 'revision' => $this->read()['revision'], 'strings' => array( 'title' => 'Ability' ) );
		add_filter( 'sanitize_text_field', static function ( $text ) use ( $input ) {
			if ( 'Editor' === $text ) {
				self::assertIsArray( TranslationService::execute( 'save-translations', $input ) );
			}
			return $text;
		} );
		$this->submit_form( $form );
		self::assertSame( 'Ability', $this->read()['strings']['title'] );
		self::assertSame( 'Original', $this->read( 'sv' )['strings']['title'] );
		self::assertNotEmpty( get_settings_errors( Texts::OPTION ) );
	}

	public function test_editor_requires_permission_nonce_and_revision_and_preserves_unchanged_legacy_values(): void {
		$initial = array( 'sv' => array( 'title' => 'Original', 'support' => str_repeat( 'x', 2001 ), 'description' => 'A &amp; B' ) );
		update_option( Texts::OPTION, $initial );
		Settings::register();
		$form = $this->editor_form( 'sv' );
		$form[ Texts::OPTION ]['sv']['title'] = '';
		$form[ Texts::OPTION ]['sv']['paid'] = "Tack för 'betalningen'!";
		foreach ( array( '_wpnonce', 'option_page', 'onz_payments_translation_revision' ) as $field ) {
			$invalid = $form;
			unset( $invalid[ $field ] );
			$this->submit_form( $invalid );
			self::assertSame( $initial, Texts::overrides() );
			self::assertNotEmpty( get_settings_errors( Texts::OPTION ) );
		}
		wp_set_current_user( registration_user( 'translation-subscriber' ) );
		$form['_wpnonce'] = wp_create_nonce( $form['option_page'] . '-options' );
		$this->submit_form( $form );
		self::assertSame( $initial, Texts::overrides() );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$form['_wpnonce'] = wp_create_nonce( $form['option_page'] . '-options' );
		$this->submit_form( $form );
		self::assertSame( array(), get_settings_errors( Texts::OPTION ) );
		unset( $initial['sv']['title'] );
		$initial['sv']['paid'] = "Tack för 'betalningen'!";
		self::assertSame( $initial, Texts::overrides() );
	}

	public function test_editor_rejects_encoded_and_oversized_disclosures_and_can_add_blank_language(): void {
		add_filter( 'onz_payments_registration_config', static fn() => array( 'checkout_merchant' => array( 'policy_url' => 'https://example.test/terms' ) ) );
		Settings::register();
		$form = $this->editor_form( 'zzt' );
		$this->submit_form( $form );
		self::assertSame( array( 'zzt' => array() ), Texts::overrides() );
		foreach ( array( array( 'sandbox' => '&nbsp;' ), array( 'terms' => str_repeat( '條', 2000 ), 'acknowledge' => str_repeat( '{terms}', 6 ) ) ) as $change ) {
			$form = $this->editor_form( 'zzt' );
			$form[ Texts::OPTION ]['zzt'] = $change + $form[ Texts::OPTION ]['zzt'];
			$this->submit_form( $form );
			self::assertSame( array( 'zzt' => array() ), Texts::overrides() );
			self::assertNotEmpty( get_settings_errors( Texts::OPTION ) );
		}
	}
}
