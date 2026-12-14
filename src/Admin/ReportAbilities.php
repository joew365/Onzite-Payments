<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Operations\Health;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;
use WP_Error;

final class ReportAbilities {
	public static function hooks(): void {
		add_action( 'wp_abilities_api_init', array( self::class, 'abilities' ) );
	}

	public static function abilities(): void {
		$date = array( 'type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}(?![\s\S])' );
		$count = array( 'type' => 'integer', 'minimum' => 0 );
		$total = self::object_schema( array(
			'currency'      => array( 'type' => 'string', 'pattern' => '^[A-Z]{3}(?![\s\S])' ),
			'payment_count' => array( 'type' => 'integer', 'minimum' => 1 ),
			'gross_cents'   => $count,
		) );

		self::register(
			'daily-summary',
			'Daily payment summary',
			'Gross verified receipts by currency for a UTC verification date. Includes excess sales and makes no refund deductions.',
			array( 'date' => $date ),
			array( 'verified_date_utc' => $date, 'totals' => array( 'type' => 'array', 'items' => $total ) )
		);
		self::register(
			'payment-exceptions',
			'Payment exceptions',
			'Current attempt counts can overlap. Review indicates evidence requiring attention and does not establish a dispute.',
			array(),
			array_fill_keys( array( 'overdue_minutes', 'overdue', 'review', 'excess_sale' ), $count )
		);
		self::register(
			'delivery-status',
			'SharePoint delivery status',
			'Queued includes blocked deliveries. Configuration counts unresolved errors. These counts cannot confirm booking updates.',
			array(),
			array_fill_keys( array( 'queued', 'failed', 'blocked', 'configuration', 'delivery_backlog' ), $count )
		);
	}

	private static function object_schema( array $properties ): array {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		);
	}

	private static function register( string $name, string $label, string $description, array $input, array $output ): void {
		$environment = array( 'environment' => array( 'type' => 'string', 'enum' => array( 'sandbox', 'production' ) ) );
		$schema = self::object_schema( $environment + $input );
		wp_register_ability(
			'onzite-payments/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => 'onzite-payments-admin',
				'input_schema'        => $schema,
				'output_schema'       => self::object_schema( $environment + $output ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'execute_callback'    => static function ( mixed $given ) use ( $name, $schema ): array|WP_Error {
					try {
						if ( ! current_user_can( 'manage_options' ) ) {
							return new WP_Error( 'forbidden', 'Administrator permission required.' );
						}
						// WordPress passes the original object. Check the normalized fields before querying.
						$input = rest_sanitize_object( $given );
						if ( is_wp_error( rest_validate_value_from_schema( $input, $schema ) ) ) {
							return new WP_Error( 'invalid_report', 'Invalid report request.' );
						}
						return self::report( $name, $input );
					} catch ( \Throwable ) {
						// WordPress otherwise includes the exception message in the ability error.
						return new WP_Error( 'report_unavailable', 'Payment report unavailable.' );
					}
				},
				'meta'                => array(
					'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
					'show_in_rest' => false,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}

	private static function report( string $name, array $input ): array|WP_Error {
		$environment = $input['environment'];
		$result = array( 'environment' => $environment );
		if ( 'daily-summary' === $name ) {
			$date = $input['date'];
			$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'UTC' ) );
			if ( ! $day || $day->format( 'Y-m-d' ) !== $date || '0000' === $day->format( 'Y' ) ) {
				return new WP_Error( 'invalid_report', 'Expected a real UTC date in YYYY-MM-DD format.' );
			}
			return $result + array( 'verified_date_utc' => $date, 'totals' => self::totals( $environment, $day ) );
		}

		$snapshot = Health::snapshot( $environment );
		$counts = $snapshot['counts'];
		if ( 'payment-exceptions' === $name ) {
			return $result + array(
				'overdue_minutes' => $snapshot['overdue_minutes'],
				'overdue'         => $counts['overdue'] ?? 0,
				'review'          => $counts['review'] ?? 0,
				'excess_sale'     => $counts['excess_sale'] ?? 0,
			);
		}
		return $result + array(
			'queued'           => $snapshot['queued']['delivery'],
			'failed'           => $counts['failed'] ?? 0,
			'blocked'          => $counts['blocked'] ?? 0,
			'configuration'    => $counts['configuration'] ?? 0,
			'delivery_backlog' => $counts['delivery_backlog'] ?? 0,
		);
	}

	/** One row per receipt before grouping. Evidence and delivery joins could multiply the gross. */
	private static function totals( string $environment, \DateTimeImmutable $day ): array {
		global $wpdb;
		if ( Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			throw new \RuntimeException( 'Payment schema unavailable.' );
		}
		$p = $wpdb->prefix . 'onz_payments_';
		$sql = $wpdb->prepare(
			'SELECT a.currency, COUNT(*) AS payment_count, SUM(a.amount_cents) AS gross_cents
			FROM %i p JOIN %i a USING (attempt_id)
			WHERE a.environment = %s AND p.verified_at >= %s',
			$p . 'payments', $p . 'attempts', $environment, $day->format( 'Y-m-d H:i:s' )
		);
		// DATETIME has no representable next midnight after its final day.
		if ( '9999-12-31' !== $day->format( 'Y-m-d' ) ) {
			$sql .= $wpdb->prepare( ' AND p.verified_at < %s', $day->modify( '+1 day' )->format( 'Y-m-d H:i:s' ) );
		}
		$sql .= ' GROUP BY a.currency ORDER BY a.currency';
		$totals = array();
		foreach ( Connection::query( $wpdb->dbh, $sql ) as $row ) {
			// SUM returns a decimal string. Reject overflow instead of silently saturating the amount.
			$gross = filter_var( $row['gross_cents'], FILTER_VALIDATE_INT );
			if ( false === $gross ) {
				throw new \OverflowException( 'Invalid payment total.' );
			}
			$totals[] = array(
				'currency'      => $row['currency'],
				'payment_count' => (int) $row['payment_count'],
				'gross_cents'   => $gross,
			);
		}
		return $totals;
	}
}
