<?php
use Onzite\Payments\Checkout\Page;
use Onzite\Payments\Delivery\Outbox;
use Onzite\Payments\Delivery\SharePointConfig;
use Onzite\Payments\Admin\DeliveryRecovery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/verification-fixture.php';

final class DeliveryTest extends TestCase {
	use VerificationRace;

	private string $request;
	private array $sale;
	private int $http = 0;

	protected function setUp(): void {
		verification_fixture();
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

	private function checkout( string $comment = '' ): void {
		global $wpdb;
		$terms = registration_terms();
		$this->request = registration_post( $terms )->get_data()['request_id'];
		$url = registration_config()['checkout_url'];
		$cookie = Page::resolve( 'GET', true, array( 'token' => $terms['access']['token'] ), array(), $url )['cookie'];
		$jar = array( $cookie['name'] => $cookie['value'] );
		$query = array( 'r' => $this->request );
		$view = Page::resolve( 'GET', true, $query, $jar, $url )['view'];
		$result = Page::resolve( 'POST', true, $query, $jar, $url, array(
			'submission' => $view['submission'], 'ack' => '1', 'email' => 'payer@example.test', 'comment' => $comment,
		) );
		self::assertArrayHasKey( 'handoff', $result );
		$order = $wpdb->get_var( $wpdb->prepare( 'SELECT merchant_order FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_attempts', $this->request ) );
		$this->sale = array( 'Ds_Order' => $order, 'Ds_MerchantCode' => '999000123', 'Ds_Terminal' => '001',
			'Ds_Amount' => '1250', 'Ds_Currency' => '978', 'Ds_TransactionType' => '0', 'Ds_Response' => '0099' );
	}

	private function rows(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT a.state, e.event_id, p.payment_id, d.destination, d.environment, d.payload, l.event_id AS local_event
			FROM %i a LEFT JOIN %i p USING (attempt_id) LEFT JOIN %i e USING (payment_id)
			LEFT JOIN %i d ON d.event_id = e.event_id LEFT JOIN %i l ON l.event_id = e.event_id WHERE a.request_id = %s',
			$wpdb->prefix . 'onz_payments_attempts', $wpdb->prefix . 'onz_payments_payments', $wpdb->prefix . 'onz_payments_events',
			$wpdb->prefix . 'onz_payments_deliveries', $wpdb->prefix . 'onz_payments_local_actions', $this->request
		), ARRAY_A );
	}

	private function screen( array $params = array() ): string {
		$before = $_GET;
		$_GET = $params;
		ob_start();
		try {
			\Onzite\Payments\Admin\Settings::render();
			return ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $before;
		}
	}

	public function test_history_scopes_and_escapes_attempts(): void {
		global $wpdb;
		$this->checkout( 'private note' );
		$wpdb->update( $wpdb->prefix . 'onz_payments_attempts', array( 'reference' => 'Trip_123 <b>' ), array( 'request_id' => $this->request ) );
		self::assertSame( '', $this->screen() );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		$order = $this->sale['Ds_Order'];
		$list = $this->screen( array( 'q' => 'Trip_123', 'state' => 'pending' ) );
		self::assertStringContainsString( 'Trip_123 &lt;b&gt;', $list );
		self::assertStringContainsString( $order, $list );
		self::assertStringNotContainsString( $order, $this->screen( array( 'q' => 'Trip_12_' ) ) );
		self::assertStringNotContainsString( $order, $this->screen( array( 'state' => 'verified' ) ) );
		self::assertStringNotContainsString( $order, $this->screen( array( 'environment' => 'production' ) ) );
		self::assertStringNotContainsString( 'payer@example.test', $list );
		self::assertStringContainsString( 'Pending', $this->screen( array( 'q' => array(), 'environment' => array() ) ) );
	}

	public function test_receipt_detail_and_queue_hide_private_fields(): void {
		global $wpdb;
		sharepoint_fixture( 'paused' );
		$this->checkout( 'private note' );
		verification_post( verification_fields( $this->sale + array( 'Ds_AuthorisationCode' => '123456' ) ) );
		$row = $this->rows()[0];
		$attempt = $wpdb->get_var( $wpdb->prepare( 'SELECT attempt_id FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_attempts', $this->request ) );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertStringContainsString( $attempt, $this->screen( array( 'q' => $row['payment_id'] ) ) );
		$params = array( 'attempt' => $attempt );
		$detail = $this->screen( $params );
		foreach ( array( $row['payment_id'], 'Paid at', 'Verified at', '12.50', '123456' ) as $value ) {
			self::assertStringContainsString( $value, $detail );
		}
		self::assertStringNotContainsString( $row['payment_id'], $this->screen( $params + array( 'environment' => 'production' ) ) );
		// Earlier test runs leave queued events in this shared fixture. Follow the oldest-first queue.
		$page = 1;
		do {
			$queue = $this->screen( array( 'tab' => 'sharepoint', 'paged' => (string) $page++ ) );
		} while ( ! str_contains( $queue, $row['event_id'] ) && str_contains( $queue, '>Next</a>' ) );
		self::assertStringContainsString( $row['event_id'], $queue );
		self::assertStringContainsString( 'Paused', $queue );
		self::assertStringContainsString( '>Payment delivery</a>', $queue );
		self::assertStringContainsString( '<h2>SharePoint delivery</h2>', $queue );
		foreach ( array( 'private note', 'payer@example.test', 'synthetic1234567' ) as $private ) {
			self::assertStringNotContainsString( $private, $queue . $detail );
		}
	}

	public static function states(): array {
		return array( array( 'enabled', "=Å\n& 15%" ), array( 'paused', '' ) );
	}

	#[DataProvider( 'states' )]
	public function test_freezes_one_destination_on_verified_sale( string $state, string $comment ): void {
		sharepoint_fixture( $state );
		$this->checkout( $comment );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['payment_timezone'] = 'Europe/Madrid';
		$this->sale += array( 'Ds_Date' => '10%2F07%2F2026', 'Ds_Hour' => '12%3A15' );
		self::assertSame( 200, verification_post( verification_fields( array( 'Ds_Response' => '9915' ) + $this->sale ) )->get_status() );
		self::assertNull( $this->rows()[0]['destination'] );
		$fields = verification_fields( $this->sale );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		$rows = $this->rows();
		self::assertCount( 1, $rows );
		$row = $rows[0];
		self::assertSame( 'fixture-a', $row['destination'] );
		self::assertSame( 'sandbox', $row['environment'] );
		self::assertNull( $row['local_event'] );
		$body = json_decode( $row['payload'], true, 16, JSON_THROW_ON_ERROR );
		self::assertSame( $row['event_id'], $body['event_id'] );
		self::assertSame( $row['payment_id'], $body['payment_id'] );
		self::assertSame( $comment, $body['customer_comment'] );
		self::assertSame( '2026-07-10T10:15:00Z', $body['paid_at'] );
		self::assertArrayHasKey( 'authorization_code', $body );
		self::assertNull( $body['authorization_code'] );
		self::assertSame( 1250, $body['amount_cents'] );
		self::assertStringStartsWith( '0012', $body['merchant_order'] );
		self::assertSame( $this->sale['Ds_Order'], $body['merchant_order'] );
		self::assertArrayNotHasKey( 'email', $body );
		self::assertArrayNotHasKey( 'attempt_id', $body );
		self::assertSame( 'enabled' === $state, Outbox::can_send( 'sandbox', 'fixture-a', registration_config() ) );
		sharepoint_fixture( 'off' );
		self::assertFalse( Outbox::can_send( 'sandbox', 'fixture-a', registration_config() ) );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		sharepoint_fixture( 'enabled', 'fixture-b' );
		self::assertFalse( Outbox::can_send( 'sandbox', 'fixture-a', registration_config() ) );
		self::assertSame( 200, verification_post( verification_fields( array( 'Ds_Response' => '0000' ) + $this->sale ) )->get_status() );
		self::assertSame( $rows, $this->rows() );
		sharepoint_fixture( 'enabled' );
		self::assertTrue( Outbox::can_send( 'sandbox', 'fixture-a', registration_config() ) );
		self::assertSame( $rows, $this->rows() );
	}

	public function test_default_off_is_environment_specific_and_never_backfills(): void {
		sharepoint_fixture( 'enabled', 'fixture-b', 'production' );
		$this->checkout();
		$fields = verification_fields( $this->sale );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		self::assertSame( 'verified', $this->rows()[0]['state'] );
		self::assertNull( $this->problem( $this->rows()[0]['event_id'] ) );
		sharepoint_fixture( 'enabled' );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		self::assertNull( $this->rows()[0]['destination'] );
	}

	public function test_concurrent_callbacks_commit_one_delivery(): void {
		sharepoint_fixture( 'enabled' );
		$this->checkout();
		self::race_sale( $this->sale, 'sharepoint' );
		$rows = $this->rows();
		self::assertCount( 1, $rows );
		self::assertSame( 'fixture-a', $rows[0]['destination'] );
	}

	public static function selection_changes(): array {
		$off = array( 'state' => 'off', 'destination' => '' );
		$enabled = array( 'state' => 'enabled', 'destination' => 'original' );
		$paused = array( 'state' => 'paused', 'destination' => 'alternate' );
		return array(
			'off to paused' => array( 'off', $off, $paused, 'alternate' ),
			'enabled to off' => array( 'enabled', $enabled, $off, null ),
			'first selection' => array( 'off', null, $paused, 'alternate' ),
			'removed override restores enabled' => array( 'enabled', $off, null, 'original' ),
			'removed override restores off' => array( 'off', $enabled, null, null ),
			'corrupt state' => array( 'enabled', $enabled, array( 'state' => 'typo', 'destination' => 'alternate' ), null, 'alternate' ),
			'missing target' => array( 'off', $off, array( 'state' => 'paused', 'destination' => 'removed' ), null, 'removed' ),
			'malformed bytes' => array( 'enabled', $enabled, 'a:2:{bad', null, '' ),
			'noncanonical off' => array( 'enabled', $enabled, serialize( $off ) . 'junk', null, '' ),
			'noncanonical paused' => array( 'enabled', $enabled, serialize( $paused ) . 'junk', null, 'alternate' ),
		);
	}

	#[DataProvider( 'selection_changes' )]
	public function test_verification_pins_the_committed_selection( string $default, ?array $cached, mixed $live, ?string $destination, ?string $error_id = null ): void {
		global $wpdb;
		sharepoint_fixture( $default, 'original' );
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations'] = array(
			'original' => array( 'url' => 'https://flow.example.test/original', 'secret' => 'fixture-original' ),
			'alternate' => array( 'url' => 'https://flow.example.test/alternate', 'secret' => 'fixture-alternate' ),
		);
		$this->checkout( 'private note' );
		$fields = verification_fields( $this->sale );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$key = array( 'option_name' => SharePointConfig::OPTION );
		$hook = ( null === $cached ? 'default_option_' : 'option_' ) . SharePointConfig::OPTION;
		$writes = 0;
		// Commit on a separate connection after WordPress has read the old value.
		$change = static function ( $value ) use ( $wpdb, $other, $key, $live, $cached, &$writes ) {
			if ( 0 === $writes ) {
				$data = array( 'option_value' => is_array( $live ) ? serialize( $live ) : $live );
				$writes = match ( true ) {
					null === $live   => $other->delete( $wpdb->options, $key ),
					null === $cached => $other->insert( $wpdb->options, $key + $data ),
					default          => $other->update( $wpdb->options, $data, $key ),
				};
			}
			return $value;
		};
		try {
			if ( null !== $cached ) {
				self::assertTrue( add_option( SharePointConfig::OPTION, $cached ) );
			}
			add_filter( $hook, $change );
			self::assertSame( 200, verification_post( $fields )->get_status() );
			self::assertSame( 1, $writes );
			$rows = $this->rows();
			self::assertCount( 1, $rows );
			$row = $rows[0];
			self::assertSame( 'verified', $row['state'] );
			self::assertSame( $destination, $row['destination'] );
			$problem = $this->problem( $row['event_id'] );
			if ( null === $error_id ) {
				self::assertNull( $problem );
			} else {
				self::assertNotNull( $problem );
				self::assertSame( 'invalid state', $problem['reason'] );
				self::assertSame( '' === $error_id ? null : $error_id, $problem['destination'] );
			}
			remove_filter( $hook, $change );
			$other->delete( $wpdb->options, $key );
			self::assertSame( 200, verification_post( $fields )->get_status() );
			self::assertSame( $rows, $this->rows() );
			self::assertSame( $problem, $this->problem( $row['event_id'] ) );
		} finally {
			remove_filter( $hook, $change );
			$other->delete( $wpdb->options, $key );
			$other->close();
			wp_cache_delete( SharePointConfig::OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	public static function excluded(): array {
		return array(
			'off' => array( array( 'state' => 'off' ) ),
			'default' => array( array( 'state' => 'default' ) ),
			'unknown state' => array( array( 'state' => 'active' ) ),
			'other REST source' => array( array( 'source' => 'another' ) ),
			'other REST source with invalid state' => array( array( 'source' => 'another', 'state' => 'typo' ) ),
			'PHP source' => array( array( 'source' => 'local' ) ),
			'URL as ID' => array( array( 'destination' => 'https://example.test/' ) ),
			'incomplete fields' => array( array( 'fields' => array( 'event_id' ) ) ),
		);
	}

	#[DataProvider( 'excluded' )]
	public function test_ineligible_module_leaves_receipt_intact( array $changes ): void {
		sharepoint_fixture( 'enabled' );
		$this->checkout();
		$config = &$GLOBALS['registration_config'];
		$config['sources']['another'] = $config['sources']['invoice'];
		$config['environments']['sandbox']['sharepoint'] = $changes + $config['environments']['sandbox']['sharepoint'];
		if ( 'default' === ( $changes['state'] ?? null ) ) {
			unset( $config['environments']['sandbox']['sharepoint']['state'] );
		}
		self::assertSame( 200, verification_post( verification_fields( $this->sale ) )->get_status() );
		$row = $this->rows()[0];
		self::assertSame( 'verified', $row['state'] );
		self::assertNotEmpty( $row['event_id'] );
		self::assertNull( $row['destination'] );
		if ( in_array( $changes['state'] ?? '', array( 'default', 'off' ), true ) || 'another' === ( $changes['source'] ?? null ) ) {
			self::assertNull( $this->problem( $row['event_id'] ) );
		}
	}

	private function problem( string $event ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s',
			$wpdb->prefix . 'onz_payments_delivery_errors', $event ), ARRAY_A );
	}

	public static function broken(): array {
		return array(
			'invalid state' => array( array( 'state' => 'typo' ) ),
			'null state' => array( array( 'state' => null ) ),
			'missing source' => array( array( 'source' => null ) ),
			'PHP binding' => array( array( 'source' => 'local' ) ),
			'wrong environment' => array( array( 'source' => 'other-environment' ) ),
			'unauthorized field' => array( array( 'fields' => array( 'email' ) ) ),
			'bad destination' => array( array( 'destination' => 'https://example.test/secret' ) ),
			'paused without fields' => array( array( 'state' => 'paused', 'fields' => null ) ),
			'missing authorization code' => array( array( 'fields' => array( 'schema_version', 'type', 'event_id',
				'payment_id', 'merchant_order', 'environment', 'reference', 'amount_cents', 'currency', 'paid_at', 'verified_at', 'customer_comment' ) ) ),
		);
	}

	#[DataProvider( 'broken' )]
	public function test_explicit_recovery_of_original_event( array $changes ): void {
		sharepoint_fixture( 'enabled' );
		$this->checkout( 'private note' );
		$GLOBALS['registration_config']['environments']['sandbox']['redsys']['payment_timezone'] = 'UTC';
		$this->sale += array( 'Ds_Date' => '01/04/2026', 'Ds_Hour' => '12:15' );
		$GLOBALS['registration_config']['sources']['other-environment'] = array( 'transport' => 'rest', 'environment' => 'production' );
		$module = &$GLOBALS['registration_config']['environments']['sandbox']['sharepoint'];
		if ( array( 'email' ) === ( $changes['fields'] ?? null ) ) {
			$changes['fields'] = array_merge( $module['fields'], $changes['fields'] );
		}
		$module = $changes + $module;
		$fields = verification_fields( array( 'Ds_AuthorisationCode' => '001234' ) + $this->sale );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		$row = $this->rows()[0];
		$id = $row['event_id'];
		self::assertSame( 'verified', $row['state'] );
		self::assertNull( $row['destination'] );
		self::assertNotNull( $this->problem( $id ) );
		self::assertStringNotContainsString( 'secret', wp_json_encode( $this->problem( $id ) ) );
		sharepoint_fixture( 'paused' );
		self::assertSame( 200, verification_post( $fields )->get_status() );
		self::assertSame( $row, $this->rows()[0] );
		ob_start();
		DeliveryRecovery::notice();
		DeliveryRecovery::render();
		self::assertSame( '', ob_get_clean() );
		$admin = (int) get_user_by( 'login', 'fixture-admin' )->ID;
		wp_set_current_user( $admin );
		self::assertNotFalse( has_action( 'admin_post_onz_payments_recover_delivery', array( DeliveryRecovery::class, 'post' ) ) );
		if ( 'fixture-a' === $this->problem( $id )['destination'] ) {
			sharepoint_fixture( 'enabled', 'fixture-b' );
			ob_start();
			DeliveryRecovery::render();
			self::assertStringNotContainsString( 'nonce_' . $id, ob_get_clean() );
			sharepoint_fixture( 'paused' );
		}
		ob_start();
		DeliveryRecovery::notice();
		self::assertStringContainsString( 'Review affected events', ob_get_clean() );
		ob_start();
		DeliveryRecovery::render();
		$html = ob_get_clean();
		self::assertStringContainsString( 'SharePoint', $html );
		self::assertStringContainsString( 'fixture-a', $html );
		self::assertStringContainsString( 'Invoice 1</a>', $html );
		self::assertStringNotContainsString( $id, $this->screen( array( 'tab' => 'sharepoint', 'environment' => 'production' ) ) );
		self::assertStringNotContainsString( 'private note', $html );
		self::assertSame( 1, preg_match( '/name="nonce_' . $id . '" value="([^"]+)"/', $html, $matches ) );
		$nonce = $matches[1];
		wp_set_current_user( 0 );
		self::assertFalse( DeliveryRecovery::recover( $id, $nonce ) );
		wp_set_current_user( $admin );
		self::assertFalse( DeliveryRecovery::recover( $id, 'invalid' ) );
		$valid = $module;
		foreach ( array( array( 'state' => 'off' ), array( 'source' => 'local' ), array( 'destination' => 'fixture-b' ),
			array( 'fields' => array() ), array( 'fields' => array_merge( $valid['fields'], array( 'source' ) ) ) ) as $change ) {
			$module = $change + $valid;
			self::assertFalse( DeliveryRecovery::recover( $id, $nonce ) );
		}
		$module = $valid;
		$GLOBALS['registration_config']['sources']['invoice']['environment'] = 'production';
		self::assertFalse( DeliveryRecovery::recover( $id, $nonce ) );
		$GLOBALS['registration_config']['sources']['invoice']['environment'] = 'sandbox';
		self::assertTrue( DeliveryRecovery::recover( $id, $nonce ) );
		self::assertFalse( DeliveryRecovery::recover( $id, $nonce ) );
		self::assertSame( $admin, (int) $this->problem( $id )['recovered_by'] );
		ob_start();
		DeliveryRecovery::render();
		self::assertStringNotContainsString( $id, ob_get_clean() );
		self::assertCount( 1, $this->rows() );
		$body = json_decode( $this->rows()[0]['payload'], true, 16, JSON_THROW_ON_ERROR );
		self::assertSame( $id, $body['event_id'] );
		self::assertSame( $row['payment_id'], $body['payment_id'] );
		self::assertSame( 'private note', $body['customer_comment'] );
		self::assertSame( '001234', $body['authorization_code'] );
		self::assertSame( '2026-04-01T12:15:00Z', $body['paid_at'] );
		self::assertSame( $this->sale['Ds_Order'], $body['merchant_order'] );
	}

	public function test_recovery_rejects_an_off_selection_committed_by_another_request(): void {
		global $wpdb;
		sharepoint_fixture( 'typo' );
		$this->checkout();
		self::assertSame( 200, verification_post( verification_fields( $this->sale ) )->get_status() );
		$id = $this->rows()[0]['event_id'];
		sharepoint_fixture( 'enabled' );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		ob_start();
		DeliveryRecovery::render();
		self::assertSame( 1, preg_match( '/name="nonce_' . $id . '" value="([^"]+)"/', ob_get_clean(), $matches ) );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			// A first staff selection overrides the deployment default cached by this request.
			self::assertSame( 1, $other->insert( $wpdb->options, array( 'option_name' => SharePointConfig::OPTION,
				'option_value' => maybe_serialize( array( 'state' => 'off', 'destination' => '' ) ) ) ) );
			self::assertFalse( DeliveryRecovery::recover( $id, $matches[1] ) );
			self::assertNull( $this->rows()[0]['destination'] );
			self::assertNull( $this->problem( $id )['recovered_at'] );
		} finally {
			$other->delete( $wpdb->options, array( 'option_name' => SharePointConfig::OPTION ) );
			$other->close();
		}
	}

	public function test_deletion_after_nonce_review_cannot_reroute_recovery_to_the_deployment_default(): void {
		sharepoint_fixture( 'typo', 'original' );
		$this->checkout();
		self::assertSame( 200, verification_post( verification_fields( $this->sale ) )->get_status() );
		$id = $this->rows()[0]['event_id'];
		self::assertSame( 'original', $this->problem( $id )['destination'] );
		sharepoint_fixture( 'enabled', 'different' );
		$GLOBALS['registration_config']['environments']['sandbox']['sharepoint_destinations']['original'] =
			array( 'url' => 'https://flow.example.test/original', 'secret' => 'fixture-original' );
		wp_set_current_user( username_exists( 'fixture-admin' ) );
		self::assertTrue( add_option( SharePointConfig::OPTION, array( 'state' => 'paused', 'destination' => 'original' ) ) );
		$hook = 'option_' . SharePointConfig::OPTION;
		$delete = static function ( $selection ) {
			// A second request removed the override and invalidated the cache after this read.
			delete_option( SharePointConfig::OPTION );
			return $selection;
		};
		try {
			ob_start();
			DeliveryRecovery::render();
			self::assertSame( 1, preg_match( '/name="nonce_' . $id . '" value="([^"]+)"/', ob_get_clean(), $matches ) );
			add_filter( $hook, $delete );
			self::assertFalse( DeliveryRecovery::recover( $id, $matches[1] ) );
			self::assertNull( $this->rows()[0]['destination'] );
			self::assertNull( $this->problem( $id )['recovered_at'] );
		} finally {
			remove_filter( $hook, $delete );
			delete_option( SharePointConfig::OPTION );
		}
	}

	public function test_failed_recovery_is_retryable_without_orphan_delivery(): void {
		global $wpdb;
		sharepoint_fixture( 'typo' );
		$this->checkout();
		self::assertSame( 200, verification_post( verification_fields( $this->sale ) )->get_status() );
		$id = $this->rows()[0]['event_id'];
		sharepoint_fixture( 'enabled' );
		wp_set_current_user( (int) get_user_by( 'login', 'fixture-admin' )->ID );
		ob_start();
		DeliveryRecovery::render();
		self::assertSame( 1, preg_match( '/name="nonce_' . $id . '" value="([^"]+)"/', ob_get_clean(), $matches ) );
		$trigger = 'onz_payments_fixture_' . bin2hex( random_bytes( 6 ) );
		self::assertNotFalse( $wpdb->query( $wpdb->prepare(
			"CREATE TRIGGER %i BEFORE UPDATE ON %i FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture write failure'",
			$trigger, $wpdb->prefix . 'onz_payments_delivery_errors'
		) ) );
		try {
			self::assertFalse( DeliveryRecovery::recover( $id, $matches[1] ) );
			self::assertNull( $this->rows()[0]['destination'] );
			self::assertNull( $this->problem( $id )['recovered_at'] );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER %i', $trigger ) );
		}
		self::assertTrue( DeliveryRecovery::recover( $id, $matches[1] ) );
		self::assertSame( 'fixture-a', $this->rows()[0]['destination'] );
	}

	public static function failures(): array {
		return array( array( 'deliveries', 'enabled' ), array( 'delivery_errors', 'typo' ) );
	}

	#[DataProvider( 'failures' )]
	public function test_queue_failure_rolls_back_before_acknowledgement( string $table, string $state ): void {
		global $wpdb;
		sharepoint_fixture( $state );
		$this->checkout();
		$fields = verification_fields( $this->sale );
		$trigger = 'onz_payments_fixture_' . bin2hex( random_bytes( 6 ) );
		self::assertNotFalse( $wpdb->query( $wpdb->prepare(
			"CREATE TRIGGER %i BEFORE INSERT ON %i FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture write failure'",
			$trigger, $wpdb->prefix . 'onz_payments_' . $table
		) ) );
		try {
			self::assertSame( 503, verification_post( $fields )->get_status() );
			self::assertSame( 'pending', $this->rows()[0]['state'] );
			self::assertNull( $this->rows()[0]['payment_id'] );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TRIGGER %i', $trigger ) );
		}
		self::assertSame( 200, verification_post( $fields )->get_status() );
		if ( 'enabled' === $state ) {
			self::assertSame( 'fixture-a', $this->rows()[0]['destination'] );
		} else {
			self::assertNotNull( $this->problem( $this->rows()[0]['event_id'] ) );
		}
	}
}
