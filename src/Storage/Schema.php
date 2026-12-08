<?php
namespace Onzite\Payments\Storage;

final class Schema {
	const VERSION = 2;

	public static function upgrade(): void {
		if ( (int) get_option( 'onzp_schema_version' ) < self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$requests = $wpdb->prefix . 'onzp_requests';
		$grants = $wpdb->prefix . 'onzp_request_access_grants';
		$attempts = $wpdb->prefix . 'onzp_attempts';
		$limits = $wpdb->prefix . 'onzp_start_limits';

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
				FOREIGN KEY (request_id) REFERENCES `$requests` (request_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$attempts` (
				order_sequence bigint unsigned NOT NULL AUTO_INCREMENT,
				attempt_id varbinary(36) NOT NULL,
				request_id varbinary(36) NOT NULL,
				generation int unsigned NOT NULL,
				payer_digest binary(64) NOT NULL,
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
				merchant_order varbinary(12) DEFAULT NULL,
				PRIMARY KEY (order_sequence),
				UNIQUE KEY attempt_id (attempt_id),
				UNIQUE KEY request_generation (request_id, generation),
				UNIQUE KEY merchant_order (environment, merchant, merchant_order),
				FOREIGN KEY (request_id) REFERENCES `$requests` (request_id)
			) ENGINE=InnoDB $charset",
			"CREATE TABLE IF NOT EXISTS `$limits` (
				bucket binary(64) NOT NULL,
				window_start bigint unsigned NOT NULL,
				starts int unsigned NOT NULL,
				PRIMARY KEY (bucket, window_start),
				KEY window_start (window_start)
			) ENGINE=InnoDB $charset",
		);
		foreach ( $ddl as $query ) {
			if ( false === $wpdb->query( $query ) ) {
				wp_die( esc_html__( 'Onzite Payments could not install its registration tables.', 'onzite-payments' ) );
			}
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		if ( ! maybe_add_column( $requests, 'submission_generation', $wpdb->prepare(
			'ALTER TABLE %i ADD submission_generation int unsigned NOT NULL DEFAULT 1', $requests
		) ) ) {
			wp_die( 'Onzite Payments could not upgrade its request table.' );
		}
		$engines = $wpdb->get_col(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s)', $requests, $grants, $attempts, $limits )
		);
		if ( array_fill( 0, count( $ddl ), 'InnoDB' ) !== $engines ) {
			wp_die( esc_html__( 'Onzite Payments requires InnoDB registration tables.', 'onzite-payments' ) );
		}
		update_option( 'onzp_schema_version', self::VERSION );
	}
}
