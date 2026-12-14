<?php
namespace Onzite\Payments\Storage;

final class Schema {
	const VERSION = 13;

	public static function upgrade(): void {
		if ( (int) get_option( 'onz_payments_schema_version' ) < self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$requests = $wpdb->prefix . 'onz_payments_requests';
		$grants = $wpdb->prefix . 'onz_payments_access_grants';
		$attempts = $wpdb->prefix . 'onz_payments_attempts';
		$mode = $wpdb->prefix . 'onz_payments_redsys_mode';
		$recovery = $wpdb->prefix . 'onz_payments_order_recovery';
		$series = $wpdb->prefix . 'onz_payments_order_series';
		$limits = $wpdb->prefix . 'onz_payments_start_limits';
		$payments = $wpdb->prefix . 'onz_payments_payments';
		$events = $wpdb->prefix . 'onz_payments_events';
		$local_actions = $wpdb->prefix . 'onz_payments_local_actions';
		$deliveries = $wpdb->prefix . 'onz_payments_deliveries';
		$errors = $wpdb->prefix . 'onz_payments_delivery_errors';
		$evidence = $wpdb->prefix . 'onz_payments_evidence';
		// InnoDB's automatic constraint names include the full WordPress table prefix.
		$foreign_key = 'onz_payments_' . substr( hash( 'sha256', $wpdb->prefix ), 0, 24 ) . '_';

		// Leave existing requests and their original grants intact during an upgrade.
		$ddl = array(
			"CREATE TABLE IF NOT EXISTS `$requests` (
				request_id varbinary(36) NOT NULL,
				environment varbinary(16) NOT NULL,
				source varbinary(100) NOT NULL,
				source_request_id varbinary(100) NOT NULL,
				reference varchar(100) NOT NULL,
				total_cents int unsigned NOT NULL,
				currency char(3) NOT NULL,
				expires_at varchar(128) NOT NULL,
				description varchar(250) NOT NULL,
				locale varchar(8) NOT NULL,
				collection_mode varchar(8) NOT NULL,
				submission_generation int unsigned NOT NULL DEFAULT 1,
				PRIMARY KEY (request_id),
				UNIQUE KEY source_key (environment, source, source_request_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$grants` (
				request_id varbinary(36) NOT NULL,
				environment varbinary(16) NOT NULL,
				type varchar(16) NOT NULL,
				user_id bigint unsigned DEFAULT NULL,
				token_key_id varbinary(64) DEFAULT NULL,
				token_digest binary(64) DEFAULT NULL,
				revoked_at datetime DEFAULT NULL,
				PRIMARY KEY (request_id),
				UNIQUE KEY token_key (environment, token_key_id, token_digest),
				CONSTRAINT `{$foreign_key}grant_request` FOREIGN KEY (request_id) REFERENCES `$requests` (request_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$attempts` (
				order_sequence bigint unsigned NOT NULL AUTO_INCREMENT,
				attempt_id varbinary(36) NOT NULL,
				request_id varbinary(36) NOT NULL,
				generation int unsigned NOT NULL,
				payer_digest binary(64) NOT NULL,
				submission_digest binary(64) DEFAULT NULL,
				reference varchar(100) NOT NULL,
				amount_cents int unsigned NOT NULL,
				currency char(3) NOT NULL,
				locale varchar(8) NOT NULL,
				email varchar(254) NOT NULL,
				customer_comment text NOT NULL,
				acknowledgement text NOT NULL,
				created_at datetime NOT NULL,
				state varchar(24) NOT NULL,
				provider varchar(16) NOT NULL,
				environment varbinary(16) NOT NULL,
				merchant varbinary(9) NOT NULL,
				terminal varbinary(3) NOT NULL,
				key_id varbinary(64) NOT NULL,
				signature_version varbinary(24) NOT NULL,
				final_unpaid_evidence text DEFAULT NULL,
				merchant_order varbinary(12) DEFAULT NULL,
				PRIMARY KEY (order_sequence),
				UNIQUE KEY attempt_id (attempt_id),
				UNIQUE KEY request_generation (request_id, generation),
				UNIQUE KEY merchant_order (environment, merchant, merchant_order),
				CONSTRAINT `{$foreign_key}attempt_request` FOREIGN KEY (request_id) REFERENCES `$requests` (request_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$mode` (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				revision varbinary(36) NOT NULL,
				actor bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				previous_mode varbinary(16) NOT NULL,
				environment varbinary(16) NOT NULL,
				merchant varbinary(9) NOT NULL,
				terminal varbinary(3) NOT NULL,
				order_prefix varbinary(4) NOT NULL,
				binding binary(64) NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY revision (revision)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$recovery` (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				revision varbinary(36) NOT NULL,
				operation varbinary(12) NOT NULL,
				actor bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				reference varbinary(64) NOT NULL,
				environment varbinary(16) NOT NULL,
				merchant varbinary(9) NOT NULL,
				terminal varbinary(3) NOT NULL,
				order_prefix varbinary(4) NOT NULL,
				highest varbinary(12) NOT NULL,
				previous_suffix bigint unsigned NOT NULL,
				next_suffix bigint unsigned NOT NULL,
				PRIMARY KEY (id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$series` (
				environment varbinary(16) NOT NULL PRIMARY KEY,
				next_suffix bigint unsigned NOT NULL
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$limits` (
				bucket binary(64) NOT NULL,
				window_start bigint unsigned NOT NULL,
				starts int unsigned NOT NULL,
				PRIMARY KEY (bucket, window_start),
				KEY window_start (window_start)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$payments` (
				receipt_sequence bigint unsigned NOT NULL AUTO_INCREMENT,
				payment_id varbinary(36) NOT NULL,
				attempt_id varbinary(36) NOT NULL,
				sale_key varbinary(16) NOT NULL,
				authorization_code varbinary(6) DEFAULT NULL,
				paid_at datetime DEFAULT NULL,
				verified_at datetime NOT NULL,
				PRIMARY KEY (receipt_sequence),
				UNIQUE KEY payment_id (payment_id),
				UNIQUE KEY financial_sale (attempt_id, sale_key),
				CONSTRAINT `{$foreign_key}payment_attempt` FOREIGN KEY (attempt_id) REFERENCES `$attempts` (attempt_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$events` (
				event_id varbinary(36) NOT NULL PRIMARY KEY,
				payment_id varbinary(36) NOT NULL UNIQUE,
				CONSTRAINT `{$foreign_key}event_payment` FOREIGN KEY (payment_id) REFERENCES `$payments` (payment_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$local_actions` (
				event_id varbinary(36) NOT NULL PRIMARY KEY,
				environment varbinary(16) NOT NULL,
				payload text NOT NULL,
				available_at datetime DEFAULT NULL,
				attempts tinyint unsigned NOT NULL DEFAULT 0,
				lease_token varbinary(36) UNIQUE,
				KEY due (available_at, event_id),
				CONSTRAINT `{$foreign_key}action_event` FOREIGN KEY (event_id) REFERENCES `$events` (event_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$deliveries` (
				event_id varbinary(36) NOT NULL,
				environment varbinary(16) NOT NULL,
				destination varbinary(64) NOT NULL,
				payload text NOT NULL,
				available_at datetime NOT NULL,
				PRIMARY KEY (event_id, destination),
				KEY due (environment, destination, available_at, event_id),
				CONSTRAINT `{$foreign_key}delivery_event` FOREIGN KEY (event_id) REFERENCES `$events` (event_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$errors` (
				event_id varbinary(36) NOT NULL PRIMARY KEY,
				destination varbinary(64) DEFAULT NULL,
				reason varbinary(32) NOT NULL,
				created_at datetime NOT NULL,
				recovered_by bigint unsigned DEFAULT NULL,
				recovered_at datetime DEFAULT NULL,
				KEY pending (recovered_at, created_at),
				CONSTRAINT `{$foreign_key}error_event` FOREIGN KEY (event_id) REFERENCES `$events` (event_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$evidence` (
				attempt_id varbinary(36) NOT NULL,
				digest binary(64) NOT NULL,
				source varchar(24) NOT NULL,
				outcome varchar(24) NOT NULL,
				details text NOT NULL,
				observed_at datetime NOT NULL,
				PRIMARY KEY (attempt_id, digest),
				KEY review (outcome, observed_at),
				CONSTRAINT `{$foreign_key}evidence_attempt` FOREIGN KEY (attempt_id) REFERENCES `$attempts` (attempt_id)
			) ENGINE=InnoDB $charset",
		);
		foreach ( $ddl as $query ) {
			if ( false === $wpdb->query( $query ) ) {
				wp_die( esc_html__( 'Onzite Payments could not install its registration tables.', 'onzite-payments' ) );
			}
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		// One ALTER for both fresh installs and v9 upgrades. Existing event bytes and due times stay intact.
		if ( ! maybe_add_column( $deliveries, 'worker_id', $wpdb->prepare(
			"ALTER TABLE %i
				ADD state varbinary(12) NOT NULL DEFAULT 'pending',
				ADD attempts int unsigned NOT NULL DEFAULT 0,
				ADD last_status smallint unsigned DEFAULT NULL,
				ADD last_attempt_at datetime DEFAULT NULL,
				ADD locked_until datetime DEFAULT NULL,
				ADD worker_id varbinary(36) DEFAULT NULL,
				ADD KEY dispatch (environment, destination, state, available_at, event_id)", $deliveries
		) ) ) {
			wp_die( 'Onzite Payments could not upgrade its delivery table.' );
		}
		if ( ! maybe_add_column( $payments, 'paid_at', $wpdb->prepare(
			'ALTER TABLE %i ADD paid_at datetime DEFAULT NULL', $payments
		) ) ) {
			wp_die( 'Onzite Payments could not upgrade its payment table.' );
		}
		if ( ! maybe_add_column( $requests, 'submission_generation', $wpdb->prepare(
			'ALTER TABLE %i ADD submission_generation int unsigned NOT NULL DEFAULT 1', $requests
		) ) ) {
			wp_die( 'Onzite Payments could not upgrade its request table.' );
		}
		// Earlier orders have no pinned proof and continue to wait for a matched sale or reconciliation.
		if ( ! maybe_add_column( $attempts, 'final_unpaid_evidence', $wpdb->prepare(
			'ALTER TABLE %i ADD final_unpaid_evidence text DEFAULT NULL', $attempts
		) ) ) {
			wp_die( 'Onzite Payments could not upgrade its attempt table.' );
		}
		if ( ! maybe_add_column( $attempts, 'submission_digest', $wpdb->prepare(
			'ALTER TABLE %i ADD submission_digest binary(64) DEFAULT NULL', $attempts
		) ) ) {
			wp_die( 'Onzite Payments could not upgrade its attempt table.' );
		}
		$engines = $wpdb->get_col(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)', $requests, $grants, $attempts, $limits, $payments, $events, $local_actions, $deliveries, $errors, $evidence, $recovery, $mode, $series )
		);
		if ( array_fill( 0, count( $ddl ), 'InnoDB' ) !== $engines ) {
			wp_die( esc_html__( 'Onzite Payments requires InnoDB registration tables.', 'onzite-payments' ) );
		}
		// All new claims and staff transitions lock this permanent row. Never reset a pause on reinstall.
		if ( false === $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (id, revision, operation, actor, created_at, reference, environment, merchant, terminal,
				order_prefix, highest, previous_suffix, next_suffix)
			VALUES (1, %s, 'install', 0, UTC_TIMESTAMP(), '', 'sandbox', '', '', '', '', 1, 1)
			ON DUPLICATE KEY UPDATE id = id", $recovery, wp_generate_uuid4()
		) ) ) {
			wp_die( 'Onzite Payments could not initialize order recovery.' );
		}
		// Preserve every issued suffix across prefixes and terminals, including pending and failed orders.
		// Replaying a partial upgrade or activation can only raise a surviving counter.
		foreach ( array( 'sandbox', 'production' ) as $environment ) {
			if ( false === $wpdb->query( $wpdb->prepare(
				"INSERT INTO %i (environment, next_suffix)
				SELECT %s, minimum_suffix FROM (
					SELECT GREATEST(
						1 + COALESCE(MAX(CAST(RIGHT(merchant_order, 8) AS UNSIGNED)), 0),
						COALESCE((SELECT MAX(next_suffix) FROM %i WHERE environment = %s), 1)
					) AS minimum_suffix FROM %i WHERE environment = %s AND provider = 'redsys'
				) AS retained
				ON DUPLICATE KEY UPDATE next_suffix = GREATEST(next_suffix, minimum_suffix)",
				$series, $environment, $recovery, $environment, $attempts, $environment
			) ) ) {
				wp_die( 'Onzite Payments could not initialize Redsys order series.' );
			}
		}
		update_option( 'onz_payments_schema_version', self::VERSION );
	}
}
