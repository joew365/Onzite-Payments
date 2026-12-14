<?php
namespace Onzite\Payments\Delivery;

use mysqli;
use Onzite\Payments\Storage\Connection;

/** Staff can select a sandbox route. Deployment retains ownership of source, fields and credentials. */
final class SharePointConfig {
	public const OPTION = 'onz_payments_sharepoint_sandbox';

	public static function apply( array $config ): array {
		$module = $config['environments']['sandbox']['sharepoint'] ?? null;
		if ( ! is_array( $module ) ) {
			return $config;
		}
		$selection = get_option( self::OPTION, null );
		if ( null === $selection ) {
			return $config;
		}

		if ( ! self::valid_selection( $selection ) ) {
			// A corrupt option must never reactivate a deployment default or supply extra routing fields.
			$selection = array( 'state' => 'invalid', 'destination' => '' );
		} elseif ( 'off' !== $selection['state'] && ! self::target_available( $config, $selection['destination'] ) ) {
			// Retain the original ID for explicit recovery. Off would silently discard new verified events.
			$selection['state'] = 'invalid';
		}
		// Outbox::binding checks source and fields for every use and retains their specific error reasons.
		$config['environments']['sandbox']['sharepoint'] = $selection + $module;
		return $config;
	}

	public static function valid_selection( mixed $selection ): bool {
		return is_array( $selection ) && 2 === count( $selection ) &&
			in_array( $selection['state'] ?? null, array( 'off', 'paused', 'enabled' ), true ) &&
			is_string( $selection['destination'] ?? null );
	}

	/**
	 * Another request can change the staff selection while get_option() stays cached.
	 * Pin the selection through staff writes. The worker checks in autocommit before HTTP.
	 */
	public static function selection_is_current( mysqli $db, array $module ): bool {
		global $wpdb;
		$selection = get_option( self::OPTION, null );
		$row = Connection::query( $db, $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, self::OPTION
		) )->fetch_row();
		if ( ! $row ) {
			return null === $selection;
		}
		return self::valid_selection( $selection ) && $selection['state'] === $module['state'] &&
			$selection['destination'] === $module['destination'] && maybe_serialize( $selection ) === $row[0];
	}

	/** Use the queue's source, field and opaque ID rules even when the deployment starts Off. */
	public static function approved_target( array $config, string $id, bool $resolve = false ): bool {
		$sandbox = $config['environments']['sandbox'] ?? null;
		if ( ! is_array( $sandbox['sharepoint'] ?? null ) ) {
			return false;
		}
		$module = array( 'state' => 'paused', 'destination' => $id ) + $sandbox['sharepoint'];
		$candidate = array( 'sources' => $config['sources'] ?? array(), 'environments' => array( 'sandbox' => array( 'sharepoint' => $module ) ) );
		return null !== Outbox::binding( 'sandbox', $candidate ) && self::target_available( $config, $id, $resolve );
	}

	private static function target_available( array $config, string $id, bool $resolve = false ): bool {
		$targets = $config['environments']['sandbox']['sharepoint_destinations'] ?? null;
		return is_array( $targets ) && PowerAutomate::valid_target( $targets[ $id ] ?? null, $resolve );
	}
}
