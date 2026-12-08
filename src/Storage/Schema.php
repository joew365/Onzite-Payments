<?php
namespace Onzite\Payments\Storage;

final class Schema {
	const VERSION = 1;

	public static function install(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$requests = $wpdb->prefix . 'onzp_requests';
		$grants = $wpdb->prefix . 'onzp_request_access_grants';

		// Version 1 introduces both tables. Upgrade steps must preserve existing grants.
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
		);
		foreach ( $ddl as $query ) {
			if ( false === $wpdb->query( $query ) ) {
				wp_die( esc_html__( 'Onzite Payments could not install its registration tables.', 'onzite-payments' ) );
			}
		}

		$engines = $wpdb->get_col(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)', $requests, $grants )
		);
		if ( array( 'InnoDB', 'InnoDB' ) !== $engines ) {
			wp_die( esc_html__( 'Onzite Payments requires InnoDB registration tables.', 'onzite-payments' ) );
		}
		update_option( 'onzp_schema_version', self::VERSION );
	}
}
