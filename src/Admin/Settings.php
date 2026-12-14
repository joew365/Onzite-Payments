<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\Texts;
use Onzite\Payments\Checkout\Documents;

final class Settings {
	private const PAGE = 'onzite-payments';
	private const GROUP = 'onz_payments_settings';

	public static function hooks(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_print_styles-tools_page_onzite-payments-cases', array( self::class, 'styles' ) );
		add_action( 'admin_print_styles-settings_page_onzite-payments-order-recovery', array( self::class, 'styles' ) );
	}

	public static function styles(): void {
		$file = dirname( __DIR__, 2 ) . '/onzite-payments.php';
		wp_enqueue_style( 'onz-payments-admin', plugins_url( 'assets/admin.css', $file ), array(), (string) filemtime( dirname( $file ) . '/assets/admin.css' ) );
	}

	public static function register(): void {
		GeneralSettings::register();
		DocumentSettings::register();
		SharePointSettings::register();
		register_setting( self::GROUP, Texts::OPTION, array( 'type' => 'array', 'sanitize_callback' => array( self::class, 'sanitize' ) ) );
	}

	public static function menu(): void {
		$hook = add_options_page( 'Onzite Payments', 'Onzite Payments', 'manage_options', self::PAGE, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'admin_print_styles-' . $hook, array( self::class, 'styles' ) );
		}
	}

	public static function sanitize( $input ): array {
		$overrides = Texts::overrides();
		foreach ( (array) $input as $language => $strings ) {
			if ( ! self::valid_language( $language ) || ! is_array( $strings ) ) {
				continue;
			}
			$clean = $overrides[ $language ] ?? array();
			foreach ( Texts::bundled() as $key => $default ) {
				if ( ! array_key_exists( $key, $strings ) ) {
					continue;
				}
				unset( $clean[ $key ] );
				$value = $strings[ $key ];
				$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
				if ( '' === $value ) {
					continue;
				}
				$tokens = match ( $key ) {
					'pay' => array( '{amount}' ),
					'acknowledge', 'acknowledge_redsys' => array_map( static fn( $name ) => '{' . $name . '}', Documents::KEYS ),
					default => array(),
				};
				if ( strpbrk( str_replace( $tokens, '', $value ), '{}' ) !== false ||
					( 'pay' === $key && 1 !== substr_count( $value, '{amount}' ) ) ) {
					add_settings_error( Texts::OPTION, 'invalid_token', 'Translations were not saved. Use only the listed placeholders and include {amount} once in Pay.' );
					return Texts::overrides();
				}
				$clean[ $key ] = $value;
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
		$tabs = array( 'history' => 'Payment history', 'general' => 'General', 'legal' => 'Legal & Information', 'redsys' => 'Redsys', 'sharepoint' => 'Payment delivery', 'translations' => 'Translations' );
		$tab = isset( $_GET['language'] ) ? 'translations' : ( $_GET['tab'] ?? '' );
		$tab = is_string( $tab ) && isset( $tabs[ $tab ] ) ? $tab : 'history';
		$environment = 'production' === ( $_GET['environment'] ?? '' ) ? 'production' : 'sandbox';
		echo '<div class="wrap onz-payments-admin"><h1>Onzite Payments</h1><hr class="wp-header-end">';
		echo '<nav class="nav-tab-wrapper" aria-label="Onzite Payments">';
		foreach ( $tabs as $slug => $label ) {
			$args = array( 'tab' => $slug, 'environment' => $environment );
			$active = $slug === $tab;
			?>
			<a class="nav-tab<?php echo $active ? ' nav-tab-active' : ''; ?>"
				<?php echo $active ? 'aria-current="page"' : ''; ?>
				href="<?php echo esc_url( self::url( $args ) ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php
		}
		echo '</nav>';
		if ( 'general' === $tab ) {
			GeneralSettings::render();
		} elseif ( 'legal' === $tab ) {
			DocumentSettings::render();
		} elseif ( 'redsys' === $tab ) {
			RedsysSettings::render( $environment );
		} elseif ( 'translations' === $tab ) {
			self::translations( $environment );
		} elseif ( \Onzite\Payments\Storage\Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			echo '<p>Payment tables are unavailable. Check the database upgrade.</p>';
		} else {
			if ( 'sharepoint' === $tab && 'sandbox' === $environment ) {
				SharePointSettings::render();
			}
			History::render( $tab, $environment );
		}
		echo '</div>';
	}

	public static function url( array $args ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + urlencode_deep( $args ), admin_url( 'options-general.php' ) );
	}

	private static function translations( string $environment ): void {
		$language = is_string( $_GET['language'] ?? null ) ? strtolower( wp_unslash( $_GET['language'] ) ) : '';
		$language = self::valid_language( $language ) ? $language : 'en';
		$overrides = Texts::overrides();
		$fixed = array( 'en' => 'English', 'sv' => 'Swedish', 'de' => 'German' );
		?>
		<div class="onz-editor">
			<h2>Checkout translations</h2>
			<p>Customer-facing text applies to both environments.</p>
			<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<input type="hidden" name="environment" value="<?php echo esc_attr( $environment ); ?>">
				<label for="onz-payments-language">Language code</label>
				<input id="onz-payments-language" name="language" list="onz-payments-languages" value="<?php echo esc_attr( $language ); ?>" pattern="[a-z]{2,3}" aria-describedby="onz-language-help" required>
				<datalist id="onz-payments-languages">
					<?php foreach ( $fixed + array_fill_keys( array_keys( $overrides ), '' ) as $code => $name ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</datalist>
				<button class="button" type="submit">Edit language</button>
			</form>
			<p id="onz-language-help">Enter two or three lowercase letters to add a language. Save changes before switching languages.</p>
			<h3>Editing <?php echo esc_html( $fixed[ $language ] ?? $language ); ?></h3>
			<p>Leave a field blank to use the default shown below it. Keep <code>{amount}</code> in the Pay label.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table widefat striped">
					<?php foreach ( Texts::defaults( $language ) as $key => $default ) :
						$caption = match ( $key ) {
							'acknowledge_redsys' => 'Redsys acknowledgement override',
							'policy' => 'Legacy cancellation policy',
							default => ucfirst( str_replace( '_', ' ', $key ) ),
						};
						?>
						<tr>
							<th scope="row"><label for="onz-payments-text-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $caption ); ?></label></th>
							<td><input class="large-text" data-default="<?php echo esc_attr( $default ); ?>" id="onz-payments-text-<?php echo esc_attr( $key ); ?>"
								name="<?php echo esc_attr( Texts::OPTION . "[$language][$key]" ); ?>"
								value="<?php echo esc_attr( $overrides[ $language ][ $key ] ?? '' ); ?>"
								aria-describedby="onz-default-<?php echo esc_attr( $key ); ?>">
								<p class="description" id="onz-default-<?php echo esc_attr( $key ); ?>">Default: <?php echo esc_html( 'acknowledge_redsys' === $key ? 'Use the acknowledgement above' : $default ); ?></p>
								<?php if ( in_array( $key, array( 'acknowledge', 'acknowledge_redsys' ), true ) ) {
									DocumentSettings::editor( $language, $key );
								} ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button( 'Save translations' ); ?>
			</form>
		</div>
		<?php
	}
}
