<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\Texts;
use Onzite\Payments\Notifications\StaffEmail;
use Onzite\Payments\Requests\RequestService;

final class GeneralSettings {
	private const OPTION = 'onz_payments_general';
	private const FIELDS = array(
		'name' => 'Legal business name', 'address' => 'Registered address', 'tax_id' => 'Tax ID / VAT',
		'support_email' => 'Support email', 'support_phone' => 'Support phone',
		'licence' => 'Licence or registration number', 'website' => 'Company website (HTTPS)',
	);
	private const LEGACY = array(
		'policy_url' => 'Cancellation and refund policy URL', 'policy_version' => 'Policy version',
		'privacy_url' => 'Privacy policy URL',
	);

	public static function register(): void {
		register_setting( self::OPTION, self::OPTION, array( 'type' => 'array' ) );
		add_filter( 'pre_update_option_' . self::OPTION, array( self::class, 'validate' ), 10, 2 );
	}

	public static function languages(): array {
		$languages = array( 'en' => 'English', 'sv' => 'Swedish', 'de' => 'German' );
		foreach ( Texts::overrides() as $code => $strings ) {
			if ( is_string( $code ) && preg_match( '/\A[a-z]{2,3}\z/', $code ) && is_array( $strings ) ) {
				$languages += array( $code => $code );
			}
		}
		return $languages;
	}

