<?php
namespace Onzite\Payments\Delivery;

use mysqli;
use Onzite\Payments\Storage\Connection;

/** Staff select a route per environment. Deployment owns source, fields and credentials. */
final class SharePointConfig {
	public const OPTION = 'onz_payments_sharepoint_sandbox';
	public const PRODUCTION_OPTION = 'onz_payments_sharepoint_production';
	public const OPTIONS = array( 'sandbox' => self::OPTION, 'production' => self::PRODUCTION_OPTION );

	public static function apply( array $config ): array {
		unset( $config['_sharepoint_defaults'] );
		foreach ( self::OPTIONS as $environment => $option ) {
			$module = $config['environments'][ $environment ]['sharepoint'] ?? null;
			if ( ! is_array( $module ) ) {
				continue;
			}
			$selection = get_option( $option, null );
			if ( null === $selection ) {
				continue;
			}

			// A later locking read can find that this override has been deleted.
			$config['_sharepoint_defaults'][ $environment ] = $module;
			$config = self::with_selection( $config, $environment, $module, $selection );
		}
		return $config;
	}

	private static function with_selection( array $config, string $environment, array $module, mixed $selection ): array {
		if ( ! self::valid_selection( $selection ) ) {
			// Preserve only an opaque ID so recovery cannot switch receivers or accept extra routing fields.
			$id = is_array( $selection ) ? ( $selection['destination'] ?? null ) : null;
			$selection = array( 'state' => 'invalid', 'destination' => Outbox::destination( $id ) ?? '' );
		} elseif ( 'off' !== $selection['state'] && ! self::target_available( $config, $environment, $selection['destination'] ) ) {
			// Keep the original ID for explicit recovery. Off would silently discard verified events.
			$selection['state'] = 'invalid';
		}
		return self::with_module( $config, $environment, $selection + $module );
	}

	/** Decide queue eligibility on the receipt transaction, even if the cached state was Off. */
	public static function pin_for_enqueue( mysqli $db, array $config, string $environment ): array {
		$module = $config['_sharepoint_defaults'][ $environment ] ?? $config['environments'][ $environment ]['sharepoint'] ?? null;
		if ( ! is_array( $module ) || ! isset( self::OPTIONS[ $environment ] ) ) {
			return $config;
		}
		$bytes = self::locked_option( $db, self::OPTIONS[ $environment ] );
		if ( null === $bytes ) {
			return self::with_module( $config, $environment, $module );
		}
		// The only valid option is a flat pair of strings. Never instantiate classes or log corrupt bytes.
		$selection = str_starts_with( $bytes, 'a:' )
			? @unserialize( $bytes, array( 'allowed_classes' => false, 'max_depth' => 2 ) ) : false;
		if ( is_array( $selection ) && serialize( $selection ) !== $bytes ) {
			// A partial decode or duplicate key must never authorize delivery or silently select Off.
			unset( $selection['state'] );
		}
		return self::with_selection( $config, $environment, $module, $selection );
	}

	private static function locked_option( mysqli $db, string $option ): ?string {
		global $wpdb;
		$row = Connection::query( $db, $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, $option
		) )->fetch_row();
		return $row[0] ?? null;
	}

	/** Replace each level by value. A deployment filter can return nested PHP references. */
	private static function with_module( array $config, string $environment, array $module ): array {
		$settings = array_replace( $config['environments'][ $environment ], array( 'sharepoint' => $module ) );
		$environments = array_replace( $config['environments'], array( $environment => $settings ) );
		return array_replace( $config, array( 'environments' => $environments ) );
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
	public static function selection_is_current( mysqli $db, array $module, string $environment = 'sandbox' ): bool {
		$option = self::OPTIONS[ $environment ] ?? null;
		if ( null === $option ) {
			return false;
		}
		$selection = get_option( $option, null );
		$bytes = self::locked_option( $db, $option );
		if ( null === $bytes ) {
			return null === $selection;
		}
		return self::valid_selection( $selection ) && $selection['state'] === ( $module['state'] ?? null ) &&
			$selection['destination'] === ( $module['destination'] ?? null ) && maybe_serialize( $selection ) === $bytes;
	}

	/** Use the queue's source, field and opaque ID rules even when the deployment starts Off. */
	public static function approved_target( array $config, string $id, bool $resolve = false, string $environment = 'sandbox' ): bool {
		$module = $config['environments'][ $environment ]['sharepoint'] ?? null;
		if ( ! isset( self::OPTIONS[ $environment ] ) || ! is_array( $module ) ) {
			return false;
		}
		$config = self::with_module( $config, $environment, array( 'state' => 'paused', 'destination' => $id ) + $module );
		return null !== Outbox::binding( $environment, $config ) && self::target_available( $config, $environment, $id, $resolve );
	}

	private static function target_available( array $config, string $environment, string $id, bool $resolve = false ): bool {
		$targets = $config['environments'][ $environment ]['sharepoint_destinations'] ?? null;
		return is_array( $targets ) && PowerAutomate::valid_target( $targets[ $id ] ?? null, $resolve );
	}
}
