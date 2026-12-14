<?php
use Onzite\Payments\Checkout\Disclosure;
use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/checkout-fixture.php';

final class DocumentPrivacyTest extends TestCase {
	private int $post_id;

	protected function setUp(): void {
		checkout_fixture();
		$this->post_id = wp_insert_post( array(
			'post_status' => 'publish', 'post_title' => 'Travel rules',
			'post_content' => '<p><a href="https://example.test/more">Details</a></p><p>Final clause</p>',
		) );
		$sources = array_fill_keys( Documents::KEYS, array( 'source' => 'default' ) );
		$sources['terms']['source'] = 'post:' . $this->post_id;
		$sources['privacy'] = array( 'source' => 'external', 'url' => 'https://privacy.example.test/' );
		update_option( Documents::OPTION, array( 'languages' => array( 'en' => $sources ) ) );
	}

	protected function tearDown(): void {
		delete_option( Documents::OPTION );
		wp_delete_post( $this->post_id, true );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	public function test_redisplayed_payer_data_stays_out_of_document_links_and_print(): void {
		$base = registration_config()['checkout_url'];
		$terms = registration_terms();
		$locator = registration_post( $terms )->get_data()['request_id'];
		$token = $terms['access']['token'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $token ), array(), $base )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $locator );
		$view = Page::resolve( 'GET', true, $query, $jar, $base )['view'];
		$form = array( 'submission' => $view['submission'], 'email' => 'invalid-private-email', 'comment' => 'Private itinerary' );
		$result = Page::resolve( 'POST', true, $query, $jar, $base, $form );
		self::assertSame( 422, $result['status'] );
		$html = Page::render( $result['view'] );
		self::assertStringContainsString( $form['email'], $html );
		self::assertStringContainsString( $form['comment'], $html );

		$tags = new WP_HTML_Tag_Processor( $html );
		$local = array();
		$external = array();
		while ( $tags->next_tag( 'a' ) ) {
			self::assertSame( 'noopener noreferrer', $tags->get_attribute( 'rel' ) );
			self::assertSame( '_blank', $tags->get_attribute( 'target' ) );
			$url = $tags->get_attribute( 'href' );
			if ( null === $tags->get_attribute( 'data-onz-document' ) ) {
				$external[] = $url;
				continue;
			}
			parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $params );
			$local[] = $params['onz_document'];
			self::assertSame( $base, strtok( $url, '?' ) );
			self::assertEqualsCanonicalizing( array( 'onz_document', 'onz_digest', 'onz_language' ), array_keys( $params ) );
			$print = Disclosure::standalone( $params, Documents::resolve( 'en', registration_config()['checkout_merchant'] ), 'en', 'nonce' );
			self::assertStringContainsString( 'Final clause', $print );
			foreach ( array( $token, $locator, $cookie['value'], $view['payer_digest'], $terms['reference'], ...array_values( $form ) ) as $private ) {
				self::assertStringNotContainsString( $private, $url . $print );
			}
		}
		self::assertEqualsCanonicalizing( array( 'terms', 'cancellation_policy' ), $local );
		self::assertSame( array( 'https://privacy.example.test/' ), $external );
		$frame = new WP_HTML_Tag_Processor( $html );
		self::assertTrue( $frame->next_tag( 'iframe' ) );
		self::assertSame( 'no-referrer', $frame->get_attribute( 'referrerpolicy' ) );
	}
}
