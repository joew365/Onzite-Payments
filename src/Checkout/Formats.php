<?php
namespace Onzite\Payments\Checkout;

/** Display only. These preferences never determine payment amounts or deadlines. */
final class Formats {
	public const OPTIONS = array(
		'amount_format' => array(
			'en' => 'English · €1,234.56',
			'sv' => 'Swedish · 1 234,56 €',
			'de' => 'German · 1.234,56 €',
			'es' => 'Spanish · 1.234,56 €',
		),
		'date_format' => array(
			'en' => 'English · 15 Dec 2026, 14:30',
			'sv' => 'Swedish · 2026-12-15 14:30',
			'de' => 'German · 15.12.2026 14:30',
			'es' => 'Spanish · 15/12/2026 14:30',
		),
	);

	public static function valid( string $key, mixed $value ): bool {
		return isset( self::OPTIONS[ $key ] ) && is_string( $value ) &&
			( '' === $value || isset( self::OPTIONS[ $key ][ $value ] ) );
	}

	/** Custom languages inherit English copy, but never another language's overrides. */
	public static function resolve( string $language, array $overrides ): array {
		$result = array();
		foreach ( self::OPTIONS as $key => $choices ) {
			$value = $overrides[ $language ][ $key ] ?? '';
			$result[ $key ] = is_string( $value ) && isset( $choices[ $value ] )
				? $value : ( isset( $choices[ $language ] ) ? $language : 'en' );
		}
		return $result;
	}

	public static function expiry_pattern( string $preset ): string {
		return match ( $preset ) {
			'sv'    => 'Y-m-d H:i T',
			'de'    => 'd.m.Y H:i T',
			'es'    => 'd/m/Y H:i T',
			default => 'j M Y, H:i T',
		};
	}

	public static function amount( int $cents, string $preset ): string {
		$fraction = sprintf( '%02d', $cents % 100 );
		$whole = intdiv( $cents, 100 );
		return match ( $preset ) {
			'sv'       => number_format( $whole, 0, '', "\u{00A0}" ) . ',' . $fraction . "\u{00A0}€",
			'de', 'es' => number_format( $whole, 0, '', '.' ) . ',' . $fraction . "\u{00A0}€",
			default    => '€' . number_format( $whole, 0, '', ',' ) . '.' . $fraction,
		};
	}
}
