<?php
use PHPUnit\Framework\TestCase;

final class RequestsTest extends TestCase {
	private $user;
	protected function setUp(): void {
		$this->user = registration_user( 'invoice-service' );
		registration_configure( $this->user );
	}

	public function test_replay_preserves_receipt_across_expiry_and_offset(): void {
		$terms = registration_terms();
		$expiry = strtotime( $terms['expires_at'] );
		$now = $expiry - 1;
		$clock = static function () use ( &$now ) { return $now; };
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			$created = registration_post( $terms );
			self::assertSame( 201, $created->get_status() );
			$receipt = $created->get_data();
			self::assertSame( array( 'request_id', 'source_request_id' ), array_keys( $receipt ) );
			self::assertSame( $terms['source_request_id'], $receipt['source_request_id'] );
			$terms['expires_at'] = gmdate( 'Y-m-d\TH:i:s', $expiry + 3600 ) . '+01:00';
			foreach ( array( $expiry - 1, $expiry, $expiry + 1 ) as $now ) {
				$replay = registration_post( $terms );
				self::assertSame( 200, $replay->get_status() );
				self::assertSame( $receipt, $replay->get_data() );
			}
			$this->error( array_merge( $terms, array( 'reference' => 'Changed' ) ), 409, 'request_conflict' );
			$fresh = registration_terms();
			$fresh['expires_at'] = $terms['expires_at'];
			$this->error( $fresh, 400, 'invalid_request' );
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
	}

	public function test_historical_unsupported_locale_replays_with_original_receipt_after_expiry(): void {
		global $wpdb;
		$terms = registration_terms();
		$terms['locale'] = 'fr-FR';
		$expiry = strtotime( $terms['expires_at'] );
		$now = $expiry - 1;
		$clock = static function () use ( &$now ) { return $now; };
		add_filter( 'onz_payments_registration_time', $clock );
		try {
			// Pre-Task-3 registration stored en for fr-FR. Its other terms and grant matched this fixture.
			$original = registration_post( array_replace( $terms, array( 'locale' => 'en' ) ) );
			self::assertSame( 201, $original->get_status() );
			$receipt = $original->get_data();
			foreach ( array( $expiry - 1, $expiry, $expiry + 1 ) as $now ) {
				$replay = registration_post( $terms );
				self::assertSame( 200, $replay->get_status() );
				self::assertSame( $receipt, $replay->get_data() );
			}
			$this->error( array_replace( $terms, array( 'total_cents' => $terms['total_cents'] + 1 ) ), 409, 'request_conflict' );
			$this->error( array_replace( $terms, array( 'locale' => 'sv-SE' ) ), 409, 'request_conflict' );
			$other_grant = registration_terms()['access'];
			$this->error( array_replace( $terms, array( 'access' => $other_grant ) ), 409, 'request_conflict' );
			self::assertSame(
				'en',
				$wpdb->get_var( $wpdb->prepare( 'SELECT locale FROM %i WHERE request_id = %s', $wpdb->prefix . 'onz_payments_requests', $receipt['request_id'] ) )
			);
		} finally {
			remove_filter( 'onz_payments_registration_time', $clock );
		}
	}

	public function test_preserved_primary_locale_remains_part_of_the_replay_terms(): void {
		$terms = registration_terms();
		$terms['locale'] = 'fr-FR';
		$original = registration_post( $terms );
		self::assertSame( 201, $original->get_status() );
		$replay = registration_post( array_replace( $terms, array( 'locale' => 'fr_CA' ) ) );
		self::assertSame( 200, $replay->get_status() );
		self::assertSame( $original->get_data(), $replay->get_data() );
		$this->error( array_replace( $terms, array( 'locale' => 'es-ES' ) ), 409, 'request_conflict' );
		$this->error( array_replace( $terms, array( 'locale' => 'en' ) ), 409, 'request_conflict' );
	}

