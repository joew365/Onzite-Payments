<?php

use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class TranslationWorkflowTest extends TestCase {
	private function ability( string $operation ): WP_Ability {
		$ability = wp_get_ability( 'onzite-payments/' . $operation );
		self::assertInstanceOf( WP_Ability::class, $ability, $operation );
		return $ability;
	}

	private function execute( string $operation, array $input = array() ): array {
		$result = $this->ability( $operation )->execute( $input );
		self::assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : $operation );
		return $result;
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_editor_can_preview_patch_and_remove_a_language_without_losing_other_copy(): void {
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$original = array( 'en' => array( 'title' => 'Invoice payment' ), 'sv' => array( 'paid' => 'Tack!' ) );
		$documents = array(
			'processors' => array( 'redsys' => 'required' ),
			'languages'  => array( 'sv' => array_fill_keys( Documents::KEYS, array( 'source' => 'default' ) ) ),
		);
		update_option( Texts::OPTION, $original );
		update_option( Documents::OPTION, $documents );

		$language = array( 'language' => 'nl' );
		$draft = $language + array( 'strings' => array( 'title' => 'Betaling', 'pay' => 'Betaal {amount}' ) );
		$preview = $this->execute( 'validate-translations', $draft );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/D', $preview['revision'] );
		self::assertNotContains( 'title', $preview['missing'] );
		self::assertContains( 'paid', $preview['missing'] );
		self::assertSame( $original, Texts::overrides() );

		$first = $this->execute( 'save-translations', $draft + array( 'revision' => $preview['revision'] ) );
		self::assertNotSame( $preview['revision'], $first['revision'] );
		$rows = array_column( $this->execute( 'list-languages' )['languages'], null, 'language' );
		self::assertFalse( $rows['nl']['bundled'] );
		$read = $this->execute( 'get-translations', $language );
		self::assertSame( $rows['nl']['total'] - count( $read['missing'] ), $rows['nl']['translated'] );
		self::assertSame( $first['revision'], $read['revision'] );
		self::assertSame( 'Betaling', $read['strings']['title'] );
		self::assertContains( 'paid', $read['missing'] );
		self::assertSame( 'Payment received.', $read['strings']['paid'] );

		$patch = $language + array( 'revision' => $read['revision'], 'strings' => array( 'title' => '', 'paid' => 'Betaling ontvangen.' ) );
		$second = $this->execute( 'save-translations', $patch );
		self::assertContains( 'title', $second['missing'] );
		self::assertNotContains( 'paid', $second['missing'] );

		$delete = $language + array( 'confirm' => 'nl' );
		$stale = array( 'revision' => $read['revision'] );
		self::assertInstanceOf( WP_Error::class, $this->ability( 'save-translations' )->execute( $draft + $stale ) );
		self::assertInstanceOf( WP_Error::class, $this->ability( 'delete-language' )->execute( $delete + $stale ) );
		$current = $this->execute( 'get-translations', $language );
		self::assertSame( $second['revision'], $current['revision'] );
		self::assertSame( 'Invoice payment', $current['strings']['title'] );
		self::assertSame( 'Betaal {amount}', $current['strings']['pay'] );
		self::assertSame( 'Betaling ontvangen.', Texts::for_language( 'nl' )['paid'] );

		$removed = $this->execute( 'delete-language', $delete + array( 'revision' => $current['revision'] ) );
		self::assertTrue( $removed['deleted'] );
		self::assertNotContains( 'nl', array_column( $this->execute( 'list-languages' )['languages'], 'language' ) );
		self::assertSame( $original, Texts::overrides() );
		self::assertSame( $documents, get_option( Documents::OPTION ) );
	}

	protected function tearDown(): void {
		delete_option( Texts::OPTION );
		delete_option( Documents::OPTION );
		wp_set_current_user( 0 );
	}
}
