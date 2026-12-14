<?php
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Payments\ReceiptStore;
use Onzite\Payments\Payments\Reconciliation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class RetryProofTest extends TestCase {
	private const PROOFS = array( '9915' => 'A', '9142' => 'timeout-2', '0101' => 'decline_1.0' );
	private array $query;
	private array $cookies;
	private array $attempt;

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function configure( mixed $proofs ): void {
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['final_unpaid_evidence'] = $proofs;
	}

	private function start( mixed $proofs = self::PROOFS ): void {
		global $wpdb;
		verification_fixture();
		$this->configure( $proofs );
		$terms = registration_terms();
		$this->query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$this->cookies = array( $cookie['name'] => $cookie['value'] );
		$result = Page::resolve( 'POST', true, $this->query, $this->cookies, $url, array(
			'submission' => $this->view()['submission'], 'ack' => '1', 'email' => 'fixture@example.test',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$this->attempt = $wpdb->get_row( $wpdb->prepare(
			'SELECT attempt_id, merchant_order, final_unpaid_evidence FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $this->query['r']
		), ARRAY_A );
	}

	private function view(): array {
		return Page::resolve( 'GET', true, $this->query, $this->cookies, registration_config()['checkout_url'] )['view'];
	}

	private function notify( string $response, array $extra = array() ): void {
		$params = array( 'Ds_Order' => $this->attempt['merchant_order'], 'Ds_MerchantCode' => '999000123',
			'Ds_Terminal' => '001', 'Ds_Amount' => '1250', 'Ds_Currency' => '978',
			'Ds_TransactionType' => '0', 'Ds_Response' => $response );
		self::assertSame( 200, verification_post( verification_fields( $params + $extra ) )->get_status() );
	}

	private function portal( string $response, mixed $code = '', bool $sale = false ): bool {
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$id = $this->attempt['attempt_id'];
		return Reconciliation::submit( array(
			'attempt_id' => $id, '_wpnonce' => wp_create_nonce( Reconciliation::nonce_action( 'sandbox', $id ) ),
			'decision' => $sale ? 'sale' : 'final_unpaid', 'closed' => $sale ? '' : '1', 'merchant_order' => $this->attempt['merchant_order'],
			'merchantcode' => '999000123', 'terminal' => '001', 'amount' => '1250', 'currency' => '978',
			'transactiontype' => '0', 'response' => $response, 'authorisationcode' => $code,
			'redsys_reference' => 'OP-18', 'evidence_reference' => 'CASE-18',
		) );
	}

	public static function malformed_maps(): iterable {
		// In PHP a numeric response can select a matching single byte from a string.
		yield 'string offset' => array( str_repeat( 'A', 9916 ) );
		yield 'invalid sibling key' => array( self::PROOFS + array( '101' => 'other' ) );
		yield 'success' => array( self::PROOFS + array( '0000' => 'other' ) );
		yield 'refund' => array( self::PROOFS + array( '0900' => 'other' ) );
		foreach ( array( 'integer' => 7, 'nested' => array( 'A' ), 'empty' => '', 'newline' => "bad\n", 'long' => str_repeat( 'a', 101 ) ) as $name => $id ) {
			yield $name => array( self::PROOFS + array( '0102' => $id ) );
		}
	}

	public function test_proofs_exceeding_text_storage_disable_retry_without_blocking_pay(): void {
		$this->start( array_fill( 1000, 650, str_repeat( 'a', 100 ) ) );
		self::assertSame( '[]', $this->attempt['final_unpaid_evidence'] );
	}

	#[DataProvider( 'malformed_maps' )]
	public function test_malformed_configuration_never_pins_partial_proof( mixed $map ): void {
		$this->start( $map );
		self::assertSame( array(), json_decode( $this->attempt['final_unpaid_evidence'], true, 16, JSON_THROW_ON_ERROR ) );
		$this->configure( self::PROOFS );
		self::assertFalse( $this->portal( '9915' ) );
		$this->notify( '9915' );
		self::assertSame( 'pending', $this->view()['access_status'] );
	}

	public static function invalid_evidence(): iterable {
		foreach ( self::malformed_maps() as $name => list( $map ) ) {
			yield "current $name" => array( $map, null, false );
			yield "saved $name" => array( self::PROOFS, json_encode( $map ), true );
		}
		yield 'changed' => array( array( '9915' => 'B' ), null, false );
		yield 'removed' => array( array(), null, false );
		yield 'historical' => array( self::PROOFS, null, true );
		yield 'invalid JSON' => array( self::PROOFS, '{', true );
		yield 'duplicate code' => array( self::PROOFS, '{"9915":"B","9915":"A"}', true );
	}

	#[DataProvider( 'invalid_evidence' )]
	public function test_both_channels_require_intact_matching_evidence( mixed $current, ?string $saved, bool $replace ): void {
		global $wpdb;
		$this->start();
		$this->configure( $current );
		if ( $replace ) {
			self::assertSame( 1, $wpdb->update( $wpdb->prefix . 'onz_payments_attempts',
				array( 'final_unpaid_evidence' => $saved ), array( 'attempt_id' => $this->attempt['attempt_id'] ) ) );
		}
		self::assertFalse( $this->portal( '9915' ) );
		$this->notify( '9915' );
		self::assertSame( 'pending', $this->view()['access_status'] );
		$this->notify( '0000' );
		self::assertSame( 'receipt', $this->view()['access_status'] );
	}

	private function payment_status(): array {
		global $wpdb;
		$request = $wpdb->get_row( $wpdb->prepare( 'SELECT request_id, total_cents, submission_generation FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_requests', $this->query['r'] ), ARRAY_A );
		return ReceiptStore::projection( $wpdb->dbh, $request, 'active' );
	}

	public function test_conflicting_raw_authorization_requires_review_even_without_configured_proof(): void {
		global $wpdb;
		$this->start();
		$codes = array( '0', ' ', 'invalid!', array( 'A' ), false, 'A00001', null );
		foreach ( $codes as $code ) {
			self::assertFalse( $this->portal( '9915', $code ) );
			$this->notify( '9915', array( 'Ds_AuthorisationCode' => $code ) );
			self::assertTrue( $this->payment_status()['has_unresolved_attempt'] );
			self::assertSame( 'support', $this->view()['access_status'] );
		}
		$this->notify( '0102', array( 'Ds_AuthorisationCode' => 'bad!' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT outcome, details FROM %i WHERE attempt_id = %s',
			$wpdb->prefix . 'onz_payments_evidence', $this->attempt['attempt_id'] ) );
		self::assertCount( count( $codes ) + 1, $rows );
		foreach ( $rows as $row ) {
			self::assertSame( 'review', $row->outcome );
			self::assertTrue( json_decode( $row->details, true )['authorization_conflict'] );
			self::assertStringNotContainsString( 'invalid!', $row->details );
		}
	}

	public function test_portal_cannot_close_a_reviewed_failure(): void {
		$this->start();
		$this->notify( '9915', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		self::assertFalse( $this->portal( '9915' ) );
		self::assertTrue( $this->payment_status()['has_unresolved_attempt'] );
		self::assertSame( 'contact_support', $this->payment_status()['checkout_action'] );
	}

	/** Model the exact digest and bounded evidence stored before conflicts were classified as review. */
	private function legacy_failure( string $operation = '0' ): array {
		global $wpdb;
		$fields = verification_fields( array(
			'Ds_Order' => $this->attempt['merchant_order'], 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => $operation,
			'Ds_Response' => '0102', 'Ds_AuthorisationCode' => '000000',
		) );
		$details = array( 'merchantcode' => '999000123', 'terminal' => '001', 'amount' => '1250', 'currency' => '978',
			'transactiontype' => $operation, 'response' => '0102', 'authorisationcode' => '000000' );
		self::assertSame( 1, $wpdb->insert( $wpdb->prefix . 'onz_payments_evidence', array(
			'attempt_id' => $this->attempt['attempt_id'], 'source' => 'redsys_signed_push', 'outcome' => 'ignored',
			'digest' => hash( 'sha256', $fields['Ds_MerchantParameters'] ), 'details' => wp_json_encode( $details ),
			'observed_at' => '2026-01-01 10:00:00',
		) ) );
		return $fields;
	}

	public function test_legacy_conflict_replay_and_signed_closure_keep_pending_without_rewriting_history(): void {
		global $wpdb;
		$this->start();
		$fields = $this->legacy_failure();
		$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s AND outcome = %s',
			$wpdb->prefix . 'onz_payments_evidence', $this->attempt['attempt_id'], 'ignored' );
		$before = $wpdb->get_results( $sql, ARRAY_A );
		self::assertCount( 1, $before );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		$this->notify( '9142' );
		$this->notify( '9142' );
		self::assertTrue( $this->payment_status()['has_unresolved_attempt'] );
		self::assertSame( 'contact_support', $this->payment_status()['checkout_action'] );
		$this->notify( '0000', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		self::assertCount( 1, $this->payment_status()['payments'] );
		self::assertSame( $before, $wpdb->get_results( $sql, ARRAY_A ) );
	}

	public function test_legacy_conflict_blocks_portal_closure_but_allows_verified_portal_sale(): void {
		$this->start();
		$this->legacy_failure();
		self::assertFalse( $this->portal( '9915' ) );
		self::assertTrue( $this->payment_status()['has_unresolved_attempt'] );
		self::assertTrue( $this->portal( '0000', 'A00001', true ) );
		$this->notify( '0000', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		$paid = $this->payment_status();
		self::assertSame( 'paid', $paid['collection_status'] );
		self::assertCount( 1, $paid['payments'] );
		self::assertTrue( wp_is_uuid( $paid['payments'][0]['event_id'], 4 ) );
	}

	public function test_unrelated_ignored_operation_and_ordinary_decline_do_not_block_qualified_closure(): void {
		$this->start();
		$this->legacy_failure( '3' );
		$this->notify( '0102' );
		self::assertTrue( $this->portal( '9915' ) );
		self::assertSame( 'retry_or_abort', $this->payment_status()['checkout_action'] );
	}

	public function test_clean_signed_failure_after_conflict_preserves_pending_case_and_late_sale(): void {
		global $wpdb;
		$this->start();
		$this->notify( '9915', array( 'Ds_AuthorisationCode' => 'invalid!' ) );
		$this->notify( '9142' );
		$this->notify( '9142' );
		$status = $this->payment_status();
		self::assertTrue( $status['has_unresolved_attempt'] );
		self::assertSame( 'contact_support', $status['checkout_action'] );
		self::assertSame( array(), $status['payments'] );
		self::assertSame( array( 'review', 'review' ), $wpdb->get_col( $wpdb->prepare(
			'SELECT outcome FROM %i WHERE attempt_id = %s', $wpdb->prefix . 'onz_payments_evidence', $this->attempt['attempt_id'] ) ) );
		self::assertFalse( $this->portal( '9142' ) );
		$this->notify( '0000', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		$this->notify( '0000', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		$paid = $this->payment_status();
		self::assertFalse( $paid['has_unresolved_attempt'] );
		self::assertSame( 'contact_support', $paid['checkout_action'] );
		self::assertSame( 'paid', $paid['collection_status'] );
		self::assertCount( 1, $paid['payments'] );
		self::assertSame( 'A00001', $paid['payments'][0]['authorization_code'] );
		self::assertTrue( wp_is_uuid( $paid['payments'][0]['event_id'], 4 ) );
	}

	public static function closures(): iterable {
		yield 'cancellation' => array( '9915', 'A', false );
		yield 'timeout' => array( '9142', 'timeout-2', true );
		yield 'leading zero decline' => array( '0101', 'decline_1.0', false );
	}

	#[DataProvider( 'closures' )]
	public function test_qualified_closure_replay_and_late_sale( string $response, string $proof, bool $portal ): void {
		global $wpdb;
		$this->start();
		$this->configure( array( $response => $proof ) );
		if ( $portal ) {
			self::assertTrue( $this->portal( $response ) );
			self::assertFalse( $this->portal( $response ) );
		} else {
			$this->notify( $response, array( 'Ds_AuthorisationCode' => '' ) );
			$this->notify( $response, array( 'Ds_AuthorisationCode' => '' ) );
		}
		self::assertSame( 'retry_or_abort', $this->view()['access_status'] );
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT details FROM %i WHERE attempt_id = %s AND outcome = 'final_unpaid'",
			$wpdb->prefix . 'onz_payments_evidence', $this->attempt['attempt_id'] ) );
		self::assertCount( 1, $rows );
		self::assertSame( $proof, json_decode( $rows[0], true )['terminal_test'] );
		$this->notify( '0000' );
		$this->notify( '0000' );
		$this->notify( $response );
		$view = $this->view();
		self::assertSame( 'receipt', $view['access_status'] );
		self::assertCount( 1, $view['receipts'] );
	}
}
