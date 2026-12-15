<?php
use Onzite\Payments\Checkout\Disclosure;
use Onzite\Payments\Checkout\Documents;
use Onzite\Payments\Checkout\Access;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Checkout\Texts;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class CheckoutDisclosureTest extends TestCase {
	private array $query;
	private array $jar;
	private string $url;

	protected function setUp(): void {
		verification_fixture();
		$this->url = registration_config()['checkout_url'];
		$terms = registration_terms();
		$this->query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $this->url )['cookie'];
		$this->jar = array( $cookie['name'] => $cookie['value'] );
		$GLOBALS['registration_config']['checkout_merchant']['privacy_url'] = 'https://example.test/privacy';
	}

	protected function tearDown(): void {
		delete_option( Documents::OPTION );
		delete_option( Texts::OPTION );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function view(): array {
		return Page::resolve( 'GET', true, $this->query, $this->jar, $this->url )['view'];
	}

	private function post( array $form ): array {
		return Page::resolve( 'POST', true, $this->query, $this->jar, $this->url, $form );
	}

	private function evidence(): array {
		global $wpdb;
		return json_decode( $wpdb->get_var( $wpdb->prepare( 'SELECT acknowledgement FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $this->query['r'] ) ), true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_validation_keeps_only_the_current_payers_inputs_and_escapes_them(): void {
		$form = array( 'submission' => $this->view()['submission'], 'ack' => '1', 'email' => 'bad', 'comment' => '</textarea><script>alert(1)</script>' );
		$result = $this->post( $form );
		self::assertSame( 422, $result['status'] );
		$html = Page::render( $result['view'] );
		self::assertStringContainsString( 'value="bad"', $html );
		self::assertStringContainsString( '&lt;/textarea&gt;', $html );
		self::assertStringContainsString( "checked='checked'", $html );
		self::assertArrayNotHasKey( 'comment', $this->view() );
		self::assertSame( 422, $this->post( array( 'ack' => array( '1' ), 'email' => 'a@example.test', 'comment' => '' ) + $form )['status'] );
	}

	public function test_changed_document_redisplays_unchecked_and_preserves_input(): void {
		$html = Page::render( $this->view() );
		preg_match_all( '/type="hidden" name="([^"]+)" value="([^"]+)"/', $html, $fields );
		$form = array_combine( $fields[1], $fields[2] ) + array( 'email' => 'a@example.test', 'ack' => '1' );
		$GLOBALS['registration_config']['checkout_merchant']['policy_url'] = 'https://example.test/amended';
		$result = $this->post( $form );
		self::assertArrayNotHasKey( 'handoff', $result );
		self::assertArrayHasKey( 'view', $result );
		$current = Page::render( $result['view'] );
		self::assertStringContainsString( 'https://example.test/amended', $current );
		self::assertStringContainsString( 'a@example.test', $current );
		self::assertStringNotContainsString( "checked='checked'", $current );
	}

	public function test_required_evidence_and_safe_links(): void {
		$view = $this->view();
		$html = Page::render( $view );
		self::assertStringContainsString( 'rel="noopener noreferrer"', $html );
		self::assertStringContainsString( 'https://example.test/privacy', $html );
		$form = array( 'submission' => $view['submission'], 'email' => 'a@example.test', 'mode' => 'hidden' );
		self::assertSame( 422, $this->post( $form )['status'] );
		self::assertArrayHasKey( 'handoff', $this->post( $form + array( 'ack' => '1' ) ) );
		$ack = $this->evidence();
		self::assertSame( 'redsys', $ack['processor'] );
		self::assertSame( 'required', $ack['mode'] );
		self::assertSame( 'accepted', $ack['response'] );
		self::assertSame( 'en', $ack['language'] );
		self::assertSame( 'https://example.test/privacy', $ack['documents']['privacy']['url'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $ack['submitted_at'] );
	}

	public function test_uninstalled_language_keeps_its_formats_when_copy_falls_back_to_english(): void {
		update_option( Texts::OPTION, array( 'en' => array( 'amount_format' => 'sv', 'date_format' => 'de' ) ) );
		$view = $this->view();
		$view['expires_at'] = '2026-12-15T12:23:00Z';
		$spanish = Page::render( array( 'locale' => 'es' ) + $view );
		self::assertStringContainsString( 'lang="en"', $spanish );
		self::assertStringContainsString( '15/12/2026', $spanish );
		self::assertStringContainsString( "Pay 12,50\u{00A0}€", $spanish );
		self::assertStringContainsString( 'Pay €12.50', Page::render( array( 'locale' => 'fr' ) + $view ) );
	}

	public function test_language_formats_apply_to_due_pay_and_receipt_without_changing_evidence(): void {
		$es = array( 'pay' => 'Pagar {amount}' );
		update_option( Texts::OPTION, array( 'es' => $es, 'fr' => array(), 'en' => array( 'amount_format' => 'sv' ) ) );
		$view = $this->view();
		$view['locale'] = 'es';
		$view['total_cents'] = 123405;
		$view['expires_at'] = '2026-12-15T12:23:00Z';
		$html = Page::render( $view );
		self::assertSame( 2, substr_count( $html, "1.234,05\u{00A0}€" ) );
		self::assertStringContainsString( 'Pagar 1.234,05', $html );
		self::assertStringContainsString( '15/12/2026', $html );
		$receipt = array(
			'access_status' => 'receipt', 'reference' => 'RC5', 'locale' => 'es',
			'receipts' => array( array(
				'merchant_order' => '000012345678', 'amount_cents' => 123405,
				'verified_at' => '2026-12-15T10:00:00Z', 'authorization_code' => null,
			) ),
		);
		$rendered = Page::render( $receipt );
		self::assertStringContainsString( "1.234,05\u{00A0}€", $rendered );
		self::assertStringContainsString( '2026-12-15T10:00:00Z', $rendered );
		self::assertStringContainsString( '€1,234.05', Page::render( array( 'locale' => 'fr' ) + $view ) );
		update_option( Texts::OPTION, array( 'es' => $es + array( 'amount_format' => 'sv', 'date_format' => 'de' ) ) );
		self::assertStringContainsString( "Pagar 1\u{00A0}234,05\u{00A0}€", Page::render( $view ) );
		self::assertStringContainsString( '15.12.2026', Page::render( $view ) );
	}

	public function test_receipt_uses_its_own_environment_and_merchant_details(): void {
		$merchant = array( 'name' => 'Company', 'licence' => 'L-456', 'website' => 'https://example.test/company', 'tax_id' => 'VAT123' );
		$receipt = array( 'access_status' => 'receipt', 'receipts' => array(), 'reference' => 'TEST', 'locale' => 'de' );
		$html = Page::render( $receipt + array( 'environment' => 'sandbox' ), $merchant );
		self::assertStringContainsString( 'L-456', $html );
		self::assertStringContainsString( 'VAT123', $html );
		self::assertStringContainsString( 'href="https://example.test/company"', $html );
		self::assertStringContainsString( Texts::for_language( 'de' )['sandbox'], $html );
		self::assertStringNotContainsString( Texts::for_language( 'de' )['sandbox'], Page::render( $receipt + array( 'environment' => 'production' ), $merchant ) );
	}

	public function test_local_document_is_standalone_and_digest_bound(): void {
		$source = array( 'mode' => 'optional', 'text' => 'Read {terms} & <bad>', 'documents' => array(
			'terms' => array( 'visible' => true, 'label' => 'Travel rules', 'html' => '<a href="https://example.test/more">More</a><p>Last paragraph</p>',
				'url' => 'https://example.test/terms', 'digest' => hash( 'sha256', 'terms' ) ),
		) );
		$ack = Disclosure::evidence( $source, 'en', $this->url );
		self::assertStringNotContainsString( 'Last paragraph', wp_json_encode( $ack ) );
		self::assertStringContainsString( 'Read Travel rules & <bad>', $ack['text'] );
		ob_start();
		Disclosure::render( $ack, 'checkout', false, Texts::for_language( 'en' ) );
		$markup = ob_get_clean();
		self::assertMatchesRegularExpression( '/<label[^>]*>\s*<input[^>]*aria-labelledby="checkout-wording"[^>]*>\s*<\/label>/', $markup );
		self::assertStringContainsString( '<span id="checkout-wording">Read <a ', $markup );
		parse_str( wp_parse_url( $ack['documents']['terms']['url'], PHP_URL_QUERY ), $query );
		$html = Disclosure::standalone( $query, $source, 'en', 'nonce' );
		self::assertStringContainsString( '<p>Last paragraph</p>', $html );
		self::assertStringContainsString( 'target="_blank"', $html );
		self::assertStringContainsString( 'rel="noopener noreferrer"', $html );
		self::assertStringNotContainsString( '<form', $html );
		$source['documents']['terms']['digest'] = hash( 'sha256', 'updated' );
		self::assertNull( Disclosure::standalone( $query, $source, 'en', 'nonce' ) );
	}

	public function test_validation_only_prompts_for_required_acknowledgement(): void {
		foreach ( array( 'hidden', 'optional', 'required' ) as $mode ) {
			update_option( Documents::OPTION, array( 'processors' => array( 'redsys' => $mode ) ) );
			$result = $this->post( array( 'submission' => $this->view()['submission'], 'email' => 'bad', 'comment' => '' ) );
			self::assertSame( 422, $result['status'] );
			foreach ( Texts::bundled_languages() as $locale ) {
				$view = $result['view'];
				$view['locale'] = $locale;
				$text = Texts::bundled( $locale );
				$html = Page::render( $view );
				if ( 'required' !== $mode ) {
					self::assertStringNotContainsString( esc_html( $text['invalid'] ), $html );
				}
				$key = 'required' === $mode ? 'invalid' : 'invalid_fields';
				self::assertStringContainsString( '<p role="alert">' . esc_html( $text[ $key ] ) . '</p>', $html );
			}
		}
	}

	public function test_hidden_ignores_forged_consent_and_keeps_disclosures(): void {
		update_option( Documents::OPTION, array( 'processors' => array( 'redsys' => 'hidden' ) ) );
		$view = $this->view();
		$html = Page::render( $view );
		self::assertStringNotContainsString( 'name="ack"', $html );
		self::assertStringContainsString( 'Terms and conditions', $html );
		self::assertStringContainsString( 'Privacy policy', $html );
		$form = array( 'submission' => $view['submission'], 'email' => 'a@example.test', 'ack' => '1' );
		self::assertArrayHasKey( 'handoff', $this->post( $form ) );
		self::assertSame( 'not_shown', $this->evidence()['response'] );
		self::assertSame( '', $this->evidence()['text'] );
	}

	public function test_optional_unchecked_is_never_restored_as_consent(): void {
		update_option( Documents::OPTION, array( 'processors' => array( 'redsys' => 'optional' ) ) );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] = array( '9915' => 'synthetic-terminal-test' );
		$form = array( 'submission' => $this->view()['submission'], 'email' => 'a@example.test', 'comment' => 'Keep this' );
		self::assertSame( 422, $this->post( $form + array( 'ack' => 'true' ) )['status'] );
		$fields = $this->post( $form )['handoff']['fields'];
		self::assertSame( 'unchecked', $this->evidence()['response'] );
		$params = json_decode( base64_decode( strtr( $fields['Ds_MerchantParameters'], '-_', '+/' ) ), true );
		$failure = array( 'Ds_Order' => $params['DS_MERCHANT_ORDER'], 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '9915' );
		self::assertSame( 200, verification_post( verification_fields( $failure ) )->get_status() );
		$retry = $this->post( array( 'decision_key' => $this->view()['decision_key'], 'action' => 'retry' ) )['view'];
		self::assertSame( 'Keep this', $retry['comment'] );
		self::assertSame( 'a@example.test', $retry['email'] );
		self::assertFalse( $retry['acknowledged'] );
	}

	public function test_link_labels_wording_and_local_edits_invalidate_the_form(): void {
		$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Terms', 'post_content' => '<p>Original clause</p>' ) );
		try {
			$selections = array_fill_keys( Documents::KEYS, array( 'source' => 'default' ) );
			$selections['terms']['source'] = 'post:' . $id;
			update_option( Documents::OPTION, array( 'languages' => array( 'en' => $selections ) ) );
			$initial = $this->view();
			update_option( Texts::OPTION, array( 'en' => array( 'acknowledge' => 'Read {terms}' ) ) );
			$wording = $this->view();
			update_option( Texts::OPTION, array( 'en' => array( 'acknowledge' => 'Read {terms}', 'terms' => 'Travel rules' ) ) );
			$label = $this->view();
			wp_update_post( array( 'ID' => $id, 'post_content' => '<p>Amended clause</p>' ) );
			$current = $this->view();
			self::assertCount( 4, array_unique( array_column( array( $initial, $wording, $label, $current ), 'submission' ) ) );
			$form = array( 'email' => 'a@example.test', 'ack' => '1' );
			self::assertArrayNotHasKey( 'handoff', $this->post( $form + array( 'submission' => $label['submission'] ) ) );
			self::assertArrayHasKey( 'handoff', $this->post( $form + array( 'submission' => $current['submission'] ) ) );
			$ack = $this->evidence();
			self::assertSame( 'Read Travel rules (required)', $ack['text'] );
			self::assertSame( 'Travel rules', $ack['documents']['terms']['label'] );
			self::assertStringNotContainsString( 'Amended clause', wp_json_encode( $ack ) );
		} finally {
			wp_delete_post( $id, true );
		}
	}

	public function test_historical_policy_only_submission_without_digest_is_still_spent(): void {
		global $wpdb;
		$view = $this->view();
		$row = $wpdb->get_row( Access::grant_sql( $this->query['r'] ), ARRAY_A );
		$legacy = array( 'text' => 'Original policy', 'policy_url' => 'https://example.test/old', 'privacy_url' => '', 'policy_version' => '1' );
		$terms = array( get_current_blog_id(), $row['request_id'], $row['environment'], $row['type'], $row['user_id'],
			$row['reference'], $row['description'], $row['total_cents'], $row['currency'], $row['expires_at'],
			(string) $row['submission_generation'], 'en', $legacy, $view['payer_digest'] );
		$old_key = hash_hmac( 'sha256', wp_json_encode( $terms ), wp_salt( 'nonce' ) );
		$form = array( 'email' => 'a@example.test', 'ack' => '1', 'submission' => $view['submission'] );
		self::assertArrayHasKey( 'handoff', $this->post( $form ) );
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'submission_digest' => null, 'acknowledgement' => wp_json_encode( $legacy ) ),
			array( 'request_id' => $row['request_id'] ) );
		self::assertSame( 'pending', $this->post( array( 'submission' => $old_key ) )['view']['access_status'] );
	}
}
