<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\Texts;

final class Settings {
	private const PAGE = 'onzite-payments';
	private const GROUP = 'onz_payments_settings';

	public static function hooks(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	public static function register(): void {
		register_setting( self::GROUP, Texts::OPTION, array( 'type' => 'array', 'sanitize_callback' => array( self::class, 'sanitize' ) ) );
	}

	public static function menu(): void {
		add_options_page( 'Onzite Payments', 'Onzite Payments', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	public static function sanitize( $input ): array {
		$overrides = Texts::overrides();
		foreach ( (array) $input as $language => $strings ) {
			if ( ! self::valid_language( $language ) || ! is_array( $strings ) ) {
				continue;
			}
			$clean = array();
			foreach ( Texts::bundled() as $key => $default ) {
				$value = $strings[ $key ] ?? '';
				$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
				if ( '' !== $value && ( 'pay' !== $key || str_contains( $value, '{amount}' ) ) ) {
					$clean[ $key ] = $value;
				}
			}
			// Keep explicitly added languages selectable even when every field falls back.
			$overrides[ $language ] = $clean;
		}
		return $overrides;
	}

	private static function valid_language( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-z]{2,3}\z/', $value );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$language = is_string( $_GET['language'] ?? null ) ? strtolower( wp_unslash( $_GET['language'] ) ) : '';
		$language = self::valid_language( $language ) ? $language : 'en';
		$overrides = Texts::overrides();
		$fixed = array( 'en' => 'English', 'sv' => 'Swedish', 'de' => 'German' );
		?>
		<div class="wrap">
			<h1>Onzite Payments</h1>
			<h2>Checkout translations</h2>
			<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<label for="onz-payments-language">Language code</label>
				<input id="onz-payments-language" name="language" list="onz-payments-languages" value="<?php echo esc_attr( $language ); ?>" pattern="[a-z]{2,3}" required>
				<datalist id="onz-payments-languages">
					<?php foreach ( $fixed + array_fill_keys( array_keys( $overrides ), '' ) as $code => $name ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</datalist>
				<button class="button" type="submit">Edit language</button>
			</form>
			<p>Enter a two- or three-letter language code to add a language. Leave a field blank to use its default. Keep <code>{amount}</code> in the Pay label.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table">
					<?php foreach ( Texts::bundled( $language ) as $key => $default ) : ?>
						<tr>
							<th scope="row"><label for="onz-payments-text-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( ucfirst( str_replace( '_', ' ', $key ) ) ); ?></label></th>
							<td><input class="large-text" id="onz-payments-text-<?php echo esc_attr( $key ); ?>"
								name="<?php echo esc_attr( Texts::OPTION . "[$language][$key]" ); ?>"
								value="<?php echo esc_attr( $overrides[ $language ][ $key ] ?? '' ); ?>"
								placeholder="<?php echo esc_attr( $default ); ?>"></td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button( 'Save translations' ); ?>
			</form>
		</div>
		<?php
	}
}
