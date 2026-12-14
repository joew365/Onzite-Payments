<?php
namespace Onzite\Payments\Delivery;

use Onzite\Payments\Admin\History;
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Storage\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use WP_Error;

require_once dirname( __DIR__ ) . '/verification-fixture.php';
require_once __DIR__ . '/ProductionRecoveryFixture.php';

final class DeliveryWorkerTest extends TestCase {
	use ProductionRecoveryFixture;

	private string $destination;
	private string $id;
	private string $table;
	private int $http = 0;

	protected function setUp(): void {
		global $wpdb;
		$this->table = $wpdb->prefix . 'onz_payments_deliveries';
		$this->destination = 'fixture-' . wp_generate_uuid4();
		verification_fixture();
		sharepoint_fixture( 'enabled', $this->destination );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );
	}

	public function block_http(): WP_Error {
		++$this->http;
		return new WP_Error( 'unexpected_http' );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
		remove_filter( 'onz_payments_registration_config', 'registration_config' );
		wp_set_current_user( 0 );
		self::assertSame( 0, $this->http );
	}

	private function queue(): array {
		global $wpdb;
		$terms = registration_terms();
		$request = registration_post( $terms )->get_data()['request_id'];
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $request );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => "Å\n15% private",
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $request ) );
		$sale = array( 'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0000' );
		self::assertSame( 200, verification_post( verification_fields( $sale ) )->get_status() );
		$this->id = $wpdb->get_var( $wpdb->prepare( 'SELECT event_id FROM %i WHERE destination = %s', $this->table, $this->destination ) );
		return $this->row();
	}

	private function row(): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s', $this->table, $this->id ), ARRAY_A );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_explicit_scope_cannot_send_the_other_queue_or_claim_closed_production(): void {
		$sandbox = $this->queue();
		$this->id = $this->production_event( 'p-' . $this->destination, 'pending' );
		$production = $this->row();
		$config = &$GLOBALS['registration_config'];
		$config['environments']['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => 'https://flow.example.test/sandbox', 'secret' => 'fixture-only' );
		$sent = array();
		$send = static function ( $job ) use ( &$sent ) {
			$sent[] = $job['event_id'];
			return array( 'status' => 200, 'retry_after' => null );
		};
		$claimed = false;
		$observe = function ( $config ) use ( &$claimed ) {
			$claimed = $claimed || null !== $this->row()['worker_id'];
			return $config;
		};
		add_filter( 'onz_payments_registration_config', $observe, 20 );
		try {
			Worker::dispatch( $send, 'unknown' );
			Worker::dispatch( $send, 'production' );
		} finally {
			remove_filter( 'onz_payments_registration_config', $observe, 20 );
		}
		self::assertFalse( $claimed );
		self::assertSame( array(), $sent );
		self::assertSame( $production, $this->row() );
		$this->id = $sandbox['event_id'];
		self::assertSame( $sandbox, $this->row() );
		$this->id = $production['event_id'];
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$config['environments']['sandbox']['sharepoint_destinations'][ $this->destination ]['url'] =
			'https://production.example.test/synthetic?sig=changed';
		Worker::dispatch( $send );
		self::assertSame( array(), $sent );
		self::assertSame( $production, $this->row() );
		$config['environments']['sandbox']['sharepoint_destinations'][ $this->destination ]['url'] = 'https://flow.example.test/sandbox';
		Worker::dispatch( $send, 'production' );
		self::assertSame( array( $production['event_id'] ), $sent );
		self::assertSame( 'delivered', $this->row()['state'] );
		$this->id = $sandbox['event_id'];
		$this->due();
		Worker::dispatch( $send, 'sandbox' );
		self::assertSame( array( $production['event_id'], $sandbox['event_id'] ), $sent );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_closing_gate_after_claim_releases_unchanged_production_work(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$this->id = $this->production_event( 'p-' . $this->destination, 'pending' );
		$original = $this->row();
		$claimed = false;
		$close = function ( $config ) use ( &$claimed ) {
			if ( null !== $this->row()['worker_id'] ) {
				$claimed = true;
				$config['production_sharepoint_enabled'] = false;
			}
			return $config;
		};
		add_filter( 'onz_payments_registration_config', $close, 20 );
		try {
			Worker::dispatch( static fn() => self::fail( 'Sent after gate closure' ), 'production' );
		} finally {
			remove_filter( 'onz_payments_registration_config', $close, 20 );
		}
		self::assertTrue( $claimed );
		self::assertSame( $original, $this->row() );
	}

	public function test_sandbox_worker_rechecks_duplicate_secret_before_calling_custom_sender(): void {
		$this->queue();
		$targets = &$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'];
		$targets = array(
			$this->destination => array( 'url' => 'https://flow.example.test/sandbox', 'secret' => 'fixture-only' ),
			'unused' => array( 'url' => 'https://flow.example.test/other', 'secret' => 'fixture-only' ),
		);
		$calls = array();
		$send = static function ( $job, $config ) use ( &$calls ) {
			$calls[] = func_num_args();
			return array( 'status' => 200, 'retry_after' => null );
		};
		Worker::dispatch( $send, 'sandbox' );
		self::assertSame( array(), $calls );
		self::assertSame( '0', $this->row()['attempts'] );
		$targets['unused']['secret'] = 'another-fixture';
		$this->due();
		Worker::dispatch( $send, 'sandbox' );
		self::assertSame( array( 2 ), $calls );
		self::assertSame( 'delivered', $this->row()['state'] );
	}

	public static function dns_changes(): array {
		return array( 'staff pause' => array( 'pause' ), 'expired lease' => array( 'expire' ),
			'new owner' => array( 'replace' ), 'deployment disabled' => array( 'disable' ) );
	}

	#[DataProvider( 'dns_changes' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_authority_lost_during_dns_cannot_initiate_http_or_consume_an_attempt( string $change ): void {
		global $wpdb;
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		function dns_get_record() {
			do_action( 'fixture_delivery_dns' );
			return array( array( 'ip' => '8.8.8.8' ) );
		}
		function wp_http_validate_url( $url ) {
			return $url;
		}
		$destination = 'p-' . $this->destination;
		$this->id = $this->production_event( $destination, 'pending' );
		$original = $this->row();
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$selection = array( 'state' => 'enabled', 'destination' => $destination );
		$updated = null;
		$replacement = wp_generate_uuid4();
		$interrupt = function () use ( $change, $other, $selection, $wpdb, &$updated, $replacement ) {
			// Commit outside the worker connection, leaving the worker's WordPress option cache untouched.
			if ( 'pause' === $change ) {
				$selection['state'] = 'paused';
				$updated = $other->update( $wpdb->options, array( 'option_value' => maybe_serialize( $selection ) ),
					array( 'option_name' => SharePointConfig::PRODUCTION_OPTION ) );
			} elseif ( 'expire' === $change ) {
				$updated = $other->query( $other->prepare(
					'UPDATE %i SET locked_until = UTC_TIMESTAMP() WHERE event_id = %s AND worker_id IS NOT NULL', $this->table, $this->id
				) );
			} elseif ( 'disable' === $change ) {
				$GLOBALS['registration_config']['production_sharepoint_enabled'] = false;
				$updated = 1;
			} else {
				$updated = $other->update( $this->table, array( 'worker_id' => $replacement ), array( 'event_id' => $this->id ) );
			}
		};
		add_action( 'fixture_delivery_dns', $interrupt );
		try {
			self::assertTrue( add_option( SharePointConfig::PRODUCTION_OPTION, $selection ) );
			Worker::dispatch( null, 'production' );
			self::assertSame( 1, $updated );
			self::assertSame( 0, $this->http );
			$row = $this->row();
			self::assertSame( '0', $row['attempts'] );
			self::assertSame( 'pending', $row['state'] );
			self::assertSame( $original['payload'], $row['payload'] );
			if ( 'pause' === $change || 'disable' === $change ) {
				self::assertSame( $original, $row );
			} elseif ( 'replace' === $change ) {
				self::assertSame( $replacement, $row['worker_id'] );
			}
		} finally {
			remove_action( 'fixture_delivery_dns', $interrupt );
			delete_option( SharePointConfig::PRODUCTION_OPTION );
			$other->close();
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cron_dispatches_both_queues_and_retries_only_the_unacknowledged_production_event(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		function dns_get_record() {
			return array( array( 'ip' => '8.8.8.8' ) );
		}
		function wp_http_validate_url( $url ) {
			return $url;
		}
		$sandbox = $this->queue();
		$destination = 'p-' . $this->destination;
		$this->id = $this->production_event( $destination, 'pending' );
		$production = $this->row();
		$env = &$GLOBALS['registration_config']['environments'];
		$env['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => 'https://flow.example.test/sandbox', 'secret' => 'fixture-only' );
		$target = $env['production']['sharepoint_destinations'][ $destination ];
		$posts = array();
		$receiver = static function ( $pre, $args, $url ) use ( &$posts, $target ) {
			$posts[ $url ][] = array( $args['body'], $args['headers']['X-Onzite-Webhook-Secret'] );
			if ( $target['url'] === $url && 1 === count( $posts[ $url ] ) ) {
				return new WP_Error( 'timeout' );
			}
			return array( 'response' => array( 'code' => 200 ), 'headers' => array() );
		};
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
		add_filter( 'pre_http_request', $receiver, 10, 3 );
		try {
			do_action( 'onz_payments_deliver_events' );
			self::assertSame( 'retry', $this->row()['state'] );
			self::assertSame( array( array( $sandbox['payload'], 'fixture-only' ) ), $posts['https://flow.example.test/sandbox'] );
			$this->due();
			do_action( 'onz_payments_deliver_events' );
			do_action( 'onz_payments_deliver_events' );
			self::assertCount( 2, $posts );
			self::assertCount( 1, $posts['https://flow.example.test/sandbox'] );
			self::assertSame( array_fill( 0, 2, array( $production['payload'], $target['secret'] ) ), $posts[ $target['url'] ] );
			self::assertSame( 'delivered', $this->row()['state'] );
			self::assertSame( '2', $this->row()['attempts'] );
		} finally {
			remove_filter( 'pre_http_request', $receiver );
		}
	}

	public function test_cron_is_recurring_and_missing_destination_blocks_without_consuming_an_attempt(): void {
		$this->queue();
		$hook = 'onz_payments_deliver_events';
		self::assertNotFalse( has_action( $hook ) );
		self::assertNotFalse( has_action( 'init', array( Worker::class, 'schedule' ) ) );
		Worker::schedule();
		Worker::schedule();
		self::assertSame( 60, wp_get_scheduled_event( $hook )->interval );
		do_action( $hook );
		$row = $this->row();
		self::assertSame( 'blocked', $row['state'] );
		self::assertSame( '0', $row['attempts'] );
		self::assertNull( $row['last_status'] );
		self::assertNull( $row['worker_id'] );
		do_action( 'deactivate_' . plugin_basename( dirname( __DIR__, 2 ) . '/onzite-payments.php' ) );
		self::assertFalse( wp_next_scheduled( $hook ) );
	}

	public function test_only_one_worker_sends_the_frozen_job_and_retires_it_after_acknowledgement(): void {
		$original = $this->queue();
		$calls = array();
		$observer = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$send = function ( $job, $config ) use ( &$calls, $observer ) {
			$calls[] = $job;
			self::assertSame( registration_config(), $config );
			// A second connection must see the committed claim before the sender runs.
			$token = $observer->get_var( $observer->prepare( 'SELECT worker_id FROM %i WHERE event_id = %s', $this->table, $this->id ) );
			self::assertNotNull( $token );
			self::assertSame( $this->row()['worker_id'], $token );
			Worker::dispatch( static function ( $competing ) use ( &$calls ) {
				$calls[] = $competing;
				return array( 'status' => 200, 'retry_after' => null );
			} );
			return array( 'status' => 200, 'retry_after' => null );
		};
		try {
			Worker::dispatch( $send );
			Worker::dispatch( $send );
		} finally {
			$observer->close();
		}
		self::assertSame( array( array( 'event_id' => $this->id, 'environment' => 'sandbox', 'source' => 'invoice',
			'destination' => $this->destination, 'payload' => $original['payload'] ) ), $calls );
		$row = $this->row();
		self::assertSame( 'delivered', $row['state'] );
		self::assertSame( '1', $row['attempts'] );
		self::assertSame( '200', $row['last_status'] );
		self::assertNotNull( $row['last_attempt_at'] );
		self::assertNull( $row['worker_id'] );
		self::assertNull( $row['locked_until'] );
	}

	private function due(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET available_at = UTC_TIMESTAMP() WHERE event_id = %s', $this->table, $this->id ) );
	}

	public function test_retry_backoff_preserves_bytes_and_exhaustion_stops_sending(): void {
		global $wpdb;
		$original = $this->queue();
		$bodies = array();
		$send = static function ( $job ) use ( &$bodies ) {
			$bodies[] = array( $job['event_id'], $job['payload'] );
			return 1 === count( $bodies ) ? array( 'status' => 429, 'retry_after' => 340 ) : array( 'status' => 0, 'retry_after' => null );
		};
		foreach ( array( 340, 300, 900, 3600, 0 ) as $index => $delay ) {
			$this->due();
			Worker::dispatch( $send );
			Worker::dispatch( $send );
			$row = $this->row();
			self::assertSame( $delay ? 'retry' : 'failed', $row['state'] );
			self::assertSame( (string) ( $index + 1 ), $row['attempts'] );
			self::assertSame( $index ? '0' : '429', $row['last_status'] );
			self::assertSame( $delay, strtotime( $row['available_at'] . ' UTC' ) - strtotime( $row['last_attempt_at'] . ' UTC' ) );
		}
		$this->due();
		Worker::dispatch( $send );
		self::assertSame( array_fill( 0, 5, array( $this->id, $original['payload'] ) ), $bodies );
		self::assertSame( 'verified', $wpdb->get_var( $wpdb->prepare(
			'SELECT a.state FROM %i a JOIN %i p USING (attempt_id) JOIN %i e USING (payment_id) WHERE e.event_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $wpdb->prefix . 'onz_payments_payments', $wpdb->prefix . 'onz_payments_events', $this->id
		) ) );
	}

	public function test_reclaimed_lease_fences_late_completion(): void {
		global $wpdb;
		$this->queue();
		$jobs = array();
		Worker::dispatch( function ( $job ) use ( &$jobs, $wpdb ) {
			$jobs[] = $job;
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET locked_until = UTC_TIMESTAMP() WHERE event_id = %s', $this->table, $this->id ) );
			Worker::dispatch( static function ( $retry ) use ( &$jobs ) {
				$jobs[] = $retry;
				return array( 'status' => 200, 'retry_after' => null );
			} );
			return array( 'status' => 503, 'retry_after' => null );
		} );
		self::assertCount( 2, $jobs );
		self::assertSame( $jobs[0], $jobs[1] );
		self::assertSame( 'delivered', $this->row()['state'] );
		self::assertSame( '200', $this->row()['last_status'] );
		self::assertSame( '1', $this->row()['attempts'] );
	}

	public function test_process_exit_during_send_leaves_a_reclaimable_committed_lease(): void {
		global $wpdb;
		$original = $this->queue();
		$child = <<<'PHP'
			require 'tests/bootstrap.php';
			require 'tests/verification-fixture.php';
			verification_fixture();
			sharepoint_fixture( 'enabled', $argv[1] );
			Onzite\Payments\Delivery\Worker::dispatch( static function ( $job ) {
				echo $job['event_id'] . ' ' . hash( 'sha256', $job['payload'] );
				exit( 17 );
			} );
			PHP;
		$process = proc_open( array( PHP_BINARY, '-r', $child, $this->destination ),
			array( 1 => array( 'pipe', 'w' ) ), $pipes, dirname( __DIR__, 2 ) );
		$observed = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		self::assertSame( 17, proc_close( $process ) );
		self::assertSame( $this->id . ' ' . hash( 'sha256', $original['payload'] ), $observed );
		$leased = $this->row();
		self::assertNotNull( $leased['worker_id'] );
		self::assertSame( '0', $leased['attempts'] );
		Worker::dispatch( static fn() => self::fail( 'Lease has not expired' ) );
		self::assertSame( $leased, $this->row() );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET locked_until = UTC_TIMESTAMP() WHERE event_id = %s', $this->table, $this->id ) );
		Worker::dispatch( static function ( $job ) use ( $observed ) {
			self::assertSame( $observed, $job['event_id'] . ' ' . hash( 'sha256', $job['payload'] ) );
			return array( 'status' => 200, 'retry_after' => null );
		} );
		self::assertSame( 'delivered', $this->row()['state'] );
	}

	public function test_transport_exception_is_retryable_and_does_not_expose_details(): void {
		$this->queue();
		Worker::dispatch( static fn() => throw new \RuntimeException( 'fixture private URL' ) );
		$row = $this->row();
		self::assertSame( 'retry', $row['state'] );
		self::assertSame( '0', $row['last_status'] );
		self::assertSame( '1', $row['attempts'] );
		self::assertNull( $row['worker_id'] );
		self::assertStringNotContainsString( 'fixture private URL', json_encode( $row ) );
	}

	public function test_disabled_paused_changed_destination_and_production_do_not_claim_rows(): void {
		global $wpdb;
		$original = $this->queue();
		$never = static fn() => self::fail( 'Sent outside authorized sandbox binding' );
		foreach ( array( 'off', 'paused' ) as $state ) {
			sharepoint_fixture( $state, $this->destination );
			Worker::dispatch( $never );
			self::assertSame( $original, $this->row() );
		}
		sharepoint_fixture( 'enabled', 'changed-' . $this->destination );
		Worker::dispatch( $never );
		self::assertSame( $original, $this->row() );
		sharepoint_fixture( 'enabled', $this->destination );
		sharepoint_fixture( 'enabled', $this->destination, 'production' );
		$wpdb->update( $this->table, array( 'environment' => 'production' ), array( 'event_id' => $this->id ) );
		Worker::dispatch( $never );
		$original['environment'] = 'production';
		self::assertSame( $original, $this->row() );
	}

	public function test_revalidate_source_and_exact_fields_before_disclosure_and_resume_original_job(): void {
		$config = &$GLOBALS['registration_config'];
		$module = &$config['environments']['sandbox']['sharepoint'];
		$module['fields'][] = 'attempt_id';
		$original = $this->queue();
		$config['sources']['other'] = $config['sources']['invoice'];
		$module['source'] = 'other';
		$never = static fn() => self::fail( 'Released unauthorized event' );
		Worker::dispatch( $never );
		self::assertSame( 'blocked', $this->row()['state'] );
		$module['source'] = 'invoice';
		array_pop( $module['fields'] );
		$this->due();
		Worker::dispatch( $never );
		self::assertSame( 'blocked', $this->row()['state'] );
		$module['fields'][] = 'attempt_id';
		$module['fields'][] = 'request_id';
		$this->due();
		Worker::dispatch( $never );
		self::assertSame( '0', $this->row()['attempts'] );
		array_pop( $module['fields'] );
		$this->due();
		Worker::dispatch( static fn() => array( 'status' => 200, 'retry_after' => null ) );
		self::assertSame( 'delivered', $this->row()['state'] );
		self::assertSame( '1', $this->row()['attempts'] );
		self::assertSame( $original['payload'], $this->row()['payload'] );
	}

	public function test_invalid_invoice_grant_or_mismatched_frozen_amount_is_blocked(): void {
		global $wpdb;
		$original = $this->queue();
		$never = static fn() => self::fail( 'Released mismatched event' );
		$body = json_decode( $original['payload'], true );
		$body['amount_cents']++;
		$wpdb->update( $this->table, array( 'payload' => json_encode( $body ) ), array( 'event_id' => $this->id ) );
		Worker::dispatch( $never );
		self::assertSame( 'blocked', $this->row()['state'] );
		$wpdb->update( $this->table, array( 'payload' => $original['payload'] ), array( 'event_id' => $this->id ) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE %i g JOIN %i a USING (request_id) SET g.type = 'wp_user' WHERE a.merchant_order = %s AND a.environment = 'sandbox'",
			$wpdb->prefix . 'onz_payments_access_grants', $wpdb->prefix . 'onz_payments_attempts', $body['merchant_order']
		) );
		$this->due();
		Worker::dispatch( $never );
		self::assertSame( 'blocked', $this->row()['state'] );
		self::assertSame( '0', $this->row()['attempts'] );
	}

	public function test_pause_committed_by_another_connection_stops_the_next_send_in_the_batch(): void {
		global $wpdb;
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => 'https://flow.example.test/synthetic', 'secret' => 'fixture-only' );
		$selection = array( 'state' => 'enabled', 'destination' => $this->destination );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			self::assertTrue( add_option( SharePointConfig::OPTION, $selection ) );
			$this->queue();
			wp_set_current_user( registration_config()['sources']['invoice']['user_id'] );
			$this->queue();
			$originals = $wpdb->get_results( $wpdb->prepare(
				'SELECT * FROM %i WHERE destination = %s', $this->table, $this->destination
			), ARRAY_A );
			self::assertCount( 2, $originals );
			$sent = array();
			$updated = null;
			Worker::dispatch( static function ( $job ) use ( &$sent, &$updated, $other, $selection, $wpdb ) {
				$sent[] = $job['event_id'];
				if ( 1 === count( $sent ) ) {
					// Simulate a staff save in another request without invalidating this worker's option cache.
					$selection['state'] = 'paused';
					$updated = $other->update( $wpdb->options, array( 'option_value' => maybe_serialize( $selection ) ),
						array( 'option_name' => SharePointConfig::OPTION ) );
				}
				return array( 'status' => 200, 'retry_after' => null );
			} );
			self::assertSame( 1, $updated );
			self::assertCount( 1, $sent );
			$pending = array_find( $originals, static fn( $row ) => $row['event_id'] !== $sent[0] );
			$this->id = $pending['event_id'];
			self::assertSame( $pending, $this->row() );
		} finally {
			$other->close();
			delete_option( SharePointConfig::OPTION );
		}
	}

	public function test_pause_after_claim_defers_and_non_200_success_needs_review(): void {
		$original = $this->queue();
		$reads = 0;
		$pause = static function ( $config ) use ( &$reads ) {
			if ( ++$reads > 1 ) {
				$config['environments']['sandbox']['sharepoint']['state'] = 'paused';
			}
			return $config;
		};
		add_filter( 'onz_payments_registration_config', $pause, 20 );
		try {
			Worker::dispatch( static fn() => self::fail( 'Sent while paused' ) );
		} finally {
			remove_filter( 'onz_payments_registration_config', $pause, 20 );
		}
		self::assertSame( $original, $this->row() );
		Worker::dispatch( static fn() => array( 'status' => -2, 'retry_after' => null ) );
		self::assertSame( $original, $this->row() );
		Worker::dispatch( static fn() => array( 'status' => 202, 'retry_after' => null ) );
		self::assertSame( 'failed', $this->row()['state'] );
		self::assertSame( '1', $this->row()['attempts'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cron_retries_accepted_event_after_lost_response_through_wordpress_http_boundary(): void {
		// Isolate DNS doubles in this process. WordPress short-circuits both HTTP requests before transport.
		function dns_get_record() {
			return array( array( 'ip' => '8.8.8.8' ) );
		}
		function wp_http_validate_url( $url ) {
			return $url;
		}
		$original = $this->queue();
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'][ $this->destination ] =
			array( 'url' => 'https://flow.example.test/synthetic', 'secret' => 'fixture-only' );
		$posts = array();
		$receiver = static function ( $pre, $args, $url ) use ( &$posts ) {
			$posts[] = array( $url, $args['body'], $args['headers']['X-Onzite-Webhook-Secret'] );
			return 1 === count( $posts ) ? new WP_Error( 'timeout' ) : array( 'response' => array( 'code' => 200 ), 'headers' => array() );
		};
		remove_filter( 'pre_http_request', array( $this, 'block_http' ) );
		add_filter( 'pre_http_request', $receiver, 10, 3 );
		try {
			do_action( 'onz_payments_deliver_events' );
			self::assertSame( 'retry', $this->row()['state'] );
			$this->due();
			do_action( 'onz_payments_deliver_events' );
			do_action( 'onz_payments_deliver_events' );
			self::assertSame( array_fill( 0, 2, array( 'https://flow.example.test/synthetic', $original['payload'], 'fixture-only' ) ), $posts );
			self::assertSame( 'delivered', $this->row()['state'] );
			self::assertSame( '2', $this->row()['attempts'] );
		} finally {
			remove_filter( 'pre_http_request', $receiver );
		}
	}

	private function delivery_screen(): string {
		$before = $_GET;
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		try {
			$page = 1;
			do {
				$_GET = array( 'paged' => (string) $page++ );
				ob_start();
				History::render( 'sharepoint', 'sandbox' );
				$html = ob_get_clean();
			} while ( ! str_contains( $html, $this->id ) && str_contains( $html, '>Next</a>' ) );
			self::assertStringContainsString( $this->id, $html );
			return $html;
		} finally {
			$_GET = $before;
			wp_set_current_user( 0 );
		}
	}

	public function test_delivery_tab_distinguishes_completed_events_without_showing_private_fields(): void {
		$this->queue();
		$pending = $this->delivery_screen();
		self::assertStringContainsString( '>Pending<', $pending );
		Worker::dispatch( static fn() => array( 'status' => 200, 'retry_after' => null ) );
		$html = $this->delivery_screen();
		$rows = explode( '</tr>', $html );
		$row = array_find( $rows, fn( $line ) => str_contains( $line, $this->id ) );
		self::assertStringContainsString( '>Delivered<', $row );
		self::assertStringNotContainsString( '>Pending<', $row );
		self::assertStringNotContainsString( '15% private', $pending . $html );
		self::assertStringNotContainsString( 'payer@example.test', $pending . $html );
	}

	public function test_upgrade_preserves_a_v9_delivery_and_is_repeatable(): void {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$fixture = 'upgrade_' . bin2hex( random_bytes( 6 ) ) . '_';
		$table = $fixture . 'onz_payments_deliveries';
		$version = get_option( 'onz_payments_schema_version' );
		// Use a separate site prefix so even a failed migration leaves the other fixtures intact.
		self::assertNotFalse( $wpdb->query( $wpdb->prepare(
			'CREATE TABLE %i (
				event_id varbinary(36) NOT NULL, environment varbinary(16) NOT NULL,
				destination varbinary(64) NOT NULL, payload text NOT NULL, available_at datetime NOT NULL,
				PRIMARY KEY (event_id, destination), KEY due (environment, destination, available_at, event_id)
			) ENGINE=InnoDB', $table
		) ) );
		try {
			$wpdb->prefix = $fixture;
			$original = array( 'event_id' => wp_generate_uuid4(), 'environment' => 'sandbox', 'destination' => 'old',
				'payload' => '{"frozen":true}', 'available_at' => '2026-12-10 12:00:00' );
			self::assertSame( 1, $wpdb->insert( $table, $original ) );
			update_option( 'onz_payments_schema_version', 9 );
			Schema::upgrade();
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A );
			self::assertSame( $original, array_intersect_key( $row, $original ) );
			self::assertSame( 'pending', $row['state'] ?? null );
			self::assertSame( '0', $row['attempts'] );
			self::assertNull( $row['worker_id'] );
			self::assertNull( $row['locked_until'] );
			self::assertSame( Schema::VERSION, (int) get_option( 'onz_payments_schema_version' ) );
			Schema::install();
			self::assertSame( array( $row ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A ) );
		} finally {
			$wpdb->prefix = $prefix;
			update_option( 'onz_payments_schema_version', $version );
			foreach ( array( 'redsys_mode', 'order_series', 'order_recovery', 'delivery_errors', 'deliveries', 'local_actions', 'events', 'payments', 'evidence',
				'attempts', 'start_limits', 'access_grants', 'requests' ) as $suffix ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $fixture . 'onz_payments_' . $suffix ) );
			}
		}
	}
}
