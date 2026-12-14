<?php
namespace Onzite\Payments\Delivery;

use mysqli;
use Onzite\Payments\Storage\Connection;

final class Outbox {
	private const REQUIRED = array(
		'schema_version', 'type', 'event_id', 'payment_id', 'merchant_order', 'environment',
		'reference', 'amount_cents', 'currency', 'paid_at', 'verified_at', 'customer_comment', 'authorization_code',
	);
	private const OPTIONAL = array( 'attempt_id', 'request_id', 'source', 'source_request_id', 'provider', 'provider_transaction_id' );

	public static function destination( mixed $id ): ?string {
		return is_string( $id ) && preg_match( '/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $id ) ? $id : null;
	}

	private static function invoice_source( mixed $source, string $environment, array $config ): bool {
		if ( ! is_string( $source ) || ! preg_match( '/\A[a-z][a-z0-9_-]{0,99}\z/', $source ) ) {
			return false;
		}
		$binding = $config['sources'][ $source ] ?? null;
		return is_array( $binding ) && 'rest' === ( $binding['transport'] ?? null ) && $environment === ( $binding['environment'] ?? null );
	}

	/** Resolve one deployment-bound SharePoint invoice source and opaque destination per environment. */
	public static function binding( string $environment, array $config, ?string &$reason = null ): ?array {
		$settings = $config['environments'][ $environment ] ?? array();
		$reason = null;
		if ( ! is_array( $settings ) || ! array_key_exists( 'sharepoint', $settings ) ) {
			return null;
		}
		$module = $settings['sharepoint'];
		if ( is_array( $module ) && ( ! array_key_exists( 'state', $module ) || 'off' === $module['state'] ) ) {
			return null;
		}
		if ( ! is_array( $module ) || ! in_array( $module['state'], array( 'enabled', 'paused' ), true ) ) {
			$reason = 'invalid state';
			return null;
		}
		$source = $module['source'] ?? null;
		if ( ! self::invoice_source( $source, $environment, $config ) ) {
			$reason = 'invalid source binding';
			return null;
		}
		if ( null === self::destination( $module['destination'] ?? null ) ) {
			$reason = 'invalid destination';
			return null;
		}
		$fields = $module['fields'] ?? null;
		// A deposit and balance may share both reference and amount. Pin the invoice obligation.
		if ( ! is_array( $fields ) || ! array_is_list( $fields ) || array_filter( $fields, 'is_string' ) !== $fields ||
			( 'production' === $environment && ! in_array( 'request_id', $fields, true ) ) ||
			array_diff( self::REQUIRED, $fields ) || array_diff( $fields, self::REQUIRED, self::OPTIONAL ) ) {
			$reason = 'invalid fields';
			return null;
		}
		return $module;
	}

	/** Module gate only. Worker and PowerAutomate recheck source, fields and HTTPS destination before sending. */
	public static function can_send( string $environment, string $destination, array $config ): bool {
		$module = self::binding( $environment, $config );
		return $module && 'enabled' === $module['state'] && $destination === $module['destination'];
	}

	/** Insert on the verification connection. Any failed write must abort the entire sale transaction. */
	public static function enqueue( mysqli $db, array $event, string $comment, array $config ): bool {
		global $wpdb;
		$reviewed = $config['environments'][ $event['environment'] ]['sharepoint'] ?? null;
		$config = SharePointConfig::pin_for_enqueue( $db, $config, $event['environment'] );
		$raw = $config['environments'][ $event['environment'] ]['sharepoint'] ?? null;
		// A new sale follows the locked selection. A recorded error is a staff recovery and must
		// never follow a change away from the nonce-reviewed proposal, even after cache eviction.
		if ( $reviewed !== $raw && Connection::query( $db, $wpdb->prepare(
			'SELECT 1 FROM %i WHERE event_id = %s', $wpdb->prefix . 'onz_payments_delivery_errors', $event['event_id']
		) )->fetch_row() ) {
			return false;
		}
		$source = is_array( $raw ) ? ( $raw['source'] ?? null ) : null;
		// An explicitly bound different invoice source is outside this module, even during a fault.
		if ( $source !== $event['source'] && self::invoice_source( $source, $event['environment'], $config ) ) {
			return false;
		}
		$module = self::binding( $event['environment'], $config, $reason );
		if ( $reason ) {
			// Keep only a pointer to the receipt. Never persist malformed URLs, fields or payer data here.
			$destination = is_array( $raw ) ? self::destination( $raw['destination'] ?? null ) : null;
			Connection::query( $db, $wpdb->prepare(
				"INSERT INTO %i (event_id, destination, reason, created_at) VALUES (%s, NULLIF(%s, ''), %s, UTC_TIMESTAMP())",
				$wpdb->prefix . 'onz_payments_delivery_errors', $event['event_id'], $destination ?? '', $reason
			) );
			return false;
		}
		if ( ! $module || $module['source'] !== $event['source'] ) {
			return false;
		}
		$event['customer_comment'] = $comment;
		$payload = array_intersect_key( $event, array_flip( $module['fields'] ) );
		Connection::query( $db, $wpdb->prepare(
			'INSERT INTO %i (event_id, environment, destination, payload, available_at) VALUES (%s, %s, %s, %s, UTC_TIMESTAMP())',
			$wpdb->prefix . 'onz_payments_deliveries', $event['event_id'], $event['environment'], $module['destination'],
			json_encode( $payload, JSON_THROW_ON_ERROR )
		) );
		return true;
	}
}
