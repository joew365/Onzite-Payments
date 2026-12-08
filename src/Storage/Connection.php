<?php
namespace Onzite\Payments\Storage;

use mysqli;
use RuntimeException;

final class Connection {
	/** Run wpdb-prepared SQL on the original connection without wpdb's automatic reconnect/retry. */
	public static function query( mysqli $db, string $sql ): \mysqli_result|bool {
		global $wpdb;
		$result = $db->query( $wpdb->remove_placeholder_escape( $sql ) );
		if ( false === $result ) {
			throw new RuntimeException( 'Payment storage query failed.', $db->errno );
		}
		return $result;
	}
}