	public function test_rejects_malformed_timestamps_and_money(): void {
		foreach ( array( '2099-01-01T10:00:00', '2099-02-29T10:00:00Z', '2099-01-01T10:00:00+24:00', '2099-01-01T10:00:00-03:99' ) as $expiry ) {
			$this->error( array_replace( registration_terms(), array( 'expires_at' => $expiry ) ), 400, 'invalid_request' );
		}
		foreach ( array( 1.0, '1250', true, 0, -1, 100000000 ) as $amount ) {
			$this->error( array_replace( registration_terms(), array( 'total_cents' => $amount ) ), 400, 'invalid_request' );
		}
		$this->error( array_replace( registration_terms(), array( 'currency' => 'USD' ) ), 400, 'invalid_request' );
		$this->error( array_replace( registration_terms(), array( 'split_count' => 2 ) ), 422, 'unsupported_collection_mode' );
		$this->error( array_replace( registration_terms(), array( 'source' => 'local' ) ), 400, 'invalid_request' );
		$GLOBALS['registration_config']['environments']['sandbox']['merchant_limit'] = 1249;
		$this->error( registration_terms(), 400, 'invalid_request' );
	}

	public function test_source_transport_and_current_identity_are_enforced(): void {
		$terms = registration_terms();
		wp_set_current_user( 0 );
		$this->error( $terms, 401, 'unauthenticated' );
		wp_set_current_user( registration_user( 'other-service' ) );
		$this->error( $terms, 403, 'forbidden' );
		wp_set_current_user( $this->user );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$this->error( $terms, 403, 'forbidden' );
		self::assertTrue( function_exists( 'onz_payments_v1_register_request' ) );
		self::assertSame( 'forbidden', onz_payments_v1_register_request( 'invoice', $terms )->get_error_code() );
		$terms['access'] = array( 'type' => 'wp_user', 'user_id' => registration_user( 'other-service' ) );
		self::assertSame( 'forbidden', onz_payments_v1_register_request( 'local', $terms )->get_error_code() );
		$terms['access']['user_id'] = $this->user;
		$receipt = onz_payments_v1_register_request( 'local', $terms );
		self::assertIsArray( $receipt );
		self::assertSame( $receipt, onz_payments_v1_register_request( 'local', $terms ) );
	}

	public function test_closed_token_replays_across_rotation_and_cannot_be_reused(): void {
		global $wpdb;
		$terms = registration_terms();
		$created = registration_post( $terms );
		self::assertSame( 201, $created->get_status() );
		$receipt = $created->get_data();
		$grants = $wpdb->prefix . 'onz_payments_request_access_grants';
		$grant = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE request_id = %s", $grants, $receipt['request_id'] ), ARRAY_A );
		self::assertSame( 'first', $grant['token_key_id'] );
		self::assertStringNotContainsString( $terms['access']['token'], wp_json_encode( $grant ) );
		$second = &$GLOBALS['registration_config']['environments']['sandbox'];
		$second['active_key'] = 'second';
		$second['keys']['second'] = random_bytes( 32 );
		$other = array_replace( $terms, array( 'source_request_id' => wp_generate_uuid4() ) );
		$this->error( $other, 409, 'request_conflict' );
		self::assertSame( 1, $wpdb->update( $grants, array( 'revoked_at' => '2026-01-01 00:00:00' ), array( 'request_id' => $receipt['request_id'] ) ) );
		$replay = registration_post( $terms );
		self::assertSame( 200, $replay->get_status() );
		self::assertSame( $receipt, $replay->get_data() );
		$this->error( $other, 409, 'request_conflict' );
		self::assertSame( '2026-01-01 00:00:00', $wpdb->get_var( $wpdb->prepare( "SELECT revoked_at FROM %i WHERE request_id = %s", $grants, $receipt['request_id'] ) ) );
		unset( $second['keys']['first'] );
		$this->error( $other, 503, 'temporarily_unavailable' );
	}