	private static function permalink( string $id ): ?string {
		if ( ! preg_match( '/\A[1-9][0-9]*\z/', $id ) || (string) (int) $id !== $id ) {
			return null;
		}
		$page = get_post( (int) $id );
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
			return null;
		}
		return RequestService::checkout_base( array( 'checkout_url' => get_permalink( $page ) ) );
	}

	private static function valid_field( string $key, mixed $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) > 2048 ) {
			return false;
		}
		if ( '' === $value ) {
			return true;
		}
		if ( 'website' === $key || 'policy_url' === $key || 'privacy_url' === $key ) {
			$parts = wp_parse_url( $value );
			return 'https' === ( $parts['scheme'] ?? '' ) && ! empty( $parts['host'] ) &&
				! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && 0 !== ( $parts['port'] ?? 443 ) &&
				! str_contains( $value, '\\' ) && filter_var( $value, FILTER_VALIDATE_URL ) &&
				sanitize_url( $value, array( 'https' ) ) === $value &&
				html_entity_decode( esc_url( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $value;
		}
		return strlen( $value ) <= 500 && ! preg_match( '/[\x00-\x1f\x7f]/', $value ) &&
			sanitize_text_field( $value ) === $value && ( 'support_email' !== $key || is_email( $value ) );
	}

	public static function validate( mixed $input, mixed $previous ): mixed {
		$nonce = $_POST['_wpnonce'] ?? null;
		// Accept a complete pre-upgrade form, never a mix of old and new fields.
		$legacy = is_array( $input ) && ! array_key_exists( 'website', $input ) && ! array_key_exists( 'licence', $input );
		$fields = $legacy ? array_diff_key( self::FIELDS, array_flip( array( 'website', 'licence' ) ) ) + self::LEGACY : self::FIELDS;
		$valid = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && current_user_can( 'manage_options' ) &&
			self::OPTION === ( $_POST['option_page'] ?? null ) && is_string( $nonce ) && wp_verify_nonce( $nonce, self::OPTION . '-options' ) &&
			is_array( $input ) && count( $input ) === count( $fields ) + 2 &&
			is_string( $input['language'] ?? null ) && isset( self::languages()[ $input['language'] ] ) &&
			is_string( $input['page_id'] ?? null ) && ( '' === $input['page_id'] || self::permalink( $input['page_id'] ) );
		foreach ( $fields as $key => $label ) {
			$valid = $valid && self::valid_field( $key, $input[ $key ] ?? null );
		}
		$old = is_array( $previous ) ? ( $previous['page_id'] ?? '' ) : '';
		if ( $valid && '' !== $old && '' === $input['page_id'] && ! RequestService::checkout_base( RequestService::deployment_config() ) ) {
			add_settings_error( self::OPTION, 'missing_checkout', 'Choose a checkout page. No valid deployment default is available.' );
			return $previous;
		}
		if ( ! $valid ) {
			add_settings_error( self::OPTION, 'invalid_general', 'General settings were not saved. Check the public checkout page, language, plain text, email and HTTPS links.' );
			return $previous;
		}

		// Only the server can retain a previous page for outstanding links.
		$ids = is_array( $previous ) ? array_filter( (array) ( $previous['previous_pages'] ?? array() ), 'is_string' ) : array();
		if ( is_string( $old ) && '' !== $old ) {
			$ids[] = $old;
		}
		$input['previous_pages'] = array_values( array_unique( array_diff( $ids, array( $input['page_id'] ) ) ) );
		return $input + array_intersect_key( (array) $previous, $legacy ? array_flip( array( 'website', 'licence' ) ) : self::LEGACY );
	}

	public static function apply( array $config ): array {
		$option = get_option( self::OPTION );
		if ( ! is_array( $option ) ) {
			return $config;
		}
		$id = $option['page_id'] ?? '';
		if ( '' !== $id ) {
			$config['checkout_url'] = is_string( $id ) ? self::permalink( $id ) : null;
		}
		foreach ( self::FIELDS + self::LEGACY as $key => $label ) {
			$value = $option[ $key ] ?? '';
			if ( '' !== $value && self::valid_field( $key, $value ) ) {
				$config['checkout_merchant'][ $key ] = $value;
			}
		}
		$language = $option['language'] ?? '';
		if ( 'en' !== $language && is_string( $language ) && isset( self::languages()[ $language ] ) ) {
			$config['checkout_merchant']['language'] = $language;
		}
		return $config;
	}

	/** Resolve old entry points only on checkout requests. Never issue new links to them. */
	public static function previous_urls(): iterable {
		$option = get_option( self::OPTION );
		if ( ! is_array( $option ) ) {
			return;
		}
		yield RequestService::checkout_base( RequestService::deployment_config() );
		foreach ( (array) ( $option['previous_pages'] ?? array() ) as $id ) {
			if ( is_string( $id ) ) {
				yield self::permalink( $id );
			}
		}
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$option = (array) get_option( self::OPTION, array() );
		foreach ( self::FIELDS as $key => $label ) {
			if ( ! self::valid_field( $key, $option[ $key ] ?? '' ) ) {
				unset( $option[ $key ] );
			}
		}
		$language = is_string( $option['language'] ?? null ) ? $option['language'] : 'en';
		$id = $option['page_id'] ?? '';
		$unavailable = '' !== $id && ( ! is_string( $id ) || ! self::permalink( $id ) );
		?>
		<div class="onz-editor">
			<h2>General checkout settings</h2>
			<?php if ( $unavailable ) : ?>
				<p class="notice notice-warning inline">The selected checkout page is unavailable. Restore it or choose another public HTTPS page.</p>
			<?php endif; ?>
			<p>These settings apply across environments. Leave merchant fields blank to use deployment defaults.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( self::OPTION ); ?>
				<table class="form-table">
					<tr><th scope="row"><label for="onz-checkout-page">Checkout page</label></th>
						<td><select id="onz-checkout-page" name="onz_payments_general[page_id]">
							<?php if ( $unavailable ) : ?>
								<option disabled selected>Unavailable page</option>
							<?php endif; ?>
							<option value="">Deployment default</option>
							<?php foreach ( get_pages( array( 'post_status' => 'publish' ) ) as $page ) : ?>
								<?php if ( '' === $page->post_password ) : ?>
									<option value="<?php echo (int) $page->ID; ?>" <?php selected( ! $unavailable && $id === (string) $page->ID ); ?>><?php echo esc_html( $page->post_title . ' (#' . $page->ID . ')' ); ?></option>
								<?php endif; ?>
							<?php endforeach; ?>
						</select>
						<p class="description">Publish a page with <code>[onz_payments]</code>. Keep previous pages published and excluded from caching while links remain in use.</p></td>
					</tr>
					<tr><th scope="row"><label for="onz-default-language">Default language</label></th>
						<td><select id="onz-default-language" name="onz_payments_general[language]">
							<?php foreach ( self::languages() as $code => $name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $language, $code ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Used before a request is identified. Registered requests keep their own language, including English when omitted.</p></td>
					</tr>
					<?php foreach ( self::FIELDS as $key => $label ) : ?>
						<tr><th scope="row"><label for="onz-general-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td><input class="regular-text" id="onz-general-<?php echo esc_attr( $key ); ?>"
								name="onz_payments_general[<?php echo esc_attr( $key ); ?>]"
								value="<?php echo esc_attr( $option[ $key ] ?? '' ); ?>"></td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p>Manage checkout documents and acceptance in Legal &amp; Information.</p>
				<?php submit_button( 'Save general settings' ); ?>
			</form>
		</div>
		<?php
		StaffEmail::render();
	}
}
