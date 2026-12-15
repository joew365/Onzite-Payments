<?php

use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\TestCase;

/** Reuse discovered WordPress objects across changes of caller and capability. */
final class AbilityCompatibilityTest extends TestCase {
	private int $admin;
	private int $editor;
	private array $abilities;

	private function denied( mixed $result, string $code, string $name ): void {
		self::assertInstanceOf( WP_Error::class, $result, $name );
		self::assertSame( $code, $result->get_error_code(), $name );
	}

	/** Use identical, currently valid inputs for denied calls and the final authorised call. */
	private function exercise( string $operation, array $input ): array {
		$name = 'onzite-payments/' . $operation;
		self::assertArrayHasKey( $name, $this->abilities );
		$ability = $this->abilities[ $name ];
		$before = get_option( Texts::OPTION );
		foreach ( array( 0, $this->editor ) as $id ) {
			wp_set_current_user( $id );
			$this->denied( $ability->execute( $input ), 'ability_invalid_permissions', $name );
		}

		$editor = wp_get_current_user();
		$editor->add_cap( 'manage_options' );
		self::assertTrue( $ability->check_permissions( $input ), $name );
		$editor->remove_cap( 'manage_options' );
		$this->denied( $ability->execute( $input ), 'ability_invalid_permissions', $name );

		// WordPress has already granted the call when this hook fires. The service must recheck.
		$editor->add_cap( 'manage_options' );
		$revoke = static function () use ( $editor ): void {
			$editor->remove_cap( 'manage_options' );
		};
		add_action( 'wp_before_execute_ability', $revoke );
		try {
			$this->denied( $ability->execute( $input ), 'forbidden', $name );
		} finally {
			remove_action( 'wp_before_execute_ability', $revoke );
		}

		wp_set_current_user( $this->admin );
		$method = $ability->get_meta_item( 'annotations' )['readonly'] ? 'GET' : 'DELETE';
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
		$request->set_param( 'input', $input );
		$response = rest_do_request( $request );
		self::assertSame( 404, $response->get_status(), $name );
		self::assertSame( 'rest_ability_not_found', $response->get_data()['code'], $name );
		self::assertSame( $before, get_option( Texts::OPTION ), $name );

		$result = $ability->execute( $input );
		self::assertIsArray( $result, $name );
		return $result;
	}

	public function test_authority_is_live_throughout_the_translation_and_reporting_workflow(): void {
		$previous = get_current_user_id();
		$original = get_option( Texts::OPTION );
		$documents = get_option( Documents::OPTION );
		$this->admin = (int) username_exists( 'fixture-admin' );
		$this->editor = registration_user( 'ability-' . wp_generate_uuid4() );
		try {
			wp_set_current_user( $this->editor )->set_role( 'editor' );
			self::assertFalse( current_user_can( 'manage_options' ) );
			wp_set_current_user( $this->admin );
			self::assertTrue( current_user_can( 'manage_options' ) );
			$this->abilities = wp_get_abilities( array( 'namespace' => 'onzite-payments', 'meta' => array( 'mcp' => array( 'public' => true ) ) ) );
			self::assertCount( 8, $this->abilities );
			$baseline = $this->exercise( 'list-languages', array() );
			self::assertNotContains( 'qzx', array_column( $baseline['languages'], 'language' ) );
			$target = array( 'language' => 'qzx' );
			$patch = $target + array( 'strings' => array( 'title' => 'Betaling', 'pay' => 'Betal {amount}' ) );
			$preview = $this->exercise( 'validate-translations', $patch );
			self::assertSame( $original, get_option( Texts::OPTION ) );
			$saved = $this->exercise( 'save-translations', $patch + array( 'revision' => $preview['revision'] ) );
			$read = $this->exercise( 'get-translations', $target );
			self::assertSame( $saved['revision'], $read['revision'] );
			self::assertContains( 'missing', $read['missing'] );
			wp_set_current_user( 0 );
			$html = Page::render( array( 'locale' => 'qzx', 'access_status' => 'missing' ) );
			self::assertStringContainsString( 'lang="qzx"', $html );
			self::assertStringContainsString( '>Betaling</h2>', $html );
			self::assertStringContainsString( esc_html( Texts::for_language( 'en' )['missing'] ), $html );

			$environment = array( 'environment' => 'sandbox' );
			foreach ( array( 'daily-summary', 'payment-exceptions', 'delivery-status' ) as $report ) {
				$input = 'daily-summary' === $report ? $environment + array( 'date' => '2026-12-14' ) : $environment;
				self::assertSame( 'sandbox', $this->exercise( $report, $input )['environment'] );
			}
			$deleted = $this->exercise( 'delete-language', $target + array( 'confirm' => 'qzx', 'revision' => $read['revision'] ) );
			self::assertTrue( $deleted['deleted'] );
			self::assertSame( $baseline, $this->abilities['onzite-payments/list-languages']->execute() );
			self::assertSame( false === $original ? array() : $original, Texts::overrides() );
			self::assertSame( 'en', Texts::language( 'qzx' ) );
			self::assertSame( $documents, get_option( Documents::OPTION ) );
		} finally {
			wp_set_current_user( $previous );
			wp_delete_user( $this->editor );
			if ( false === $original ) {
				delete_option( Texts::OPTION );
			} else {
				update_option( Texts::OPTION, $original );
			}
		}
	}
}
