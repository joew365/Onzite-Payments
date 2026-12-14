<?php
namespace Onzite\Payments\Delivery;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PowerAutomateTest extends TestCase {
	private const URL = 'https://flow.example.test:443/triggers/run?sp=%2Ftest&sig=synthetic';
	private const PRODUCTION_URL = 'https://flow.example.test/workflows/abc/triggers/manual/run?sig=example';
	public static string $home = 'https://EXAMPLE.test:443/wordpress/';
	public static array $calls;
	public static mixed $response;
	public static array|false $records;
	public static bool $wordpress_allows;
	private array $job;
	private array $config;

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Delivery/Outbox.php';
		require_once dirname( __DIR__, 2 ) . '/src/Requests/RequestTerms.php';
		require_once dirname( __DIR__, 2 ) . '/src/Delivery/PowerAutomate.php';

		// Declare doubles only in this test's child process and only in the Delivery namespace.
		function wp_is_uuid( $id, $version ) {
			return 4 === $version && is_string( $id ) && preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $id );
		}

		function home_url( $path ) {
			TestCase::assertSame( '/', $path );
			return PowerAutomateTest::$home;
		}

		function dns_get_record( $host, $type ) {
			TestCase::assertSame( 'flow.example.test', $host );
			TestCase::assertSame( DNS_A | DNS_AAAA, $type );
			return PowerAutomateTest::$records;
		}

		function wp_http_validate_url( $url ) {
			return PowerAutomateTest::$wordpress_allows ? $url : false;
		}

		function wp_safe_remote_post( $url, $args ) {
			PowerAutomateTest::$calls[] = array( $url, $args );
			if ( PowerAutomateTest::$response instanceof \Throwable ) {
				throw PowerAutomateTest::$response;
			}
			return PowerAutomateTest::$response;
		}

		function time() {
			return gmmktime( 13, 0, 0, 12, 13, 2026 );
		}

		function wp_remote_retrieve_response_code( $response ) {
			return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
		}

		function wp_remote_retrieve_header( $response, $header ) {
			return is_array( $response ) ? ( $response['headers'][ strtolower( $header ) ] ?? '' ) : '';
		}
	}

	protected function setUp(): void {
		self::$records = array( array( 'ip' => '8.8.8.8' ), array( 'ipv6' => '2001:4860:4860::8888' ) );
		self::$wordpress_allows = true;
		self::$calls = array();
		self::$response = array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => 'private' );
		$payload = file_get_contents( dirname( __DIR__, 2 ) . '/docs/payment-verified.sandbox.example.json' );
		$event = json_decode( $payload, true, flags: JSON_THROW_ON_ERROR );
		$this->job = array(
			'event_id' => $event['event_id'], 'environment' => 'sandbox', 'source' => 'invoice',
			'destination' => 'inbox', 'payload' => $payload,
		);
		$this->config = array(
			'sources' => array( 'invoice' => array( 'environment' => 'sandbox', 'transport' => 'rest' ) ),
			'environments' => array( 'sandbox' => array(
				'sharepoint' => array(
					'state' => 'enabled', 'source' => 'invoice', 'destination' => 'inbox', 'fields' => array_keys( $event ),
				),
				'sharepoint_destinations' => array(
					'inbox' => array( 'url' => self::URL, 'secret' => 'test-only' ),
				),
			) ),
		);
	}

	public function test_safe_post_preserves_exact_url_and_frozen_bytes(): void {
		$this->job['url'] = 'https://other.example.test/';
		$this->job['secret'] = 'wrong';
		self::assertSame( array( 'status' => 200, 'retry_after' => null ), PowerAutomate::send( $this->job, $this->config ) );
		self::assertCount( 1, self::$calls );
		list( $url, $args ) = self::$calls[0];
		self::assertSame( self::URL, $url );
		self::assertSame( $this->job['payload'], $args['body'] );
		self::assertSame( 'application/json', $args['headers']['Content-Type'] );
		self::assertSame( 'test-only', $args['headers']['X-Onzite-Webhook-Secret'] );
		self::assertSame( 0, $args['redirection'] );
		self::assertTrue( $args['sslverify'] );
		self::assertGreaterThan( 0, $args['timeout'] );
		self::assertLessThanOrEqual( 10, $args['timeout'] );
		self::assertGreaterThan( 0, $args['limit_response_size'] );
	}

	private function assert_no_post( int $status, string $case ): void {
		$result = PowerAutomate::send( $this->job, $this->config );
		self::assertCount( 0, self::$calls, $case );
		self::assertSame( array( 'status' => $status, 'retry_after' => null ), $result, $case );
	}

	private function production_job(): array {
		$event = json_decode( $this->job['payload'], true );
		$event['environment'] = 'production';
		$event['request_id'] = 'e61cd3b3-2a63-445b-b527-b98fadb54792';
		$this->config['production_sharepoint_enabled'] = true;
		$this->config['production_sharepoint_origin'] = 'https://example.test';
		$this->config['sources']['billing'] = array( 'environment' => 'production', 'transport' => 'rest' );
		$this->config['environments']['production'] = array(
			'sharepoint' => array(
				'state' => 'enabled', 'source' => 'billing', 'destination' => 'billing-inbox', 'fields' => array_keys( $event ),
			),
			'sharepoint_destinations' => array(
				'billing-inbox' => array( 'url' => self::PRODUCTION_URL, 'secret' => 'synthetic-production-only-32-chars' ),
			),
		);
		return array( 'event_id' => $event['event_id'], 'environment' => 'production', 'source' => 'billing',
			'destination' => 'billing-inbox', 'payload' => json_encode( $event, JSON_PRETTY_PRINT ) );
	}

	public function test_production_requires_separate_boolean_switches_and_matching_https_origin(): void {
		$this->job = $this->production_job();
		$this->assert_no_post( -1, 'undefined deployment constant' );
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		foreach ( array( false, 1, 'true', null ) as $flag ) {
			$this->config['production_sharepoint_enabled'] = $flag;
			$this->assert_no_post( -1, 'not explicitly enabled' );
		}
		$this->config['production_sharepoint_enabled'] = true;
		foreach ( array( null, array(), 'http://example.test', 'https://user@example.test', 'https://example.test:8443',
			'https://example.test/path', 'https://example.test?x', 'https://example.test#x', 'https://example.test.evil.test' ) as $origin ) {
			$this->config['production_sharepoint_origin'] = $origin;
			$this->assert_no_post( -1, 'invalid origin' );
		}
		$this->config['production_sharepoint_origin'] = 'https://example.test/';
		foreach ( array( 'https://clone.example.test/', 'http://example.test/', 'https://example.test:8443/' ) as $home ) {
			self::$home = $home;
			$this->assert_no_post( -1, 'unapproved site' );
		}
		self::$home = 'https://EXAMPLE.test:443/wordpress/';
		self::assertSame( 200, PowerAutomate::send( $this->job, $this->config )['status'] );
		self::assertCount( 1, self::$calls );
		list( $url, $args ) = self::$calls[0];
		self::assertSame( self::PRODUCTION_URL, $url );
		self::assertSame( $this->job['payload'], $args['body'] );
		self::assertSame( array( 'Content-Type' => 'application/json', 'X-Onzite-Webhook-Secret' => 'synthetic-production-only-32-chars' ), $args['headers'] );
	}

	public function test_production_secret_requires_at_least_32_visible_ascii_characters(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$this->job = $this->production_job();
		$target = &$this->config['environments']['production']['sharepoint_destinations']['billing-inbox'];
		foreach ( array( 'x', str_repeat( 'x', 31 ), str_repeat( 'x', 31 ) . ' ', str_repeat( 'x', 31 ) . 'é' ) as $bad ) {
			$target['secret'] = $bad;
			$this->assert_no_post( -1, 'weak or invalid header secret' );
		}
		$target['secret'] = str_repeat( 'x', 32 );
		self::assertSame( 200, PowerAutomate::send( $this->job, $this->config )['status'] );
	}

	public function test_truthy_deployment_constant_cannot_enable_production(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', 1 );
		$this->job = $this->production_job();
		$this->assert_no_post( -1, 'integer constant' );
	}

	public function test_secret_cannot_be_reused_by_an_inactive_id_in_the_same_environment(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$production = $this->production_job();
		foreach ( array( $this->job, $production ) as $job ) {
			$this->job = $job;
			$settings = &$this->config['environments'][ $job['environment'] ];
			$target = $settings['sharepoint_destinations'][ $job['destination'] ];
			$settings['sharepoint_destinations'] = array(
				'42' => $target,
				'042' => array( 'url' => 'https://other.example.test/', 'secret' => $target['secret'] ),
			);
			$this->job['destination'] = '42';
			$settings['sharepoint']['destination'] = '42';
			$this->assert_no_post( -1, $job['environment'] . ' shared secret' );
			$settings['sharepoint_destinations']['042']['secret'] = 'distinct-' . $target['secret'];
			self::assertSame( 200, PowerAutomate::send( $this->job, $this->config )['status'] );
			self::$calls = array();
			$settings['sharepoint']['destination'] = $job['destination'];
			$settings['sharepoint_destinations'] = array( $job['destination'] => $target );
		}
	}

	public function test_reuse_in_either_allowlist_blocks_both_environments_even_if_inactive(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$sandbox = $this->job;
		$production = $this->production_job();
		$original = $this->config;
		foreach ( array( $sandbox, $production ) as $job ) {
			$this->job = $job;
			$env = $job['environment'];
			$other = 'sandbox' === $env ? 'production' : 'sandbox';
			$id = $job['destination'];
			$target = $original['environments'][ $env ]['sharepoint_destinations'][ $id ];
			$rotated = 'https://FLOW.example.test' . parse_url( $target['url'], PHP_URL_PATH ) . '/?sig=rotated';
			foreach ( array(
				array( $id, 'https://other.example.test/', 'distinct' ),
				array( 'unused', 'https://other.example.test/', $target['secret'] ),
				array( 'unused', $target['url'], 'distinct' ),
				array( 'unused', $rotated, 'distinct' ),
				array( 'unused', str_replace( '/triggers/', '/old/../%74riggers/', $rotated ), 'distinct' ),
			) as list( $key, $url, $secret ) ) {
				$this->config = $original;
				$this->config['environments'][ $other ]['sharepoint']['state'] = 'off';
				$this->config['environments'][ $other ]['sharepoint_destinations'][ $key ] = compact( 'url', 'secret' );
				$this->assert_no_post( -1, $env . ' shared target' );
			}
		}
		$this->config = $original;
		$this->config['environments']['sandbox']['sharepoint_destinations']['alias'] =
			array( 'url' => 'https://alias.example.test/api/workflows/ABC/triggers/manual/run', 'secret' => 'distinct' );
		$this->assert_no_post( -1, 'same workflow ID' );
	}

	public function test_production_rejects_missing_or_invalid_obligation_and_wrong_environment(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$this->job = $this->production_job();
		$event = json_decode( $this->job['payload'], true );
		foreach ( array( null, '', 'e61cd3b3-2a63-345b-b527-b98fadb54792', $event['request_id'] . "\n", array() ) as $bad ) {
			$this->job['payload'] = json_encode( array( 'request_id' => $bad ) + $event );
			$this->assert_no_post( -1, 'invalid request' );
		}
		$this->job['payload'] = json_encode( array( 'environment' => 'sandbox' ) + $event );
		$this->assert_no_post( -1, 'sandbox payload' );
		unset( $event['request_id'] );
		$this->job['payload'] = json_encode( $event );
		$this->assert_no_post( -1, 'missing request' );
	}

	public function test_malformed_destination_maps_cannot_authorize_a_route(): void {
		define( 'ONZ_PAYMENTS_PRODUCTION_SHAREPOINT', true );
		$this->job = $this->production_job();
		$original = $this->config;
		foreach ( array( 'sandbox', 'production' ) as $environment ) {
			foreach ( array( 'invalid', array( 'invalid' ), new \stdClass(), array( new \stdClass() ) ) as $targets ) {
				$this->config = $original;
				$this->config['environments'][ $environment ]['sharepoint_destinations'] = $targets;
				$this->assert_no_post( -1, 'invalid destination map' );
			}
		}
	}

	public function test_off_and_paused_defer_but_invalid_state_blocks(): void {
		$module = &$this->config['environments']['sandbox']['sharepoint'];
		foreach ( array( 'off', 'paused' ) as $state ) {
			$module['state'] = $state;
			$this->assert_no_post( -2, $state );
		}
		$module['state'] = 'typo';
		$this->assert_no_post( -1, 'invalid' );
		unset( $module['state'] );
		$this->assert_no_post( -2, 'missing state' );
		unset( $this->config['environments']['sandbox']['sharepoint'] );
		$this->assert_no_post( -2, 'missing module' );
	}

	public function test_production_and_binding_changes_block_even_with_an_allowlisted_receiver(): void {
		$this->config['environments']['production'] = $this->config['environments']['sandbox'];
		$this->config['sources']['invoice']['environment'] = 'production';
		$this->job['environment'] = 'production';
		$this->job['payload'] = str_replace( 'sandbox', 'production', $this->job['payload'] );
		$this->assert_no_post( -1, 'production' );
		unset( $this->config['environments']['production'] );
		$this->job['environment'] = 'sandbox';
		$this->job['payload'] = str_replace( 'production', 'sandbox', $this->job['payload'] );
		$this->assert_no_post( -1, 'wrong source environment' );
		$this->config['sources']['invoice'] = array( 'environment' => 'sandbox', 'transport' => 'php' );
		$this->assert_no_post( -1, 'local source' );
		$this->config['sources']['invoice']['transport'] = 'rest';
		$this->job['source'] = 'other';
		$this->assert_no_post( -1, 'different original request' );
		$this->job['source'] = 'invoice';
		$this->job['destination'] = 'old';
		$this->assert_no_post( -1, 'receiver changed' );
		$this->job['destination'] = 'inbox';
		$settings = &$this->config['environments']['sandbox'];
		$settings['sharepoint_destinations']['other'] = $settings['sharepoint_destinations']['inbox'];
		unset( $settings['sharepoint_destinations']['inbox'] );
		$this->assert_no_post( -1, 'no fallback to other destination or environment' );
	}

	public function test_invalid_secrets_cannot_be_sent_as_http_headers(): void {
		foreach ( array( null, '', '  ', "a\r\nX-Injected: yes", "a\0b", array() ) as $secret ) {
			$this->config['environments']['sandbox']['sharepoint_destinations']['inbox']['secret'] = $secret;
			$this->assert_no_post( -1, 'unsafe secret' );
		}
	}

	public function test_unsafe_endpoints_never_reach_transport(): void {
		$urls = array(
			'http://flow.example.test', 'https://user:pass@flow.example.test', 'https://flow.example.test:8080',
			'https://flow.example.test/#fragment', "https://flow.example.test/\r\n", 'https://flow.example.test\@evil.test/',
			'https://127.0.0.1/', 'https://169.254.169.254/', 'https://[::1]/', 'https://2130706433/',
			'https://127.1/', 'https://localhost/', 'https://example.localhost/', 'https://flow.example.test:0/',
		);
		foreach ( $urls as $url ) {
			$this->config['environments']['sandbox']['sharepoint_destinations']['inbox']['url'] = $url;
			$this->assert_no_post( -1, $url );
		}
		self::$wordpress_allows = false;
		$this->config['environments']['sandbox']['sharepoint_destinations']['inbox']['url'] = self::URL;
		$this->assert_no_post( -1, 'WordPress rejected URL' );
	}

	public function test_one_nonpublic_answer_blocks_the_entire_host(): void {
		$public = self::$records;
		foreach ( array( '10.0.0.1', '192.0.2.1', '224.0.0.1', '169.254.169.254', '127.0.0.1', '100.64.1.1',
			'192.88.99.1', '::1', 'fd00::1', '::ffff:127.0.0.1', 'ff02::1', '2001:db8::1',
			'64:ff9b::a00:1', '64:ff9b:1::1', '3fff::1' ) as $address ) {
			self::$records = $public;
			self::$records[] = array( str_contains( $address, ':' ) ? 'ipv6' : 'ip' => $address );
			$this->assert_no_post( -1, $address );
		}
		foreach ( array( false, array(), array( array( 'type' => 'CNAME' ) ) ) as $failure ) {
			self::$records = $failure;
			$this->assert_no_post( 0, 'unresolved host' );
		}
	}

	public function test_payload_must_be_one_unambiguous_complete_event(): void {
		$json = $this->job['payload'];
		foreach ( array( null, array(), '{', '[]', '{}', 'null', '{"environment":"production",' . substr( $json, 1 ) ) as $bad ) {
			$this->job['payload'] = $bad;
			$this->assert_no_post( -1, 'malformed or duplicate key' );
		}
		$event = json_decode( $json, true );
		foreach ( array_keys( $event ) as $field ) {
			$partial = $event;
			unset( $partial[ $field ] );
			$this->job['payload'] = json_encode( $partial );
			$this->assert_no_post( -1, 'missing ' . $field );
		}
	}

	public function test_wrong_identity_or_invalid_field_blocks_without_rewriting(): void {
		$event = json_decode( $this->job['payload'], true );
		$invalid = array(
			'schema_version' => '1', 'type' => 'payment.refunded', 'event_id' => $event['payment_id'],
			'payment_id' => 'bad', 'environment' => 'production', 'merchant_order' => 123,
			'reference' => ' ', 'amount_cents' => '123445', 'currency' => 'USD', 'authorization_code' => 1234,
			'verified_at' => '2026-02-31T12:00:00Z', 'paid_at' => '2026-12-01T11:00:00',
			'customer_comment' => null, 'email' => 'private@example.test', 'source' => 'invoice',
		);
		foreach ( $invalid as $key => $value ) {
			$this->job['payload'] = json_encode( array( $key => $value ) + $event );
			$this->assert_no_post( -1, $key );
		}
		$this->job['payload'] = json_encode( array( 'amount_cents' => 0 ) + $event );
		$this->assert_no_post( -1, 'zero' );
		$this->job['event_id'] = 'bad';
		$this->job['payload'] = json_encode( array( 'event_id' => 'bad' ) + $event );
		$this->assert_no_post( -1, 'matching malformed ID' );
	}

	public function test_optional_fields_require_current_authorization_and_original_source(): void {
		$event = json_decode( $this->job['payload'], true ) + array(
			'source' => 'invoice', 'provider' => 'redsys', 'provider_transaction_id' => null,
			'request_id' => 'e61cd3b3-2a63-445b-b527-b98fadb54792', 'source_request_id' => 'inv-1',
			'attempt_id' => '03d69e28-f8a9-4eba-ba94-cbbbcac2c621',
		);
		$event['customer_comment'] = "=Å\n\"event_id\": 1";
		$event['paid_at'] = null;
		$event['authorization_code'] = null;
		$event['amount_cents'] = 1;
		$this->job['payload'] = json_encode( $event, JSON_UNESCAPED_UNICODE );
		$this->assert_no_post( -1, 'allowlist narrowed' );
		$this->config['environments']['sandbox']['sharepoint']['fields'] = array_keys( $event );
		foreach ( array( 'source' => 'other', 'request_id' => null, 'attempt_id' => 'bad', 'provider' => array(),
			'source_request_id' => '', 'provider_transaction_id' => array() ) as $key => $value ) {
			$this->job['payload'] = json_encode( array( $key => $value ) + $event );
			$this->assert_no_post( -1, $key );
		}
		$this->job['payload'] = json_encode( $event, JSON_UNESCAPED_UNICODE );
		self::assertSame( 200, PowerAutomate::send( $this->job, $this->config )['status'] );
		self::assertSame( $this->job['payload'], self::$calls[0][1]['body'] );
	}

	public function test_transport_failures_are_sanitized_and_retries_send_identical_bytes(): void {
		$accepted = self::$response;
		foreach ( array( (object) array( 'errors' => array( 'http_request_failed' => array( self::URL ) ) ),
			array( 'response' => array( 'code' => '200 invalid' ) ), new \RuntimeException( self::URL ) ) as $error ) {
			self::$response = $error;
			self::assertSame( array( 'status' => 0, 'retry_after' => null ), PowerAutomate::send( $this->job, $this->config ) );
		}
		self::$response = $accepted;
		self::assertSame( 200, PowerAutomate::send( $this->job, $this->config )['status'] );
		self::assertCount( 4, self::$calls );
		foreach ( self::$calls as $call ) {
			self::assertSame( $this->job['payload'], $call[1]['body'] );
		}
	}

	public function test_http_status_is_preserved_for_retry_policy(): void {
		foreach ( array( 202, 302, 401, 409, 429, 500, 503 ) as $status ) {
			self::$response['response']['code'] = $status;
			self::$response['headers']['location'] = 'https://other.example.test/';
			self::assertSame( array( 'status' => $status, 'retry_after' => null ), PowerAutomate::send( $this->job, $this->config ) );
		}
		self::assertCount( 7, self::$calls );
	}

	public function test_retry_after_seconds_and_http_dates(): void {
		self::$response['response']['code'] = 429;
		foreach ( array(
			array( ' 0120 ', 120 ), array( '0', 0 ), array( '999999999999999999999999', PHP_INT_MAX ),
			array( 'Sun, 13 Dec 2026 13:15:00 GMT', 900 ), array( 'Sun, 13 Dec 2026 12:59:59 GMT', 0 ),
			array( 'Sun, 32 Dec 2026 13:15:00 GMT', null ), array( 'tomorrow', null ), array( '-2', null ),
			array( '1.5', null ), array( array( '1', '30' ), null ), array( "10\0", null ),
		) as list( $header, $expected ) ) {
			self::$response['headers']['retry-after'] = $header;
			self::assertSame( array( 'status' => 429, 'retry_after' => $expected ), PowerAutomate::send( $this->job, $this->config ) );
		}
	}
}
