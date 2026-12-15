<?php
use Onzite\Payments\Admin\History;
use Onzite\Payments\Admin\PaymentCases;
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class PaymentCaseEvidenceTest extends TestCase {
	private object $attempt;
	private int $admin;

	protected function setUp(): void {
		verification_fixture();
		$this->admin = username_exists( 'fixture-admin' );
		$this->attempt = $this->start();
		wp_set_current_user( $this->admin );
	}

	protected function tearDown(): void {
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function start(): object {
		global $wpdb;
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		$terms = registration_terms();
		$query = array( 'r' => registration_post( $terms )->get_data()['request_id'] );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => 'private draft',
		) );
		self::assertArrayHasKey( 'handoff', $result );
		return $wpdb->get_row( $wpdb->prepare( 'SELECT request_id, attempt_id, merchant_order FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $query['r'] ) );
	}

	private function notify( string $code, array $changes = array() ): void {
		$fields = verification_fields( $changes + array(
			'Ds_Order' => $this->attempt->merchant_order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => $code,
		) );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		wp_set_current_user( $this->admin );
	}

	private function screen( bool $history = false, string $environment = 'sandbox' ): string {
		$before = $_GET;
		$_GET = array( 'attempt' => $this->attempt->attempt_id, 'environment' => $environment, 'Ds_Response' => '9915' );
		ob_start();
		try {
			if ( $history ) {
				History::render( 'history', $environment );
			} else {
				PaymentCases::render();
			}
			return ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $before;
		}
	}

	public function test_pending_case_distinguishes_signed_reports_from_final_closure(): void {
		global $wpdb;
		$this->notify( '9915' );
		$html = $this->screen();
		self::assertStringContainsString( 'Cancellation reported (9915)', $html );
		self::assertStringNotContainsString( 'Timeout reported', $html );
		$this->notify( '9142' );
		$html = $this->screen();
		self::assertStringContainsString( 'Cancellation reported (9915)', $html );
		self::assertStringContainsString( 'Timeout reported (9142)', $html );
		self::assertMatchesRegularExpression( '/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC/', $html );
		self::assertStringContainsString( 'Do not request another payment', $html );
		self::assertStringContainsString( 'Record a portal check', $html );
		self::assertSame( 'pending', $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE attempt_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $this->attempt->attempt_id ) ) );
		self::assertStringNotContainsString( 'Cancellation reported', $this->screen( false, 'production' ) );
		wp_set_current_user( 0 );
		self::assertSame( '', $this->screen() );
		$this->notify( '0000', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		self::assertStringNotContainsString( 'Cancellation reported', $this->screen() );
		self::assertStringNotContainsString( 'onzite-payments-cases', $this->screen( true ) );
	}

	public function test_signed_cancellation_with_authorization_conflict_warns_without_closure(): void {
		$this->notify( '9915', array( 'Ds_AuthorisationCode' => '++++++' ) );
		$html = $this->screen();
		self::assertStringContainsString( 'Cancelled (9915)', $html );
		self::assertStringContainsString( 'Authorization conflict', $html );
		self::assertStringContainsString( 'Do not request another payment', $html );
		self::assertStringNotContainsString( '++++++', $html );
		self::assertStringNotContainsString( 'Cancellation reported', $html );
		$history = $this->screen( true );
		foreach ( array( 'Pending', 'Review evidence', 'Cancelled (9915)' ) as $label ) {
			self::assertStringContainsString( $label, $history );
		}
	}

	public function test_missing_and_irrelevant_observations_do_not_imply_a_report(): void {
		self::assertStringContainsString( 'No matching cancellation or timeout', $this->screen() );
		$this->notify( '9915', array( 'Ds_Order' => $this->start()->merchant_order ) );
		$this->notify( '9915', array( 'Ds_TransactionType' => '3' ) );
		$this->notify( '9142', array( 'Ds_Amount' => '1251' ) );
		$this->notify( '9915', array( 'Ds_AuthorisationCode' => 'A00001' ) );
		$this->notify( '9915', array( 'Ds_AuthorisationCode' => '++++++', 'Ds_Amount' => '1251' ) );
		$this->notify( '9142', array( 'Ds_AuthorisationCode' => '++++++' ) );
		$this->notify( '0101' );
		$html = $this->screen();
		self::assertStringContainsString( 'No matching cancellation or timeout', $html );
		self::assertStringContainsString( 'Do not request another payment', $html );
		self::assertStringNotContainsString( 'Cancellation reported', $html );
		self::assertStringNotContainsString( 'Timeout reported', $html );
	}

	public function test_inconsistent_or_malformed_stored_details_are_not_presented_as_a_match(): void {
		global $wpdb;
		$this->notify( '9142' );
		$table = $wpdb->prefix . 'onz_payments_evidence';
		$where = array( 'attempt_id' => $this->attempt->attempt_id );
		$details = $wpdb->get_var( $wpdb->prepare( 'SELECT details FROM %i WHERE attempt_id = %s', $table, $this->attempt->attempt_id ) );
		$wpdb->query( 'START TRANSACTION' );
		try {
			$wpdb->update( $table, array( 'source' => 'other' ), $where );
			self::assertStringContainsString( 'No matching cancellation or timeout', $this->screen() );
			foreach ( array( 'merchantcode' => '999000124', 'terminal' => '2', 'amount' => '1250x', 'currency' => '840',
				'response' => array( '9142' ), 'authorisationcode' => 'A00001' ) as $key => $value ) {
				$data = array( $key => $value ) + json_decode( $details, true );
				$wpdb->update( $table, array( 'source' => 'redsys_signed_push', 'details' => wp_json_encode( $data ) ), $where );
				self::assertStringContainsString( 'No matching cancellation or timeout', $this->screen(), $key );
			}
		} finally {
			$wpdb->query( 'ROLLBACK' );
		}
	}

	public function test_only_recent_reports_are_summarized_without_raw_fields(): void {
		global $wpdb;
		$this->notify( '9915' );
		$table = $wpdb->prefix . 'onz_payments_evidence';
		$where = array( 'attempt_id' => $this->attempt->attempt_id );
		$details = $wpdb->get_var( $wpdb->prepare( 'SELECT details FROM %i WHERE attempt_id = %s', $table, $this->attempt->attempt_id ) );
		$wpdb->update( $table, array( 'observed_at' => '2020-01-01 00:00:00' ), $where );
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'reference' => 'Trip <b>' ), $where );
		$data = array( 'response' => '9142', 'extra' => '<script>private-marker</script>' ) + json_decode( $details, true );
		for ( $i = 1; $i <= 20; ++$i ) {
			self::assertSame( 1, $wpdb->insert( $table, $where + array(
				'digest' => hash( 'sha256', "fixture-$i" ), 'source' => 'redsys_signed_push', 'outcome' => 'ignored',
				'details' => wp_json_encode( $data ), 'observed_at' => sprintf( '2020-01-01 00:00:%02d', $i ),
			) ) );
		}
		$html = $this->screen();
		self::assertSame( 1, substr_count( $html, 'Timeout reported (9142)' ) );
		self::assertStringContainsString( '2020-01-01 00:00:20 UTC', $html );
		self::assertStringContainsString( 'Trip &lt;b&gt;', $html );
		foreach ( array( 'Cancellation reported', 'private-marker', 'payer@example.test', 'private draft', 'merchantcode":' ) as $value ) {
			self::assertStringNotContainsString( $value, $html );
		}
	}

	public function test_history_links_only_authorized_pending_redsys_cases_in_the_selected_environment(): void {
		global $wpdb;
		$this->notify( '9915' );
		$html = $this->screen( true );
		$link = admin_url( 'tools.php?page=onzite-payments-cases&environment=sandbox&attempt=' . $this->attempt->attempt_id );
		self::assertStringContainsString( 'href="' . esc_url( $link ) . '"', $html );
		self::assertStringNotContainsString( 'Cancellation reported', $html );
		self::assertStringNotContainsString( 'onzite-payments-cases', $this->screen( true, 'production' ) );
		add_filter( 'pre_option_onz_payments_schema_version', '__return_zero' );
		try {
			self::assertStringNotContainsString( 'onzite-payments-cases', $this->screen( true ) );
		} finally {
			remove_filter( 'pre_option_onz_payments_schema_version', '__return_zero' );
		}
		$wpdb->query( 'START TRANSACTION' );
		try {
			$where = array( 'attempt_id' => $this->attempt->attempt_id );
			$table = $wpdb->prefix . 'onz_payments_attempts';
			$wpdb->update( $table, array( 'state' => 'failed' ), $where );
			self::assertStringNotContainsString( 'onzite-payments-cases', $this->screen( true ) );
			// Model an existing production record without enabling production checkout.
			$wpdb->update( $wpdb->prefix . 'onz_payments_requests', array( 'environment' => 'production' ),
				array( 'request_id' => $this->attempt->request_id ) );
			$wpdb->update( $table, array( 'environment' => 'production', 'state' => 'pending' ), $where );
			self::assertStringContainsString( esc_url( str_replace( 'sandbox', 'production', $link ) ), $this->screen( true, 'production' ) );
			self::assertStringContainsString( 'Cancellation reported (9915)', $this->screen( false, 'production' ) );
			$wpdb->update( $table, array( 'provider' => 'other' ), $where );
			self::assertStringNotContainsString( 'onzite-payments-cases', $this->screen( true, 'production' ) );
		} finally {
			$wpdb->query( 'ROLLBACK' );
		}
	}
}
