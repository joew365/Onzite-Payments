<?php

use Onzite\Payments\Admin\Settings;
use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class DocumentsTest extends TestCase {
	private const OPTION = 'onz_payments_documents';
	private const MERCHANT = array( 'policy_url' => 'https://example.test/old', 'policy_version' => '1' );
	private int $id;
	private array $input;

	protected function setUp(): void {
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		Settings::register();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'option_page' => self::OPTION, '_wpnonce' => wp_create_nonce( self::OPTION . '-options' ) );
		$this->id = wp_insert_post( array(
			'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Current terms',
			'post_content' => '<!-- wp:paragraph --><p>First <strong>version</strong></p><!-- /wp:paragraph -->',
		) );
		$this->input = array( 'language' => 'sv', 'mode' => 'optional', 'sources' => array() );
		foreach ( array( 'terms', 'cancellation_policy', 'privacy', 'general_info', 'company', 'additional_info' ) as $key ) {
			$this->input['sources'][ $key ] = array( 'source' => 'default', 'url' => '' );
		}
		$this->input['sources']['terms']['source'] = 'post:' . $this->id;
	}

	protected function tearDown(): void {
		delete_option( self::OPTION );
		delete_option( Texts::OPTION );
		wp_delete_post( $this->id, true );
		wp_set_current_user( 0 );
		$_POST = $_GET = array();
	}

	public function test_defaults_links_edits_and_unpublishing(): void {
		self::assertTrue( class_exists( Documents::class ) );
		$old = Documents::resolve( 'en', self::MERCHANT );
		self::assertTrue( $old['valid'] );
		self::assertSame( 'required', $old['mode'] );
		self::assertSame( self::MERCHANT['policy_url'], $old['documents']['terms']['url'] );
		self::assertFalse( Documents::resolve( 'en', array() )['valid'] );
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		$view = Documents::resolve( 'sv', self::MERCHANT );
		self::assertTrue( $view['valid'] );
		self::assertSame( 'optional', $view['mode'] );
		self::assertSame( '<p>First <strong>version</strong></p>', $view['documents']['terms']['html'] );
		self::assertSame( $view['documents']['terms']['url'], $view['documents']['cancellation_policy']['url'] );
		self::assertSame( $old['documents'], Documents::resolve( 'en', self::MERCHANT )['documents'] );
		wp_update_post( array( 'ID' => $this->id, 'post_content' => '<p>Edited</p>' ) );
		self::assertNotSame( $view['documents']['terms']['digest'], Documents::resolve( 'sv', self::MERCHANT )['documents']['terms']['digest'] );
		foreach ( array( array( 'post_password' => 'secret' ), array( 'post_password' => '', 'post_status' => 'private' ), array( 'post_status' => 'draft' ) ) as $change ) {
			wp_update_post( array( 'ID' => $this->id ) + $change );
			self::assertFalse( Documents::resolve( 'sv', self::MERCHANT )['valid'] );
		}
	}

	public function test_no_execution_or_silent_loss(): void {
		self::assertTrue( class_exists( Documents::class ) );
		update_option( self::OPTION, $this->input );
		foreach ( array(
			'<p>[shortcode]</p>', '<form>Pay</form>', '<script>alert(1)</script>', '<img src="https://tracking.test/pixel">',
			'<!-- wp:latest-posts /-->', '<p onclick="oops()">Text</p>', '<a href="javascript:alert(1)">Read</a>',
			'<!-- wp:paragraph --><p>Part</p>', '<!-- hidden terms -->',
		) as $unsafe ) {
			wp_update_post( array( 'ID' => $this->id, 'post_content' => '<p>Start</p>' . $unsafe ) );
			self::assertFalse( Documents::resolve( 'sv', self::MERCHANT )['valid'], $unsafe );
		}
	}

	public function test_atomic_authorization_and_sources(): void {
		self::assertFalse( update_option( self::OPTION, array( 'mode' => 'maybe' ) + $this->input ) );
		self::assertFalse( update_option( self::OPTION, array( 'processor' => 'other' ) + $this->input ) );
		$this->input['sources']['general_info'] = array( 'source' => 'external', 'url' => 'http://example.test' );
		self::assertFalse( update_option( self::OPTION, $this->input ) );
		$this->input['sources']['general_info']['url'] = 'https://example.test/info';
		$nonce = $_POST['_wpnonce'];
		$_POST['_wpnonce'] = 'bad';
		self::assertFalse( update_option( self::OPTION, $this->input ) );
		wp_set_current_user( 0 );
		$_POST['_wpnonce'] = $nonce;
		self::assertFalse( update_option( self::OPTION, $this->input ) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		self::assertTrue( Documents::resolve( 'sv', array() )['documents']['general_info']['visible'] );
	}

	public function test_static_lists_tables_and_localized_redsys_wording(): void {
		$content = '<!-- wp:heading --><h2 class="wp-block-heading">Conditions</h2><!-- /wp:heading -->' .
			'<!-- wp:list --><ul><!-- wp:list-item --><li>Seven days</li><!-- /wp:list-item --></ul><!-- /wp:list -->' .
			'<figure class="wp-block-table"><table><tbody><tr><td>50%</td></tr></tbody></table></figure>' .
			'<p><a href="https://example.test/notice">See notice</a></p>';
		wp_update_post( array( 'ID' => $this->id, 'post_content' => $content ) );
		$this->input['mode'] = 'hidden';
		self::assertTrue( update_option( self::OPTION, $this->input ) );
		$base = array( 'sv' => array( 'acknowledge' => 'Villkor', 'policy' => 'Avbokning' ), 'de' => array( 'terms' => 'AGB' ) );
		update_option( Texts::OPTION, $base );
		update_option( Texts::OPTION, array( 'sv' => array( 'acknowledge_redsys' => 'Jag accepterar {terms}' ) ) );
		$view = Documents::resolve( 'sv', array() );
		self::assertTrue( $view['valid'] );
		self::assertSame( 'hidden', $view['mode'] );
		self::assertSame( 'Jag accepterar {terms}', $view['text'] );
		self::assertSame( 'Avbokning', $view['documents']['cancellation_policy']['label'] );
		self::assertSame( 'AGB', Documents::resolve( 'de', self::MERCHANT )['documents']['terms']['label'] );
		self::assertStringContainsString( '<li>Seven days</li>', $view['documents']['terms']['html'] );
		self::assertStringContainsString( '<td>50%</td>', $view['documents']['terms']['html'] );
		self::assertStringNotContainsString( 'class=', $view['documents']['terms']['html'] );
		update_option( Texts::OPTION, array( 'sv' => array( 'acknowledge_redsys' => '' ) ) );
		self::assertSame( 'Villkor', Documents::resolve( 'sv', array() )['text'] );
	}

	public function test_broken_settings_never_revert_to_legacy(): void {
		add_filter( 'pre_option_' . self::OPTION, static fn() => array( 'languages' => array( 'sv' => array( 'terms' => null ) ) ) );
		self::assertFalse( Documents::resolve( 'sv', self::MERCHANT )['valid'] );
	}

	public function test_native_privacy_and_selected_public_custom_content(): void {
		register_post_type( 'onz_public_rules', array( 'public' => true ) );
		$privacy = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Privacy' ) );
		$old = get_option( 'wp_page_for_privacy_policy' );
		try {
			update_option( 'wp_page_for_privacy_policy', $privacy );
			self::assertSame( get_permalink( $privacy ), Documents::resolve( 'sv', self::MERCHANT )['documents']['privacy']['url'] );
			$merchant = self::MERCHANT + array( 'privacy_url' => 'https://example.test/legacy' );
			self::assertSame( $merchant['privacy_url'], Documents::resolve( 'sv', $merchant )['documents']['privacy']['url'] );
			wp_update_post( array( 'ID' => $this->id, 'post_type' => 'onz_public_rules' ) );
			$this->input['sources']['privacy'] = array( 'source' => 'external', 'url' => 'https://example.test/custom' );
			self::assertTrue( update_option( self::OPTION, $this->input ) );
			$view = Documents::resolve( 'sv', $merchant );
			self::assertTrue( $view['valid'] );
			self::assertSame( 'https://example.test/custom', $view['documents']['privacy']['url'] );
			$this->input['language'] = 'de';
			$this->input['sources']['terms'] = array( 'source' => 'external', 'url' => 'https://example.test/de' );
			self::assertTrue( update_option( self::OPTION, $this->input ) );
			self::assertSame( $view, Documents::resolve( 'sv', $merchant ) );
			unregister_post_type( 'onz_public_rules' );
			self::assertFalse( Documents::resolve( 'sv', $merchant )['valid'] );
		} finally {
			update_option( 'wp_page_for_privacy_policy', $old );
			wp_delete_post( $privacy, true );
		}
	}

	public function test_custom_language_preview_inherits_active_english_defaults(): void {
		update_option( Texts::OPTION, array( 'en' => array( 'terms' => 'Travel rules' ), 'es' => array() ) );
		$_GET = array( 'language' => 'es' );
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		self::assertStringContainsString( 'data-default="Travel rules"', $html );
		self::assertStringContainsString( 'data-missing="terms"', $html );
	}

	public function test_translation_editor(): void {
		self::assertSame( array(), Settings::sanitize( array( 'sv' => array( 'acknowledge' => '{bad}' ) ) ) );
		self::assertSame( array(), Settings::sanitize( array( 'sv' => array( 'pay' => 'Pay {amount} {bad}' ) ) ) );
		$_GET = array( 'tab' => 'translations' );
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		self::assertStringContainsString( 'data-token="{terms}"', $html );
		self::assertStringContainsString( 'acknowledge_redsys', $html );
		$_GET = array( 'tab' => 'legal' );
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		self::assertStringContainsString( 'post:' . $this->id, $html );
		self::assertStringContainsString( $_POST['_wpnonce'], $html );
	}
}
