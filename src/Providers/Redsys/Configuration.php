<?php
namespace Onzite\Payments\Providers\Redsys;

/** The option contains only a terminal selection and confirmed timezones, never credential material. */
final class Configuration {
	public const OPTION = 'onz_payments_redsys_sandbox';
	public const PRODUCTION = 'onz_payments_redsys_production';
	public const OPTIONS = array( 'sandbox' => self::OPTION, 'production' => self::PRODUCTION );
	public const METHODS = array( 'omit' => 'Omit PayMethods', 'C' => 'Send PayMethods = C' );

	/** Include inactive terminals and rotated credentials regardless of merchant, prefix or key ID. */
	private static function secrets( array $config, string $environment ): iterable {
		$settings = $config['environments'][ $environment ] ?? array();
		$terminals = array( $settings['redsys'] ?? null );
		foreach ( array( 'redsys_retained_terminals', 'redsys_isolation_only' ) as $group ) {
			if ( is_array( $settings[ $group ] ?? null ) ) {
				$terminals = array_merge( $terminals, array_values( $settings[ $group ] ) );
			}
		}
		foreach ( $terminals as $terminal ) {
			if ( ! is_array( $terminal ) ) {
				continue;
			}
			$keys = array( $terminal['secret'] ?? null );
			if ( is_array( $terminal['retained_keys'] ?? null ) ) {
				$keys = array_merge( $keys, $terminal['retained_keys'] );
			}
			foreach ( $keys as $secret ) {
				if ( is_string( $secret ) && '' !== $secret ) {
					yield $secret;
				}
			}
		}
	}

