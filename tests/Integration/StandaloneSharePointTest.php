<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Admin\DeliveryRecovery;
use Onzite\Payments\Checkout\Page;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

/** Exercise the Sandbox sender with signed fixture sales and an offline receiver. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class StandaloneSharePointTest extends TestCase {
	private const URL = 'https://receiver.example.test/inbox';
	private string $secret;
	private string $prefix;
	private string $inbox;
	private string $effects;
	private \wpdb $receiver;
	private array $obligations = array();
	private array $posts = array();
	private string $fault = '';

	protected function setUp(): void {
		global $wpdb;
		// Namespace overrides must never affect another test's sender.
		function dns_get_record() {
			return array( array( 'ip' => '8.8.8.8' ) );
		}
		function wp_http_validate_url( $url ) {
			return $url;
		}
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'pre_http_request', array( $this, 'intercept' ), PHP_INT_MAX, 3 );
		verification_fixture();
		$destination = 'flow-' . wp_generate_uuid4();
		sharepoint_fixture( 'enabled', $destination );
		$this->secret = bin2hex( random_bytes( 32 ) );
		$sandbox = &$GLOBALS['registration_config']['environments']['sandbox'];
		$sandbox['sharepoint']['fields'][] = 'request_id';
		$sandbox['sharepoint_destinations'][ $destination ] = array( 'url' => self::URL, 'secret' => $this->secret );
		$sandbox['redsys']['payment_timezone'] = 'Europe/Madrid'; // Synthetic terminal only.

		$this->prefix = $wpdb->prefix . 'onz_payments_';
		$this->receiver = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$id = bin2hex( random_bytes( 8 ) );
		$this->inbox = 'qa17c_inbox_' . $id;
		$this->effects = 'qa17c_effects_' . $id;
		self::assertTrue( $this->receiver->query( $wpdb->prepare(
			"CREATE TABLE %i (event_id BINARY(36) PRIMARY KEY, payload LONGBLOB NOT NULL, state VARCHAR(16) DEFAULT 'Pending') ENGINE=InnoDB",
			$this->inbox
		) ) );
		self::assertTrue( $this->receiver->query( $wpdb->prepare(
			'CREATE TABLE %i (kind VARCHAR(8), event_id BINARY(36), request_id BINARY(36), payment_id BINARY(36),
				merchant_order BINARY(12), eur DECIMAL(10,2), PRIMARY KEY (kind,event_id),
				UNIQUE (kind,request_id), UNIQUE (kind,payment_id), UNIQUE (kind,merchant_order)) ENGINE=InnoDB',
			$this->effects
		) ) );
	}

	protected function tearDown(): void {
		if ( isset( $this->receiver ) ) {
			$this->receiver->query( $this->receiver->prepare( 'DROP TABLE IF EXISTS %i, %i', $this->effects, $this->inbox ) );
			$this->receiver->close();
		}
		remove_filter( 'pre_http_request', array( $this, 'intercept' ), PHP_INT_MAX );
		remove_filter( 'pre_wp_mail', '__return_true' );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
	}

	private function register( string $name, int $cents = 123445 ): array {
		$terms = registration_terms();
		$terms['reference'] = 'SM26-1234';
		$terms['source_request_id'] = $name . '-' . $terms['source_request_id'];
		$terms['total_cents'] = $cents;
		// Only the test observer sees the lost 201. Recover using the pre-saved terms and token.
		$lost = registration_post( $terms );
		self::assertSame( 201, $lost->get_status() );
		$retry = registration_post( $terms );
		self::assertSame( 200, $retry->get_status() );
		$receipt = $retry->get_data();
		self::assertSame( $lost->get_data(), $receipt );
		self::assertSame( $terms['source_request_id'], $receipt['source_request_id'] );
		$changed = registration_post( array( 'total_cents' => $cents + 1 ) + $terms );
		self::assertSame( 409, $changed->get_status() );
		self::assertSame( 'request_conflict', $changed->get_data()['code'] );
		$id = $receipt['request_id'];
		$this->obligations[ $id ] = array( $terms['reference'], $cents, $terms['currency'] );
		return array( 'id' => $id, 'terms' => $terms, 'receipt' => $receipt );
	}

	private function confirm_paid( array $invoice, array $row ): void {
		wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
		$replay = registration_post( $invoice['terms'] );
		self::assertSame( 200, $replay->get_status() );
		self::assertSame( $invoice['receipt'], $replay->get_data() );
		$route = '/onzite-payments/v1/requests/by-key/' . $invoice['terms']['source_request_id'];
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_body( '' ); // Match the empty input stream passed by WP_REST_Server.
		$status = rest_do_request( $request );
		self::assertSame( 200, $status->get_status() );
		$data = $status->get_data();
		self::assertSame( 'paid', $data['collection_status'] );
		self::assertSame( 'show_receipt', $data['checkout_action'] );
		self::assertSame( $invoice['terms']['total_cents'], $data['paid_cents'] );
		self::assertSame( 0, $data['outstanding_cents'] );
		self::assertCount( 1, $data['payments'] );
		self::assertSame( $row['event_id'], $data['payments'][0]['event_id'] );
		self::assertSame( $row['payment_id'], $data['payments'][0]['payment_id'] );
		wp_set_current_user( 0 );
	}

	/** Read on a different connection to verify commit before the worker runs. */
	private function delivery( string $id ): array {
		$db = $this->receiver;
		$rows = $db->get_results( $db->prepare(
			'SELECT a.state AS sale, a.merchant_order, p.payment_id, e.event_id, d.payload, d.state, d.last_status, d.attempts
			FROM %i a LEFT JOIN %i p USING (attempt_id) LEFT JOIN %i e USING (payment_id)
			LEFT JOIN %i d USING (event_id) WHERE a.request_id = %s',
			$this->prefix . 'attempts', $this->prefix . 'payments', $this->prefix . 'events', $this->prefix . 'deliveries', $id
		), ARRAY_A );
		self::assertCount( 1, $rows );
		self::assertSame( 'verified', $rows[0]['sale'] );
		return $rows[0];
	}

	private function pay( array $invoice, string $comment = '', bool $dated = true ): array {
		global $wpdb;
		$before = count( $this->posts );
		wp_set_current_user( 0 );
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $invoice['terms']['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $invoice['id'] );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => $comment,
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s',
			$this->prefix . 'attempts', $invoice['id'] ) );
		$sale = array(
			'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => (string) $invoice['terms']['total_cents'], 'Ds_Currency' => '978',
			'Ds_TransactionType' => '0', 'Ds_Response' => '0000',
		);
		if ( $dated ) {
			$sale += array( 'Ds_Date' => '10/07/2026', 'Ds_Hour' => '12:15', 'Ds_AuthorisationCode' => '001234' );
		}
		$fields = verification_fields( $sale );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		$row = $this->delivery( $invoice['id'] );
		self::assertSame( 'pending', $row['state'] );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		self::assertSame( $row, $this->delivery( $invoice['id'] ) );
		self::assertCount( $before, $this->posts );
		$event = json_decode( $row['payload'], true, 2, JSON_THROW_ON_ERROR );
		self::assertSame( $invoice['id'], $event['request_id'] );
		self::assertSame( $row['payment_id'], $event['payment_id'] );
		self::assertSame( $row['event_id'], $event['event_id'] );
		self::assertSame( $order, $event['merchant_order'] );
		self::assertStringStartsWith( '0012', $order );
		self::assertSame( $comment, $event['customer_comment'] );
		self::assertSame( $dated ? '2026-07-10T10:15:00Z' : null, $event['paid_at'] );
		self::assertSame( $dated ? '001234' : null, $event['authorization_code'] );
		return $row;
	}

	/** Acknowledge only an immutable inbox item visible outside the receiver connection. */
	private function accept( string $body, ?string $secret ): int {
		global $wpdb;
		if ( null === $secret || ! hash_equals( $this->secret, $secret ) ) {
			return 401;
		}
		$event = json_decode( $body, true, 2, JSON_THROW_ON_ERROR );
		$keys = array( 'event_id', 'payment_id', 'request_id', 'environment', 'type', 'schema_version', 'reference',
			'merchant_order', 'currency', 'amount_cents', 'customer_comment', 'paid_at', 'verified_at', 'authorization_code' );
		if ( count( $event ) !== count( $keys ) || array_diff( $keys, array_keys( $event ) ) ||
			'sandbox' !== $event['environment'] || 'payment.verified' !== $event['type'] || 1 !== $event['schema_version'] ||
			! wp_is_uuid( $event['event_id'], 4 ) || ! wp_is_uuid( $event['payment_id'], 4 ) || ! wp_is_uuid( $event['request_id'], 4 ) ||
			'EUR' !== $event['currency'] || ! is_int( $event['amount_cents'] ) || $event['amount_cents'] < 1 || $event['amount_cents'] > 99999999 ||
			! is_string( $event['customer_comment'] ) || ! is_string( $event['merchant_order'] ) ||
			! preg_match( '/\A[0-9]{12}\z/', $event['merchant_order'] ) || ! is_string( $event['reference'] ) || '' === trim( $event['reference'] ) ||
			! is_string( $event['verified_at'] ) || ! str_ends_with( $event['verified_at'], 'Z' ) ||
			( null !== $event['paid_at'] && ( ! is_string( $event['paid_at'] ) || ! str_ends_with( $event['paid_at'], 'Z' ) ) ) ||
			( null !== $event['authorization_code'] && ! is_string( $event['authorization_code'] ) ) ) {
			return 400;
		}
		if ( 'outage' === $this->fault ) {
			return 503;
		}
		$db = $this->receiver;
		$written = $db->query( $db->prepare(
			'INSERT INTO %i (event_id,payload) VALUES (%s,%s) ON DUPLICATE KEY UPDATE event_id = event_id',
			$this->inbox, $event['event_id'], $body
		) );
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE event_id = %s', $this->inbox, $event['event_id'] ) );
		if ( false === $written || null === $stored ) {
			return 503;
		}
		return $stored === $body ? 200 : 409;
	}

	/** Capture outcomes for assertions after Worker::deliver returns. Never send a real request. */
	public function intercept( $pre, array $args, string $url ): array|\WP_Error {
		if ( self::URL !== $url || 'POST' !== $args['method'] || 'application/json' !== $args['headers']['Content-Type'] ) {
			$this->posts[] = 'unexpected';
			return new \WP_Error( 'unexpected_http' );
		}
		$body = $args['body'];
		if ( 'conflict' === $this->fault ) {
			// Inject conflicting data at the receiver boundary only. Keep the sender's frozen bytes intact.
			$event = json_decode( $body, true, 2, JSON_THROW_ON_ERROR );
			++$event['amount_cents'];
			$body = wp_json_encode( $event );
		}
		$status = $this->accept( $body, $args['headers']['X-Onzite-Webhook-Secret'] ?? null );
		$this->posts[] = array( hash( 'sha256', $args['body'] ), $status );
		if ( 200 === $status && 'lost' === $this->fault ) {
			return new \WP_Error( 'timeout_after_commit' );
		}
		return array( 'response' => array( 'code' => $status ), 'headers' => array() );
	}

	private function send( array $row, string $fault, int $response, string $state, int $attempts ): void {
		$count = count( $this->posts );
		$this->fault = $fault;
		Worker::dispatch( null, 'sandbox' );
		$this->fault = '';
		self::assertCount( $count + 1, $this->posts );
		self::assertSame( array( hash( 'sha256', $row['payload'] ), $response ), $this->posts[ $count ] );
		$current = $this->delivery( json_decode( $row['payload'], true )['request_id'] );
		self::assertSame( $row['payload'], $current['payload'] );
		self::assertSame( $row['event_id'], $current['event_id'] );
		self::assertSame( $state, $current['state'] );
		self::assertSame( (string) $attempts, $current['attempts'] );
		self::assertSame( 'lost' === $fault ? '0' : (string) $response, $current['last_status'] );
	}

	private function advance_retry( array $row ): void {
		global $wpdb;
		$count = count( $this->posts );
		Worker::dispatch( null, 'sandbox' );
		self::assertCount( $count, $this->posts );
		self::assertSame( 1, $wpdb->query( $wpdb->prepare(
			"UPDATE %i SET available_at = UTC_TIMESTAMP() WHERE event_id = %s AND state = 'retry'
				AND available_at = last_attempt_at + INTERVAL 60 SECOND",
			$this->prefix . 'deliveries', $row['event_id']
		) ) );
	}

	/** Model the separate sequential processor. Resume from committed effects, never from HTTP success. */
	private function process( string $id, bool $interrupt = false ): string {
		$db = $this->receiver;
		$item = $db->get_row( $db->prepare( 'SELECT * FROM %i WHERE event_id = %s', $this->inbox, $id ), ARRAY_A );
		self::assertNotNull( $item );
		if ( in_array( $item['state'], array( 'Complete', 'Review' ), true ) ) {
			return $item['state'];
		}
		$event = json_decode( $item['payload'], true, 2, JSON_THROW_ON_ERROR );
		$request = $event['request_id'];
		$expected = $this->obligations[ $request ] ?? null;
		$other = $db->get_var( $db->prepare(
			'SELECT event_id FROM %i WHERE event_id <> %s AND (request_id = %s OR merchant_order = %s OR payment_id = %s)',
			$this->effects, $id, $request, $event['merchant_order'], $event['payment_id']
		) );
		$state = 'Review';
		if ( null === $other && $expected === array( $event['reference'], $event['amount_cents'], $event['currency'] ) ) {
			$db->update( $this->inbox, array( 'state' => 'Processing' ), array( 'event_id' => $id ) );
			foreach ( array( 'payment', 'invoice' ) as $kind ) {
				if ( 'invoice' === $kind && null === $event['paid_at'] ) {
					break;
				}
				if ( ! $db->get_var( $db->prepare( 'SELECT 1 FROM %i WHERE event_id = %s AND kind = %s', $this->effects, $id, $kind ) ) ) {
					self::assertSame( 1, $db->query( $db->prepare(
						'INSERT INTO %i (kind,event_id,request_id,payment_id,merchant_order,eur) VALUES (%s,%s,%s,%s,%s,%d / 100.0)',
						$this->effects, $kind, $id, $request, $event['payment_id'], $event['merchant_order'], $event['amount_cents']
					) ) );
				}
				if ( $interrupt ) {
					return 'Processing';
				}
			}
			$state = null === $event['paid_at'] ? 'Review' : 'Complete';
		}
		self::assertSame( 1, $db->update( $this->inbox, array( 'state' => $state ), array( 'event_id' => $id ) ) );
		return $state;
	}

	private function effects(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT kind, event_id, request_id, payment_id, merchant_order, eur FROM %i ORDER BY request_id, kind DESC', $this->effects
		), ARRAY_N );
	}

	public function test_equal_obligations_in_reverse_order_survive_lost_responses_and_interrupted_invoicing(): void {
		$deposit = $this->register( 'deposit' );
		$balance = $this->register( 'balance' );
		self::assertNotSame( $deposit['id'], $balance['id'] );

		$b = $this->pay( $balance, "Återresa\nTack" );
		$this->send( $b, 'lost', 200, 'retry', 1 );
		self::assertSame( array(), $this->effects() );
		self::assertSame( 'Processing', $this->process( $b['event_id'], true ) );
		$payment = array( 'payment', $b['event_id'], $balance['id'], $b['payment_id'], $b['merchant_order'], '1234.45' );
		self::assertSame( array( $payment ), $this->effects() );
		$this->advance_retry( $b );
		$this->send( $b, '', 200, 'delivered', 2 );
		self::assertSame( 'Processing', $this->receiver->get_var( $this->receiver->prepare(
			'SELECT state FROM %i WHERE event_id = %s', $this->inbox, $b['event_id']
		) ) );
		self::assertSame( 'Complete', $this->process( $b['event_id'] ) );

		$d = $this->pay( $deposit );
		foreach ( array( 'event_id', 'payment_id', 'merchant_order' ) as $key ) {
			self::assertNotSame( $b[ $key ], $d[ $key ] );
		}
		$this->send( $d, 'outage', 503, 'retry', 1 );
		self::assertSame( '1', $this->receiver->get_var( $this->receiver->prepare( 'SELECT COUNT(*) FROM %i', $this->inbox ) ) );
		$this->advance_retry( $d );
		$this->send( $d, '', 200, 'delivered', 2 );

		$expected = array();
		$rows = array( $deposit['id'] => $d, $balance['id'] => $b );
		ksort( $rows, SORT_STRING );
		foreach ( $rows as $request => $row ) {
			self::assertSame( 'Complete', $this->process( $row['event_id'] ) );
			self::assertSame( 200, $this->accept( $row['payload'], $this->secret ) );
			self::assertSame( 'Complete', $this->process( $row['event_id'] ) );
			foreach ( array( 'payment', 'invoice' ) as $kind ) {
				$expected[] = array( $kind, $row['event_id'], $request, $row['payment_id'], $row['merchant_order'], '1234.45' );
			}
		}
		self::assertSame( $expected, $this->effects() );
		self::assertSame( '2', $this->receiver->get_var( $this->receiver->prepare( 'SELECT COUNT(*) FROM %i', $this->inbox ) ) );
		$this->confirm_paid( $deposit, $d );
		$this->confirm_paid( $balance, $b );
		Worker::dispatch( null, 'sandbox' );
		self::assertCount( 4, $this->posts );
	}

	public function test_conflict_stops_retries_until_staff_replay_of_original_event(): void {
		global $wpdb;
		$invoice = $this->register( 'deposit', 1 );
		$row = $this->pay( $invoice );
		$id = $row['event_id'];
		$this->send( $row, 'lost', 200, 'retry', 1 );
		self::assertSame( 'Complete', $this->process( $id ) );
		$original = $this->effects();
		self::assertCount( 2, $original );
		self::assertSame( '0.01', $original[0][5] );
		$this->advance_retry( $row );
		$this->send( $row, 'conflict', 409, 'failed', 2 );
		$this->confirm_paid( $invoice, $row );
		Worker::dispatch( null, 'sandbox' );
		self::assertCount( 2, $this->posts );
		self::assertSame( $row['payload'], $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i WHERE event_id = %s', $this->inbox, $id ) ) );

		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$failure = $wpdb->get_row( $wpdb->prepare(
			'SELECT *, SHA2(payload,256) AS digest FROM %i WHERE event_id = %s', $this->prefix . 'deliveries', $id
		), ARRAY_A );
		ob_start();
		DeliveryRecovery::replay_form( $failure + array( 'source' => 'invoice' ), Outbox::binding( 'sandbox', registration_config() ) );
		$form = ob_get_clean();
		self::assertSame( 1, preg_match( '/name="replay_' . $id . '" value="([^"]+)"/', $form, $matches ) );
		self::assertTrue( DeliveryRecovery::replay( $id, $matches[1] ) );
		$audit = json_decode( get_option( 'onz_payments_replay_' . $id . '_0' ), true, 2, JSON_THROW_ON_ERROR );
		self::assertSame( 409, $audit['last_status'] );
		self::assertSame( get_current_user_id(), $audit['actor'] );
		$this->send( $row, '', 200, 'delivered', 1 );
		self::assertSame( 'Complete', $this->process( $id ) );
		self::assertSame( $original, $this->effects() );
	}

	public function test_receiver_rejects_bad_inputs_and_holds_unknown_dates_and_recreated_sales(): void {
		$row = $this->pay( $this->register( 'balance' ), '', false );
		$body = $row['payload'];
		$event = json_decode( $body, true, 2, JSON_THROW_ON_ERROR );
		foreach ( array( null, '', 'wrong' ) as $secret ) {
			self::assertSame( 401, $this->accept( $body, $secret ) );
		}
		foreach ( array( 'request_id', 'paid_at', 'customer_comment' ) as $key ) {
			$missing = $event;
			unset( $missing[ $key ] );
			self::assertSame( 400, $this->accept( wp_json_encode( $missing ), $this->secret ) );
		}
		foreach ( array( 'environment' => 'production', 'amount_cents' => 0, 'paid_at' => '', 'verified_at' => null,
			'customer_comment' => null, 'unexpected' => 'value' ) as $key => $value ) {
			self::assertSame( 400, $this->accept( wp_json_encode( array( $key => $value ) + $event ), $this->secret ) );
		}
		self::assertSame( '0', $this->receiver->get_var( $this->receiver->prepare( 'SELECT COUNT(*) FROM %i', $this->inbox ) ) );
		$this->send( $row, '', 200, 'delivered', 1 );
		self::assertSame( 'Review', $this->process( $row['event_id'] ) );
		$original = $this->effects();
		self::assertCount( 1, $original );
		self::assertSame( 'payment', $original[0][0] );
		// A rewind can recreate a sale with new IDs. Also test a wholly unknown obligation.
		foreach ( array( $event['request_id'], wp_generate_uuid4() ) as $request ) {
			$copy = array(
				'event_id' => wp_generate_uuid4(), 'payment_id' => wp_generate_uuid4(), 'request_id' => $request,
				'merchant_order' => $request === $event['request_id'] ? $event['merchant_order'] : '999999999999',
			) + $event;
			self::assertSame( 200, $this->accept( wp_json_encode( $copy ), $this->secret ) );
			self::assertSame( 'Review', $this->process( $copy['event_id'] ) );
			self::assertSame( $original, $this->effects() );
		}
	}
}