	public function test_native_application_password_and_core_route_permissions(): void {
		$password = WP_Application_Passwords::create_new_application_password( $this->user, array( 'name' => 'Disposable test' ) );
		self::assertIsArray( $password );
		$_SERVER['PHP_AUTH_USER'] = get_userdata( $this->user )->user_login;
		$_SERVER['PHP_AUTH_PW'] = $password[0];
		add_filter( 'application_password_is_api_request', '__return_true' );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		try {
			wp_set_current_user( (int) wp_validate_application_password( false ) );
			self::assertSame( $this->user, get_current_user_id() );
			self::assertSame( $password[1]['uuid'], rest_get_authenticated_app_password() );
			self::assertSame( 201, registration_post( registration_terms() )->get_status() );
			self::assertSame( 403, rest_do_request( '/wp/v2/users/me' )->get_status() );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_true' );
			WP_Application_Passwords::delete_application_password( $this->user, $password[1]['uuid'] );
			unset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] );
		}
	}

	public function test_binary_source_keys_and_schema_reinstall_preserve_receipts(): void {
		$terms = registration_terms();
		$terms['reference'] = '  Åland & invoice 100%  ';
		$terms['locale'] = 'sv-SE';
		$created = registration_post( $terms );
		self::assertSame( 201, $created->get_status() );
		\Onzite\Payments\Storage\Schema::install();
		$terms['locale'] = 'sv_SE';
		$replay = registration_post( $terms );
		self::assertSame( 200, $replay->get_status() );
		self::assertSame( $created->get_data(), $replay->get_data() );
		$other = registration_terms();
		$other['source_request_id'] = strtoupper( $terms['source_request_id'] );
		self::assertSame( 201, registration_post( $other )->get_status() );
	}

	public function test_concurrent_posts_create_one_request_and_grant(): void {
		global $wpdb;
		$terms = registration_terms();
		$workers = array();
		try {
			for ( $i = 0; $i < 2; ++$i ) {
				$process = proc_open(
					array( PHP_BINARY, dirname( __DIR__ ) . '/register-worker.php' ),
					array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ),
					$pipes
				);
				self::assertIsResource( $process );
				$workers[] = array( $process, $pipes );
				fwrite( $pipes[0], wp_json_encode( $terms ) . "\n" );
			}
			foreach ( $workers as list( , $pipes ) ) {
				self::assertSame( "ready\n", str_replace( "\r", '', fgets( $pipes[1] ) ?: '' ) );
			}
			foreach ( $workers as list( , $pipes ) ) {
				fwrite( $pipes[0], "\n" );
			}
			$responses = array();
			foreach ( $workers as list( , $pipes ) ) {
				$line = fgets( $pipes[1] );
				self::assertIsString( $line );
				$responses[] = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
			}
		} finally {
			foreach ( $workers as list( $process, $pipes ) ) {
				foreach ( $pipes as $pipe ) {
					fclose( $pipe );
				}
				proc_close( $process );
			}
		}
		$statuses = array_column( $responses, 0 );
		sort( $statuses );
		self::assertSame( array( 200, 201 ), $statuses );
		self::assertSame( $responses[0][1], $responses[1][1] );
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(r.request_id) AS requests, COUNT(g.request_id) AS grants FROM %i r LEFT JOIN %i g USING (request_id) WHERE source_request_id = %s',
				$wpdb->prefix . 'onz_payments_requests',
				$wpdb->prefix . 'onz_payments_request_access_grants',
				$terms['source_request_id']
			),
			ARRAY_A
		);
		self::assertSame( array( 'requests' => '1', 'grants' => '1' ), array_map( 'strval', $counts ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_integration_application_password_cannot_authenticate_to_xmlrpc(): void {
		define( 'XMLRPC_REQUEST', true );
		$password = WP_Application_Passwords::create_new_application_password( $this->user, array( 'name' => 'Disposable XML-RPC test' ) );
		self::assertIsArray( $password );
		try {
			$login = get_userdata( $this->user )->user_login;
			$result = wp_authenticate( $login, $password[0] );
			self::assertInstanceOf( WP_Error::class, $result );
			self::assertSame( 'forbidden', $result->get_error_code() );
		} finally {
			WP_Application_Passwords::delete_application_password( $this->user, $password[1]['uuid'] );
		}
	}

	private function error( $terms, $status, $code ): void {
		$response = registration_post( $terms );
		self::assertSame( $status, $response->get_status() );
		self::assertSame( $code, $response->get_data()['code'] );
	}
}