	/** The callback URL is outside the signed fields. Only a distinct key can authenticate its environment. */
	public static function shared_key( array $config, string $environment, string $secret ): bool {
		$other = 'sandbox' === $environment ? 'production' : 'sandbox';
		foreach ( self::secrets( $config, $other ) as $candidate ) {
			if ( Checkout::same_signing_key( $secret, $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	public static function has_shared_keys( array $config ): bool {
		foreach ( self::secrets( $config, 'sandbox' ) as $secret ) {
			if ( self::shared_key( $config, 'sandbox', $secret ) ) {
				return true;
			}
		}
		return false;
	}

	public static function identity( mixed $terminal ): ?string {
		if ( ! is_array( $terminal ) ) {
			return null;
		}
		$merchant = $terminal['merchant'] ?? null;
		$number = $terminal['terminal'] ?? null;
		if ( ! is_string( $merchant ) || ! preg_match( '/\A[0-9]{9}\z/', $merchant ) ||
			! is_string( $number ) || ! preg_match( '/\A[0-9]{1,3}\z/', $number ) ) {
			return null;
		}
		return $merchant . '/' . $number;
	}

	public static function valid_zone( mixed $zone ): bool {
		return is_string( $zone ) && in_array( $zone, \DateTimeZone::listIdentifiers(), true );
	}

	/** Invalid optional evidence disables all closure codes, without blocking a sale. */
	public static function unpaid_proofs( mixed $map ): array {
		if ( ! is_array( $map ) ) {
			return array();
		}
		foreach ( $map as $response => $proof ) {
			// PHP converts keys such as '9915' to integers, but preserves '0101'.
			if ( ! preg_match( '/\A[0-9]{4}\z/', (string) $response ) || (int) $response <= 99 || '0900' === $response ||
				! is_string( $proof ) || ! preg_match( '/\A[A-Za-z0-9._-]{1,100}\z/', $proof ) ) {
				return array();
			}
		}
		// The entire ASCII snapshot must fit the attempt's TEXT column.
		return strlen( json_encode( $map ) ) <= 65535 ? $map : array();
	}

	/** Require the same terminal test at handoff and resolution, before allowing a replacement order. */
	public static function unpaid_proof( array $terminal, array $attempt, string $response, mixed $authorization ): ?string {
		// Check the raw field. A malformed authorization would otherwise normalize to null.
		if ( '' !== $authorization ) {
			return null;
		}
		$current = self::unpaid_proofs( $terminal['final_unpaid_evidence'] ?? null );
		$snapshot = $attempt['final_unpaid_evidence'] ?? '';
		$pinned = self::unpaid_proofs( json_decode( $snapshot, true, 4 ) );
		// Only accept snapshots our writer can produce. Decoding alone hides duplicate keys.
		if ( ! isset( $current[ $response ], $pinned[ $response ] ) || $snapshot !== json_encode( $pinned ) ) {
			return null;
		}
		return $current[ $response ] === $pinned[ $response ] ? $current[ $response ] : null;
	}

	public static function timezones( mixed $saved ): array {
		$zones = array();
		if ( is_array( $saved ) && is_array( $saved['timezones'] ?? null ) ) {
			foreach ( $saved['timezones'] as $key => $zone ) {
				if ( is_string( $key ) && preg_match( '~\A[0-9]{9}/[0-9]{1,3}\z~', $key ) && self::valid_zone( $zone ) ) {
					$zones[ $key ] = $zone;
				}
			}
		}
		return $zones;
	}

	/** Preserve the original callback lookup order, including the default after a switch. */
	private static function bindings( array $settings, array $zones ): array {
		$retained = $settings['redsys_retained_terminals'] ?? array();
		$id = self::identity( $settings['redsys'] ?? null );
		$primary = null === $id ? array() : array( $id => $settings['redsys'] );
		$bindings = array();
		foreach ( $primary + ( is_array( $retained ) ? $retained : array() ) as $key => $terminal ) {
			if ( $key === self::identity( $terminal ) ) {
				$bindings[ $key ] = isset( $zones[ $key ] ) && '' === ( $terminal['payment_timezone'] ?? '' )
					? array( 'payment_timezone' => $zones[ $key ] ) + $terminal : $terminal;
			}
		}
		return $bindings;
	}

	/** A retained credential alone never authorizes checkout. Prefixes are scoped to the exact merchant/terminal. */
	public static function choices( array $settings, mixed $saved ): array {
		return self::approved( $settings, self::bindings( $settings, self::timezones( $saved ) ) );
	}

	private static function approved( array $settings, array $bindings ): array {
		$default = self::identity( $settings['redsys'] ?? null );
		$allowed = $settings['redsys_checkout_prefixes'] ?? null;
		$choices = array();
		foreach ( $bindings as $id => $terminal ) {
			$prefixes = is_array( $allowed ) ? ( $allowed[ $id ] ?? array() ) : array();
			$prefixes = is_array( $prefixes ) ? $prefixes : array();
			if ( $default === $id ) {
				array_unshift( $prefixes, $terminal['order_prefix'] ?? null );
			}
			foreach ( $prefixes as $prefix ) {
				$candidate = array( 'order_prefix' => $prefix ) + $terminal;
				if ( Checkout::valid_terminal( $candidate ) ) {
					$choices[ $id ]['terminal'] = $terminal;
					$choices[ $id ]['prefixes'][ $prefix ] = $prefix;
				}
			}
		}
		return $choices;
	}

	/** Revalidate the exact tuple on every use. A stale selection blocks starts while leaving callbacks available. */
	public static function apply( array $config ): array {
		foreach ( self::OPTIONS as $env => $option ) {
			$saved = get_option( $option, null );
			if ( null !== $saved && is_array( $config['environments'][ $env ] ?? null ) ) {
				$settings = self::selected( $config['environments'][ $env ], $saved );
				$environments = array( $env => $settings ) + $config['environments'];
				$config = array( 'environments' => $environments ) + $config;
			}
		}
		return $config;
	}

	public static function selected( array $settings, mixed $saved ): array {
		$saved = is_array( $saved ) ? $saved : array();
		$revision = $saved['revision'] ?? '';
		unset( $saved['revision'] );
		$zones = self::timezones( $saved );
		$bindings = self::bindings( $settings, $zones );
		$choices = self::approved( $settings, $bindings );
		// Keep credentials excluded from lookup (incomplete or shadowed by the default)
		// in memory for isolation only. They cannot authorize a checkout or callback.
		$default = self::identity( $settings['redsys'] ?? null );
		$retained = $settings['redsys_retained_terminals'] ?? array();
		$excluded = is_array( $retained ) ? array_diff_key( $retained, $bindings ) : array();
		if ( null === $default && is_array( $settings['redsys'] ?? null ) ) {
			$excluded[] = $settings['redsys'];
		} elseif ( null !== $default && is_array( $retained ) && isset( $retained[ $default ] ) ) {
			$excluded[] = $retained[ $default ];
		}
		if ( $excluded ) {
			$settings = array( 'redsys_isolation_only' => $excluded ) + $settings;
		}
		// Detach any references held by the deployment filter before overlaying the selection.
		unset( $settings['redsys'], $settings['redsys_retained_terminals'] );
		$settings['redsys_retained_terminals'] = $bindings;
		$id = $saved['terminal'] ?? null;
		$prefix = $saved['order_prefix'] ?? null;
		$method = $saved['pay_methods'] ?? null;
		if ( 4 === count( $saved ) && $zones === ( $saved['timezones'] ?? null ) &&
			is_string( $id ) && isset( $choices[ $id ] ) && in_array( $prefix, $choices[ $id ]['prefixes'], true ) &&
			in_array( $method, array_keys( self::METHODS ), true ) ) {
			$settings['redsys'] = array( 'selection_revision' => $revision, 'order_prefix' => $prefix, 'pay_methods' => $method ) + $choices[ $id ]['terminal'];
		}
		return $settings;
	}
}
