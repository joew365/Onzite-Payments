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

	private function form( string $query, string $state = '', string $environment = 'sandbox' ): array {
		$_GET = wp_slash( array( 'q' => $query, 'state' => $state, 'paged' => '2' ) );
		ob_start();
		History::render( 'history', $environment );
		$html = ob_get_clean();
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
		foreach ( array( '_wpnonce' => '', 'environment' => 'production', 'state' => '', 'q' => '' ) as $key => $value ) {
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
			'created_at' => '2026-01-01 01:02:03', 'state' => $state, 'provider' => 'redsys', 'merchant' => 'csv',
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
		self::assertSame( array( 'environment', 'reference', 'merchant_order', 'payment_id', 'status', 'amount', 'currency', 'created_at_utc', 'paid_at_utc', 'verified_at_utc', 'review_required' ), array_shift( $rows ) );
		self::assertSame( array_reverse( $ids ), array_column( $rows, 3 ) );
		self::assertSame( array( 'sandbox', "'" . $reference, '000012340001', $ids[105], 'verified', '1234.01', 'EUR', '2026-01-01 01:02:03', '', '2026-01-02 04:05:06', '0' ), $rows[0] );
		self::assertSame( '2026-01-02 03:00:00', $rows[104][8] );
		self::assertCount( 2, $this->rows( $this->form( $ids[1] ) ) );
		self::assertSame( 'production', $this->rows( $this->form( '000012340004', '', 'production' ) )[1][0] );
	}

	public function test_unpaid_attempts_and_formula_prefixes(): void {
		foreach ( array( '+1', '-1', '@A', "\tA", "\rA", "\nA", "\u{FEFF}=1", '＝1' ) as $i => $value ) {
			$order = '00001234900' . $i;
			$this->attempt( $value, $order, 'pending' );
			$row = $this->rows( $this->form( $order ) )[1];
			self::assertSame( array( 'sandbox', "'" . $value, $order, '', 'pending', '1234.01', 'EUR', '2026-01-01 01:02:03', '', '', '0' ), $row );
		}
	}
}
