<?php
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class SameLinkRecoveryTest extends TestCase {
	private const URL = 'https://example.test/?page_id=42';
	private array $terms;
	private array $query;
	private array $payer;
	private array $form;
	private array $order;

	protected function setUp(): void {
		verification_fixture();
		$GLOBALS['registration_config']['checkout_url'] = self::URL;
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] = array( '9915' => 'synthetic-terminal-test' );
	}

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function start( string $language = 'en' ): void {
		$this->terms = registration_terms() + array( 'locale' => $language );
		$this->query = array( 'page_id' => '42', 'r' => registration_post( $this->terms )->get_data()['request_id'] );
		wp_set_current_user( 0 );
		$this->payer = $this->open_invoice();
		$this->form = array( 'submission' => $this->get( $this->payer )['submission'], 'ack' => '1',
			'email' => 'first@example.test', 'comment' => 'Private trip details' );
		$result = Page::resolve( 'POST', true, $this->query, $this->payer, self::URL, $this->form );
		$encoded = $result['handoff']['fields']['Ds_MerchantParameters'];
		$this->order = json_decode( base64_decode( strtr( $encoded, '-_', '+/' ) ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function open_invoice(): array {
		$result = Page::resolve( 'GET', true, array( 'page_id' => '42', 'token' => $this->terms['access']['token'] ), array(), self::URL );
		self::assertSame( self::URL . '&r=' . $this->query['r'], $result['location'] );
		return array( $result['cookie']['name'] => $result['cookie']['value'] );
	}

	private function get( array $cookies ): array {
		return Page::resolve( 'GET', true, $this->query, $cookies, self::URL )['view'];
	}

	private function notify( string $code ): void {
		$params = array( 'Ds_Order' => $this->order['DS_MERCHANT_ORDER'], 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => $code );
		self::assertSame( 200, verification_post( verification_fields( $params ) )->get_status() );
	}

	private function pending_link( array $view, string $label = 'Check again' ): array {
		self::assertSame( 'pending', $view['access_status'] );
		$before = $_GET;
		try {
			$_GET = $this->query + array( 'Ds_Response' => '0000', 'extra' => 'untrusted' );
			$html = Page::render( $view );
		} finally {
			$_GET = $before;
		}
		foreach ( array( '<form', $this->form['email'], $this->form['comment'], $this->terms['reference'],
			$this->order['DS_MERCHANT_ORDER'], $this->terms['access']['token'], $this->form['submission'] ) as $private ) {
			self::assertStringNotContainsString( $private, $html );
		}
		self::assertSame( 1, preg_match( '/<a [^>]*href="([^"]+)"[^>]*>' . $label . '<\/a>/', $html, $match ), 'Missing GET status link' );
		$url = html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		self::assertSame( self::URL . '&r=' . $this->query['r'], $url );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	public static function languages(): array {
		return array(
			'en' => array( 'en', 'Check again', 'Do not pay again', 'contact us', 'The payment status does not refresh automatically.' ),
			'sv' => array( 'sv', 'Kontrollera igen', 'Betala inte igen', 'kontakta oss', 'Betalningsstatusen uppdateras inte automatiskt.' ),
			'de' => array( 'de', 'Erneut prüfen', 'Bitte zahlen Sie nicht erneut', 'kontaktieren Sie uns', 'Der Zahlungsstatus wird nicht automatisch aktualisiert.' ),
		);
	}

	#[DataProvider( 'languages' )]
	public function test_repeated_pay_offers_localized_get_without_resubmitting( string $language, string $label, string $warning, string $help, string $reminder ): void {
		$this->start( $language );
		$result = Page::resolve( 'POST', true, $this->query, $this->payer, self::URL, $this->form );
		self::assertArrayNotHasKey( 'handoff', $result );
		$query = $this->pending_link( $result['view'], $label );
		$again = Page::resolve( 'GET', true, $query, $this->payer, self::URL );
		self::assertSame( $result, $again );
		$html = Page::render( $again['view'] );
		// The timed reminder may replace only the status text. Help must survive without JavaScript too.
		self::assertSame( 1, preg_match( '/<p role="status" data-onz-payments-pending-message="([^"]+)">([^<]+)<\/p>/', $html, $notice ) );
		self::assertSame( $reminder, $notice[1] );
		self::assertNotSame( $notice[1], $notice[2] );
		$persistent = str_replace( $notice[0], '', $html );
		self::assertStringContainsString( $warning, $persistent );
		self::assertStringContainsString( $help, $persistent );
	}

	public function test_new_browser_can_retry_after_closure_without_inheriting_payer_details(): void {
		global $wpdb;
		$this->start();
		$this->notify( '9142' );
		$query = $this->pending_link( $this->get( $this->open_invoice() ) );
		$this->notify( '9915' );
		$fresh = $this->open_invoice();
		$decision = Page::resolve( 'GET', true, $query, $fresh, self::URL )['view'];
		$html = Page::render( $decision );
		self::assertStringContainsString( 'value="retry">Try again', $html );
		self::assertStringContainsString( 'value="abort">Abort', $html );
		$retry = Page::resolve( 'POST', true, $query, $fresh, self::URL, array( 'action' => 'retry', 'decision_key' => $decision['decision_key'] ) );
		self::assertArrayNotHasKey( 'handoff', $retry );
		$form = Page::render( $retry['view'] );
		self::assertStringContainsString( 'name="submission"', $form );
		self::assertTrue( $retry['view']['configured'] );
		foreach ( array( $this->form['email'], $this->form['comment'], $this->form['submission'], 'checked="checked"' ) as $private ) {
			self::assertStringNotContainsString( $private, $html . $form );
		}
		self::assertSame( array( $this->order['DS_MERCHANT_ORDER'] ), $wpdb->get_col( $wpdb->prepare(
			'SELECT merchant_order FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_attempts', $query['r']
		) ) );
	}

	public function test_check_after_late_sale_returns_receipt_only_with_payer_access(): void {
		$this->start();
		parse_str( wp_parse_url( $this->order['DS_MERCHANT_URLKO'], PHP_URL_QUERY ), $return );
		$cookie = Page::resolve( 'GET', true, $return, array(), self::URL )['cookie'];
		$status = array( $cookie['name'] => $cookie['value'] );
		$query = $this->pending_link( $this->get( $status ) );
		$this->notify( '0000' );
		$minimal = Page::resolve( 'GET', true, $query, $status, self::URL )['view'];
		self::assertSame( array( 'access_status' => 'paid', 'locale' => 'en', 'environment' => 'sandbox' ), $minimal );
		self::assertSame( array(), $this->get( array() ) );
		$receipt = $this->get( $this->open_invoice() );
		self::assertSame( 'receipt', $receipt['access_status'] );
		self::assertSame( $this->order['DS_MERCHANT_ORDER'], $receipt['receipts'][0]['merchant_order'] );
	}
}
