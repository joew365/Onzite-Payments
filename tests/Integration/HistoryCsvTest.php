<?php
use Onzite\Payments\Admin\History;
use Onzite\Payments\Admin\HistoryCsv;
use PHPUnit\Framework\TestCase;

final class HistoryCsvTest extends TestCase {
	private array $get;
	private int $user;

	protected function setUp(): void {
		global $wpdb;
		$this->get = $_GET;
		$this->user = get_current_user_id();
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$wpdb->query( 'START TRANSACTION' );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
		$_GET = $this->get;
		wp_set_current_user( $this->user );
	}

	private function screen( array $args, string $environment = 'sandbox' ): string {
		$_GET = wp_slash( $args );
		ob_start();
		History::render( 'history', $environment );
		return ob_get_clean();
	}

	private function form( string $query, string $state = '', string $environment = 'sandbox', string $result = '' ): array {
		$html = $this->screen( array( 'q' => $query, 'state' => $state, 'redsys_result' => $result, 'paged' => '2' ), $environment );
		$doc = new DOMDocument();
		$doc->loadHTML( $html );
		$fields = array();
		foreach ( ( new DOMXPath( $doc ) )->query( '//form[@method="post"]//input' ) as $input ) {
			$fields[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
		}
		self::assertArrayHasKey( 'action', $fields );
		self::assertNotFalse( has_action( 'admin_post_' . $fields['action'] ) );
		self::assertFalse( has_action( 'admin_post_nopriv_' . $fields['action'] ) );
		return wp_slash( $fields );
	}

	public function test_export_requires_staff_and_nonce_bound_to_displayed_filters(): void {
		$post = $this->form( 'A"&B', 'verified' );
		self::assertCount( 1, $this->rows( $post ) );
		self::assertSame( 'A"&B', wp_unslash( $post['q'] ) );
		self::assertArrayNotHasKey( 'paged', $post );
		foreach ( array( '_wpnonce' => '', 'environment' => 'production', 'state' => '', 'q' => '', 'redsys_result' => 'approved' ) as $key => $value ) {
			self::assertFalse( HistoryCsv::prepare( array( $key => $value ) + $post ) );
		}
		$user = wp_get_current_user();
		$deny = static function ( $caps ) {
			$caps['manage_options'] = false;
			return $caps;
		};
		add_filter( 'user_has_cap', $deny );
		try {
			self::assertFalse( user_can( $user, 'manage_options' ) );
			self::assertFalse( HistoryCsv::prepare( $post ) );
		} finally {
			remove_filter( 'user_has_cap', $deny );
		}
	}

	public function test_export_stops_if_tables_become_unavailable_after_rendering(): void {
		$post = $this->form( '' );
		add_filter( 'pre_option_onz_payments_schema_version', '__return_zero' );
		try {
			self::assertFalse( HistoryCsv::prepare( $post ) );
		} finally {
			remove_filter( 'pre_option_onz_payments_schema_version', '__return_zero' );
		}
	}

	private function rows( array $post ): array {
		$file = HistoryCsv::prepare( $post );
		self::assertIsResource( $file );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $file, null, ',', '"', '' ) ) ) {
			$rows[] = $row;
		}
		fclose( $file );
		return $rows;
	}

	private function attempt( string $reference, string $order, string $state = 'verified', string $environment = 'sandbox' ): string {
		global $wpdb;
		$prefix = $wpdb->prefix . 'onz_payments_';
		$request = wp_generate_uuid4();
		$id = wp_generate_uuid4();
		$common = array( 'request_id' => $request, 'environment' => $environment, 'reference' => $reference, 'currency' => 'EUR', 'locale' => 'en' );
		self::assertSame( 1, $wpdb->insert( $prefix . 'requests', $common + array(
			'source' => 'csv', 'source_request_id' => $request, 'total_cents' => 123401, 'expires_at' => '2027-01-01',
			'description' => '', 'collection_mode' => 'full',
		) ) );
		self::assertSame( 1, $wpdb->insert( $prefix . 'attempts', $common + array(
			'attempt_id' => $id, 'generation' => 1, 'payer_digest' => 'private', 'amount_cents' => 123401,
			'email' => 'private@example.test', 'customer_comment' => 'private comment', 'acknowledgement' => 'private',
			'created_at' => '2026-01-01 01:02:03', 'state' => $state, 'provider' => 'redsys', 'merchant' => '999000123',
			'terminal' => '1', 'key_id' => 'secret', 'signature_version' => 'test', 'merchant_order' => $order,
		) ) );
		return $id;
	}

	public function test_all_matching_rows_including_multiple_receipts_cross_page_boundaries(): void {
		global $wpdb;
		$reference = " =CSV_%,\"A\\\"\nB";
		$id = $this->attempt( $reference, '000012340001' );
		$ids = array();
		for ( $i = 1; $i <= 105; ++$i ) {
			$ids[ $i ] = wp_generate_uuid4();
			self::assertSame( 1, $wpdb->insert( $wpdb->prefix . 'onz_payments_payments', array(
				'attempt_id' => $id, 'payment_id' => $ids[ $i ], 'sale_key' => (string) $i,
				'verified_at' => '2026-01-02 04:05:06', 'paid_at' => 1 === $i ? '2026-01-02 03:00:00' : null,
			) ) );
		}
		$this->attempt( 'CSVxy', '000012340002' );
		$this->attempt( 'CSV_%', '000012340003', 'pending' );
		$this->attempt( 'CSV_%', '000012340004', 'verified', 'production' );
		$rows = $this->rows( $this->form( 'CSV_%', 'verified' ) );
		self::assertSame( array( 'environment', 'reference', 'merchant_order', 'payment_id', 'status', 'amount', 'currency', 'created_at_utc', 'paid_at_utc', 'verified_at_utc', 'review_required', 'redsys_result' ), array_shift( $rows ) );
		self::assertSame( array_reverse( $ids ), array_column( $rows, 3 ) );
		self::assertSame( array( 'sandbox', "'" . $reference, '000012340001', $ids[105], 'verified', '1234.01', 'EUR', '2026-01-01 01:02:03', '', '2026-01-02 04:05:06', '0', 'Unavailable' ), $rows[0] );
		self::assertSame( '2026-01-02 03:00:00', $rows[104][8] );
		self::assertCount( 2, $this->rows( $this->form( $ids[1] ) ) );
		self::assertSame( 'production', $this->rows( $this->form( '000012340004', '', 'production' ) )[1][0] );
	}

	public function test_unpaid_attempts_and_formula_prefixes(): void {
		foreach ( array( '+1', '-1', '@A', "\tA", "\rA", "\nA", "\u{FEFF}=1", '＝1' ) as $i => $value ) {
			$order = '00001234900' . $i;
			$this->attempt( $value, $order, 'pending' );
			$row = $this->rows( $this->form( $order ) )[1];
			self::assertSame( array( 'sandbox', "'" . $value, $order, '', 'pending', '1234.01', 'EUR', '2026-01-01 01:02:03', '', '', '0', 'Incomplete' ), $row );
		}
	}

	private function evidence( string $id, string $code, string $outcome = 'ignored', array $changes = array(), string $source = 'redsys_signed_push' ): void {
		global $wpdb;
		$details = $changes + array(
			'response' => $code, 'transactiontype' => '0', 'merchantcode' => '999000123', 'terminal' => '001',
			'amount' => '0123401', 'currency' => '978', 'authorisationcode' => null, 'extra' => '<i>private-marker</i>',
		);
		self::assertSame( 1, $wpdb->insert( $wpdb->prefix . 'onz_payments_evidence', array(
			'attempt_id' => $id, 'digest' => hash( 'sha256', wp_generate_uuid4() ), 'source' => $source, 'outcome' => $outcome,
			'details' => wp_json_encode( $details ), 'observed_at' => '2026-01-02 01:02:03',
		) ) );
	}

	public function test_reviewed_cancellation_conflict_keeps_pending_and_review_in_filtered_history(): void {
		$id = $this->attempt( 'Conflict', '000012345301', 'pending' );
		$flag = array( 'authorization_conflict' => true, 'authorisationcode' => null );
		$this->evidence( $id, '9915', 'review', $flag );
		$other = $this->attempt( 'Conflict', '000012345302', 'pending' );
		foreach ( array( 'transactiontype' => '3', 'merchantcode' => '999000124', 'terminal' => '2', 'amount' => '123402',
			'currency' => '840', 'authorization_conflict' => 'true', 'authorisationcode' => 'A00001', 'response' => '9142' ) as $key => $value ) {
			$this->evidence( $other, '9915', 'review', array( $key => $value ) + $flag );
		}
		$this->evidence( $other, '9915', 'review', $flag, 'other' );
		foreach ( array( array( 'q' => 'Conflict', 'redsys_result' => 'cancelled' ), array( 'attempt' => $id ) ) as $args ) {
			$html = $this->screen( $args );
			self::assertSame( 1, substr_count( $html, 'Cancelled (9915)' ) );
			self::assertStringContainsString( 'Review evidence', $html );
			self::assertStringContainsString( 'Pending', $html );
		}
		$rows = $this->rows( $this->form( 'Conflict', 'pending', 'sandbox', 'cancelled' ) );
		self::assertCount( 2, $rows );
		self::assertSame( array( '000012345301', 'pending', '1', 'Cancelled (9915)' ),
			array( $rows[1][2], $rows[1][4], $rows[1][10], $rows[1][11] ) );
		self::assertStringContainsString( 'Incomplete', $this->screen( array( 'attempt' => $other ) ) );
	}

	public function test_pending_results_use_the_environment_health_boundary_without_changing_state(): void {
		global $wpdb;
		$old = $this->attempt( 'Age boundary', '000012345001', 'pending' );
		$new = $this->attempt( 'Age boundary', '000012345002', 'pending' );
		$config = static fn() => array( 'environments' => array( 'sandbox' => array( 'overdue_minutes' => 5 ) ) );
		$wpdb->query( 'SET timestamp = 1800000000' );
		try {
			foreach ( array( $old => 300, $new => 299 ) as $id => $age ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = UTC_TIMESTAMP() - INTERVAL %d SECOND WHERE attempt_id = %s',
					$wpdb->prefix . 'onz_payments_attempts', $age, $id ) );
			}
			self::assertSame( array( 'redsys_result', 'Awaiting response', 'Awaiting response' ), array_column( $this->rows( $this->form( 'Age boundary' ) ), 11 ) );
			add_filter( 'onz_payments_registration_config', $config, 99 );
			foreach ( array( 'awaiting' => '000012345002', 'incomplete' => '000012345001' ) as $filter => $order ) {
				$rows = $this->rows( $this->form( 'Age boundary', 'pending', 'sandbox', $filter ) );
				self::assertSame( array( 'merchant_order', $order ), array_column( $rows, 2 ) );
				self::assertSame( 'pending', $rows[1][4] );
			}
		} finally {
			remove_filter( 'onz_payments_registration_config', $config, 99 );
			$wpdb->query( 'SET timestamp = DEFAULT' );
		}
	}

	public function test_result_filter_precedes_screen_and_export_pagination_and_stays_bound_to_nonce(): void {
		$orders = array();
		for ( $i = 1; $i <= 102; ++$i ) {
			$order = sprintf( '00001235%04d', $i );
			$this->evidence( $this->attempt( 'Filtered history', $order, 'pending' ), '9915' );
			$orders[] = $order;
		}
		$this->evidence( $this->attempt( 'Filtered history', '000012350103', 'pending' ), '9142' );
		$this->evidence( $this->attempt( 'Filtered history', '000012350104', 'pending', 'production' ), '9915' );
		$args = array( 'q' => 'Filtered history', 'state' => 'pending', 'redsys_result' => 'cancelled' );
		$html = $this->screen( $args );
		self::assertStringContainsString( '<select name="redsys_result">', $html );
		self::assertStringContainsString( 'Redsys result', $html );
		self::assertSame( 20, substr_count( $html, 'Cancelled (9915)' ) );
		self::assertStringNotContainsString( '000012350103', $html );
		self::assertMatchesRegularExpression( '/href="[^"]*redsys_result=cancelled[^"]*">Next/', $html );
		self::assertStringContainsString( '000012350082', $this->screen( $args + array( 'paged' => '2' ) ) );
		$post = $this->form( 'Filtered history', 'pending', 'sandbox', 'cancelled' );
		self::assertSame( 'cancelled', $post['redsys_result'] );
		self::assertFalse( HistoryCsv::prepare( array( 'redsys_result' => '' ) + $post ) );
		unset( $post['redsys_result'] );
		self::assertFalse( HistoryCsv::prepare( $post ) );
		$rows = $this->rows( array( 'redsys_result' => 'cancelled' ) + $post );
		self::assertSame( array_reverse( $orders ), array_column( array_slice( $rows, 1 ), 2 ) );
		self::assertSame( 'Cancelled (9915)', $rows[102][11] );
	}

	public function test_only_matching_sale_reports_are_shown_and_unknown_codes_stay_neutral(): void {
		$id = $this->attempt( 'Evidence A', '000012345101', 'pending' );
		$this->evidence( $id, '9915', 'review' );
		$this->evidence( $id, '0900', 'refund_observed', array( 'transactiontype' => '3' ) );
		$this->evidence( $id, '9142', 'ignored', array(), 'other' );
		foreach ( array( 'transactiontype' => '3', 'merchantcode' => '999000124', 'amount' => '123401x', 'currency' => '840',
			'terminal' => '2', 'authorisationcode' => 'A00001', 'response' => 9142 ) as $field => $value ) {
			$this->evidence( $id, '9142', 'ignored', array( $field => $value ) );
		}
		$html = $this->screen( array( 'q' => 'Evidence A' ) );
		self::assertStringContainsString( 'Review evidence', $html );
		self::assertStringContainsString( '<td>Incomplete</td>', $html );
		$this->evidence( $id, '9142' );
		$this->evidence( $this->attempt( 'Evidence B', '000012345102', 'failed' ), '0190', 'final_unpaid',
			array( 'environment' => 'sandbox', 'merchant_order' => '000012345102' ), 'redsys_portal' );
		$this->evidence( $this->attempt( 'Evidence C', '000012345103', 'pending' ), '9754' );
		$html = $this->screen( array( 'attempt' => $id, 'redsys_result' => 'timed_out' ) );
		self::assertStringContainsString( 'Timed out (9142)', $html );
		self::assertStringContainsString( 'redsys_result=timed_out', $html );
		self::assertStringNotContainsString( 'private-marker', $html );
		foreach ( array( 'timed_out' => 'Timed out (9142)', 'declined' => 'Declined (0190)', 'unknown' => 'Unknown (9754)' ) as $key => $label ) {
			$rows = $this->rows( $this->form( 'Evidence ', '', 'sandbox', $key ) );
			self::assertSame( array( 'redsys_result', $label ), array_column( $rows, 11 ) );
			self::assertStringNotContainsString( 'private', wp_json_encode( $rows ) );
		}
	}

	public function test_declined_filter_includes_only_confirmed_codes_and_keeps_attempts_pending(): void {
		$declines = array( '0101', '0102', '0104', '0115', '0116', '0118', '0121', '0125', '0163', '0171', '0172', '0173', '0174', '0190' );
		$other = array( '0100', '0103', '0117', '0175', '0191' );
		foreach ( array_merge( $declines, $other ) as $code ) {
			$this->evidence( $this->attempt( 'Reported response', '00001236' . $code, 'pending' ), $code );
		}
		$html = $this->screen( array( 'q' => 'Reported response', 'redsys_result' => 'declined' ) );
		$rows = $this->rows( $this->form( 'Reported response', 'pending', 'sandbox', 'declined' ) );
		self::assertSame( array_reverse( array_map( static fn( $code ) => "Declined ($code)", $declines ) ), array_column( array_slice( $rows, 1 ), 11 ) );
		foreach ( $declines as $code ) {
			self::assertStringContainsString( "<td>Declined ($code)</td>", $html );
		}
		$rows = $this->rows( $this->form( 'Reported response', 'pending', 'sandbox', 'unknown' ) );
		self::assertSame( array_reverse( array_map( static fn( $code ) => "Unknown ($code)", $other ) ), array_column( array_slice( $rows, 1 ), 11 ) );
	}

	public function test_conflicting_reports_in_the_same_second_have_no_invented_sequence(): void {
		global $wpdb;
		$id = $this->attempt( 'Conflicting reports', '000012345111', 'pending' );
		$this->evidence( $id, '9915' );
		$this->evidence( $id, '9142' );
		self::assertSame( array( 'redsys_result', 'Unavailable' ), array_column( $this->rows( $this->form( 'Conflicting reports' ) ), 11 ) );
		$wpdb->update( $wpdb->prefix . 'onz_payments_evidence', array( 'observed_at' => '2026-01-02 01:02:02' ), array( 'attempt_id' => $id ) );
		$this->evidence( $id, '0190' );
		self::assertSame( array( 'redsys_result', 'Declined (0190)' ), array_column( $this->rows( $this->form( 'Conflicting reports' ) ), 11 ) );
	}

	public function test_unrelated_portal_records_and_malformed_evidence_do_not_supply_a_result(): void {
		global $wpdb;
		$id = $this->attempt( 'Portal mismatch', '000012345112', 'failed' );
		$this->evidence( $id, '0190', 'final_unpaid', array( 'environment' => 'production', 'merchant_order' => '000012345112' ), 'redsys_portal' );
		$this->evidence( $id, '0190', 'final_unpaid', array( 'environment' => 'sandbox', 'merchant_order' => '000012345113' ), 'redsys_portal' );
		$this->evidence( $id, '0190', 'ignored', array( 'terminal' => "001\n" ) );
		$this->evidence( $id, '9142', 'review' );
		$wpdb->update( $wpdb->prefix . 'onz_payments_evidence', array( 'details' => '{', 'outcome' => 'ignored' ),
			array( 'attempt_id' => $id, 'outcome' => 'review' ) );
		self::assertSame( array( 'redsys_result', 'Unavailable' ), array_column( $this->rows( $this->form( 'Portal mismatch' ) ), 11 ) );
	}

	public function test_receipts_only_show_their_own_approval_even_after_failure_reports(): void {
		global $wpdb;
		$id = $this->attempt( 'Receipt results', '000012345201' );
		foreach ( array( '0000', '0099', null ) as $i => $code ) {
			$payment = wp_generate_uuid4();
			self::assertSame( 1, $wpdb->insert( $wpdb->prefix . 'onz_payments_payments', array(
				'attempt_id' => $id, 'payment_id' => $payment, 'sale_key' => (string) $i, 'verified_at' => '2026-01-02 01:02:03',
			) ) );
			if ( null !== $code ) {
				$this->evidence( $id, $code, $i ? 'excess_sale' : 'sale', array( 'payment_id' => $payment ) );
			}
		}
		$this->evidence( $id, '9915', 'final_unpaid' );
		$this->evidence( $id, '9915', 'review', array( 'authorization_conflict' => true ) );
		$this->evidence( $id, '0001', 'replay' );
		$rows = $this->rows( $this->form( 'Receipt results' ) );
		self::assertSame( array( 'redsys_result', 'Unavailable', 'Approved (0099)', 'Approved (0000)' ), array_column( $rows, 11 ) );
		self::assertSame( array( 'review_required', '1', '1', '1' ), array_column( $rows, 10 ) );
		self::assertCount( 3, $this->rows( $this->form( 'Receipt results', 'verified', 'sandbox', 'approved' ) ) );
		$html = $this->screen( array( 'attempt' => $id ) );
		self::assertSame( 1, substr_count( $html, 'Approved (0099)' ) );
		self::assertSame( 1, substr_count( $html, 'Approved (0000)' ) );
		self::assertStringNotContainsString( '9915', $html );
	}
}
