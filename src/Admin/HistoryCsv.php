<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Storage\Schema;

final class HistoryCsv {
	private const ACTION = 'onz_payments_history_csv';
	private const FILTERS = array( 'environment', 'state', 'q', 'redsys_result' );

	public static function hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	private static function nonce_action( array $args ): string {
		$scope = array_map( static fn( $key ) => $args[ $key ], self::FILTERS );
		return self::ACTION . ':' . hash( 'sha256', wp_json_encode( $scope ) );
	}

	public static function form( array $args ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php foreach ( self::FILTERS as $key ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $args[ $key ] ); ?>">
			<?php endforeach; ?>
			<?php wp_nonce_field( self::nonce_action( $args ), '_wpnonce', false ); ?>
			<button class="button">Export all matching rows (CSV)</button>
			<span class="description">Import merchant orders as text to keep leading zeros.</span>
		</form>
		<?php
	}

	public static function download(): never {
		$file = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? self::prepare( $_POST ) : false;
		if ( ! $file ) {
			wp_die( 'Unable to export payment history.', '', array( 'response' => 403 ) );
		}
		nocache_headers();
		send_nosniff_header();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="onzite-payments-' . $_POST['environment'] . '.csv"' );
		fpassthru( $file );
		fclose( $file );
		exit;
	}

	/**
	 * Verify the exact scope rendered by History before querying. Finish the file before sending any rows.
	 *
	 * @return resource|false Rewound temporary CSV or false on rejection or failure.
	 */
	public static function prepare( array $post ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) || Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ||
			! in_array( $post['environment'] ?? null, array( 'sandbox', 'production' ), true ) ||
			! is_string( $post['q'] ?? null ) || ! is_string( $post['state'] ?? null ) ||
			! is_string( $post['redsys_result'] ?? null ) || ! is_string( $post['_wpnonce'] ?? null ) ) {
			return false;
		}
		$args = wp_unslash( array_intersect_key( $post, array_flip( self::FILTERS ) ) );
		if ( ! wp_verify_nonce( $post['_wpnonce'], self::nonce_action( $args ) ) ) {
			return false;
		}
		$file = fopen( 'php://temp', 'w+b' );
		if ( ! $file || ! self::write( $file, array( 'environment', 'reference', 'merchant_order', 'payment_id', 'status',
			'amount', 'currency', 'created_at_utc', 'paid_at_utc', 'verified_at_utc', 'review_required', 'redsys_result' ) ) ) {
			return false;
		}
		$after = null;
		do {
			$rows = History::rows( $args, $after );
			if ( $wpdb->last_error ) {
				return false;
			}
			foreach ( $rows as $row ) {
				$cents = (int) $row->amount_cents;
				if ( ! self::write( $file, array(
					$args['environment'], $row->reference, $row->merchant_order ?? '', $row->payment_id ?? '', $row->state,
					sprintf( '%d.%02d', intdiv( $cents, 100 ), $cents % 100 ), $row->currency, $row->created_at,
					$row->paid_at ?? '', $row->verified_at ?? '', $row->attention, $row->redsys_result,
				) ) ) {
					return false;
				}
				$after = $row;
			}
		} while ( $rows );
		return rewind( $file ) ? $file : false;
	}

	private static function write( $file, array $fields ): bool {
		foreach ( $fields as $key => $value ) {
			// CSV quoting alone does not stop spreadsheets interpreting cells as formulas.
			if ( preg_match( '/^[\p{Z}\p{C}]*[=+@\-＝＋＠－\t\r\n]/u', $value ) ) {
				$fields[ $key ] = "'" . $value;
			}
		}
		return false !== fputcsv( $file, $fields, ',', '"', '', "\r\n" );
	}
}
